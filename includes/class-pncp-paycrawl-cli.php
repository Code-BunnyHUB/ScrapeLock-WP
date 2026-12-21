<?php
/**
 * 3.14.0: wp scrapelock paycrawl token add | list | revoke — the access tokens of Pay per crawl (PNCP_Paycrawl).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages the access tokens that let licensed AI crawlers through the 402 of Pay per crawl. A token is printed only
 * once, when it is made; only its hash is stored.
 */
final class PNCP_Paycrawl_Cli {

	/**
	 * Registers the command (after "wp scrapelock" itself).
	 */
	public static function register() {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'scrapelock paycrawl token', __CLASS__ );
		}
	}

	/**
	 * Makes a new access token and prints it once.
	 *
	 * ## OPTIONS
	 *
	 * [--label=<label>]
	 * : Who the token is for (shown in the list).
	 *
	 * [--porcelain]
	 * : Print only the token.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock paycrawl token add --label="Example AI licensee"
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function add( $args, $assoc_args ) {
		if ( PNCP_Lockdown::is_locked() ) {
			// 3.14.0 review fix: as the other WP-CLI writes, nothing while Lockdown keeps the site locked.
			WP_CLI::error( __( 'The site is locked: the settings cannot be changed until it is unlocked (with the authenticator app).', 'scrapelock' ) );
		}
		$made = PNCP_Paycrawl::add_token( isset( $assoc_args['label'] ) ? (string) $assoc_args['label'] : '' );
		if ( is_wp_error( $made ) ) {
			WP_CLI::error( $made->get_error_message() );
			return;
		}
		if ( ! empty( $assoc_args['porcelain'] ) ) {
			WP_CLI::line( $made['token'] );
			return;
		}
		WP_CLI::line( $made['token'] );
		WP_CLI::success(
			sprintf(
				/* translators: 1: token id, 2: request header name */
				__( 'Token %1$s made. Copy it now: it is not stored and will not be shown again. The crawler sends it in "Authorization: Bearer <token>" or "%2$s: <token>".', 'scrapelock' ),
				$made['id'],
				PNCP_Paycrawl::HEADERS['token']
			)
		);
		$p = PNCP_Paycrawl::settings();
		if ( empty( $p['enabled'] ) || ! PNCP_Paycrawl::agents_in( 'pay' ) ) {
			WP_CLI::warning( __( 'Pay per crawl is off, or no group is set to 402: the token does nothing until one is.', 'scrapelock' ) );
		}
	}

	/**
	 * Lists the access tokens (never the tokens themselves).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) {
		$items = array();
		foreach ( PNCP_Paycrawl::tokens() as $id => $row ) {
			$items[] = array(
				'id'      => $id,
				'label'   => $row['label'],
				'token'   => $row['hint'],
				'created' => $row['created'] ? gmdate( 'Y-m-d H:i:s', $row['created'] ) : '',
			);
		}
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $items, 'id' ) ) );
			return;
		}
		WP_CLI\Utils\format_items( $format, $items, array( 'id', 'label', 'token', 'created' ) );
	}

	/**
	 * Revokes access tokens: they no longer let anyone through.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Token ids (wp scrapelock paycrawl token list).
	 *
	 * @param string[]              $args       Token ids.
	 * @param array<string, string> $assoc_args Options (none).
	 */
	public function revoke( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		if ( PNCP_Lockdown::is_locked() ) {
			// 3.14.0 review fix: as the other WP-CLI writes, nothing while Lockdown keeps the site locked.
			WP_CLI::error( __( 'The site is locked: the settings cannot be changed until it is unlocked (with the authenticator app).', 'scrapelock' ) );
		}
		$missing = 0;
		foreach ( $args as $id ) {
			if ( PNCP_Paycrawl::revoke_token( (string) $id ) ) {
				/* translators: %s: token id */
				WP_CLI::log( sprintf( __( 'Revoked %s.', 'scrapelock' ), $id ) );
			} else {
				++$missing;
				/* translators: %s: token id */
				WP_CLI::warning( sprintf( __( 'No token %s.', 'scrapelock' ), $id ) );
			}
		}
		if ( $missing ) {
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( __( 'Done.', 'scrapelock' ) );
	}
}
