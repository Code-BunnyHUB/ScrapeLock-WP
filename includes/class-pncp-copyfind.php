<?php
/**
 * 3.14.0: find where the site's articles were copied, and prepare DMCA notices.
 *
 * Each published post of the chosen post types gets a "fingerprint": a few distinctive phrases of its own text
 * (never quotes, code or boilerplate), kept in post meta and updated when the post is saved, never on a visitor's
 * request. The "Find copies" page (Tools) lists them with links that open the exact-phrase search on Google, Bing
 * or DuckDuckGo in the owner's own browser: the plugin itself searches nothing by default.
 *
 * Optional (off by default): with the owner's own Google Programmable Search key, a weekly scheduled event searches
 * the fingerprints, leaves out the site's own domains and the allow list, and records the pages found ("findings",
 * capped). Strict limits per run and per day, and a pause after errors.
 *
 * For a finding the owner can prepare a DMCA notice (text only: nothing is sent) and, on a click, look up the abuse
 * contacts of the domain and its hosting through RDAP (rdap.org).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fingerprints, findings, the optional search and the notice text.
 */
final class PNCP_Copyfind {

	/**
	 * Post meta of the fingerprint: array{v:int, h:string, p:string[], t:int}.
	 */
	const META = '_pncp_fingerprint';

	/**
	 * Version of the fingerprints: an older one is computed again when it is needed (3.14.3: 2, phrases that end in
	 * a letter such as Greek η, λ or π are no longer lost).
	 */
	const VERSION = 2;

	/**
	 * The settings (not autoloaded: read only in wp-admin, the scheduled event and WP-CLI).
	 */
	const SETTINGS = 'pncp_copyfind';

	/**
	 * The search API key (not autoloaded, never printed back in full, never exported).
	 */
	const KEY = 'pncp_copyfind_key';

	/**
	 * The findings: array{n:int, rows: array<int, array>} (not autoloaded).
	 */
	const FINDINGS = 'pncp_copyfind_findings';

	/**
	 * The state of the automatic search: cursor, quota of the day, pause (not autoloaded).
	 */
	const STATE = 'pncp_copyfind_state';

	/**
	 * The weekly scheduled event (the name is repeated as a literal in scrapelock.php and uninstall.php).
	 */
	const CRON = 'pncp_copyfind_scan';

	/**
	 * Findings kept at most (the oldest ignored or removed ones go first).
	 */
	const MAX_FINDINGS = 500;

	/**
	 * Hard limits of the automatic search: queries per run, queries per day (Google's free tier is 100 a day).
	 */
	const MAX_PER_RUN = 50;
	const MAX_PER_DAY = 90;

	/**
	 * Phrases per post.
	 */
	const PHRASES = 3;

	/**
	 * Words per phrase (at least, at most).
	 */
	const MIN_WORDS = 8;
	const MAX_WORDS = 16;

	/**
	 * UNVERIFIED ENDPOINT (the only place it is written): Google's Custom Search JSON API ("Programmable Search").
	 * Google closed it to new customers and announced its end for existing ones on 1 January 2027. Bing's Web
	 * Search API was retired on 11 August 2025, so it is not offered. Parameters used: key, cx, q, num, start;
	 * results read from items[].link / title / snippet. Filter `pncp_copyfind_api_endpoint` to point it elsewhere
	 * (a compatible proxy).
	 */
	const API_ENDPOINT = 'https://www.googleapis.com/customsearch/v1';

	/**
	 * Google's API answers nobody from here on (2 January 2027, 00:00 UTC: 1 January is over at Google too).
	 */
	const API_END = 1798848000;

	/**
	 * RDAP bootstrap service (redirects to the registry or the regional internet registry that answers).
	 */
	const RDAP = 'https://rdap.org/';

	/**
	 * Google's form for copyright removals from its search results.
	 */
	const GOOGLE_DMCA_FORM = 'https://reportcontent.google.com/forms/dmca_search';

	/**
	 * Statuses of a finding.
	 *
	 * @return array<string, string>
	 */
	public static function statuses() {
		return array(
			'new'     => __( 'New', 'scrapelock' ),
			'ignored' => __( 'Ignored', 'scrapelock' ),
			'sent'    => __( 'Notice sent', 'scrapelock' ),
			'removed' => __( 'Removed', 'scrapelock' ),
		);
	}

	/* ---------- Settings ---------- */

	/**
	 * Defaults: everything off, posts only.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'post_types'    => array( 'post' ),
			'auto'          => 0,
			'cx'            => '',
			'per_run'       => 10,
			'allow'         => '',
			'owner_name'    => '',
			'owner_email'   => '',
			'owner_address' => '',
			'owner_phone'   => '',
		);
	}

	/**
	 * The settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings() {
		$stored = get_option( self::SETTINGS, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Was the feature used at all (settings saved or the page opened)? Until then nothing is done on save.
	 *
	 * @return bool
	 */
	public static function in_use() {
		return false !== get_option( self::SETTINGS, false );
	}

