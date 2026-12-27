<?php
/**
 * ScrapeLock 3.14.3 — Bunny CDN, CrowdSec, "Blocking at the CDN" and the Nginx fastcgi cache, in a real WordPress.
 * Every HTTP call is answered here (pre_http_request); one that is not for a stand-in host is refused.
 *
 *   WP_DIR=/path/to/wordpress php t_3143_bunny_edge.php
 *
 * Only in a test WordPress; the settings are put back at the end.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
if ( isset( $argv[1] ) && 'cachedir' === $argv[1] ) {
	// A process of its own, with the constant that wp-config.php would hold.
	define( 'SCRAPELOCK_FASTCGI_CACHE_PATH', $argv[2] );
	require $wp_dir . '/wp-load.php';
	add_filter( 'pncp_fastcgi_purge_limit', static function () { return 1; } );
	wp_clear_scheduled_hook( 'pncp_fastcgi_purge_more' );
	$rows = wp_list_pluck( pncp_purge_page_cache(), 'status', 'name' );
	echo wp_json_encode( array( 'status' => $rows['Nginx fastcgi cache'], 'next' => (int) wp_next_scheduled( 'pncp_fastcgi_purge_more' ) ) );
	wp_clear_scheduled_hook( 'pncp_fastcgi_purge_more' );
	exit( 0 );
}
require $wp_dir . '/wp-load.php';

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
function answer( $code, $body = '', $headers = array() ) {
	return array( 'headers' => $headers, 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

$options = array( PNCP_OPTION, PNCP_Bunny::CONFIG, PNCP_Bunny::STATE, PNCP_Bunny::RULES, PNCP_Edge::CONFIG, PNCP_Crowdsec::STATE, PNCP_Crowdsec::RANGES, 'pncp_ip_lists_google', 'pncp_ip_lists_bing', 'pncp_bunny_check', 'pncp_bunny_backoff' );
$before  = array();
foreach ( $options as $o ) {
	$before[ $o ] = get_option( $o, null );
}
$set = static function ( $s ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1 ), $s ) );
	PNCP_Options::flush();
	PNCP_Ip::reset();
	PNCP_Bunny::reset();
};

$http   = array(); // host => function( $url, $args, $method ).
$calls  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$http, &$calls ) {
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		$calls[] = array( $url, $args );
		return isset( $http[ $host ] ) ? $http[ $host ]( $url, $args, isset( $args['method'] ) ? $args['method'] : 'GET' ) : new WP_Error( 'blocked', 'No network in this test' );
	},
	1,
	3
);

/* ---------- 1. Bunny: the CDN secret and another pull zone ---------- */

