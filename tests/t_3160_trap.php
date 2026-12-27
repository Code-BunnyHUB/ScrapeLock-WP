<?php
/**
 * ScrapeLock 3.16.0 — η παγίδα για bots: κενός και κρυμμένος σύνδεσμος, ποιος αποκλείεται, διεύθυνση που αλλάζει,
 * robots.txt, αυτοέλεγχος. Στους browsers και με πραγματικούς crawlers: docker/trap.sh.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 php t_3160_trap.php
 *
 * Μόνο σε WordPress δοκιμών· οι ρυθμίσεις επανέρχονται στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = getenv( 'BASE' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '203.0.113.51';
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function call( $method, ...$args ) {
	$m = new ReflectionMethod( 'PNCP_Trap', $method );
	PHP_VERSION_ID < 80100 && $m->setAccessible( true );
	return $m->invoke( null, ...$args );
}
function req( $path, $ip, $headers = array(), $cookies = array() ) { // curl: WordPress signs its own requests, and those are never blocked.
	global $base;
	$h = array( 'X-Test-IP: ' . $ip );
	foreach ( $headers as $k => $v ) {
		$h[] = $k . ': ' . $v;
	}
	$pairs = array();
	foreach ( $cookies as $k => $v ) {
		$pairs[] = $k . '=' . rawurlencode( $v );
	}
	$pairs && $h[] = 'Cookie: ' . implode( '; ', $pairs );
	$ch  = curl_init( $base . $path );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30 ) );
	$out  = (string) curl_exec( $ch );
	$size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	wp_cache_flush();
	PNCP_Log::reset_cache();
	return array( (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), preg_match( '/^x-robots-tag:.*$/mi', substr( $out, 0, $size ), $m ) ? $m[0] : '', substr( $out, $size ) );
}
$keep  = get_option( PNCP_OPTION );
$set   = static function ( $more ) use ( $keep ) {
	update_option( PNCP_OPTION, array_merge( (array) $keep, array( 'enabled' => 1, 'trap_enabled' => 1, 'monitor_mode' => 0, 'monitor_until' => 0, 'ban_strikes' => 3, 'ban_minutes' => 60, 'rate_limit' => 0, 'reputation' => 0, 'block_headless' => 0 ), $more ) );
	PNCP_Options::flush();
};
$set( array() );
$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '\\_transient\\_%pncp\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%pncp\\_%'" );
$GLOBALS['wpdb']->query( 'DELETE FROM ' . PNCP_Log::kv_table() );
PNCP_Log::unban_all();
PNCP_Log::clear();
delete_option( 'pncp_server_ips' );
wp_cache_flush();
PNCP_Trap::learn();
$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
$safari = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
$lang   = array( 'Accept-Language' => 'el-GR,el;q=0.9', 'Accept' => 'text/html,*/*;q=0.8' );
$nav    = array( 'Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document' );
$trap   = (string) wp_parse_url( home_url( PNCP_Trap::path() ), PHP_URL_PATH );
$real   = array( 0, '', '' );
$banned = static function ( $ip, $ua, $headers = array(), $times = 1, $cookies = array(), $path = '' ) use ( $trap, &$real ) {
	for ( $i = 0; $i < $times; $i++ ) {
		$real = req( '' === $path ? $trap : $path, $ip, array( 'User-Agent' => $ua ) + $headers, $cookies );
	}
	return PNCP_Log::is_banned( $ip );
};

