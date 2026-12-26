<?php
/**
 * ScrapeLock 3.14.3 — visitor IP, bots, pre-cache check, server rules (group "bots-precheck"), in a real WordPress.
 * Each check fails on 3.14.2 unless its name starts with "same:" (what must not change).
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:PORT php t_3143_bots_precheck.php
 *
 * Only on a test WordPress; settings, options and wp-config.php are put back at the end.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = getenv( 'BASE' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
require_once PNCP_DIR . 'includes/class-pncp-precheck-runtime.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
function call( $class, $method, ...$args ) {
	if ( ! method_exists( $class, $method ) ) {
		return null;
	}
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}

$server  = $_SERVER;
$options = array( PNCP_OPTION, 'pncp_webbotauth', 'pncp_webbotauth_keys', PNCP_Precheck::STATUS, PNCP_Precheck::BLOCK_HASH, PNCP_Precheck::REDIS_OPTION, 'cron' );
$before  = array();
foreach ( $options as $name ) {
	$before[ $name ] = get_option( $name, null );
}
$config_file = PNCP_Precheck::config_path();
$config_text = (string) file_get_contents( $config_file );
$tmp         = get_temp_dir() . 'pncp3143bp-' . wp_generate_password( 8, false );
wp_mkdir_p( $tmp );
$procs = array();

register_shutdown_function(
	static function () use ( $before, $config_file, $config_text, $tmp, &$procs ) {
		foreach ( $procs as $proc ) {
			proc_terminate( $proc, 9 );
			proc_close( $proc );
		}
		file_put_contents( $config_file, $config_text );
		remove_all_filters( 'pncp_precheck_redis' );
		foreach ( $before as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $tmp );
	}
);

$defaults = array_merge(
	PNCP_Options::defaults(),
	array(
		'enabled'                 => 1,
		'monitor_mode'            => 0,
		'monitor_until'           => 0,
		'require_browser_headers' => 0,
		'human_check'             => 0,
		'precheck'                => 0,
	)
);
$set      = static function ( $s ) use ( $defaults ) {
	update_option( PNCP_OPTION, array_merge( $defaults, $s ) );
	PNCP_Options::flush();
	PNCP_Ip::reset();
};
$request  = static function ( $vars ) use ( $server ) {
	$_SERVER = array_merge( $server, array( 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SERVER_ADDR' => '10.0.0.5', 'REMOTE_ADDR' => '203.0.113.9' ), $vars );
	PNCP_Ip::reset();
	PNCP_Geo::reset();
	PNCP_Webbotauth::reset();
};
// Official lists for the test, without downloads: a filter where the plugin has one, else its own memory.
$lists = static function ( $values ) {
	$p = new ReflectionProperty( 'PNCP_Ip', 'lists' );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$p->setValue( null, array_merge( (array) $p->getValue(), $values ) );
};
$CF     = '173.245.48.10'; // A Cloudflare edge (published range).
$CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

/* ---------- 1. CF-Connecting-IP and trusted proxies ---------- */
$set( array( 'ip_header' => 'remote_addr', 'trust_cloudflare' => 1, 'trusted_proxies' => '198.51.100.20' ) );
$cf_list = PNCP_Ip::in_any( $CF, PNCP_Ip::list_of( 'cloudflare' ) );
t( 'same: the test has a Cloudflare list', $cf_list );
$seen = static function ( $vars ) use ( $request ) {
	$request( $vars );
	$ip = PNCP_Ip::client_ip();
	$c  = PNCP_Precheck::config();
	$ok = true;
	$pc = PNCP_Precheck_Runtime::client_ip( $c, $ok );
	return array( $ip, PNCP_Ip::reliable(), $pc, $ok );
};
$r = $seen( array( 'REMOTE_ADDR' => '198.51.100.20', 'HTTP_CF_CONNECTING_IP' => '192.0.2.44', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
t( '1 a trusted proxy whose client is not Cloudflare: CF-Connecting-IP is not the visitor', '198.51.100.20' === $r[0] && '198.51.100.20' === $r[2], wp_json_encode( $r ) );
$r = $seen( array( 'REMOTE_ADDR' => '198.51.100.20', 'HTTP_CF_CONNECTING_IP' => '192.0.2.44' ) );
t( '1 without X-Forwarded-For the address counts but is unreliable', array( '192.0.2.44', false, '192.0.2.44', false ) === $r, wp_json_encode( $r ) );
$r = $seen( array( 'REMOTE_ADDR' => '198.51.100.20', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9, ' . $CF ) );
t( 'same: Cloudflare, then the trusted proxy: the visitor, reliable', array( '203.0.113.9', true, '203.0.113.9', true ) === $r, wp_json_encode( $r ) );
$r = $seen( array( 'REMOTE_ADDR' => $CF, 'HTTP_CF_CONNECTING_IP' => '203.0.113.9' ) );
t( 'same: Cloudflare itself: the visitor, reliable', array( '203.0.113.9', true, '203.0.113.9', true ) === $r, wp_json_encode( $r ) );

/* ---------- 1b. 100.64.0.0/10 and SERVER_ADDR ---------- */
$set( array( 'ip_header' => 'remote_addr' ) );
$request( array( 'REMOTE_ADDR' => '100.64.3.4', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
$c = PNCP_Precheck::config();
t( '1b a load balancer on 100.64.0.0/10 stands in for its visitors', PNCP_Ip::untrusted_proxy_peer() && PNCP_Precheck_Runtime::untrusted_proxy_peer( '100.64.3.4', $c ) );
$request( array( 'REMOTE_ADDR' => '::ffff:198.51.100.30', 'SERVER_ADDR' => '::ffff:198.51.100.30' ) );
t( '1b SERVER_ADDR as ::ffff:… is the server', PNCP_Ip::is_local( PNCP_Ip::client_ip() ) && PNCP_Precheck_Runtime::is_local( '198.51.100.30' ) );

/* ---------- 2. ?sitemap= (over HTTP) ---------- */
$get = static function ( $path, $headers = array() ) use ( $base ) {
	// Not wp_remote_get(): the site signs its own requests, and lets them through.
	$rows = array();
	foreach ( $headers as $name => $value ) {
		$rows[] = "$name: $value";
	}
	$ctx  = stream_context_create( array( 'http' => array( 'header' => $rows, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30 ) ) );
	$body = (string) file_get_contents( $base . $path, false, $ctx );
	$out  = array( 0, $body, '' );
	foreach ( $http_response_header as $row ) {
		if ( preg_match( '#^HTTP/\S+ (\d+)#', $row, $m ) ) {
			$out[0] = (int) $m[1];
		} elseif ( 0 === stripos( $row, 'Location:' ) ) {
			$out[2] = trim( substr( $row, 9 ) );
		}
	}
	return $out;
};
$_SERVER = $server;
$set( array( 'rate_limit_sitemap' => 50, 'require_browser_headers' => 1, 'block_user_enum' => 1 ) );
$plain = array( 'X-Test-IP' => '198.18.0.' . wp_rand( 1, 250 ), 'User-Agent' => 'plain-client/1.0' );
$r     = $get( '/', $plain );
t( 'same: a client without browser headers is refused on a page', 403 === $r[0], (string) $r[0] );
foreach ( array( '/?sitemap=', '/?sitemap=0' ) as $path ) {
	$r = $get( $path, $plain );
	t( "2 $path is the page itself: checked as a page", 403 === $r[0], (string) $r[0] );
}
$r = $get( '/wp-sitemap.xml', $plain );
t( 'same: the sitemap is served', 200 === $r[0] && false !== strpos( $r[1], '<sitemapindex' ), (string) $r[0] );
$r = $get( '/?sitemap=index', $plain );
t( 'same: ?sitemap=index is served', in_array( $r[0], array( 200, 301 ), true ), (string) $r[0] );
$set( array( 'rate_limit_sitemap' => 50, 'block_user_enum' => 1 ) );
$login = array( 'X-Test-IP' => '198.18.1.' . wp_rand( 1, 250 ), 'User-Agent' => $CHROME, 'Accept-Language' => 'el' );
foreach ( array( '/?author=1&sitemap=', '/?author=1&sitemap=index', '/robots.txt?author=1', '/llms.txt?author=1' ) as $path ) {
	$r = $get( $path, $login );
	t( ( '/robots.txt?author=1' === $path ? 'same: ' : '2 ' ) . "$path does not lead to the author's address", false === strpos( $r[2] . $r[1], '/author/' ), $r[0] . ' ' . $r[2] );
}

/* ---------- 4. http through a CDN ---------- */
$set( array( 'ip_header' => 'cf_connecting_ip', 'trust_cloudflare' => 1, 'block_headless' => 1 ) );
$https = array( 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'REMOTE_ADDR' => $CF, 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_USER_AGENT' => $CHROME, 'HTTP_ACCEPT_LANGUAGE' => 'el' );
$fake  = static function ( $vars ) use ( $request, $CHROME ) {
	$request( $vars );
	$c = PNCP_Precheck::config();
	return array( PNCP_Bots::fake_browser( $CHROME ), PNCP_Precheck_Runtime::fake_browser( $CHROME, PNCP_Precheck_Runtime::https( $c ) ) );
};
t( 'same: https, no browser headers: a fake browser', array( 'fake_browser', 'fake_browser' ) === $fake( $https ) );
$r = $fake( $https + array( 'HTTP_X_FORWARDED_PROTO' => 'http' ) );
t( '4 the CDN says the visitor came over http: a person', array( '', '' ) === $r, wp_json_encode( $r ) );
$r = $fake( $https + array( 'HTTP_CF_VISITOR' => '{"scheme":"http"}' ) );
t( '4 the same with CF-Visitor', array( '', '' ) === $r, wp_json_encode( $r ) );
$r = $fake( array_merge( $https, array( 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'http' ) ) );
t( 'same: the header from the visitor itself does not count', array( 'fake_browser', 'fake_browser' ) === $r, wp_json_encode( $r ) );

/* ---------- 5. A real AI bot whose address cannot be read; the country of a proxy ---------- */
$set( array( 'ip_header' => 'remote_addr', 'allow_ai_search' => 1, 'verify_ai_bots' => 1, 'block_bots' => 1, 'countries_block' => 'GR' ) );
$oai  = array( 'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' );
$list = static function () use ( $lists ) {
	$lists( array( 'openai_search' => array( '192.0.2.0/28' ), 'duckduckgo' => array( '192.0.2.64/28' ) ) );
};
$check = static function ( $vars ) use ( $request, $list ) {
	$request( $vars );
	$list();
	$r = PNCP_Bots::check( 'page' );
	return null === $r ? 'passes' : $r['reason'];
};
$stale = PNCP_Ip::list_stale( 'openai_search' );
if ( $stale ) {
	echo "SKIP 5 the AI bot: no fresh list on this site\n";
} else {
	t( '5 behind an unknown proxy an allowed AI bot is not refused as fake', 'passes' === $check( $oai + array( 'REMOTE_ADDR' => '10.0.0.7', 'HTTP_X_FORWARDED_FOR' => '192.0.2.5' ) ) );
	t( 'same: from a readable address off the list it is', 'fake_ai_bot' === $check( $oai + array( 'REMOTE_ADDR' => '203.0.113.60' ) ) );
}
$request( array( 'REMOTE_ADDR' => $CF, 'HTTP_CF_IPCOUNTRY' => 'GR' ) );
t( 'same: CF-IPCountry with "Trust Cloudflare addresses" on', 'GR' === PNCP_Geo::country( $CF ) );
$set( array( 'trust_cloudflare' => 0 ) );
$request( array( 'REMOTE_ADDR' => $CF, 'HTTP_CF_IPCOUNTRY' => 'GR' ) );
t( '5b CF-IPCountry with it off does not count', 'GR' !== PNCP_Geo::country( $CF ), PNCP_Geo::country( $CF ) );

/* ---------- 6, 9. The pre-cache check itself: a small web server that runs it with the request we give ---------- */
$free = static function () {
	$s = stream_socket_server( 'tcp://127.0.0.1:0' );
	$n = (int) substr( strrchr( stream_socket_get_name( $s, false ), ':' ), 1 );
	fclose( $s );
	return $n;
};
$job = $tmp . '/job.php';
file_put_contents(
	$job,
	'<?php
$job = json_decode( base64_decode( $_SERVER["HTTP_X_JOB"] ), true );
if ( ! empty( $job["apcu"] ) && ! function_exists( "apcu_enabled" ) ) { // An APCu made of a file, for load().
	$GLOBALS["apcu"] = $job["apcu"];
	function apcu_all() { return is_file( $GLOBALS["apcu"] ) ? unserialize( file_get_contents( $GLOBALS["apcu"] ) ) : array(); }
	function apcu_enabled() { return true; }
	function apcu_fetch( $k ) { $a = apcu_all(); return isset( $a[ $k ] ) ? $a[ $k ] : false; }
	function apcu_store( $k, $v ) { $a = apcu_all(); $a[ $k ] = $v; file_put_contents( $GLOBALS["apcu"], serialize( $a ) ); return true; }
	function apcu_add( $k, $v ) { $a = apcu_all(); return ! isset( $a[ $k ] ) && apcu_store( $k, $v ); }
	function apcu_delete( $k ) { $a = apcu_all(); foreach ( (array) $k as $n ) { unset( $a[ $n ] ); } file_put_contents( $GLOBALS["apcu"], serialize( $a ) ); return true; }
}
$_SERVER = $job["server"];
require $job["runtime"];
$c = PNCP_Precheck_Runtime::load( $job["dir"], $job["redis"] );
$v = null;
for ( $i = 0; null !== $c && $i < $job["times"]; $i++ ) { $v = PNCP_Precheck_Runtime::verdict( $c, time() ); }
echo json_encode( array( "loaded" => null !== $c, "limit" => null !== $c ? $c["limit"] : null, "verdict" => null === $v ? "passes" : $v[1] ) );
'
);
$port    = $free();
$null    = array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) );
$procs[] = proc_open( array( PHP_BINARY, '-S', '127.0.0.1:' . $port, $job ), $null, $pipes );
usleep( 700000 );
$dir = $tmp . '/uploads/scrapelock/precheck-x';
wp_mkdir_p( $dir );
$write = static function ( $changes = array() ) use ( $dir, $list ) {
	$list();
	file_put_contents( $dir . '/crawlers.json', PNCP_Precheck::crawlers_json() );
	file_put_contents( $dir . '/config.json', wp_json_encode( array_merge( PNCP_Precheck::config(), $changes ) ) );
	clearstatcache();
};
$run = static function ( $vars, $times = 1, $extra = array() ) use ( $port, $dir ) {
	$data = array_merge(
		array(
			'server'  => array_merge( array( 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/a-page/', 'REMOTE_ADDR' => '203.0.113.9', 'SERVER_ADDR' => '10.0.0.5' ), $vars ),
			'runtime' => PNCP_DIR . 'includes/class-pncp-precheck-runtime.php',
			'dir'     => $dir,
			'redis'   => array(),
			'times'   => $times,
		),
		$extra
	);
	$body = wp_remote_retrieve_body( wp_remote_get( 'http://127.0.0.1:' . $port . '/', array( 'timeout' => 30, 'headers' => array( 'X-Job' => base64_encode( wp_json_encode( $data ) ) ) ) ) );
	$out  = json_decode( $body, true );
	return is_array( $out ) ? $out : array( 'loaded' => null, 'limit' => null, 'verdict' => 'error: ' . substr( wp_strip_all_tags( $body ), 0, 200 ) );
};
$_SERVER = $server;
$set( array( 'allow_ai_search' => 1, 'verify_ai_bots' => 1, 'block_bots' => 1, 'rate_limit' => 5, 'ban_strikes' => 1, 'block_headless' => 1, 'countries_block' => '' ) );
$list();
$write();
$r = $run( array( 'HTTP_USER_AGENT' => 'plain-client/1.0', 'REMOTE_ADDR' => '203.0.113.70' ), 12 );
t( 'same: an ordinary client over the limit is refused', in_array( $r['verdict'], array( 'rate_page', 'banned' ), true ), $r['verdict'] );
$r = $run( $oai + array( 'REMOTE_ADDR' => '192.0.2.5' ), 12 );
t( '9 an allowed AI bot on its official address is not limited before the cache', 'passes' === $r['verdict'], $r['verdict'] );
$r = $run( array( 'HTTP_USER_AGENT' => 'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)', 'REMOTE_ADDR' => '192.0.2.70' ), 12 );
t( '9 nor DuckDuckBot', 'passes' === $r['verdict'], $r['verdict'] );
$r = $run( $oai + array( 'REMOTE_ADDR' => '203.0.113.71' ), 12 );
t( 'same: the same name from another address is limited', in_array( $r['verdict'], array( 'rate_page', 'banned' ), true ), $r['verdict'] );

// 6. Signed AI agents.
$agent = array( 'HTTPS' => 'on', 'HTTP_USER_AGENT' => $CHROME, 'HTTP_SIGNATURE' => 'sig1=:AAAA:', 'HTTP_SIGNATURE_INPUT' => 'sig1=("@authority")', 'HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com"' );
$wba   = static function ( $policy ) use ( $write ) {
	update_option( 'pncp_webbotauth', array( 'enabled' => 1, 'policy' => $policy, 'agents' => array( 'chatgpt.com' ), 'custom' => array() ) );
	$write();
};
$wba( 'allow' );
$r = $run( $agent + array( 'REMOTE_ADDR' => '203.0.113.72' ) );
t( '6 "Allow": a signed agent without browser headers goes on to WordPress', 'passes' === $r['verdict'], $r['verdict'] );
$r = $run( array_merge( $agent, array( 'REMOTE_ADDR' => '203.0.113.73', 'HTTP_SIGNATURE_AGENT' => 'sig1="https://other.example"' ) ) );
t( 'same: an agent that is not turned on is checked as before', 'fake_browser' === $r['verdict'], $r['verdict'] );
$r = $run( $agent + array( 'REMOTE_ADDR' => '203.0.113.74' ), 12 );
t( '6 the page limit still applies to a signed agent', in_array( $r['verdict'], array( 'rate_page', 'banned' ), true ), $r['verdict'] );
$wba( 'block' );
$r = $run( array_merge( $agent, array( 'REMOTE_ADDR' => '203.0.113.75', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_CH_UA' => '"Chromium";v="130"', 'HTTP_SIGNATURE_AGENT' => 'sig1="https://chatgpt.com"' ) ) );
t( '6 "Block it" applies before the page cache', 'signed_agent' === $r['verdict'], $r['verdict'] );
delete_option( 'pncp_webbotauth' );
$old = array( 'chatgpt.com' => array( 'keys' => array( 'k' => array( 'x' => PNCP_Webbotauth::b64url( str_repeat( 'a', 32 ) ) ) ), 'fetched' => time() - 8 * DAY_IN_SECONDS ) );
$on  = array( 'enabled' => 1, 'policy' => 'allow', 'agents' => array( 'chatgpt.com' ), 'custom' => array() );
update_option( 'pncp_webbotauth_keys', $old );
t( '6b keys not fetched again for a week no longer count', array() === PNCP_Webbotauth::stored_keys( $on ) );
$old['chatgpt.com']['fetched'] = time() - DAY_IN_SECONDS;
update_option( 'pncp_webbotauth_keys', $old );
t( 'same: yesterday\'s keys count', array( 'chatgpt.com' ) === array_keys( PNCP_Webbotauth::stored_keys( $on ) ) );
$home = static function () {
	return 'https://www.example.com';
};
add_filter( 'pre_option_home', $home );
t( '6c the site\'s name with and without www.', ! array_diff( array( 'example.com', 'www.example.com' ), PNCP_Webbotauth::site_authorities() ), wp_json_encode( PNCP_Webbotauth::site_authorities() ) );
remove_filter( 'pre_option_home', $home );

// 9b. A REST prefix of its own.
$prefix = static function () {
	return 'data-api';
};
add_filter( 'rest_url_prefix', $prefix );
$write( array( 'empty_ua' => true ) );
remove_filter( 'rest_url_prefix', $prefix );
$r = $run( array( 'REQUEST_URI' => '/data-api/shop/v1/callback', 'REMOTE_ADDR' => '203.0.113.76' ) );
t( '9b the REST API under another prefix is left to WordPress', 'passes' === $r['verdict'], $r['verdict'] );
$r = $run( array( 'REQUEST_URI' => '/data-apis/', 'REMOTE_ADDR' => '203.0.113.76' ) );
t( 'same: a page whose address only starts like it is not', 'empty_ua' === $r['verdict'], $r['verdict'] );

/* ---------- 10. An APCu that the PHP processes do not share ---------- */
$apcu = $tmp . '/apcu';
if ( function_exists( 'apcu_enabled' ) ) {
	echo "SKIP 10 this PHP has a real APCu\n";
} else {
	$write( array( 'limit' => 5 ) );
	$run( array(), 0, array( 'apcu' => $apcu ) );
	$write( array( 'limit' => 777 ) );
	$r = $run( array(), 0, array( 'apcu' => $apcu ) );
	t( '10 not shared: the new configuration counts at once', 777 === $r['limit'], wp_json_encode( $r ) );
	unlink( $apcu );
	$write( array( 'limit' => 5, 'apcu_sapis' => array( 'cli-server' ) ) );
	$run( array(), 0, array( 'apcu' => $apcu ) );
	$write( array( 'limit' => 777, 'apcu_sapis' => array( 'cli-server' ) ) );
	$r = $run( array(), 0, array( 'apcu' => $apcu ) );
	t( 'same: shared: the copy WordPress pushed is used without reading the file', 5 === $r['limit'], wp_json_encode( $r ) );
	unlink( $apcu );
}

/* ---------- 7. Turned off while its lines stay ---------- */
$have_redis = class_exists( 'Redis' ) && '' !== trim( (string) shell_exec( 'command -v redis-server' ) );
if ( ! $have_redis ) {
	echo "SKIP 7 no Redis here\n";
} else {
	$rport   = $free();
	$procs[] = proc_open( array( trim( (string) shell_exec( 'command -v redis-server' ) ), '--port', (string) $rport, '--save', '', '--appendonly', 'no', '--dir', $tmp ), $null, $pipes );
	usleep( 700000 );
	$conn = array( 'host' => '127.0.0.1', 'port' => $rport );
	$bot  = array( 'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; GPTBot/1.2)', 'REMOTE_ADDR' => '203.0.113.80' );
	$write();
	$r = $run( $bot, 1, array( 'redis' => $conn ) );
	t( 'same: on, with Redis: a listed bot is refused', 'bot_ua' === $r['verdict'], $r['verdict'] );

	// The folder goes, the copy in Redis is older than CFG_FRESH.
	$redis = new Redis();
	$redis->connect( '127.0.0.1', $rport );
	$key = static function ( $name ) use ( $dir, $conn ) {
		return PNCP_Precheck_Runtime::mem_key( array( 'dir' => $dir, 'redis' => $conn ), 'redis', $name );
	};
	$redis->set( $key( 'cfgt' ), (string) ( time() - 90000 ) );
	$redis->del( $key( 'cfgchk' ) );
	rename( $dir, $dir . '-away' );
	$r = $run( $bot, 1, array( 'redis' => $conn ) );
	t( '7 the data folder is gone: the copy in Redis no longer counts', false === $r['loaded'] && 'passes' === $r['verdict'], wp_json_encode( $r ) );
	rename( $dir . '-away', $dir );

	// remove() itself, with lines that stay in wp-config.php.
	$filter = static function () use ( $conn ) {
		return $conn;
	};
	add_filter( 'pncp_precheck_redis', $filter );
	$real = PNCP_Precheck::dir();
	$key2 = PNCP_Precheck_Runtime::mem_key( array( 'dir' => $real, 'redis' => $conn ), 'redis', 'cfg' );
	$set( array( 'precheck' => 1 ) );
	PNCP_Precheck::sync();
	PNCP_Precheck::push_config();
	$there = (bool) $redis->exists( $key2 );
	$set( array( 'precheck' => 0 ) );
	PNCP_Precheck::sync();
	t( '7 turning it off deletes the copy in Redis', $there && ! $redis->exists( $key2 ), wp_json_encode( array( $there, (bool) $redis->exists( $key2 ) ) ) );
	remove_filter( 'pncp_precheck_redis', $filter );

	// The breaker's state through a connection with a serializer (an object cache's own).
	$plain_conn = new Redis();
	$plain_conn->connect( '127.0.0.1', $rport );
	$cache_conn = new Redis();
	$cache_conn->connect( '127.0.0.1', $rport );
	$cache_conn->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_JSON );
	PNCP_Breaker::forget();
	PNCP_Breaker::use_redis( $plain_conn );
	call( 'PNCP_Breaker', 'set', 'names', array( 'x3143' ) );
	PNCP_Breaker::use_redis( $cache_conn );
	$got = call( 'PNCP_Breaker', 'get', 'names' );
	call( 'PNCP_Breaker', 'delete', 'names' );
	t( '7b the circuit breaker reads its state through an object cache\'s connection', array( 'x3143' ) === $got && Redis::SERIALIZER_JSON === $cache_conn->getOption( Redis::OPT_SERIALIZER ), wp_json_encode( $got ) );
	PNCP_Breaker::forget();
}

/* ---------- 8. wp-config.php ---------- */
$place = static function ( $text ) use ( $config_file ) {
	file_put_contents( $config_file, $text );
	$status = call( 'PNCP_Precheck', 'add_to_config' );
	return array( $status, (string) file_get_contents( $config_file ) );
};
if ( ! defined( 'WP_ADMIN' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	set_current_screen( 'dashboard' );
}
$rest = substr( $config_text, 6 );
foreach ( array(
	'a blank line between comments'  => "<?php\n// a\n\n// b\ndeclare(strict_types=1);\n",
	'an indented comment'            => "<?php\n# a\n\t# b\nDeclare( strict_types = 1 );\n",
	'after a closing tag'            => "<?php\n/* a */ ?><?php\nnamespace Site;\n",
) as $name => $head ) {
	$r = $place( $head . "\$x = 1;\n" );
	t( "8 declare / namespace, $name: wp-config.php is left alone", 'not_writable' === $r[0] && $head . "\$x = 1;\n" === $r[1], $r[0] );
}
$broken = "<?php\n" . PNCP_Precheck::BEGIN . "\nif ( true ) {\n\$x = 1;\n";
$r      = $place( $broken );
t( '8 a file with half of the old lines is left alone', 'not_writable' === $r[0] && $broken === $r[1], $r[0] );
$r = $place( $config_text );
t( 'same: an ordinary wp-config.php gets the lines', 'ok' === $r[0] && false !== strpos( $r[1], PNCP_Precheck::block() ), $r[0] );
call( 'PNCP_Precheck', 'remove_from_config' );
t( 'same: and loses them again, byte for byte', PNCP_Precheck::without_block( $config_text ) === (string) file_get_contents( $config_file ) );
$limit = ini_set( 'pcre.backtrack_limit', '10' );
$jit   = ini_set( 'pcre.jit', '0' );
$text  = "<?php\n" . PNCP_Precheck::BEGIN . "\n" . str_repeat( "// x\n", 500 ) . PNCP_Precheck::END . "\n\$x = 1;\n";
$out   = PNCP_Precheck::without_block( $text );
ini_set( 'pcre.backtrack_limit', $limit );
ini_set( 'pcre.jit', $jit );
t( '8 a PCRE limit never gives an empty file', $text === $out, strlen( $out ) . ' bytes' );
file_put_contents( $config_file, $config_text );

/* ---------- 11, 12. Bans of the pre-cache check: reputation, fail2ban ---------- */
$_SERVER = $server;
$set( array( 'reputation' => 1, 'ban_minutes' => 60 ) );
$request( array() );
$ip = '198.51.100.' . wp_rand( 60, 250 );
PNCP_Reputation::forget( $ip );
PNCP_Log::import_ban( $ip, time() + 600, 'rate_page', time() - 60 );
$rec = PNCP_Reputation::get( $ip );
t( '11 a block made before the cache lowers the reputation', ! empty( $rec['ban'] ), wp_json_encode( $rec ) );
t( 'same: and shows under the blocked IPs', (bool) PNCP_Log::is_banned( $ip ) );
PNCP_Log::unban( $ip );
preg_match( '/^failregex = (.+)$/m', PNCP_Fail2ban::filter_conf(), $m );
$regex = '~' . str_replace( '<HOST>', '(?P<host>[0-9a-f.:]+)', $m[1] ) . '~';
$line  = PNCP_Fail2ban::line( '203.0.113.5', 60, 'rate_page' );
foreach ( array( ' web1 scrapelock[812]: ', 'web1.example.com scrapelock[812]: ', ' scrapelock[812]: ' ) as $prefix ) {
	t( "same: fail2ban finds ScrapeLock's own line ($prefix)", 1 === preg_match( $regex, $prefix . $line, $m2 ) && '203.0.113.5' === $m2['host'] );
}
t( '12 but not the same words in another program\'s line', 0 === preg_match( $regex, ' web1 sshd[99]: Invalid user scrapelock[1]: ' . $line . ' from 192.0.2.1 port 4000' ) );

/* ---------- 13, 14. Server rules ---------- */
$set( array( 'block_bots' => 1, 'block_empty_ua' => 1, 'block_headless' => 1, 'private_paths' => "/price list.xml\n", 'allow_list' => "=Mozilla/5.0 Chrome/120.0.0.0 Monitor\n", 'allow_ips' => "198.51.100.0/24\n203.0.113.200" ) );
add_filter( 'pncp_payment_webhooks_active', '__return_true' );
$apache = PNCP_Rules::apache();
// Apache's second pass after WordPress's rewrite: REQUEST_URI is /index.php, the request line is as sent.
$refused = static function ( $line, $uri, $vars ) use ( &$apache ) {
	$vars += array( 'REQUEST_URI' => $uri, 'THE_REQUEST' => $line, 'QUERY_STRING' => '', 'HTTP_USER_AGENT' => '', 'HTTPS' => 'off' );
	$ok    = true;
	$or    = false;
	foreach ( explode( "\n", $apache ) as $row ) {
		if ( preg_match( '/^RewriteCond %\{(?:(ENV|HTTP):)?([\w-]+)\} (!?)(\S+)(?: \[(.*)\])?$/', $row, $m ) ) {
			$value = '' !== $m[1] ? ( isset( $vars[ $m[1] . ':' . $m[2] ] ) ? $vars[ $m[1] . ':' . $m[2] ] : '' ) : ( isset( $vars[ $m[2] ] ) ? $vars[ $m[2] ] : '' );
			$hit   = '=' === $m[4][0] ? substr( $m[4], 1 ) === $value : 1 === preg_match( "\x01" . $m[4] . "\x01" . ( isset( $m[5] ) && false !== strpos( $m[5], 'NC' ) ? 'i' : '' ), $value );
			$ok    = $ok && ( '!' === $m[3] ? ! $hit : $hit );
		} elseif ( 0 === strpos( $row, 'RewriteCond' ) ) {
			$ok = false; // expr, REMOTE_ADDR with headers: not met here.
		} elseif ( 0 === strpos( $row, 'RewriteRule' ) ) {
			if ( $ok && 'RewriteRule .* - [F,L]' === $row ) {
				return true;
			}
			$ok = true;
		}
	}
	return false;
};
$gpt = array( 'HTTP_USER_AGENT' => 'GPTBot/1.2' );
t( 'same: Apache refuses a listed bot on a page', $refused( 'GET /a/ HTTP/1.1', '/index.php', $gpt ) );
t( 'same: also with an open name in the query', $refused( 'GET /a/?x=/robots.txt HTTP/1.1', '/index.php', $gpt ) );
foreach ( array( '/robots.txt', '/llms.txt?x=1', '/.well-known/tdmrep.json' ) as $path ) {
	t( "13 Apache, second pass: $path stays open for a listed bot", ! $refused( "GET $path HTTP/1.1", '/index.php', $gpt ) );
}
t( '13 Apache, second pass: a payment callback without a User-Agent', ! $refused( 'POST /wc-api/wc_viva/ HTTP/1.1', '/index.php', array() ) );
t( 'same: /wc-api/0 and /wc-api/ are pages', $refused( 'GET /p/wc-api/0/ HTTP/1.1', '/index.php', array() ) && $refused( 'GET /p/wc-api/?x HTTP/1.1', '/index.php', array() ) );
$chrome = array( 'HTTP_USER_AGENT' => $CHROME, 'HTTPS' => 'on' );
t( 'same: Apache refuses a fake Chrome over https', $refused( 'GET / HTTP/1.1', '/', $chrome ) );
t( '4 Apache: not when the visitor came to the CDN over http', ! $refused( 'GET / HTTP/1.1', '/', $chrome + array( 'HTTP:X-Forwarded-Proto' => 'http' ) ) );
t( 'same: X-Forwarded-Proto: https is https', $refused( 'GET / HTTP/1.1', '/', $chrome + array( 'HTTP:X-Forwarded-Proto' => 'https' ) ) );
$bad = array();
foreach ( explode( "\n", $apache ) as $row ) {
	if ( 0 === strpos( $row, 'RewriteRule ' ) && 4 !== count( preg_split( '/\s+/', $row ) ) && 3 !== count( preg_split( '/\s+/', $row ) ) ) {
		$bad[] = $row;
	}
}
t( '14 Apache: a private path with a space is one argument', ! $bad && preg_match( '/^RewriteRule (\S*price\S*) - \[F,L\]$/m', $apache, $m ) && 1 === preg_match( '#' . $m[1] . '#', 'price list.xml' ), implode( ' | ', $bad ) );
remove_filter( 'pncp_payment_webhooks_active', '__return_true' );
$nginx = static function ( $ua, $headers = array() ) {
	$r = PNCP_Rules::evaluate( array( 'ua' => $ua, 'path' => '/', 'https' => true, 'remote' => '203.0.113.9', 'headers' => $headers ) );
	return null === $r ? '' : $r['rule'];
};
t( 'same: Nginx refuses a fake Chrome over https', 'fake_browser' === $nginx( $CHROME ) && 'fake_browser' === $nginx( $CHROME, array( 'X-Forwarded-Proto' => 'https' ) ) );
t( '4 Nginx: not when the visitor came to the CDN over http', '' === $nginx( $CHROME, array( 'X-Forwarded-Proto' => 'http' ) ) );
t( '13b Nginx: an allowed whole User-Agent ("=name") passes', '' === $nginx( 'Mozilla/5.0 Chrome/120.0.0.0 Monitor' ) );
t( 'same: but not one that only ends like it', 'fake_browser' === $nginx( 'x Mozilla/5.0 Chrome/120.0.0.0 Monitor' ) );
$site = static function () {
	return 'https://example.com/shop';
};
add_filter( 'pre_option_home', $site );
$conf = PNCP_Rules::nginx_server();
remove_filter( 'pre_option_home', $site );
preg_match_all( '/try_files \$uri (\S*index\.php\S*);/', $conf, $m );
t( '13c Nginx: WordPress in a folder: every fallback goes to its index.php', $m[1] && array( '/shop/index.php?$args' ) === array_values( array_unique( $m[1] ) ), wp_json_encode( $m[1] ) );
$set( array( 'cdn_only' => 1, 'cdn_secret' => 'abcdefghij0123456789', 'trust_cloudflare' => 1, 'ip_header' => 'cf_connecting_ip', 'allow_ips' => "198.51.100.0/24\n203.0.113.200" ) );
if ( call( 'PNCP_Rules', 'cdn_only_rules', PNCP_Options::get() ) ) {
	t( '13d Apache "Only through the CDN": the always-allowed ranges too', false !== strpos( PNCP_Rules::apache(), "-R '198.51.100.0/24'" ) );
} else {
	echo "SKIP 13d the CDN rules are not written with these settings\n";
}

/* ---------- 15. A page whose address ends like a file; trap and DNS ---------- */
$post = get_posts( array( 'numberposts' => 1, 'post_type' => 'post' ) );
$request( array( 'REQUEST_URI' => '/my-account/orders/x.css' ) );
$had = isset( $GLOBALS['wp_actions']['wp'] ) ? $GLOBALS['wp_actions']['wp'] : null;
$GLOBALS['wp_actions']['wp'] = 1;
$GLOBALS['wp_query']         = new WP_Query( array( 'p' => $post[0]->ID ) );
t( '15 a page is a page, whatever its address ends with', ! PNCP_Bots::is_static_request() );
$GLOBALS['wp_query'] = new WP_Query();
t( 'same: a missing file is not a page', PNCP_Bots::is_static_request() );
if ( null === $had ) {
	unset( $GLOBALS['wp_actions']['wp'] );
}
$request( array() );
$_SERVER['HTTP_X_TEST_RDNS'] = '203.0.113.90'; // The harness: DNS did not answer.
$first                       = call( 'PNCP_Bots', 'trap_exempt_real', 'SeznamBot/4.0', '203.0.113.90' );
$_SERVER['HTTP_X_TEST_RDNS'] = 'c1.fulltext.seznam.example';
t( '15b a search engine is not banned by the trap because DNS did not answer', true === $first, var_export( $first, true ) );
t( 'same: a wrong name is a no', false === call( 'PNCP_Bots', 'trap_exempt_real', 'SeznamBot/4.0', '203.0.113.' . wp_rand( 91, 250 ) ) );

$_SERVER = $server;
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
