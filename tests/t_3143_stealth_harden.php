<?php
/**
 * ScrapeLock 3.14.3: Stealth, Vulnerable points, private URLs, Site Health, self-check. Every check marked * fails on 3.14.2;
 * the others say what must stay as it was.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8080 php t_3143_stealth_harden.php
 *
 * Only on a test WordPress: settings, .htaccess, the posts and the mu-plugin it makes go back or away at the end.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = getenv( 'BASE' );
if ( ! $wp_dir || ! $base ) {
	fwrite( STDERR, "WP_DIR and BASE are required\n" );
	exit( 2 );
}
$mu = $wp_dir . '/wp-content/mu-plugins/t3143sh.php';
file_put_contents(
	$mu,
	'<?php
add_action( "init", function () {
	register_post_type( "t3143item", array( "public" => true, "has_archive" => "t3143shop", "rewrite" => array( "slug" => "t3143shop/%t3143cat%" ), "supports" => array( "title", "editor" ), "taxonomies" => array( "t3143cat" ) ) );
	register_taxonomy( "t3143cat", "t3143item", array( "public" => true, "rewrite" => array( "slug" => "t3143shop-cat" ) ) );
	add_filter( "post_type_link", function ( $l ) { return str_replace( "%t3143cat%", "shoes", $l ); } );
	add_rewrite_rule( "^t3143\.xml$", "index.php?t3143_feed=1", "top" );
	add_rewrite_rule( "^t3143shop-cat/([^/]+)/([^/]+)/?$", "index.php?t3143cat=\$matches[1]&t3143item=\$matches[2]", "top" );
	add_filter( "query_vars", function ( $v ) { $v[] = "t3143_feed"; return $v; } );
} );
add_action( "template_redirect", function () { if ( get_query_var( "t3143_feed" ) ) { echo "FEED"; exit; } } );
'
);
register_shutdown_function(
	static function () use ( $mu ) {
		@unlink( $mu );
	}
);

define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';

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
function prop( $class, $name, $value ) {
	$p = new ReflectionProperty( $class, $name );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$p->setValue( null, $value );
}
$ask = static function ( $path, $post = null, $cookie = '' ) use ( $base ) {
	$ch = curl_init( $base . $path );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_PROXY          => '',
			CURLOPT_USERAGENT      => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36',
			CURLOPT_HTTPHEADER     => array( 'Accept: text/html', 'Accept-Language: el', 'Expect:' ),
			CURLOPT_COOKIE         => $cookie,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $post );
	}
	$body = (string) curl_exec( $ch );
	return array( (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), $body );
};
$before  = get_option( PNCP_OPTION );
$stealth = get_option( PNCP_Stealth::OPTION );
$harden  = get_option( PNCP_Hardening::OPTION );
$perma   = get_option( 'permalink_structure' );
$server  = $_SERVER;
$set     = static function ( $s ) {
	remove_all_actions( 'update_option_' . PNCP_OPTION );
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'block_bots' => 0, 'rate_limit' => 0, 'human_check' => 0 ), $s ) );
	PNCP_Options::flush();
};

/* ---------- Private URLs ---------- */
global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%year%/%monthnum%/%postname%/' );
$cat  = wp_insert_term( 't3143 news', 'category', array( 'slug' => 't3143-news' ) );
$cat  = is_wp_error( $cat ) ? (int) $cat->get_error_data() : (int) $cat['term_id'];
$made = array();
$add  = static function ( $args ) use ( &$made ) {
	$id     = wp_insert_post( array_merge( array( 'post_status' => 'publish', 'post_content' => 'BODY-3143', 'post_date' => '2024-04-05 10:00:00' ), $args ) );
	$made[] = $id;
	return $id;
};
$post  = $add( array( 'post_title' => 'T3143 open', 'post_name' => 't3143-open', 'post_category' => array( $cat ) ) );
$hide  = $add( array( 'post_title' => 'T3143 hidden', 'post_name' => 't3143-hidden', 'post_date' => '2023-04-05 10:00:00' ) );
$page  = $add( array( 'post_title' => 'Τιμές', 'post_name' => 'τιμές', 'post_type' => 'page' ) );
$item  = $add( array( 'post_title' => 'T3143 shoe', 'post_name' => 't3143-shoe', 'post_type' => 't3143item' ) );
wp_set_object_terms( $item, 'shoes', 't3143cat' );
flush_rewrite_rules( false );
$slug = get_post( $page )->post_name;

