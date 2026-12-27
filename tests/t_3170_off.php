<?php
/**
 * ScrapeLock 3.17.0 — η προστασία κλείνει: το email, η υπενθύμιση, το «κλείσε για 1 ώρα».
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 WP_CLI="wp --path=…" php t_3170_off.php
 *
 * Μόνο σε WordPress δοκιμών· οι ρυθμίσεις επανέρχονται στο τέλος. Τα email γράφονται σε αρχείο, δεν στέλνονται.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = getenv( 'BASE' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
$box = $wp_dir . '/wp-content/t3170-mail.txt';
$mu  = $wp_dir . '/wp-content/mu-plugins/t3170-mail.php';
file_put_contents( $mu, "<?php\nadd_filter( 'pre_wp_mail', static function ( \$x, \$m ) {\n\tfile_put_contents( " . var_export( $box, true ) . ", wp_json_encode( \$m ) . \"\\n\", FILE_APPEND );\n\treturn ! file_exists( " . var_export( $box . '.fail', true ) . " );\n}, 10, 2 );\n" );
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '192.0.2.200';
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}

/** Ξαναδιαβάζει την κατάσταση του κλειδώματος και τα αρχεία του, όπως ένα νέο αίτημα (όπως στο t_lockdown.php). */
function fresh() {
	wp_cache_flush();
	( function () {
		self::$state        = null;
		self::$staff        = array();
		self::$own          = array();
		self::$limited_caps = null;
		self::$session_ok   = array();
	} )->bindTo( null, 'PNCP_Lockdown' )();
	clearstatcache();
	( function () {
		$json = self::ours( self::path() ) ? self::guard_json() : null;
		if ( null !== $json ) {
			$record        = self::guard_record( $json );
			self::$current = null !== $record ? $record : self::record( false, 0 );
			$copy          = self::read_snapshot_copy();
			self::$copy    = is_array( $copy ) ? $copy : false;
		} elseif ( defined( 'PNCP_LOCKDOWN_BEACON' ) ) {
			self::$current = self::record( false, 0 );
			self::$copy    = false;
		} else {
			self::$current = null;
			self::$copy    = null;
		}
		self::$file          = null;
		self::$file_at_start = false;
		self::$config        = null;
		self::$net_digests   = null;
	} )->bindTo( null, 'PNCP_Seal' )();
}

/** Καθαρό ξεκίνημα / τέλος: χωρίς κλείδωμα, φύλακα, μετρητές. */
function clean_lock() {
	PNCP_Seal::remove_guard();
	PNCP_Seal::remove_beacon();
	PNCP_Lockdown::fails_remove();
	foreach ( array( PNCP_Seal::SNAP, PNCP_Seal::DIGESTS, PNCP_Seal::WINDOW ) as $o ) {
		delete_option( $o );
	}
	foreach ( array( PNCP_Lockdown::OPTION, PNCP_Lockdown::LOG_OPTION, PNCP_Lockdown::FAILS_OPTION, PNCP_Lockdown::MUTEX, PNCP_Lockdown::MUTEX_PRI, PNCP_Lockdown::DB_FOREIGN ) as $o ) {
		delete_site_option( $o );
	}
	delete_metadata( 'user', 0, PNCP_Lockdown::PENDING_META, '', true );
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_site_transient_pncp_ld_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_pncp_ld_' ) . '%' ) );
	( function () {
		self::$state  = null;
		self::$tamper = '';
		self::$sig_ok = true;
	} )->bindTo( null, 'PNCP_Lockdown' )();
	( function () {
		self::$current = self::record( false, 0 );
		self::$copy    = false;
	} )->bindTo( null, 'PNCP_Seal' )();
	fresh();
}

/** Ιδιωτική μέθοδος. */
function call( $class, $method, ...$args ) {
	return ( function () use ( $method, $args ) {
		return self::$method( ...$args );
	} )->bindTo( null, $class )();
}

