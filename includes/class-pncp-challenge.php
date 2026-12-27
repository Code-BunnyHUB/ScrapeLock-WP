<?php
/**
 * 3.14.0: the challenge page for suspicious clients (an interstitial, in the manner of Anubis).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * A suspicious client (an address in a data center, a bad reputation, browser headers that do not fit its
 * User-Agent, an address in the CrowdSec list; "strict": also no browser headers at all) gets a small page instead of
 * the content, with status 429 and "no-store". Its script fetches a challenge from admin-ajax.php, which only a real
 * browser answers without effort:
 *
 * - a puzzle: a few words and an empty element styled by a stylesheet made for this challenge. The words the page
 *   shows (innerText, which needs a layout engine: the rules hide words by class, position, attribute and with
 *   overrides) and the width of the element (calc() over a custom property) are part of the proof of work, so a
 *   script that reads the HTML without a CSS engine computes the wrong answer;
 * - a proof of work over that value (sha256, 4 leading zero hex digits, "strict" 5);
 * - a wait: the answer is refused sooner than WAIT_MS after the challenge was given;
 * - checks of the browser itself (navigator.webdriver, a 2D canvas, the languages, the event loop answering), which
 *   stop off-the-shelf automation, not a script that knows them.
 *
 * The challenge is signed (HMAC with the WordPress salts, TTL seconds, bound to the network of the address, IPv4
 * /24, IPv6 /48, to the User-Agent and to the page), each answer is accepted once, and a right one gives a cookie
 * for COOKIE_HOURS hours, bound to the network and the User-Agent (and the human check's cookies, when it is on).
 *
 * What it is not: proof of a person. A real browser driven by a script (Playwright, Puppeteer with the automation
 * flag hidden) passes, as a person does. The goal is cost: a script needs a browser and seconds for every network
 * and User-Agent, and a few hours later again.
 *
 * Never for: verified search engines and AI search bots, signed-in users, "Always allowed" IPs and User-Agents, the
 * payment gateways' callbacks, private URLs, feeds, sitemaps, robots.txt and the site's metadata files, the REST API,
 * admin-ajax.php, static files, 404 pages, prefetches, the WooCommerce cart / checkout / account pages and the paths
 * of the exclusion list. Off by default.
 *
 * Page caches: WordPress decides for the pages it builds; the pre-cache check (PNCP_Precheck_Runtime::challenge())
 * decides for cached pages with what costs nothing there, the browser headers (no data-center list, no reputation:
 * those need a lookup), and serves the same page, stored in its configuration.
 */
final class PNCP_Challenge {

	/**
	 * The cookie of a client that passed: "expiry.signature.signature-for-the-pre-cache-check".
	 */
	const COOKIE = 'pncp_chk';

	/**
	 * The admin-ajax action (GET: a challenge, POST: an answer).
	 */
	const ACTION = 'pncp_chk';

	/**
	 * Seconds a challenge stays valid.
	 */
	const TTL = 120;

	/**
	 * Milliseconds the answer must wait after the challenge was given: normal, strict.
	 */
	const WAIT_MS = array(
		'n' => 1500,
		's' => 3000,
	);

	/**
	 * Proof-of-work difficulty (leading zero hex digits): normal, strict. Filter `pncp_challenge_difficulty`.
	 */
	const DIFFICULTY = array(
		'n' => 4,
		's' => 5,
	);

