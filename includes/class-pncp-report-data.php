<?php
/**
 * 3.14.0: the figures of the report (PNCP_Report), from what ScrapeLock already records: the Log (blocked
 * requests, the AI crawlers refused, the pages bots were after), the attack record, Traffic (when it collects: the
 * AI crawlers let through and the pages they read), the visits from AI assistants, Lockdown, the vulnerable points
 * and ScrapeLock's own Site Health checks. Grouped queries with LIMITs only, run in WP-Cron, WP-CLI or wp-admin and
 * kept 10 minutes; never on a visitor's request, and no request to the site itself or elsewhere.
 *
 * Every part is computed on its own: a part whose source is off, missing or fails says so and the rest of the
 * report is still made.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report figures.
 */
final class PNCP_Report_Data {

	/**
	 * Transient prefix of a computed report (with the period and the language).
	 */
	const CACHE = 'pncp_report_data_';

	/**
	 * Seconds a computed report is kept.
	 */
	const CACHE_TTL = 600;

	/**
	 * Rows of each list.
	 */
	const TOP = 8;

	/**
	 * User-Agents of refused requests classified for the AI crawler figures.
	 */
	const UA_SCAN = 300;

	/**
	 * The ScrapeLock Site Health checks the report reads (direct, local ones only: none of them requests anything).
	 */
	const HEALTH_TESTS = array( 'protection', 'emergency', 'monitor', 'ip_lists', 'real_ip', 'origin', 'early', 'precheck', 'lockdown', 'integrity', 'crowdsec', 'api_only' );

