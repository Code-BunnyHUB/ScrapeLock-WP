<?php
/**
 * ScrapeLock 3.14.3 — ειδοποιήσεις, αναφορές, αναζήτηση αντιγράφων και ScrapeLock Sites, σε πραγματικό WordPress.
 * Καμία σύνδεση στο δίκτυο και κανένα email: και τα δύο απαντώνται εδώ (pre_http_request, pre_wp_mail).
 *
 *   WP_DIR=/path/to/wordpress WP_CLI="wp --path=…" php t_3143_reports_hub.php
 *
 * Μόνο σε WordPress δοκιμών· οι επιλογές, τα άρθρα και τα γεγονότα επιστρέφουν στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
define( 'WP_ADMIN', true ); // Το πίσω μέρος: ο πίνακας ειδοποιήσεων, οι αναφορές, το ScrapeLock Sites.
$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php';
$_SERVER['PHP_SELF']    = '/wp-admin/tools.php';
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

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
function prop( $class, $name, $value ) {
	$p = new ReflectionProperty( $class, $name );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$p->setValue( null, $value );
}
/** Γράφει μια επιλογή όπως ένα άλλο αίτημα: μόνο στη βάση, χωρίς την cache αυτού του αιτήματος. */
function elsewhere( $option, $value ) {
	global $wpdb;
	$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $value ) ), array( 'option_name' => $option ) );
}

global $wpdb;
$names = array( PNCP_OPTION, 'pncp_alerts', 'pncp_alerts_secrets', 'pncp_alerts_queue', 'pncp_alerts_state', 'pncp_alerts_status', 'pncp_copyfind', 'pncp_copyfind_key', 'pncp_copyfind_state', 'pncp_copyfind_findings', 'pncp_hub_sites', 'pncp_hub_status', 'pncp_hub_key', 'pncp_hub_log', 'pncp_report', 'pncp_report_last', 'pncp_attack_report_last', 'cron', PNCP_Attacks::GEN_OPTION, PNCP_Options::EMERGENCY_OPTION );
$before = array();
foreach ( $names as $name ) {
	$before[ $name ] = get_option( $name, null );
}
$posts = array();
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );

$http = null; // Η απάντηση σε κάθε αίτημα HTTP της δοκιμής.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$http ) {
		return is_callable( $http ) ? $http( $args, $url ) : new WP_Error( 'test', 'no network in tests' );
	},
	1,
	3
);
$mails = array();
$mail  = static function () {
	return true;
};
add_filter(
	'pre_wp_mail',
	static function ( $pre, $atts ) use ( &$mails, &$mail ) {
		$mails[] = $atts;
		return $mail( $atts );
	},
	10,
	2
);
$json = static function ( $data ) {
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $data ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};

/* ---------- Ειδοποιήσεις: το ξετικάρισμα μένει ---------- */

/** Η φόρμα όπως τη στέλνει ο browser, με μερικά γεγονότα ξετικαρισμένα. */
$submit = static function ( $untick, $drop = array() ) {
	ob_start();
	PNCP_Alerts_Admin::render_section();
	$html = ob_get_clean();
	preg_match_all( '/<input\b[^>]*name="(pncp_alerts\[events\]\[(\w+)\])"[^>]*>/', $html, $m, PREG_SET_ORDER );
	$body = array();
	foreach ( $m as $row ) {
		$box = false !== strpos( $row[0], 'type="checkbox"' );
		if ( in_array( $row[2], $drop, true ) || ( $box && ( in_array( $row[2], $untick, true ) || ! preg_match( '/\schecked/', $row[0] ) ) ) ) {
			continue;
		}
		preg_match( '/value="([^"]*)"/', $row[0], $v );
		$body[] = rawurlencode( $row[1] ) . '=' . rawurlencode( $v[1] );
	}
	parse_str( implode( '&', $body ), $post );
	return isset( $post['pncp_alerts'] ) ? $post['pncp_alerts'] : array();
};
delete_option( 'pncp_alerts' );
$events = PNCP_Alerts::settings()['events'];
t( 'alerts: never saved: the events start as before', 1 === $events['login'] && 1 === $events['plugin'] && 0 === $events['summary'] );
PNCP_Alerts_Admin::save_input( $submit( array( 'login', 'plugin' ) ), array(), array() );
$events = PNCP_Alerts::settings()['events'];
t( 'alerts: an unticked event stays off after saving, the others stay on', 0 === $events['login'] && 0 === $events['plugin'] && 1 === $events['surge'], wp_json_encode( $events ) );
PNCP_Alerts_Admin::save_input( $submit( PNCP_Alerts::group_keys() ), array(), array() );
t( 'alerts: all of them unticked: all off', 0 === array_sum( PNCP_Alerts::settings()['events'] ), wp_json_encode( PNCP_Alerts::settings()['events'] ) );
$stored = get_option( 'pncp_alerts' );
unset( $stored['events']['breaker'] );
update_option( 'pncp_alerts', $stored );
$events = PNCP_Alerts::settings()['events'];
t( 'alerts: an event the saved settings do not know keeps its default, the saved ones stay off', 1 === $events['breaker'] && 0 === $events['login'] );
PNCP_Alerts_Admin::save_input( $submit( array(), array( 'breaker' ) ), array(), array() );
t( 'alerts: nor does a form that did not show it turn it off', 1 === PNCP_Alerts::settings()['events']['breaker'] );

