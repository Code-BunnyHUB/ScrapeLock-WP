<?php
/**
 * 3.14.0: Bunny Shield (Bunny's WAF, rate limiting, access lists and bot detection at the edge): an EXPERIMENTAL
 * adapter, off by default.
 *
 * What it would do: find the Shield zone of the pull zone, send ScrapeLock's blocked IPs, IP ranges, ASNs and
 * countries to Shield as custom access lists (instead of one Edge Rule or one blocked IP per address), mirror
 * ScrapeLock's page limit for content pages as a Shield rate-limit rule, read Shield's bot-detection counts, with
 * Monitor only (Shield logs instead of blocking), rollback when a step fails and a sync every run, like the Edge
 * Rule locks.
 *
 * Why it is held back: Bunny's Shield API reference (docs.bunny.net/api-reference/shield) could not be read when
 * this was written. The paths, field names and numbers in the UNVERIFIED block below were pieced together from
 * search-result snippets of that reference and from third-party clients; none was checked against the real API.
 * So, until a maintainer has checked every line and returns true from the filter
 * `pncp_bunny_shield_api_verified`, ScrapeLock changes NOTHING in Shield: with the adapter turned on, it only shows
 * what it would send (the plan) and, when the owner asks, reads (GET) the pull zone's Shield zone to see whether
 * Bunny answers. The whole map can be corrected with the filter `pncp_bunny_shield_api` without touching this file.
 *
 * Never on a visitor's request: cron (after the Bunny run), wp-admin and WP-CLI only, through PNCP_Bunny::api()
 * (call budget, retries in the background, error texts, the key never shown).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bunny Shield: an experimental, unverified adapter.
 */
final class PNCP_Bunny_Shield {

	/**
	 * The adapter's state (not autoloaded): on/off, the Shield zone, what was sent, the last probe and sync.
	 */
	const OPTION = 'pncp_bunny_shield';

	/**
	 * Name prefix of every list and rule ScrapeLock makes in Shield. Others are never touched.
	 */
	const PREFIX = 'ScrapeLock: ';

	/**
	 * The most entries sent in all lists together (filter `pncp_bunny_shield_max_entries`). Shield's plans are
	 * said to allow 1,000 custom entries on the smallest plan (UNVERIFIED, like the rest).
	 */
	const MAX_ENTRIES = 1000;

	/**
	 * A sync is sent again after this long even when nothing changed (lists edited in the dashboard come back).
	 */
	const RESYNC = 3600;

	/*
	 * ============================== UNVERIFIED ==============================
	 * Every value from here to "END UNVERIFIED" is a guess about Bunny's Shield API that could NOT be checked
	 * against Bunny's API reference. Check each against https://docs.bunny.net/api-reference/shield before
	 * returning true from `pncp_bunny_shield_api_verified`. Placeholders: {pullZoneId}, {shieldZoneId}, {id}.
	 */

	/**
	 * Endpoints: [method, path from {api}].
	 */
	const API = array(
		'zone_by_pullzone' => array( 'GET', '/shield/shield-zone/get-by-pullzone/{pullZoneId}' ),
		'list_create'      => array( 'POST', '/shield/shield-zone/{shieldZoneId}/access-lists' ),
		'list_update'      => array( 'PATCH', '/shield/shield-zone/{shieldZoneId}/access-lists/{id}' ),
		'list_delete'      => array( 'DELETE', '/shield/shield-zone/{shieldZoneId}/access-lists/{id}' ),
		'rate_create'      => array( 'POST', '/shield/rate-limit' ),
		'rate_update'      => array( 'PATCH', '/shield/rate-limit/{id}' ),
		'rate_delete'      => array( 'DELETE', '/shield/rate-limit/{id}' ),
		'bot_metrics'      => array( 'GET', '/shield/metrics/bot-detection/{shieldZoneId}' ),
	);

	/**
	 * Field names in the requests and answers.
	 */
	const FIELDS = array(
		'zone_id'        => 'shieldZoneId',
		'id'             => 'id',
		'data'           => 'data',
		'list_name'      => 'name',
		'list_desc'      => 'description',
		'list_type'      => 'type',
		'list_content'   => 'content',
		'list_action'    => 'action',
		'list_enabled'   => 'isEnabled',
		'rate_name'      => 'ruleName',
		'rate_desc'      => 'ruleDescription',
		'rate_config'    => 'ruleConfiguration',
		'rate_count'     => 'requestCount',
		'rate_window'    => 'timeframe',
		'rate_block'     => 'blockTime',
		'rate_action'    => 'actionType',
		'rate_key'       => 'counterKeyType',
		'rate_cond'      => 'conditions',
		'cond_variable'  => 'variableType',
		'cond_operator'  => 'operatorType',
		'cond_value'     => 'value',
		'bot_logged'     => 'loggedRequests',
		'bot_challenged' => 'challengedRequests',
	);

	/**
	 * Numbers: access list types, actions, the rate limit's counter key (per IP), the request URI variable and
	 * the regular expression operator.
	 */
	const ENUMS = array(
		'type_ip'      => 0,
		'type_cidr'    => 1,
		'type_asn'     => 2,
		'type_country' => 3,
		'block'        => 1,
		'log'          => 2,
		'key_ip'       => 0,
		'var_uri'      => 0,
		'op_regex'     => 14,
	);

	/*
	 * ============================ END UNVERIFIED ============================
	 */