$zones = array( '111' => array(), '222' => array() );
$down  = false;
add_filter( 'pncp_bunny_api_base', static function () { return 'https://bunny-3143.mock.test'; } );
add_filter( 'pncp_bunny_log_base', static function () { return 'https://bunnylog-3143.mock.test'; } );
add_filter( 'pncp_bunny_call_budget', static function () { return 100000; } );
$http['bunny-3143.mock.test'] = static function ( $url, $args, $method ) use ( &$zones, &$down ) {
	if ( ! preg_match( '#/pullzone/(\d+)(?:/edgerules/(.+))?$#', $url, $m ) || ! isset( $zones[ $m[1] ] ) ) {
		return answer( 404, array( 'Message' => 'nf' ) );
	}
	if ( 'GET' === $method ) {
		return answer( 200, array( 'Id' => (int) $m[1], 'Name' => 'z' . $m[1], 'EnableLogging' => true, 'EdgeRules' => array_values( $zones[ $m[1] ] ) ) );
	}
	if ( 'DELETE' === $method ) {
		$had = isset( $zones[ $m[1] ][ $m[2] ] );
		unset( $zones[ $m[1] ][ $m[2] ] );
		return answer( $had ? 204 : 404 );
	}
	if ( $down ) {
		return answer( 400, array( 'Message' => 'Injected failure' ) );
	}
	$rule = json_decode( $args['body'], true );
	if ( empty( $rule['Guid'] ) ) {
		$rule['Guid'] = wp_generate_uuid4();
	} elseif ( ! isset( $zones[ $m[1] ][ $rule['Guid'] ] ) ) {
		return answer( 404, array( 'Message' => 'nf' ) );
	}
	$zones[ $m[1] ][ $rule['Guid'] ] = $rule;
	return answer( 200, $rule );
};
$sends = static function ( $zone, $secret ) use ( &$zones ) {
	foreach ( $zones[ $zone ] as $r ) {
		if ( 'X-ScrapeLock-CDN' === $r['ActionParameter1'] && $secret === $r['ActionParameter2'] && ! empty( $r['Enabled'] ) ) {
			return true;
		}
	}
	return false;
};
$origin_item = static function () {
	foreach ( PNCP_Bunny_Check::run()['items'] as $item ) {
		if ( 'origin_only' === $item['id'] ) {
			return $item['status'];
		}
	}
	return '';
};
$key    = 'bunny-3143-key-1234567890';
$secret = 'secret-3143-abcdef';
delete_option( PNCP_Edge::CONFIG );
delete_option( PNCP_Bunny::RULES );
delete_option( PNCP_Bunny::STATE );
delete_option( PNCP_Bunny::CONFIG );
$set( array( 'cdn_secret' => $secret, 'cdn_only' => 1 ) );
PNCP_Bunny::save_own( '111', $key );
PNCP_Bunny::secret_rule_on();
t( 'B the first pull zone sends the secret', $sends( '111', $secret ) && 'on' === PNCP_Bunny::secret_rule_state() );
$r = PNCP_Bunny::save_own( '222', $key );
t( 'B another pull zone: it sends the secret at once', true === $r && $sends( '222', $secret ) );
t( 'B "Only through the CDN" is on: the previous pull zone still sends it (visitors until the DNS changes)', $sends( '111', $secret ) && 'on' === PNCP_Bunny::secret_rule_state() );
$r = PNCP_Bunny::save_own( '111', $key );
t( 'B back to the first pull zone: the rule there is used again, no second one', true === $r && 1 === count( $zones['111'] ) && $sends( '111', $secret ) );
PNCP_Bunny::save_own( '222', $key );
$set( array( 'cdn_secret' => $secret, 'cdn_only' => 0 ) );
PNCP_Bunny::secret_rule_off();
t( 'B the rule removed: gone at both pull zones', ! $zones['111'] && ! $zones['222'] && 'off' === PNCP_Bunny::secret_rule_state(), wp_json_encode( $zones ) );

$set( array( 'cdn_secret' => $secret, 'cdn_only' => 1 ) );
PNCP_Bunny::secret_rule_on();
$down = true;
$r    = PNCP_Bunny::save_own( '111', $key );
t( 'B Bunny refuses the rule at the new pull zone: said, and the state is not "on"', is_wp_error( $r ) && '111' === PNCP_Bunny::own_config()['zone'] && 'on' !== PNCP_Bunny::secret_rule_state() );
t( 'B the connection check says so too', 'fail' === $origin_item() );
wp_set_current_user( 1 );
ob_start();
PNCP_Bunny::render_card();
$card = ob_get_clean();
t( 'B the card does not say "On"', false === strpos( $card, 'pncp-bunny-secret-on' ) );
$down = false;
PNCP_Bunny::sync_rules( array( 'EdgeRules' => array() ) );
t( 'B the next run sends it', $sends( '111', $secret ) && 'on' === PNCP_Bunny::secret_rule_state() );
$ok_before    = $origin_item();
$zones['111'] = array();
t( 'B the rule deleted at Bunny: the connection check notices', 'fail' !== $ok_before && 'fail' === $origin_item(), $ok_before );
update_option( PNCP_Edge::CONFIG, array( 'provider' => 'bunny', 'zone' => '222', 'token' => $key ) );
t( 'B the pull zone of "Blocking at the CDN": the same', $sends( '222', $secret ) && 'on' === PNCP_Bunny::secret_rule_state() );
delete_option( PNCP_Edge::CONFIG );