$sessions = array();
$cookies  = array();
/** Σύνδεση χρήστη: cookies για το HTTP και ίδια συνεδρία εδώ, ώστε τα nonces να ταιριάζουν. */
function as_user( $id ) {
	global $sessions, $cookies;
	if ( ! isset( $sessions[ $id ] ) ) {
		$expire           = time() + DAY_IN_SECONDS;
		$token            = WP_Session_Tokens::get_instance( $id )->create( $expire );
		$sessions[ $id ] = array(
			AUTH_COOKIE      => wp_generate_auth_cookie( $id, $expire, 'auth', $token ),
			LOGGED_IN_COOKIE => wp_generate_auth_cookie( $id, $expire, 'logged_in', $token ),
		);
	}
	$cookies                     = $sessions[ $id ];
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
	wp_set_current_user( $id );
}

/** Αίτημα HTTP: [κωδικός, σώμα, Location, cookies που έστειλε ο server]. */
function http( $path, $post = null, $extra = array() ) {
	global $base, $cookies;
	$ch  = curl_init( 0 === strpos( $path, 'http' ) ? $path : $base . $path );
	$jar = array();
	foreach ( $cookies as $k => $v ) {
		$jar[] = $k . '=' . rawurlencode( $v );
	}
	$opts = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_COOKIE         => implode( '; ', $jar ),
		CURLOPT_HTTPHEADER     => array_merge( array( 'User-Agent: Mozilla/5.0 Chrome/141', 'Accept-Language: en' ), $extra ),
		CURLOPT_TIMEOUT        => 60,
	);
	if ( null !== $post ) {
		$opts[ CURLOPT_POST ]       = true;
		$opts[ CURLOPT_POSTFIELDS ] = is_array( $post ) ? http_build_query( $post ) : $post;
	}
	curl_setopt_array( $ch, $opts );
	$out  = (string) curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	$hs   = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	curl_close( $ch );
	$head = substr( $out, 0, $hs );
	$loc  = preg_match( '/^location:\s*(\S+)/mi', $head, $m ) ? $m[1] : '';
	preg_match_all( '/^set-cookie:\s*([^=]+)=([^;]*)/mi', $head, $mm, PREG_SET_ORDER );
	$set = array();
	foreach ( $mm as $c ) {
		$set[ $c[1] ] = rawurldecode( $c[2] );
	}
	return array( $code, substr( $out, $hs ), $loc, $set );
}

function php_errors( $body ) {
	return preg_match( '/(Warning|Notice|Deprecated|Fatal error)<\/b>:|PHP (Warning|Notice|Deprecated)/', $body );
}

/** Ενέργεια της καρτέλας Lockdown: το μήνυμα της ανακατεύθυνσης (pncp_ld=…). */
function ld( $op, $fields = array() ) {
	list( $code, , $loc ) = http( '/wp-admin/admin-post.php', array_merge( array( 'action' => 'pncp_lockdown', 'op' => $op, '_wpnonce' => wp_create_nonce( 'pncp_lockdown' ) ), $fields ) );
	fresh();
	return 302 === $code && preg_match( '/pncp_ld=(\w+)/', $loc, $m ) ? $m[1] : "http $code";
}

/** Ο τρέχων κωδικός της εφαρμογής, για νέο βήμα κάθε φορά (χωρίς αναμονή 30″). */
function app_code( $secret ) {
	fresh();
	( function () {
		self::save( array_merge( self::state(), array( 'last_step' => 0 ) ) );
	} )->bindTo( null, 'PNCP_Lockdown' )();
	fresh();
	return PNCP_Totp::code( $secret, PNCP_Totp::step() );
}


