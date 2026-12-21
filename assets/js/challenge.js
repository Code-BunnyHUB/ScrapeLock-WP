/**
 * ScrapeLock – the challenge page (3.14.0).
 *
 * Fetches a challenge, lays out its puzzle (the words a stylesheet leaves visible and the width of an element: only
 * a browser's layout engine knows them), runs a few checks of the browser itself, waits as long as the server asks,
 * finds the proof of work over the puzzle's value and sends it. A right answer sets a cookie and the page loads
 * again. At most two tries per click, and no reload loop: when the page comes back after a success (cookies refused)
 * it says so and stops.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'pncp-chk' );
	if ( ! root ) {
		return;
	}
	var status = document.getElementById( 'pncp-chk-status' );
	var retryBox = document.getElementById( 'pncp-chk-retry' );
	var button = retryBox ? retryBox.querySelector( 'button' ) : null;
	var ajax = root.getAttribute( 'data-ajax' ) || '';
	var path = location.pathname + location.search;
	var memoKey = 'pncp_chk_reloads';

	function say( key ) {
		if ( status ) {
			status.textContent = root.getAttribute( 'data-msg-' + key ) || '';
		}
	}

	function offerRetry() {
		if ( retryBox && button ) {
			retryBox.hidden = false;
			button.focus();
		}
	}

	if ( ! window.fetch || ! window.Promise || ! window.URLSearchParams || ! window.JSON ) {
		say( 'old' );
		return;
	}

	// How often this page was reloaded after a success in the last 5 minutes.
	function reloads() {
		try {
			var v = JSON.parse( window.sessionStorage.getItem( memoKey ) || 'null' );
			return v && v.p === path && Date.now() - v.t < 300000 ? v.n : 0;
		} catch ( e ) {
			return 0;
		}
	}
	function remember( n ) {
		try {
			window.sessionStorage.setItem( memoKey, JSON.stringify( { p: path, t: Date.now(), n: n } ) );
		} catch ( e ) {}
	}

	function sleep( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, Math.max( 0, ms ) );
		} );
	}

	/* ---------- SHA-256 over ASCII text, with the state of the fixed prefix kept ---------- */

	var K = [
		0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
		0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
		0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
		0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
		0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
		0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
		0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
		0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
	];
	var W = new Int32Array( 64 );

	function block( h, bytes, off ) {
		var i, a, b, c, d, e, f, g, hh, t1, t2, x, y;
		for ( i = 0; i < 16; i++ ) {
			W[ i ] = ( bytes[ off + 4 * i ] << 24 ) | ( bytes[ off + 4 * i + 1 ] << 16 ) | ( bytes[ off + 4 * i + 2 ] << 8 ) | bytes[ off + 4 * i + 3 ];
		}
		for ( i = 16; i < 64; i++ ) {
			x = W[ i - 15 ];
			y = W[ i - 2 ];
			W[ i ] = ( ( ( ( x >>> 7 ) | ( x << 25 ) ) ^ ( ( x >>> 18 ) | ( x << 14 ) ) ^ ( x >>> 3 ) ) + W[ i - 7 ] + ( ( ( y >>> 17 ) | ( y << 15 ) ) ^ ( ( y >>> 19 ) | ( y << 13 ) ) ^ ( y >>> 10 ) ) + W[ i - 16 ] ) | 0;
		}
		a = h[ 0 ]; b = h[ 1 ]; c = h[ 2 ]; d = h[ 3 ]; e = h[ 4 ]; f = h[ 5 ]; g = h[ 6 ]; hh = h[ 7 ];
		for ( i = 0; i < 64; i++ ) {
			t1 = ( hh + ( ( ( e >>> 6 ) | ( e << 26 ) ) ^ ( ( e >>> 11 ) | ( e << 21 ) ) ^ ( ( e >>> 25 ) | ( e << 7 ) ) ) + ( ( e & f ) ^ ( ~e & g ) ) + K[ i ] + W[ i ] ) | 0;
			t2 = ( ( ( ( a >>> 2 ) | ( a << 30 ) ) ^ ( ( a >>> 13 ) | ( a << 19 ) ) ^ ( ( a >>> 22 ) | ( a << 10 ) ) ) + ( ( a & b ) ^ ( a & c ) ^ ( b & c ) ) ) | 0;
			hh = g; g = f; f = e; e = ( d + t1 ) | 0; d = c; c = b; b = a; a = ( t1 + t2 ) | 0;
		}
		h[ 0 ] = ( h[ 0 ] + a ) | 0; h[ 1 ] = ( h[ 1 ] + b ) | 0; h[ 2 ] = ( h[ 2 ] + c ) | 0; h[ 3 ] = ( h[ 3 ] + d ) | 0;
		h[ 4 ] = ( h[ 4 ] + e ) | 0; h[ 5 ] = ( h[ 5 ] + f ) | 0; h[ 6 ] = ( h[ 6 ] + g ) | 0; h[ 7 ] = ( h[ 7 ] + hh ) | 0;
	}

	function ascii( text ) {
		var out = [];
		for ( var i = 0; i < text.length; i++ ) {
			out.push( text.charCodeAt( i ) & 0x7f );
		}
		return out;
	}

	/**
	 * A hasher for prefix + suffix: the whole 64-byte blocks of the prefix are hashed once. Returns the first word
	 * of the digest (the leading zero hex digits are its top bits).
	 */
	function hasher( prefix ) {
		var bytes = ascii( prefix );
		var full = bytes.length - ( bytes.length % 64 );
		var mid = new Int32Array( [ 0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19 ] );
		for ( var off = 0; off < full; off += 64 ) {
			block( mid, bytes, off );
		}
		var tail = bytes.slice( full );
		var buf = new Uint8Array( 192 );
		var h = new Int32Array( 8 );
		return function ( suffix ) {
			var len = tail.length + suffix.length;
			var total = bytes.length + suffix.length;
			var blocks = len + 9 <= 64 ? 1 : ( len + 9 <= 128 ? 2 : 3 );
			var i;
			buf.fill( 0 );
			for ( i = 0; i < tail.length; i++ ) {
				buf[ i ] = tail[ i ];
			}
			for ( i = 0; i < suffix.length; i++ ) {
				buf[ tail.length + i ] = suffix.charCodeAt( i ) & 0x7f;
			}
			buf[ len ] = 0x80;
			var bits = total * 8;
			var end = blocks * 64;
			buf[ end - 4 ] = ( bits >>> 24 ) & 0xff;
			buf[ end - 3 ] = ( bits >>> 16 ) & 0xff;
			buf[ end - 2 ] = ( bits >>> 8 ) & 0xff;
			buf[ end - 1 ] = bits & 0xff;
			h.set( mid );
			for ( i = 0; i < blocks; i++ ) {
				block( h, buf, i * 64 );
			}
			return h[ 0 ] >>> 0;
		};
	}

	/**
	 * Finds n so that sha256( prefix + n ) starts with `difficulty` zero hex digits, in slices of about 40 ms so
	 * the page stays responsive. -1 after 16 times the average or when the challenge would expire.
	 */
	function work( prefix, difficulty, maxMs ) {
		var hash = hasher( prefix );
		var shift = 32 - 4 * difficulty;
		var limit = 16 * Math.pow( 16, difficulty );
		var begun = Date.now();
		var n = 0;
		return new Promise( function ( resolve ) {
			function slice() {
				var stop = Date.now() + 40;
				while ( Date.now() < stop ) {
					for ( var i = 0; i < 2000; i++, n++ ) {
						if ( ( shift <= 0 ? hash( String( n ) ) : hash( String( n ) ) >>> shift ) === 0 ) {
							resolve( n );
							return;
						}
					}
				}
				if ( n >= limit || Date.now() - begun > maxMs ) {
					resolve( -1 );
					return;
				}
				setTimeout( slice, 0 );
			}
			slice();
		} );
	}

	/* ---------- The puzzle and the browser's checks ---------- */

	/** Lays out the puzzle and reads what the browser shows: "visible words|width". */
	function puzzle( html, css ) {
		var style = document.createElement( 'style' );
		style.textContent = css;
		document.head.appendChild( style );
		var box = document.createElement( 'div' );
		box.innerHTML = html;
		document.body.appendChild( box );
		var holder = box.firstElementChild;
		var words = holder.querySelector( '.w' );
		var z = holder.querySelector( '.z' );
		var text = ( words.innerText || '' ).replace( /\s+/g, ' ' ).trim();
		// The used width in CSS pixels (the same at any page zoom or screen density).
		var width = Math.round( parseFloat( window.getComputedStyle( z ).width ) || 0 );
		box.parentNode.removeChild( box );
		style.parentNode.removeChild( style );
		return text + '|' + width;
	}

	function checks() {
		var e = { wd: 0, cv: 0, gl: 0, pl: 0, lg: 0, pm: 'na', el: 0 };
		try {
			e.wd = navigator.webdriver === true ? 1 : 0;
		} catch ( err ) {}
		try {
			var c = document.createElement( 'canvas' );
			var x = c.getContext( '2d' );
			e.cv = x && typeof c.toDataURL === 'function' ? 1 : 0;
		} catch ( err ) {}
		try {
			var g = document.createElement( 'canvas' );
			e.gl = g.getContext( 'webgl' ) || g.getContext( 'experimental-webgl' ) ? 1 : 0;
		} catch ( err ) {}
		try {
			e.pl = navigator.plugins ? navigator.plugins.length : 0;
			e.lg = navigator.languages && navigator.languages.length ? navigator.languages.length : ( navigator.language ? 1 : 0 );
		} catch ( err ) {}
		var permission = new Promise( function ( resolve ) {
			try {
				if ( ! navigator.permissions || ! window.Notification ) {
					resolve( 'na' );
					return;
				}
				navigator.permissions.query( { name: 'notifications' } ).then(
					function ( s ) {
						resolve( window.Notification.permission === 'denied' && s.state === 'prompt' ? 'mismatch' : 'ok' );
					},
					function () {
						resolve( 'na' );
					}
				);
			} catch ( err ) {
				resolve( 'na' );
			}
			setTimeout( function () {
				resolve( 'na' );
			}, 1000 );
		} );
		// The event loop: 20 round trips through a MessageChannel.
		var loop = new Promise( function ( resolve ) {
			try {
				var channel = new MessageChannel();
				var t0 = performance.now();
				var k = 0;
				channel.port1.onmessage = function () {
					if ( ++k >= 20 ) {
						resolve( Math.max( 0.001, performance.now() - t0 ) );
					} else {
						channel.port2.postMessage( k );
					}
				};
				channel.port2.postMessage( 0 );
			} catch ( err ) {
				resolve( 0 );
			}
			setTimeout( function () {
				resolve( 0 );
			}, 2000 );
		} );
		return Promise.all( [ permission, loop ] ).then( function ( r ) {
			e.pm = r[ 0 ];
			e.el = Math.round( r[ 1 ] * 1000 ) / 1000;
			return e;
		} );
	}

	/* ---------- The run ---------- */

	function run( attempt ) {
		say( 'busy' );
		fetch( ajax + ( ajax.indexOf( '?' ) < 0 ? '?' : '&' ) + 'action=pncp_chk&p=' + encodeURIComponent( path ), { credentials: 'same-origin', cache: 'no-store' } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( String( r.status ) );
				}
				return r.json();
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success || ! j.data ) {
					throw new Error( 'challenge' );
				}
				var d = j.data;
				var given = Date.now();
				var seed = puzzle( d.h, d.s );
				return checks().then( function ( env ) {
					return sleep( d.w + 50 - ( Date.now() - given ) )
						.then( function () {
							return work( d.t + '|' + seed + '|', d.d, d.ttl * 1000 - ( Date.now() - given ) - 2000 );
						} )
						.then( function ( n ) {
							if ( n < 0 ) {
								throw new Error( 'work' );
							}
							var body = new URLSearchParams();
							body.set( 'action', 'pncp_chk' );
							body.set( 'p', path );
							body.set( 't', d.t );
							body.set( 'n', String( n ) );
							body.set( 'e', JSON.stringify( env ) );
							return fetch( ajax, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body } );
						} );
				} );
			} )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( String( r.status ) );
				}
				return r.json();
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( 'answer' );
				}
				say( 'done' );
				remember( reloads() + 1 );
				location.reload();
			} )
			.catch( function () {
				if ( attempt < 1 ) {
					run( attempt + 1 );
					return;
				}
				say( 'fail' );
				offerRetry();
			} );
	}

	if ( button ) {
		button.addEventListener( 'click', function () {
			remember( 0 );
			retryBox.hidden = true;
			run( 0 );
		} );
	}
	if ( reloads() >= 2 ) {
		say( 'cookies' );
		offerRetry();
		return;
	}
	run( 0 );
}() );