// Another lock that stayed with the old pull zone.
$zones = array( '111' => array(), '222' => array() );
delete_option( PNCP_Bunny::RULES );
$set( array() );
PNCP_Bunny::save_own( '111', $key );
PNCP_Bunny::edge_block( 'custom_x', array( '*/x.php*' ), 'x' );
$config = get_option( PNCP_Bunny::CONFIG );
update_option( PNCP_Bunny::CONFIG, array( 'zone' => '222' ) + $config );
PNCP_Bunny::reset();
PNCP_Bunny::sync_rules( array( 'EdgeRules' => array() ) );
t( 'B a lock listed as on is at the connected pull zone', 1 === count( $zones['222'] ) && ! $zones['111'], wp_json_encode( $zones ) );

/* ---------- 2. Bunny: the key in an error, the import ---------- */

$long = str_repeat( 'k3y-', 12 );
$http['bunny-3143.mock.test'] = static function () use ( $long ) {
	return answer( 400, array( 'Message' => str_repeat( 'x', 180 ) . $long ) );
};
$r = PNCP_Bunny::api( array( 'zone' => '222', 'token' => $long ), 'GET', '/pullzone/222' );
t( 'B an error that repeats the API key at its end: no part of the key', false === strpos( $r['message'], 'k3y-' ), $r['message'] );

$logs = array();
$http['bunnylog-3143.mock.test'] = static function ( $url, $args ) use ( &$logs ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	return is_callable( $logs ) ? $logs( $q, $args ) : answer( 200, implode( "\n", array_slice( $logs, (int) $q['start'], (int) $q['end'] - (int) $q['start'] ) ) . "\n" );
};
$line = static function ( $n, $ip = '198.51.100.7', $path = '/' ) {
	return implode( '|', array( 'HIT', '200', (string) ( time() * 1000 ), '100', '222', $ip, '-', 'https://example.com' . $path, 'DE', 'Mozilla/5.0', 'id' . $n, 'DE' ) );
};
$c = array( 'zone' => '222', 'token' => $key, 'source' => 'own' );
for ( $i = 0; $i < 6000; $i++ ) {
	$logs[] = $line( $i );
}
delete_option( PNCP_Bunny::STATE );
$r = PNCP_Bunny::import( $c, microtime( true ) + 0.02 );
$s = PNCP_Bunny::state();
t( 'B import: out of time in the middle of a download: it stops, and notes where', $r['lines'] >= 2000 && $r['lines'] < 6000 && $r['lines'] === (int) $s['offset'], $r['lines'] . ' / ' . $s['offset'] );
$total = $r['lines'];
for ( $i = 0; $i < 5 && $total < 6000; $i++ ) {
	$r      = PNCP_Bunny::import( $c, microtime( true ) + 20 );
	$total += $r['lines'];
}
t( 'B import: the next runs read the rest, every line once', 6000 === $total && 6000 === (int) PNCP_Bunny::state()['offset'], (string) $total );

$s           = PNCP_Bunny::state();
$s['behind'] = 7200;
update_option( PNCP_Bunny::STATE, $s );
$logs = static function () {
	return answer( 500 );
};
PNCP_Bunny::import( $c, microtime( true ) + 5 );
t( 'B import: a run without an answer is still as far behind', 7200 === (int) PNCP_Bunny::state()['behind'] );

$whole = implode( "\n", array_map( $line, range( 1, 3000 ) ) );
$logs  = static function ( $q, $args ) use ( $whole ) {
	return answer( 200, substr( $whole, 0, $args['limit_response_size'] ) ); // start / end ignored, cut at the limit.
};
add_filter( 'pncp_bunny_log_bytes', static function () { return 65536; } );
delete_option( PNCP_Bunny::STATE );
PNCP_Bunny::import( $c, microtime( true ) + 5 );
$r = PNCP_Bunny::import( $c, microtime( true ) + 5 );
t( 'B import: nothing new can be read from a log larger than a download: an error, not silence', 0 === $r['lines'] && '' !== $r['error'] );

