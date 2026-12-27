<?php
/**
 * ScrapeLock 3.14.3 — Κλείδωμα, έλεγχος αρχείων και WP-CLI: οι διορθώσεις της ομάδας «lockdown», σε πραγματικό
 * WordPress. Όσες γραμμές έχουν «*» αποτυγχάνουν στην 3.14.2.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8099 WP_CLI="wp --path=…" php t_3143_lockdown.php
 *
 * Μόνο σε WordPress δοκιμών· ό,τι αλλάζει επιστρέφει στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = rtrim( (string) getenv( 'BASE' ), '/' );
$wp_cli = (string) getenv( 'WP_CLI' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
putenv( 'PNCP_TEST_IP=192.0.2.77' );
define( 'WP_USE_THEMES', false );
// Πριν φορτώσει το WordPress, όπως ένα plugin που δηλώνει τις ρυθμίσεις της πύλης του.
$GLOBALS['wp_filter'] = array(
	'pncp_lockdown_payment_options' => array(
		10 => array(
			'pncp_t3143' => array(
				'function'      => static function ( $names ) {
					$names[] = 't3143_gateway';
					return $names;
				},
				'accepted_args' => 1,
			),
		),
	),
);
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
$_SERVER['REQUEST_METHOD'] = 'POST';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? '  [' . substr( (string) $extra, 0, 600 ) . ']' : '' ) . "\n";
}
function call( $class, $method, ...$args ) {
	if ( ! method_exists( $class, $method ) ) {
		return "no $method()";
	}
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
/** Όπως ένα νέο αίτημα. */
function fresh() {
	wp_cache_flush();
	clearstatcache();
	( function () {
		self::$state      = null;
		self::$tamper     = '';
		self::$sig_ok     = true;
		self::$older      = false;
		self::$staff      = array();
		self::$own        = array();
		self::$session_ok = array();
	} )->bindTo( null, 'PNCP_Lockdown' )();
	( function () {
		$json = self::ours( self::path() ) ? self::guard_json() : null;
		if ( null !== $json ) {
			$record        = self::guard_record( $json );
			self::$current = null !== $record ? $record : self::record( false, 0 );
			$copy          = self::read_snapshot_copy();
			self::$copy    = is_array( $copy ) ? $copy : false;
		} else {
			self::$current = self::record( false, 0 );
			self::$copy    = false;
		}
		self::$file          = null;
		self::$file_at_start = false;
		self::$config        = null;
		self::$net_digests   = null;
	} )->bindTo( null, 'PNCP_Seal' )();
}
function state_save( $changes, $free = false ) {
	fresh();
	$ok = ( function ( $changes, $free ) {
		return self::save( array_merge( self::state(), $changes ), $free );
	} )->bindTo( null, 'PNCP_Lockdown' )( $changes, $free );
	fresh();
	return $ok;
}
/** Κλειδώνει όπως η σελίδα (κατάσταση, φύλακας, αντίγραφο ρυθμίσεων· με αποτύπωμα αρχείων αν ζητηθεί). */
function lock_now( $scope = null, $files = false, $more = array() ) {
	state_save( array_merge( array( 'locked' => true, 'until' => 0, 'since' => time(), 'ack' => true, 'unlocked_by' => 0, 'unlock_session' => '', 'scope' => $scope ), $more ) );
	PNCP_Seal::take_snapshot();
	if ( $files ) {
		PNCP_Integrity::snapshot();
	}
	fresh();
}
function unlock_now() {
	state_save( array( 'locked' => false, 'until' => 0, 'unlocked_by' => 0, 'unlock_session' => '', 'net' => 0 ), true );
	PNCP_Seal::forget_snapshots();
	PNCP_Seal::forget_window();
	fresh();
}
/** Μια επιλογή κατευθείαν στη βάση. */
function raw_set( $option, $value ) {
	global $wpdb;
	if ( null === $value ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $option ) );
	} elseif ( ! $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $option ) ) ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => $option, 'option_value' => maybe_serialize( $value ), 'autoload' => 'off' ) );
	}
	fresh();
}
function raw_get( $option ) {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	return null === $v ? null : maybe_unserialize( $v );
}
function forget_alerts() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%pncp\\_ld\\_%' ESCAPE '\\'" ); // phpcs:ignore
	foreach ( (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%pncp_ld_%'" ) as $name ) {
		delete_option( $name );
	}
	wp_cache_flush();
}
/** Το αποτύπωμα των αρχείων αλλαγμένο και υπογεγραμμένο ξανά (όπως το έγραψε μια άλλη έκδοση ή ένας άλλος φάκελος). */
function baseline_edit( $callback ) {
	$stored          = get_option( PNCP_Integrity::BASELINE );
	$files           = json_decode( PNCP_Integrity::unpack_json( $stored['files'] ), true );
	list( $stored, $files ) = $callback( $stored, $files );
	$stored['files'] = PNCP_Integrity::pack_json( wp_json_encode( $files ) );
	unset( $stored['sig'] );
	$stored['sig'] = PNCP_Seal::sign( $stored );
	raw_set( PNCP_Integrity::BASELINE, $stored );
}
function events( $event ) {
	return count( array_keys( wp_list_pluck( (array) get_site_option( PNCP_Lockdown::LOG_OPTION, array() ), 'event' ), $event, true ) );
}
class Pncp_T3143_Stop extends Exception {}
/** Μια ενέργεια της σελίδας Lockdown στην ίδια διεργασία: το μήνυμα της ανακατεύθυνσης. */
function ld( $op, $fields = array() ) {
	$_POST                = array_merge( array( 'op' => $op ), $fields );
	$_REQUEST['_wpnonce'] = wp_create_nonce( PNCP_Lockdown::ACTION );
	$stop = static function ( $url ) {
		throw new Pncp_T3143_Stop( $url );
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		PNCP_Lockdown::handle();
		$url = '';
	} catch ( Pncp_T3143_Stop $e ) {
		$url = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $stop, 1 );
	$_POST = array();
	return preg_match( '/pncp_ld=(\w+)/', $url, $m ) ? $m[1] : $url;
}
function cli( $args, $env = '' ) {
	global $wp_cli;
	exec( $env . $wp_cli . ' scrapelock ' . $args . ' 2>&1', $out, $rc );
	return array( $rc, implode( "\n", $out ) );
}