/** Τα email από την τελευταία φορά. */
function mails() {
	global $box;
	$rows = file_exists( $box ) ? array_map( static function ( $l ) {
		return json_decode( $l, true );
	}, file( $box, FILE_IGNORE_NEW_LINES ) ) : array();
	file_exists( $box ) && unlink( $box );
	return array_values( array_filter( $rows, static function ( $m ) {
		return false !== strpos( $m['subject'], 'protection' );
	} ) );
}
/** Μόνο αυτά που κρατά η βάση, όπως σε νέο αίτημα. */
function again() {
	wp_cache_flush();
	PNCP_Options::flush();
}
function raw_on() {
	again();
	return ! empty( get_option( PNCP_OPTION )['enabled'] );
}
function on() {
	again();
	return PNCP_Status::is_enabled();
}
/** Καθαρή αρχή: ανοιχτή, χωρίς προηγούμενο email. */
function start( $more = array() ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'monitor_mode' => 0, 'monitor_until' => 0 ), $more ) );
	delete_option( PNCP_Off::OPTION );
	delete_transient( 'pncp_off_try' );
	delete_transient( 'pncp_off_synced' );
	wp_unschedule_hook( PNCP_Off::CRON );
	mails();
	again();
}
/** Η ώρα περνά: τα σημειωμένα πάνε πίσω. */
function pass_time( $seconds ) {
	$s = get_option( PNCP_Off::OPTION );
	foreach ( array( 'at', 'until', 'mailed' ) as $k ) {
		if ( ! empty( $s[ $k ] ) ) {
			$s[ $k ] -= $seconds;
		}
	}
	update_option( PNCP_Off::OPTION, $s );
	again();
}
function toggle( $fields ) {
	$r = http( '/wp-admin/admin-post.php', array_merge( array( 'action' => 'pncp_toggle', '_wpnonce' => wp_create_nonce( 'pncp_toggle' ) ), $fields ) );
	again();
	return $r;
}
/** Ένα bot ζητά την αρχική σελίδα: ο κωδικός της απάντησης. */
function bot() {
	global $base;
	$ch = curl_init( $base . '/' );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array( 'X-Test-IP: 198.51.100.77', 'User-Agent: GPTBot/1.2' ), CURLOPT_TIMEOUT => 30 ) );
	curl_exec( $ch );
	return (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
}
function cli( $args ) {
	exec( getenv( 'WP_CLI' ) . ' ' . $args . ' 2>&1', $out, $rc );
	again();
	return implode( "\n", $out );
}

$cookies = array();
if ( 0 === http( '/' )[0] ) {
	echo "FAIL ο server των δοκιμών δεν απαντά ($base): καμία δοκιμή δεν έτρεξε\n";
	unlink( $mu );
	exit( 1 );
}
clean_lock();
delete_option( 'pncp_server_ips' ); // Άλλες δοκιμές αφήνουν τη διεύθυνση του «bot» ως διεύθυνση του server.
delete_transient( 'pncp_server_outbound' );
$keep = get_option( PNCP_OPTION );
$old  = get_user_by( 'login', 'maria' );
$old && wp_delete_user( $old->ID );
$maria = wp_insert_user( array( 'user_login' => 'maria', 'user_pass' => wp_generate_password(), 'user_email' => 'maria@example.com', 'role' => 'administrator' ) );
as_user( $maria );
$page = '/wp-admin/options-general.php?page=scrapelock';

/* ---------- Ρυθμίσεις ίδιες με τις προεπιλογές: η πρώτη αλλαγή είναι αλλαγή, όχι νέα ρύθμιση ---------- */
start();
PNCP_Admin::register();
$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->options, array( 'option_value' => serialize( PNCP_Options::defaults() ) ), array( 'option_name' => PNCP_OPTION ) );
again();
$before = did_action( 'update_option_' . PNCP_OPTION );
PNCP_Off::turn_off( false );
t( 'settings equal to the defaults: turning off is seen, with an email', $before + 1 === did_action( 'update_option_' . PNCP_OPTION ) && ! on() && 1 === count( mails() ) );

