<?php
/**
 * ScrapeLock 3.14.2 — οι διορθώσεις Β1–Β12, σε πραγματικό WordPress. Κάθε έλεγχος αποτυγχάνει στην 3.14.1.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8099 php t_3142_fixes.php
 *
 * Οι πραγματικές αναβαθμίσεις με WooCommerce, το nginx -t και οι browsers είναι στο tests/docker/.
 * Μόνο σε WordPress δοκιμών· οι ρυθμίσεις επιστρέφουν στο τέλος.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}

// Β4: μια δεύτερη διεργασία: η key_material() πριν από το pluggable.php (--early), ίδια με τη wp_salt() μετά.
if ( isset( $argv[1] ) && '--early' === $argv[1] ) {
	$keys = json_decode( $argv[2], true );
	foreach ( $keys as $name => $value ) {
		define( $name, $value );
	}
	$GLOBALS['opts'] = array();
	define( 'ABSPATH', $wp_dir . '/' );
	define( 'WPINC', 'wp-includes' );
	function get_site_option( $n ) { return isset( $GLOBALS['opts'][ $n ] ) ? $GLOBALS['opts'][ $n ] : false; }
	function update_site_option( $n, $v ) { $GLOBALS['opts'][ $n ] = $v; }
	function apply_filters( $tag, $v ) { return $v; }
	function wp_prime_site_option_caches( $o ) {}
	function __( $t ) { return $t; }
	require dirname( __DIR__ ) . '/includes/class-pncp-seal.php';
	try {
		$early = PNCP_Seal::key_material();
	} catch ( Error $e ) {
		echo 'fatal: ' . $e->getMessage();
		exit;
	}
	// Η πραγματική wp_salt() του WordPress, μόνη της.
	$src = file_get_contents( ABSPATH . WPINC . '/pluggable.php' );
	$src = substr( $src, strpos( $src, 'function wp_salt(' ) );
	eval( substr( $src, 0, strpos( $src, "\n\t}" ) + 3 ) ); // phpcs:ignore
	echo '' !== $early && wp_salt( 'auth' ) === $early && PNCP_Seal::key_material() === $early ? 'same' : 'different';
	exit;
}

define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
// Το db.php της SQLite (μόνο στις δοκιμές) βγάζει Deprecated όταν η αναβάθμιση ξανατρέχει τα dbDelta. Όλα τα άλλα φαίνονται.
set_error_handler( // phpcs:ignore
	static function ( $no, $message, $file ) {
		return WP_CONTENT_DIR . '/db.php' === $file;
	},
	E_DEPRECATED
);

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	if ( ! $ok ) {
		++$fails;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function call( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
function code( $file ) {
	return (string) file_get_contents( PNCP_DIR . $file );
}

$before = get_option( PNCP_OPTION );
$server = $_SERVER;

/* ---------- Β1: η αναβάθμιση πριν από το init ---------- */
$status  = get_option( PNCP_Precheck::STATUS );
$page    = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Cart 3142' ) );
$own_wc  = ! function_exists( 'wc_get_page_id' );
if ( $own_wc ) {
	function wc_get_page_id( $name ) {
		return 'cart' === $name ? $GLOBALS['page'] : -1;
	}
}
$rewrite = $GLOBALS['wp_rewrite'];
$init    = $GLOBALS['wp_actions']['init'];
update_option( PNCP_OPTION, array_merge( PNCP_Options::stored(), array( 'enabled' => 1, 'precheck' => 1 ) ) );
PNCP_Options::flush();
$GLOBALS['wp_rewrite'] = null;
unset( $GLOBALS['wp_actions']['init'] );
$try = static function ( $f ) {
	try {
		return $f();
	} catch ( Error $e ) {
		return 'fatal: ' . $e->getMessage();
	}
};
$r = $try( static function () { return PNCP_Precheck::sync(); } );
t( 'B1 sync() before init: no fatal, waits', 'deferred' === $r, (string) $r );
t( 'B1 … and is hooked on init, once', 99 === has_action( 'init', array( 'PNCP_Precheck', 'sync' ) ) );
$r = $try( static function () { return PNCP_Precheck::refresh(); } );
t( 'B1 refresh() before init: no fatal, waits', null === $r && 99 === has_action( 'init', array( 'PNCP_Precheck', 'refresh' ) ), (string) $r );
$r = $try( static function () { return PNCP_Precheck::config_json(); } );
t( 'B1 shop_pages() itself never stops without $wp_rewrite', 0 !== strpos( (string) $r, 'fatal' ), (string) $r );
update_option( 'pncp_upgrade_files', 1, false );
$r = $try( static function () { return pncp_upgrade_files(); } );
t( 'B1 pncp_upgrade_files() before init: waits, still marked as pending', null === $r && 99 === has_action( 'init', 'pncp_upgrade_files' ) && get_option( 'pncp_upgrade_files' ), (string) $r );
$GLOBALS['wp_rewrite']         = $rewrite;
$GLOBALS['wp_actions']['init'] = $init;
remove_action( 'init', array( 'PNCP_Precheck', 'sync' ), 99 );
remove_action( 'init', array( 'PNCP_Precheck', 'refresh' ), 99 );
remove_action( 'init', 'pncp_upgrade_files', 99 );

