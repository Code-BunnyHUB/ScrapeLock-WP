<?php
/**
 * 3.14.0: wp scrapelock hub code | connect <code> | list | refresh | disconnect <site> | revoke <hub>.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * ScrapeLock Sites: connect this site to a hub, or other sites to this hub, and see their status.
 */
final class PNCP_Hub_Cli {

	/**
	 * Makes a one-time connection code for a hub (valid 30 minutes, works once). Paste it on the hub, in
	 * Settings → ScrapeLock Sites or with "wp scrapelock hub connect".
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub code
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function code( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI signature.
		$r = PNCP_Hub::create_code();
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::log( $r['code'] );
		/* translators: %s: date and time */
		WP_CLI::success( sprintf( __( 'Valid until %s, once. Anyone who has it can connect a hub to this site until then.', 'scrapelock' ), wp_date( 'Y-m-d H:i', $r['expires'] ) ) );
	}

	/**
	 * Connects a site to this hub with the code made on that site.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : The connection code.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub connect SLHUB1.eyJ1Ijoi…
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function connect( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$r = PNCP_Hub::connect( isset( $args[0] ) ? (string) $args[0] : '' );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		$site = PNCP_Hub::sites()[ $r ];
		/* translators: 1: site address, 2: site id */
		WP_CLI::success( sprintf( __( 'Connected: %1$s (%2$s).', 'scrapelock' ), (string) $site['home'], $r ) );
	}

	/**
	 * Lists the sites this hub watches with their last status, or with --hubs the hubs that may read this site.
	 *
	 * ## OPTIONS
	 *
	 * [--hubs]
	 * : The hubs that may read this site instead.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub list
	 *     wp scrapelock hub list --hubs
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$rows   = array();
		if ( ! empty( $assoc_args['hubs'] ) ) {
			$seen = PNCP_Hub::seen();
			foreach ( PNCP_Hub::site_config()['hubs'] as $id => $hub ) {
				$rows[] = array(
					'id'        => $id,
					'name'      => (string) $hub['name'],
					'url'       => (string) $hub['url'],
					'connected' => $hub['created'] ? wp_date( 'Y-m-d H:i', (int) $hub['created'] ) : '',
					'last_read' => isset( $seen[ $id ] ) ? wp_date( 'Y-m-d H:i', $seen[ $id ] ) : '',
					'allowed'   => implode( ',', array_merge( array_keys( array_filter( $hub['perms'] ) ), $hub['ips'] ? array( 'ips' ) : array() ) ),
				);
			}
			WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'name', 'url', 'connected', 'last_read', 'allowed' ) );
			return;
		}
		$status = PNCP_Hub::statuses();
		foreach ( PNCP_Hub::sites() as $id => $site ) {
			$entry  = isset( $status[ $id ] ) && is_array( $status[ $id ] ) ? $status[ $id ] : array();
			$d      = ! empty( $entry['data'] ) ? $entry['data'] : array();
			$a      = PNCP_Hub::assess( $entry );
			$rows[] = array(
				'id'          => $id,
				'site'        => (string) $site['home'],
				'status'      => $a['level'],
				'version'     => $d ? (string) $d['version'] : '',
				'protection'  => $d ? ( empty( $d['enabled'] ) ? 'off' : ( ! empty( $d['monitor'] ) ? 'monitor' : 'on' ) ) : '',
				'emergency'   => $d && (int) $d['emergency_until'] > time() ? wp_date( 'Y-m-d H:i', (int) $d['emergency_until'] ) : '',
				'lockdown'    => $d ? (string) $d['lockdown'] : '',
				'blocked_24h' => $d ? (int) $d['blocked_24h'] : '',
				'blocked_7d'  => $d ? (int) $d['blocked_7d'] : '',
				'vulnerable'  => $d ? (int) $d['vulnerable_open'] . '/' . (int) $d['vulnerable_all'] : '',
				'last_seen'   => ! empty( $entry['seen'] ) ? wp_date( 'Y-m-d H:i', (int) $entry['seen'] ) : '',
				'problems'    => implode( ' | ', $a['problems'] ),
			);
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'site', 'status', 'version', 'protection', 'emergency', 'lockdown', 'blocked_24h', 'blocked_7d', 'vulnerable', 'last_seen', 'problems' ) );
	}

	/**
	 * Reads the status of every connected site now (8 seconds at most each, 60 for all).
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub refresh
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function refresh( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI signature.
		$r = PNCP_Hub::refresh_all( 60 );
		/* translators: 1: sites refreshed, 2: sites that failed, 3: sites left for later */
		$text = sprintf( __( 'Refreshed: %1$d. Failed: %2$d. Left for the next refresh: %3$d.', 'scrapelock' ), $r['done'], $r['failed'], $r['left'] );
		if ( $r['failed'] || $r['left'] ) {
			WP_CLI::warning( $text );
			return;
		}
		WP_CLI::success( $text );
	}

	/**
	 * Disconnects a site from this hub (and asks the site to remove this hub's key).
	 *
	 * ## OPTIONS
	 *
	 * <site>
	 * : The site's id (or its start), home address or host.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub disconnect example.com
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function disconnect( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$id = PNCP_Hub::find_site( isset( $args[0] ) ? (string) $args[0] : '' );
		if ( '' === $id ) {
			WP_CLI::error( __( 'No such site (or more than one matches).', 'scrapelock' ) );
		}
		$r = PNCP_Hub::disconnect( $id );
		if ( is_wp_error( $r ) ) {
			if ( in_array( $r->get_error_code(), array( 'scrapelock_hub_unknown', 'scrapelock_hub_locked' ), true ) ) {
				WP_CLI::error( $r->get_error_message() );
			}
			/* translators: %s: error message */
			WP_CLI::warning( sprintf( __( 'Removed here, but the site could not be told (%s): revoke this hub on the site too.', 'scrapelock' ), $r->get_error_message() ) );
			return;
		}
		WP_CLI::success( __( 'Disconnected on both sides.', 'scrapelock' ) );
	}

	/**
	 * Removes a hub from this site: it can no longer read it.
	 *
	 * ## OPTIONS
	 *
	 * <hub>
	 * : The hub's id (see "wp scrapelock hub list --hubs").
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock hub revoke 3f2a…
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function revoke( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$want  = isset( $args[0] ) ? strtolower( (string) $args[0] ) : '';
		$found = array();
		foreach ( array_keys( PNCP_Hub::site_config()['hubs'] ) as $id ) {
			if ( '' !== $want && 0 === strpos( $id, $want ) ) {
				$found[] = $id;
			}
		}
		if ( 1 !== count( $found ) ) {
			WP_CLI::error( __( 'No such hub (or more than one matches).', 'scrapelock' ) );
		}
		$r = PNCP_Hub::revoke_hub( $found[0] );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success( __( 'The hub can no longer read this site.', 'scrapelock' ) );
	}
}
