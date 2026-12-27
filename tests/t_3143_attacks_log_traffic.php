<?php
/**
 * ScrapeLock 3.14.3: the log, the attack record and Traffic, in a real WordPress. Every check marked N fails on 3.14.2.
 *
 *   WP_DIR=/path/to/wordpress php t_3143_attacks_log_traffic.php
 *
 * Only on a test site (what Traffic collected there is deleted); settings and options are put back at the end. The
 * part "apcu" runs in a second process, with a stand-in for APCu whose clock the test moves.
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
$part = isset( $argv[1] ) ? $argv[1] : '';
define( 'WP_USE_THEMES', false );

if ( 'apcu' === $part ) {
	if ( function_exists( 'apcu_enabled' ) ) {
		echo "PASS (skipped: this PHP has the real APCu)\n";
		exit( 0 );
	}
	$GLOBALS['fake_apcu'] = array();
	$GLOBALS['fake_time'] = 0; // Seconds the store's clock is ahead.
	function apcu_enabled() { return true; }
	function apcu_fetch( $key, &$found = null ) {
		$e     = isset( $GLOBALS['fake_apcu'][ $key ] ) ? $GLOBALS['fake_apcu'][ $key ] : null;
		$found = null !== $e && ( 0 === $e[1] || $e[1] > time() + $GLOBALS['fake_time'] );
		if ( ! $found ) {
			unset( $GLOBALS['fake_apcu'][ $key ] );
		}
		return $found ? $e[0] : false;
	}
	function apcu_store( $key, $value, $ttl = 0 ) {
		$GLOBALS['fake_apcu'][ $key ] = array( $value, $ttl ? time() + $GLOBALS['fake_time'] + $ttl : 0 );
		return true;
	}
	function apcu_add( $key, $value, $ttl = 0 ) {
		apcu_fetch( $key, $found );
		return $found ? false : apcu_store( $key, $value, $ttl );
	}
	function apcu_inc( $key, $step = 1 ) {
		$n = (int) apcu_fetch( $key, $found ) + $step;
		if ( ! $found ) {
			return apcu_store( $key, $step ) ? $step : 0;
		}
		$GLOBALS['fake_apcu'][ $key ][0] = $n;
		return $n;
	}
	function apcu_delete( $key ) {
		foreach ( (array) $key as $one ) {
			unset( $GLOBALS['fake_apcu'][ $one ] );
		}
		return true;
	}
	$GLOBALS['wp_filter']['pncp_use_apcu'][10][] = array( 'function' => static function () { return true; }, 'accepted_args' => 1 );
}

require $wp_dir . '/wp-load.php';
ob_start(); // http_response_code() below needs the headers unsent.

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== (string) $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function call( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
function prop( $class, $name, $value ) {
	if ( ! property_exists( $class, $name ) ) {
		return;
	}
	$p = new ReflectionProperty( $class, $name );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$p->setValue( null, $value );
}
global $wpdb;
$before = get_option( PNCP_OPTION );
$server = $_SERVER;
$set    = static function ( $s ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1 ), $s ) );
	PNCP_Options::flush();
	PNCP_Ip::reset();
};
$ip = '198.51.' . wp_rand( 1, 250 ) . '.' . wp_rand( 1, 250 );

if ( 'apcu' === $part ) {
	// The visitor's request queues (active), the scheduled event writes (not active).
	$deferred = true;
	add_filter( 'pncp_defer_writes', static function () use ( &$deferred ) { return $deferred; }, 99 );
	add_filter( 'pncp_defer_ready', '__return_true' );
	$as = static function ( $visitor ) use ( &$deferred ) {
		$deferred = $visitor;
		PNCP_Defer::reset();
	};
	$set( array() );

	/* A new ban with APCu, when every earlier ban has expired. */
	$until_was = get_option( PNCP_Log::BANS_UNTIL_OPTION, false );
	update_option( PNCP_Log::BANS_UNTIL_OPTION, sprintf( '%010d', time() - 100 ), true );
	$as( true );
	PNCP_Log::ban( $ip, 10, 'trap' );
	PNCP_Log::reset_cache();
	t( 'N ban: in effect on the next request, before the scheduled event writes it', PNCP_Log::is_banned( $ip ) );
	PNCP_Log::reset_cache();
	t( 'ban: another address is not banned', ! PNCP_Log::is_banned( '198.18.0.9' ) );
	$as( false );
	PNCP_Defer::flush();
	PNCP_Log::reset_cache();
	t( 'ban: still in effect once it is written', PNCP_Log::is_banned( $ip ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ip = %s', PNCP_Log::bans_table(), $ip ) ) );
	PNCP_Log::unban( $ip );
	PNCP_Log::reset_cache();
	$as( true );
	t( 'ban: lifted at once', ! PNCP_Log::is_banned( $ip ) );

	/* The hits of a queued row, written 20 minutes later. */
	while ( time() % 60 > 50 ) {
		sleep( 1 );
	}
	$hits = static function () use ( $ip ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT hits, uas FROM %i WHERE ip = %s AND reason = %s ORDER BY id', PNCP_Log::table(), $ip, 'rate' ), ARRAY_A );
	};
	for ( $i = 0; $i < 40; $i++ ) {
		$_SERVER['HTTP_USER_AGENT'] = 'agent-' . ( $i % 4 );
		PNCP_Log::add( 'rate', 429, $ip );
	}
	$GLOBALS['fake_time'] = 20 * MINUTE_IN_SECONDS;
	$as( false );
	PNCP_Defer::flush();
	$rows = $hits();
	t( 'N log: 40 refusals of a minute are 40 hits also when the event runs 20 minutes later', 1 === count( $rows ) && 40 === (int) $rows[0]['hits'], wp_json_encode( $rows ) );
	t( 'N log: … with their 4 User-Agents', 1 === count( $rows ) && 4 === (int) $rows[0]['uas'], wp_json_encode( $rows ) );
	PNCP_Defer::flush();
	$rows = $hits();
	t( 'log: a second run adds nothing', 1 === count( $rows ) && 40 === (int) $rows[0]['hits'] );
	$left = array_filter( array_keys( $GLOBALS['fake_apcu'] ), static function ( $k ) {
		apcu_fetch( $k, $found );
		return $found && preg_match( '/pncp_lq_[0-9a-f]{32}_[hv]$/', $k );
	} );
	t( 'log: no counter is left behind in the store', ! $left, implode( ' ', $left ) );
	$GLOBALS['fake_time'] = 0;

	/* A sign-in takes its own visit to the form back out, also while that visit waits in the queue. */
	$_SERVER['REMOTE_ADDR']    = $ip;
	$_SERVER['REQUEST_URI']    = '/wp-login.php';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	PNCP_Ip::reset();
	if ( ! PNCP_Attacks::ready() ) {
		PNCP_Attacks::install();
	}
	$as( true );
	PNCP_Attacks::record( 'login_probe', '/wp-login.php', $ip, false, 'GET' );
	PNCP_Attacks::record( 'login_probe', '/wp-login.php', '198.18.0.77', false, 'GET' );
	PNCP_Attacks::flush();
	PNCP_Attacks::on_login();
	$as( false );
	PNCP_Defer::flush();
	$probe = static function ( $of ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(hits) FROM %i WHERE category = %s AND ip = %s', PNCP_Attacks::table(), 'login_probe', $of ) );
	};
	t( 'N attacks: a person who signs in is not counted as a visit without signing in', '0' === (string) $probe( $ip ), var_export( $probe( $ip ), true ) );
	t( 'attacks: another visitor of the form still is', '1' === (string) $probe( '198.18.0.77' ) );
	$as( true );
	PNCP_Attacks::on_login();
	$as( false );
	PNCP_Defer::flush();
	t( 'attacks: never below 0', '0' === (string) $probe( $ip ) );

	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ip IN (%s, %s)', PNCP_Attacks::table(), $ip, '198.18.0.77' ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ip = %s', PNCP_Log::table(), $ip ) );
	false === $until_was ? delete_option( PNCP_Log::BANS_UNTIL_OPTION ) : update_option( PNCP_Log::BANS_UNTIL_OPTION, $until_was, true );
	update_option( PNCP_OPTION, $before );
	echo $fails ? "$fails failed\n" : "all passed\n";
	exit( $fails ? 1 : 0 );
}