// Pattern => [ closed, open ]. A string "POST /…" is sent as a form (no redirect to the pretty address).
$cases = array(
	'/2024/'                   => array(
		array( '/2024/', '/2024', '/2024//', '/?year=2024', '/?m=2024', 'POST /?m=2024', '/2024/page/2/', '/index.php/2024/' ),
		array( '*/2024/04/t3143-open/', '*/2024/04/', '/2023/' ),
	),
	'/feed/'                   => array(
		array( '/feed/', '/feed', '/FEED/', '/?feed=feed', '*/?feed=rss2', '*/feed/rss2/', '/?feed=rss2&paged=1', '*/?feed=rss2&post_type=post', '*/?feed=rss2&cat=-1' ),
		array( '*/category/t3143-news/feed/', '*/2024/04/t3143-open/feed/', '*/comments/feed/', '/feed/atom/', '/' ),
	),
	'/t3143shop/'              => array(
		array( '/t3143shop/', '/T3143SHOP', '/?post_type=t3143item', '*/?post_type[]=t3143item' ),
		array( '*/t3143shop/shoes/t3143-shoe/', '/t3143shop-cat/shoes/' ),
	),
	'/t3143shop-cat/shoes/'    => array(
		array( '/t3143shop-cat/shoes/', '/?t3143cat=shoes' ),
		array( '*/t3143shop-cat/shoes/t3143-shoe/', '/t3143shop/' ),
	),
	'/page/1/'                 => array( array( '/page/1/' ), array( '/', '*/category/t3143-news/page/1/' ) ),
	'/?p=1'                    => array( array( '/?p=1', '/?p=01' ), array( "*/?p=$post" ) ),
	'/2023/04/t3143-hidden/'   => array(
		array( '/2023/04/t3143-hidden/', '/2023/04/T3143-HIDDEN', '/2023/04/t3143%2Dhidden/', "/?p=$hide", "*POST /?p=$hide", '/2023/04/t3143-hidden/feed/' ),
		array( '/2023/04/', "/?p=$post", '/2024/04/t3143-open/' ),
	),
	"/?p=$hide"                => array( array( "/?p=$hide", '*/2023/04/t3143-hidden/' ), array( '/2024/04/t3143-open/' ) ),
	'/category/t3143-news/'    => array( array( '/category/t3143-news/', "*POST /?cat=$cat", '/category/t3143-news/page/2/' ), array( '/2024/04/t3143-open/', '/feed/' ) ),
	'/' . $slug . '/'          => array( array( '*/' . $slug . '/', '*/τιμές/', "*POST /?page_id=$page" ), array( '/' ) ),
	'/τιμές/'                  => array( array( '/' . $slug . '/', '/ΤΙΜΈΣ/', "*POST /?page_id=$page" ), array( '/' ) ),
	'/t3143.xml'               => array( array( '/t3143.xml', '/T3143.XML', '/t3143.xml/', '/t3143%2Exml', '/?t3143_feed=1', '/?t3143_feed=yes', '/2024/?t3143_feed=1', '/?t3143_feed=1&cat=1' ), array( '/', '/feed/' ) ),
	'/t3143*.xml'              => array( array( '/t3143.xml', '/?t3143_feed=1' ), array( '/t3143shop/', '/' ) ),
);
foreach ( $cases as $pattern => $lists ) {
	// As the settings form saves it.
	$set( array( 'private_paths' => PNCP_Options::sanitize( array_merge( PNCP_Options::defaults(), array( 'private_paths' => $pattern ) ) )['private_paths'] ) );
	foreach ( $lists as $open => $urls ) {
		foreach ( $urls as $url ) {
			$new  = '*' === $url[0] ? '* ' : '';
			$url  = ltrim( $url, '*' );
			$form = 0 === strpos( $url, 'POST ' );
			$path = $form ? substr( $url, 5 ) : $url;
			$path = (string) preg_replace_callback( '/[^\x21-\x7e]/', static function ( $m ) { return rawurlencode( $m[0] ); }, $path );
			$r    = $ask( $path, $form ? 'x=1' : null );
			// A redirect to an address that is closed is closed too.
			if ( ! $open && in_array( $r[0], array( 301, 302 ), true ) ) {
				$ch = curl_init( $base . $path );
				curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36', CURLOPT_HTTPHEADER => array( 'Accept: text/html', 'Accept-Language: el' ) ) );
				$r = array( 0, (string) curl_exec( $ch ) );
				$r[0] = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			}
			t( "{$new}private $pattern: $url is " . ( $open ? 'open' : 'closed' ), $open ? 403 !== $r[0] && $r[0] < 500 : 403 === $r[0], (string) $r[0] );
		}
	}
}
// An editor's list in wp-admin.
$set( array( 'private_paths' => '/t3143shop/' ) );
$editor = wp_insert_user( array( 'user_login' => 't3143editor', 'user_pass' => wp_generate_password(), 'role' => 'editor', 'user_email' => 't3143@example.com' ) );
$exp    = time() + 600;
$tok    = WP_Session_Tokens::get_instance( $editor )->create( $exp );
$ck     = AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $editor, $exp, 'auth', $tok ) ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $editor, $exp, 'logged_in', $tok ) );
$r      = $ask( '/wp-admin/edit.php?post_type=t3143item', null, $ck );
t( '* private /t3143shop/: an editor still has the list in wp-admin', 200 === $r[0], (string) $r[0] );

