/**
 * ScrapeLock – the review request notice: its answers without leaving the page (admin-ajax). Without JavaScript
 * the same links go through admin-post.
 */
( function () {
	'use strict';

	var cfg = window.pncpReview;
	var box = document.querySelector( '.pncp-review' );
	if ( ! cfg || ! box ) {
		return;
	}

	function send( what ) {
		var body = new window.FormData();
		body.append( 'action', cfg.action );
		body.append( 'nonce', cfg.nonce );
		body.append( 'do', what );
		return window.fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } );
	}

	function close( what ) {
		var heading = document.querySelector( '.wrap h1' );
		if ( box.parentNode ) {
			box.parentNode.removeChild( box );
		}
		if ( heading ) {
			heading.setAttribute( 'tabindex', '-1' );
			heading.focus();
		}
		if ( window.wp && window.wp.a11y && cfg.i18n[ what ] ) {
			window.wp.a11y.speak( cfg.i18n[ what ] );
		}
	}

	// "Leave a review": the page on WordPress.org opens in a new tab (the link itself, no redirect through the
	// site), and the answer is stored here.
	var review = box.querySelector( '[data-pncp-review="review"]' );
	if ( review ) {
		review.setAttribute( 'href', cfg.url );
	}

	box.addEventListener( 'click', function ( e ) {
		var link = e.target.closest ? e.target.closest( '[data-pncp-review]' ) : null;
		var what;
		if ( link ) {
			what = link.getAttribute( 'data-pncp-review' );
			if ( 'review' !== what ) {
				e.preventDefault();
			}
		} else if ( e.target.closest && e.target.closest( '.notice-dismiss' ) ) {
			what = 'never'; // The "×" of the notice: one click, for good.
		} else {
			return;
		}
		send( what ).then( function ( res ) {
			if ( ! res.ok && link && 'review' !== what ) {
				window.location.href = link.href; // The admin-post way (e.g. an expired nonce asks again there).
			}
		} ).catch( function () {} );
		close( 'review' === what ? 'thanks' : what );
	} );
}() );
