<?php // Test sites only: what admin.mjs asks for (administrators).
add_action( 'wp_loaded', function () {
	if ( empty( $_GET['sl_test'] ) || ! current_user_can( 'manage_options' ) ) { return; }
	if ( 'settings' === $_GET['sl_test'] ) { wp_send_json( PNCP_Options::stored() ); }
	global $wp_filter; $o = array( 'ajax' => array(), 'post' => array(), 'rest' => array() );
	foreach ( array_keys( $wp_filter ) as $h ) { if ( preg_match( '/^wp_ajax_(pncp.*)$/', $h, $m ) ) { $o['ajax'][] = $m[1]; } if ( preg_match( '/^admin_post_(pncp.*)$/', $h, $m ) ) { $o['post'][] = $m[1]; } }
	foreach ( rest_get_server()->get_routes() as $r => $hs ) { if ( preg_match( '#scrapelock|pncp#i', $r ) ) { foreach ( $hs as $h ) { $o['rest'][] = array( $r, key( $h['methods'] ) ); } } }
	wp_send_json( $o );
} );
add_action( 'plugins_loaded', function () { if ( ! empty( $_GET['sl_test'] ) && class_exists( 'PNCP_Admin' ) ) { foreach ( glob( WP_PLUGIN_DIR . '/scrapelock/includes/class-pncp-*.php' ) as $f ) { if ( preg_match_all( "/add_action\(\s*'(wp_ajax_|admin_post_)(pncp[a-z_]+)'/", file_get_contents( $f ), $m ) ) { foreach ( $m[2] as $i => $a ) { if ( ! has_action( $m[1][ $i ] . $a ) ) { add_action( $m[1][ $i ] . $a, '__return_null' ); } } } } } }, 1 );
