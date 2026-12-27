<?php
/**
 * ScrapeLock 3.14.4 — καθαρισμός και ταχύτητα: λιγότερα ερωτήματα και λιγότερος κώδικας σε σελίδα επισκέπτη, με τα
 * ίδια hooks όπως πριν.
 *
 *   WP_DIR=/path/to/wordpress php t_3144_cleanup.php
 *
 * Μόνο σε WordPress δοκιμών· ο προσωρινός χρήστης διαγράφεται στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '203.0.113.50';
// Μια δεύτερη εκτέλεση με cookie σύνδεσης: φορτώθηκε ο «Έλεγχος αιτήματος»;
if ( getenv( 'PNCP_T_COOKIE' ) ) {
	list( $name, $value ) = explode( '=', getenv( 'PNCP_T_COOKIE' ), 2 );
	$_COOKIE[ $name ]     = $value;
	require $wp_dir . '/wp-load.php';
	echo wp_json_encode( array( get_current_user_id(), class_exists( 'PNCP_Tester', false ), has_action( 'admin_bar_menu', array( 'PNCP_Tester', 'admin_bar' ) ) ) );
	exit;
}
require $wp_dir . '/wp-load.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}

/* ---------- Κλάσεις που δεν φορτώνονται σε σελίδα επισκέπτη ---------- */
$lazy   = array( 'PNCP_Geo' => 'geo', 'PNCP_Attack_Report' => 'attack_report', 'PNCP_Self_Check' => 'self_check', 'PNCP_Ai_Search_List' => 'ai_search_list', 'PNCP_Alerts' => 'alerts' );
$loaded = array();
foreach ( array_merge( array_keys( $lazy ), array( 'PNCP_Site_Files', 'PNCP_Tester' ) ) as $class ) {
	if ( class_exists( $class, false ) ) {
		$loaded[] = $class;
	}
}
t( 'a visitor\'s request does not load the classes it does not run', ! $loaded, implode( ' ', $loaded ) );

// Τα ίδια hooks με το init() κάθε κλάσης: ίδιο όνομα, σειρά, προτεραιότητα, αριθμός ορισμάτων.
$hooks = static function ( $run ) {
	global $wp_filter;
	$was       = $wp_filter;
	$wp_filter = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Επιστρέφει αμέσως μετά.
	call_user_func( $run );
	$out = array();
	foreach ( $wp_filter as $hook => $object ) {
		foreach ( $object->callbacks as $priority => $list ) {
			foreach ( $list as $c ) {
				$out[] = "$hook $priority " . implode( '::', (array) $c['function'] ) . ' ' . $c['accepted_args'];
			}
		}
	}
	$wp_filter = $was; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	return $out;
};
foreach ( $lazy as $class => $method ) {
	$want = $hooks( array( $class, 'init' ) );
	$got  = $hooks( array( 'PNCP_Lazy', $method ) );
	t( "$class: the same hooks without loading the class", $want && $want === $got, implode( ' | ', array_merge( array_diff( $want, $got ), array( '<>' ), array_diff( $got, $want ) ) ) );
	$bad = array();
	foreach ( $got as $line ) {
		list( , , $call ) = explode( ' ', $line );
		if ( ! is_callable( explode( '::', $call ) ) ) {
			$bad[] = $call;
		}
	}
	t( "$class: every callback exists", ! $bad, implode( ' ', $bad ) );
}
t( 'the hooks are in place on this request', false !== has_action( 'pncp_alert', array( 'PNCP_Alerts', 'notify' ) ) && 1000 === has_filter( 'pre_http_request', array( 'PNCP_Self_Check', 'route_request' ) ) && 20 === has_action( 'update_option_' . PNCP_OPTION, array( 'PNCP_Attack_Report', 'sync_schedule' ) ) );

/* ---------- Οι ρυθμίσεις σε ένα ερώτημα ---------- */
$names = array( 'pncp_verify_files', 'pncp_lockdown', 'pncp_lockdown_snap', 'pncp_ip_lists_cloudflare', 'pncp_ip_lists_bunny', 'pncp_dc_groups' );
if ( function_exists( 'wp_prime_option_caches' ) && '' === PNCP_Defer::store() && ! is_multisite() ) {
	$read = static function ( $prime ) use ( $names ) {
		global $wpdb;
		wp_cache_flush();
		wp_load_alloptions();
		$was = $wpdb->num_queries;
		if ( $prime ) {
			PNCP_Options::prime();
		}
		$values = array_map( 'get_option', $names );
		$values[] = get_transient( PNCP_Server_Ips::OUTBOUND );
		return array( $wpdb->num_queries - $was, $values );
	};
	$one_by_one = $read( false );
	$together   = $read( true );
	t( 'the options most requests ask for take one query', 1 >= $together[0] && $together[0] <= $one_by_one[0], $together[0] . ' of ' . $one_by_one[0] );
	t( '… with the same values', $together[1] === $one_by_one[1] );
	// Μια ρύθμιση που αποθηκεύεται μετά το κοινό διάβασμα φαίνεται αμέσως.
	$was = get_option( 'pncp_verify_files', null );
	PNCP_Options::prime();
	update_option( 'pncp_verify_files', array( '/x.txt' => array( 'until' => 1 ) ), true );
	t( 'a value stored afterwards is seen at once', array( '/x.txt' => array( 'until' => 1 ) ) === get_option( 'pncp_verify_files' ) );
	null === $was ? delete_option( 'pncp_verify_files' ) : update_option( 'pncp_verify_files', $was, true );
} else {
	echo "SKIP one query: an object cache, APCu, a network or WordPress before 6.4\n";
}

/* ---------- «Έλεγχος αιτήματος»: μόνο για διαχειριστές ---------- */
$self  = static function ( $user ) use ( $wp_dir ) {
	$cookie = LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $user, time() + 600, 'logged_in' );
	$out    = (string) shell_exec( 'WP_DIR=' . escapeshellarg( $wp_dir ) . ' PNCP_T_COOKIE=' . escapeshellarg( $cookie ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' 2>/dev/null' );
	return json_decode( substr( $out, (int) strrpos( $out, '[' ) ), true );
};
$admins   = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$customer = wp_insert_user( array( 'user_login' => 'pncp_t_3144', 'user_pass' => wp_generate_password(), 'user_email' => 'pncp_t_3144@example.com', 'role' => 'subscriber' ) );
$as       = $self( (int) $customer );
t( 'a signed-in customer does not load "Check a request"', array( (int) $customer, false, false ) === $as, wp_json_encode( $as ) );
$as = $self( (int) $admins[0] );
t( 'an administrator has it in the toolbar', array( (int) $admins[0], true, 91 ) === $as, wp_json_encode( $as ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( (int) $customer );

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