// Ένα βήμα που αποτυγχάνει: η σελίδα ζει, το βήμα μένει σε εκκρεμότητα, δεν ξανατρέχει σε κάθε σελίδα του wp-admin.
$bomb = static function () { throw new Error( 'test 3142' ); };
$log  = ini_get( 'error_log' );
ini_set( 'error_log', '/dev/null' ); // phpcs:ignore
add_filter( 'pncp_precheck_config', $bomb );
$r = $try( static function () { return pncp_upgrade_files(); } );
t( 'B1 a failing step does not stop the page and stays pending', null === $r && get_option( 'pncp_upgrade_files' ), (string) $r );
t( 'B1 … and is tried again later (cron)', (bool) wp_next_scheduled( 'pncp_upgrade_files' ) );
$runs = 0;
$count = static function ( $c ) use ( &$runs ) { ++$runs; return $c; };
remove_filter( 'pncp_precheck_config', $bomb );
add_filter( 'pncp_precheck_config', $count );
pncp_upgrade_files_pending();
t( 'B1 … not on every wp-admin page', 0 === $runs );
pncp_upgrade_files();
t( 'B1 once every step ran, nothing is pending', $runs > 0 && ! get_option( 'pncp_upgrade_files' ) );
remove_filter( 'pncp_precheck_config', $count );
wp_clear_scheduled_hook( 'pncp_upgrade_files' );

// Η ίδια η αναβάθμιση αποτυγχάνει: το κλείδωμα ελευθερώνεται.
delete_option( 'pncp_upgrade_lock' ); // Από παλιότερη δοκιμή που σταμάτησε στη μέση.
$GLOBALS['wpdb']->suppress_errors( true ); // dbDelta() στο SQLite των δοκιμών.
update_option( 'pncp_version', '3.13.0' );
$bomb2 = static function ( $v ) { throw new Error( 'test 3142' ); };
add_filter( 'pre_update_option_pncp_version', $bomb2 );
$r = $try( static function () { return pncp_maybe_upgrade(); } );
remove_filter( 'pre_update_option_pncp_version', $bomb2 );
t( 'B1 a failing upgrade: no fatal', null === $r, (string) $r );
wp_cache_delete( 'pncp_upgrade_lock', 'options' );
t( 'B1 … the lock is released', '0' === (string) get_option( 'pncp_upgrade_lock' ), (string) get_option( 'pncp_upgrade_lock' ) );
delete_transient( 'pncp_upgrade_failed' );
pncp_maybe_upgrade();
t( 'B1 … the next try finishes, the files wait for cron or wp-admin', PNCP_VERSION === get_option( 'pncp_version' ) && get_option( 'pncp_upgrade_files' ) );
pncp_upgrade_files_pending();
for ( $i = 0; $i < 20 && get_option( 'pncp_upgrade_files' ); $i++ ) { // Αν το cron του site πρόλαβε να τα πιάσει, τα τελειώνει εκείνο.
	sleep( 1 );
	wp_cache_flush();
}
t( 'B1 … and wp-admin (or cron) does them', ! get_option( 'pncp_upgrade_files' ) );
$GLOBALS['wpdb']->suppress_errors( false );
update_option( 'pncp_version', PNCP_VERSION );
ini_set( 'error_log', (string) $log ); // phpcs:ignore
wp_delete_post( $page, true );

