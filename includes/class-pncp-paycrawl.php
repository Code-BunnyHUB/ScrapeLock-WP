<?php
/**
 * 3.14.0: Pay per crawl (HTTP 402). Instead of only blocking AI crawlers, the owner can answer the crawlers of a
 * group with "402 Payment Required" and machine-readable licensing terms (price per page, currency, terms address,
 * contact), and let through the crawlers that send an access token the owner issued.
 *
 * What it is not: ScrapeLock never takes, holds or checks payments. Today few AI crawlers pay at all; those that
 * do pay through intermediaries (Cloudflare Pay per crawl, TollBit, x402 facilitators), which sit in front of the
 * site and settle with the crawler themselves. The 402 here tells a crawler that the content is licensed and how to
 * get a licence; a licensee gets a token from the owner (issued by hand, in wp-admin or with WP-CLI) and sends it in
 * "Authorization: Bearer <token>" or "ScrapeLock-Crawler-Token: <token>".
 *
 * Off by default. Each AI crawler group (training, AI search, assistants acting for a user) is "block" (as before:
 * the bot list decides), "402" or "allow". A group answered with 402 or allowed is left out of the bot list
 * (PNCP_Options::blocked_agents()), so the early check, the server rules and the CDN rules no longer refuse it with
 * 403 before WordPress (or the pre-cache check) can answer. Out of scope (REST API, GraphQL, sitemaps, feeds and
 * static files unless turned on, signed-in users) such a crawler still gets the 403 of the bot list, as before.
 * Browsers, search engines, verified services and "always allowed" entries never get a 402: only the User-Agents of
 * the groups below do, and only after every earlier check (blocked IPs, bans, fake bots) had its say.
 *
 * Tokens are stored as SHA-256 hashes (random 160-bit tokens: a salt adds nothing, and the pre-cache check, which
 * runs before WordPress, must be able to check them), never in plain form; each check uses hash_equals().
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pay per crawl.
 */
final class PNCP_Paycrawl {

	/**
	 * The settings (autoloaded: blocked_agents() reads them on every request). No secret in them.
	 */
	const OPTION = 'pncp_paycrawl';

	/**
	 * The access tokens' hashes (not autoloaded: read only when a crawler of a 402 group sends a token).
	 */
	const TOKENS = 'pncp_paycrawl_tokens';

	/**
	 * The log reason of a 402 (PNCP_Log::reasons()).
	 */
	const REASON = 'paycrawl';

	/**
	 * The admin-post action of the settings and token forms.
	 */
	const ACTION = 'pncp_paycrawl';

	/**
	 * Most tokens kept at once.
	 */
	const MAX_TOKENS = 100;

	/**
	 * Prefix of the tokens ScrapeLock issues.
	 */
	const TOKEN_PREFIX = 'slpc_';

	/**
	 * Response header names, all in one place.
	 *
	 * - price: "crawler-price: USD 0.01" as Cloudflare documents it for its Pay per crawl (402 responses). Taken from
	 *   Cloudflare's published documentation as summarised by a web search in December 2026; developers.cloudflare.com
	 *   itself could not be reached from the build environment, so the exact name and value format are UNVERIFIED
	 *   here. Cloudflare's crawlers answer it with "crawler-exact-price" / "crawler-max-price" through Cloudflare
	 *   only: ScrapeLock does not read those (it charges nothing).
	 * - link: RFC 8288 Link header with rel="license" (RFC 4946), the terms address.
	 * - token: the ScrapeLock-specific request header a licensed crawler may send its token in (Authorization:
	 *   Bearer is read too; some servers do not pass Authorization to PHP).
	 */
	const HEADERS = array(
		'price' => 'crawler-price',
		'link'  => 'Link',
		'token' => 'ScrapeLock-Crawler-Token',
	);

	/**
	 * The settings of this request (null = not read yet).
	 *
	 * @var array<string, mixed>|null
	 */
	private static $settings = null;

