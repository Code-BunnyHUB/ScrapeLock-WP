<?php
/**
 * ScrapeLock 3.14.3 — the settings page: "Block permanently" for an IPv6 block, the "(no User-Agent)" detail of the
 * Traffic tab, the watermark run past an image that ends PHP, tab aliases and smaller fixes, on a real WordPress and
 * through HTTP with an administrator's cookie.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8099 php t_3143_admin_ui.php
 *
 * Test sites only; the settings, the images and the temporary mu-plugin are put back at the end.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = rtrim( (string) getenv( 'BASE' ), '/' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== (string) $extra && ! $ok ? '  [' . substr( (string) $extra, 0, 300 ) . ']' : '' ) . "\n";
}
function settings( $changes ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1 ), $changes ) );
	PNCP_Options::flush();
	PNCP_Ip::reset();
	PNCP_Traffic::reset();
}
function stored() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( PNCP_OPTION, 'options' );
	PNCP_Options::flush();
	return PNCP_Options::stored();
}
function http( $path, $post = null ) {
	global $base, $jar;
	$ch   = curl_init( $base . $path );
	$opts = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_COOKIE         => implode( '; ', $jar ),
		CURLOPT_HTTPHEADER     => array( 'X-Test-IP: 192.0.2.230', 'User-Agent: Mozilla/5.0 Chrome/141', 'Accept-Language: en' ),
		CURLOPT_TIMEOUT        => 120,
	);
	if ( null !== $post ) {
		$opts[ CURLOPT_POSTFIELDS ] = http_build_query( $post );
	}
	curl_setopt_array( $ch, $opts );
	$out  = (string) curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	$hs   = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	$loc  = preg_match( '/^location:\s*(\S+)/mi', substr( $out, 0, $hs ), $m ) ? $m[1] : '';
	return array( $code, substr( $out, $hs ), $loc );
}
function page( $query ) {
	return http( '/wp-admin/options-general.php?page=scrapelock' . $query )[1];
}

$before = get_option( PNCP_OPTION );
$cursor = get_option( 'pncp_wm_cursor_apply', null );
$expire = time() + DAY_IN_SECONDS;
$token  = WP_Session_Tokens::get_instance( 1 )->create( $expire );
$login  = wp_generate_auth_cookie( 1, $expire, 'logged_in', $token );
$jar    = array( AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, $expire, 'auth', $token ) ), LOGGED_IN_COOKIE . '=' . rawurlencode( $login ) );

$_COOKIE[ LOGGED_IN_COOKIE ] = $login;
wp_set_current_user( 1 );

/* ---------- "Block permanently" for an IPv6 block ---------- */
$net = '2a05:d018:1:2::/64';
settings( array( 'allow_ips' => "2a05:d018:1:9::5\n2a05:d018:2::/48" ) );
PNCP_Log::ban( '2a05:d018:1:2::77', 60, 'manual' );
t( 'IPv6: the temporary block is listed as its network', array_key_exists( $net, PNCP_Log::active_bans( 0 ) ) );
$block = static function ( $ip ) {
	return http(
		'/wp-admin/admin-post.php',
		array(
			'action'   => 'pncp_log',
			'op'       => 'block_permanent',
			'ip'       => $ip,
			'_wpnonce' => wp_create_nonce( 'pncp_log' ),
		)
	);
};
$form = static function ( $body, $ip ) {
	return (bool) preg_match( '#value="block_permanent">\s*<input type="hidden" name="ip" value="' . preg_quote( $ip, '#' ) . '"#', $body );
};
t( 'IPv6: the button is offered', $form( page( '&tab=log' ), $net ) );
$r = $block( $net );
t( 'IPv6: the button adds the network', false !== strpos( $r[2], 'pncp_message=perm_added' ) && $net === stored()['block_ips'], $r[2] );
t( 'IPv6: every address of it is on the list', PNCP_Options::is_blocked_permanently( '2a05:d018:1:2:ffff::1' ) && ! PNCP_Options::is_blocked_permanently( '2a05:d018:1:3::1' ) );
$body = page( '&tab=log' );
t( 'IPv6: then a note instead of the button', ! $form( $body, $net ) && false !== strpos( $body, 'Blocked permanently' ) );
settings( array( 'block_ips' => '2a05:d018:1:2::' ) );
t( 'IPv6: one listed address is not the whole network', ! PNCP_Options::is_blocked_permanently( $net ) );
settings( array( 'block_ips' => '2a05:d018:1::/48' ) );
t( 'IPv6: a wider listed range covers it', PNCP_Options::is_blocked_permanently( $net ) );
settings( array( 'allow_ips' => "2a05:d018:1:9::5\n2a05:d018:2::/48" ) );
$google = get_option( PNCP_Ip::LISTS_OPTION . '_google', false );
PNCP_Ip::store_list( 'google', array( '66.249.64.0/19', '2a05:d018:7:7:1::/80' ) );
PNCP_Ip::reset();
foreach ( array(
	'2a05:d018:1:9::/64'  => 'allowed',
	'2a05:d018:2:5::/64'  => 'allowed',
	'2a05:d018:7:7::/64'  => 'official',
	'fd00:1:2:3::/64'     => 'local',
	'2a05:d018:1:2::5/64' => 'invalid',
	'2a05::/20'           => 'invalid',
	'203.0.113.0/24'      => 'invalid',
	'2a05:d018:1:3::/64'  => '',
	'203.0.113.9'         => '',
) as $ip => $want ) {
	t( "refusal of $ip: " . ( $want ? $want : 'none' ), PNCP_Options::ban_refusal( $ip ) === $want, PNCP_Options::ban_refusal( $ip ) );
}
$own = static function () {
	return '2a05:d018:1:3::44';
};
add_filter( 'pncp_client_ip', $own, 99 );
PNCP_Ip::reset();
t( 'refusal of your own network', 'own' === PNCP_Options::ban_refusal( '2a05:d018:1:3::/64' ), PNCP_Options::ban_refusal( '2a05:d018:1:3::/64' ) );
remove_filter( 'pncp_client_ip', $own, 99 );
PNCP_Ip::reset();
false === $google ? delete_option( PNCP_Ip::LISTS_OPTION . '_google' ) : update_option( PNCP_Ip::LISTS_OPTION . '_google', $google );
$r = $block( 'not-an-ip' );
t( 'something that is no address gets its own reason', false !== strpos( $r[2], 'pncp_message=perm_invalid' ) && false !== strpos( page( '&tab=log&pncp_message=perm_invalid' ), '<p>Not a valid IP address.</p>' ), $r[2] );
PNCP_Log::unban( $net );

