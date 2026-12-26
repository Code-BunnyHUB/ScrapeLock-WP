<?php
/**
 * ScrapeLock 3.14.3 — watermark (clean originals), challenge page, list excerpts, reader's mark, Store API, tester.
 *
 *   WP_DIR=/path/to/wordpress BASE=http://127.0.0.1:8099 php t_3143_core_front.php
 *
 * Only on a test WordPress: settings go back at the end, the images and posts it made are deleted.
 * Needs GD, exif and proc_open. The styles and the script are tested in browser/protect3143.mjs.
 */

$wp_dir = getenv( 'WP_DIR' );
$base   = rtrim( (string) getenv( 'BASE' ), '/' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

function call( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
$set = static function ( $s ) {
	update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), array( 'enabled' => 1, 'watermark_enabled' => 1, 'watermark_full' => 1, 'watermark_products' => 1, 'watermark_opacity' => 60, 'watermark_min_width' => 200 ), $s ) );
	PNCP_Options::flush();
	PNCP_Watermark::reset();
};

/* ---------- The child process: dies at a given point ---------- */
if ( isset( $argv[1] ) && 'child' === $argv[1] ) {
	if ( 'killed' === $argv[2] ) {
		// Right after the full size was replaced, before anything else is written.
		add_action(
			'pncp_watermark_file_changed',
			static function ( $file ) use ( $argv ) {
				if ( get_attached_file( (int) $argv[3] ) === $file ) {
					posix_kill( getmypid(), SIGKILL );
				}
			}
		);
	} else {
		add_filter(
			'jpeg_quality',
			static function ( $q, $context = '' ) {
				if ( 'pncp_watermark' === $context ) {
					exit( 0 );
				}
				return $q;
			},
			10,
			2
		);
	}
	PNCP_Watermark::rebuild( (int) $argv[3], true );
	exit( 0 );
}

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
$before = get_option( PNCP_OPTION );
$ids    = array();
$child  = static function ( $what, $id ) {
	$p = proc_open( array( PHP_BINARY, __FILE__, 'child', $what, (string) $id ), array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes );
	return proc_close( $p );
};

/** A photo-like JPEG: a landscape with soft shapes; a red corner top left (as seen when $turn is 6). */
function photo( $w, $h, $seed, $turn = 1 ) {
	mt_srand( $seed );
	$img = imagecreatetruecolor( $w, $h );
	for ( $y = 0; $y < $h; $y += 8 ) {
		imagefilledrectangle( $img, 0, $y, $w, $y + 7, imagecolorallocate( $img, 60 + (int) ( 90 * $y / $h ), 90 + ( $seed * 13 ) % 60, 150 - (int) ( 90 * $y / $h ) ) );
	}
	for ( $i = 0; $i < 60; $i++ ) {
		$r = mt_rand( (int) ( $w / 30 ), (int) ( $w / 6 ) );
		imagefilledellipse( $img, mt_rand( 0, $w ), mt_rand( 0, $h ), $r, $r, imagecolorallocate( $img, mt_rand( 20, 190 ), mt_rand( 20, 190 ), mt_rand( 20, 190 ) ) );
	}
	// Turn 6: what is seen at the top left is stored at the bottom left.
	$c = (int) ( $w / 10 );
	$y = 6 === $turn ? $h - $c : 0;
	imagefilledrectangle( $img, 0, $y, $c, $y + $c, imagecolorallocate( $img, 255, 0, 0 ) );
	$file = get_temp_dir() . 'photo3143-' . $seed . '-' . wp_generate_password( 6, false ) . '.jpg';
	imagejpeg( $img, $file, 95 );
	if ( $turn > 1 ) {
		$data = file_get_contents( $file );
		$tiff = "II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVV', 0x0112, 3, 1, $turn ) . pack( 'V', 0 );
		file_put_contents( $file, substr( $data, 0, 2 ) . "\xFF\xE1" . pack( 'n', 8 + strlen( $tiff ) ) . "Exif\0\0" . $tiff . substr( $data, 2 ) );
	}
	return $file;
}
function upload( $file, $name = '' ) {
	global $ids;
	$tmp = $file . '.up';
	copy( $file, $tmp );
	$id = media_handle_sideload( array( 'name' => $name ? $name : basename( $file ), 'tmp_name' => $tmp ), 0 );
	if ( is_wp_error( $id ) ) {
		echo 'FAIL upload: ' . $id->get_error_message() . "\n";
		exit( 1 );
	}
	$ids[] = $id;
	return $id;
}
function optimize( $file, $q = 70 ) {
	imagejpeg( imagecreatefromjpeg( $file ), $file, $q );
	clearstatcache();
}
function regenerate( $id ) {
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, wp_get_original_image_path( $id ) ) );
}
function medium( $id ) {
	return dirname( get_attached_file( $id ) ) . '/' . wp_get_attachment_metadata( $id )['sizes']['medium']['file'];
}
/** Hashes of every file in the hidden folder that belongs to a file name. */
function kept( $path ) {
	$backup = PNCP_Watermark::backup_path( $path );
	return array_map( 'md5_file', (array) glob( dirname( $backup ) . '/' . pathinfo( $backup, PATHINFO_FILENAME ) . '.*' ) );
}