$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $null, $atts ) {
		global $mails, $on_mail;
		$mails[] = $atts;
		if ( $on_mail ) {
			$on_mail();
		}
		return true;
	},
	10,
	2
);
add_filter( 'pre_http_request', static function () { return new WP_Error( 'off', 'no network in this test' ); } );
add_filter( 'pncp_spawn_cron', '__return_false' );

/* ---------- Αρχή: ξεκλείδωτο, με εφαρμογή ---------- */
global $wpdb;
$touch  = array( PNCP_OPTION, PNCP_Lockdown::OPTION, PNCP_Lockdown::LOG_OPTION, PNCP_Integrity::BASELINE, PNCP_Integrity::REPORT, PNCP_Integrity::DB_CODE, 'pncp_integrity_alerted', 'pncp_integrity_stat', 'pncp_lockdown_activity', 'pncp_lockdown_mailcode', 'pncp_lockdown_seen', 'default_role', 'admin_email', 'blog_public', 't3143_gateway', 'woocommerce_gateway_order', 'pncp_settings_backups' );
$backup = array();
foreach ( $touch as $name ) {
	$backup[ $name ] = raw_get( $name );
}
$pass    = $wpdb->get_var( "SELECT user_pass FROM {$wpdb->users} WHERE ID = 1" );
$content = PNCP_Paths::content();
$tmp     = get_temp_dir() . 'pncp3143ld-' . strtolower( wp_generate_password( 8, false ) );
wp_mkdir_p( $tmp );
$made   = array();
$finish = static function () use ( $backup, $pass, $tmp, &$made ) {
	global $wpdb;
	PNCP_Seal::remove_guard();
	PNCP_Seal::remove_beacon();
	foreach ( $made as $file ) {
		if ( file_exists( $file ) || is_link( $file ) ) {
			unlink( $file );
		}
	}
	foreach ( array( PNCP_Seal::SNAP, PNCP_Seal::DIGESTS, PNCP_Seal::WINDOW, PNCP_Integrity::SCAN ) as $name ) {
		raw_set( $name, null );
	}
	foreach ( $backup as $name => $value ) {
		if ( '' !== $name ) {
			raw_set( $name, $value );
		}
	}
	$wpdb->update( $wpdb->users, array( 'user_pass' => $pass ), array( 'ID' => 1 ) );
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'wpcode' AND post_title = 'pncp-t3143'" );
	forget_alerts();
	exec( 'rm -rf ' . escapeshellarg( $tmp ) );
};
register_shutdown_function( $finish );

PNCP_Seal::remove_guard();
PNCP_Seal::remove_beacon();
foreach ( array( PNCP_Seal::SNAP, PNCP_Seal::DIGESTS, PNCP_Seal::WINDOW, PNCP_Lockdown::OPTION, PNCP_Lockdown::LOG_OPTION, PNCP_Integrity::BASELINE, PNCP_Integrity::REPORT, PNCP_Integrity::DB_CODE, 'pncp_integrity_alerted' ) as $name ) {
	raw_set( $name, null );
}
forget_alerts();
wp_set_current_user( 1 );
$expire = time() + DAY_IN_SECONDS;
$token  = WP_Session_Tokens::get_instance( 1 )->create( $expire );
$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( 1, $expire, 'logged_in', $token );
$secret = PNCP_Totp::new_secret();
$codes  = array( 'abcd-2345', 'bcde-3456', 'cdef-4567' );
$setup  = array(
	'secret' => call( 'PNCP_Lockdown', 'seal', $secret ),
	'codes'  => array_map( array( 'PNCP_Lockdown', 'hash_code' ), $codes ),
	'ack'    => true,
);
t( 'start: the app is connected, the site is not locked', state_save( $setup ) && PNCP_Lockdown::configured() && ! PNCP_Lockdown::is_locked() );