/* ---------- Β3: Remove Unused CSS ---------- */
foreach ( array( 'rocket_rucss_inline_atts_exclusions', 'litespeed_optimize_css_excludes' ) as $filter ) {
	$atts = apply_filters( $filter, array( 'mine' ) );
	t( "B3 $filter keeps both <style> and other entries", ! array_diff( array( 'mine', 'pncp-protect-inline-css', 'pncp-trap-inline-css' ), $atts ) );
}

/* ---------- Β4: wp_salt() πριν από το pluggable.php ---------- */
$sample = 'put your unique phrase here';
foreach ( array(
	'normal keys'               => array( 'AUTH_KEY' => 'k1', 'AUTH_SALT' => 's1' ),
	'no keys at all'            => array(),
	'sample phrase'             => array( 'AUTH_KEY' => $sample, 'AUTH_SALT' => $sample ),
	'one key missing'           => array( 'AUTH_KEY' => 'k1' ),
	'a value used twice'        => array( 'AUTH_KEY' => 'k1', 'AUTH_SALT' => 's1', 'NONCE_SALT' => 's1' ),
	'SECRET_KEY as the reserve' => array( 'SECRET_KEY' => 'x1', 'SECRET_SALT' => 'x2' ),
	'empty key'                 => array( 'AUTH_KEY' => '', 'AUTH_SALT' => 's1' ),
) as $label => $keys ) {
	$out = (string) shell_exec( 'WP_DIR=' . escapeshellarg( $wp_dir ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --early ' . escapeshellarg( (string) json_encode( $keys, JSON_FORCE_OBJECT ) ) . ' 2>&1' );
	t( "B4 same key before and after pluggable.php: $label", 'same' === $out, $out );
}

/* ---------- Β5: το μυστικό του CDN στο Nginx ---------- */
t( 'B5 the map key is a case-sensitive regular expression', false !== strpos( code( 'includes/class-pncp-rules.php' ), '{ default 0; "~^\' . self::SECRET_SLOT . \'$" 1; }' ) );
t( 'B5 rules install writes a dot as [.]', false !== strpos( code( 'includes/class-pncp-cli-server.php' ), "str_replace( '.', '[.]', \$secret )" ) );

/* ---------- Β6: Wordfence ---------- */
$ids = static function ( $remote, $header, $s = array() ) {
	$_SERVER['REMOTE_ADDR']    = $remote;
	$_SERVER['HTTP_X_REAL_IP'] = $header;
	return implode( ',', wp_list_pluck( PNCP_Compat_Wordfence::ip_findings( array( 'how' => 'HTTP_X_REAL_IP' ), array_merge( array( 'ip_header' => 'remote_addr' ), $s ) ), 'id' ) );
};
t( 'B6 same address in REMOTE_ADDR and X-Real-IP: no notice', '' === $ids( '203.0.113.9', '203.0.113.9' ), $ids( '203.0.113.9', '203.0.113.9' ) );
t( 'B6 different addresses: still a notice', false !== strpos( $ids( '203.0.113.9', '198.51.100.7' ), 'ip_scrapelock_edge' ) );
t( 'B6 header missing: still a notice', false !== strpos( $ids( '203.0.113.9', '' ), 'ip_scrapelock_edge' ) );
$_SERVER = $server;

/* ---------- Β7, Β8: ζωντανοί έλεγχοι ---------- */
$asked = array();
$mode  = 200;
$http  = static function ( $pre, $args, $url ) use ( &$asked, &$mode ) {
	$asked[] = $url;
	$code    = false !== strpos( $url, 'wp-login.php' ) ? $mode : 200;
	return array( 'headers' => array(), 'body' => 'ok', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
$https = static function ( $url ) { return preg_replace( '#^http:#', 'https:', $url ); }; // Όπως από WP-CLI ή cron: το site είναι https, το αίτημα όχι.
add_filter( 'pre_http_request', $http, 999, 3 );
add_filter( 'option_siteurl', $https );
$checks = call( 'PNCP_Hardening', 'run_live_checks' );
$dir    = array_values( array_filter( $asked, static function ( $u ) { return false !== strpos( $u, 'wp-content/index.php' ); } ) );
// Το uploads έχει από τη φόρτωση το http του site δοκιμής (WP_CONTENT_URL)· σε https site το ελέγχει το docker/scheme.sh.
$wrong  = array_filter( $asked, static function ( $u ) { return 0 === strpos( $u, 'http://' ) && false === strpos( $u, '/uploads/' ) && preg_match( '#wp-(?:admin|login|includes|content)|xmlrpc|readme#', $u ); } );
t( 'B7 no file of WordPress is asked over http', ! $wrong, implode( ' ', $wrong ) );
t( 'B7 wp-content is asked with the scheme of the site', $dir && 0 === strpos( $dir[0], 'https://' ), implode( ' ', $dir ) );
t( 'B8 an open login page: off', isset( $checks['login'] ) && 'off' === $checks['login']['state'] );
$mode   = 403;
$checks = call( 'PNCP_Hardening', 'run_live_checks' );
t( 'B8 a login page the server refuses: on', isset( $checks['login'] ) && 'on' === $checks['login']['state'] );
remove_filter( 'pre_http_request', $http, 999 );
remove_filter( 'option_siteurl', $https );

/* ---------- Β9, Β10: δεν είναι επιθέσεις ---------- */
t( 'B9 /meta.json is a file crawlers ask for', PNCP_Paths::is_site_metadata( '/meta.json' ) && ! PNCP_Log::is_probe_path( '/meta.json' ) );
t( 'B9 … not /x/meta.json.php or /meta.jsonx', ! PNCP_Paths::is_site_metadata( '/meta.json.php' ) && ! PNCP_Paths::is_site_metadata( '/meta.jsonx' ) );
foreach ( array(
	'/wp-content/uploads/photo.jpg'                => false,
	'/wp-content/uploads/2026/12/a.php-logo.png'   => false,
	'/wp-content/uploads/virus.php'                => true,
	'/wp-content/uploads/virus.php/a.jpg'          => true,
	'/wp-content/uploads/virus.php.jpg'            => true,
	'/wp-content/uploads/x.PHTML/a.png'            => true,
	'/wp-content/uploads/../../.env/a.png'         => true,
	'/wp-content/uploads/.git/a.png'               => true,
) as $path => $attack ) {
	t( 'B10 ' . $path . ( $attack ? ': attack' : ': not an attack' ), $attack === call( 'PNCP_Attacks', 'is_scanner_path', $path, 404 ) );
}

/* ---------- Β11, Β12 ---------- */
$bunny = code( 'includes/class-pncp-bunny.php' );
t( 'B11 the "did not run for more than a day" notice stays one day', false !== strpos( $bunny, "\$state['lost']['time'] > time() - DAY_IN_SECONDS" ) );
$css = code( 'assets/css/admin.css' );
t( 'B12 the numbers of the overview shrink and wrap', (bool) preg_match( '/\.pncp-kpi__value \{[^}]*clamp\(18px, 1\.7vw, 26px\)[^}]*overflow-wrap: anywhere/', $css ) && 1 === substr_count( $css, "\t.pncp-kpi__value {" ) + preg_match( '/^\.pncp-kpi__value \{/m', $css ) );

/* ---------- Η έκδοση παντού ---------- */
$v = PNCP_VERSION;
t( "version $v in readme.txt, changelogs and .pot", false !== strpos( code( 'readme.txt' ), "Stable tag: $v\n" ) && false !== strpos( code( 'readme.txt' ), "= $v =" ) && false !== strpos( code( 'languages/scrapelock.pot' ), " $v\\n" ) );

update_option( PNCP_OPTION, $before );
PNCP_Options::flush();
if ( $own_wc ) {
	PNCP_Precheck::sync();
}
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
