<?php
/**
 * 3.14.0 Lockdown: the automatic lock and the countdown in the admin bar.
 *
 * Unlocked "until I lock it again", the site can lock again by itself (both off by default): at night, at an hour
 * the owner chooses, and after a number of hours without an administrator in wp-admin. The choice is signed with
 * the lock's state. Locking needs no code (it only makes the site safer), but only a site the owner has locked
 * before with this app, only with the guard file, and only while the Lockdown data is in order. The check runs
 * with the hourly event of ScrapeLock and when an administrator opens wp-admin.
 *
 * Unlocked for a while, the admin bar shows how long is left, with "Lock now".
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Locking again by itself.
 */
final class PNCP_Lockdown_Auto {

	const SEEN = 'pncp_lockdown_seen'; // opened: when it was unlocked for good; seen: an administrator in wp-admin.
	const IDLE = array( 1, 2, 4, 8, 12, 24 ); // Hours that can be chosen.

	/**
	 * The settings as signed in the state.
	 *
	 * @return array{night:int, idle:int}
	 */
	public static function settings() {
		$auto  = PNCP_Lockdown::state()['auto'];
		$night = is_array( $auto ) && isset( $auto['night'] ) ? (int) $auto['night'] : -1;
		$idle  = is_array( $auto ) && isset( $auto['idle'] ) ? (int) $auto['idle'] : 0;
		return array(
			'night' => $night >= 0 && $night <= 23 ? $night : -1,
			'idle'  => in_array( $idle, self::IDLE, true ) ? $idle : 0,
		);
	}

	/**
	 * Is any automatic lock on?
	 *
	 * @return bool
	 */
	public static function on() {
		$s = self::settings();
		return $s['night'] >= 0 || $s['idle'] > 0;
	}

	/**
	 * The record of activity (not autoloaded).
	 *
	 * @return array{opened:int, seen:int}
	 */
	private static function times() {
		$rec = get_site_option( self::SEEN, array() );
		return array(
			'opened' => is_array( $rec ) && isset( $rec['opened'] ) ? (int) $rec['opened'] : 0,
			'seen'   => is_array( $rec ) && isset( $rec['seen'] ) ? (int) $rec['seen'] : 0,
		);
	}

	/**
	 * Saves the record of activity.
	 *
	 * @param array{opened:int, seen:int} $times Times.
	 */
	private static function put( $times ) {
		if ( is_multisite() ) {
			update_site_option( self::SEEN, $times );
		} else {
			update_option( self::SEEN, $times, false );
		}
	}

	/**
	 * The site was unlocked for good, or the settings were saved: the automatic lock counts from now.
	 */
	public static function opened() {
		self::put(
			array(
				'opened' => time(),
				'seen'   => time(),
			)
		);
	}

