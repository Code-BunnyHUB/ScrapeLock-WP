// Γ4: a whole order in the shop, as a guest and as a customer, blocks and classic checkout.
import { chromium } from 'playwright';
const H = 'http://s2.test'; let fails = 0;
const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + l + ( ok ? '' : `  [${ x }]` ) ); };
const b = await chromium.launch();
const ctxOf = () => b.newContext( { viewport: { width: 1280, height: 900 }, userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' } );
for ( const kind of [ 'blocks', 'classic' ] ) for ( const who of [ 'guest', 'customer' ] ) {
	const id = `${ kind }, ${ who }`, page = await ( await ctxOf() ).newPage(), bad = [];
	page.on( 'response', ( r ) => { if ( r.url().startsWith( H ) && r.status() >= 400 && ! /favicon/.test( r.url() ) ) bad.push( r.status() + ' ' + r.request().method() + ' ' + r.url() ); } );
	page.on( 'pageerror', ( e ) => bad.push( e.message ) );
	try {
		if ( 'customer' === who ) {
			await page.goto( H + '/my-account/' ); await page.fill( '#username', 'customer' ); await page.fill( '#password', 'customer' );
			await Promise.all( [ page.waitForNavigation(), page.click( 'button[name=login]' ) ] );
			t( `${ id }: signs in at My account`, await page.locator( '.woocommerce-MyAccount-navigation' ).isVisible() );
		}
		await page.goto( H + '/product/vitamin-c/' );
		t( `${ id }: product page`, await page.locator( '.product_title, h1' ).first().isVisible() );
		await page.fill( 'input.qty', '2' ); await Promise.all( [ page.waitForNavigation(), page.click( 'button[name=add-to-cart]' ) ] );
		if ( 'blocks' === kind ) {
			await page.goto( H + '/cart/' );
			await page.locator( '.wc-block-cart-items' ).first().waitFor();
			await page.locator( '.wc-block-components-quantity-selector__button--plus' ).first().click();
			await page.waitForFunction( () => /29[.,]70/.test( document.body.innerText ), null, { timeout: 15000 } );
			t( `${ id }: quantity changes (3 × 9.90)`, true );
			await page.locator( '.wc-block-components-totals-coupon button, .wc-block-components-totals-coupon .wc-block-components-panel__button' ).first().click();
			await page.fill( '.wc-block-components-totals-coupon input', 'ten' ); await page.locator( '.wc-block-components-totals-coupon__button' ).click();
			await page.waitForFunction( () => /2[.,]97/.test( document.body.innerText ), null, { timeout: 15000 } );
			t( `${ id }: coupon −10%`, true );
			await page.goto( H + '/checkout/' ); await page.locator( '.wc-block-checkout__form' ).waitFor( { timeout: 20000 } );
			if ( await page.locator( '#email' ).count() ) await page.fill( '#email', who + '@example.com' );
			const edit = page.locator( '.wc-block-components-address-card__edit' ).first(); if ( await edit.count() && ! await page.locator( '#shipping-first_name' ).isVisible().catch( () => false ) ) await edit.click();
			const pre = await page.locator( '#shipping-first_name' ).count() ? '#shipping-' : '#billing-';
			for ( const [ f, v ] of Object.entries( { first_name: 'Maria', last_name: 'Test', address_1: 'Odos 1', city: 'Athens', postcode: '10431', phone: '2101234567' } ) ) if ( await page.locator( pre + f ).count() ) await page.fill( pre + f, v );
			await page.waitForTimeout( 2500 );
			await page.locator( '.wc-block-components-checkout-place-order-button' ).click();
		} else {
			await page.goto( H + '/classic-cart/' );
			await page.fill( 'input.qty', '3' ); await page.click( 'button[name=update_cart]' ); await page.waitForFunction( () => /29[.,]70/.test( document.body.innerText ), null, { timeout: 15000 } );
			t( `${ id }: quantity changes (3 × 9.90)`, true );
			await page.fill( '#coupon_code', 'ten' ); await page.click( 'button[name=apply_coupon]' ); await page.waitForFunction( () => /2[.,]97/.test( document.body.innerText ), null, { timeout: 15000 } );
			t( `${ id }: coupon −10%`, true );
			await page.goto( H + '/classic-checkout/' );
			for ( const [ f, v ] of Object.entries( { first_name: 'Maria', last_name: 'Test', address_1: 'Odos 1', city: 'Athens', postcode: '10431', phone: '2101234567', email: who + '@example.com' } ) ) await page.fill( '#billing_' + f, v );
			await page.waitForTimeout( 2500 ); await page.click( '#place_order' );
		}
		await page.waitForURL( /order-received/, { timeout: 30000 } );
		t( `${ id }: order placed, confirmation page`, /received|Thank you/i.test( await page.innerText( 'body' ) ) );
		await page.screenshot( { path: `/shots/shop-${ kind }-${ who }.png` } );
	} catch ( e ) { t( `${ id }: order completes`, false, String( e.message ).split( '\n' )[ 0 ] + ' @ ' + page.url() ); await page.screenshot( { path: `/shots/shop-${ kind }-${ who }-FAIL.png` } ); }
	t( `${ id }: nothing refused, no JavaScript errors`, 0 === bad.length, bad.slice( 0, 5 ).join( ' | ' ) );
}
await b.close(); process.exit( fails ? 1 : 0 );
