<?php
/**
 * 3.18.0: "Did I block a person?", in the Log tab.
 *
 * The blocked addresses of the block log (at most the last 7 days), in two groups: "maybe a visitor" and "surely a
 * bot", with the reasons for each. "Allow them" lifts the block and lets the address through for a time the
 * administrator chooses; it ends by itself.
 *
 * - What decides: the reasons of the refusals, the User-Agent, how many requests, a data center or a home network
 *   (the plugin's lists and the reverse DNS name), the country (when the country database is on).
 * - The reverse DNS names are looked up only by a scheduled event, never while the page loads, and only after an
 *   administrator opened the screen. They are deleted with the log entries they belong to.
 * - An allowed address is in the option PNCP_Options::ALLOWED with its end. The normal, early and pre-cache checks
 *   read it and compare the time themselves, so it ends on time also where WP-Cron does not run. The rules for Nginx
 *   and Apache hold no temporary blocks, so nothing changes there.
 * - Sign-in protection is not lifted: too many wrong passwords still pause an allowed address.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The screen, its background lookups and the addresses allowed for a time.
 */
final class PNCP_People {

	/**
	 * Option (not autoloaded): address => array{host: string|null, time: int, seen: int}. host: null = no name, '' =
	 * the lookup failed; seen: the last log entry of the address.
	 */
	const DNS = 'pncp_people_dns';

	/**
	 * Event: looks up the names that are missing.
	 */
	const DNS_CRON = 'pncp_people_dns';

	/**
	 * Event: deletes the entries whose time is up.
	 */
	const EXPIRE_CRON = 'pncp_people_expire';

	/**
	 * Addresses of the "maybe a visitor" group that are looked at.
	 */
	const MAX_PEOPLE = 100;

	/**
	 * Addresses of the "surely a bot" group that are shown.
	 */
	const MAX_BOTS = 20;

	/**
	 * Lookups per run of the event.
	 */
	const LOOKUPS = 20;

	/**
	 * Addresses that can be allowed for a time at once.
	 */
	const MAX_ALLOWED = 100;

	/**
	 * Refusals that a browser with a person never causes: one is enough for "surely a bot".
	 */
	const SURE = array( 'bot_ua', 'empty_ua', 'fake_crawler', 'fake_ai_bot', 'headless', 'fake_browser', 'trap', 'probe', 'challenge_fail', 'bad_ua', 'host_ip', 'paycrawl', 'signed_agent', 'signed_agent_ai' );

	/**
	 * Registers the hooks (wp-admin, scheduled events, WP-CLI).
	 */
	public static function init() {
		add_action( self::DNS_CRON, array( __CLASS__, 'look_up' ) );
		add_action( self::EXPIRE_CRON, array( __CLASS__, 'expire' ) );
		add_action( PNCP_Log::CRON, array( __CLASS__, 'expire' ), 20 );
		add_action( PNCP_Log::CRON, array( __CLASS__, 'forget_old_names' ), 21 );
	}

	/**
	 * The durations of "Allow them", in hours.
	 *
	 * @return array<int, string>
	 */
	public static function durations() {
		return array(
			1   => __( '1 hour', 'scrapelock' ),
			24  => __( '1 day', 'scrapelock' ),
			168 => __( '7 days', 'scrapelock' ),
			720 => __( '30 days', 'scrapelock' ),
		);
	}

	/**
	 * The address of the screen.
	 *
	 * @return string
	 */
	public static function url() {
		return PNCP_Status::settings_url( array( 'tab' => 'log' ) ) . '#pncp-sec-people';
	}

	/* ---------- Allowed for a time ---------- */