	/**
	 * The map of the API (the UNVERIFIED block, or a maintainer's correction through `pncp_bunny_shield_api`).
	 *
	 * @return array{api:array<string, array{0:string, 1:string}>, fields:array<string, string>, enums:array<string, int>}
	 */
	public static function map() {
		$default = array(
			'api'    => self::API,
			'fields' => self::FIELDS,
			'enums'  => self::ENUMS,
		);
		/**
		 * Filters the Bunny Shield API map (endpoints, field names, numbers) of the experimental adapter.
		 *
		 * @param array<string, array<string, mixed>> $map The map.
		 */
		$map = (array) apply_filters( 'pncp_bunny_shield_api', $default );
		foreach ( $default as $part => $values ) {
			$map[ $part ] = isset( $map[ $part ] ) && is_array( $map[ $part ] ) ? array_merge( $values, $map[ $part ] ) : $values;
		}
		return $map;
	}

	/**
	 * Has a maintainer checked the map against Bunny's API reference? Only then does ScrapeLock change anything
	 * in Shield (filter `pncp_bunny_shield_api_verified`, false by default).
	 *
	 * @return bool
	 */
	public static function verified() {
		/**
		 * Filters whether the Bunny Shield API map was checked against Bunny's API reference (false). Return true
		 * only after checking every endpoint and field of the UNVERIFIED block (or your correction of it).
		 *
		 * @param bool $verified Verified.
		 */
		return true === apply_filters( 'pncp_bunny_shield_api_verified', false );
	}

	/* ---------- State ---------- */

	/**
	 * The state, with every field present.
	 *
	 * @return array<string, mixed>
	 */
	public static function state() {
		$s        = get_option( self::OPTION, array() );
		$s        = is_array( $s ) ? $s : array();
		$defaults = array(
			'enabled'    => false,
			'enabled_at' => 0,
			'zone_id'    => '',
			'pull_zone'  => '',
			'lists'      => array(),
			'rate'       => array(),
			'action'     => '',
			'last_sync'  => 0,
			'error'      => '',
			'error_time' => 0,
			'probe'      => array(),
			'metrics'    => array(),
		);
		$s        = array_merge( $defaults, array_intersect_key( $s, $defaults ) );
		foreach ( array( 'lists', 'rate', 'probe', 'metrics' ) as $key ) {
			$s[ $key ] = is_array( $s[ $key ] ) ? $s[ $key ] : array();
		}
		$s['enabled'] = ! empty( $s['enabled'] );
		return $s;
	}

	/**
	 * Saves the state (not autoloaded).
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( $state ) {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $state, '', false );
		} else {
			update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Is the adapter turned on (by the owner)?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::state()['enabled'];
	}

	/**
	 * Is there work for cron: on, verified and connected?
	 *
	 * @return bool
	 */
	public static function wanted() {
		return self::enabled() && self::verified() && null !== PNCP_Bunny::credentials();
	}

	/**
	 * Did ScrapeLock make anything in Shield (lists or the rate-limit rule)?
	 *
	 * @param array<string, mixed>|null $state State (null = stored).
	 * @return bool
	 */
	public static function has_remote( $state = null ) {
		$state = null === $state ? self::state() : $state;
		foreach ( $state['lists'] as $list ) {
			if ( ! empty( $list['id'] ) ) {
				return true;
			}
		}
		return ! empty( $state['rate']['id'] );
	}

	/* ---------- The plan ---------- */

	/**
	 * The most entries sent to Shield in all lists together.
	 *
	 * @return int
	 */
	public static function max_entries() {
		/**
		 * Filters the most entries ScrapeLock sends to Bunny Shield's custom access lists, all lists together
		 * (1,000).
		 *
		 * @param int $max Entries.
		 */
		return max( 1, min( 100000, (int) apply_filters( 'pncp_bunny_shield_max_entries', self::MAX_ENTRIES ) ) );
	}

	/**
	 * What ScrapeLock would send to Shield now: the access lists (blocked IPs, ranges, ASNs, countries), the
	 * rate-limit rule for content pages, and the action (log in Monitor only or with protection off).
	 *
	 * Left out, like at the CDN: administrators' IPs of the last 30 days, the server's own addresses, private and
	 * local addresses, the addresses of search engines, AI search services and the CDNs, and ranges that cover
	 * too much of the internet.
	 *
	 * @return array{action:string, lists:array{ip:string[], cidr:string[], asn:string[], country:string[]}, rate:array{requests:int, window:int, block:int}|null, skipped:int}
	 */
	public static function plan() {
		$s     = PNCP_Options::stored();
		$lists = array(
			'ip'      => array(),
			'cidr'    => array(),
			'asn'     => array(),
			'country' => array(),
		);
		$staff = PNCP_Edge::staff();
		$max   = self::max_entries();
		$room  = $max;
		$skip  = 0;
		$add   = static function ( $kind, $value ) use ( &$lists, &$room, &$skip ) {
			if ( isset( $lists[ $kind ][ $value ] ) ) {
				return;
			}
			if ( $room <= 0 ) {
				++$skip;
				return;
			}
			$lists[ $kind ][ $value ] = $value;
			--$room;
		};
		// The countries and ASNs first (few entries, much traffic), then the owner's own list, then the bans.
		foreach ( PNCP_Options::parse_countries( isset( $s['countries_block'] ) ? (string) $s['countries_block'] : '' ) as $code ) {
			$add( 'country', $code );
		}
		/**
		 * Filters the autonomous systems (AS numbers) ScrapeLock sends to Bunny Shield as blocked (none by
		 * default; for an ASN block list of another part of the plugin).
		 *
		 * @param string[] $asns AS numbers ("AS13335" or "13335").
		 */
		foreach ( (array) apply_filters( 'pncp_bunny_shield_asns', array() ) as $asn ) {
			if ( is_scalar( $asn ) && preg_match( '/^(?:AS)?(\d{1,10})$/i', trim( (string) $asn ), $m ) && (int) $m[1] > 0 ) {
				$add( 'asn', (string) (int) $m[1] );
			}
		}
		foreach ( PNCP_Options::parse_list( isset( $s['block_ips'] ) ? $s['block_ips'] : '' ) as $entry ) {
			self::add_address( $add, (string) $entry, $staff );
		}
		foreach ( PNCP_Log::active_bans( 2 * $max + 50 ) as $key => $ban ) {
			unset( $ban );
			self::add_address( $add, (string) $key, $staff );
		}
		$rate = isset( $s['rate_limit'] ) ? max( 0, (int) $s['rate_limit'] ) : 0;
		$out  = array(
			'action'  => PNCP_Bunny::enforcing() ? 'block' : 'log',
			'lists'   => array(),
			'rate'    => $rate > 0 ? array(
				'requests' => $rate,
				'window'   => 60,
				'block'    => 60,
			) : null,
			'skipped' => $skip,
		);
		foreach ( $lists as $kind => $values ) {
			$values = array_values( $values );
			sort( $values, SORT_STRING );
			$out['lists'][ $kind ] = $values;
		}
		return $out;
	}