/* ---------- W1: an image optimizer compresses the watermarked file again ---------- */
$set( array() );
$src   = photo( 1600, 1067, 3 );
$clean = md5_file( $src );
$a     = upload( $src );
$full  = get_attached_file( $a );
$back  = PNCP_Watermark::backup_path( $full );
$mark1 = md5_file( $full );
$med1  = md5_file( medium( $a ) );
t( 'W1 upload: marked full size, clean copy kept', $mark1 !== $clean && md5_file( $back ) === $clean );
foreach ( array( 85, 70, 50 ) as $q ) {
	optimize( $full, $q );
	PNCP_Watermark::rebuild( $a, true );
	t( "W1 optimizer at $q, Apply: one watermark, made from the clean copy", md5_file( $full ) === $mark1 && md5_file( $back ) === $clean && md5_file( medium( $a ) ) === $med1 );
}
optimize( $full );
regenerate( $a );
t( 'W1 optimizer, regenerate thumbnails: one watermark', md5_file( $full ) === $mark1 && md5_file( $back ) === $clean && md5_file( medium( $a ) ) === $med1 );
optimize( $full );
t( 'W1 optimizer, image editor: starts from the clean copy', PNCP_Watermark::edit_from_clean( $full, $a ) === $back );
t( 'W1 optimizer, Remove: done, the clean original is back', 'done' === PNCP_Watermark::rebuild( $a, false ) && md5_file( $full ) === $clean );
foreach ( array( 'tiled', 'center' ) as $position ) {
	$set( array( 'watermark_position' => $position, 'watermark_opacity' => 30 ) );
	PNCP_Watermark::rebuild( $a, true );
	optimize( $full, 60 );
	$set( array( 'watermark_position' => 'tl', 'watermark_opacity' => 90 ) ); // Other settings since.
	PNCP_Watermark::rebuild( $a, false );
	t( "W1 $position, optimizer and new settings, Remove: clean", md5_file( $full ) === $clean );
}
// A record written by 3.14.2 (without how it was drawn), other settings since.
$set( array() );
PNCP_Watermark::rebuild( $a, true );
$state = get_post_meta( $a, PNCP_Watermark::META, true );
unset( $state['how'] );
update_post_meta( $a, PNCP_Watermark::META, $state );
optimize( $full );
$other = md5_file( $full );
$set( array( 'watermark_position' => 'tl' ) );
PNCP_Watermark::rebuild( $a, false );
t( 'W1 record of 3.14.2 and other settings: clean, and the replaced file is kept', md5_file( $full ) === $clean && in_array( $other, kept( $full ), true ) );

