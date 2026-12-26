// Γ3: the page in Chromium, Firefox and WebKit at four widths. MODE=on|off (see browsers.sh).
import { chromium, firefox, webkit } from 'playwright';
const MODE = process.env.MODE, SITE = process.env.SITE || 's1', URL = `http://${ SITE }.test/article/?nocache=${ MODE }`, ON = MODE === 'on';
let fails = 0;
const t = ( l, ok, x = '' ) => { if ( ! ok ) fails++; console.log( ( ok ? 'PASS ' : 'FAIL ' ) + l + ( ok ? '' : `  [${ x }]` ) ); };
const NEEDLE = 'The quick brown fox jumps';
for ( const [ name, type ] of Object.entries( { chromium, firefox, webkit } ) ) {
	const b = await type.launch();
	const ua = 'chromium' === name ? { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' } : {};
	for ( const width of [ 360, 768, 1024, 1440 ] ) {
		const id = `${ name } ${ width } ${ MODE }`;
		const page = await b.newPage( { viewport: { width, height: 900 }, locale: 'el-GR', deviceScaleFactor: 2, ...ua } );
		const errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		page.on( 'console', ( m ) => 'error' === m.type() && ! /Failed to load resource|Prefetch request denied/.test( m.text() ) && errors.push( m.text() ) );
		// Keeps the events themselves: the plugin stops them before any later listener.
		await page.addInitScript( () => { window.ev = {}; for ( const k of [ 'contextmenu', 'keydown', 'click' ] ) window.addEventListener( k, ( e ) => { window.ev[ k ] = e; }, true ); } );
		const res = await page.goto( URL, { waitUntil: 'load' } );
		t( `${ id }: page opens`, 200 === res.status(), res.status() );
		await page.screenshot( { path: `/shots/${ SITE }-${ name }-${ width }-${ MODE }.png` } );
		const trap = () => page.evaluate( () => {
			const a = document.querySelector( 'a[href*="/cp-"]' );
			if ( ! a ) return null;
			const r = a.getBoundingClientRect();
			const seen = r.right > 0 && r.bottom > 0 && r.left < innerWidth && r.width > 1 && 'hidden' !== getComputedStyle( a ).visibility;
			return { seen, tab: a.tabIndex, aria: !! a.closest( '[aria-hidden="true"]' ), wide: document.documentElement.scrollWidth - document.documentElement.clientWidth };
		} );
		let s = await trap();
		t( `${ id }: trap invisible, no Tab, hidden from screen readers, no horizontal scroll`, s && ! s.seen && -1 === s.tab && s.aria && s.wide <= 0, JSON.stringify( s ) );

		// Real mouse and keyboard; what was copied is pasted into a field of the page.
		const sel = () => page.evaluate( () => getSelection().toString() );
		const p = page.locator( 'p', { hasText: NEEDLE } ).first();
		const box = await p.boundingBox();
		const dragOver = async ( loc ) => {
			await loc.scrollIntoViewIfNeeded();
			const r = await loc.boundingBox();
			await page.mouse.move( r.x + 2, r.y + 8 ); await page.mouse.down(); await page.mouse.move( r.x + 90, r.y + 10, { steps: 6 } ); await page.mouse.up();
		};
		const paste = async () => { await page.fill( '#t-area', '' ); await page.focus( '#t-area' ); await page.keyboard.press( 'Control+v' ); return page.inputValue( '#t-area' ); };
		// First: once a field had the focus, Firefox selects nothing under user-select: none (also on a plain page).
		await dragOver( page.locator( 'p.pncp-allow' ) );
		const allowed = await sel(); await page.keyboard.press( 'Control+c' );
		t( `${ id }: .pncp-allow can be selected and copied`, allowed.length > 3 && ( await paste() ).trim() === allowed.trim(), allowed );
		await page.focus( '#t-input' ); await page.fill( '#t-input', 'field text' ); await page.keyboard.press( 'Control+a' ); await page.keyboard.press( 'Control+c' );
		t( `${ id }: copy and paste in input, textarea`, 'field text' === ( await paste() ) );
		await page.focus( '#t-edit' ); await page.keyboard.press( 'Control+a' ); await page.keyboard.press( 'Control+c' );
		t( `${ id }: copy from contenteditable`, ( await paste() ).includes( 'editable text' ) );
		await page.evaluate( () => { document.activeElement.blur(); getSelection().removeAllRanges(); } );
		await dragOver( p );
		const text = await sel();
		t( `${ id }: selection ${ ON ? 'blocked' : 'works' }`, ON ? '' === text : text.length > 3, text );
		if ( ! ON ) { await page.keyboard.press( 'Control+c' ); t( `${ id }: copy works`, ( await paste() ).length > 3 ); }

		await page.evaluate( () => {
			// The page's last word on a link: opens or not; then the test keeps the browser on the page.
			window.addEventListener( 'click', ( e ) => { window.linkBlocked = e.defaultPrevented; e.preventDefault(); } );
			document.activeElement.blur(); getSelection().removeAllRanges();
		} );
		await p.scrollIntoViewIfNeeded(); const at = await p.boundingBox();
		await page.mouse.click( at.x + 20, at.y + 8, { button: 'right' } );
		t( `${ id }: right click ${ ON ? 'blocked' : 'works' }`, ON === await page.evaluate( () => ev.contextmenu.defaultPrevented ) );
		await page.keyboard.press( 'Escape' );
		const key = ( k, sel ) => page.evaluate( ( [ k, sel ] ) => { const e = new KeyboardEvent( 'keydown', { key: k, code: 'Key' + k.toUpperCase(), ctrlKey: true, bubbles: true, cancelable: true } ); document.querySelector( sel ).dispatchEvent( e ); return e.defaultPrevented; }, [ k, sel ] );
		for ( const k of [ 'c', 's', 'u', 'p' ] ) t( `${ id }: Ctrl+${ k.toUpperCase() } ${ ON ? 'blocked' : 'works' }`, ON === await key( k, 'p' ) );
		t( `${ id }: Ctrl+C in a field works`, false === await key( 'c', '#t-input' ) );
		// Select all is never refused (keyboard and screen reader users), but the article is not in what it copies.
		await page.evaluate( () => { document.activeElement.blur(); getSelection().removeAllRanges(); } );
		await page.keyboard.press( 'Control+a' ); await page.keyboard.press( 'Control+c' );
		t( `${ id }: Ctrl+A, Ctrl+C ${ ON ? 'does not copy' : 'copies' } the article`, ON !== ( await paste() ).includes( NEEDLE ) );
		for ( const l of [ 'tel:', 'mailto:' ] ) { await page.locator( `a[href^="${ l }"]` ).first().click(); t( `${ id }: ${ l } link opens`, false === await page.evaluate( () => window.linkBlocked ) ); }

		if ( 1024 === width ) {
			await page.emulateMedia( { media: 'print' } );
			const vis = await p.isVisible();
			t( `${ id }: printing the page ${ ON ? 'blocked' : 'works' }`, ON !== vis );
			const inner = await page.evaluate( async () => {
				const f = document.createElement( 'iframe' ); f.srcdoc = '<p id="x">receipt</p>'; document.body.append( f );
				await new Promise( ( r ) => { f.onload = r; } );
				const x = f.contentDocument.getElementById( 'x' ); f.contentDocument.body.offsetHeight;
				return 'none' !== f.contentWindow.getComputedStyle( x ).display && ! f.contentDocument.body.className;
			} );
			t( `${ id }: printing from an iframe works`, inner );
			await page.emulateMedia( { media: 'screen' } );
			const [ pop ] = await Promise.all( [ page.waitForEvent( 'popup' ), page.evaluate( () => { const w = open( '', '_blank' ); w.document.write( '<p id="x">receipt</p>' ); w.document.close(); } ) ] );
			await pop.emulateMedia( { media: 'print' } );
			t( `${ id }: printing from a new window works`, await pop.locator( '#x' ).isVisible() );
			await pop.close();
			// Β2: no CSS of the plugin or the theme at all.
			await page.evaluate( () => document.querySelectorAll( 'style, link[rel=stylesheet]' ).forEach( ( e ) => e.remove() ) );
			s = await trap();
			t( `${ id }: without any CSS the trap stays invisible, no scroll from it`, s && ! s.seen, JSON.stringify( s ) );
			let hit = false;
			for ( let i = 0; i < 80 && ! hit; i++ ) { await page.keyboard.press( 'Tab' ); hit = await page.evaluate( () => !! document.activeElement && /\/cp-/.test( document.activeElement.href || '' ) ); }
			t( `${ id }: Tab never reaches the trap`, ! hit );
		}
		t( `${ id }: no JavaScript errors`, 0 === errors.length, errors.join( ' | ' ) );
		await page.close();
	}
	await b.close();
}
process.exit( fails ? 1 : 0 );