	/**
	 * Adds an IP or range to the plan, unless it is one that must never be blocked.
	 *
	 * @param callable             $add   Adds (kind, value).
	 * @param string               $entry IP or CIDR.
	 * @param array<string, int>   $staff Administrators' ban keys.
	 */
	private static function add_address( $add, $entry, $staff ) {
		$entry = trim( $entry );
		if ( '' === $entry || isset( $staff[ $entry ] ) ) {
			return;
		}
		$range = false !== strpos( $entry, '/' );
		$base  = $range ? (string) strstr( $entry, '/', true ) : $entry;
		if ( ! filter_var( $base, FILTER_VALIDATE_IP ) || ( $range && ( ! PNCP_Ip::valid_range( $entry ) || PNCP_Options::range_too_wide( $entry ) ) ) ) {
			return;
		}
		if ( PNCP_Ip::is_local( $base ) || PNCP_Ip::is_private( $base ) || '' !== PNCP_Ip::official_owner( $base ) || PNCP_Options::crawler_fallback_ip( $base ) || PNCP_Server_Ips::is_server_ip( $base ) ) {
			return;
		}
		$add( $range ? 'cidr' : 'ip', $range ? strtolower( $entry ) : strtolower( $base ) );
	}

	/**
	 * The regular expression of the "content pages" the rate limit counts: addresses without a file extension,
	 * outside wp-admin, the REST API, wp-content, wp-includes and wp-cron.php (static files are not pages).
	 *
	 * @return string
	 */
	public static function content_regex() {
		return '^/(?!wp-admin/|wp-json/|wp-content/|wp-includes/|wp-cron\.php)[^.?]*(?:\?.*)?$';
	}

	/* ---------- Request bodies (field names and numbers from the UNVERIFIED map) ---------- */

	/**
	 * The body of a custom access list.
	 *
	 * @param string   $kind    ip | cidr | asn | country.
	 * @param string[] $entries Entries.
	 * @param string   $action  block | log.
	 * @param string   $zone_id Shield zone.
	 * @return array<string, mixed>
	 */
	public static function list_body( $kind, $entries, $action, $zone_id ) {
		$map   = self::map();
		$f     = $map['fields'];
		$names = self::list_names();
		return array(
			$f['zone_id']      => is_numeric( $zone_id ) ? (int) $zone_id : (string) $zone_id,
			$f['list_name']    => self::PREFIX . $names[ $kind ],
			$f['list_desc']    => __( 'Made and kept in step by the ScrapeLock WordPress plugin. Changes here are overwritten.', 'scrapelock' ),
			$f['list_type']    => (int) $map['enums'][ 'type_' . $kind ],
			$f['list_content'] => implode( "\n", $entries ),
			$f['list_action']  => (int) $map['enums'][ 'log' === $action ? 'log' : 'block' ],
			$f['list_enabled'] => true,
		);
	}

	/**
	 * The body of the rate-limit rule.
	 *
	 * @param array{requests:int, window:int, block:int} $rate    The plan's rate.
	 * @param string                                     $action  block | log.
	 * @param string                                     $zone_id Shield zone.
	 * @return array<string, mixed>
	 */
	public static function rate_body( $rate, $action, $zone_id ) {
		$map = self::map();
		$f   = $map['fields'];
		$e   = $map['enums'];
		return array(
			$f['zone_id']     => is_numeric( $zone_id ) ? (int) $zone_id : (string) $zone_id,
			$f['rate_name']   => self::PREFIX . __( 'page rate limit', 'scrapelock' ),
			/* translators: %d: requests per minute */
			$f['rate_desc']   => sprintf( __( 'Content pages: at most %d per minute and IP, as in ScrapeLock. Made by the ScrapeLock WordPress plugin.', 'scrapelock' ), (int) $rate['requests'] ),
			$f['rate_config'] => array(
				$f['rate_action'] => (int) $e[ 'log' === $action ? 'log' : 'block' ],
				$f['rate_count']  => (int) $rate['requests'],
				$f['rate_window'] => (int) $rate['window'],
				$f['rate_block']  => (int) $rate['block'],
				$f['rate_key']    => (int) $e['key_ip'],
				$f['rate_cond']   => array(
					array(
						$f['cond_variable'] => (int) $e['var_uri'],
						$f['cond_operator'] => (int) $e['op_regex'],
						$f['cond_value']    => self::content_regex(),
					),
				),
			),
		);
	}

	/**
	 * The names of the lists.
	 *
	 * @return array<string, string>
	 */
	private static function list_names() {
		return array(
			'ip'      => __( 'blocked IPs', 'scrapelock' ),
			'cidr'    => __( 'blocked IP ranges', 'scrapelock' ),
			'asn'     => __( 'blocked networks (ASN)', 'scrapelock' ),
			'country' => __( 'blocked countries', 'scrapelock' ),
		);
	}

	/* ---------- Calls ---------- */

