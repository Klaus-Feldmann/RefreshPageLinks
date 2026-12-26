( function () {
	'use strict';
	let busy = false;
	const msg = ( ...args ) => mw.msg( ...args );
	function report( result ) {
		const $body = $( '<div>' ).append( $( '<p>' ).text( msg( 'refreshpagelinks-' + result.status ) ) );
		const categories = result.categories;
		if ( categories && typeof categories === 'object' ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-count', categories.before, categories.after ) ) );
			[ 'added', 'removed' ].forEach( ( key ) => {
				const names = Array.isArray( categories[ key ] ) ? categories[ key ] : [];
				$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-' + key, categories[ key + 'Count' ] ) ) );
				const $list = $( '<ul>' );
				names.forEach( ( name ) => {
					$list.append( $( '<li>' ).text( name ) );
				} );
				$body.append( $list );
			} );
			if ( categories.addedCount > ( categories.added || [] ).length ||
				categories.removedCount > ( categories.removed || [] ).length ) {
				$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-limit' ) ) );
			}
		} else if ( result.status === 'confirmed' || result.status === 'pending' ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-limit' ) ) );
		}
		$body.append( $( '<p>' ).append( $( '<a>' ).attr( 'href', mw.util.getUrl( mw.config.get( 'wgPageName' ) ) )
			.text( msg( 'refreshpagelinks-reload' ) ) ) );
		return $body;
	}
	$( document ).on( 'click', '#t-refreshpagelinks a, a#t-refreshpagelinks', function ( e ) {
		if ( e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) {
			return;
		}
		e.preventDefault();
		if ( busy ) {
			return;
		}
		busy = true;
		const $link = $( this );
		$link.attr( 'aria-disabled', 'true' );
		const $progress = $( '<span>' ).attr( 'role', 'status' ).text( ' — ' + msg( 'refreshpagelinks-working' ) );
		$link.append( $progress );
		const show = ( $content ) => {
			$progress.remove();
			OO.ui.alert( $content, {
				title: msg( 'refreshpagelinks' ), size: 'medium',
				actions: [ { action: 'accept', label: msg( 'refreshpagelinks-close' ), flags: 'primary' } ]
			} ).always( () => {
				busy = false;
				$link.removeAttr( 'aria-disabled' );
			} );
		};
		const api = new mw.Api();
		api.postWithToken( 'csrf', {
			action: 'refreshpagelinks',
			title: mw.config.get( 'wgPageName' ),
			pageid: mw.config.get( 'wgArticleId' ),
			revid: mw.config.get( 'wgCurRevisionId' ),
			formatversion: 2,
			assert: 'user',
			assertuser: mw.config.get( 'wgUserName' )
		} ).then( ( data ) => {
			if ( !data.refreshpagelinks ) {
				show( $( '<p>' ).text( msg( 'refreshpagelinks-request-failed' ) ) );
				return;
			}
			show( report( data.refreshpagelinks ) );
		}, ( code, details ) => {
			show( $( '<div>' ).append( $( '<p>' ).text( msg( 'refreshpagelinks-request-failed' ) ),
				api.getErrorMessage( details ) ) );
		} );
	} );
}() );