	/**
	 * The report of a period.
	 *
	 * @param string $period week | month.
	 * @param bool   $fresh  Compute it again (the scheduled email, WP-CLI).
	 * @return array<string, mixed>
	 */
	public static function build( $period = 'week', $fresh = false ) {
		$period = 'month' === $period ? 'month' : 'week';
		$key    = self::CACHE . $period . '_' . substr( md5( determine_locale() ), 0, 8 );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['generated'] ) ) {
				return $cached;
			}
		}
		$data = self::compute( $period, time() );
		set_transient( $key, $data, self::CACHE_TTL );
		return $data;
	}

	/**
	 * Forgets the computed reports (the "Refresh" link, tests).
	 */
	public static function flush() {
		foreach ( array( 'week', 'month' ) as $period ) {
			delete_transient( self::CACHE . $period . '_' . substr( md5( determine_locale() ), 0, 8 ) );
		}
	}

	/**
	 * Computes the report.
	 *
	 * @param string $period week | month.
	 * @param int    $now    Unix time.
	 * @return array<string, mixed>
	 */
	public static function compute( $period, $now ) {
		$days  = PNCP_Report::days( $period );
		$data  = array(
			'period'    => $period,
			'days'      => $days,
			'from'      => $now - $days * DAY_IN_SECONDS,
			'to'        => $now,
			'first_day' => $now - ( $days - 1 ) * DAY_IN_SECONDS, // The first day shown (the period's days are today and the days before).
			'generated' => $now,
			'site'      => array(
				'name' => (string) get_option( 'blogname' ),
				'url'  => home_url( '/' ),
			),
		);
		$parts = array(
			'status'       => 'status',
			'blocked'      => 'blocked',
			'attacks'      => 'attacks',
			'ai_bots'      => 'ai_bots',
			'ai_referrals' => 'ai_referrals',
			'bot_pages'    => 'bot_pages',
			'lockdown'     => 'lockdown',
			'points'       => 'points',
			'health'       => 'health',
		);
		foreach ( $parts as $key => $method ) {
			try {
				$data[ $key ] = call_user_func( array( __CLASS__, $method ), $days, $now );
			} catch ( Throwable $e ) {
				$data[ $key ] = array( 'error' => true );
			}
		}
		$data['recommendations'] = self::recommendations( $data );
		return $data;
	}

	/**
	 * Runs a prepared read query with errors suppressed (a missing table is "nothing").
	 *
	 * @param string $sql Prepared SQL.
	 * @return array<int, array<string, string>>
	 */
	private static function rows( $sql ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin tables; a runner for read queries: every caller passes the result of $wpdb->prepare().
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		return $rows;
	}

	/**
	 * Every day of the period, in the site's time zone, at 0.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, int> Y-m-d => 0.
	 */
	private static function empty_days( $days, $now ) {
		$out = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$out[ wp_date( 'Y-m-d', $now - $i * DAY_IN_SECONDS ) ] = 0;
		}
		return $out;
	}

	/* ---------- Parts ---------- */

	/**
	 * Protection on, Monitor only, Emergency Mode.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function status( $days, $now ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Same signature as every part.
		$s = PNCP_Options::stored();
		return array(
			'enabled'   => ! empty( $s['enabled'] ),
			'monitor'   => PNCP_Options::monitoring( $s ),
			'emergency' => (int) PNCP_Options::emergency_until(),
		);
	}

	/**
	 * The Log: requests refused (or, with Monitor only, that would be), per reason and per day, and from how many
	 * addresses. The Log keeps "log_retention" days: a longer period is cut to that.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function blocked( $days, $now ) {
		global $wpdb;
		$keep = max( 1, (int) PNCP_Options::stored()['log_retention'] );
		$span = min( $days, $keep );
		$out  = array(
			'available' => PNCP_Log::ready(),
			'covered'   => $span,
			'total'     => 0,
			'ips'       => 0,
			'reasons'   => array(),
			'per_day'   => self::empty_days( $days, $now ),
		);
		if ( ! $out['available'] ) {
			return $out;
		}
		$monitor           = PNCP_Options::monitoring();
		list( $min, $max ) = PNCP_Log::codes( $monitor ? 'all' : 'blocked' );
		$since             = gmdate( 'Y-m-d H:i:s', $now - $span * DAY_IN_SECONDS );
		$table             = PNCP_Log::table();
		foreach ( self::rows( $wpdb->prepare( 'SELECT reason, SUM(hits) AS n FROM %i WHERE created >= %s AND code >= %d AND code <= %d GROUP BY reason ORDER BY n DESC LIMIT %d', $table, $since, $min, $max, 60 ) ) as $row ) {
			$out['reasons'][] = array(
				'label' => PNCP_Log::reason_label( (string) $row['reason'] ),
				'hits'  => (int) $row['n'],
			);
			$out['total']    += (int) $row['n'];
		}
		$ips        = self::rows( $wpdb->prepare( "SELECT COUNT(DISTINCT ip) AS n FROM %i WHERE created >= %s AND code >= %d AND code <= %d AND ip <> ''", $table, $since, $min, $max ) );
		$out['ips'] = $ips ? (int) $ips[0]['n'] : 0;
		// Per hour (UTC, as stored), then per day of the site's time zone: at most 24 rows a day.
		foreach ( self::rows( $wpdb->prepare( 'SELECT SUBSTR(created, 1, 13) AS h, SUM(hits) AS n FROM %i WHERE created >= %s AND code >= %d AND code <= %d GROUP BY SUBSTR(created, 1, 13) LIMIT %d', $table, $since, $min, $max, 24 * 31 ) ) as $row ) {
			$ts  = strtotime( (string) $row['h'] . ':00:00 UTC' );
			$day = false === $ts ? '' : wp_date( 'Y-m-d', $ts );
			if ( isset( $out['per_day'][ $day ] ) ) {
				$out['per_day'][ $day ] += (int) $row['n'];
			}
		}
		$out['reasons'] = array_slice( $out['reasons'], 0, self::TOP );
		return $out;
	}

	/**
	 * The attack record: totals, kinds of attack, the addresses attacked most (with the point that locks each), the
	 * IPs (shown masked, with country), per day.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function attacks( $days, $now ) {
		$available = PNCP_Attack_Report::available();
		$keep      = class_exists( 'PNCP_Attacks' ) ? PNCP_Attacks::retention() : 30;
		$span      = min( $days, $keep );
		$out       = array(
			'available'    => $available,
			'record_on'    => class_exists( 'PNCP_Attacks' ) && PNCP_Attacks::enabled(),
			'covered'      => $span,
			'total'        => 0,
			'blocked'      => 0,
			'unique_ips'   => 0,
			'login_failed' => 0,
			'login_total'  => 0,
			'categories'   => array(),
			'paths'        => array(),
			'ips'          => array(),
			'per_day'      => self::empty_days( $days, $now ),
		);
		if ( ! $available ) {
			return $out;
		}
		$k                   = PNCP_Attack_Report::kpis( $span );
		$out['total']        = (int) $k['total'];
		$out['blocked']      = (int) $k['blocked'];
		$out['unique_ips']   = (int) $k['unique_ips'];
		$out['login_failed'] = (int) $k['login_failed'];
		$out['login_total']  = (int) $k['login_total'];
		$labels              = PNCP_Attacks::categories();
		foreach ( array_slice( PNCP_Attack_Report::category_stats( $span ), 0, self::TOP, true ) as $cat => $row ) {
			$out['categories'][] = array(
				'label' => isset( $labels[ $cat ] ) ? (string) $labels[ $cat ] : (string) $cat,
				'hits'  => (int) $row['hits'],
				'ips'   => (int) $row['ips'],
			);
		}
		foreach ( PNCP_Attacks::top_paths( $span, self::TOP ) as $row ) {
			$lock           = PNCP_Attack_Report::lock_point( $row['path'] );
			$out['paths'][] = array(
				'path'  => '' !== $row['path'] ? PNCP_Log::display_path( $row['path'] ) : __( '(many addresses)', 'scrapelock' ),
				'kind'  => isset( $labels[ $row['category'] ] ) ? (string) $labels[ $row['category'] ] : (string) $row['category'],
				'hits'  => (int) $row['hits'],
				'point' => $lock ? (string) $lock['label'] : '',
			);
		}
		foreach ( PNCP_Attacks::top_ips( $span, 5 ) as $row ) {
			$masked       = PNCP_Traffic::mask_ip( $row['ip'] );
			$out['ips'][] = array(
				'ip'      => self::masked_label( '' !== $masked ? $masked : (string) $row['ip'] ),
				'country' => PNCP_Attack_Report::country( $row['ip'] ),
				'hits'    => (int) $row['hits'],
			);
		}
		foreach ( PNCP_Attacks::per_day( $days ) as $day => $hits ) {
			if ( isset( $out['per_day'][ $day ] ) ) {
				$out['per_day'][ $day ] = (int) $hits;
			}
		}
		return $out;
	}

	/**
	 * A masked address for people: 203.0.113.0 → 203.0.113.x, 2001:db8:1:: → 2001:db8:1::/48.
	 *
	 * @param string $ip Masked IP.
	 * @return string
	 */
	private static function masked_label( $ip ) {
		if ( false !== strpos( $ip, ':' ) ) {
			return $ip . '/48';
		}
		return (string) preg_replace( '/\.0$/', '.x', $ip );
	}

	/**
	 * AI crawlers: those refused (the Log's User-Agents, classified by ScrapeLock's AI lists; fake AI search bots
	 * apart) and, while Traffic collects, those let through.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function ai_bots( $days, $now ) {
		global $wpdb;
		$keep = max( 1, (int) PNCP_Options::stored()['log_retention'] );
		$span = min( $days, $keep );
		$out  = array(
			'available'     => PNCP_Log::ready(),
			'covered'       => $span,
			'blocked_total' => 0,
			'fake'          => 0,
			'blocked'       => array(),
			'traffic'       => false,
			'allowed_total' => 0,
			'allowed'       => array(),
		);
		if ( $out['available'] ) {
			$monitor           = PNCP_Options::monitoring();
			list( $min, $max ) = PNCP_Log::codes( $monitor ? 'all' : 'blocked' );
			$since             = gmdate( 'Y-m-d H:i:s', $now - $span * DAY_IN_SECONDS );
			$names             = array();
			foreach ( self::rows( $wpdb->prepare( "SELECT ua, reason, SUM(hits) AS n FROM %i WHERE created >= %s AND code >= %d AND code <= %d AND ua <> '' AND reason IN ('bot_ua', 'fake_ai_bot', 'banned', 'ban', 'rate_page', 'rate_datacenter', 'asn', 'paycrawl', 'signed_agent', 'signed_agent_ai') GROUP BY ua, reason ORDER BY n DESC LIMIT %d", PNCP_Log::table(), $since, $min, $max, self::UA_SCAN ) ) as $row ) {
				$hits = (int) $row['n'];
				if ( 'fake_ai_bot' === $row['reason'] ) {
					$out['fake'] += $hits;
					continue;
				}
				$class = PNCP_Traffic_Ua::classify( (string) $row['ua'] );
				// 3.14.0 review fix: also the 402 of Pay per crawl, the networks of hosting providers (asn, beside the
				// data centers) and the signed agents, whose User-Agent is a browser's.
				$signed = in_array( $row['reason'], array( 'signed_agent', 'signed_agent_ai', 'paycrawl' ), true );
				if ( 'ai_bot' !== $class['family'] && ! $signed ) {
					continue;
				}
				if ( 'ai_bot' === $class['family'] && '' !== $class['name'] ) {
					$name = $class['name'];
				} elseif ( 'ai_bot' !== $class['family'] && 'paycrawl' !== $row['reason'] ) {
					$name = __( 'Signed AI agent', 'scrapelock' );
				} else {
					$name = __( 'Other AI crawler', 'scrapelock' ); // 3.14.3: also a 402 to an unknown User-Agent: it need not be signed.
				}
				$names[ $name ] = ( isset( $names[ $name ] ) ? $names[ $name ] : 0 ) + $hits;
			}
			arsort( $names );
			$out['blocked_total'] = (int) array_sum( $names );
			foreach ( array_slice( $names, 0, self::TOP, true ) as $name => $hits ) {
				$out['blocked'][] = array(
					'name' => (string) $name,
					'hits' => (int) $hits,
				);
			}
		}
		if ( PNCP_Traffic::enabled() && PNCP_Traffic::ready() ) {
			$out['traffic'] = true;
			$res            = PNCP_Traffic::top(
				'ua',
				array(
					'from'      => $now - $days * DAY_IN_SECONDS,
					'to'        => $now,
					'ua_family' => 'ai_bot',
				),
				50
			);
			$names          = array();
			foreach ( (array) $res['rows'] as $row ) {
				$name           = isset( $row['name'] ) && '' !== (string) $row['name'] ? (string) $row['name'] : __( 'Other AI crawler', 'scrapelock' );
				$names[ $name ] = ( isset( $names[ $name ] ) ? $names[ $name ] : 0 ) + (int) $row['hits'];
			}
			arsort( $names );
			$out['allowed_total'] = (int) array_sum( $names );
			foreach ( array_slice( $names, 0, self::TOP, true ) as $name => $hits ) {
				$out['allowed'][] = array(
					'name' => (string) $name,
					'hits' => (int) $hits,
				);
			}
		}
		return $out;
	}

	/**
	 * Visits from AI assistants (ChatGPT, Perplexity…): per assistant and the pages they led to.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function ai_referrals( $days, $now ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as every part.
		$on  = ! empty( PNCP_Options::stored()['ai_referrals'] );
		$out = array(
			'enabled'   => $on,
			'total'     => 0,
			'platforms' => array(),
			'pages'     => array(),
		);
		if ( ! $on ) {
			return $out;
		}
		$names = PNCP_Ai_Referrals::platforms();
		foreach ( PNCP_Ai_Referrals::totals( $days ) as $key => $visits ) {
			$out['total']      += (int) $visits;
			$out['platforms'][] = array(
				'name' => isset( $names[ $key ]['name'] ) ? (string) $names[ $key ]['name'] : (string) $key,
				'hits' => (int) $visits,
			);
		}
		$out['platforms'] = array_slice( $out['platforms'], 0, self::TOP );
		foreach ( PNCP_Ai_Referrals::top_pages( $days, 5 ) as $row ) {
			$out['pages'][] = array(
				'path' => PNCP_Log::display_path( (string) $row['path'] ),
				'hits' => (int) $row['visits'],
			);
		}
		return $out;
	}

	/**
	 * The pages bots read or tried to read: the site's own pages refused most (the Log) and, while Traffic collects,
	 * the pages AI crawlers read (Traffic's single requests: its last days only).
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function bot_pages( $days, $now ) {
		$keep = max( 1, (int) PNCP_Options::stored()['log_retention'] );
		$out  = array(
			'covered'     => min( $days, $keep ),
			'refused'     => array(),
			'traffic'     => false,
			'ai_read'     => array(),
			'ai_read_day' => 0,
		);
		if ( PNCP_Log::ready() ) {
			$monitor = PNCP_Options::monitoring();
			$groups  = PNCP_Log::top_paths( $out['covered'] * 24, 5, $monitor ? 'all' : 'blocked' );
			foreach ( $groups['content'] as $row ) {
				$out['refused'][] = array(
					'path' => PNCP_Log::display_path( (string) $row['path'] ),
					'hits' => (int) $row['hits'],
					'ips'  => (int) $row['ips'],
				);
			}
		}
		if ( PNCP_Traffic::enabled() && PNCP_Traffic::ready() ) {
			$out['traffic'] = true;
			$res            = PNCP_Traffic::top(
				'path',
				array(
					'from'      => $now - $days * DAY_IN_SECONDS,
					'to'        => $now,
					'ua_family' => 'ai_bot',
				),
				5
			);
			foreach ( (array) $res['rows'] as $row ) {
				$out['ai_read'][] = array(
					'path' => PNCP_Log::display_path( (string) $row['key'] ),
					'hits' => (int) $row['hits'],
				);
			}
			$from               = isset( $res['from'] ) ? (int) $res['from'] : $now - $days * DAY_IN_SECONDS;
			$out['ai_read_day'] = max( 1, (int) ceil( ( $now - $from ) / DAY_IN_SECONDS ) );
		}
		return $out;
	}

	/**
	 * Lockdown: set up, locked, opened for a while.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function lockdown( $days, $now ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Same signature as every part.
		return array(
			'configured'     => PNCP_Lockdown::configured(),
			'locked'         => PNCP_Lockdown::is_locked(),
			'unlocked_until' => (int) PNCP_Lockdown::unlocked_until(),
		);
	}

	/**
	 * The vulnerable points still open (or only partly locked), with the attacks seen on each in the period.
	 * Uses the last check of the site itself only when one is kept: no new request is made.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function points( $days, $now ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as every part.
		$live   = is_array( get_transient( PNCP_Hardening::LIVE ) );
		$risks  = PNCP_Hardening::risk_labels();
		$states = PNCP_Hardening::state_labels();
		$out    = array(
			'total' => 0,
			'open'  => array(),
		);
		// "risk" is the risk of locking a point (what may stop working): the easy ones first.
		$order = array(
			'low'    => 0,
			'medium' => 1,
			'high'   => 2,
		);
		foreach ( PNCP_Hardening::points() as $id => $point ) {
			++$out['total'];
			$status = PNCP_Hardening::status( (string) $id, $live );
			if ( ! in_array( $status['state'], array( 'off', 'partial' ), true ) ) {
				continue;
			}
			$risk          = isset( $point['risk'] ) ? (string) $point['risk'] : 'low';
			$out['open'][] = array(
				'id'    => (string) $id,
				'label' => (string) $point['label'],
				'state' => isset( $states[ $status['state'] ] ) ? (string) $states[ $status['state'] ] : (string) $status['state'],
				'risk'  => isset( $risks[ $risk ] ) ? (string) $risks[ $risk ] : $risk,
				'rank'  => isset( $order[ $risk ] ) ? $order[ $risk ] : 3,
				'low'   => 'low' === $risk,
				'hits'  => (int) PNCP_Hardening::evidence( (string) $id, $days ),
			);
		}
		usort(
			$out['open'],
			static function ( $a, $b ) {
				// Attacked first, then the easier to lock, then the most attacked.
				if ( ( $a['hits'] > 0 ) !== ( $b['hits'] > 0 ) ) {
					return $a['hits'] > 0 ? -1 : 1;
				}
				return $a['rank'] !== $b['rank'] ? $a['rank'] <=> $b['rank'] : $b['hits'] <=> $a['hits'];
			}
		);
		return $out;
	}

	/**
	 * ScrapeLock's own Site Health checks (HEALTH_TESTS) that are not good: title and status.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	private static function health( $days, $now ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Same signature as every part.
		$out = array( 'issues' => array() );
		foreach ( self::HEALTH_TESTS as $key ) {
			$method = array( 'PNCP_Health', 'test_' . $key );
			try {
				$res = call_user_func( $method );
			} catch ( Throwable $e ) {
				continue;
			}
			if ( is_array( $res ) && isset( $res['status'], $res['label'] ) && 'good' !== $res['status'] ) {
				$out['issues'][] = array(
					'label'    => wp_strip_all_tags( (string) $res['label'] ),
					'critical' => 'critical' === $res['status'],
					'key'      => $key,
				);
			}
		}
		return $out;
	}

	/**
	 * What to do next, most urgent first (at most 8).
	 *
	 * @param array<string, mixed> $d Report.
	 * @return array<int, array{text:string, critical:bool}>
	 */
	public static function recommendations( $d ) {
		$out = array();
		$add = static function ( $text, $critical = false ) use ( &$out ) {
			$out[] = array(
				'text'     => (string) $text,
				'critical' => (bool) $critical,
			);
		};
		if ( ! empty( $d['health']['issues'] ) ) {
			foreach ( $d['health']['issues'] as $issue ) {
				$add( $issue['label'], $issue['critical'] );
			}
		}
		if ( ! empty( $d['points']['open'] ) ) {
			foreach ( $d['points']['open'] as $point ) {
				if ( $point['hits'] > 0 ) {
					$add(
						/* translators: 1: name of the vulnerable point, 2: number of attacks */
						sprintf( _n( 'Lock “%1$s”: it was attacked %2$s time in this period.', 'Lock “%1$s”: it was attacked %2$s times in this period.', $point['hits'], 'scrapelock' ), $point['label'], number_format_i18n( $point['hits'] ) )
					);
				}
			}
		}
		$low = 0;
		foreach ( isset( $d['points']['open'] ) ? (array) $d['points']['open'] : array() as $point ) {
			$low += ! empty( $point['low'] ) ? 1 : 0;
		}
		if ( $low > 0 ) {
			/* translators: %s: number of points */
			$add( sprintf( _n( '%s vulnerable point that is safe to lock is still open: “Lock all low-risk points” on the Vulnerable points tab locks it.', '%s vulnerable points that are safe to lock are still open: “Lock all low-risk points” on the Vulnerable points tab locks them.', $low, 'scrapelock' ), number_format_i18n( $low ) ) );
		}
		if ( isset( $d['lockdown']['configured'] ) && ! $d['lockdown']['configured'] ) {
			$add( __( 'Set up Lockdown: with an authenticator app, no one can install plugins, add administrators or change files while the site is locked, even with a stolen password.', 'scrapelock' ) );
		}
		if ( isset( $d['attacks']['record_on'] ) && ! $d['attacks']['record_on'] ) {
			$add( __( 'Turn on the attack record (Log tab) to see where bots and attackers hit the site.', 'scrapelock' ) );
		}
		if ( isset( $d['ai_referrals']['enabled'] ) && ! $d['ai_referrals']['enabled'] ) {
			$add( __( 'Turn on the count of visits from AI assistants (Log tab) to see how many readers ChatGPT, Perplexity and others send you.', 'scrapelock' ) );
		}
		if ( isset( $d['blocked']['covered'], $d['days'] ) && $d['blocked']['covered'] < $d['days'] ) {
			/* translators: %s: number of days */
			$add( sprintf( __( 'The Log keeps only %s days: keep it 30 days (Log tab) so the monthly report covers the whole month.', 'scrapelock' ), number_format_i18n( (int) $d['blocked']['covered'] ) ) );
		}
		if ( ! empty( $d['ai_bots']['allowed_total'] ) ) {
			/* translators: %s: number of requests */
			$add( sprintf( __( 'AI crawlers read %s pages of the site and were let through. If you do not want your content used for AI training, add them to the bot list (Bots tab).', 'scrapelock' ), number_format_i18n( (int) $d['ai_bots']['allowed_total'] ) ) );
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['critical'] <=> (int) $a['critical'];
			}
		);
		return array_slice( $out, 0, 8 );
	}
}
