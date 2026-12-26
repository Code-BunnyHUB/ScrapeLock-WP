<?php
/**
 * 3.14.0: the weekly (or monthly) report for the site's owner or their client: what was blocked, the attacks, the
 * AI crawlers, the visits from AI assistants, the pages bots read, Lockdown, the vulnerable points still open and
 * what to do next. An HTML email (inline styles, no image or font from elsewhere) on a chosen weekday and time in
 * the site's time zone, the same report on the "Report" tab (printable, "Save as PDF" through the browser), and
 * "wp scrapelock report".
 *
 * This class: the settings (their own option, not autoloaded), the schedule (one single WP-Cron event, set again
 * after every run), sending, and the admin-post actions. The figures: PNCP_Report_Data; the HTML:
 * PNCP_Report_Html; the tab: PNCP_Report_Admin; WP-CLI: PNCP_Report_Cli. Nothing here runs on a visitor's request:
 * scrapelock.php hooks it only in wp-admin, WP-Cron and WP-CLI.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report: settings, schedule and sending.
 */
final class PNCP_Report {

	/**
	 * Option with the settings (not autoloaded: read in wp-admin, WP-Cron and WP-CLI only).
	 */
	const OPTION = 'pncp_report';

	/**
	 * Option (not autoloaded): when the scheduled report was last sent (Unix time).
	 */
	const LAST = 'pncp_report_last';

	/**
	 * The single cron event of the next scheduled report.
	 */
	const CRON = 'pncp_report_send';

	/**
	 * Per-user transient prefix of the notice shown once after an action.
	 */
	const NOTICE = 'pncp_report_msg_';

	/**
	 * Most recipients.
	 */
	const MAX_RECIPIENTS = 20;

	/**
	 * Largest logo embedded in the email (bytes).
	 */
	const MAX_LOGO_BYTES = 262144;

	/**
	 * Content-ID of the logo embedded in the email.
	 */
	const LOGO_CID = 'pncp-report-logo';

	/**
	 * The addresses the last send() could not send to.
	 *
	 * @var string[]
	 */
	private static $failed = array();

	/**
	 * Registers the hooks (wp-admin, WP-Cron and WP-CLI only: see scrapelock.php).
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'sync_schedule' ), 10, 0 );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'sync_schedule' ), 10, 0 );
		add_action( 'delete_option_' . self::OPTION, array( __CLASS__, 'unschedule' ), 10, 0 );
		// The hourly log cleanup puts a lost event back (after a reactivation, a restored database).
		add_action( 'pncp_log_cleanup', array( __CLASS__, 'ensure_schedule' ), 20, 0 );
		add_action( 'admin_post_pncp_report_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_pncp_report_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_pncp_report_view', array( __CLASS__, 'handle_view' ) );
		if ( is_admin() ) {
			PNCP_Report_Admin::init();
		}
	}

	/* ---------- Settings ---------- */

	/**
	 * The settings and their defaults: off, weekly, Monday 07:45.
	 *
	 * @return array{enabled:int, period:string, weekday:int, time:string, recipients:string, title:string, logo_id:int, footer:string}
	 */
	public static function defaults() {
		return array(
			'enabled'    => 0,
			'period'     => 'week',
			'weekday'    => 1,
			'time'       => '07:45',
			'recipients' => '',
			'title'      => '',
			'logo_id'    => 0,
			'footer'     => '',
		);
	}

	/**
	 * The settings as stored, normalised.
	 *
	 * @return array{enabled:int, period:string, weekday:int, time:string, recipients:string, title:string, logo_id:int, footer:string}
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() )['settings'];
	}

	/**
	 * Is the scheduled report on?
	 *
	 * @param array<string, mixed>|null $s Settings.
	 * @return bool
	 */
	public static function enabled( $s = null ) {
		$s = null === $s ? self::settings() : $s;
		return ! empty( $s['enabled'] );
	}

