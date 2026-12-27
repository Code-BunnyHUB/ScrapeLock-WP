<?php
/**
 * ScrapeLock 3.14.3 — τα 4 κρίσιμα της Φάσης 1, σε πραγματικό WordPress. Κάθε έλεγχος με «Κ» αποτυγχάνει στην 3.14.2.
 * Οι υπόλοιπες διορθώσεις είναι στα t_3143_*.php.
 *
 *   WP_DIR=/path/to/wordpress php t_3143_fixes.php
 *
 * Μόνο σε WordPress δοκιμών· οι ρυθμίσεις επιστρέφουν στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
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
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1 ), $s ) );
	PNCP_Options::flush();
	PNCP_Ip::reset();
};

/* ---------- Κ1: μία παράβαση το λεπτό, όποιο κι αν είναι το νούμερο ---------- */
$set( array( 'ban_strikes' => 3, 'ban_minutes' => 60 ) );
$ip = '198.51.' . wp_rand( 1, 250 ) . '.' . wp_rand( 1, 250 );
$_SERVER['REMOTE_ADDR'] = $ip;
PNCP_Ip::reset();
while ( time() % 60 > 50 ) {
	sleep( 1 ); // Να μη γυρίσει το λεπτό στη μέση.
}
for ( $i = 0; $i < 5; $i++ ) {
	call( 'PNCP_Bots', 'strike', $ip, 'rate_page' );
}
t( 'K1 five requests over the limit in one minute: one violation, no ban', ! PNCP_Log::is_banned( $ip ) );
call( 'PNCP_Bots', 'strike', $ip, 'rate_search' );
call( 'PNCP_Bots', 'strike', $ip, 'rate_404' );
t( 'K1 the third violation bans', (bool) PNCP_Log::is_banned( $ip ) );
PNCP_Log::unban( $ip );

// Ο έλεγχος πριν από την cache, με αρχεία: το συρόμενο παράθυρο πηδά το «όριο + 1».
$dir = get_temp_dir() . 'pncp3143-' . wp_generate_password( 8, false );
wp_mkdir_p( $dir . '/hits/' . (int) floor( time() / 60 ) );
$c   = array( 'dir' => $dir );
$now = time();
$exact = new ReflectionProperty( 'PNCP_Precheck_Runtime', 'exact' );
if ( PHP_VERSION_ID < 80100 ) {
	$exact->setAccessible( true );
}
$exact->setValue( null, false );
t( 'K1 pre-cache, files: over the limit counts once', PNCP_Precheck_Runtime::crossed( $c, 'k', $now, 70, 60 ) && ! PNCP_Precheck_Runtime::crossed( $c, 'k', $now, 71, 60 ) );
if ( PHP_VERSION_ID >= 70400 && function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
	$c = array( 'dir' => $dir, 'apcu' => 1, 'apcu_sapis' => array( PHP_SAPI ) );
	$exact->setValue( null, true );
	$first = PNCP_Precheck_Runtime::crossed( $c, 'k2', $now, 70, 60 );
	t( 'K1 pre-cache, APCu: 70 with a limit of 60 is a violation (once)', $first && ! PNCP_Precheck_Runtime::crossed( $c, 'k2', $now, 61, 60 ), var_export( $first, true ) );
}

$_SERVER = $server;

