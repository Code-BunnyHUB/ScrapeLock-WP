/* ScrapeLock Sites (3.14.0): each site is refreshed with its own request, so a slow site holds up only its row. */
( function () {
	'use strict';
	if ( typeof window.pncpHub === 'undefined' ) {
		return;
	}
	var cfg = window.pncpHub;

	function refresh( id ) {
		var row = document.querySelector( 'tr[data-site="' + id + '"]' );
		if ( ! row ) {
			return Promise.resolve();
		}
		row.classList.add( 'pncp-hub-busy' );
		var btn = row.querySelector( '.pncp-hub-refresh' );
		if ( btn ) {
			btn.disabled = true;
			btn.textContent = cfg.i18n.refreshing;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'pncp_hub_refresh' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'site', id );
		var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
		var timer = ctrl ? setTimeout( function () { ctrl.abort(); }, 20000 ) : null;
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, signal: ctrl ? ctrl.signal : undefined } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( 'refresh' );
				}
				var tmp = document.createElement( 'tbody' );
				tmp.innerHTML = json.data.row;
				if ( tmp.firstElementChild ) {
					row.replaceWith( tmp.firstElementChild );
				}
				var totals = document.getElementById( 'pncp-hub-totals' );
				if ( totals && json.data.totals ) {
					var t = document.createElement( 'div' );
					t.innerHTML = json.data.totals;
					if ( t.firstElementChild ) {
						totals.replaceWith( t.firstElementChild );
					}
				}
			} )
			.catch( function () {
				row.classList.remove( 'pncp-hub-busy' );
				if ( btn ) {
					btn.disabled = false;
					btn.textContent = cfg.i18n.failed;
				}
			} )
			.then( function () {
				if ( timer ) {
					clearTimeout( timer );
				}
			} );
	}

	document.addEventListener( 'click', function ( e ) {
		var one = e.target.closest( '.pncp-hub-refresh' );
		if ( one ) {
			e.preventDefault();
			refresh( one.getAttribute( 'data-site' ) );
			return;
		}
		var all = e.target.closest( '.pncp-hub-refresh-all' );
		if ( all && window.fetch ) {
			e.preventDefault();
			document.querySelectorAll( 'tr[data-site]' ).forEach( function ( row ) {
				refresh( row.getAttribute( 'data-site' ) );
			} );
		}
	} );
	document.addEventListener( 'submit', function ( e ) {
		if ( e.target.classList && e.target.classList.contains( 'pncp-hub-confirm' ) && ! window.confirm( cfg.i18n.confirm ) ) {
			e.preventDefault();
		}
	} );
	document.addEventListener( 'focusin', function ( e ) {
		if ( e.target.matches && e.target.matches( '.pncp-hub-code textarea' ) ) {
			e.target.select();
		}
	} );
}() );