	/**
	 * Is it only part of an address (IPv4 /24 or IPv6 /48 with the rest removed, as "Traffic" stores masked ones)?
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function is_masked( $ip ) {
		return '' !== $ip && PNCP_Traffic::mask_ip( $ip ) === $ip;
	}

	/**
	 * Lets an address through for a number of hours, and lifts its block. An IPv6 address: its network, as blocked.
	 *
	 * @param string $ip    IP, or an IPv6 network as the blocks are stored.
	 * @param int    $hours One of durations().
	 * @return string allowed | invalid | masked | official | permanent | full | locked
	 */
	public static function allow( $ip, $hours ) {
		if ( PNCP_Lockdown::is_locked() ) {
			return 'locked';
		}
		$ip    = trim( (string) $ip );
		$base  = PNCP_Ip::normalize( explode( '/', $ip, 2 )[0] );
		$range = '' === $base ? '' : PNCP_Ip::limit_key( $base );
		$hours = (int) $hours;
		if ( '' === $base || ( $base !== $ip && $range !== $ip && PNCP_Ip::normalize( $ip ) !== $base ) || ! isset( self::durations()[ $hours ] ) ) {
			return 'invalid';
		}
		if ( false === strpos( $ip, '/' ) && self::is_masked( $base ) ) {
			return 'masked';
		}
		if ( '' !== PNCP_Ip::official_owner( $base ) ) {
			return 'official'; // Behind a CDN's address are all its visitors; the bots of a search engine pass anyway.
		}
		if ( PNCP_Options::is_blocked_permanently( $base ) || PNCP_Options::is_blocked_permanently( $range ) ) {
			return 'permanent';
		}
		$list = self::current();
		if ( ! isset( $list[ $range ] ) && count( $list ) >= self::MAX_ALLOWED ) {
			return 'full';
		}
		$list[ $range ] = array(
			'until' => time() + $hours * HOUR_IN_SECONDS,
			'at'    => time(),
		);
		self::save( $list ); // First, so that a request between the two is not blocked again.
		PNCP_Log::unban( $range );
		return 'allowed';
	}

	/**
	 * Stops allowing an address.
	 *
	 * @param string $range As stored.
	 * @return bool False while the site is locked.
	 */
	public static function disallow( $range ) {
		if ( PNCP_Lockdown::is_locked() ) {
			return false;
		}
		$list = self::current();
		unset( $list[ (string) $range ] );
		self::save( $list );
		return true;
	}

	/**
	 * The addresses allowed now.
	 *
	 * @return array<string, array{until: int, at: int}>
	 */
	public static function current() {
		$now = time();
		return array_filter(
			PNCP_Options::allowed_stored(),
			static function ( $row ) use ( $now ) {
				return $row['until'] > $now;
			}
		);
	}

	/**
	 * Stores the list, tells the pre-cache check, and schedules the next end.
	 *
	 * @param array<string, array{until: int, at: int}> $entries The list.
	 */
	private static function save( $entries ) {
		if ( $entries ) {
			update_option( PNCP_Options::ALLOWED, $entries, true );
		} else {
			delete_option( PNCP_Options::ALLOWED );
		}
		PNCP_Precheck::refresh();
		wp_unschedule_hook( self::EXPIRE_CRON );
		if ( $entries ) {
			wp_schedule_single_event( min( wp_list_pluck( $entries, 'until' ) ) + 1, self::EXPIRE_CRON );
		}
	}

	/**
	 * Deletes the entries whose time is up. (They count for nothing since that moment, see allowed_for_now().) Not
	 * while the site is locked: the option is one of the protected ones then.
	 */
	public static function expire() {
		$stored = PNCP_Options::allowed_stored();
		$list   = self::current();
		if ( $stored && count( $stored ) !== count( $list ) && ! PNCP_Lockdown::is_locked() ) {
			self::save( $list );
		}
	}

	/* ---------- The blocked addresses ---------- */

	/**
	 * How many days the screen looks back: 7, or as long as the log is kept.
	 *
	 * @return int
	 */
	public static function days() {
		return min( 7, max( 1, (int) PNCP_Options::stored()['log_retention'] ) );
	}

	/**
	 * What the log holds about the blocked addresses, counted at most every 5 minutes: three queries, each with a
	 * LIMIT, on the index of the time.
	 *
	 * @return array{maybe: array<string, array<string, mixed>>, bots: array<string, array<string, mixed>>}
	 */
	private static function rows() {
		$days = self::days();
		return PNCP_Log::aggregate(
			'people',
			$days * 24,
			static function () use ( $days ) {
				return self::count_rows( $days );
			}
		)['value'];
	}

