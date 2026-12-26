// ScrapeLock 3.14.3 — protect.css / protect.js, the readable and the minified files, in a real Chromium.
// No WordPress needed:  CHROMIUM=/path/to/chrome node protect3143.mjs [folder of the plugin]
import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';

const dir = process.argv[ 2 ] || new URL( '../..', import.meta.url ).pathname;
let fails = 0;
const t = ( label, ok, extra = '' ) => {
	fails += ok ? 0 : 1;
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + label + ( ! ok && extra !== '' ? `  [${ extra }]` : '' ) );
};
const browser = await chromium.launch( { executablePath: process.env.CHROMIUM || undefined } );
for ( const min of [ '', '.min' ] ) {
	const css = readFileSync( `${ dir }/assets/css/protect${ min }.css`, 'utf8' );
	const js = readFileSync( `${ dir }/assets/js/protect${ min }.js`, 'utf8' );
	const name = min ? 'min: ' : 'src: ';
	const open = async ( cfg, classes ) => {
		const page = await browser.newPage();
		page.on( 'pageerror', ( e ) => t( name + 'no script error', false, e.message ) );
		const config = Object.assign( { copyMode: 'block', contextMenu: 1, imageDrag: 1, textDrag: 1, selection: 1, shortcuts: 1, devtools: 1, showMessage: 1, message: 'No', printMode: 'allow', minChars: 0, siteName: 'S', sourceTitle: 'T', sourceUrl: 'https://example.com/', i18n: { source: 'Source', printBlock: 'x' } }, cfg );
		await page.setContent( `<!doctype html><html><head><style>${ css }</style><script>window.pncpConfig=${ JSON.stringify( config ) }</script><script>${ js }</script></head>
<body class="pncp-protected ${ classes }"><p id="text">Protected text of the page</p><img id="img" width="20" height="20" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">
<input id="field" value="abc"><button id="copy">Copy link</button> <a id="tel" href="tel:+302101234567">Call</a> <a id="page" href="#x">Page</a>
<script>
window.log = [];
document.getElementById('copy').addEventListener('click', function () {
	var s = document.createElement('span'); s.textContent = 'COUPON10'; s.style.userSelect = 'text'; document.body.appendChild(s);
	var r = document.createRange(); r.selectNodeContents(s); var g = getSelection(); g.removeAllRanges(); g.addRange(r);
	document.execCommand('copy'); s.remove(); });
document.addEventListener('copy', function (e) { log.push(getSelection().toString()); });
document.getElementById('tel').addEventListener('click', function (e) { e.preventDefault(); });
</script></body></html>` );
		return page;
	};
	const drag = ( page ) => page.evaluate( () => getComputedStyle( document.getElementById( 'img' ) ).webkitUserDrag );
	let page = await open( { imageDrag: 0 }, 'pncp-no-select' );
	t( name + 'image dragging allowed when its setting is off', 'none' !== await drag( page ), await drag( page ) );
	await page.close();
	page = await open( {}, 'pncp-no-select pncp-no-img-save' );
	t( name + 'image dragging blocked when its setting is on', 'none' === await drag( page ) );

	await page.click( '#copy' );
	t( name + 'a "Copy link" button of the page copies', 'COUPON10' === ( await page.evaluate( () => log.join() ) ), await page.evaluate( () => log.join() ) );
	await page.waitForTimeout( 50 );
	const copied = () => page.evaluate( () => {
		log.length = 0;
		getSelection().selectAllChildren( document.getElementById( 'text' ) );
		const e = new ClipboardEvent( 'copy', { bubbles: true, cancelable: true, clipboardData: new DataTransfer() } );
		document.getElementById( 'text' ).dispatchEvent( e );
		return ! e.defaultPrevented;
	} );
	t( name + 'the text itself is still not copied after it', ! await copied() );
	t( name + 'nor inside a click made by a script', ! await page.evaluate( () => {
		let ok = false;
		document.body.addEventListener( 'click', () => {
			const e = new ClipboardEvent( 'copy', { bubbles: true, cancelable: true } );
			document.getElementById( 'text' ).dispatchEvent( e );
			ok = ! e.defaultPrevented;
		}, { once: true } );
		document.body.click();
		return ok;
	} ) );
	await page.close();

	page = await open( { copyMode: 'attribution' }, '' );
	await page.click( '#copy' );
	t( name + 'attribution: the button copies its own text', 'COUPON10' === ( await page.evaluate( () => log.join() ) ) );
	await page.close();

	page = await open( { blur: 1 }, '' );
	const blurs = () => page.evaluate( () => {
		window.dispatchEvent( new Event( 'blur' ) );
		const on = document.documentElement.classList.contains( 'pncp-blurred' );
		window.dispatchEvent( new Event( 'focus' ) );
		return on;
	} );
	t( name + 'blur: another window blurs the page', await blurs() );
	await page.click( '#page' );
	t( name + 'blur: still after a click on an ordinary link', await blurs() );
	await page.click( '#tel' );
	t( name + 'blur: not when a tel: link opens its app', ! await blurs() );
	await page.waitForTimeout( 1600 );
	t( name + 'blur: on again a little later', await blurs() );
	await page.keyboard.press( 'Control+f' );
	t( name + 'blur: not when the find bar opens', ! await blurs() );
	const filter = ( cls ) => page.evaluate( ( c ) => {
		document.body.className = 'pncp-protected ' + c;
		document.documentElement.classList.add( 'pncp-blurred' );
		return getComputedStyle( document.getElementById( 'text' ) ).filter;
	}, cls );
	t( name + 'blur: on the screen', ( await filter( '' ) ).includes( 'blur' ) );
	await page.emulateMedia( { media: 'print' } );
	t( name + 'blur: printing allowed prints clear', 'none' === await filter( '' ), await filter( '' ) );
	t( name + 'blur: printing off stays blurred', ( await filter( 'pncp-print-block' ) ).includes( 'blur' ) );
	await page.close();
}
await browser.close();
console.log( fails ? `\n${ fails } FAIL` : '\nALL PASS' );
process.exit( fails ? 1 : 0 );