// Ένα κανάλι ανοιχτό, για την ουρά.
update_option( 'pncp_alerts', array_replace_recursive( PNCP_Alerts::defaults(), array( 'channels' => array( 'email' => array( 'on' => 1, 'to' => 'a@example.com' ) ) ) ) );
update_option( 'pncp_alerts_queue', array( 'items' => array(), 'recent' => array(), 'dropped' => 0 ), false );
PNCP_Alerts::queue();
elsewhere( 'pncp_alerts_queue', array( 'items' => array( 'x' => array( 'g' => 'lists', 'k' => 'other', 't' => 'Other', 'l' => array(), 'n' => 1, 'first' => time(), 'last' => time(), 'due' => time(), 'ch' => array() ) ), 'recent' => array(), 'dropped' => 0 ) );
PNCP_Alerts::notify( 'surge', 'mine', 'Mine' );
wp_cache_delete( 'pncp_alerts_queue', 'options' );
t( 'alerts: an event another request queued meanwhile is not lost', array( 'other', 'mine' ) === array_column( array_values( PNCP_Alerts::queue()['items'] ), 'k' ), wp_json_encode( array_column( PNCP_Alerts::queue()['items'], 'k' ) ) );

// Λίστα που δεν κατέβηκε ποτέ.
$s = array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'verify_ai_bots' => 1, 'allow_ai_search' => 1 ) );
update_option( PNCP_OPTION, $s );
PNCP_Options::flush();
$needed = array_values( array_unique( PNCP_Ip::needed_lists() ) );
add_filter( 'pre_option_' . PNCP_Ip::LISTS_OPTION . '_updated', $none = static function () { return array(); } );
$lists_told = static function ( $now ) use ( &$state ) {
	update_option( 'pncp_alerts_queue', array( 'items' => array(), 'recent' => array(), 'dropped' => 0 ), false );
	$state = array_merge( $state, call( 'PNCP_Alerts', 'check_lists', $state, PNCP_Alerts::settings(), $now ) );
	return wp_json_encode( PNCP_Alerts::queue()['items'] );
};
$state = PNCP_Alerts::state();
$a     = $lists_told( time() );
$b     = $lists_told( time() + 3 * DAY_IN_SECONDS );
$c     = $lists_told( time() + 4 * DAY_IN_SECONDS );
t( 'alerts: a needed list that never downloaded is told after the waiting time, once', $needed && '[]' === $a && false !== strpos( $b, $needed[0] ) && '[]' === $c, "$a $b $c" );
$hub_entry = array( 'perms' => array(), 'ips' => 0 );
remove_filter( 'pre_option_' . PNCP_Ip::LISTS_OPTION . '_updated', $none );

// Sites: η παλιότερη λίστα, όποια κι αν είναι η σειρά.
$got = array();
foreach ( array( 0, 1 ) as $which ) {
	$some = static function () use ( $needed, $which ) {
		$all = array_fill_keys( $needed, 1700000000 );
		unset( $all[ $needed[ $which ] ] );
		return $all;
	};
	add_filter( 'pre_option_' . PNCP_Ip::LISTS_OPTION . '_updated', $some );
	$got[] = PNCP_Hub::status_data( $hub_entry )['lists_updated'];
	remove_filter( 'pre_option_' . PNCP_Ip::LISTS_OPTION . '_updated', $some );
}
t( 'sites: one list never downloaded shows as never, wherever it is in the order', count( $needed ) > 1 && array( 0, 0 ) === $got, wp_json_encode( $got ) );

