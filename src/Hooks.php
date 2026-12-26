<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Context\IContextSource;
use MediaWiki\MediaWikiServices;

final class Hooks {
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
			$out->addModules( 'ext.refreshpagelinks' );
		}
	}
}