/* ---------- 1. Κώδικας στη βάση ---------- */
$snippet = static function ( $code ) use ( $wpdb ) {
	$now = current_time( 'mysql' );
	$wpdb->insert( $wpdb->posts, array( 'post_type' => 'wpcode', 'post_status' => 'publish', 'post_title' => 'pncp-t3143', 'post_content' => $code, 'post_date' => $now, 'post_date_gmt' => $now, 'post_modified' => $now, 'post_modified_gmt' => $now, 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
	return (int) $wpdb->insert_id;
};
lock_now( null, true );
t( 'locked, nothing changed: no finding in the database code', array() === PNCP_Integrity::check_db_code() );
$report = PNCP_Integrity::check();
t( 'locked, nothing changed: no finding in the files', ! PNCP_Integrity::findings( $report ), wp_json_encode( array_slice( PNCP_Integrity::findings( $report ), 0, 3 ) ) );
$db_row = raw_get( PNCP_Integrity::DB_CODE );
$id     = $snippet( '<?php echo 1;' );
raw_set( PNCP_Integrity::DB_CODE, null );
$found = PNCP_Integrity::check_db_code();
t( '* a deleted fingerprint of the database code is reported, and not taken again', array( 'fingerprint' ) === $found && null === raw_get( PNCP_Integrity::DB_CODE ), wp_json_encode( $found ) );
raw_set( PNCP_Integrity::DB_CODE, $db_row );

$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
// Ένα site κλειδωμένο με την 3.14.2: το αποτύπωμα δεν έχει το «db_code».
$older = static function () {
	baseline_edit(
		static function ( $stored, $files ) {
			unset( $stored['db_code'] );
			return array( $stored, $files );
		}
	);
	forget_alerts();
};
$older();
$n = count( $mails );
t( 'locked with 3.14.2: no alarm after the update (database code)', array() === PNCP_Integrity::check_db_code() && count( $mails ) === $n );
t( 'locked with 3.14.2: the fingerprint of the files is still genuine', ! PNCP_Integrity::baseline()['tampered'] && ! PNCP_Integrity::findings( PNCP_Integrity::check() ) );
raw_set( PNCP_Integrity::DB_CODE, null );
t( '* locked with 3.14.2: from the first check on, a deleted one is reported too', array( 'fingerprint' ) === PNCP_Integrity::check_db_code() );
$older();
raw_set( PNCP_Integrity::DB_CODE, null );
t( 'locked before 3.6: the fingerprint of the database code is taken, no alarm', array() === PNCP_Integrity::check_db_code() && is_array( raw_get( PNCP_Integrity::DB_CODE ) ) );

forget_alerts();
$id     = $snippet( '<?php echo 2;' );
$rows   = events( 'db_code' );
$n      = count( $mails );
$first  = PNCP_Integrity::check_db_code();
$rows1  = events( 'db_code' );
$mails1 = count( $mails );
forget_alerts(); // Μια ώρα μετά.
$second = PNCP_Integrity::check_db_code();
t( 'a new snippet is reported, once in the log and once by email', array( 'wpcode #' . $id ) === $first && $rows + 1 === $rows1 && $n + 1 === $mails1, wp_json_encode( array( $first, $rows1, $mails1 ) ) );
t( '* an hour later it is still found, not logged or emailed again', $first === $second && events( 'db_code' ) === $rows1 && count( $mails ) === $mails1, events( 'db_code' ) . ' ' . count( $mails ) );
$wpdb->update( $wpdb->posts, array( 'post_content' => '<?php echo 3;' ), array( 'ID' => $id ) );
PNCP_Integrity::check_db_code();
t( 'changed once more: reported again', count( $mails ) === $mails1 + 1 );
unlock_now();

lock_now( array( 'plugins', 'users' ), true );
forget_alerts();
$wpdb->update( $wpdb->posts, array( 'post_content' => '<?php echo 4;' ), array( 'ID' => $id ) );
$found = PNCP_Integrity::check_db_code();
t( '* a lock of plugins and users only: an edited snippet is not an attack', array() === $found, wp_json_encode( $found ) );
unlock_now();
lock_now( array( 'settings' ), true );
$wpdb->update( $wpdb->posts, array( 'post_content' => '<?php echo 5;' ), array( 'ID' => $id ) );
t( 'a lock of the settings: it is', array( 'wpcode #' . $id ) === PNCP_Integrity::check_db_code() );
$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
unlock_now();

/* ---------- 2. Αποτύπωμα μέσα σε προσωρινό ξεκλείδωμα ---------- */
lock_now( null, true );
state_save( array( 'until' => time() + 3600, 'unlocked_by' => 1 ) );
PNCP_Integrity::mark_stale();
PNCP_Integrity::snapshot(); // «Take a new fingerprint».
$new    = $content . '/uploads/pncp-t3143-update.php';
$made[] = $new;
wp_mkdir_p( dirname( $new ) );
file_put_contents( $new, "<?php // an update after the fingerprint\n" );
state_save( array( 'until' => 0, 'unlocked_by' => 0 ) ); // Τελείωσε.
$report = PNCP_Integrity::check();
$found  = PNCP_Integrity::findings( $report );
t( '* an update after "Take a new fingerprint", during the same unlock, is not "changed while locked"', ! isset( $found[ $new ] ), wp_json_encode( $found ) );
t( '* ... it is listed as changed while unlocked', isset( $report['unlocked']['added'] ) && in_array( $new, $report['unlocked']['added'], true ) );
file_put_contents( $new, "<?php // changed while locked\n" );
$found = PNCP_Integrity::findings( PNCP_Integrity::check() );
t( 'changed after that, while locked: reported', isset( $found[ $new ] ) && 'changed' === $found[ $new ] );

/* ---------- 3. Οι ειδοποιήσεις πάνε στη διεύθυνση του κλειδώματος ---------- */
$signed = get_option( 'admin_email' );
raw_set( 'admin_email', 'someone.else@example.net' );
file_put_contents( $content . '/uploads/pncp-t3143-two.php', "<?php // new\n" );
$made[] = $content . '/uploads/pncp-t3143-two.php';
$mails  = array();
PNCP_Integrity::check();
$to = wp_list_pluck( $mails, 'to' );
t( '* "Changed files found" goes to the address signed when the site was locked', $to && array( $signed ) === array_values( array_unique( $to ) ), wp_json_encode( $to ) );
raw_set( 'admin_email', $signed );

/* ---------- 4. Πάρα πολλά αρχεία ---------- */
baseline_edit(
	static function ( $stored, $files ) use ( $content ) {
		for ( $i = 0; $i < 1500; $i++ ) {
			$files[ $content . '/plugins/gone/' . $i . '.php' ] = 'x';
		}
		return array( $stored, $files );
	}
);
$report = PNCP_Integrity::check();
t( '* at most 1000 removed files are kept in the report', 1000 === count( $report['removed'] ), (string) count( $report['removed'] ) );
unlink( $new );
unlink( $content . '/uploads/pncp-t3143-two.php' );
unlock_now();

/* ---------- 5. Το site μεταφέρθηκε σε άλλο φάκελο ---------- */
lock_now( null, true );
$core = PNCP_Paths::core();
baseline_edit(
	static function ( $stored, $files ) use ( $core ) {
		$out = array();
		foreach ( $files as $path => $hash ) {
			$out[ 0 === strpos( $path, $core . '/' ) ? '/srv/old-host/site/public' . substr( $path, strlen( $core ) ) : $path ] = $hash;
		}
		$out['/srv/old-host/site/public/index.php'] = str_repeat( 'a', 64 ); // Άλλαξε στη μεταφορά.
		return array( $stored, $out );
	}
);
$found = PNCP_Integrity::findings( PNCP_Integrity::check() );
t( '* moved to another folder: only the file that really changed is reported', array( $core . '/index.php' => 'changed' ) === $found, count( $found ) . ' ' . wp_json_encode( array_slice( $found, 0, 3 ) ) );
t( '* ... and the fingerprint lists the files where they are now', isset( PNCP_Integrity::baseline()['files'][ $core . '/wp-load.php' ] ) );
unlock_now();

/* ---------- 6. Όνομα αρχείου που δεν είναι UTF-8 ---------- */
$odd    = $content . "/uploads/pncp-t3143-caf\xe9.php";
$made[] = $odd;
if ( false !== @file_put_contents( $odd, "<?php // Latin-1 name\n" ) ) {
	lock_now( null, true );
	$found = PNCP_Integrity::findings( PNCP_Integrity::check() );
	t( '* a file whose name is not UTF-8 is not reported at every check', ! $found, wp_json_encode( $found, JSON_INVALID_UTF8_SUBSTITUTE ) );
	file_put_contents( $odd, "<?php // changed\n" );
	t( '* ... and is reported when it changes', array( 'changed' ) === array_values( PNCP_Integrity::findings( PNCP_Integrity::check() ) ) );
	unlock_now();
	unlink( $odd );
}

/* ---------- 7. Κλείδωμα ορισμένων μερών: διαγραφές και επεξεργασία ---------- */
lock_now( array( 'settings', 'users' ), true );
do_action( 'deleted_plugin', 'x/x.php', true );
t( '* plugins not frozen: after a deletion a new fingerprint is taken', PNCP_Integrity::baseline()['stale'] );
PNCP_Integrity::check();
unlock_now();
lock_now( array( 'files', 'plugins' ), true );
do_action( 'deleted_plugin', 'x/x.php', true );
t( 'plugins frozen: not', ! PNCP_Integrity::baseline()['stale'] );
unlock_now();

/* ---------- 8. Ρυθμίσεις πληρωμών ---------- */
update_option( 't3143_gateway', 'mine' );
update_option( 'woocommerce_gateway_order', array( 'cod' => 0 ) );
lock_now( array( 'payments' ) );
update_option( 't3143_gateway', 'other' );
update_option( 'woocommerce_gateway_order', array( 'cod' => 5 ) );
t( '* a lock of the payment settings keeps the options of pncp_lockdown_payment_options', 'mine' === raw_get( 't3143_gateway' ), (string) raw_get( 't3143_gateway' ) );
t( '* ... and the order of the payment methods', array( 'cod' => 0 ) === raw_get( 'woocommerce_gateway_order' ) );
raw_set( 't3143_gateway', 'planted' );
PNCP_Seal::verify_options();
t( '* ... also when they are changed in the database', 'mine' === raw_get( 't3143_gateway' ) );
unlock_now();
lock_now( array( 'users' ) );
update_option( 't3143_gateway', 'other' );
t( 'payment settings not frozen: they can change', 'other' === raw_get( 't3143_gateway' ), wp_json_encode( array( raw_get( 't3143_gateway' ), PNCP_Lockdown::is_locked(), PNCP_Lockdown::scope(), PNCP_Lockdown_Scope::option_frozen( 't3143_gateway' ) ) ) );
unlock_now();
// Κλειδωμένο με την 3.14.2: το αντίγραφο δεν έχει τις νέες επιλογές.
lock_now();
$snap   = raw_get( PNCP_Seal::SNAP );
$record = raw_get( PNCP_Seal::DIGESTS );
foreach ( array( 't3143_gateway', 'woocommerce_gateway_order' ) as $name ) {
	unset( $snap['values'][ $name ], $record['digests'][ $name ] );
}
unset( $snap['sig'], $record['sig'] );
$snap['sig']   = PNCP_Seal::sign( $snap );
$record['sig'] = PNCP_Seal::sign( $record );
raw_set( PNCP_Seal::SNAP, $snap );
raw_set( PNCP_Seal::DIGESTS, $record );
forget_alerts();
$mails = array();
raw_set( 't3143_gateway', 'before the update' );
PNCP_Seal::verify_options();
t( 'a lock from 3.14.2: options its snapshot does not list raise no alarm and stay', ! $mails && 'before the update' === raw_get( 't3143_gateway' ), wp_json_encode( wp_list_pluck( $mails, 'message' ) ) );
unlock_now();

/* ---------- 9. «Κλείδωμα πάλι» ---------- */
$window = static function () {
	lock_now();
	state_save( array( 'until' => time() + 3600, 'unlocked_by' => 1, 'unlock_session' => call( 'PNCP_Lockdown', 'session_hash', wp_get_session_token() ) ) );
};
$window();
$role = 'subscriber' === get_option( 'default_role' ) ? 'contributor' : 'subscriber';
raw_set( 'default_role', $role ); // Αλλαγή όσο είναι ανοιχτό (όχι από τη συνεδρία που ξεκλείδωσε, π.χ. WP-CLI).
$seen    = array();
$on_mail = static function () use ( $base, &$seen ) {
	// Ένας επισκέπτης ακριβώς τότε: άλλη διεργασία.
	$ctx    = stream_context_create( array( 'http' => array( 'timeout' => 20, 'ignore_errors' => true, 'header' => "X-Test-IP: 192.0.2.99\r\nUser-Agent: Mozilla/5.0 Chrome/141\r\n" ) ) );
	$seen[] = strlen( (string) @file_get_contents( $base . '/?t3143=' . count( $seen ), false, $ctx ) );
};
$mails  = array();
$result = ld( 'relock' );
$on_mail = null;
fresh();
t( '"Lock again now" locks', 'locked' === $result && PNCP_Lockdown::is_locked(), $result );
t( '* a visit while the emails are sent does not put back what the owner had changed', $seen && $role === raw_get( 'default_role' ), wp_json_encode( $seen ) . ' ' . raw_get( 'default_role' ) );
PNCP_Seal::verify_options();
t( '* ... and the new value is the one that is kept', $role === raw_get( 'default_role' ) && $role === PNCP_Seal::snapshot()['values']['default_role'] );
unlock_now();
$window();
$refuse = static function ( $value, $old ) { return $old; };
add_filter( 'pre_update_site_option_' . PNCP_Lockdown::OPTION, $refuse, PHP_INT_MAX, 2 );
$mails  = array();
$result = ld( 'relock' );
remove_filter( 'pre_update_site_option_' . PNCP_Lockdown::OPTION, $refuse, PHP_INT_MAX );
fresh();
t( '* the database refuses the write: the page says so, no "locked" email', 'savefail' === $result && ! $mails, $result . ' ' . count( $mails ) );
t( '... and the site is still unlocked, for the owner too', (bool) PNCP_Lockdown::unlocked_until() && 'locked' === ld( 'relock' ) );
fresh();
t( '... the next try locks', PNCP_Lockdown::is_locked() );
unlock_now();

/* ---------- 10. Κωδικός ανάκτησης: νέα εφαρμογή χωρίς το τηλέφωνο ---------- */
lock_now();
$result = ld( 'unlock', array( 'code' => $codes[0], 'minutes' => 0 ) );
fresh();
t( 'a recovery code unlocks', 'unlocked' === $result && ! PNCP_Lockdown::is_locked(), $result );
$result = ld( 'remove', array( 'code' => $codes[0] ) );
fresh();
t( 'the same recovery code again: refused', 'wrong' === $result && PNCP_Lockdown::configured(), $result );
$result = ld( 'codes', array( 'code' => $codes[1] ) );
t( 'new recovery codes still need the app', 'wrong' === $result, $result );
$result = ld( 'remove', array( 'code' => $codes[1] ) );
fresh();
t( '* another one removes the app, so a new one can be connected', 'removed' === $result && ! PNCP_Lockdown::configured() && 'setup' === ld( 'setup' ), $result );
delete_user_meta( 1, PNCP_Lockdown::PENDING_META );
PNCP_Lockdown::fails_remove();
delete_site_option( PNCP_Lockdown::FAILS_OPTION );
state_save( $setup );
lock_now();
$result = ld( 'remove', array( 'code' => $codes[2] ) );
fresh();
t( 'while locked the app cannot be removed, with any code', 'removed' !== $result && PNCP_Lockdown::is_locked() && PNCP_Lockdown::configured(), $result );

/* ---------- 11. Κωδικός πρόσβασης προσωπικού ---------- */
$hash = static function () use ( $wpdb ) { return $wpdb->get_var( "SELECT user_pass FROM {$wpdb->users} WHERE ID = 1" ); };
unlock_now();
wp_set_password( 'the owner knows this', 1 );
lock_now();
$was = $hash();
get_userdata( 1 );
wp_set_password( 'somebody else', 1 );
fresh();
t( '* locked: wp_set_password() for an administrator: the password stays', $was === $hash() );
t( '* ... the owner signs in, the new password does not', wp_authenticate( 'admin', 'the owner knows this' ) instanceof WP_User && is_wp_error( wp_authenticate( 'admin', 'somebody else' ) ) );
// WordPress 6.2 - 6.6: η ενέργεια χωρίς το τρίτο όρισμα.
get_userdata( 1 );
$wpdb->update( $wpdb->users, array( 'user_pass' => wp_hash_password( 'somebody else' ) ), array( 'ID' => 1 ) );
clean_user_cache( 1 );
do_action( 'wp_set_password', 'somebody else', 1 );
fresh();
t( '* the same on WordPress before 6.7', $was === $hash() );
wp_set_password( 'the owner knows this', 1 );
fresh();
t( 'the same password stored again (a newer format) is accepted', $was !== $hash() && wp_authenticate( 'admin', 'the owner knows this' ) instanceof WP_User );
$errors = new WP_Error();
do_action( 'validate_password_reset', $errors, get_userdata( 1 ) );
t( '* a reset link sent before the lock: the form says why not', in_array( 'pncp_locked', $errors->get_error_codes(), true ) );
$member = wp_insert_user( array( 'user_login' => 'pncp_t3143', 'user_pass' => 'one', 'user_email' => 't3143@example.com', 'role' => 'subscriber' ) );
$errors = new WP_Error();
do_action( 'validate_password_reset', $errors, get_userdata( $member ) );
wp_set_password( 'two', $member );
t( 'a customer can still reset the password while locked', ! $errors->has_errors() && wp_authenticate( 'pncp_t3143', 'two' ) instanceof WP_User );
wp_delete_user( $member );
if ( '' !== $wp_cli ) {
	exec( $wp_cli . ' eval ' . escapeshellarg( 'wp_set_password( "from the server", 1 );' ) . ' 2>&1', $o, $rc );
	fresh();
	t( 'WP-CLI: the owner who forgot the password still gets in while locked', wp_authenticate( 'admin', 'from the server' ) instanceof WP_User, implode( ' ', $o ) );
}
unlock_now();
wp_set_password( 'free', 1 );
t( 'not locked: passwords change as usual', wp_authenticate( 'admin', 'free' ) instanceof WP_User );

/* ---------- 12. Αυτόματο κλείδωμα χωρίς φύλακα ---------- */
PNCP_Seal::remove_guard();
$guard  = PNCP_Seal::path();
$made[] = $guard;
file_put_contents( $guard, "<?php\n// Another file under this name.\n" );
fresh();
state_save( array( 'auto' => array( 'night' => -1, 'idle' => 1 ) ) );
$mails = array();
$rows  = events( 'auto_failed' );
$done  = PNCP_Lockdown::auto_lock( 'test' );
PNCP_Lockdown::auto_lock( 'test' );
t( '* the automatic lock cannot work: logged and emailed, once', ! $done && events( 'auto_failed' ) === $rows + 1 && 1 === count( $mails ), events( 'auto_failed' ) . ' ' . count( $mails ) );
ob_start();
PNCP_Lockdown_Panel::render_options();
t( '* ... and the Lockdown options say so', false !== strpos( ob_get_clean(), 'cannot write the guard file' ) );
unlink( $guard );
fresh();
ob_start();
PNCP_Lockdown_Panel::render_options();
$html = ob_get_clean();
t( 'with the guard: no such notice, and it locks', false === strpos( $html, 'cannot write the guard file' ) && PNCP_Lockdown::auto_lock( 'test' ) && PNCP_Lockdown::is_locked() );

/* ---------- 13. Κωδικός με email: ένα αίτημα τη φορά ---------- */
unlock_now();
raw_set( 'pncp_lockdown_mailcode', null );
lock_now( null, false, array( 'mailcode' => array( 'owner@example.com' ) ) );
$lock_file = PNCP_Lockdown::local_lock_file();
if ( ! PNCP_Lockdown::db_lock_usable() ) {
	$handle = fopen( $lock_file, 'c+' );
	flock( $handle, LOCK_EX );
	$mails  = array();
	$result = PNCP_Lockdown_Mailcode::send( 1 );
	flock( $handle, LOCK_UN );
	fclose( $handle );
	t( '* while another code is handled no second one is sent', 'busy' === $result && ! $mails, $result );
}
raw_set( 'pncp_lockdown_mailcode', null );
$mails  = array();
$result = PNCP_Lockdown_Mailcode::send( 1 );
$text   = $mails ? (string) $mails[0]['message'] : '';
t( 'the emailed code is sent, a second one waits', 'mailsent' === $result && 'mailwait' === PNCP_Lockdown_Mailcode::send( 1 ), $result );
$result = preg_match( '/(\d{5}) (\d{5})/', $text, $m ) ? ld( 'unlock', array( 'code' => $m[1] . $m[2], 'minutes' => 0 ) ) : 'no code';
fresh();
t( 'the emailed code unlocks', 'unlocked' === $result && ! PNCP_Lockdown::is_locked(), $result );

/* ---------- 14. Αρχείο κλειδώματος που είναι σύνδεσμος ---------- */
$target = $tmp . '/target.txt';
file_put_contents( $target, 'mine' );
if ( file_exists( $lock_file ) ) {
	unlink( $lock_file );
}
symlink( $target, $lock_file );
call( 'PNCP_Lockdown', 'local_lock', 0 );
call( 'PNCP_Lockdown', 'local_unlock' );
t( '* the lock file is a link: its target is not written', 'mine' === file_get_contents( $target ), file_get_contents( $target ) );
unlink( $lock_file );

/* ---------- 15. Μέλη με IPv4 και IPv6, ανέβασμα επισκεπτών ---------- */
update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'shared_alert' => 1, 'shared_ips' => 2, 'monitor_mode' => 0 ) ) );
PNCP_Options::flush();
$member = wp_insert_user( array( 'user_login' => 'pncp_t3143m', 'user_pass' => 'one', 'user_email' => 't3143m@example.com', 'role' => 'subscriber' ) );
wp_set_current_user( $member );
$from = static function ( $ip ) {
	putenv( 'PNCP_TEST_IP=' . $ip );
	PNCP_Ip::reset();
	return PNCP_Accounts::observe();
};
$from( '198.51.100.10' );
$r = $from( '2001:db8:1:2::5' );
t( '* one device with an IPv4 and an IPv6 address is one place', array( 1, false ) === $r, wp_json_encode( $r ) );
$r = $from( '198.51.100.11' );
t( 'two IPv4 addresses are two', array( 2, true ) === $r, wp_json_encode( $r ) );
wp_set_current_user( 0 );
wp_delete_user( $member );
putenv( 'PNCP_TEST_IP=192.0.2.78' );
PNCP_Ip::reset();
$rows = count( PNCP_Lockdown_Activity::rows() );
PNCP_Lockdown_Activity::note( 'upload:a1.php' );
PNCP_Lockdown_Activity::note( 'upload:a2.php' );
t( '* refused uploads of a visitor: one row per address, not one per file name', count( PNCP_Lockdown_Activity::rows() ) === $rows + 1, (string) ( count( PNCP_Lockdown_Activity::rows() ) - $rows ) );
wp_set_current_user( 1 );