/* ---------- Traffic: "(no User-Agent)" ---------- */
settings(
	array(
		'traffic'         => 1,
		'traffic_wp'      => 0,
		'traffic_ip_mode' => 'full',
	)
);
PNCP_Traffic::maybe_schedule();
PNCP_Traffic::purge_all();
$hit = static function ( $n, $ip, $path, $ua ) {
	for ( $i = 0; $i < $n; $i++ ) {
		PNCP_Traffic::ingest(
			array(
				'ts'     => time() - 60 - $i,
				'ip'     => $ip,
				'status' => 200,
				'path'   => $path,
				'ua'     => $ua,
				'method' => 'GET',
			),
			'bunny'
		);
	}
};
$hit( 9, '203.0.113.5', '/with/', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' );
$hit( 3, '203.0.113.6', '/without/', '' );
$hit( 2, '', '/no-address/', 'curl/8.0' );
PNCP_Traffic::flush();
$d = PNCP_Traffic::detail( 'ua', '', array( 'src' => 'bunny' ) );
t( 'no User-Agent: only its own requests', 3 === (int) $d['summary']['total'] && 1 === count( $d['paths']['rows'] ) && '/without/' === $d['paths']['rows'][0]['key'], (string) $d['summary']['total'] );
t( 'no User-Agent: its own family', 'empty' === $d['family'], $d['family'] );
$d = PNCP_Traffic::detail( 'ua', 'curl/8.0', array( 'src' => 'bunny' ) );
t( 'a User-Agent: as before', 2 === (int) $d['summary']['total'] );
$body = page( '&tab=traffic&tr_view=ua&tr_src=bunny' );
t( 'no User-Agent, on screen: the page is not listed, its requests are', false !== strpos( $body, '/without/' ) && false === strpos( $body, '/with/' ) );
t( 'no User-Agent, on screen: "Its requests" keeps the filter', (bool) preg_match( '#href="([^"]*tr_view=log[^"]*tr_fam=empty[^"]*)">Its requests#', $body ) );
$body = page( '&tab=traffic&tr_view=log&tr_fam=empty&tr_src=bunny' );
t( '… and lists only them', false !== strpos( $body, '/without/' ) && false === strpos( $body, '/with/' ) );
$body = page( '&tab=traffic&tr_view=visitors&tr_src=bunny' );
t( 'requests without an address: "Unknown", no link', (bool) preg_match( '#<tr><td>Unknown</td>#', $body ) && false === strpos( $body, '<code></code></a>' ) );
$body = page( '&tab=traffic&tr_view=ip&tr_src=bunny' );
t( 'the detail of no address does not show everyone\'s figures', false === strpos( $body, '/with/' ) && false !== strpos( $body, 'No requests in this period' ) );
PNCP_Traffic::purge_all();

/* ---------- Tabs under their other names ---------- */
settings( array() );
foreach ( array(
	'requests'      => 'traffic.css',
	'attack-report' => 'attack-report.js',
	'logs'          => 'tester.js',
	'lock'          => 'js/lockdown.js',
) as $alias => $asset ) {
	t( "?tab=$alias loads $asset", false !== strpos( page( '&tab=' . $alias ), $asset ) );
}
t( '?tab=general loads none of them', ! preg_match( '#(traffic\.css|attack-report\.js|tester\.js|js/lockdown\.js)#', page( '&tab=general' ) ) );
$body = page( '&tab=bots' );
t( 'Bots and limits: a quick link to the challenge page', false !== strpos( $body, 'href="#pncp-sec-challenge"' ) && false !== strpos( $body, 'id="pncp-sec-challenge"' ) );
t( 'the sign-in address shows its warning', (bool) preg_match( '#id="pncp-login_slug"[^>]*aria-describedby="pncp-login_slug-help ([^" ]+)"></p><span [^>]*id="\1"#', $body ) );
t( 'the secrets do not take a saved password', (bool) preg_match( '#id="pncp-cdn_secret"[^>]*autocomplete="new-password"#', $body ) );

/* ---------- Wizard ---------- */
$keys = static function ( $strikes, $minutes ) {
	$out = array();
	foreach ( PNCP_Wizard::proposals( array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'ban_strikes' => $strikes, 'ban_minutes' => $minutes ) ) ) as $row ) {
		$out[] = isset( $row['key'] ) ? $row['key'] : '';
	}
	return $out;
};
t( 'For my site: no shorter block proposed when nobody is blocked', ! in_array( 'ban_strikes', $keys( 0, 600 ), true ) );
t( 'For my site: still proposed for long blocks', in_array( 'ban_strikes', $keys( 5, 600 ), true ) && in_array( 'ban_strikes', $keys( 1, 60 ), true ) );