/* ---------- Author archives ---------- */
wp_update_post( array( 'ID' => $post, 'post_author' => $editor ) );
$h           = PNCP_Hardening::state( true );
$h['points'] = array( 'author_archives' => time() );
update_option( PNCP_Hardening::OPTION, $h );
$set( array() );
$r = $ask( '/author/t3143editor/feed/' );
t( '* author archives closed: their feed is "not found" and has no posts', 404 === $r[0] && false === strpos( $r[1], '<rss' ) && false === strpos( $r[1], 'BODY-3143' ), $r[0] . ' ' . substr( $r[1], 0, 80 ) );
$r = $ask( '/author/t3143editor/' );
t( 'author archives closed: the page is "not found"', in_array( $r[0], array( 301, 404 ), true ), (string) $r[0] );
update_option( PNCP_Hardening::OPTION, $harden );
if ( false === $harden ) {
	delete_option( PNCP_Hardening::OPTION );
}

/* ---------- Stealth: the page ---------- */
$n     = "\n";
$ld    = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"Καλημέρα <!-- wp κόσμε","text":"a<b"}</script>';
$js    = '<script>var a=s.replace("<!--","").replace("-->","");el.innerHTML=\'<style id="x-css">p{}</style><link rel="pingback" href="/x">\';</script>';
$tpl   = '<script type="text/template" id="tpl"><!-- wp:row --><div class="wp-block">{{ x }}</div><!-- /wp:row --></script>';
$old   = '<script><!--' . $n . "var u='/wp-admin/admin-ajax.php';" . $n . '//--></script>';
$area  = '<textarea><!-- wp:code --><meta name="generator" content="x"></textarea>';
$body  = '<main class="wp-block-group">ΣΕΛΙΔΑ — «κείμενο» 😀</main>';
$foot  = '<!-- τέλος --><!--[if lt IE 9]><script src="/x.js"></script><![endif]--><footer>Υποσέλιδο</footer>';
$page_ = '<!DOCTYPE html><html><head><title>Τίτλος</title>%GEN%' . $ld . $js . '</head><body>%C%' . $tpl . $old . $area . $body . '%BIG%' . $foot . '</body></html>';
$make  = static function ( $gen, $c, $big ) use ( $page_ ) {
	return strtr( $page_, array( '%GEN%' => $gen, '%C%' => $c, '%BIG%' => $big ) );
};
$gen   = '<meta name="generator" content="WordPress 7.2" />' . $n . '<link rel="https://api.w.org/" href="/x/" />' . $n;
$emo   = '<script id="wp-emoji-settings" type="application/json">{"a":1}</script>' . $n . '<script type="module">/* */window._wpemojiSettings=1;</script>' . $n;
$bigs  = array(
	'a short page'                   => '',
	'a 40 KB script'                 => '<script>' . str_repeat( 'if(a<b){x="Ελλάδα";}', 1800 ) . '</script>',
	'a page of 3 MB'                 => '<script>' . str_repeat( 'if(a<b){x="Ελλάδα";}', 60000 ) . '</script>' . str_repeat( '<p>Κείμενο &amp; κι άλλο</p>', 50000 ),
	'a script without "<" of 2 MB'   => '<script>' . str_repeat( 'abcdefghij', 200000 ) . '</script>',
);
foreach ( $bigs as $name => $big ) {
	foreach ( array( '1', '0' ) as $jit ) {
		ini_set( 'pcre.jit', $jit );
		$got  = PNCP_Stealth::clean_html( $make( $gen . $emo, '<!-- wp rocket -->', $big ) );
		$want = $make( '', '', $big );
		t( "* Stealth, $name (jit $jit): only WordPress's own marks go, everything else byte for byte", $got === $want, strlen( $got ) . ' / ' . strlen( $want ) );
	}
}
ini_set( 'pcre.jit', '1' );
$one = '<!-- wp:x --!><p>μένει</p><!--><p>wp-x</p><!-- <script> --><p>και αυτό</p><script>window._wpemojiSettings=1</script>-->';
t( '* Stealth: comments that end early, and a script tag in a comment', '<p>μένει</p><!--><p>wp-x</p><!-- <script> --><p>και αυτό</p>-->' === PNCP_Stealth::clean_html( $one ), PNCP_Stealth::clean_html( $one ) );
$ids = '<link rel="stylesheet" id="wp-block-library-css" href="/a.css"><script id="foo-js" src="/b.js"></script>';
$got = PNCP_Stealth::clean_html( $ids );
t( 'Stealth: the ids of styles and scripts are still replaced', 1 === preg_match( '~^<link rel="stylesheet" id="s[0-9a-f]{8}-css" href="/a.css"><script id="s[0-9a-f]{8}-js" src="/b.js"></script>$~', $got ), $got );