/* ---------- ScrapeLock Sites: δύο αιτήματα μαζί ---------- */
$pair  = sodium_crypto_sign_keypair(); // Του site.
$mine  = sodium_crypto_sign_keypair(); // Του hub.
$entry = static function ( $n ) use ( $pair, $mine ) {
	return array( 'url' => "https://site$n.example/wp-json/", 'home' => "https://site$n.example/", 'name' => "Site $n", 'sec' => PNCP_Hub::seal( sodium_crypto_sign_secretkey( $mine ) ), 'site_pub' => PNCP_Hub::b64( sodium_crypto_sign_publickey( $pair ) ), 'added' => time() );
};
$ids   = array( str_repeat( 'a', 32 ), str_repeat( 'b', 32 ), str_repeat( 'c', 32 ) );
$reply = static function ( $args, $url, $data ) use ( $pair, $json ) {
	$text = wp_json_encode( $data );
	$path = '/' . PNCP_Hub::NS . '/' . basename( $url );
	return $json( array( 'data' => $text, 'sig' => PNCP_Hub::b64( sodium_crypto_sign_detached( PNCP_Hub::response_text( $args['headers']['X-ScrapeLock-Nonce'], $path, $text ), sodium_crypto_sign_secretkey( $pair ) ) ) ) );
};
$sites = array( $ids[0] => $entry( 1 ), $ids[1] => $entry( 2 ) );
update_option( 'pncp_hub_sites', $sites, false );
update_option( 'pncp_hub_status', array( $ids[1] => array( 'tried' => 1, 'seen' => 1, 'error' => '', 'data' => array( 'version' => 'old' ) ) ), false );
PNCP_Hub::statuses();
$http = static function ( $args, $url ) use ( $reply, $ids ) {
	elsewhere( 'pncp_hub_status', array( $ids[1] => array( 'tried' => 9, 'seen' => 9, 'error' => '', 'data' => array( 'version' => 'new' ) ) ) );
	return $reply( $args, $url, array( 'version' => '3.14.3' ) );
};
$row = PNCP_Hub::refresh_site( $ids[0] );
wp_cache_delete( 'pncp_hub_status', 'options' );
$status = PNCP_Hub::statuses();
t( 'sites: a refresh keeps the status another request stored while it waited', '' === $row['error'] && 'new' === $status[ $ids[1] ]['data']['version'] && '3.14.3' === $status[ $ids[0] ]['data']['version'], wp_json_encode( $status ) );
$http = static function ( $args, $url ) use ( $reply, $sites, $ids, $entry ) {
	elsewhere( 'pncp_hub_sites', $sites + array( $ids[2] => $entry( 3 ) ) );
	return $reply( $args, $url, array( 'done' => true ) );
};
PNCP_Hub::disconnect( $ids[0] );
wp_cache_delete( 'pncp_hub_sites', 'options' );
t( 'sites: a site connected while another is being disconnected is kept', array( $ids[1], $ids[2] ) === array_keys( PNCP_Hub::sites() ), wp_json_encode( array_keys( PNCP_Hub::sites() ) ) );
$http = null;

/* ---------- Αναζήτηση αντιγράφων ---------- */
$start = 'Η σωστή καθημερινή φροντίδα του δέρματος χρειάζεται υπομονή, συνέπεια και ';
foreach ( array( 'άσκηση', 'ζωή', 'Ισραήλ', 'υγεία', 'чай з молоком зараз', 'Citroë' ) as $end ) {
	$p = PNCP_Copyfind::extract( '<p>' . $start . $end . '.</p>' );
	t( "copies: a sentence that ends in “{$end}” gives its phrase whole", 1 === count( $p ) && $start . $end === $p[0], wp_json_encode( $p, JSON_UNESCAPED_UNICODE ) );
}
t( 'copies: quotes and dashes around a phrase still go', array( rtrim( $start ) . ' ζωή' ) === PNCP_Copyfind::extract( '<p>– ' . $start . 'ζωή…»</p>' ) );