/* ---------- W2: the record is lost ---------- */
$set( array() );
foreach ( array( 'Apply', 'regenerate' ) as $how ) {
	PNCP_Watermark::rebuild( $a, true );
	delete_post_meta( $a, PNCP_Watermark::META );
	if ( 'Apply' === $how ) {
		PNCP_Watermark::rebuild( $a, true );
	} else {
		regenerate( $a );
	}
	t( "W2 no record, $how: one watermark, the clean copy is the original", md5_file( $full ) === $mark1 && in_array( $clean, kept( $full ), true ) && md5_file( $back ) === $clean && md5_file( medium( $a ) ) === $med1 );
	PNCP_Watermark::rebuild( $a, false );
	t( "W2 no record, $how, then Remove: clean", md5_file( $full ) === $clean );
}

/* ---------- W3: the run is killed ---------- */
if ( function_exists( 'posix_kill' ) ) {
	$b = upload( $src );
	PNCP_Watermark::rebuild( $b, false );
	$bf = get_attached_file( $b );
	$child( 'killed', $b );
	wp_cache_flush();
	clearstatcache();
	t( 'W3 killed after the full size was marked: the clean copy is there', md5_file( $bf ) !== $clean && in_array( $clean, kept( $bf ), true ) );
	PNCP_Watermark::rebuild( $b, true );
	t( 'W3 the next run: one watermark', md5_file( $bf ) === $mark1 && md5_file( PNCP_Watermark::backup_path( $bf ) ) === $clean );
	PNCP_Watermark::rebuild( $b, false );
	t( 'W3 Remove: clean', md5_file( $bf ) === $clean );
	$temps = static function () use ( $bf, $back ) {
		return array_merge( glob( dirname( $bf ) . '/pncp-??????????.*' ), glob( dirname( $back ) . '/pncp-??????????.*' ) );
	};
	array_map( 'unlink', $temps() ); // Nothing can clean up after a kill.
	$child( 'exit', $b );
	$temp = $temps();
	t( 'W3 a run that ends early leaves no temporary file', ! $temp, implode( ' ', $temp ) );
}

/* ---------- W4: another image takes the place of ours ---------- */
$new = photo( 1600, 1067, 8 );
PNCP_Watermark::rebuild( $a, true );
copy( $new, $full );
regenerate( $a );
t( 'W4 replaced image: the new one is the original now, the old clean one is still kept', md5_file( $back ) === md5_file( $new ) && in_array( $clean, kept( $full ), true ) );
PNCP_Watermark::rebuild( $a, false );
t( 'W4 Remove: the new image, clean', md5_file( $full ) === md5_file( $new ) );
// The same photo, corrected and without our watermark, is a new image too.
PNCP_Watermark::rebuild( $a, true );
$fixed = imagecreatefromjpeg( $new );
imagefilledrectangle( $fixed, 300, 300, 420, 380, imagecolorallocate( $fixed, 250, 250, 250 ) );
imagejpeg( $fixed, $full, 92 );
clearstatcache();
$fixed_hash = md5_file( $full );
PNCP_Watermark::rebuild( $a, false );
t( 'W4 a corrected version of the same photo is not turned back', md5_file( $full ) === $fixed_hash && in_array( md5_file( $new ), kept( $full ), true ) );

/* ---------- W5: deletion ---------- */
$twin = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'twin' ), $full );
PNCP_Watermark::rebuild( $a, true );
PNCP_Watermark::on_delete( $twin );
t( 'W5 deleting a second attachment of the same file keeps the clean copy', is_file( $back ) );
delete_post_meta( $twin, '_wp_attached_file' );
wp_delete_post( $twin, true );
wp_delete_attachment( $a, true );
t( 'W5 deleting the image deletes every copy of it', ! kept( $full ), wp_json_encode( kept( $full ) ) );