$set( array( 'bunny_login_allow' => "203.0.113.0/24\n2001:db8:1:2::/64" ) );
$spared = static function ( $ip ) {
	$a = call( 'PNCP_Bunny', 'new_analysis' );
	$m = new ReflectionMethod( 'PNCP_Bunny', 'spared' );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	$args = array( &$a, array( 'ip' => $ip, 'ua' => 'Mozilla/5.0' ) );
	return $m->invokeArgs( null, $args );
};
t( 'B an address inside a listed range (login page at Bunny) gets no violations; another does', $spared( '203.0.113.9' ) && $spared( '2001:db8:1:2::9' ) && ! $spared( '198.51.100.9' ) );

/* ---------- 3. The IPs of the logs: 8 days, also without the import ---------- */

$today = (int) floor( time() / DAY_IN_SECONDS );
$day   = static function ( $ip ) {
	return array( 'n' => 1, 'ips' => array( $ip => 1 ), 'capped' => 0 );
};
$set( array( 'bunny_import' => 0 ) );
delete_option( PNCP_Bunny::CONFIG );
PNCP_Bunny::reset();
update_option(
	PNCP_Bunny::STATE,
	array(
		'zone'   => '222',
		'offset' => 55,
		'normal' => array( '198.51.100.1' => array( 3, time() - 9 * DAY_IN_SECONDS ), '198.51.100.2' => array( 3, time() - DAY_IN_SECONDS ) ),
		'points' => array( '*/wp-login.php*' => array( $today - 8 => $day( '198.51.100.3' ), $today - 6 => $day( '198.51.100.4' ) ), '*/xmlrpc.php*' => array( $today - 20 => $day( '198.51.100.5' ) ) ),
	)
);
PNCP_Log::cleanup( 2 );
$raw = wp_json_encode( get_option( PNCP_Bunny::STATE ) );
t( 'P import off, Bunny disconnected: IPs older than 8 days are gone with the hourly cleanup', false === strpos( $raw, '198.51.100.1"' ) && false === strpos( $raw, '198.51.100.3' ) && false === strpos( $raw, '198.51.100.5' ), $raw );
t( 'P the newer ones and the rest of the state stay', false !== strpos( $raw, '198.51.100.2' ) && false !== strpos( $raw, '198.51.100.4' ) && 55 === (int) PNCP_Bunny::state()['offset'] );

/* ---------- 4. CrowdSec ---------- */

$cs = array( 'crowdsec_mode' => 'lapi', 'crowdsec_url' => 'http://127.0.0.1:8080', 'crowdsec_key' => 'cs-key-3143', 'crowdsec_action' => 'block' );
$set( $cs );
PNCP_Crowdsec::clear();
$memo = new ReflectionProperty( 'PNCP_Crowdsec', 'memo' );
if ( PHP_VERSION_ID < 80100 ) {
	$memo->setAccessible( true );
}
$listed = static function ( $ip ) use ( $memo ) {
	$memo->setValue( null, array() );
	return PNCP_Crowdsec::listed( $ip );
};
$ip_n = static function ( $n ) {
	return '45.' . ( 10 + ( $n >> 16 ) ) . '.' . ( ( $n >> 8 ) & 255 ) . '.' . ( $n & 255 );
};
$new = static function ( $ips ) {
	return array_map( static function ( $ip ) { return array( 'value' => $ip, 'scope' => false !== strpos( $ip, '/' ) ? 'Range' : 'Ip', 'duration' => '4h' ); }, $ips );
};
$lapi    = array( 'new' => $new( array( '45.10.0.1', '45.10.0.2' ) ), 'deleted' => array() );
$startup = array();
$http['127.0.0.1'] = static function ( $url ) use ( &$lapi, &$startup ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	if ( ! isset( $q['startup'] ) ) {
		return answer( 200, array() ); // The site is on 127.0.0.1 too: WordPress starting its own WP-Cron, not CrowdSec.
	}
	$startup[] = $q['startup'];
	return is_wp_error( $lapi ) ? $lapi : answer( 200, $lapi );
};
PNCP_Crowdsec::sync();
t( 'C the first list is in use', $listed( '45.10.0.1' ) && $listed( '45.10.0.2' ) );
$lapi = array( 'new' => array(), 'deleted' => array( array( 'value' => '45.10.0.2' ) ) );
PNCP_Crowdsec::sync();
t( 'C then only the changes', array( 'true', 'false' ) === $startup && ! $listed( '45.10.0.2' ) );
$lapi = new WP_Error( 'http', 'cURL error 28: timed out' );
PNCP_Crowdsec::sync();
$lapi = array( 'new' => $new( array( '45.10.0.1', '45.10.0.3' ) ), 'deleted' => array() );
PNCP_Crowdsec::sync();
t( 'C after a lost answer the whole list is asked for again', 'true' === end( $startup ) && $listed( '45.10.0.3' ), implode( ',', $startup ) );

