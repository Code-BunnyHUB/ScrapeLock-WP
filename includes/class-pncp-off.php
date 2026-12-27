<?php
/**
 * 3.17.0: protection turned off: who did it, the email, the reminder, and "off for 1 hour".
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Watches the main switch from every side (the button, the settings form, WP-CLI, an import, another plugin): all of
 * them end in the same option. While protection is on, nothing here is loaded on a visitor's request.
 *
 * "Off for 1 hour" ends by the clock (PNCP_Options::stored() compares the time), not by a scheduled event, so it also ends on
 * a site whose scheduled events are late. The event only writes the setting back.
 */
final class PNCP_Off {

	/**
	 * Option: at, who (login, or '' with 'by'), by (account|cli|code), until, told, tries, reminded, mailed.
	 */
	const OPTION = 'pncp_off';

	/**
	 * Scheduled event: tick().
	 */
	const CRON = 'pncp_off_tick';

	/**
	 * How long "Turn off for 1 hour" lasts.
	 */
	const HOUR = HOUR_IN_SECONDS;

	/**
	 * Seconds between two emails, for a switch that is turned off and on many times. The email is late, not lost.
	 */
	const GAP = 5 * MINUTE_IN_SECONDS;

	/**
	 * When the change being saved now should end (0 = when someone turns protection on).
	 *
	 * @var int
	 */
	private static $until = 0;

	/**
	 * What is known about the switch while it is off.
	 *
	 * @return array{at:int, who:string, by:string, until:int, told:int, tries:int, reminded:int, mailed:int}
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		$out   = array(
			'at'       => 0,
			'who'      => '',
			'by'       => '',
			'until'    => 0,
			'told'     => 0,
			'tries'    => 0,
			'reminded' => 0,
			'mailed'   => 0,
		);
		foreach ( $out as $key => $value ) {
			if ( is_array( $state ) && isset( $state[ $key ] ) && is_scalar( $state[ $key ] ) ) {
				$out[ $key ] = is_int( $value ) ? (int) $state[ $key ] : (string) $state[ $key ];
			}
		}
		return $out;
	}

	/**
	 * When protection turns on again by itself (0 = it does not).
	 *
	 * @return int
	 */
	public static function until() {
		return self::state()['until'];
	}

	/**
	 * The time of day, with the date when it is not today.
	 *
	 * @param int $time Time.
	 * @return string
	 */
	public static function clock( $time ) {
		$format = (string) get_option( 'time_format' );
		if ( wp_date( 'Ymd', $time ) !== wp_date( 'Ymd' ) ) {
			$format = get_option( 'date_format' ) . ' ' . $format;
		}
		return (string) wp_date( $format, $time );
	}

	/**
	 * Turns protection off.
	 *
	 * @param bool $hour For one hour only.
	 */
	public static function turn_off( $hour ) {
		self::$until         = $hour ? time() + self::HOUR : 0;
		$settings            = PNCP_Options::stored();
		$settings['enabled'] = 0;
		update_option( PNCP_OPTION, $settings ); // Lockdown may refuse it: then on_change() does not run either.
		self::$until = 0;
		PNCP_Options::flush();
	}

	/**
	 * The settings changed. First of all the actions of this hook: the ones after it read the settings, and an older
	 * end time must not be there any more.
	 *
	 * @param mixed $old   Settings before.
	 * @param mixed $value Settings after.
	 */
	public static function on_change( $old, $value ) {
		$was = ! is_array( $old ) || ! isset( $old['enabled'] ) || ! empty( $old['enabled'] );
		$is  = ! is_array( $value ) || ! isset( $value['enabled'] ) || ! empty( $value['enabled'] );
		if ( $was === $is ) {
			return;
		}
		wp_unschedule_hook( self::CRON );
		$mailed = self::state()['mailed'];
		if ( $is ) {
			// Only the time of the last email stays, for GAP.
			$mailed ? update_option( self::OPTION, array( 'mailed' => $mailed ), true ) : delete_option( self::OPTION );
			return;
		}
		$login = function_exists( 'wp_get_current_user' ) ? (string) wp_get_current_user()->user_login : '';
		$by    = defined( 'WP_CLI' ) && WP_CLI ? 'cli' : ( '' !== $login ? 'account' : 'code' );
		$state = array(
			'at'     => time(),
			'who'    => $login,
			'by'     => $by,
			'until'  => self::$until,
			'mailed' => $mailed,
		);
		update_option( self::OPTION, $state, true );
		if ( ! did_action( 'init' ) ) { // Saved by another plugin before the translations: sent on init.
			add_action( 'init', array( __CLASS__, 'tick' ), 20, 0 );
		}
	}

