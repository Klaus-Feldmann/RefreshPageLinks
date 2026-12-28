( function () {
	'use strict';
	let busy = false;
	const msg = ( ...args ) => mw.msg( ...args );
	const statuses = [ 'confirmed', 'pending', 'changed', 'failed' ];
	function reloadLink() {
		return $( '<p>' ).append( $( '<a>' ).attr( 'href', mw.util.getUrl( mw.config.get( 'wgPageName' ) ) )
			.text( msg( 'refreshpagelinks-reload' ) ) );
	}
	function report( result, includeReload = true ) {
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
		if ( includeReload ) {
			$body.append( reloadLink() );
		}
		return $body;
	}
	function apiRequest( promise ) {
		// Preserve the MediaWiki API's two rejection arguments.
		return new Promise( ( resolve, reject ) => {
			promise.then( resolve, ( code, details ) => reject( { code, details } ) );
		} );
	}
	function identity( page ) {
		return {
			title: page.title,
			pageid: page.pageid,
			revid: page.revid,
			formatversion: 2,
			assert: 'user',
			assertuser: mw.config.get( 'wgUserName' )
		};
	}
	async function refresh( api, page ) {
		const data = await apiRequest( api.postWithToken( 'csrf', {
			action: 'refreshpagelinks', ...identity( page )
		} ) );
		const result = data.refreshpagelinks;
		if ( !result || !statuses.includes( result.status ) ) {
			throw { code: 'invalid-response' };
		}
		return result;
	}
	function alertOptions() {
		return {
			title: msg( 'refreshpagelinks' ), size: 'medium',
			actions: [ { action: 'accept', label: msg( 'refreshpagelinks-close' ), flags: 'primary' } ]
		};
	}
	function confirmOptions( label = 'refreshpagelinks-start' ) {
		return { title: msg( 'refreshpagelinks' ), size: 'medium', actions: [
			{ action: 'accept', label: msg( label ), flags: [ 'primary', 'progressive' ] },
			{ action: 'reject', label: msg( 'refreshpagelinks-cancel' ), flags: 'safe' }
		] };
	}
	async function selectScope( scopes ) {
		if ( !scopes.length ) {
			return { scope: 'current', limit: 1 };
		}
		const limits = mw.config.get( 'wgRefreshPageLinksSelectionLimits' );
		const initial = mw.config.get( 'wgRefreshPageLinksDefaultPages' );
		const $select = $( '<select>' );
		[ 'current', ...scopes ].forEach( ( scope ) => {
			$select.append( $( '<option>' ).attr( 'value', scope ).text( msg( 'refreshpagelinks-scope-' + scope ) ) );
		} );
		const $limit = $( '<select>' );
		limits.forEach( ( amount ) => $limit.append( $( '<option>' ).attr( 'value', String( amount ) )
			.text( String( amount ) ) ) );
		$limit.val( String( initial ) );
		const $limitRow = $( '<p>' ).append( $( '<label>' )
			.text( msg( 'refreshpagelinks-selection-limit' ) + ' ' ).append( $limit ) );
		const updateVisibility = () => {
			const relevant = $select.val() !== 'current';
			$limitRow.toggle( relevant );
			$limit.prop( 'disabled', !relevant );
		};
		$select.on( 'change', updateVisibility );
		updateVisibility();
		const $body = $( '<div>' ).append(
			$( '<label>' ).text( msg( 'refreshpagelinks-scope' ) + ' ' ).append( $select ), $limitRow
		);
		while ( await OO.ui.confirm( $body, confirmOptions() ) ) {
			const scope = $select.val();
			const limit = scope === 'current' ? 1 : Number( $limit.val() );
			if ( scope === 'current' || limits.includes( limit ) ) {
				return { scope, limit };
			}
			await OO.ui.alert( msg( 'refreshpagelinks-selection-invalid' ), alertOptions() );
		}
		return null;
	}
	function errorReport( api, error ) {
		const $body = $( '<div>' ).append( $( '<p>' ).text( msg( 'refreshpagelinks-request-failed' ) ) );
		if ( error && error.details ) {
			$body.append( api.getErrorMessage( error.details ) );
		}
		return $body;
	}
	function overflowNotice( plan, scope, limit ) {
		return plan && plan.scope === scope && plan.complete === false &&
			plan.limitExceeded === true && plan.limit === limit && Array.isArray( plan.pages ) && !plan.pages.length;
	}
	function validPlan( plan, root, scope, limit, partialApproved ) {
		if ( !plan || plan.scope !== scope || !Array.isArray( plan.pages ) ||
			!plan.pages.length || plan.pages.length > limit ) {
			return false;
		}
		const seen = new Set();
		for ( const page of plan.pages ) {
			if ( !page || typeof page.title !== 'string' || !Number.isInteger( page.pageid ) ||
				page.pageid <= 0 || !Number.isInteger( page.revid ) || page.revid <= 0 || seen.has( page.pageid ) ) {
				return false;
			}
			seen.add( page.pageid );
		}
		const last = plan.pages[ plan.pages.length - 1 ];
		if ( plan.complete === true ) {
			return last.pageid === root.pageid && last.revid === root.revid;
		}
		return partialApproved && plan.complete === false && plan.limitExceeded === true &&
			plan.limit === limit && plan.pages.length === limit && !seen.has( root.pageid );
	}
	async function batchCall( api, root, operation, args = {} ) {
		const data = await apiRequest( api.postWithToken( 'csrf', {
			action: 'refreshpagelinksbatch', operation, pageid: root.pageid,
			formatversion: 2, assert: 'user', assertuser: mw.config.get( 'wgUserName' ), ...args
		} ) );
		const value = data.refreshpagelinksbatch;
		if ( !value || typeof value !== 'object' ) { throw { code: 'invalid-batch-response' }; }
		return value;
	}
	function validBatch( batch ) {
		return batch && /^[0-9a-f]{32}$/.test( batch.id ) &&
			[ 'ready', 'running', 'paused', 'halted', 'done', 'closed' ].includes( batch.state ) &&
			Number.isInteger( batch.total ) && batch.total > 0 &&
			batch.total <= mw.config.get( 'wgRefreshPageLinksMaxPages' ) &&
			Number.isInteger( batch.next ) && batch.next >= 0 && batch.next <= batch.total &&
			batch.counts && typeof batch.counts === 'object';
	}
	async function batchReport( api, root, batch, error = null ) {
		const c = batch.counts;
		const $body = $( '<div>' ).append(
			$( '<p>' ).text( msg( 'refreshpagelinks-batch-state-' + batch.state ) ),
			$( '<p>' ).text( msg( 'refreshpagelinks-batch-summary',
				c.confirmed, c.pending, c.changed, c.failed, c.unknown ) )
		);
		if ( batch.next < batch.total ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-remaining', batch.total - batch.next ) ) );
		}
		if ( batch.inflight >= 0 ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-inflight', batch.inflight + 1 ) ) );
		}
		if ( batch.rootDeferred ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-root-deferred' ) ) );
		}
		if ( !batch.complete ) {
			$body.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-partial' ) ) );
		}
		if ( error ) { $body.append( errorReport( api, error ) ); }
		if ( batch.next > 0 ) {
			const $details = $( '<details>' ).append( $( '<summary>' ).text( msg( 'refreshpagelinks-batch-results' ) ) );
			const $items = $( '<div>' );
			const $more = $( '<button>' ).attr( 'type', 'button' ).text( msg( 'refreshpagelinks-batch-load-results' ) );
			let offset = 0, loading = false;
			$more.on( 'click', async () => {
				if ( loading || offset === null ) { return; }
				loading = true;
				$more.prop( 'disabled', true );
				try {
					const page = await batchCall( api, root, 'report', { batchid: batch.id, offset } );
					if ( !Array.isArray( page.items ) || ( page.nextOffset != null && page.nextOffset <= offset ) ) {
						throw { code: 'invalid-report' };
					}
					for ( const item of page.items ) {
						const $entry = $( '<details>' ).append( $( '<summary>' ).text(
							( item.title || msg( 'refreshpagelinks-batch-hidden' ) ) + ' — ' +
							msg( 'refreshpagelinks-' + ( item.result.status === 'unknown' ?
								'batch-request-error' : item.result.status ) )
						) );
						if ( item.result.status !== 'unknown' ) { $entry.append( report( item.result, false ) ); }
						if ( Number.isInteger( item.result.elapsedMs ) ) {
							$entry.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-duration', item.result.elapsedMs ) ) );
						}
						$items.append( $entry );
					}
					offset = page.nextOffset ?? null;
					if ( offset === null ) { $more.remove(); }
				} catch ( e ) { $items.append( errorReport( api, e ) ); }
				finally { loading = false; $more.prop( 'disabled', false ); }
			} );
			$body.append( $details.append( $items, $more ) );
		}
		return $body.append( reloadLink() );
	}
	async function runBatch( api, root, batch, $link, $progress ) {
		let stopped = false, error = null;
		const $stop = $( '<button>' ).attr( 'type', 'button' ).text( msg( 'refreshpagelinks-stop-package' ) );
		$stop.on( 'click', () => { stopped = true; $stop.prop( 'disabled', true ); } );
		$link.after( $stop );
		try {
			while ( batch.state === 'ready' && !stopped ) {
				$progress.text( ' — ' + msg( 'refreshpagelinks-progress', Math.min( batch.next + 1, batch.total ), batch.total ) );
				const next = await batchCall( api, root, 'run', { batchid: batch.id, expectednext: batch.next } );
				if ( !validBatch( next ) || next.id !== batch.id || next.next < batch.next ||
					( next.state === 'ready' && next.next === batch.next ) ) { throw { code: 'invalid-batch-progress' }; }
				batch = next;
			}
			if ( stopped && batch.state === 'ready' ) {
				batch = await batchCall( api, root, 'pause', { batchid: batch.id } );
			}
		} catch ( e ) {
			error = e;
			// A lost transport response is not a failed write. Inspect the
			// durable state once, but never automatically run another package.
			try {
				const observed = await batchCall( api, root, 'status' );
				if ( validBatch( observed ) && observed.id === batch.id ) { batch = observed; }
				else { throw { code: 'invalid-batch-state' }; }
			} catch ( ignored ) {
				return errorReport( api, e ).append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-reopen' ) ) );
			}
		} finally { $stop.remove(); }
		return batchReport( api, root, batch, error );
	}
	async function existingBatch( api, root, batch, $link, $progress ) {
		const $body = await batchReport( api, root, batch );
		if ( [ 'done', 'closed' ].includes( batch.state ) ) {
			// Preserve the final report after a lost response/reload. A replacement
			// is only made by confirming a newly generated concrete selection.
			return await OO.ui.confirm( $body, confirmOptions( 'refreshpagelinks-batch-new' ) );
		}
		const actions = [];
		if ( [ 'ready', 'paused' ].includes( batch.state ) || ( batch.stale && batch.inflight === -1 ) ) {
			actions.push( 'resume' );
		}
		if ( [ 'ready', 'paused', 'halted' ].includes( batch.state ) || batch.stale ) {
			actions.push( 'close' );
		}
		if ( !actions.length ) {
			await OO.ui.alert( $body.append( $( '<p>' ).text( msg( 'refreshpagelinks-batch-reopen' ) ) ), alertOptions() );
			return false;
		}
		const $select = $( '<select>' );
		actions.forEach( ( action ) => $select.append( $( '<option>' ).attr( 'value', action )
			.text( msg( 'refreshpagelinks-batch-action-' + action ) ) ) );
		$body.append( $( '<label>' ).text( msg( 'refreshpagelinks-batch-next-action' ) + ' ' ).append( $select ) );
		if ( !await OO.ui.confirm( $body, confirmOptions() ) ) { return false; }
		if ( $select.val() === 'close' ) {
			if ( await OO.ui.confirm( msg( 'refreshpagelinks-batch-close-confirm' ), confirmOptions( 'refreshpagelinks-batch-action-close' ) ) ) {
				const closed = await batchCall( api, root, 'close', { batchid: batch.id } );
				await OO.ui.alert( await batchReport( api, root, closed ), alertOptions() );
			}
			return false;
		}
		if ( batch.state !== 'ready' ) { batch = await batchCall( api, root, 'resume', { batchid: batch.id } ); }
		await OO.ui.alert( await runBatch( api, root, batch, $link, $progress ), alertOptions() );
		return false;
	}
	$( document ).on( 'click', '#t-refreshpagelinks a, a#t-refreshpagelinks', async function ( e ) {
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
		const $progress = $( '<span>' ).attr( 'role', 'status' );
		$link.append( $progress );
		const api = new mw.Api();
		try {
			const scopes = ( mw.config.get( 'wgRefreshPageLinksScopes' ) || [] ).filter(
				( scope ) => [ 'subpages', 'category', 'class' ].includes( scope )
			);
			const root = {
				title: mw.config.get( 'wgPageName' ),
				pageid: mw.config.get( 'wgArticleId' ),
				revid: mw.config.get( 'wgCurRevisionId' )
			};
			if ( scopes.length ) {
				const saved = await batchCall( api, root, 'status' );
				if ( saved.state !== 'none' ) {
					if ( !validBatch( saved ) ) { throw { code: 'invalid-batch-state' }; }
					if ( !await existingBatch( api, root, saved, $link, $progress ) ) { return; }
				}
			}
			const selection = await selectScope( scopes );
			if ( selection === null ) {
				return;
			}
			const { scope, limit } = selection;
			let $result;
			if ( scope === 'current' ) {
				$progress.text( ' — ' + msg( 'refreshpagelinks-working' ) );
				$result = report( await refresh( api, root ) );
			} else {
				$progress.text( ' — ' + msg( 'refreshpagelinks-batch-planning' ) );
				const params = { action: 'refreshpagelinksplan', scope, limit, ...identity( root ) };
				let data = await apiRequest( api.get( params ) );
				let plan = data.refreshpagelinksplan;
				let partialApproved = false;
				if ( overflowNotice( plan, scope, limit ) ) {
					if ( !await OO.ui.confirm( msg( 'refreshpagelinks-plan-overflow', limit ), confirmOptions() ) ) {
						return;
					}
					partialApproved = true;
					data = await apiRequest( api.get( { ...params, allowpartial: true } ) );
					plan = data.refreshpagelinksplan;
				}
				if ( !validPlan( plan, root, scope, limit, partialApproved ) ) {
					throw { code: 'invalid-plan' };
				}
				const $list = $( '<ol>' );
				plan.pages.forEach( ( page ) => $list.append( $( '<li>' ).text( page.title ) ) );
				const $preview = $( '<div>' ).append(
					$( '<p>' ).text( plan.complete ? msg( 'refreshpagelinks-plan-confirm', plan.pages.length - 1 ) :
						msg( 'refreshpagelinks-plan-confirm-partial', plan.pages.length ) ),
					$( '<details>' ).append( $( '<summary>' ).text( msg( 'refreshpagelinks-batch-detail' ) ), $list )
				);
				if ( !await OO.ui.confirm( $preview, confirmOptions( 'refreshpagelinks-execute' ) ) ) {
					return;
				}
				if ( typeof plan.planhash !== 'string' || !/^[0-9a-f]{64}$/.test( plan.planhash ) ) {
					throw { code: 'invalid-plan-hash' };
				}
				const batch = await batchCall( api, root, 'create', { revid: root.revid, scope,
					allowpartial: partialApproved, limit, planhash: plan.planhash } );
				if ( !validBatch( batch ) || batch.state !== 'ready' || batch.next !== 0 ||
					batch.total !== plan.pages.length || batch.complete !== plan.complete ) {
					throw { code: 'invalid-batch-state' };
				}
				$result = await runBatch( api, root, batch, $link, $progress );
			}
			$progress.remove();
			await OO.ui.alert( $result, alertOptions() );
		} catch ( error ) {
			$progress.remove();
			await OO.ui.alert( errorReport( api, error ), alertOptions() );
		} finally {
			$progress.remove();
			busy = false;
			$link.removeAttr( 'aria-disabled' );
		}
	} );
}() );
