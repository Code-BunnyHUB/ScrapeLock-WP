// 3.18.0: "No copy protection on this page", in the block editor and the classic editor of SITE, by mouse and keyboard.
import { chromium } from 'playwright';
const S = process.env.SITE || 's2', ID = process.env.POST, PROD = process.env.PRODUCT, H = `http://${ S }.test`; let fails = 0;
const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + S + ' ' + l + ( ok ? '' : `  [${ x }]` ) ); };
const b = await chromium.launch(), c = await b.newContext( { viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 } ), page = await c.newPage(), errors = [];
page.on( 'pageerror', ( e ) => errors.push( e.message ) );
await page.goto( H + '/wp-login.php' ); await page.fill( '#user_login', 'admin' ); await page.fill( '#user_pass', 'admin' );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
const open = async () => {
	await page.goto( `${ H }/wp-admin/post.php?post=${ ID }&action=edit` );
	await page.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/editor' ).getCurrentPostId() );
	await page.evaluate( () => { for ( const s of [ 'core/edit-post', 'core' ] ) wp.data.dispatch( 'core/preferences' ).set( s, 'welcomeGuide', false ); wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' ); } );
	const panel = page.locator( '.components-panel__body', { hasText: 'ScrapeLock' } ).first(); await panel.waitFor();
	if ( ! await panel.locator( 'input[type=checkbox]' ).count() ) await panel.locator( 'button' ).first().click();
	return panel.locator( 'input[type=checkbox]' );
};
let box = await open();
t( 'block editor: the switch is there, off', ! await box.isChecked() );
await box.focus(); await page.keyboard.press( 'Space' ); t( '... on with the keyboard', await box.isChecked() );
await box.scrollIntoViewIfNeeded(); await page.screenshot( { path: `/shots/editor-${ S }.png` } );
await page.evaluate( () => wp.data.dispatch( 'core/editor' ).savePost() );
box = await open(); t( '... still on after saving and reloading', await box.isChecked() );
await page.goto( H + '/wp-admin/options-general.php?page=scrapelock&tab=general' );
t( '... and in "Exceptions" of the settings', ( await page.inputValue( '#pncp-excluded_ids' ) ).split( /, */ ).includes( ID ) );
box = await open(); await box.click(); await page.evaluate( () => wp.data.dispatch( 'core/editor' ).savePost() );
box = await open(); t( '... off again', ! await box.isChecked() );
if ( PROD ) {
	const cl = async () => { await page.goto( `${ H }/wp-admin/post.php?post=${ PROD }&action=edit` ); return page.locator( '#pncp-copy-off input[type=checkbox]' ); };
	let k = await cl(); await k.check(); await page.locator( '#pncp-copy-off' ).screenshot( { path: `/shots/editor-${ S }-classic.png` } );
	await Promise.all( [ page.waitForNavigation(), page.click( '#publish' ) ] );
	k = await cl(); t( 'classic editor (product): on after saving', await k.isChecked() ); await k.uncheck();
	await Promise.all( [ page.waitForNavigation(), page.click( '#publish' ) ] );
	k = await cl(); t( '... and off again', ! await k.isChecked() );
}
t( 'no JavaScript error', ! errors.filter( ( e ) => /pncp|scrapelock/i.test( e ) ).length, errors.join( ' | ' ) );
await b.close(); process.exit( fails ? 1 : 0 );
