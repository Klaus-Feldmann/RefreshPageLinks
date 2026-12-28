<?php
declare( strict_types=1 );

use AEWI\RefreshPageLinks\Refresher;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Title\Title;

final class RefreshPageLinksMaintenance extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Refresh derived page links with the verified RPL processing path, without edits.' );
		$this->requireExtension( 'RefreshPageLinks' );
		$this->addOption( 'namespace', 'Numeric namespace ID; restrict processing to pages in this namespace.', false, true );
		$this->addOption( 'category', 'Category name, with or without the local category namespace prefix.', false, true );
		$this->addOption( 'recursive', 'Include members of descendant categories (requires --category).' );
		$this->addOption( 'start', 'Inclusive first page ID, default 1.', false, true );
		$this->addOption( 'limit', 'Maximum number of selected pages.', false, true );
		$this->addOption( 'dry-run', 'Only list/count selected pages; do not refresh them.' );
		$this->addOption( 'verbose', 'List each page, result, and category differences.', false, false, 'v' );
	}

	private function number( string $name, int $minimum, ?int $default = null ): ?int {
		if ( !$this->hasOption( $name ) ) {
			return $default;
		}
		$value = filter_var( $this->getOption( $name ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => $minimum ]
		] );
		if ( $value === false ) {
			$this->fatalError( "Invalid --$name; expected an integer >= $minimum." );
		}
		return $value;
	}

	/** Snapshot selected IDs before any refresh changes the categorylinks table. */
	private function selectPages( ?int $namespace, ?Title $category, bool $recursive, int $start, ?int $limit ): array {
		$db = $this->getServiceContainer()->getConnectionProvider()->getPrimaryDatabase();
		$base = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest' ] )
			->from( 'page' )->where( [ $db->expr( 'page_id', '>=', $start ) ] )->caller( __METHOD__ );
		if ( $namespace !== null ) {
			$base->andWhere( [ 'page_namespace' => $namespace ] );
		}
		$selected = [];
		$read = static function ( $builder, ?int $max = null ) use ( $db, &$selected ) {
			$last = 0;
			$count = 0;
			do {
				$size = $max === null ? 500 : min( 500, $max - $count );
				if ( $size <= 0 ) {
					break;
				}
				$rows = ( clone $builder )->andWhere( [ $db->expr( 'page_id', '>', $last ) ] )
					->orderBy( 'page_id' )->limit( $size )->fetchResultSet();
				foreach ( $rows as $row ) {
					$last = (int)$row->page_id;
					$selected[$last] = [ (int)$row->page_namespace, (string)$row->page_title, (int)$row->page_latest ];
					$count++;
				}
			} while ( $rows->numRows() === $size );
		};
		if ( $category === null ) {
			$read( $base, $limit );
		} else {
			$queue = [ $category->getDBkey() ];
			$visited = [];
			for ( $i = 0; $i < count( $queue ); $i++ ) {
				$key = $queue[$i];
				if ( isset( $visited[$key] ) ) {
					continue;
				}
				$visited[$key] = true;
				$members = ( clone $base )->join( 'categorylinks', null, 'page_id=cl_from' )
					->join( 'linktarget', null, 'lt_id=cl_target_id' )
					->andWhere( [ 'lt_namespace' => NS_CATEGORY, 'lt_title' => $key ] );
				$read( $members );
				if ( $recursive ) {
					// Traversal is independent of namespace, start and limit filters; cycles are harmless.
					$children = $db->newSelectQueryBuilder()->select( 'page_title' )->from( 'page' )
						->join( 'categorylinks', null, 'page_id=cl_from' )
						->join( 'linktarget', null, 'lt_id=cl_target_id' )
						->where( [ 'page_namespace' => NS_CATEGORY, 'lt_namespace' => NS_CATEGORY, 'lt_title' => $key ] )
						->caller( __METHOD__ )->fetchFieldValues();
					foreach ( $children as $child ) {
						if ( !isset( $visited[$child] ) ) {
							$queue[] = $child;
						}
					}
				}
			}
			ksort( $selected, SORT_NUMERIC );
			if ( $limit !== null ) {
				$selected = array_slice( $selected, 0, $limit, true );
			}
		}
		return $selected;
	}

	public function execute() {
		$namespace = $this->number( 'namespace', 0 );
		$start = $this->number( 'start', 1, 1 );
		$limit = $this->number( 'limit', 1 );
		$recursive = $this->hasOption( 'recursive' );
		$dry = $this->hasOption( 'dry-run' );
		$verbose = $this->hasOption( 'verbose' );
		$services = $this->getServiceContainer();
		if ( $namespace !== null && !$services->getNamespaceInfo()->exists( $namespace ) ) {
			$this->fatalError( "Unknown namespace ID: $namespace." );
		}
		$category = null;
		if ( $this->hasOption( 'category' ) ) {
			$category = Title::newFromText( (string)$this->getOption( 'category' ), NS_CATEGORY );
			if ( !$category || $category->getNamespace() !== NS_CATEGORY || $category->isExternal() ||
				$category->getFragment() !== '' ) {
				$this->fatalError( 'Invalid category name.' );
			}
		}
		if ( $recursive && $category === null ) {
			$this->fatalError( '--recursive requires --category.' );
		}
		if ( $namespace === null && $category === null ) {
			$this->fatalError( 'Specify --namespace or --category; an unbounded whole-wiki run is not supported.' );
		}
		if ( !$dry && $services->getReadOnlyMode()->isReadOnly() ) {
			$this->fatalError( 'Wiki is read-only.' );
		}
		$selected = $this->selectPages( $namespace, $category, $recursive, $start, $limit );
		$this->output( 'Selected pages: ' . count( $selected ) . ( $dry ? " (dry run)\n" : "\n" ) );
		$counts = [ 'confirmed' => 0, 'pending' => 0, 'changed' => 0, 'failed' => 0, 'skipped' => 0 ];
		$added = $removed = $observedDiffs = 0;
		$last = null;
		$processed = 0;
		foreach ( $selected as $id => [ $ns, $key, $rev ] ) {
			$title = Title::makeTitleSafe( $ns, $key );
			$label = $title ? $title->getPrefixedText() : "$ns:$key";
			if ( $dry ) {
				if ( $verbose ) {
					$this->output( "$id\t$label\t(revision $rev)\n" );
				}
				continue;
			}
			// Stop rather than continue through a read-only transition or an unexpected infrastructure error.
			if ( $services->getReadOnlyMode()->isReadOnly() ) {
				$this->fatalError( "Wiki became read-only; resume at page ID $id when writable." );
			}
			try {
				$result = $title ? Refresher::runMaintenance( $title, $id, $rev ) : null;
				$value = $result && $result->isOK() ? $result->getValue() : null;
			} catch ( Throwable $e ) {
				$this->fatalError( "Unexpected failure at page ID $id: " . $e->getMessage() .
					'. Inspect the page and logs before resuming.' );
			}
			$status = $value['status'] ?? ( $result && !$result->isOK() ? 'skipped' : 'failed' );
			$counts[$status]++;
			$diff = $value['categories'] ?? null;
			if ( $diff !== null ) {
				$observedDiffs++;
				$added += $diff['addedCount'];
				$removed += $diff['removedCount'];
			}
			$last = $id;
			$processed++;
			if ( $verbose || $status !== 'confirmed' ) {
				$this->output( "$id\t$label\t$status" .
					( $diff !== null ? " (categories +{$diff['addedCount']} -{$diff['removedCount']})" : ' (no category snapshot)' ) . "\n" );
				if ( $verbose && $diff !== null ) {
					foreach ( $diff['added'] as $name ) {
						$this->output( "  + $name\n" );
					}
					foreach ( $diff['removed'] as $name ) {
						$this->output( "  - $name\n" );
					}
					if ( $diff['addedCount'] > count( $diff['added'] ) || $diff['removedCount'] > count( $diff['removed'] ) ) {
						$this->output( "  (category name list truncated)\n" );
					}
				}
			}
			if ( !$verbose && $processed % 100 === 0 ) {
				$this->output( "Processed $processed; last page ID $id\n" );
			}
		}
		if ( $dry ) {
			return true;
		}
		$this->output( 'Results: ' . json_encode( $counts ) . "\n" );
		$this->output( "Observed category differences ($observedDiffs pages): +$added -$removed\n" );
		if ( $last !== null ) {
			$this->output( "Last processed page ID: $last; next selection: --start " . ( $last + 1 ) . "\n" );
		}
		$this->output( "Pending, changed, skipped and failed pages require inspection; no automatic retries.\n" );
		return $counts['confirmed'] === count( $selected );
	}
}

return RefreshPageLinksMaintenance::class;
