<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Context\IContextSource;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\MediaWikiServices;

final class Hooks {
	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$type = $updater->getDB()->getType();
		if ( !in_array( $type, [ 'mysql', 'sqlite', 'postgres' ], true ) ) {
			throw new \RuntimeException( 'Unsupported RefreshPageLinks database type: ' . $type );
		}
		foreach ( [ 'rpl_batch', 'rpl_batch_result' ] as $table ) {
			$updater->addExtensionTable( $table, dirname( __DIR__ ) . "/sql/$type/$table.sql" );
		}
	}

	private static function available( IContextSource $context ): bool {
		$title = $context->getTitle();
		$authority = $context->getAuthority();
		return $context->getActionName() === 'view' &&
			$title && $title->canExist() && $title->exists() &&
			!$title->isExternal() && !$context->getRequest()->getVal( 'oldid' ) &&
			!$context->getRequest()->getVal( 'diff' ) &&
			$authority->isRegistered() && $authority->probablyCan( 'refreshpagelinks', $title ) &&
			$authority->isAllowedAll( 'purge', 'linkpurge' ) &&
			!MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly();
	}

	public static function onSidebarBeforeOutput( $skin, &$sidebar ): void {
		if ( self::available( $skin ) ) {
			$sidebar['TOOLBOX']['refreshpagelinks'] = [
				'id' => 't-refreshpagelinks',
				'text' => $skin->msg( 'refreshpagelinks-toolbox' )->text(),
				'href' => $skin->getTitle()->getLocalURL( [ 'action' => 'refreshpagelinks' ] ),
				'rel' => 'nofollow'
			];
		}
	}

	public static function onBeforePageDisplay( $out, $skin ): void {
		if ( self::available( $skin ) ) {
			$out->addJsConfigVars( 'wgRefreshPageLinksScopes', BatchPlan::scopes( $skin->getTitle() ) );
			$out->addJsConfigVars( 'wgRefreshPageLinksMaxPages', BatchPlan::MAX_PAGES );
			$out->addJsConfigVars( 'wgRefreshPageLinksDefaultPages', BatchPlan::DEFAULT_PAGES );
			$out->addJsConfigVars( 'wgRefreshPageLinksSelectionLimits', BatchPlan::SELECTION_LIMITS );
			$out->addModules( 'ext.refreshpagelinks' );
		}
	}
}