	/**
	 * See rows().
	 *
	 * @param int $days Days back.
	 * @return array{maybe: array<string, array<string, mixed>>, bots: array<string, array<string, mixed>>}
	 */
	private static function count_rows( $days ) {
		global $wpdb;
		$out = array(
			'maybe' => array(),
			'bots'  => array(),
		);
		if ( ! PNCP_Log::ready() ) {
			return $out;
		}
		$since             = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table             = PNCP_Log::table();
		list( $min, $max ) = PNCP_Log::codes( 'blocked' );
		$sure              = implode( ', ', array_fill( 0, count( self::SURE ), '%s' ) );
		$account           = PNCP_Log::account_column() ? 'MAX(account)' : "''";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin screen, cached by aggregate(); $sure and $in hold only %s placeholders, $account a column.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ip, ua, reason, $account AS account, SUM(hits) AS n, MAX(created) AS last FROM %i WHERE created >= %s AND code >= %d AND code <= %d AND ip <> '' AND ua LIKE %s AND reason NOT IN ($sure) GROUP BY ip, ua, reason ORDER BY last DESC LIMIT 1000", array_merge( array( $table, $since, $min, $max, 'Mozilla/5.0 (%' ), self::SURE ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			$key = PNCP_Ip::limit_key( (string) $row['ip'] );
			if ( isset( $out['maybe'][ $key ] ) || count( $out['maybe'] ) < self::MAX_PEOPLE ) {
				self::add_row( $out['maybe'], $key, $row );
			}
		}
		// The same addresses, had they also done what only a bot does.
		$ips = array();
		foreach ( $out['maybe'] as $item ) {
			$ips = array_merge( $ips, array_keys( $item['ips'] ) );
		}
		if ( $ips ) {
			$ips  = array_slice( $ips, 0, 500 );
			$in   = implode( ', ', array_fill( 0, count( $ips ), '%s' ) );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ip, '' AS ua, reason, '' AS account, SUM(hits) AS n, MAX(created) AS last FROM %i WHERE created >= %s AND code >= %d AND code <= %d AND ip IN ($in) AND reason IN ($sure) GROUP BY ip, reason LIMIT 1000", array_merge( array( $table, $since, $min, $max ), $ips, self::SURE ) ), ARRAY_A );
			foreach ( $rows as $row ) {
				self::add_row( $out['maybe'], PNCP_Ip::limit_key( (string) $row['ip'] ), $row );
			}
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ip, MAX(ua) AS ua, reason, '' AS account, SUM(hits) AS n, MAX(created) AS last FROM %i WHERE created >= %s AND code >= %d AND code <= %d AND ip <> '' AND reason IN ($sure) GROUP BY ip, reason ORDER BY n DESC LIMIT 100", array_merge( array( $table, $since, $min, $max ), self::SURE ) ), ARRAY_A );
		// phpcs:enable
		foreach ( $rows as $row ) {
			self::add_row( $out['bots'], PNCP_Ip::limit_key( (string) $row['ip'] ), $row );
		}
		return $out;
	}

	/**
	 * Adds a grouped log row to its address.
	 *
	 * @param array<string, array<string, mixed>> $items Addresses.
	 * @param string                              $key   Address, or IPv6 network.
	 * @param array<string, mixed>                $row   Row.
	 */
	private static function add_row( &$items, $key, $row ) {
		if ( ! isset( $items[ $key ] ) ) {
			$items[ $key ] = array(
				'ips'     => array(),
				'uas'     => array(),
				'reasons' => array(),
				'account' => false,
				'hits'    => 0,
				'last'    => 0,
			);
		}
		$item   = &$items[ $key ];
		$n      = (int) $row['n'];
		$reason = (string) $row['reason'];

		$item['ips'][ (string) $row['ip'] ] = true;
		$item['reasons'][ $reason ]         = ( isset( $item['reasons'][ $reason ] ) ? $item['reasons'][ $reason ] : 0 ) + $n;
		$item['hits']                      += $n;
		$item['last']                       = max( $item['last'], (int) strtotime( $row['last'] . ' UTC' ) );
		$item['account']                    = $item['account'] || '' !== (string) $row['account'];
		if ( '' !== (string) $row['ua'] ) {
			$item['uas'][ (string) $row['ua'] ] = ( isset( $item['uas'][ (string) $row['ua'] ] ) ? $item['uas'][ (string) $row['ua'] ] : 0 ) + $n;
		}
	}

	/**
	 * The country of the site itself, from its time zone (Europe/Athens → GR); '' when it names no country.
	 *
	 * @return string
	 */
	private static function home_country() {
		$zone = (string) get_option( 'timezone_string' );
		if ( '' === $zone || ! in_array( $zone, timezone_identifiers_list(), true ) ) {
			return '';
		}
		$place = ( new DateTimeZone( $zone ) )->getLocation();
		return is_array( $place ) && isset( $place['country_code'] ) && preg_match( '/^[A-Z]{2}$/', (string) $place['country_code'] ) ? (string) $place['country_code'] : '';
	}