/* ---------- Bans kept in an object cache that drops entries ---------- */
$set( array() );
if ( ! wp_using_ext_object_cache() ) {
	wp_using_ext_object_cache( true ); // The in-memory cache of this process stands in for it.
	add_filter( 'pncp_defer_writes', $no = static function () { return false; }, 99 );
	PNCP_Defer::reset();
	PNCP_Log::ban( $ip, 10, 'trap' );
	wp_cache_delete( 'pncp_bans_kept', 'pncp' );
	PNCP_Log::keep_bans();
	wp_cache_delete( 'pncp_ban_' . md5( $ip ), 'pncp' ); // Dropped by the cache.
	wp_cache_set( 'pncp_bans_kept', time() - 6 * MINUTE_IN_SECONDS, 'pncp' );
	PNCP_Log::keep_bans();
	t( 'N bans: one the object cache dropped comes back within minutes', (int) wp_cache_get( 'pncp_ban_' . md5( $ip ), 'pncp' ) > time() );
	wp_cache_set( 'pncp_ban_' . md5( $ip ), time() + 9999, 'pncp' );
	wp_cache_set( 'pncp_bans_kept', time() - 6 * MINUTE_IN_SECONDS, 'pncp' );
	PNCP_Log::keep_bans();
	t( 'bans: a longer one that still waits to be written is not shortened', (int) wp_cache_get( 'pncp_ban_' . md5( $ip ), 'pncp' ) > time() + 9000 );
	PNCP_Log::unban( $ip );
	remove_filter( 'pncp_defer_writes', $no, 99 );
	wp_using_ext_object_cache( false );
	PNCP_Defer::reset();
	PNCP_Log::reset_cache();
}

