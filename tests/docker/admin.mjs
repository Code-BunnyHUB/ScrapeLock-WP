// Γ5 and Β12: every tab of the settings, on ARG (s1…). Needs the helper that browsers.sh puts into mu-plugins.
import { chromium } from 'playwright';
const S = process.env.ARG || 's3', H = `http://${ S }.test`, P = H + '/wp-admin/options-general.php?page=scrapelock'; let fails = 0;
const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + S + ' ' + l + ( ok ? '' : `  [${ x }]` ) ); };
const b = await chromium.launch();
const as = async ( user ) => {
	const c = await b.newContext( { viewport: { width: 1440, height: 900 }, userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' } ), page = await c.newPage();
	await page.goto( H + '/wp-login.php' ); await page.fill( '#user_login', user ); await page.fill( '#user_pass', user );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] ); return page;
};
const page = await as( 'admin' ), errors = []; page.on( 'pageerror', ( e ) => errors.push( page.url() + ' ' + e.message ) ); page.on( 'dialog', ( d ) => d.accept() );
const state = async () => ( await page.request.get( H + '/?sl_test=settings' ) ).json();
const diff = ( a, c ) => Object.keys( { ...a, ...c } ).filter( ( k ) => JSON.stringify( a[ k ] ) !== JSON.stringify( c[ k ] ) ).map( ( k ) => `${ k }: ${ JSON.stringify( a[ k ] ) }→${ JSON.stringify( c[ k ] ) }`.slice( 0, 120 ) );
await page.goto( P );
const tabs = await page.$$eval( '.nav-tab', ( e ) => e.map( ( a ) => [ new URL( a.href ).searchParams.get( 'tab' ) || 'general', a.textContent.trim() ] ) );
console.log( 'tabs: ' + tabs.map( ( x ) => x.join( '=' ) ).join( ', ' ) );
const FORM = 'form[action$="options.php"]';
const save = async () => { await Promise.all( [ page.waitForNavigation( { timeout: 60000 } ), page.$eval( FORM, ( f ) => { const s = [ ...f.querySelectorAll( '[type=submit]' ) ].pop(); f.requestSubmit( s ); } ) ] ); };
for ( const [ tab ] of tabs ) {
	const r = await page.goto( `${ P }&tab=${ tab }` ), html = await page.content();
	t( `tab ${ tab }: opens, no PHP message`, 200 === r.status() && ! /<b>(?:Warning|Notice|Deprecated|Fatal error)<\/b>/.test( html ) && await page.locator( '.pncp-admin' ).count() > 0, r.status() );
	await page.screenshot( { path: `/shots/admin-${ S }-${ tab }.png`, fullPage: true } );
	if ( ! await page.locator( FORM ).count() ) { console.log( `INFO ${ S } tab ${ tab }: no settings form` ); continue; }
	const a = await state(); await save(); const c = await state();
	t( `tab ${ tab }: saving without a change changes nothing`, 0 === diff( a, c ).length, diff( a, c ).join( ' | ' ) );
	const box = await page.$$eval( FORM + ' input[type=checkbox]:not(:disabled)', ( e ) => { const x = e.find( ( i ) => /pncp_settings\[[a-z_0-9]+\]$/.test( i.name ) && ! /\[(?:enabled|cdn_only|early_mode|precheck)\]/.test( i.name ) ); return x ? x.name : ''; } );
	if ( ! box ) { console.log( `INFO ${ S } tab ${ tab }: no checkbox to try` ); continue; }
	const key = /\[([a-z_0-9]+)\]$/.exec( box )[ 1 ], flip = async () => {
		await page.goto( `${ P }&tab=${ tab }` );
		if ( ! await page.locator( `input[name="${ box }"]` ).count() ) await page.goto( `${ P }&tab=${ tab }&tr_view=settings` ); // Traffic, once on.
		const f = page.locator( `form:has(input[type=checkbox][name="${ box }"])` ).first();
		await Promise.all( [ page.waitForNavigation( { timeout: 60000 } ), f.evaluate( ( e, n ) => { const i = e.querySelector( `input[type=checkbox][name="${ n }"]` ); i.checked = ! i.checked; e.requestSubmit( [ ...e.querySelectorAll( '[type=submit]' ) ].pop() ); }, box ) ] );
	};
	await flip(); const d = await state();
	t( `tab ${ tab }: ${ key } changes when saved, nothing else`, JSON.stringify( diff( c, d ) ) !== '[]' && diff( c, d ).every( ( x ) => x.startsWith( key + ':' ) ), diff( c, d ).join( ' | ' ) );
	await flip(); t( `tab ${ tab }: ${ key } back as it was`, 0 === diff( c, await state() ).length, diff( c, await state() ).join( ' | ' ) );
}
t( 'no JavaScript errors in the settings', 0 === errors.length, errors.join( ' | ' ) );
// Β12: a long number in the overview.
for ( const width of [ 360, 782, 1024, 1440 ] ) {
	await page.setViewportSize( { width, height: 900 } ); await page.goto( P );
	const out = await page.evaluate( () => { document.querySelectorAll( '.pncp-kpi__value' ).forEach( ( e ) => { e.textContent = '1.234.567'; } );
		return [ ...document.querySelectorAll( '.pncp-kpi' ) ].map( ( c ) => { const v = c.querySelector( '.pncp-kpi__value' ), r = document.createRange(); r.selectNodeContents( v ); const box = r.getBoundingClientRect(), k = c.getBoundingClientRect(); return box.right <= k.right + 0.5 && box.left >= k.left && r.getClientRects().length === 1; } ); } );
	t( `1.234.567 fits on one line in every overview card at ${ width } px`, out.length > 0 && out.every( Boolean ), JSON.stringify( out ) );
	await page.locator( '.pncp-kpis' ).screenshot( { path: `/shots/kpi-${ S }-${ width }.png` } );
}
// Other roles.
const info = await ( await page.request.get( H + '/?sl_test=doors' ) ).json();
console.log( `ajax actions: ${ info.ajax.length }, admin-post: ${ info.post.length }, REST routes: ${ info.rest.length }` );
for ( const user of [ 'editor', 'subscriber' ] ) {
	const u = await as( user ), before = JSON.stringify( await state() );
	const r = await u.goto( P ); t( `${ user }: no settings page`, 403 === r.status(), r.status() );
	const open = [];
	for ( const a of info.ajax ) { const x = await u.request.post( H + '/wp-admin/admin-ajax.php', { form: { action: a, id: '1', state: 'off' } } ), body = ( await x.text() ).trim(); if ( x.status() < 400 && ! /^(?:0|-1|pncp-stealth-[0-9a-f]{12}|)$/.test( body ) && ! /"success":false/.test( body ) ) open.push( `${ a } ${ x.status() } ${ body.slice( 0, 60 ) }` ); }
	t( `${ user }: AJAX refused (${ info.ajax.length })`, 0 === open.length, open.join( ' | ' ) );
	const posts = [];
	for ( const a of info.post ) { const x = await u.request.post( H + '/wp-admin/admin-post.php', { form: { action: a }, maxRedirects: 0 } ); if ( x.status() < 400 && ! /^(?:|pncp-stealth-[0-9a-f]{12})$/.test( ( await x.text() ).trim() ) ) posts.push( a + ' ' + x.status() ); }
	t( `${ user }: admin-post refused (${ info.post.length })`, 0 === posts.length, posts.join( ' | ' ) );
	const rest = [];
	const nonce = await u.evaluate( async () => ( await ( await fetch( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text() ) );
	for ( const [ route, m ] of info.rest ) { const x = await u.request.fetch( H + '/wp-json' + route.replace( /\(\?P<[^>]+>[^)]*\)/g, '1' ), { method: m, headers: { 'X-WP-Nonce': nonce } } ); if ( x.status() < 400 ) rest.push( `${ m } ${ route } ${ x.status() } ${ ( await x.text() ).slice( 0, 80 ) }` ); }
	t( `${ user }: REST refused (${ info.rest.length })`, 0 === rest.length, rest.join( ' | ' ) );
	t( `${ user }: settings untouched`, before === JSON.stringify( await state() ) );
}
await b.close(); process.exit( fails ? 1 : 0 );