$make = static function ( $n, $extra = array() ) use ( &$posts ) {
	$text = '';
	for ( $i = 1; $i <= 3; $i++ ) {
		$text .= "<p>Distinctive sentence number $n$i talks about pharmaceutical laboratories measuring extraordinary substances carefully.</p>";
	}
	$id      = wp_insert_post( array_merge( array( 'post_title' => "copy $n", 'post_status' => 'publish', 'post_content' => str_replace( array( '1', '2', '3', '4' ), array( 'alpha', 'beta', 'gamma', 'delta' ), $text ) ), $extra ) );
	$posts[] = $id;
	return $id;
};
register_post_type( 'pncp_t_copy', array( 'public' => true ) );
$type   = array( 'post_type' => 'pncp_t_copy' );
$cf     = array_merge( PNCP_Copyfind::defaults(), array( 'post_types' => array( 'pncp_t_copy' ), 'auto' => 1, 'cx' => 'cx', 'per_run' => 1 ) );
// 3.14.4: η υπηρεσία της Google τελείωσε την 1/1/2027· τα τεστ ρωτούν μια συμβατή, για να περνούν και μετά.
$other = static function () {
	return 'https://search.example/v1';
};
add_filter( 'pncp_copyfind_api_endpoint', $other );
delete_option( 'pncp_copyfind_state' );
delete_option( 'pncp_copyfind_findings' );
PNCP_Copyfind::set_api_key( 'test-key' );
PNCP_Copyfind::save_settings( $cf );
$one    = $make( 1, $type );
$two    = $make( 2, $type );
$locked = $make( 4, $type + array( 'post_password' => 'secret' ) );
$asked  = array();
$long   = str_repeat( 'φαρμακευτικός ', 30 );
$http   = static function ( $args, $url ) use ( &$asked, $json, $long ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	$asked[] = $q['q'];
	return $json( array( 'items' => array( array( 'link' => 'https://copy.example/' . count( $asked ), 'title' => 'α' . $long ) ) ) );
};
for ( $i = 0; $i < 6; $i++ ) {
	$r = PNCP_Copyfind::scan();
}
t( 'copies: one query a week: six weeks search the six phrases of two posts, each once', 6 === count( $asked ) && 6 === count( array_unique( $asked ) ) && $two === (int) PNCP_Copyfind::state()['cursor'], count( $asked ) . ' ' . wp_json_encode( PNCP_Copyfind::state() ) );
$http_ok = $http;
$cf['per_run'] = 4;
PNCP_Copyfind::save_settings( $cf );
delete_option( 'pncp_copyfind_state' );
$asked = array();
$r     = PNCP_Copyfind::scan();
t( 'copies: with room for a whole post, posts are still searched whole', 3 === $r['queries'] && $one === (int) PNCP_Copyfind::state()['cursor'], wp_json_encode( $r ) );
$cf['per_run'] = 20;
PNCP_Copyfind::save_settings( $cf );
$asked = array();
delete_option( 'pncp_copyfind_state' );
PNCP_Copyfind::scan();
t( 'copies: the text of a post with a password is not sent', 6 === count( $asked ) && false === strpos( implode( ' ', $asked ), 'delta' ), (string) count( $asked ) );
$bad = 0;
foreach ( PNCP_Copyfind::findings() as $row ) {
	$bad += wp_check_invalid_utf8( $row['title'] ) === $row['title'] && mb_strlen( $row['title'] ) <= 300 && mb_strlen( $row['title'] ) > 200 ? 0 : 1;
}
t( 'copies: a long Greek title is cut between letters', PNCP_Copyfind::findings() && 0 === $bad );
// 3.14.4: μετά το τέλος της υπηρεσίας της Google δεν στέλνεται τίποτα, ούτε από το WP-CLI.
$end = strtotime( '2027-01-02 00:00:00 UTC' );
t( 'copies: a compatible service keeps working after the end of Google\'s', PNCP_Copyfind::auto_ready( null, $end ) );
remove_filter( 'pncp_copyfind_api_endpoint', $other );
t( 'copies: Google is asked until its end', PNCP_Copyfind::auto_ready( null, $end - 1 ) );
delete_option( 'pncp_copyfind_state' );
$asked = array();
$r     = PNCP_Copyfind::scan( true, $end );
t( 'copies: after the end nothing is sent to Google and the reason is told', ! $asked && 0 === $r['queries'] && false !== strpos( $r['message'], '2027' ) && ! PNCP_Copyfind::auto_ready( null, $end ), wp_json_encode( $r ) );
$all = PNCP_Copyfind::settings();
t( 'copies: the stored choices and the key stay', 1 === (int) $all['auto'] && 'cx' === $all['cx'] && '' !== PNCP_Copyfind::api_key() );
add_filter( 'pncp_copyfind_api_endpoint', $other );
$http = null;

// Παλιό αποτύπωμα (έκδοση 1) που έχασε μια φράση: υπολογίζεται ξανά.
update_post_meta( $one, PNCP_Copyfind::META, array( 'v' => 1, 'h' => md5( get_post( $one )->post_content ), 'p' => array(), 't' => 1 ) );
t( 'copies: a fingerprint of an older version is computed again', 3 === count( PNCP_Copyfind::phrases( $one ) ) );