/* ---------- W6: a phone photo (EXIF orientation 6) ---------- */
$phone = photo( 4000, 3000, 5, 6 );
$red   = static function ( $file ) {
	$i   = imagecreatefromjpeg( $file );
	$rgb = imagecolorsforindex( $i, imagecolorat( $i, 20, 20 ) );
	return $rgb['red'] > 200 && $rgb['green'] < 60;
};
$p    = upload( $phone );
$orig = wp_get_original_image_path( $p );
$exif = @exif_read_data( $orig );
t( 'W6 phone photo: the marked original still says how it is turned', md5_file( $orig ) !== md5_file( $phone ) && 6 === (int) ( $exif['Orientation'] ?? 0 ) );
regenerate( $p );
$size = getimagesize( get_attached_file( $p ) );
$meta = wp_get_attachment_metadata( $p );
t( 'W6 after regenerate: upright, 1920 x 2560', 1920 === $size[0] && 2560 === $size[1] && 1920 === (int) $meta['width'] && $red( get_attached_file( $p ) ), wp_json_encode( $size ) );
t( 'W6 after regenerate: the medium size is upright', $red( medium( $p ) ) && $meta['sizes']['medium']['width'] < $meta['sizes']['medium']['height'] );
PNCP_Watermark::rebuild( $p, false );
t( 'W6 Remove: the original as it was uploaded', md5_file( $orig ) === md5_file( $phone ) );

/* Every orientation: marked and then turned = turned and then marked. */
$diff = static function ( $x, $y ) {
	$n = 0;
	for ( $i = 0; $i < imagesx( $x ); $i += 3 ) {
		for ( $j = 0; $j < imagesy( $x ); $j += 3 ) {
			$n += abs( ( imagecolorat( $x, $i, $j ) & 0xFF ) - ( imagecolorat( $y, $i, $j ) & 0xFF ) ) > 40 ? 1 : 0;
		}
	}
	return $n;
};
foreach ( array( 'br', 'tl', 'tiled' ) as $position ) {
	$set( array( 'watermark_position' => $position, 'watermark_size' => 40, 'watermark_opacity' => 100 ) );
	$bad = array();
	for ( $o = 1; $o <= 8; $o++ ) {
		$one = photo( 640, 400, 9, $o );
		$two = $one . '.two.jpg';
		$ed  = wp_get_image_editor( $one );
		$ed->maybe_exif_rotate();
		$ed->set_quality( 100 );
		$ed->save( $two );
		PNCP_Watermark::apply_to_file( $one, 'image/jpeg', PNCP_Options::get() );
		$ed = wp_get_image_editor( $one );
		$ed->maybe_exif_rotate();
		$ed->set_quality( 100 );
		$ed->save( $one . '.up.jpg' );
		$plain = imagecreatefromjpeg( $two );
		PNCP_Watermark::apply_to_file( $two, 'image/jpeg', PNCP_Options::get() );
		$x = imagecreatefromjpeg( $one . '.up.jpg' );
		$y = imagecreatefromjpeg( $two );
		if ( imagesx( $x ) !== imagesx( $y ) || $diff( $x, $y ) > 0.1 * $diff( $plain, $y ) || $diff( $plain, $y ) < 20 ) {
			$bad[] = $o . ':' . imagesx( $x ) . '/' . imagesx( $y );
		}
		array_map( 'unlink', array( $one, $two, $one . '.up.jpg' ) );
	}
	t( "W6 watermark $position reads upright in all eight orientations", ! $bad, implode( ' ', $bad ) );
}

/* ---------- W7: GraphQL gives the stand-in ---------- */
$set( array( 'watermark_full' => 0 ) );
$g = upload( $src );
eval( 'namespace WPGraphQL\Model; class Post { public $databaseId; }' ); // phpcs:ignore
$model             = new WPGraphQL\Model\Post();
$model->databaseId = $g;
$resolve           = static function ( $value, $field ) use ( $model ) {
	return PNCP_Graphql::resolve_field( $value, $model, array(), null, null, 'MediaItem', $field );
};
$url = wp_get_attachment_url( $g );
t( 'W7 GraphQL: a visitor gets the watermarked size, not the clean file', $resolve( $url, 'mediaItemUrl' ) !== $url && $resolve( $url, 'sourceUrl' ) !== $url && $resolve( 'https://example.com/x.jpg', 'sourceUrl' ) === 'https://example.com/x.jpg' );

