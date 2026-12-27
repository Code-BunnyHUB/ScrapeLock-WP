<?php
/**
 * ScrapeLock 3.18.0 — server rules: the Google / Bing addresses expire, "rules renew", headers on cached pages.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 WP_CLI="wp --path=…" php t_3180_server.php
 *
 * F. The fingerprint: the last day in it, read and stripped; rules of before 3.18.0 stay current.
 * N. The notices: 14 and 3 days before, once each (alert, wp-admin, Site Health); renewed by hand meanwhile.
 * R. rules renew: failed download, first run, nothing to do, near the end, other lists, nginx -t fails, locked.
 * H. The headers: off by default, need the "Security headers" point, only missing ones, values of the PHP side.
 *
 * Only on a test WordPress. Real Nginx: tests/docker/nginx.sh. Settings come back at the end.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = getenv( 'BASE' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']      = (string) preg_replace( '#^https?://#', '', $base );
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

// The lists, in this process and in WP-CLI's: what the option says, never the network.
$mu = $wp_dir . '/wp-content/mu-plugins/t3180-lists.php';
is_dir( dirname( $mu ) ) || mkdir( dirname( $mu ) );
file_put_contents(
	$mu,
	<<<'PHP'
<?php
// TESTS ONLY: written and removed by tests/t_3180_server.php.
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( ! preg_match( '#^https://[^/]*(google|gstatic|bing)\.com/#', $url, $m ) ) {
		return $pre;
	}
	$o = (array) get_option( 'pncp_test_3180' );
	if ( ( isset( $o['fail'] ) ? $o['fail'] : '' ) === $m[1] || ( 'bing' !== $m[1] && 'google' === ( isset( $o['fail'] ) ? $o['fail'] : '' ) ) ) {
		return new WP_Error( 'http_request_failed', 'down (test)' );
	}
	$ip = 'bing' === $m[1] ? '157.55.39.0/24' : ( isset( $o['google'] ) ? $o['google'] : '66.249.64.0/27' );
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'prefixes' => array( array( 'ipv4Prefix' => $ip ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
PHP
);
$served = null; // What the check address of the installed rules answers in this process (null = the real one).
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$served ) {
		if ( null === $served || false === strpos( $url, 'scrapelock-nginx' ) ) {
			return $pre;
		}
		return array( 'headers' => array( 'content-type' => 'text/plain' ), 'body' => $served . "\n", 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	20,
	3
);

$names = array( PNCP_OPTION, PNCP_Hardening::OPTION, PNCP_Rules_State::STATE, PNCP_Alerts::OPTION, PNCP_Alerts::QUEUE, PNCP_Ip::LISTS_OPTION . '_google', PNCP_Ip::LISTS_OPTION . '_bing', PNCP_Ip::LISTS_OPTION . '_updated' );
$saved = array();
foreach ( $names as $name ) {
	$saved[ $name ] = get_option( $name, null );
}
function again() {
	wp_cache_flush();
	PNCP_Options::flush();
	( function () {
		self::$state = null;
	} )->bindTo( null, 'PNCP_Hardening' )();
	( function () {
		self::$lists = array();
	} )->bindTo( null, 'PNCP_Ip' )();
}
function settings( $more = array() ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'monitor_mode' => 0, 'monitor_until' => 0, 'block_fake_crawlers' => 1 ), $more ) );
	again();
}
function point( $on ) {
	update_option( PNCP_Hardening::OPTION, array( 'points' => $on ? array( 'headers' => time() ) : array() ) );
	again();
}
function state( $more ) {
	update_option( PNCP_Rules_State::STATE, array_merge( array( 'installed' => PNCP_Rules::nginx_fingerprint(), 'format' => 'nginx', 'current' => PNCP_Rules::nginx_fingerprint(), 'time' => time(), 'seen' => time() ), $more ) );
	again();
}
function in_days( $n ) {
	return (int) gmdate( 'Ymd', time() + $n * DAY_IN_SECONDS );
}
function queue() {
	$q    = get_option( PNCP_Alerts::QUEUE );
	$rows = array_filter( isset( $q['items'] ) ? $q['items'] : array(), static function ( $r ) {
		return isset( $r['t'] ) && false !== strpos( $r['t'], 'Google and Bing addresses' );
	} );
	delete_option( PNCP_Alerts::QUEUE );
	return array_values( $rows );
}
function notice() {
	ob_start();
	( function () {
		self::expiry_notice();
	} )->bindTo( null, 'PNCP_Rules_State' )();
	return (string) ob_get_clean();
}
function cli( $args ) {
	exec( getenv( 'WP_CLI' ) . ' scrapelock rules ' . $args . ' < /dev/null 2>&1', $out, $rc );
	again();
	return array( $rc, implode( "\n", $out ) );
}
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
delete_option( 'pncp_test_3180' );
settings();
point( false );
PNCP_Ip::store_list( 'google', array( '66.249.64.0/27' ) );
PNCP_Ip::store_list( 'bing', array( '157.55.39.0/24' ) );
again();

/* ---------- F. The fingerprint ---------- */
$http  = PNCP_Rules::nginx_http();
$fp    = PNCP_Rules::nginx_fingerprint();
$until = PNCP_Rules::until_of( $http );
t( 'F the fingerprint keeps its form', 1 === preg_match( '/^[0-9a-f]{12} [0-9a-f]{12}$/', $fp ), $fp );
t( 'F part 1 carries the last day, 28 days ahead', in_days( 28 ) === $until, (string) $until );
t( 'F the same day as in the comment', false !== strpos( $http, 'until ' . preg_replace( '/^(\d{4})(\d\d)(\d\d)$/', '$1-$2-$3', (string) $until ) . '.' ) );
$with = str_replace( ' ', '@' . $until . ' ', $fp );
t( 'F read(): the day is taken off', $fp === PNCP_Rules_State::read( $with . "\n" ) && $fp === PNCP_Rules_State::read( $fp ) );
t( 'F read(): anything else stays as it is', 'x@20270101 y' === PNCP_Rules_State::read( 'x@20270101 y' ) );
$served = $with;
$st     = PNCP_Rules_Status::nginx( true );
again();
t( 'F rules with a day: current, the day is known', 'current' === $st['state'] && $until === PNCP_Rules_State::state()['until'], wp_json_encode( array( $st, PNCP_Rules_State::state() ) ) );
$served = $fp;
$st     = PNCP_Rules_Status::nginx( true );
again();
t( 'F rules of before 3.18.0 (no day): still current, day not known', 'current' === $st['state'] && 0 === PNCP_Rules_State::state()['until'] && null === PNCP_Rules_State::days_left() );
t( 'F ... and Site Health says how to get the notice', false !== strpos( PNCP_Rules_State::health_test()['description'], 'end date that ScrapeLock cannot see' ) );
settings( array( 'block_fake_crawlers' => 0 ) );
t( 'F without the check for fake crawlers: no addresses, no day', 0 === PNCP_Rules::until_of( PNCP_Rules::nginx_http() ) && '' === PNCP_Rules_State::days_text() );
settings();
$old = str_replace( (string) $until, '20200101', $http );
t( 'F without_dates(): only dates differ', $old !== $http && PNCP_Rules::without_dates( $old ) === PNCP_Rules::without_dates( $http ) );
$ips = str_replace( '66.249.64.0/27', '66.249.65.0/27', $http );
t( 'F without_dates(): addresses are a difference, unless left out', $ips !== $http && PNCP_Rules::without_dates( $ips ) !== PNCP_Rules::without_dates( $http ) && PNCP_Rules::without_dates( $ips, true ) === PNCP_Rules::without_dates( $http, true ) );