	/**
	 * Hours the cookie stays valid: normal, strict. Filter `pncp_challenge_cookie_hours`.
	 */
	const COOKIE_HOURS = array(
		'n' => 4,
		's' => 1,
	);

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
		add_filter( 'pncp_precheck_config', array( __CLASS__, 'precheck_config' ) );
	}

	/**
	 * Is the challenge on (and the plugin)?
	 *
	 * @param array<string, mixed>|null $s Settings (null = the current ones).
	 * @return bool
	 */
	public static function enabled( $s = null ) {
		$s = null === $s ? PNCP_Options::get() : $s;
		return ! empty( $s['enabled'] ) && ! empty( $s['challenge'] );
	}

	/**
	 * The level: 'n' (normal) or 's' (strict).
	 *
	 * @param array<string, mixed>|null $s Settings.
	 * @return string
	 */
	public static function level( $s = null ) {
		$s = null === $s ? PNCP_Options::get() : $s;
		return isset( $s['challenge_level'] ) && 'strict' === $s['challenge_level'] ? 's' : 'n';
	}

	/**
	 * The difficulty of a level (1–6).
	 *
	 * @param string $level 'n' or 's'.
	 * @return int
	 */
	public static function difficulty( $level ) {
		$level = 's' === $level ? 's' : 'n';
		return max( 1, min( 6, (int) apply_filters( 'pncp_challenge_difficulty', self::DIFFICULTY[ $level ], 's' === $level ? 'strict' : 'normal' ) ) );
	}

	/**
	 * Seconds the cookie of a level stays valid.
	 *
	 * @param string $level 'n' or 's'.
	 * @return int
	 */
	public static function cookie_seconds( $level ) {
		$level = 's' === $level ? 's' : 'n';
		$hours = (float) apply_filters( 'pncp_challenge_cookie_hours', self::COOKIE_HOURS[ $level ], 's' === $level ? 'strict' : 'normal' );
		return max( 300, min( 7 * DAY_IN_SECONDS, (int) round( $hours * HOUR_IN_SECONDS ) ) );
	}

	/* ---------- The decision (WordPress) ---------- */

	/**
	 * After the page check passed (PNCP_Bots::page_guard()): the challenge page for a suspicious client. Only for a
	 * request check() let through as an ordinary visitor ('passed'): not for what it exempts (verified crawlers,
	 * staff, allowed IPs, webhooks, private URLs, prefetches, static files…).
	 *
	 * @param string $why Why check() let the request through (PNCP_Bots::$passed).
	 */
	public static function guard( $why ) {
		if ( 'passed' !== $why || ! self::enabled() ) {
			return;
		}
		$s  = PNCP_Options::get();
		$ip = PNCP_Ip::client_ip();
		if ( ! self::applies( $s, $ip ) ) {
			return;
		}
		$signals = self::signals( $ip, $s );
		if ( ! $signals ) {
			return;
		}
		if ( PNCP_Options::monitoring( $s ) ) {
			PNCP_Log::add( 'challenge', PNCP_Log::MONITOR_CODE, $ip ); // "Monitor only": would be challenged.
			return;
		}
		PNCP_Log::add( 'challenge', 429, $ip );
		self::render();
	}

	/**
	 * Over the stricter limit of the human check (429 rate_unverified): the challenge page instead of the bare 429,
	 * so a person whose browser had not done the human check yet gets through by waiting a few seconds (passing it
	 * also gives the human check's cookie). Not when the client already has the challenge cookie: then the 429 stays
	 * (no loop). The request is already logged as rate_unverified.
	 *
	 * @param array{code:int, reason:string} $verdict The refusal.
	 */
	public static function instead( $verdict ) {
		if ( 429 !== (int) $verdict['code'] || 'rate_unverified' !== $verdict['reason'] || ! self::enabled() || ! PNCP_Human::enabled() ) {
			return;
		}
		$s  = PNCP_Options::get();
		$ip = PNCP_Ip::client_ip();
		if ( self::applies( $s, $ip ) ) {
			self::render();
		}
	}

	/**
	 * Can this request get the challenge page at all? A GET / HEAD page view of a visitor who is not signed in,
	 * has no valid challenge cookie, does not claim to be a search engine and is not on an "Always allowed" list,
	 * outside the excluded paths.
	 *
	 * @param array<string, mixed> $s  Settings.
	 * @param string               $ip IP.
	 * @return bool
	 */
	public static function applies( $s, $ip ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( '' === $ip || ! in_array( $method, array( 'GET', 'HEAD' ), true ) || is_user_logged_in() || self::verified( $ip ) ) {
			return false;
		}
		// 3.14.0 review fix: a signed agent whose signature verified, or a crawler Pay per crawl allows or knows by its
		// token, is never challenged (also not instead of a 429).
		if ( PNCP_Bots::$vouched ) {
			return false;
		}
		if ( is_feed() || is_404() || is_robots() || is_favicon() || is_embed() || is_trackback() || is_preview() || PNCP_Bots::is_prefetch() || PNCP_Bots::is_static_request() || PNCP_Bots::is_metadata_request() || PNCP_Bots::is_shop_transaction_page() ) {
			return false;
		}
		// A shared CDN address ("Real visitor IP" not set): every visitor has it, so its signals are no one's.
		if ( PNCP_Ip::is_cdn_edge( $ip ) ) {
			return false;
		}
		$ua = PNCP_Bots::user_agent();
		// A search engine that could not be verified (a DNS failure) is never challenged; a fake one is refused by
		// "Block fake search engines" before this.
		if ( '' !== PNCP_Bots::claimed_crawler( $ua ) ) {
			return false;
		}
		// "Always allowed": an entry pinned to addresses (UA@CIDR), an allowed AI search bot or a plugin's service bot
		// never; a User-Agent alone (anyone can send "facebookexternalhit") only with "strict".
		if ( '' !== $ua ) {
			$plugin_bot = PNCP_Plugin_Bots::match( $ua, $ip );
			if ( null !== $plugin_bot || PNCP_Bots::ua_in_list( $ua, PNCP_Options::allowed_ai_search() ) || PNCP_Bots::allow_list_match_pinned( $ua, $ip, $s ) || PNCP_Bots::preview_pinned( $ua, $ip ) ) {
				return false;
			}
			if ( 's' !== self::level( $s ) && PNCP_Bots::allow_list_match( $ua, $ip, $s ) ) {
				return false;
			}
		}
		return ! self::path_excluded( PNCP_Private_Urls::relative_path( '/' . ltrim( PNCP_Bots::request_path(), '/' ) ), self::exclusions( $s ) );
	}

	/**
	 * The signs that make this client suspicious ([] = none): those of the human check (PNCP_Human::suspicion(): a
	 * data center, a bad reputation, browser headers that do not fit the User-Agent) and the CrowdSec list;
	 * "strict" also no browser headers at all (no Accept-Language, or a User-Agent that is not a browser's).
	 *
	 * @param string               $ip IP.
	 * @param array<string, mixed> $s  Settings.
	 * @return string[]
	 */
	public static function signals( $ip, $s ) {
		$out = array();
		$ua  = PNCP_Bots::user_agent();
		if ( '' !== PNCP_Ip::datacenter( $ip ) ) {
			$out[] = 'datacenter';
		}
		if ( PNCP_Reputation::suspect( $ip ) ) {
			$out[] = 'reputation';
		}
		if ( '' !== PNCP_Bots::fake_browser( $ua ) || '' !== PNCP_Bots::header_mismatch( $ua, PNCP_Bots::request_headers(), PNCP_Bots::visitor_https() ) ) {
			$out[] = 'headers';
		}
		if ( 'off' !== (string) ( isset( $s['crowdsec_mode'] ) ? $s['crowdsec_mode'] : 'off' ) && PNCP_Crowdsec::listed( $ip ) ) {
			$out[] = 'crowdsec';
		}
		if ( 's' === self::level( $s ) ) {
			$lang = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
			if ( '' === trim( $lang ) || 0 !== strpos( $ua, 'Mozilla/' ) ) {
				$out[] = 'no_browser';
			}
		}
		return (array) apply_filters( 'pncp_challenge_signals', $out, $ip );
	}

	/**
	 * The paths of the exclusion list.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return string[]
	 */
	public static function exclusions( $s ) {
		return isset( $s['challenge_exclude'] ) ? PNCP_Options::parse_list( (string) $s['challenge_exclude'] ) : array();
	}

	/**
	 * Does a path (relative to the site) match one of the patterns? "*" means anything; a trailing slash does not
	 * matter; no case. The same code is in PNCP_Precheck_Runtime::challenge_excluded().
	 *
	 * @param string   $path     Path, e.g. /shop/item/.
	 * @param string[] $patterns Patterns, e.g. /shop/*.
	 * @return bool
	 */
	public static function path_excluded( $path, $patterns ) {
		$path = strtolower( '/' . ltrim( (string) $path, '/' ) );
		$path = '/' === $path ? '/' : rtrim( $path, '/' );
		foreach ( $patterns as $pattern ) {
			$pattern = strtolower( trim( (string) $pattern ) );
			if ( '' === $pattern ) {
				continue;
			}
			$pattern = '*' === $pattern[0] ? $pattern : '/' . ltrim( $pattern, '/' );
			$pattern = '/' === $pattern ? '/' : rtrim( $pattern, '/' );
			if ( preg_match( '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '$#', $path ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- The page ---------- */

	/**
	 * Sends the challenge page (status 429, never stored by a browser, a CDN or a page cache) and ends the request.
	 */
	public static function render() {
		PNCP_Bots::no_cache(); // DONOTCACHEPAGE, nocache_headers(), LiteSpeed, Cloudflare APO.
		if ( ! headers_sent() ) {
			status_header( 429 );
			foreach ( self::headers() as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' !== $method ) {
			echo self::shell(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built in shell(): every value escaped there.
		}
		exit;
	}

	/**
	 * The headers of the challenge page (also those of the pre-cache check's copy). 429: a search engine that ever
	 * got it (it never should) retries later and keeps the page indexed, where a 403 may drop it.
	 *
	 * @return array<string, string>
	 */
	public static function headers() {
		return array(
			'Content-Type'                 => 'text/html; charset=utf-8',
			'Cache-Control'                => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'CDN-Cache-Control'            => 'no-store',
			'Cloudflare-CDN-Cache-Control' => 'no-store',
			'Surrogate-Control'            => 'no-store',
			'X-LiteSpeed-Cache-Control'    => 'no-cache',
			'X-Robots-Tag'                 => 'noindex, nofollow',
			'Referrer-Policy'              => 'same-origin',
			'X-Frame-Options'              => 'DENY',
		);
	}

	/**
	 * The challenge page: the same for every visitor (nothing of the request in it), so the pre-cache check can keep a
	 * copy. The script (assets/js/challenge.js) is inline: it must work where the plugin's folder is not served
	 * (Stealth) and before WordPress loads.
	 *
	 * @return string
	 */
	public static function shell() {
		static $memo = array();
		$locale = get_locale();
		if ( isset( $memo[ $locale ] ) ) {
			return $memo[ $locale ];
		}
		$js       = (string) file_get_contents( PNCP_DIR . 'assets/js/challenge.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the plugin itself.
		$messages = array(
			'busy'    => __( 'Checking your browser. This takes a few seconds…', 'scrapelock' ),
			'done'    => __( 'Done. Loading the page…', 'scrapelock' ),
			'fail'    => __( 'The check did not succeed. Please try again.', 'scrapelock' ),
			'cookies' => __( 'The check succeeded, but the page still asks for it: your browser seems to refuse cookies from this site. Allow them and try again.', 'scrapelock' ),
			'old'     => __( 'Your browser is too old for this check. Please use a current browser.', 'scrapelock' ),
		);
		$data = '';
		foreach ( $messages as $key => $text ) {
			$data .= sprintf( ' data-msg-%s="%s"', esc_attr( $key ), esc_attr( $text ) );
		}
		$css  = 'html{color-scheme:light dark}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f6f7f7;color:#1d2327}';
		$css .= 'main{max-width:34rem;margin:12vh auto;padding:1.5rem;background:#fff;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.15)}';
		$css .= 'h1{font-size:1.4rem;margin:0 0 .75rem}button{font:inherit;padding:.5rem 1rem;cursor:pointer}';
		$css .= '@media (prefers-color-scheme:dark){body{background:#1d2327;color:#f0f0f1}main{background:#2c3338}}';
		$html  = '<!DOCTYPE html>' . "\n" . '<html lang="' . esc_attr( (string) get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8">';
		$html .= '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">';
		$html .= '<title>' . esc_html__( 'One moment, please', 'scrapelock' ) . '</title><style>' . $css . '</style></head><body>';
		$html .= '<main id="pncp-chk" data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"' . $data . '>';
		$html .= '<h1>' . esc_html__( 'One moment, please', 'scrapelock' ) . '</h1>';
		$html .= '<p>' . esc_html__( 'This site checks that visitors use a real browser before it shows its pages. It happens only now and then, and nothing is asked of you.', 'scrapelock' ) . '</p>';
		$html .= '<p id="pncp-chk-status" role="status" aria-live="polite">' . esc_html( $messages['busy'] ) . '</p>';
		$html .= '<noscript><p><strong>' . esc_html__( 'JavaScript is turned off.', 'scrapelock' ) . '</strong> ' . esc_html__( 'This check needs JavaScript: turn it on for this site and reload the page. If you cannot, please contact the site owner.', 'scrapelock' ) . '</p></noscript>';
		$html .= '<p id="pncp-chk-retry" hidden><button type="button">' . esc_html__( 'Try again', 'scrapelock' ) . '</button></p>';
		$html .= '</main><script>' . $js . '</script></body></html>';
		$memo[ $locale ] = $html;
		return $html;
	}

	/* ---------- Challenge, answer, cookie ---------- */

	/**
	 * The signing key (the WordPress salts: no option read).
	 *
	 * @return string
	 */
	private static function key() {
		return wp_salt( 'auth' ) . 'pncp-challenge';
	}

	/**
	 * The raw User-Agent, as the pre-cache check sees it (only hashed).
	 *
	 * @return string
	 */
	private static function raw_ua() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only hashed, as the pre-cache check hashes it.
	}

	/**
	 * The network an address is bound to: IPv4 /24, IPv6 /48 (the address itself when it is not one).
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	private static function net( $ip ) {
		$net = PNCP_Ip::network_key( $ip );
		return '' !== $net ? $net : (string) $ip;
	}

	/**
	 * Milliseconds since the epoch.
	 *
	 * @return int
	 */
	private static function now_ms() {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * The signature of a challenge: the site, the network, the User-Agent and the page.
	 *
	 * @param string $data "1.ms.level.difficulty.nonce".
	 * @param string $ip   IP.
	 * @param string $path The page (path and query).
	 * @return string
	 */
	private static function sign( $data, $ip, $path ) {
		return hash_hmac( 'sha256', 't|' . $data . '|' . self::net( $ip ) . '|' . md5( self::raw_ua() ) . '|' . md5( (string) $path ), self::key() );
	}

	/**
	 * A new challenge: "1.ms.level.difficulty.nonce.signature".
	 *
	 * @param string   $ip    IP.
	 * @param string   $path  The page it is for.
	 * @param string   $level 'n' or 's'.
	 * @param int|null $ms    When it is given (milliseconds; null = now). For the tests.
	 * @return string
	 */
	public static function token( $ip, $path, $level, $ms = null ) {
		$level = 's' === $level ? 's' : 'n';
		$data  = '1.' . ( null === $ms ? self::now_ms() : (int) $ms ) . '.' . $level . '.' . self::difficulty( $level ) . '.' . wp_generate_password( 16, false, false );
		return $data . '.' . self::sign( $data, $ip, $path );
	}

	/**
	 * The parts of a well-formed challenge, or null.
	 *
	 * @param string $token Challenge.
	 * @return array{ms:int, level:string, difficulty:int, nonce:string, data:string, sig:string}|null
	 */
	public static function parse( $token ) {
		if ( ! preg_match( '/^1\.([0-9]{10,15})\.([ns])\.([1-6])\.([A-Za-z0-9]{16})\.([0-9a-f]{64})$/', (string) $token, $m ) ) {
			return null;
		}
		return array(
			'ms'         => (int) $m[1],
			'level'      => $m[2],
			'difficulty' => (int) $m[3],
			'nonce'      => $m[4],
			'data'       => '1.' . $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4],
			'sig'        => $m[5],
		);
	}

	/**
	 * The puzzle of a challenge, made again from its nonce (nothing is stored): the HTML, the stylesheet, and the
	 * value a browser computes from them (the words it shows, "|", the width in CSS pixels of the empty element).
	 *
	 * @param string $nonce The challenge's nonce.
	 * @return array{html:string, css:string, answer:string}
	 */
	public static function puzzle( $nonce ) {
		$bytes = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$bytes .= hash_hmac( 'sha256', 'pz|' . $i . '|' . $nonce, self::key(), true );
		}
		$pos  = 0;
		$next = static function () use ( $bytes, &$pos ) {
			$byte = ord( $bytes[ $pos % strlen( $bytes ) ] );
			++$pos;
			return $byte;
		};
		$hex  = static function ( $n ) use ( $next ) {
			$out = '';
			for ( $i = 0; $i < $n; $i++ ) {
				$out .= sprintf( '%02x', $next() );
			}
			return $out;
		};
		$id      = 'q' . $hex( 4 );
		$letters = 'abcdefghijkmnopqrstuvwxyz';
		$count   = 8;
		$words   = array();
		$kinds   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$len  = 4 + $next() % 3;
			$word = '';
			for ( $j = 0; $j < $len; $j++ ) {
				$word .= $letters[ $next() % strlen( $letters ) ];
			}
			$words[] = $word;
			// 0 shown; 1 hidden by its class; 2 hidden by its position; 3 hidden by an attribute; 4 shown: hidden by
			// its class, shown again by a rule that weighs more.
			$kinds[] = $next() % 5;
		}
		$shown = count(
			array_filter(
				$kinds,
				static function ( $k ) {
					return in_array( $k, array( 0, 4 ), true );
				}
			)
		);
		if ( $shown < 2 ) {
			$kinds[0] = 0;
			$kinds[1] = 4;
		} elseif ( $count - $shown < 2 ) {
			$kinds[ $count - 2 ] = 1;
			$kinds[ $count - 1 ] = 3;
		}
		$rules   = array();
		$spans   = array();
		$visible = array();
		foreach ( $words as $i => $word ) {
			$class = 'k' . $hex( 3 );
			$attr  = '';
			switch ( $kinds[ $i ] ) {
				case 1:
					$rules[] = '.' . $class . '{display:none}';
					break;
				case 2:
					$rules[] = '#' . $id . ' .w>span:nth-child(' . ( $i + 1 ) . '){display:none}';
					break;
				case 3:
					$value   = $hex( 2 );
					$attr    = ' data-v="' . $value . '"';
					$rules[] = '#' . $id . ' [data-v="' . $value . '"]{display:none}';
					break;
				case 4:
					$rules[] = '.' . $class . '{display:none}';
					$rules[] = '#' . $id . ' .w .' . $class . '{display:inline}';
					break;
			}
			if ( in_array( $kinds[ $i ], array( 0, 4 ), true ) ) {
				$visible[] = $word;
			}
			$spans[] = '<span class="' . $class . '"' . $attr . '>' . $word . '</span>';
		}
		$a = 3 + $next() % 17;
		$k = 2 + $next() % 8;
		$b = 1 + $next() % 40;
		// Rules that look like they matter and do not: an element that is not there, a custom property of another one.
		$rules[] = '#' . $id . ' .w>em{display:none}';
		$rules[] = '#' . $id . ' .x' . $hex( 2 ) . '{--a:' . ( 20 + $next() % 50 ) . 'px}';
		$rules[] = '#' . $id . '{--a:' . $a . 'px;position:absolute;left:-10000px;top:0;width:3000px;overflow:hidden}';
		$rules[] = '#' . $id . ' .w{display:block;margin:0;white-space:normal}';
		$rules[] = '#' . $id . ' .z{display:inline-block;height:1px;padding:0;border:0;margin:0;width:calc(var(--a) * ' . $k . ' + ' . $b . 'px)}';
		// In an order of their own each time (the weights of the selectors decide, not the order).
		$order = array();
		foreach ( $rules as $i => $rule ) {
			$order[ $i ] = $next() * 256 + $next();
		}
		asort( $order );
		$keep = array();
		foreach ( array_keys( $order ) as $i ) {
			$keep[] = $rules[ $i ];
		}
		return array(
			'html'   => '<div id="' . $id . '" aria-hidden="true"><p class="w">' . implode( ' ', $spans ) . '</p><i class="z"></i></div>',
			'css'    => implode( "\n", $keep ),
			'answer' => implode( ' ', $visible ) . '|' . ( $a * $k + $b ),
		);
	}

	/**
	 * Checks an answer: '' when it is right, else why not (format, signature, expired, early, env, work, spent).
	 *
	 * @param string $token  Challenge.
	 * @param string $path   The page it was given for.
	 * @param string $answer The number found.
	 * @param string $env    The browser's checks (JSON).
	 * @param string $ip     IP.
	 * @param int    $now_ms Now (milliseconds).
	 * @return string
	 */
	public static function check_answer( $token, $path, $answer, $env, $ip, $now_ms ) {
		$t = self::parse( $token );
		if ( null === $t || ! preg_match( '/^[0-9]{1,12}$/', (string) $answer ) || '' === (string) $path || '/' !== substr( (string) $path, 0, 1 ) ) {
			return 'format';
		}
		if ( ! hash_equals( self::sign( $t['data'], $ip, $path ), $t['sig'] ) ) {
			return 'signature';
		}
		$age = (int) $now_ms - $t['ms'];
		if ( $age > self::TTL * 1000 || $age < -5000 ) {
			return 'expired';
		}
		if ( $age < self::WAIT_MS[ $t['level'] ] ) {
			return 'early';
		}
		if ( '' !== self::env_problem( $env ) ) {
			return 'env';
		}
		$puzzle = self::puzzle( $t['nonce'] );
		if ( 0 !== strpos( hash( 'sha256', $token . '|' . $puzzle['answer'] . '|' . $answer ), str_repeat( '0', $t['difficulty'] ) ) ) {
			return 'work';
		}
		return self::spend( $t['nonce'] ) ? '' : 'spent';
	}

	/**
	 * What is wrong with the browser's own checks ('' = nothing): automation that says so (navigator.webdriver), no
	 * 2D canvas, no language, an event loop that never answered. A script can send the right values: these stop
	 * ready-made automation, not a script written against them. The notification permission that contradicts itself
	 * (headless Chrome's "denied" with a "prompt" state), WebGL and the plugins are sent but never refused: privacy
	 * settings, phones and browsers without a GPU give the same values, and a person must never be locked out.
	 *
	 * @param string $json JSON from the script.
	 * @return string
	 */
	public static function env_problem( $json ) {
		$e = strlen( (string) $json ) <= 1000 ? json_decode( (string) $json, true ) : null;
		if ( ! is_array( $e ) ) {
			return 'missing';
		}
		foreach ( array( 'wd', 'cv', 'lg', 'el' ) as $key ) {
			if ( ! isset( $e[ $key ] ) || ! is_numeric( $e[ $key ] ) ) {
				return 'missing';
			}
		}
		if ( 0 !== (int) $e['wd'] ) {
			return 'webdriver';
		}
		if ( 1 !== (int) $e['cv'] ) {
			return 'canvas';
		}
		if ( (int) $e['lg'] < 1 ) {
			return 'languages';
		}
		if ( (float) $e['el'] <= 0 || (float) $e['el'] > 5000 ) {
			return 'event_loop';
		}
		return '';
	}

	/**
	 * Marks a challenge as answered, in one atomic step where the store allows it: true only the first time.
	 *
	 * @param string $nonce The challenge's nonce.
	 * @return bool
	 */
	private static function spend( $nonce ) {
		return PNCP_Log::cache_add( 'pncp_chu_' . md5( $nonce ), 1, self::TTL + 10 );
	}

	/**
	 * The cookie value for a client: "expiry.signature.signature-for-the-pre-cache-check" ('-' when the pre-cache
	 * check is not used).
	 *
	 * @param string $ip      IP.
	 * @param int    $seconds How long it stays valid.
	 * @return string
	 */
	public static function cookie_value( $ip, $seconds ) {
		$expires = time() + (int) $seconds;
		$pc      = PNCP_Precheck::wanted() ? hash_hmac( 'sha256', $expires . '|' . self::net( $ip ) . '|' . md5( self::raw_ua() ), self::pc_key() ) : '-';
		return $expires . '.' . hash_hmac( 'sha256', 'v|' . $expires . '|' . self::net( $ip ) . '|' . md5( self::raw_ua() ), self::key() ) . '.' . $pc;
	}

	/**
	 * The key of the cookie's second signature, which the pre-cache check reads from its configuration (it runs
	 * before the WordPress salts are defined). Made from the human check's key of that configuration.
	 *
	 * @return string
	 */
	private static function pc_key() {
		return hash_hmac( 'sha256', 'pncp-challenge', PNCP_Precheck::human_key() );
	}

	/**
	 * Does the request carry a valid challenge cookie for this network and browser? No option, no query.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function verified( $ip ) {
		if ( '' === (string) $ip || empty( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return false;
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || (int) $parts[0] < time() ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', 'v|' . $parts[0] . '|' . self::net( $ip ) . '|' . md5( self::raw_ua() ), self::key() ), $parts[1] );
	}

	/**
	 * admin-ajax: GET = a new challenge for the page in "p", POST = an answer (the cookie). Never cached.
	 */
	public static function ajax() {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		$ip = PNCP_Ip::client_ip();
		if ( ! self::enabled() || '' === $ip ) {
			wp_send_json_error( null, 404 );
		}
		// The human check's allowance per IP (IPv6: per /64) and minute: a person needs two or four requests.
		$tries = PNCP_Log::cache_incr( 'pncp_chq_' . md5( PNCP_Ip::limit_key( $ip ) ) . '_' . (int) floor( time() / MINUTE_IN_SECONDS ), MINUTE_IN_SECONDS );
		if ( $tries > PNCP_Human::max_per_minute() || PNCP_Log::unstored() ) {
			$retry = PNCP_Bots::retry_after();
			header( 'Retry-After: ' . $retry );
			wp_send_json_error( array( 'retry_after' => $retry ), 429 );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:disable WordPress.Security.NonceVerification -- A signed challenge instead of a nonce: the page is never cached, the visitor has no session.
		$path = isset( $_REQUEST['p'] ) ? self::clean_path( esc_url_raw( wp_unslash( $_REQUEST['p'] ) ) ) : '';
		// 3.14.3: esc_url_raw() keeps the %XX of a non-Latin address; sanitize_text_field() removed them and the page of a
		// Greek slug never got a challenge to solve.
		if ( '' === $path ) {
			wp_send_json_error( null, 400 );
		}
		if ( 'POST' !== $method ) {
			$level  = self::level();
			$token  = self::token( $ip, $path, $level );
			$parsed = self::parse( $token );
			$puzzle = self::puzzle( null !== $parsed ? $parsed['nonce'] : '' );
			wp_send_json_success(
				array(
					't'   => $token,
					'd'   => self::difficulty( $level ),
					'w'   => self::WAIT_MS[ $level ],
					'ttl' => self::TTL,
					'h'   => $puzzle['html'],
					's'   => $puzzle['css'],
				)
			);
		}
		$token  = isset( $_POST['t'] ) ? sanitize_text_field( wp_unslash( $_POST['t'] ) ) : '';
		$answer = isset( $_POST['n'] ) ? sanitize_text_field( wp_unslash( $_POST['n'] ) ) : '';
		$env    = isset( $_POST['e'] ) ? sanitize_text_field( wp_unslash( $_POST['e'] ) ) : '';
		// phpcs:enable
		$why = self::check_answer( $token, $path, $answer, $env, $ip, self::now_ms() );
		if ( '' !== $why ) {
			PNCP_Log::add( 'challenge_fail', 403, $ip );
			/**
			 * A challenge answer was refused.
			 *
			 * @param string $why Why: format, signature, expired, early, env, work or spent.
			 * @param string $ip  IP.
			 */
			do_action( 'pncp_challenge_failed', $why, $ip );
			wp_send_json_error( null, 403 );
		}
		// The human check's cap on cookies per network (IPv4 /24, IPv6 /48) and hour, with a count of its own.
		$cap = PNCP_Human::net_cookies_per_hour();
		if ( $cap > 0 && PNCP_Log::cache_incr( 'pncp_chn_' . md5( self::net( $ip ) ) . '_' . (int) floor( time() / HOUR_IN_SECONDS ), HOUR_IN_SECONDS ) > $cap ) {
			$retry = HOUR_IN_SECONDS - time() % HOUR_IN_SECONDS;
			header( 'Retry-After: ' . $retry );
			wp_send_json_error( array( 'retry_after' => $retry ), 429 );
		}
		PNCP_Reputation::record( $ip, 'human' );
		self::count_pass();
		$seconds = self::cookie_seconds( self::level() );
		self::set_cookie( self::COOKIE, self::cookie_value( $ip, $seconds ), $seconds, true );
		// The human check's cookies too (for at most as long): its stricter page limit no longer applies.
		if ( PNCP_Human::enabled() ) {
			$human = min( $seconds, PNCP_Human::cookie_seconds( $ip ) );
			self::set_cookie( PNCP_Human::COOKIE, PNCP_Human::cookie_value( $ip, $human ), $human, false );
			if ( PNCP_Precheck::wanted() ) {
				self::set_cookie( PNCP_Human::PC_COOKIE, PNCP_Human::pc_value( $ip, $human ), $human, false );
			}
		}
		wp_send_json_success();
	}

	/**
	 * A page address from the script: a path (and query) on this site, or ''.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function clean_path( $path ) {
		$path = (string) $path;
		return '' !== $path && '/' === $path[0] && 0 !== strpos( $path, '//' ) && strlen( $path ) <= 2000 ? $path : '';
	}

	/**
	 * Sets a cookie for the site's path.
	 *
	 * @param string $name     Name.
	 * @param string $value    Value.
	 * @param int    $seconds  Lifetime.
	 * @param bool   $httponly Hidden from scripts (the human check's script reads its own).
	 */
	private static function set_cookie( $name, $value, $seconds, $httponly ) {
		setcookie(
			$name,
			$value,
			array(
				'expires'  => time() + (int) $seconds,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl(),
				'httponly' => $httponly,
				'samesite' => 'Lax',
			)
		);
	}

	/* ---------- Figures ---------- */

	/**
	 * One more passed challenge (a counter per hour, kept a day; no row in the Log, which lists refusals).
	 */
	private static function count_pass() {
		PNCP_Log::cache_incr( 'pncp_chp_' . (int) floor( time() / HOUR_IN_SECONDS ), DAY_IN_SECONDS + HOUR_IN_SECONDS );
	}

	/**
	 * Challenges of the last 24 hours: shown and failed (from the Log, also the pre-cache check's), passed (the
	 * counter of count_pass()).
	 *
	 * @return array{shown:int, passed:int, failed:int}
	 */
	public static function stats() {
		$reasons = PNCP_Log::summary_cached( 24, 'blocked' )['value']['reasons'];
		$passed  = 0;
		$hour    = (int) floor( time() / HOUR_IN_SECONDS );
		for ( $i = 0; $i < 24; $i++ ) {
			$passed += (int) PNCP_Log::cache_get( 'pncp_chp_' . ( $hour - $i ) );
		}
		return array(
			'shown'  => isset( $reasons['challenge'] ) ? (int) $reasons['challenge'] : 0,
			'passed' => $passed,
			'failed' => isset( $reasons['challenge_fail'] ) ? (int) $reasons['challenge_fail'] : 0,
		);
	}

	/**
	 * The figures as one line for the Log tab and the setting (escaped HTML; '' while the challenge is off and none).
	 *
	 * @return string
	 */
	public static function stats_html() {
		$n = self::stats();
		if ( ! self::enabled() && 0 === $n['shown'] + $n['passed'] + $n['failed'] ) {
			return '';
		}
		return '<p class="pncp-challenge-stats">' . esc_html(
			sprintf(
				/* translators: 1: challenge pages shown, 2: challenges passed, 3: answers refused */
				__( 'Challenge page, last 24 hours: shown %1$s times, passed %2$s, failed %3$s.', 'scrapelock' ),
				number_format_i18n( $n['shown'] ),
				number_format_i18n( $n['passed'] ),
				number_format_i18n( $n['failed'] )
			)
		) . '</p>';
	}

	/* ---------- The pre-cache check ---------- */

	/**
	 * The pre-cache check's part of its configuration (filter `pncp_precheck_config`): absent while the challenge
	 * is off, so config.json stays as it was. The page is stored in the site's language.
	 *
	 * @param array<string, mixed> $config Configuration.
	 * @return array<string, mixed>
	 */
	public static function precheck_config( $config ) {
		$s = PNCP_Options::stored();
		if ( ! is_array( $config ) || ! self::enabled( $s ) ) {
			return $config;
		}
		$switched = function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() );
		$html     = self::shell();
		if ( $switched ) {
			restore_previous_locale();
		}
		$config['challenge'] = array(
			'cookie'     => self::COOKIE,
			'key'        => self::pc_key(),
			'skip_paths' => array_values( self::exclusions( $s ) ),
			'headers'    => self::headers(),
			'html'       => $html,
		);
		return $config;
	}
}