/* ---------- C1: the challenge of a page with a Greek address ---------- */
$set( array( 'challenge' => 1 ) );
$ask = static function ( $path, $post = array() ) use ( $base ) {
	$args = array( 'headers' => array( 'X-Test-IP' => '198.51.100.' . wp_rand( 1, 250 ), 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/131.0 Safari/537.36' ) );
	$r    = wp_remote_get( $base . '/wp-admin/admin-ajax.php?action=pncp_chk&p=' . rawurlencode( $path ), $args );
	return array( (int) wp_remote_retrieve_response_code( $r ), json_decode( wp_remote_retrieve_body( $r ), true ) );
};
foreach ( array( '/paid/', '/' . rawurlencode( 'λόγος' ) . '/', '/shop/' . strtolower( rawurlencode( 'προϊόν' ) ) . '/?x=1&y=%CE%B1' ) as $path ) {
	$r = $ask( $path );
	t( 'C1 a challenge for ' . rawurldecode( $path ), 200 === $r[0] && ! empty( $r[1]['data']['t'] ), (string) $r[0] );
}
foreach ( array( '//evil.example/', 'https://evil.example/', '' ) as $path ) {
	t( "C1 no challenge for '$path'", 400 === $ask( $path )[0] );
}
$ip    = '198.51.100.7';
$one   = esc_url_raw( '/shop/%CE%B1/' );
$token = PNCP_Challenge::token( $ip, $one, 1 );
t( 'C1 the token is for one page', 'signature' === PNCP_Challenge::check_answer( $token, esc_url_raw( '/shop/%CE%B2/' ), '1', '', $ip, (int) ( microtime( true ) * 1000 ) ) );

/* ---------- F1: excerpts on lists ---------- */
$set( array( 'list_excerpts' => 1, 'watermark_enabled' => 0 ) );
wp_set_current_user( 0 );
$secret = 'Alpha secret beta ' . implode( ' ', array_map( static function ( $i ) { return "word$i"; }, range( 1, 300 ) ) );
$article   = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'F1', 'post_content' => $secret ) );
remove_filter( 'the_content', array( 'PNCP_Feed', 'note_post_content' ), 0 );
remove_filter( 'the_content', array( 'PNCP_Feed', 'list_excerpt' ), 999 );
PNCP_Feed::setup();
$list = static function ( $what = 'the_content' ) use ( $article ) {
	global $wp_query;
	$wp_query = new WP_Query( array( 'post_type' => 'post', 'p' => 0, 'post__in' => array( $article ) ) ); // phpcs:ignore
	$GLOBALS['wp_the_query'] = $wp_query;
	$wp_query->the_post();
	ob_start();
	$what();
	return ob_get_clean();
};
$out = $list();
t( 'F1 ordinary post: the first 55 words and the link', false !== strpos( $out, 'Alpha secret' ) && false !== strpos( $out, 'word52' ) && false === strpos( $out, 'word53' ) && false !== strpos( $out, 'pncp-read-more' ) );
$member = static function ( $c ) { return false !== strpos( $c, 'secret' ) ? '<p>Members only</p>' : $c; };
add_filter( 'the_content', $member, 20 );
$out = $list();
t( 'F1 text a membership plugin hides stays hidden on lists', false === strpos( $out, 'secret' ) && false !== strpos( $out, 'Members only' ), $out );
t( 'F1 the same in a feed that prints the content', false === strpos( PNCP_Feed::content_to_excerpt( '<p>Members only</p>' ), 'secret' ) && false !== strpos( PNCP_Feed::content_to_excerpt( wpautop( $secret ) ), 'secret' ) );
remove_filter( 'the_content', $member, 20 );
$teaser = static function ( $c ) { return '<p>Alpha secret beta word1</p><p>Sign in to read more</p>'; };
add_filter( 'the_content', $teaser, 20 );
$out = $list();
t( 'F1 a teaser stays a teaser', false === strpos( $out, 'word2' ) && false !== strpos( $out, 'Sign in' ), $out );
remove_filter( 'the_content', $teaser, 20 );
$hundred = static function () { return 100; };
add_filter( 'excerpt_length', $hundred, 999 );
$out = $list( 'the_excerpt' );
remove_filter( 'excerpt_length', $hundred, 999 );
t( 'F1 an automatic excerpt keeps the length of the theme and gets no second link', false !== strpos( $out, 'word97' ) && false === strpos( $out, 'word98' ) && false === strpos( $out, 'Read the full article' ), $out );
wp_reset_query();