/* ---------- Κλείσιμο χωρίς τέλος: το email ---------- */
start();
list( , $html ) = http( $page . '&pncp_confirm=disable' );
t( 'the confirmation offers 1 hour first, and "until I turn it on"', preg_match( '/name="hours" value="1"[^>]*button-primary.*Turn off until I turn it on/s', $html ) && ! php_errors( $html ) );
$r = toggle( array( 'state' => 'off' ) );
$m = mails();
t( 'off: protection is off', 302 === $r[0] && ! on() && 0 === PNCP_Off::until() );
t( '... one email at once, to the administration email', 1 === count( $m ) && get_option( 'admin_email' ) === $m[0]['to'], wp_json_encode( $m ) );
t( '... it says which account, when, and has the link to the settings', $m && false !== strpos( $m[0]['message'], '“maria”' ) && false !== strpos( $m[0]['message'], wp_date( get_option( 'time_format' ), PNCP_Off::state()['at'] ) ) && false !== strpos( $m[0]['message'], PNCP_Status::settings_url() ) );
$next = wp_next_scheduled( PNCP_Off::CRON );
t( '... the reminder is scheduled for 24 hours later', abs( $next - time() - DAY_IN_SECONDS ) < 10, (string) $next );
list( , $html ) = http( '/wp-admin/index.php?pncp_toggled=off' );
t( 'Dashboard while it is off: no PHP warning, no end time', ! php_errors( $html ) && false !== strpos( $html, 'Protection is disabled' ) && false === strpos( $html, 'turns on again by itself' ) );
http( $page . '&tab=bots' );
http( '/' );
do_action( PNCP_Log::CRON );
t( 'pages and the hourly task send nothing more', array() === mails() );

/* ---------- Η υπενθύμιση ---------- */
pass_time( DAY_IN_SECONDS - 60 );
PNCP_Off::tick();
t( 'one minute before 24 hours: nothing', array() === mails() );
pass_time( 61 );
do_action( PNCP_Off::CRON );
$m = mails();
t( 'after 24 hours: one reminder', 1 === count( $m ) && false !== strpos( $m[0]['subject'], 'still off' ) && false !== strpos( $m[0]['message'], '“maria”' ), wp_json_encode( $m ) );
pass_time( 3 * DAY_IN_SECONDS );
do_action( PNCP_Off::CRON );
do_action( PNCP_Log::CRON );
t( '... only one, also days later', array() === mails() && ! wp_next_scheduled( PNCP_Off::CRON ) );
start();
toggle( array( 'state' => 'off' ) );
mails();
wp_unschedule_hook( PNCP_Off::CRON );
pass_time( DAY_IN_SECONDS + 1 );
do_action( PNCP_Log::CRON );
t( 'the scheduled event was lost: the hourly task sends the reminder', 1 === count( mails() ) );
start();
toggle( array( 'state' => 'off' ) );
toggle( array( 'state' => 'on' ) );
mails();
t( 'turned on again: nothing is scheduled, no reminder', on() && ! wp_next_scheduled( PNCP_Off::CRON ) && ! PNCP_Off::state()['at'] );
PNCP_Off::tick( time() + 2 * DAY_IN_SECONDS );
t( '... also when the event still runs', array() === mails() );