// A run that dies while it stores a full list.
$state            = PNCP_Crowdsec::state();
$state['started'] = false;
update_option( PNCP_Crowdsec::STATE, $state );
$lapi  = array( 'new' => $new( array( '45.10.0.1', '45.10.0.9' ) ), 'deleted' => array() );
$break = static function ( $sql ) {
	if ( 0 === strpos( $sql, 'INSERT' ) && false !== strpos( $sql, 'pncp_crowdsec' ) && false !== strpos( $sql, '45.10.0.9' ) ) {
		throw new RuntimeException( 'stopped' );
	}
	return $sql;
};
add_filter( 'query', $break );
try {
	PNCP_Crowdsec::sync();
} catch ( RuntimeException $e ) {
	unset( $e );
}
remove_filter( 'query', $break );
t( 'C a run stopped halfway leaves the previous list in use', $listed( '45.10.0.1' ) && $listed( '45.10.0.3' ) );
PNCP_Crowdsec::sync();
t( 'C the next complete one replaces it', $listed( '45.10.0.1' ) && $listed( '45.10.0.9' ) && ! $listed( '45.10.0.3' ) );

// A long list and many crawler ranges: more than a run has time for.
$ranges = array();
for ( $i = 0; $i < 2500; $i++ ) {
	$ranges[] = '66.' . ( $i >> 8 ) . '.' . ( $i & 255 ) . '.0/24';
}
PNCP_Ip::store_list( 'google', $ranges );
PNCP_Ip::reset();
$many = array_map( $ip_n, range( 100, 24099 ) );
$rows = array_merge( $new( array_merge( $many, array( '66.1.1.1' ) ) ) );
$lapi = array( 'new' => $rows, 'deleted' => array() );
$state            = PNCP_Crowdsec::state();
$state['started'] = false;
$state['synced']  = 1000;
update_option( PNCP_Crowdsec::STATE, $state );
$started = $_SERVER['REQUEST_TIME_FLOAT'];
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 1000; // PHP's time limit is near: the least a run takes is then 3 seconds.
$runs = 0;
$slow = 0;
$half = null;
do {
	set_time_limit( 60 );
	$at = microtime( true );
	$r  = PNCP_Crowdsec::sync();
	$slow = max( $slow, microtime( true ) - $at );
	++$runs;
	if ( null === $half ) {
		$half = array( $r, PNCP_Crowdsec::state(), $listed( '45.10.0.9' ), $listed( $many[0] ), $listed( end( $many ) ), wp_next_scheduled( PNCP_Crowdsec::CRON ) );
	}
} while ( is_wp_error( $r ) && $runs < 40 );
set_time_limit( 0 );
$_SERVER['REQUEST_TIME_FLOAT'] = $started;
t( 'C a long list: one run stops in time and says that the list is not whole', is_wp_error( $half[0] ) && $half[1]['left'] > 0 && 1000 === $half[1]['synced'] && $half[5] && $half[5] <= time() + 90 );
t( 'C meanwhile the previous list and what was checked are both in use', is_wp_error( $half[0] ) && $half[2] && $half[3] && ! $half[4] );
t( 'C a few runs later the list is whole, and only then the previous one is gone', true === $r && $runs > 1 && 0 === PNCP_Crowdsec::state()['left'] && 24000 === PNCP_Crowdsec::state()['count'] && $listed( end( $many ) ) && ! $listed( '45.10.0.9' ) && ! $listed( '66.1.1.1' ), $runs . ' runs, ' . PNCP_Crowdsec::state()['count'] . ', slowest ' . round( $slow, 1 ) . ' s' );

