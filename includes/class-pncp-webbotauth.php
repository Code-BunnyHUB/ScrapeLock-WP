<?php
/**
 * 3.14.0: Web Bot Auth. AI agents and crawlers that sign their requests (HTTP Message Signatures, RFC 9421, with
 * an Ed25519 key) and publish their public keys in a key directory at their own domain
 * (/.well-known/http-message-signatures-directory) are recognised by the signature, not by the User-Agent: an agent
 * browser (ChatGPT agent and the like) looks like a normal Chrome otherwise. The owner chooses which agents' keys
 * are fetched (none by default) and what a verified request gets: allowed (no bot list or header checks; 3.14.0
 * review fix: bans, CrowdSec, countries, networks and the limits still apply), the AI
 * search policy, or blocked. An unsigned request, or one whose signature does not verify, is checked as before.
 *
 * Off by default. The key directories are fetched only by the hourly scheduled event, from the settings screen or
 * from WP-CLI (HTTPS only, a timeout and a size cap, no redirects), never while a visitor waits; a visitor's
 * request only reads the stored keys, and only when it carries the Signature-Input and Signature headers.
 *
 * The specification is still an Internet-Draft (draft-meunier-web-bot-auth-architecture, renamed
 * draft-ietf-webbotauth-httpsig-protocol; draft-meunier-http-message-signatures-directory). Every constant taken
 * from it is in the "Specification" block below.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Signed AI agents (Web Bot Auth).
 */
final class PNCP_Webbotauth {

	/* ---------- Specification (Internet-Draft, may change; see the notes) ---------- */

	/**
	 * The "tag" signature parameter of a signed agent's request (draft-meunier-web-bot-auth-architecture: "MUST be
	 * web-bot-auth").
	 */
	const TAG = 'web-bot-auth';

	/**
	 * Where an agent publishes its keys (draft-meunier-http-message-signatures-directory, the well-known URI).
	 */
	const DIRECTORY_PATH = '/.well-known/http-message-signatures-directory';

	/**
	 * The media type of a key directory (draft-meunier-http-message-signatures-directory, later revisions; the
	 * earlier ones had no "+json"). Sent in Accept only: a directory served as application/json is also read.
	 */
	const MEDIA_TYPE = 'application/http-message-signatures-directory+json';

	/**
	 * The one algorithm accepted ("alg" parameter, when the signature names one; RFC 9421 "ed25519").
	 */
	const ALG = 'ed25519';

	/**
	 * Seconds of clock difference allowed on "created" and "expires".
	 */
	const SKEW = 60;

	/**
	 * Longest validity of a signature (expires - created), in seconds. Not fixed by the draft (unverified): an
	 * agent signs every request with a validity of seconds to minutes. Filter `pncp_webbotauth_max_lifetime`.
	 */
	const MAX_LIFETIME = 3600;

	/**
	 * 3.14.0 review fix: the JWK thumbprint of the published RFC 9421 test key (test-key-ed25519, appendix B.1.4).
	 * Its private key is in the RFC, so anyone can sign with it: a key directory that lists it is never trusted.
	 */
	const TEST_KEY = 'poqkLGiymh_W0uP6PZFw-dvez3QJT5SolqXBCW38r0U';

	/* ---------- The plugin's own limits ---------- */

	/**
	 * The settings: enabled, policy, the known agents turned on, other agent domains. Autoloaded (small): read
	 * only by a request that carries a signature, and by the screens.
	 */
	const OPTION = 'pncp_webbotauth';

	/**
	 * The fetched keys of each agent domain (not autoloaded; with APCu or Redis a visitor's request reads it from
	 * memory: PNCP_Defer::pre_option() or the object cache).
	 */
	const KEYS = 'pncp_webbotauth_keys';

	/**
	 * The admin-post action of the card.
	 */
	const ACTION = 'pncp_webbotauth';

	/**
	 * How often the keys of an agent are fetched again (seconds).
	 */
	const REFRESH = DAY_IN_SECONDS;

	/**
	 * Largest key directory read (bytes).
	 */
	const MAX_BYTES = 65536;

	/**
	 * Most keys kept per agent.
	 */
	const MAX_KEYS = 20;

	/**
	 * Most agent domains (known and others together).
	 */
	const MAX_AGENTS = 20;

	/**
	 * Seconds a fetch of a key directory may take.
	 */
	const TIMEOUT = 10;

	/**
	 * The policies for a verified agent.
	 */
	const POLICIES = array( 'allow', 'ai', 'block' );