/* ---------- The watermark run ---------- */
$up  = wp_upload_dir();
$ids = array();
for ( $i = 0; $i < 5; $i++ ) {
	$file = $up['path'] . '/pncp-3143-' . $i . '-' . wp_generate_password( 6, false ) . '.jpg';
	$im   = imagecreatetruecolor( 640, 480 );
	imagejpeg( $im, $file );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'pncp 3143', 'post_status' => 'inherit' ), $file );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$ids[] = $id;
}
$mu = WPMU_PLUGIN_DIR . '/pncp-t3143.php';
file_put_contents( $mu, '<?php add_filter( "wp_get_attachment_metadata", function ( $m, $id ) { if ( wp_doing_ajax() && in_array( (int) $id, array( ' . $ids[1] . ', ' . $ids[3] . ' ), true ) ) { pncp_no_such_function(); } if ( wp_doing_ajax() ) { update_option( "pncp_t3143", array_merge( (array) get_option( "pncp_t3143", array() ), array( (int) $id ) ), false ); } return $m; }, 10, 2 );' );
delete_option( 'pncp_t3143' );
update_option( 'pncp_wm_cursor_apply', $ids[0] - 1, false );
settings( array( 'watermark_enabled' => 1 ) );
$nonce   = wp_create_nonce( 'pncp_wm_batch' );
$cur     = 0;
$errors  = 0;
$skipped = array();
$done    = false;
for ( $i = 0; $i < 12 && ! $done; $i++ ) { // What admin.js does: after a 500, once more from the same position.
	$r = http(
		'/wp-admin/admin-ajax.php',
		array(
			'action' => 'pncp_wm_batch',
			'nonce'  => $nonce,
			'mode'   => 'apply',
			'cursor' => $cur,
		)
	);
	$j = json_decode( $r[1], true );
	if ( 500 === $r[0] || empty( $j['success'] ) ) {
		continue;
	}
	$cur     = $j['data']['cursor'];
	$errors += $j['data']['errors'];
	$skipped = array_merge( $skipped, isset( $j['data']['skipped'] ) ? $j['data']['skipped'] : array() );
	$done    = $j['data']['done'];
}
wp_cache_flush();
t( 'watermark: the run reaches the end past two images that end PHP', $done, "after $i requests at $cur" );
t( 'watermark: both are reported, as errors too', array( $ids[1], $ids[3] ) === $skipped && 2 === $errors, wp_json_encode( array( $skipped, $errors ) ) );
$seen = array_unique( (array) get_option( 'pncp_t3143', array() ) );
t( 'watermark: the other images were rebuilt', ! array_diff( array( $ids[0], $ids[2], $ids[4] ), $seen ), wp_json_encode( $seen ) );
t( 'watermark: no position is left', false === get_option( 'pncp_wm_cursor_apply', false ) );

