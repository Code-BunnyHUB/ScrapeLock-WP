// Phase 3: every way of copying a protected page, in Chromium, Firefox and WebKit. Prints one line per way:
// CLOSED (the article does not get out), OPEN (it does). ARG=site. No verdict: the table is read by a person,
// and copies.sh compares it with what the release promises.
import { chromium, firefox, webkit, devices } from 'playwright';
import { readFileSync } from 'node:fs';
const SITE = process.env.ARG || 's1', BASE = `http://${ SITE }.test`, URL = BASE + '/copy-test/?nocache=' + Date.now(); // never an older page from the page cache
const N = 'quick brown fox';
const out = {};
const put = ( way, who, open, note = '' ) => { ( out[ way ] = out[ way ] || {} )[ who ] = ( true === open ? 'OPEN' : false === open ? 'CLOSED' : open ) + ( note ? ` (${ note })` : '' ); };
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
const reader = readFileSync( '/pw/node_modules/@mozilla/readability/Readability.js', 'utf8' );
const one = async ( who, type ) => {
	const b = await type.launch(), extra = 'chromium' === who ? { userAgent: UA } : {};
	const page = await b.newPage( { viewport: { width: 1280, height: 900 }, locale: 'el-GR', ...extra } );
	await page.addInitScript( () => { window.ev = {}; for ( const k of [ 'contextmenu', 'keydown', 'dragstart' ] ) window.addEventListener( k, ( e ) => { window.ev[ k ] = e; }, true ); } );
	const res = await page.goto( URL ); if ( 200 !== res.status() ) throw new Error( who + ' ' + res.status() );
	const p = page.locator( '#needle' );
	const paste = async () => { await page.fill( '#area', '' ); await page.focus( '#area' ); await page.keyboard.press( 'Control+v' ); const v = await page.inputValue( '#area' ); await page.evaluate( () => { document.activeElement.blur(); getSelection().removeAllRanges(); } ); return v; };
	const wipe = async () => { await page.fill( '#field', 'EMPTY' ); await page.focus( '#field' ); await page.keyboard.press( 'Control+a' ); await page.keyboard.press( 'Control+c' ); await page.evaluate( () => { document.activeElement.blur(); getSelection().removeAllRanges(); } ); };
	const dragOver = async ( sel ) => { const r = await page.locator( sel ).boundingBox(); await page.mouse.move( r.x + 1, r.y + r.height / 2 ); await page.mouse.down(); await page.mouse.move( r.x + r.width - 2, r.y + r.height / 2, { steps: 8 } ); await page.mouse.up(); return page.evaluate( () => getSelection().toString() ); };
	put( 'select with the mouse', who, ( await dragOver( '#needle' ) ).length > 3 );
	const r = await p.boundingBox(); await page.mouse.click( r.x + 60, r.y + 8, { clickCount: 3 } );
	put( 'select with a triple click', who, ( await page.evaluate( () => getSelection().toString() ) ).includes( 'fox' ) );
	await wipe(); await page.evaluate( () => getSelection().selectAllChildren( document.getElementById( 'needle' ) ) ); await page.keyboard.press( 'Control+c' );
	put( 'Ctrl+C on selected text', who, ( await paste() ).includes( N ) );
	await wipe(); await page.keyboard.press( 'Control+a' ); await page.keyboard.press( 'Control+c' );
	const all = await paste(); put( 'Ctrl+A, Ctrl+C', who, all.includes( N ), all.replace( /\s+/g, ' ' ).slice( 0, 90 ) );
	await wipe(); await page.evaluate( () => { const r = document.createRange(); r.setStart( document.getElementById( 'ok1' ).firstChild, 0 ); r.setEnd( document.getElementById( 'ok2' ).firstChild, 5 ); getSelection().removeAllRanges(); getSelection().addRange( r ); } ); await page.keyboard.press( 'Control+c' );
	const two = await paste(); put( 'from one allowed part to another', who, two.includes( 'between them' ), two.replace( /\s+/g, ' ' ).slice( 0, 60 ) );
	for ( const [ l, s ] of [ [ 'text', '#needle' ], [ 'image', '#pic' ], [ 'phone link', '#tel' ], [ 'email link', '#mail' ] ] ) {
		await page.locator( s ).scrollIntoViewIfNeeded(); await page.locator( s ).click( { button: 'right', position: { x: 5, y: 5 } } );
		put( 'right click: ' + l, who, ! await page.evaluate( () => ev.contextmenu && ev.contextmenu.defaultPrevented ) ); await page.keyboard.press( 'Escape' );
	}
	const drag = ( s ) => page.evaluate( ( q ) => { const e = new DragEvent( 'dragstart', { bubbles: true, cancelable: true } ); const el = document.querySelector( q ); if ( 'IMG' !== el.tagName ) getSelection().selectAllChildren( el ); el.dispatchEvent( e ); getSelection().removeAllRanges(); return ! e.defaultPrevented; }, s );
	put( 'drag the image', who, await drag( '#pic' ) ); put( 'drag selected text', who, await drag( '#needle' ) );
	const key = ( k ) => page.evaluate( ( k ) => { const e = new KeyboardEvent( 'keydown', { key: k, code: 'Key' + k.toUpperCase(), ctrlKey: true, bubbles: true, cancelable: true } ); document.body.dispatchEvent( e ); return ! e.defaultPrevented; }, k );
	put( 'Ctrl+P', who, await key( 'p' ) ); put( 'Ctrl+S', who, await key( 's' ) ); put( 'Ctrl+U', who, await key( 'u' ) );
	put( 'Ctrl+U with the focus on a phone link', who, await page.evaluate( () => { const a = document.querySelector( '#tel' ), e = new KeyboardEvent( 'keydown', { key: 'u', code: 'KeyU', ctrlKey: true, bubbles: true, cancelable: true } ); a.focus(); a.dispatchEvent( e ); a.blur(); return ! e.defaultPrevented; } ) );
	await page.emulateMedia( { media: 'print' } ); put( 'print or PDF from the menu', who, await p.isVisible() ); await page.emulateMedia( { media: 'screen' } );
	for ( const [ l, s, want ] of [ [ 'phone', '#tel', '210' ], [ 'email', '#mail', 'info@' ], [ 'postal address', '#addr', 'Ermou' ], [ 'own selector (.contact)', '#own', 'GR12' ] ] ) {
		await wipe(); await page.locator( s ).scrollIntoViewIfNeeded(); const got = await page.evaluate( ( q ) => { getSelection().selectAllChildren( document.querySelector( q ) ); return getSelection().toString(); }, s ); await page.keyboard.press( 'Control+c' );
		const v = await paste(); put( 'copy a ' + l, who, v.includes( want ), v.slice( 0, 30 ) );
	}
	const art = await page.evaluate( ( src ) => { const R = new Function( 'var module = {}; ' + src + '; return Readability;' )(); const a = new R( document.cloneNode( true ), { charThreshold: 20 } ).parse(); return a ? a.textContent : ''; }, reader );
	put( 'reader mode (Firefox\'s own code)', who, art.includes( N ), art.includes( 'Source:' ) || art.includes( 'Πηγή' ) ? 'with the source' : 'no source' );
	const blurs = async ( how ) => { await page.evaluate( () => window.dispatchEvent( new Event( 'focus' ) ) ); return page.evaluate( ( h ) => { if ( 'window' === h ) window.dispatchEvent( new Event( 'blur' ) ); else document.body.dispatchEvent( new KeyboardEvent( 'keydown', { ...h, bubbles: true } ) ); const on = document.documentElement.classList.contains( 'pncp-blurred' ); window.dispatchEvent( new Event( 'focus' ) ); return on; }, how ); };
	put( 'blur: only another window', who, await blurs( 'window' ) ? 'YES' : 'no' );
	put( 'blur: Print Screen', who, await blurs( { key: 'PrintScreen' } ) ? 'YES' : 'no' ); put( 'blur: Win+Shift(+S)', who, await blurs( { key: 'Shift', shiftKey: true, metaKey: true } ) ? 'YES' : 'no' );
	put( 'blur: snipping tool right after the keys', who, await blurs( 'window' ) ? 'YES' : 'no' );
	await page.close();
	const nojs = await ( await b.newContext( { javaScriptEnabled: false, ...extra } ) ).newPage(); const h = await nojs.goto( URL );
	put( 'JavaScript off', who, ( await h.text() ).includes( N ), 'the text is in the page' ); await b.close();
};
await Promise.all( Object.entries( { chromium, firefox, webkit } ).map( ( [ w, t ] ) => one( w, t ) ) );
// Phones: the event Android's long press sends, and the callout style iPhones read. No emulator makes a real long
// press here (without protection the browser asks for no menu either): that needs a phone in the hand.
{ const b = await chromium.launch(), c = await b.newContext( { ...devices[ 'Pixel 7' ] } ), page = await c.newPage(); await page.addInitScript( () => { window.addEventListener( 'contextmenu', ( e ) => { window.menu = e; }, true ); } ); await page.goto( URL );
for ( const [ l, s ] of [ [ 'text', '#needle' ], [ 'image', '#pic' ], [ 'phone link', '#tel' ] ] ) put( 'Android menu event: ' + l, 'event only', await page.evaluate( ( q ) => { const e = new PointerEvent( 'contextmenu', { pointerType: 'touch', bubbles: true, cancelable: true } ); document.querySelector( q ).dispatchEvent( e ); return ! e.defaultPrevented; }, s ) );
await b.close(); }
{ const b = await webkit.launch(), page = await ( await b.newContext( { ...devices[ 'iPhone 14' ] } ) ).newPage(); await page.goto( URL );
for ( const [ l, s ] of [ [ 'text', '#needle' ], [ 'image', '#pic' ], [ 'phone link', '#tel' ] ] ) { const v = await page.evaluate( ( q ) => { const c = getComputedStyle( document.querySelector( q ) ); return [ c.webkitTouchCallout, c.webkitUserSelect || c.userSelect ].join( '/' ); }, s ); put( 'iPhone long press: ' + l, 'style only', v ); } await b.close(); }
// What the server gives without a browser.
const get = async ( path ) => { const r = await fetch( BASE + path, { headers: { 'User-Agent': UA, Accept: 'text/html,application/json,*/*', 'Accept-Language': 'el', 'Sec-Fetch-Mode': 'navigate' } } ); return { s: r.status, b: await r.text() }; };
let x = await get( '/copy-test/' ); put( 'view source / save page from the menu', 'server', x.b.includes( N ), x.s );
x = await get( '/wp-json/wp/v2/posts?slug=copy-test' ); put( 'REST API', 'server', x.b.includes( N ), x.s );
x = await get( '/feed/' ); put( 'RSS: whole article', 'server', x.b.includes( 'last words of it' ), x.s ); x = await get( '/copy-test/feed/' ); put( 'RSS of the article', 'server', x.b.includes( 'last words of it' ), x.s );
x = await get( '/copy-test/embed/' ); put( 'embed page: whole article', 'server', x.b.includes( 'last words of it' ), x.s ); x = await get( '/?s=quick' ); put( 'search results: whole article', 'server', x.b.includes( 'last words of it' ), x.s );
for ( const [ way, v ] of Object.entries( out ) ) console.log( way.padEnd( 44 ) + Object.entries( v ).map( ( [ k, y ] ) => `${ k }=${ y }` ).join( ' | ' ) );