/* ---------- Attacks ---------- */
if ( ! PNCP_Attacks::ready() ) {
	PNCP_Attacks::install();
}
$_SERVER['REMOTE_ADDR']    = $ip;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/';
PNCP_Ip::reset();
$recorded = static function ( $run ) use ( $ip ) {
	prop( 'PNCP_Attacks', 'buffer', array() );
	prop( 'PNCP_Attacks', 'refused', null ); // The bans above were refusals of this process.
	$run();
	$p = new ReflectionProperty( 'PNCP_Attacks', 'buffer' );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$out = array_values( array_unique( array_column( $p->getValue(), 'category' ) ) );
	$p->setValue( null, array() );
	return $out;
};
$rest = static function ( $asked ) use ( $recorded ) {
	$vars                              = $GLOBALS['wp']->query_vars;
	$GLOBALS['wp']->query_vars         = array( 'rest_route' => $asked );
	$out                               = $recorded( static function () { rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/1' ) ); } );
	$GLOBALS['wp']->query_vars         = $vars;
	return $out;
};
wp_set_current_user( 0 );
t( 'N attacks: a post asked for with its author (?_embed) is not a search for usernames', array() === $rest( '/wp/v2/posts' ), wp_json_encode( $rest( '/wp/v2/posts' ) ) );
t( 'attacks: the users list asked for by the visitor is', array( 'user_enum' ) === $rest( '/wp/v2/users/1' ) && array( 'user_enum' ) === $rest( '/wp/v2/users' ) );

$missing = static function ( $uri, $referer ) use ( $recorded ) {
	$_SERVER['REQUEST_URI'] = $uri;
	unset( $_SERVER['HTTP_REFERER'] );
	if ( '' !== $referer ) {
		$_SERVER['HTTP_REFERER'] = $referer;
	}
	http_response_code( 404 );
	$out = $recorded( static function () { call( 'PNCP_Attacks', 'classify_request' ); } );
	http_response_code( 200 );
	return $out;
};
$own = home_url( '/a-page/' );
http_response_code( 200 );
http_response_code( 404 );
if ( 404 === http_response_code() ) {
	t( 'N attacks: a missing style of the theme, linked in the site\'s page, is a broken link', array() === $missing( '/wp-content/themes/shop/css/old.css', $own ), wp_json_encode( $missing( '/wp-content/themes/shop/css/old.css', $own ) ) );
	t( 'attacks: the same without a page of the site, or from another site, is a probe', array( 'plugin_probe' ) === $missing( '/wp-content/themes/shop/css/old.css', '' ) && array( 'plugin_probe' ) === $missing( '/wp-content/themes/shop/css/old.css', 'https://other.example/' ) );
	t( 'attacks: a missing PHP or text file of a plugin is a probe also with a referrer', array( 'plugin_probe' ) === $missing( '/wp-content/plugins/x/readme.txt', $own ) && array( 'plugin_probe' ) === $missing( '/wp-content/plugins/x/a.php', $own ) && array( 'plugin_probe' ) === $missing( '/wp-content/plugins/x/a.php/b.css', $own ) );
}
http_response_code( 200 );
unset( $_SERVER['HTTP_REFERER'] );
$_SERVER['REQUEST_URI'] = '/';

$hour = (int) ( floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS );
$one  = static function ( $category, $hits ) use ( $ip ) {
	return array( 'category' => $category, 'path' => '/t3143', 'ip' => $ip, 'detail' => '', 'hits' => $hits, 'blocked' => 0 );
};
call( 'PNCP_Attacks', 'write', array( $one( 'xmlrpc', 7000 ), $one( 'scanner', 900 ) ), $hour, time() );
update_option( PNCP_Attacks::GEN_OPTION, (int) get_option( PNCP_Attacks::GEN_OPTION, 0 ) + 1, false );
$all = array_sum( PNCP_Attacks::per_hour( 24 ) );
$x   = array_sum( PNCP_Attacks::per_hour( 24, 'xmlrpc' ) );
t( 'N attacks: the 24 hour chart of one kind counts that kind only', $x >= 7000 && $all >= $x + 900, "$x of $all" );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE path = %s', PNCP_Attacks::table(), '/t3143' ) );
update_option( PNCP_Attacks::GEN_OPTION, (int) get_option( PNCP_Attacks::GEN_OPTION, 0 ) + 1, false );
$_SERVER = $server;
PNCP_Ip::reset();

/* ---------- Traffic ---------- */
$tset = static function ( $s = array() ) use ( $set ) {
	$set( array_merge( array( 'traffic' => 1, 'traffic_wp' => 0, 'traffic_raw_days' => 3, 'traffic_ip_mode' => 'full' ), $s ) );
	PNCP_Traffic::reset();
};
$state_was = get_option( PNCP_Traffic::STATE, false );
$tset();
if ( ! PNCP_Traffic::ready() ) {
	PNCP_Traffic::install();
}
PNCP_Traffic::purge_all();
$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/* The cap on raw rows: figures that were counted stay. */
$day  = PNCP_Traffic::day_start( time() );
$base = max( $day, time() - 1200 );
$feed = static function ( $from, $to ) use ( $base, $chrome ) {
	for ( $i = $from; $i < $to; $i++ ) {
		PNCP_Traffic::ingest(
			array(
				'ts'     => min( time(), $base + $i ),
				'ip'     => '203.0.113.' . ( 1 + $i % 40 ),
				'status' => 0 === $i % 10 ? 404 : 200,
				'path'   => 0 === $i % 10 ? '/gone' : '/p' . ( $i % 5 ),
				'ua'     => $chrome,
				'bytes'  => 100,
				'rt_ms'  => 50,
			),
			'bunny'
		);
	}
	PNCP_Traffic::flush();
};
$figures = static function () use ( $day ) {
	global $wpdb;
	$out = array( 'hour' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(hits) FROM %i WHERE src = %s', PNCP_Traffic::table( 'hour' ), 'bunny' ) ) );
	foreach ( PNCP_Traffic::DIMENSIONS as $dim ) {
		$out[ $dim ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(hits) FROM %i WHERE src = %s AND dim = %s', PNCP_Traffic::table( 'day' ), 'bunny', $dim ) );
	}
	$row          = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE src = %s AND dim = %s AND label = %s', PNCP_Traffic::table( 'day' ), 'bunny', 'path', '/p1' ), ARRAY_A );
	$out['p1']    = $row ? array( (int) $row['hits'], (int) $row['bytes'], (int) $row['rt_n'], (int) $row['rt_sum'] ) : null;
	$out['ips']   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE src = %s AND dim = %s', PNCP_Traffic::table( 'day' ), 'bunny', 'ip' ) );
	$out['gone']  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(hits) FROM %i WHERE src = %s AND path = %s', PNCP_Traffic::table( 'err' ), 'bunny', '/gone' ) );
	$out['s404']  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(s404) FROM %i WHERE src = %s AND dim = %s', PNCP_Traffic::table( 'day' ), 'bunny', 'country' ) );
	return $out;
};
$want = static function ( $n ) {
	return array_merge(
		array_fill_keys( array_merge( array( 'hour' ), PNCP_Traffic::DIMENSIONS ), $n ),
		array( 'p1' => array( $n / 5, $n / 5 * 100, $n / 5, $n / 5 * 50 ), 'ips' => 40, 'gone' => $n / 10, 's404' => $n / 10 )
	);
};
$cap  = static function () { return 100; };
$left = static function () {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', PNCP_Traffic::table( 'raw' ) ) );
};
$feed( 0, 300 );
PNCP_Traffic::rollup();
t( 'cap: 300 requests counted', $want( 300 ) === $figures(), wp_json_encode( $figures() ) );
add_filter( 'pncp_traffic_max_raw_rows', $cap );
PNCP_Traffic::cleanup();
t( 'cap: the oldest single requests go', 100 === $left() );
t( 'cap: the figures are still 300', $want( 300 ) === $figures() );
$feed( 300, 400 );
PNCP_Traffic::rollup();
t( 'N cap: 100 more requests make 400, not what is left', $want( 400 ) === $figures(), wp_json_encode( $figures() ) );
PNCP_Traffic::rollup_day( $day );
PNCP_Traffic::rollup_day( $day );
t( 'N cap: counting the day again never adds twice', $want( 400 ) === $figures(), wp_json_encode( $figures() ) );
PNCP_Traffic::cleanup();
PNCP_Traffic::cleanup();
$feed( 400, 500 );
PNCP_Traffic::rollup();
t( 'N cap: … also after a second and third cleanup', $want( 500 ) === $figures(), wp_json_encode( $figures() ) );
// Rows the cap deletes before they were counted.
$feed( 500, 700 );
PNCP_Traffic::cleanup();
PNCP_Traffic::rollup();
t( 'N cap: requests deleted before they were counted are counted', 100 === $left() && $want( 700 ) === $figures(), wp_json_encode( $figures() ) );
$few = static function () { return 10; };
add_filter( 'pncp_traffic_keys_per_day', $few );
PNCP_Traffic::rollup_day( $day );
$f = $figures();
t( 'N cap: with few keys kept, the rest is in "other" and the day adds up', 700 === $f['ip'] && 700 === $f['path'] && $f['ips'] <= 16, wp_json_encode( $f ) );
remove_filter( 'pncp_traffic_keys_per_day', $few );
$over = PNCP_Traffic::overview( array( 'src' => 'bunny', 'from' => PNCP_Traffic::add_days( $day, -10 ), 'to' => time() ) );
t( 'N cap: the overview of 10 days shows the same', 700 === (int) $over['total'], wp_json_encode( array( $over['total'], $over['basis'] ) ) );
remove_filter( 'pncp_traffic_max_raw_rows', $cap );
PNCP_Traffic::purge_all();
$feed( 0, 50 );
PNCP_Traffic::rollup();
t( 'cap: deleting everything deletes what was kept too', 50 === $figures()['hour'], $figures()['hour'] );

/* Lines without a response time (Bunny): what the cap keeps of them is written as 0, not as an empty value. */
PNCP_Traffic::purge_all();
$empty = 0;
set_error_handler(
	static function ( $no, $message ) use ( &$empty ) {
		$empty += false !== strpos( $message, 'Passing null' ) ? 1 : 0;
		return false !== strpos( $message, 'Passing null' );
	}
);
for ( $i = 0; $i < 4; $i++ ) {
	PNCP_Traffic::ingest( array( 'ts' => $base + $i, 'ip' => '203.0.113.9', 'status' => 200, 'path' => '/untimed', 'ua' => $chrome, 'bytes' => 100 ), 'bunny' );
}
PNCP_Traffic::flush();
$one = static function () { return 1; };
add_filter( 'pncp_traffic_max_raw_rows', $one );
PNCP_Traffic::cleanup();
remove_filter( 'pncp_traffic_max_raw_rows', $one );
restore_error_handler();
$got = call( 'PNCP_Traffic', 'tally', 'bunny', $day, PNCP_Traffic::add_days( $day ) );
$nul = 0;
foreach ( $got['day'] as $r ) {
	$nul += null === $r['rt_sum'] ? 1 : 0;
}
t( 'N cap: requests without a response time are kept as 0, no empty value reaches the database', 1 === $left() && $got['day'] && 0 === $nul && 0 === $empty, "$nul empty, $empty warnings" );

/* The run's state: a mark stored meanwhile stays. */
PNCP_Traffic::purge_all();
$feed( 0, 5 );
$n     = 0;
$other = static function ( $q ) use ( &$n, $wpdb ) {
	// In the middle of the rollup another request (its own copy of the state) asks for the addresses to be masked.
	if ( 0 === $n && false !== strpos( $q, 'MIN(ts) AS a' ) ) {
		$n = 1;
		$s = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, PNCP_Traffic::STATE ) ) );
		$s['mask'] = array( 'id' => 0, 'days' => 0 );
		$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $s ) ), array( 'option_name' => PNCP_Traffic::STATE ) );
	}
	return $q;
};
add_filter( 'query', $other );
PNCP_Traffic::rollup();
remove_filter( 'query', $other );
wp_cache_delete( PNCP_Traffic::STATE, 'options' );
t( 'N run: "mask the stored addresses", chosen during a run, is not lost', 1 === $n && array() !== PNCP_Traffic::state()['mask'] );
PNCP_Traffic::mask_stored( microtime( true ) + 5 );
t( 'run: … and the next run masks them', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ip NOT LIKE %s', PNCP_Traffic::table( 'raw' ), '%.0' ) ) );

/* Cleanup from wp-admin when WP-Cron stopped. */
PNCP_Traffic::purge_all();
$feed( 0, 5 );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ts = %d', PNCP_Traffic::table( 'raw' ), time() - 20 * DAY_IN_SECONDS ) );
$clean = static function ( $ago ) {
	$s               = PNCP_Traffic::state();
	$s['cleaned_at'] = time() - $ago;
	PNCP_Traffic::save_state( $s );
	update_option( PNCP_Log::CLEANED_OPTION, 1, true );
	PNCP_Log::admin_maintenance();
};
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );
$clean( HOUR_IN_SECONDS );
t( 'cleanup: left to the scheduled run while it works', 5 === $left() );
$clean( 2 * DAY_IN_SECONDS );
t( 'N cleanup: requests past their days go from wp-admin when WP-Cron stopped', 0 === $left(), $left() );
wp_set_current_user( 0 );

