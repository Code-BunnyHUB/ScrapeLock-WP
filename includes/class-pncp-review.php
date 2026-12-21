<?php
/**
 * 3.14.0: "Ask for a review". A short notice on ScrapeLock's own settings page that asks an administrator who has
 * used the plugin for a while to leave a review on WordPress.org.
 *
 * Shown only when all of these hold:
 * - the user can manage_options (on multisite: a super admin), outside the network admin;
 * - the screen is ScrapeLock's settings page, not its Lockdown tab, and the site is not locked;
 * - ScrapeLock was installed (or, on an existing site, first seen after the update) at least 14 days ago;
 * - it has demonstrably done something: at least 50 blocked requests in the log, or protection on (enabled, not
 *   "Monitor only") for at least 7 days;
 * - this user has not answered "Leave a review" or "Don't ask again", and is not inside a "Maybe later" (30 days,
 *   at most twice).
 *
 * The answer is per user (user meta). Buttons work with JavaScript (admin-ajax) and without it (admin-post); both
 * check a nonce and manage_options. No external request is made and nothing is tracked: the review link is an
 * ordinary link the administrator opens. Nothing of this runs for visitors (loaded in wp-admin, scheduled events
 * and WP-CLI only).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The review request notice.
 */
final class PNCP_Review {

	/**
	 * Site option: array{since: int, on_since: int} (first seen, protection on since). Not autoloaded.
	 */
	const OPTION = 'pncp_review';

	/**
	 * User meta: array{state: string, until: int, snoozes: int}.
	 */
	const META = 'pncp_review';

	/**
	 * Nonce action, admin-ajax and admin-post action.
	 */
	const ACTION = 'pncp_review';

	/**
	 * Where the review is written.
	 */
	const URL = 'https://wordpress.org/support/plugin/scrapelock/reviews/#new-post';

	/**
	 * Days after install (or first seen) before the notice may appear.
	 */
	const WAIT_DAYS = 14;

	/**
	 * Blocked requests that count as "has done something".
	 */
	const MIN_BLOCKED = 50;

	/**
	 * Or: days with protection on.
	 */
	const MIN_ON_DAYS = 7;

	/**
	 * "Maybe later": days, and how many times.
	 */
	const SNOOZE_DAYS = 30;

	/**
	 * Maximum number of "Maybe later".
	 */
	const MAX_SNOOZES = 2;

	/**
	 * The decision of this request (null: not decided yet).
	 *
	 * @var bool|null
	 */
	private static $show = null;

