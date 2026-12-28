<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Deferred\LinksUpdate\CategoryLinksTable;
use MediaWiki\Extension\Class\AssignmentMembers;
use MediaWiki\Extension\Class\Hooks as ClassHooks;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

/** An authorized, bounded, read-only snapshot; each subsequent write is separately authorized. */
final class BatchPlan {
	public const DEFAULT_PAGES = 1000;
	public const MAX_PAGES = 1000;
	public const SELECTION_LIMITS = [ 100, 250, 500, 1000 ];
	public const MAX_MAINTENANCE_PAGES = 5000;

	public static function scopes( Title $title ): array {
		$scopes = [];
		$services = MediaWikiServices::getInstance();
		if ( $services->getNamespaceInfo()->hasSubpages( $title->getNamespace() ) ) {
			$scopes[] = 'subpages';
		}
		if ( $title->inNamespace( NS_CATEGORY ) ) {
			$scopes[] = 'category';
		}
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Class' ) &&
			class_exists( ClassHooks::class ) && class_exists( AssignmentMembers::class ) &&
			is_callable( [ ClassHooks::class, 'namespaceId' ] ) &&
			$title->inNamespace( ClassHooks::namespaceId() ) ) {
			$scopes[] = 'class';
		}
		return $scopes;
	}

	private static function entry( Title $title, Authority $authority, ?array $state = null ): ?array {
		if ( !$title->canExist() || $title->isExternal() ||
			!$authority->authorizeRead( 'read', $title ) ||
			!$authority->probablyCan( 'refreshpagelinks', $title ) ) {
			return null;
		}
		$state ??= Refresher::state( $title );
		if ( !$state || $state[1] < 1 ) {
			return null;
		}
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionById( $state[1], IDBAccessObject::READ_LATEST );
		if ( !$revision || $revision->getPageId() !== $state[0] ||
			!$revision->userCan( RevisionRecord::DELETED_TEXT, $authority ) ) {
			return null;
		}
		return [ 'title' => $title->getPrefixedText(), 'pageid' => $state[0], 'revid' => $state[1] ];
	}

	public static function build( Authority $authority, Title $root, int $id, int $rev, string $scope, bool $allowPartial = false, int $limit = self::DEFAULT_PAGES ): Status {
		if ( !in_array( $limit, self::SELECTION_LIMITS, true ) ) {
			return Status::newFatal( 'refreshpagelinks-selection-invalid' );
		}
		return self::buildSelection( $authority, $root, $id, $rev, $scope, $limit, $allowPartial );
	}

	/** Server-side maintenance integration. The browser API has its own explicit selection limit. */
	public static function buildForMaintenance(
		Authority $authority, Title $root, int $id, int $rev, string $scope, int $limit = self::MAX_MAINTENANCE_PAGES, bool $allowPartial = false
	): Status {
		if ( $limit < 1 || $limit > self::MAX_MAINTENANCE_PAGES ) {
			return Status::newFatal( 'refreshpagelinks-plan-limit', self::MAX_MAINTENANCE_PAGES );
		}
		return self::buildSelection( $authority, $root, $id, $rev, $scope, $limit, $allowPartial );
	}

	private static function buildSelection(
		Authority $authority, Title $root, int $id, int $rev, string $scope, int $limit, bool $allowPartial = false
	): Status {
		$services = MediaWikiServices::getInstance();
		if ( !$authority->isRegistered() || !$authority->isAllowedAll( 'purge', 'linkpurge' ) ||
			!$authority->authorizeRead( 'read', $root ) || !$authority->probablyCan( 'refreshpagelinks', $root ) ) {
			return Status::newFatal( 'refreshpagelinks-denied' );
		}
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			return Status::newFatal( 'refreshpagelinks-readonly' );
		}
		if ( Refresher::state( $root ) !== [ $id, $rev ] ) {
			return Status::newFatal( 'refreshpagelinks-stale' );
		}
		$rootEntry = self::entry( $root, $authority, [ $id, $rev ] );
		if ( !$rootEntry || ( $scope !== 'current' && !in_array( $scope, self::scopes( $root ), true ) ) ) {
			return Status::newFatal( 'refreshpagelinks-plan-unavailable' );
		}
		if ( $scope === 'current' ) {
			return Status::newGood( [ 'scope' => $scope, 'pages' => [ $rootEntry ], 'complete' => true ] );
		}
		$selected = [];
		if ( $scope === 'class' ) {
			// Optional Class 0.3.0 adapter; use its authority-aware direct member reader,
			// not its database layout, and respect its separate group cursors.
			$db = $services->getConnectionProvider()->getPrimaryDatabase();
			$reader = new AssignmentMembers( $db, $authority,
				$services->getCollationFactory()->getCategoryCollation(), ClassHooks::namespaceId() );
			foreach ( [ ClassHooks::namespaceId(), null, NS_FILE ] as $group ) {
				$cursor = 0;
				$seen = [];
				do {
					$page = $reader->getMembers( $root->getDBkey(), $group, $cursor );
					foreach ( $page['titles'] as $member ) {
						$entry = self::entry( $member, $authority );
						if ( !$entry ) {
							return Status::newFatal( 'refreshpagelinks-plan-unavailable' );
						}
						if ( $entry['pageid'] !== $id ) {
							$selected[$entry['pageid']] = $entry;
						}
						if ( count( $selected ) >= $limit ) {
							return self::overflow( $scope, $selected, $limit, $allowPartial );
						}
					}
					$cursor = (int)$page['next'];
					if ( $cursor && isset( $seen[$cursor] ) ) {
						return Status::newFatal( 'refreshpagelinks-plan-unavailable' );
					}
					$seen[$cursor] = true;
				} while ( $cursor > 0 );
			}
		} else {
			$db = $scope === 'category' ? $services->getConnectionProvider()
				->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN ) :
				$services->getConnectionProvider()->getPrimaryDatabase();
			$query = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest' ] )
				->from( 'page' )->where( [ $db->expr( 'page_id', '!=', $id ) ] )->caller( __METHOD__ );
			if ( $scope === 'category' ) {
				$query->join( 'categorylinks', null, 'page_id=cl_from' )
					->join( 'linktarget', null, 'lt_id=cl_target_id' )
					->andWhere( [ 'lt_namespace' => NS_CATEGORY, 'lt_title' => $root->getDBkey() ] );
			} else {
				$query->andWhere( [ 'page_namespace' => $root->getNamespace(),
					$db->expr( 'page_title', IExpression::LIKE, new LikeValue( $root->getDBkey() . '/', $db->anyString() ) ) ] );
			}
			$rows = $query->orderBy( 'page_id' )->limit( $limit )->fetchResultSet();
			$overflow = $rows->numRows() >= $limit;
			if ( $overflow && !$allowPartial ) {
				return self::overflow( $scope, [], $limit, false );
			}
			foreach ( $rows as $row ) {
				$title = Title::makeTitleSafe( (int)$row->page_namespace, $row->page_title );
				$entry = $title ? self::entry( $title, $authority, [ (int)$row->page_id, (int)$row->page_latest ] ) : null;
				if ( !$entry ) {
					return Status::newFatal( 'refreshpagelinks-plan-unavailable' );
				}
				$selected[$entry['pageid']] = $entry;
			}
			if ( $overflow ) {
				return self::overflow( $scope, $selected, $limit, $allowPartial );
			}
		}
		return Status::newGood( [ 'scope' => $scope,
			'pages' => [ ...self::ordered( $scope, $selected ), $rootEntry ], 'complete' => true ] );
	}

	private static function overflow( string $scope, array $selected, int $limit, bool $allowPartial ): Status {
		return Status::newGood( [ 'scope' => $scope, 'complete' => false, 'limitExceeded' => true,
			'limit' => $limit, 'pages' => $allowPartial ? self::ordered( $scope, $selected ) : [] ] );
	}

	private static function ordered( string $scope, array $selected ): array {
		$pages = array_values( $selected );
		if ( $scope === 'subpages' ) {
			// Descendants before their parents, then stable ID order.
			usort( $pages, static fn ( $a, $b ) =>
				( substr_count( $b['title'], '/' ) <=> substr_count( $a['title'], '/' ) )
				?: ( $a['pageid'] <=> $b['pageid'] ) );
		} else {
			usort( $pages, static fn ( $a, $b ) => $a['pageid'] <=> $b['pageid'] );
		}
		return $pages;
	}
}
