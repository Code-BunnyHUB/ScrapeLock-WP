<?php
/**
 * 3.14.0: ScrapeLock next to Wordfence (free). Wordfence is detected and read, never changed: its settings, the
 * mode of its firewall, its allowlist and its blocks are read with Wordfence's own functions or its table, and
 * only in wp-admin, WP-CLI and scheduled events (never while a visitor waits).
 *
 * What it gives:
 * - a "Wordfence detected" card (Vulnerable points tab) with the recommended split of duties, the order in which
 *   the two run, the settings of the two that overlap or would block twice, and what to change;
 * - "Real visitor IP": the two plugins must read the same address behind a CDN, otherwise one of them limits or
 *   blocks the CDN's server (every visitor at once). The settings are compared, and the addresses the two read
 *   for the administrator's own visit (PNCP_Site_Files::test_wordfence());
 * - ScrapeLock's always-allowed addresses (the server's own, "Always allowed IPs") that are not in Wordfence's
 *   allowlist, to copy by hand: Wordfence has no supported interface to add to it, so nothing is written there;
 * - "Let Wordfence handle the sign-in limits": turns off ScrapeLock's own failed sign-in limit, generic sign-in
 *   errors and username hiding while Wordfence's equivalent is on (an explicit choice, off until clicked, with
 *   a saved version to undo), and turns them back on by itself when Wordfence is deactivated or its equivalent
 *   is turned off;
 * - optional (off by default): the Log shows that an IP is also blocked by Wordfence (one read-only query per
 *   Log page, administrators only);
 * - a Site Health test, "ScrapeLock and Wordfence".
 *
 * Wordfence's option names and its table were read in Wordfence 9.2 (wfConfig, wfFirewall, wfBlocks7). They are
 * internal to Wordfence, not a documented interface: every read checks that the function or table is there and
 * falls back to "unknown", so a future Wordfence that renames them only makes the card say less.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detection of Wordfence and the advice for running both.
 */
final class PNCP_Compat_Wordfence {

	/**
	 * Wordfence's plugin file (as on WordPress.org).
	 */
	const PLUGIN = 'wordfence/wordfence.php';

	/**
	 * This feature's own option (not autoloaded, not part of pncp_settings): array{log_badges:int,
	 * handover:array<string,int>, handover_time:int}.
	 */
	const OPTION = 'pncp_wordfence';

	/**
	 * The admin-post action of the card's buttons.
	 */
	const ACTION = 'pncp_wordfence';

	/**
	 * ScrapeLock setting => the Wordfence setting that does the same job (Wordfence 9.2, All Options → Brute
	 * Force Protection). Only these are handed over, and only while the Wordfence one is on.
	 */
	const HANDOVER = array(
		'login_limit'          => 'loginSecurityEnabled',
		'login_generic_errors' => 'loginSec_maskLoginErrors',
		'block_user_enum'      => 'loginSec_disableAuthorScan',
	);

	/**
	 * Wordfence's block types that refuse an address (wfBlock in Wordfence 9.2): manual, Wordfence Security
	 * Network, rate block, rate throttle, sign-in lockout, automatic temporary and permanent.
	 */
	const BLOCK_TYPES = array( 1, 2, 5, 6, 7, 8, 9 );

	/**
	 * Most addresses looked up in Wordfence's table per Log page.
	 */
	const MAX_LOOKUP = 300;

	/**
	 * The state of this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $state = null;

	/**
	 * Wordfence's blocks found for the Log of this request: IP => block type.
	 *
	 * @var array<string, int>
	 */
	private static $blocks = array();

	/**
	 * Registers the hooks (wp-admin, WP-CLI and scheduled events only: see scrapelock.php).
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_deactivated' ), 10, 1 );
		add_action( PNCP_Log::CRON, array( __CLASS__, 'check_handover' ), 20 );
	}

	/* ---------- Detection ---------- */

	/**
	 * Is Wordfence active? Its plugin file in the active plugins, its version constant, or its classes loaded.
	 *
	 * @return bool
	 */
	public static function active() {
		$on = defined( 'WORDFENCE_VERSION' )
			|| PNCP_Plugin_Bots::plugin_active( array( self::PLUGIN ) )
			|| ( class_exists( 'wfConfig', false ) && class_exists( 'wfUtils', false ) );
		/**
		 * 3.14.0: whether ScrapeLock treats Wordfence as active.
		 *
		 * @param bool $on Detected.
		 */
		return (bool) apply_filters( 'pncp_wordfence_active', $on );
	}

