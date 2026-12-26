<?php
/**
 * ScrapeLock 3.14.3 — sign-in, signatures, settings, verification files: the fixes of this release, on a real WordPress.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:port php t_3143_seal_login.php
 *
 * Only on a test WordPress (a web server with tests/lib/router.php for the L checks); the settings go back at the end.
 * On a multisite with subfolders only the M checks run.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once PNCP_DIR . 'includes/class-pncp-precheck-runtime.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function call( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
$before = get_option( PNCP_OPTION );
$server = $_SERVER;
$set    = static function ( $s ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'monitor_mode' => 0 ), $s ) );
	PNCP_Options::flush();
	PNCP_Login::flush();
	PNCP_Ip::reset();
};
$messages = static function () {
	$out                           = implode( "\n", wp_list_pluck( (array) ( $GLOBALS['wp_settings_errors'] ?? array() ), 'message' ) );
	$GLOBALS['wp_settings_errors'] = array();
	return $out;
};

/* ---------- M: a network with subfolders ---------- */
if ( is_multisite() ) {
	$set( array( 'login_slug' => 'my-door' ) );
	$home = home_url();
	t( 'M this site\'s own sign-in link: the custom address', "$home/my-door/?x=1" === PNCP_Login::rewrite( "$home/wp-login.php?x=1" ), PNCP_Login::rewrite( "$home/wp-login.php?x=1" ) );
	t( 'M a link relative to the page: the custom address', false !== strpos( PNCP_Login::rewrite( 'wp-login.php?x=1' ), '/my-door/' ) );
	t( 'M the sign-in link of another site of the network is left as it is', "$home/shop/wp-login.php" === PNCP_Login::rewrite( "$home/shop/wp-login.php" ), PNCP_Login::rewrite( "$home/shop/wp-login.php" ) );
	update_option( PNCP_OPTION, $before );
	echo $fails ? "$fails failed\n" : "all passed\n";
	exit( $fails ? 1 : 0 );
}

