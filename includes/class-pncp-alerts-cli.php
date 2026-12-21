<?php
/**
 * 3.14.0: WP-CLI for the alerts (PNCP_Alerts): `wp scrapelock alerts status | test <channel> | send`.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alerts to email, Telegram, Slack and webhooks.
 */
final class PNCP_Alerts_Cli {

	/**
	 * Shows the channels (secrets masked), their last delivery, the events and the queue.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default), json or yaml.
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		$s       = PNCP_Alerts::settings();
		$secrets = PNCP_Alerts::secrets();
		$status  = PNCP_Alerts_Send::status();
		$rows    = array();
		foreach ( PNCP_Alerts::CHANNELS as $ch ) {
			$row    = isset( $status[ $ch ] ) ? $status[ $ch ] : array();
			$target = '';
			switch ( $ch ) {
				case 'email':
					$target = PNCP_Alerts::email_recipients( $s );
					break;
				case 'telegram':
					$target = trim( PNCP_Alerts_Send::mask( $secrets['telegram_token'] ) . ' ' . (string) $s['channels']['telegram']['chat_id'] );
					break;
				case 'slack':
					$target = PNCP_Alerts_Send::mask( $secrets['slack_url'] );
					break;
				case 'webhook':
					$target = PNCP_Alerts_Send::mask( $secrets['webhook_url'] ) . ( '' !== $secrets['webhook_secret'] ? ' (signed)' : '' );
					break;
			}
			$rows[] = array(
				'channel'    => $ch,
				'on'         => empty( $s['channels'][ $ch ]['on'] ) ? 'no' : 'yes',
				'set_up'     => PNCP_Alerts::configured( $ch, $s, $secrets ) ? 'yes' : 'no',
				'target'     => $target,
				'last'       => empty( $row['at'] ) ? '' : wp_date( 'Y-m-d H:i', (int) $row['at'] ),
				'last_ok'    => isset( $row['ok'] ) ? ( $row['ok'] ? 'ok' : 'failed' ) : '',
				'last_error' => isset( $row['error'] ) ? (string) $row['error'] : '',
			);
		}
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		WP_CLI\Utils\format_items( $format, $rows, array( 'channel', 'on', 'set_up', 'target', 'last', 'last_ok', 'last_error' ) );
		if ( 'table' === $format ) {
			$events = array_keys( array_filter( $s['events'] ) );
			$queue  = PNCP_Alerts::queue();
			WP_CLI::log( 'Events: ' . ( $events ? implode( ', ', $events ) : '-' ) );
			WP_CLI::log( sprintf( 'Waiting time: %d min, at most %d messages per hour and channel.', (int) $s['dedupe'], (int) $s['per_hour'] ) );
			WP_CLI::log( sprintf( 'Queue: %d waiting, %d dropped.', count( $queue['items'] ), (int) $queue['dropped'] ) );
		}
	}

	/**
	 * Sends a test message to a channel now (it must be set up; it need not be on).
	 *
	 * ## OPTIONS
	 *
	 * <channel>
	 * : email, telegram, slack or webhook.
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function test( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$ch = isset( $args[0] ) ? sanitize_key( $args[0] ) : '';
		if ( ! in_array( $ch, PNCP_Alerts::CHANNELS, true ) ) {
			WP_CLI::error( 'Channel: email, telegram, slack or webhook.' );
		}
		$result = PNCP_Alerts::send_test( $ch );
		if ( true === $result ) {
			WP_CLI::success( sprintf( 'Test message sent to %s.', $ch ) );
			return;
		}
		WP_CLI::error( sprintf( 'Not sent to %s: %s', $ch, $result->get_error_message() ) );
	}

	/**
	 * Sends what waits in the queue now (as the scheduled run does).
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function send( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$sent = PNCP_Alerts::process();
		WP_CLI::success( sprintf( '%d message(s) delivered; %d waiting.', $sent, count( PNCP_Alerts::queue()['items'] ) ) );
	}
}
