<?php
/**
 * ScrapeLock 3.18.0 — ο διακόπτης ανά σελίδα στον editor, τα νέα bots, οι λίστες DuckAssistBot και MistralAI-User,
 * το μήνυμα του «scrapelock check» για τη διεύθυνση του server.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 WP_CLI="wp --path=…" php t_3180_editor.php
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
$_SERVER['REMOTE_ADDR']    = '192.0.2.200';
define( 'WP_ADMIN', true );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function again() {
	wp_cache_flush();
	PNCP_Options::flush();
	PNCP_Ip::reset();
}
function ids() {
	again();
	return PNCP_Options::stored()['excluded_ids'];
}
function start( $more = array() ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'monitor_mode' => 0, 'monitor_until' => 0 ), $more ) );
	again();
}
// Διευθύνσεις που άλλα τεστ έμαθαν στο site ως «δικές του».
delete_option( 'pncp_server_ips' );
delete_transient( 'pncp_server_outbound' );
$keep = get_option( PNCP_OPTION );
$ids  = array();
foreach ( array( 'post', 'page' ) as $type ) {
	$ids[ $type ] = wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 't3180 ' . $type, 'post_content' => 'Text of 3180.' ) );
}
$user   = array();
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
$user['admin'] = $admins[0]->ID;
foreach ( array( 'editor', 'author' ) as $role ) {
	$old = get_user_by( 'login', 't3180' . $role );
	$user[ $role ] = $old ? $old->ID : wp_insert_user( array( 'user_login' => 't3180' . $role, 'user_pass' => wp_generate_password(), 'role' => $role, 'user_email' => 't3180' . $role . '@example.com' ) );
}

/** Ένα αίτημα REST ως χρήστης, με νέο διακομιστή REST. */
function rest( $who, $method, $id, $type, $body = null ) {
	global $user, $wp_rest_server, $wp_rest_additional_fields;
	wp_set_current_user( $who ? $user[ $who ] : 0 );
	$wp_rest_server            = null;
	$wp_rest_additional_fields = array();
	$r = new WP_REST_Request( $method, '/wp/v2/' . $type . 's/' . $id );
	if ( null !== $body ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	} else {
		$r->set_param( 'context', $who ? 'edit' : 'view' );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), $res->get_data() );
}

/* ---------- Block editor (REST) ---------- */
start( array( 'excluded_ids' => '900001, 900002' ) );
list( $code, $data ) = rest( 'admin', 'GET', $ids['post'], 'post' );
t( 'administrator: the field is there, off', 200 === $code && isset( $data['pncp_copy_off'] ) && false === $data['pncp_copy_off'] );
list( $code, $data ) = rest( 'admin', 'POST', $ids['post'], 'post', array( 'pncp_copy_off' => true ) );
t( 'administrator: turned on, answered and stored', 200 === $code && true === $data['pncp_copy_off'] );
t( '... in "Exceptions", with the IDs that were there', '900001, 900002, ' . $ids['post'] === ids(), ids() );
rest( 'admin', 'POST', $ids['post'], 'post', array( 'title' => 't3180 again' ) );
t( 'saving the page without the field changes nothing', '900001, 900002, ' . $ids['post'] === ids(), ids() );
list( , $data ) = rest( '', 'GET', $ids['post'], 'post' );
t( 'a visitor does not see the field', ! isset( $data['pncp_copy_off'] ) );
list( $code, $data ) = rest( 'editor', 'GET', $ids['post'], 'post' );
t( 'an editor does not see it', 200 === $code && ! isset( $data['pncp_copy_off'] ) );
rest( 'editor', 'POST', $ids['page'], 'page', array( 'pncp_copy_off' => true ) );
t( '... and cannot set it', '900001, 900002, ' . $ids['post'] === ids(), ids() );