/* The server log: lines of other sites. */
$tmp  = get_temp_dir() . 'pncp3143-' . wp_generate_password( 8, false );
wp_mkdir_p( $tmp );
$log  = $tmp . '/access.log';
$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$name = 'shop.example';
$home = static function ( $url ) use ( $host, $name ) { return str_replace( $host, $name, $url ); };
add_filter( 'home_url', $home );
add_filter( 'site_url', $home );
$line = static function ( $vhost, $from, $path ) use ( $chrome ) {
	return ( '' === $vhost ? '' : $vhost . ' ' ) . $from . ' - - [' . gmdate( 'd/M/Y:H:i:s' ) . ' +0000] "GET ' . $path . ' HTTP/1.1" 200 100 "-" "' . $chrome . "\"\n";
};
$read = static function ( $text, $append = false ) use ( $log, $tset ) {
	global $wpdb;
	if ( ! $append ) {
		PNCP_Traffic::purge_all();
		$s           = PNCP_Traffic::state();
		$s['server'] = array();
		PNCP_Traffic::save_state( $s );
	}
	file_put_contents( $log, $text, $append ? FILE_APPEND : 0 );
	$tset( array( 'traffic_log_path' => $log ) );
	$r = PNCP_Traffic_Log::run( microtime( true ) + 20 );
	PNCP_Traffic::flush();
	return array( $wpdb->get_col( $wpdb->prepare( 'SELECT path FROM %i WHERE src = %s ORDER BY id', PNCP_Traffic::table( 'raw' ), 'server' ) ), $r['error'] );
};
$got = $read( $line( 'shop.example:443', '203.0.113.1', '/a' ) . $line( 'other.example:443', '203.0.113.2', '/b' ) . $line( 'WWW.Shop.example', '203.0.113.3', '/c' ) . $line( 'sub.shop.example:80', '203.0.113.4', '/d' ) );
t( 'N shared log: only this site\'s lines are stored', array( array( '/a', '/c' ), '' ) === $got, wp_json_encode( $got ) );
$got = $read( $line( 'other.example:443', '203.0.113.2', '/e' ), true );
t( 'shared log: a quiet moment of this site is no error', '' === $got[1] );
$got = $read( $line( '', '203.0.113.1', '/a' ) . $line( '127.0.1.1:80', '203.0.113.2', '/b' ) . $line( '_', '203.0.113.3', '/c' ) . $line( 'localhost:80', '203.0.113.4', '/d' ) );
t( 'log: lines that name no site are stored as before', array( array( '/a', '/b', '/c', '/d' ), '' ) === $got, wp_json_encode( $got ) );
$got = $read( $line( 'other.example:443', '203.0.113.2', '/e' ) );
t( 'N a log of other sites only: nothing is stored, and the source says why', array( array(), 'other_sites' ) === $got && false !== strpos( PNCP_Traffic_Log::refusal_text( 'other_sites' ), 'shop.example' ), wp_json_encode( $got ) );
$test = PNCP_Traffic::test_log_path( $log );
t( 'N "Test this path" says so too, and shows no visitor of the other site', 'other_sites' === $test['code'] && null === $test['sample'], wp_json_encode( $test ) );
$other_dir = $tmp . '/shop.example.access.log';
$found     = static function ( $list ) use ( $tset ) {
	$tset();
	$f = static function () use ( $list ) { return $list; };
	add_filter( 'pncp_traffic_log_candidates', $f );
	add_filter( 'pre_option_' . 'pncp_bunny_config', '__return_empty_array' );
	$rec = PNCP_Traffic_Actions::recommended();
	remove_filter( 'pre_option_' . 'pncp_bunny_config', '__return_empty_array' );
	remove_filter( 'pncp_traffic_log_candidates', $f );
	return $rec;
};
t( 'N "Start collecting" does not choose a log of other sites', 'wp' === $found( array( $log ) )['source'] );
file_put_contents( $log, $line( '', '203.0.113.1', '/a' ) );
file_put_contents( $other_dir, $line( '', '203.0.113.1', '/a' ) );
$rec = $found( array( $log ) );
t( 'N a log that does not say whose the lines are: chosen, with a warning', 'server' === $rec['source'] && ! empty( $rec['note'] ), wp_json_encode( $rec ) );
$rec = $found( array( $other_dir ) );
t( 'the site\'s own log: no warning', 'server' === $rec['source'] && empty( $rec['note'] ) );
$list = PNCP_Traffic_Actions::log_candidates();
t( 'N the site\'s own log is tried before the server\'s common one', array_search( '/var/log/nginx/shop.example.access.log', $list, true ) < array_search( '/var/log/nginx/access.log', $list, true ) && array_search( '/var/log/apache2/shop.example-access.log', $list, true ) < array_search( '/var/log/apache2/access.log', $list, true ) );
remove_filter( 'home_url', $home );
remove_filter( 'site_url', $home );