/* ---------- L: failed sign-ins on a shared IP ---------- */
$base = rtrim( (string) getenv( 'BASE' ), '/' );
$req  = static function ( $path, $ip, $post = null ) use ( $base ) {
	$ch = curl_init( $base . $path );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/149.0.0.0 Safari/537.36', CURLOPT_HTTPHEADER => array( "X-Test-IP: $ip", 'Accept: text/html', 'Accept-Language: en', 'Sec-Fetch-Mode: navigate' ) ) );
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( $post ) );
	}
	$body = (string) curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	return array( $code, $body );
};
$name = 'sl' . strtolower( wp_generate_password( 8, false ) );
$uid  = wp_create_user( $name, 'right-password-1', "$name@example.com" );
$net  = '198.' . wp_rand( 18, 19 ) . '.' . wp_rand( 1, 250 ) . '.';
$try  = static function ( $ip, $user, $pass, $url = '/wp-login.php' ) use ( $req ) {
	list( $code, $body ) = $req( $url, $ip, array( 'log' => $user, 'pwd' => $pass, 'wp-submit' => 'x' ) );
	return 302 === $code && false !== stripos( $body, 'wordpress_logged_in_' ) ? 'in' : ( false !== strpos( $body, 'Too many failed' ) ? 'refused' : ( 403 === $code ? '403' : 'wrong' ) );
};
if ( '' !== $base && $uid && ! is_wp_error( $uid ) ) {
	$set( array( 'login_max' => 3, 'login_user_max' => 4, 'login_user_email' => 0, 'early_mode' => 0 ) );
	$ip = $net . '7';
	t( 'L the owner signs in', 'in' === $try( $ip, $name, 'right-password-1' ) );
	for ( $i = 0; $i < 3; $i++ ) {
		$try( $ip, 'colleague-' . $name, "wrong$i" );
	}
	t( 'L a colleague\'s failures on the same IP block it', isset( PNCP_Log::active_bans( 0 )[ $ip ] ) );
	$r = $req( '/wp-login.php', $ip );
	t( 'L the sign-in page opens for the owner\'s IP', 200 === $r[0] && false !== strpos( $r[1], 'name="pwd"' ), (string) $r[0] );
	t( 'L … and the right password signs in', 'in' === $try( $ip, $name, 'right-password-1' ) );
	t( 'L … but no other account can sign in from the blocked IP', 'refused' === $try( $ip, 'colleague-' . $name, 'x' ) );
	$r = $req( '/', $ip );
	t( 'L … and the rest of the site stays closed to it', 403 === $r[0], (string) $r[0] );

	// Someone on that IP who knows the username: a few guesses, then nothing, not even the right one.
	$got = array();
	for ( $i = 0; $i < 7; $i++ ) {
		$got[] = $try( $ip, $name, "guess$i" );
	}
	t( 'L guessing the known account from the shared IP stops at the limit of the account', array( 'wrong', 'wrong', 'wrong', 'wrong', 'refused', 'refused', 'refused' ) === $got, implode( ',', $got ) );
	t( 'L … also with the right password, until the pause ends', 'refused' === $try( $ip, $name, 'right-password-1' ) );

	// Without the pause of usernames, the IP's limit stops it.
	PNCP_Log::unban( $ip );
	PNCP_Login::unlock_user( $name );
	PNCP_Log::cache_delete( 'pncp_lfk_' . md5( $uid . '|' . PNCP_Ip::limit_key( $ip ) ) );
	$set( array( 'login_max' => 3, 'login_user_max' => 0, 'login_user_email' => 0 ) );
	$got = array();
	for ( $i = 0; $i < 9; $i++ ) {
		$got[] = $try( $ip, $name, "again$i" );
	}
	t( 'L no pause of usernames: the IP is blocked in the end, for the known account too', 'refused' === end( $got ) && 'wrong' === $got[2], implode( ',', $got ) );

	// An IP nobody signed in from.
	$set( array( 'login_max' => 3, 'login_user_max' => 100, 'login_user_email' => 0 ) );
	$ip = $net . '8';
	for ( $i = 0; $i < 3; $i++ ) {
		$try( $ip, $name, "far$i" );
	}
	$r = $req( '/wp-login.php', $ip );
	t( 'L an IP nobody signed in from: refused at the door, as before', 403 === $r[0], (string) $r[0] );
	// Blocked for something else than sign-ins: stays out.
	$ip = $net . '9';
	$try( $ip, $name, 'right-password-1' );
	PNCP_Log::ban( $ip, 10, 'ban' );
	$r = $req( '/wp-login.php', $ip );
	t( 'L a known IP blocked for another reason: refused, as before', 403 === $r[0], (string) $r[0] );

	// The custom address with the early check, from a blocked IP.
	$set( array( 'login_max' => 3, 'login_user_max' => 4, 'login_user_email' => 0, 'login_slug' => 'my-door', 'early_mode' => 1 ) );
	t( 'L the early check is in place', PNCP_Early::installed() );
	$ip = $net . '10';
	PNCP_Log::ban( $ip, 10, 'login' );
	$link = static function () use ( $uid ) {
		$token = wp_generate_password( 32, false, false );
		update_user_meta( $uid, PNCP_Login::UNLOCK_META, array( 'hash' => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ), 'until' => time() + 600, 'sent' => time() ) );
		return "?pncp_unlock=$token&u=$uid";
	};
	$r = $req( '/my-door/' . $link(), $ip );
	t( 'L early check: the unlock link at the custom address works from a blocked IP', 302 === $r[0] && false !== strpos( $r[1], 'pncp_unlocked=1' ), (string) $r[0] );
	$ip = $net . '11';
	PNCP_Log::ban( $ip, 10, 'login' );
	$r = $req( '/my-door/', $ip );
	t( 'L early check: the page itself stays closed to a blocked IP', 403 === $r[0], (string) $r[0] );
	$r = $req( '/', $ip );
	t( 'L early check: the other pages too', 403 === $r[0], (string) $r[0] );
	$c = PNCP_Precheck::config();
	foreach ( array( '/my-door/?pncp_unlock=x' => false, '/my-door' => false, '/my-doors/' => true, '/' => true ) as $uri => $want ) {
		$_SERVER['REQUEST_URI'] = $uri;
		t( "L pre-cache check: $uri " . ( $want ? 'is checked' : 'is left to WordPress' ), $want === PNCP_Precheck_Runtime::applies( $c ) );
	}
	$_SERVER = $server;
	$set( array( 'early_mode' => 0 ) );
	PNCP_Early::remove();
} else {
	echo "SKIP L: BASE is not set\n";
}