	/**
	 * Visitor or bot, and why.
	 *
	 * @param string               $key  Address, or IPv6 network.
	 * @param array<string, mixed> $item As add_row() makes it.
	 * @param string|null|false    $host Reverse DNS name; null = it has none, false = not known (yet).
	 * @param string               $ban  Reason of its block now ('' = not blocked now).
	 * @return array{bot: bool, why: string[], country: string}
	 */
	public static function judge( $key, $item, $host = false, $ban = '' ) {
		$ip      = explode( '/', (string) $key, 2 )[0];
		$sure    = array();
		$bot     = array();
		$person  = array();
		$reasons = $item['reasons'];
		if ( '' !== $ban && ! isset( $reasons[ $ban ] ) ) {
			$reasons[ $ban ] = 1;
		}
		foreach ( array_intersect( array_keys( $reasons ), self::SURE ) as $reason ) {
			$sure[] = PNCP_Log::reason_label( $reason );
		}
		$owner = PNCP_Ip::official_owner( $ip );
		if ( '' !== $owner ) {
			/* translators: %s: company, e.g. Anthropic or Cloudflare */
			$sure[] = sprintf( __( 'Official %s address', 'scrapelock' ), $owner );
		}
		foreach ( array_keys( $item['uas'] ) as $ua ) {
			$is = PNCP_Traffic_Ua::classify( (string) $ua, $ip );
			if ( 'browser' !== $is['family'] ) {
				/* translators: %s: name of a bot or program */
				$sure[] = sprintf( __( 'Its User-Agent is not a browser: %s', 'scrapelock' ), '' !== (string) $is['name'] ? $is['name'] : mb_substr( (string) $ua, 0, 60 ) );
				break;
			}
		}
		if ( $item['uas'] && ! $sure ) {
			$person[] = __( 'The User-Agent is a normal browser', 'scrapelock' );
		}
		if ( ! empty( $item['account'] ) ) {
			$person[] = __( 'Was signed in to an account', 'scrapelock' );
			$person[] = ''; // Counts twice.
		}
		if ( isset( $reasons['login'] ) || isset( $reasons['login_user'] ) ) {
			$person[] = __( 'Mistyped a password, as people do', 'scrapelock' );
		}
		if ( $item['hits'] <= 30 ) {
			$person[] = __( 'Few blocked requests', 'scrapelock' );
		} elseif ( $item['hits'] > 300 ) {
			$bot[] = __( 'Very many blocked requests', 'scrapelock' );
			$bot[] = '';
		}
		if ( isset( $reasons['crowdsec'] ) || isset( $reasons['rate_crowdsec'] ) ) {
			$bot[] = __( 'On the CrowdSec blocklist', 'scrapelock' );
			$bot[] = '';
		}
		$cloud = isset( $reasons['rate_datacenter'] ) || isset( $reasons['asn'] ) || PNCP_Ip::datacenter( $ip );
		if ( is_string( $host ) && '' !== $host ) {
			if ( preg_match( '/(?:dsl|dyn|dhcp|ppp|cable|broadband|mobile|wireless|gprs|\blte|ftth|fib(?:er|re)|\bpool|\bcust|\bhome|\bres(?:idential)?\b)/i', $host ) ) {
				/* translators: %s: reverse DNS name */
				$person[] = sprintf( __( 'Its name looks like a home or mobile connection: %s', 'scrapelock' ), $host );
				$person[] = '';
			} elseif ( preg_match( '/(?:amazonaws|googleusercontent|cloud|compute|server|vps|hosting|datacenter|hetzner|ovh|linode|vultr|contabo|digitalocean|crawl|spider|scan|bot\b)/i', $host ) ) {
				/* translators: %s: reverse DNS name */
				$bot[] = sprintf( __( 'Its name looks like a server: %s', 'scrapelock' ), $host );
				$bot[] = '';
			}
		}
		if ( $cloud ) {
			$bot[] = __( 'Comes from a data center', 'scrapelock' );
			$bot[] = '';
		}
		// The site's own database only: the CDN's country header is that of whoever looks at this page.
		$country = PNCP_Geo::needed() && PNCP_Geo::status()['updated'] ? (string) PNCP_Geo::lookup( $ip ) : '';
		if ( '' !== $country && self::home_country() === $country ) {
			$person[] = __( 'From the same country as the site', 'scrapelock' );
		}
		$is_bot = $sure || count( $bot ) > count( $person );
		return array(
			'bot'     => $is_bot,
			'why'     => array_values( array_unique( array_filter( $sure ? array_merge( $sure, $bot ) : ( $is_bot ? array_merge( $bot, $person ) : array_merge( $person, $bot ) ) ) ) ),
			'country' => $country,
		);
	}