/* The budget ends inside a rotated log. */
$many = static function ( $from, $to ) use ( $line ) {
	$out = '';
	for ( $i = $from; $i < $to; $i++ ) {
		$out .= $line( '', '203.0.113.1', '/r' . $i );
	}
	return $out;
};
$read( $many( 0, 10 ) );
file_put_contents( $log, $many( 10, 260 ), FILE_APPEND );
rename( $log, $log . '.1' );
$small = static function () { return 100; };
add_filter( 'pncp_traffic_log_lines', $small );
$got = $read( $many( 260, 270 ), true );
for ( $i = 0; $i < 4; $i++ ) {
	$got = $read( '', true );
}
remove_filter( 'pncp_traffic_log_lines', $small );
$paths = array_map( static function ( $i ) { return '/r' . $i; }, range( 0, 269 ) );
t( 'N rotated log: the rest of the old file is read over the next runs, then the new one, each line once', $paths === $got[0], count( $got[0] ) . ' rows' );
unlink( $log . '.1' );

/* The most rows a run stores. */
$cap = static function () { return 50; };
add_filter( 'pncp_traffic_max_rows_per_run', $cap );
$got = $read( $many( 0, 120 ) );
t( 'the most rows of one run are stored', 50 === count( $got[0] ) );
$read( '', true );
$got = $read( '', true );
t( 'N … and the lines past them in the next runs, each once', array_slice( $paths, 0, 120 ) === $got[0], count( $got[0] ) . ' rows' );
PNCP_Traffic::reset();
for ( $i = 0; $i < 50; $i++ ) {
	PNCP_Traffic::ingest( array( 'path' => '/x', 'ip' => '203.0.113.1' ), 'bunny' );
}
t( 'N one source at its limit does not shut the next one out', ! PNCP_Traffic::ingest( array( 'path' => '/x', 'ip' => '203.0.113.1' ), 'bunny' ) && PNCP_Traffic::ingest( array( 'path' => '/x', 'ip' => '203.0.113.1' ), 'server' ) );
remove_filter( 'pncp_traffic_max_rows_per_run', $cap );

