<?php
/**
 * 3.16.0: the bot trap: a link that no person can see, hear or reach, and what happens to a program that opens it.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The link has no text, and it sits in a box that is hidden in several ways that do not need each other: the
 * "hidden", "inert" and aria-hidden attributes, an inline style and a rule of its own. Without any style (a strict
 * Content-Security-Policy, an optimizer, Reader mode) an empty link still shows nothing.
 *
 * The address changes every ROTATE days. The one before and the one after are known too: pages stay in caches, and
 * crawlers keep an old robots.txt for a day or more, so each address is in robots.txt a whole period before it is used.
 */
final class PNCP_Trap {

	/**
	 * Seconds an address is used on the pages.
	 */
	const ROTATE = 30 * DAY_IN_SECONDS;

	/**
	 * Option: when and why the self-check turned the trap off (not autoloaded; only read while the trap is off).
	 */
	const OFF = 'pncp_trap_off';

	/**
	 * Option: "yes" when the address may change, "no" when it may not (learn()). Autoloaded, so a page asks no file.
	 */
	const ROTATES = 'pncp_trap_rotates';

	/**
	 * Admin action: hides the notice of the self-check.
	 */
	const DISMISS = 'pncp_trap_notice';

	/**
	 * Was the link printed on this page?
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'guard' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
		add_filter( 'render_block_core/template-part', array( __CLASS__, 'in_footer' ), 99, 2 );
		add_filter( 'wp_nav_menu', array( __CLASS__, 'in_menu' ), 99, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'at_the_end' ), 99 );
		// Nothing may open it by itself: WordPress's speculative loading, WP Rocket's "Preload Links", Flying Pages.
		// instant.page reads data-no-instant on the link.
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( __CLASS__, 'exclude_speculation' ) );
		add_filter( 'rocket_preload_links_exclude_uris', array( __CLASS__, 'exclude_words' ) );
		add_filter( 'option_flying_pages_config_ignore_keywords', array( __CLASS__, 'exclude_words' ) );
		add_action( PNCP_Ip::CRON, array( __CLASS__, 'check' ), 30 ); // Once a day.
		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
			add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'handle_dismiss' ) );
			add_action( 'wp_ajax_health-check-scrapelock-trap', array( __CLASS__, 'ajax_health' ) );
		}
	}

	/* ---------- The address ---------- */

	/**
	 * One address of this site.
	 *
	 * @param int|null $period Period number, null = the address that never changes (used by every version before 3.16.0).
	 * @return string e.g. /cp-a1b2c3d4e5/
	 */
	private static function make( $period ) {
		return '/cp-' . substr( hash_hmac( 'sha256', null === $period ? 'pncp-trap' : 'pncp-trap|' . $period, wp_salt( 'nonce' ) ), 0, 10 ) . '/';
	}

	/**
	 * The current period. Each site changes at a moment of its own.
	 *
	 * @return int
	 */
	private static function period() {
		return (int) floor( ( time() + hexdec( substr( hash_hmac( 'sha256', 'pncp-trap-shift', wp_salt( 'nonce' ) ), 0, 7 ) ) % self::ROTATE ) / self::ROTATE );
	}

	/**
	 * Does the address change? Not where robots.txt is a file, or belongs to another site: the lines in it were added
	 * by hand, and polite crawlers would walk into an address that is not listed there.
	 *
	 * @return bool
	 */
	private static function rotates() {
		/**
		 * Whether the trap's address changes every 30 days.
		 *
		 * @param bool $rotate Yes, unless robots.txt is a file or the site is in a folder (looked at once a day).
		 */
		return (bool) apply_filters( 'pncp_trap_rotate', 'yes' === get_option( self::ROTATES, 'no' ) );
	}

