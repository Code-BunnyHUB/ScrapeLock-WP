<?php
/**
 * 3.14.0: wp scrapelock asn update | status | lookup <ip> (PNCP_Asn).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The hosting providers' networks (ASN lists).
 */
final class PNCP_Asn_Cli {

	/**
	 * Downloads the IP to ASN database now and rebuilds the lookup tables (the previous copy stays on failure).
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : iplocate or dbip (default: the one in the settings).
	 *
	 * [--file=<path>]
	 * : Import a file already downloaded (IPLocate: ip-to-asn.csv.zip; DB-IP: dbip-asn-lite-*.csv.gz) instead.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock asn update
	 *     wp scrapelock asn update --file=ip-to-asn.csv.zip
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function update( $args, $assoc_args ) {
		if ( empty( PNCP_Asn::settings()['enabled'] ) ) {
			WP_CLI::warning( __( 'The option is off: the tables are built when it is turned on.', 'scrapelock' ) );
		}
		$source = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : (string) PNCP_Asn::settings()['source'];
		if ( ! isset( PNCP_Asn::sources()[ $source ] ) ) {
			WP_CLI::error( __( 'Unknown source: use iplocate or dbip.', 'scrapelock' ) );
		}
		if ( isset( $assoc_args['file'] ) ) {
			$data = PNCP_Asn::import_file( (string) $assoc_args['file'], PNCP_Asn::sources()[ $source ]['format'] );
			if ( is_wp_error( $data ) ) {
				WP_CLI::error( $data->get_error_message() );
			}
			PNCP_Asn::store( $data, $source, (string) $assoc_args['file'] );
		} else {
			$result = PNCP_Asn::update( $source );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
		}
		$state = PNCP_Asn::state();
		/* translators: 1: number of networks, 2: number of IPv4 ranges, 3: number of IPv6 ranges, 4: ranges in use */
		WP_CLI::success( sprintf( __( '%1$s networks, %2$s IPv4 and %3$s IPv6 ranges; %4$s ranges in use.', 'scrapelock' ), $state['asns'], $state['v4'], $state['v6'], $state['records'] ) );
	}

	/**
	 * Shows the settings and the state of the download.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		$s     = PNCP_Asn::settings();
		$state = PNCP_Asn::state();
		$data  = array(
			'enabled'  => (int) $s['enabled'],
			'groups'   => implode( ',', PNCP_Asn::groups() ),
			'action'   => (string) $s['action'],
			'limit'    => (int) $s['limit'],
			'allow'    => str_replace( "\n", ',', (string) $s['allow'] ),
			'source'   => (string) $s['source'],
			'updated'  => $state['updated'] ? gmdate( 'Y-m-d H:i:s', $state['updated'] ) . ' UTC' : '',
			'file'     => $state['file'],
			'networks' => $state['asns'],
			'ipv4'     => $state['v4'],
			'ipv6'     => $state['v6'],
			'in_use'   => $state['records'],
			'error'    => $state['error'],
			'next'     => wp_next_scheduled( PNCP_Asn::CRON ) ? gmdate( 'Y-m-d H:i:s', (int) wp_next_scheduled( PNCP_Asn::CRON ) ) . ' UTC' : '',
		);
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		$rows = array();
		foreach ( $data as $key => $value ) {
			$rows[] = array(
				'key'   => $key,
				'value' => (string) $value,
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Which provider's network an IP is in (from the tables in use).
	 *
	 * ## OPTIONS
	 *
	 * <ip>
	 * : The IP address.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock asn lookup 5.9.0.1
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function lookup( $args, $assoc_args ) {
		$ip = PNCP_Ip::normalize( isset( $args[0] ) ? (string) $args[0] : '' );
		if ( '' === $ip ) {
			WP_CLI::error( __( 'Not an IP address.', 'scrapelock' ) );
		}
		$t0   = microtime( true );
		$hit  = PNCP_Asn::lookup( $ip );
		$time = round( ( microtime( true ) - $t0 ) * 1000, 3 );
		$data = array(
			'ip'         => $ip,
			'asn'        => null === $hit ? '' : 'AS' . $hit['asn'],
			'provider'   => null === $hit ? '' : $hit['label'],
			'org'        => null === $hit ? '' : $hit['org'],
			'group'      => null === $hit ? '' : $hit['group'],
			'datacenter' => PNCP_Ip::datacenter( $ip ),
			'applies'    => null !== $hit && ! empty( PNCP_Asn::settings()['enabled'] ) ? (string) PNCP_Asn::settings()['action'] : '',
			'ms'         => $time,
		);
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		if ( null === $hit ) {
			/* translators: %s: IP address */
			WP_CLI::line( sprintf( __( '%s is in none of the chosen providers\' networks.', 'scrapelock' ), $ip ) );
			return;
		}
		/* translators: 1: IP address, 2: provider, 3: ASN, 4: organization */
		WP_CLI::line( sprintf( __( '%1$s: %2$s (AS%3$s, %4$s)', 'scrapelock' ), $ip, $hit['label'], $hit['asn'], $hit['org'] ) );
	}
}
