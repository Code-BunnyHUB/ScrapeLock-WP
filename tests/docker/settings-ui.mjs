// Phase 1: the settings of "On the page" in Chromium, on and off, four roles, on the shop (s2).
import { chromium } from 'playwright';
const S = process.env.ARG || 's2', H = `http://${ S }.test`, ONLY = process.env.ONLY || '';
const b = await chromium.launch(), roles = [ 'visitor', 'subscriber', 'editor', 'admin' ], pages = {};
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
for ( const r of roles ) {
	const c = await b.newContext( { userAgent: UA, permissions: [ 'clipboard-read', 'clipboard-write' ] } ), p = await c.newPage(); pages[ r ] = p;
	await p.route( '**/*', ( x ) => /google-analytics|gravatar/.test( x.request().url() ) ? x.abort() : x.continue() );
	if ( 'visitor' !== r ) { await p.goto( H + '/wp-login.php' ); await p.fill( '#user_login', r ); await p.fill( '#user_pass', r ); await Promise.all( [ p.waitForNavigation(), p.click( '#wp-submit' ) ] ); }
}
const ask = async ( d ) => { const x = await pages.visitor.request.post( H + '/?sl_key=k3142', { form: { sl_t: JSON.stringify( d ) } } ); try { return ( await x.json() ).r; } catch ( e ) { return 'HELPER ' + x.status(); } };
const BASE = { rate_limit: 0, login_limit: 0, monitor_mode: 0, monitor_until: 0, auto_emergency: 0, show_message: 1 };
let n = 0; const open = async ( p, path ) => { const r = await p.goto( H + path + ( path.includes( '?' ) ? '&' : '?' ) + 'nocache=ui' + ( ++n ) ); await p.waitForTimeout( 60 ); return r; };
const loaded = ( path ) => async ( p ) => { await open( p, path ); return ( await p.evaluate( () => !! window.pncpConfig ) ) ? 'protected' : 'free'; };
const fire = ( kind, opt, sel ) => async ( p ) => { await open( p, '/article/' ); return p.evaluate( ( [ kind, opt, sel ] ) => {
	const q = [ ...document.querySelectorAll( 'p' ) ].find( ( x ) => /quick brown/.test( x.textContent ) ); let el = q;
	if ( 'img' === sel ) { el = new Image(); q.appendChild( el ); }
	if ( 'seltext' === sel ) { const g = getSelection(), r = document.createRange(); r.selectNodeContents( q ); g.removeAllRanges(); g.addRange( r ); }
	const T = { keydown: KeyboardEvent, contextmenu: MouseEvent, dragstart: DragEvent }[ kind ] || Event, e = new T( kind, { bubbles: true, cancelable: true, ...opt } ); el.dispatchEvent( e );
	const m = document.querySelector( '.pncp-toast, .pncp-message, [class*="pncp-toast"]' );
	return ( e.defaultPrevented ? 'blocked' : 'free' ) + ( document.documentElement.classList.contains( 'pncp-blurred' ) ? ', blurred' : '' ) + ( m ? `, message "${ m.textContent.trim().slice( 0, 40 ) }"` : '' );
}, [ kind, opt || {}, sel || '' ] ); };
const copy = async ( p ) => { await open( p, '/article/' ); return p.evaluate( () => { const q = [ ...document.querySelectorAll( 'p' ) ].find( ( x ) => /quick brown/.test( x.textContent ) ); const g = getSelection(), r = document.createRange(); r.selectNodeContents( q ); g.removeAllRanges(); g.addRange( r ); const d = new DataTransfer(), e = new ClipboardEvent( 'copy', { bubbles: true, cancelable: true, clipboardData: d } ); q.dispatchEvent( e ); const t = d.getData( 'text/plain' ); return e.defaultPrevented ? ( t ? 'copied with: ' + t.slice( -50 ).replace( /\s+/g, ' ' ) : 'nothing copied' ) : 'copied as is'; } ); };
const select = async ( p ) => { await open( p, '/article/' ); return p.evaluate( () => { const q = [ ...document.querySelectorAll( 'p' ) ].find( ( x ) => /quick brown/.test( x.textContent ) ); return 'user-select ' + getComputedStyle( q ).userSelect; } ); };
const print = async ( p ) => { await open( p, '/article/' ); await p.emulateMedia( { media: 'print' } ); const r = await p.evaluate( () => { const q = [ ...document.querySelectorAll( 'p' ) ].find( ( x ) => /quick brown/.test( x.textContent ) ), a = getComputedStyle( document.body, '::after' ).content; return `text ${ q.getClientRects().length && 'hidden' !== getComputedStyle( q ).visibility ? 'printed' : 'hidden' }, note ${ a.slice( 0, 60 ) }`; } ); await p.emulateMedia( { media: null } ); return r; };
const mark = async ( p ) => { await open( p, '/article/' ); await p.waitForTimeout( 700 ); return p.evaluate( () => { const m = document.querySelector( '[class*="pncp-mark"],[id*="pncp-mark"],[data-pncp-mark]' ); return m ? `mark, opacity ${ getComputedStyle( m ).opacity }, text "${ decodeURIComponent( m.textContent || getComputedStyle( m ).backgroundImage ).replace( /.*?<text[^>]*>|<\/text>.*/gs, '' ).slice( 0, 70 ) }"` : 'no mark'; } ); };
const id = await ask( { eval: 'return get_page_by_path("article",OBJECT,"post")->ID;' } );
const C = [
	[ 'enabled', { enabled: 1 }, { enabled: 0 }, loaded( '/article/' ) ],
	[ 'scope_posts', { scope_posts: 1 }, { scope_posts: 0 }, loaded( '/article/' ) ],
	[ 'scope_pages', { scope_pages: 1 }, { scope_pages: 0 }, loaded( '/sample-page/' ) ],
	[ 'scope_home', { scope_home: 1 }, { scope_home: 0 }, loaded( '/category/uncategorized/' ) ],
	[ 'scope_products', { scope_products: 1 }, { scope_products: 0 }, loaded( '/product/vitamin-c/' ) ],
	[ 'skip_woo_pages', { skip_woo_pages: 1 }, { skip_woo_pages: 0 }, loaded( '/cart/' ) ],
	[ 'excluded_ids', { excluded_ids: String( id ) }, { excluded_ids: '' }, loaded( '/article/' ) ],
	[ 'exempt_cap=manage_options / none', { exempt_cap: 'manage_options' }, { exempt_cap: 'none' }, loaded( '/article/' ) ],
	[ 'block_selection', { block_selection: 1 }, { block_selection: 0 }, select ],
	[ 'block_context_menu', { block_context_menu: 1 }, { block_context_menu: 0 }, fire( 'contextmenu' ) ],
	[ 'block_shortcuts (Ctrl+S)', { block_shortcuts: 1 }, { block_shortcuts: 0 }, fire( 'keydown', { key: 's', code: 'KeyS', ctrlKey: true } ) ],
	[ 'block_devtools (F12)', { block_devtools: 1 }, { block_devtools: 0 }, fire( 'keydown', { key: 'F12', code: 'F12' } ) ],
	[ 'block_image_drag', { block_image_drag: 1 }, { block_image_drag: 0 }, fire( 'dragstart', {}, 'img' ) ],
	[ 'block_text_drag', { block_text_drag: 1 }, { block_text_drag: 0 }, fire( 'dragstart', {}, 'seltext' ) ],
	[ 'blur_on_capture (Print Screen)', { blur_on_capture: 1 }, { blur_on_capture: 0 }, fire( 'keydown', { key: 'PrintScreen', code: 'PrintScreen' } ) ],
	[ 'blur_on_capture_scope=guests / all', { blur_on_capture: 1, blur_on_capture_scope: 'guests' }, { blur_on_capture: 1, blur_on_capture_scope: 'all' }, fire( 'keydown', { key: 'PrintScreen', code: 'PrintScreen' } ) ],
	[ 'show_message', { show_message: 1 }, { show_message: 0 }, fire( 'contextmenu' ) ],
	[ 'message', { message: 'My own text' }, { message: '' }, fire( 'contextmenu' ) ],
	[ 'copy_mode=block / allow', { copy_mode: 'block' }, { copy_mode: 'allow' }, copy ],
	[ 'copy_mode=attribution, attribution_min_chars=20 / 5000', { copy_mode: 'attribution', attribution_min_chars: 20 }, { copy_mode: 'attribution', attribution_min_chars: 5000 }, copy ],
	[ 'print_mode=block / allow', { print_mode: 'block' }, { print_mode: 'allow' }, print ],
	[ 'print_mode=source / allow', { print_mode: 'source' }, { print_mode: 'allow' }, print ],
	[ 'user_mark', { user_mark: 1, exempt_cap: 'none' }, { user_mark: 0, exempt_cap: 'none' }, mark ],
	[ 'user_mark_guests', { user_mark: 1, user_mark_guests: 1 }, { user_mark: 1, user_mark_guests: 0 }, mark ],
	[ 'user_mark_opacity=30 / 5', { user_mark: 1, user_mark_opacity: 30 }, { user_mark: 1, user_mark_opacity: 5 }, mark ],
];
for ( const [ name, on, off, probe ] of C ) {
	if ( ONLY && ! ONLY.split( ',' ).some( ( o ) => name.startsWith( o ) ) ) continue;
	const got = {};
	for ( const [ w, set ] of [ [ 'on', on ], [ 'off', off ] ] ) { const e = await ask( { set: { ...BASE, ...set } } ); if ( e ) console.log( name, w, e ); await Promise.all( roles.map( async ( r ) => { ( got[ r ] ||= {} )[ w ] = await probe( pages[ r ] ).catch( ( x ) => 'ERR ' + x.message.split( '\n' )[ 0 ] ); } ) ); }
	console.log( name + '\n' + roles.map( ( r ) => `   ${ r.padEnd( 11 ) } on: ${ got[ r ].on }  |  off: ${ got[ r ].off }` ).join( '\n' ) );
}
await b.close();