	/**
	 * Looks whether robots.txt is a file, once a day. Until the first time, the address stays that of older versions.
	 */
	public static function learn() {
		$folder = '' !== trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$above  = untrailingslashit( home_url() ) !== untrailingslashit( site_url() ) && @is_file( dirname( ABSPATH ) . '/robots.txt' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- May be outside open_basedir.
		update_option( self::ROTATES, $folder || $above || is_file( ABSPATH . 'robots.txt' ) ? 'no' : 'yes', true );
	}

	/**
	 * The address printed on the pages now.
	 *
	 * @return string e.g. /cp-a1b2c3d4e5/
	 */
	public static function path() {
		return self::make( self::rotates() ? self::period() : null );
	}

	/**
	 * Every address that is a trap now: today's, the one before, the next one, and the one of older versions.
	 *
	 * @return string[]
	 */
	public static function paths() {
		$now = self::period();
		return array( self::make( $now ), self::make( $now - 1 ), self::make( $now + 1 ), self::make( null ) );
	}

	/**
	 * The addresses robots.txt asks crawlers to leave alone.
	 *
	 * @return string[]
	 */
	public static function robots_paths() {
		return self::rotates() ? self::paths() : array( self::make( null ) );
	}

	/**
	 * Is it the trap?
	 *
	 * @param string $path Path of the request, relative to the site.
	 * @return bool
	 */
	public static function is_trap( $path ) {
		$path = strtolower( trailingslashit( (string) $path ) );
		return 0 === strpos( $path, '/cp-' ) && in_array( substr( $path, 0, 15 ), self::paths(), true );
	}

	/* ---------- The link ---------- */

	/**
	 * Whether the link is printed on this page.
	 *
	 * @return bool
	 */
	private static function shown() {
		$s = PNCP_Options::get();
		return ! empty( $s['enabled'] ) && ! empty( $s['trap_enabled'] ) && ! PNCP_Options::user_is_exempt( $s );
	}

	/**
	 * Is this a page a visitor reads (not wp-admin, a feed, an API or an AJAX answer)?
	 *
	 * @return bool
	 */
	private static function on_page() {
		return ! self::$printed && did_action( 'template_redirect' ) && ! is_admin() && ! is_feed() && ! is_embed() && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && self::shown();
	}

	/**
	 * The rule of its own, for the case that something removes the attributes.
	 */
	public static function style() {
		if ( ! self::shown() ) {
			return;
		}
		wp_register_style( 'pncp-trap', false, array(), PNCP_VERSION );
		wp_enqueue_style( 'pncp-trap' );
		wp_add_inline_style( 'pncp-trap', '.pncp-hp{display:none!important}' );
	}

	/**
	 * The hidden link.
	 *
	 * @return string HTML.
	 */
	public static function html() {
		return '<div class="pncp-hp" hidden inert aria-hidden="true" style="display:none!important"><dialog><a href="' . esc_url( home_url( self::path() ) ) . '" class="no-prefetch no-prerender" rel="nofollow noindex" tabindex="-1" aria-hidden="true" data-no-instant data-no-prefetch></a></dialog></div>';
	}

	/**
	 * Puts the link before the last closing tag of a piece of HTML.
	 *
	 * @param string $html HTML.
	 * @param string $tag  Tag name.
	 * @return string
	 */
	private static function put_inside( $html, $tag ) {
		$at = strripos( $html, '</' . $tag . '>' );
		if ( false === $at || '' !== trim( substr( $html, $at + strlen( $tag ) + 3 ) ) ) {
			return $html;
		}
		self::$printed = true;
		return substr( $html, 0, $at ) . self::html() . substr( $html, $at );
	}

	/**
	 * Block themes: inside the footer of the page.
	 *
	 * @param string               $html  The template part.
	 * @param array<string, mixed> $block Block.
	 * @return string
	 */
	public static function in_footer( $html, $block ) {
		$slug = isset( $block['attrs']['slug'] ) ? (string) $block['attrs']['slug'] : '';
		$tag  = isset( $block['attrs']['tagName'] ) ? (string) $block['attrs']['tagName'] : '';
		return is_string( $html ) && ( 'footer' === $tag || false !== strpos( $slug, 'footer' ) ) && self::on_page() ? self::put_inside( $html, 'footer' ) : $html;
	}

	/**
	 * Classic themes: inside the box of the first menu.
	 *
	 * @param string $html The menu.
	 * @param object $args Arguments of wp_nav_menu().
	 * @return string
	 */
	public static function in_menu( $html, $args ) {
		$tag = isset( $args->container ) && is_string( $args->container ) ? $args->container : '';
		return is_string( $html ) && in_array( $tag, array( 'div', 'nav' ), true ) && ! empty( $args->echo ) && did_action( 'wp_head' ) && self::on_page() ? self::put_inside( $html, $tag ) : $html;
	}

	/**
	 * A theme with neither: at the end of the page, as before.
	 */
	public static function at_the_end() {
		if ( self::on_page() ) {
			self::$printed = true;
			echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed HTML, the address goes through esc_url().
		}
	}

	/**
	 * WordPress's speculative loading never preloads the trap.
	 *
	 * @param string[] $paths Paths.
	 * @return string[]
	 */
	public static function exclude_speculation( $paths ) {
		$paths = (array) $paths;
		foreach ( self::paths() as $path ) {
			$paths[] = $path . '*';
		}
		return $paths;
	}

	/**
	 * The same for preloaders that take a list of parts of addresses.
	 *
	 * @param mixed $words List (anything else is left as it is).
	 * @return mixed
	 */
	public static function exclude_words( $words ) {
		return is_array( $words ) ? array_merge( $words, self::paths() ) : $words;
	}

	/* ---------- Whoever opens it ---------- */

	/**
	 * Whoever opens the trap gets blocked (10 minutes the first time, the full time the second time within 24 hours),
	 * unless it can be a person or a real search engine (PNCP_Bots::trap_should_ban()). Everyone gets a page in plain
	 * words with a way home, not a bare "Forbidden".
	 */
	public static function guard() {
		$s = PNCP_Options::get();
		if ( empty( $s['enabled'] ) || empty( $s['trap_enabled'] ) || ! self::is_trap( PNCP_Private_Urls::relative_path( PNCP_Bots::request_path() ) ) ) {
			return;
		}
		PNCP_Bots::no_cache();
		header( 'X-Robots-Tag: noindex, nofollow' );

		$ip  = PNCP_Ip::client_ip();
		$ban = ! self::may_be_person( $ip ) && PNCP_Bots::trap_should_ban( $ip, self::surely_program() );
		// "Monitor only": logged as "would block", no ban, and the request goes on (to the "page not found" page).
		if ( PNCP_Options::monitoring( $s ) ) {
			if ( $ban ) {
				PNCP_Log::add( 'trap', PNCP_Log::MONITOR_CODE, $ip );
			}
			return;
		}
		if ( $ban ) {
			PNCP_Log::add( 'trap', 403, $ip );
			// "Block after 0 violations" = never block: log only.
			if ( (int) $s['ban_strikes'] > 0 ) {
				PNCP_Log::ban( $ip, PNCP_Bots::trap_ban_minutes( $ip, (int) $s['ban_minutes'] ), 'trap' );
			}
		}
		self::page();
	}

	/**
	 * Never a ban: someone who is signed in or passed the human check, and a browser that only fetches ahead.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	private static function may_be_person( $ip ) {
		if ( is_user_logged_in() || PNCP_Human::verified( $ip ) || PNCP_Challenge::verified( $ip ) ) {
			return true;
		}
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) && preg_match( '/prefetch|prerender|preview/i', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) ) ) {
				return true;
			}
		}
		// Safari never says that a person clicked (it sends no Sec-Fetch-User), so its first visits only count, as those
		// of old browsers do (PNCP_Bots::should_ban_on_sight()).
		$ua = PNCP_Bots::user_agent();
		return ! empty( $_SERVER['HTTP_SEC_FETCH_SITE'] ) && empty( $_SERVER['HTTP_SEC_FETCH_USER'] ) && false !== strpos( $ua, 'AppleWebKit/' ) && ! preg_match( '#(?:Chrome|Chromium|CriOS|HeadlessChrome)/#', $ua ) && ! PNCP_Bots::trap_seen_often( $ip );
	}

	/**
	 * A program that only says it is a browser: it names one, but sends no Accept-Language (every browser does), or it
	 * lacks what that browser always sends over HTTPS, or it calls itself "compatible" with one. Before 3.16.0 it was caught at its third visit, and a crawler
	 * opens each address once.
	 *
	 * @return bool
	 */
	private static function surely_program() {
		$ua = PNCP_Bots::user_agent();
		return empty( $_SERVER['HTTP_SEC_FETCH_SITE'] ) && ( empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) || preg_match( '/\(compatible; (?!MSIE)/i', $ua ) || '' !== PNCP_Bots::fake_browser( $ua ) );
	}