// The same for a plain list.
$set( array( 'crowdsec_mode' => 'list', 'crowdsec_url' => 'https://list-3143.mock.test/a.txt', 'crowdsec_key' => 'user:pass-3143', 'crowdsec_action' => 'block' ) );
$text = "45.10.0.1\n45.10.0.2\n66.0.0.0/16\n";
$http['list-3143.mock.test'] = static function () use ( &$text ) {
	return answer( 200, $text );
};
PNCP_Crowdsec::sync( true );
t( 'C a listed range does not cover a crawler address inside it; the others it does', $listed( '66.0.0.1' ) === false && $listed( '45.10.0.2' ) );
$text = "45.10.0.1\n45.20.0.0/16\n";
PNCP_Crowdsec::sync( true );
t( 'C a plain list is replaced as a whole', $listed( '45.10.0.1' ) && $listed( '45.20.0.1' ) && ! $listed( '45.10.0.2' ) );

PNCP_Log::cache_add( 'pncp_crowdsec_lock', 1, 60 );
$n = count( $calls );
$r = PNCP_Crowdsec::sync( true );
t( 'C one update at a time', is_wp_error( $r ) && count( $calls ) === $n );
PNCP_Log::cache_delete( 'pncp_crowdsec_lock' );

add_filter( 'pncp_crowdsec_max', $three = static function () { return 3; } );
$set( $cs );
$lapi = array( 'new' => $new( array_slice( $many, 0, 10 ) ), 'deleted' => array() );
PNCP_Crowdsec::sync();
t( 'C the most addresses kept: also from an agent', 3 === PNCP_Crowdsec::state()['count'], (string) PNCP_Crowdsec::state()['count'] );
remove_filter( 'pncp_crowdsec_max', $three );

$set( array( 'crowdsec_mode' => 'list', 'crowdsec_url' => 'https://list-3143.mock.test/a.txt', 'crowdsec_key' => 'user:pass-3143', 'crowdsec_action' => 'block' ) );
$seen = array();
$http['list-3143.mock.test'] = static function ( $url, $args ) use ( &$seen ) {
	$seen[] = array( $url, isset( $args['headers']['Authorization'] ), (int) $args['redirection'] );
	return '/b.txt' === wp_parse_url( $url, PHP_URL_PATH ) ? answer( 302, '', array( 'location' => 'https://other-3143.mock.test/c.txt' ) ) : answer( 301, '', array( 'location' => '/b.txt' ) );
};
$http['other-3143.mock.test'] = static function ( $url, $args ) use ( &$seen ) {
	$seen[] = array( $url, isset( $args['headers']['Authorization'] ), (int) $args['redirection'] );
	return answer( 200, "45.10.0.77\n" );
};
$r = PNCP_Crowdsec::sync( true );
t( 'C a redirect is followed; the password goes only to its own host', true === $r && $listed( '45.10.0.77' ) && array( true, true, false ) === wp_list_pluck( $seen, 1 ) && array( 0, 0, 0 ) === wp_list_pluck( $seen, 2 ), wp_json_encode( $seen ) );
PNCP_Crowdsec::clear();

/* ---------- 5. Blocking at the CDN ---------- */

$set( array() );
update_option( PNCP_Edge::CONFIG, array( 'provider' => 'cloudflare', 'zone' => str_repeat( 'a', 32 ), 'token' => 'cf-token-3143-abcdefghijklmnopqrstuvwxyz' ) );
$http['api.cloudflare.com'] = static function () {
	return answer( 403, array( 'success' => false, 'errors' => array( array( 'code' => 10000, 'message' => 'Authentication error' ) ) ) );
};
$r = PNCP_Edge::purge_all();
t( 'E a refused Cloudflare purge names the permission it needs', 'ok' !== $r['status'] && false !== strpos( $r['message'], 'Cache Purge' ), $r['message'] );
$to = static function ( $base ) {
	add_filter( 'pncp_edge_api_base', $f = static function () use ( $base ) { return $base; } );
	$url = call( 'PNCP_Edge', 'api_url', 'bunny', PNCP_Edge::BUNNY_API . '/pullzone/1' );
	remove_filter( 'pncp_edge_api_base', $f );
	return $url;
};
t( 'E the token goes only over https (a *.test host may use http)', 'https://proxy.example.com/x/pullzone/1' === $to( 'http://proxy.example.com/x' ) && 'http://mock.test/pullzone/1' === $to( 'http://mock.test' ), $to( 'http://proxy.example.com/x' ) );
delete_option( PNCP_Edge::CONFIG );