/* ---------- R1: Store API and "Excluded" ---------- */
$set( array( 'rest_hide_content' => 1, 'excluded_ids' => '4242' ) );
$items = call( 'PNCP_Rest', 'strip_store_data', array( array( 'id' => 4242, 'prices' => 1, 'description' => 'open' ), array( 'id' => 5, 'prices' => 1, 'description' => 'text' ) ) );
t( 'R1 an excluded product keeps its text in the Store API, the others do not', 'open' === $items[0]['description'] && '' === $items[1]['description'], wp_json_encode( $items ) );

/* ---------- M1: page caches and the reader's mark ---------- */
$user = wp_insert_user( array( 'user_login' => 'reader' . wp_rand( 1000, 99999 ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$set( array( 'user_mark' => 1 ) );
wp_set_current_user( $user );
$GLOBALS['wp_query'] = new WP_Query( array( 'p' => $article ) ); // phpcs:ignore
if ( 'user' === PNCP_Mark::mode() ) {
	PNCP_Mark::private_page();
	t( 'M1 page cache plugins are told not to keep a page with a user name', defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
} else {
	t( 'M1 the mark is on for a subscriber', false, PNCP_Mark::mode() );
}
wp_set_current_user( 0 );
t( 'M1 WP Rocket does not delay the mark', in_array( 'pncpMark', apply_filters( 'rocket_delay_js_exclusions', array() ), true ) );

/* ---------- N1: a deleted site of a network ---------- */
$tables = apply_filters( 'wpmu_drop_tables', array(), 1 );
$have   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'pncp_' ) . '%' ) );
t( 'N1 every ScrapeLock table goes with the site', $have && ! array_diff( $have, $tables ), implode( ' ', array_diff( $have, $tables ) ) );

/* ---------- A1: the tester, WordPress in a folder ---------- */
$folder = static function () { return 'https://example.com/sub'; };
add_filter( 'pre_option_home', $folder );
$got = array();
foreach ( array( '/sub/shop/', '/shop/', '/sub', '/sub?a=1', '/subway/' ) as $address ) {
	$got[] = call( 'PNCP_Tester', 'address_url', $address );
}
remove_filter( 'pre_option_home', $folder );
t( 'A1 an address typed with the folder is not given it twice', array( 'https://example.com/sub/shop/', 'https://example.com/sub/shop/', 'https://example.com/sub/', 'https://example.com/sub/?a=1', 'https://example.com/sub/subway/' ) === $got, wp_json_encode( $got ) );

/* ---------- Clean up ---------- */
foreach ( $ids as $id ) {
	wp_delete_attachment( $id, true );
}
wp_delete_post( $article, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user );
array_map( 'unlink', (array) glob( get_temp_dir() . 'photo3143-*' ) );
update_option( PNCP_OPTION, $before );
PNCP_Options::flush();
echo $fails ? "\n$fails FAIL\n" : "\nALL PASS\n";
exit( $fails ? 1 : 0 );
