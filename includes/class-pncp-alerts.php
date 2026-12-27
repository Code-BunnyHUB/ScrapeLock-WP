<?php
/**
 * 3.14.0: alerts to email, Telegram, Slack and a webhook of the owner's own.
 *
 * One layer that any part of ScrapeLock (and other code, through the action `pncp_alert`) hands an event to:
 * - the events: Emergency Mode started or stopped (by hand, automatically, or ended by itself), a surge of
 *   traffic, failed sign-ins (IPs blocked, accounts paused), Lockdown locked / unlocked / data changed outside
 *   WordPress, an IP added to "Always blocked IPs", a list download (CrowdSec, official IP lists) failing for
 *   hours, the circuit breaker, ScrapeLock deactivated or updated, and a daily summary. They are read from what
 *   ScrapeLock already stores (option hooks, the scheduled events), so the code of those features is unchanged and
 *   their own emails are sent as before;
 * - the queue: an event is never sent while a visitor waits. It is queued (in the object cache / APCu through
 *   PNCP_Defer in a visitor's request where such a store exists, else in a non-autoloaded option) and sent from a
 *   scheduled event, or at the end of a wp-admin, WP-Cron or WP-CLI request;
 * - de-duplication: the same event again within "dedupe_minutes" becomes one message with a count;
 * - delivery (PNCP_Alerts_Send): timeouts, retries with backoff, a per-channel limit of messages per hour.
 *
 * Everything is off until the owner turns a channel on (Attacks tab, "Alerts"). The tokens and webhook addresses
 * are kept in an option of their own that is not autoloaded, never shown in full and never exported.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alert events, their queue and the scheduled run.
 */
final class PNCP_Alerts {

	/**
	 * Settings (autoloaded: small, no secrets). Read only when an event happens, never on every request.
	 */
	const OPTION = 'pncp_alerts';

	/**
	 * Tokens, webhook addresses and the signing secret (not autoloaded, not exported).
	 */
	const SECRETS = 'pncp_alerts_secrets';

	/**
	 * The queue: items waiting, when each event was last sent, how many were dropped (not autoloaded).
	 */
	const QUEUE = 'pncp_alerts_queue';

	/**
	 * Last delivery of each channel and the messages of the last hour (not autoloaded).
	 */
	const STATUS = 'pncp_alerts_status';

	/**
	 * What the scheduled run saw last time (Emergency Mode, breaker, lists, version, summary time).
	 */
	const STATE = 'pncp_alerts_state';

	/**
	 * One sending run at a time.
	 */
	const LOCK = 'pncp_alerts_lock';

	/**
	 * Scheduled events: the run every five minutes (only while a channel is on), and a run right after an event
	 * queued in a visitor's request.
	 */
	const CRON_TICK = 'pncp_alerts_tick';
	const CRON_SEND = 'pncp_alerts_send';
	const SCHEDULE  = 'pncp_five_minutes';

	/**
	 * PNCP_Defer queue name.
	 */
	const DEFER_QUEUE = 'alerts';

	/**
	 * The channels.
	 */
	const CHANNELS = array( 'email', 'telegram', 'slack', 'webhook' );

	/**
	 * At most this many messages wait; older ones are dropped (and counted).
	 */
	const MAX_QUEUE = 50;

	/**
	 * Lines kept per message (e.g. IPs), and tries per channel before a message is given up.
	 */
	const MAX_LINES = 5;
	const MAX_TRIES = 5;

	/**
	 * Seconds one sending run may take.
	 */
	const RUN_SECONDS = 25;

	/**
	 * Whether this request queued something (sent at its end when it is not a visitor's request).
	 *
	 * @var bool
	 */
	private static $queued = false;

