<?php
/**
 * ScrapeLock 3.15.0 — τι μπορεί να αντιγραφεί πάντα (τηλέφωνα, email, διευθύνσεις, δικοί σας selectors), ο κωδικός
 * στο σημάδι του αναγνώστη και πότε έρχεται το θόλωμα. Οι κανόνες του browser δοκιμάζονται στο docker/copies.mjs.
 *
 *   WP_DIR=/path/to/wordpress php t_3150_copy.php
 *
 * Μόνο σε WordPress δοκιμών· ρυθμίσεις και χρήστες επανέρχονται στο τέλος.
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
$_SERVER['REMOTE_ADDR']    = '203.0.113.51';
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
$keep = get_option( PNCP_OPTION );
$set  = static function ( $more ) use ( $keep ) {
	update_option( PNCP_OPTION, array_merge( (array) $keep, $more ) );
	PNCP_Options::flush();
};

/* ---------- Ρυθμίσεις: υπάρχοντα site όπως πριν, νέες εγκαταστάσεις με τα νέα ---------- */
$old = array(
	'copy_contacts'        => 0,
	'copy_selectors'       => '',
	'user_mark_show'       => 'name',
	'blur_on_capture_when' => 'away',
);
$is  = static function ( $have, $want ) {
	foreach ( $want as $k => $v ) {
		if ( ! array_key_exists( $k, $have ) || (string) $have[ $k ] !== (string) $v ) {
			return false;
		}
	}
	return true;
};
t( 'an upgrade stores the values that change nothing', $is( PNCP_Options::new_in_3150(), $old ) && 4 === count( PNCP_Options::new_in_3150() ) );
$new = PNCP_Options::install_defaults();
t( 'a new install: contacts can be copied, a code on the mark, the blur only after a shortcut', $is( $new, array( 'copy_contacts' => 1, 'user_mark_show' => 'code', 'blur_on_capture_when' => 'keys' ) ) );
t( 'a new install keeps the mark and the blur off', empty( $new['user_mark'] ) && empty( $new['blur_on_capture'] ) );
$before = array_diff_key( (array) $keep, $old );
update_option( PNCP_OPTION, $before );
update_option( 'pncp_version', '3.14.4' );
PNCP_Options::flush();
$er = error_reporting( error_reporting() & ~E_DEPRECATED ); // Το SQLite των δοκιμών γκρινιάζει σε dbDelta().
$GLOBALS['wpdb']->hide_errors();
$GLOBALS['wpdb']->suppress_errors();
pncp_maybe_upgrade();
error_reporting( $er );
$after = get_option( PNCP_OPTION );
t( '3.14.4 to 3.15.0: the four settings come in as before, every other value stays', $is( $after, $old ) && array_diff_key( $after, $old ) == $before ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
t( 'the upgrade is noted', PNCP_VERSION === get_option( 'pncp_version' ) );
foreach ( array_keys( $old ) as $key ) {
	t( "$key: in export, page-cache keys, tab and with a name", in_array( $key, PNCP_Settings_Io::public_keys(), true ) && in_array( $key, PNCP_Options::cache_keys(), true ) && array_key_exists( $key, PNCP_Settings_Io::section_defaults( 'general' ) ) && PNCP_Setting_Labels::label( $key ) !== $key );
}

/* ---------- Selectors: γράφονται μέσα σε <style>, οπότε μόνο ακέραιοι ---------- */
$good = array( '.contact-info', '#iban', 'p.phone', 'div > .x', 'a[href^="tel:"]', 'a[href*=wa.me]' => false, '[data-copy]', '[data-x="a b"]', 'li:nth-child(2) .y', '.a ~ .b', '.τηλέφωνο' );
foreach ( $good as $k => $v ) {
	list( $sel, $want ) = is_string( $k ) ? array( $k, $v ) : array( $v, true );
	t( 'selector ' . $sel . ( $want ? ' accepted' : ' refused' ), PNCP_Frontend::allow_selector( $sel ) === $want );
}
foreach ( array( '', '*', 'body', 'html', 'BODY', ':root', 'body *', 'div >', '.a, .b', '.a{}', '.a{color:red}', '.a</style><script>', '.a[b="c', '.a(', '.a/*', '[x="</style>"]', "[x='a\\'b']", '.a;b', '@import', '.' . str_repeat( 'a', 201 ) ) as $sel ) {
	t( 'selector refused: ' . substr( $sel, 0, 30 ), ! PNCP_Frontend::allow_selector( $sel ) );
}
$GLOBALS['wp_settings_errors'] = array();
$saved = PNCP_Options::sanitize( array_merge( (array) $keep, array( 'copy_selectors' => ".ok\n*\n.a{}\n#iban", 'copy_contacts' => 1, 'user_mark_show' => 'x', 'blur_on_capture_when' => 'keys' ) ) );
t( 'saving keeps the good lines and an unknown choice becomes the default', ".ok\n#iban" === $saved['copy_selectors'] && 'name' === $saved['user_mark_show'] && 'keys' === $saved['blur_on_capture_when'] );
t( 'saving says which lines were refused', (bool) array_filter( get_settings_errors( PNCP_OPTION ), static function ( $e ) { return 'pncp_copy_selectors' === $e['code'] && false !== strpos( $e['message'], '“.a' ); } ) );
t( 'contacts off: only the own selectors', array( '.ok' ) === PNCP_Frontend::allow_selectors( array( 'copy_contacts' => 0, 'copy_selectors' => '.ok' ) ) );
t( 'contacts on: phones, emails, addresses and the own ones', 4 === count( PNCP_Frontend::allow_selectors( array( 'copy_contacts' => 1, 'copy_selectors' => '.ok' ) ) ) );
$bad = static function () { return array( '.x', '</style>', 7, '*' ); };
add_filter( 'pncp_copy_selectors', $bad );
t( 'the filter goes through the same check', array( '.x' ) === PNCP_Frontend::allow_selectors( array( 'copy_contacts' => 1, 'copy_selectors' => '' ) ) );
remove_filter( 'pncp_copy_selectors', $bad );

/* ---------- Ο κωδικός: λογαριασμός και ώρα, μόνο με τα κλειδιά του site ---------- */
$now  = time();
$fine = 0;
$ids  = array( 1, 2, 77, 12345, 999999, 0x3FFFFFFF );
foreach ( $ids as $id ) {
	$found = PNCP_Mark_Code::read( PNCP_Mark_Code::make( $id, $now - 86400 * 40 ) );
	$fine += 1 === count( (array) $found ) && $id === $found[0]['user_id'] && $now - 86400 * 40 >= $found[0]['time'] && $now - 86400 * 40 < $found[0]['time'] + 900;
}
t( 'a code gives back the account and the quarter of an hour', count( $ids ) === $fine );
$code = PNCP_Mark_Code::make( 77, $now );
t( 'twelve letters, without the ones that are misread', 1 === preg_match( '/^[0-9A-HJKMNP-TV-Z]{4}(-[0-9A-HJKMNP-TV-Z]{4}){2}$/', $code ), $code );
t( 'typed small, without dashes, with spaces or long dashes', array( 77, 77, 77 ) === array_map( static function ( $c ) { return PNCP_Mark_Code::read( $c )[0]['user_id']; }, array( strtolower( str_replace( '-', '', $code ) ), ' ' . str_replace( '-', ' ', $code ), str_replace( '-', '–', $code ) ) ) );
t( 'O, I and L are read as 0 and 1', PNCP_Mark_Code::read( 'OIL0-0000-0000' ) === PNCP_Mark_Code::read( '0110-0000-0000' ) );
t( 'another account, another quarter: another code', PNCP_Mark_Code::make( 78, $now ) !== $code && PNCP_Mark_Code::make( 77, $now - 900 ) !== $code );
foreach ( array( '', 'ABC', '7KQ2-M9XA-04T', '???2-M9XA-04TB', '7KQ2-M9XA-04T*', 'ΑΒΓΔ-ΕΖΗΘ-ΙΚΛΜ' ) as $c ) {
	t( 'not a code: ' . $c, null === PNCP_Mark_Code::read( $c ) );
}
$holes = PNCP_Mark_Code::read( '?' . substr( $code, 1, 5 ) . '?' . substr( $code, 7 ) );
t( 'two letters that cannot be read: the account is still found', in_array( 77, array_column( (array) $holes, 'user_id' ), true ) && count( $holes ) < 12, (string) count( (array) $holes ) );
$wrong = 0;
for ( $i = 0; $i < 2000; $i++ ) {
	$c = '';
	for ( $j = 0; $j < 12; $j++ ) {
		$c .= PNCP_Mark_Code::ALPHABET[ wp_rand( 0, 31 ) ];
	}
	foreach ( (array) PNCP_Mark_Code::read( $c ) as $r ) {
		$wrong += get_userdata( $r['user_id'] ) ? 1 : 0;
	}
}
t( 'of 2,000 made-up codes none names an account of the site', 0 === $wrong, (string) $wrong );
$salt = static function ( $s ) { return $s . 'x'; };
add_filter( 'salt', $salt );
$other = (array) PNCP_Mark_Code::read( $code );
remove_filter( 'salt', $salt );
t( 'with other keys the code does not give the account', ! in_array( 77, array_column( $other, 'user_id' ), true ) );
t( 'an account number that does not fit gets no code', '' === PNCP_Mark_Code::make( 0x40000000 ) && '' === PNCP_Mark_Code::make( 0 ) );

/* ---------- Η γραμμή πάνω στη σελίδα ---------- */
$login = 'maria3150@example.com';
$id    = username_exists( $login );
$id    = $id ? $id : wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login, 'role' => 'subscriber' ) );
$user  = get_userdata( $id );
$set( array( 'user_mark' => 1, 'user_mark_show' => 'name' ) );
t( 'user name chosen: the line is as before', $login . ' · ' . wp_date( 'Y-m-d H:i' ) === PNCP_Mark::user_line( $user ) );
t( 'user name chosen: a visitor\'s line is as before', 0 === strpos( PNCP_Mark::guest_line(), PNCP_Ip::client_ip() . ' · ' ) );
$set( array( 'user_mark' => 1, 'user_mark_show' => 'code' ) );
$line = PNCP_Mark::user_line( $user );
t( 'code chosen: no user name or email, the site\'s name is there', false === strpos( $line, 'maria' ) && false === strpos( $line, '@' ) && 1 === preg_match( '/^[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4} · \d{4}-\d\d-\d\d \d\d:\d\d · ' . preg_quote( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), '/' ) . '$/', $line ), $line );
preg_match( '/[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}/', $line, $m );
$rows = PNCP_Mark_Code::rows( PNCP_Mark_Code::read( $m[0] ) );
t( 'the code on the page leads to the account', 1 === count( $rows ) && $login === $rows[0]['account'] );