	/**
	 * On init, while the stored switch is off. A visitor's request leaves the work to the scheduled event, unless the
	 * event is a quarter of an hour late.
	 */
	public static function check() {
		$until = self::until();
		if ( ! $until || time() < $until ) {
			return;
		}
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			if ( time() < $until + 15 * MINUTE_IN_SECONDS || get_transient( 'pncp_off_try' ) ) {
				return;
			}
			set_transient( 'pncp_off_try', 1, 15 * MINUTE_IN_SECONDS );
		}
		self::reopen();
	}

	/**
	 * What is due while protection is off: turning it on, the email, the reminder. Runs on the scheduled event, and
	 * hourly in case that was lost.
	 *
	 * @param int|null $now Time (tests).
	 */
	public static function tick( $now = null ) {
		$now    = is_int( $now ) ? $now : time();
		$stored = get_option( PNCP_OPTION, array() );
		$state  = self::state();
		// Nothing noted: it was already off before 3.17.0.
		if ( ! $state['at'] || ! is_array( $stored ) || ! isset( $stored['enabled'] ) || ! empty( $stored['enabled'] ) ) {
			return;
		}
		if ( $state['until'] && $now >= $state['until'] ) {
			self::reopen();
			return;
		}
		if ( ! $state['told'] && $now >= $state['mailed'] + self::GAP ) {
			$state = self::send( $state, 'told', $now );
		} elseif ( ! $state['until'] && ! $state['reminded'] && $now >= $state['at'] + DAY_IN_SECONDS ) {
			$state = self::send( $state, 'reminded', $now );
		}
		$next = array();
		if ( ! $state['told'] ) {
			$next[] = $state['mailed'] + self::GAP;
		}
		if ( $state['until'] ) {
			$next[] = $state['until'];
		} elseif ( ! $state['reminded'] ) {
			$next[] = $state['at'] + DAY_IN_SECONDS;
		}
		wp_unschedule_hook( self::CRON );
		if ( $next ) {
			wp_schedule_single_event( max( $now, min( $next ) ), self::CRON );
		}
	}

	/**
	 * The hour is over: the setting is written back, with everything that follows a change of it (cache, early and
	 * pre-cache check). Under Lockdown the settings cannot change: protection is on by the clock, and only the files
	 * of the early checks are written.
	 */
	private static function reopen() {
		wp_unschedule_hook( self::CRON );
		PNCP_Options::flush();
		if ( PNCP_Lockdown::is_locked() ) {
			if ( ! get_transient( 'pncp_off_synced' ) ) {
				set_transient( 'pncp_off_synced', 1, HOUR_IN_SECONDS );
				PNCP_Early::sync();
				PNCP_Precheck::sync();
				pncp_schedule_purge();
			}
			return;
		}
		$settings = get_option( PNCP_OPTION, array() );
		if ( is_array( $settings ) ) {
			$settings['enabled'] = 1;
			update_option( PNCP_OPTION, $settings );
			PNCP_Options::flush();
		}
	}

	/**
	 * Who turned it off, as a sentence.
	 *
	 * @param array<string, int|string> $state State.
	 * @return string
	 */
	public static function who( $state ) {
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['at'] );
		if ( 'account' === $state['by'] ) {
			/* translators: 1: username, 2: date and time */
			return sprintf( __( 'The account “%1$s” turned protection off on %2$s.', 'scrapelock' ), $state['who'], $when );
		}
		if ( 'cli' === $state['by'] ) {
			/* translators: %s: date and time */
			return sprintf( __( 'Protection was turned off from the server (WP-CLI) on %s.', 'scrapelock' ), $when );
		}
		/* translators: %s: date and time */
		return sprintf( __( 'Protection was turned off by another plugin or a script on %s.', 'scrapelock' ), $when );
	}

	/**
	 * Sends the email or the reminder, and notes it. A failed one is tried again on the next runs, three times in all.
	 *
	 * @param array<string, int|string> $state State.
	 * @param string                    $what  told | reminded.
	 * @param int                       $now   Time.
	 * @return array<string, int|string> The new state.
	 */
	private static function send( $state, $what, $now ) {
		// Noted before it is sent: another run at the same moment must not send it too.
		$state[ $what ]  = 1;
		$state['mailed'] = $now;
		update_option( self::OPTION, $state, true );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$first = 'told' === $what;
		$title = $first ? __( 'ScrapeLock protection was turned off', 'scrapelock' ) : __( 'ScrapeLock protection is still off', 'scrapelock' );
		$who   = self::who( $state );
		if ( $state['until'] ) {
			/* translators: %s: time */
			$then = sprintf( __( 'It turns on again by itself at %s.', 'scrapelock' ), self::clock( (int) $state['until'] ) );
		} elseif ( $first ) {
			$then = __( 'It stays off until someone turns it on. If it is still off in 24 hours, you will get a reminder.', 'scrapelock' );
		} else {
			$then = __( 'More than 24 hours have passed and it is still off. This is the only reminder.', 'scrapelock' );
		}
		$body = $site . ' (' . home_url( '/' ) . ")\n\n" . $who . "\n" . $then . "\n\n"
			. __( 'While it is off, bots and visitors can copy texts, images and feeds.', 'scrapelock' ) . "\n\n"
			. __( 'Turn it on again:', 'scrapelock' ) . "\n" . PNCP_Status::settings_url() . "\n\n"
			. __( 'If you do not know who did this, check the administrators of your site.', 'scrapelock' );
		/**
		 * Who gets the emails about protection being off ('' = nobody).
		 *
		 * @param string $to   Address (the site's administration email).
		 * @param string $what "told" or "reminded".
		 */
		$to = apply_filters( 'pncp_off_email_to', get_option( 'admin_email' ), $what );
		if ( is_string( $to ) && '' !== $to && ! wp_mail( $to, '[' . $site . '] ' . $title, $body ) && $state['tries'] < 2 ) {
			$state[ $what ] = 0;
			++$state['tries'];
			update_option( self::OPTION, $state, true );
			return $state;
		}
		// Telegram, Slack and webhooks, where they are on. Not when the only channel is an email to the same address.
		$alerts = PNCP_Alerts::settings();
		$also   = (string) $alerts['channels']['email']['to'];
		if ( array( 'email' ) !== PNCP_Alerts::channels_on( $alerts ) || ( '' !== $also && $also !== $to ) ) {
			PNCP_Alerts::notify( 'plugin', $first ? 'protection_off' : 'protection_still_off', $title, array( $who, $then ) );
		}
		return $state;
	}
}