	/**
	 * One call of the map, placeholders filled in.
	 *
	 * @param array{zone:string, token:string} $c     Credentials.
	 * @param string                           $which Endpoint key.
	 * @param array<string, string>            $vars  Placeholders.
	 * @param array<string, mixed>|null        $body  Body.
	 * @return array{status:string, code:int, json:array<mixed>, body:string, message:string, truncated:bool}
	 */
	private static function call( $c, $which, $vars, $body = null ) {
		$map  = self::map();
		$ep   = isset( $map['api'][ $which ] ) ? (array) $map['api'][ $which ] : array( 'GET', '/' );
		$path = (string) $ep[1];
		foreach ( $vars as $name => $value ) {
			$path = str_replace( '{' . $name . '}', rawurlencode( (string) $value ), $path );
		}
		return PNCP_Bunny::api( $c, strtoupper( (string) $ep[0] ), $path, $body );
	}

	/**
	 * A value from an answer, at the top or under "data".
	 *
	 * @param array<mixed> $json  Answer.
	 * @param string       $field Field.
	 * @return string '' when missing.
	 */
	private static function answer_value( $json, $field ) {
		$data = self::map()['fields']['data'];
		foreach ( array( $json, isset( $json[ $data ] ) && is_array( $json[ $data ] ) ? $json[ $data ] : array() ) as $level ) {
			if ( isset( $level[ $field ] ) && is_scalar( $level[ $field ] ) && '' !== (string) $level[ $field ] ) {
				return sanitize_text_field( (string) $level[ $field ] );
			}
		}
		return '';
	}

	/**
	 * Why nothing may be changed in Shield now (null = it may).
	 *
	 * @return WP_Error|null
	 */
	private static function refusal() {
		if ( ! self::enabled() ) {
			return new WP_Error( 'pncp_shield_off', __( 'The Bunny Shield adapter is off.', 'scrapelock' ) );
		}
		if ( ! self::verified() ) {
			return new WP_Error( 'pncp_shield_unverified', __( 'Not sent: the Bunny Shield adapter is experimental and its API map has not been checked against Bunny\'s API reference, so ScrapeLock changes nothing in Shield. It only shows the plan.', 'scrapelock' ) );
		}
		if ( null === PNCP_Bunny::credentials() ) {
			return new WP_Error( 'pncp_shield_none', __( 'Bunny CDN is not connected.', 'scrapelock' ) );
		}
		if ( PNCP_Lockdown::is_locked() ) {
			return new WP_Error( 'pncp_locked', __( 'The site is locked with Lockdown: unlock it to change the rules at Bunny CDN.', 'scrapelock' ) );
		}
		return null;
	}

	/**
	 * Reads the pull zone's Shield zone (GET only). Allowed while the adapter is on, also unverified: it changes
	 * nothing, and shows whether Bunny answers at the expected address.
	 *
	 * @return array{status:string, code:int, message:string, zone_id:string, time:int}
	 */
	public static function probe() {
		$out = array(
			'status'  => 'error',
			'code'    => 0,
			'message' => '',
			'zone_id' => '',
			'time'    => time(),
		);
		$c   = PNCP_Bunny::credentials();
		if ( ! self::enabled() ) {
			$out['message'] = __( 'The Bunny Shield adapter is off.', 'scrapelock' );
			return $out;
		}
		if ( null === $c ) {
			$out['message'] = __( 'Bunny CDN is not connected.', 'scrapelock' );
			return $out;
		}
		$res            = self::call( $c, 'zone_by_pullzone', array( 'pullZoneId' => $c['zone'] ) );
		$out['code']    = (int) $res['code'];
		$out['status']  = (string) $res['status'];
		$out['zone_id'] = 'ok' === $res['status'] ? self::answer_value( $res['json'], self::map()['fields']['zone_id'] ) : '';
		if ( 'ok' === $res['status'] && '' === $out['zone_id'] ) {
			$out['zone_id'] = self::answer_value( $res['json'], self::map()['fields']['id'] );
		}
		if ( 'ok' === $res['status'] && '' !== $out['zone_id'] ) {
			/* translators: %s: Shield zone ID */
			$out['message'] = sprintf( __( 'Bunny answered: the pull zone has the Shield zone %s.', 'scrapelock' ), $out['zone_id'] );
		} elseif ( 'ok' === $res['status'] ) {
			$out['status']  = 'unknown';
			$out['message'] = __( 'Bunny answered, but not in the form ScrapeLock expects: the unverified API map needs checking.', 'scrapelock' );
		} elseif ( 'missing' === $res['status'] ) {
			$out['message'] = __( 'Bunny found no Shield zone at the expected address: either Shield is not set up for this pull zone, or the unverified API map is wrong.', 'scrapelock' ) . ' (' . $res['message'] . ')';
		} else {
			$out['message'] = (string) $res['message'];
		}
		$state          = self::state();
		$state['probe'] = $out;
		if ( '' !== $out['zone_id'] ) {
			$state['zone_id']   = $out['zone_id'];
			$state['pull_zone'] = $c['zone'];
		}
		self::save( $state );
		return $out;
	}