/* ---------- 1, 2, 6. Ο σύνδεσμος στη σελίδα ---------- */
list( $code, , $body ) = req( '/', '198.51.100.10', array( 'User-Agent' => $chrome ) + $lang );
t( 'the home page has one trap', 200 === $code && 1 === substr_count( $body, 'class="pncp-hp"' ), $code . ' ' . substr_count( $body, 'class="pncp-hp"' ) );
preg_match( '~(<div class="pncp-hp"[^>]*>)(?:<dialog>)(<a [^>]*>)(.*?)</a></dialog></div>~s', $body, $m );
t( 'the link has no text at all', isset( $m[3] ) && '' === $m[3] );
t( 'the box is hidden in four ways', isset( $m[1] ) && 4 === preg_match_all( '/ hidden(?= )| inert(?= )| aria-hidden="true"| style="display:none!important"/', $m[1] ), $m[1] ?? '' );
t( 'the link: no Tab, nofollow, no preloading', isset( $m[2] ) && strpos( $m[2], 'tabindex="-1"' ) && strpos( $m[2], 'nofollow' ) && strpos( $m[2], 'data-no-instant' ) && strpos( $m[2], 'no-prefetch no-prerender' ) );
t( 'the old word is gone', false === strpos( $body, '>Archive</a>' ) && false === strpos( $body, '>Αρχείο</a>' ) );
$inside = static function ( $html, $closing ) {
	return (bool) preg_match( '~pncp-hp.*</a></dialog></div>' . $closing . '\s*$~s', $html );
};
$printed = new ReflectionProperty( 'PNCP_Trap', 'printed' );
PHP_VERSION_ID < 80100 && $printed->setAccessible( true );
$GLOBALS['wp_actions']['template_redirect'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on a page.
$fresh = static function () use ( $printed ) {
	$printed->setValue( null, false );
};
$fresh();
t( 'block theme: inside the footer', $inside( PNCP_Trap::in_footer( '<footer class="wp-block-template-part"><p>x</p></footer>', array( 'attrs' => array( 'slug' => 'footer' ) ) ), '</footer>' ) );
t( 'only once on a page', '<footer></footer>' === PNCP_Trap::in_footer( '<footer></footer>', array( 'attrs' => array( 'slug' => 'footer' ) ) ) );
$fresh();
t( 'not in another part of the template', '<header></header>' === PNCP_Trap::in_footer( '<header></header>', array( 'attrs' => array( 'slug' => 'header' ) ) ) );
$menu = (object) array( 'container' => 'nav', 'echo' => true );
t( 'a menu before the page has started is left alone', '<nav></nav>' === PNCP_Trap::in_menu( '<nav></nav>', $menu ) );
$GLOBALS['wp_actions']['wp_head'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As after wp_head().
t( 'classic theme: inside the box of the menu', $inside( PNCP_Trap::in_menu( '<nav><ul><li>a</li></ul></nav>', $menu ), '</nav>' ) );
$fresh();
t( 'a menu that is not printed gets nothing (the trap would be lost)', '<nav></nav>' === PNCP_Trap::in_menu( '<nav></nav>', (object) array( 'container' => 'nav', 'echo' => false ) ) );
ob_start();
PNCP_Trap::at_the_end();
PNCP_Trap::at_the_end();
t( 'neither: once at the end of the page', 1 === substr_count( ob_get_clean(), 'pncp-hp' ) );

/* ---------- 3. Κανείς δεν το ανοίγει μόνος του ---------- */
$ex = PNCP_Trap::exclude_speculation( array( '/x' ) );
t( 'speculation rules: every address is left out', 5 === count( $ex ) && in_array( PNCP_Trap::path() . '*', $ex, true ) );
t( 'WP Rocket and Flying Pages lists', in_array( PNCP_Trap::path(), apply_filters( 'rocket_preload_links_exclude_uris', array() ), true ) && in_array( PNCP_Trap::path(), apply_filters( 'option_flying_pages_config_ignore_keywords', array( 'a' ), 'x' ), true ) && false === PNCP_Trap::exclude_words( false ) );
foreach ( array( 'Sec-Purpose' => 'prefetch;prerender', 'Purpose' => 'prefetch', 'X-Moz' => 'prefetch' ) as $h => $v ) {
	t( "$h: $v is not counted, also without Sec-Fetch", ! $banned( '198.51.100.11', $chrome, array( $h => $v ), 4 ) );
}

/* ---------- 4. Άνθρωποι ---------- */
t( 'a click by mistake: no ban', ! $banned( '198.51.100.12', $chrome, $lang + $nav + array( 'Sec-Fetch-User' => '?1' ) ) );
t( 'the page is in plain words, with a way home, and noindex', 403 === $real[0] && false !== strpos( $real[2], esc_html__( 'This page is not for visitors', 'scrapelock' ) ) && false !== strpos( $real[2], 'href="' . esc_url( home_url( '/' ) ) . '"' ) && false !== strpos( (string) $real[1], 'noindex' ), $real[0] . ' ' . substr( wp_strip_all_tags( $real[2] ), 0, 80 ) );
t( 'a click in Safari, which never says that it was a click: no ban', ! $banned( '198.51.100.13', $safari, $lang + $nav ) );
t( '... a program that opens it three times as Safari is', $banned( '198.51.100.13', $safari, $lang + $nav, 2 ) );
t( 'an old browser without Sec-Fetch: no ban', ! $banned( '198.51.100.14', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_13) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/12.0 Safari/605.1.15', $lang, 2 ) );
$uid = wp_insert_user( array( 'user_login' => 'trap3160', 'user_pass' => wp_generate_password(), 'user_email' => 'trap3160@example.com', 'role' => 'subscriber' ) );
$exp = time() + 3600;
$ck  = array( LOGGED_IN_COOKIE => wp_generate_auth_cookie( $uid, $exp, 'logged_in', WP_Session_Tokens::get_instance( $uid )->create( $exp ) ) );
t( 'a signed-in subscriber who opens it like a program: no ban', ! $banned( '198.51.100.15', 'python-requests/2.32', array(), 1, $ck ) && 403 === $real[0], (string) $real[0] );
$_SERVER['HTTP_USER_AGENT'] = $chrome;
$hv = PNCP_Human::cookie_value( '198.51.100.16' );
t( 'someone who passed the human check: no ban', ! $banned( '198.51.100.16', $chrome, $lang + $nav, 1, array( PNCP_Human::COOKIE => $hv ) ) );
t( '... the same request without the cookie is a program', $banned( '198.51.100.16', $chrome, $lang + $nav ) );
t( 'someone else\'s cookie does not help', $banned( '198.51.100.17', $chrome, $lang + $nav, 1, array( PNCP_Human::COOKIE => $hv ) ) );

/* ---------- Προγράμματα ---------- */
t( 'a script: ban at once', $banned( '198.51.100.20', 'python-requests/2.32' ) );
t( 'a script that calls itself Chrome (no Accept-Language): ban at once', $banned( '198.51.100.21', $chrome ) );
t( 'a copier that says it is "compatible": ban at once', $banned( '198.51.100.22', 'Mozilla/4.5 (compatible; HTTrack 3.0x; Windows 98)', $lang ) );
t( 'every header of Chrome copied: ban at once', $banned( '198.51.100.23', $chrome, $lang + $nav ) );
t( 'from another site (an image, a link): no ban', ! $banned( '198.51.100.24', $chrome, $lang + array( 'Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Dest' => 'image' ), 4 ) );
$log = PNCP_Log::summary( 1 );
t( 'and it is in the log', ! empty( $log['reasons']['trap'] ) );

/* ---------- 5. Καλές μηχανές ---------- */
t( 'the real Googlebot: no ban', ! $banned( '66.249.64.7', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', array( 'X-Test-RDNS' => 'crawl-66-249-64-7.googlebot.com', 'X-Test-FDNS' => '66.249.64.7' ), 3 ) );
t( 'someone else who says he is Googlebot: ban', $banned( '198.51.100.29', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', array( 'X-Test-RDNS' => 'host.example.net' ) ) );
list( , , $robots ) = req( '/robots.txt', '198.51.100.30', array( 'User-Agent' => $chrome ) + $lang );
$listed = 0;
foreach ( PNCP_Trap::paths() as $p ) {
	$listed += false !== strpos( $robots, 'Disallow: ' . wp_parse_url( home_url( $p ), PHP_URL_PATH ) ) ? 1 : 0;
}
t( 'robots.txt: today\'s address, the one before, the next one and the old one', 4 === $listed, (string) $listed );
list( , , $map ) = req( '/wp-sitemap.xml', '198.51.100.30', array( 'User-Agent' => $chrome ) + $lang );
t( 'not in the sitemap', false === strpos( $map, '/cp-' ) );

/* ---------- 7. Η διεύθυνση αλλάζει ---------- */
$now = call( 'period' );
$all = array( call( 'make', $now - 2 ), call( 'make', $now - 1 ), call( 'make', $now ), call( 'make', $now + 1 ), call( 'make', $now + 2 ), call( 'make', null ) );
t( 'each period has an address of its own', 6 === count( array_unique( $all ) ) && PNCP_Trap::path() === $all[2] );
t( 'the last one, today\'s, the next one and the old one are traps; earlier and later ones are not', array( false, true, true, true, false, true ) === array_map( array( 'PNCP_Trap', 'is_trap' ), $all ) );
t( 'with or without a slash, any case, with more after it; nothing else', PNCP_Trap::is_trap( strtoupper( untrailingslashit( $all[2] ) ) ) && PNCP_Trap::is_trap( $all[2] . 'x/' ) && ! PNCP_Trap::is_trap( '/cp-news/' ) && ! PNCP_Trap::is_trap( '/' ) );
t( 'a page from a cache of last month still catches', $banned( '198.51.100.25', 'python-requests/2.32', array(), 1, array(), (string) wp_parse_url( home_url( $all[1] ), PHP_URL_PATH ) ) );
t( 'a robots.txt with hand-made lines (a file): the address does not change', false === has_filter( 'pncp_trap_rotate' ) );
$file = ABSPATH . 'robots.txt';
if ( ! file_exists( $file ) ) {
	file_put_contents( $file, "User-agent: *\nDisallow:" . ' ' . $all[5] . "\n" );
	PNCP_Trap::learn();
	list( , , $html ) = req( '/', '198.51.100.10', array( 'User-Agent' => $chrome ) + $lang );
	unlink( $file );
	PNCP_Trap::learn();
	t( '... and the page has the one that is in the file', 1 === preg_match( '~class="pncp-hp"[^>]*><dialog><a href="([^"]+)"~', $html, $m ) && home_url( $all[5] ) === $m[1], $m[1] ?? '' );
}

/* ---------- 8. Αυτοέλεγχος ---------- */
$ok = PNCP_Trap::html();
$v  = array(
	'as printed'                          => array( $ok, 'hidden' ),
	'minified, no quotes'                 => array( str_replace( array( '"pncp-hp"', '"true"', '"-1"' ), array( 'pncp-hp', 'true', '-1' ), $ok ), 'hidden' ),
	'the style attribute removed'         => array( str_replace( ' style="display:none!important"', '', $ok ), 'hidden' ),
	'the dialog removed'                  => array( str_replace( array( '<dialog>', '</dialog>' ), '', $ok ), 'hidden' ),
	'the hidden attribute removed'        => array( str_replace( ' hidden inert', '', $ok ), 'hidden' ),
	'both removed'                        => array( str_replace( array( ' hidden inert', ' style="display:none!important"' ), '', $ok ), 'visible' ),
	'something wrote a text in it'        => array( str_replace( '></a>', '>Link</a>', $ok ), 'visible' ),
	'the link taken out of its box'       => array( '<p><a href="' . home_url( PNCP_Trap::path() ) . '"></a></p>', 'visible' ),
	'a page of an older version'          => array( '<a href="' . home_url( $all[5] ) . '" class="pncp-hp" style="position:absolute">Archive</a>', 'old' ),
	'no trap, another link that is alike' => array( '<a href="/cp-0123456789/">x</a>', 'none' ),
);
foreach ( $v as $label => $row ) {
	t( "self-check: $label = {$row[1]}", PNCP_Trap::verdict( '<p>a</p>' . $row[0] . '<p>b</p>' ) === $row[1], PNCP_Trap::verdict( $row[0] ) );
}
$page  = '';
$mails = array();
add_filter( 'pre_http_request', static function ( $r, $a, $u ) use ( &$page ) {
	return array( 'headers' => array( 'content-type' => 'text/html' ), 'body' => $page, 'response' => array( 'code' => '' === $page ? 503 : 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
add_filter( 'pre_wp_mail', static function ( $r, $m ) use ( &$mails ) {
	$mails[] = $m;
	return true;
}, 10, 2 );
$page = '<html>' . $ok . '</html>';
t( 'Site Health: hidden is good, and nothing changes', 'good' === PNCP_Trap::health_test()['status'] && ! empty( PNCP_Options::stored()['trap_enabled'] ) );
$page = '';
t( 'the page cannot be read: said, not turned off', 'recommended' === PNCP_Trap::health_test()['status'] && ! empty( PNCP_Options::stored()['trap_enabled'] ) );
$before = PNCP_Options::stored();
$page   = '<html>' . $v['something wrote a text in it'][0] . '</html>';
do_action( PNCP_Ip::CRON . '_x' ); // Nothing: only the real daily event runs the check.
t( 'the check is on the daily event', 30 === has_action( PNCP_Ip::CRON, array( 'PNCP_Trap', 'check' ) ) );
t( 'visible: turned off', 'visible' === PNCP_Trap::check() && empty( PNCP_Options::stored()['trap_enabled'] ) );
$after = PNCP_Options::stored();
unset( $before['trap_enabled'], $after['trap_enabled'] );
t( '... no other setting changed', $before == $after ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
t( '... one email to the administrator', 1 === count( $mails ) && get_option( 'admin_email' ) === $mails[0]['to'], (string) count( $mails ) );
PNCP_Trap::check();
t( '... and only one', 1 === count( $mails ) );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
ob_start();
PNCP_Trap::notice();
t( '... and a notice', false !== strpos( ob_get_clean(), 'notice-warning' ) );
wp_set_current_user( $uid );
ob_start();
PNCP_Trap::notice();
t( '... for administrators only', '' === ob_get_clean() );
wp_set_current_user( 0 );
$set( array() );
ob_start();
PNCP_Trap::notice();
t( 'on again: no notice', '' === ob_get_clean() );

/* ---------- 9. Διακόπτης, «Μόνο παρακολούθηση» ---------- */
remove_all_filters( 'pre_http_request' );
$set( array( 'trap_enabled' => 0 ) );
list( , , $html ) = req( '/', '198.51.100.10', array( 'User-Agent' => $chrome ) + $lang );
t( 'off: no link and no ban', false === strpos( $html, 'pncp-hp' ) && ! $banned( '198.51.100.26', 'python-requests/2.32' ) && 404 === $real[0], (string) $real[0] );
$set( array( 'monitor_mode' => 1 ) );
t( '"Monitor only": no ban', ! $banned( '198.51.100.27', 'python-requests/2.32' ) );

/* ---------- Άλλη διόρθωση της έκδοσης: το αρχείο του πρώιμου ελέγχου ---------- */
$ips  = array( '45.90.10.12', '45.90.10.20' );
$json = array();
add_filter( 'pncp_server_ips', static function () use ( &$ips ) {
	return $ips;
} );
foreach ( array( 0, 1 ) as $i ) {
	$json[] = PNCP_Precheck::config_json();
	$ips    = array_reverse( $ips );
}
t( 'DNS gives the addresses of the site in another order: the same pre-cache file', $json[0] === $json[1] && false !== strpos( $json[0], '45.90.10.20' ) );

update_option( PNCP_OPTION, $keep );
delete_option( PNCP_Trap::OFF );
delete_option( PNCP_Trap::ROTATES );
PNCP_Log::unban_all();
wp_delete_user( $uid );
echo $fails ? "\n$fails FAILED\n" : "\nOK\n";
exit( $fails ? 1 : 0 );
