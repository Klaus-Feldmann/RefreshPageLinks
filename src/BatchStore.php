<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/** One durable browser batch per account and root page; completed batches are
 * retained until an explicitly confirmed replacement. No job-queue replay. */
final class BatchStore {
	public const PACKAGE_MAX = 100;
	public const PACKAGE_NS = 8000000000;
	public const STALE_SECONDS = 900;
	private IDatabase $db;
	private int $owner;

	public function __construct( private Authority $authority ) {
		$this->db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$this->owner = $authority->getUser()->getId();
	}

	private function commit(): void {
		MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	}

	private function identity( int $root ): array {
		return [ 'rplb_user' => $this->owner, 'rplb_root' => $root ];
	}

	private function checkRoot( int $root ): Title {
		$t = Title::newFromID( $root );
		if ( !$this->owner || !$t || !$this->authority->authorizeRead( 'read', $t ) ||
			!$this->authority->probablyCan( 'refreshpagelinks', $t ) ||
			!$this->authority->isAllowedAll( 'purge', 'linkpurge' ) ) {
			throw new BatchError( 'refreshpagelinks-denied' );
		}
		return $t;
	}

	private function writable(): void {
		if ( MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly() ) {
			throw new BatchError( 'refreshpagelinks-readonly' );
		}
	}

