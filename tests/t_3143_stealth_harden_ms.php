<?php
/**
 * ScrapeLock 3.14.3: the sites of a network share one .htaccess (Vulnerable points). Only on a multisite test
 * WordPress; elsewhere it says SKIP. Checks marked * fail on 3.14.2.
 *
 *   WP_DIR=/path/to/multisite php t_3143_stealth_harden_ms.php
 */

$wp_dir = getenv( 'WP_DIR' );
if ( ! $wp_dir ) {
	fwrite( STDERR, "WP_DIR is required\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']   = preg_replace( '#^https?://#', '', (string) getenv( 'BASE' ) );
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $wp_dir . '/wp-load.php';
if ( ! is_multisite() ) {
	echo "SKIP not a network\n";
	exit( 0 );
}
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $extra && ! $ok ? "  [$extra]" : '' ) . "\n";
}
$file  = ABSPATH . '.htaccess';
$orig  = file_exists( $file ) ? file_get_contents( $file ) : null;
$admin = (int) get_users( array( 'blog_id' => 0, 'login__in' => get_super_admins(), 'fields' => 'ID', 'number' => 1 ) )[0];
$local = wpmu_create_user( 't3143local' . wp_rand( 1, 99999 ), wp_generate_password(), 't3143' . wp_rand( 1, 99999 ) . '@example.com' );
$site  = wpmu_create_blog( (string) get_network()->domain, '/t3143-' . wp_rand( 1, 99999 ) . '/', 'T3143', $local );
$GLOBALS['is_apache'] = true;
add_filter( 'pncp_harden_self_test', '__return_true' );
file_put_contents( $file, "# BEGIN WordPress\n# END WordPress\n" );

$on = static function ( $id ) {
	$h                  = PNCP_Hardening::state( true );
	$h['points'][ $id ] = time();
	update_option( PNCP_Hardening::OPTION, $h );
	PNCP_Hardening::state( true );
};
wp_set_current_user( $admin );
$on( 'core_files' );
$r = PNCP_Hardening::write_htaccess();
t( 'the network administrator writes the rules from the main site', true === $r && PNCP_Hardening::htaccess_has_block(), is_wp_error( $r ) ? $r->get_error_message() : '' );
$main = file_get_contents( $file );

switch_to_blog( $site );
PNCP_Hardening::state( true );
wp_set_current_user( $local );
$r = PNCP_Hardening::write_htaccess();
t( '* the administrator of one site does not write the shared .htaccess', is_wp_error( $r ) && file_get_contents( $file ) === $main );
$r = PNCP_Hardening::remove_htaccess();
t( '* nor removes its rules', is_wp_error( $r ) && file_get_contents( $file ) === $main );
$r = PNCP_Hardening::apply( 'xmlrpc' );
t( '* a point of one site is locked there, without touching the shared file', true === $r && PNCP_Hardening::is_applied( 'xmlrpc' ) && file_get_contents( $file ) === $main );
PNCP_Hardening::deactivate();
t( '* ScrapeLock turned off on one site leaves the rules of the main site', file_get_contents( $file ) === $main );
restore_current_blog();
PNCP_Hardening::state( true );
wp_set_current_user( $admin );
PNCP_Hardening::deactivate();
t( 'turned off on the main site, the rules go', ! PNCP_Hardening::htaccess_has_block() );
switch_to_blog( $site );
file_put_contents( $file, $main );
PNCP_Hardening::deactivate();
t( 'rules of a network whose main site wrote none still go', ! PNCP_Hardening::htaccess_has_block() );
restore_current_blog();

delete_option( PNCP_Hardening::OPTION );
delete_option( PNCP_Hardening::HISTORY );
wpmu_delete_blog( $site, true );
wpmu_delete_user( $local );
null === $orig ? unlink( $file ) : file_put_contents( $file, $orig );
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