	/**
	 * Hooks. Nothing here runs a query or reads a file on a visitor's request.
	 */
	public static function init() {
		add_filter( 'pncp_robots_ai_agents', array( __CLASS__, 'robots_agents' ) );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_hint' ), 100, 2 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_response' ), 99 );
		add_filter( 'pncp_precheck_config', array( __CLASS__, 'precheck_config' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . self::OPTION, array( __CLASS__, 'changed' ) );
			add_action( $hook . self::TOKENS, array( __CLASS__, 'changed' ) );
		}
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( 'PNCP_Paycrawl_Admin', 'handle' ) );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'plugins_loaded', array( 'PNCP_Paycrawl_Cli', 'register' ) );
		}
	}

	/* ---------- Settings ---------- */

	/**
	 * The defaults: off, every group "block" (the bot list decides, as before).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'enabled'   => 0,
			'modes'     => array_fill_keys( array_keys( self::groups() ), 'block' ),
			'price'     => '',
			'currency'  => 'USD',
			'terms_url' => '',
			'contact'   => '',
			'feeds'     => 0,
			'rest'      => 0,
		);
	}

	/**
	 * The settings in effect (stored over the defaults).
	 *
	 * @return array<string, mixed>
	 */
	public static function settings() {
		if ( null === self::$settings ) {
			$stored         = get_option( self::OPTION, array() );
			self::$settings = self::sanitize( is_array( $stored ) ? $stored : array() );
		}
		return self::$settings;
	}

	/**
	 * Forgets the settings of this request (after a change).
	 */
	public static function flush() {
		self::$settings = null;
	}

	/**
	 * Cleans settings (from the form, WP-CLI or the database).
	 *
	 * @param array<string, mixed> $in Values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $in ) {
		$out   = self::defaults();
		$modes = isset( $in['modes'] ) && is_array( $in['modes'] ) ? $in['modes'] : array();
		foreach ( array_keys( $out['modes'] ) as $group ) {
			$mode                   = isset( $modes[ $group ] ) && is_scalar( $modes[ $group ] ) ? (string) $modes[ $group ] : 'block';
			$out['modes'][ $group ] = in_array( $mode, array( 'block', 'pay', 'allow' ), true ) ? $mode : 'block';
		}
		$out['enabled']   = empty( $in['enabled'] ) ? 0 : 1;
		$out['feeds']     = empty( $in['feeds'] ) ? 0 : 1;
		$out['rest']      = empty( $in['rest'] ) ? 0 : 1;
		$price            = isset( $in['price'] ) && is_scalar( $in['price'] ) ? str_replace( ',', '.', trim( (string) $in['price'] ) ) : '';
		$out['price']     = preg_match( '/^\d{1,6}(?:\.\d{1,4})?$/', $price ) ? $price : '';
		$currency         = isset( $in['currency'] ) && is_scalar( $in['currency'] ) ? strtoupper( trim( (string) $in['currency'] ) ) : '';
		$out['currency']  = preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : 'USD';
		$url              = isset( $in['terms_url'] ) && is_scalar( $in['terms_url'] ) ? esc_url_raw( trim( (string) $in['terms_url'] ), array( 'https', 'http' ) ) : '';
		$out['terms_url'] = preg_match( '#^https?://[^\s<>"]+$#i', $url ) ? mb_substr( $url, 0, 500 ) : '';
		$email            = isset( $in['contact'] ) && is_scalar( $in['contact'] ) ? sanitize_email( (string) $in['contact'] ) : '';
		$out['contact']   = is_email( $email ) ? $email : '';
		return $out;
	}

	/**
	 * Saves settings.
	 *
	 * @param array<string, mixed> $in Values.
	 */
	public static function save( $in ) {
		$clean = self::sanitize( $in );
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $clean, '', true );
		} else {
			update_option( self::OPTION, $clean, true );
		}
		self::flush();
	}

	/**
	 * On upgrade (pncp_upgrade()): the settings exist, off, so a visitor's request never asks the database for a
	 * missing option.
	 */
	public static function install() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', true );
		}
	}

	/**
	 * The AI crawler groups: key => User-Agent needles. Needles are exact names as the bot list uses them
	 * (case-insensitive, part of the User-Agent). Names used only in robots.txt (Google-Extended,
	 * Applebot-Extended) are not here: such a crawler is Googlebot / Applebot itself, verified as a search engine.
	 * No translated text here: it is read on visitors' requests. Filter `pncp_paycrawl_groups`.
	 *
	 * @return array<string, string[]>
	 */
	public static function groups() {
		$groups   = array(
			'training' => array( 'GPTBot', 'ClaudeBot', 'anthropic-ai', 'CCBot', 'Bytespider', 'Google-CloudVertexBot', 'CloudVertexBot', 'meta-externalagent', 'FacebookBot', 'Amazonbot', 'cohere-ai', 'cohere-training-data-crawler', 'AI2Bot', 'Ai2Bot-Dolma', 'Diffbot', 'PanguBot', 'Timpibot', 'omgili', 'Webzio-Extended', 'img2dataset', 'ImagesiftBot', 'TikTokSpider', 'DeepSeekBot', 'QwenBot', 'DoubaoBot', 'ERNIEBot', 'KimiBot', 'MoonshotBot', 'MistralAI-Training', 'YandexAdditional', 'LAIONDownloader', 'laion-huggingface-processor' ),
			'search'   => array( 'OAI-SearchBot', 'Claude-SearchBot', 'PerplexityBot', 'DuckAssistBot', 'YouBot', 'AddSearchBot', 'Amzn-SearchBot', 'AzureAI-SearchBot', 'ExaSearchBot', 'GrokBot', 'Kimi-SearchBot', 'meta-webindexer', 'PhindBot', 'MistralAI-Index', 'Querit-SearchBot', 'LinkupBot', 'iAskBot', 'ProRataInc' ),
			'agents'   => array( 'ChatGPT-User', 'Claude-User', 'Perplexity-User', 'MistralAI-User', 'meta-externalfetcher', 'Amzn-User', 'Kimi-User', 'ExaUser', 'Manus-User' ),
		);
		$filtered = apply_filters( 'pncp_paycrawl_groups', $groups );
		return is_array( $filtered ) ? $filtered : $groups;
	}

	/**
	 * The names of the groups, for people (wp-admin only).
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'training' => __( 'AI training crawlers and data providers', 'scrapelock' ),
			'search'   => __( 'AI search crawlers and answer engines', 'scrapelock' ),
			'agents'   => __( 'AI assistants fetching a page for a user', 'scrapelock' ),
		);
	}

	/**
	 * The group, answered with 402 or allowed, whose needles the User-Agent contains ('' = none, also while the
	 * feature is off: then nothing more is read).
	 *
	 * @param string $ua User-Agent.
	 * @return string
	 */
	public static function group_of( $ua ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || '' === trim( (string) $ua ) ) {
			return '';
		}
		foreach ( self::groups() as $key => $needles ) {
			if ( 'block' !== self::mode( (string) $key ) && PNCP_Bots::ua_in_list( $ua, (array) $needles ) ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * The mode of a group: block | pay | allow ("block" while the feature is off).
	 *
	 * @param string $group Group key.
	 * @return string
	 */
	public static function mode( $group ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || ! isset( $s['modes'][ $group ] ) ) {
			return 'block';
		}
		return (string) $s['modes'][ $group ];
	}

	/**
	 * The needles of the groups in a mode, as written in groups().
	 *
	 * @param string $mode pay | allow.
	 * @return string[]
	 */
	public static function agents_in( $mode ) {
		$out = array();
		$s   = self::settings();
		if ( empty( $s['enabled'] ) ) {
			return $out;
		}
		foreach ( self::groups() as $key => $needles ) {
			if ( self::mode( (string) $key ) === $mode ) {
				$out = array_merge( $out, (array) $needles );
			}
		}
		return $out;
	}

	/**
	 * The bot list entries this feature handles (groups answered with 402 or allowed), lowercase => true: left out
	 * of PNCP_Options::blocked_agents(). Empty while the feature is off.
	 *
	 * @return array<string, bool>
	 */
	public static function handled_agents() {
		$out = array();
		foreach ( array_merge( self::agents_in( 'pay' ), self::agents_in( 'allow' ) ) as $agent ) {
			$out[ strtolower( trim( (string) $agent ) ) ] = true;
		}
		return $out;
	}

	/**
	 * Part of the key of blocked_agents()'s memo: the modes in effect.
	 *
	 * @return string
	 */
	public static function memo() {
		$s = self::settings();
		return empty( $s['enabled'] ) ? '' : '|pc:' . implode( ',', (array) $s['modes'] );
	}

	/* ---------- The decision (PNCP_Bots::check()) ---------- */

	/**
	 * What to do with a request that no earlier check refused or let through.
	 *
	 * @param string               $ua      User-Agent.
	 * @param string               $ip      IP.
	 * @param array<string, mixed> $s       ScrapeLock's settings.
	 * @param string               $context page | search | rest | graphql | sitemap.
	 * @param bool                 $file    A static file or a site metadata file (/.well-known/…, favicon).
	 * @param bool                 $feed    A feed.
	 * @param bool                 $dry     An explained request ("Check a request", wp scrapelock check).
	 * @return string '' (not this feature's) | pay | token | allow | block (out of scope: the bot list's 403) | fake.
	 */
	public static function decide( $ua, $ip, $s, $context, $file, $feed, $dry = false ) {
		$group = self::group_of( $ua );
		if ( '' === $group ) {
			return '';
		}
		// A crawler that names a bot with an official address list, from outside it: fake, as before.
		if ( 'fake' === self::verify( $ua, $ip, $s ) ) {
			return 'fake';
		}
		return self::decide_group( $group, $context, $file, $feed, $dry );
	}

	/**
	 * 3.14.0 review fix: the decision for a group already known (a User-Agent of the group, or a signed agent whose
	 * signature verified, PNCP_Webbotauth::policy_verdict()).
	 *
	 * @param string $group   Group key.
	 * @param string $context page | search | rest | graphql | sitemap.
	 * @param bool   $file    A static file or a site metadata file.
	 * @param bool   $feed    A feed.
	 * @param bool   $dry     An explained request.
	 * @return string pay | token | allow | block (out of scope, or the group is not answered with 402).
	 */
	public static function decide_group( $group, $context, $file, $feed, $dry = false ) {
		$mode = self::mode( (string) $group );
		if ( 'allow' === $mode ) {
			return 'allow';
		}
		$p = self::settings();
		if ( 'pay' !== $mode || $file || ( ! $dry && is_user_logged_in() ) || ! self::in_scope( $context, $feed, $p ) ) {
			return 'block';
		}
		return self::token_valid( self::request_token( $dry ) ) ? 'token' : 'pay';
	}

	/**
	 * Whether a request of this kind may get the 402: pages, searches and sitemaps; feeds and the REST API only
	 * when turned on; never GraphQL.
	 *
	 * @param string               $context Context.
	 * @param bool                 $feed    A feed.
	 * @param array<string, mixed> $p       This feature's settings.
	 * @return bool
	 */
	private static function in_scope( $context, $feed, $p ) {
		if ( $feed ) {
			return ! empty( $p['feeds'] );
		}
		if ( 'rest' === $context ) {
			return ! empty( $p['rest'] );
		}
		return in_array( $context, array( 'page', 'search', 'sitemap' ), true );
	}

	/**
	 * Is a request that names an AI bot with an official address list (PNCP_Bots::ai_bot_lists()) real? As
	 * PNCP_Bots::ai_verdict(), for any group: only with "Verify AI search bots" on and the list downloaded and
	 * fresh; never for a shared CDN address.
	 *
	 * @param string               $ua User-Agent.
	 * @param string               $ip IP.
	 * @param array<string, mixed> $s  ScrapeLock's settings.
	 * @return string verified | fake | ''
	 */
	private static function verify( $ua, $ip, $s ) {
		if ( empty( $s['verify_ai_bots'] ) || '' === (string) $ip || PNCP_Ip::is_cdn_edge( $ip ) || ( ! PNCP_Bots::explaining() && PNCP_Ip::untrusted_proxy_peer() ) ) { // 3.14.3: nor a proxy's.
			return '';
		}
		$list = PNCP_Bots::claimed_ai_list( $ua );
		if ( '' === $list ) {
			return '';
		}
		if ( PNCP_Ip::in_any( $ip, PNCP_Ip::extra_ranges( $list ) ) ) {
			return 'verified';
		}
		$ranges = PNCP_Ip::list_of( $list );
		if ( ! $ranges ) {
			return '';
		}
		if ( PNCP_Ip::in_any( $ip, $ranges ) ) {
			return 'verified';
		}
		return PNCP_Ip::list_stale( $list ) ? '' : 'fake';
	}

	/**
	 * The token the request carries ('' = none): "Authorization: Bearer <token>" or the ScrapeLock header. Only
	 * the ScrapeLock header for an explained request (the administrator's own Authorization header is not the
	 * request being explained).
	 *
	 * @param bool $dry An explained request.
	 * @return string
	 */
	public static function request_token( $dry = false ) {
		$keys = $dry ? array( 'HTTP_SCRAPELOCK_CRAWLER_TOKEN' ) : array( 'HTTP_SCRAPELOCK_CRAWLER_TOKEN', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' );
		foreach ( $keys as $key ) {
			if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
			if ( 'HTTP_SCRAPELOCK_CRAWLER_TOKEN' !== $key ) {
				$value = preg_match( '/^Bearer\s+(\S+)$/i', $value, $m ) ? $m[1] : '';
			}
			if ( self::well_formed( $value ) ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Whether a string has the shape of a ScrapeLock token.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public static function well_formed( $token ) {
		return (bool) preg_match( '/^' . self::TOKEN_PREFIX . '[a-f0-9]{40}$/', (string) $token );
	}

	/**
	 * The stored hash of a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * Whether a token is one of the accepted ones (compared with hash_equals()).
	 *
	 * @param string $token Token ('' = none).
	 * @return bool
	 */
	public static function token_valid( $token ) {
		if ( ! self::well_formed( $token ) ) {
			return false;
		}
		$hash  = self::hash( $token );
		$valid = false;
		foreach ( self::tokens() as $row ) {
			if ( hash_equals( (string) $row['hash'], $hash ) ) {
				$valid = true;
			}
		}
		return $valid;
	}

	/* ---------- Tokens ---------- */

	/**
	 * The accepted tokens: id => [hash, label, hint, created].
	 *
	 * @return array<string, array{hash:string, label:string, hint:string, created:int}>
	 */
	public static function tokens() {
		$rows = get_option( self::TOKENS, array() );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $id => $row ) {
			if ( is_array( $row ) && isset( $row['hash'] ) && preg_match( '/^[a-f0-9]{64}$/', (string) $row['hash'] ) && preg_match( '/^[a-f0-9]{8}$/', (string) $id ) ) {
				$out[ (string) $id ] = array(
					'hash'    => (string) $row['hash'],
					'label'   => isset( $row['label'] ) ? (string) $row['label'] : '',
					'hint'    => isset( $row['hint'] ) ? (string) $row['hint'] : '',
					'created' => isset( $row['created'] ) ? (int) $row['created'] : 0,
				);
			}
		}
		return $out;
	}

	/**
	 * Issues a new token. Only its hash is stored; the token itself is returned once and never again.
	 *
	 * @param string $label Who the token is for.
	 * @return array{id:string, token:string}|WP_Error
	 */
	public static function add_token( $label ) {
		$rows = self::tokens();
		if ( count( $rows ) >= self::MAX_TOKENS ) {
			/* translators: %d: the most tokens */
			return new WP_Error( 'pncp_paycrawl_full', sprintf( __( 'At most %d access tokens can be kept. Revoke one first.', 'scrapelock' ), self::MAX_TOKENS ) );
		}
		do {
			$id = bin2hex( random_bytes( 4 ) );
		} while ( isset( $rows[ $id ] ) );
		$token       = self::TOKEN_PREFIX . bin2hex( random_bytes( 20 ) );
		$rows[ $id ] = array(
			'hash'    => self::hash( $token ),
			'label'   => mb_substr( sanitize_text_field( (string) $label ), 0, 80 ),
			'hint'    => substr( $token, 0, strlen( self::TOKEN_PREFIX ) + 4 ) . '…',
			'created' => time(),
		);
		self::store_tokens( $rows );
		return array(
			'id'    => $id,
			'token' => $token,
		);
	}

	/**
	 * Revokes a token.
	 *
	 * @param string $id Token id.
	 * @return bool Whether it existed.
	 */
	public static function revoke_token( $id ) {
		$rows = self::tokens();
		$id   = strtolower( (string) $id );
		if ( ! isset( $rows[ $id ] ) ) {
			return false;
		}
		unset( $rows[ $id ] );
		self::store_tokens( $rows );
		return true;
	}

	/**
	 * Stores the tokens' hashes (never autoloaded).
	 *
	 * @param array<string, mixed> $rows Rows.
	 */
	private static function store_tokens( $rows ) {
		if ( false === get_option( self::TOKENS, false ) ) {
			add_option( self::TOKENS, $rows, '', false );
		} else {
			update_option( self::TOKENS, $rows, false );
		}
	}

	/* ---------- The 402 response ---------- */

	/**
	 * The response headers of a 402, as "Name: value" lines (also written into the pre-cache check's
	 * configuration). Values come from cleaned settings: no line breaks.
	 *
	 * @return string[]
	 */
	public static function response_headers() {
		$p   = self::settings();
		$out = array( 'Content-Type: application/json; charset=utf-8', 'X-Robots-Tag: noindex' );
		if ( '' !== $p['price'] && (float) $p['price'] > 0 ) {
			$out[] = self::HEADERS['price'] . ': ' . $p['currency'] . ' ' . $p['price'];
		}
		if ( '' !== $p['terms_url'] ) {
			$out[] = self::HEADERS['link'] . ': <' . $p['terms_url'] . '>; rel="license"';
		}
		return $out;
	}

	/**
	 * The body of a 402 (JSON): what the crawler needs to get a licence. Says plainly that this site takes no
	 * payment itself.
	 *
	 * @return string
	 */
	public static function body() {
		$p    = self::settings();
		$data = array(
			'status'  => 402,
			'error'   => 'payment_required',
			'message' => 'This site licenses its content to AI crawlers. A licence is required; this site does not take payments itself. See the terms or contact the site owner.',
			'price'   => '' !== $p['price'] && (float) $p['price'] > 0 ? array(
				'amount'   => $p['price'],
				'currency' => $p['currency'],
				'per'      => 'page',
			) : null,
			'terms'   => '' !== $p['terms_url'] ? $p['terms_url'] : null,
			'contact' => '' !== $p['contact'] ? $p['contact'] : null,
			'access'  => array(
				'token_headers' => array( 'Authorization: Bearer <token>', self::HEADERS['token'] . ': <token>' ),
			),
		);
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Ends the request with the 402 (PNCP_Bots::die_html()), never cached.
	 */
	public static function respond() {
		PNCP_Bots::no_cache();
		if ( ! headers_sent() ) {
			status_header( 402 );
			foreach ( self::response_headers() as $line ) {
				header( $line );
			}
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' !== $method ) {
			echo self::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON from wp_json_encode(), served as application/json.
		}
		exit;
	}

	/**
	 * REST API (with "Also the REST API" on): the 402 that PNCP_Bots::rest_guard() made gets this feature's body
	 * and headers.
	 *
	 * @param mixed $response The response.
	 * @return mixed
	 */
	public static function rest_response( $response ) {
		if ( ! $response instanceof WP_REST_Response || 402 !== $response->get_status() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['code'] ) || 'pncp_forbidden' !== $data['code'] ) {
			return $response;
		}
		$body = json_decode( self::body(), true );
		$response->set_data( is_array( $body ) ? $body : $data );
		foreach ( self::response_headers() as $line ) {
			$parts = explode( ':', $line, 2 );
			if ( 'content-type' !== strtolower( $parts[0] ) && isset( $parts[1] ) ) {
				$response->header( $parts[0], trim( $parts[1] ) );
			}
		}
		return $response;
	}

	/* ---------- Other layers ---------- */

	/**
	 * The pre-cache check (PNCP_Precheck::config()): the needles of the groups answered with 402, the tokens'
	 * hashes, and the response, so that it can answer the 402 itself, without a file or a query. Nothing while the
	 * feature is off or no group is answered with 402.
	 *
	 * @param array<string, mixed> $config Configuration.
	 * @return array<string, mixed>
	 */
	public static function precheck_config( $config ) {
		$pay = self::agents_in( 'pay' );
		if ( ! is_array( $config ) || ! $pay ) {
			return $config;
		}
		$p                  = self::settings();
		$config['paycrawl'] = array(
			'pay'     => array_values( array_filter( array_map( 'strtolower', array_map( 'trim', $pay ) ) ) ),
			'hashes'  => array_values( wp_list_pluck( self::tokens(), 'hash' ) ),
			'headers' => self::response_headers(),
			'body'    => self::body(),
			'feeds'   => ! empty( $p['feeds'] ),
			// The REST API's address: left to WordPress, which answers it with or without the 402 ("rest").
			'rest'    => strtolower( rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/' . rest_get_url_prefix() . '/' ),
		);
		return $config;
	}

	/**
	 * After a change of the settings or the tokens: the pre-cache check gets the new configuration.
	 */
	public static function changed() {
		self::flush();
		PNCP_Options::flush();
		if ( PNCP_Precheck::wanted() ) {
			PNCP_Precheck::sync();
		}
	}

	/**
	 * robots.txt: the crawlers of the groups answered with 402 or allowed are not asked to stay away (they are
	 * welcome to ask, and get the terms); every other name stays.
	 *
	 * @param string[] $agents The AI crawlers listed in robots.txt.
	 * @return string[]
	 */
	public static function robots_agents( $agents ) {
		$handled = self::handled_agents();
		if ( ! $handled ) {
			return $agents;
		}
		$out = array();
		foreach ( (array) $agents as $agent ) {
			if ( ! isset( $handled[ strtolower( (string) $agent ) ] ) ) {
				$out[] = $agent;
			}
		}
		return $out;
	}

	/**
	 * robots.txt: a comment with the terms address, while a group is answered with 402; and, for an RSL licence
	 * file (an .xml address), the "License:" line of the RSL standard (rslstandard.org).
	 *
	 * @param string $output    The robots.txt.
	 * @param bool   $is_public Whether the site allows indexing.
	 * @return string
	 */
	public static function robots_hint( $output, $is_public ) {
		$s = PNCP_Options::get();
		if ( empty( $s['enabled'] ) || ! $is_public || ! self::agents_in( 'pay' ) ) {
			return $output;
		}
		$p     = self::settings();
		$lines = array( '# ScrapeLock: some AI crawlers get HTTP 402 (Payment Required) with licensing terms.' );
		if ( '' !== $p['terms_url'] ) {
			$lines[] = '# Licensing terms: ' . $p['terms_url'];
			if ( preg_match( '#\.xml(?:\?|$)#i', $p['terms_url'] ) ) {
				$lines[] = 'License: ' . $p['terms_url'];
			}
		}
		return rtrim( (string) $output ) . "\n\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * The 402 answers logged in the last days (for the admin section).
	 *
	 * @param int $days Days.
	 * @return int
	 */
	public static function count_recent( $days = 7 ) {
		global $wpdb;
		if ( ! PNCP_Log::ready() ) {
			return 0;
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An admin page figure, on the indexed (created, reason) columns.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits), 0) FROM %i WHERE created >= %s AND reason = %s AND code = %d', PNCP_Log::table(), $since, self::REASON, 402 ) );
	}
}