	/**
	 * Sends the plan to Shield: makes, updates or removes ScrapeLock's lists and its rate-limit rule. When a step
	 * fails, what this sync made is removed again and what it changed is sent back as it was, so Shield is left
	 * as before (rollback). Only when verified (refusal()).
	 *
	 * @param bool $force Send also what did not change.
	 * @return array{made:int, updated:int, removed:int}|WP_Error
	 */
	public static function sync( $force = false ) {
		$refused = self::refusal();
		if ( $refused ) {
			return $refused;
		}
		$c     = PNCP_Bunny::credentials();
		$state = self::state();
		if ( '' === (string) $state['zone_id'] || (string) $state['pull_zone'] !== $c['zone'] ) {
			$probe = self::probe();
			if ( '' === $probe['zone_id'] ) {
				return self::failed( new WP_Error( 'pncp_shield_zone', $probe['message'] ) );
			}
			$state = self::state();
		}
		$zone_id = (string) $state['zone_id'];
		$plan    = self::plan();
		$action  = $plan['action'];
		$f       = self::map()['fields'];
		$done    = array(
			'made'    => 0,
			'updated' => 0,
			'removed' => 0,
		);
		$undo    = array();
		$lists   = $state['lists'];
		foreach ( $plan['lists'] as $kind => $entries ) {
			$had  = isset( $lists[ $kind ] ) && is_array( $lists[ $kind ] ) ? $lists[ $kind ] : array();
			$id   = isset( $had['id'] ) ? (string) $had['id'] : '';
			$hash = self::hash( array( $entries, $action ) );
			if ( ! $entries ) {
				if ( '' !== $id ) {
					$res = self::call(
						$c,
						'list_delete',
						array(
							'shieldZoneId' => $zone_id,
							'id'           => $id,
						)
					);
					if ( 'ok' !== $res['status'] && 'missing' !== $res['status'] ) {
						return self::failed( new WP_Error( 'pncp_shield_' . $res['status'], $res['message'] ), $c, $zone_id, $undo );
					}
					$undo[] = array( 'create', $kind, $had );
					unset( $lists[ $kind ] );
					++$done['removed'];
				}
				continue;
			}
			if ( '' !== $id && ! $force && isset( $had['hash'] ) && $had['hash'] === $hash ) {
				continue;
			}
			$body = self::list_body( $kind, $entries, $action, $zone_id );
			if ( '' !== $id ) {
				$res = self::call(
					$c,
					'list_update',
					array(
						'shieldZoneId' => $zone_id,
						'id'           => $id,
					),
					$body
				);
				if ( 'missing' === $res['status'] ) {
					$id = ''; // Removed in the dashboard: made again below.
				} elseif ( 'ok' !== $res['status'] ) {
					return self::failed( new WP_Error( 'pncp_shield_' . $res['status'], $res['message'] ), $c, $zone_id, $undo );
				} else {
					$undo[] = array( 'update', $kind, $had );
					++$done['updated'];
				}
			}
			if ( '' === $id ) {
				$res = self::call( $c, 'list_create', array( 'shieldZoneId' => $zone_id ), $body );
				$id  = 'ok' === $res['status'] ? self::answer_value( $res['json'], $f['id'] ) : '';
				if ( '' === $id ) {
					return self::failed( new WP_Error( 'pncp_shield_' . ( 'ok' === $res['status'] ? 'no_id' : $res['status'] ), 'ok' === $res['status'] ? __( 'Bunny made the list but did not say its ID: the unverified API map needs checking.', 'scrapelock' ) : $res['message'] ), $c, $zone_id, $undo );
				}
				$undo[] = array( 'delete', $kind, array( 'id' => $id ) );
				++$done['made'];
			}
			$lists[ $kind ] = array(
				'id'      => $id,
				'hash'    => $hash,
				'count'   => count( $entries ),
				'entries' => $entries,
			);
		}
		$rate = $state['rate'];
		$rid  = isset( $rate['id'] ) ? (string) $rate['id'] : '';
		if ( null === $plan['rate'] ) {
			if ( '' !== $rid ) {
				$res = self::call( $c, 'rate_delete', array( 'id' => $rid ) );
				if ( 'ok' !== $res['status'] && 'missing' !== $res['status'] ) {
					return self::failed( new WP_Error( 'pncp_shield_' . $res['status'], $res['message'] ), $c, $zone_id, $undo );
				}
				$rate = array();
				++$done['removed'];
			}
		} else {
			$hash = self::hash( array( $plan['rate'], $action ) );
			if ( '' === $rid || $force || ! isset( $rate['hash'] ) || $rate['hash'] !== $hash ) {
				$body = self::rate_body( $plan['rate'], $action, $zone_id );
				if ( '' !== $rid ) {
					$res = self::call( $c, 'rate_update', array( 'id' => $rid ), $body );
					if ( 'missing' === $res['status'] ) {
						$rid = '';
					} elseif ( 'ok' !== $res['status'] ) {
						return self::failed( new WP_Error( 'pncp_shield_' . $res['status'], $res['message'] ), $c, $zone_id, $undo );
					} else {
						++$done['updated'];
					}
				}
				if ( '' === $rid ) {
					$res = self::call( $c, 'rate_create', array(), $body );
					$rid = 'ok' === $res['status'] ? self::answer_value( $res['json'], $f['id'] ) : '';
					if ( '' === $rid ) {
						return self::failed( new WP_Error( 'pncp_shield_' . ( 'ok' === $res['status'] ? 'no_id' : $res['status'] ), 'ok' === $res['status'] ? __( 'Bunny made the rate-limit rule but did not say its ID: the unverified API map needs checking.', 'scrapelock' ) : $res['message'] ), $c, $zone_id, $undo );
					}
					++$done['made'];
				}
				$rate = array(
					'id'       => $rid,
					'hash'     => $hash,
					'requests' => (int) $plan['rate']['requests'],
				);
			}
		}
		$state               = self::state();
		$state['lists']      = $lists;
		$state['rate']       = $rate;
		$state['action']     = $action;
		$state['last_sync']  = time();
		$state['error']      = '';
		$state['error_time'] = 0;
		self::save( $state );
		return $done;
	}

