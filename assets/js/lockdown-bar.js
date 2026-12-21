/* ScrapeLock Lockdown: the time left while the site is unlocked for a while (admin bar, Lockdown tab, unlock screen). */
( function () {
	'use strict';
	var items = document.querySelectorAll( '.pncp-ld-countdown[data-pncp-left]' );
	if ( ! items.length ) {
		return;
	}
	var start = Date.now();
	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}
	function tick() {
		Array.prototype.forEach.call( items, function ( el ) {
			var left = parseInt( el.getAttribute( 'data-pncp-left' ), 10 ) - Math.floor( ( Date.now() - start ) / 1000 );
			if ( left <= 0 ) {
				el.textContent = el.getAttribute( 'data-pncp-done' ) || '';
				return;
			}
			var h = Math.floor( left / 3600 ), m = Math.floor( ( left % 3600 ) / 60 ), s = left % 60;
			var text = h ? h + ':' + pad( m ) + ':' + pad( s ) : m + ':' + pad( s );
			el.textContent = ( el.getAttribute( 'data-pncp-format' ) || '%s' ).replace( '%s', text );
		} );
	}
	tick();
	window.setInterval( tick, 1000 );
}() );
