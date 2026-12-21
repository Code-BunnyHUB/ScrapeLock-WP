<?php
/**
 * 3.14.0: the "Report" tab (Records group): the report of the last 7 or 30 days as the email shows it, "Print /
 * Save as PDF" (the browser's own print to PDF, with a print style sheet), the settings of the scheduled email
 * (off by default) with the optional white label, and "Send now to me".
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report tab.
 */
final class PNCP_Report_Admin {

	/**
	 * Registers the hooks (wp-admin only).
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Is this the Report tab?
	 *
	 * @param string $hook Page hook.
	 * @return bool
	 */
	private static function ours( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects the assets.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return 'settings_page_scrapelock' === $hook && 'report' === $tab;
	}

	/**
	 * The style sheet (screen and print), the script and the media library, on the Report tab only.
	 *
	 * @param string $hook Page hook.
	 */
	public static function assets( $hook ) {
		if ( ! self::ours( $hook ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'pncp-report', PNCP_URL . 'assets/css/report.css', array(), PNCP_VERSION );
		wp_enqueue_script( 'pncp-report', PNCP_URL . 'assets/js/report.js', array( 'jquery' ), PNCP_VERSION, true );
		wp_localize_script(
			'pncp-report',
			'pncpReport',
			array(
				'choose' => __( 'Choose the logo', 'scrapelock' ),
				'use'    => __( 'Use this image', 'scrapelock' ),
			)
		);
	}

	/**
	 * The period shown (GET, read only).
	 *
	 * @return string week | month.
	 */
	private static function period() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view filter.
		return isset( $_GET['pncp_report_period'] ) && 'month' === sanitize_key( wp_unslash( $_GET['pncp_report_period'] ) ) ? 'month' : 'week';
	}