/* ---------- Stealth: addresses ---------- */
$GLOBALS['is_apache'] = true;
add_filter( 'pncp_stealth_self_test', '__return_true' );
$file = PNCP_Stealth::htaccess_writable() ? ABSPATH . '.htaccess' : '';
$orig = $file && file_exists( $file ) ? file_get_contents( $file ) : null;
$set( array( 'stealth_enabled' => 1, 'stealth_base' => 'assets', 'stealth_rest_prefix' => 'api' ) );
$r = PNCP_Stealth::activate( false );
t( 'Stealth turns on', true === $r && PNCP_Stealth::active(), is_wp_error( $r ) ? $r->get_error_message() : '' );
$long = 'α <img src="/wp-content/uploads/a.png?' . str_repeat( 'x', 300000 ) . '"> ω <img src="/wp-content/uploads/b.png">';
foreach ( array( '1', '0' ) as $jit ) {
	ini_set( 'pcre.jit', $jit );
	$got = PNCP_Stealth::rewrite( $long );
	t( "Stealth: a very long address does not damage the page (jit $jit)", 0 === strpos( $got, 'α <img src="' ) && 1 === preg_match( '~^.{6}~u', substr( $got, 0, 40 ) ) && strlen( $got ) > 300000 && 'ω' === mb_substr( $got, mb_strpos( $got, 'ω' ), 1 ) );
}
ini_set( 'pcre.jit', '1' );

// Old REST address, with the real server.
delete_option( 'rewrite_rules' );
$ask( '/' );
foreach ( array( '/wp-json/' => '', '/wp%2Djson/' => '* ', '/index.php/wp-json/' => '* ', '//wp-json/' => '* ' ) as $path => $new ) {
	$r = $ask( $path );
	t( "{$new}Stealth: $path is \"not found\" for visitors", false === strpos( $r[1], '"routes"' ) && in_array( $r[0], array( 301, 404 ), true ), (string) $r[0] );
}
$r = $ask( '/', 'rest_route=/' );
t( '* Stealth: nor through a form field', false === strpos( $r[1], '"rest_' ) && false === strpos( $r[1], '"routes"' ), substr( $r[1], 0, 80 ) );
$r = $ask( '/api/' );
t( 'Stealth: the new prefix answers', 200 === $r[0] && false !== strpos( $r[1], '"routes"' ), (string) $r[0] );