/* ---------- Η κάρτα στο Αρχείο ---------- */
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
$card  = static function ( $who, $post ) {
	wp_set_current_user( $who );
	$_POST = $post ? array( 'pncp_mark_code' => $post, '_pncp_mark' => wp_create_nonce( PNCP_Mark_Code::ACTION ) ) : array();
	ob_start();
	PNCP_Mark_Code::render();
	$_POST = array();
	return (string) ob_get_clean();
};
t( 'the card finds the account', false !== strpos( $card( $admin->ID, $m[0] ), $login ) );
t( 'the card says when a code is not of this site', false !== strpos( $card( $admin->ID, '7KQ2-M9XA-04TB' ), 'role="status"' ) );
t( 'what was typed is escaped', false === strpos( $card( $admin->ID, '"><script>alert(1)</script>' ), '<script' ) );
t( 'only administrators see the card', '' === $card( $id, $m[0] ) );
wp_set_current_user( $admin->ID );
$_POST = array( 'pncp_mark_code' => $m[0], '_pncp_mark' => 'x' );
ob_start();
PNCP_Mark_Code::render();
t( 'without a valid nonce nothing is looked up', false === strpos( (string) ob_get_clean(), $login ) );
$_POST = array();
wp_set_current_user( 0 );
wp_delete_user( $id );
t( 'a deleted account is said to be deleted', false !== strpos( PNCP_Mark_Code::rows( PNCP_Mark_Code::read( $m[0] ) )[0]['account'], (string) $id ) );

update_option( PNCP_OPTION, $keep );
PNCP_Options::flush();
echo $fails ? "\n$fails FAILED\n" : "\nALL PASS\n";
exit( $fails ? 1 : 0 );