	/**
	 * The content of the tab.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = PNCP_Report::settings();
		$period = self::period();
		// "Refresh": counted again (with a nonce: it runs the queries at once).
		if ( isset( $_GET['pncp_report_refresh'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'pncp_report_refresh' ) ) {
			PNCP_Report_Data::flush();
		}
		$data   = PNCP_Report_Data::build( $period );
		$notice = PNCP_Report::take_notice();
		if ( $notice ) {
			printf( '<div class="notice notice-%1$s is-dismissible pncp-report-notice"><p>%2$s</p></div>', esc_attr( in_array( $notice[0], array( 'success', 'error', 'warning' ), true ) ? $notice[0] : 'info' ), esc_html( $notice[1] ) );
		}
		echo '<div class="pncp-report" id="pncp-report">';
		self::render_controls( $period, $data );
		echo '<div class="pncp-report__sheet" id="pncp-report-sheet">';
		echo PNCP_Report_Html::fragment( $data, $s, PNCP_Report::logo_data_uri( $s ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Report_Html.
		echo '</div>';
		self::render_settings( $s );
		echo '</div>';
	}

	/**
	 * Period, refresh, print.
	 *
	 * @param string               $period Period shown.
	 * @param array<string, mixed> $data   Report.
	 */
	private static function render_controls( $period, $data ) {
		$periods = array(
			'week'  => __( 'Last 7 days', 'scrapelock' ),
			'month' => __( 'Last 30 days', 'scrapelock' ),
		);
		echo '<div class="pncp-report__controls">';
		echo '<span class="pncp-report__periods" role="group" aria-label="' . esc_attr__( 'Period', 'scrapelock' ) . '">';
		foreach ( $periods as $key => $label ) {
			printf(
				'<a class="button%1$s" href="%2$s"%3$s>%4$s</a> ',
				$key === $period ? ' button-primary' : '',
				esc_url( PNCP_Report::tab_url( array( 'pncp_report_period' => $key ) ) ),
				$key === $period ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</span>';
		printf(
			'<a class="button" href="%1$s">%2$s</a> ',
			esc_url(
				wp_nonce_url(
					PNCP_Report::tab_url(
						array(
							'pncp_report_period'  => $period,
							'pncp_report_refresh' => '1',
						)
					),
					'pncp_report_refresh'
				)
			),
			esc_html__( 'Refresh', 'scrapelock' )
		);
		echo '<button type="button" class="button button-primary" id="pncp-report-print">' . esc_html__( 'Print / Save as PDF', 'scrapelock' ) . '</button> ';
		printf(
			'<a class="button" href="%1$s" target="_blank" rel="noopener">%2$s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'pncp_report_view',
							'period' => $period,
						),
						admin_url( 'admin-post.php' )
					),
					'pncp_report_view'
				)
			),
			esc_html__( 'Open as a page of its own', 'scrapelock' )
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: date and time */
				__( 'Counted on %s (kept 10 minutes). The PDF is made by your browser: in the print window choose “Save as PDF” as the printer.', 'scrapelock' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $data['generated'] )
			)
		) . '</p>';
		echo '</div>';
	}

	/**
	 * The settings of the scheduled email, the white label and "Send now to me".
	 *
	 * @param array<string, mixed> $s Report settings.
	 */
	private static function render_settings( $s ) {
		global $wp_locale;
		$next   = wp_next_scheduled( PNCP_Report::CRON );
		$last   = (int) get_option( PNCP_Report::LAST, 0 );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$logo   = (int) $s['logo_id'] ? (string) wp_get_attachment_image_url( (int) $s['logo_id'], 'medium' ) : '';
		$locked = PNCP_Lockdown::is_locked();
		?>
		<section class="pncp-card pncp-card--wide pncp-report__settings" id="pncp-report-settings" aria-labelledby="pncp-report-settings-title">
			<h2 id="pncp-report-settings-title"><?php esc_html_e( 'Report by email', 'scrapelock' ); ?></h2>
			<p class="description">
				<?php
				if ( PNCP_Report::enabled( $s ) ) {
					echo esc_html(
						sprintf(
							/* translators: 1: email addresses, 2: date and time */
							__( 'On: the report goes to %1$s. Next: %2$s.', 'scrapelock' ),
							implode( ', ', PNCP_Report::recipients( $s ) ),
							$next ? wp_date( $format, (int) $next ) : '–'
						)
					);
				} else {
					esc_html_e( 'Off: no report is sent until you turn it on here.', 'scrapelock' );
				}
				if ( $last ) {
					/* translators: %s: date and time */
					echo ' ' . esc_html( sprintf( __( 'Last sent: %s.', 'scrapelock' ), wp_date( $format, $last ) ) );
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pncp-report__form">
				<input type="hidden" name="action" value="pncp_report_save">
				<?php echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( 'pncp_report_save', '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup. ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Scheduled email', 'scrapelock' ); ?></th>
						<td><label><input type="checkbox" name="pncp_report[enabled]" id="pncp-report-enabled" value="1" <?php checked( PNCP_Report::enabled( $s ) ); ?>> <?php esc_html_e( 'Send the report by email', 'scrapelock' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="pncp-report-period"><?php esc_html_e( 'How often', 'scrapelock' ); ?></label></th>
						<td>
							<select name="pncp_report[period]" id="pncp-report-period">
								<option value="week" <?php selected( 'week', $s['period'] ); ?>><?php esc_html_e( 'Every week (the last 7 days)', 'scrapelock' ); ?></option>
								<option value="month" <?php selected( 'month', $s['period'] ); ?>><?php esc_html_e( 'Every month, on the first chosen weekday (the last 30 days)', 'scrapelock' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pncp-report-weekday"><?php esc_html_e( 'Day and time', 'scrapelock' ); ?></label></th>
						<td>
							<select name="pncp_report[weekday]" id="pncp-report-weekday">
								<?php for ( $pncp_day = 0; $pncp_day < 7; $pncp_day++ ) : ?>
									<option value="<?php echo esc_attr( (string) $pncp_day ); ?>" <?php selected( $pncp_day, (int) $s['weekday'] ); ?>><?php echo esc_html( $wp_locale->get_weekday( $pncp_day ) ); ?></option>
								<?php endfor; ?>
							</select>
							<input type="time" name="pncp_report[time]" id="pncp-report-time" value="<?php echo esc_attr( (string) $s['time'] ); ?>" step="300" aria-label="<?php esc_attr_e( 'Time', 'scrapelock' ); ?>">
							<p class="description">
								<?php
								/* translators: %s: time zone name */
								echo esc_html( sprintf( __( 'In the site\'s time zone (%s, Settings → General).', 'scrapelock' ), wp_timezone_string() ) );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pncp-report-recipients"><?php esc_html_e( 'Send to', 'scrapelock' ); ?></label></th>
						<td>
							<input type="text" class="large-text" name="pncp_report[recipients]" id="pncp-report-recipients" value="<?php echo esc_attr( (string) $s['recipients'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Email addresses separated by commas (up to 20). Empty: the site\'s administration email.', 'scrapelock' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pncp-report-title"><?php esc_html_e( 'Title', 'scrapelock' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" name="pncp_report[title]" id="pncp-report-title" value="<?php echo esc_attr( (string) $s['title'] ); ?>" placeholder="<?php esc_attr_e( 'Security report', 'scrapelock' ); ?>" maxlength="120">
							<p class="description"><?php esc_html_e( 'White label, for agencies that send the report to clients: your own title, logo and footer. With a title or a footer of your own, ScrapeLock is not named in the email.', 'scrapelock' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Logo', 'scrapelock' ); ?></th>
						<td>
							<input type="hidden" name="pncp_report[logo_id]" id="pncp-report-logo-id" value="<?php echo esc_attr( (string) (int) $s['logo_id'] ); ?>">
							<img src="<?php echo esc_url( $logo ); ?>" alt="" id="pncp-report-logo-preview" class="pncp-report__logo"<?php echo '' === $logo ? ' hidden' : ''; ?>>
							<button type="button" class="button" id="pncp-report-logo-choose"><?php esc_html_e( 'Choose from the media library', 'scrapelock' ); ?></button>
							<button type="button" class="button-link" id="pncp-report-logo-remove"<?php echo '' === $logo ? ' hidden' : ''; ?>><?php esc_html_e( 'Remove', 'scrapelock' ); ?></button>
							<p class="description"><?php esc_html_e( 'A JPEG, PNG or GIF of up to 256 KB, sent inside the email (not loaded from the site). A larger image is left out.', 'scrapelock' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pncp-report-footer"><?php esc_html_e( 'Footer', 'scrapelock' ); ?></label></th>
						<td><textarea class="large-text" rows="3" name="pncp_report[footer]" id="pncp-report-footer" maxlength="1000"><?php echo esc_textarea( (string) $s['footer'] ); ?></textarea></td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary" id="pncp-report-save"<?php disabled( $locked ); ?>><?php esc_html_e( 'Save', 'scrapelock' ); ?></button>
				</p>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pncp-report__form">
				<input type="hidden" name="action" value="pncp_report_test">
				<input type="hidden" name="period" value="<?php echo esc_attr( self::period() ); ?>">
				<?php echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( 'pncp_report_test', '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup. ?>
				<button type="submit" class="button" id="pncp-report-test"><?php esc_html_e( 'Send now to me', 'scrapelock' ); ?></button>
				<span class="description">
					<?php
					/* translators: %s: email address */
					echo esc_html( sprintf( __( 'The report shown above, to %s only.', 'scrapelock' ), wp_get_current_user()->user_email ) );
					?>
				</span>
			</form>
		</section>
		<?php
	}
}