// An interruption that was not the image's own fault: it is tried again, not skipped.
unlink( $mu );
update_option( 'pncp_wm_cursor_apply', $ids[0] . '|' . $ids[1] . '|0', false );
$r = http( '/wp-admin/admin-ajax.php', array( 'action' => 'pncp_wm_batch', 'nonce' => $nonce, 'mode' => 'apply', 'cursor' => 0 ) );
$j = json_decode( $r[1], true );
t( 'watermark: an image that was not first is tried again', ! empty( $j['success'] ) && array() === $j['data']['skipped'] && 0 === $j['data']['errors'], substr( $r[1], 0, 200 ) );
$r = http( '/wp-admin/admin-ajax.php', array( 'action' => 'pncp_wm_batch', 'nonce' => 'x', 'mode' => 'apply', 'cursor' => 0 ) );
t( 'watermark: a wrong nonce is refused', 403 === $r[0], (string) $r[0] );

/* ---------- Clean up ---------- */
foreach ( $ids as $id ) {
	wp_delete_attachment( $id, true );
}
delete_option( 'pncp_t3143' );
null === $cursor ? delete_option( 'pncp_wm_cursor_apply' ) : update_option( 'pncp_wm_cursor_apply', $cursor, false );
update_option( PNCP_OPTION, $before );
PNCP_Options::flush();
echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