// The sitemap follows WordPress's own.
$own = static function () {
	global $wp_rewrite;
	$keep                         = $wp_rewrite->extra_rules_top;
	$wp_rewrite->extra_rules_top = array();
	PNCP_Stealth::sitemap_rules();
	$has                          = isset( $wp_rewrite->extra_rules_top['^sitemap\.xml$'] );
	$wp_rewrite->extra_rules_top = $keep;
	return $has;
};
$public = get_option( 'blog_public' );
update_option( 'blog_public', 1 );
t( 'Stealth: /sitemap.xml with WordPress\'s own sitemaps', $own() );
add_filter( 'wp_sitemaps_enabled', '__return_false' );
t( '* Stealth: not when they are turned off', ! $own() );
remove_filter( 'wp_sitemaps_enabled', '__return_false' );
update_option( 'blog_public', $public );

// Names.
t( '* Stealth: a folder that names WordPress is refused', '' === PNCP_Stealth::sanitize_base( 'mywordpress' ) && '' === PNCP_Stealth::sanitize_rest_prefix( 'wordpress' ) && 'static' === PNCP_Stealth::sanitize_base( 'static' ) );
$set( array( 'stealth_enabled' => 1, 'stealth_base' => 'mywordpress' ) );
t( 'Stealth: one already in use is kept', 'mywordpress' === PNCP_Stealth::sanitize_base( 'mywordpress' ) );
$set( array( 'stealth_enabled' => 1, 'stealth_base' => 'assets', 'stealth_rest_prefix' => 'api' ) );

// Page caches.
$purged = 0;
add_action( 'pncp_bunny_queue_purge', static function () use ( &$purged ) { ++$purged; } );
$bad = static function () { return new WP_Error( 'x', 'test' ); };
$st  = PNCP_Stealth::state();
if ( ! empty( $st['htaccess'] ) ) {
	// Other text of the rules, a test that fails: nothing changed for the pages.
	$text = file_get_contents( $file );
	file_put_contents( $file, preg_replace( '/"[0-9a-f]{12}"/', '"000000000000"', $text ) );
	remove_filter( 'pncp_stealth_self_test', '__return_true' );
	add_filter( 'pncp_stealth_self_test', $bad );
	PNCP_Stealth::refresh();
	t( '* Stealth: a refresh that changes no address leaves the page caches', 0 === $purged, (string) $purged );
	file_put_contents( $file, $text );
}
remove_filter( 'pncp_stealth_self_test', '__return_true' );
add_filter( 'pncp_stealth_self_test', $bad );
$purged = 0;
PNCP_Stealth::activate( false );
t( '* Stealth: turned off by a failed test, the page caches are emptied', 1 === $purged && ! PNCP_Stealth::active(), (string) $purged );
remove_filter( 'pncp_stealth_self_test', $bad );