	/**
	 * Registers the hooks (wp-admin, scheduled events).
	 */
	public static function init() {
		add_action( PNCP_Log::CRON, array( __CLASS__, 'track' ), 20 );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'current_screen', array( __CLASS__, 'on_screen' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
	}

	/**
	 * Notes the install (or first-seen) time once. Called by pncp_upgrade() (activation and every update) and by
	 * track().
	 */
	public static function start() {
		$state = self::state();
		if ( $state['since'] > 0 ) {
			return;
		}
		$state['since'] = time();
		self::save_state( $state );
	}

	/**
	 * The site's state.
	 *
	 * @return array{since: int, on_since: int}
	 */
	public static function state() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'since'    => isset( $raw['since'] ) ? max( 0, (int) $raw['since'] ) : 0,
			'on_since' => isset( $raw['on_since'] ) ? max( 0, (int) $raw['on_since'] ) : 0,
		);
	}

	/**
	 * Stores the site's state (not autoloaded: only ScrapeLock's page and the hourly event read it).
	 *
	 * @param array{since: int, on_since: int} $state State.
	 */
	private static function save_state( $state ) {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $state, '', false );
		} else {
			update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Is protection on now (enabled and blocking, not "Monitor only")?
	 *
	 * @return bool
	 */
	public static function protection_on() {
		$s = PNCP_Options::get();
		return ! empty( $s['enabled'] ) && ! PNCP_Options::monitoring( $s );
	}

	/**
	 * Hourly (and on ScrapeLock's page): the first-seen time, and since when protection is on. Writes only when
	 * something changed.
	 */
	public static function track() {
		$state = self::state();
		$new   = $state;
		$now   = time();
		if ( 0 === $new['since'] ) {
			$new['since'] = $now;
		}
		if ( self::protection_on() ) {
			if ( 0 === $new['on_since'] ) {
				$new['on_since'] = $now;
			}
		} else {
			$new['on_since'] = 0;
		}
		if ( $new !== $state ) {
			self::save_state( $new );
		}
	}

	/**
	 * ScrapeLock's settings page: track() for administrators (sites with no scheduled events too).
	 *
	 * @param WP_Screen $screen Screen.
	 */
	public static function on_screen( $screen ) {
		if ( self::our_screen( $screen ) && current_user_can( 'manage_options' ) ) {
			self::track();
		}
	}

	/**
	 * Is it ScrapeLock's settings page (not in the network admin)?
	 *
	 * @param WP_Screen|null $screen Screen (null: the current one).
	 * @return bool
	 */
	private static function our_screen( $screen = null ) {
		if ( null === $screen ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		}
		return $screen instanceof WP_Screen && 'settings_page_' . PNCP_Admin::PAGE === $screen->id && ! is_network_admin();
	}

	/**
	 * A user's answer so far.
	 *
	 * @param int $user_id User.
	 * @return array{state: string, until: int, snoozes: int}
	 */
	public static function answer( $user_id ) {
		$raw = get_user_meta( (int) $user_id, self::META, true );
		$raw = is_array( $raw ) ? $raw : array();
		$st  = isset( $raw['state'] ) ? (string) $raw['state'] : '';
		return array(
			'state'   => in_array( $st, array( 'done', 'never', 'later' ), true ) ? $st : '',
			'until'   => isset( $raw['until'] ) ? max( 0, (int) $raw['until'] ) : 0,
			'snoozes' => isset( $raw['snoozes'] ) ? max( 0, (int) $raw['snoozes'] ) : 0,
		);
	}

	/**
	 * May this user still be asked (their own answers only)?
	 *
	 * @param int      $user_id User.
	 * @param int|null $now     Time.
	 * @return bool
	 */
	private static function user_open( $user_id, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$answer = self::answer( $user_id );
		if ( 'done' === $answer['state'] || 'never' === $answer['state'] ) {
			return false;
		}
		return ! ( 'later' === $answer['state'] && $answer['until'] > $now );
	}

	/**
	 * Blocked requests still in the log (its whole retention), counted at most every 5 minutes.
	 *
	 * @return int
	 */
	public static function blocked() {
		return PNCP_Log::total( self::log_days() * 24 );
	}

	/**
	 * The days the log keeps.
	 *
	 * @return int
	 */
	private static function log_days() {
		$s = PNCP_Options::get();
		return max( 1, (int) ( isset( $s['log_retention'] ) ? $s['log_retention'] : 7 ) );
	}

	/**
	 * Does the site meet the conditions (time, something done, not locked)? Ignores the user and the screen.
	 *
	 * @param int|null $now Time.
	 * @return bool
	 */
	public static function site_ready( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$state = self::state();
		if ( 0 === $state['since'] || $state['since'] > $now - self::WAIT_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		if ( PNCP_Lockdown::is_locked() ) {
			return false;
		}
		if ( $state['on_since'] > 0 && $state['on_since'] <= $now - self::MIN_ON_DAYS * DAY_IN_SECONDS && self::protection_on() ) {
			return true;
		}
		return self::blocked() >= self::MIN_BLOCKED;
	}

	/**
	 * May the current user see the notice on the current screen? Decided once per request.
	 *
	 * @return bool
	 */
	public static function should_show() {
		if ( null !== self::$show ) {
			return self::$show;
		}
		self::$show = false;
		if ( ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ( is_multisite() && ! is_super_admin() ) ) {
			return false;
		}
		if ( ! self::our_screen() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which tab is shown.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'lockdown' === $tab ) {
			return false;
		}
		// The cheap checks first: the user's answer, then the site (the log count last).
		if ( ! self::user_open( get_current_user_id() ) || ! self::site_ready() ) {
			return false;
		}
		self::$show = true;
		return true;
	}

	/**
	 * Forgets this request's decision (tests, and after an answer).
	 */
	public static function reset() {
		self::$show = null;
	}

	/**
	 * The script, only on ScrapeLock's page and only when the notice is shown.
	 *
	 * @param string $hook Page hook.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . PNCP_Admin::PAGE !== $hook || ! self::should_show() ) {
			return;
		}
		wp_enqueue_script( 'pncp-review', PNCP_URL . 'assets/js/review.js', array( 'wp-a11y' ), PNCP_VERSION, true );
		wp_localize_script(
			'pncp-review',
			'pncpReview',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::ACTION ),
				'action'  => self::ACTION,
				'url'     => self::URL,
				'i18n'    => array(
					'thanks' => __( 'Thank you! The review page opened in a new tab.', 'scrapelock' ),
					'later'  => __( 'OK, we will ask again later.', 'scrapelock' ),
					'never'  => __( 'OK, we will not ask again.', 'scrapelock' ),
				),
			)
		);
	}

	/**
	 * The link of an answer without JavaScript (admin-post, with a nonce).
	 *
	 * @param string $answer review | later | never.
	 * @return string
	 */
	public static function answer_url( $answer ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'do'     => $answer,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * The notice text, with the numbers.
	 *
	 * @return string
	 */
	public static function message() {
		$blocked = self::blocked();
		if ( $blocked > 0 ) {
			$days = self::log_days();
			return sprintf(
				/* translators: 1: number of requests, 2: number of days */
				_n( 'ScrapeLock has blocked %1$s bot request on your site in the last %2$s days.', 'ScrapeLock has blocked %1$s bot requests on your site in the last %2$s days.', $blocked, 'scrapelock' ),
				number_format_i18n( $blocked ),
				number_format_i18n( $days )
			);
		}
		$since = self::state()['since'];
		$days  = max( 1, (int) floor( ( time() - $since ) / DAY_IN_SECONDS ) );
		return sprintf(
			/* translators: %s: number of days */
			_n( 'ScrapeLock has been protecting your site for %s day.', 'ScrapeLock has been protecting your site for %s days.', $days, 'scrapelock' ),
			number_format_i18n( $days )
		);
	}

	/**
	 * The notice.
	 */
	public static function notice() {
		if ( ! self::should_show() ) {
			return;
		}
		$answer = self::answer( get_current_user_id() );
		echo '<div class="notice notice-info is-dismissible pncp-review" role="region" aria-labelledby="pncp-review-title">'
			. '<p><strong id="pncp-review-title">' . esc_html__( 'Enjoying ScrapeLock?', 'scrapelock' ) . '</strong> '
			. esc_html( self::message() ) . ' '
			. esc_html__( 'If it helps you, a short review on WordPress.org would mean a lot and helps other site owners find it.', 'scrapelock' )
			. '</p><p class="pncp-review__actions">'
			. '<a class="button button-primary" data-pncp-review="review" target="_blank" rel="noopener noreferrer" href="' . esc_url( self::answer_url( 'review' ) ) . '">'
			. esc_html__( 'Leave a review', 'scrapelock' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'scrapelock' ) . '</span></a> ';
		if ( $answer['snoozes'] < self::MAX_SNOOZES ) {
			echo '<a class="button" data-pncp-review="later" href="' . esc_url( self::answer_url( 'later' ) ) . '">' . esc_html__( 'Maybe later', 'scrapelock' ) . '</a> ';
		}
		echo '<a class="button-link" data-pncp-review="never" href="' . esc_url( self::answer_url( 'never' ) ) . '">' . esc_html__( 'Don\'t ask again', 'scrapelock' ) . '</a>'
			. '</p></div>';
	}

	/**
	 * Stores a user's answer.
	 *
	 * @param int    $user_id User.
	 * @param string $what    review | later | never.
	 * @param int    $now     Time (0: now).
	 * @return bool False for an unknown answer, or "Maybe later" once both have been used.
	 */
	public static function record( $user_id, $what, $now = 0 ) {
		$now    = $now > 0 ? (int) $now : time();
		$answer = self::answer( $user_id );
		switch ( $what ) {
			case 'review':
				$answer['state'] = 'done';
				break;
			case 'never':
				$answer['state'] = 'never';
				break;
			case 'later':
				if ( $answer['snoozes'] >= self::MAX_SNOOZES || 'done' === $answer['state'] || 'never' === $answer['state'] ) {
					return false;
				}
				$answer['state'] = 'later';
				$answer['until'] = $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
				++$answer['snoozes'];
				break;
			default:
				return false;
		}
		update_user_meta( (int) $user_id, self::META, $answer );
		self::reset();
		return true;
	}

	/**
	 * admin-ajax: the answer from the notice's buttons (nonce, manage_options).
	 */
	public static function ajax() {
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The page expired. Reload it and try again.', 'scrapelock' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'scrapelock' ) ), 403 );
		}
		$what = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( ! self::record( get_current_user_id(), $what ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown answer.', 'scrapelock' ) ), 400 );
		}
		wp_send_json_success();
	}

	/**
	 * admin-post: the same without JavaScript. "Leave a review" then goes on to WordPress.org, the others back.
	 */
	public static function handle_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$what = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		self::record( get_current_user_id(), $what );
		if ( 'review' === $what ) {
			add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_wporg' ) );
			wp_safe_redirect( self::URL );
			exit;
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : PNCP_Status::settings_url() );
		exit;
	}

	/**
	 * Only for the redirect of "Leave a review": wordpress.org.
	 *
	 * @param string[] $hosts Hosts.
	 * @return string[]
	 */
	public static function allow_wporg( $hosts ) {
		$hosts[] = 'wordpress.org';
		return $hosts;
	}
}