/* ---------- Η σελίδα για τον επισκέπτη ---------- */
function page( $id, $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' ) {
	global $base;
	// cURL και όχι wp_remote_get(): τα αιτήματα του ίδιου του site υπογράφονται και δεν ελέγχονται.
	$c = curl_init( $base . '/?p=' . $id );
	curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => array( 'X-Test-Remote-Addr: 198.51.100.61', 'Accept-Language: el', 'Sec-Fetch-Mode: navigate', 'Sec-CH-UA: "Chromium";v="141"' ) ) );
	$body = (string) curl_exec( $c );
	return array( (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE ), $body );
}
list( $code, $body ) = page( $ids['post'] );
t( 'visitor: the page without copy protection', 200 === $code && false === strpos( $body, 'pncp-protect' ), $code );
list( $code, $body ) = page( $ids['page'] );
t( 'visitor: the other page keeps it', 200 === $code && false !== strpos( $body, 'pncp-protect' ), $code );
list( $code ) = page( $ids['post'], 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)' );
t( 'a bot is still refused on that page', 403 === $code, $code );
rest( 'admin', 'POST', $ids['post'], 'post', array( 'pncp_copy_off' => false ) );
t( 'turned off again: only its own ID goes', '900001, 900002' === ids(), ids() );

/* ---------- Classic editor ---------- */
function classic( $who, $id, $on, $nonce = null, $box = true ) {
	global $user;
	wp_set_current_user( $user[ $who ] );
	$_POST = $box ? array( 'post_ID' => $id, PNCP_Editor::NONCE => null === $nonce ? wp_create_nonce( 'pncp_copy_off' . $id ) : $nonce ) : array( 'post_ID' => $id );
	if ( $on ) {
		$_POST['pncp_copy_off'] = '1';
	}
	wp_update_post( array( 'ID' => $id, 'post_content' => 'Text ' . wp_rand() ) );
	$_POST = array();
	return ids();
}
t( 'classic: ticked', '900001, 900002, ' . $ids['page'] === classic( 'admin', $ids['page'], true ) );
wp_set_current_user( $user['admin'] );
ob_start();
PNCP_Editor::render( get_post( $ids['page'] ) );
t( '... the box shows it ticked', (bool) preg_match( "/name=\"pncp_copy_off\"[^>]*checked/", ob_get_clean() ) );
t( 'classic: saved without the box (quick edit): nothing changes', '900001, 900002, ' . $ids['page'] === classic( 'admin', $ids['page'], false, null, false ) );
t( 'classic: a wrong nonce: nothing changes', '900001, 900002, ' . $ids['page'] === classic( 'admin', $ids['page'], false, 'x' ) );
t( 'classic: an editor cannot, not even with a nonce', '900001, 900002, ' . $ids['page'] === classic( 'editor', $ids['page'], false ) );
t( 'classic: unticked', '900001, 900002' === classic( 'admin', $ids['page'], false ) );
global $wp_meta_boxes;
$wp_meta_boxes = array();
wp_set_current_user( $user['editor'] );
PNCP_Editor::meta_box( 'page' );
$none = ! $wp_meta_boxes;
wp_set_current_user( $user['admin'] );
PNCP_Editor::meta_box( 'page' );
t( 'classic: the box only for administrators', $none && isset( $wp_meta_boxes['page']['side']['default']['pncp-copy-off'] ) );

/* ---------- Οι άλλες ρυθμίσεις μένουν ---------- */
start( array( 'message' => 'Μήνυμα', 'bot_list' => "MyOwnBot\nGPTBot", 'blur_on_capture' => 1 ) );
$was = PNCP_Options::stored();
PNCP_Editor::set( $ids['post'], true );
again();
$now = PNCP_Options::stored();
unset( $was['excluded_ids'], $now['excluded_ids'] );
t( 'no other setting changes', $was === $now );

/* ---------- Νέα bots ---------- */
wp_set_current_user( 0 ); // Ο διαχειριστής εξαιρείται.
start( array( 'bot_list' => 'MyOwnBot' ) );
$said = static function ( $ua, $ip = '198.51.100.62' ) {
	$r = PNCP_Bots::explain( $ip, $ua, home_url( '/' ), array( 'Accept-Language' => 'el', 'Sec-Fetch-Mode' => 'navigate' ) );
	return (int) $r['code'];
};
t( 'Dola-SearchBot and MyloJobsBot are refused, also with a list of the site\'s own', 403 === $said( 'Mozilla/5.0 (compatible; Dola-SearchBot/1.0)' ) && 403 === $said( 'MyloJobsBot/1.0' ) );
t( '... and the site\'s own entry too; its list is as it was', 403 === $said( 'MyOwnBot/2' ) && 'MyOwnBot' === PNCP_Options::stored()['bot_list'] );
t( 'fasthttp is with the generic libraries: let through while they are allowed', 403 !== $said( 'fasthttp' ) );
start( array( 'block_http_libs' => 1 ) );
t( '... refused with "Also block generic HTTP libraries"', 403 === $said( 'fasthttp' ) );
start( array( 'allow_list' => 'MyloJobsBot' ) );
t( 'an entry in "Always allowed" still wins', 0 === $said( 'MyloJobsBot/1.0' ) );