	/**
	 * The two groups.
	 *
	 * @return array{maybe: array<string, array<string, mixed>>, bots: array<string, array<string, mixed>>}
	 */
	public static function groups() {
		$rows   = self::rows();
		$names  = self::names();
		$bans   = PNCP_Log::active_bans();
		$groups = array(
			'maybe' => array(),
			'bots'  => array(),
		);
		foreach ( $rows['maybe'] + $rows['bots'] as $key => $item ) {
			$key   = (string) $key;
			$ip    = explode( '/', $key, 2 )[0];
			$host  = isset( $names[ $key ] ) && '' !== $names[ $key ]['host'] ? $names[ $key ]['host'] : false;
			$judge = self::judge( $key, $item, $host, isset( $bans[ $key ] ) ? $bans[ $key ]['reason'] : '' );
			$item += $judge + array(
				'host'   => $host,
				'banned' => isset( $bans[ $key ] ) ? $bans[ $key ]['until'] : 0,
				'masked' => false === strpos( $key, '/' ) && self::is_masked( $ip ),
			);
			$groups[ $judge['bot'] ? 'bots' : 'maybe' ][ $key ] = $item;
		}
		uasort(
			$groups['bots'],
			static function ( $a, $b ) {
				return $b['hits'] <=> $a['hits'];
			}
		);
		$groups['bots'] = array_slice( $groups['bots'], 0, self::MAX_BOTS, true );
		return $groups;
	}

	/**
	 * How many blocked addresses may be people and are not allowed yet (for "For my site").
	 *
	 * @return int
	 */
	public static function count() {
		$count = 0;
		foreach ( array_keys( self::groups()['maybe'] ) as $key ) {
			$count += PNCP_Options::allowed_for_now( explode( '/', (string) $key, 2 )[0] ) ? 0 : 1;
		}
		return $count;
	}

	/* ---------- Reverse DNS, in the background ---------- */

