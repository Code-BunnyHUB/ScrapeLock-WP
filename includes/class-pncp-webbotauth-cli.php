<?php
/**
 * 3.14.0: WP-CLI "wp scrapelock webbotauth <status|refresh|verify>" (PNCP_Webbotauth): the agents and their keys,
 * fetch the keys now, and check a raw HTTP request saved in a file.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Signed AI agents on the command line.
 */
final class PNCP_Webbotauth_Cli {

	/**
	 * The subcommands.
	 */
	const SUBCOMMANDS = array( 'status', 'refresh', 'verify' );

	/**
	 * Most bytes of a request file read.
	 */
	const MAX_FILE = 65536;

	/**
	 * Registers the command (after WordPress loaded, when "wp scrapelock" exists).
	 */
	public static function register() {
		WP_CLI::add_command(
			'scrapelock webbotauth',
			array( __CLASS__, 'cli' ),
			array(
				'shortdesc' => __( 'Signed AI agents (Web Bot Auth): status, fetch the keys, check a saved request.', 'scrapelock' ),
				'synopsis'  => array(
					array(
						'type'        => 'positional',
						'name'        => 'subcommand',
						'description' => 'status | refresh | verify',
						'optional'    => true,
						'default'     => 'status',
					),
					array(
						'type'        => 'positional',
						'name'        => 'file',
						'description' => __( 'For verify: a file with the raw HTTP request (request line, headers).', 'scrapelock' ),
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'scheme',
						'description' => __( 'For verify: http or https (default https).', 'scrapelock' ),
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'now',
						'description' => __( 'For verify: the time to check against (Unix time; default now).', 'scrapelock' ),
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'base',
						'description' => __( 'For verify: also print the signature base.', 'scrapelock' ),
						'optional'    => true,
					),
				),
				'longdesc'  => "## EXAMPLES\n\n    wp scrapelock webbotauth status\n    wp scrapelock webbotauth refresh\n    wp scrapelock webbotauth verify request.txt --base",
			)
		);
	}