	/**
	 * The page for whoever opened it. Ends the request.
	 */
	private static function page() {
		wp_die(
			'<h1>' . esc_html__( 'This page is not for visitors', 'scrapelock' ) . '</h1><p>' . esc_html__( 'You opened a hidden link that only programs find. You did nothing wrong, and there is nothing to read here.', 'scrapelock' ) . '</p><p><a class="button" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Go to the home page', 'scrapelock' ) . '</a></p>',
			esc_html__( 'This page is not for visitors', 'scrapelock' ),
			array( 'response' => 403 )
		);
	}

	/* ---------- Self-check ---------- */

	/**
	 * What the final HTML of a page says about the trap.
	 *
	 * @param string $html HTML as visitors get it.
	 * @return string hidden | visible | old (the link of a version before 3.16.0, from a cache) | none.
	 */
	public static function verdict( $html ) {
		$list = implode(
			'|',
			array_map(
				static function ( $p ) {
					return preg_quote( trim( $p, '/' ), '~' );
				},
				self::paths()
			)
		);
		if ( ! preg_match_all( '~(<div\b[^>]*\bpncp-hp\b[^>]*>\s*(?:<dialog\b[^>]*>\s*)?)?(<a\b[^>]*/(?:' . $list . ')\b[^>]*>)(.*?)</a>~is', (string) $html, $all, PREG_SET_ORDER ) ) {
			return 'none';
		}
		$out = 'hidden';
		foreach ( $all as $m ) {
			if ( '' === $m[1] && false !== strpos( $m[2], 'pncp-hp' ) ) {
				$out = 'old';
				continue;
			}
			$bare = (string) preg_replace( '/=\s*(?:"[^"]*"|\'[^\']*\')/', '', $m[1] );
			$off  = preg_match( '/\shidden(?=[\s=>\/])/i', $bare ) || preg_match( '/display\s*:\s*none/i', $m[1] );
			if ( ! $off || '' !== trim( html_entity_decode( wp_strip_all_tags( $m[3] ), ENT_QUOTES, 'UTF-8' ) ) || preg_match( '/<(?:img|svg|picture)\b/i', $m[3] ) ) {
				return 'visible';
			}
		}
		return $out;
	}

	/**
	 * Once a day, and in Site Health: reads the home page as a visitor gets it. A trap that can be seen is turned off,
	 * and the administrator is told.
	 *
	 * @return string verdict(), "off" (nothing to check) or "error" (the page could not be read).
	 */
	public static function check() {
		$s = PNCP_Options::get();
		if ( empty( $s['enabled'] ) || empty( $s['trap_enabled'] ) ) {
			return 'off';
		}
		self::learn();
		$got = PNCP_Health::fetch( home_url( '/' ), 3 * MB_IN_BYTES, 'page' );
		if ( 200 !== $got['code'] || '' === $got['body'] ) {
			return 'error';
		}
		$verdict = self::verdict( $got['body'] );
		if ( 'visible' === $verdict ) {
			self::turn_off();
		}
		return $verdict;
	}

	/**
	 * Turns the trap off, empties the page cache and tells the administrator (a notice and an email).
	 */
	private static function turn_off() {
		$stored                 = PNCP_Options::stored();
		$stored['trap_enabled'] = 0;
		update_option( PNCP_OPTION, $stored );
		PNCP_Options::flush();
		if ( ! empty( PNCP_Options::get()['trap_enabled'] ) ) {
			return; // Refused (Lockdown): Site Health says it.
		}
		update_option( self::OFF, time(), false );
		pncp_purge_page_cache();
		$title = __( 'The bot trap was turned off because visitors could see it', 'scrapelock' );
		PNCP_Alerts::notify( 'plugin', 'trap_off', $title );
		/* translators: %s: site name */
		wp_mail( get_option( 'admin_email' ), sprintf( __( '[%s] ScrapeLock turned the bot trap off', 'scrapelock' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $title . ".\n\n" . self::advice() . "\n\n" . admin_url( 'options-general.php?page=scrapelock&tab=bots' ) );
	}

	/**
	 * What to look at when the link could be seen.
	 *
	 * @return string
	 */
	private static function advice() {
		return __( 'Something on the site (an optimizer, the theme or a cache) changed the hidden link on the home page. The rest of the protection works as before. Turn the trap on again under “Bots” after you find what changed it.', 'scrapelock' );
	}

	/**
	 * The notice after the self-check turned the trap off.
	 */
	public static function notice() {
		$s = PNCP_Options::get();
		if ( ! empty( $s['trap_enabled'] ) || ! current_user_can( 'manage_options' ) || ! get_option( self::OFF ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>ScrapeLock:</strong> ' . esc_html__( 'The bot trap was turned off because visitors could see it', 'scrapelock' ) . '. ' . esc_html( self::advice() ) . '</p><p><a href="' . esc_url( admin_url( 'options-general.php?page=scrapelock&tab=bots' ) ) . '">' . esc_html__( 'Open the bot settings', 'scrapelock' ) . '</a> | <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ) . '">' . esc_html__( 'Hide this message', 'scrapelock' ) . '</a></p></div>';
	}

	/**
	 * "Hide this message".
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS );
		delete_option( self::OFF );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Site Health's script runs the test through admin-ajax, as the other tests that ask the site for a page.
	 */
	public static function ajax_health() {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( self::health_test() );
	}

	/**
	 * Site Health: is the trap hidden on the home page?
	 *
	 * @return array<string, mixed>
	 */
	public static function health_test() {
		$got = self::check();
		if ( 'visible' === $got ) {
			$still = ! empty( PNCP_Options::get()['trap_enabled'] );
			return PNCP_Health::result( 'trap', $still ? 'critical' : 'recommended', $still ? __( 'Visitors can see the bot trap', 'scrapelock' ) : __( 'The bot trap was turned off because visitors could see it', 'scrapelock' ), $still ? __( 'The site is locked, so ScrapeLock could not turn it off. Unlock it and turn off “Bot trap” under “Bots”.', 'scrapelock' ) : self::advice(), 'bots' );
		}
		if ( 'off' === $got ) {
			return PNCP_Health::result( 'trap', 'good', __( 'The bot trap is off', 'scrapelock' ), __( 'There is no hidden link on the pages, so there is nothing to check.', 'scrapelock' ) );
		}
		if ( 'error' === $got ) {
			return PNCP_Health::result( 'trap', 'recommended', __( 'The bot trap could not be checked', 'scrapelock' ), __( 'The site could not read its own home page. See “ScrapeLock self-request test” for the reason.', 'scrapelock' ) );
		}
		if ( 'old' === $got ) {
			return PNCP_Health::result( 'trap', 'recommended', __( 'The cache still has pages with the old bot trap', 'scrapelock' ), __( 'The home page comes from a cache and is older than the last update of ScrapeLock. Empty the page cache and the CDN cache.', 'scrapelock' ) );
		}
		if ( 'none' === $got ) {
			return PNCP_Health::result( 'trap', 'good', __( 'The home page has no bot trap', 'scrapelock' ), __( 'Visitors see nothing, but bots are not caught there either: the page may be older than the setting, or an optimizer removes the hidden link.', 'scrapelock' ) );
		}
		return PNCP_Health::result( 'trap', 'good', __( 'The bot trap is hidden from visitors', 'scrapelock' ), __( 'ScrapeLock read the home page as a visitor gets it: the link has no text and is hidden. This is checked once a day too.', 'scrapelock' ) );
	}
}