	/**
	 * An administrator opened wp-admin (admin_init): noted at most every 5 minutes, only while the idle lock is on
	 * and the site is unlocked for good. Then the automatic lock is checked too.
	 */
	public static function seen() {
		if ( wp_doing_ajax() || ! self::on() || PNCP_Lockdown::is_locked() || PNCP_Lockdown::unlocked_until() || ! PNCP_Lockdown::is_owner( get_current_user_id() ) ) {
			return;
		}
		$times = self::times();
		if ( time() - $times['seen'] < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( '' !== self::due() ) {
			self::check();
			return;
		}
		$times['seen'] = time();
		self::put( $times );
	}

	/**
	 * The last time of the night lock at or before a moment (in the site's time zone).
	 *
	 * @param int $hour Hour 0-23.
	 * @param int $now  Moment.
	 * @return int
	 */
	public static function last_night( $hour, $now ) {
		$zone = wp_timezone();
		$day  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( $hour, 0, 0 );
		if ( $day->getTimestamp() > $now ) {
			$day = $day->modify( '-1 day' );
		}
		return $day->getTimestamp();
	}

	/**
	 * Should the site lock by itself now? Why, or ''.
	 *
	 * @param int|null $now Moment (tests).
	 * @return string
	 */
	public static function due( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$state = PNCP_Lockdown::state();
		if ( ! self::on() || ! empty( $state['locked'] ) || empty( $state['ack'] ) || ! PNCP_Lockdown::configured() || PNCP_Lockdown::server_unlocked() ) {
			return '';
		}
		$s     = self::settings();
		$times = self::times();
		if ( ! $times['opened'] ) {
			// Unlocked before 3.14.0 (no record): counted from now, never at once.
			self::opened();
			return '';
		}
		if ( $s['night'] >= 0 && $times['opened'] < self::last_night( $s['night'], $now ) ) {
			/* translators: %s: time of day */
			return sprintf( __( 'the night lock at %s', 'scrapelock' ), self::hour_text( $s['night'] ) );
		}
		if ( $s['idle'] > 0 && $now - max( $times['opened'], $times['seen'] ) >= $s['idle'] * HOUR_IN_SECONDS ) {
			/* translators: %d: hours */
			return sprintf( _n( 'no administrator in wp-admin for %d hour', 'no administrator in wp-admin for %d hours', $s['idle'], 'scrapelock' ), $s['idle'] );
		}
		return '';
	}

	/**
	 * Hourly (and from seen()): locks if due.
	 *
	 * @return bool Whether it locked.
	 */
	public static function check() {
		$why = self::due();
		return '' !== $why && PNCP_Lockdown::auto_lock( $why );
	}

	/**
	 * An hour of the day as the site writes times.
	 *
	 * @param int $hour Hour 0-23.
	 * @return string
	 */
	public static function hour_text( $hour ) {
		$day = ( new DateTimeImmutable( 'now', wp_timezone() ) )->setTime( (int) $hour, 0, 0 );
		return wp_date( (string) get_option( 'time_format' ), $day->getTimestamp() );
	}

	/**
	 * When the site would lock by itself next, in words ('' when no automatic lock is on).
	 *
	 * @return string
	 */
	public static function next_text() {
		$s     = self::settings();
		$parts = array();
		if ( $s['night'] >= 0 ) {
			/* translators: %s: time of day */
			$parts[] = sprintf( __( 'at %s', 'scrapelock' ), self::hour_text( $s['night'] ) );
		}
		if ( $s['idle'] > 0 ) {
			/* translators: %d: hours */
			$parts[] = sprintf( _n( 'after %d hour without an administrator in wp-admin', 'after %d hours without an administrator in wp-admin', $s['idle'], 'scrapelock' ), $s['idle'] );
		}
		/* translators: %s: when (for example "at 02:00, after 4 hours without an administrator in wp-admin") */
		return $parts ? sprintf( __( 'Locks again by itself %s.', 'scrapelock' ), implode( ' ' . __( 'or', 'scrapelock' ) . ' ', $parts ) ) : '';
	}

	/**
	 * 3.14.3: why the automatic lock cannot work here (PNCP_Lockdown::auto_lock() needs the guard file).
	 *
	 * @return string
	 */
	public static function no_guard_text() {
		return __( 'The automatic lock is on, but it cannot lock the site: WordPress cannot write the guard file to wp-content/mu-plugins. Let the web server write to that folder, or lock the site by hand.', 'scrapelock' );
	}

	/**
	 * The "Lock now" link (admin-post, with the nonce): locking again needs no code.
	 *
	 * @return string
	 */
	public static function lock_now_url() {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => PNCP_Lockdown::ACTION,
					'op'     => 'relock',
				),
				admin_url( 'admin-post.php' )
			),
			PNCP_Lockdown::ACTION
		);
	}

	/**
	 * The admin bar, for administrators, while the site is unlocked for a while: the time left, counted down, with
	 * "Lock now" (the "Protection" button of PNCP_Status shows "Locked" while locked).
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		$user = get_current_user_id();
		if ( ! $user || ! $bar instanceof WP_Admin_Bar || ! PNCP_Lockdown::is_owner( $user ) ) {
			return;
		}
		$until = PNCP_Lockdown::unlocked_until();
		if ( ! $until ) {
			return;
		}
		self::script();
		$bar->add_node(
			array(
				'id'    => 'pncp-ld-window',
				'title' => '<span class="ab-icon dashicons dashicons-unlock" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'Unlocked:', 'scrapelock' ) . ' ' . self::countdown( $until ) . '</span>',
				'href'  => PNCP_Lockdown::page_url(),
				/* translators: %s: time */
				'meta'  => array( 'title' => sprintf( __( 'Unlocked until %s, then it locks again by itself', 'scrapelock' ), wp_date( (string) get_option( 'time_format' ), $until ) ) ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'pncp-ld-window',
				'id'     => 'pncp-ld-lock-now',
				'title'  => esc_html__( 'Lock now', 'scrapelock' ),
				'href'   => self::lock_now_url(),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'pncp-ld-window',
				'id'     => 'pncp-ld-page',
				'title'  => esc_html__( 'Lockdown page', 'scrapelock' ),
				'href'   => PNCP_Lockdown::page_url(),
			)
		);
	}

	/**
	 * The time left, counted down in the browser (assets/js/lockdown-bar.js); without scripts, the time it locks.
	 *
	 * @param int $until End of the unlock.
	 * @return string HTML.
	 */
	public static function countdown( $until ) {
		$left = max( 0, (int) $until - time() );
		$text = sprintf( '%d:%02d', intdiv( $left, 60 ), $left % 60 );
		if ( $left >= HOUR_IN_SECONDS ) {
			$text = sprintf( '%d:%02d:%02d', intdiv( $left, 3600 ), intdiv( $left % 3600, 60 ), $left % 60 );
		}
		/* translators: %s: time left (minutes:seconds) */
		$label = sprintf( __( '%s left', 'scrapelock' ), $text );
		/* translators: %s: time left (minutes:seconds), counted down in the browser */
		$format = esc_attr__( '%s left', 'scrapelock' );
		return '<span class="pncp-ld-countdown" data-pncp-left="' . esc_attr( (string) $left ) . '" data-pncp-done="' . esc_attr__( 'locking again…', 'scrapelock' ) . '" data-pncp-format="' . $format . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * The countdown script, in the footer (the admin bar is drawn before it on every screen that has one).
	 */
	public static function script() {
		wp_enqueue_script( 'pncp-lockdown-bar', PNCP_URL . 'assets/js/lockdown-bar.js', array(), PNCP_VERSION, true );
		if ( did_action( 'wp_print_footer_scripts' ) && ! wp_script_is( 'pncp-lockdown-bar', 'done' ) ) {
			// The site's admin bar is drawn after the footer scripts (wp_footer, 1000): printed right after it.
			add_action(
				'wp_footer',
				static function () {
					if ( ! wp_script_is( 'pncp-lockdown-bar', 'done' ) ) {
						wp_print_scripts( 'pncp-lockdown-bar' );
					}
				},
				1001
			);
		}
	}
}