/* ---------- N. The notices ---------- */
$alerts = PNCP_Alerts::settings();
$alerts['channels']['email']['on'] = 1;
$alerts['events']['lists']         = 1;
update_option( PNCP_Alerts::OPTION, $alerts );
again();
queue();
$check = static function ( $days ) use ( &$served, $fp ) {
	$served = str_replace( ' ', '@' . in_days( $days ) . ' ', $fp );
	PNCP_Rules_State::expiry_check();
	again();
	return queue();
};
state( array( 'until' => in_days( 15 ) ) );
t( 'N 15 days left: nothing', 0 === count( $check( 15 ) ) && '' === notice() && 'good' === PNCP_Rules_State::health_test()['status'] );
state( array( 'until' => in_days( 14 ) ) );
$q = $check( 14 );
t( 'N 14 days left: one alert', 1 === count( $q ) && false !== strpos( implode( ' ', $q[0]['l'] ), 'rules renew' ), wp_json_encode( $q ) );
t( 'N ... not again', 0 === count( $check( 14 ) ) );
t( 'N ... a notice in wp-admin, with the date', false !== strpos( notice(), 'pncp-rules-expire' ) && false !== strpos( notice(), esc_html( PNCP_Rules_State::until_text() ) ) );
$h = PNCP_Rules_State::health_test();
t( 'N ... Site Health: recommended', 'recommended' === $h['status'] && false !== strpos( $h['label'], 'expire soon' ), $h['label'] );
$s           = PNCP_Rules_State::state();
$s['hushed'] = PNCP_Rules_State::expiry_step();
update_option( PNCP_Rules_State::STATE, $s );
t( 'N dismissed: gone', '' === notice() );
$s['until'] = in_days( 3 );
update_option( PNCP_Rules_State::STATE, $s );
t( 'N 3 days left: the notice is back, one more alert, then silence', '' !== notice() && 14 === PNCP_Rules_State::state()['told'] && 1 === count( $check( 3 ) ) && 0 === count( $check( 3 ) ) );
state( array( 'until' => in_days( -1 ) ) );
t( 'N after the last day: "have expired"', false !== strpos( PNCP_Rules_State::health_test()['label'], 'have expired' ) && false !== strpos( notice(), 'no longer stops' ) );
state( array( 'until' => in_days( 3 ) ) );
t( 'N renewed by hand meanwhile: the server is asked, no alert', 0 === count( $check( 28 ) ) && in_days( 28 ) === PNCP_Rules_State::state()['until'] );
state( array( 'until' => in_days( 3 ), 'format' => 'nginx', 'gone' => time() ) );
t( 'N rules removed: nothing', null === PNCP_Rules_State::days_left() && '' === notice() );
state( array( 'until' => in_days( 3 ) ) );
$me = get_current_user_id();
wp_set_current_user( 0 );
t( 'N no notice without manage_options', '' === notice() );
wp_set_current_user( $me );
t( 'N the form has a nonce and says what it dismisses', 1 === preg_match( '/name="what" value="expiry".*name="_wpnonce"/s', notice() ) );
t( 'N hourly', false !== has_action( PNCP_Log::CRON, array( 'PNCP_Rules_State', 'expiry_check' ) ) );
$served = null;