	/**
	 * Runs a subcommand.
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public static function cli( $args, $assoc_args ) {
		$sub = isset( $args[0] ) ? (string) $args[0] : 'status';
		if ( ! in_array( $sub, self::SUBCOMMANDS, true ) ) {
			/* translators: %s: list of subcommands */
			WP_CLI::error( sprintf( __( 'Unknown subcommand. Use: %s.', 'scrapelock' ), implode( ', ', self::SUBCOMMANDS ) ) );
		}
		if ( 'status' === $sub ) {
			self::status();
		} elseif ( 'refresh' === $sub ) {
			self::refresh();
		} else {
			self::verify( isset( $args[1] ) ? (string) $args[1] : '', $assoc_args );
		}
	}

	/**
	 * The settings, the agents and their keys.
	 */
	private static function status() {
		$c = PNCP_Webbotauth::settings();
		WP_CLI::log( sprintf( '%s: %s', __( 'Signed AI agents', 'scrapelock' ), $c['enabled'] ? __( 'on', 'scrapelock' ) : __( 'off', 'scrapelock' ) ) );
		$labels = PNCP_Webbotauth::policy_labels();
		WP_CLI::log( sprintf( '%s: %s', __( 'Policy', 'scrapelock' ), $labels[ $c['policy'] ] ) );
		$state = PNCP_Webbotauth::state();
		$rows  = array();
		foreach ( PNCP_Webbotauth::hosts( $c ) as $host ) {
			$row    = isset( $state[ $host ] ) && is_array( $state[ $host ] ) ? $state[ $host ] : array();
			$rows[] = array(
				'agent'   => $host,
				'keys'    => empty( $row['keys'] ) ? 0 : count( (array) $row['keys'] ),
				'key_ids' => empty( $row['keys'] ) ? '' : implode( ' ', array_keys( (array) $row['keys'] ) ),
				'fetched' => empty( $row['fetched'] ) ? '-' : gmdate( 'Y-m-d H:i', (int) $row['fetched'] ) . ' UTC',
				'error'   => empty( $row['error'] ) ? '' : (string) $row['error'],
			);
		}
		if ( ! $rows ) {
			WP_CLI::log( __( 'No agent is turned on.', 'scrapelock' ) );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'agent', 'keys', 'key_ids', 'fetched', 'error' ) );
	}

	/**
	 * Fetches the keys of every agent turned on, now.
	 */
	private static function refresh() {
		if ( ! PNCP_Webbotauth::hosts() ) {
			WP_CLI::warning( __( 'No agent is turned on.', 'scrapelock' ) );
			return;
		}
		$failed = false;
		foreach ( PNCP_Webbotauth::refresh_lines( PNCP_Webbotauth::refresh( true ) ) as $line ) {
			if ( 'error' === $line[0] ) {
				$failed = true;
				WP_CLI::warning( $line[1] );
			} else {
				WP_CLI::log( $line[1] );
			}
		}
		if ( $failed ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Checks a raw HTTP request saved in a file, against the stored keys of the agents turned on. The nonce is not
	 * recorded.
	 *
	 * @param string                $file       File.
	 * @param array<string, string> $assoc_args Options.
	 */
	private static function verify( $file, $assoc_args ) {
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			WP_CLI::error( __( 'Give a readable file with the raw HTTP request.', 'scrapelock' ) );
		}
		$text = (string) file_get_contents( $file, false, null, 0, self::MAX_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file named on the command line.
		$req  = self::parse_raw( $text, isset( $assoc_args['scheme'] ) && 'http' === $assoc_args['scheme'] ? 'http' : 'https' );
		if ( null === $req ) {
			WP_CLI::error( __( 'The file does not start with an HTTP request line (e.g. GET / HTTP/1.1).', 'scrapelock' ) );
		}
		$opt = array( 'replay' => false );
		if ( isset( $assoc_args['now'] ) ) {
			$opt['now'] = (int) $assoc_args['now'];
		}
		$result = PNCP_Webbotauth::verify( $req, PNCP_Webbotauth::stored_keys(), $opt );
		if ( ! empty( $assoc_args['base'] ) && '' !== $result['base'] ) {
			WP_CLI::log( __( 'Signature base:', 'scrapelock' ) );
			WP_CLI::log( $result['base'] );
		}
		if ( $result['ok'] ) {
			/* translators: 1: agent domain, 2: key id */
			WP_CLI::success( sprintf( __( 'Valid signature of %1$s (key %2$s).', 'scrapelock' ), $result['agent'], $result['keyid'] ) );
			return;
		}
		$labels = PNCP_Webbotauth::error_labels();
		$why    = isset( $labels[ $result['error'] ] ) ? $labels[ $result['error'] ] : $result['error'];
		/* translators: %s: reason */
		WP_CLI::error( sprintf( __( 'Not a valid signature: %s.', 'scrapelock' ), $why . ( '' !== $result['agent'] ? ' (' . $result['agent'] . ')' : '' ) ) );
	}

	/**
	 * A raw HTTP/1.x request (request line, header lines; the body is ignored) as PNCP_Webbotauth::verify() takes it.
	 * Repeated header lines are joined with ", ", as PHP joins them.
	 *
	 * @param string $text   Text.
	 * @param string $scheme http or https.
	 * @return array{method:string, scheme:string, authority:string, uri:string, headers:array<string, string>}|null
	 */
	public static function parse_raw( $text, $scheme = 'https' ) {
		$lines = preg_split( '/\r?\n/', ltrim( (string) $text ) );
		if ( ! $lines || ! preg_match( '#^([A-Z]+)\s+(\S+)\s+HTTP/\d(?:\.\d)?$#', trim( (string) array_shift( $lines ) ), $m ) ) {
			return null;
		}
		$headers = array();
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				break;
			}
			$pos = strpos( $line, ':' );
			if ( false === $pos ) {
				continue;
			}
			$name  = strtolower( trim( substr( $line, 0, $pos ) ) );
			$value = trim( substr( $line, $pos + 1 ) );
			// PHP's $_SERVER keeps Host and joins other repeated headers with ", ".
			$headers[ $name ] = isset( $headers[ $name ] ) && 'host' !== $name ? $headers[ $name ] . ', ' . $value : $value;
		}
		$uri = $m[2];
		if ( preg_match( '#^https?://([^/]+)(/.*)?$#i', $uri, $abs ) ) {
			// An absolute target: its authority, unless a Host header says otherwise.
			$headers['host'] = isset( $headers['host'] ) ? $headers['host'] : $abs[1];
			$uri             = isset( $abs[2] ) ? $abs[2] : '/';
		}
		return array(
			'method'    => $m[1],
			'scheme'    => $scheme,
			'authority' => isset( $headers['host'] ) ? $headers['host'] : '',
			'uri'       => $uri,
			'headers'   => $headers,
		);
	}
}