/* ---------- 16. WP-CLI ---------- */
if ( '' !== $wp_cli ) {
	unlock_now();
	$set = static function ( $s ) {
		update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'private_paths' => '' ), $s ) );
		PNCP_Options::flush();
	};
	$set( array( 'rate_limit' => 44 ) );
	cli( 'settings set rate_limit 45' );
	list( $rc, $out ) = cli( 'settings undo --dry-run' );
	fresh();
	t( '* settings undo --dry-run shows the change and restores nothing', 0 === $rc && '45' === (string) raw_get( PNCP_OPTION )['rate_limit'] && preg_match( '/rate_limit\s*\|?\s*45\s*\|?\s*44/', $out ), $out );
	cli( 'settings undo' );
	fresh();
	t( 'settings undo restores', '44' === (string) raw_get( PNCP_OPTION )['rate_limit'] );

	$site = $tmp . '/site';
	wp_mkdir_p( $site );
	$wp_block = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
	file_put_contents( $site . '/htaccess.prod', $wp_block );
	symlink( 'htaccess.prod', $site . '/.htaccess' );
	list( $rc, $out ) = cli( 'rules install --apache=' . escapeshellarg( $site . '/.htaccess' ) . ' --yes --test-cmd=true --reload-cmd=true' );
	$text = (string) file_get_contents( $site . '/.htaccess' );
	t( '* rules install into a .htaccess that is a link: what else is in the file stays', 0 === $rc && false !== strpos( $text, $wp_block ) && false !== strpos( $text, '# BEGIN ScrapeLock' ), $out );
	t( '... and it is still a link', is_link( $site . '/.htaccess' ) && ! file_exists( $site . '/htaccess.prod.old' ) );

	$conf = $tmp . '/a.conf';
	$left = static function () use ( $tmp ) { return glob( $tmp . '/*.{new,old}', GLOB_BRACE ); };
	file_put_contents( $conf, "# old\n" );
	exec( 'echo n | ' . $wp_cli . ' scrapelock rules install --nginx-http=' . escapeshellarg( $conf ) . ' --test-cmd=true --reload-cmd=true 2>&1', $o1, $rc );
	t( '* "no" to the question: nothing installed, no .new file left', "# old\n" === file_get_contents( $conf ) && ! $left(), wp_json_encode( $left() ) );

	$set( array( 'cdn_only' => 1, 'cdn_secret' => 'first-secret.12345', 'ip_header' => 'cf-connecting-ip' ) );
	list( , $out ) = cli( 'rules install --nginx-http=' . escapeshellarg( $conf ) . ' --yes --test-cmd=true --reload-cmd=true' );
	if ( false !== strpos( (string) file_get_contents( $conf ), 'first-secret' ) ) {
		$set( array( 'cdn_only' => 1, 'cdn_secret' => 'second-secret.67890', 'ip_header' => 'cf-connecting-ip' ) );
		list( , $out ) = cli( 'rules install --nginx-http=' . escapeshellarg( $conf ) . ' --dry-run' );
		t( '* after the CDN secret was changed the diff shows neither the old nor the new one', false !== strpos( $out, '[secret]' ) && false === strpos( $out, 'first-secret' ) && false === strpos( $out, 'second-secret' ), $out );
	} else {
		t( 'the CDN secret is in the installed rules (needed for the next check)', false, $out );
	}
	$set( array() );
	file_put_contents( $conf, "# old\n" );
	file_put_contents( $tmp . '/b.conf', "# old\n" );
	$log    = $tmp . '/reloads.txt';
	$reload = 'echo x >> ' . escapeshellarg( $log ) . '; [ "$(wc -l < ' . escapeshellarg( $log ) . ')" -ne 2 ]'; // Η δεύτερη φορά αποτυγχάνει.
	list( $rc, $out ) = cli( 'rules install --nginx-http=' . escapeshellarg( $conf ) . ' --apache=' . escapeshellarg( $tmp . '/b.conf' ) . ' --yes --test-cmd=true --reload-cmd=' . escapeshellarg( $reload ) );
	t( '* two servers, the second reload fails: the first one reads the files put back', 0 !== $rc && "# old\n" === file_get_contents( $conf ) && 3 === count( file( $log ) ), $out );

	// Το αντίγραφο του wp-config.php στη δοκιμή του --save-constant.
	$cache = $tmp . '/fcgi';
	$temp  = $tmp . '/temp';
	wp_mkdir_p( $cache . '/a/bc' );
	wp_mkdir_p( $temp );
	file_put_contents( $cache . '/a/bc/' . str_repeat( '0', 29 ) . 'bca', "x\nKEY: httpGET127.0.0.1/\n" );
	$config = $tmp . '/wp-config.php';
	$real   = (string) file_get_contents( PNCP_Paths::config() );
	if ( false === strpos( $real, "require_once ABSPATH . 'wp-settings.php';" ) ) {
		$real = str_replace( "require_once(ABSPATH . 'wp-settings.php');", "require_once ABSPATH . 'wp-settings.php';", $real );
	}
	file_put_contents( $config, str_replace( '__DIR__', var_export( rtrim( $wp_dir, '/' ), true ), $real ) );
	$env     = 'WP_CONFIG_PATH=' . escapeshellarg( $config ) . ' TMPDIR=' . escapeshellarg( $temp ) . ' WP_TEMP_DIR=' . escapeshellarg( $temp ) . ' ';
	$command = 'umask 022; ' . $env . $wp_cli . ' scrapelock cache status --cache-dir=' . escapeshellarg( $cache ) . ' --save-constant --yes';
	$proc    = proc_open( $command . ' > ' . escapeshellarg( $tmp . '/save.txt' ) . ' 2>&1', array(), $pipes );
	$modes   = array();
	do {
		usleep( 3000 );
		clearstatcache();
		foreach ( (array) glob( $temp . '/pncp-wp-config*' ) as $file ) {
			$mode = @fileperms( $file );
			if ( $mode && @filesize( $file ) ) {
				$modes[ decoct( $mode & 0777 ) ] = true;
			}
		}
		$status = proc_get_status( $proc );
	} while ( $status['running'] );
	proc_close( $proc );
	$out = (string) file_get_contents( $tmp . '/save.txt' );
	t( 'cache status --save-constant adds the line', false !== strpos( (string) file_get_contents( $config ), 'SCRAPELOCK_FASTCGI_CACHE_PATH' ), $out );
	t( '* its trial copy of wp-config.php is readable by the owner only', array( '600' ) === array_map( 'strval', array_keys( $modes ) ), wp_json_encode( array_keys( $modes ) ) . $out );
	t( '... and is removed', ! glob( $temp . '/pncp-wp-config*' ) );
	file_put_contents( $config, str_replace( '__DIR__', var_export( rtrim( $wp_dir, '/' ), true ), $real ) );
	lock_now();
	list( $rc, $out ) = cli( 'cache status --cache-dir=' . escapeshellarg( $cache ) . ' --save-constant --yes', $env );
	t( '* locked: --save-constant does not write wp-config.php', 0 !== $rc && false === strpos( (string) file_get_contents( $config ), 'SCRAPELOCK_FASTCGI_CACHE_PATH' ), $out );
	unlock_now();
}

echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