/* ---------- A: application passwords ---------- */
$set( array( 'login_max' => 5, 'login_user_max' => 100 ) );
$as = static function ( $ip ) {
	$_SERVER['REMOTE_ADDR']    = $ip;
	$_SERVER['HTTP_X_TEST_IP'] = $ip;
	PNCP_Ip::reset();
};
$count = static function ( $ip ) {
	PNCP_Login::flush_pending();
	return (int) PNCP_Log::cache_get( 'pncp_lfi_' . md5( PNCP_Ip::limit_key( $ip ) ) );
};
$rest = static function ( $user, $pass ) {
	$_SERVER['PHP_AUTH_USER'] = $user;
	$_SERVER['PHP_AUTH_PW']   = $pass;
	do_action( 'application_password_failed_authentication', new WP_Error( 'invalid_username', 'x' ) );
	PNCP_Login::flush_pending();
};
$ip = $net . '20';
$as( $ip );
for ( $i = 0; $i < 6; $i++ ) {
	$rest( 'staging', 'the-server-password' );
}
t( 'A the web server\'s own password with every REST request: one failure, no block', 1 === $count( $ip ) && ! PNCP_Log::is_banned( $ip ), (string) $count( $ip ) );
$ip = $net . '21';
$as( $ip );
for ( $i = 0; $i < 5; $i++ ) {
	$rest( 'staging', "guess$i" );
}
t( 'A different passwords: each counts, and the IP is blocked', isset( PNCP_Log::active_bans( 0 )[ $ip ] ) );
$ip = $net . '22';
$as( $ip );
$_SERVER['PHP_AUTH_USER'] = 'nobody-' . $name;
$_SERVER['PHP_AUTH_PW']   = 'x';
$app                      = static function ( $user ) {
	do_action( 'application_password_failed_authentication', new WP_Error( 'incorrect_password', 'x' ) );
	return $user;
};
add_filter( 'authenticate', $app, 20 );
wp_authenticate( 'nobody-' . $name, 'x' );
remove_filter( 'authenticate', $app, 20 );
t( 'A one wrong password over XML-RPC is one failure', 1 === $count( $ip ), (string) $count( $ip ) );
$_SERVER = $server;
PNCP_Ip::reset();

/* ---------- K: known IPs, Site Health ---------- */
$as( $net . '30' );
update_user_meta( $uid, PNCP_Login::KNOWN_META, array( 'old' => time() - 200 * DAY_IN_SECONDS, 'new' => time() - DAY_IN_SECONDS ) );
PNCP_Login::on_login( $name, get_user_by( 'id', $uid ) );
$known = get_user_meta( $uid, PNCP_Login::KNOWN_META, true );
t( 'K a sign-in forgets the addresses older than 180 days', ! isset( $known['old'] ) && isset( $known['new'] ) && 2 === count( $known ), wp_json_encode( $known ) );
$_SERVER                         = $server;
$set( array( 'ip_header' => 'x_forwarded_for' ) );
$stored                    = get_option( PNCP_OPTION );
$stored['trust_any_proxy'] = 1;
$any                       = static function () use ( $stored ) { return $stored; };
add_filter( 'option_' . PNCP_OPTION, $any );
PNCP_Options::flush();
PNCP_Login::flush();
$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.3';
PNCP_Ip::reset();
t( 'K "trust every proxy": Site Health does not say the sign-ins are limited', ! PNCP_Ip::reliable() && 'good' !== PNCP_Login::health_test()['status'] );
remove_filter( 'option_' . PNCP_OPTION, $any );
$_SERVER = $server;
$set( array() );
t( 'K otherwise it does', 'good' === PNCP_Login::health_test()['status'] );