	/**
	 * Registers the hooks. Cheap: nothing is read until an event happens.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Five minutes, only while a channel is on.
		add_action( self::CRON_TICK, array( __CLASS__, 'tick' ) );
		add_action( self::CRON_SEND, array( __CLASS__, 'process' ) );
		PNCP_Defer::handle( self::DEFER_QUEUE, array( __CLASS__, 'store_deferred' ) );

		// Other code hands an event over: do_action( 'pncp_alert', 'group', 'key', 'Title', array( 'line' ) ).
		add_action( 'pncp_alert', array( __CLASS__, 'notify' ), 10, 4 );

		// The events, read from what ScrapeLock stores anyway.
		add_action( 'update_option_' . PNCP_Options::EMERGENCY_OPTION, array( __CLASS__, 'on_emergency' ), 10, 2 );
		add_action( 'add_option_' . PNCP_Options::EMERGENCY_OPTION, array( __CLASS__, 'on_emergency_added' ), 10, 2 );
		add_action( PNCP_Surge::MAIL_ALERT, array( __CLASS__, 'on_surge' ), 20, 2 );
		add_action( 'update_option_' . PNCP_Login::LOCKS_OPTION, array( __CLASS__, 'on_locks' ), 10, 2 );
		add_action( 'add_option_' . PNCP_Login::LOCKS_OPTION, array( __CLASS__, 'on_locks_added' ), 10, 2 );
		add_action( 'update_site_option_' . PNCP_Lockdown::LOG_OPTION, array( __CLASS__, 'on_lockdown_log' ), 10, 3 );
		add_action( 'add_site_option_' . PNCP_Lockdown::LOG_OPTION, array( __CLASS__, 'on_lockdown_log_added' ), 10, 2 );
		add_action( 'update_option_' . PNCP_OPTION, array( __CLASS__, 'on_settings' ), 10, 2 );
		add_action( 'deactivate_' . plugin_basename( PNCP_FILE ), array( __CLASS__, 'on_deactivate' ), 20 );

		if ( self::backend() ) {
			add_action( 'shutdown', array( __CLASS__, 'at_shutdown' ), 20 );
		}
		if ( is_admin() ) {
			PNCP_Alerts_Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'scrapelock alerts', 'PNCP_Alerts_Cli' );
		}
	}

	/**
	 * The five-minute schedule.
	 *
	 * @param array<string, array{interval:int, display:string}> $schedules Schedules.
	 * @return array<string, array{interval:int, display:string}>
	 */
	public static function schedules( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'ScrapeLock: every 5 minutes',
		);
		return $schedules;
	}

	/**
	 * A request that may send: a scheduled event, WP-CLI, or a wp-admin page (not admin-ajax, which visitors use).
	 *
	 * @return bool
	 */
	public static function backend() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}
		return is_admin() && ! wp_doing_ajax();
	}

	/* ---------- Settings ---------- */

	/**
	 * The event groups, without their labels: what defaults(), normalize() and wants() need. No translated text
	 * here, so a settings save before init (another plugin on plugins_loaded) loads no translation early.
	 *
	 * @return string[]
	 */
	public static function group_keys() {
		return array( 'emergency', 'surge', 'login', 'lockdown', 'lockdown_blocked', 'ip_banned', 'lists', 'breaker', 'plugin', 'summary' );
	}

	/**
	 * The event groups the owner can tick, with their labels (admin screens only).
	 *
	 * @return array<string, string>
	 */
	public static function groups() {
		return array(
			'emergency' => __( 'Emergency Mode started or stopped (by hand or automatically)', 'scrapelock' ),
			'surge'     => __( 'Unusual surge of traffic (attack spike)', 'scrapelock' ),
			'login'     => __( 'Many failed sign-ins: IPs blocked, accounts paused', 'scrapelock' ),
			'lockdown'  => __( 'Lockdown locked, unlocked, or its data changed outside WordPress', 'scrapelock' ),
			// 3.14.0 review fix: the changes Lockdown refused while locked (off by default).
			'lockdown_blocked' => __( 'A change refused while Lockdown keeps the site locked', 'scrapelock' ),
			'ip_banned' => __( 'An IP added to “Always blocked IPs” (at most one message per waiting time)', 'scrapelock' ),
			'lists'     => __( 'Download of CrowdSec or the official IP lists failing for hours', 'scrapelock' ),
			'breaker'   => __( 'Circuit breaker tripped (a slow disk, Redis or DNS)', 'scrapelock' ),
			'plugin'    => __( 'ScrapeLock deactivated or updated, protection turned off', 'scrapelock' ),
			'summary'   => __( 'Daily summary', 'scrapelock' ),
		);
	}

	/**
	 * The defaults: every channel off; most events ticked, so that turning a channel on is enough.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		$events = array();
		foreach ( self::group_keys() as $group ) {
			$events[ $group ] = in_array( $group, array( 'ip_banned', 'summary', 'lockdown_blocked' ), true ) ? 0 : 1;
		}
		return array(
			'channels'     => array(
				'email'    => array(
					'on' => 0,
					'to' => '',
				),
				'telegram' => array(
					'on'      => 0,
					'chat_id' => '',
				),
				'slack'    => array( 'on' => 0 ),
				'webhook'  => array( 'on' => 0 ),
			),
			'events'       => $events,
			'dedupe'       => 30,
			'per_hour'     => 20,
			'list_hours'   => 12,
			'summary_hour' => 8,
			'mask_ips'     => 0,
		);
	}

	/**
	 * Ranges of the numbers.
	 *
	 * @return array<string, array{0:int, 1:int}>
	 */
	public static function ranges() {
		return array(
			'dedupe'       => array( 1, 1440 ),
			'per_hour'     => array( 1, 120 ),
			'list_hours'   => array( 1, 168 ),
			'summary_hour' => array( 0, 23 ),
		);
	}

	/**
	 * The settings, filled in with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		return self::normalize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Settings of every key and type.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return array<string, mixed>
	 */
	public static function normalize( $s ) {
		$d   = self::defaults();
		$out = $d;
		foreach ( self::CHANNELS as $ch ) {
			$in                           = isset( $s['channels'][ $ch ] ) && is_array( $s['channels'][ $ch ] ) ? $s['channels'][ $ch ] : array();
			$out['channels'][ $ch ]['on'] = empty( $in['on'] ) ? 0 : 1;
		}
		$out['channels']['email']['to']         = isset( $s['channels']['email']['to'] ) ? self::clean_emails( (string) $s['channels']['email']['to'] ) : '';
		$out['channels']['telegram']['chat_id'] = isset( $s['channels']['telegram']['chat_id'] ) ? self::clean_chat_id( (string) $s['channels']['telegram']['chat_id'] ) : '';
		foreach ( array_keys( $d['events'] ) as $group ) {
			if ( isset( $s['events'][ $group ] ) ) {
				$out['events'][ $group ] = empty( $s['events'][ $group ] ) ? 0 : 1;
			}
		}
		foreach ( self::ranges() as $key => $range ) {
			if ( isset( $s[ $key ] ) && is_numeric( $s[ $key ] ) ) {
				$out[ $key ] = max( $range[0], min( $range[1], (int) $s[ $key ] ) );
			}
		}
		$out['mask_ips'] = empty( $s['mask_ips'] ) ? 0 : 1;
		return $out;
	}

	/**
	 * Saves the settings (and schedules or removes the five-minute run).
	 *
	 * @param array<string, mixed> $s Settings.
	 */
	public static function save( $s ) {
		$s = self::normalize( $s );
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $s, '', true );
		} else {
			update_option( self::OPTION, $s, true );
		}
		self::ensure_cron();
	}

	/**
	 * The secrets.
	 *
	 * @return array{telegram_token:string, slack_url:string, webhook_url:string, webhook_secret:string}
	 */
	public static function secrets() {
		$stored = get_option( self::SECRETS, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$out    = array(
			'telegram_token' => '',
			'slack_url'      => '',
			'webhook_url'    => '',
			'webhook_secret' => '',
		);
		foreach ( array_keys( $out ) as $key ) {
			$out[ $key ] = isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) ? $stored[ $key ] : '';
		}
		return $out;
	}

	/**
	 * Saves the secrets, never autoloaded.
	 *
	 * @param array<string, string> $secrets Secrets.
	 */
	public static function save_secrets( $secrets ) {
		$secrets = array_merge( self::secrets(), array_map( 'strval', $secrets ) );
		if ( false === get_option( self::SECRETS, false ) ) {
			add_option( self::SECRETS, $secrets, '', false );
		} else {
			update_option( self::SECRETS, $secrets, false );
		}
	}

	/**
	 * Valid addresses of a list (comma, semicolon, space or line separated), at most 10.
	 *
	 * @param string $raw List.
	 * @return string
	 */
	public static function clean_emails( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
			$email = sanitize_email( $email );
			if ( '' !== $email && is_email( $email ) && ! in_array( $email, $out, true ) ) {
				$out[] = $email;
			}
		}
		return implode( ', ', array_slice( $out, 0, 10 ) );
	}

	/**
	 * A Telegram chat id: a number (negative for groups and channels) or @channelname; '' when neither.
	 *
	 * @param string $raw Value.
	 * @return string
	 */
	public static function clean_chat_id( $raw ) {
		$raw = trim( $raw );
		return preg_match( '/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/', $raw ) ? $raw : '';
	}

	/**
	 * Is the channel set up (its address, token or webhook saved)? Reads the secrets.
	 *
	 * @param string               $ch      Channel.
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, string>|null $secrets Secrets (null: read them).
	 * @return bool
	 */
	public static function configured( $ch, $s = null, $secrets = null ) {
		$s       = null === $s ? self::settings() : $s;
		$secrets = null === $secrets ? self::secrets() : $secrets;
		switch ( $ch ) {
			case 'email':
				return '' !== self::email_recipients( $s );
			case 'telegram':
				return '' !== $secrets['telegram_token'] && '' !== (string) $s['channels']['telegram']['chat_id'];
			case 'slack':
				return '' !== $secrets['slack_url'];
			case 'webhook':
				return '' !== $secrets['webhook_url'];
		}
		return false;
	}

	/**
	 * The email channel's recipients: the addresses given, or the administration address.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	public static function email_recipients( $s ) {
		$to = (string) $s['channels']['email']['to'];
		if ( '' === $to ) {
			$admin = (string) ( is_multisite() ? get_site_option( 'admin_email' ) : get_option( 'admin_email' ) );
			$to    = is_email( $admin ) ? $admin : '';
		}
		return $to;
	}

	/**
	 * The channels that are on (their switch only: the settings saved them on only when set up).
	 *
	 * @param array<string, mixed>|null $s Settings.
	 * @return string[]
	 */
	public static function channels_on( $s = null ) {
		$s   = null === $s ? self::settings() : $s;
		$out = array();
		foreach ( self::CHANNELS as $ch ) {
			if ( ! empty( $s['channels'][ $ch ]['on'] ) ) {
				$out[] = $ch;
			}
		}
		return $out;
	}

	/**
	 * Is any channel on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) self::channels_on();
	}

	/**
	 * Is this group of events wanted (ticked, and a channel on)?
	 *
	 * @param string $group Group.
	 * @return bool
	 */
	public static function wants( $group ) {
		$s = self::settings();
		return ! empty( $s['events'][ $group ] ) && (bool) self::channels_on( $s );
	}

	/**
	 * Keeps the five-minute run scheduled while a channel is on, and removes it otherwise.
	 */
	public static function ensure_cron() {
		$next = wp_next_scheduled( self::CRON_TICK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON_TICK );
		} elseif ( ! self::enabled() && $next ) {
			wp_unschedule_hook( self::CRON_TICK );
		}
	}

	/**
	 * An IP as the messages show it: masked ("203.0.113.0") with "Hide the last part of IPs" here, or while
	 * Traffic masks IPs ("traffic_ip_mode").
	 *
	 * @param string $ip IP or ban key.
	 * @return string
	 */
	public static function ip_text( $ip ) {
		$ip     = (string) $ip;
		$stored = PNCP_Options::stored();
		if ( '' === $ip || ( empty( self::settings()['mask_ips'] ) && ( ! isset( $stored['traffic_ip_mode'] ) || 'masked' !== $stored['traffic_ip_mode'] ) ) ) {
			return $ip;
		}
		$bare   = false !== strpos( $ip, '/' ) ? substr( $ip, 0, (int) strpos( $ip, '/' ) ) : $ip;
		$masked = PNCP_Traffic::mask_ip( $bare );
		return '' === $masked ? '' : $masked;
	}

	/* ---------- Events ---------- */

	/**
	 * Queues an event, if its group is ticked and a channel is on. The public entry point (also the action
	 * `pncp_alert`).
	 *
	 * 3.14.0 review fix: every argument but the group may be missing or of another type (a caller of the action with
	 * fewer arguments made it fail); the event "lockdown_blocked" of the group "lockdown" has its own tick.
	 *
	 * @param string   $group Group (see groups()), or 'test'.
	 * @param string   $key   Event key: the same key within the waiting time becomes one message with a count.
	 * @param string   $title Short title (plain text; '' = the key).
	 * @param string[] $lines Details (plain text; IPs already through ip_text()).
	 * @return bool Whether it was queued.
	 */
	public static function notify( $group, $key = '', $title = '', $lines = array() ) {
		$group = sanitize_key( is_scalar( $group ) ? (string) $group : '' );
		$key   = is_scalar( $key ) && '' !== (string) $key ? (string) $key : $group;
		$title = is_scalar( $title ) && '' !== (string) $title ? (string) $title : $key;
		$lines = is_array( $lines ) ? $lines : array();
		if ( '' === $group || ! self::wants( 'lockdown' === $group && 'lockdown_blocked' === $key ? 'lockdown_blocked' : $group ) ) {
			return false;
		}
		$row = array(
			'g'  => $group,
			'k'  => substr( sanitize_key( (string) $key ), 0, 60 ),
			't'  => self::plain( (string) $title, 200 ),
			'l'  => array_slice( array_map( array( __CLASS__, 'line' ), array_values( (array) $lines ) ), 0, self::MAX_LINES ),
			'at' => time(),
			'n'  => 1,
		);
		if ( PNCP_Defer::active() && PNCP_Defer::push( self::DEFER_QUEUE, $row ) ) {
			return true; // A visitor's request with a persistent store: the scheduled event takes it from there.
		}
		self::add_to_queue( array( $row ) );
		if ( ! self::backend() && ! wp_next_scheduled( self::CRON_SEND ) ) {
			wp_schedule_single_event( time(), self::CRON_SEND ); // Sent by WP-Cron, not by this visitor's request.
		}
		return true;
	}

	/**
	 * Plain text, one line, at most $max characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function plain( $text, $max ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * One detail line.
	 *
	 * @param mixed $line Line.
	 * @return string
	 */
	private static function line( $line ) {
		return self::plain( is_scalar( $line ) ? (string) $line : '', 300 );
	}

	/**
	 * Emergency Mode's end time changed (update_option).
	 *
	 * @param mixed $old   Old value.
	 * @param mixed $value New value.
	 */
	public static function on_emergency( $old, $value ) {
		if ( ! self::wants( 'emergency' ) ) {
			return;
		}
		$now = time();
		$old = (int) $old;
		$new = (int) $value;
		if ( $new > $now && $old <= $now ) {
			self::emergency_started( $new );
		} elseif ( $new <= $now && $old > $now ) {
			self::set_state( array( 'em_until' => 0 ) );
			self::notify( 'emergency', 'emergency_stop', __( 'Emergency Mode stopped', 'scrapelock' ), array( __( 'Stopped by hand (ScrapeLock page, WP-CLI or the Abilities API).', 'scrapelock' ) ) );
		}
	}

	/**
	 * Emergency Mode's end time saved for the first time (add_option).
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value.
	 */
	public static function on_emergency_added( $option, $value ) {
		self::on_emergency( 0, $value );
	}

	/**
	 * Emergency Mode started: automatically (the surge check, in a visitor's request or the scheduled event that
	 * carries out its decision) or by hand.
	 *
	 * @param int $until End.
	 */
	private static function emergency_started( $until ) {
		// 3.14.3: a hub's signed request has no user, but a person asked for it.
		$auto  = doing_action( 'pncp_defer_flush' ) || ( ! self::backend() && ! current_user_can( 'manage_options' ) && ! ( class_exists( 'PNCP_Hub', false ) && PNCP_Hub::answering() ) );
		$lines = array(
			/* translators: %s: date and time */
			sprintf( __( 'Until %s.', 'scrapelock' ), wp_date( 'Y-m-d H:i', $until ) ),
			$auto ? __( 'Started automatically: the site received far more pages per minute than usual.', 'scrapelock' ) : __( 'Started by hand.', 'scrapelock' ),
		);
		if ( self::backend() ) {
			self::set_state( array( 'em_until' => $until ) );
		}
		self::notify( 'emergency', 'emergency_start', $auto ? __( 'Emergency Mode started automatically', 'scrapelock' ) : __( 'Emergency Mode started', 'scrapelock' ), $lines );
	}

	/**
	 * The surge alert ("notify" mode of the automatic Emergency Mode), from its scheduled event.
	 *
	 * @param int $count     Pages in the last minute.
	 * @param int $threshold Threshold.
	 */
	public static function on_surge( $count, $threshold ) {
		self::notify(
			'surge',
			'surge',
			__( 'Unusual surge of traffic', 'scrapelock' ),
			array(
				/* translators: 1: pages per minute, 2: threshold */
				sprintf( __( '%1$d pages per minute, above the %2$d that count as an attack. Emergency Mode was not started: open the ScrapeLock page to start it.', 'scrapelock' ), (int) $count, (int) $threshold ),
			)
		);
	}

	/**
	 * Paused usernames changed (update_option): the new pauses.
	 *
	 * @param mixed $old   Old locks.
	 * @param mixed $value New locks.
	 */
	public static function on_locks( $old, $value ) {
		if ( ! self::wants( 'login' ) ) {
			return;
		}
		$old   = is_array( $old ) ? $old : array();
		$lines = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $lock ) {
			if ( isset( $old[ $key ] ) || ! is_array( $lock ) || empty( $lock['until'] ) || (int) $lock['until'] <= time() ) {
				continue;
			}
			$lines[] = sprintf(
				/* translators: 1: username, 2: time */
				__( 'Account “%1$s”: sign-ins paused until %2$s.', 'scrapelock' ),
				isset( $lock['u'] ) ? (string) $lock['u'] : '',
				wp_date( 'H:i', (int) $lock['until'] )
			);
		}
		if ( $lines ) {
			self::notify( 'login', 'login_lock', __( 'Account paused after many wrong passwords', 'scrapelock' ), $lines );
		}
	}

	/**
	 * The first pause (add_option).
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Locks.
	 */
	public static function on_locks_added( $option, $value ) {
		self::on_locks( array(), $value );
	}

	/**
	 * Lockdown's log changed (update_site_option): its new entries.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New log.
	 * @param mixed  $old    Old log.
	 */
	public static function on_lockdown_log( $option, $value, $old ) {
		if ( ! self::wants( 'lockdown' ) ) {
			return;
		}
		$seen = array();
		foreach ( is_array( $old ) ? $old : array() as $entry ) {
			$seen[ md5( (string) wp_json_encode( $entry ) ) ] = true;
		}
		$kinds = array(
			'locked'        => array( 'lockdown_locked', __( 'Site locked (Lockdown)', 'scrapelock' ) ),
			'relocked'      => array( 'lockdown_locked', __( 'Site locked (Lockdown)', 'scrapelock' ) ),
			'relocked_auto' => array( 'lockdown_locked', __( 'Site locked again automatically (Lockdown)', 'scrapelock' ) ),
			'unlocked'      => array( 'lockdown_unlocked', __( 'Site unlocked (Lockdown)', 'scrapelock' ) ),
			'tampered'      => array( 'lockdown_tamper', __( 'Lockdown data was changed outside WordPress', 'scrapelock' ) ),
			'db_code'       => array( 'lockdown_tamper', __( 'Code was added to the database while the site was locked', 'scrapelock' ) ),
			'integrity'     => array( 'lockdown_tamper', __( 'Code files changed while the site was locked', 'scrapelock' ) ),
			'quarantine'    => array( 'lockdown_tamper', __( 'A plugin was quarantined while the site was locked', 'scrapelock' ) ),
		);
		$found = array();
		foreach ( array_slice( is_array( $value ) ? $value : array(), 0, 10 ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['event'] ) || isset( $seen[ md5( (string) wp_json_encode( $entry ) ) ] ) ) {
				continue;
			}
			$event = (string) $entry['event'];
			if ( ! isset( $kinds[ $event ] ) ) {
				continue;
			}
			list( $key, $title ) = $kinds[ $event ];
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = array( $title, array() );
			}
			$line = '';
			if ( ! empty( $entry['user'] ) ) {
				/* translators: %s: username */
				$line = sprintf( __( 'By: %s', 'scrapelock' ), (string) $entry['user'] );
			}
			if ( 'lockdown_tamper' === $key && ! empty( $entry['detail'] ) ) {
				$line = trim( $line . ' ' . (string) $entry['detail'] );
			}
			if ( '' !== $line ) {
				$found[ $key ][1][] = $line;
			}
		}
		foreach ( $found as $key => $item ) {
			self::notify( 'lockdown', $key, $item[0], $item[1] );
		}
	}

	/**
	 * Lockdown's first log entry (add_site_option).
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Log.
	 */
	public static function on_lockdown_log_added( $option, $value ) {
		self::on_lockdown_log( $option, $value, array() );
	}

	/**
	 * The settings changed: IPs added to "Always blocked IPs".
	 *
	 * @param mixed $old   Old settings.
	 * @param mixed $value New settings.
	 */
	public static function on_settings( $old, $value ) {
		if ( ! is_array( $value ) || ! isset( $value['block_ips'] ) || ! self::wants( 'ip_banned' ) ) {
			return;
		}
		$before = is_array( $old ) && isset( $old['block_ips'] ) ? PNCP_Options::parse_list( (string) $old['block_ips'] ) : array();
		$added  = array_values( array_diff( PNCP_Options::parse_list( (string) $value['block_ips'] ), $before ) );
		if ( ! $added || count( $added ) > 50 ) {
			return; // Nothing new, or a whole list pasted / imported: not one alert per line.
		}
		$lines = array_map( array( __CLASS__, 'ip_text' ), $added );
		$send  = static function () use ( $lines ) {
			self::notify( 'ip_banned', 'ip_banned', __( 'IP blocked permanently', 'scrapelock' ), $lines );
		};
		// Saved before init (another plugin on plugins_loaded): the title is translated on init, not now.
		did_action( 'init' ) ? $send() : add_action( 'init', $send, 20 );
	}

	/**
	 * ScrapeLock is being deactivated: sent at once (nothing runs afterwards), and the events removed. Not while
	 * Lockdown keeps the site locked (the deactivation is refused then).
	 */
	public static function on_deactivate() {
		if ( PNCP_Lockdown::is_locked() ) {
			return;
		}
		if ( self::wants( 'plugin' ) ) {
			$user = wp_get_current_user();
			self::notify(
				'plugin',
				'plugin_deactivated',
				__( 'ScrapeLock was deactivated', 'scrapelock' ),
				/* translators: %s: username */
				$user->exists() ? array( sprintf( __( 'By: %s', 'scrapelock' ), $user->user_login ) ) : array( __( 'From WP-CLI or another plugin.', 'scrapelock' ) )
			);
			self::process( 10 );
		}
		wp_unschedule_hook( self::CRON_TICK );
		wp_unschedule_hook( self::CRON_SEND );
	}

	/* ---------- The scheduled run ---------- */

	/**
	 * The five-minute run: what is only seen by looking (Emergency Mode ended by itself, the breaker, the lists,
	 * an update, the failed sign-ins, the daily summary), then the queue is sent.
	 *
	 * @param int|null $now Time (tests).
	 */
	public static function tick( $now = null ) {
		if ( ! self::enabled() ) {
			wp_unschedule_hook( self::CRON_TICK );
			return;
		}
		$now   = null === $now ? time() : (int) $now;
		$s     = self::settings();
		$state = self::state();
		$new   = array();

		// Emergency Mode: ended by itself (a stop by hand was told by on_emergency()).
		$until = PNCP_Options::emergency_until();
		if ( $state['em_until'] > 0 && 0 === $until && ! empty( $s['events']['emergency'] ) ) {
			$itself = $state['em_until'] <= $now + MINUTE_IN_SECONDS;
			self::notify( 'emergency', 'emergency_stop', $itself ? __( 'Emergency Mode ended', 'scrapelock' ) : __( 'Emergency Mode stopped', 'scrapelock' ), $itself ? array( __( 'It ended by itself at the time it was set for.', 'scrapelock' ) ) : array() );
		}
		$new['em_until'] = $until;

		// The version: an update.
		if ( '' !== $state['version'] && PNCP_VERSION !== $state['version'] && ! empty( $s['events']['plugin'] ) ) {
			self::notify(
				'plugin',
				'plugin_updated',
				__( 'ScrapeLock was updated', 'scrapelock' ),
				/* translators: 1: old version, 2: new version */
				array( sprintf( __( 'From %1$s to %2$s.', 'scrapelock' ), $state['version'], PNCP_VERSION ) )
			);
		}
		$new['version'] = PNCP_VERSION;

		$new += self::check_breaker( $state, $s );
		$new += self::check_login( $state, $s );
		$new += self::check_lists( $state, $s, $now );
		$new += self::check_summary( $state, $s, $now );
		self::set_state( $new );
		self::process();
	}

	/**
	 * Circuit breaker trips since the last run (the first run only notes where the history stands).
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $s     Settings.
	 * @return array<string, mixed> State changes.
	 */
	private static function check_breaker( $state, $s ) {
		if ( ! class_exists( 'PNCP_Breaker' ) ) {
			return array();
		}
		$last  = (int) $state['breaker_at'];
		$max   = $last;
		$lines = array();
		foreach ( PNCP_Breaker::history() as $entry ) {
			$at  = (int) $entry['at'];
			$max = max( $max, $at );
			if ( $at > $last && $state['breaker_at'] > 0 ) {
				$lines[] = sprintf(
					/* translators: 1: feature, 2: milliseconds */
					__( '%1$s took %2$d ms: counting paused for a while (requests pass).', 'scrapelock' ),
					PNCP_Breaker_Status::label( (string) $entry['name'] ),
					isset( $entry['ms'] ) ? (int) $entry['ms'] : 0
				);
			}
		}
		if ( $lines && ! empty( $s['events']['breaker'] ) ) {
			self::notify( 'breaker', 'breaker', __( 'Circuit breaker tripped', 'scrapelock' ), $lines );
		}
		return array( 'breaker_at' => $last > 0 ? $max : max( $max, time() ) );
	}

	/**
	 * IPs blocked for failed sign-ins since the last run.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $s     Settings.
	 * @return array<string, mixed> State changes.
	 */
	private static function check_login( $state, $s ) {
		if ( empty( $s['events']['login'] ) ) {
			return array( 'ban_since' => time() );
		}
		$since = (int) $state['ban_since'];
		$max   = $since;
		$ips   = array();
		foreach ( PNCP_Log::active_bans( 200 ) as $ip => $ban ) {
			if ( 'login' !== $ban['reason'] ) {
				continue;
			}
			$max = max( $max, (int) $ban['since'] );
			if ( $since > 0 && (int) $ban['since'] > $since ) {
				$ips[] = self::ip_text( (string) $ip );
			}
		}
		if ( $ips ) {
			$lines = array(
				/* translators: %d: number of IPs */
				sprintf( _n( '%d IP blocked for too many failed sign-ins:', '%d IPs blocked for too many failed sign-ins:', count( $ips ), 'scrapelock' ), count( $ips ) ),
				implode( ', ', array_slice( $ips, 0, 10 ) ),
			);
			self::notify( 'login', 'login_ban', __( 'Many failed sign-ins', 'scrapelock' ), $lines );
		}
		return array( 'ban_since' => $since > 0 ? $max : max( $max, time() ) );
	}

	/**
	 * Downloads failing for more than "list_hours": CrowdSec, and the official IP lists (refreshed daily).
	 * Told once per failure; again only after the download has worked in between.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $s     Settings.
	 * @param int                  $now   Time.
	 * @return array<string, mixed> State changes.
	 */
	private static function check_lists( $state, $s, $now ) {
		$hours   = (int) $s['list_hours'];
		$failing = array();
		$names   = array();
		$cs_err  = 0;
		if ( PNCP_Crowdsec::enabled() ) {
			$cs = PNCP_Crowdsec::state();
			if ( '' !== (string) $cs['error'] ) {
				$cs_err = $state['cs_err_since'] > 0 ? (int) $state['cs_err_since'] : $now;
				$from   = max( (int) $cs['synced'], $cs_err );
				if ( $now - $from > $hours * HOUR_IN_SECONDS ) {
					$failing['crowdsec'] = 1;
					$names['crowdsec']   = 'CrowdSec: ' . self::plain( (string) $cs['error'], 160 );
				}
			}
		}
		$updated = PNCP_Ip::lists_updated();
		$missing = array();
		$never   = array();
		foreach ( array_unique( PNCP_Ip::needed_lists() ) as $list ) {
			if ( empty( $updated[ $list ] ) ) {
				// 3.14.3: never downloaded: counted from when it was first seen missing.
				$missing[ $list ] = ! empty( $state['lists_missing'][ $list ] ) ? (int) $state['lists_missing'][ $list ] : $now;
				if ( $now - $missing[ $list ] > DAY_IN_SECONDS + $hours * HOUR_IN_SECONDS ) {
					$failing[ $list ] = 1;
					/* translators: %s: list name */
					$never[ $list ] = sprintf( __( 'IP list “%s” was never downloaded.', 'scrapelock' ), $list );
				}
				continue;
			}
			if ( $now - $updated[ $list ] > DAY_IN_SECONDS + $hours * HOUR_IN_SECONDS ) {
				$failing[ $list ] = 1;
				/* translators: 1: list name, 2: date */
				$names[ $list ] = sprintf( __( 'IP list “%1$s”: last updated %2$s.', 'scrapelock' ), $list, wp_date( 'Y-m-d H:i', $updated[ $list ] ) );
			}
		}
		$told  = is_array( $state['lists'] ) ? $state['lists'] : array();
		$lines = array_values( array_diff_key( $names, $told ) );
		if ( $lines ) {
			/* translators: %d: hours */
			array_unshift( $lines, sprintf( _n( 'Failing for more than %d hour (the previous copy is still used):', 'Failing for more than %d hours (the previous copy is still used):', $hours, 'scrapelock' ), $hours ) );
		}
		$never = array_values( array_diff_key( $never, $told ) );
		$lines = $never ? array_merge( array( implode( ' ', $never ) ), $lines ) : $lines;
		if ( $lines && ! empty( $s['events']['lists'] ) ) {
			self::notify( 'lists', 'list_failing', __( 'List download failing', 'scrapelock' ), $lines );
		}
		return array(
			'lists'         => $failing,
			'lists_missing' => $missing,
			'cs_err_since'  => $cs_err,
		);
	}

	/**
	 * The daily summary, at "summary_hour" (site time).
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $s     Settings.
	 * @param int                  $now   Time.
	 * @return array<string, mixed> State changes.
	 */
	private static function check_summary( $state, $s, $now ) {
		if ( empty( $s['events']['summary'] ) ) {
			return array( 'summary_next' => 0 );
		}
		$next = (int) $state['summary_next'];
		if ( $next > 0 && $now >= $next ) {
			self::notify( 'summary', 'summary_' . wp_date( 'Ymd', $now ), __( 'Daily summary', 'scrapelock' ), self::summary_lines() );
			$next = 0;
		}
		if ( 0 === $next ) {
			$next = self::next_summary( (int) $s['summary_hour'], $now );
		}
		return array( 'summary_next' => $next );
	}

	/**
	 * The next time of day $hour (site time zone) after $now.
	 *
	 * @param int $hour Hour 0-23.
	 * @param int $now  Time.
	 * @return int
	 */
	public static function next_summary( $hour, $now ) {
		$tz   = wp_timezone();
		$date = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->setTime( max( 0, min( 23, $hour ) ), 0 );
		if ( $date->getTimestamp() <= $now ) {
			$date = $date->modify( '+1 day' );
		}
		return $date->getTimestamp();
	}

	/**
	 * The lines of the daily summary (last 24 hours).
	 *
	 * @return string[]
	 */
	public static function summary_lines() {
		/* translators: %s: number */
		$lines = array( sprintf( __( 'Blocked requests: %s', 'scrapelock' ), number_format_i18n( PNCP_Log::total( 24, 'blocked' ) ) ) );
		/* translators: %s: number */
		$lines[] = sprintf( __( 'IPs blocked now: %s', 'scrapelock' ), number_format_i18n( PNCP_Log::count_bans() ) );
		if ( class_exists( 'PNCP_Attacks' ) && PNCP_Attacks::ready() ) {
			$sum = PNCP_Attacks::summary( 1 );
			/* translators: %s: number */
			$lines[] = sprintf( __( 'Failed sign-ins: %s', 'scrapelock' ), number_format_i18n( (int) $sum['login']['failed'] ) );
		}
		$until = PNCP_Options::emergency_until();
		/* translators: %s: date and time */
		$lines[] = $until ? sprintf( __( 'Emergency Mode: on until %s', 'scrapelock' ), wp_date( 'Y-m-d H:i', $until ) ) : __( 'Emergency Mode: off', 'scrapelock' );
		$lines[] = PNCP_Lockdown::is_locked() ? __( 'Lockdown: locked', 'scrapelock' ) : __( 'Lockdown: unlocked', 'scrapelock' );
		return $lines;
	}

	/**
	 * What the last run saw.
	 *
	 * @return array{em_until:int, version:string, breaker_at:int, ban_since:int, lists:array<string, int>, lists_missing:array<string, int>, cs_err_since:int, summary_next:int}
	 */
	public static function state() {
		$stored = get_option( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'em_until'      => isset( $stored['em_until'] ) ? (int) $stored['em_until'] : 0,
			'version'       => isset( $stored['version'] ) ? (string) $stored['version'] : '',
			'breaker_at'    => isset( $stored['breaker_at'] ) ? (int) $stored['breaker_at'] : 0,
			'ban_since'     => isset( $stored['ban_since'] ) ? (int) $stored['ban_since'] : 0,
			'lists'         => isset( $stored['lists'] ) && is_array( $stored['lists'] ) ? array_map( 'intval', $stored['lists'] ) : array(),
			'lists_missing' => isset( $stored['lists_missing'] ) && is_array( $stored['lists_missing'] ) ? array_map( 'intval', $stored['lists_missing'] ) : array(),
			'cs_err_since'  => isset( $stored['cs_err_since'] ) ? (int) $stored['cs_err_since'] : 0,
			'summary_next'  => isset( $stored['summary_next'] ) ? (int) $stored['summary_next'] : 0,
		);
	}

	/**
	 * Changes the state.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	private static function set_state( $changes ) {
		$state = array_merge( self::state(), $changes );
		if ( false === get_option( self::STATE, false ) ) {
			add_option( self::STATE, $state, '', false );
		} else {
			update_option( self::STATE, $state, false );
		}
	}

	/* ---------- The queue ---------- */

	/**
	 * The queue.
	 *
	 * @return array{items: array<string, array<string, mixed>>, recent: array<string, int>, dropped: int}
	 */
	public static function queue() {
		$q = get_option( self::QUEUE, array() );
		$q = is_array( $q ) ? $q : array();
		return array(
			'items'   => isset( $q['items'] ) && is_array( $q['items'] ) ? $q['items'] : array(),
			'recent'  => isset( $q['recent'] ) && is_array( $q['recent'] ) ? array_map( 'intval', $q['recent'] ) : array(),
			'dropped' => isset( $q['dropped'] ) ? (int) $q['dropped'] : 0,
		);
	}

	/**
	 * Saves the queue (not autoloaded).
	 *
	 * @param array<string, mixed> $q Queue.
	 */
	private static function save_queue( $q ) {
		if ( false === get_option( self::QUEUE, false ) ) {
			add_option( self::QUEUE, $q, '', false );
		} else {
			update_option( self::QUEUE, $q, false );
		}
	}

	/**
	 * Rows queued by visitors' requests in the object cache / APCu (PNCP_Defer::flush(), a scheduled event).
	 *
	 * @param array<int, mixed> $rows Rows.
	 */
	public static function store_deferred( $rows ) {
		self::add_to_queue( array_filter( (array) $rows, 'is_array' ) );
	}

	/**
	 * Adds events to the queue. An event whose key is already waiting adds to its count (and its lines); one whose
	 * key was sent less than "dedupe" minutes ago waits until then, so that what follows joins it.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows (g, k, t, l, at, n).
	 */
	public static function add_to_queue( $rows ) {
		if ( ! $rows ) {
			return;
		}
		$s      = self::settings();
		$window = (int) $s['dedupe'] * MINUTE_IN_SECONDS;
		wp_cache_delete( self::QUEUE, 'options' ); // 3.14.3: the queue as it is now, with what another request added since.
		$q = self::queue();
		foreach ( $rows as $row ) {
			if ( empty( $row['g'] ) || empty( $row['k'] ) ) {
				continue;
			}
			$key   = (string) $row['k'];
			$at    = isset( $row['at'] ) ? (int) $row['at'] : time();
			$lines = isset( $row['l'] ) ? array_values( (array) $row['l'] ) : array();
			$id    = self::waiting_id( $q['items'], $key );
			if ( '' !== $id ) {
				$item          = $q['items'][ $id ];
				$item['n']     = (int) $item['n'] + max( 1, isset( $row['n'] ) ? (int) $row['n'] : 1 );
				$item['last']  = max( (int) $item['last'], $at );
				$fresh         = array_values( array_diff( $lines, (array) $item['l'] ) );
				$kept          = array_slice( array_values( array_merge( (array) $item['l'], $fresh ) ), 0, self::MAX_LINES );
				$item['extra'] = (int) ( isset( $item['extra'] ) ? $item['extra'] : 0 ) + count( $fresh ) - ( count( $kept ) - count( (array) $item['l'] ) );
				$item['l']     = $kept;
				if ( ! empty( $row['t'] ) ) {
					$item['t'] = (string) $row['t']; // The latest title ("started automatically" after "started").
				}
				$q['items'][ $id ] = $item;
				continue;
			}
			$channels = array();
			foreach ( self::channels_on( $s ) as $ch ) {
				$channels[ $ch ] = array(
					'tries' => 0,
					'next'  => 0,
					'done'  => 0,
				);
			}
			if ( ! $channels ) {
				continue;
			}
			$recent = isset( $q['recent'][ $key ] ) ? (int) $q['recent'][ $key ] : 0;
			$id     = substr( md5( $key . '|' . $at . '|' . wp_rand() ), 0, 12 );

			$q['items'][ $id ] = array(
				'g'     => (string) $row['g'],
				'k'     => $key,
				't'     => isset( $row['t'] ) ? (string) $row['t'] : '',
				'l'     => array_slice( $lines, 0, self::MAX_LINES ),
				'n'     => max( 1, isset( $row['n'] ) ? (int) $row['n'] : 1 ),
				'first' => $at,
				'last'  => $at,
				'due'   => $recent > 0 && $recent + $window > $at ? $recent + $window : $at,
				'ch'    => $channels,
			);
		}
		if ( count( $q['items'] ) > self::MAX_QUEUE ) {
			$q['dropped'] += count( $q['items'] ) - self::MAX_QUEUE;
			$q['items']    = array_slice( $q['items'], -self::MAX_QUEUE, null, true );
		}
		self::save_queue( $q );
		self::$queued = true;
	}

	/**
	 * The waiting item of a key: queued and not sent to any channel yet.
	 *
	 * @param array<string, array<string, mixed>> $items Items.
	 * @param string                              $key   Key.
	 * @return string Item id, or ''.
	 */
	private static function waiting_id( $items, $key ) {
		foreach ( $items as $id => $item ) {
			if ( isset( $item['k'] ) && $key === $item['k'] && empty( $item['sent'] ) ) {
				return (string) $id;
			}
		}
		return '';
	}

	/**
	 * The end of a wp-admin, WP-Cron or WP-CLI request that queued something: sent now (the response to the
	 * browser is finished first where PHP-FPM / LiteSpeed allows).
	 */
	public static function at_shutdown() {
		if ( ! self::$queued || ! self::backend() ) {
			return;
		}
		PNCP_Defer::finish_request();
		self::process();
	}

	/**
	 * Sends what is due, one run at a time, never in a visitor's request.
	 *
	 * @param int $seconds Time this run may take.
	 * @return int Messages delivered.
	 */
	public static function process( $seconds = self::RUN_SECONDS ) {
		self::$queued = false;
		if ( ! self::backend() || PNCP_Defer::active() ) {
			return 0;
		}
		$q = self::queue();
		if ( ! $q['items'] || ! self::lock() ) {
			return 0;
		}
		$sent = 0;
		try {
			$until   = microtime( true ) + max( 1, (int) $seconds );
			$s       = self::settings();
			$secrets = self::secrets();
			$now     = time();
			$done    = array();
			foreach ( $q['items'] as $id => $item ) {
				if ( microtime( true ) > $until ) {
					break;
				}
				if ( (int) $item['due'] > $now ) {
					continue;
				}
				$text = null;
				foreach ( (array) $item['ch'] as $ch => $c ) {
					if ( ! empty( $c['done'] ) || (int) $c['next'] > $now || microtime( true ) > $until ) {
						continue;
					}
					if ( empty( $s['channels'][ $ch ]['on'] ) || ! self::configured( $ch, $s, $secrets ) ) {
						$item['ch'][ $ch ]['done'] = 1; // Turned off or emptied since: dropped for it.
						continue;
					}
					if ( ! PNCP_Alerts_Send::allowed( $ch, (int) $s['per_hour'] ) ) {
						$item['ch'][ $ch ]['next'] = $now + 5 * MINUTE_IN_SECONDS; // Over its hourly limit: later.
						continue;
					}
					$text   = null === $text ? self::text( $item ) : $text;
					$result = PNCP_Alerts_Send::deliver( $ch, $item, $text, $s, $secrets );
					++$item['ch'][ $ch ]['tries'];
					$item['sent'] = 1;
					if ( true === $result ) {
						$item['ch'][ $ch ]['done'] = 1;
						++$sent;
						continue;
					}
					$retry = PNCP_Alerts_Send::retry_after( $result, (int) $item['ch'][ $ch ]['tries'] );
					if ( $retry < 0 || (int) $item['ch'][ $ch ]['tries'] >= self::MAX_TRIES ) {
						$item['ch'][ $ch ]['done'] = 2; // Given up (recorded in the channel's status).
					} else {
						$item['ch'][ $ch ]['next'] = $now + $retry;
					}
				}
				$done[ $id ] = $item;
			}
			self::merge_back( $done, $now );
		} finally {
			self::unlock();
		}
		return $sent;
	}

	/**
	 * Writes the processed items back into the queue as it is now (events queued meanwhile are kept; an event
	 * added to an item while it was being sent stays as a new item with the difference).
	 *
	 * @param array<string, array<string, mixed>> $done Processed items.
	 * @param int                                 $now  Time.
	 */
	private static function merge_back( $done, $now ) {
		wp_cache_delete( self::QUEUE, 'options' );
		$q = self::queue();
		foreach ( $done as $id => $item ) {
			$finished = true;
			foreach ( (array) $item['ch'] as $c ) {
				if ( empty( $c['done'] ) ) {
					$finished = false;
				}
			}
			$fresh = isset( $q['items'][ $id ] ) ? $q['items'][ $id ] : null;
			if ( ! empty( $item['sent'] ) ) {
				$q['recent'][ (string) $item['k'] ] = $now;
			}
			if ( $finished ) {
				unset( $q['items'][ $id ] );
				if ( is_array( $fresh ) && (int) $fresh['n'] > (int) $item['n'] ) {
					$rest                    = $fresh;
					$rest['n']               = (int) $fresh['n'] - (int) $item['n'];
					$rest['sent']            = 0;
					$rest['first']           = (int) $item['last'];
					$rest['due']             = $now + self::settings()['dedupe'] * MINUTE_IN_SECONDS;
					$rest['ch']              = array_map(
						static function () {
							return array(
								'tries' => 0,
								'next'  => 0,
								'done'  => 0,
							);
						},
						(array) $item['ch']
					);
					$q['items'][ $id . 'r' ] = $rest;
				}
			} else {
				$item['n']         = is_array( $fresh ) ? max( (int) $item['n'], (int) $fresh['n'] ) : (int) $item['n'];
				$q['items'][ $id ] = $item;
			}
		}
		// Forget sends older than a day.
		foreach ( $q['recent'] as $key => $at ) {
			if ( $at < $now - DAY_IN_SECONDS ) {
				unset( $q['recent'][ $key ] );
			}
		}
		self::save_queue( $q );
	}

	/**
	 * Takes the sending lock (an option added once; one older than two runs is taken over).
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK, 0 );
		if ( $held < time() - 2 * self::RUN_SECONDS - 30 ) {
			delete_option( self::LOCK );
			return (bool) add_option( self::LOCK, time(), '', false );
		}
		return false;
	}

	/**
	 * Gives the lock back.
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * The message: the title, the details, how many times, the site and the ScrapeLock page. Plain text.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	public static function text( $item ) {
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array( sprintf( '%s · ScrapeLock: %s', '' !== $site ? $site : wp_parse_url( home_url(), PHP_URL_HOST ), (string) $item['t'] ) );
		foreach ( (array) $item['l'] as $line ) {
			$lines[] = (string) $line;
		}
		if ( ! empty( $item['extra'] ) ) {
			/* translators: %d: number of further details */
			$lines[] = sprintf( _n( '… and %d more.', '… and %d more.', (int) $item['extra'], 'scrapelock' ), (int) $item['extra'] );
		}
		$n = (int) $item['n'];
		if ( $n > 1 ) {
			$minutes = max( 1, (int) ceil( ( (int) $item['last'] - (int) $item['first'] ) / MINUTE_IN_SECONDS ) );
			/* translators: 1: number of times, 2: minutes */
			$lines[] = sprintf( _n( 'Happened %1$d times in %2$d minute.', 'Happened %1$d times in %2$d minutes.', $minutes, 'scrapelock' ), $n, $minutes );
		}
		if ( 'test' !== $item['g'] ) {
			$lines[] = PNCP_Status::settings_url();
		}
		return implode( "\n", $lines );
	}

	/**
	 * Sends a test message to one channel now (the button, WP-CLI). It need not be on, only set up.
	 *
	 * @param string $ch Channel.
	 * @return true|WP_Error
	 */
	public static function send_test( $ch ) {
		if ( ! in_array( $ch, self::CHANNELS, true ) ) {
			return new WP_Error( 'pncp_alerts_channel', __( 'Unknown channel.', 'scrapelock' ) );
		}
		$s       = self::settings();
		$secrets = self::secrets();
		if ( ! self::configured( $ch, $s, $secrets ) ) {
			return new WP_Error( 'pncp_alerts_setup', __( 'This channel is not set up yet: save its address or token first.', 'scrapelock' ) );
		}
		$item = array(
			'g'     => 'test',
			'k'     => 'test',
			't'     => __( 'Test message', 'scrapelock' ),
			/* translators: %s: channel name */
			'l'     => array( sprintf( __( 'If you can read this, alerts to %s work.', 'scrapelock' ), PNCP_Alerts_Send::label( $ch ) ) ),
			'n'     => 1,
			'first' => time(),
			'last'  => time(),
		);
		return PNCP_Alerts_Send::deliver( $ch, $item, self::text( $item ), $s, $secrets );
	}

	/**
	 * Uninstall: the options and the events.
	 */
	public static function uninstall() {
		foreach ( array( self::OPTION, self::SECRETS, self::QUEUE, self::STATUS, self::STATE, self::LOCK ) as $option ) {
			delete_option( $option );
		}
		wp_unschedule_hook( self::CRON_TICK );
		wp_unschedule_hook( self::CRON_SEND );
	}
}
