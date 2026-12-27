<?php
/**
 * ScrapeLock 3.18.0 — «Για το site μου» προτείνει από το log· «Μπλόκαρα άνθρωπο;» στην καρτέλα Log.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 WP_CLI="wp --path=…" php t_3180_log.php
 *
 * Μόνο σε WordPress δοκιμών: το log αποκλεισμών αδειάζει. Οι ρυθμίσεις επανέρχονται στο τέλος. Το reverse DNS
 * απαντά από φίλτρο, χωρίς δίκτυο.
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
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}

const CHROME  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
const SEMRUSH = 'Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)';
const MJ12    = 'Mozilla/5.0 (compatible; MJ12bot/v2.0.2; http://mj12bot.com/)';

$before = array();
foreach ( array( PNCP_OPTION, PNCP_Ip::LISTS_OPTION . '_anthropic', PNCP_Options::ALLOWED, PNCP_People::DNS, PNCP_Traffic::DB_OPTION, 'timezone_string' ) as $o ) {
	$before[ $o ] = get_option( $o, null );
}
$admin    = wp_insert_user( array( 'user_login' => 'a3180', 'user_pass' => wp_generate_password(), 'user_email' => 'a3180@example.com', 'role' => 'administrator' ) );
$editor   = wp_insert_user( array( 'user_login' => 'e3180', 'user_pass' => wp_generate_password(), 'user_email' => 'e3180@example.com', 'role' => 'editor' ) );
$sessions = array();
$cookies  = array();
$early    = null;

function as_user( $id ) {
	global $sessions, $cookies;
	if ( ! isset( $sessions[ $id ] ) ) {
		$expire          = time() + DAY_IN_SECONDS;
		$token           = WP_Session_Tokens::get_instance( $id )->create( $expire );
		$sessions[ $id ] = array(
			AUTH_COOKIE      => wp_generate_auth_cookie( $id, $expire, 'auth', $token ),
			LOGGED_IN_COOKIE => wp_generate_auth_cookie( $id, $expire, 'logged_in', $token ),
		);
	}
	$cookies                     = $sessions[ $id ];
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
	wp_set_current_user( $id );
}
/** Αίτημα διαχειριστή: [κωδικός, σώμα, Location]. */
function http( $path, $post = null ) {
	global $base, $cookies;
	$jar = array();
	foreach ( $cookies as $k => $v ) {
		$jar[] = $k . '=' . rawurlencode( $v );
	}
	$ch = curl_init( $base . $path );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => implode( '; ', $jar ), CURLOPT_HTTPHEADER => array( 'User-Agent: ' . CHROME, 'Accept-Language: en' ), CURLOPT_TIMEOUT => 60 ) );
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( $post ) );
	}
	$out  = (string) curl_exec( $ch );
	$head = substr( $out, 0, (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE ) );
	return array( (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), substr( $out, strlen( $head ) ), preg_match( '/^location:\s*(\S+)/mi', $head, $m ) ? $m[1] : '' );
}
/** Επισκέπτης από μια IP: ο κωδικός της απάντησης. */
function visit( $ip, $ua = CHROME ) {
	global $base;
	$ch = curl_init( $base . '/?n=' . uniqid() );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array( 'X-Test-IP: ' . $ip, 'User-Agent: ' . $ua, 'Accept: text/html', 'Accept-Language: en', 'Accept-Encoding: gzip', 'Sec-Fetch-Mode: navigate' ), CURLOPT_TIMEOUT => 30 ) );
	curl_exec( $ch );
	return (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
}
/** Τι λέει ο έλεγχος πριν από την cache για μια IP (σε δικό του server, στη γραμμή εντολών δεν τρέχει): true = αρνείται. */
function early_refuses( $ip, $ua, $at = 0 ) {
	global $early;
	if ( ! $early ) {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port   = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
		fclose( $socket );
		$file = get_temp_dir() . 't3180-' . $port . '.php';
		file_put_contents( $file, '<?php define( "ABSPATH", "/" ); require ' . var_export( PNCP_DIR . 'includes/class-pncp-precheck-runtime.php', true ) . '; $j = json_decode( file_get_contents( "php://input" ), true ); $_SERVER = array_merge( $_SERVER, $j["server"] ); $_SERVER["REQUEST_METHOD"] = "GET"; $v = PNCP_Precheck_Runtime::verdict( $j["config"], $j["at"] ); echo null === $v ? "passes" : "refuses " . $v[1];' );
		$early = array( proc_open( array( PHP_BINARY, '-S', '127.0.0.1:' . $port, $file ), array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes ), $port, $file );
		usleep( 700000 );
	}
	$ch = curl_init( 'http://127.0.0.1:' . $early[1] . '/' );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => wp_json_encode( array( 'config' => json_decode( PNCP_Precheck::config_json(), true ), 'at' => $at ? $at : time(), 'server' => array( 'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua, 'HTTP_ACCEPT' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'en' ) ) ) ) );
	$out = (string) curl_exec( $ch );
	if ( ! preg_match( '/^(passes|refuses \w+)$/', $out ) ) {
		t( 'the check before the page cache answers', false, $out );
	}
	return 0 === strpos( $out, 'refuses' );
}
function again() {
	wp_cache_flush();
	PNCP_Options::flush();
	PNCP_Log::flush_aggregates();
}
function start( $more = array() ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'monitor_mode' => 0, 'monitor_until' => 0, 'block_bots' => 1 ), $more ) );
	delete_option( PNCP_Options::ALLOWED );
	wp_unschedule_hook( PNCP_People::DNS_CRON );
	wp_unschedule_hook( PNCP_People::EXPIRE_CRON );
	PNCP_Log::unban_all();
	PNCP_Log::clear();
	again();
}
/** Μια εγγραφή του log. */
function entry( $ip, $ua, $reason, $hits, $days = 0, $code = 429 ) {
	global $wpdb;
	$wpdb->insert( PNCP_Log::table(), array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 60 - (int) ( $days * DAY_IN_SECONDS ) ), 'ip' => $ip, 'reason' => $reason, 'code' => $code, 'hits' => $hits, 'path' => '/', 'ua' => $ua ) );
}
function proposal( $key ) {
	again();
	foreach ( PNCP_Wizard::proposals() as $row ) {
		if ( $key === $row['key'] ) {
			return $row;
		}
	}
	return null;
}
function act( $fields ) {
	$r = http( '/wp-admin/admin-post.php', array_merge( array( 'action' => 'pncp_log', '_wpnonce' => wp_create_nonce( 'pncp_log' ) ), $fields ) );
	again();
	return 302 === $r[0] && preg_match( '/pncp_message=(\w+)/', $r[2], $m ) ? $m[1] : 'http ' . $r[0] . ' ' . $r[2];
}