	/**
	 * One of Wordfence's settings, read with its own wfConfig::get(); null when it cannot be read.
	 *
	 * @param string $key Wordfence's name.
	 * @return mixed
	 */
	public static function config( $key ) {
		if ( ! class_exists( 'wfConfig', false ) || ! is_callable( array( 'wfConfig', 'get' ) ) ) {
			return null;
		}
		try {
			return call_user_func( array( 'wfConfig', 'get' ), $key, null );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * Wordfence's firewall: its mode and how it is loaded.
	 *
	 * Extended protection loads Wordfence's firewall through PHP's auto_prepend_file (wordfence-waf.php, set in
	 * .htaccess, .user.ini or php.ini), before wp-config.php; basic protection loads it with the plugins.
	 *
	 * @return array{mode:string, protection:string, prepend:bool}
	 */
	public static function firewall() {
		$out     = array(
			'mode'       => 'unknown',
			'protection' => 'unknown',
			'prepend'    => false,
		);
		$prepend = (string) ini_get( 'auto_prepend_file' );
		if ( '' !== $prepend && false !== stripos( wp_basename( $prepend ), 'wordfence-waf' ) ) {
			$out['prepend'] = true;
		}
		if ( class_exists( 'wfFirewall', false ) ) {
			try {
				$fw   = new wfFirewall();
				$mode = is_callable( array( $fw, 'firewallMode' ) ) ? $fw->firewallMode() : '';
				$prot = is_callable( array( $fw, 'protectionMode' ) ) ? $fw->protectionMode() : '';
				if ( in_array( $mode, array( 'enabled', 'learning-mode', 'disabled' ), true ) ) {
					$out['mode'] = $mode;
				}
				if ( in_array( $prot, array( 'extended', 'basic' ), true ) ) {
					$out['protection'] = $prot;
				}
			} catch ( Throwable $e ) {
				unset( $e ); // Unknown stays.
			}
		}
		if ( 'unknown' === $out['protection'] && defined( 'WFWAF_AUTO_PREPEND' ) ) {
			$out['protection'] = WFWAF_AUTO_PREPEND && ! ( defined( 'WFWAF_SUBDIRECTORY_INSTALL' ) && WFWAF_SUBDIRECTORY_INSTALL ) ? 'extended' : 'basic';
		}
		if ( 'unknown' === $out['protection'] && $out['prepend'] ) {
			$out['protection'] = 'extended';
		}
		return $out;
	}

	/**
	 * Everything read from Wordfence, once per request. Filter `pncp_wordfence_state` (tests).
	 *
	 * @param bool $fresh Read again.
	 * @return array<string, mixed>
	 */
	public static function state( $fresh = false ) {
		if ( null !== self::$state && ! $fresh ) {
			return self::$state;
		}
		$active = self::active();
		$bool   = static function ( $key ) {
			$v = self::config( $key );
			return null === $v ? null : ( ! empty( $v ) && 'DISABLED' !== $v );
		};
		$limit  = static function ( $key ) {
			$v = self::config( $key );
			return is_numeric( $v ) ? (int) $v : 0; // "DISABLED" or unknown = 0.
		};
		$string = static function ( $key ) {
			$v = self::config( $key );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$state  = array(
			'active'       => $active,
			'version'      => defined( 'WORDFENCE_VERSION' ) ? (string) WORDFENCE_VERSION : '',
			'readable'     => $active && null !== self::config( 'howGetIPs' ),
			'firewall'     => $active ? self::firewall() : array(
				'mode'       => 'unknown',
				'protection' => 'unknown',
				'prepend'    => false,
			),
			'how'          => $string( 'howGetIPs' ),
			'recommended'  => $string( 'detectProxyRecommendation' ),
			'proxies'      => $string( 'howGetIPs_trusted_proxies' ),
			'preset'       => $string( 'howGetIPs_trusted_proxy_preset' ),
			'allowlist'    => $string( 'whitelisted' ),
			'rate'         => $bool( 'firewallEnabled' ),
			'humans'       => $limit( 'maxRequestsHumans' ),
			'humans_act'   => $string( 'maxRequestsHumans_action' ),
			'crawlers'     => $limit( 'maxRequestsCrawlers' ),
			'crawlers_act' => $string( 'maxRequestsCrawlers_action' ),
			'global'       => $limit( 'maxGlobalRequests' ),
			'global_act'   => $string( 'maxGlobalRequests_action' ),
			'verified'     => $string( 'neverBlockBG' ),
			'login'        => $bool( 'loginSecurityEnabled' ),
			'login_max'    => $limit( 'loginSec_maxFailures' ),
			'mask_errors'  => $bool( 'loginSec_maskLoginErrors' ),
			'author_scan'  => $bool( 'loginSec_disableAuthorScan' ),
			'app_pw'       => $bool( 'loginSec_disableApplicationPasswords' ),
			'live_traffic' => $bool( 'liveTrafficEnabled' ),
			'scans'        => $bool( 'scheduledScansEnabled' ),
			'uploads_php'  => $bool( 'disableCodeExecutionUploads' ),
		);
		/**
		 * 3.14.0: what ScrapeLock read from Wordfence.
		 *
		 * @param array<string, mixed> $state State.
		 */
		$state       = apply_filters( 'pncp_wordfence_state', $state );
		self::$state = is_array( $state ) ? $state : array( 'active' => false );
		return self::$state;
	}

	/**
	 * Forgets the state of this request (after a change, tests).
	 */
	public static function reset() {
		self::$state  = null;
		self::$blocks = array();
	}

	/**
	 * Wordfence's equivalent of a ScrapeLock setting that can be handed over: on, off or unknown (null).
	 *
	 * @param string               $key   ScrapeLock setting (HANDOVER).
	 * @param array<string, mixed> $state state().
	 * @return bool|null
	 */
	private static function wordfence_does( $key, $state ) {
		$map = array(
			'login_limit'          => 'login',
			'login_generic_errors' => 'mask_errors',
			'block_user_enum'      => 'author_scan',
		);
		return isset( $map[ $key ], $state[ $map[ $key ] ] ) ? $state[ $map[ $key ] ] : null;
	}

	/* ---------- The visitor address ---------- */

	/**
	 * The header each plugin reads the visitor's address from, as $_SERVER keys.
	 *
	 * Wordfence: "How does Wordfence get IPs"; left on automatic it uses the result of its own proxy test, else
	 * the connection's address first. ScrapeLock: "Real visitor IP" (with REMOTE_ADDR it still reads Cloudflare's
	 * CF-Connecting-IP from Cloudflare's own servers).
	 *
	 * @param array<string, mixed> $state state().
	 * @param array<string, mixed> $s     ScrapeLock's settings.
	 * @return array{scrapelock:string, wordfence:string, automatic:bool}
	 */
	public static function ip_sources( $state, $s ) {
		$headers = PNCP_Ip::ip_headers();
		$sl      = isset( $s['ip_header'], $headers[ $s['ip_header'] ] ) ? $headers[ $s['ip_header'] ] : 'REMOTE_ADDR';
		$how     = isset( $state['how'] ) ? (string) $state['how'] : '';
		$auto    = '' === $how;
		if ( $auto ) {
			$rec = isset( $state['recommended'] ) ? (string) $state['recommended'] : '';
			$how = '' !== $rec && ! in_array( $rec, array( 'UNKNOWN', 'DEFERRED' ), true ) ? $rec : 'REMOTE_ADDR';
		}
		return array(
			'scrapelock' => $sl,
			'wordfence'  => strtoupper( $how ),
			'automatic'  => $auto,
		);
	}

	/**
	 * Does Wordfence's "Trusted Proxies" (or its preset) name proxies?
	 *
	 * @param array<string, mixed> $state state().
	 * @return bool
	 */
	private static function has_trusted_proxies( $state ) {
		return '' !== trim( (string) ( isset( $state['proxies'] ) ? $state['proxies'] : '' ) ) || '' !== trim( (string) ( isset( $state['preset'] ) ? $state['preset'] : '' ) );
	}

	/**
	 * A readable name for a $_SERVER key.
	 *
	 * @param string $key E.g. HTTP_X_FORWARDED_FOR.
	 * @return string
	 */
	private static function header_name( $key ) {
		$names = array(
			'REMOTE_ADDR'           => __( 'the connection\'s address (REMOTE_ADDR)', 'scrapelock' ),
			'HTTP_X_FORWARDED_FOR'  => 'X-Forwarded-For',
			'HTTP_X_REAL_IP'        => 'X-Real-IP',
			'HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP',
			'HTTP_TRUE_CLIENT_IP'   => 'True-Client-IP',
		);
		return isset( $names[ $key ] ) ? $names[ $key ] : $key;
	}

	/**
	 * 3.14.2: does this header hold the same address as REMOTE_ADDR in this request, and not a CDN's?
	 *
	 * @param string $key Key of $_SERVER.
	 * @return bool
	 */
	private static function same_address( $key ) {
		$value = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
		return '' !== $value && PNCP_Ip::remote_addr() === $value && ! PNCP_Ip::is_cdn( $value );
	}

	/**
	 * Is the site behind a CDN or a proxy, as far as the settings and the administrator's own visit show?
	 *
	 * @param array<string, mixed> $s ScrapeLock's settings.
	 * @return bool
	 */
	private static function proxied( $s ) {
		if ( isset( $s['ip_header'] ) && 'remote_addr' !== $s['ip_header'] ) {
			return true;
		}
		$remote = PNCP_Ip::remote_addr();
		return PNCP_Ip::is_cdn( $remote ) || PNCP_Ip::behind_bunny() || PNCP_Ip::behind_cloudflare();
	}

	/**
	 * The settings of the two plugins that do not read the same visitor address.
	 *
	 * @param array<string, mixed> $state state().
	 * @param array<string, mixed> $s     ScrapeLock's settings.
	 * @return array<int, array<string, string>> Findings (see findings()).
	 */
	public static function ip_findings( $state, $s ) {
		$src  = self::ip_sources( $state, $s );
		$sl   = $src['scrapelock'];
		$wf   = $src['wordfence'];
		$out  = array();
		$both = array(
			/* translators: 1: where ScrapeLock reads the visitor's address, 2: where Wordfence reads it */
			sprintf( __( 'ScrapeLock reads the visitor\'s address from %1$s, Wordfence from %2$s.', 'scrapelock' ), self::header_name( $sl ), self::header_name( $wf ) . ( $src['automatic'] ? ' ' . __( '(automatic)', 'scrapelock' ) : '' ) ),
		);
		$fix  = __( 'In Wordfence → All Options → General Wordfence Options → "How does Wordfence get IPs", choose the same header as ScrapeLock\'s "Real visitor IP" (Bots tab), and put the CDN\'s addresses in "Trusted Proxies". Then compare "Detected IP" there with your own address.', 'scrapelock' );
		// Cloudflare with "Real visitor IP" left on REMOTE_ADDR: ScrapeLock reads CF-Connecting-IP from Cloudflare's servers anyway.
		// 3.14.2: Nginx or Apache already put the visitor's address into REMOTE_ADDR (real_ip, mod_remoteip): the header
		// Wordfence reads and REMOTE_ADDR are the same address.
		$replaced = 'REMOTE_ADDR' === $sl && self::same_address( $wf );
		$same     = $replaced || $sl === $wf || ( 'REMOTE_ADDR' === $sl && 'HTTP_CF_CONNECTING_IP' === $wf && ! empty( $s['trust_cloudflare'] ) );
		if ( ! $same && 'REMOTE_ADDR' === $wf ) {
			$out[] = array(
				'id'    => 'ip_wordfence_edge',
				'level' => $src['automatic'] ? 'recommended' : 'critical',
				'title' => __( 'Wordfence may block the CDN instead of the visitor', 'scrapelock' ),
				'text'  => $both[0] . ' ' . __( 'Behind a CDN the connection comes from the CDN\'s server: Wordfence would rate-limit or block that server, and with it every visitor who comes through it.', 'scrapelock' ),
				'fix'   => $fix,
			);
		} elseif ( ! $same && 'REMOTE_ADDR' === $sl ) {
			$out[] = array(
				'id'    => 'ip_scrapelock_edge',
				'level' => self::proxied( $s ) ? 'critical' : 'recommended',
				'title' => __( 'ScrapeLock and Wordfence read different visitor addresses', 'scrapelock' ),
				'text'  => $both[0] . ' ' . __( 'Behind a CDN, ScrapeLock then sees the CDN\'s server: it never bans it (many visitors share it), so its limits cannot single out a scraper. Without a proxy in front of the site, Wordfence trusts a header that anyone can write.', 'scrapelock' ),
				'fix'   => __( 'If the site is behind a CDN or a proxy, set ScrapeLock\'s "Real visitor IP" (Bots tab) to the header Wordfence uses. If it is not, set Wordfence\'s "How does Wordfence get IPs" to "Use PHP\'s built in REMOTE_ADDR".', 'scrapelock' ),
			);
		} elseif ( ! $same ) {
			$out[] = array(
				'id'    => 'ip_headers_differ',
				'level' => 'recommended',
				'title' => __( 'ScrapeLock and Wordfence read different headers', 'scrapelock' ),
				'text'  => $both[0] . ' ' . __( 'They usually name the same visitor, but not always (a second proxy in the chain, a header the visitor sent): then one of them limits a different address.', 'scrapelock' ),
				'fix'   => $fix,
			);
		}
		if ( ! $replaced && in_array( $wf, array( 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' ), true ) && ! self::has_trusted_proxies( $state ) && self::proxied( $s ) ) {
			$out[] = array(
				'id'    => 'ip_wordfence_proxies',
				'level' => 'recommended',
				'title' => __( 'Wordfence has no Trusted Proxies', 'scrapelock' ),
				'text'  => __( 'Wordfence reads the header from the end and stops at the first public address that is not a trusted proxy. With a second proxy in front of PHP (Nginx, Varnish, a load balancer) that is the CDN\'s server, while ScrapeLock skips the CDN\'s known addresses by itself.', 'scrapelock' ),
				'fix'   => __( 'Copy the CDN\'s addresses below into Wordfence\'s "Trusted Proxies" (or choose the CDN in its preset list).', 'scrapelock' ),
			);
		}
		return $out;
	}

	/* ---------- Overlaps ---------- */

	/**
	 * What to look at when both run: each finding has an id, a level (critical, recommended, info), a title,
	 * a text and a fix.
	 *
	 * @param array<string, mixed>|null $state state().
	 * @param array<string, mixed>|null $s     ScrapeLock's settings.
	 * @return array<int, array<string, string>>
	 */
	public static function findings( $state = null, $s = null ) {
		$state = null === $state ? self::state() : $state;
		$s     = null === $s ? PNCP_Options::get() : $s;
		if ( empty( $state['active'] ) ) {
			return array();
		}
		$out = self::ip_findings( $state, $s );
		$on  = ! empty( $s['enabled'] );

		// Wordfence's rate limiting can block search engines that ScrapeLock verified and lets in.
		$blocks = ( 'block' === $state['crawlers_act'] && $state['crawlers'] > 0 ) || ( 'block' === $state['global_act'] && $state['global'] > 0 );
		if ( $on && ! empty( $state['rate'] ) && $blocks && ! in_array( $state['verified'], array( 'neverBlockVerified', 'neverBlockUA' ), true ) ) {
			$out[] = array(
				'id'    => 'rate_search_engines',
				'level' => 'recommended',
				'title' => __( 'Wordfence may block search engines that ScrapeLock lets in', 'scrapelock' ),
				'text'  => __( 'Wordfence\'s rate limiting blocks crawlers, and "How should we treat Google\'s crawlers" is set to treat them like other crawlers. ScrapeLock verifies Googlebot and Bingbot by their addresses and lets them in; Wordfence would still block them.', 'scrapelock' ),
				'fix'   => __( 'In Wordfence → Firewall → Rate Limiting, set "How should we treat Google\'s crawlers" to "Verified Google crawlers will not be rate-limited".', 'scrapelock' ),
			);
		}
		// Both limit pages per visitor: the stricter one decides, and a visitor blocked by Wordfence gets no human check.
		$sl_rate = isset( $s['rate_limit'] ) ? (int) $s['rate_limit'] : 0;
		foreach ( array( 'humans', 'crawlers' ) as $who ) {
			if ( $on && $sl_rate > 0 && ! empty( $state['rate'] ) && 'block' === $state[ $who . '_act' ] && $state[ $who ] > 0 && $state[ $who ] < $sl_rate ) {
				$out[] = array(
					'id'    => 'rate_' . $who,
					'level' => 'recommended',
					/* translators: 1: Wordfence's limit per minute, 2: ScrapeLock's limit per minute */
					'title' => sprintf( __( 'Wordfence blocks at %1$d requests a minute, before ScrapeLock\'s limit of %2$d', 'scrapelock' ), $state[ $who ], $sl_rate ),
					'text'  => 'humans' === $who ? __( 'Wordfence\'s limit for people is the stricter one: a visitor who reads fast is blocked by Wordfence before ScrapeLock can ask for its human check or slow it down.', 'scrapelock' ) : __( 'Wordfence\'s limit for crawlers is the stricter one: a service bot that ScrapeLock allows is blocked by Wordfence.', 'scrapelock' ),
					'fix'   => __( 'Let ScrapeLock do the page limits for bots and scrapers: set Wordfence\'s limit higher than ScrapeLock\'s "Pages per minute", or choose "throttle" instead of "block" there.', 'scrapelock' ),
				);
			}
		}
		// The sign-in protections that both have.
		$handed = self::handed_over();
		$twice  = array();
		foreach ( self::HANDOVER as $key => $wf_key ) {
			unset( $wf_key );
			if ( ! empty( $s[ $key ] ) && true === self::wordfence_does( $key, $state ) && ! isset( $handed[ $key ] ) ) {
				$twice[] = PNCP_Setting_Labels::label( $key );
			}
		}
		if ( $twice ) {
			$out[] = array(
				'id'    => 'login_twice',
				'level' => 'info',
				'title' => __( 'Both limit failed sign-ins', 'scrapelock' ),
				/* translators: %s: list of ScrapeLock settings */
				'text'  => sprintf( __( 'Wordfence\'s brute force protection does the same as these settings of ScrapeLock: %s. Two counters lock the same people out at different times, which is confusing.', 'scrapelock' ), implode( ', ', $twice ) ),
				'fix'   => __( 'Recommended: "Let Wordfence handle the sign-in limits" below. ScrapeLock turns its own back on if Wordfence is deactivated.', 'scrapelock' ),
			);
		}
		// Both write every request into a log of their own.
		if ( ! empty( $state['live_traffic'] ) && ( ! empty( $s['traffic'] ) || ! empty( $s['traffic_wp'] ) ) ) {
			$out[] = array(
				'id'    => 'traffic_twice',
				'level' => 'recommended',
				'title' => __( 'Both record every request', 'scrapelock' ),
				'text'  => __( 'Wordfence\'s Live Traffic and ScrapeLock\'s Traffic both write a row to the database for every request: twice the writes on a busy site.', 'scrapelock' ),
				'fix'   => __( 'Keep one of them. ScrapeLock\'s Traffic can read the CDN\'s or the web server\'s logs instead of WordPress; Wordfence\'s Live Traffic can be set to "Security-related traffic only".', 'scrapelock' ),
			);
		}
		// Server addresses that Wordfence could limit.
		$missing = self::missing_from_allowlist( $state, $s );
		if ( $missing ) {
			$out[] = array(
				'id'    => 'allowlist',
				'level' => 'info',
				'title' => __( 'ScrapeLock\'s always-allowed addresses are not in Wordfence\'s allowlist', 'scrapelock' ),
				'text'  => __( 'The site\'s requests to itself (its own server address, through the CDN), and the addresses you always allow in ScrapeLock, can still be rate-limited or blocked by Wordfence.', 'scrapelock' ),
				'fix'   => __( 'Copy the addresses below into Wordfence → All Options → Firewall Options → "Allowlisted IP addresses that bypass all rules". ScrapeLock does not write Wordfence\'s settings.', 'scrapelock' ),
			);
		}
		return $out;
	}

	/**
	 * ScrapeLock's always-allowed public addresses: the server's own and "Always allowed IPs".
	 *
	 * @param array<string, mixed> $s ScrapeLock's settings.
	 * @return string[]
	 */
	public static function always_allowed( $s ) {
		$list = array_merge( PNCP_Server_Ips::ips(), PNCP_Options::parse_list( isset( $s['allow_ips'] ) ? $s['allow_ips'] : '' ) );
		$out  = array();
		foreach ( $list as $range ) {
			$range = trim( (string) $range );
			$addr  = (string) strtok( $range, '/' );
			if ( '' === $range || ! PNCP_Ip::valid_range( $range ) || PNCP_Ip::is_private( $addr ) || PNCP_Ip::is_local( $addr ) ) {
				continue;
			}
			$out[ strtolower( $range ) ] = $range;
		}
		return array_values( $out );
	}

	/**
	 * The always-allowed addresses that Wordfence's allowlist does not hold (an address inside one of its
	 * CIDR ranges counts as held; Wordfence's own "1.2.3.[4-9]" ranges are compared as text only).
	 *
	 * @param array<string, mixed> $state state().
	 * @param array<string, mixed> $s     ScrapeLock's settings.
	 * @return string[]
	 */
	public static function missing_from_allowlist( $state, $s ) {
		if ( empty( $state['readable'] ) ) {
			return array();
		}
		$wf = array();
		foreach ( preg_split( '/[\s,]+/', (string) $state['allowlist'] ) as $entry ) {
			$entry = trim( $entry );
			if ( '' !== $entry ) {
				$wf[] = $entry;
			}
		}
		$ranges = array_filter( $wf, array( 'PNCP_Ip', 'valid_range' ) );
		$out    = array();
		foreach ( self::always_allowed( $s ) as $range ) {
			$addr = false === strpos( $range, '/' ) ? $range : '';
			if ( in_array( $range, $wf, true ) || ( '' !== $addr && PNCP_Ip::in_any( $addr, $ranges ) ) ) {
				continue;
			}
			$out[] = $range;
		}
		return $out;
	}

	/* ---------- Handing the sign-in limits over to Wordfence ---------- */

	/**
	 * The stored option, filled in.
	 *
	 * @return array{log_badges:int, handover:array<string,int>, handover_time:int}
	 */
	public static function stored() {
		$raw  = get_option( self::OPTION, array() );
		$raw  = is_array( $raw ) ? $raw : array();
		$hand = array();
		foreach ( isset( $raw['handover'] ) && is_array( $raw['handover'] ) ? $raw['handover'] : array() as $key => $value ) {
			if ( isset( self::HANDOVER[ $key ] ) ) {
				$hand[ $key ] = (int) $value;
			}
		}
		return array(
			'log_badges'    => ! empty( $raw['log_badges'] ) ? 1 : 0,
			'handover'      => $hand,
			'handover_time' => isset( $raw['handover_time'] ) ? (int) $raw['handover_time'] : 0,
		);
	}

	/**
	 * Saves the option (not autoloaded: only wp-admin and scheduled events read it).
	 *
	 * @param array<string, mixed> $value Value.
	 */
	private static function save( $value ) {
		update_option( self::OPTION, $value, false );
	}

	/**
	 * The ScrapeLock settings handed over to Wordfence now.
	 *
	 * @return array<string, int>
	 */
	public static function handed_over() {
		return self::stored()['handover'];
	}

	/**
	 * The settings that can be handed over now: on in ScrapeLock, their Wordfence equivalent on.
	 *
	 * @return string[]
	 */
	public static function can_hand_over() {
		$state = self::state();
		if ( empty( $state['active'] ) ) {
			return array();
		}
		$s   = PNCP_Options::stored();
		$out = array();
		foreach ( array_keys( self::HANDOVER ) as $key ) {
			if ( ! empty( $s[ $key ] ) && true === self::wordfence_does( $key, $state ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Turns off ScrapeLock's own sign-in limits whose Wordfence equivalent is on, and notes them.
	 *
	 * @return string|WP_Error 'ok', 'nothing' or an error.
	 */
	public static function hand_over() {
		$keys = self::can_hand_over();
		if ( ! $keys ) {
			return 'nothing';
		}
		$prepared = PNCP_Settings_Io::prepare( array_fill_keys( $keys, 0 ) );
		$result   = PNCP_Settings_Io::apply( $prepared, 'wordfence:handover' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$stored = self::stored();
		foreach ( $keys as $key ) {
			$stored['handover'][ $key ] = 1;
		}
		$stored['handover_time'] = time();
		self::save( $stored );
		return 'ok';
	}

	/**
	 * Turns ScrapeLock's own sign-in limits back on (all of them, or the ones given).
	 *
	 * @param string[]|null $keys Settings; null = every one handed over.
	 * @return string|WP_Error 'ok', 'nothing' or an error (the site is locked: tried again in an hour).
	 */
	public static function take_back( $keys = null ) {
		$stored = self::stored();
		$keys   = null === $keys ? array_keys( $stored['handover'] ) : array_intersect( (array) $keys, array_keys( $stored['handover'] ) );
		if ( ! $keys ) {
			return 'nothing';
		}
		$prepared = PNCP_Settings_Io::prepare( array_fill_keys( $keys, 1 ) );
		$result   = PNCP_Settings_Io::apply( $prepared, 'wordfence:restore' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $keys as $key ) {
			unset( $stored['handover'][ $key ] );
		}
		if ( ! $stored['handover'] ) {
			$stored['handover_time'] = 0;
		}
		self::save( $stored );
		return 'ok';
	}

	/**
	 * Wordfence was deactivated: ScrapeLock takes its sign-in limits back at once.
	 *
	 * @param string $plugin Plugin file.
	 */
	public static function on_deactivated( $plugin ) {
		if ( self::PLUGIN === $plugin && self::handed_over() ) {
			self::take_back();
		}
	}

	/**
	 * Hourly: a limit handed over whose Wordfence equivalent is gone (Wordfence deactivated without the
	 * deactivation hook, e.g. its folder removed, or the setting turned off in Wordfence) comes back.
	 */
	public static function check_handover() {
		$handed = self::handed_over();
		if ( ! $handed ) {
			return;
		}
		$state = self::state( true ); // A deactivated Wordfence is not loaded in a scheduled event: not active.
		$back  = array();
		foreach ( array_keys( $handed ) as $key ) {
			if ( empty( $state['active'] ) || false === self::wordfence_does( $key, $state ) ) {
				$back[] = $key;
			}
		}
		if ( $back ) {
			self::take_back( $back );
		}
	}

	/* ---------- Wordfence's blocks in the Log ---------- */

	/**
	 * Is the Log allowed to look up Wordfence's blocks?
	 *
	 * @return bool
	 */
	public static function log_badges_on() {
		return 1 === self::stored()['log_badges'] && self::active() && PNCP_Lockdown::can( 'manage_options' );
	}

	/**
	 * Wordfence's blocks table, when it is there ('' otherwise). Wordfence names it itself (wfDB::networkTable()).
	 *
	 * @return string
	 */
	public static function blocks_table() {
		global $wpdb;
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$table = $wpdb->base_prefix . 'wfblocks7';
		if ( class_exists( 'wfDB', false ) && is_callable( array( 'wfDB', 'networkTable' ) ) ) {
			try {
				$table = (string) call_user_func( array( 'wfDB', 'networkTable' ), 'wfBlocks7' );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Once per admin page; another plugin's table.
		$memo  = is_string( $found ) && strtolower( $found ) === strtolower( $table ) ? $found : '';
		return $memo;
	}

	/**
	 * The 16 bytes Wordfence stores an address in (IPv4 as an IPv4-mapped IPv6 address), as hex.
	 *
	 * @param string $ip IP.
	 * @return string '' for an invalid address.
	 */
	public static function stored_hex( $ip ) {
		$bin = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		if ( false === $bin ) {
			return '';
		}
		if ( 4 === strlen( $bin ) ) {
			$bin = str_repeat( "\0", 10 ) . "\xff\xff" . $bin;
		}
		return 16 === strlen( $bin ) ? strtoupper( bin2hex( $bin ) ) : '';
	}

	/**
	 * Looks up which of these addresses Wordfence blocks now: one read-only query (in chunks of 100), for the
	 * Log page of an administrator who turned the option on. Results are kept for this request.
	 *
	 * @param string[] $ips Addresses.
	 */
	public static function prefetch( $ips ) {
		if ( ! self::log_badges_on() ) {
			return;
		}
		$table = self::blocks_table();
		if ( '' === $table ) {
			return;
		}
		$hex = array();
		foreach ( array_slice( array_unique( array_map( 'strval', (array) $ips ) ), 0, self::MAX_LOOKUP ) as $ip ) {
			$h = '' !== $ip && ! isset( self::$blocks[ $ip ] ) ? self::stored_hex( $ip ) : '';
			if ( '' !== $h ) {
				$hex[ $h ] = $ip;
			}
		}
		global $wpdb;
		foreach ( array_chunk( array_keys( $hex ), 100 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), 'UNHEX(%s)' ) );
			$types = implode( ', ', array_map( 'intval', self::BLOCK_TYPES ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only, admin only; $marks and $types are built above from placeholders and integers.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT HEX(`IP`) AS ip, `type` FROM %i WHERE `IP` IN ($marks) AND `type` IN ($types) AND (`expiration` = 0 OR `expiration` > UNIX_TIMESTAMP())", array_merge( array( $table ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$key = isset( $row['ip'] ) ? strtoupper( (string) $row['ip'] ) : '';
				if ( isset( $hex[ $key ] ) ) {
					self::$blocks[ $hex[ $key ] ] = (int) $row['type'];
				}
			}
		}
	}

	/**
	 * The badge after an IP in the Log, when Wordfence blocks it too (after prefetch()).
	 *
	 * @param string $ip IP.
	 * @return string Escaped HTML, '' when not blocked or not looked up.
	 */
	public static function log_badge( $ip ) {
		$ip = (string) $ip;
		if ( ! isset( self::$blocks[ $ip ] ) ) {
			return '';
		}
		$label = 7 === self::$blocks[ $ip ] ? __( 'Wordfence: locked out of sign-in', 'scrapelock' ) : __( 'Also blocked by Wordfence', 'scrapelock' );
		return ' <span class="pncp-badge" title="' . esc_attr__( 'Read from Wordfence\'s blocks. ScrapeLock does not change them.', 'scrapelock' ) . '">' . esc_html( $label ) . '</span>';
	}

	/* ---------- Admin ---------- */

	/**
	 * The card's buttons.
	 */
	public static function handle() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$msg = 'unknown';
		switch ( $op ) {
			case 'handover':
				$r   = self::hand_over();
				$msg = is_wp_error( $r ) ? 'locked' : ( 'ok' === $r ? 'handed' : 'nothing' );
				break;
			case 'takeback':
				$r   = self::take_back();
				$msg = is_wp_error( $r ) ? 'locked' : ( 'ok' === $r ? 'taken' : 'nothing' );
				break;
			case 'badges_on':
			case 'badges_off':
				if ( PNCP_Lockdown::is_locked() ) {
					$msg = 'locked'; // 3.14.0 review fix: the option is kept while locked.
					break;
				}
				$stored               = self::stored();
				$stored['log_badges'] = 'badges_on' === $op ? 1 : 0;
				self::save( $stored );
				$msg = $op;
				break;
		}
		wp_safe_redirect(
			PNCP_Status::settings_url(
				array(
					'tab'         => 'hardening',
					'pncp_wf_msg' => $msg,
				)
			) . '#pncp-wordfence'
		);
		exit;
	}

	/**
	 * A button of the card.
	 *
	 * @param string $op      Operation.
	 * @param string $label   Text.
	 * @param bool   $primary Primary button.
	 */
	private static function button( $op, $label, $primary = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pncp-inline-form"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * The text of a firewall's state.
	 *
	 * @param array{mode:string, protection:string, prepend:bool} $fw firewall().
	 * @return string
	 */
	private static function firewall_text( $fw ) {
		$modes = array(
			'enabled'       => __( 'on (protecting)', 'scrapelock' ),
			'learning-mode' => __( 'in learning mode', 'scrapelock' ),
			'disabled'      => __( 'off', 'scrapelock' ),
			'unknown'       => __( 'state unknown', 'scrapelock' ),
		);
		$mode  = isset( $modes[ $fw['mode'] ] ) ? $modes[ $fw['mode'] ] : $modes['unknown'];
		if ( 'extended' === $fw['protection'] ) {
			/* translators: %s: firewall state */
			return sprintf( __( 'Firewall %s, extended protection (auto_prepend_file: it runs before WordPress and before ScrapeLock\'s pre-cache check).', 'scrapelock' ), $mode );
		}
		if ( 'basic' === $fw['protection'] ) {
			/* translators: %s: firewall state */
			return sprintf( __( 'Firewall %s, basic protection (it loads with the plugins: ScrapeLock\'s pre-cache check and early check run before it).', 'scrapelock' ), $mode );
		}
		/* translators: %s: firewall state */
		return sprintf( __( 'Firewall %s.', 'scrapelock' ), $mode );
	}

	/**
	 * The "Wordfence detected" card (Vulnerable points tab). Nothing while Wordfence is not active.
	 */
	public static function render_card() {
		if ( ! self::active() || ! PNCP_Lockdown::can( 'manage_options' ) ) {
			return;
		}
		$state  = self::state();
		$s      = PNCP_Options::get();
		$stored = self::stored();
		$locked = PNCP_Lockdown::is_locked();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which notice to show.
		$msg  = isset( $_GET['pncp_wf_msg'] ) ? sanitize_key( wp_unslash( $_GET['pncp_wf_msg'] ) ) : '';
		$msgs = array(
			'handed'     => array( 'success', __( 'ScrapeLock\'s own sign-in limits are off: Wordfence handles them. A saved version of the settings lets you undo it.', 'scrapelock' ) ),
			'taken'      => array( 'success', __( 'ScrapeLock\'s own sign-in limits are on again.', 'scrapelock' ) ),
			'nothing'    => array( 'info', __( 'Nothing to change.', 'scrapelock' ) ),
			'locked'     => array( 'error', __( 'The site is locked: the settings cannot be changed until it is unlocked.', 'scrapelock' ) ),
			'badges_on'  => array( 'success', __( 'The Log now shows the addresses Wordfence also blocks.', 'scrapelock' ) ),
			'badges_off' => array( 'success', __( 'The Log no longer reads Wordfence\'s blocks.', 'scrapelock' ) ),
		);
		/* translators: %s: Wordfence version */
		$title = '' !== $state['version'] ? sprintf( __( 'Wordfence %s detected', 'scrapelock' ), $state['version'] ) : __( 'Wordfence detected', 'scrapelock' );
		echo '<section class="pncp-card pncp-card--wide" id="pncp-wordfence" aria-labelledby="pncp-wordfence-h"><h2 id="pncp-wordfence-h">' . esc_html( $title ) . '</h2>';
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $msg ][0] ) . ' inline"><p>' . esc_html( $msgs[ $msg ][1] ) . '</p></div>';
		}
		echo PNCP_Admin_Fields::para( __( 'The two work well together when each does its own part.', 'scrapelock' ), __( 'ScrapeLock only reads Wordfence\'s settings and never changes them.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Let Wordfence do', 'scrapelock' ) . '</th><th>' . esc_html__( 'Let ScrapeLock do', 'scrapelock' ) . '</th></tr></thead><tbody><tr><td><ul>';
		foreach ( array( __( 'Malware and file change scans', 'scrapelock' ), __( 'Two-factor sign-in and the limit of failed sign-ins', 'scrapelock' ), __( 'The firewall rules against attacks (SQL injection, exploits of plugins)', 'scrapelock' ), __( 'Alerts about vulnerable plugins and themes', 'scrapelock' ) ) as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul></td><td><ul>';
		foreach ( array( __( 'AI bots, scrapers and fake search engines', 'scrapelock' ), __( 'Page limits per visitor, the human check, Emergency Mode', 'scrapelock' ), __( 'Blocks at the CDN (Bunny, Cloudflare) and before the page cache', 'scrapelock' ), __( 'Protection of the content (copying, feeds, REST API, watermark)', 'scrapelock' ) ) as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul></td></tr></tbody></table>';

		echo '<p><strong>' . esc_html__( 'Order:', 'scrapelock' ) . '</strong> ' . esc_html( self::firewall_text( $state['firewall'] ) ) . ' ';
		esc_html_e( 'Requests that one of them refuses never reach the other, so each log shows only its own blocks.', 'scrapelock' );
		echo '</p>';
		if ( empty( $state['readable'] ) ) {
			echo '<p class="pncp-inline-warning">' . esc_html__( 'Wordfence\'s settings could not be read (a version that ScrapeLock does not know). The advice below is general.', 'scrapelock' ) . '</p>';
		}

		$findings = self::findings( $state, $s );
		if ( $findings ) {
			echo '<h3>' . esc_html__( 'To check', 'scrapelock' ) . '</h3><ul class="pncp-wordfence-findings">';
			$labels = array(
				'critical'    => __( 'Important', 'scrapelock' ),
				'recommended' => __( 'Recommended', 'scrapelock' ),
				'info'        => __( 'Good to know', 'scrapelock' ),
			);
			foreach ( $findings as $f ) {
				echo '<li><span class="pncp-badge' . ( 'critical' === $f['level'] ? ' pncp-badge--bad' : '' ) . '">' . esc_html( $labels[ $f['level'] ] ) . '</span> <strong>' . esc_html( $f['title'] ) . '</strong><br>' . esc_html( $f['text'] ) . '<br><em>' . esc_html( $f['fix'] ) . '</em></li>';
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No overlap that needs a change was found.', 'scrapelock' ) . '</p>';
		}

		// The CDN's addresses for Wordfence's Trusted Proxies, and the addresses for its allowlist.
		$cdn = array();
		if ( PNCP_Ip::behind_bunny() || PNCP_Ip::is_bunny( PNCP_Ip::remote_addr() ) || ( in_array( $s['ip_header'], array( 'x_real_ip', 'x_forwarded_for' ), true ) && ! empty( $s['trust_bunny'] ) && PNCP_Ip::list_of( 'bunny' ) ) ) {
			$cdn = PNCP_Ip::list_of( 'bunny' );
		} elseif ( PNCP_Ip::behind_cloudflare() || PNCP_Ip::remote_is_cloudflare() ) {
			$cdn = PNCP_Ip::list_of( 'cloudflare' );
		}
		if ( $cdn ) {
			echo '<p><label for="pncp-wf-proxies">' . esc_html__( 'The CDN\'s addresses, as ScrapeLock downloaded them (for Wordfence\'s "Trusted Proxies"):', 'scrapelock' ) . '</label><br><textarea id="pncp-wf-proxies" class="large-text code" rows="4" readonly onfocus="this.select()">' . esc_textarea( implode( "\n", $cdn ) . "\n" ) . '</textarea></p>';
		}
		$missing = self::missing_from_allowlist( $state, $s );
		if ( $missing ) {
			echo '<p><label for="pncp-wf-allow">' . esc_html__( 'ScrapeLock\'s always-allowed addresses that Wordfence\'s allowlist does not have (copy them into Wordfence, comma-separated):', 'scrapelock' ) . '</label><br><textarea id="pncp-wf-allow" class="large-text code" rows="2" readonly onfocus="this.select()">' . esc_textarea( implode( ', ', $missing ) ) . '</textarea></p>';
		}

		echo '<h3>' . esc_html__( 'Sign-in limits', 'scrapelock' ) . '</h3>';
		$handed = $stored['handover'];
		$can    = self::can_hand_over();
		if ( $handed ) {
			/* translators: %s: list of ScrapeLock settings */
			echo '<p>' . esc_html( sprintf( __( 'Wordfence handles these now; ScrapeLock\'s own are off: %s. They come back by themselves if Wordfence is deactivated or its equivalent is turned off.', 'scrapelock' ), implode( ', ', array_map( array( 'PNCP_Setting_Labels', 'label' ), array_keys( $handed ) ) ) ) ) . '</p>';
			if ( ! $locked ) {
				self::button( 'takeback', __( 'Turn ScrapeLock\'s own back on', 'scrapelock' ) );
			}
		}
		if ( $can ) {
			/* translators: %s: list of ScrapeLock settings */
			echo '<p>' . esc_html( sprintf( __( 'Wordfence\'s brute force protection is on. ScrapeLock can leave these to it: %s.', 'scrapelock' ), implode( ', ', array_map( array( 'PNCP_Setting_Labels', 'label' ), $can ) ) ) ) . '</p>';
			if ( ! $locked ) {
				self::button( 'handover', __( 'Let Wordfence handle the sign-in limits', 'scrapelock' ), true );
			}
		} elseif ( ! $handed ) {
			echo '<p>' . esc_html__( 'Nothing to hand over: ScrapeLock\'s sign-in limits are off, or Wordfence\'s brute force protection is.', 'scrapelock' ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Wordfence\'s blocks in the Log', 'scrapelock' ) . '</h3><p>';
		echo esc_html( $stored['log_badges'] ? __( 'On: the Log marks the addresses that Wordfence also blocks (one read-only query per Log page).', 'scrapelock' ) : __( 'Off. When on, the Log marks the addresses that Wordfence also blocks (one read-only query per Log page, administrators only).', 'scrapelock' ) );
		echo '</p>';
		if ( ! $locked ) {
			self::button( $stored['log_badges'] ? 'badges_off' : 'badges_on', $stored['log_badges'] ? __( 'Stop reading Wordfence\'s blocks', 'scrapelock' ) : __( 'Show Wordfence\'s blocks in the Log', 'scrapelock' ) );
		}
		echo PNCP_Admin_Fields::more( __( 'Wordfence\'s scanner: ScrapeLock\'s files are ordinary plugin files, its must-use plugin (scrapelock-early.php) and the lines it adds to wp-config.php say what they are, and the pre-cache check\'s data folder holds JSON only. If a Wordfence scan reports one of them as changed or unknown after a ScrapeLock update, it is safe to mark it as fixed; ScrapeLock\'s own check (Lockdown) reads Wordfence\'s wflogs folder without reporting its changing files.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '</section>';
	}

	/* ---------- Site Health ---------- */

	/**
	 * Registers the Site Health test while Wordfence is active.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function tests( $tests ) {
		if ( self::active() ) {
			$tests['direct']['scrapelock_wordfence_compat'] = array(
				'label' => __( 'ScrapeLock and Wordfence', 'scrapelock' ),
				'test'  => array( __CLASS__, 'test' ),
			);
		}
		return $tests;
	}

	/**
	 * The Site Health test: the most serious finding decides the status.
	 *
	 * @return array<string, mixed>
	 */
	public static function test() {
		$findings = self::findings();
		$status   = 'good';
		$html     = '';
		foreach ( $findings as $f ) {
			if ( 'ip_wordfence_edge' === $f['id'] ) {
				continue; // Site Health already has "Wordfence and the visitor address" (PNCP_Site_Files), checked live. The card still shows it.
			}
			if ( 'critical' === $f['level'] ) {
				$status = 'critical';
			} elseif ( 'recommended' === $f['level'] && 'good' === $status ) {
				$status = 'recommended';
			}
			$html .= '<li><strong>' . esc_html( $f['title'] ) . '</strong> ' . esc_html( $f['text'] ) . ' <em>' . esc_html( $f['fix'] ) . '</em></li>';
		}
		$labels = array(
			'good'        => __( 'ScrapeLock and Wordfence work together', 'scrapelock' ),
			'recommended' => __( 'ScrapeLock and Wordfence: settings to look at', 'scrapelock' ),
			'critical'    => __( 'ScrapeLock and Wordfence do not see the same visitors', 'scrapelock' ),
		);
		return array(
			'label'       => $labels[ $status ],
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'scrapelock' ),
				'color' => 'critical' === $status ? 'red' : ( 'recommended' === $status ? 'orange' : 'blue' ),
			),
			'description' => '<p>' . esc_html__( 'Both plugins are active. Wordfence: malware scans, two-factor sign-in, firewall rules. ScrapeLock: bots, scrapers, AI crawlers, the CDN.', 'scrapelock' ) . '</p>' . ( '' !== $html ? '<ul>' . $html . '</ul>' : '' ),
			'actions'     => '<a href="' . esc_url( PNCP_Status::settings_url( array( 'tab' => 'hardening' ) ) . '#pncp-wordfence' ) . '">' . esc_html__( 'Open the Wordfence card in ScrapeLock', 'scrapelock' ) . '</a>',
			'test'        => 'scrapelock_wordfence_compat',
		);
	}
}