/* ---------- Κ2: ?wc-api= ---------- */
$webhook = static function ( $uri ) {
	$_SERVER['REQUEST_URI'] = $uri;
	$c = array( 'webhooks' => array( 'query' => array( 'wc-api' ), 'paths' => array( '/wc-api/' ) ) );
	return array( PNCP_Bots::is_payment_webhook( $uri, true ), PNCP_Precheck_Runtime::is_webhook( $c ) );
};
foreach ( array(
	'/post/?wc-api=0'                 => false,
	'/post/?wc-api=%20'               => false,
	'/post/?wc-api=!!'                => false,
	'/post/?wc-api='                  => false,
	'/post/wc-api/'                   => false,
	'/post/wc-api/0/'                 => false,
	'/?wc-api=WC_Gateway_Paypal'      => true,
	'/?wc-api=wc_stripe'              => true,
	'/wc-api/wc_gateway_viva/'        => true,
	'/en/wc-api/v3/orders'            => true,
) as $uri => $want ) {
	t( "K2 $uri: " . ( $want ? 'a callback' : 'an ordinary page' ), array( $want, $want ) === $webhook( $uri ), wp_json_encode( $webhook( $uri ) ) );
}
$_SERVER['REQUEST_URI'] = '/?wc-api=anything';
$parsed = isset( $GLOBALS['wp_actions']['parse_request'] ) ? $GLOBALS['wp_actions']['parse_request'] : null;
unset( $GLOBALS['wp_actions']['parse_request'] );
t( 'K2 before parse_request the request itself may be a callback', PNCP_Bots::is_payment_webhook( null, true ) );
$GLOBALS['wp_actions']['parse_request'] = 1;
t( 'K2 after parse_request WooCommerce did not answer it: a page', ! PNCP_Bots::is_payment_webhook( null, true ) );
if ( null === $parsed ) {
	unset( $GLOBALS['wp_actions']['parse_request'] );
}
add_filter( 'pncp_payment_webhooks_active', '__return_true' );
$match = static function ( $map, $uri ) {
	foreach ( $map as $row ) {
		if ( preg_match( '{' . substr( trim( $row[0], '"' ), 2 ) . '}i', $uri ) ) {
			return true;
		}
	}
	return false;
};
$map = call( 'PNCP_Rules', 'nginx_webhook_entries' );
t( 'K2 Nginx: 0 or no name is a page', ! $match( $map, '/p/?wc-api=0' ) && ! $match( $map, '/p/?wc-api=0&x=1' ) && ! $match( $map, '/p/wc-api/' ) && ! $match( $map, '/p/wc-api/0/' ) && ! $match( $map, '/p/wc-api/?x' ) );
t( 'K2 Nginx: callbacks still pass', $match( $map, '/?wc-api=wc_stripe' ) && $match( $map, '/wc-api/wc_viva/' ) && $match( $map, '/wc-api/0abc' ) && $match( $map, '/?a=1&wc-api=0x' ) );
$apache = implode( "\n", call( 'PNCP_Rules', 'apache_webhook_conditions' ) );
$conds  = array();
foreach ( explode( "\n", $apache ) as $row ) {
	preg_match( '/%\{(\w+)\} !(\S+)/', $row, $m );
	$conds[ $m[1] ] = '{' . $m[2] . '}i';
}
t( 'K2 Apache: the same', ! preg_match( $conds['QUERY_STRING'], 'wc-api=0' ) && preg_match( $conds['QUERY_STRING'], 'wc-api=wc_stripe' ) && ! preg_match( $conds['REQUEST_URI'], '/p/wc-api/' ) && ! preg_match( $conds['REQUEST_URI'], '/p/wc-api/0' ) && preg_match( $conds['REQUEST_URI'], '/wc-api/viva' ) );
remove_filter( 'pncp_payment_webhooks_active', '__return_true' );
$_SERVER = $server;