	/**
	 * Cleans a settings array (from the form or the database).
	 *
	 * @param array<string, mixed> $input Raw values (unslashed).
	 * @return array{settings: array{enabled:int, period:string, weekday:int, time:string, recipients:string, title:string, logo_id:int, footer:string}, bad: string[]}
	 */
	public static function sanitize( $input ) {
		$d    = self::defaults();
		$get  = static function ( $key ) use ( $input, $d ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : (string) $d[ $key ];
		};
		$time = $get( 'time' );
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( $time ), $m ) ) {
			$m = array( '', '7', '45' );
		}
		list( $emails, $bad ) = self::parse_recipients( $get( 'recipients' ) );
		$logo                 = absint( $get( 'logo_id' ) );
		if ( $logo && ! wp_attachment_is_image( $logo ) ) {
			$logo = 0;
		}
		return array(
			'settings' => array(
				'enabled'    => '' !== $get( 'enabled' ) && '0' !== $get( 'enabled' ) ? 1 : 0,
				'period'     => 'month' === $get( 'period' ) ? 'month' : 'week',
				'weekday'    => max( 0, min( 6, (int) $get( 'weekday' ) ) ),
				'time'       => sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ),
				'recipients' => implode( ', ', $emails ),
				'title'      => mb_substr( sanitize_text_field( $get( 'title' ) ), 0, 120 ),
				'logo_id'    => $logo,
				'footer'     => mb_substr( sanitize_textarea_field( $get( 'footer' ) ), 0, 1000 ),
			),
			'bad'      => $bad,
		);
	}

	/**
	 * The email addresses of a list (commas, semicolons, spaces or new lines between them), at most MAX_RECIPIENTS.
	 *
	 * @param string $raw List.
	 * @return array{0: string[], 1: string[]} Valid addresses, and the parts that are not addresses.
	 */
	public static function parse_recipients( $raw ) {
		$good = array();
		$bad  = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$email = sanitize_email( $part );
			if ( '' !== $email && is_email( $email ) ) {
				$good[ strtolower( $email ) ] = $email;
			} else {
				$bad[] = sanitize_text_field( $part );
			}
		}
		return array( array_slice( array_values( $good ), 0, self::MAX_RECIPIENTS ), $bad );
	}

	/**
	 * Who gets the scheduled report: the addresses set, else the site's administration email (filter
	 * `pncp_report_recipients`).
	 *
	 * @param array<string, mixed>|null $s Settings.
	 * @return string[]
	 */
	public static function recipients( $s = null ) {
		$s  = null === $s ? self::settings() : $s;
		$to = self::parse_recipients( (string) $s['recipients'] )[0];
		if ( ! $to ) {
			$to = array( (string) get_option( 'admin_email' ) );
		}
		$to = (array) apply_filters( 'pncp_report_recipients', $to, $s );
		return self::parse_recipients( implode( ',', array_map( 'strval', $to ) ) )[0];
	}

	/**
	 * Days of a period.
	 *
	 * @param string $period week | month.
	 * @return int
	 */
	public static function days( $period ) {
		return 'month' === $period ? 30 : 7;
	}

	/* ---------- Schedule ---------- */

	/**
	 * When the next report goes: the chosen weekday and time in the site's time zone; monthly on the first such
	 * weekday of the month.
	 *
	 * @param array<string, mixed>|null $s   Settings.
	 * @param int|null                  $now Unix time (tests).
	 * @return int Unix time.
	 */
	public static function next_run( $s = null, $now = null ) {
		$s             = null === $s ? self::settings() : $s;
		$now           = null === $now ? time() : (int) $now;
		$days          = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$day           = $days[ max( 0, min( 6, (int) $s['weekday'] ) ) ];
		list( $h, $i ) = array_map( 'intval', explode( ':', (string) $s['time'] ) + array( 0, 0 ) );
		try {
			$tz    = wp_timezone();
			$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );
			if ( 'month' === $s['period'] ) {
				$month = $local->modify( 'first day of this month' );
				for ( $n = 0; $n < 3; $n++ ) {
					$at = $month->modify( 'first ' . $day . ' of this month' )->setTime( $h, $i );
					if ( $at->getTimestamp() > $now ) {
						return $at->getTimestamp();
					}
					$month = $month->modify( 'first day of next month' );
				}
			} else {
				$at = $local->setTime( $h, $i );
				$at = $at->modify( '+' . ( ( (int) array_search( $day, $days, true ) - (int) $local->format( 'w' ) + 7 ) % 7 ) . ' days' );
				if ( $at->getTimestamp() <= $now ) {
					$at = $at->modify( '+7 days' );
				}
				return $at->getTimestamp();
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
		return $now + DAY_IN_SECONDS;
	}

	/**
	 * 3.14.3: next_run(), but not so soon after the last report that run() would skip it: "Next:" is then a day the
	 * report really goes.
	 *
	 * @param array<string, mixed> $s   Settings.
	 * @param int|null             $now Unix time (tests).
	 * @return int Unix time.
	 */
	public static function next_due( $s, $now = null ) {
		$at    = self::next_run( $s, $now );
		$since = (int) get_option( self::LAST, 0 ) + self::gap( $s );
		return $at >= $since ? $at : self::next_run( $s, $since );
	}

	/**
	 * The least time between two scheduled reports.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return int Seconds.
	 */
	private static function gap( $s ) {
		return 'month' === $s['period'] ? 20 * DAY_IN_SECONDS : 6 * DAY_IN_SECONDS;
	}

	/**
	 * After the settings are saved: the event of the next report, at the time now chosen, or none while off.
	 */
	public static function sync_schedule() {
		self::unschedule();
		$s = self::settings();
		if ( self::enabled( $s ) ) {
			wp_schedule_single_event( self::next_due( $s ), self::CRON );
		}
	}

	/**
	 * Removes the event (off, deactivation, uninstall).
	 */
	public static function unschedule() {
		wp_unschedule_hook( self::CRON );
	}

	/**
	 * The event exists while the report is on, and only then (hourly, with the log cleanup).
	 */
	public static function ensure_schedule() {
		$next = wp_next_scheduled( self::CRON );
		$s    = self::settings();
		if ( self::enabled( $s ) && ! $next ) {
			wp_schedule_single_event( self::next_due( $s ), self::CRON );
		} elseif ( ! self::enabled( $s ) && $next ) {
			self::unschedule();
		}
	}

	/**
	 * Deactivation: the event goes; the settings stay.
	 */
	public static function deactivate() {
		self::unschedule();
	}

	/**
	 * Uninstall: the event, the settings and the last-sent time.
	 */
	public static function uninstall() {
		self::unschedule();
		delete_option( self::OPTION );
		delete_option( self::LAST );
	}

	/**
	 * The cron event: sends the report (once per period at most, so a doubled event or a restored backup does not
	 * send it twice), then sets the next one. 3.14.3: the addresses it could not be sent to are tried again after
	 * 1, 2 and 4 hours, in events of their own.
	 *
	 * @param string[] $again Addresses to try again (empty: the scheduled report).
	 * @param int      $tries Tries so far.
	 */
	public static function run( $again = array(), $tries = 0 ) {
		$s = self::settings();
		if ( ! self::enabled( $s ) ) {
			self::unschedule();
			return;
		}
		$again = is_array( $again ) ? $again : array();
		$to    = self::recipients( $s );
		if ( $again ) {
			$to = array_values( array_intersect( $to, $again ) );
		} elseif ( (int) get_option( self::LAST, 0 ) > time() - self::gap( $s ) ) {
			$to = array();
		}
		if ( $to ) {
			self::send( $to, $s['period'], get_locale() );
			if ( count( self::$failed ) < count( $to ) ) {
				update_option( self::LAST, time(), false );
			}
			if ( self::$failed && (int) $tries < 3 ) {
				wp_schedule_single_event( time() + HOUR_IN_SECONDS * ( 2 ** (int) $tries ), self::CRON, array( self::$failed, (int) $tries + 1 ) );
			}
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( self::next_due( $s, time() + MINUTE_IN_SECONDS ), self::CRON );
		}
	}

	/* ---------- Sending ---------- */

	/**
	 * The subject line.
	 *
	 * @param array<string, mixed> $data Report (PNCP_Report_Data::build()).
	 * @param array<string, mixed> $s    Settings.
	 * @return string
	 */
	public static function subject( $data, $s ) {
		return sprintf(
			/* translators: 1: report title, 2: site name, 3: first day, 4: last day */
			__( '%1$s for %2$s, %3$s – %4$s', 'scrapelock' ),
			PNCP_Report_Html::title( $s ),
			wp_specialchars_decode( (string) $data['site']['name'], ENT_QUOTES ),
			wp_date( (string) get_option( 'date_format' ), (int) $data['first_day'] ),
			wp_date( (string) get_option( 'date_format' ), (int) $data['to'] )
		);
	}

	/**
	 * Sends the report of a period. 3.14.3: one email per address, so the recipients do not see each other's.
	 *
	 * @param string[] $to     Addresses.
	 * @param string   $period week | month.
	 * @param string   $locale Language of the report ('' = the current one).
	 * @return bool Whether it was sent to every address.
	 */
	public static function send( $to, $period = 'week', $locale = '' ) {
		self::$failed = array();
		$to = array_values( array_filter( array_map( 'strval', (array) $to ), 'is_email' ) );
		if ( ! $to ) {
			return false;
		}
		$switched = '' !== $locale && determine_locale() !== $locale && switch_to_locale( $locale );
		$s        = self::settings();
		$data     = PNCP_Report_Data::build( 'month' === $period ? 'month' : 'week', true );
		$subject  = self::subject( $data, $s );
		$logo     = self::logo_file( $s );
		$html     = PNCP_Report_Html::render( $data, $s, '' !== $logo ? 'cid:' . self::LOGO_CID : '' );
		$text     = PNCP_Report_Html::text( $data, $s );
		$embed    = static function ( $phpmailer ) use ( $logo, $text ) {
			if ( '' !== $logo && is_callable( array( $phpmailer, 'addEmbeddedImage' ) ) ) {
				$phpmailer->addEmbeddedImage( $logo, self::LOGO_CID, basename( $logo ) );
			}
			if ( property_exists( $phpmailer, 'AltBody' ) ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		};
		add_action( 'phpmailer_init', $embed );
		foreach ( $to as $address ) {
			if ( ! wp_mail( $address, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
				self::$failed[] = $address;
			}
		}
		remove_action( 'phpmailer_init', $embed );
		if ( $switched ) {
			restore_previous_locale();
		}
		return ! self::$failed;
	}

	/**
	 * The logo's file to embed in the email (a JPEG, PNG or GIF of the media library, at most MAX_LOGO_BYTES), or ''.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	public static function logo_file( $s ) {
		$id = (int) $s['logo_id'];
		if ( ! $id || ! wp_attachment_is_image( $id ) ) {
			return '';
		}
		$file = (string) get_attached_file( $id );
		$type = wp_check_filetype( $file );
		if ( '' === $file || ! in_array( $type['type'], array( 'image/jpeg', 'image/png', 'image/gif' ), true ) || ! is_readable( $file ) ) {
			return '';
		}
		$size = (int) filesize( $file );
		return $size > 0 && $size <= self::MAX_LOGO_BYTES ? $file : '';
	}

	/**
	 * The logo as a data: address (the Report tab, the printable page and "wp scrapelock report html": nothing is
	 * loaded from elsewhere), or ''.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	public static function logo_data_uri( $s ) {
		$file = self::logo_file( $s );
		if ( '' === $file ) {
			return '';
		}
		$bytes = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of the media library.
		return '' === $bytes ? '' : 'data:' . wp_check_filetype( $file )['type'] . ';base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An image as a data: address.
	}

	/* ---------- Admin actions ---------- */

	/**
	 * Capability and nonce check of an admin-post action.
	 *
	 * @param string $nonce Nonce action.
	 * @param bool   $write The action changes the settings (refused while the site is locked).
	 */
	private static function verify( $nonce, $write = false ) {
		if ( ! current_user_can( 'manage_options' ) || ( $write && PNCP_Lockdown::is_locked() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	/**
	 * The Report tab.
	 *
	 * @param array<string, string> $args More query arguments.
	 * @return string
	 */
	public static function tab_url( $args = array() ) {
		return PNCP_Status::settings_url( array_merge( array( 'tab' => 'report' ), $args ) );
	}

	/**
	 * Back to the Report tab, with a notice shown once.
	 *
	 * @param string $type success | error | warning.
	 * @param string $text Notice.
	 */
	private static function done( $type, $text ) {
		set_transient( self::NOTICE . get_current_user_id(), array( $type, $text ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::tab_url() . '#pncp-report-settings' );
		exit;
	}

	/**
	 * Action pncp_report_save: the settings form of the Report tab.
	 */
	public static function handle_save() {
		self::verify( 'pncp_report_save', true );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in verify(); every field is sanitized in sanitize().
		$raw   = isset( $_POST['pncp_report'] ) && is_array( $_POST['pncp_report'] ) ? wp_unslash( $_POST['pncp_report'] ) : array();
		$input = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$input[ $key ] = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
		}
		$clean = self::sanitize( $input );
		update_option( self::OPTION, $clean['settings'], false );
		self::sync_schedule(); // Also when nothing changed (update_option() then runs no hook): the event is checked.
		if ( $clean['bad'] ) {
			self::done(
				'warning',
				/* translators: %s: the parts that are not email addresses */
				sprintf( __( 'Saved, without these entries, which are not email addresses: %s', 'scrapelock' ), implode( ', ', $clean['bad'] ) )
			);
		}
		self::done( 'success', __( 'The report settings were saved.', 'scrapelock' ) );
	}

	/**
	 * Action pncp_report_test: "Send now to me", to the signed-in administrator's own address, in their language.
	 */
	public static function handle_test() {
		self::verify( 'pncp_report_test' );
		$user = wp_get_current_user();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$period = isset( $_POST['period'] ) && 'month' === sanitize_key( wp_unslash( $_POST['period'] ) ) ? 'month' : 'week';
		if ( ! is_email( $user->user_email ) ) {
			self::done( 'error', __( 'Your account has no valid email address.', 'scrapelock' ) );
		}
		$sent = self::send( array( $user->user_email ), $period, get_user_locale( $user ) );
		self::done(
			$sent ? 'success' : 'error',
			$sent
				/* translators: %s: email address */
				? sprintf( __( 'The report was sent to %s.', 'scrapelock' ), $user->user_email )
				: __( 'The email could not be sent. Check that this site can send email (an SMTP plugin helps).', 'scrapelock' )
		);
	}

	/**
	 * Action pncp_report_view (GET, with a nonce): the report as a page of its own, to print or save as PDF.
	 */
	public static function handle_view() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pncp_report_view' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$period = isset( $_GET['period'] ) && 'month' === sanitize_key( wp_unslash( $_GET['period'] ) ) ? 'month' : 'week';
		$s      = self::settings();
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo PNCP_Report_Html::document( PNCP_Report_Data::build( $period ), $s, self::logo_data_uri( $s ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Report_Html.
		exit;
	}

	/**
	 * The notice of the last action, once.
	 */
	public static function take_notice() {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || 2 !== count( $notice ) ) {
			return null;
		}
		delete_transient( $key );
		return array( (string) $notice[0], (string) $notice[1] );
	}
}