	/**
	 * Cleans submitted settings.
	 *
	 * @param array<string, mixed> $in Raw values (unslashed).
	 * @return array<string, mixed>
	 */
	public static function sanitize( $in ) {
		$out               = self::defaults();
		$types             = isset( $in['post_types'] ) ? (array) $in['post_types'] : array();
		$ok                = array_keys( self::available_post_types() );
		$out['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', $types ), $ok ) );
		$out['auto']       = empty( $in['auto'] ) ? 0 : 1;
		$out['cx']         = isset( $in['cx'] ) ? substr( preg_replace( '/[^A-Za-z0-9:_\-]/', '', (string) $in['cx'] ), 0, 64 ) : '';
		$out['per_run']    = isset( $in['per_run'] ) ? max( 1, min( self::MAX_PER_RUN, (int) $in['per_run'] ) ) : 10;
		$hosts             = array();
		foreach ( PNCP_Options::parse_list( isset( $in['allow'] ) ? (string) $in['allow'] : '' ) as $line ) {
			$host = self::normalize_host( $line );
			if ( '' !== $host ) {
				$hosts[ $host ] = true;
			}
		}
		$out['allow']         = implode( "\n", array_slice( array_keys( $hosts ), 0, 200 ) );
		$out['owner_name']    = isset( $in['owner_name'] ) ? mb_substr( sanitize_text_field( (string) $in['owner_name'] ), 0, 200 ) : '';
		$out['owner_email']   = isset( $in['owner_email'] ) ? (string) sanitize_email( (string) $in['owner_email'] ) : '';
		$out['owner_address'] = isset( $in['owner_address'] ) ? mb_substr( sanitize_textarea_field( (string) $in['owner_address'] ), 0, 500 ) : '';
		$out['owner_phone']   = isset( $in['owner_phone'] ) ? mb_substr( sanitize_text_field( (string) $in['owner_phone'] ), 0, 50 ) : '';
		return $out;
	}

	/**
	 * Saves the settings and keeps the weekly event in line with them.
	 *
	 * @param array<string, mixed> $settings Cleaned settings.
	 */
	public static function save_settings( $settings ) {
		if ( false === get_option( self::SETTINGS, false ) ) {
			add_option( self::SETTINGS, $settings, '', false );
		} else {
			update_option( self::SETTINGS, $settings, false );
		}
		self::sync_cron( $settings );
	}

	/**
	 * Marks the feature as used (the page was opened), without changing anything else.
	 */
	public static function mark_used() {
		// 3.14.0 review fix: not while locked (Lockdown keeps this option, and would report a row added).
		if ( false === get_option( self::SETTINGS, false ) && ! PNCP_Lockdown::is_locked() ) {
			add_option( self::SETTINGS, self::defaults(), '', false );
		}
	}

	/**
	 * The stored API key ('' = none).
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) get_option( self::KEY, '' );
	}

	/**
	 * Stores or removes the API key (never autoloaded).
	 *
	 * @param string $key Key ('' removes it).
	 */
	public static function set_api_key( $key ) {
		$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );
		if ( '' === $key ) {
			delete_option( self::KEY );
			return;
		}
		delete_option( self::KEY );
		add_option( self::KEY, substr( $key, 0, 128 ), '', false );
	}

	/**
	 * The key for display: its last 4 characters only.
	 *
	 * @return string
	 */
	public static function masked_key() {
		$key = self::api_key();
		return '' === $key ? '' : str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Where the search is asked: Google's API, or the compatible one of the filter.
	 *
	 * @return string
	 */
	private static function endpoint() {
		return (string) apply_filters( 'pncp_copyfind_api_endpoint', self::API_ENDPOINT );
	}

	/**
	 * 3.14.4: has Google's search API ended? Not for a site that asks another, compatible one through the filter.
	 *
	 * @param int|null $now Time (default: now).
	 * @return bool
	 */
	public static function api_ended( $now = null ) {
		return ( null === $now ? time() : (int) $now ) >= self::API_END && self::API_ENDPOINT === self::endpoint();
	}

	/**
	 * Is the automatic search on and configured?
	 *
	 * @param array<string, mixed>|null $s   Settings.
	 * @param int|null                  $now Time (default: now).
	 * @return bool
	 */
	public static function auto_ready( $s = null, $now = null ) {
		$s = null === $s ? self::settings() : $s;
		return ! self::api_ended( $now ) && ! empty( $s['auto'] ) && '' !== (string) $s['cx'] && '' !== self::api_key();
	}

	/**
	 * Schedules the weekly event when the automatic search is ready, removes it otherwise.
	 *
	 * @param array<string, mixed>|null $s Settings.
	 */
	public static function sync_cron( $s = null ) {
		if ( self::auto_ready( $s ) ) {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CRON );
			}
		} else {
			wp_unschedule_hook( self::CRON );
		}
	}

	/**
	 * Public post types that can be fingerprinted.
	 *
	 * @return array<string, string> Name => label.
	 */
	public static function available_post_types() {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( 'attachment' === $name ) {
				continue;
			}
			$out[ (string) $name ] = (string) $type->labels->singular_name;
		}
		return $out;
	}

	/* ---------- Fingerprints ---------- */

	/**
	 * Boilerplate that is never a fingerprint (filter `pncp_copyfind_boilerplate`, a regular expression).
	 *
	 * @return string
	 */
	private static function boilerplate() {
		return (string) apply_filters(
			'pncp_copyfind_boilerplate',
			'~https?://|www\.|@|©|\b(?:copyright|all rights reserved|click here|subscribe|read more|share this|sign up|newsletter|cookies?|privacy policy|terms of (?:use|service)|affiliate|sponsored)\b~iu'
		);
	}

	/**
	 * The distinctive phrases of a text: the sentences of its own (not in quotes, block quotes, code, tables or
	 * captions, not boilerplate) with at least MIN_WORDS words, ranked by their long words, cut to MAX_WORDS
	 * words. Deterministic: the same text always gives the same phrases in the same order.
	 *
	 * @param string $html Post content.
	 * @param int    $max  Phrases.
	 * @return string[]
	 */
	public static function extract( $html, $max = self::PHRASES ) {
		$html = (string) $html;
		if ( function_exists( 'strip_shortcodes' ) ) {
			$html = strip_shortcodes( $html );
		}
		$html = (string) preg_replace( '#<!--.*?-->#s', ' ', $html );
		$html = (string) preg_replace( '#<(blockquote|q|pre|code|script|style|figcaption|cite|table|kbd|samp)\b[^>]*>.*?</\1\s*>#is', "\n", $html );
		$html = (string) preg_replace( '#<(?:/?p|br|/?h[1-6]|/?li|/?div|/?ul|/?ol|/?section|/?article|hr)\b[^>]*>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Quoted passages are someone else's words (or common ones): left out.
		$text = (string) preg_replace( '/“[^”\n]*”|„[^“”\n]*[“”]|«[^»\n]*»|"[^"\n]*"|‘[^’\n]*’/u', ' ', $text );
		$text = str_replace( "\u{00A0}", ' ', $text );

		$candidates = array();
		$position   = 0;
		$skip       = self::boilerplate();
		foreach ( preg_split( '/\n+/u', $text ) as $line ) {
			foreach ( (array) preg_split( '/(?<=[.!?;;·…])\s+/u', trim( (string) $line ) ) as $sentence ) {
				++$position;
				$sentence = trim( (string) preg_replace( '/\s+/u', ' ', (string) $sentence ) );
				if ( '' === $sentence || preg_match( $skip, $sentence ) ) {
					continue;
				}
				$words = preg_split( '/\s+/u', $sentence );
				if ( ! is_array( $words ) || count( $words ) < self::MIN_WORDS ) {
					continue;
				}
				$words = array_slice( $words, 0, self::MAX_WORDS );
				// 3.14.3: whole characters: trim() works on bytes and cut the last letter of some alphabets in half.
				$phrase = (string) preg_replace( '/^[\s.,;:!?·…\-–—()\[\]\'"“”‘’«»]+|[\s.,;:!?·…\-–—()\[\]\'"“”‘’«»]+$/u', '', implode( ' ', $words ) );
				$plain  = (string) preg_replace( '/[^\p{L}\s]/u', '', $phrase );
				// Mostly numbers or symbols (a list of prices, a table typed as text): not distinctive.
				if ( mb_strlen( $phrase ) < 40 || mb_strlen( $plain ) < 0.7 * mb_strlen( $phrase ) ) {
					continue;
				}
				$score = 0;
				$seen  = array();
				foreach ( preg_split( '/\s+/u', mb_strtolower( $plain ) ) as $word ) {
					$len = mb_strlen( (string) $word );
					if ( $len > 4 && ! isset( $seen[ $word ] ) ) {
						$seen[ $word ] = true;
						$score        += $len - 4;
					}
				}
				$key = mb_strtolower( $phrase );
				if ( ! isset( $candidates[ $key ] ) ) {
					$candidates[ $key ] = array( $score, $position, $phrase );
				}
			}
		}
		uasort(
			$candidates,
			static function ( $a, $b ) {
				return 0 !== ( $b[0] <=> $a[0] ) ? $b[0] <=> $a[0] : $a[1] <=> $b[1];
			}
		);
		$out = array();
		foreach ( array_slice( $candidates, 0, max( 1, (int) $max ) ) as $row ) {
			$out[] = $row[2];
		}
		return $out;
	}

	/**
	 * The hash the stored fingerprint is compared with.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function content_hash( $post ) {
		return md5( (string) $post->post_content );
	}

	/**
	 * Is a stored fingerprint up to date?
	 *
	 * @param mixed   $meta Post meta.
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_current( $meta, $post ) {
		return is_array( $meta ) && isset( $meta['h'], $meta['v'] ) && (int) $meta['v'] >= self::VERSION && self::content_hash( $post ) === $meta['h'];
	}

	/**
	 * The phrases of a post: the stored ones, computed (and stored) when missing or out of date and $compute.
	 *
	 * @param int  $post_id Post.
	 * @param bool $compute Compute when missing.
	 * @return string[]
	 */
	public static function phrases( $post_id, $compute = true ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}
		$meta = get_post_meta( $post->ID, self::META, true );
		if ( is_array( $meta ) && isset( $meta['h'], $meta['p'] ) && ( ! $compute || self::is_current( $meta, $post ) ) ) {
			return array_map( 'strval', (array) $meta['p'] );
		}
		if ( ! $compute ) {
			return array();
		}
		return self::store( $post );
	}

	/**
	 * Computes and stores the fingerprint of a post.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	public static function store( $post ) {
		$phrases = self::extract( (string) $post->post_content );
		update_post_meta(
			$post->ID,
			self::META,
			array(
				'v' => self::VERSION,
				'h' => self::content_hash( $post ),
				'p' => $phrases,
				't' => time(),
			)
		);
		return $phrases;
	}

	/**
	 * save_post: the fingerprint of a published post of the chosen types, when the content changed. Nothing until
	 * the feature has been used (the "Find copies" page opened or its settings saved).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! self::in_use() || ! in_array( $post->post_type, (array) self::settings()['post_types'], true ) ) {
			return;
		}
		if ( self::is_current( get_post_meta( $post->ID, self::META, true ), $post ) ) {
			return;
		}
		self::store( $post );
	}

	/**
	 * Fingerprints the published posts that have none (or an outdated one), up to $limit.
	 *
	 * @param int $limit Posts at most.
	 * @return int Posts fingerprinted.
	 */
	public static function fill_missing( $limit = 200 ) {
		global $wpdb;
		$types = array_map( 'strval', array_values( (array) self::settings()['post_types'] ) );
		if ( ! $types ) {
			return 0;
		}
		$limit = max( 1, (int) $limit );
		$done  = 0;
		// 3.14.3: first the posts without a fingerprint of this version, wherever they are; then, among the first
		// posts, those changed without save_post.
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- Only placeholders are interpolated; wp-admin or WP-CLI, on demand.
		$new = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value LIKE %s WHERE p.post_type IN ($in) AND p.post_status = 'publish' AND p.post_password = '' AND m.meta_id IS NULL ORDER BY p.ID ASC LIMIT %d", array_merge( array( self::META, '%' . $wpdb->esc_like( 's:1:"v";i:' . self::VERSION . ';' ) . '%' ), $types, array( $limit ) ) ) );
		foreach ( array_unique( array_merge( array_map( 'intval', $new ), self::post_ids( 0, $limit * 5 ) ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( self::is_current( get_post_meta( $id, self::META, true ), $post ) ) {
				continue;
			}
			self::store( $post );
			if ( ++$done >= $limit ) {
				break;
			}
		}
		return $done;
	}

	/**
	 * Published posts of the chosen types, by ID ascending, after $after. 3.14.3: not those with a password: their
	 * text is not sent to a search engine.
	 *
	 * @param int $after  Post ID to start after.
	 * @param int $number Posts at most.
	 * @return int[]
	 */
	public static function post_ids( $after = 0, $number = 50 ) {
		global $wpdb;
		$types = array_map( 'strval', array_values( (array) self::settings()['post_types'] ) );
		if ( ! $types ) {
			return array();
		}
		// 3.14.3: straight from $after: reading pages from the first post stopped at 5000 posts, so newer ones were
		// never searched.
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- Only placeholders are interpolated; wp-admin, cron or WP-CLI.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( (int) $after, max( 1, (int) $number ) ) ) ) ) );
		update_meta_cache( 'post', $ids );
		return $ids;
	}

	/**
	 * 3.14.3: the stored phrases of the published posts of the chosen types, by ID ascending, after $after, without
	 * loading the posts.
	 *
	 * @param int $after  Post ID to start after.
	 * @param int $number Posts at most.
	 * @return array<int, string[]> Post ID => phrases.
	 */
	private static function stored_phrases( $after, $number ) {
		global $wpdb;
		$types = array_map( 'strval', array_values( (array) self::settings()['post_types'] ) );
		if ( ! $types ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- Only placeholders are interpolated; on the owner's click.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.post_id > %d AND p.post_type IN ($in) AND p.post_status = 'publish' ORDER BY m.post_id ASC LIMIT %d", array_merge( array( self::META, (int) $after ), $types, array( (int) $number ) ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$meta                         = maybe_unserialize( $row['meta_value'] );
			$out[ (int) $row['post_id'] ] = is_array( $meta ) && isset( $meta['p'] ) ? array_map( 'strval', (array) $meta['p'] ) : array();
		}
		return $out;
	}

	/* ---------- Search links ---------- */

	/**
	 * The site's own hosts (with and without www.), never a copy. Filter `pncp_copyfind_own_hosts`.
	 *
	 * @return string[]
	 */
	public static function own_hosts() {
		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $url ) {
			$host = self::normalize_host( (string) $url );
			if ( '' !== $host ) {
				$hosts[] = $host;
			}
		}
		return array_values( array_unique( (array) apply_filters( 'pncp_copyfind_own_hosts', $hosts ) ) );
	}

	/**
	 * A host from a URL or a bare domain: lowercase, without "www.", port or path ('' when there is none).
	 *
	 * @param string $value URL or domain.
	 * @return string
	 */
	public static function normalize_host( $value ) {
		$value = trim( strtolower( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( false === strpos( $value, '://' ) ) {
			$value = 'http://' . ltrim( $value, '/' );
		}
		$host = (string) wp_parse_url( $value, PHP_URL_HOST );
		$host = (string) preg_replace( '/^www\./', '', rtrim( $host, '.' ) );
		return preg_match( '/^[a-z0-9.\-\[\]:]+$/', $host ) && false !== strpos( $host, '.' ) ? $host : '';
	}

	/**
	 * Is a URL on the site itself or on an allowed (syndication) domain or its subdomains?
	 *
	 * @param string                    $url URL.
	 * @param array<string, mixed>|null $s   Settings.
	 * @return bool
	 */
	public static function is_excluded( $url, $s = null ) {
		$s    = null === $s ? self::settings() : $s;
		$host = self::normalize_host( $url );
		if ( '' === $host ) {
			return true;
		}
		$list = array_merge( self::own_hosts(), PNCP_Options::parse_list( (string) $s['allow'] ) );
		foreach ( $list as $entry ) {
			$entry = self::normalize_host( (string) $entry );
			if ( '' !== $entry && ( $host === $entry || substr( $host, -strlen( '.' . $entry ) ) === '.' . $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The exact-phrase query, without the site itself.
	 *
	 * @param string $phrase Phrase.
	 * @return string
	 */
	public static function query( $phrase ) {
		$phrase = trim( str_replace( '"', '', (string) $phrase ) );
		$query  = '"' . $phrase . '"';
		foreach ( array_slice( self::own_hosts(), 0, 1 ) as $host ) {
			$query .= ' -site:' . $host;
		}
		return $query;
	}

	/**
	 * Search links for a phrase, opened in the owner's browser (the plugin sends nothing).
	 *
	 * @param string $phrase Phrase.
	 * @return array<string, array{label:string, url:string}>
	 */
	public static function search_links( $phrase ) {
		$q = rawurlencode( self::query( $phrase ) );
		return array(
			'google' => array(
				'label' => 'Google',
				'url'   => 'https://www.google.com/search?q=' . $q,
			),
			'bing'   => array(
				'label' => 'Bing',
				'url'   => 'https://www.bing.com/search?q=' . $q,
			),
			'ddg'    => array(
				'label' => 'DuckDuckGo',
				'url'   => 'https://duckduckgo.com/?q=' . $q,
			),
		);
	}

	/* ---------- Findings ---------- */

	/**
	 * The findings store.
	 *
	 * @return array{n:int, rows:array<int, array<string, mixed>>}
	 */
	private static function store_get() {
		$data = get_option( self::FINDINGS, array() );
		$data = is_array( $data ) ? $data : array();
		return array(
			'n'    => isset( $data['n'] ) ? (int) $data['n'] : 0,
			'rows' => isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array(),
		);
	}

	/**
	 * Saves the findings store (not autoloaded).
	 *
	 * @param array{n:int, rows:array<int, array<string, mixed>>} $data Store.
	 */
	private static function store_put( $data ) {
		if ( false === get_option( self::FINDINGS, false ) ) {
			add_option( self::FINDINGS, $data, '', false );
		} else {
			update_option( self::FINDINGS, $data, false );
		}
	}

	/**
	 * The findings, newest first, optionally of one status.
	 *
	 * @param string $status Status ('' = all).
	 * @return array<int, array<string, mixed>>
	 */
	public static function findings( $status = '' ) {
		$rows = self::store_get()['rows'];
		if ( '' !== $status ) {
			$rows = array_filter(
				$rows,
				static function ( $row ) use ( $status ) {
					return isset( $row['status'] ) && $row['status'] === $status;
				}
			);
		}
		uasort(
			$rows,
			static function ( $a, $b ) {
				$order = (int) $b['first_seen'] <=> (int) $a['first_seen'];
				return 0 !== $order ? $order : (int) $b['id'] <=> (int) $a['id'];
			}
		);
		return $rows;
	}

	/**
	 * One finding.
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|null
	 */
	public static function finding( $id ) {
		$rows = self::store_get()['rows'];
		return isset( $rows[ (int) $id ] ) ? $rows[ (int) $id ] : null;
	}

	/**
	 * Records a page as a suspected copy (or updates when it was last seen). The site's own domains and the
	 * allow list are never recorded. Capped at MAX_FINDINGS.
	 *
	 * @param string $url     URL of the copy.
	 * @param int    $post_id The original.
	 * @param string $phrase  The phrase that matched.
	 * @param string $title   Title of the page.
	 * @param string $source  api, manual or check.
	 * @return int ID (0 = not recorded).
	 */
	public static function add_finding( $url, $post_id, $phrase = '', $title = '', $source = 'manual' ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url || self::is_excluded( $url ) ) {
			return 0;
		}
		$data = self::store_get();
		$now  = time();
		foreach ( $data['rows'] as $id => $row ) {
			if ( $row['url'] === $url ) {
				$data['rows'][ $id ]['last_seen'] = $now;
				if ( ! $row['post_id'] && $post_id ) {
					$data['rows'][ $id ]['post_id'] = (int) $post_id;
				}
				self::store_put( $data );
				return (int) $id;
			}
		}
		$id                  = ++$data['n'];
		$data['rows'][ $id ] = array(
			'id'         => $id,
			'url'        => $url,
			'host'       => self::normalize_host( $url ),
			'title'      => mb_substr( sanitize_text_field( (string) $title ), 0, 300 ),
			'post_id'    => (int) $post_id,
			'phrase'     => mb_substr( sanitize_text_field( (string) $phrase ), 0, 300 ),
			'first_seen' => $now,
			'last_seen'  => $now,
			'status'     => 'new',
			'source'     => in_array( $source, array( 'api', 'manual', 'check' ), true ) ? $source : 'manual',
		);
		$data['rows']        = self::cap( $data['rows'] );
		self::store_put( $data );
		return isset( $data['rows'][ $id ] ) ? $id : 0;
	}

	/**
	 * Keeps MAX_FINDINGS rows: the oldest ignored or removed go first, then the oldest of the rest.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function cap( $rows ) {
		$over = count( $rows ) - self::MAX_FINDINGS;
		if ( $over <= 0 ) {
			return $rows;
		}
		$order = $rows;
		uasort(
			$order,
			static function ( $a, $b ) {
				$done_a = in_array( $a['status'], array( 'ignored', 'removed' ), true ) ? 0 : 1;
				$done_b = in_array( $b['status'], array( 'ignored', 'removed' ), true ) ? 0 : 1;
				if ( $done_a !== $done_b ) {
					return $done_a <=> $done_b;
				}
				$order = (int) $a['first_seen'] <=> (int) $b['first_seen'];
				return 0 !== $order ? $order : (int) $a['id'] <=> (int) $b['id'];
			}
		);
		foreach ( array_slice( array_keys( $order ), 0, $over ) as $id ) {
			unset( $rows[ $id ] );
		}
		return $rows;
	}

	/**
	 * Changes the status of a finding.
	 *
	 * @param int    $id     ID.
	 * @param string $status Status.
	 * @return bool
	 */
	public static function set_status( $id, $status ) {
		$data = self::store_get();
		if ( ! isset( $data['rows'][ (int) $id ] ) || ! isset( self::statuses()[ $status ] ) ) {
			return false;
		}
		$data['rows'][ (int) $id ]['status'] = $status;
		if ( 'sent' === $status ) {
			$data['rows'][ (int) $id ]['sent'] = time();
		}
		self::store_put( $data );
		return true;
	}

	/**
	 * Deletes a finding.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public static function delete_finding( $id ) {
		$data = self::store_get();
		if ( ! isset( $data['rows'][ (int) $id ] ) ) {
			return false;
		}
		unset( $data['rows'][ (int) $id ] );
		self::store_put( $data );
		return true;
	}

	/**
	 * The findings as CSV lines (header first). Cells starting with = + - @ are prefixed with a quote, so a
	 * spreadsheet does not run them as formulas.
	 *
	 * @return array<int, array<int, string>>
	 */
	public static function csv_lines() {
		$lines    = array( array( 'id', 'status', 'url', 'title', 'original_url', 'original_title', 'phrase', 'first_seen', 'last_seen', 'source' ) );
		$statuses = self::statuses();
		foreach ( self::findings() as $row ) {
			$line    = array(
				(string) $row['id'],
				isset( $statuses[ $row['status'] ] ) ? (string) $row['status'] : 'new',
				(string) $row['url'],
				(string) $row['title'],
				$row['post_id'] ? (string) get_permalink( (int) $row['post_id'] ) : '',
				$row['post_id'] ? (string) get_the_title( (int) $row['post_id'] ) : '',
				(string) $row['phrase'],
				gmdate( 'c', (int) $row['first_seen'] ),
				gmdate( 'c', (int) $row['last_seen'] ),
				(string) $row['source'],
			);
			$lines[] = array_map(
				static function ( $cell ) {
					return preg_match( '/^[=+\-@\t\r]/', $cell ) ? "'" . $cell : $cell;
				},
				$line
			);
		}
		return $lines;
	}

	/* ---------- Automatic search (optional, off by default) ---------- */

	/**
	 * The state of the automatic search.
	 *
	 * @return array<string, mixed>
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return array_merge(
			array(
				'cursor'   => 0,
				'part'     => array(), // 3.14.3: the post searched in part, and how many of its phrases.
				'day'      => '',
				'used'     => 0,
				'pause'    => 0,
				'errors'   => 0,
				'last_run' => 0,
				'last_msg' => '',
				'found'    => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Saves the state (not autoloaded).
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function state_put( $state ) {
		if ( false === get_option( self::STATE, false ) ) {
			add_option( self::STATE, $state, '', false );
		} else {
			update_option( self::STATE, $state, false );
		}
	}

	/**
	 * What the owner reads once Google's API has ended.
	 *
	 * @return string
	 */
	public static function ended_text() {
		return __( 'Google ended its Custom Search JSON API on 1 January 2027, so the automatic search no longer runs and nothing is sent. Use the search links next to each phrase, they are free and open in your browser.', 'scrapelock' );
	}

	/**
	 * The weekly scheduled event.
	 */
	public static function cron() {
		if ( ! self::auto_ready() ) {
			wp_unschedule_hook( self::CRON ); // Turned off, the key removed since, or Google's API has ended.
			return;
		}
		self::scan();
	}

	/**
	 * Searches the fingerprints with the owner's API key, within the limits: per_run queries, MAX_PER_DAY a day,
	 * none while paused after an error (1 hour, doubled after each error in a row, 7 days at most; 24 hours at
	 * least when the API says the quota is used up). Continues where the last run stopped.
	 *
	 * @param bool     $force Run even when the automatic search is off (WP-CLI, with a key and an engine ID).
	 * @param int|null $now   Time (default: now).
	 * @return array{queries:int, found:int, message:string}
	 */
	public static function scan( $force = false, $now = null ) {
		$s     = self::settings();
		$state = self::state();
		$now   = null === $now ? time() : (int) $now;
		$out   = array(
			'queries' => 0,
			'found'   => 0,
			'message' => '',
		);
		if ( '' === self::api_key() || '' === (string) $s['cx'] || ( ! $force && empty( $s['auto'] ) ) ) {
			$out['message'] = __( 'The automatic search is off or has no API key and search engine ID.', 'scrapelock' );
			return $out;
		}
		if ( self::api_ended( $now ) ) {
			$out['message'] = self::ended_text();
			return $out;
		}
		if ( (int) $state['pause'] > $now ) {
			$out['message'] = sprintf(
				/* translators: %s: date and time */
				__( 'Paused after an error until %s.', 'scrapelock' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['pause'] )
			);
			return $out;
		}
		// The lock: one run at a time (the event and WP-CLI).
		if ( get_transient( 'pncp_copyfind_lock' ) ) {
			$out['message'] = __( 'Another search is running.', 'scrapelock' );
			return $out;
		}
		set_transient( 'pncp_copyfind_lock', 1, 10 * MINUTE_IN_SECONDS );

		$today = gmdate( 'Y-m-d', $now );
		if ( $state['day'] !== $today ) {
			$state['day']  = $today;
			$state['used'] = 0;
		}
		$budget = min( (int) $s['per_run'], self::MAX_PER_RUN, self::MAX_PER_DAY - (int) $state['used'] );
		$cursor = (int) $state['cursor'];
		$error  = '';
		$quota  = false;
		$ids    = self::post_ids( $cursor, 50 );
		if ( ! $ids && $cursor > 0 ) {
			$cursor = 0; // From the start again.
			$ids    = self::post_ids( 0, 50 );
		}
		foreach ( $ids as $post_id ) {
			if ( $out['queries'] >= $budget ) {
				break;
			}
			$phrases = self::phrases( $post_id );
			$from    = isset( $state['part'][0], $state['part'][1] ) && $post_id === (int) $state['part'][0] ? (int) $state['part'][1] : 0;
			$phrases = array_slice( $phrases, $from );
			$room    = $budget - $out['queries'];
			// A post is searched whole or not at all, so the cursor never skips a phrase. 3.14.3: unless it is the
			// first of this run (fewer queries a week than its phrases): then the next run goes on with the rest.
			if ( count( $phrases ) > $room && $out['queries'] > 0 ) {
				break;
			}
			foreach ( array_slice( $phrases, 0, $room ) as $phrase ) {
				++$out['queries'];
				++$state['used'];
				$result = self::api_search( $phrase, $s );
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
					$quota = 'quota' === $result->get_error_code();
					break 2;
				}
				foreach ( $result as $item ) {
					if ( self::add_finding( $item['link'], $post_id, $phrase, $item['title'], 'api' ) ) {
						++$out['found'];
					}
				}
			}
			if ( count( $phrases ) > $room ) {
				$state['part'] = array( $post_id, $from + $room );
				break;
			}
			$state['part'] = array();
			$cursor        = $post_id;
		}
		$state['cursor']   = $cursor;
		$state['last_run'] = $now;
		if ( '' !== $error ) {
			$state['errors'] = (int) $state['errors'] + 1;
			$wait            = min( 7 * DAY_IN_SECONDS, HOUR_IN_SECONDS * ( 2 ** min( 8, (int) $state['errors'] - 1 ) ) );
			if ( $quota ) {
				$wait = max( DAY_IN_SECONDS, $wait );
			}
			$state['pause'] = $now + $wait;
			$out['message'] = $error;
		} else {
			$state['errors'] = 0;
			$state['pause']  = 0;
			$out['message']  = $out['queries'] ? '' : __( 'No query left for today, or no post with a fingerprint.', 'scrapelock' );
		}
		$state['last_msg'] = $out['message'];
		$state['found']    = $out['found'];
		self::state_put( $state );
		delete_transient( 'pncp_copyfind_lock' );
		return $out;
	}

	/**
	 * One query to the search API: the results that are not the site itself or the allow list.
	 *
	 * @param string               $phrase Phrase.
	 * @param array<string, mixed> $s      Settings.
	 * @return array<int, array{link:string, title:string}>|WP_Error Error code "quota" when the quota is used up.
	 */
	public static function api_search( $phrase, $s ) {
		$url      = add_query_arg(
			array(
				'key' => rawurlencode( self::api_key() ),
				'cx'  => rawurlencode( (string) $s['cx'] ),
				'q'   => rawurlencode( self::query( $phrase ) ),
				'num' => 10,
			),
			self::endpoint()
		);
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => 512 * KB_IN_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'http', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code ) {
			$reason = is_array( $body ) && isset( $body['error']['errors'][0]['reason'] ) ? (string) $body['error']['errors'][0]['reason'] : '';
			$text   = is_array( $body ) && isset( $body['error']['message'] ) ? sanitize_text_field( (string) $body['error']['message'] ) : '';
			$quota  = 429 === $code || in_array( $reason, array( 'rateLimitExceeded', 'dailyLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded' ), true );
			return new WP_Error(
				$quota ? 'quota' : 'api',
				/* translators: 1: HTTP status, 2: the message of the API */
				trim( sprintf( __( 'The search API answered %1$d. %2$s', 'scrapelock' ), $code, mb_substr( $text, 0, 200 ) ) )
			);
		}
		$out = array();
		foreach ( is_array( $body ) && isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array() as $item ) {
			if ( ! is_array( $item ) || empty( $item['link'] ) ) {
				continue;
			}
			$link = esc_url_raw( (string) $item['link'], array( 'http', 'https' ) );
			if ( '' === $link || self::is_excluded( $link, $s ) ) {
				continue;
			}
			$out[] = array(
				'link'  => $link,
				'title' => isset( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : '',
			);
		}
		return $out;
	}

	/* ---------- Checking a copy: the trace and the fingerprints ---------- */

	/**
	 * What a pasted text (or a fetched page) shows: the invisible traces of accounts (PNCP_Trace) and which posts'
	 * fingerprints it contains.
	 *
	 * @param string $text Text or HTML.
	 * @return array{traces: array<int, array<string, mixed>>, posts: array<int, string>}
	 */
	public static function check_text( $text ) {
		$text   = (string) $text;
		$traces = PNCP_Trace::find( $text );
		$plain  = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		// The trace's invisible characters sit inside words: removed before comparing.
		$plain = (string) preg_replace( '/[\x{200B}-\x{200D}\x{2060}]/u', '', $plain );
		$posts = array();
		if ( '' !== $plain ) {
			// 3.14.3: every post, not only the first 2000.
			$after = 0;
			do {
				$batch = self::stored_phrases( $after, 1000 );
				foreach ( $batch as $post_id => $phrases ) {
					$after = $post_id;
					foreach ( $phrases as $phrase ) {
						if ( '' !== $phrase && false !== strpos( $plain, mb_strtolower( $phrase ) ) ) {
							$posts[ $post_id ] = $phrase;
							break;
						}
					}
				}
			} while ( $batch );
		}
		return array(
			'traces' => $traces,
			'posts'  => $posts,
		);
	}

	/**
	 * Fetches a page the owner pasted (on the owner's click in wp-admin): its HTML, 2 MB at most.
	 *
	 * @param string $url URL.
	 * @return string|WP_Error
	 */
	public static function fetch( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			return new WP_Error( 'url', __( 'Not a web address.', 'scrapelock' ) );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 3,
				'limit_response_size' => 2 * MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'http', sprintf( __( 'The page answered %d.', 'scrapelock' ), $code ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/* ---------- DMCA notice ---------- */

	/**
	 * The text of a DMCA notice for a finding (17 U.S.C. § 512(c)(3): the work, the infringing material, contact
	 * details, the good-faith and accuracy statements, the signature). Nothing is sent.
	 *
	 * @param array<string, mixed>      $finding Finding.
	 * @param array<string, mixed>|null $s       Settings.
	 * @return string
	 */
	public static function notice( $finding, $s = null ) {
		$s        = null === $s ? self::settings() : $s;
		$name     = '' !== (string) $s['owner_name'] ? (string) $s['owner_name'] : (string) get_bloginfo( 'name' );
		$email    = '' !== (string) $s['owner_email'] ? (string) $s['owner_email'] : (string) get_option( 'admin_email' );
		$post_id  = (int) $finding['post_id'];
		$original = $post_id ? (string) get_permalink( $post_id ) : home_url( '/' );
		$title    = $post_id ? wp_strip_all_tags( get_the_title( $post_id ) ) : (string) get_bloginfo( 'name' );
		$date     = wp_date( 'Y-m-d' );
		$lines    = array(
			__( 'Subject: DMCA copyright infringement notice', 'scrapelock' ),
			'',
			__( 'To whom it may concern,', 'scrapelock' ),
			'',
			__( 'I am the owner of the copyright in the work described below, which is being used without my permission.', 'scrapelock' ),
			'',
			__( '1. The copyrighted work:', 'scrapelock' ),
			'   ' . $title,
			'   ' . $original,
			'',
			__( '2. The infringing material, which I ask you to remove or disable access to:', 'scrapelock' ),
			'   ' . (string) $finding['url'],
		);
		if ( '' !== (string) $finding['phrase'] ) {
			$lines[] = '   ' . sprintf(
				/* translators: %s: a phrase copied from the original */
				__( 'For example, this text was copied word for word: "%s"', 'scrapelock' ),
				(string) $finding['phrase']
			);
		}
		$lines = array_merge(
			$lines,
			array(
				'',
				__( '3. My contact information:', 'scrapelock' ),
				'   ' . $name,
			)
		);
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['owner_address'] ) as $address_line ) {
			if ( '' !== trim( (string) $address_line ) ) {
				$lines[] = '   ' . trim( (string) $address_line );
			}
		}
		if ( '' !== (string) $s['owner_phone'] ) {
			/* translators: %s: phone number */
			$lines[] = '   ' . sprintf( __( 'Phone: %s', 'scrapelock' ), (string) $s['owner_phone'] );
		}
		/* translators: %s: email address */
		$lines[] = '   ' . sprintf( __( 'Email: %s', 'scrapelock' ), $email );
		$lines   = array_merge(
			$lines,
			array(
				'',
				__( 'I have a good faith belief that use of the material in the manner complained of is not authorized by the copyright owner, its agent, or the law.', 'scrapelock' ),
				'',
				__( 'I swear, under penalty of perjury, that the information in this notification is accurate and that I am the copyright owner, or am authorized to act on behalf of the owner, of an exclusive right that is allegedly infringed.', 'scrapelock' ),
				'',
				__( 'Signature:', 'scrapelock' ) . ' /' . $name . '/',
				$name,
				/* translators: %s: date */
				sprintf( __( 'Date: %s', 'scrapelock' ), $date ),
			)
		);
		return implode( "\n", $lines );
	}

	/* ---------- Where to send it: RDAP (on the owner's click) ---------- */

	/**
	 * Abuse contacts of the domain of a URL and of the network that hosts it, from RDAP (rdap.org), on the owner's
	 * click in wp-admin. Kept for a day per host.
	 *
	 * @param string $url URL of the copy.
	 * @return array{domain:string, registrar:string, domain_abuse:string[], ip:string, network:string, host_abuse:string[], errors:string[]}
	 */
	public static function rdap_lookup( $url ) {
		$host  = self::normalize_host( $url );
		$cache = 'pncp_cf_rdap_' . md5( $host );
		$hit   = get_transient( $cache );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$out = array(
			'domain'       => '',
			'registrar'    => '',
			'domain_abuse' => array(),
			'ip'           => '',
			'network'      => '',
			'host_abuse'   => array(),
			'errors'       => array(),
		);
		if ( '' === $host ) {
			$out['errors'][] = __( 'Not a web address.', 'scrapelock' );
			return $out;
		}
		// The registered domain: the host, then without its first labels (three tries at most).
		$labels = explode( '.', $host );
		$tries  = min( 3, count( $labels ) - 1 );
		for ( $i = 0; $i < $tries; $i++ ) {
			$domain = implode( '.', array_slice( $labels, $i ) );
			$data   = self::rdap_get( 'domain/' . rawurlencode( $domain ) );
			if ( is_array( $data ) ) {
				$parsed              = self::rdap_parse( $data );
				$out['domain']       = $domain;
				$out['registrar']    = $parsed['registrar'];
				$out['domain_abuse'] = $parsed['abuse'];
				break;
			}
			if ( is_wp_error( $data ) && 'not_found' !== $data->get_error_code() ) {
				$out['errors'][] = $data->get_error_message();
				break;
			}
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$out['ip'] = $ip;
			$data      = self::rdap_get( 'ip/' . rawurlencode( $ip ) );
			if ( is_array( $data ) ) {
				$parsed            = self::rdap_parse( $data );
				$out['network']    = isset( $data['name'] ) ? sanitize_text_field( (string) $data['name'] ) : '';
				$out['host_abuse'] = $parsed['abuse'];
				if ( '' === $out['network'] && '' !== $parsed['registrar'] ) {
					$out['network'] = $parsed['registrar'];
				}
			} elseif ( is_wp_error( $data ) ) {
				$out['errors'][] = $data->get_error_message();
			}
		}
		set_transient( $cache, $out, $out['errors'] ? 10 * MINUTE_IN_SECONDS : DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * One RDAP query.
	 *
	 * @param string $path domain/… or ip/….
	 * @return array<string, mixed>|WP_Error Error code "not_found" for a 404.
	 */
	private static function rdap_get( $path ) {
		$response = wp_remote_get(
			self::RDAP . $path,
			array(
				'timeout'             => 8,
				'redirection'         => 3,
				'limit_response_size' => 512 * KB_IN_BYTES,
				'headers'             => array( 'Accept' => 'application/rdap+json, application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return new WP_Error( 'not_found', 'RDAP 404' );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'rdap', sprintf( __( 'RDAP answered %d.', 'scrapelock' ), $code ) );
		}
		return $body;
	}

	/**
	 * The registrar's name and the abuse contacts (email, phone) of an RDAP answer, in nested entities too.
	 *
	 * @param array<string, mixed> $data RDAP JSON.
	 * @return array{registrar:string, abuse:string[]}
	 */
	public static function rdap_parse( $data ) {
		$out   = array(
			'registrar' => '',
			'abuse'     => array(),
		);
		$queue = isset( $data['entities'] ) && is_array( $data['entities'] ) ? $data['entities'] : array();
		$steps = 0;
		while ( $queue && $steps++ < 50 ) {
			$entity = array_shift( $queue );
			if ( ! is_array( $entity ) ) {
				continue;
			}
			$roles = isset( $entity['roles'] ) ? array_map( 'strval', (array) $entity['roles'] ) : array();
			$card  = self::vcard( isset( $entity['vcardArray'] ) ? $entity['vcardArray'] : array() );
			if ( in_array( 'registrar', $roles, true ) && '' === $out['registrar'] && '' !== $card['fn'] ) {
				$out['registrar'] = $card['fn'];
			}
			if ( in_array( 'abuse', $roles, true ) ) {
				foreach ( array_merge( $card['email'], $card['tel'] ) as $contact ) {
					$out['abuse'][] = $contact;
				}
			}
			if ( isset( $entity['entities'] ) && is_array( $entity['entities'] ) ) {
				$queue = array_merge( $queue, $entity['entities'] );
			}
		}
		$out['abuse'] = array_values( array_unique( $out['abuse'] ) );
		return $out;
	}

	/**
	 * The name, emails and phones of a jCard (vcardArray).
	 *
	 * @param mixed $vcard vcardArray.
	 * @return array{fn:string, email:string[], tel:string[]}
	 */
	private static function vcard( $vcard ) {
		$out = array(
			'fn'    => '',
			'email' => array(),
			'tel'   => array(),
		);
		if ( ! is_array( $vcard ) || ! isset( $vcard[1] ) || ! is_array( $vcard[1] ) ) {
			return $out;
		}
		foreach ( $vcard[1] as $prop ) {
			if ( ! is_array( $prop ) || ! isset( $prop[0], $prop[3] ) || ! is_scalar( $prop[3] ) ) {
				continue;
			}
			$value = sanitize_text_field( preg_replace( '/^(?:mailto|tel):/i', '', (string) $prop[3] ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 'fn' === $prop[0] ) {
				$out['fn'] = $value;
			} elseif ( 'email' === $prop[0] && is_email( $value ) ) {
				$out['email'][] = $value;
			} elseif ( 'tel' === $prop[0] ) {
				$out['tel'][] = $value;
			}
		}
		return $out;
	}

	/**
	 * Removes everything (uninstall): settings, key, findings, state, the fingerprints and the event.
	 */
	public static function uninstall() {
		foreach ( array( self::SETTINGS, self::KEY, self::FINDINGS, self::STATE ) as $option ) {
			delete_option( $option );
		}
		delete_post_meta_by_key( self::META );
		delete_transient( 'pncp_copyfind_lock' );
		wp_unschedule_hook( self::CRON );
	}
}
