<?php // Test sites only: settings.mjs changes the settings and asks for values with this (key in the address, closed network).
add_action( 'plugins_loaded', function () {
	if ( ! isset( $_POST['sl_t'] ) || 'k3142' !== ( $_GET['sl_key'] ?? '' ) || ! class_exists( 'PNCP_Options' ) ) { return; }
	$run = function () { global $wpdb; // phpcs:ignore
		$d = json_decode( wp_unslash( $_POST['sl_t'] ), true );
		if ( isset( $d['set'] ) ) { update_option( PNCP_OPTION, array_merge( PNCP_Options::defaults(), $d['set'] ) ); PNCP_Options::flush(); }
		$r = null;
		if ( isset( $d['eval'] ) ) { ob_start(); $r = eval( $d['eval'] ); ob_end_clean(); }
		wp_send_json( array( 'r' => $r ) );
	};
	did_action( 'init' ) ? $run() : add_action( 'init', $run, 1000 );
}, -50 );
// No DNS and no country database in the closed network: a definite "no PTR record", and a country from a test header.
add_filter( 'pncp_reverse_dns', function ( $r, $ip ) { return false; }, 10, 2 );
add_filter( 'pncp_visitor_country', function ( $c ) { return isset( $_SERVER['HTTP_X_TEST_COUNTRY'] ) ? $_SERVER['HTTP_X_TEST_COUNTRY'] : $c; } );