/* ---------- Κ3: το όνομα του site δείχνει σε reverse proxy άλλου μηχανήματος ---------- */
$own  = static function () { return array( '45.90.10.50', '45.90.10.60' ); };
$self = static function ( $remote, $forwarded, $s = array() ) use ( $set, $own ) {
	$set( array_merge( array( 'ip_header' => 'remote_addr' ), $s ) );
	$_SERVER['REMOTE_ADDR'] = $remote;
	$_SERVER['SERVER_ADDR'] = '10.0.0.5';
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	if ( '' !== $forwarded ) {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
	}
	PNCP_Ip::reset();
	add_filter( 'pncp_server_ips', $own );
	$r = array( PNCP_Server_Ips::is_request(), PNCP_Ip::untrusted_proxy_peer() );
	$c = array_merge( PNCP_Precheck::config(), array( 'self_ips' => call( 'PNCP_Precheck', 'set', $own() ) ) );
	remove_filter( 'pncp_server_ips', $own );
	$ip  = PNCP_Precheck_Runtime::client_ip( $c, $reliable );
	$r[] = PNCP_Precheck_Runtime::is_server_request( $c, $ip, $reliable );
	$r[] = PNCP_Precheck_Runtime::untrusted_proxy_peer( $ip, $c );
	return $r;
};
$r = $self( '45.90.10.50', '203.0.113.77' );
t( 'K3 a visitor through the proxy of the site\'s name is not the server, and nothing is per IP', array( false, true, false, true ) === $r, wp_json_encode( $r ) );
$r = $self( '45.90.10.50', '' );
t( 'K3 the server\'s own address without a forwarding header: still the server', array( true, false, true, false ) === $r, wp_json_encode( $r ) );
$r = $self( '45.90.10.50', '45.90.10.60' );
t( 'K3 the server through that proxy: still the server', true === $r[0] && true === $r[2], wp_json_encode( $r ) );
$r = $self( '203.0.113.77', '45.90.10.60' );
t( 'K3 a visitor with a forged header is nobody special', array( false, false, false, false ) === $r, wp_json_encode( $r ) );
$_SERVER = $server;
PNCP_Ip::reset();

/* ---------- Κ4: robots.txt ---------- */
$groups = static function ( $text ) { return call( 'PNCP_Health', 'robots_rules_for', call( 'PNCP_Health', 'robots_groups', $text ), '*' ); };
$closed = static function ( $text ) use ( $groups ) { return in_array( array( 'disallow', '/' ), $groups( $text ), true ); };
$set( array( 'trap_enabled' => 0, 'content_signal' => 0, 'robots_ai_block' => 1 ) );
$wp  = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
$out = PNCP_Stealth::robots_txt( PNCP_Bots::robots_txt( $wp, true ) );
t( 'K4 Stealth without the trap: "*" stays open', ! $closed( $out ) && false === strpos( $out, 'wp-admin' ), substr( $out, 0, 120 ) );
t( 'K4 the AI crawlers stay closed', in_array( array( 'disallow', '/' ), call( 'PNCP_Health', 'robots_rules_for', call( 'PNCP_Health', 'robots_groups', $out ), 'gptbot' ), true ) );
if ( method_exists( 'PNCP_Bots', 'close_star_group' ) ) {
	t( 'K4 a group with rules is left as it is', $wp === PNCP_Bots::close_star_group( $wp ) );
	t( 'K4 an agent list with "*" in it keeps its own rules', "User-agent: *\nUser-agent: a\nDisallow: /x" === PNCP_Bots::close_star_group( "User-agent: *\nUser-agent: a\nDisallow: /x" ) );
	t( 'K4 a last group of "*" without rules', "User-agent: a\nDisallow: /\n\nUser-agent: *\nDisallow:\n" === PNCP_Bots::close_star_group( "User-agent: a\nDisallow: /\n\nUser-agent: *\n" ) );
}
$block = PNCP_Bots::robots_txt( '', true );
$bad   = "User-agent: *\n\nUser-agent: GPTBot\nDisallow: /\n";
$res   = call( 'PNCP_Health', 'robots_result', array( 'source' => 'http', 'code' => 200, 'missing' => call( 'PNCP_Health', 'robots_missing', $bad, $block ) ), $block, 'https://example.org/robots.txt' );
t( 'K4 Site Health says so when "*" is closed', 'critical' === $res['status'], (string) $res['status'] );
$res   = call( 'PNCP_Health', 'robots_result', array( 'source' => 'http', 'code' => 200, 'missing' => call( 'PNCP_Health', 'robots_missing', $out, $block ) ), $block, 'https://example.org/robots.txt' );
t( 'K4 … and "good" for the right one', 'good' === $res['status'], (string) $res['status'] );

update_option( PNCP_OPTION, $before );
PNCP_Options::flush();
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