/* ---------- R. rules renew ---------- */
if ( getenv( 'WP_CLI' ) ) {
	$dir = sys_get_temp_dir() . '/t3180-' . getmypid();
	mkdir( $dir );
	$a    = "$dir/a.conf";
	$b    = "$dir/b.conf";
	$args = "renew --nginx-http=$a --nginx-server=$b --reload-cmd=true --test-cmd=";
	$read = static function () use ( $a, $b ) {
		clearstatcache();
		return file_get_contents( $a ) . '|' . file_get_contents( $b );
	};
	list( $rc, $out ) = cli( 'renew --test-cmd=true --reload-cmd=true' );
	t( 'R without a file: refused', 0 !== $rc && false !== strpos( $out, '--nginx-http' ), $out );
	file_put_contents( $a, '' );
	file_put_contents( $b, '' );
	foreach ( array( 'google' => 'Google', 'bing' => 'Bing' ) as $key => $name ) {
		update_option( 'pncp_test_3180', array( 'fail' => $key ) );
		list( $rc, $out ) = cli( $args . 'true' );
		t( "R $name cannot be downloaded: exit 1, named, files as they were", 1 === $rc && false !== strpos( $out, $name ) && '|' === $read(), "$rc $out" );
	}
	delete_option( 'pncp_test_3180' );
	list( $rc, $out ) = cli( $args . 'true' );
	t( 'R first run: written, one line with the day', 0 === $rc && 0 === strpos( $out, 'Success: 2 files renewed.' ) && 1 === substr_count( $out . "\n", "\n" ) && in_days( 28 ) === PNCP_Rules::until_of( file_get_contents( $a ) ), "$rc $out" );
	$first            = $read();
	$mtime            = filemtime( $a );
	list( $rc, $out ) = cli( $args . 'false' );
	t( 'R nothing to do: silent, exit 0, nothing tested or written', 0 === $rc && '' === $out && $first === $read() && $mtime === filemtime( $a ), "$rc $out" );
	$age = static function ( $days ) use ( $a ) {
		file_put_contents( $a, preg_replace( '/@\d{8}"/', '@' . in_days( $days ) . '"', file_get_contents( $a ) ) );
	};
	$age( 21 );
	list( $rc, $out ) = cli( $args . 'true' );
	t( 'R 21 days left: nothing yet', 0 === $rc && '' === $out, $out );
	$age( 20 );
	list( $rc, $out ) = cli( $args . 'true' );
	t( 'R 20 days left: renewed, only the file that needs it', 0 === $rc && false !== strpos( $out, '1 file renewed' ) && $first === $read(), "$rc $out" );
	$age( 5 );
	$before           = $read();
	list( $rc, $out ) = cli( $args . 'false' );
	t( 'R the test fails: exit 1, files put back, nothing left over', 1 === $rc && $before === $read() && 2 === count( glob( "$dir/*" ) ), "$rc $out" );
	list( $rc, $out ) = cli( str_replace( '--reload-cmd=true', '--reload-cmd=false', $args ) . 'true' );
	t( 'R the reload fails: exit 1, files put back', 1 === $rc && $before === $read(), "$rc $out" );
	list( $rc, $out ) = cli( $args . 'true --dry-run' );
	t( 'R --dry-run: the difference, nothing written', 0 === $rc && false !== strpos( $out, '@' ) && $before === $read(), "$rc $out" );
	file_put_contents( $a, preg_replace( '/^(map \$host \$pncp_rules_\w+ \{ default "[0-9a-f]+)@\d+/m', '$1', explode( '|', $first )[0] ) );
	list( $rc, $out ) = cli( $args . 'true' );
	t( 'R rules of before 3.18.0 (no day): renewed once', 0 === $rc && $first === $read(), "$rc $out" );
	update_option( 'pncp_test_3180', array( 'google' => '66.249.66.0/27' ) );
	list( $rc, $out ) = cli( $args . 'true' );
	t( 'R new addresses at Google: renewed at once', 0 === $rc && false !== strpos( $read(), '66.249.66.0/27' ), "$rc $out" );
	// Locked: only the addresses.
	$lock = $wp_dir . '/wp-content/mu-plugins/t3180-lock.php';
	file_put_contents( $lock, "<?php\n// TESTS ONLY.\nadd_action( 'plugins_loaded', static function () { ( function () { self::\$state = array_merge( self::state(), array( 'locked' => 1, 'locked_at' => time() ) ); } )->bindTo( null, 'PNCP_Lockdown' )(); }, 99 );\n" );
	list( , $locked ) = cli( "install --nginx-http=$a --nginx-server=$b --test-cmd=true --reload-cmd=true --yes" );
	if ( false === stripos( $locked, 'locked' ) ) {
		echo "SKIP R locked site: the lock could not be simulated ($locked)\n";
	} else {
		delete_option( 'pncp_test_3180' );
		list( $rc, $out ) = cli( $args . 'true' );
		t( 'R locked site: the addresses are renewed', 0 === $rc && $first === $read(), "$rc $out" );
		file_put_contents( $a, str_replace( 'GPTBot|', '', file_get_contents( $a ) ) );
		$before           = $read();
		list( $rc, $out ) = cli( $args . 'true' );
		t( 'R locked site: any other difference is refused', 1 === $rc && $before === $read(), "$rc $out" );
	}
	unlink( $lock );
	array_map( 'unlink', glob( "$dir/*" ) );
	rmdir( $dir );
} else {
	echo "SKIP R without WP_CLI\n";
}

