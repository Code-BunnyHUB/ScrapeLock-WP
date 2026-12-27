// 3.17.0: "Turn off for 1 hour", as an administrator does it, on SITE. Pictures in /shots, in the language of the site.
import { chromium } from 'playwright';
const S = process.env.SITE || 's1', H = `http://${ S }.test`, P = H + '/wp-admin/options-general.php?page=scrapelock'; let fails = 0;
const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + S + ' ' + l + ( ok ? '' : `  [${ x }]` ) ); };
const b = await chromium.launch(), c = await b.newContext( { viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 } ), page = await c.newPage();
await page.goto( H + '/wp-login.php' ); await page.fill( '#user_login', 'admin' ); await page.fill( '#user_pass', 'admin' );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
await page.goto( P ); await page.click( '.pncp-header__off' ); await page.waitForSelector( '.pncp-confirm' );
const names = await page.$$eval( '.pncp-confirm button, .pncp-confirm a.button', ( e ) => e.map( ( x ) => x.textContent.trim() ) );
t( 'the confirmation has three choices: ' + names.join( ' | ' ), 3 === names.length );
await page.screenshot( { path: `/shots/off-${ S }-confirm.png` } );
for ( const w of [ 360, 1280 ] ) {
	await page.setViewportSize( { width: w, height: 800 } );
	const wide = await page.evaluate( () => [ ...document.querySelectorAll( '.pncp-confirm button, .pncp-confirm a.button' ) ].some( ( x ) => x.getBoundingClientRect().right > innerWidth ) );
	t( `no button outside a ${ w } px screen`, ! wide );
	if ( 360 === w ) await page.screenshot( { path: `/shots/off-${ S }-phone.png` } );
}
await page.focus( '.pncp-confirm button[name=hours]' );
await Promise.all( [ page.waitForNavigation(), page.keyboard.press( 'Enter' ) ] );
const text = await page.locator( '.pncp-header__state' ).innerText();
t( 'with the keyboard: off, and the header says until when: ' + text.trim(), /\d:\d\d/.test( text ) && await page.locator( '.pncp-header button.button-primary' ).count() === 1 );
await page.screenshot( { path: `/shots/off-${ S }-off.png` } );
await b.close(); process.exit( fails ? 1 : 0 );