	/**
	 * A sync failed: undoes what it did (lists made are removed, lists changed or removed are sent back as they
	 * were) and keeps the error.
	 *
	 * @param WP_Error                              $error   Error.
	 * @param array{zone:string, token:string}|null $c       Credentials.
	 * @param string                                $zone_id Shield zone.
	 * @param array<int, array{0:string, 1:string, 2:array<string, mixed>}> $undo What to undo, in order.
	 * @return WP_Error
	 */
	private static function failed( $error, $c = null, $zone_id = '', $undo = array() ) {
		$state = self::state();
		$lost  = array();
		foreach ( array_reverse( $undo ) as $step ) {
			list( $what, $kind, $had ) = $step;
			if ( 'delete' === $what ) {
				$res = self::call(
					$c,
					'list_delete',
					array(
						'shieldZoneId' => $zone_id,
						'id'           => (string) $had['id'],
					)
				);
				if ( 'ok' !== $res['status'] && 'missing' !== $res['status'] ) {
					$lost[] = (string) $had['id'];
				}
				continue;
			}
			$entries = isset( $had['entries'] ) ? array_map( 'strval', (array) $had['entries'] ) : array();
			$action  = '' !== (string) $state['action'] ? (string) $state['action'] : 'block';
			$body    = self::list_body( $kind, $entries, $action, $zone_id );
			if ( 'update' === $what ) {
				self::call(
					$c,
					'list_update',
					array(
						'shieldZoneId' => $zone_id,
						'id'           => (string) $had['id'],
					),
					$body
				);
			} else {
				$res = self::call( $c, 'list_create', array( 'shieldZoneId' => $zone_id ), $body );
				$id  = 'ok' === $res['status'] ? self::answer_value( $res['json'], self::map()['fields']['id'] ) : '';
				if ( '' !== $id ) {
					$state['lists'][ $kind ] = array( 'id' => $id ) + $had;
				}
			}
		}
		$message = $error->get_error_message();
		if ( $lost ) {
			/* translators: %s: list IDs */
			$message .= ' ' . sprintf( __( 'Lists ScrapeLock could not remove again (remove them in the Shield dashboard): %s.', 'scrapelock' ), implode( ', ', $lost ) );
		}
		$state['error']      = $message;
		$state['error_time'] = time();
		self::save( $state );
		return new WP_Error( $error->get_error_code(), $message );
	}

	/**
	 * Removes everything ScrapeLock made in Shield (the lists and the rate-limit rule). Only what it made, by the
	 * IDs it kept. Deactivation, uninstall, "Remove from Shield" and turning the adapter off.
	 *
	 * @return true|WP_Error
	 */
	public static function remove_all() {
		$state = self::state();
		if ( ! self::has_remote( $state ) ) {
			return true;
		}
		$c = PNCP_Bunny::credentials();
		if ( ! self::verified() || null === $c ) {
			return new WP_Error( 'pncp_shield_unverified', __( 'ScrapeLock cannot reach Bunny Shield now: remove the lists and the rule named “ScrapeLock: …” in the Shield dashboard.', 'scrapelock' ) );
		}
		$left = array();
		foreach ( $state['lists'] as $kind => $list ) {
			if ( empty( $list['id'] ) ) {
				continue;
			}
			$res = self::call(
				$c,
				'list_delete',
				array(
					'shieldZoneId' => (string) $state['zone_id'],
					'id'           => (string) $list['id'],
				)
			);
			if ( 'ok' === $res['status'] || 'missing' === $res['status'] ) {
				unset( $state['lists'][ $kind ] );
			} else {
				$left[] = $res['message'];
			}
		}
		if ( ! empty( $state['rate']['id'] ) ) {
			$res = self::call( $c, 'rate_delete', array( 'id' => (string) $state['rate']['id'] ) );
			if ( 'ok' === $res['status'] || 'missing' === $res['status'] ) {
				$state['rate'] = array();
			} else {
				$left[] = $res['message'];
			}
		}
		self::save( $state );
		return $left ? new WP_Error( 'pncp_shield_left', implode( ' ', array_unique( $left ) ) ) : true;
	}

	/**
	 * Reads Shield's bot-detection counts (only when verified).
	 *
	 * @return array{logged:int, challenged:int, time:int}|WP_Error
	 */
	public static function read_metrics() {
		$refused = self::refusal();
		if ( $refused ) {
			return $refused;
		}
		$state = self::state();
		if ( '' === (string) $state['zone_id'] ) {
			return new WP_Error( 'pncp_shield_zone', __( 'No Shield zone known yet: test the Shield API first.', 'scrapelock' ) );
		}
		$res = self::call( PNCP_Bunny::credentials(), 'bot_metrics', array( 'shieldZoneId' => (string) $state['zone_id'] ) );
		if ( 'ok' !== $res['status'] ) {
			return new WP_Error( 'pncp_shield_' . $res['status'], $res['message'] );
		}
		$f                = self::map()['fields'];
		$out              = array(
			'logged'     => (int) self::answer_value( $res['json'], $f['bot_logged'] ),
			'challenged' => (int) self::answer_value( $res['json'], $f['bot_challenged'] ),
			'time'       => time(),
		);
		$state            = self::state();
		$state['metrics'] = $out;
		self::save( $state );
		return $out;
	}

	/**
	 * A short hash of what was sent.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function hash( $value ) {
		return substr( md5( (string) wp_json_encode( $value ) ), 0, 16 );
	}

	/* ---------- Cron ---------- */