	/**
	 * The verdict of this request (decide()), worked out once.
	 *
	 * @var array{action:string, reason:string, agent:string, group?:string}|null|false False: not worked out yet.
	 */
	private static $memo = false;

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( PNCP_Log::CRON, array( __CLASS__, 'cron' ), 40 );
		// 3.14.3: the pre-cache check knows the agents turned on and their policy.
		add_action( 'add_option_' . self::OPTION, array( 'PNCP_Precheck', 'refresh' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION, array( 'PNCP_Precheck', 'refresh' ), 10, 0 );
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_hook( 'after_wp_load', array( 'PNCP_Webbotauth_Cli', 'register' ) );
		}
	}

	/* ---------- Settings ---------- */

	/**
	 * The agents ScrapeLock knows to sign their requests: domain => name. None is turned on by default.
	 * Filter `pncp_webbotauth_known_agents`.
	 *
	 * @return array<string, string>
	 */
	public static function known_agents() {
		$agents = apply_filters(
			'pncp_webbotauth_known_agents',
			array(
				// OpenAI: "Signature-Agent" is "https://chatgpt.com" (ChatGPT agent, the cloud browser of Operator).
				// 3.14.0 review fix: Cloudflare's research example agent is no longer listed (it signs with keys
				// meant for tests); a test site adds its own agent through this filter.
				'chatgpt.com' => __( 'ChatGPT agent (OpenAI)', 'scrapelock' ),
			)
		);
		$out    = array();
		foreach ( is_array( $agents ) ? $agents : array() as $host => $name ) {
			$host = self::clean_host( (string) $host );
			if ( '' !== $host ) {
				$out[ $host ] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * The defaults: off, the AI search policy when turned on, no agent.
	 *
	 * @return array{enabled:int, policy:string, agents:string[], custom:string[]}
	 */
	public static function defaults() {
		return array(
			'enabled' => 0,
			'policy'  => 'ai',
			'agents'  => array(),
			'custom'  => array(),
		);
	}

	/**
	 * The settings.
	 *
	 * @return array{enabled:int, policy:string, agents:string[], custom:string[]}
	 */
	public static function settings() {
		$c = get_option( self::OPTION, array() );
		$c = is_array( $c ) ? array_merge( self::defaults(), $c ) : self::defaults();
		return array(
			'enabled' => empty( $c['enabled'] ) ? 0 : 1,
			'policy'  => in_array( $c['policy'], self::POLICIES, true ) ? (string) $c['policy'] : 'ai',
			'agents'  => is_array( $c['agents'] ) ? array_values( array_filter( $c['agents'], 'is_string' ) ) : array(),
			'custom'  => is_array( $c['custom'] ) ? array_values( array_filter( $c['custom'], 'is_string' ) ) : array(),
		);
	}

	/**
	 * Whether it is on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return ! empty( self::settings()['enabled'] );
	}

	/**
	 * The agent domains whose keys are fetched and trusted: the known ones turned on and the others.
	 *
	 * @param array<string, mixed>|null $c Settings (null: the stored ones).
	 * @return string[]
	 */
	public static function hosts( $c = null ) {
		$c     = null === $c ? self::settings() : $c;
		$known = self::known_agents();
		$out   = array();
		foreach ( (array) $c['agents'] as $host ) {
			if ( isset( $known[ $host ] ) ) {
				$out[] = $host;
			}
		}
		foreach ( (array) $c['custom'] as $host ) {
			$host = self::clean_host( (string) $host );
			if ( '' !== $host ) {
				$out[] = $host;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, self::MAX_AGENTS );
	}

	/**
	 * A domain as typed by people ("https://Example.com/path", "example.com") as a host name, or '' when it is not
	 * one: no IP address, no port, at least one dot, letters, digits, dots and hyphens only.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean_host( $text ) {
		$text = strtolower( trim( (string) $text ) );
		if ( '' === $text ) {
			return '';
		}
		if ( false !== strpos( $text, '://' ) ) {
			$host = wp_parse_url( $text, PHP_URL_HOST );
			$text = is_string( $host ) ? $host : '';
		}
		$text = rtrim( preg_replace( '#[/?\#].*$#', '', $text ), '.' );
		if ( strlen( $text ) > 253 || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $text ) ) {
			return '';
		}
		return filter_var( $text, FILTER_VALIDATE_IP ) ? '' : $text;
	}

	/* ---------- A visitor's request ---------- */

	/**
	 * What a verified signed agent gets (PNCP_Bots::check()): null when the request carries no signature, the
	 * feature is off, or the signature does not verify (the request is then checked as before).
	 *
	 * Reads nothing unless the request carries the Signature-Input and Signature headers; then the settings
	 * (autoloaded) and the stored keys (from APCu / the object cache where there is one). No remote request.
	 *
	 * @param array<string, mixed> $s Settings of the plugin (the AI policy).
	 * @return array{action:string, reason:string, agent:string, group?:string}|null action: allow | block | paycrawl.
	 */
	public static function decide( $s ) {
		if ( false !== self::$memo ) {
			return self::$memo;
		}
		self::$memo = null;
		if ( empty( $_SERVER['HTTP_SIGNATURE_INPUT'] ) || empty( $_SERVER['HTTP_SIGNATURE'] ) ) {
			return null;
		}
		$c = self::settings();
		if ( empty( $c['enabled'] ) ) {
			return null;
		}
		$result = self::verify( self::current_request(), self::stored_keys( $c ) );
		if ( empty( $result['ok'] ) ) {
			return null;
		}
		self::seen( $result['agent'] );
		self::$memo = self::policy_verdict( $c['policy'], $s, $result['agent'] );
		return self::$memo;
	}

	/**
	 * Forgets the verdict of this request (tests).
	 */
	public static function reset() {
		self::$memo = false;
	}

	/**
	 * The verdict of a policy for a verified agent.
	 *
	 * @param string               $policy allow | ai | block.
	 * @param array<string, mixed> $s      Settings of the plugin.
	 * @param string               $agent  Agent domain.
	 * @return array{action:string, reason:string, agent:string, group?:string}|null Null: checked as before (the AI
	 *                                                                               policy with "Block bots" off and
	 *                                                                               "Allow AI search" off). action:
	 *                                                                               allow | block | paycrawl (3.14.0
	 *                                                                               review fix: Pay per crawl decides,
	 *                                                                               for the group in "group").
	 */
	public static function policy_verdict( $policy, $s, $agent ) {
		if ( 'block' === $policy ) {
			return array(
				'action' => 'block',
				'reason' => 'signed_agent',
				'agent'  => $agent,
			);
		}
		if ( 'ai' === $policy ) {
			// As the AI search bots (ChatGPT-User, Claude-User…): allowed with "Allow AI search", otherwise blocked
			// as they are, when "Block bots" is on.
			if ( ! empty( $s['allow_ai_search'] ) ) {
				return array(
					'action' => 'allow',
					'reason' => 'signed_agent',
					'agent'  => $agent,
				);
			}
			// 3.14.0 review fix: when Pay per crawl answers the agent's group with 402 or allows it, Pay per crawl
			// decides (402, a token, or allowed) instead of the 403 of the AI bots.
			$group = self::paycrawl_group( $agent );
			if ( '' !== $group && in_array( PNCP_Paycrawl::mode( $group ), array( 'pay', 'allow' ), true ) ) {
				return array(
					'action' => 'paycrawl',
					'reason' => 'signed_agent_ai',
					'agent'  => $agent,
					'group'  => $group,
				);
			}
			return empty( $s['block_bots'] ) ? null : array(
				'action' => 'block',
				'reason' => 'signed_agent_ai',
				'agent'  => $agent,
			);
		}
		return array(
			'action' => 'allow',
			'reason' => 'signed_agent',
			'agent'  => $agent,
		);
	}

	/**
	 * 3.14.0 review fix: the Pay per crawl group of a signed agent: "agents" (AI assistants fetching a page for a
	 * user), as these agents are. Filter `pncp_webbotauth_paycrawl_group` ('' = none).
	 *
	 * @param string $agent Agent domain.
	 * @return string
	 */
	public static function paycrawl_group( $agent ) {
		$group = apply_filters( 'pncp_webbotauth_paycrawl_group', 'agents', $agent );
		return is_string( $group ) && isset( PNCP_Paycrawl::groups()[ $group ] ) ? $group : '';
	}

	/**
	 * 3.14.0 review fix: the authorities a signature must cover to count here: the host of home_url() (lowercase,
	 * with its port unless 80 or 443), 3.14.3: with and without "www." (the site redirects one to the other). Filter `pncp_webbotauth_authorities` adds others (another domain of the site).
	 *
	 * @return string[]
	 */
	public static function site_authorities() {
		$home = (string) home_url( '/' );
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$port = wp_parse_url( $home, PHP_URL_PORT );
		$out  = array( self::plain_authority( $host . ( $port ? ':' . (int) $port : '' ) ) );
		if ( substr_count( $host, '.' ) > 0 && ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$out[] = 0 === strpos( $out[0], 'www.' ) ? substr( $out[0], 4 ) : 'www.' . $out[0];
		}
		$more = apply_filters( 'pncp_webbotauth_authorities', $out );
		foreach ( is_array( $more ) ? $more : array() as $one ) {
			$out[] = self::plain_authority( (string) $one );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $out ), 'strlen' ) ) );
	}

	/**
	 * An authority lowercased, without a port of 80 or 443 (3.14.0 review fix).
	 *
	 * @param string $authority Authority.
	 * @return string
	 */
	private static function plain_authority( $authority ) {
		$authority = strtolower( trim( (string) $authority ) );
		return (string) preg_replace( '/:(?:80|443)$/', '', $authority );
	}

	/**
	 * This request, for verify(): method, scheme, authority, request target and the headers (lowercase names).
	 *
	 * @return array{method:string, scheme:string, authority:string, uri:string, headers:array<string, string>}
	 */
	public static function current_request() {
		$headers = array();
		foreach ( $_SERVER as $name => $value ) {
			if ( is_string( $name ) && 0 === strpos( $name, 'HTTP_' ) && is_string( $value ) ) {
				$headers[ strtolower( str_replace( '_', '-', substr( $name, 5 ) ) ) ] = wp_unslash( $value ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared byte for byte in the signature base, never printed or stored.
			}
		}
		return array(
			'method'    => isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET',
			'scheme'    => is_ssl() ? 'https' : 'http',
			'authority' => isset( $headers['host'] ) ? $headers['host'] : '',
			'uri'       => isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- As received: part of the signature base.
			'headers'   => $headers,
		);
	}

	/**
	 * The stored keys of the agents turned on, usable now: domain => key id => 32-byte public key.
	 *
	 * @param array<string, mixed>|null $c   Settings (null: the stored ones).
	 * @param int|null                  $now The time (tests).
	 * @return array<string, array<string, string>>
	 */
	public static function stored_keys( $c = null, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$stored = get_option( self::KEYS, array() );
		$out    = array();
		if ( ! is_array( $stored ) ) {
			return $out;
		}
		foreach ( self::hosts( $c ) as $host ) {
			if ( empty( $stored[ $host ]['keys'] ) || ! is_array( $stored[ $host ]['keys'] ) ) {
				continue;
			}
			// 3.14.3: keys that could not be fetched again for a week no longer count: a withdrawn directory is gone.
			if ( ! empty( $stored[ $host ]['fetched'] ) && $now - (int) $stored[ $host ]['fetched'] > WEEK_IN_SECONDS ) {
				continue;
			}
			foreach ( $stored[ $host ]['keys'] as $kid => $key ) {
				if ( ! is_array( $key ) || empty( $key['x'] ) ) {
					continue;
				}
				if ( ( ! empty( $key['nbf'] ) && (int) $key['nbf'] > $now + self::SKEW ) || ( ! empty( $key['exp'] ) && (int) $key['exp'] < $now - self::SKEW ) ) {
					continue;
				}
				$raw = self::b64url_decode( (string) $key['x'] );
				if ( 32 === strlen( $raw ) && self::TEST_KEY !== self::thumbprint( (string) $key['x'] ) ) { // 3.14.0 review fix.
					$out[ $host ][ (string) $kid ] = $raw;
				}
			}
		}
		return $out;
	}

	/**
	 * Counts a verified agent's request for the card (today, in APCu / the object cache; nothing without either).
	 *
	 * @param string $agent Agent domain.
	 */
	private static function seen( $agent ) {
		if ( '' === PNCP_Defer::store() ) {
			return;
		}
		PNCP_Defer::incr( 'wba_seen_' . md5( $agent ) . '_' . gmdate( 'Ymd' ), 1, 2 * DAY_IN_SECONDS );
		PNCP_Defer::set( 'wba_last_' . md5( $agent ), time(), 2 * DAY_IN_SECONDS );
	}

	/**
	 * Verified requests of an agent today, and when the last one came (0 when not known).
	 *
	 * @param string $agent Agent domain.
	 * @return array{today:int, last:int}
	 */
	public static function seen_today( $agent ) {
		if ( '' === PNCP_Defer::store() ) {
			return array(
				'today' => 0,
				'last'  => 0,
			);
		}
		return array(
			'today' => (int) PNCP_Defer::get( 'wba_seen_' . md5( $agent ) . '_' . gmdate( 'Ymd' ) ),
			'last'  => (int) PNCP_Defer::get( 'wba_last_' . md5( $agent ) ),
		);
	}

	/* ---------- Verification (RFC 9421) ---------- */

	/**
	 * Verifies a request's Web Bot Auth signature.
	 *
	 * @param array{method:string, scheme:string, authority:string, uri:string, headers:array<string, string>} $req  The request.
	 * @param array<string, array<string, string>>                                                             $keys Domain => key id => public key.
	 * @param array{now?:int, replay?:bool, authority?:string|string[]}                                         $opt  now: the time; replay: false = do not
	 *                                                                                                                record the nonce (WP-CLI verify);
	 *                                                                                                                authority: the authorities accepted
	 *                                                                                                                (3.14.0 review fix; default: the site's,
	 *                                                                                                                site_authorities()).
	 * @return array{ok:bool, error:string, agent:string, keyid:string, label:string, base:string}
	 */
	public static function verify( $req, $keys, $opt = array() ) {
		$now    = isset( $opt['now'] ) ? (int) $opt['now'] : time();
		$h      = isset( $req['headers'] ) && is_array( $req['headers'] ) ? $req['headers'] : array();
		$result = array(
			'ok'    => false,
			'error' => 'no_signature',
			'agent' => '',
			'keyid' => '',
			'label' => '',
			'base'  => '',
		);
		if ( empty( $h['signature-input'] ) || empty( $h['signature'] ) ) {
			return $result;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			$result['error'] = 'no_sodium';
			return $result;
		}
		$inputs = self::parse_dictionary( (string) $h['signature-input'] );
		$sigs   = self::parse_dictionary( (string) $h['signature'] );
		if ( null === $inputs || null === $sigs ) {
			$result['error'] = 'bad_header';
			return $result;
		}
		$result['error'] = 'no_tag';
		$authorities     = isset( $opt['authority'] ) ? array_map( array( __CLASS__, 'plain_authority' ), (array) $opt['authority'] ) : self::site_authorities();
		foreach ( $inputs as $label => $member ) {
			$params = isset( $member['params'] ) ? $member['params'] : array();
			if ( ! isset( $member['list'] ) || ! isset( $params['tag'] ) || 's' !== $params['tag'][0] || self::TAG !== $params['tag'][1] ) {
				continue;
			}
			$one = self::verify_label( (string) $label, $member, $sigs, $req, $keys, $now, ! isset( $opt['replay'] ) || $opt['replay'], $authorities );
			if ( $one['ok'] ) {
				return $one;
			}
			$result = $one;
		}
		return $result;
	}

	/**
	 * Verifies one signature (one label of Signature-Input).
	 *
	 * @param string                               $label  Label.
	 * @param array<string, mixed>                 $member The parsed member of Signature-Input.
	 * @param array<string, array<string, mixed>>  $sigs   The parsed Signature header.
	 * @param array<string, mixed>                 $req    The request.
	 * @param array<string, array<string, string>> $keys   Domain => key id => public key.
	 * @param int                                  $now    The time.
	 * @param bool                                 $replay Record the nonce.
	 * @param string[]                             $authorities The authorities accepted (3.14.0 review fix).
	 * @return array{ok:bool, error:string, agent:string, keyid:string, label:string, base:string}
	 */
	private static function verify_label( $label, $member, $sigs, $req, $keys, $now, $replay, $authorities = array() ) {
		$h    = $req['headers'];
		$out  = array(
			'ok'    => false,
			'error' => '',
			'agent' => '',
			'keyid' => '',
			'label' => $label,
			'base'  => '',
		);
		$fail = static function ( $error ) use ( &$out ) {
			$out['error'] = $error;
			return $out;
		};
		$p    = $member['params'];
		foreach ( array( 'created', 'expires' ) as $name ) {
			if ( ! isset( $p[ $name ] ) || 'i' !== $p[ $name ][0] ) {
				return $fail( 'bad_params' );
			}
		}
		if ( ! isset( $p['keyid'] ) || 's' !== $p['keyid'][0] || '' === $p['keyid'][1] ) {
			return $fail( 'bad_params' );
		}
		if ( isset( $p['alg'] ) && ( 's' !== $p['alg'][0] || self::ALG !== $p['alg'][1] ) ) {
			return $fail( 'alg' );
		}
		if ( isset( $p['nonce'] ) && 's' !== $p['nonce'][0] ) {
			return $fail( 'bad_params' );
		}
		$created      = (int) $p['created'][1];
		$expires      = (int) $p['expires'][1];
		$out['keyid'] = (string) $p['keyid'][1];
		$max          = (int) apply_filters( 'pncp_webbotauth_max_lifetime', self::MAX_LIFETIME );
		if ( $created > $now + self::SKEW ) {
			return $fail( 'not_yet' );
		}
		if ( $expires < $now - self::SKEW ) {
			return $fail( 'expired' );
		}
		if ( $expires <= $created || ( $max > 0 && $expires - $created > $max ) ) {
			return $fail( 'too_long' );
		}
		if ( ! isset( $sigs[ $label ]['item'] ) || 'b' !== $sigs[ $label ]['item'][0] || 64 !== strlen( $sigs[ $label ]['item'][1] ) ) {
			return $fail( 'bad_signature' );
		}

		// The covered components: names (sf-strings, lowercase) with at most the "key" parameter.
		$lines     = array();
		$seen      = array();
		$agent_key = null;
		$agent_on  = false;
		foreach ( $member['list'] as $item ) {
			if ( 's' !== $item['item'][0] ) {
				return $fail( 'bad_component' );
			}
			$name = (string) $item['item'][1];
			$key  = null;
			foreach ( $item['params'] as $pname => $pval ) {
				if ( 'key' !== $pname || 's' !== $pval[0] ) {
					return $fail( 'bad_component' ); // ;sf, ;bs, ;req, ;tr, ;name: not used by these agents.
				}
				$key = (string) $pval[1];
			}
			if ( strtolower( $name ) !== $name || '' === $name || preg_match( '/[^\x21-\x7e]|"|\\\\/', $name . (string) $key ) ) {
				return $fail( 'bad_component' );
			}
			$id = '"' . $name . '"' . ( null === $key ? '' : ';key="' . $key . '"' );
			if ( isset( $seen[ $id ] ) ) {
				return $fail( 'bad_component' );
			}
			$seen[ $id ] = true;
			$value       = self::component( $name, $key, $req );
			if ( null === $value ) {
				return $fail( 'missing_component' );
			}
			if ( 'signature-agent' === $name ) {
				$agent_on  = true;
				$agent_key = $key;
			}
			$lines[] = $id . ': ' . $value;
		}
		if ( ! isset( $seen['"@authority"'] ) ) {
			return $fail( 'authority_uncovered' );
		}
		// 3.14.0 review fix: signed for this site (not a signature made for another one and sent here), and for a
		// path: without @path, @target-uri or @request-target one signature would be good for every page.
		if ( ! in_array( self::plain_authority( (string) self::component( '@authority', null, $req ) ), $authorities, true ) ) {
			return $fail( 'wrong_authority' );
		}
		if ( ! isset( $seen['"@path"'] ) && ! isset( $seen['"@target-uri"'] ) && ! isset( $seen['"@request-target"'] ) ) {
			return $fail( 'target_uncovered' );
		}
		if ( empty( $h['signature-agent'] ) ) {
			return $fail( 'no_agent' );
		}
		if ( ! $agent_on ) {
			return $fail( 'agent_uncovered' );
		}
		$agent        = self::agent_host( (string) $h['signature-agent'], null === $agent_key ? $label : $agent_key, null !== $agent_key );
		$out['agent'] = $agent;
		if ( '' === $agent ) {
			return $fail( 'bad_agent' );
		}
		if ( ! isset( $keys[ $agent ] ) ) {
			return $fail( 'agent_off' );
		}
		if ( ! isset( $keys[ $agent ][ $out['keyid'] ] ) ) {
			return $fail( 'unknown_key' );
		}
		$lines[]     = '"@signature-params": ' . $member['raw'];
		$out['base'] = implode( "\n", $lines );
		try {
			$valid = sodium_crypto_sign_verify_detached( $sigs[ $label ]['item'][1], $out['base'], $keys[ $agent ][ $out['keyid'] ] );
		} catch ( Throwable $e ) {
			$valid = false;
		}
		if ( ! $valid ) {
			return $fail( 'bad_signature' );
		}
		// 3.14.0 review fix: a signature without a nonce is single-use too: keyid, created and the signature itself
		// are recorded for its lifetime instead.
		$once = isset( $p['nonce'] ) ? (string) $p['nonce'][1] : 'sig|' . $created . '|' . hash( 'sha256', $sigs[ $label ]['item'][1] );
		if ( $replay && ! self::nonce_fresh( $out['keyid'], $once, max( 1, $expires - $now + self::SKEW ) ) ) {
			return $fail( 'replay' );
		}
		$out['ok']    = true;
		$out['error'] = '';
		return $out;
	}

	/**
	 * The value of a covered component (RFC 9421 section 2), or null when the request has none.
	 *
	 * @param string               $name Component name (lowercase).
	 * @param string|null          $key  The "key" parameter (a member of a Dictionary header), or null.
	 * @param array<string, mixed> $req  The request.
	 * @return string|null
	 */
	public static function component( $name, $key, $req ) {
		$scheme    = strtolower( (string) $req['scheme'] );
		$authority = strtolower( trim( (string) $req['authority'] ) );
		if ( ( 'https' === $scheme && ':443' === substr( $authority, -4 ) ) || ( 'http' === $scheme && ':80' === substr( $authority, -3 ) ) ) {
			$authority = substr( $authority, 0, strrpos( $authority, ':' ) );
		}
		$uri   = (string) $req['uri'];
		$qpos  = strpos( $uri, '?' );
		$path  = false === $qpos ? $uri : substr( $uri, 0, $qpos );
		$query = false === $qpos ? '' : substr( $uri, $qpos + 1 );
		if ( '@' === $name[0] && null !== $key ) {
			return null;
		}
		switch ( $name ) {
			case '@authority':
				$value = $authority;
				break;
			case '@method':
				$value = strtoupper( (string) $req['method'] );
				break;
			case '@scheme':
				$value = $scheme;
				break;
			case '@path':
				$value = '' === $path ? '/' : $path;
				break;
			case '@query':
				$value = '?' . $query;
				break;
			case '@request-target':
				$value = $uri;
				break;
			case '@target-uri':
				$value = $scheme . '://' . $authority . $uri;
				break;
			default:
				if ( '@' === $name[0] || ! isset( $req['headers'][ $name ] ) ) {
					return null;
				}
				$value = trim( (string) $req['headers'][ $name ], " \t" );
				if ( null !== $key ) {
					$dict = self::parse_dictionary( $value );
					if ( null === $dict || ! isset( $dict[ $key ] ) ) {
						return null;
					}
					$value = $dict[ $key ]['raw'];
				}
		}
		return ( '' === $value && '@authority' === $name ) || preg_match( '/[\r\n]/', $value ) ? null : $value;
	}

	/**
	 * The agent domain named by Signature-Agent: an sf-string ("https://chatgpt.com"), a Dictionary
	 * (sig1="https://…", the later drafts: the member of the signature's label, or of the "key" parameter), or a bare
	 * URL. Only https URLs; a data: URI (a directory sent inline) is not trusted.
	 *
	 * @param string $header Signature-Agent.
	 * @param string $member Member name (the label, or the "key" parameter).
	 * @param bool   $keyed  Whether the member was named by a "key" parameter (it must exist then).
	 * @return string Domain, or ''.
	 */
	public static function agent_host( $header, $member, $keyed ) {
		$header = trim( $header );
		$url    = '';
		if ( '"' === substr( $header, 0, 1 ) && ! $keyed ) {
			$i    = 0;
			$item = self::parse_bare( $header, $i );
			$url  = null !== $item && 's' === $item[0] && strlen( $header ) === $i ? (string) $item[1] : '';
		} elseif ( preg_match( '#^https://[^\s",;]+$#i', $header ) && ! $keyed ) {
			$url = $header;
		} else {
			$dict = self::parse_dictionary( $header );
			if ( null !== $dict && isset( $dict[ $member ]['item'] ) && 's' === $dict[ $member ]['item'][0] ) {
				$url = (string) $dict[ $member ]['item'][1];
			} elseif ( null !== $dict && ! $keyed && 1 === count( $dict ) ) {
				$only = reset( $dict );
				$url  = isset( $only['item'] ) && 's' === $only['item'][0] ? (string) $only['item'][1] : '';
			}
		}
		if ( 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return is_string( $host ) && null === $port ? self::clean_host( $host ) : '';
	}

	/**
	 * Records a nonce until its signature expires: false when it was seen before (a replayed request). In APCu or
	 * the object cache (one atomic add), else a transient. Only for a request whose signature verified.
	 *
	 * @param string $keyid Key id.
	 * @param string $nonce Nonce.
	 * @param int    $ttl   Seconds.
	 * @return bool
	 */
	private static function nonce_fresh( $keyid, $nonce, $ttl ) {
		$key = 'wba_n_' . md5( $keyid . '|' . $nonce );
		if ( '' !== PNCP_Defer::store() ) {
			return PNCP_Defer::add( $key, 1, $ttl );
		}
		if ( false !== get_transient( 'pncp_' . $key ) ) {
			return false;
		}
		set_transient( 'pncp_' . $key, 1, $ttl );
		return true;
	}

	/* ---------- Structured Field Values (RFC 8941), what these headers use ---------- */

	/**
	 * Parses a Dictionary: name => [item => [type, value]] or [list => items], params => name => [type, value],
	 * raw => the member's value as sent (with its parameters). Types: s string, t token, i integer, d decimal,
	 * b byte sequence (decoded), ? boolean. Null when it is not a valid Dictionary.
	 *
	 * @param string $text Header value.
	 * @return array<string, array<string, mixed>>|null
	 */
	public static function parse_dictionary( $text ) {
		$text = (string) $text;
		$len  = strlen( $text );
		$i    = 0;
		$out  = array();
		self::ows( $text, $i );
		if ( $i >= $len ) {
			return null;
		}
		while ( $i < $len ) {
			$name = self::parse_key( $text, $i );
			if ( null === $name ) {
				return null;
			}
			$start = $i;
			if ( $i < $len && '=' === $text[ $i ] ) {
				++$i;
				$start = $i;
				$entry = self::parse_member( $text, $i );
				if ( null === $entry ) {
					return null;
				}
			} else {
				$params = self::parse_params( $text, $i );
				if ( null === $params ) {
					return null;
				}
				$entry = array(
					'item'   => array( '?', true ),
					'params' => $params,
				);
			}
			$entry['raw'] = substr( $text, $start, $i - $start );
			$out[ $name ] = $entry;
			self::ows( $text, $i );
			if ( $i >= $len ) {
				return $out;
			}
			if ( ',' !== $text[ $i ] ) {
				return null;
			}
			++$i;
			self::ows( $text, $i );
			if ( $i >= $len ) {
				return null;
			}
		}
		return $out;
	}

	/**
	 * An item or inner list with its parameters.
	 *
	 * @param string $s Text.
	 * @param int    $i Position (moved).
	 * @return array<string, mixed>|null
	 */
	private static function parse_member( $s, &$i ) {
		$len = strlen( $s );
		if ( $i < $len && '(' === $s[ $i ] ) {
			++$i;
			$list = array();
			while ( $i < $len ) {
				while ( $i < $len && ' ' === $s[ $i ] ) {
					++$i;
				}
				if ( $i < $len && ')' === $s[ $i ] ) {
					++$i;
					$params = self::parse_params( $s, $i );
					return null === $params ? null : array(
						'list'   => $list,
						'params' => $params,
					);
				}
				$item = self::parse_bare( $s, $i );
				if ( null === $item ) {
					return null;
				}
				$params = self::parse_params( $s, $i );
				if ( null === $params ) {
					return null;
				}
				$list[] = array(
					'item'   => $item,
					'params' => $params,
				);
				if ( $i < $len && ' ' !== $s[ $i ] && ')' !== $s[ $i ] ) {
					return null;
				}
			}
			return null;
		}
		$item = self::parse_bare( $s, $i );
		if ( null === $item ) {
			return null;
		}
		$params = self::parse_params( $s, $i );
		return null === $params ? null : array(
			'item'   => $item,
			'params' => $params,
		);
	}

	/**
	 * Parameters (;name=value…).
	 *
	 * @param string $s Text.
	 * @param int    $i Position (moved).
	 * @return array<string, array{0:string, 1:mixed}>|null
	 */
	private static function parse_params( $s, &$i ) {
		$len = strlen( $s );
		$out = array();
		while ( $i < $len && ';' === $s[ $i ] ) {
			++$i;
			while ( $i < $len && ' ' === $s[ $i ] ) {
				++$i;
			}
			$name = self::parse_key( $s, $i );
			if ( null === $name ) {
				return null;
			}
			$value = array( '?', true );
			if ( $i < $len && '=' === $s[ $i ] ) {
				++$i;
				$value = self::parse_bare( $s, $i );
				if ( null === $value ) {
					return null;
				}
			}
			$out[ $name ] = $value;
		}
		return $out;
	}

	/**
	 * A key (lcalpha or "*", then lcalpha, digits, "_", "-", ".", "*").
	 *
	 * @param string $s Text.
	 * @param int    $i Position (moved).
	 * @return string|null
	 */
	private static function parse_key( $s, &$i ) {
		if ( ! preg_match( '/\G[a-z*][a-z0-9_\-.*]*/', $s, $m, 0, $i ) ) {
			return null;
		}
		$i += strlen( $m[0] );
		return $m[0];
	}

	/**
	 * A bare item.
	 *
	 * @param string $s Text.
	 * @param int    $i Position (moved).
	 * @return array{0:string, 1:mixed}|null
	 */
	public static function parse_bare( $s, &$i ) {
		$len = strlen( $s );
		if ( $i >= $len ) {
			return null;
		}
		$c = $s[ $i ];
		if ( '"' === $c ) {
			$out = '';
			for ( ++$i; $i < $len; ++$i ) {
				$ch = $s[ $i ];
				if ( '\\' === $ch ) {
					++$i;
					if ( $i >= $len || ( '"' !== $s[ $i ] && '\\' !== $s[ $i ] ) ) {
						return null;
					}
					$out .= $s[ $i ];
				} elseif ( '"' === $ch ) {
					++$i;
					return array( 's', $out );
				} elseif ( ord( $ch ) < 0x20 || ord( $ch ) > 0x7e ) {
					return null;
				} else {
					$out .= $ch;
				}
			}
			return null;
		}
		if ( preg_match( '/\G-?[0-9]{1,15}(\.[0-9]{1,3})?/', $s, $m, 0, $i ) ) {
			$i += strlen( $m[0] );
			return isset( $m[1] ) ? array( 'd', (float) $m[0] ) : array( 'i', (int) $m[0] );
		}
		if ( ':' === $c ) {
			if ( ! preg_match( '#\G:([A-Za-z0-9+/=]*):#', $s, $m, 0, $i ) ) {
				return null;
			}
			$i  += strlen( $m[0] );
			$raw = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- An RFC 8941 byte sequence (the signature).
			return false === $raw ? null : array( 'b', $raw );
		}
		if ( '?' === $c ) {
			if ( $i + 1 < $len && ( '0' === $s[ $i + 1 ] || '1' === $s[ $i + 1 ] ) ) {
				$i += 2;
				return array( '?', '1' === $s[ $i - 1 ] );
			}
			return null;
		}
		if ( preg_match( "#\\G[A-Za-z*][!\\#$%&'*+\\-.^_`|~0-9A-Za-z:/]*#", $s, $m, 0, $i ) ) {
			$i += strlen( $m[0] );
			return array( 't', $m[0] );
		}
		return null;
	}

	/**
	 * Skips spaces and tabs.
	 *
	 * @param string $s Text.
	 * @param int    $i Position (moved).
	 */
	private static function ows( $s, &$i ) {
		$len = strlen( $s );
		while ( $i < $len && ( ' ' === $s[ $i ] || "\t" === $s[ $i ] ) ) {
			++$i;
		}
	}

	/* ---------- Key directories (scheduled event, settings screen, WP-CLI only) ---------- */

	/**
	 * Base64url without padding, decoded ('' when it is not valid).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function b64url_decode( $text ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]*$/', (string) $text ) ) {
			return '';
		}
		$raw = base64_decode( strtr( (string) $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A public key in a JSON Web Key (base64url).
		return false === $raw ? '' : $raw;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 * @return string
	 */
	public static function b64url( $raw ) {
		return rtrim( strtr( base64_encode( (string) $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The JWK thumbprint (RFC 7638) is base64url.
	}

	/**
	 * The JWK thumbprint (RFC 7638, SHA-256, base64url) of an Ed25519 public key: the "keyid" of the signatures.
	 *
	 * @param string $x The key's "x" (base64url).
	 * @return string
	 */
	public static function thumbprint( $x ) {
		return self::b64url( hash( 'sha256', '{"crv":"Ed25519","kty":"OKP","x":"' . $x . '"}', true ) );
	}

	/**
	 * Reads a key directory (JSON with "keys", JSON Web Keys): the Ed25519 keys, key id => [x, nbf, exp].
	 *
	 * @param string $body JSON.
	 * @return array<string, array{x:string, nbf:int, exp:int}>|WP_Error
	 */
	public static function parse_directory( $body ) {
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) || ! isset( $data['keys'] ) || ! is_array( $data['keys'] ) ) {
			return new WP_Error( 'pncp_wba_json', __( 'The key directory is not JSON with a list of keys.', 'scrapelock' ) );
		}
		$out = array();
		foreach ( $data['keys'] as $jwk ) {
			if ( count( $out ) >= self::MAX_KEYS ) {
				break;
			}
			if ( ! is_array( $jwk ) || ! isset( $jwk['kty'], $jwk['crv'], $jwk['x'] ) || 'OKP' !== $jwk['kty'] || 'Ed25519' !== $jwk['crv'] || ! is_string( $jwk['x'] ) ) {
				continue;
			}
			if ( isset( $jwk['alg'] ) && ! in_array( $jwk['alg'], array( 'EdDSA', 'Ed25519' ), true ) ) {
				continue;
			}
			if ( isset( $jwk['use'] ) && 'sig' !== $jwk['use'] ) {
				continue;
			}
			if ( 32 !== strlen( self::b64url_decode( $jwk['x'] ) ) || self::TEST_KEY === self::thumbprint( $jwk['x'] ) ) {
				continue; // 3.14.0 review fix: and never the RFC 9421 test key, whose private key is public.
			}
			$out[ self::thumbprint( $jwk['x'] ) ] = array(
				'x'   => $jwk['x'],
				'nbf' => isset( $jwk['nbf'] ) && is_numeric( $jwk['nbf'] ) ? (int) $jwk['nbf'] : 0,
				'exp' => isset( $jwk['exp'] ) && is_numeric( $jwk['exp'] ) ? (int) $jwk['exp'] : 0,
			);
		}
		if ( ! $out ) {
			return new WP_Error( 'pncp_wba_nokeys', __( 'The key directory has no Ed25519 key.', 'scrapelock' ) );
		}
		return $out;
	}

	/**
	 * Fetches the key directory of an agent domain: HTTPS only, no redirects, a timeout and a size cap.
	 *
	 * @param string $host Agent domain.
	 * @return array<string, array{x:string, nbf:int, exp:int}>|WP_Error
	 */
	public static function fetch( $host ) {
		$host = self::clean_host( $host );
		if ( '' === $host ) {
			return new WP_Error( 'pncp_wba_host', __( 'Not a domain name.', 'scrapelock' ) );
		}
		$response = wp_safe_remote_get(
			'https://' . $host . self::DIRECTORY_PATH,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => self::MEDIA_TYPE . ', application/json;q=0.9' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code */
			return new WP_Error( 'pncp_wba_http', sprintf( __( 'The key directory answered with HTTP %d.', 'scrapelock' ), $code ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			return new WP_Error( 'pncp_wba_size', __( 'The key directory is too large.', 'scrapelock' ) );
		}
		return self::parse_directory( $body );
	}

	/**
	 * The stored state of each agent domain: keys, fetched, error, fails, next.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function state() {
		$stored = get_option( self::KEYS, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Fetches the keys of the agents turned on that are due (once a day; after a failure again in 1, 2, 4… up to
	 * 24 hours), or all of them with $force. A failed fetch keeps the keys fetched before. Agents turned off are
	 * forgotten.
	 *
	 * @param bool $force Fetch every agent now.
	 * @return array<string, true|WP_Error> Domain => result, for the agents fetched now.
	 */
	public static function refresh( $force = false ) {
		$now    = time();
		$state  = self::state();
		$hosts  = self::hosts();
		$done   = array();
		$change = false;
		foreach ( array_diff( array_keys( $state ), $hosts ) as $gone ) {
			unset( $state[ $gone ] );
			$change = true;
		}
		foreach ( $hosts as $host ) {
			$row = isset( $state[ $host ] ) && is_array( $state[ $host ] ) ? $state[ $host ] : array();
			if ( ! $force && ( ! empty( $row['next'] ) ? (int) $row['next'] > $now : ! empty( $row['fetched'] ) && $now - (int) $row['fetched'] < self::REFRESH ) ) {
				continue;
			}
			$keys         = self::fetch( $host );
			$row['tried'] = $now;
			if ( is_wp_error( $keys ) ) {
				$row['fails'] = isset( $row['fails'] ) ? (int) $row['fails'] + 1 : 1;
				$row['error'] = mb_substr( $keys->get_error_message(), 0, 200 );
				$row['next']  = $now + min( self::REFRESH, HOUR_IN_SECONDS * ( 2 ** min( 5, $row['fails'] - 1 ) ) );
			} else {
				$row['keys']    = $keys;
				$row['fetched'] = $now;
				$row['error']   = '';
				$row['fails']   = 0;
				$row['next']    = 0;
			}
			$state[ $host ] = $row;
			$done[ $host ]  = is_wp_error( $keys ) ? $keys : true;
			$change         = true;
		}
		if ( $change ) {
			update_option( self::KEYS, $state, false );
		}
		return $done;
	}

	/**
	 * The hourly scheduled event: the keys that are due, only while the feature is on.
	 */
	public static function cron() {
		if ( self::enabled() ) {
			self::refresh();
		}
	}

	/* ---------- The card (Bots tab) ---------- */

	/**
	 * The policies with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function policy_labels() {
		return array(
			'allow' => __( 'Allow: no bot list or browser checks; bans, blocked countries and limits still apply', 'scrapelock' ), // 3.14.0 review fix.
			'ai'    => __( 'As an AI search bot: allowed with "Allow AI search", otherwise blocked like the AI bots', 'scrapelock' ),
			'block' => __( 'Block it', 'scrapelock' ),
		);
	}

	/**
	 * The card: on / off, the policy, the agents and their keys.
	 */
	public static function render_card() {
		$c      = self::settings();
		$locked = PNCP_Lockdown::is_locked();
		$msgs   = get_transient( 'pncp_wba_msg_' . get_current_user_id() );
		if ( is_array( $msgs ) ) {
			delete_transient( 'pncp_wba_msg_' . get_current_user_id() );
		}
		$open = is_array( $msgs ) || PNCP_Admin_Sections::requested( 'pncp-sec-webbotauth' );
		printf(
			'<details class="pncp-advanced" id="pncp-sec-webbotauth"%1$s><summary><h2 class="pncp-advanced__title">%2$s</h2> <span class="pncp-advanced__state">%3$s</span></summary>',
			$open ? ' open' : '',
			esc_html__( 'Signed AI agents (Web Bot Auth)', 'scrapelock' ),
			esc_html( $c['enabled'] ? __( 'On', 'scrapelock' ) : __( 'Off', 'scrapelock' ) )
		);
		echo PNCP_Admin_Fields::para( __( 'Recognises AI agents that sign their requests, also when they look like a normal browser.', 'scrapelock' ), __( 'Agents such as ChatGPT agent sign every request (HTTP Message Signatures with the "Web Bot Auth" tag). ScrapeLock fetches the public keys of the agents you turn on below, once a day, and checks each signed request against them: a valid signature cannot be copied by a scraper. A request without a valid signature is checked as before. The specification is still a draft, so an agent may change how it signs.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		foreach ( is_array( $msgs ) ? $msgs : array() as $msg ) {
			if ( is_array( $msg ) && isset( $msg[0], $msg[1] ) ) {
				echo '<div class="notice notice-' . esc_attr( (string) $msg[0] ) . ' inline"><p>' . esc_html( (string) $msg[1] ) . '</p></div>';
			}
		}
		$state = self::state();
		$hosts = self::hosts( $c );
		if ( $hosts ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Agent', 'scrapelock' ) . '</th><th>' . esc_html__( 'Keys', 'scrapelock' ) . '</th><th>' . esc_html__( 'Fetched', 'scrapelock' ) . '</th><th>' . esc_html__( 'Verified requests today', 'scrapelock' ) . '</th></tr></thead><tbody>';
			foreach ( $hosts as $host ) {
				$row  = isset( $state[ $host ] ) && is_array( $state[ $host ] ) ? $state[ $host ] : array();
				$seen = self::seen_today( $host );
				echo '<tr><td><code>' . esc_html( $host ) . '</code></td><td>' . esc_html( number_format_i18n( empty( $row['keys'] ) ? 0 : count( (array) $row['keys'] ) ) );
				if ( ! empty( $row['error'] ) ) {
					echo '<br><span class="pncp-inline-warning">' . esc_html( (string) $row['error'] ) . '</span>';
				}
				echo '</td><td>' . esc_html( empty( $row['fetched'] ) ? __( 'never', 'scrapelock' ) : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row['fetched'] ) ) . '</td><td>' . esc_html( '' === PNCP_Defer::store() ? '-' : number_format_i18n( $seen['today'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $locked ) {
			echo '<p class="pncp-inline-warning">' . esc_html__( 'The site is locked: these settings cannot be changed until it is unlocked.', 'scrapelock' ) . '</p></details>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="save">';
		wp_nonce_field( self::ACTION . '_save' );
		echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked( $c['enabled'], 1, false ) . '> ' . esc_html__( 'Recognise signed AI agents', 'scrapelock' ) . '</label></p>';
		echo '<fieldset><legend>' . esc_html__( 'A request with a valid signature of an agent turned on:', 'scrapelock' ) . '</legend>';
		foreach ( self::policy_labels() as $value => $label ) {
			echo '<label style="display:block"><input type="radio" name="policy" value="' . esc_attr( $value ) . '"' . checked( $c['policy'], $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset><fieldset><legend>' . esc_html__( 'Agents whose keys are fetched:', 'scrapelock' ) . '</legend>';
		foreach ( self::known_agents() as $host => $name ) {
			echo '<label style="display:block"><input type="checkbox" name="agents[]" value="' . esc_attr( $host ) . '"' . checked( in_array( $host, $c['agents'], true ), true, false ) . '> ' . esc_html( $name ) . ' <code>' . esc_html( $host ) . '</code></label>';
		}
		echo '</fieldset>';
		/* translators: %d: most domains */
		echo '<p><label for="pncp-wba-custom">' . esc_html( sprintf( __( 'Other agent domains (one per line, at most %d)', 'scrapelock' ), self::MAX_AGENTS ) ) . '</label><br><textarea class="large-text code" rows="3" id="pncp-wba-custom" name="custom">' . esc_textarea( implode( "\n", $c['custom'] ) ) . '</textarea></p>';
		/* translators: %s: path of the key directory */
		echo PNCP_Admin_Fields::more( sprintf( __( 'Turning an agent on sends a request to https://<its domain>%s once a day, from this server, to fetch its public keys. Nothing about your visitors is sent.', 'scrapelock' ), self::DIRECTORY_PATH ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save and fetch the keys', 'scrapelock' ) . '</button></p></form>';
		if ( $hosts ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="refresh">';
			wp_nonce_field( self::ACTION . '_refresh' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Fetch the keys now', 'scrapelock' ) . '</button></p></form>';
		}
		echo '</details>';
	}

	/**
	 * Saves the card, or fetches the keys now.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked right below, with the operation in the nonce action.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( ! in_array( $op, array( 'save', 'refresh' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'scrapelock' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( self::ACTION . '_' . $op );
		if ( PNCP_Lockdown::is_locked() ) {
			wp_die( esc_html__( 'The site is locked: nothing can be changed until it is unlocked (with the authenticator app).', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		$lines = array();
		if ( 'save' === $op ) {
			$known  = self::known_agents();
			$agents = isset( $_POST['agents'] ) && is_array( $_POST['agents'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['agents'] ) ) : array();
			$custom = isset( $_POST['custom'] ) ? sanitize_textarea_field( wp_unslash( $_POST['custom'] ) ) : '';
			$policy = isset( $_POST['policy'] ) ? sanitize_key( wp_unslash( $_POST['policy'] ) ) : 'ai';
			$c      = array(
				'enabled' => empty( $_POST['enabled'] ) ? 0 : 1,
				'policy'  => in_array( $policy, self::POLICIES, true ) ? $policy : 'ai',
				'agents'  => array_values( array_intersect( array_keys( $known ), $agents ) ),
				'custom'  => array(),
			);
			$bad    = array();
			foreach ( preg_split( '/[\s,]+/', $custom, -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
				$host = self::clean_host( $entry );
				if ( '' === $host ) {
					$bad[] = $entry;
				} elseif ( ! isset( $known[ $host ] ) && ! in_array( $host, $c['custom'], true ) && count( $c['agents'] ) + count( $c['custom'] ) < self::MAX_AGENTS ) {
					$c['custom'][] = $host;
				} elseif ( isset( $known[ $host ] ) && ! in_array( $host, $c['agents'], true ) ) {
					$c['agents'][] = $host;
				}
			}
			update_option( self::OPTION, $c, true );
			$lines[] = array( 'success', __( 'Settings saved.', 'scrapelock' ) );
			if ( $bad ) {
				/* translators: %s: entries */
				$lines[] = array( 'warning', sprintf( __( 'Not a domain name, left out: %s', 'scrapelock' ), mb_substr( implode( ', ', $bad ), 0, 200 ) ) );
			}
		}
		// phpcs:enable
		$lines = array_merge( $lines, self::refresh_lines( self::enabled() ? self::refresh( true ) : self::refresh_off() ) );
		set_transient( 'pncp_wba_msg_' . get_current_user_id(), $lines, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( PNCP_Status::settings_url( array( 'tab' => 'bots' ) ) . '#pncp-sec-webbotauth' );
		exit;
	}

	/**
	 * With the feature off: forgets the keys of agents no longer turned on, fetches nothing.
	 *
	 * @return array<string, true|WP_Error>
	 */
	private static function refresh_off() {
		$state = self::state();
		$keep  = array_intersect_key( $state, array_flip( self::hosts() ) );
		if ( count( $keep ) !== count( $state ) ) {
			update_option( self::KEYS, $keep, false );
		}
		return array();
	}

	/**
	 * What a refresh did, for people: [class, text] lines.
	 *
	 * @param array<string, true|WP_Error> $done Domain => result.
	 * @return array<int, array{0:string, 1:string}>
	 */
	public static function refresh_lines( $done ) {
		$lines = array();
		$state = self::state();
		foreach ( $done as $host => $result ) {
			if ( is_wp_error( $result ) ) {
				/* translators: 1: domain, 2: error */
				$lines[] = array( 'error', sprintf( __( '%1$s: the keys could not be fetched (%2$s). The keys fetched before are kept.', 'scrapelock' ), $host, $result->get_error_message() ) );
			} else {
				$count = empty( $state[ $host ]['keys'] ) ? 0 : count( (array) $state[ $host ]['keys'] );
				/* translators: 1: domain, 2: number of keys */
				$lines[] = array( 'success', sprintf( _n( '%1$s: %2$s key fetched.', '%1$s: %2$s keys fetched.', $count, 'scrapelock' ), $host, number_format_i18n( $count ) ) );
			}
		}
		return $lines;
	}

	/**
	 * Labels of the reasons a signature is not accepted (WP-CLI verify).
	 *
	 * @return array<string, string>
	 */
	public static function error_labels() {
		return array(
			'no_signature'        => __( 'no Signature-Input and Signature headers', 'scrapelock' ),
			'no_sodium'           => __( 'Ed25519 is not available in this PHP', 'scrapelock' ),
			'bad_header'          => __( 'Signature-Input or Signature is not a valid structured header', 'scrapelock' ),
			'no_tag'              => __( 'no signature with the tag "web-bot-auth"', 'scrapelock' ),
			'bad_params'          => __( 'created, expires or keyid missing or of the wrong type', 'scrapelock' ),
			'alg'                 => __( 'an algorithm other than ed25519', 'scrapelock' ),
			'not_yet'             => __( 'created in the future', 'scrapelock' ),
			'expired'             => __( 'the signature has expired', 'scrapelock' ),
			'too_long'            => __( 'the validity (expires - created) is too long or negative', 'scrapelock' ),
			'bad_component'       => __( 'a covered component this check does not support', 'scrapelock' ),
			'missing_component'   => __( 'a covered component is missing from the request', 'scrapelock' ),
			'authority_uncovered' => __( '@authority is not covered by the signature', 'scrapelock' ),
			'wrong_authority'     => __( '@authority does not match this site\'s address', 'scrapelock' ), // 3.14.0 review fix.
			'target_uncovered'    => __( 'neither @path, @target-uri nor @request-target is covered by the signature', 'scrapelock' ), // 3.14.0 review fix.
			'no_agent'            => __( 'no Signature-Agent header', 'scrapelock' ),
			'agent_uncovered'     => __( 'Signature-Agent is not covered by the signature', 'scrapelock' ),
			'bad_agent'           => __( 'Signature-Agent is not an https address', 'scrapelock' ),
			'agent_off'           => __( 'the agent is not turned on, or its keys were not fetched', 'scrapelock' ),
			'unknown_key'         => __( 'the keyid is not among the agent\'s keys', 'scrapelock' ),
			'bad_signature'       => __( 'the signature does not match', 'scrapelock' ),
			'replay'              => __( 'the nonce or the signature was used before (a replayed request)', 'scrapelock' ),
		);
	}
}