/* ---------- 6. The Nginx fastcgi cache ---------- */

$h = array( 'example.com' );
$f = 'PNCP_Fastcgi_Cache';
$g = PNCP_Fastcgi_Cache::targets( array( 'https://example.com/%CE%B1/' ) );
t( 'F an address with Greek letters: its file is found in either spelling', $f::key_matches( 'httpsGETexample.com/%ce%b1/', $h, '/', $g ) && $f::key_matches( 'httpsGETexample.com/%CE%B1/?x=1', $h, '/', $g ) && ! $f::key_matches( 'httpsGETexample.com/%ce%b2/', $h, '/', $g ) );
$others = array( '/shop/' => 1, '/a/b/' => 1 );
t( 'F a network in folders: the main site leaves the pages of the other sites', ! $f::key_matches( 'httpsGETexample.com/shop/p/', $h, '/', null, $others ) && ! $f::key_matches( 'httpsGETexample.com/shop?x=1', $h, '/', null, $others ) && ! $f::key_matches( 'httpsGETexample.com/a/b/c', $h, '/', null, $others ) );
t( 'F and empties its own', $f::key_matches( 'httpsGETexample.com/', $h, '/', null, $others ) && $f::key_matches( 'httpsGETexample.com/shopping/', $h, '/', null, $others ) && $f::key_matches( 'httpsGETexample.com/a/?q=/shop/', $h, '/', null, $others ) );
$conf = static function ( $in ) {
	$text = 'http { fastcgi_cache_path /var/cache/ngx levels=1:2 keys_zone=WP:10m; fastcgi_cache WP; server { server_name example.com; ' . $in . ' location ~ \.php$ { fastcgi_pass x; } } }';
	return count( PNCP_Fastcgi_Cache::find_caches( PNCP_Fastcgi_Cache::tree( 'm', array( 'm' => $text ), '' ), array( 'example.com' ) )['caches'] );
};
t( 'F "off" in one location does not hide the cache of the others; "off" for the server does', 1 === $conf( 'location /admin { fastcgi_cache off; }' ) && 0 === $conf( 'fastcgi_cache off;' ) );

$dir = get_temp_dir() . 'pncp3143-cache-' . wp_generate_password( 8, false );
wp_mkdir_p( $dir );
$files = array();
foreach ( array( '/one', '/two' ) as $path ) {
	$k       = 'httpsGET' . wp_parse_url( home_url(), PHP_URL_HOST ) . $path;
	$files[] = $dir . '/' . md5( $k );
	file_put_contents( end( $files ), "\x05\0\0\0" . str_repeat( "\0", 60 ) . "\nKEY: " . $k . "\n<html>" );
}
exec( 'WP_DIR=' . escapeshellarg( $wp_dir ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' cachedir ' . escapeshellarg( $dir ) . ' 2>/dev/null', $out );
$got = json_decode( (string) end( $out ), true );
t( 'F a purge that stops before the end is not "cleaned", and goes on in the background', is_array( $got ) && 'partial' === $got['status'] && $got['next'] > time() && 1 === count( array_filter( $files, 'file_exists' ) ), (string) end( $out ) );
array_map( 'wp_delete_file', $files );
rmdir( $dir );

/* ---------- The end ---------- */

foreach ( $before as $o => $v ) {
	if ( null === $v ) {
		delete_option( $o );
	} else {
		update_option( $o, $v );
	}
}
wp_clear_scheduled_hook( PNCP_Crowdsec::CRON );
wp_clear_scheduled_hook( PNCP_Bunny::CRON );
echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
