// The bot trap in Chromium, Firefox and WebKit over https (trap.sh). BOT=all|visible: a crawler in a real Chrome instead.
import { chromium, firefox, webkit } from 'playwright';
import { readFileSync } from 'node:fs';
const SITE = process.env.SITE || 's1', B = `https://${ SITE }.test`, UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36', TRAP = /\/cp-[0-9a-f]{10}\//;
if ( process.env.BOT ) {
	const b = await chromium.launch(), p = await b.newPage( { ignoreHTTPSErrors: true, userAgent: UA } ), seen = new Set(), todo = [ B + '/' ];
	const end = Date.now() + 50000;
	while ( todo.length && seen.size < 40 && Date.now() < end ) {
		const u = todo.shift(); if ( seen.has( u ) ) continue; seen.add( u );
		try { if ( 'all' === process.env.BOT ) await p.goto( u ); else if ( p.url() === 'about:blank' ) await p.goto( u ); else await Promise.all( [ p.waitForLoadState(), p.evaluate( ( x ) => { location.href = x; }, u ) ] ); await p.waitForLoadState(); } catch ( e ) { continue; }
		for ( const a of await p.locator( 'a[href]' ).all() ) { if ( 'visible' === process.env.BOT && ! await a.isVisible() ) continue; const h = ( await a.evaluate( ( e ) => e.href ) ).split( '#' )[ 0 ]; if ( h.startsWith( B ) ) todo.push( h ); }
	}
	console.log( seen.size, 'pages', [ ...seen ].filter( ( x ) => TRAP.test( x ) ) ); await b.close(); process.exit();
}
let fails = 0; const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + l + ( ok ? '' : `  [${ x }]` ) ); };
const reader = readFileSync( '/pw/node_modules/@mozilla/readability/Readability.js', 'utf8' );
const look = ( page ) => page.evaluate( () => {
	const a = [ ...document.querySelectorAll( 'a' ) ].find( ( e ) => /\/cp-[0-9a-f]{10}\//.test( e.href ) ); if ( ! a ) return null;
	const r = a.getBoundingClientRect(), box = a.closest( '.pncp-hp' ) || a, o = box.getBoundingClientRect();
	const on = ( q ) => q.width > 1 && q.height > 1 && q.right > 0 && q.left < innerWidth;
	return { text: a.textContent.trim(), seen: ( on( r ) && '' !== a.textContent.trim() ) || ( on( r ) && r.width * r.height > 4 ), gap: box !== a && o.height > 0 ? o.height : 0, inside: ( a.closest( 'header,footer,nav,main,aside' ) || {} ).tagName || '', wide: document.documentElement.scrollWidth - document.documentElement.clientWidth };
} );
const one = async ( who, type ) => {
	const b = await type.launch(), x = { ignoreHTTPSErrors: true, locale: 'el-GR', viewport: { width: 1280, height: 900 }, ...( 'chromium' === who ? { userAgent: UA } : {} ) };
	const open = async ( lab, more = {} ) => { const c = await b.newContext( { ...x, ...more } ), p = await c.newPage(), req = []; p.on( 'request', ( r ) => TRAP.test( r.url() ) && req.push( r.url() ) ); await p.goto( `${ B }/article/?nocache=${ Math.random() }&lab=${ lab }` ); return { c, p, req }; };
	const hidden = ( l, s ) => t( `${ who }: ${ l }: nothing shows`, s && ! s.seen && ! s.gap && s.wide <= 0, JSON.stringify( s ) );
	for ( const [ l, lab ] of [ [ 'normal page', 'x' ], [ 'CSP without unsafe-inline', 'csp' ], [ 'theme that shows [hidden]', 'hidden' ], [ 'both together', 'csp,hidden' ] ] ) { const { c, p } = await open( lab ); hidden( l, await look( p ) ); if ( 'csp,hidden' === lab ) await p.screenshot( { path: `/shots/trap-${ who }.png`, fullPage: true } ); await c.close(); }
	{ const { c, p } = await open( 'x', { javaScriptEnabled: false } ); hidden( 'JavaScript off', await look( p ) ); await c.close(); }
	const { c, p, req } = await open( 'x' );
	t( `${ who }: the link has no text (Reader, translation, copy)`, '' === ( await look( p ) ).text, ( await look( p ) ).text );
	t( `${ who }: inside an existing element`, !! ( await look( p ) ).inside );
	const art = await p.evaluate( ( r ) => { const R = new Function( r + ';return Readability;' )(); const a = new R( document.cloneNode( true ) ).parse(); return a ? a.content : ''; }, reader );
	t( `${ who }: Reader mode does not have it`, ! /<a [^>]*\/cp-[0-9a-f]{10}\/[^>]*>[^<]/.test( art ) );
	const tree = await p.locator( 'body' ).ariaSnapshot(); t( `${ who }: not in the accessibility tree`, ! TRAP.test( tree ) && ! /link "?(Archive|Αρχείο)"?/.test( tree ) );
	let tab = false; for ( let i = 0; i < 70 && ! tab; i++ ) { await p.keyboard.press( 'Tab' ); tab = await p.evaluate( () => /\/cp-[0-9a-f]{10}\//.test( ( document.activeElement || {} ).href || '' ) ); } t( `${ who }: Tab never reaches it`, ! tab );
	await p.emulateMedia( { media: 'print' } ); hidden( 'print', await look( p ) ); await p.emulateMedia( { media: null } );
	await p.evaluate( () => { document.querySelectorAll( 'style, link[rel=stylesheet]' ).forEach( ( e ) => e.remove() ); document.querySelectorAll( '[style]' ).forEach( ( e ) => e.removeAttribute( 'style' ) ); } ); hidden( 'no CSS at all, style attributes gone too', await look( p ) );
	t( `${ who }: the browser never asked for it`, ! req.length, req.join() ); await c.close();
	for ( const lib of [ 'instant', 'flying' ] ) { const { c, p, req } = await open( lib ); for ( const a of await p.locator( 'a[href]' ).all() ) { await a.hover( { timeout: 300, force: true } ).catch( () => {} ); } await p.evaluate( () => scrollTo( 0, 9e9 ) ); await p.waitForTimeout( 1500 ); t( `${ who }: ${ lib } page preloader does not ask for it`, ! req.length, req.join() ); await c.close(); }
	{ // A person who opens it all the same (an old cached page): one click, in the same tab.
		const { c, p } = await open( 'x' ); const h = await p.evaluate( () => [ ...document.querySelectorAll( 'a' ) ].find( ( e ) => /\/cp-[0-9a-f]{10}\//.test( e.href ) ).href );
		await p.evaluate( ( u ) => { document.body.insertAdjacentHTML( 'afterbegin', `<a id="old" href="${ u }" style="position:fixed;top:0;left:0;z-index:99999999;background:#fff;padding:20px">Old</a>` ); }, h );
		await Promise.all( [ p.waitForURL( TRAP ), p.locator( '#old' ).click() ] ); const home = await p.locator( `a[href^="${ B }"]` ).count(); await p.screenshot( { path: `/shots/trap-page-${ who }.png` } );
		t( `${ who }: a click by mistake shows a page with a way home`, home > 0, ( await p.locator( 'body' ).innerText() ).slice( 0, 80 ) );
		const r = await p.goto( B + '/article/?nocache=' + Math.random() ); t( `${ who }: and the visitor is not blocked`, 200 === r.status(), r.status() ); await c.close(); }
	await b.close();
};
for ( const [ w, y ] of Object.entries( { chromium, firefox, webkit } ) ) await one( w, y ).catch( ( e ) => t( w + ' ran to the end', false, e.message.slice( 0, 300 ) ) );
process.exit( fails ? 1 : 0 );