/* The mail about a stopped source; the User-Agents. */
PNCP_Traffic::purge_all();
$mail = call(
	'PNCP_Traffic_Alerts',
	'email',
	'stopped',
	array(
		'from'    => time() - DAY_IN_SECONDS,
		'to'      => time(),
		'sources' => array( 'bunny' => array( 'last' => time() - DAY_IN_SECONDS, 'usual' => 90, 'error' => 'api_error', 'message' => 'HTTP 401 from the log API' ) ),
	)
);
t( 'N the mail about a stopped source gives the reason', false !== strpos( $mail['body'], 'HTTP 401 from the log API' ), $mail['body'] );
t( 'N a CUBOT phone is a person\'s browser', 'browser' === PNCP_Traffic_Ua::classify( 'Mozilla/5.0 (Linux; Android 11; CUBOT NOTE 20) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36' )['family'] );
t( 'other bots with a browser\'s name are not', 'browser' !== PNCP_Traffic_Ua::classify( 'Mozilla/5.0 (Linux; Android 11) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 (compatible; somebot/1.0)' )['family'] && 'browser' !== PNCP_Traffic_Ua::classify( 'Mozilla/5.0 (compatible; Some Bot) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36' )['family'] );

/* WP-CLI next to a scheduled run. */
$cli = (string) getenv( 'WP_CLI' );
if ( '' !== $cli ) {
	$tset();
	$run = static function () use ( $cli ) {
		$out = array();
		exec( $cli . ' scrapelock traffic run 2>&1', $out );
		return implode( "\n", $out );
	};
	PNCP_Log::cache_delete( 'pncp_traffic_lock' );
	PNCP_Log::cache_add( 'pncp_traffic_lock', time(), 600 );
	$out = $run();
	t( 'N wp scrapelock traffic run: not next to a run that is working', false !== strpos( $out, 'running already' ) && false === strpos( $out, 'The traffic job ran' ), $out );
	PNCP_Log::cache_delete( 'pncp_traffic_lock' );
	PNCP_Log::cache_add( 'pncp_traffic_lock', time() - 300, 600 );
	$out = $run();
	t( 'wp scrapelock traffic run: a lock left behind does not stop it', false !== strpos( $out, 'The traffic job ran' ), $out );
} else {
	echo "SKIP wp scrapelock traffic run (WP_CLI is not set)\n";
}

PNCP_Traffic::purge_all();
foreach ( (array) glob( $tmp . '/*' ) as $file ) {
	unlink( $file );
}
rmdir( $tmp );
false === $state_was ? delete_option( PNCP_Traffic::STATE ) : update_option( PNCP_Traffic::STATE, $state_was, false );
update_option( PNCP_OPTION, $before );
PNCP_Options::flush();

/* The part with APCu. */
ob_end_flush();
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' apcu', $code );
$fails += $code ? 1 : 0;
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
