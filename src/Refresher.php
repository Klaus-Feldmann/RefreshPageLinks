<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\LinksUpdate\CategoryLinksTable;
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Deferred\LinksUpdate\LinksDeletionUpdate;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use Wikimedia\Rdbms\IDBAccessObject;

final class Refresher {
	private const CAUSE = 'refresh-page-links';
	private const CATEGORY_LIMIT = 5000;
	private static ?array $observation = null;

	public static function onLinksUpdateComplete( LinksUpdate $update, mixed $ticket ): void {
		if ( self::$observation === null || $update instanceof LinksDeletionUpdate || $update->isRecursive() ) {
			return;
		}
		[ $id, $rev, $agent ] = self::$observation;
		if ( $update->getPageId() == $id && $update->getRevisionRecord()?->getId() === $rev &&
			$update->getCauseAction() === self::CAUSE && $update->getCauseAgent() === $agent ) {
			self::$observation[3] = true;
		}
	}

	public static function state( Title $title ): ?array {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest' ] )->from( 'page' )
			->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )->fetchRow();
		return $row ? [ (int)$row->page_id, (int)$row->page_latest ] : null;
	}

	private static function categories( int $id ): ?array {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN );
		$keys = $db->newSelectQueryBuilder()->select( 'lt_title' )->from( 'categorylinks' )
			->join( 'linktarget', null, 'lt_id=cl_target_id' )
			->where( [ 'cl_from' => $id, 'lt_namespace' => NS_CATEGORY ] )
			->orderBy( 'lt_title' )->limit( self::CATEGORY_LIMIT + 1 )->caller( __METHOD__ )->fetchFieldValues();
		return count( $keys ) > self::CATEGORY_LIMIT ? null :
			array_map( static fn ( $key ) => Title::makeTitle( NS_CATEGORY, $key )->getPrefixedText(), $keys );
	}

	public static function diff( ?array $before, ?array $after ): ?array {
		if ( $before === null || $after === null ) {
			return null;
		}
		$added = array_values( array_diff( $after, $before ) );
		$removed = array_values( array_diff( $before, $after ) );
		return [
			'before' => count( $before ), 'after' => count( $after ),
			'addedCount' => count( $added ), 'removedCount' => count( $removed ),
			'added' => array_slice( $added, 0, 100 ), 'removed' => array_slice( $removed, 0, 100 )
		];
	}

	/** One current page, one nonrecursive request, no content edits. */
	public static function run( Authority $authority, Title $title, int $id, int $rev ): Status {
		$services = MediaWikiServices::getInstance();
		if ( !$authority->isRegistered() || !$title->canExist() || $title->isExternal() ||
			!$authority->authorizeRead( 'read', $title ) ||
			!$authority->authorizeWrite( 'refreshpagelinks', $title ) ||
			!$authority->authorizeAction( 'purge' ) || !$authority->authorizeAction( 'linkpurge' ) ) {
			return Status::newFatal( 'refreshpagelinks-denied' );
		}
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			return Status::newFatal( 'refreshpagelinks-readonly' );
		}
		if ( self::state( $title ) !== [ $id, $rev ] ) {
			return Status::newFatal( 'refreshpagelinks-stale' );
		}
		$revision = $services->getRevisionLookup()->getRevisionById( $rev, IDBAccessObject::READ_LATEST );
		if ( !$revision || $revision->getPageId() !== $id || !$revision->userCan( RevisionRecord::DELETED_TEXT, $authority ) ) {
			return Status::newFatal( 'refreshpagelinks-denied' );
		}
		return self::refresh( $title, $id, $rev, $authority->getUser()->getName(), $authority->getUser() );
	}

	/** Administrative CLI only; no web permission or rate-limit bypass is exposed. */
	public static function runMaintenance( Title $title, int $id, int $rev ): Status {
		if ( PHP_SAPI !== 'cli' || !defined( 'MW_ENTRY_POINT' ) || MW_ENTRY_POINT !== 'cli' ||
			!$title->canExist() || $title->isExternal() ) {
			return Status::newFatal( 'refreshpagelinks-denied' );
		}
		$services = MediaWikiServices::getInstance();
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			return Status::newFatal( 'refreshpagelinks-readonly' );
		}
		if ( self::state( $title ) !== [ $id, $rev ] ) {
			return Status::newFatal( 'refreshpagelinks-stale' );
		}
		$revision = $services->getRevisionLookup()->getRevisionById( $rev, IDBAccessObject::READ_LATEST );
		if ( !$revision || $revision->getPageId() !== $id || $revision->isDeleted( RevisionRecord::DELETED_TEXT ) ) {
			return Status::newFatal( 'refreshpagelinks-denied' );
		}
		return self::refresh( $title, $id, $rev, 'RefreshPageLinks maintenance', null );
	}

	private static function refresh(
		Title $title, int $id, int $rev, string $agent, ?UserIdentity $user
	): Status {
		$services = MediaWikiServices::getInstance();
		$lb = $services->getDBLoadBalancerFactory();
		$before = self::categories( $id );
		$lb->commitPrimaryChanges( __METHOD__ );
		if ( self::state( $title ) !== [ $id, $rev ] ) {
			return Status::newFatal( 'refreshpagelinks-stale' );
		}
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		$now = wfTimestampNow();
		self::$observation = [ $id, $rev, $agent, false ];
		try {
			// Same native calls and freshness as action=purge&forcelinkupdate=1.
			if ( !$page->doPurge() ) {
				return Status::newGood( [ 'status' => 'failed' ] );
			}
			$page->updateParserCache( [ 'causeAction' => self::CAUSE, 'causeAgent' => $agent ] );
			$options = [
				'recursive' => false, 'causeAction' => self::CAUSE, 'causeAgent' => $agent,
				'defer' => DeferredUpdates::PRESEND, 'freshness' => $now
			];
			if ( $user !== null ) {
				$options['triggeringUser'] = $user;
			}
			$page->doSecondaryDataUpdates( $options );
			$lb->commitPrimaryChanges( __METHOD__ );
			DeferredUpdates::doUpdates();
			$lb->commitPrimaryChanges( __METHOD__ );
			if ( self::state( $title ) !== [ $id, $rev ] ) {
				return Status::newGood( [ 'status' => 'changed' ] );
			}
			return Status::newGood( [
				'status' => self::$observation[3] ? 'confirmed' : 'pending',
				'categories' => self::diff( $before, self::categories( $id ) )
			] );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'RefreshPageLinks' )->error(
				'Link refresh could not be verified for page {page}: {exception}', [ 'page' => $id, 'exception' => $e ]
			);
			return Status::newGood( [ 'status' => 'failed' ] );
		} finally {
			self::$observation = null;
		}
	}
}