/* ---------- H. Headers on cached pages ---------- */
t( 'H off by default', 0 === PNCP_Options::defaults()['cached_headers'] );
settings();
point( true );
$none = array( PNCP_Rules::nginx_fingerprint(), PNCP_Rules::apache_fingerprint() );
point( false );
t( 'H the "Security headers" point alone changes no rules', array( PNCP_Rules::nginx_fingerprint(), PNCP_Rules::apache_fingerprint() ) === $none && false === strpos( PNCP_Rules::nginx_http(), 'sent_http_content_type' ) );
settings( array( 'cached_headers' => 1 ) );
t( 'H the setting without the point: no rules either', array( PNCP_Rules::nginx_fingerprint(), PNCP_Rules::apache_fingerprint() ) === $none );
state( array() );
update_option( PNCP_Hardening::OPTION, array( 'points' => array( 'headers' => time() ) ) );
again();
$h1 = PNCP_Rules::nginx_http();
$h2 = PNCP_Rules::nginx_server();
$ap = PNCP_Rules::apache();
$ok = true;
foreach ( PNCP_Hardening::header_values() as $name => $value ) {
	$ok = $ok && 1 === substr_count( $h1, "\"$value\"; }" ) && 1 === preg_match_all( '/^add_header ' . $name . ' \$pncp_h_\w+ always;$/m', $h2 ) && 1 === substr_count( $ap, "Header onsuccess setifempty $name \"$value\"" );
}
t( 'H both on: each header once in Nginx and Apache, with the values PHP sends', $ok );
t( 'H the installed rules are then out of date at once', PNCP_Rules_State::is_stale() );
add_filter( 'pncp_harden_headers', $bad = static function ( $h ) {
	return array( 'X-Good' => 'yes', 'X-Quote' => 'a"; } evil', 'X-Var' => 'a $host', "X-Line\nY" => '1', 'X-Nl' => "a\nb", 'X-Exp' => '%{ENV:PATH}' ) + (array) $h;
} );
$all = PNCP_Rules::nginx_http() . PNCP_Rules::nginx_server() . PNCP_Rules::apache();
t( 'H a value a configuration file cannot hold is left out', false !== strpos( $all, 'X-Good' ) && 0 === preg_match( '/X-Quote|X-Var|X-Line|X-Nl|X-Exp|evil/', $all ) );
remove_filter( 'pncp_harden_headers', $bad );
settings( array( 'cached_headers' => 1, 'enabled' => 0 ) );
t( 'H protection off: no header rules', false === strpos( PNCP_Rules::nginx_http() . PNCP_Rules::apache(), 'pncp_h_' ) );

/* ---------- The end ---------- */
unlink( $mu );
delete_option( 'pncp_test_3180' );
foreach ( $saved as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
wp_unschedule_hook( PNCP_Alerts::CRON_SEND );
again();
echo $fails ? "\n$fails FAILED\n" : "\nOK\n";
exit( $fails ? 1 : 0 );