	/**
	 * The names looked up.
	 *
	 * @return array<string, array{host: string|null, time: int, seen: int}>
	 */
	private static function names() {
		$raw = get_option( self::DNS, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * The addresses without a name yet: "maybe a visitor" first seen in the log; a failed lookup again after an hour.
	 *
	 * @return array<string, int> Address => its last log entry.
	 */
	private static function missing() {
		$names = self::names();
		$out   = array();
		foreach ( self::rows()['maybe'] as $key => $item ) {
			$known = isset( $names[ $key ] ) ? $names[ $key ] : null;
			if ( array_intersect( array_keys( $item['reasons'] ), self::SURE ) || ( $known && ( '' !== $known['host'] || $known['time'] > time() - HOUR_IN_SECONDS ) ) || self::is_masked( (string) $key ) ) {
				continue;
			}
			$out[ (string) $key ] = $item['last'];
		}
		return $out;
	}

	/**
	 * Event: looks up the missing names, at most LOOKUPS and 20 seconds per run.
	 */
	public static function look_up() {
		$missing = self::missing();
		if ( ! $missing ) {
			return;
		}
		$rows  = self::rows()['maybe'];
		$names = self::names();
		$stop  = microtime( true ) + 20;
		$done  = 0;
		foreach ( $missing as $key => $seen ) {
			if ( $done >= self::LOOKUPS || microtime( true ) > $stop ) {
				break;
			}
			$ip = (string) array_key_first( $rows[ $key ]['ips'] );
			/** This filter is documented in includes/class-pncp-bots.php */
			$pre           = apply_filters( 'pncp_reverse_dns', null, $ip );
			$host          = false === $pre ? null : ( is_string( $pre ) ? $pre : PNCP_Bots::reverse_dns( $ip, false ) );
			$names[ $key ] = array(
				'host' => null === $host ? null : substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $host ), 0, 253 ),
				'time' => time(),
				'seen' => (int) $seen,
			);
			++$done;
		}
		self::save_names( $names );
		if ( count( $missing ) > $done ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::DNS_CRON );
		}
	}

	/**
	 * Stores the names, without the ones whose log entries are gone.
	 *
	 * @param array<string, array{host: string|null, time: int, seen: int}> $names Names.
	 */
	private static function save_names( $names ) {
		$before = time() - max( 1, (int) PNCP_Options::stored()['log_retention'] ) * DAY_IN_SECONDS;
		$names  = array_filter(
			$names,
			static function ( $row ) use ( $before ) {
				return is_array( $row ) && isset( $row['seen'] ) && $row['seen'] > $before;
			}
		);
		if ( $names ) {
			update_option( self::DNS, array_slice( $names, -300, null, true ), false );
		} else {
			delete_option( self::DNS );
		}
	}

	/**
	 * Hourly, after the log's own cleanup: the names go with the log entries.
	 */
	public static function forget_old_names() {
		$names = self::names();
		if ( $names ) {
			self::save_names( $names );
		}
	}

	/* ---------- The screen ---------- */

	/**
	 * The section of the Log tab.
	 */
	public static function render() {
		$groups  = self::groups();
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$allowed = self::current();
		$waiting = self::missing();
		if ( $waiting && ! wp_next_scheduled( self::DNS_CRON ) ) {
			wp_schedule_single_event( time(), self::DNS_CRON );
		}
		?>
		<section class="pncp-card pncp-card--wide pncp-card--table" id="pncp-sec-people" aria-labelledby="pncp-people-title">
		<h2 id="pncp-people-title"><?php esc_html_e( 'Did I block a person?', 'scrapelock' ); ?> <span class="pncp-badge"><?php echo esc_html( number_format_i18n( count( $groups['maybe'] ) ) ); ?></span></h2>
		<?php
		$intro = PNCP_Admin_Fields::para(
			sprintf(
				/* translators: %s: number of days */
				_n( 'Blocked addresses of the last %s day that may be real visitors. A guess: read the reasons first.', 'Blocked addresses of the last %s days that may be real visitors. A guess: read the reasons first.', self::days(), 'scrapelock' ),
				number_format_i18n( self::days() )
			),
			__( '“Allow them” lifts the block and stops checking the address until the time you choose: no limits and no bot checks. It ends by itself. Everyone who shares the address (a company, a mobile network) is allowed too. Sign-in protection stays on. Rules already in your Nginx or Apache refuse bots by their User-Agent and are not affected.', 'scrapelock' )
		);
		echo $intro; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		if ( $waiting ) {
			echo '<p class="description">' . esc_html__( 'Some network names are still being looked up. Reload in a minute: a few addresses may change group.', 'scrapelock' ) . '</p>';
		}
		if ( $allowed ) {
			echo '<h3>' . esc_html__( 'Allowed for now', 'scrapelock' ) . '</h3><ul class="pncp-people-allowed">';
			foreach ( $allowed as $range => $row ) {
				echo '<li><code>' . esc_html( (string) $range ) . '</code> ';
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'until %s', 'scrapelock' ), wp_date( $format, $row['until'] ) ) ) . ' ';
				self::form( 'disallow_person', (string) $range );
				printf(
					'<button type="submit" class="button button-small" aria-label="%1$s">%2$s</button></form></li>',
					/* translators: %s: IP address */
					esc_attr( sprintf( __( 'Stop allowing %s', 'scrapelock' ), (string) $range ) ),
					esc_html__( 'Stop allowing', 'scrapelock' )
				);
			}
			echo '</ul>';
		}
		echo '<h3>' . esc_html__( 'Maybe a visitor', 'scrapelock' ) . '</h3>';
		self::table( $groups['maybe'], $format, __( 'Nobody: no blocked address looks like a real visitor.', 'scrapelock' ) );
		?>
		<details class="pncp-people-bots">
			<summary>
				<?php
				/* translators: %s: number of addresses */
				echo esc_html( sprintf( __( 'Surely a bot (the %s busiest)', 'scrapelock' ), number_format_i18n( count( $groups['bots'] ) ) ) );
				?>
			</summary>
			<?php self::table( $groups['bots'], $format, __( 'None.', 'scrapelock' ) ); ?>
		</details>
		</section>
		<?php
	}

	/**
	 * Opens a form of the Log tab's actions for an address.
	 *
	 * @param string $op Operation (PNCP_Admin::handle_log()).
	 * @param string $ip Address.
	 */
	private static function form( $op, $ip ) {
		printf( '<form method="post" action="%s" class="pncp-inline-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="pncp_log">';
		echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( 'pncp_log', '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
		printf( '<input type="hidden" name="op" value="%1$s"><input type="hidden" name="ip" value="%2$s">', esc_attr( $op ), esc_attr( $ip ) );
	}

	/**
	 * A group as a table.
	 *
	 * @param array<string, array<string, mixed>> $items  Addresses.
	 * @param string                              $format Date format.
	 * @param string                              $none   Text when there is none.
	 */
	private static function table( $items, $format, $none ) {
		if ( ! $items ) {
			echo '<p class="pncp-empty">' . esc_html( $none ) . '</p>';
			return;
		}
		?>
		<div class="pncp-table-wrap">
		<table class="widefat striped pncp-table pncp-people-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'IP', 'scrapelock' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Why this group', 'scrapelock' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Why it was blocked', 'scrapelock' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last seen', 'scrapelock' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'scrapelock' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $items as $key => $item ) :
					arsort( $item['reasons'] );
					arsort( $item['uas'] );
					?>
					<tr>
						<td>
							<code><?php echo esc_html( (string) $key ); ?></code>
							<?php echo '' !== $item['country'] ? '<span class="pncp-badge">' . esc_html( $item['country'] ) . '</span>' : ''; ?>
							<?php echo $item['banned'] ? '<span class="pncp-badge pncp-badge--bad">' . esc_html__( 'Blocked now', 'scrapelock' ) . '</span>' : ''; ?>
						</td>
						<td>
							<ul class="pncp-people-why">
								<?php foreach ( $item['why'] as $why ) : ?>
									<li><?php echo esc_html( $why ); ?></li>
								<?php endforeach; ?>
							</ul>
							<?php if ( $item['uas'] ) : ?>
								<span class="description pncp-ua"><?php echo esc_html( (string) array_key_first( $item['uas'] ) ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<?php
							foreach ( array_slice( $item['reasons'], 0, 3, true ) as $reason => $n ) {
								echo esc_html( PNCP_Log::reason_label( (string) $reason ) . ': ' . number_format_i18n( $n ) ) . '<br>';
							}
							?>
						</td>
						<td><?php echo esc_html( wp_date( $format, $item['last'] ) ); ?></td>
						<td><?php self::action( (string) $key, $item ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * "Allow them" with its duration, or why it is not offered.
	 *
	 * @param string               $key  Address, or IPv6 network.
	 * @param array<string, mixed> $item Its row.
	 */
	private static function action( $key, $item ) {
		if ( $item['masked'] ) {
			echo '<span class="description">' . esc_html__( 'Only part of this address is stored, so it cannot be allowed.', 'scrapelock' ) . '</span>';
			return;
		}
		if ( '' !== PNCP_Ip::official_owner( explode( '/', $key, 2 )[0] ) ) {
			return; // The reasons say whose address it is.
		}
		if ( PNCP_Options::is_blocked_permanently( $key ) ) {
			echo '<span class="pncp-badge pncp-badge--bad">' . esc_html__( 'Blocked permanently', 'scrapelock' ) . '</span>';
			return;
		}
		if ( PNCP_Options::allowed_for_now( explode( '/', $key, 2 )[0] ) ) {
			echo '<span class="pncp-badge">' . esc_html__( 'Allowed for now', 'scrapelock' ) . '</span>';
			return;
		}
		self::form( 'allow_person', $key );
		/* translators: %s: IP address */
		echo '<select name="hours" aria-label="' . esc_attr( sprintf( __( 'How long to allow %s', 'scrapelock' ), $key ) ) . '">';
		foreach ( self::durations() as $hours => $label ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $hours, selected( 24, $hours, false ), esc_html( $label ) );
		}
		printf(
			'</select> <button type="submit" class="button button-small" aria-label="%1$s">%2$s</button></form>',
			/* translators: %s: IP address */
			esc_attr( sprintf( __( 'Allow %s', 'scrapelock' ), $key ) ),
			esc_html__( 'Allow them', 'scrapelock' )
		);
	}
}