// https site, http request (WP-CLI, cron): which addresses the tests ask.
$asked = array();
$https = static function ( $v ) { return str_replace( 'http://', 'https://', $v ); };
$fake  = static function ( $pre, $args, $url ) use ( &$asked ) {
	$asked[] = $url;
	$code    = 0 === strpos( $url, 'http://' ) ? 301 : 200;
	$body    = '';
	if ( 200 === $code ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$real = array( 'a1b2c3' => 'style.css' );
		if ( preg_match( '~/a1b2c3/(.+)$~', $path, $m ) ) {
			$body = file_get_contents( get_stylesheet_directory() . '/style.css' );
		} elseif ( preg_match( '~/(?:ajax|post)$~', $path ) ) {
			$body = call( 'PNCP_Stealth', 'ping_answer' );
		} elseif ( false !== strpos( $path, 'comment' ) ) {
			$code = 405;
		}
	}
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'option_home', $https );
add_filter( 'option_siteurl', $https );
add_filter( 'pre_http_request', $fake, 1, 3 );
unset( $_SERVER['HTTPS'] );
$r = PNCP_Stealth::self_test( 'assets', array( 'map' => array( 'a1b2c3' => array( 'kind' => 'theme', 'path' => '/t', 'dir' => wp_normalize_path( get_stylesheet_directory() ) ) ), 'words' => array(), 'ends' => array( 'ajax' => '/a', 'post' => '/b', 'comment' => '/c' ) ) );
t( '* Stealth: the self-test from the command line passes on an https site', true === $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
t( '* Vulnerable points: the site answers itself from the command line on an https site', true === call( 'PNCP_Hardening', 'site_answers' ), implode( ' ', array_slice( $asked, -2 ) ) );
remove_filter( 'pre_http_request', $fake, 1 );
$lang = static function ( $pre, $args, $url ) {
	$home = '/' === wp_parse_url( $url, PHP_URL_PATH );
	return array( 'headers' => $home ? array( 'location' => '/en/' ) : array(), 'body' => 'x', 'response' => array( 'code' => $home ? 302 : 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $lang, 1, 3 );
t( '* Vulnerable points: a home page that leads to /en/ answers', true === call( 'PNCP_Hardening', 'site_answers' ) );
remove_filter( 'pre_http_request', $lang, 1 );
remove_filter( 'option_home', $https );
remove_filter( 'option_siteurl', $https );

/* ---------- .htaccess ---------- */
$text = "# mine\n# BEGIN ScrapeLock Stealth\nx\n# END ScrapeLock Stealth\n\nRest\n";
$mark = PNCP_Stealth::MARKER;
$text = str_replace( 'ScrapeLock Stealth', $mark, $text );
if ( function_exists( 'posix_getuid' ) && 0 === posix_getuid() ) {
	echo "SKIP a .htaccess that cannot be read is left alone: root reads every file\n";
}
$ro = ini_get( 'pcre.backtrack_limit' );
file_put_contents( ABSPATH . '.htaccess', $text );
ini_set( 'pcre.jit', '0' );
ini_set( 'pcre.backtrack_limit', '1' );
PNCP_Stealth::remove_htaccess();
$left = file_get_contents( ABSPATH . '.htaccess' );
ini_set( 'pcre.backtrack_limit', $ro );
t( '* .htaccess: a failure inside PHP does not empty the file (Stealth)', $left === $text, $left );
$text2 = str_replace( $mark, PNCP_Hardening::MARKER, $text );
file_put_contents( ABSPATH . '.htaccess', $text2 );
ini_set( 'pcre.backtrack_limit', '1' );
PNCP_Hardening::remove_htaccess( false );
$left = file_get_contents( ABSPATH . '.htaccess' );
ini_set( 'pcre.backtrack_limit', $ro );
t( '* .htaccess: nor the Vulnerable points', $left === $text2, $left );
PNCP_Hardening::remove_htaccess( false );
t( '.htaccess: the block goes, the rest stays', "# mine\nRest\n" === str_replace( "\n\n", "\n", file_get_contents( ABSPATH . '.htaccess' ) ), file_get_contents( ABSPATH . '.htaccess' ) );
ini_set( 'pcre.jit', '1' );
if ( null === $orig ) {
	unlink( ABSPATH . '.htaccess' );
} else {
	file_put_contents( ABSPATH . '.htaccess', $orig );
}

// WordPress in a subfolder, from the command line: where the home page's .htaccess is.
$dirname = basename( ABSPATH );
$sub     = static function ( $v ) use ( $dirname ) { return $v . '/' . $dirname; };
add_filter( 'option_siteurl', $sub );
$_SERVER['SCRIPT_FILENAME'] = 'wp-cli.phar';
$want                       = wp_normalize_path( dirname( ABSPATH ) ) . '/.htaccess';
t( '* .htaccess of a home page above WordPress, from the command line', $want === call( 'PNCP_Stealth', 'htaccess_file' ) && $want === call( 'PNCP_Hardening', 'htaccess_file' ), call( 'PNCP_Stealth', 'htaccess_file' ) );
$_SERVER['SCRIPT_FILENAME'] = ABSPATH . 'index.php';
t( '.htaccess of a home page above WordPress, on the web', $want === call( 'PNCP_Stealth', 'htaccess_file' ) );
remove_filter( 'option_siteurl', $sub );
$_SERVER = $server;

/* ---------- Which server, from cron ---------- */
$GLOBALS['is_apache'] = false;
$GLOBALS['is_nginx']  = false;
$st                   = PNCP_Stealth::state();
$st['seen']           = 'apache';
update_option( PNCP_Stealth::OPTION, $st );
add_filter( 'wp_doing_cron', '__return_true' );
t( '* Vulnerable points: Apache is known from the command line', PNCP_Hardening::is_apache() );
$r = call( 'PNCP_Health', 'folders_unknown', 'nofetch' );
t( '* Site Health: and there too', 'good' === $r['status'], $r['status'] );
remove_filter( 'wp_doing_cron', '__return_true' );
t( 'Vulnerable points: on the web only what the server says', ! PNCP_Hardening::is_apache() );

/* ---------- Live checks ---------- */
$answer = null;
$reply  = static function ( $pre, $args, $url ) use ( &$answer ) {
	return is_callable( $answer ) ? $answer( $url, $args ) : $answer;
};
$http   = static function ( $code, $body = '', $location = '' ) {
	return array( 'headers' => '' === $location ? array() : array( 'location' => $location ), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $reply, 1, 3 );
$answer = static function ( $url ) use ( $http ) { return '/' === wp_parse_url( $url, PHP_URL_PATH ) && ! wp_parse_url( $url, PHP_URL_QUERY ) ? $http( 200, 'x' ) : $http( 503 ); };
$live   = call( 'PNCP_Hardening', 'run_live_checks' );
foreach ( array( 'xmlrpc', 'pingback', 'dir_listing', 'rest_map', 'user_enum', 'core_files', 'includes_php' ) as $id ) {
	t( "* Vulnerable points: $id is not told from an answer 503", 'unknown' === $live[ $id ]['state'], $live[ $id ]['state'] );
}
$answer = static function ( $url ) use ( $http ) { return '/' === wp_parse_url( $url, PHP_URL_PATH ) && ! wp_parse_url( $url, PHP_URL_QUERY ) ? $http( 200, 'x' ) : new WP_Error( 'http_request_failed', 'timeout' ); };
$live   = call( 'PNCP_Hardening', 'run_live_checks' );
t( '* Vulnerable points: nor WordPress\'s own files from a timeout', 'unknown' === $live['core_files']['state'], $live['core_files']['state'] );
$answer = static function ( $url ) use ( $http ) { return '/' === wp_parse_url( $url, PHP_URL_PATH ) && ! wp_parse_url( $url, PHP_URL_QUERY ) ? $http( 200, 'x' ) : $http( 403 ); };
$live   = call( 'PNCP_Hardening', 'run_live_checks' );
t( 'Vulnerable points: 403 is still a lock', array( 'on', 'on', 'on', 'on' ) === array( $live['xmlrpc']['state'], $live['core_files']['state'], $live['rest_map']['state'], $live['hide_admin']['state'] ) );
$who    = 0;
$answer = static function ( $url ) use ( $http, &$who ) {
	if ( preg_match( '/author=(\d+)/', $url, $m ) ) {
		$who = (int) $m[1];
	}
	return $http( 200, 'x' );
};
$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts SET post_author = %d", $editor ) );
wp_cache_flush();
call( 'PNCP_Hardening', 'run_live_checks' );
t( '* Vulnerable points: the usernames check asks for an account with posts', $who === $editor, (string) $who );
$wpdb->query( "UPDATE $wpdb->posts SET post_author = 1" );
delete_transient( PNCP_Hardening::LIVE );

/* ---------- The way straight to the server ---------- */
if ( function_exists( 'curl_init' ) ) {
	$times  = array();
	$answer = static function ( $url, $args ) use ( &$times ) {
		$times[] = array( empty( $args['pncp_resolve'] ) ? 'public' : 'origin', $args['timeout'] );
		return empty( $args['pncp_resolve'] ) ? false : new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' );
	};
	set_transient( PNCP_Self_Check::ROUTE, '127.0.0.1', 60 );
	$r = PNCP_Self_Check::route_request( false, array( 'method' => 'POST', 'timeout' => 60 ), home_url( '/x' ) );
	t( '* another plugin\'s request to the site keeps its own time', array( array( 'origin', 60 ) ) === $times, wp_json_encode( $times ) );
	t( '* and a POST that took too long is not sent again', is_wp_error( $r ) );
	$answer = static function ( $url, $args ) { return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ); };
	set_transient( PNCP_Self_Check::ROUTE, '127.0.0.1', 60 );
	$r = PNCP_Self_Check::route_request( false, array( 'method' => 'POST', 'timeout' => 60 ), home_url( '/x' ) );
	t( 'one that never connected takes the public way', false === $r && false === get_transient( PNCP_Self_Check::ROUTE ) );
	delete_transient( PNCP_Self_Check::ROUTE );
}

/* ---------- Site Health ---------- */
$crowd = get_option( PNCP_Crowdsec::STATE );
$set( array( 'crowdsec_mode' => 'list', 'crowdsec_url' => 'https://example.com/list.txt' ) );
wp_clear_scheduled_hook( PNCP_Crowdsec::CRON );
update_option( PNCP_Crowdsec::STATE, array( 'synced' => time() - 3 * DAY_IN_SECONDS, 'count' => 5 ) );
t( '* Site Health: a CrowdSec list of three days ago is not "up to date"', 'recommended' === PNCP_Health::test_crowdsec()['status'] );
update_option( PNCP_Crowdsec::STATE, array( 'synced' => time() - 60, 'count' => 5 ) );
t( 'Site Health: a fresh one is', 'good' === PNCP_Health::test_crowdsec()['status'] );
delete_option( PNCP_Crowdsec::STATE );
wp_schedule_single_event( time() + 30, PNCP_Crowdsec::CRON );
t( 'Site Health: one just turned on has time', 'good' === PNCP_Health::test_crowdsec()['status'] );
wp_clear_scheduled_hook( PNCP_Crowdsec::CRON );
if ( false !== $crowd ) {
	update_option( PNCP_Crowdsec::STATE, $crowd );
}
$set( array( 'cdn_only' => 1, 'cdn_secret' => '' ) );
$r = PNCP_Health::test_origin();
t( '* Site Health: "Only through the CDN" without a secret is not "good"', 'recommended' === $r['status'], $r['status'] );
$set( array() );
t( 'Site Health: off is good', 'good' === PNCP_Health::test_origin()['status'] );
$up  = wp_upload_dir();
$dir = $up['basedir'] . '/t3143dir';
wp_mkdir_p( $dir );
$private = 429;
$answer  = static function ( $url ) use ( $http, $up, &$private ) {
	$file = $up['basedir'] . substr( strtok( $url, '?' ), strlen( $up['baseurl'] ) );
	return false === strpos( $url, 't3143dir' ) ? $http( 200, (string) @file_get_contents( $file ) ) : $http( $private );
};
$r = call( 'PNCP_Health', 'folders_probe', array( 'geo' => wp_normalize_path( realpath( $dir ) ) ), $up['basedir'], $up['baseurl'] );
t( '* Site Health: "too many requests" does not mean a folder is closed', array( 'geo' ) === $r['failed'] && ! $r['closed'], wp_json_encode( $r ) );
$private = 403;
$r       = call( 'PNCP_Health', 'folders_probe', array( 'geo' => wp_normalize_path( realpath( $dir ) ) ), $up['basedir'], $up['baseurl'] );
t( 'Site Health: 403 does', array( 'geo' ) === $r['closed'], wp_json_encode( $r ) );
rmdir( $dir );
remove_filter( 'pre_http_request', $reply, 1 );

/* ---------- Status texts ---------- */
$text = PNCP_Stealth_Status::text( array( 'state' => 'unmarked', 'format' => 'nginx', 'installed' => '', 'want' => 'aaaaaaaaaaaa', 'error' => '', 'via' => 'public', 'ip' => '', 'kind' => 'cached', 'code' => 200 ) );
t( '* Stealth status: an answer of the CDN is not called old rules', false === strpos( $text['line'], '3.12.6' ) && false !== strpos( $text['more'], 'purge' ), $text['line'] );
if ( ! PNCP_Graphql::active() ) {
	$active = in_array( 'WPGraphQL', get_declared_classes(), true );
	eval( 'class WPGraphQL {}' ); // phpcs:ignore
}
if ( PNCP_Graphql::active() ) {
	$l = call( 'PNCP_Status', 'layers', array_merge( PNCP_Options::defaults(), array( 'rest_hide_content' => 1, 'graphql_hide_content' => 0 ) ) );
	t( '* Dashboard: "REST API / GraphQL without content" is not on while GraphQL gives the text', false === $l['REST API / GraphQL without content'] );
} else {
	echo "SKIP GraphQL layer: WPGraphQL cannot be faked here\n";
}

/* ---------- Back as it was ---------- */
foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_term( $cat, 'category' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );
unlink( $mu );
false === $stealth ? delete_option( PNCP_Stealth::OPTION ) : update_option( PNCP_Stealth::OPTION, $stealth );
false === $harden ? delete_option( PNCP_Hardening::OPTION ) : update_option( PNCP_Hardening::OPTION, $harden );
delete_option( PNCP_Private_Urls::STATS_OPTION );
update_option( PNCP_OPTION, $before );
PNCP_Options::flush();
$wp_rewrite->set_permalink_structure( $perma );
delete_option( 'rewrite_rules' );
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