/* ---------- DuckAssistBot, MistralAI-User: η επίσημη λίστα ---------- */
$lists = array();
foreach ( array( 'duckassist', 'mistral_user', 'updated' ) as $list ) {
	$lists[ $list ] = get_option( PNCP_Ip::LISTS_OPTION . '_' . $list, null );
	delete_option( PNCP_Ip::LISTS_OPTION . '_' . $list );
}
start( array( 'allow_ai_search' => 1, 'verify_ai_bots' => 1 ) );
$duck = 'DuckAssistBot/1.2; (+http://duckduckgo.com/duckassistbot.html)';
$mist = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; MistralAI-User/1.0; +https://docs.mistral.ai/robots)';
t( 'both lists are wanted when AI search is allowed and verified', ! array_diff( array( 'duckassist', 'mistral_user' ), PNCP_Ip::needed_lists() ) );
t( 'before a list is downloaded nobody is called fake', '' === PNCP_Bots::ai_verdict( $duck, '198.51.100.63', PNCP_Options::get() ) && 403 !== $said( $duck ) );
PNCP_Ip::store_list( 'duckassist', PNCP_Ip::parse_ranges( '{"creationTime":"2026-12-01","prefixes":[{"ipv4Prefix":"104.43.54.127/32"}]}' ) );
PNCP_Ip::store_list( 'mistral_user', PNCP_Ip::parse_ranges( '{"prefixes":[{"ipv4Prefix":"20.240.160.161/32"}]}' ) );
again();
t( 'DuckAssistBot: real from its address, fake from another', 'verified' === PNCP_Bots::ai_verdict( $duck, '104.43.54.127', PNCP_Options::get() ) && 403 === $said( $duck ) );
t( 'MistralAI-User: real from its address, fake from another', 'verified' === PNCP_Bots::ai_verdict( $mist, '20.240.160.161', PNCP_Options::get() ) && 403 === $said( $mist ) );
start( array( 'allow_ai_search' => 1, 'verify_ai_bots' => 0 ) );
t( 'without the check, by name as before', 403 !== $said( $duck ) && ! in_array( 'duckassist', PNCP_Ip::needed_lists(), true ) );
foreach ( $lists as $list => $value ) {
	null === $value ? delete_option( PNCP_Ip::LISTS_OPTION . '_' . $list ) : update_option( PNCP_Ip::LISTS_OPTION . '_' . $list, $value );
}

/* ---------- scrapelock check ---------- */
$cli = getenv( 'WP_CLI' );
if ( $cli ) {
	start();
	$local = (string) shell_exec( $cli . ' scrapelock check --ip=127.0.0.1 --ua="GPTBot/1.2" --format=json 2>/dev/null' );
	$other = (string) shell_exec( $cli . ' scrapelock check --ip=198.51.100.64 --ua="GPTBot/1.2" --format=json 2>/dev/null' );
	t( 'check: the server\'s own address says it is exempt', false !== strpos( $local, 'This address is exempt. Try from another connection.' ), $local );
	t( 'check: another address does not', '' !== $other && false === strpos( $other, 'exempt' ) && false !== strpos( $other, '403' ), $other );
} else {
	echo "SKIP check: no WP_CLI\n";
}

foreach ( $ids as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user['editor'] );
wp_delete_user( $user['author'] );
false === $keep ? delete_option( PNCP_OPTION ) : update_option( PNCP_OPTION, $keep );
echo $fails ? "\n$fails FAILED\n" : "\nOK\n";
exit( $fails ? 1 : 0 );
