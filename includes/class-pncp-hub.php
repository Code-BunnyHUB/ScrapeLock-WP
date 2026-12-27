<?php
/**
 * 3.14.0: Sites — one ScrapeLock site (the hub) shows the status of other ScrapeLock sites in one place. The sites
 * talk to each other directly; no other service is involved.
 *
 * Pairing: on the site, an administrator makes a one-time connection code (30 minutes, shown once) with the site's
 * address and a random secret. On the hub, an administrator pastes it: the hub makes a key pair of its own for this
 * site (Ed25519) and sends the site its public key, proving with the secret of the code (HMAC) that it holds the
 * code; the secret itself never travels. The site answers with its own public key, encrypted with the secret.
 *
 * Every later request of the hub is signed with its secret key: method, route, the SHA-256 of the body, time and a
 * nonce (±5 minutes, each nonce once). The site keeps only the hub's public key (a copy of its database cannot sign
 * anything); the hub keeps its secret key encrypted with the site's keys from wp-config.php. The site signs its
 * answers with its own key, so a hub trusts only answers of the site it paired with.
 *
 * Read-only unless the site's administrator allows more per hub: start / stop Emergency Mode, refresh the lists,
 * purge the CDN. Never Lockdown, plugins, themes or users. While Lockdown keeps the site locked, no change comes
 * through this channel. No visitor data (IP addresses) unless the site's administrator allows "include top IPs".
 *
 * Off until used: the routes exist only once the site has made a code or has a hub; visitors' requests never load
 * this class (only REST requests read the autoloaded option that says whether the routes exist).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Both sides of Sites: the site (code, routes, permissions) and the hub (connect, refresh, actions).
 */
final class PNCP_Hub {

	/**
	 * Site side: the hubs that may read this site and their permissions; when a code waits. Autoloaded (no secrets:
	 * public keys only), so a REST request knows without a query whether the routes exist. Kept while locked.
	 */
	const SITE = 'pncp_hub_site';

	/**
	 * Site side: the pending connection code (its id, the secret encrypted, expiry, wrong tries).
	 */
	const CODE = 'pncp_hub_code';

	/**
	 * Site side: this site's own key pair, which signs its answers (secret key encrypted).
	 */
	const KEY = 'pncp_hub_key';

	/**
	 * Site side: when each hub last read this site.
	 */
	const SEEN = 'pncp_hub_seen';

	/**
	 * Site side: what the hubs did here (pairing, actions, refusals, revocations), newest first.
	 */
	const LOG = 'pncp_hub_log';

	/**
	 * Hub side: the connected sites (addresses, the hub's secret key per site encrypted, the site's public key).
	 * Kept while locked.
	 */
	const SITES = 'pncp_hub_sites';

	/**
	 * 3.14.0 review fix: the prefix of the rows that hold the hubs' nonces (claim_nonce()).
	 */
	const NONCE_PREFIX = 'pncp_hub_n_';

	/**
	 * Hub side: the last status of each site.
	 */
	const STATUS = 'pncp_hub_status';

	/**
	 * Hub side: the refresh every 15 minutes.
	 */
	const CRON = 'pncp_hub_cron';

	/**
	 * Hub side: the cron interval's name.
	 */
	const INTERVAL = 'pncp_hub_15min';

	/**
	 * Site side: a refresh of the lists asked for by a hub (in the background).
	 */
	const CRON_LISTS = 'pncp_hub_refresh_lists';

	/**
	 * Site side: a CDN purge asked for by a hub (in the background).
	 */
	const CRON_PURGE = 'pncp_hub_purge_cdn';

	/**
	 * The REST namespace.
	 */
	const NS = 'scrapelock-hub/v1';

	/**
	 * Prefix of the connection code (format version).
	 */
	const PREFIX = 'SLHUB1.';

	/**
	 * How far the time of a signed request may be from the site's clock, in seconds.
	 */
	const WINDOW = 300;

	/**
	 * How long a connection code is valid, in seconds.
	 */
	const CODE_TTL = 1800;

	/**
	 * Wrong proofs for one code before it is thrown away.
	 */
	const MAX_TRIES = 5;

	/**
	 * Longest Emergency Mode a hub may start, in hours (as for the Abilities API).
	 */
	const MAX_HOURS = 24;

	/**
	 * Entries kept in the activity log.
	 */
	const LOG_SIZE = 50;

	/**
	 * The hub whose signed request is being answered.
	 *
	 * @var string
	 */
	private static $caller = '';

	/**
	 * Is a hub's signed request being answered?
	 *
	 * @return bool
	 */
	public static function answering() {
		return '' !== self::$caller;
	}

	/**
	 * Registers the hooks of wp-admin, cron and WP-CLI (scrapelock.php calls it there only).
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes, the hub's refresh.
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( self::CRON_LISTS, array( __CLASS__, 'run_refresh_lists' ) );
		add_action( self::CRON_PURGE, array( __CLASS__, 'run_purge_cdn' ) );
		if ( is_admin() ) {
			PNCP_Hub_Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'scrapelock hub', 'PNCP_Hub_Cli' );
		}
	}

	/**
	 * The 15-minute interval.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedules( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (ScrapeLock Sites)', 'scrapelock' ),
		);
		return $schedules;
	}

	/* ---------- Keys and encryption ---------- */

	/**
	 * Are the cryptographic functions there (PHP's sodium, or the copy WordPress ships)?
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_sign_detached' ) && function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'random_bytes' );
	}

	/**
	 * Base64 for URLs, without padding.
	 *
	 * @param string $raw Bytes.
	 * @return string
	 */
	public static function b64( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keys and signatures in the protocol.
	}

	/**
	 * Decodes b64(); '' when it is not valid.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function unb64( $text ) {
		if ( ! is_string( $text ) || '' === $text || strlen( $text ) > 8192 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $text ) ) {
			return '';
		}
		$raw = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Keys and signatures in the protocol.
		return false === $raw ? '' : $raw;
	}

	/**
	 * The key that encrypts the secrets kept in the database: from wp-config.php (SCRAPELOCK_KEY, or AUTH_KEY /
	 * AUTH_SALT), so a copy of the database alone does not give them.
	 *
	 * @return string 32 bytes.
	 */
	private static function storage_key() {
		return hash( 'sha256', 'pncp-hub-store|' . PNCP_Seal::key_material(), true );
	}

