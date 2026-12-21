<?php
/**
 * 3.14.0: "wp scrapelock report": send the report now, or print its HTML.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The weekly (or monthly) security report: send it now, or print it as HTML.
 */
final class PNCP_Report_Cli {

	/**
	 * Registers "wp scrapelock report" (after "wp scrapelock", see scrapelock.php).
	 */
	public static function init() {
		WP_CLI::add_command( 'scrapelock report', __CLASS__ );
	}

	/**
	 * The period of --period.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return string week | month.
	 */
	private static function period( $assoc_args ) {
		$period = isset( $assoc_args['period'] ) ? (string) $assoc_args['period'] : 'week';
		if ( ! in_array( $period, array( 'week', 'month' ), true ) ) {
			WP_CLI::error( __( 'Unknown --period. Use: week or month.', 'scrapelock' ) );
		}
		return $period;
	}

	/**
	 * Sends the report now (whether the scheduled email is on or not).
	 *
	 * ## OPTIONS
	 *
	 * [--to=<emails>]
	 * : Email addresses, separated by commas. Default: the report's recipients (else the administration email).
	 *
	 * [--period=<period>]
	 * : week (the last 7 days, default) or month (the last 30 days).
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock report send
	 *     wp scrapelock report send --to=client@example.com --period=month
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function send( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		$period = self::period( $assoc_args );
		if ( isset( $assoc_args['to'] ) ) {
			list( $to, $bad ) = PNCP_Report::parse_recipients( (string) $assoc_args['to'] );
			if ( $bad || ! $to ) {
				/* translators: %s: the parts that are not email addresses */
				WP_CLI::error( sprintf( __( 'Not an email address: %s', 'scrapelock' ), $bad ? implode( ', ', $bad ) : (string) $assoc_args['to'] ) );
			}
		} else {
			$to = PNCP_Report::recipients();
		}
		if ( PNCP_Report::send( $to, $period ) ) {
			/* translators: %s: email addresses */
			WP_CLI::success( sprintf( __( 'Sent to %s.', 'scrapelock' ), implode( ', ', $to ) ) );
			return;
		}
		WP_CLI::error( __( 'The email could not be sent.', 'scrapelock' ) );
	}

	/**
	 * Prints the report as a whole HTML page (nothing loaded from elsewhere; the logo inside, as a data: address).
	 *
	 * ## OPTIONS
	 *
	 * [--period=<period>]
	 * : week (default) or month.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrapelock report html > report.html
	 *     wp scrapelock report html --period=month > report.html
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function html( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		$s = PNCP_Report::settings();
		WP_CLI::line( PNCP_Report_Html::document( PNCP_Report_Data::build( self::period( $assoc_args ), true ), $s, PNCP_Report::logo_data_uri( $s ) ) );
	}
}
