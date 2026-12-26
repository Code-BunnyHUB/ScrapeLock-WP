// Γ1: a clean install by uploading the zip in wp-admin, then activate.
import { chromium } from 'playwright';
const H = 'http://s1.test', b = await chromium.launch(), page = await b.newPage(); let ok = false;
await page.goto( H + '/wp-login.php' ); await page.fill( '#user_login', 'admin' ); await page.fill( '#user_pass', 'admin' );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
await page.goto( H + '/wp-admin/plugin-install.php?tab=upload' );
await page.setInputFiles( 'input[name=pluginzip]', '/plugin.zip' );
await Promise.all( [ page.waitForNavigation(), page.click( '#install-plugin-submit' ) ] );
await Promise.all( [ page.waitForNavigation(), page.click( 'a.button-primary[href*="action=activate"]' ) ] );
await page.goto( H + '/wp-admin/plugins.php' ); ok = await page.locator( 'tr.active[data-plugin="scrapelock/scrapelock.php"]' ).count() === 1;
console.log( ( ok ? 'PASS' : 'FAIL' ) + ' clean install by upload in wp-admin, active' );
await b.close(); process.exit( ok ? 0 : 1 );