/* ---------- S: signatures under another PHP version ---------- */
$key    = call( 'PNCP_Seal', 'key' );
$sig    = static function ( $json ) use ( $key ) { return hash_hmac( 'sha256', $json, $key ); };
$widget = array( 'values' => array( 'widget_text' => array( 2 => array( 'title' => 'a' ), 10 => array( 'title' => 'b' ), '_multiwidget' => 1 ) ), 'time' => 5 );
$old    = '{"time":5,"values":{"widget_text":{"_multiwidget":1,"2":{"title":"a"},"10":{"title":"b"}}}}'; // PHP before 8.2.
$new    = '{"time":5,"values":{"widget_text":{"2":{"title":"a"},"10":{"title":"b"},"_multiwidget":1}}}'; // PHP 8.2 and later.
t( 'S signed under PHP before 8.2: genuine', PNCP_Seal::valid( $widget, $sig( $old ) ) );
t( 'S signed under PHP 8.2 or later: genuine', PNCP_Seal::valid( $widget, $sig( $new ) ) );
t( 'S signed here: genuine', PNCP_Seal::valid( $widget, PNCP_Seal::sign( $widget ) ) );
$changed = $widget;
$changed['values']['widget_text'][2]['title'] = 'changed';
t( 'S a changed value is still found', ! PNCP_Seal::valid( $changed, $sig( $old ) ) && ! PNCP_Seal::valid( $changed, $sig( $new ) ) );
unset( $changed['values']['widget_text'][2] );
t( 'S a missing entry too', ! PNCP_Seal::valid( $changed, $sig( $old ) ) && ! PNCP_Seal::valid( $changed, $sig( $new ) ) );
t( 'S another key: not genuine', ! PNCP_Seal::valid( $widget, hash_hmac( 'sha256', $old, 'x' ) ) );

/* ---------- O: lists and messages ---------- */
// As the settings form saves (the sanitize callback is registered only in wp-admin).
$save = static function ( $s ) use ( $set ) {
	$set( PNCP_Options::sanitize( array_merge( PNCP_Options::defaults(), array( 'enabled' => 1 ), $s ) ) );
};
$ua = str_repeat( 'a', 86 );
$set( array() );
$messages();
$save( array( 'allow_list' => "$ua@203.0.113.0/24" ) );
$said = $messages();
t( 'O a line of 101 characters is kept whole', "$ua@203.0.113.0/24" === PNCP_Options::stored()['allow_list'], (string) PNCP_Options::stored()['allow_list'] );
$split = PNCP_Options::split_allow_entry( PNCP_Options::parse_list( PNCP_Options::stored()['allow_list'] )[0] ?? '' );
t( 'O … with its own range', array( '203.0.113.0/24' ) === $split['ips'], wp_json_encode( $split['ips'] ) );
$long = str_repeat( 'b', 300 );
$save( array( 'allow_list' => "Good\n$long@203.0.113.0/24", 'private_paths' => "/feed.xml\n/$long" ) );
$said = $messages();
t( 'O a line that is too long is not saved, and never cut', 'Good' === PNCP_Options::stored()['allow_list'] && '/feed.xml' === PNCP_Options::stored()['private_paths'], (string) PNCP_Options::stored()['allow_list'] );
t( 'O … and the administrator is told, for each list', 2 === substr_count( $said, 'longer than' ), $said );
$save( array( 'allow_list' => 'App@203.0.113.0/2' ) );
t( 'O a range left over from a cut line is pointed out', false !== strpos( $messages(), '203.0.113.0/2' ) );
$save( array( 'allow_list' => 'App@203.0.113.0/24' ) );
t( 'O … an ordinary one is not', '' === $messages() );
$save( array( 'stealth_base' => '<img src=x onerror=alert(1)>/../wp-admin' ) );
$said = $messages();
t( 'O a refused Stealth folder: the message has no markup in it', false === strpos( $said, '<img' ) && false !== strpos( $said, 'was not saved' ), $said );
$p = PNCP_Options::profiles();
$s = array_merge( PNCP_Options::defaults(), $p['strict'], $p['balanced'] );
t( 'O Strict, then Balanced: the developer tools shortcuts are off again', 0 === (int) $s['block_devtools'] );