	private function row( int $root, bool $lock = false ): ?object {
		$q = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'rpl_batch' )
			->where( $this->identity( $root ) )->caller( __METHOD__ );
		if ( $lock ) { $q->forUpdate(); }
		return $q->fetchRow() ?: null;
	}

	private function required( int $root, string $id ): object {
		$row = $this->row( $root );
		if ( !$row || !hash_equals( $row->rplb_id, $id ) ) {
			throw new BatchError( 'refreshpagelinks-batch-conflict' );
		}
		return $row;
	}

	public static function hashPlan( array $plan ): string {
		// Native PHP plan, not ApiResult metadata. Every page identity and scope
		// is bound to the exact preview, including the complete/partial choice.
		return hash( 'sha256', self::json( [ $plan['scope'], $plan['complete'], $plan['pages'] ] ) );
	}

	private static function json( array $value ): string {
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	}

	private static function plan( object $row ): array {
		return json_decode( $row->rplb_plan, true, 512, JSON_THROW_ON_ERROR );
	}

	private function cas( object $row, array $set, array $where = [] ): bool {
		$this->db->newUpdateQueryBuilder()->update( 'rpl_batch' )
			->set( $set + [ 'rplb_updated' => time() ] )
			->where( $this->identity( (int)$row->rplb_root ) + [ 'rplb_id' => $row->rplb_id ] + $where )
			->caller( __METHOD__ )->execute();
		return $this->db->affectedRows() === 1;
	}

	private function view( object $row ): array {
		$plan = self::plan( $row );
		$counts = [ 'confirmed' => 0, 'pending' => 0, 'changed' => 0, 'failed' => 0, 'unknown' => 0 ];
		$rows = $this->db->newSelectQueryBuilder()->select( [ 'rplr_status', 'n' => 'COUNT(*)' ] )
			->from( 'rpl_batch_result' )->where( [ 'rplr_batch' => $row->rplb_id ] )
			->groupBy( 'rplr_status' )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $r ) { $counts[$r->rplr_status] = (int)$r->n; }
		$inflight = (int)$row->rplb_inflight;
		return [
			'id' => $row->rplb_id, 'state' => $row->rplb_state, 'scope' => $plan['scope'],
			'complete' => $plan['complete'], 'total' => count( $plan['pages'] ),
			'next' => (int)$row->rplb_next, 'inflight' => $inflight, 'counts' => $counts,
			'updated' => (int)$row->rplb_updated,
			'stale' => $row->rplb_state === 'running' && time() - (int)$row->rplb_updated >= self::STALE_SECONDS,
			'rootDeferred' => $plan['complete'] && (int)$row->rplb_next < count( $plan['pages'] )
		];
	}

	public function status( int $root ): array {
		$this->checkRoot( $root );
		$row = $this->row( $root );
		return $row ? $this->view( $row ) : [ 'state' => 'none' ];
	}

	public function create( int $root, int $rev, string $scope, bool $partial, string $hash, int $limit = BatchPlan::DEFAULT_PAGES ): array {
		$t = $this->checkRoot( $root );
		$this->writable();
		$status = BatchPlan::build( $this->authority, $t, $root, $rev, $scope, $partial, $limit );
		if ( !$status->isOK() ) { throw new BatchError( 'refreshpagelinks-plan-unavailable' ); }
		$plan = $status->getValue();
		if ( !$plan['pages'] || !hash_equals( self::hashPlan( $plan ), $hash ) ) {
			throw new BatchError( 'refreshpagelinks-batch-preview-changed' );
		}
		$id = bin2hex( random_bytes( 16 ) );
		$values = [ 'rplb_id' => $id, 'rplb_plan' => self::json( $plan ), 'rplb_state' => 'ready',
			'rplb_next' => 0, 'rplb_inflight' => -1, 'rplb_token' => '', 'rplb_updated' => time() ];
		// Insert-if-absent handles concurrent initial starts. Only terminal
		// attempts may be replaced; an active/paused run cannot be overwritten.
		$this->db->startAtomic( __METHOD__ );
		$row = $this->row( $root, true );
		if ( !$row ) {
			$this->db->newInsertQueryBuilder()->insertInto( 'rpl_batch' )->ignore()
				->row( $this->identity( $root ) + $values )->caller( __METHOD__ )->execute();
			$ok = $this->db->affectedRows() === 1;
		} elseif ( in_array( $row->rplb_state, [ 'done', 'closed' ], true ) ) {
			$ok = $this->cas( $row, $values, [ 'rplb_state' => $row->rplb_state ] );
			if ( $ok ) {
				$this->db->newDeleteQueryBuilder()->deleteFrom( 'rpl_batch_result' )
					->where( [ 'rplr_batch' => $row->rplb_id ] )->caller( __METHOD__ )->execute();
			}
		} else { $ok = false; }
		$this->db->endAtomic( __METHOD__ );
		$this->commit();
		if ( !$ok ) { throw new BatchError( 'refreshpagelinks-batch-conflict' ); }
		return $this->status( $root );
	}

	public function control( int $root, string $id, string $operation ): array {
		$this->checkRoot( $root );
		$this->writable();
		$row = $this->required( $root, $id );
		$state = $row->rplb_state;
		$stale = $state === 'running' && time() - (int)$row->rplb_updated >= self::STALE_SECONDS;
		$next = match ( $operation ) {
			'pause' => $state === 'ready' ? 'paused' : null,
			'resume' => $state === 'paused' || ( $stale && (int)$row->rplb_inflight === -1 ) ? 'ready' : null,
			'close' => in_array( $state, [ 'ready', 'paused', 'halted' ], true ) || $stale ? 'closed' : null,
			default => null
		};
		if ( $next === null || !$this->cas( $row, [ 'rplb_state' => $next, 'rplb_token' => '' ],
			[ 'rplb_state' => $state, 'rplb_token' => $row->rplb_token, 'rplb_next' => (int)$row->rplb_next,
				'rplb_inflight' => (int)$row->rplb_inflight, 'rplb_updated' => (int)$row->rplb_updated ] ) ) {
			throw new BatchError( 'refreshpagelinks-batch-conflict' );
		}
		$this->commit();
		return $this->status( $root );
	}

	public function run( int $root, string $id, int $expected ): array {
		$this->checkRoot( $root );
		$this->writable();
		$row = $this->required( $root, $id );
		$plan = self::plan( $row );
		$pages = $plan['pages'];
		$token = bin2hex( random_bytes( 16 ) );
		if ( $row->rplb_state !== 'ready' || (int)$row->rplb_next !== $expected ||
			!$this->cas( $row, [ 'rplb_state' => 'running', 'rplb_token' => $token, 'rplb_inflight' => -1 ],
				[ 'rplb_state' => 'ready', 'rplb_next' => $expected ] ) ) {
			throw new BatchError( 'refreshpagelinks-batch-conflict' );
		}
		$this->commit();
		$started = hrtime( true );
		$next = $expected;
		$guard = [ 'rplb_state' => 'running', 'rplb_token' => $token ];
		$state = 'ready';
		while ( $next < count( $pages ) ) {
			$page = $pages[$next];
			// A partial selection has no root. A complete selection may only
			// refresh its root when every previous result is confirmed.
			if ( $plan['complete'] && $next === count( $pages ) - 1 ) {
				$notConfirmed = $this->db->newSelectQueryBuilder()->select( 'rplr_index' )->from( 'rpl_batch_result' )
					->where( [ 'rplr_batch' => $id, $this->db->expr( 'rplr_status', '!=', 'confirmed' ) ] )
					->limit( 1 )->caller( __METHOD__ )->fetchField();
				if ( $notConfirmed !== false ) { $state = 'halted'; break; }
			}
			// Checkpoint the claim BEFORE calling the native writer; a server
			// crash cannot silently replay that page.
			if ( !$this->cas( $row, [ 'rplb_inflight' => $next ], $guard +
				[ 'rplb_next' => $next, 'rplb_inflight' => -1 ] ) ) {
				throw new BatchError( 'refreshpagelinks-batch-conflict' );
			}
			$this->commit();
			$this->writable();
			$title = Title::newFromText( $page['title'] );
			$result = [ 'status' => 'unknown' ];
			$startPage = hrtime( true );
			try {
				$status = $title ? Refresher::run( $this->authority, $title, $page['pageid'], $page['revid'] ) : null;
				if ( $status && $status->isOK() ) { $result = $status->getValue(); }
				elseif ( $title && Refresher::state( $title ) !== [ $page['pageid'], $page['revid'] ] ) {
					$result = [ 'status' => 'changed' ];
				} else {
					$result = [ 'status' => 'failed' ];
				}
			} catch ( \Throwable $e ) {
				// Do not consume a claim when a database failure leaves
				// durability uncertain. A later status shows the in-flight item.
				\MediaWiki\Logger\LoggerFactory::getInstance( 'RefreshPageLinks' )->error(
					'Browser batch {id} interrupted at index {index}: {exception}',
					[ 'id' => $id, 'index' => $next, 'exception' => $e ] );
				throw $e;
			}
			$result['elapsedMs'] = (int)( ( hrtime( true ) - $startPage ) / 1000000 );
			// The RPL function has already committed native derived data.
			// Persist outcome and next index together or neither.
			$this->db->startAtomic( __METHOD__ );
			if ( !$this->cas( $row, [ 'rplb_next' => $next + 1, 'rplb_inflight' => -1 ],
				$guard + [ 'rplb_next' => $next, 'rplb_inflight' => $next ] ) ) {
				$this->db->cancelAtomic( __METHOD__ );
				throw new BatchError( 'refreshpagelinks-batch-conflict' );
			}
			$this->db->newInsertQueryBuilder()->insertInto( 'rpl_batch_result' )->row( [
				'rplr_batch' => $id, 'rplr_index' => $next, 'rplr_status' => $result['status'],
				'rplr_result' => self::json( $result )
			] )->caller( __METHOD__ )->execute();
			$this->db->endAtomic( __METHOD__ );
			$this->commit();
			$next++;
			if ( !in_array( $result['status'], [ 'confirmed', 'pending' ], true ) ) { $state = 'halted'; break; }
			if ( $next - $expected >= self::PACKAGE_MAX || hrtime( true ) - $started >= self::PACKAGE_NS ) { break; }
		}
		if ( $next === count( $pages ) && $state !== 'halted' ) { $state = 'done'; }
		if ( !$this->cas( $row, [ 'rplb_state' => $state, 'rplb_token' => '' ],
			$guard + [ 'rplb_next' => $next, 'rplb_inflight' => -1 ] ) ) {
			throw new BatchError( 'refreshpagelinks-batch-conflict' );
		}
		$this->commit();
		return $this->status( $root );
	}

	public function report( int $root, string $id, int $offset ): array {
		$this->checkRoot( $root );
		$row = $this->required( $root, $id );
		$pages = self::plan( $row )['pages'];
		$items = [];
		$rows = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'rpl_batch_result' )
			->where( [ 'rplr_batch' => $id, $this->db->expr( 'rplr_index', '>=', $offset ) ] )
			->orderBy( 'rplr_index' )->limit( 50 )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $r ) {
			$index = (int)$r->rplr_index;
			$page = $pages[$index];
			$t = Title::newFromText( $page['title'] );
			$readable = $t && $this->authority->authorizeRead( 'read', $t );
			$result = $readable ?
				json_decode( $r->rplr_result, true, 512, JSON_THROW_ON_ERROR ) : [ 'status' => 'unknown' ];
			// Avoid disclosing result details after a change of read rights.
			$items[] = [ 'index' => $index, 'title' => $readable ? $page['title'] : '',
				'result' => $result ];
		}
		$end = $items ? end( $items )['index'] + 1 : $offset;
		return [ 'items' => $items, 'nextOffset' => $end < (int)$row->rplb_next && $items ? $end : null ];
	}
}