	/**
	 * After each Bunny run (cron): keeps Shield in step when something changed or an hour passed, and reads the
	 * bot-detection counts every 6 hours. Only when on, verified and connected; never while Bunny's API is failing.
	 */
	public static function cron() {
		if ( ! self::wanted() || PNCP_Lockdown::is_locked() || PNCP_Bunny_Check::backing_off() ) {
			return;
		}
		$state = self::state();
		$plan  = self::plan();
		$due   = (int) $state['last_sync'] < time() - self::RESYNC || (string) $state['action'] !== $plan['action'];
		foreach ( $plan['lists'] as $kind => $entries ) {
			$had = isset( $state['lists'][ $kind ]['hash'] ) ? (string) $state['lists'][ $kind ]['hash'] : '';
			if ( ( $entries || '' !== $had ) && self::hash( array( $entries, $plan['action'] ) ) !== $had ) {
				$due = true;
			}
		}
		if ( ( null === $plan['rate'] ) !== empty( $state['rate']['id'] ) || ( null !== $plan['rate'] && self::hash( array( $plan['rate'], $plan['action'] ) ) !== ( isset( $state['rate']['hash'] ) ? (string) $state['rate']['hash'] : '' ) ) ) {
			$due = true;
		}
		if ( $due ) {
			self::sync( (int) $state['last_sync'] < time() - self::RESYNC );
		}
		$metrics = self::state()['metrics'];
		if ( empty( $metrics['time'] ) || (int) $metrics['time'] < time() - 6 * HOUR_IN_SECONDS ) {
			self::read_metrics();
		}
	}

	/* ---------- wp-admin ---------- */

	/**
	 * An action from the card (PNCP_Bunny_Check::handle() checked the capability and the nonce).
	 *
	 * @param string $op  enable | disable | probe | sync | remove.
	 * @param bool   $ack The owner ticked "I understand it is experimental".
	 * @return string|WP_Error
	 */
	public static function admin_op( $op, $ack ) {
		if ( 'probe' === $op ) {
			$p = self::probe();
			return in_array( $p['status'], array( 'ok' ), true ) ? $p['message'] : new WP_Error( 'pncp_shield_probe', $p['message'] );
		}
		if ( PNCP_Lockdown::is_locked() ) {
			return new WP_Error( 'pncp_locked', __( 'The site is locked with Lockdown: unlock it to change the rules at Bunny CDN.', 'scrapelock' ) );
		}
		switch ( $op ) {
			case 'enable':
				if ( ! $ack ) {
					return new WP_Error( 'pncp_shield_ack', __( 'Tick “I understand that this is experimental” to turn on the Bunny Shield adapter.', 'scrapelock' ) );
				}
				self::set_enabled( true );
				return self::verified()
					? __( 'The Bunny Shield adapter is on. The next run sends the plan to Shield.', 'scrapelock' )
					: __( 'The Bunny Shield adapter is on, in preview: it shows the plan and can test the Shield API, but changes nothing in Shield.', 'scrapelock' );
			case 'disable':
				$removed = self::remove_all();
				self::set_enabled( false );
				return is_wp_error( $removed ) ? $removed : __( 'The Bunny Shield adapter is off.', 'scrapelock' );
			case 'sync':
				$r = self::sync( true );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				/* translators: 1: made, 2: updated, 3: removed */
				return sprintf( __( 'Bunny Shield: %1$d made, %2$d updated, %3$d removed.', 'scrapelock' ), $r['made'], $r['updated'], $r['removed'] );
			case 'remove':
				$r = self::remove_all();
				return is_wp_error( $r ) ? $r : __( 'What ScrapeLock made in Bunny Shield was removed.', 'scrapelock' );
		}
		return new WP_Error( 'pncp_unknown', __( 'Unknown action.', 'scrapelock' ) );
	}

	/**
	 * Turns the adapter on or off.
	 *
	 * @param bool $on On.
	 */
	public static function set_enabled( $on ) {
		$state               = self::state();
		$state['enabled']    = (bool) $on;
		$state['enabled_at'] = $on ? time() : 0;
		self::save( $state );
		PNCP_Bunny::maybe_schedule();
	}