/* ---------- Για 1 ώρα ---------- */
start( array( 'early_mode' => 1 ) );
toggle( array( 'state' => 'off', 'hours' => 1 ) );
$m     = mails();
$until = PNCP_Off::until();
t( 'off for 1 hour: off, with an end in 1 hour', ! on() && abs( $until - time() - HOUR_IN_SECONDS ) < 10 );
t( '... the email says when it turns on again', 1 === count( $m ) && false !== strpos( $m[0]['message'], PNCP_Off::clock( $until ) ) && false === strpos( $m[0]['message'], '24 hours' ), wp_json_encode( $m ) );
t( '... the event is at that time', wp_next_scheduled( PNCP_Off::CRON ) === $until );
list( , $html ) = http( $page );
t( '... the page says until when', false !== strpos( $html, 'Protection is off until ' . PNCP_Off::clock( $until ) ) && ! php_errors( $html ), preg_match( '/Protection is off[^<]*|pncp-state-badge.{300}/s', $html, $mm ) ? $mm[0] : substr( $html, 0, 300 ) );
$health = PNCP_Health::test_protection();
t( '... Site Health says who and until when', false !== strpos( $health['description'], 'maria' ) && false !== strpos( $health['description'], PNCP_Off::clock( $until ) ) );
t( '... a bot gets the page', 200 === bot() );
pass_time( HOUR_IN_SECONDS + 5 );
t( 'the hour is over, nothing ran yet: the setting is still off in the database', ! raw_on() );
t( '... but the next request of a bot is refused', 403 === bot() );
t( '... and a visitor does not wait for the change', ! raw_on() );
do_action( PNCP_Off::CRON );
t( 'the event writes the setting back', raw_on() && ! PNCP_Off::state()['at'] && ! wp_next_scheduled( PNCP_Off::CRON ) );
t( '... without an email', array() === mails() );
as_user( $maria );
start();
toggle( array( 'state' => 'off', 'hours' => 1 ) );
pass_time( HOUR_IN_SECONDS + 5 );
wp_unschedule_hook( PNCP_Off::CRON );
http( '/wp-admin/index.php' );
t( 'no scheduled events at all: the next wp-admin page writes it back', raw_on() );
start();
toggle( array( 'state' => 'off', 'hours' => 1 ) );
pass_time( HOUR_IN_SECONDS + 16 * MINUTE_IN_SECONDS );
$cookies = array();
http( '/' );
t( '... or, a quarter of an hour later, a visitor\'s page', raw_on() );
as_user( $maria );
start();
toggle( array( 'state' => 'off', 'hours' => 1 ) );
pass_time( HOUR_IN_SECONDS + 5 );
mails();
toggle( array( 'state' => 'off' ) );
t( 'turned off again just after the hour, for good: it stays off, with an email rule of its own', ! on() && 0 === PNCP_Off::until() && PNCP_Off::state()['at'] >= time() - 5 );
start();
toggle( array( 'state' => 'off', 'hours' => 1 ) );
http( '/wp-admin/options.php', array( 'option_page' => 'pncp_settings_group', 'action' => 'update' ) );
$s                = PNCP_Options::stored();
$s['log_enabled'] = empty( $s['log_enabled'] ) ? 1 : 0;
update_option( PNCP_OPTION, $s );
t( 'another setting saved within the hour: the end stays', ! on() && abs( PNCP_Off::until() - time() - HOUR_IN_SECONDS ) < 10 );
toggle( array( 'state' => 'on' ) );
toggle( array( 'state' => 'off' ) );
t( 'on and off again: the old end time is gone', ! on() && 0 === PNCP_Off::until() );
start();
toggle( array( 'state' => 'off', 'hours' => 72 ) );
t( 'only 1 hour can be asked for', 0 === PNCP_Off::until() && ! on() );

/* ---------- Πολλές αλλαγές, email που αποτυγχάνει ---------- */
start();
for ( $i = 0; $i < 5; $i++ ) {
	toggle( array( 'state' => 'off' ) );
	toggle( array( 'state' => 'on' ) );
}
toggle( array( 'state' => 'off' ) );
t( 'off and on six times in a row: one email', 1 === count( mails() ) );
pass_time( PNCP_Off::GAP );
do_action( PNCP_Off::CRON );
t( '... and the last one, still off, is told 5 minutes later', 1 === count( mails() ) && 1 === PNCP_Off::state()['told'] );
start();
touch( $box . '.fail' );
toggle( array( 'state' => 'off' ) );
t( 'the mail server fails: the switch still works, the email is not noted as sent', ! on() && 1 === count( mails() ) && 0 === PNCP_Off::state()['told'] );
for ( $i = 0; $i < 6; $i++ ) {
	pass_time( PNCP_Off::GAP );
	do_action( PNCP_Off::CRON );
}
t( '... tried three times in all, not for ever', 2 === count( mails() ) );
unlink( $box . '.fail' );