/* ---------- R: restore, export, import ---------- */
$set( array( 'cdn_secret' => 'the-cdn-secret-1' ) );
$saved             = PNCP_Options::stored();
$saved['cdn_only'] = 1;
$saved['rate_limit'] = 77;
update_option( PNCP_Settings_Io::BACKUPS, array( array( 'id' => 'sealogintest', 'time' => time(), 'user' => 0, 'reason' => 'import', 'settings' => $saved ) ), false );
$restored = PNCP_Settings_Io::restore( 'sealogintest' );
$now      = PNCP_Options::stored();
t( 'R restore without the CDN\'s header: "Only through the CDN" stays off', 0 === (int) $now['cdn_only'] && ! PNCP_Origin::active() );
t( 'R … the other settings come back, and it is told', 77 === (int) $now['rate_limit'] && is_string( $restored ) && method_exists( 'PNCP_Settings_Io', 'cdn_left_off' ) && '' !== PNCP_Settings_Io::cdn_left_off() );
$_SERVER['HTTP_X_SCRAPELOCK_CDN'] = 'the-cdn-secret-1';
PNCP_Settings_Io::restore( 'sealogintest' );
t( 'R restore through the CDN: it is on again', 1 === (int) PNCP_Options::stored()['cdn_only'] );
unset( $_SERVER['HTTP_X_SCRAPELOCK_CDN'] );
PNCP_Settings_Io::restore( 'sealogintest' );
t( 'R it was on already: it stays on', 1 === (int) PNCP_Options::stored()['cdn_only'] );

$url = 'https://bob:hunter2@lists.example.com/list?token=abc&plain';
$set( array( 'crowdsec_mode' => 'list', 'crowdsec_url' => $url ) );
t( 'R (the address with credentials is stored)', $url === PNCP_Options::stored()['crowdsec_url'], (string) PNCP_Options::stored()['crowdsec_url'] );
$json = PNCP_Settings_Io::export_json();
t( 'R the export holds no credentials of the CrowdSec address', false === strpos( $json, 'hunter2' ) && false === strpos( $json, 'bob' ) && false === strpos( $json, 'abc' ) && false === strpos( $json, 'plain"' ) && false !== strpos( $json, 'lists.example.com/list' ) );
$import = static function ( $json ) {
	$parsed   = PNCP_Settings_Io::parse( $json );
	$prepared = PNCP_Settings_Io::prepare( $parsed['settings'] );
	return array( $prepared['settings'], $prepared['changes'], $parsed['ignored'] );
};
$r = $import( $json );
t( 'R the same file back: nothing changes, the real address stays', $url === $r[0]['crowdsec_url'] && ! $r[1] && ! $r[2], wp_json_encode( array( $r[1], $r[2] ) ) );
$set( array( 'crowdsec_mode' => 'list', 'crowdsec_url' => 'https://eve:other@else.example.com/list' ) );
$r = $import( $json );
t( 'R into a site with another address: that one stays, and it is told', 'https://eve:other@else.example.com/list' === $r[0]['crowdsec_url'] && in_array( 'crowdsec_url', $r[2], true ), $r[0]['crowdsec_url'] );
$r = PNCP_Settings_Io::prepare( array( 'crowdsec_url' => 'https://***:***@lists.example.com/list?token=***&***' ) );
t( 'R the masked address is never stored', 'https://eve:other@else.example.com/list' === $r['settings']['crowdsec_url'] );
$set( array( 'crowdsec_url' => 'http://127.0.0.1:8080' ) );
t( 'R an address without credentials is exported as it is', 'http://127.0.0.1:8080' === PNCP_Settings_Io::export()['settings']['crowdsec_url'] );