// Μετά τα 5000 πρώτα άρθρα.
$last = (int) $wpdb->get_var( "SELECT MAX(ID) FROM $wpdb->posts" );
$wpdb->query( 'BEGIN' );
for ( $i = 1; $i <= 5005; $i++ ) {
	$wpdb->query( $wpdb->prepare( "INSERT INTO $wpdb->posts (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_type) VALUES (%d, 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00', 'x', 'x', '', 'publish', '', '', '', '2020-01-01 00:00:00', '2020-01-01 00:00:00', '', 'pncp_t_copy')", $last + $i ) );
}
$wpdb->query( 'COMMIT' );
$ids_after = PNCP_Copyfind::post_ids( $last + 5003, 50 );
t( 'copies: posts after the first 5000 are reached', array( $last + 5004, $last + 5005 ) === $ids_after, wp_json_encode( $ids_after ) );
$wpdb->update( $wpdb->posts, array( 'post_content' => get_post( $two )->post_content ), array( 'ID' => $last + 5005 ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO $wpdb->postmeta (post_id, meta_key, meta_value) SELECT ID, %s, %s FROM $wpdb->posts WHERE post_type = 'pncp_t_copy' AND ID > %d AND ID < %d", PNCP_Copyfind::META, serialize( array( 'v' => 2, 'h' => md5( 'x' ), 'p' => array(), 't' => 1 ) ), $last, $last + 5005 ) );
wp_cache_flush();
PNCP_Copyfind::fill_missing( 10 );
t( 'copies: "fill missing" finds the one new post at the end', 3 === count( PNCP_Copyfind::phrases( $last + 5005, false ) ) );
$found = PNCP_Copyfind::check_text( get_post( $two )->post_content )['posts'];
t( 'copies: a pasted text is compared with every post', isset( $found[ $two ], $found[ $last + 5005 ] ) && 2 === count( $found ), wp_json_encode( array_keys( $found ) ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE post_id > %d", $last ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->posts WHERE ID > %d AND post_type = 'pncp_t_copy'", $last ) );
wp_cache_flush();

/* ---------- Αναφορά με email ---------- */
$tz_day = (int) wp_date( 'w' );
$report = array_merge( PNCP_Report::defaults(), array( 'enabled' => 1, 'weekday' => ( $tz_day + 2 ) % 7, 'recipients' => 'one@example.com, two@example.com' ) );
update_option( 'pncp_report', $report, false );
$last_sent = time() - DAY_IN_SECONDS;
update_option( 'pncp_report_last', $last_sent, false );
PNCP_Report::sync_schedule();
$next = (int) wp_next_scheduled( PNCP_Report::CRON );
t( 'report: after a change of the weekday the date shown is one the report goes on', $next - $last_sent >= 6 * DAY_IN_SECONDS && $next - $last_sent <= 14 * DAY_IN_SECONDS, (string) round( ( $next - $last_sent ) / DAY_IN_SECONDS, 1 ) );
$events_of = static function ( $hook ) {
	$out = array();
	foreach ( _get_cron_array() as $at => $hooks ) {
		foreach ( isset( $hooks[ $hook ] ) ? $hooks[ $hook ] : array() as $event ) {
			if ( $event['args'] ) {
				$out[] = array( $at - time(), $event['args'] );
			}
		}
	}
	return $out;
};
delete_option( 'pncp_report_last' );
$mails = array();
$mail  = static function ( $atts ) {
	return 'two@example.com' !== implode( ',', (array) $atts['to'] ) && 1 === count( (array) $atts['to'] );
};
do_action_ref_array( PNCP_Report::CRON, array() );
$to = array_map( static function ( $m ) { return implode( ',', (array) $m['to'] ); }, $mails );
t( 'report: one email per recipient, no address shown to the others', array( 'one@example.com', 'two@example.com' ) === $to, wp_json_encode( $to ) );
$retry = $events_of( PNCP_Report::CRON );
t( 'report: the address that failed is tried again in an hour', 1 === count( $retry ) && abs( $retry[0][0] - HOUR_IN_SECONDS ) < 10 && array( 'two@example.com' ) === $retry[0][1][0], wp_json_encode( $retry ) );
$mails = array();
if ( $retry ) {
	do_action_ref_array( PNCP_Report::CRON, $retry[0][1] );
}
t( 'report: … and only that one', 1 === count( $mails ) && 'two@example.com' === implode( ',', (array) $mails[0]['to'] ) );
$mails = array();
do_action_ref_array( PNCP_Report::CRON, array( array( 'two@example.com' ), 3 ) );
t( 'report: the third try is the last', 1 === count( $mails ) && 0 === count( array_filter( $events_of( PNCP_Report::CRON ), static function ( $e ) { return $e[1][1] > 3; } ) ) );
wp_unschedule_hook( PNCP_Report::CRON );

update_option( PNCP_OPTION, array_merge( $s, array( 'report_weekly' => 1 ) ) );
PNCP_Options::flush();
delete_option( 'pncp_attack_report_last' );
$mail = static function () {
	return false;
};
do_action_ref_array( PNCP_Attack_Report::CRON, array() );
$retry = $events_of( PNCP_Attack_Report::CRON );
t( 'attack report: an email that could not be sent is tried again in an hour', 1 === count( $retry ) && abs( $retry[0][0] - HOUR_IN_SECONDS ) < 10, wp_json_encode( $retry ) );
do_action_ref_array( PNCP_Attack_Report::CRON, array( 3 ) );
t( 'attack report: … three times at most', count( $retry ) === count( $events_of( PNCP_Attack_Report::CRON ) ) );
$mail = static function () {
	return true;
};

// Ο πίνακας User-Agent: ό,τι μόνο καταγράφηκε («Would block») δεν είναι απόρριψη.
$log = PNCP_Log::table();
$row = static function ( $ua, $code, $reason ) use ( $wpdb, $log ) {
	$wpdb->insert( $log, array( 'created' => gmdate( 'Y-m-d H:i:s' ), 'ip' => '198.51.100.9', 'ua' => $ua, 'code' => $code, 'reason' => $reason, 'hits' => 5 ) );
};
$row( 'T3143-would/1', 0, 'bot_ua' );
$row( 'T3143-refused/1', 403, 'bot_ua' );
$row( 'T3143-asked/1', 402, 'paycrawl' );
$uas = static function () {
	PNCP_Options::flush();
	return array_column( PNCP_Attack_Report::top_user_agents( 1, 199 ), 'ua' );
};
$list = $uas();
t( 'attack report: "Would block" rows are not listed as refused', in_array( 'T3143-refused/1', $list, true ) && ! in_array( 'T3143-would/1', $list, true ), wp_json_encode( $list ) );
update_option( PNCP_OPTION, array_merge( $s, array( 'monitor_mode' => 1 ) ) );
$list = $uas();
t( 'attack report: in "Monitor only" they are', ! PNCP_Options::monitoring() || in_array( 'T3143-would/1', $list, true ), wp_json_encode( $list ) );
update_option( PNCP_OPTION, $s );
PNCP_Options::flush();
$bots = call( 'PNCP_Report_Data', 'ai_bots', 7, time() )['blocked'];
$bots = array_column( $bots, 'hits', 'name' );
t( 'report: a 402 to an unknown User-Agent is not called a signed agent', ! isset( $bots[ __( 'Signed AI agent', 'scrapelock' ) ] ) && isset( $bots[ __( 'Other AI crawler', 'scrapelock' ) ] ), wp_json_encode( $bots ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ua LIKE %s', $log, 'T3143-%' ) );

// Κείμενα επισκεπτών στο email.
$attacks = PNCP_Attacks::table();
$hour    = (int) ( floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS );
foreach ( array( array( 'login_fail', '/wp-login.php', 'http://evil.example/x' ), array( 'login_fail', '/wp-login.php', 'www.evil.example' ), array( 'login_fail', '/wp-login.php', $admin->user_login ), array( 'probe', '/go/http://evil.example/', '' ) ) as $i => $a ) {
	$wpdb->insert( $attacks, array( 'hour_ts' => $hour, 'k' => md5( "t3143-$i" ), 'category' => $a[0], 'path' => $a[1], 'ip' => '198.51.100.9', 'detail' => $a[2], 'hits' => 100000, 'last_ts' => time() ) );
}
update_option( PNCP_Attacks::GEN_OPTION, wp_rand( 1000, 999999 ) ); // Χωρίς τα νούμερα που κρατήθηκαν πριν από λίγο.
$body = PNCP_Attack_Report::email( 7 )['body'];
t( 'attack report: a username that is an address is not a link in the email', false !== strpos( $body, '- www[.]evil[.]example:' ) && false !== strpos( $body, '/go/http[:]//evil' ) && false === strpos( $body, '://evil' ), $body );
foreach ( array( 0, 1, 2, 3 ) as $i ) {
	$wpdb->delete( $attacks, array( 'k' => md5( "t3143-$i" ) ) );
}
t( 'attack report: a real account is shown as it is', false !== strpos( $body, '- ' . $admin->user_login . ':' ) );

/* ---------- Ίχνος στο κείμενο ---------- */
update_option( PNCP_OPTION, array_merge( $s, array( 'text_trace' => 1, 'protect_admins' => 1 ) ) );
PNCP_Options::flush();

add_filter( 'pncp_should_protect', '__return_true' );
PNCP_Frontend::reset();
$q                = new WP_Query( array( 'p' => $one, 'post_type' => 'pncp_t_copy' ) );
$q->in_the_loop   = true;
$keep             = array( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] );
$GLOBALS['wp_query']     = $q;
$GLOBALS['wp_the_query'] = $q;
$pre = "<pre>\n<p>sudo rm file\n<li>one two</pre>";
$js  = '<script>var a = "<p>hello world</p>";</script><textarea><p>copy me now</p></textarea>';
$out = PNCP_Trace::content( "<p>First words here.</p>$pre$js<ul><li>Last item here.</li></ul>" );
t( 'trace: nothing is added inside pre, script or textarea', false !== strpos( $out, $pre . $js ) );
t( 'trace: the paragraphs and lists around them carry it', 2 === ( PNCP_Trace::find( $out )[0]['count'] ?? 0 ), wp_json_encode( PNCP_Trace::find( $out ) ) );
PNCP_Trace::private_page();
t( 'trace: page cache plugins are told not to keep the page', defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
$paths = array();
foreach ( array( 'random one', 'random two' ) as $word ) {
	$q = new WP_Query();
	$q->parse_query( array( 's' => $word ) );
	$GLOBALS['wp_query']    = $q;
	$_SERVER['REQUEST_URI'] = '/search/' . rawurlencode( $word ) . '/';
	$paths[]                = call( 'PNCP_Ai_Referrals', 'page_path' );
}
t( 'AI visits: searches are one row, not one for each word', 1 === count( array_unique( $paths ) ) && '' !== $paths[0], wp_json_encode( $paths ) );
list( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] ) = $keep;
$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php';
update_option( PNCP_OPTION, $s );
PNCP_Options::flush();

/* ---------- Κλειδί του Pay per crawl: όχι απλό κείμενο στη βάση ---------- */
$plain = 'x';
add_filter( 'wp_redirect', $stop = static function () { throw new RuntimeException( 'redirect' ); } );
$tokens = get_option( 'pncp_paycrawl_tokens', null );
$_POST  = array( 'op' => 'add', 'label' => 't3143' );
$_REQUEST = $_POST;
$src = new ReflectionClass( 'PNCP_Paycrawl_Admin' );
foreach ( array( '_wpnonce', '_pncp_paycrawl', '_pncp_nonce' ) as $field ) {
	$_POST[ $field ]    = wp_create_nonce( $src->hasConstant( 'ACTION' ) ? $src->getConstant( 'ACTION' ) : 'pncp_paycrawl' );
	$_REQUEST[ $field ] = $_POST[ $field ];
}
try {
	PNCP_Paycrawl_Admin::handle();
} catch ( RuntimeException $e ) {
	unset( $e );
}
remove_filter( 'wp_redirect', $stop );
$kept = (string) get_transient( PNCP_Paycrawl_Admin::NEW_TOKEN . $admin->ID );
ob_start();
call( 'PNCP_Paycrawl_Admin', 'render_new_token' );
$shown = ob_get_clean();
t( 'pay per crawl: the new token is not kept as plain text', '' !== $kept && ! PNCP_Paycrawl::well_formed( $kept ), $kept );
t( 'pay per crawl: … and is still shown once', '' !== $shown && false === get_transient( PNCP_Paycrawl_Admin::NEW_TOKEN . $admin->ID ) );
null === $tokens ? delete_option( 'pncp_paycrawl_tokens' ) : update_option( 'pncp_paycrawl_tokens', $tokens );
$_POST    = array();
$_REQUEST = array();

/* ---------- Emergency Mode από hub: το ζήτησε άνθρωπος ---------- */
$base = getenv( 'BASE' );
if ( $base ) {
	$site_was = get_option( 'pncp_hub_site', null );
	update_option( 'pncp_hub_site', array( 'hubs' => array( $ids[0] => array( 'pub' => PNCP_Hub::b64( sodium_crypto_sign_publickey( $mine ) ), 'name' => 'Hub', 'url' => 'https://hub.example/', 'added' => time(), 'perms' => array( 'emergency' => true ), 'ips' => false ) ), 'code_until' => 0 ), true );
	update_option( 'pncp_alerts', array_replace_recursive( PNCP_Alerts::defaults(), array( 'channels' => array( 'email' => array( 'on' => 1, 'to' => 'a@example.com' ) ) ) ) );
	update_option( 'pncp_alerts_queue', array( 'items' => array(), 'recent' => array(), 'dropped' => 0 ), false );
	update_option( PNCP_Options::EMERGENCY_OPTION, 0 );
	$route = '/' . PNCP_Hub::NS . '/action';
	$body  = wp_json_encode( array( 'action' => 'emergency_start', 'hours' => 1 ) );
	$nonce = bin2hex( random_bytes( 16 ) );
	$sig   = PNCP_Hub::b64( sodium_crypto_sign_detached( PNCP_Hub::request_text( 'POST', $route, $body, time(), $nonce, $ids[0] ), sodium_crypto_sign_secretkey( $mine ) ) );
	$got   = (string) file_get_contents( $base . '/wp-json' . $route, false, stream_context_create( array( 'http' => array( 'method' => 'POST', 'ignore_errors' => true, 'timeout' => 20, 'content' => $body, 'header' => "Content-Type: application/json\r\nX-Test-HTTPS: 1\r\nX-ScrapeLock-Hub: {$ids[0]}\r\nX-ScrapeLock-Time: " . time() . "\r\nX-ScrapeLock-Nonce: $nonce\r\nX-ScrapeLock-Signature: $sig\r\n" ) ) ) );
	wp_cache_flush();
	$items = array_values( PNCP_Alerts::queue()['items'] );
	t( 'alerts: Emergency Mode started from a hub is not called automatic', 1 === count( $items ) && 'emergency_start' === $items[0]['k'] && __( 'Emergency Mode started', 'scrapelock' ) === $items[0]['t'], $got . wp_json_encode( $items ) );
	PNCP_Options::set_emergency( 0, false );
	null === $site_was ? delete_option( 'pncp_hub_site' ) : update_option( 'pncp_hub_site', $site_was );
} else {
	echo "SKIP Emergency Mode from a hub: BASE is not set\n";
}

/* ---------- Απενεργοποίηση και ενεργοποίηση ---------- */
$cli = getenv( 'WP_CLI' );
if ( $cli ) {
	$wp   = static function ( $args ) use ( $cli ) {
		return (string) shell_exec( $cli . ' ' . $args . ' 2>/dev/null' );
	};
	$has  = static function ( $hook ) {
		wp_cache_flush();
		return (bool) wp_next_scheduled( $hook );
	};
	$cf['auto'] = 1;
	PNCP_Copyfind::save_settings( $cf );
	update_option( 'pncp_hub_sites', $sites, false );
	PNCP_Hub::ensure_cron();
	$wp( 'plugin deactivate scrapelock' );
	t( 'deactivation removes both events', ! $has( PNCP_Copyfind::CRON ) && ! $has( PNCP_Hub::CRON ) );
	$wp( 'plugin activate scrapelock' );
	remove_filter( 'pncp_copyfind_api_endpoint', $other ); // Το WP-CLI ρωτά τη Google: μετά το τέλος της δεν προγραμματίζεται τίποτα.
	t( 'activation: the weekly copy search is back (until the end of Google\'s service)', PNCP_Copyfind::api_ended() !== $has( PNCP_Copyfind::CRON ) );
	t( 'activation: the refresh of ScrapeLock Sites is back, every 15 minutes', $has( PNCP_Hub::CRON ) && PNCP_Hub::INTERVAL === wp_get_schedule( PNCP_Hub::CRON ) );
	$cf['auto'] = 0;
	PNCP_Copyfind::save_settings( $cf );
	delete_option( 'pncp_hub_sites' );
	$wp( 'plugin deactivate scrapelock' );
	$wp( 'plugin activate scrapelock' );
	t( 'activation: neither where they are off', ! $has( PNCP_Copyfind::CRON ) && ! $has( PNCP_Hub::CRON ) );
} else {
	echo "SKIP deactivation and activation: WP_CLI is not set\n";
}

/* ---------- Επαναφορά ---------- */
foreach ( $posts as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $before as $name => $value ) {
	wp_cache_delete( $name, 'options' );
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( PNCP_Hub::NONCE_PREFIX ) . '%' ) );
wp_cache_flush();
PNCP_Options::flush();
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