/* ---------- Από άλλους δρόμους ---------- */
start();
if ( getenv( 'WP_CLI' ) ) {
	$out = cli( 'scrapelock settings set enabled 0 --yes' );
	$m   = mails();
	t( 'from WP-CLI: an email that says so', ! on() && 1 === count( $m ) && false !== strpos( $m[0]['message'], 'WP-CLI' ), $out . wp_json_encode( $m ) );
} else {
	echo "SKIP WP-CLI (no WP_CLI)\n";
}
start();
wp_set_current_user( 0 );
update_option( PNCP_OPTION, array_merge( PNCP_Options::stored(), array( 'enabled' => 0 ) ) );
$m = mails();
t( 'from another plugin\'s code: an email that says so', 1 === count( $m ) && false !== strpos( $m[0]['message'], 'another plugin' ), wp_json_encode( $m ) );
as_user( $maria );
start();
add_filter( 'pncp_off_email_to', '__return_empty_string' );
update_option( PNCP_OPTION, array_merge( PNCP_Options::stored(), array( 'enabled' => 0 ) ) );
remove_filter( 'pncp_off_email_to', '__return_empty_string' );
t( 'filter pncp_off_email_to: no email', array() === mails() && 1 === PNCP_Off::state()['told'] );
start();
update_option( PNCP_OPTION, array_merge( PNCP_Options::stored(), array( 'enabled' => 0 ) ) );
delete_option( PNCP_Off::OPTION ); // Όπως ένα site που ήταν ήδη κλειστό πριν από την ενημέρωση.
mails();
wp_unschedule_hook( PNCP_Off::CRON );
do_action( PNCP_Log::CRON );
http( '/' );
t( 'already off before the update: it stays off, no email', ! on() && array() === mails() );

/* ---------- Ποιος μπορεί ---------- */
start();
t( 'without a nonce: refused', 403 === http( '/wp-admin/admin-post.php', array( 'action' => 'pncp_toggle', 'state' => 'off', 'hours' => 1 ) )[0] && on() );
$ed = wp_insert_user( array( 'user_login' => 'ed3170', 'user_pass' => wp_generate_password(), 'user_email' => 'ed3170@example.com', 'role' => 'editor' ) );
as_user( $ed );
t( 'an editor: refused', 403 === toggle( array( 'state' => 'off', 'hours' => 1 ) )[0] && on() && array() === mails() );
as_user( $maria );
$r = http( '/wp-admin/admin-post.php?action=pncp_toggle&state=off&hours=1&_wpnonce=' . wp_create_nonce( 'pncp_toggle' ) );
t( 'by a link (GET): only the confirmation page', false !== strpos( $r[2], 'pncp_confirm=disable' ) && on() );

/* ---------- Κλείδωμα του site μέσα στην ώρα ---------- */
start( array( 'early_mode' => 1 ) );
t( 'Lockdown: the app', 'setup' === ld( 'setup' ) );
list( , $html ) = http( $page . '&tab=lockdown' );
$secret = preg_match( '/<code class="pncp-ld-secret">([A-Z2-7 ]+)<\/code>/', $html, $mm ) ? str_replace( ' ', '', $mm[1] ) : '';
t( '... connected', 'connected' === ld( 'confirm', array( 'code' => PNCP_Totp::code( $secret, PNCP_Totp::step() ) ) ) );
toggle( array( 'state' => 'off', 'hours' => 1 ) );
mails();
$r = ld( 'lock', array( 'code' => app_code( $secret ), 'ack' => 1 ) );
t( '... off for 1 hour, then locked', 'locked' === $r && PNCP_Lockdown::is_locked() && ! on(), $r );
pass_time( HOUR_IN_SECONDS + 5 );
t( 'locked and the hour is over: protection is on by the clock', on() && ! raw_on() );
$cookies = array();
t( '... for bots too', 403 === bot() );
do_action( PNCP_Off::CRON );
do_action( PNCP_Log::CRON );
t( '... the event does not fight the lock', on() && PNCP_Lockdown::is_locked() );
clean_lock();
as_user( $maria );
http( '/wp-admin/index.php' );
t( 'unlocked: the setting is written back', raw_on() );

/* ---------- Τέλος ---------- */
$export = wp_json_encode( PNCP_Settings_Io::export() );
t( 'the end time and the name are not in the settings export', false === strpos( $export, 'maria' ) && false === strpos( $export, 'pncp_off' ) );
update_option( PNCP_OPTION, $keep );
delete_option( PNCP_Off::OPTION );
wp_unschedule_hook( PNCP_Off::CRON );
clean_lock();
wp_delete_user( $maria );
wp_delete_user( $ed );
unlink( $mu );
@unlink( $box );
echo $fails ? "\n$fails FAILED\n" : "\nOK\n";
exit( $fails ? 1 : 0 );