/* ---------- F: files in the root folder ---------- */
$set( array() );
$root = trailingslashit( get_temp_dir() ) . 'pncp-sl-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $root );
$here = static function () use ( $root ) { return $root; };
add_filter( 'pncp_site_files_root', $here );
PNCP_Verify_Files::remove_all();
$no_fs = static function () { return 'ftpext'; };
$r     = PNCP_Verify_Files::add( '/slcheck.txt', 'one', 1, true );
t( 'F (written to the root folder)', ! is_wp_error( $r ) && 'written' === $r['disk'] && is_file( $root . 'slcheck.txt' ), wp_json_encode( $r ) );
add_filter( 'filesystem_method', $no_fs );
$swept = PNCP_Verify_Files::sweep( time() + 2 * HOUR_IN_SECONDS );
t( 'F it cannot be deleted at its time: still listed, no longer open', array() === $swept && isset( PNCP_Verify_Files::all()['/slcheck.txt'] ) && ! PNCP_Verify_Files::paths(), wp_json_encode( $swept ) );
$r = PNCP_Verify_Files::remove( '/slcheck.txt' );
t( 'F Remove says so', false === $r['removed'] && 'failed' === $r['disk'], wp_json_encode( $r ) );
remove_filter( 'filesystem_method', $no_fs );
$swept = PNCP_Verify_Files::sweep();
t( 'F once it can, the next run deletes it', array( '/slcheck.txt' ) === $swept && ! is_file( $root . 'slcheck.txt' ) && ! PNCP_Verify_Files::all() );
PNCP_Verify_Files::add( '/slcheck.txt', 'one', 1, true );
file_put_contents( $root . 'slcheck.txt', 'mine now' );
$r = PNCP_Verify_Files::remove( '/slcheck.txt' );
t( 'F a file someone changed is left, as before', $r['removed'] && 'kept' === $r['disk'] && is_file( $root . 'slcheck.txt' ) );
wp_delete_file( $root . 'slcheck.txt' );
$sub = static function () { return 'https://example.org/blog/'; };
$out = array( 'path' => '/a.txt', 'url' => 'https://example.org/a.txt', 'until' => time(), 'disk' => '', 'purge' => array() );
$warned = static function () use ( $out ) { return in_array( 'warning', wp_list_pluck( PNCP_Verify_Files::result_lines( $out ), 0 ), true ); };
$plain  = $warned();
add_filter( 'home_url', $sub );
t( 'F a site in a subfolder is told that the address may not reach it', $warned() && ! $plain );
remove_filter( 'home_url', $sub );

// Of the two icon files the second cannot be written (a link to a folder that is not there).
$png    = $root . 'icon-source.png';
file_put_contents( $png, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) );
$icon   = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'x', 'post_status' => 'inherit' ), $png );
$as_set = static function () use ( $icon ) { return $icon; };
$source = static function ( $file, $id ) use ( $icon, $png ) { return (int) $id === (int) $icon ? $png : $file; };
$record = get_option( PNCP_Site_Files::RECORD, null );
add_filter( 'pre_option_site_icon', $as_set );
add_filter( 'get_attached_file', $source, 10, 2 );
delete_option( PNCP_Site_Files::RECORD );
if ( '' !== PNCP_Site_Files::icon_png() ) {
	symlink( $root . 'missing/x.png', $root . 'apple-touch-icon-precomposed.png' );
	$done = PNCP_Site_Files::create( 'icon' );
	t( 'F the second icon file cannot be written: the first is there', 'partial' === $done && is_file( $root . 'apple-touch-icon.png' ), $done );
	PNCP_Site_Files::remove( 'icon' );
	t( 'F … and Remove takes it away', ! is_file( $root . 'apple-touch-icon.png' ) );
	unlink( $root . 'apple-touch-icon-precomposed.png' );
} else {
	echo "SKIP F icon files: no image editor here\n";
}
remove_filter( 'pre_option_site_icon', $as_set );
remove_filter( 'get_attached_file', $source, 10 );
delete_option( PNCP_Site_Files::RECORD );
if ( null !== $record ) {
	update_option( PNCP_Site_Files::RECORD, $record, false );
}
wp_delete_post( $icon, true );
remove_filter( 'pncp_site_files_root', $here );
array_map( 'unlink', array_filter( (array) glob( $root . '*' ), 'is_file' ) );
rmdir( $root );

delete_option( PNCP_Settings_Io::BACKUPS );
update_option( PNCP_OPTION, $before );
if ( $uid && ! is_wp_error( $uid ) ) {
	wp_delete_user( $uid );
}
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