	/**
	 * The "Bunny Shield (experimental)" part of the Bunny card. Reads only stored options and the plan.
	 *
	 * @param bool $locked Site locked (Lockdown).
	 */
	public static function render( $locked ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = self::state();
		$a     = PNCP_Bunny_Check::ACTION;
		echo '<h3 id="pncp-bunny-shield">' . esc_html__( 'Bunny Shield (experimental)', 'scrapelock' ) . '</h3>';
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Experimental and off by default. Bunny Shield is Bunny\'s firewall, rate limiting and bot detection at the edge. ScrapeLock could not check Bunny\'s Shield API reference when this was made, so until its API map is verified it changes nothing in Shield: it shows what it would send (your blocked IPs, ranges and countries as access lists, and your page limit as a rate-limit rule) and can test whether Shield answers. Your Edge Rule locks above keep working as before.', 'scrapelock' ) . '</p></div>';
		if ( ! $state['enabled'] ) {
			if ( ! $locked ) {
				$ack = '<label style="margin-right:8px"><input type="checkbox" name="ack" value="1"> ' . esc_html__( 'I understand that this is experimental', 'scrapelock' ) . '</label>';
				PNCP_Bunny_Check::form( $a, $a, array( 'op' => 'shield_enable' ), __( 'Turn on the Shield adapter', 'scrapelock' ), 'button button-small', '', $ack );
			}
			return;
		}
		$plan = self::plan();
		echo '<ul class="pncp-list-status pncp-bunny-shield">';
		echo '<li>' . esc_html( self::verified() ? __( 'API map: verified by the site\'s maintainer. ScrapeLock keeps Shield in step every run.', 'scrapelock' ) : __( 'API map: not verified. Preview only: nothing is sent to Shield.', 'scrapelock' ) ) . '</li>';
		echo '<li class="pncp-bunny-shield-plan">' . esc_html(
			sprintf(
				/* translators: 1: IPs, 2: ranges, 3: ASNs, 4: countries, 5: block or log */
				__( 'Plan: %1$s IPs, %2$s ranges, %3$s networks (ASN), %4$s countries; action: %5$s.', 'scrapelock' ),
				number_format_i18n( count( $plan['lists']['ip'] ) ),
				number_format_i18n( count( $plan['lists']['cidr'] ) ),
				number_format_i18n( count( $plan['lists']['asn'] ) ),
				number_format_i18n( count( $plan['lists']['country'] ) ),
				'block' === $plan['action'] ? __( 'block', 'scrapelock' ) : __( 'log only (Monitor only or protection off)', 'scrapelock' )
			)
		) . '</li>';
		echo '<li>' . esc_html(
			null === $plan['rate']
				? __( 'Rate limit: none (the page limit is off in ScrapeLock).', 'scrapelock' )
				/* translators: %d: requests per minute */
				: sprintf( __( 'Rate limit: at most %d content pages per minute and IP, as in ScrapeLock.', 'scrapelock' ), (int) $plan['rate']['requests'] )
		) . '</li>';
		if ( $plan['skipped'] > 0 ) {
			/* translators: 1: entries left out, 2: the most entries */
			echo '<li>' . esc_html( sprintf( __( '%1$s entries left out: Shield takes at most %2$s here.', 'scrapelock' ), number_format_i18n( $plan['skipped'] ), number_format_i18n( self::max_entries() ) ) ) . '</li>';
		}
		if ( ! empty( $state['probe']['time'] ) ) {
			/* translators: 1: date and time, 2: result */
			echo '<li class="pncp-bunny-shield-probe">' . esc_html( sprintf( __( 'API test (%1$s): %2$s', 'scrapelock' ), (string) wp_date( 'Y-m-d H:i', (int) $state['probe']['time'] ), (string) $state['probe']['message'] ) ) . '</li>';
		}
		if ( $state['last_sync'] ) {
			/* translators: %s: date and time */
			echo '<li>' . esc_html( sprintf( __( 'Last sync with Shield: %s', 'scrapelock' ), (string) wp_date( 'Y-m-d H:i', (int) $state['last_sync'] ) ) ) . '</li>';
		}
		if ( '' !== (string) $state['error'] ) {
			echo '<li class="pncp-edge-error">' . esc_html( (string) $state['error'] ) . '</li>';
		}
		if ( ! empty( $state['metrics']['time'] ) ) {
			/* translators: 1: logged requests, 2: challenged requests */
			echo '<li>' . esc_html( sprintf( __( 'Shield bot detection: %1$s requests logged, %2$s challenged.', 'scrapelock' ), number_format_i18n( (int) $state['metrics']['logged'] ), number_format_i18n( (int) $state['metrics']['challenged'] ) ) ) . '</li>';
		}
		echo '</ul><p>';
		PNCP_Bunny_Check::form( $a, $a, array( 'op' => 'shield_probe' ), __( 'Test the Shield API (read only)', 'scrapelock' ) );
		if ( ! $locked ) {
			if ( self::verified() ) {
				PNCP_Bunny_Check::form( $a, $a, array( 'op' => 'shield_sync' ), __( 'Sync with Shield now', 'scrapelock' ) );
			}
			if ( self::has_remote( $state ) ) {
				PNCP_Bunny_Check::form( $a, $a, array( 'op' => 'shield_remove' ), __( 'Remove from Shield', 'scrapelock' ), 'button button-small', __( 'Remove the lists and the rule ScrapeLock made in Bunny Shield?', 'scrapelock' ) );
			}
			PNCP_Bunny_Check::form( $a, $a, array( 'op' => 'shield_disable' ), __( 'Turn off the Shield adapter', 'scrapelock' ) );
		}
		echo '</p>';
	}

	/* ---------- WP-CLI ---------- */

	/**
	 * "wp scrapelock bunny shield <status|plan|probe|sync|remove|enable|disable>".
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public static function cli( $args, $assoc_args ) {
		$what   = isset( $args[1] ) ? (string) $args[1] : 'status';
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$fail   = static function ( $result ) {
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			WP_CLI::success( (string) $result );
		};
		switch ( $what ) {
			case 'status':
				$state = self::state();
				$items = array(
					array(
						'key'   => 'enabled',
						'value' => $state['enabled'] ? 'yes' : 'no',
					),
					array(
						'key'   => 'api_verified',
						'value' => self::verified() ? 'yes' : 'no (preview only: nothing is sent to Shield)',
					),
					array(
						'key'   => 'shield_zone',
						'value' => (string) $state['zone_id'],
					),
					array(
						'key'   => 'lists',
						'value' => (string) count( array_filter( wp_list_pluck( $state['lists'], 'id' ) ) ),
					),
					array(
						'key'   => 'rate_rule',
						'value' => empty( $state['rate']['id'] ) ? '-' : (string) $state['rate']['id'],
					),
					array(
						'key'   => 'last_sync',
						'value' => $state['last_sync'] ? wp_date( 'Y-m-d H:i:s', (int) $state['last_sync'] ) : '-',
					),
					array(
						'key'   => 'probe',
						'value' => isset( $state['probe']['message'] ) ? (string) $state['probe']['message'] : '',
					),
					array(
						'key'   => 'error',
						'value' => (string) $state['error'],
					),
				);
				WP_CLI\Utils\format_items( $format, $items, array( 'key', 'value' ) );
				return;
			case 'plan':
				WP_CLI::log( (string) wp_json_encode( self::plan(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			case 'probe':
				$p = self::probe();
				$fail( 'ok' === $p['status'] ? $p['message'] : new WP_Error( 'pncp_shield_probe', $p['message'] ) );
				return;
			case 'enable':
				// On the command line, asking for it is the acknowledgement.
				$fail( self::admin_op( 'enable', true ) );
				return;
			case 'disable':
			case 'sync':
			case 'remove':
				$fail( self::admin_op( $what, false ) );
				return;
		}
		WP_CLI::error( __( 'Use: wp scrapelock bunny shield status, plan, probe, sync, remove, enable or disable.', 'scrapelock' ) );
	}
}