if ( 0 === http( '/' )[0] ) {
	echo "FAIL ο server των δοκιμών δεν απαντά ($base): καμία δοκιμή δεν έτρεξε\n";
	exit( 1 );
}
$names = array();
$asked = 0;
add_filter(
	'pncp_reverse_dns',
	static function ( $host, $ip ) use ( &$names, &$asked ) {
		++$asked;
		return isset( $names[ $ip ] ) ? $names[ $ip ] : false;
	},
	20,
	2
);
as_user( $admin );
PNCP_People::init(); // Εδώ δεν είμαστε στο wp-admin ούτε σε wp-cron.

/* ---------- Δ4: προτάσεις από το log ---------- */
start();
t( 'wizard: an empty log gives no proposal of its own', null === proposal( 'block_seo_crawlers' ) && null === proposal( 'block_http_libs' ) );
entry( '198.51.100.10', SEMRUSH, 'rate_page', 180, 2 );
entry( '198.51.100.11', MJ12, 'rate_page', 40, 3 );
entry( '198.51.100.11', MJ12, 'rate_page', 5000, 8 );
$row = proposal( 'block_seo_crawlers' );
t( 'wizard: SEO bots in the log: a proposal with the bots and their numbers, only of the last 7 days', $row && false !== strpos( $row['reason'], '220 requests in the last 7 days: SemrushBot (180), MJ12bot (40).' ), wp_json_encode( $row ) );
t( '... not ticked, and nothing changed by itself', $row && PNCP_Wizard::RISK_MORE === $row['risk'] && empty( get_option( PNCP_OPTION )['block_seo_crawlers'] ) );
$html = http( '/wp-admin/options-general.php?page=scrapelock&tab=general' )[1];
t( 'the panel shows it, without “Nothing to change”', false !== strpos( $html, 'SemrushBot (180)' ) && false === strpos( $html, 'Nothing to change: the settings' ) && ! preg_match( '/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $html ) );
if ( getenv( 'WP_CLI' ) ) {
	exec( getenv( 'WP_CLI' ) . ' scrapelock wizard 2>&1', $out );
	t( 'wp scrapelock wizard: the same proposal', false !== strpos( implode( ' ', $out ), 'SemrushBot (180)' ), implode( "\n", $out ) );
} else {
	echo "SKIP WP-CLI (no WP_CLI)\n";
}
PNCP_Wizard::apply( array( 'block_seo_crawlers' ) );
again();
t( 'applied by the administrator: the setting is on, the proposal is gone', ! empty( get_option( PNCP_OPTION )['block_seo_crawlers'] ) && null === proposal( 'block_seo_crawlers' ) );
start( array( 'allow_list' => "SemrushBot\nMJ12bot" ) );
entry( '198.51.100.10', SEMRUSH, 'rate_page', 180 );
entry( '198.51.100.11', MJ12, 'rate_page', 180 );
t( 'bots the site always allows are not proposed', null === proposal( 'block_seo_crawlers' ) );
start();
entry( '198.51.100.10', SEMRUSH, 'rate_page', PNCP_Wizard::LOG_MIN - 1 );
t( 'a few requests are no reason for a proposal', null === proposal( 'block_seo_crawlers' ) );
start( array( 'block_bots' => 0 ) );
entry( '198.51.100.10', 'Mozilla/5.0 (compatible; GPTBot/1.2)', 'rate_page', 50 );
entry( '198.51.100.11', SEMRUSH, 'rate_page', 50 );
t( '“Block bots” off: that one is proposed first, the group that needs it is not', proposal( 'block_bots' ) && null === proposal( 'block_seo_crawlers' ) );
start( array( 'traffic' => 1 ) );
PNCP_Traffic::maybe_install();
for ( $i = 0; $i < 30; $i++ ) {
	PNCP_Traffic::ingest( array( 'ts' => time() - 600, 'ip' => '198.51.100.12', 'status' => 200, 'path' => '/t3180-' . $i, 'ua' => SEMRUSH ), 'wp' );
}
PNCP_Traffic::flush();
PNCP_Traffic::rollup();
$row = proposal( 'block_seo_crawlers' );
t( 'Traffic on: requests that were let through count too', $row && preg_match( '/^\d+ requests .*SemrushBot \(\d+\)/', $row['reason'] ), wp_json_encode( $row ) );

/* ---------- Δ6: οι δύο ομάδες ---------- */
start( array( 'traffic' => 0 ) );
update_option( 'timezone_string', 'Europe/Athens' );
entry( '198.51.100.20', CHROME, 'rate_page', 5 );
entry( '198.51.100.21', CHROME, 'rate_page', 5 );
entry( '198.51.100.21', CHROME, 'probe', 3, 0, 403 );
entry( '198.51.100.22', 'python-requests/2.32', 'bot_ua', 70, 0, 403 );
entry( '198.51.100.23', CHROME, 'rate_page', 900 );
entry( '198.51.100.24', CHROME, 'rate_page', 60 );
entry( '198.51.100.25', CHROME, 'rate_page', 60, 9 );
entry( '2001:db8:5:6::77', CHROME, 'country', 2, 0, 403 );
entry( '198.51.100.0', CHROME, 'rate_page', 5 );
entry( '', CHROME, 'rate_page', 500 );
entry( '198.51.100.26', CHROME, 'rate_page', 5, 0, PNCP_Log::MONITOR_CODE );
again();
$g = PNCP_People::groups();
t( 'maybe a visitor: a browser with few refusals, also over IPv6 (its network)', isset( $g['maybe']['198.51.100.20'], $g['maybe']['2001:db8:5:6::/64'] ), implode( ' ', array_keys( $g['maybe'] ) ) );
t( 'surely a bot: a scanner that looks like a browser, a program, very many refusals', isset( $g['bots']['198.51.100.21'], $g['bots']['198.51.100.22'], $g['bots']['198.51.100.23'] ), implode( ' ', array_keys( $g['bots'] ) ) );
$all = $g['maybe'] + $g['bots'];
t( 'left out: older than 7 days, entries without an address, requests that were not refused', ! isset( $all['198.51.100.25'] ) && ! isset( $all[''] ) && ! isset( $all['198.51.100.26'] ) );
t( 'every address says why', ! array_filter( $all, static function ( $i ) {
	return ! $i['why'];
} ) );

$asked = 0;
ob_start();
PNCP_People::render();
$html = ob_get_clean();
t( 'the screen asks no DNS server: it schedules the lookups', 0 === $asked && wp_next_scheduled( PNCP_People::DNS_CRON ) && false !== strpos( $html, 'being looked up in the background' ) );
t( 'a masked address cannot be allowed, and the screen says so', false !== strpos( $html, 'Only part of this address is stored' ) && false === strpos( $html, 'name="ip" value="198.51.100.0"' ) );
$names = array( '198.51.100.20' => 'ppp-20.dsl.example.gr', '198.51.100.24' => 'vps-24.cloud<b>.example.net' );
do_action( PNCP_People::DNS_CRON );
again();
$g = PNCP_People::groups();
t( 'after the event: a server name and many refusals: “surely a bot”, a home connection stays', isset( $g['bots']['198.51.100.24'], $g['maybe']['198.51.100.20'] ) && false !== strpos( implode( ' ', $g['maybe']['198.51.100.20']['why'] ), 'ppp-20.dsl.example.gr' ), wp_json_encode( $g ) );
$dns = get_option( PNCP_People::DNS );
t( 'names are kept clean, never for a masked address', 'vps-24.cloudb.example.net' === $dns['198.51.100.24']['host'] && ! isset( $dns['198.51.100.0'] ), wp_json_encode( $dns ) );
$asked = 0;
do_action( PNCP_People::DNS_CRON );
t( 'known names are not asked again', 0 === $asked, (string) $asked );
$dns['198.51.100.20']['seen'] = time() - ( (int) PNCP_Options::stored()['log_retention'] + 1 ) * DAY_IN_SECONDS;
update_option( PNCP_People::DNS, $dns, false );
do_action( PNCP_Log::CRON );
t( 'a name goes when its log entries are past the retention', ! isset( get_option( PNCP_People::DNS )['198.51.100.20'] ) && isset( get_option( PNCP_People::DNS )['198.51.100.24'] ) );
PNCP_Log::clear();
t( '“Delete log” deletes the names too', false === get_option( PNCP_People::DNS ) );

/* ---------- «Επίτρεψέ τον» ---------- */
start( array( 'precheck' => 0 ) );
entry( '198.51.100.20', CHROME, 'rate_page', 5 );
PNCP_Log::ban( '198.51.100.20', 60, 'rate_page' );
again();
t( 'blocked: refused by the site', 403 === visit( '198.51.100.20' ) || 429 === visit( '198.51.100.20' ) );
$html = http( '/wp-admin/options-general.php?page=scrapelock&tab=log' )[1];
t( 'the Log tab has the screen, with “Allow them” and four durations', false !== strpos( $html, 'id="pncp-sec-people"' ) && false !== strpos( $html, 'Allow them' ) && preg_match( '/value="1".*value="24".*value="168".*value="720"/s', $html ) && ! preg_match( '/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $html ) );
$r = act( array( 'op' => 'allow_person', 'ip' => '198.51.100.20', 'hours' => 24 ) );
$row = PNCP_Options::allowed_stored();
t( '“Allow them” for 1 day: stored with its end, the block is gone', 'person_allowed' === $r && abs( $row['198.51.100.20']['until'] - time() - DAY_IN_SECONDS ) < 20 && ! isset( PNCP_Log::active_bans()['198.51.100.20'] ), $r );
t( '... the visitor gets the page, also with a User-Agent that is blocked', 200 === visit( '198.51.100.20' ) && 200 === visit( '198.51.100.20', 'GPTBot/1.2' ) );
t( '... another address does not', 403 === visit( '198.51.100.30', 'GPTBot/1.2' ) );
PNCP_Log::ban( '198.51.100.20', 60, 'rate_page' );
t( '... and is not blocked again meanwhile', ! isset( PNCP_Log::active_bans()['198.51.100.20'] ) );
t( 'the check before the page cache lets it through too, and stops at the end by itself', ! early_refuses( '198.51.100.20', 'GPTBot/1.2' ) && early_refuses( '198.51.100.20', 'GPTBot/1.2', time() + DAY_IN_SECONDS + 60 ) && early_refuses( '198.51.100.30', 'GPTBot/1.2' ) );
t( 'the end is scheduled', abs( (int) wp_next_scheduled( PNCP_People::EXPIRE_CRON ) - time() - DAY_IN_SECONDS ) < 20 );
$row['198.51.100.20']['until'] = time() - 1;
update_option( PNCP_Options::ALLOWED, $row, true );
again();
t( 'time is up: checked again at once, before any scheduled event', 403 === visit( '198.51.100.20', 'GPTBot/1.2' ) );
do_action( PNCP_People::EXPIRE_CRON );
t( '... and the event deletes the entry', false === get_option( PNCP_Options::ALLOWED ) );
$r = act( array( 'op' => 'allow_person', 'ip' => '2001:db8:5:6::/64', 'hours' => 1 ) );
t( 'IPv6: the whole /64, as it is blocked', 'person_allowed' === $r && PNCP_Options::allowed_for_now( '2001:db8:5:6::9' ) && ! PNCP_Options::allowed_for_now( '2001:db8:5:7::9' ), $r );
t( '“Stop allowing”', 'person_stopped' === act( array( 'op' => 'disallow_person', 'ip' => '2001:db8:5:6::/64' ) ) && ! PNCP_Options::allowed_for_now( '2001:db8:5:6::9' ) && false === get_option( PNCP_Options::ALLOWED ) );

/* ---------- Τι δεν επιτρέπεται ---------- */
t( 'refused: a masked address', 'person_masked' === act( array( 'op' => 'allow_person', 'ip' => '198.51.100.0', 'hours' => 24 ) ) );
t( 'refused: a network, no address, another duration', 'invalid' === PNCP_People::allow( '198.51.100.0/24', 24 ) && 'invalid' === PNCP_People::allow( '0.0.0.0/0', 24 ) && 'invalid' === PNCP_People::allow( 'x', 24 ) && 'invalid' === PNCP_People::allow( '198.51.100.20', 8760 ) );
update_option( PNCP_OPTION, array_merge( PNCP_Options::stored(), array( 'block_ips' => '198.51.100.20' ) ) );
again();
t( 'refused: an address that is always blocked', 'permanent' === PNCP_People::allow( '198.51.100.20', 24 ) );
PNCP_Ip::store_list( 'anthropic', array( '160.79.106.128/26' ) );
PNCP_Ip::reset();
t( 'refused: the official address of a company', 'official' === PNCP_People::allow( '160.79.106.140', 24 ) );
$many = array();
for ( $i = 0; $i < PNCP_People::MAX_ALLOWED; $i++ ) {
	$many[ '203.0.113.' . ( $i + 1 ) ] = array( 'until' => time() + 3600, 'at' => time() );
}
update_option( PNCP_Options::ALLOWED, $many, true );
again();
t( 'refused: more than 100 at once', 'full' === PNCP_People::allow( '198.51.100.40', 24 ) );
delete_option( PNCP_Options::ALLOWED );
$r = http( '/wp-admin/admin-post.php', array( 'action' => 'pncp_log', 'op' => 'allow_person', 'ip' => '198.51.100.40', 'hours' => 24 ) );
again();
t( 'without a nonce: refused', 403 === $r[0] && false === get_option( PNCP_Options::ALLOWED ) );
as_user( $editor );
$r = act( array( 'op' => 'allow_person', 'ip' => '198.51.100.40', 'hours' => 24 ) );
t( 'an editor: refused', 'http 403 ' === $r && false === get_option( PNCP_Options::ALLOWED ), $r );
as_user( $admin );
t( 'Lockdown protects the list', in_array( PNCP_Options::ALLOWED, (array) apply_filters( 'pncp_lockdown_protected_options', array() ), true ) );

/* ---------- Τέλος: όλα όπως πριν ---------- */
start();
wp_schedule_single_event( time() + 999, PNCP_People::DNS_CRON );
wp_schedule_single_event( time() + 999, PNCP_People::EXPIRE_CRON );
$src = file_get_contents( PNCP_DIR . 'uninstall.php' );
t( 'uninstall removes the options and events', 4 === preg_match_all( "/(delete_option|wp_unschedule_hook)\( 'pncp_(allowed|people_dns|people_expire)' \)/", $src ) );
start();
if ( $early ) {
	proc_terminate( $early[0], 9 );
	proc_close( $early[0] );
	unlink( $early[2] );
}
foreach ( $before as $o => $v ) {
	null === $v ? delete_option( $o ) : update_option( $o, $v );
}
if ( null === $before[ PNCP_Traffic::DB_OPTION ] ) {
	foreach ( array( 'raw', 'hour', 'day' ) as $w ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', PNCP_Traffic::table( $w ) ) );
	}
	delete_option( PNCP_Traffic::STATE ); // Αλλιώς η επόμενη εκτέλεση θεωρεί τις ώρες ήδη μετρημένες.
	wp_unschedule_hook( PNCP_Traffic::CRON );
} else {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ip = %s', PNCP_Traffic::table( 'raw' ), '198.51.100.12' ) );
}
PNCP_Precheck::refresh();
wp_delete_user( $admin );
wp_delete_user( $editor );
echo $fails ? "$fails FAILED\n" : "ALL OK\n";
exit( $fails ? 1 : 0 );