	/**
	 * Encrypts a secret for the database.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	public static function seal( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'v1.' . self::b64( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::storage_key() ) );
	}

	/**
	 * Decrypts seal(); '' when it cannot (other keys in wp-config.php, or changed).
	 *
	 * @param mixed $sealed Stored value.
	 * @return string
	 */
	public static function unseal( $sealed ) {
		if ( ! is_string( $sealed ) || 0 !== strpos( $sealed, 'v1.' ) ) {
			return '';
		}
		$raw = self::unb64( substr( $sealed, 3 ) );
		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::storage_key() );
		} catch ( Throwable $e ) {
			unset( $e );
			return '';
		}
		return false === $plain ? '' : $plain;
	}

	/**
	 * The text a hub signs for a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route (/scrapelock-hub/v1/…).
	 * @param string $body   Raw body.
	 * @param int    $time   Unix time.
	 * @param string $nonce  Nonce.
	 * @param string $hub    Hub id.
	 * @return string
	 */
	public static function request_text( $method, $route, $body, $time, $nonce, $hub ) {
		return "SLHUB1-REQ\n" . strtoupper( $method ) . "\n" . $route . "\n" . hash( 'sha256', (string) $body ) . "\n" . (int) $time . "\n" . $nonce . "\n" . $hub;
	}

	/**
	 * The text a site signs for its answer.
	 *
	 * @param string $nonce The request's nonce.
	 * @param string $route REST route.
	 * @param string $data  The answer's data (JSON).
	 * @return string
	 */
	public static function response_text( $nonce, $route, $data ) {
		return "SLHUB1-RES\n" . $nonce . "\n" . $route . "\n" . hash( 'sha256', (string) $data );
	}

	/**
	 * The text a hub proves the code with when it pairs.
	 *
	 * @param array<string, mixed> $b Pairing body.
	 * @return string
	 */
	public static function pair_text( $b ) {
		return "SLHUB1-PAIR\n" . $b['pair'] . "\n" . $b['hub'] . "\n" . $b['pub'] . "\n" . (int) $b['ts'] . "\n" . $b['nonce'] . "\n" . $b['name'] . "\n" . $b['url'];
	}

	/**
	 * Is this host the machine itself (http:// is accepted only there, for tests and a hub on the same server)?
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		return 'localhost' === $host || '::1' === $host || (bool) preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host );
	}

	/* ---------- Site side: state ---------- */

	/**
	 * The site's hubs and pending code.
	 *
	 * @return array{hubs: array<string, array<string, mixed>>, code_until: int}
	 */
	public static function site_config() {
		$c    = get_option( self::SITE, array() );
		$c    = is_array( $c ) ? $c : array();
		$hubs = array();
		foreach ( ( isset( $c['hubs'] ) && is_array( $c['hubs'] ) ? $c['hubs'] : array() ) as $id => $hub ) {
			if ( is_array( $hub ) && preg_match( '/^[a-f0-9]{32}$/', (string) $id ) ) {
				$hubs[ (string) $id ] = self::normalize_hub( $hub );
			}
		}
		return array(
			'hubs'       => $hubs,
			'code_until' => isset( $c['code_until'] ) ? (int) $c['code_until'] : 0,
		);
	}

	/**
	 * One hub's stored entry with every key.
	 *
	 * @param array<string, mixed> $hub Entry.
	 * @return array<string, mixed>
	 */
	private static function normalize_hub( $hub ) {
		$perms = isset( $hub['perms'] ) && is_array( $hub['perms'] ) ? $hub['perms'] : array();
		$clean = array();
		foreach ( array_keys( self::permissions() ) as $perm ) {
			$clean[ $perm ] = empty( $perms[ $perm ] ) ? 0 : 1;
		}
		return array(
			'name'    => isset( $hub['name'] ) ? (string) $hub['name'] : '',
			'url'     => isset( $hub['url'] ) ? (string) $hub['url'] : '',
			'pub'     => isset( $hub['pub'] ) ? (string) $hub['pub'] : '',
			'created' => isset( $hub['created'] ) ? (int) $hub['created'] : 0,
			'perms'   => $clean,
			'ips'     => empty( $hub['ips'] ) ? 0 : 1,
		);
	}

	/**
	 * Saves the site's hubs: the option goes away when there is no hub and no code (the routes go with it).
	 *
	 * @param array{hubs: array<string, array<string, mixed>>, code_until: int} $c Config.
	 * @return bool Whether it was stored as given (false while Lockdown keeps it).
	 */
	private static function save_site_config( $c ) {
		if ( ! $c['hubs'] && $c['code_until'] <= time() ) {
			delete_option( self::SITE );
			return false === get_option( self::SITE, false );
		}
		update_option( self::SITE, $c, true );
		return self::site_config() === $c;
	}

	/**
	 * The permissions a site can give a hub, with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function permissions() {
		return array(
			'emergency' => __( 'Start and stop Emergency Mode', 'scrapelock' ),
			'lists'     => __( 'Refresh the IP lists and the CrowdSec blocklist', 'scrapelock' ),
			'purge'     => __( 'Purge the CDN cache', 'scrapelock' ),
		);
	}

	/**
	 * Is the site locked with Lockdown (no change through this channel then)?
	 *
	 * @return bool
	 */
	public static function locked() {
		return class_exists( 'PNCP_Lockdown' ) && PNCP_Lockdown::is_locked();
	}

	/**
	 * Notes an event of the hubs on this site.
	 *
	 * @param string $hub    Hub id ('' = this site's administrator).
	 * @param string $event  paired | pair_failed | code | code_cancelled | revoked | disconnected | permissions |
	 *                       action | refused.
	 * @param string $detail Detail.
	 */
	public static function log_event( $hub, $event, $detail = '' ) {
		$log  = get_option( self::LOG, array() );
		$log  = is_array( $log ) ? $log : array();
		$hubs = self::site_config()['hubs'];
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		array_unshift(
			$log,
			array(
				'time'   => time(),
				'hub'    => (string) $hub,
				'name'   => isset( $hubs[ $hub ] ) ? (string) $hubs[ $hub ]['name'] : '',
				'event'  => (string) $event,
				'detail' => mb_substr( (string) $detail, 0, 300 ),
				'user'   => $user && $user->exists() ? (string) $user->user_login : '',
			)
		);
		update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	/**
	 * The activity log.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function log_entries() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	/**
	 * This site's key pair (made the first time): public key (b64) and secret key (bytes).
	 *
	 * @return array{pub: string, sec: string}
	 */
	private static function site_keys() {
		$k = get_option( self::KEY, array() );
		if ( is_array( $k ) && isset( $k['pub'], $k['sec'] ) ) {
			$sec = self::unseal( $k['sec'] );
			if ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $sec ) ) {
				return array(
					'pub' => (string) $k['pub'],
					'sec' => $sec,
				);
			}
		}
		$pair = sodium_crypto_sign_keypair();
		$pub  = self::b64( sodium_crypto_sign_publickey( $pair ) );
		$sec  = sodium_crypto_sign_secretkey( $pair );
		update_option(
			self::KEY,
			array(
				'pub' => $pub,
				'sec' => self::seal( $sec ),
			),
			false
		);
		return array(
			'pub' => $pub,
			'sec' => $sec,
		);
	}

	/**
	 * Makes a one-time connection code (replaces a pending one).
	 *
	 * @return array{code: string, expires: int}|WP_Error
	 */
	public static function create_code() {
		if ( ! self::available() ) {
			return new WP_Error( 'scrapelock_hub_crypto', __( 'This server\'s PHP has no cryptographic functions (sodium), so sites cannot be connected.', 'scrapelock' ) );
		}
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The site is locked with Lockdown: unlock it to connect a hub.', 'scrapelock' ) );
		}
		self::site_keys(); // This site's key pair, made now (the pairing answer carries its public key).
		$secret = random_bytes( 32 );
		$id     = bin2hex( random_bytes( 8 ) );
		$until  = time() + self::CODE_TTL;
		update_option(
			self::CODE,
			array(
				'id'     => $id,
				'secret' => self::seal( $secret ),
				'until'  => $until,
				'tries'  => 0,
			),
			false
		);
		$c               = self::site_config();
		$c['code_until'] = $until;
		if ( ! self::save_site_config( $c ) ) {
			delete_option( self::CODE );
			return new WP_Error( 'scrapelock_hub_locked', __( 'The connection code could not be saved.', 'scrapelock' ) );
		}
		self::log_event( '', 'code' );
		$data = array(
			'u' => rest_url(),
			'h' => home_url( '/' ),
			'n' => mb_substr( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), 0, 80 ),
			'i' => $id,
			's' => self::b64( $secret ),
			'e' => $until,
		);
		return array(
			'code'    => self::PREFIX . self::b64( (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
			'expires' => $until,
		);
	}

	/**
	 * Throws the pending code away.
	 */
	public static function cancel_code() {
		delete_option( self::CODE );
		$c               = self::site_config();
		$c['code_until'] = 0;
		self::save_site_config( $c );
		self::log_event( '', 'code_cancelled' );
	}

	/**
	 * The pending code's expiry (0 = none).
	 *
	 * @return int
	 */
	public static function code_until() {
		$code = get_option( self::CODE, array() );
		return is_array( $code ) && isset( $code['until'] ) && (int) $code['until'] > time() ? (int) $code['until'] : 0;
	}

	/**
	 * Removes a hub from this site (its key no longer works).
	 *
	 * @param string $id  Hub id.
	 * @param string $why revoked (by this site) | disconnected (by the hub).
	 * @return true|WP_Error
	 */
	public static function revoke_hub( $id, $why = 'revoked' ) {
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The site is locked with Lockdown: the hubs stay as they are until it is unlocked.', 'scrapelock' ) );
		}
		$c = self::site_config();
		if ( ! isset( $c['hubs'][ $id ] ) ) {
			return new WP_Error( 'scrapelock_hub_unknown', __( 'No such hub.', 'scrapelock' ) );
		}
		$name = (string) $c['hubs'][ $id ]['name'];
		self::log_event( $id, $why, $name );
		unset( $c['hubs'][ $id ] );
		if ( ! self::save_site_config( $c ) ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The change could not be saved.', 'scrapelock' ) );
		}
		$seen = get_option( self::SEEN, array() );
		if ( is_array( $seen ) && isset( $seen[ $id ] ) ) {
			unset( $seen[ $id ] );
			update_option( self::SEEN, $seen, false );
		}
		return true;
	}

	/**
	 * Sets what a hub may do on this site.
	 *
	 * @param string            $id    Hub id.
	 * @param array<string,int> $perms Permission => 0|1.
	 * @param bool              $ips   Include the top IP addresses in the status.
	 * @return true|WP_Error
	 */
	public static function set_permissions( $id, $perms, $ips ) {
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The site is locked with Lockdown: unlock it to change what a hub may do.', 'scrapelock' ) );
		}
		$c = self::site_config();
		if ( ! isset( $c['hubs'][ $id ] ) ) {
			return new WP_Error( 'scrapelock_hub_unknown', __( 'No such hub.', 'scrapelock' ) );
		}
		$before = $c['hubs'][ $id ];
		foreach ( array_keys( self::permissions() ) as $perm ) {
			$c['hubs'][ $id ]['perms'][ $perm ] = empty( $perms[ $perm ] ) ? 0 : 1;
		}
		$c['hubs'][ $id ]['ips'] = $ips ? 1 : 0;
		if ( $before === $c['hubs'][ $id ] ) {
			return true;
		}
		if ( ! self::save_site_config( $c ) ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The change could not be saved.', 'scrapelock' ) );
		}
		$on = array_keys( array_filter( $c['hubs'][ $id ]['perms'] ) );
		if ( $ips ) {
			$on[] = 'ips';
		}
		self::log_event( $id, 'permissions', $on ? implode( ', ', $on ) : 'read-only' );
		return true;
	}

	/**
	 * When each hub last read this site.
	 *
	 * @return array<string, int>
	 */
	public static function seen() {
		$seen = get_option( self::SEEN, array() );
		return is_array( $seen ) ? array_map( 'intval', $seen ) : array();
	}

	/* ---------- Site side: REST ---------- */

	/**
	 * Registers the routes (rest_api_init), only when this site has a hub or a pending code. The autoloaded options
	 * are already in memory: no query for a site that does not use Sites.
	 */
	public static function rest() {
		$all = wp_load_alloptions();
		$c   = isset( $all[ self::SITE ] ) ? maybe_unserialize( $all[ self::SITE ] ) : null;
		if ( ! is_array( $c ) || ( empty( $c['hubs'] ) && ( empty( $c['code_until'] ) || (int) $c['code_until'] <= time() ) ) ) {
			return;
		}
		register_rest_route(
			self::NS,
			'/pair',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_pair' ),
				'permission_callback' => array( __CLASS__, 'rest_pair_allowed' ),
			)
		);
		foreach ( array( 'status', 'action', 'disconnect' ) as $route ) {
			register_rest_route(
				self::NS,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_' . $route ),
					'permission_callback' => array( __CLASS__, 'rest_verify' ),
				)
			);
		}
	}

	/**
	 * Does this request come over HTTPS (or, 3.14.0 review fix, the site's own address is a loopback one: a test
	 * site at http://localhost; the Host header and the client address are no proof of that)? Filter
	 * `pncp_hub_allow_http` for a server behind a proxy that ends HTTPS without telling WordPress.
	 *
	 * @return bool
	 */
	public static function secure_request() {
		if ( is_ssl() ) {
			return true;
		}
		if ( self::is_loopback_host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
			return true;
		}
		/**
		 * Allows the routes of ScrapeLock Sites over plain HTTP (only behind a proxy that ends HTTPS).
		 *
		 * @param bool $allow Whether to allow.
		 */
		return (bool) apply_filters( 'pncp_hub_allow_http', false );
	}

	/**
	 * The error every failed check gets (it does not say which check failed).
	 *
	 * @return WP_Error
	 */
	private static function denied() {
		return new WP_Error( 'scrapelock_hub_denied', __( 'Not authorized.', 'scrapelock' ), array( 'status' => 401 ) );
	}

	/**
	 * Pairing: over HTTPS, and only while a code waits.
	 *
	 * @return true|WP_Error
	 */
	public static function rest_pair_allowed() {
		if ( ! self::secure_request() ) {
			return new WP_Error( 'scrapelock_hub_https', __( 'HTTPS is required.', 'scrapelock' ), array( 'status' => 403 ) );
		}
		return self::code_until() ? true : self::denied();
	}

	/**
	 * Pairing: checks the hub's proof of the code, keeps the hub's public key and answers with this site's, encrypted
	 * with the code's secret. The code works once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rest_pair( $request ) {
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'The site is locked with Lockdown.', 'scrapelock' ), array( 'status' => 423 ) );
		}
		$b = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $b ) ) {
			return self::denied();
		}
		foreach ( array( 'pair', 'hub', 'pub', 'name', 'url', 'nonce', 'proof' ) as $key ) {
			if ( ! isset( $b[ $key ] ) || ! is_string( $b[ $key ] ) ) {
				return self::denied();
			}
		}
		$b['ts'] = isset( $b['ts'] ) && is_int( $b['ts'] ) ? $b['ts'] : 0;
		if ( ! preg_match( '/^[a-f0-9]{16}$/', $b['pair'] ) || ! preg_match( '/^[a-f0-9]{32}$/', $b['hub'] ) || ! preg_match( '/^[a-f0-9]{32}$/', $b['nonce'] ) || ! preg_match( '/^[a-f0-9]{64}$/', $b['proof'] ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( self::unb64( $b['pub'] ) ) || abs( time() - $b['ts'] ) > self::WINDOW ) {
			return self::denied();
		}
		$code = get_option( self::CODE, array() );
		if ( ! is_array( $code ) || ! isset( $code['id'], $code['secret'], $code['until'] ) || ! hash_equals( (string) $code['id'], $b['pair'] ) || (int) $code['until'] <= time() ) {
			return self::denied();
		}
		$secret = self::unseal( $code['secret'] );
		if ( 32 !== strlen( $secret ) || ! hash_equals( hash_hmac( 'sha256', self::pair_text( $b ), $secret ), $b['proof'] ) ) {
			$code['tries'] = ( isset( $code['tries'] ) ? (int) $code['tries'] : 0 ) + 1;
			if ( $code['tries'] >= self::MAX_TRIES ) {
				self::cancel_code();
			} else {
				update_option( self::CODE, $code, false );
			}
			self::log_event( '', 'pair_failed', __( 'Wrong proof of the connection code.', 'scrapelock' ) );
			return self::denied();
		}
		// The code works once: only the request that deletes it goes on (two at once: the second finds nothing).
		if ( ! delete_option( self::CODE ) ) {
			return self::denied();
		}
		$keys                   = self::site_keys();
		$c                      = self::site_config();
		$c['code_until']        = 0;
		$c['hubs'][ $b['hub'] ] = self::normalize_hub(
			array(
				'name'    => mb_substr( sanitize_text_field( $b['name'] ), 0, 100 ),
				'url'     => mb_substr( esc_url_raw( $b['url'] ), 0, 200 ),
				'pub'     => $b['pub'],
				'created' => time(),
			)
		);
		if ( ! self::save_site_config( $c ) ) {
			return new WP_Error( 'scrapelock_hub_save', __( 'The hub could not be saved.', 'scrapelock' ), array( 'status' => 500 ) );
		}
		self::log_event( $b['hub'], 'paired', mb_substr( sanitize_text_field( $b['name'] ), 0, 100 ) . ' ' . mb_substr( esc_url_raw( $b['url'] ), 0, 200 ) );
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$info  = (string) wp_json_encode(
			array(
				'pub'  => $keys['pub'],
				'name' => mb_substr( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), 0, 80 ),
				'home' => home_url( '/' ),
			)
		);
		return array(
			'v'   => 1,
			'n'   => self::b64( $nonce ),
			'box' => self::b64( sodium_crypto_secretbox( $info, $nonce, self::pair_box_key( $secret ) ) ),
		);
	}

	/**
	 * The key of the pairing answer: from the code's secret, which only the hub that holds the code knows.
	 *
	 * @param string $secret Code secret (bytes).
	 * @return string
	 */
	public static function pair_box_key( $secret ) {
		return hash( 'sha256', 'SLHUB1-BOX|' . $secret, true );
	}

	/**
	 * The permission check of the signed routes: HTTPS, a known hub, a valid signature of method, route, body, time
	 * and nonce, the time within ±5 minutes, the nonce not seen before.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function rest_verify( $request ) {
		self::$caller = '';
		if ( ! self::secure_request() ) {
			return new WP_Error( 'scrapelock_hub_https', __( 'HTTPS is required.', 'scrapelock' ), array( 'status' => 403 ) );
		}
		if ( ! self::available() ) {
			return self::denied();
		}
		$hub   = (string) $request->get_header( 'x_scrapelock_hub' );
		$time  = (string) $request->get_header( 'x_scrapelock_time' );
		$nonce = (string) $request->get_header( 'x_scrapelock_nonce' );
		$sig   = self::unb64( (string) $request->get_header( 'x_scrapelock_signature' ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $hub ) || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) || ! ctype_digit( $time ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) ) {
			return self::denied();
		}
		$hubs = self::site_config()['hubs'];
		$pub  = isset( $hubs[ $hub ] ) ? self::unb64( $hubs[ $hub ]['pub'] ) : '';
		if ( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub ) ) {
			return self::denied();
		}
		$text = self::request_text( $request->get_method(), $request->get_route(), $request->get_body(), (int) $time, $nonce, $hub );
		try {
			$ok = sodium_crypto_sign_verify_detached( $sig, $text, $pub );
		} catch ( Throwable $e ) {
			unset( $e );
			$ok = false;
		}
		if ( ! $ok ) {
			return self::denied();
		}
		if ( abs( time() - (int) $time ) > self::WINDOW ) {
			// Signed, so the hub may be told why: its clock (or the site's) is off.
			return new WP_Error( 'scrapelock_hub_time', __( 'The request is too old or its time is wrong: check the clocks of both servers.', 'scrapelock' ), array( 'status' => 401 ) );
		}
		// Each nonce once, for longer than the window. 3.14.0 review fix: claimed atomically (claim_nonce()).
		if ( ! self::claim_nonce( $hub, $nonce ) ) {
			return self::denied();
		}
		self::$caller = $hub;
		return true;
	}

	/**
	 * 3.14.0 review fix: claims a hub's nonce once, atomically: a row of its own in the options table, inserted
	 * without "ON DUPLICATE KEY UPDATE" (add_option() has it, so two requests with the same nonce could both pass), so
	 * the unique key lets only one request in. The rows hold their end time; expired ones are removed here.
	 *
	 * @param string $hub   Hub id.
	 * @param string $nonce Nonce.
	 * @return bool False when the nonce was used before (or the row could not be written).
	 */
	public static function claim_nonce( $hub, $nonce ) {
		global $wpdb;
		$now  = time();
		$name = self::NONCE_PREFIX . substr( hash( 'sha256', $hub . '|' . $nonce ), 0, 32 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own rows: a duplicate is refused by the unique key, as wanted; never cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $wpdb->esc_like( self::NONCE_PREFIX ) . '%', $now ) );
		$quiet = $wpdb->suppress_errors( true );
		$added = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, (string) ( $now + 2 * self::WINDOW + 60 ), 'no' ) );
		$wpdb->suppress_errors( $quiet );
		// phpcs:enable
		return 1 === $added;
	}

	/**
	 * A signed answer: the data as JSON text and this site's signature over it, the request's nonce and route.
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param array<string, mixed> $data    Data.
	 * @return array<string, mixed>
	 */
	private static function signed( $request, $data ) {
		$keys = self::site_keys();
		$json = (string) wp_json_encode( $data );
		return array(
			'v'    => 1,
			'data' => $json,
			'sig'  => self::b64( sodium_crypto_sign_detached( self::response_text( (string) $request->get_header( 'x_scrapelock_nonce' ), $request->get_route(), $json ), $keys['sec'] ) ),
		);
	}

	/**
	 * The status for a hub.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rest_status( $request ) {
		$hub  = self::$caller;
		$hubs = self::site_config()['hubs'];
		if ( ! isset( $hubs[ $hub ] ) ) {
			return self::denied();
		}
		$seen         = self::seen();
		$seen[ $hub ] = time();
		update_option( self::SEEN, $seen, false );
		return self::signed( $request, self::status_data( $hubs[ $hub ] ) );
	}

	/**
	 * What a hub may read: aggregated figures and states, no visitor data unless the site allows its top IPs.
	 *
	 * @param array<string, mixed> $hub The hub's entry.
	 * @return array<string, mixed>
	 */
	public static function status_data( $hub ) {
		$s       = PNCP_Options::stored();
		$monitor = PNCP_Options::monitoring( $s );
		$which   = $monitor ? 'monitor' : 'blocked';
		if ( PNCP_Lockdown::server_unlocked() ) {
			$lockdown = 'off_from_server';
		} elseif ( PNCP_Lockdown::is_locked() ) {
			$lockdown = 'locked';
		} elseif ( PNCP_Lockdown::unlocked_until() ) {
			$lockdown = 'unlocked_for_a_while';
		} else {
			$lockdown = PNCP_Lockdown::configured() ? 'unlocked' : 'not_set_up';
		}
		$attacks = array();
		$total   = 0;
		if ( PNCP_Attacks::ready() ) {
			$summary = PNCP_Attacks::summary( 7 );
			$total   = (int) $summary['total'];
			foreach ( array_slice( (array) $summary['by_category'], 0, 5, true ) as $kind => $hits ) {
				$attacks[ (string) $kind ] = (int) $hits;
			}
		}
		$points = 0;
		$open   = 0;
		foreach ( PNCP_Hardening::points() as $id => $point ) {
			unset( $point );
			++$points;
			if ( 'on' !== PNCP_Hardening::status( $id, false )['state'] ) {
				++$open;
			}
		}
		$updated = PNCP_Ip::lists_updated();
		$needed  = PNCP_Ip::needed_lists();
		$oldest  = null;
		foreach ( $needed as $name ) {
			$time   = isset( $updated[ $name ] ) ? (int) $updated[ $name ] : 0;
			$oldest = null === $oldest ? $time : min( $oldest, $time ); // 3.14.3: 0 (never downloaded) stays the oldest.
		}
		$crowdsec = PNCP_Crowdsec::state();
		$data     = array(
			'v'               => 1,
			'version'         => PNCP_VERSION,
			'name'            => mb_substr( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), 0, 80 ),
			'home'            => home_url( '/' ),
			'time'            => time(),
			'enabled'         => PNCP_Status::is_enabled(),
			'monitor'         => $monitor,
			'preset'          => PNCP_Options::current_profile( $s ),
			'emergency_until' => PNCP_Options::emergency_until(),
			'lockdown'        => $lockdown,
			'blocked_24h'     => PNCP_Log::total( 24, $which ),
			'blocked_7d'      => PNCP_Log::total( 168, $which ),
			'blocked_ips'     => PNCP_Log::count_bans(),
			'attacks_7d'      => $total,
			'attack_kinds'    => (object) $attacks,
			'vulnerable_open' => $open,
			'vulnerable_all'  => $points,
			'lists_updated'   => null === $oldest ? -1 : $oldest,
			'crowdsec'        => array(
				'on'     => PNCP_Crowdsec::enabled( $s ),
				'synced' => (int) $crowdsec['synced'],
				'error'  => mb_substr( (string) $crowdsec['error'], 0, 200 ),
			),
			'warnings'        => self::warnings(),
			'perms'           => (object) $hub['perms'],
			'ips_allowed'     => (bool) $hub['ips'],
		);
		if ( ! empty( $hub['ips'] ) ) {
			$top = array();
			foreach ( array_slice( (array) PNCP_Log::summary_cached( 24, $which )['value']['ips'], 0, 10, true ) as $ip => $n ) {
				$top[ (string) $ip ] = (int) $n;
			}
			$data['top_ips'] = (object) $top;
		}
		return $data;
	}

	/**
	 * The Site Health warnings of ScrapeLock that need no request of their own: label and level.
	 *
	 * @return array<int, array{test: string, status: string, label: string}>
	 */
	private static function warnings() {
		$out = array();
		foreach ( array( 'test_protection', 'test_emergency', 'test_monitor', 'test_ip_lists', 'test_crowdsec', 'test_early', 'test_precheck', 'test_lockdown', 'test_integrity' ) as $test ) {
			try {
				$r = call_user_func( array( 'PNCP_Health', $test ) );
			} catch ( Throwable $e ) {
				unset( $e );
				continue;
			}
			if ( is_array( $r ) && isset( $r['status'] ) && 'good' !== $r['status'] ) {
				$out[] = array(
					'test'   => (string) $r['test'],
					'status' => (string) $r['status'],
					'label'  => wp_strip_all_tags( (string) $r['label'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * A remote action, if this hub has the permission. Every attempt is logged here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rest_action( $request ) {
		$hub  = self::$caller;
		$hubs = self::site_config()['hubs'];
		if ( ! isset( $hubs[ $hub ] ) ) {
			return self::denied();
		}
		$b      = json_decode( (string) $request->get_body(), true );
		$action = is_array( $b ) && isset( $b['action'] ) && is_string( $b['action'] ) ? $b['action'] : '';
		$map    = array(
			'emergency_start' => 'emergency',
			'emergency_stop'  => 'emergency',
			'refresh_lists'   => 'lists',
			'purge_cdn'       => 'purge',
		);
		if ( ! isset( $map[ $action ] ) ) {
			return new WP_Error( 'scrapelock_hub_action', __( 'Unknown action.', 'scrapelock' ), array( 'status' => 400 ) );
		}
		if ( empty( $hubs[ $hub ]['perms'][ $map[ $action ] ] ) ) {
			self::log_event( $hub, 'refused', $action . ': ' . __( 'not allowed for this hub', 'scrapelock' ) );
			return new WP_Error( 'scrapelock_hub_forbidden', __( 'This site does not allow this hub to do that.', 'scrapelock' ), array( 'status' => 403 ) );
		}
		$result = '';
		if ( 'emergency' === $map[ $action ] ) {
			// A setting: frozen while the site is locked, as from wp-admin.
			if ( self::locked() ) {
				self::log_event( $hub, 'refused', $action . ': ' . __( 'the site is locked with Lockdown', 'scrapelock' ) );
				return new WP_Error( 'scrapelock_hub_locked', __( 'The site is locked with Lockdown: no settings change from a hub.', 'scrapelock' ), array( 'status' => 423 ) );
			}
			$hours = 'emergency_start' === $action ? ( is_array( $b ) && isset( $b['hours'] ) ? (int) $b['hours'] : 1 ) : 0;
			if ( 'emergency_start' === $action && ( $hours < 1 || $hours > self::MAX_HOURS ) ) {
				/* translators: %d: hours */
				return new WP_Error( 'scrapelock_hub_hours', sprintf( __( 'Hours must be between 1 and %d.', 'scrapelock' ), self::MAX_HOURS ), array( 'status' => 400 ) );
			}
			PNCP_Options::set_emergency( $hours );
			$result = 'emergency_start' === $action ? sprintf( '%dh', $hours ) : 'stopped';
		} else {
			$hook = 'lists' === $map[ $action ] ? self::CRON_LISTS : self::CRON_PURGE;
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( time(), $hook );
			}
			pncp_spawn_cron();
			$result = 'queued';
		}
		self::log_event( $hub, 'action', $action . ' ' . $result );
		return self::signed(
			$request,
			array(
				'done'            => true,
				'action'          => $action,
				'result'          => $result,
				'emergency_until' => PNCP_Options::emergency_until(),
			)
		);
	}

	/**
	 * The hub disconnects itself: its key is removed here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rest_disconnect( $request ) {
		$r = self::revoke_hub( self::$caller, 'disconnected' );
		if ( is_wp_error( $r ) ) {
			$r->add_data( array( 'status' => 'scrapelock_hub_locked' === $r->get_error_code() ? 423 : 400 ) );
			return $r;
		}
		return self::signed( $request, array( 'done' => true ) );
	}

	/**
	 * A refresh of the lists asked for by a hub (scheduled event).
	 */
	public static function run_refresh_lists() {
		$lists = PNCP_Ip::refresh_lists();
		$text  = array();
		foreach ( $lists as $name => $count ) {
			$text[] = $name . ' ' . (int) $count;
		}
		if ( PNCP_Crowdsec::enabled() ) {
			$r      = PNCP_Crowdsec::sync( true );
			$text[] = 'CrowdSec ' . ( is_wp_error( $r ) ? $r->get_error_message() : 'ok' );
		}
		self::log_event( '', 'done', 'refresh_lists: ' . implode( ', ', $text ) );
	}

	/**
	 * A CDN purge asked for by a hub (scheduled event).
	 */
	public static function run_purge_cdn() {
		$r    = PNCP_Edge::cdn_purge( array(), true );
		$text = array();
		foreach ( $r['rows'] as $name => $row ) {
			$text[] = $name . ' ' . $row['status'];
		}
		self::log_event( '', 'done', 'purge_cdn: ' . ( $text ? implode( ', ', $text ) : __( 'no CDN connected', 'scrapelock' ) ) );
	}

	/* ---------- Hub side ---------- */

	/**
	 * The connected sites.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function sites() {
		$sites = get_option( self::SITES, array() );
		$out   = array();
		foreach ( is_array( $sites ) ? $sites : array() as $id => $site ) {
			if ( is_array( $site ) && preg_match( '/^[a-f0-9]{32}$/', (string) $id ) && isset( $site['url'], $site['sec'], $site['site_pub'] ) ) {
				$out[ (string) $id ] = $site;
			}
		}
		return $out;
	}

	/**
	 * 3.14.3: forgets this request's copy of the sites and their statuses, before a change that follows a slow
	 * request to a site: another request may have stored something meanwhile.
	 */
	private static function forget_cached() {
		$none = wp_cache_get( 'notoptions', 'options' );
		foreach ( array( self::SITES, self::STATUS ) as $option ) {
			wp_cache_delete( $option, 'options' );
			if ( is_array( $none ) && isset( $none[ $option ] ) ) {
				unset( $none[ $option ] );
				wp_cache_set( 'notoptions', $none, 'options' );
			}
		}
	}

	/**
	 * The last status of each site.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function statuses() {
		$status = get_option( self::STATUS, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Reads a connection code.
	 *
	 * @param string $code Code as pasted.
	 * @return array{u: string, h: string, n: string, i: string, s: string, e: int}|WP_Error
	 */
	public static function parse_code( $code ) {
		$code = preg_replace( '/\s+/', '', (string) $code );
		$bad  = new WP_Error( 'scrapelock_hub_code', __( 'This is not a ScrapeLock connection code.', 'scrapelock' ) );
		if ( ! is_string( $code ) || 0 !== strpos( $code, self::PREFIX ) ) {
			return $bad;
		}
		$d = json_decode( self::unb64( substr( $code, strlen( self::PREFIX ) ) ), true );
		if ( ! is_array( $d ) || ! isset( $d['u'], $d['i'], $d['s'], $d['e'] ) || ! is_string( $d['u'] ) || ! is_string( $d['i'] ) || ! preg_match( '/^[a-f0-9]{16}$/', $d['i'] ) || 32 !== strlen( self::unb64( $d['s'] ) ) ) {
			return $bad;
		}
		if ( (int) $d['e'] <= time() ) {
			return new WP_Error( 'scrapelock_hub_expired', __( 'This connection code has expired: make a new one on the site.', 'scrapelock' ) );
		}
		$scheme = strtolower( (string) wp_parse_url( $d['u'], PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $d['u'], PHP_URL_HOST );
		if ( '' === $host || ! ( 'https' === $scheme || ( 'http' === $scheme && self::is_loopback_host( $host ) ) ) ) {
			return new WP_Error( 'scrapelock_hub_https', __( 'The site must use HTTPS.', 'scrapelock' ) );
		}
		return array(
			'u' => esc_url_raw( $d['u'] ),
			'h' => isset( $d['h'] ) && is_string( $d['h'] ) ? esc_url_raw( $d['h'] ) : '',
			'n' => isset( $d['n'] ) && is_string( $d['n'] ) ? mb_substr( sanitize_text_field( $d['n'] ), 0, 80 ) : '',
			'i' => $d['i'],
			's' => $d['s'],
			'e' => (int) $d['e'],
		);
	}

	/**
	 * The address of a route on a site, from its REST base (with or without pretty permalinks).
	 *
	 * @param string $base  rest_url() of the site.
	 * @param string $route Route without the leading slash.
	 * @return string
	 */
	public static function route_url( $base, $route ) {
		if ( false !== strpos( $base, 'rest_route=' ) ) {
			return rtrim( $base, '/' ) . '/' . $route;
		}
		return trailingslashit( $base ) . $route;
	}

	/**
	 * A POST to a site: no redirects, a timeout, and for a public address WordPress's safe request (no private
	 * networks unless the site allows them with http_request_host_is_external).
	 *
	 * @param string               $url     Address.
	 * @param string               $body    Body.
	 * @param array<string,string> $headers Headers.
	 * @param int                  $timeout Seconds.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function post( $url, $body, $headers, $timeout ) {
		$args = array(
			'timeout'     => max( 1, (int) $timeout ),
			'redirection' => 0,
			'user-agent'  => 'ScrapeLock-Hub/' . PNCP_VERSION,
			'headers'     => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
			'body'        => $body,
		);
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$r    = self::is_loopback_host( $host ) ? wp_remote_post( $url, $args ) : wp_safe_remote_post( $url, $args );
		return $r;
	}

	/**
	 * An error message of a site's answer (its JSON "message", plain text), or the HTTP status.
	 *
	 * @param array<string, mixed> $r Response.
	 * @return WP_Error
	 */
	private static function answer_error( $r ) {
		$code = (int) wp_remote_retrieve_response_code( $r );
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$msg  = is_array( $json ) && isset( $json['message'] ) && is_string( $json['message'] ) ? mb_substr( wp_strip_all_tags( $json['message'] ), 0, 200 ) : '';
		$what = is_array( $json ) && isset( $json['code'] ) && is_string( $json['code'] ) ? sanitize_key( $json['code'] ) : 'scrapelock_hub_http';
		/* translators: %d: HTTP status code */
		return new WP_Error( $what, '' !== $msg ? $msg : sprintf( __( 'The site answered with HTTP %d.', 'scrapelock' ), $code ), array( 'status' => $code ) );
	}

	/**
	 * Connects this hub to a site with its connection code.
	 *
	 * @param string $code Code.
	 * @return string|WP_Error The new site's id.
	 */
	public static function connect( $code ) {
		if ( ! self::available() ) {
			return new WP_Error( 'scrapelock_hub_crypto', __( 'This server\'s PHP has no cryptographic functions (sodium), so sites cannot be connected.', 'scrapelock' ) );
		}
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'This site is locked with Lockdown: unlock it to connect sites.', 'scrapelock' ) );
		}
		$d = self::parse_code( $code );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		foreach ( self::sites() as $site ) {
			if ( (string) $site['url'] === $d['u'] ) {
				return new WP_Error( 'scrapelock_hub_duplicate', __( 'This site is already connected. Disconnect it first to connect it again.', 'scrapelock' ) );
			}
		}
		$secret        = self::unb64( $d['s'] );
		$id            = bin2hex( random_bytes( 16 ) );
		$pair          = sodium_crypto_sign_keypair();
		$body          = array(
			'v'     => 1,
			'pair'  => $d['i'],
			'hub'   => $id,
			'pub'   => self::b64( sodium_crypto_sign_publickey( $pair ) ),
			'name'  => mb_substr( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), 0, 80 ),
			'url'   => home_url( '/' ),
			'ts'    => time(),
			'nonce' => bin2hex( random_bytes( 16 ) ),
		);
		$body['proof'] = hash_hmac( 'sha256', self::pair_text( $body ), $secret );
		$r             = self::post( self::route_url( $d['u'], self::NS . '/pair' ), (string) wp_json_encode( $body ), array(), 15 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return self::answer_error( $r );
		}
		$a     = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$nonce = is_array( $a ) && isset( $a['n'] ) ? self::unb64( $a['n'] ) : '';
		$box   = is_array( $a ) && isset( $a['box'] ) ? self::unb64( $a['box'] ) : '';
		$info  = false;
		if ( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES === strlen( $nonce ) && '' !== $box ) {
			try {
				$info = sodium_crypto_secretbox_open( $box, $nonce, self::pair_box_key( $secret ) );
			} catch ( Throwable $e ) {
				unset( $e );
				$info = false;
			}
		}
		$info = false === $info ? null : json_decode( $info, true );
		if ( ! is_array( $info ) || ! isset( $info['pub'] ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( self::unb64( $info['pub'] ) ) ) {
			return new WP_Error( 'scrapelock_hub_answer', __( 'The site\'s answer could not be read: it was not made with this code.', 'scrapelock' ) );
		}
		self::forget_cached();
		$sites        = self::sites();
		$sites[ $id ] = array(
			'url'      => $d['u'],
			'home'     => isset( $info['home'] ) && is_string( $info['home'] ) ? esc_url_raw( $info['home'] ) : $d['h'],
			'name'     => isset( $info['name'] ) && is_string( $info['name'] ) ? mb_substr( sanitize_text_field( $info['name'] ), 0, 80 ) : $d['n'],
			'sec'      => self::seal( sodium_crypto_sign_secretkey( $pair ) ),
			'site_pub' => (string) $info['pub'],
			'added'    => time(),
		);
		update_option( self::SITES, $sites, false );
		if ( ! isset( self::sites()[ $id ] ) ) {
			return new WP_Error( 'scrapelock_hub_save', __( 'The site could not be saved here.', 'scrapelock' ) );
		}
		self::ensure_cron();
		self::refresh_site( $id );
		return $id;
	}

	/**
	 * Keeps the 15-minute refresh scheduled while there are sites, and removes it when there are none.
	 */
	public static function ensure_cron() {
		if ( ! self::sites() ) {
			wp_unschedule_hook( self::CRON );
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes.
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, self::INTERVAL, self::CRON );
		}
	}

	/**
	 * A signed request to a site, and its signed answer checked.
	 *
	 * @param string               $id      Site id.
	 * @param string               $route   Route (status, action, disconnect).
	 * @param array<string, mixed> $payload Body.
	 * @param int                  $timeout Seconds.
	 * @return array<string, mixed>|WP_Error The answer's data.
	 */
	public static function call( $id, $route, $payload, $timeout = 8 ) {
		$sites = self::sites();
		if ( ! isset( $sites[ $id ] ) ) {
			return new WP_Error( 'scrapelock_hub_unknown', __( 'No such site.', 'scrapelock' ) );
		}
		$site = $sites[ $id ];
		$sec  = self::unseal( $site['sec'] );
		$pub  = self::unb64( (string) $site['site_pub'] );
		if ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $sec ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub ) ) {
			return new WP_Error( 'scrapelock_hub_key', __( 'The key for this site cannot be read (the keys in wp-config.php changed?): disconnect it and connect it again.', 'scrapelock' ) );
		}
		$path  = '/' . self::NS . '/' . $route;
		$body  = (string) wp_json_encode( $payload );
		$time  = time();
		$nonce = bin2hex( random_bytes( 16 ) );
		$sig   = sodium_crypto_sign_detached( self::request_text( 'POST', $path, $body, $time, $nonce, $id ), $sec );
		$r     = self::post(
			self::route_url( (string) $site['url'], self::NS . '/' . $route ),
			$body,
			array(
				'X-ScrapeLock-Hub'       => $id,
				'X-ScrapeLock-Time'      => (string) $time,
				'X-ScrapeLock-Nonce'     => $nonce,
				'X-ScrapeLock-Signature' => self::b64( $sig ),
			),
			$timeout
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return self::answer_error( $r );
		}
		$a    = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$data = is_array( $a ) && isset( $a['data'] ) && is_string( $a['data'] ) ? $a['data'] : '';
		$rsig = is_array( $a ) && isset( $a['sig'] ) ? self::unb64( $a['sig'] ) : '';
		$ok   = false;
		if ( SODIUM_CRYPTO_SIGN_BYTES === strlen( $rsig ) ) {
			try {
				$ok = sodium_crypto_sign_verify_detached( $rsig, self::response_text( $nonce, $path, $data ), $pub );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		$out = $ok ? json_decode( $data, true ) : null;
		if ( ! is_array( $out ) ) {
			return new WP_Error( 'scrapelock_hub_signature', __( 'The answer was not signed by this site.', 'scrapelock' ) );
		}
		return $out;
	}

	/**
	 * Reads a site's status now and keeps it.
	 *
	 * @param string $id      Site id.
	 * @param int    $timeout Seconds.
	 * @return array<string, mixed> The stored entry (tried, seen, error, data).
	 */
	public static function refresh_site( $id, $timeout = 8 ) {
		$r = self::call( $id, 'status', array( 'v' => 1 ), $timeout );
		self::forget_cached();
		$status = self::statuses();
		$old    = isset( $status[ $id ] ) && is_array( $status[ $id ] ) ? $status[ $id ] : array();
		$entry  = array(
			'tried' => time(),
			'seen'  => is_wp_error( $r ) ? ( isset( $old['seen'] ) ? (int) $old['seen'] : 0 ) : time(),
			'error' => is_wp_error( $r ) ? mb_substr( wp_strip_all_tags( $r->get_error_message() ), 0, 300 ) : '',
			'data'  => is_wp_error( $r ) ? ( isset( $old['data'] ) && is_array( $old['data'] ) ? $old['data'] : array() ) : self::clean_status( $r ),
		);
		if ( isset( self::sites()[ $id ] ) ) {
			$status[ $id ] = $entry;
		}
		update_option( self::STATUS, array_intersect_key( $status, self::sites() ), false );
		return $entry;
	}

	/**
	 * Keeps only the known fields of a site's status, with their types (what a site sends is not trusted as HTML).
	 *
	 * @param array<string, mixed> $d Data.
	 * @return array<string, mixed>
	 */
	public static function clean_status( $d ) {
		$text  = static function ( $key, $max = 200 ) use ( $d ) {
			return isset( $d[ $key ] ) && is_scalar( $d[ $key ] ) ? mb_substr( wp_strip_all_tags( (string) $d[ $key ] ), 0, $max ) : '';
		};
		$int   = static function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) && is_numeric( $d[ $key ] ) ? (int) $d[ $key ] : 0;
		};
		$map   = static function ( $value, $max ) {
			$out = array();
			foreach ( is_array( $value ) ? array_slice( $value, 0, $max, true ) : array() as $k => $v ) {
				$out[ mb_substr( wp_strip_all_tags( (string) $k ), 0, 64 ) ] = (int) $v;
			}
			return $out;
		};
		$warn  = array();
		$items = isset( $d['warnings'] ) && is_array( $d['warnings'] ) ? array_slice( $d['warnings'], 0, 20 ) : array();
		foreach ( $items as $w ) {
			if ( is_array( $w ) && isset( $w['label'] ) ) {
				$warn[] = array(
					'test'   => isset( $w['test'] ) && is_string( $w['test'] ) ? sanitize_key( $w['test'] ) : '',
					'status' => isset( $w['status'] ) && 'critical' === $w['status'] ? 'critical' : 'recommended',
					'label'  => mb_substr( wp_strip_all_tags( (string) $w['label'] ), 0, 200 ),
				);
			}
		}
		$perms = array();
		foreach ( array_keys( self::permissions() ) as $perm ) {
			$perms[ $perm ] = ! empty( $d['perms'][ $perm ] );
		}
		$cs  = isset( $d['crowdsec'] ) && is_array( $d['crowdsec'] ) ? $d['crowdsec'] : array();
		$out = array(
			'version'         => $text( 'version', 20 ),
			'name'            => $text( 'name', 80 ),
			'time'            => $int( 'time' ),
			'enabled'         => ! empty( $d['enabled'] ),
			'monitor'         => ! empty( $d['monitor'] ),
			'preset'          => sanitize_key( $text( 'preset', 40 ) ),
			'emergency_until' => $int( 'emergency_until' ),
			'lockdown'        => sanitize_key( $text( 'lockdown', 40 ) ),
			'blocked_24h'     => $int( 'blocked_24h' ),
			'blocked_7d'      => $int( 'blocked_7d' ),
			'blocked_ips'     => $int( 'blocked_ips' ),
			'attacks_7d'      => $int( 'attacks_7d' ),
			'attack_kinds'    => $map( isset( $d['attack_kinds'] ) ? $d['attack_kinds'] : array(), 5 ),
			'vulnerable_open' => $int( 'vulnerable_open' ),
			'vulnerable_all'  => $int( 'vulnerable_all' ),
			'lists_updated'   => $int( 'lists_updated' ),
			'crowdsec'        => array(
				'on'     => ! empty( $cs['on'] ),
				'synced' => isset( $cs['synced'] ) ? (int) $cs['synced'] : 0,
				'error'  => isset( $cs['error'] ) && is_scalar( $cs['error'] ) ? mb_substr( wp_strip_all_tags( (string) $cs['error'] ), 0, 200 ) : '',
			),
			'warnings'        => $warn,
			'perms'           => $perms,
			'ips_allowed'     => ! empty( $d['ips_allowed'] ),
		);
		if ( isset( $d['top_ips'] ) && is_array( $d['top_ips'] ) ) {
			$ips = array();
			foreach ( $map( $d['top_ips'], 10 ) as $ip => $n ) {
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) || PNCP_Ip::valid_range( $ip ) ) {
					$ips[ $ip ] = $n;
				}
			}
			$out['top_ips'] = $ips;
		}
		return $out;
	}

	/**
	 * Refreshes the sites, the longest unchecked first, within a time budget: a slow site waits for its own timeout
	 * only, and the sites left over are first the next time.
	 *
	 * @param int $budget Seconds for all of them.
	 * @return array{done: int, failed: int, left: int}
	 */
	public static function refresh_all( $budget = 40 ) {
		$start  = microtime( true );
		$status = self::statuses();
		$ids    = array_keys( self::sites() );
		usort(
			$ids,
			static function ( $a, $b ) use ( $status ) {
				$ta = isset( $status[ $a ]['tried'] ) ? (int) $status[ $a ]['tried'] : 0;
				$tb = isset( $status[ $b ]['tried'] ) ? (int) $status[ $b ]['tried'] : 0;
				return $ta <=> $tb;
			}
		);
		$out = array(
			'done'   => 0,
			'failed' => 0,
			'left'   => 0,
		);
		foreach ( $ids as $id ) {
			$left = (int) floor( $budget - ( microtime( true ) - $start ) );
			if ( $left < 2 ) {
				++$out['left'];
				continue;
			}
			$entry = self::refresh_site( $id, min( 8, $left ) );
			if ( '' === $entry['error'] ) {
				++$out['done'];
			} else {
				++$out['failed'];
			}
		}
		return $out;
	}

	/**
	 * The 15-minute refresh.
	 */
	public static function cron() {
		if ( ! self::sites() ) {
			wp_unschedule_hook( self::CRON );
			return;
		}
		self::refresh_all( 40 );
	}

	/**
	 * Disconnects a site: asks it to remove this hub's key (best effort), then forgets it here.
	 *
	 * @param string $id Site id.
	 * @return true|WP_Error WP_Error when the site could not be told (it is forgotten here anyway).
	 */
	public static function disconnect( $id ) {
		$sites = self::sites();
		if ( ! isset( $sites[ $id ] ) ) {
			return new WP_Error( 'scrapelock_hub_unknown', __( 'No such site.', 'scrapelock' ) );
		}
		if ( self::locked() ) {
			return new WP_Error( 'scrapelock_hub_locked', __( 'This site is locked with Lockdown: unlock it to disconnect sites.', 'scrapelock' ) );
		}
		$r = self::call( $id, 'disconnect', array( 'v' => 1 ), 5 );
		self::forget_cached();
		$sites = self::sites();
		unset( $sites[ $id ] );
		update_option( self::SITES, $sites, false );
		$status = self::statuses();
		unset( $status[ $id ] );
		update_option( self::STATUS, $status, false );
		self::ensure_cron();
		return is_wp_error( $r ) ? $r : true;
	}

	/**
	 * Asks a site to do something (it must have given this hub the permission).
	 *
	 * @param string $id     Site id.
	 * @param string $action emergency_start | emergency_stop | refresh_lists | purge_cdn.
	 * @param int    $hours  For emergency_start.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function remote_action( $id, $action, $hours = 1 ) {
		$payload = array( 'action' => (string) $action );
		if ( 'emergency_start' === $action ) {
			$payload['hours'] = (int) $hours;
		}
		$r = self::call( $id, 'action', $payload, 15 );
		if ( ! is_wp_error( $r ) ) {
			self::refresh_site( $id );
		}
		return $r;
	}

	/**
	 * Finds a site by id, address or host.
	 *
	 * @param string $which Id, address or host.
	 * @return string Id, '' when none or several match.
	 */
	public static function find_site( $which ) {
		$which = trim( (string) $which );
		$sites = self::sites();
		if ( isset( $sites[ $which ] ) ) {
			return $which;
		}
		$found = array();
		foreach ( $sites as $id => $site ) {
			$host = (string) wp_parse_url( (string) $site['home'], PHP_URL_HOST );
			if ( '' !== $which && ( untrailingslashit( (string) $site['home'] ) === untrailingslashit( $which ) || $host === $which || 0 === strpos( $id, $which ) ) ) {
				$found[] = $id;
			}
		}
		return 1 === count( $found ) ? $found[0] : '';
	}

	/**
	 * How a site looks from the hub: ok, warn, bad (or unknown before the first answer), and what is wrong.
	 *
	 * @param array<string, mixed> $entry Stored status.
	 * @return array{level: string, problems: string[]}
	 */
	public static function assess( $entry ) {
		$problems = array();
		$level    = 'ok';
		$raise    = static function ( $to ) use ( &$level ) {
			$order = array(
				'ok'   => 0,
				'warn' => 1,
				'bad'  => 2,
			);
			if ( $order[ $to ] > $order[ $level ] ) {
				$level = $to;
			}
		};
		if ( empty( $entry['data'] ) ) {
			$problems[] = ! empty( $entry['error'] ) ? (string) $entry['error'] : __( 'Not read yet.', 'scrapelock' );
			return array(
				'level'    => ! empty( $entry['error'] ) ? 'bad' : 'unknown',
				'problems' => $problems,
			);
		}
		$d = $entry['data'];
		if ( ! empty( $entry['error'] ) ) {
			/* translators: %s: error message */
			$problems[] = sprintf( __( 'Last refresh failed: %s', 'scrapelock' ), (string) $entry['error'] );
			$raise( (int) $entry['seen'] < time() - HOUR_IN_SECONDS ? 'bad' : 'warn' );
		}
		if ( empty( $d['enabled'] ) ) {
			$problems[] = __( 'Protection is off.', 'scrapelock' );
			$raise( 'bad' );
		} elseif ( ! empty( $d['monitor'] ) ) {
			$problems[] = __( '“Monitor only”: nothing is blocked.', 'scrapelock' );
			$raise( 'warn' );
		}
		if ( (int) $d['emergency_until'] > time() ) {
			/* translators: %s: time left */
			$problems[] = sprintf( __( 'Emergency Mode for another %s.', 'scrapelock' ), human_time_diff( time(), (int) $d['emergency_until'] ) );
			$raise( 'warn' );
		}
		if ( 'off_from_server' === $d['lockdown'] ) {
			$problems[] = __( 'Lockdown is off from the server (SCRAPELOCK_UNLOCK).', 'scrapelock' );
			$raise( 'bad' );
		}
		foreach ( (array) $d['warnings'] as $w ) {
			// Protection, "Monitor only" and Emergency Mode are already said above, in fewer words.
			if ( in_array( (string) $w['test'], array( 'scrapelock_protection', 'scrapelock_monitor', 'scrapelock_emergency' ), true ) ) {
				continue;
			}
			$problems[] = (string) $w['label'];
			$raise( 'critical' === $w['status'] ? 'bad' : 'warn' );
		}
		if ( '' !== (string) $d['version'] && version_compare( (string) $d['version'], PNCP_VERSION, '<' ) ) {
			/* translators: %s: version number */
			$problems[] = sprintf( __( 'Older ScrapeLock version (%s).', 'scrapelock' ), (string) $d['version'] );
			$raise( 'warn' );
		}
		return array(
			'level'    => $level,
			'problems' => array_values( array_unique( $problems ) ),
		);
	}

	/**
	 * The totals across sites.
	 *
	 * @return array<string, int>
	 */
	public static function totals() {
		$status = self::statuses();
		$out    = array(
			'sites'       => 0,
			'ok'          => 0,
			'warn'        => 0,
			'bad'         => 0,
			'unknown'     => 0,
			'blocked_24h' => 0,
			'blocked_7d'  => 0,
			'attacks_7d'  => 0,
			'emergency'   => 0,
		);
		foreach ( array_keys( self::sites() ) as $id ) {
			$entry = isset( $status[ $id ] ) && is_array( $status[ $id ] ) ? $status[ $id ] : array();
			++$out['sites'];
			++$out[ self::assess( $entry )['level'] ];
			if ( ! empty( $entry['data'] ) ) {
				$out['blocked_24h'] += (int) $entry['data']['blocked_24h'];
				$out['blocked_7d']  += (int) $entry['data']['blocked_7d'];
				$out['attacks_7d']  += (int) $entry['data']['attacks_7d'];
				$out['emergency']   += (int) $entry['data']['emergency_until'] > time() ? 1 : 0;
			}
		}
		return $out;
	}
}
