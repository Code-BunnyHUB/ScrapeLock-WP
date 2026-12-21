<?php
/**
 * 3.14.0: wp scrapelock copies scan | list | notice <id> | status <id> <status> (PNCP_Copyfind).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies of the site's posts found elsewhere, and DMCA notices.
 */
final class PNCP_Copyfind_Cli {

	/**
	 * Fingerprints the posts that have none and, when a search key and engine ID are saved, runs one search
	 * within the same limits as the weekly event.
	 *
	 * ## OPTIONS
	 *
	 * [--fingerprints-only]
	 * : Only compute the missing fingerprints; no search.
	 *
	 * [--limit=<n>]
	 * : Posts to fingerprint at most (default 500).
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock copies scan
	 *     wp scrapelock copies scan --fingerprints-only
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function scan( $args, $assoc_args ) {
		PNCP_Copyfind::mark_used();
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 500;
		$done  = PNCP_Copyfind::fill_missing( $limit );
		/* translators: %d: number of posts */
		WP_CLI::log( sprintf( __( 'Fingerprints computed: %d.', 'scrapelock' ), $done ) );
		if ( ! empty( $assoc_args['fingerprints-only'] ) ) {
			return;
		}
		if ( '' === PNCP_Copyfind::api_key() || '' === (string) PNCP_Copyfind::settings()['cx'] ) {
			WP_CLI::log( __( 'No search API key and engine ID: use the search links under Tools → Find copies.', 'scrapelock' ) );
			return;
		}
		$result = PNCP_Copyfind::scan( true );
		/* translators: 1: queries, 2: pages found */
		WP_CLI::log( sprintf( __( 'Queries: %1$d, pages found: %2$d.', 'scrapelock' ), $result['queries'], $result['found'] ) );
		if ( '' !== $result['message'] ) {
			WP_CLI::warning( $result['message'] );
		}
	}

	/**
	 * Lists the copies found.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : new, ignored, sent or removed.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count (default table).
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) {
		$status = isset( $assoc_args['status'] ) ? sanitize_key( $assoc_args['status'] ) : '';
		if ( '' !== $status && ! isset( PNCP_Copyfind::statuses()[ $status ] ) ) {
			WP_CLI::error( __( 'Unknown status. Use new, ignored, sent or removed.', 'scrapelock' ) );
		}
		$items = array();
		foreach ( PNCP_Copyfind::findings( $status ) as $row ) {
			$items[] = array(
				'id'         => (int) $row['id'],
				'status'     => (string) $row['status'],
				'url'        => (string) $row['url'],
				'post_id'    => (int) $row['post_id'],
				'phrase'     => (string) $row['phrase'],
				'first_seen' => gmdate( 'Y-m-d', (int) $row['first_seen'] ),
				'source'     => (string) $row['source'],
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $items, array( 'id', 'status', 'url', 'post_id', 'phrase', 'first_seen', 'source' ) );
	}

	/**
	 * Prints the DMCA notice of a copy (nothing is sent).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID of the copy (wp scrapelock copies list).
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function notice( $args, $assoc_args ) {
		$row = PNCP_Copyfind::finding( isset( $args[0] ) ? (int) $args[0] : 0 );
		if ( ! $row ) {
			WP_CLI::error( __( 'No copy with this ID.', 'scrapelock' ) );
		}
		WP_CLI::line( PNCP_Copyfind::notice( (array) $row ) );
	}

	/**
	 * Changes the status of a copy.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID of the copy.
	 *
	 * <status>
	 * : new, ignored, sent or removed.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		if ( ! PNCP_Copyfind::set_status( isset( $args[0] ) ? (int) $args[0] : 0, isset( $args[1] ) ? sanitize_key( $args[1] ) : '' ) ) {
			WP_CLI::error( __( 'No copy with this ID, or an unknown status.', 'scrapelock' ) );
		}
		WP_CLI::success( __( 'Status changed.', 'scrapelock' ) );
	}

	/**
	 * Adds a copy found by hand.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : Address of the copy.
	 *
	 * [--post=<id>]
	 * : ID of the original post.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function add( $args, $assoc_args ) {
		$id = PNCP_Copyfind::add_finding( isset( $args[0] ) ? $args[0] : '', isset( $assoc_args['post'] ) ? (int) $assoc_args['post'] : 0 );
		if ( ! $id ) {
			WP_CLI::error( __( 'Not added: not a web address, or an address of this site or of the allow list.', 'scrapelock' ) );
		}
		/* translators: %d: ID */
		WP_CLI::success( sprintf( __( 'Added as #%d.', 'scrapelock' ), $id ) );
	}
}
