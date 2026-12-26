<?php
/**
 * 3.14.0: the Bunny CDN connection check, Bunny's API errors in plain words, and the retries and backoff of the
 * background runs.
 *
 * The check asks Bunny once for the pull zone (GET {api}/pullzone/{id}, the call ScrapeLock makes every 15
 * minutes anyway) and reads the rest from this site's own settings. It changes nothing: the fix buttons it shows
 * are the existing actions of the Bunny card (turn on logging, send the CDN secret) and "Use X-Real-IP from Bunny"
 * of the Bots tab, each with its own nonce. Settings that could lock visitors or the owner out ("Only through the
 * CDN", Bunny's cache settings) only get advice and a link.
 *
 * Never on a visitor's request: the class is loaded by wp-admin, cron and WP-CLI only.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bunny CDN: connection check, error texts, retries and backoff.
 */
final class PNCP_Bunny_Check {

	/**
	 * The last check: time, zone and the list of items (not autoloaded).
	 */
	const RESULT = 'pncp_bunny_check';

	/**
	 * The backoff of the background runs: failures in a row, until when cron waits, the last error (not autoloaded).
	 */
	const BACKOFF = 'pncp_bunny_backoff';

	/**
	 * The admin-post action and nonce of the check and of the Shield adapter.
	 */
	const ACTION = 'pncp_bunny_check';

	/**
	 * The longest pause of the background runs after failures (4 hours).
	 */
	const BACKOFF_MAX = 14400;

	/**
	 * Pull zone fields the check reads, as Bunny's pull zone model names them. EnableLogging,
	 * LoggingIPAnonymizationEnabled and EdgeRules are what ScrapeLock has used since 3.8; the others are read only
	 * when Bunny's answer has them, and the check says "could not tell" when it does not.
	 */
	const ZONE_FIELDS = array(
		'name'          => 'Name',
		'suspended'     => 'Suspended',
		'hostnames'     => 'Hostnames',
		'edge_rules'    => 'EdgeRules',
		'cache_errors'  => 'CacheErrorResponses',
		'cache_max_age' => 'CacheControlMaxAgeOverride',
	);

	/* ---------- Errors in plain words ---------- */

	/**
	 * What an HTTP status from Bunny's API means, with what to do. The status keys are those of 3.13.0 (denied,
	 * missing, wait, error, refused), so every caller keeps working; the first sentence of each text too.
	 *
	 * @param int    $code   HTTP status.
	 * @param string $detail Bunny's own message ('' = none), already cleaned and without the key.
	 * @return array{status:string, message:string}
	 */
	public static function status_text( $code, $detail = '' ) {
		$code = (int) $code;
		if ( 401 === $code || 403 === $code ) {
			$status  = 'denied';
			$message = __( 'Bunny refused the API key. Use the API key from Account settings → API in the bunny.net dashboard.', 'scrapelock' ) . ' ' . (
				401 === $code
					? __( '(HTTP 401: the key is wrong, or it was changed or deleted at Bunny.)', 'scrapelock' )
					: __( '(HTTP 403: Bunny knows the key, but it may not do this: for example a sub-user\'s key, or one without access to this pull zone.)', 'scrapelock' )
			);
		} elseif ( 404 === $code ) {
			$status  = 'missing';
			$message = __( 'Bunny does not know this address (pull zone, rule or log).', 'scrapelock' ) . ' ' . __( 'Check the pull zone ID: it is the number in the pull zone\'s address in the bunny.net dashboard.', 'scrapelock' );
		} elseif ( 429 === $code ) {
			$status  = 'wait';
			$message = __( 'Bunny asked to slow down; ScrapeLock will continue in a few minutes.', 'scrapelock' ) . ' ' . __( '(HTTP 429: too many API calls from this account in a short time, also from other tools that use the same key.)', 'scrapelock' );
		} elseif ( $code >= 500 ) {
			$status = 'error';
			/* translators: %d: HTTP status code */
			$message = sprintf( __( 'Bunny answered with an error (HTTP %d); ScrapeLock will try again later.', 'scrapelock' ), $code );
			if ( in_array( $code, array( 502, 503, 504 ), true ) ) {
				$message .= ' ' . __( 'Bunny\'s API is busy or briefly unavailable; nothing needs to change on this site.', 'scrapelock' );
			}
		} else {
			$status = 'refused';
			/* translators: %d: HTTP status code */
			$message = sprintf( __( 'Bunny did not accept the request (HTTP %d).', 'scrapelock' ), $code );
			if ( 400 === $code || 422 === $code ) {
				$message .= ' ' . __( 'Bunny found something wrong in what ScrapeLock sent; its own words follow.', 'scrapelock' );
			} elseif ( 402 === $code ) {
				$message .= ' ' . __( 'Bunny refused it because of the account\'s balance or plan: check Billing in the bunny.net dashboard.', 'scrapelock' );
			} elseif ( 409 === $code ) {
				$message .= ' ' . __( 'Bunny reports a conflict with a setting or rule that changed at the same time; the next run tries again.', 'scrapelock' );
			} elseif ( 413 === $code ) {
				$message .= ' ' . __( 'The request was too large for Bunny.', 'scrapelock' );
			}
		}
		if ( '' !== (string) $detail ) {
			$message .= ' (' . (string) $detail . ')';
		}
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}

	/**
	 * What a failed connection to Bunny means (no HTTP answer), with what to do.
	 *
	 * @param string $wp_code WP_Error code.
	 * @param string $text    Its message, already cleaned and without the key.
	 * @param int    $timeout Seconds the call could take.
	 * @return string
	 */
	public static function transport_text( $wp_code, $text, $timeout ) {
		/* translators: %s: error message */
		$message = sprintf( __( 'Bunny could not be reached: %s', 'scrapelock' ), (string) $text );
		if ( 'http_request_not_executed' === $wp_code ) {
			return $message . ' ' . __( 'WordPress blocks requests to other sites on this server (WP_HTTP_BLOCK_EXTERNAL): add api.bunny.net and logging.bunnycdn.com to WP_ACCESSIBLE_HOSTS.', 'scrapelock' );
		}
		$kind = self::transport_kind( $text );
		if ( 'timeout' === $kind ) {
			/* translators: %d: seconds */
			$message .= ' ' . sprintf( __( 'Bunny did not answer within %d seconds; ScrapeLock tries again later.', 'scrapelock' ), max( 1, (int) $timeout ) );
		} elseif ( 'dns' === $kind ) {
			$message .= ' ' . __( 'The server could not look up Bunny\'s address (DNS). Check the server\'s DNS resolver.', 'scrapelock' );
		} elseif ( 'connect' === $kind ) {
			$message .= ' ' . __( 'The server could not open a connection to Bunny: a firewall on the server or at the host may block outgoing HTTPS (port 443).', 'scrapelock' );
		} elseif ( 'tls' === $kind ) {
			$message .= ' ' . __( 'The secure connection to Bunny failed (TLS or certificate): the server\'s CA certificates or OpenSSL may be out of date.', 'scrapelock' );
		}
		return $message;
	}

	/**
	 * The kind of a transport error, from cURL's number or its words.
	 *
	 * @param string $text Error message.
	 * @return string timeout | dns | connect | tls | other
	 */
	public static function transport_kind( $text ) {
		$text = (string) $text;
		$num  = preg_match( '/cURL error (\d+)/i', $text, $m ) ? (int) $m[1] : 0;
		if ( 28 === $num || preg_match( '/timed? ?out/i', $text ) ) {
			return 'timeout';
		}
		if ( 6 === $num || preg_match( '/resolve host|name or service not known|getaddrinfo/i', $text ) ) {
			return 'dns';
		}
		if ( 7 === $num || preg_match( '/failed to connect|connection refused|couldn\'t connect/i', $text ) ) {
			return 'connect';
		}
		if ( in_array( $num, array( 35, 51, 58, 60, 77 ), true ) || preg_match( '/ssl|certificate|tls/i', $text ) ) {
			return 'tls';
		}
		return 'other';
	}

	/* ---------- Retries and backoff ---------- */

	/**
	 * Is this a background request, where a short pause before trying again keeps nobody waiting? WordPress's cron
	 * (not ALTERNATE_WP_CRON, which runs in a visitor's request) and WP-CLI.
	 *
	 * @return bool
	 */
	public static function background() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return wp_doing_cron() && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON );
	}

	/**
	 * The pauses before the 2nd and 3rd try, in seconds (filter `pncp_bunny_retry_delays`).
	 *
	 * @return int[]
	 */
	public static function retry_delays() {
		/**
		 * Filters the pauses before Bunny's API is asked again after a timeout, 5xx or 429 (2 and 5 seconds).
		 *
		 * @param int[] $delays Seconds.
		 */
		$delays = (array) apply_filters( 'pncp_bunny_retry_delays', array( 2, 5 ) );
		$out    = array();
		foreach ( array_slice( array_values( $delays ), 0, 2 ) as $delay ) {
			$out[] = max( 0, min( 10, (int) $delay ) );
		}
		return $out;
	}

	/**
	 * Should a call be made again? Only a read (GET, so nothing is done twice), only in the background, only for an
	 * error that passes (a timeout or failed connection, 5xx, 429), at most 3 tries (2 after a timeout, and none
	 * for a log download, so a run keeps within its time). Waits before it says yes; a 429's Retry-After is
	 * followed up to 10 seconds.
	 *
	 * @param string                       $method   Method.
	 * @param array<string, mixed>|WP_Error $response The answer.
	 * @param int                          $code     HTTP status (0 = none).
	 * @param int                          $attempt  Tries made so far (from 1).
	 * @param int                          $timeout  Seconds the call could take: a longer one (a log download) is
	 *                                               not tried again after a timeout.
	 * @return bool
	 */
	public static function retry( $method, $response, $code, $attempt, $timeout = 10 ) {
		if ( 'GET' !== strtoupper( (string) $method ) || ! self::background() ) {
			return false;
		}
		$delays = self::retry_delays();
		if ( $attempt > count( $delays ) ) {
			return false;
		}
		if ( is_wp_error( $response ) ) {
			if ( 'http_request_not_executed' === $response->get_error_code() ) {
				return false;
			}
			$kind = self::transport_kind( $response->get_error_message() );
			if ( ! in_array( $kind, array( 'timeout', 'connect', 'dns' ), true ) || ( 'timeout' === $kind && ( $attempt > 1 || (int) $timeout > 10 ) ) ) {
				return false;
			}
		} elseif ( ! ( 429 === (int) $code || in_array( (int) $code, array( 500, 502, 503, 504 ), true ) ) ) {
			return false;
		}
		$delay = $delays[ $attempt - 1 ];
		if ( ! is_wp_error( $response ) && 429 === (int) $code ) {
			$after = wp_remote_retrieve_header( $response, 'retry-after' );
			if ( is_string( $after ) && ctype_digit( $after ) ) {
				if ( (int) $after > 10 ) {
					return false; // Longer than a run should wait: the next run asks again.
				}
				$delay = max( $delay, (int) $after );
			}
		}
		if ( $delay > 0 ) {
			sleep( $delay );
		}
		return true;
	}

	/**
	 * The backoff, with every field present.
	 *
	 * @return array{fails:int, until:int, status:string, code:int, message:string, time:int}
	 */
	public static function backoff() {
		$b = get_option( self::BACKOFF, array() );
		$b = is_array( $b ) ? $b : array();
		return array(
			'fails'   => isset( $b['fails'] ) ? max( 0, (int) $b['fails'] ) : 0,
			'until'   => isset( $b['until'] ) ? (int) $b['until'] : 0,
			'status'  => isset( $b['status'] ) ? (string) $b['status'] : '',
			'code'    => isset( $b['code'] ) ? (int) $b['code'] : 0,
			'message' => isset( $b['message'] ) ? (string) $b['message'] : '',
			'time'    => isset( $b['time'] ) ? (int) $b['time'] : 0,
		);
	}

	/**
	 * Does cron wait before asking Bunny again?
	 *
	 * @return bool
	 */
	public static function backing_off() {
		return self::backoff()['until'] > time();
	}

	/**
	 * How long cron waits after this many failures in a row: not after the first (the next run is 15 minutes
	 * away anyway), then 30 minutes, 1, 2 and at most 4 hours.
	 *
	 * @param int $fails Failures in a row.
	 * @return int Seconds.
	 */
	public static function backoff_delay( $fails ) {
		$fails = (int) $fails;
		if ( $fails < 2 ) {
			return 0;
		}
		return (int) min( self::BACKOFF_MAX, 15 * MINUTE_IN_SECONDS * ( 2 ** min( 8, $fails - 1 ) ) );
	}

	/**
	 * Notes the answer of a run's first call (the pull zone): success ends the backoff, a failure makes it longer.
	 * ScrapeLock's own call budget ("many calls in 5 minutes", no HTTP status) is not Bunny failing.
	 *
	 * @param array<string, mixed> $res The call's result.
	 */
	public static function note_run( $res ) {
		$status = isset( $res['status'] ) ? (string) $res['status'] : 'error';
		$code   = isset( $res['code'] ) ? (int) $res['code'] : 0;
		if ( 'ok' === $status ) {
			if ( false !== get_option( self::BACKOFF, false ) ) {
				delete_option( self::BACKOFF );
			}
			return;
		}
		if ( 'wait' === $status && 0 === $code ) {
			return;
		}
		$b     = self::backoff();
		$fails = $b['fails'] + 1;
		$value = array(
			'fails'   => $fails,
			'until'   => time() + self::backoff_delay( $fails ),
			'status'  => $status,
			'code'    => $code,
			'message' => isset( $res['message'] ) ? substr( (string) $res['message'], 0, 500 ) : '',
			'time'    => time(),
		);
		if ( false === get_option( self::BACKOFF, false ) ) {
			add_option( self::BACKOFF, $value, '', false );
		} else {
			update_option( self::BACKOFF, $value, false );
		}
	}

	/* ---------- The connection check ---------- */

	/**
	 * One item of the checklist.
	 *
	 * @param string               $id     ID.
	 * @param string               $status ok | warn | fail | info.
	 * @param string               $label  What is checked.
	 * @param string               $detail What was found and what to do.
	 * @param array<string, mixed> $fix    A fix: kind post (action, nonce, op, label, confirm, cli) or link (url, label, cli).
	 * @return array{id:string, status:string, label:string, detail:string, fix:array<string, mixed>}
	 */
	private static function item( $id, $status, $label, $detail, $fix = array() ) {
		return array(
			'id'     => $id,
			'status' => $status,
			'label'  => $label,
			'detail' => $detail,
			'fix'    => $fix,
		);
	}

	/**
	 * A fix that posts one of the existing actions.
	 *
	 * @param string $action  admin-post action.
	 * @param string $nonce   Nonce action.
	 * @param string $op      Field "op" ('' = none).
	 * @param string $label   Button.
	 * @param string $cli     The same with WP-CLI.
	 * @param string $confirm Confirmation ('' = none).
	 * @return array<string, string>
	 */
	private static function post_fix( $action, $nonce, $op, $label, $cli, $confirm = '' ) {
		return array(
			'kind'    => 'post',
			'action'  => $action,
			'nonce'   => $nonce,
			'op'      => $op,
			'label'   => $label,
			'cli'     => $cli,
			'confirm' => $confirm,
		);
	}

	/**
	 * A fix that is a link to a setting.
	 *
	 * @param string $tab    Settings tab.
	 * @param string $anchor Section.
	 * @param string $label  Link text.
	 * @return array<string, string>
	 */
	private static function link_fix( $tab, $anchor, $label ) {
		return array(
			'kind'  => 'link',
			'url'   => PNCP_Status::settings_url( array( 'tab' => $tab ) ) . ( '' !== $anchor ? '#' . $anchor : '' ),
			'label' => $label,
			'cli'   => '',
		);
	}

	/**
	 * The most Edge Rules a pull zone may have, when known (filter `pncp_bunny_edge_rule_limit`; 0 = unknown).
	 * Bunny's documentation could not be checked for this number when 3.14.0 was written, so none is assumed.
	 *
	 * @return int
	 */
	public static function edge_rule_limit() {
		/**
		 * Filters the most Edge Rules Bunny allows on one pull zone (0 = unknown, the default).
		 *
		 * @param int $limit Rules.
		 */
		return max( 0, (int) apply_filters( 'pncp_bunny_edge_rule_limit', 0 ) );
	}

	/**
	 * Runs the check (one call to Bunny) and keeps the result.
	 *
	 * @return array{time:int, zone:string, fails:int, warns:int, items:array<int, array<string, mixed>>}
	 */
	public static function run() {
		$items = array();
		$c     = PNCP_Bunny::credentials();
		if ( null === $c ) {
			$items[] = self::item( 'connection', 'fail', __( 'Connection', 'scrapelock' ), __( 'Bunny CDN is not connected.', 'scrapelock' ) . ' ' . __( 'Enter the pull zone ID and the API key on the Bunny CDN card, or set “Blocking at the CDN” to Bunny CDN.', 'scrapelock' ) );
			return self::finish( '', $items );
		}
		$res = PNCP_Bunny::api( $c, 'GET', '/pullzone/' . rawurlencode( $c['zone'] ) );
		// 1. The API key and what it may do.
		if ( 'ok' !== $res['status'] ) {
			$items[] = self::item( 'api_key', 'fail', __( 'API key and pull zone', 'scrapelock' ), (string) $res['message'] );
			$items   = array_merge( $items, self::local_items( null ) );
			return self::finish( $c['zone'], $items );
		}
		$zone  = $res['json'];
		$wrote = false;
		foreach ( PNCP_Bunny::list_ours() as $rule ) {
			if ( $rule['zone'] === $c['zone'] && ( $rule['updated'] > 0 || $rule['created'] > 0 ) ) {
				$wrote = true;
				break;
			}
		}
		$where   = PNCP_Bunny::key_from_config() || ( 'edge' === $c['source'] && PNCP_Edge::token_from_config() )
			? __( 'The key is set in wp-config.php, not stored in the database.', 'scrapelock' )
			: __( 'The key is stored in the database; to keep it out, define SCRAPELOCK_BUNNY_KEY in wp-config.php instead.', 'scrapelock' );
		$items[] = self::item(
			'api_key',
			'ok',
			__( 'API key and pull zone', 'scrapelock' ),
			( $wrote
				? __( 'Bunny accepts the key: it reads this pull zone, and changed its Edge Rules for ScrapeLock before.', 'scrapelock' )
				: __( 'Bunny accepts the key and it reads this pull zone. Whether it may change Edge Rules shows with the first lock (Bunny\'s account keys may do both).', 'scrapelock' ) ) . ' ' . $where
		);
		// 2. The pull zone.
		$items[] = self::zone_item( $zone, $c );
		// 3. Edge Rules against Bunny's limit.
		$items[] = self::rules_item( $zone, $c );
		// 4. Logging.
		$log     = PNCP_Bunny::bunny_logging_check( $zone );
		$status  = 'on' === $log['status'] ? 'ok' : ( 'off' === $log['status'] ? 'fail' : 'warn' );
		$fix     = 'off' === $log['status'] && ! PNCP_Lockdown::is_locked() ? self::post_fix( PNCP_Bunny::ACTION, PNCP_Bunny::ACTION, 'logging_on', __( 'Turn on logging at Bunny', 'scrapelock' ), 'wp scrapelock bunny logging --enable', __( 'Turn on logging for this pull zone at Bunny? Bunny then keeps a log of every request (IP, address, User-Agent) for 3 days.', 'scrapelock' ) ) : array();
		$items[] = self::item( 'logging', $status, __( 'Logging at the pull zone', 'scrapelock' ), (string) $log['message'] . ( 'ok' === $status ? '' : ' ' . PNCP_Bunny::logging_how() ), $fix );
		// 5. Error responses in Bunny's cache.
		$items[] = self::cache_item( $zone );
		// 6.–8. This site's side: only through the CDN, the visitor's IP, the import.
		$items = array_merge( $items, self::local_items( $zone ) );
		return self::finish( $c['zone'], $items );
	}

	/**
	 * The pull zone: its name, not suspended, and this site's address among its hostnames.
	 *
	 * @param array<mixed>                     $zone The pull zone as JSON.
	 * @param array{zone:string, token:string} $c    Credentials.
	 * @return array<string, mixed>
	 */
	private static function zone_item( $zone, $c ) {
		$f     = self::ZONE_FIELDS;
		$name  = isset( $zone[ $f['name'] ] ) && is_scalar( $zone[ $f['name'] ] ) ? sanitize_text_field( (string) $zone[ $f['name'] ] ) : '';
		$label = __( 'Pull zone', 'scrapelock' );
		/* translators: 1: pull zone ID, 2: pull zone name */
		$what = sprintf( __( 'Pull zone %1$s (%2$s).', 'scrapelock' ), $c['zone'], '' !== $name ? $name : '-' );
		if ( ! empty( $zone[ $f['suspended'] ] ) ) {
			return self::item( 'pull_zone', 'fail', $label, $what . ' ' . __( 'Bunny has suspended this pull zone: it serves nothing until it is active again (see Billing in the bunny.net dashboard).', 'scrapelock' ) );
		}
		if ( ! isset( $zone[ $f['hostnames'] ] ) || ! is_array( $zone[ $f['hostnames'] ] ) ) {
			return self::item( 'pull_zone', 'ok', $label, $what );
		}
		$hosts = array();
		foreach ( $zone[ $f['hostnames'] ] as $host ) {
			$value = is_array( $host ) && isset( $host['Value'] ) ? $host['Value'] : $host;
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$hosts[] = strtolower( sanitize_text_field( (string) $value ) );
			}
		}
		$site = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $site || in_array( $site, $hosts, true ) ) {
			return self::item( 'pull_zone', 'ok', $label, $what . ' ' . __( 'This site\'s address is one of its hostnames.', 'scrapelock' ) );
		}
		/* translators: 1: this site's host name, 2: list of host names */
		return self::item( 'pull_zone', 'warn', $label, $what . ' ' . sprintf( __( 'This site\'s address (%1$s) is not among the pull zone\'s hostnames (%2$s). If the pull zone serves only files (a CDN subdomain), visitors of the pages do not pass through Bunny, and its logs and Edge Rules do not cover them.', 'scrapelock' ), $site, implode( ', ', array_slice( $hosts, 0, 10 ) ) ) );
	}

	/**
	 * The Edge Rules of the pull zone: how many, how many are ScrapeLock's, and Bunny's limit when known.
	 *
	 * @param array<mixed>                     $zone The pull zone as JSON.
	 * @param array{zone:string, token:string} $c    Credentials.
	 * @return array<string, mixed>
	 */
	private static function rules_item( $zone, $c ) {
		$label = __( 'Edge Rules', 'scrapelock' );
		$key   = self::ZONE_FIELDS['edge_rules'];
		if ( ! isset( $zone[ $key ] ) || ! is_array( $zone[ $key ] ) ) {
			return self::item( 'edge_rules', 'warn', $label, __( 'Bunny\'s answer did not list the Edge Rules of the pull zone; ScrapeLock leaves its rules as they are until it does.', 'scrapelock' ) );
		}
		$total = count( $zone[ $key ] );
		$ours  = 0;
		$live  = array();
		foreach ( $zone[ $key ] as $rule ) {
			if ( is_array( $rule ) && isset( $rule['Guid'] ) && is_scalar( $rule['Guid'] ) ) {
				$live[ strtolower( (string) $rule['Guid'] ) ] = true;
			}
		}
		foreach ( PNCP_Bunny::list_ours() as $rule ) {
			if ( $rule['zone'] === $c['zone'] ) {
				foreach ( $rule['guids'] as $guid ) {
					$ours += isset( $live[ strtolower( (string) $guid ) ] ) ? 1 : 0;
				}
			}
		}
		/* translators: 1: Edge Rules in all, 2: of them made by ScrapeLock */
		$text  = sprintf( __( '%1$s Edge Rules on the pull zone, %2$s of them made by ScrapeLock.', 'scrapelock' ), number_format_i18n( $total ), number_format_i18n( $ours ) );
		$limit = self::edge_rule_limit();
		if ( $limit <= 0 ) {
			return self::item( 'edge_rules', 'ok', $label, $text . ' ' . __( 'Bunny\'s limit on Edge Rules per pull zone is not known to ScrapeLock; if Bunny refuses a new rule, remove rules you no longer need in the dashboard.', 'scrapelock' ) );
		}
		/* translators: %s: the limit */
		$text .= ' ' . sprintf( __( 'Limit: %s.', 'scrapelock' ), number_format_i18n( $limit ) );
		if ( $total >= $limit ) {
			return self::item( 'edge_rules', 'fail', $label, $text . ' ' . __( 'The pull zone is full: Bunny refuses new rules. Remove rules you no longer need.', 'scrapelock' ) );
		}
		if ( $total >= 0.8 * $limit ) {
			return self::item( 'edge_rules', 'warn', $label, $text . ' ' . __( 'Close to the limit: a new lock may need more rules than are left (a lock can take several).', 'scrapelock' ) );
		}
		return self::item( 'edge_rules', 'ok', $label, $text );
	}

	/**
	 * Does Bunny keep error responses (ScrapeLock's 403 and 429) in its cache? Advice only: Bunny's cache settings
	 * are changed in the dashboard.
	 *
	 * @param array<mixed> $zone The pull zone as JSON.
	 * @return array<string, mixed>
	 */
	private static function cache_item( $zone ) {
		$label  = __( 'Refusals kept out of Bunny\'s cache', 'scrapelock' );
		$errors = self::ZONE_FIELDS['cache_errors'];
		$age    = self::ZONE_FIELDS['cache_max_age'];
		$how    = __( 'In the bunny.net dashboard: the pull zone → Caching → General: turn off caching of error responses, and leave “Cache expiration time” on “Respect origin Cache-Control”.', 'scrapelock' );
		if ( ! array_key_exists( $errors, $zone ) && ! array_key_exists( $age, $zone ) ) {
			return self::item( 'error_cache', 'info', $label, __( 'Bunny\'s answer did not say how it caches error responses.', 'scrapelock' ) . ' ' . __( 'ScrapeLock sends its refusals (403, 429, the human check page) with “Cache-Control: no-store”. Make sure Bunny does not keep them anyway.', 'scrapelock' ) . ' ' . $how );
		}
		if ( ! empty( $zone[ $errors ] ) ) {
			return self::item( 'error_cache', 'fail', $label, __( 'Bunny is set to cache error responses: one refused bot can make Bunny serve ScrapeLock\'s 403 or 429 to every visitor of that page for as long as it keeps it.', 'scrapelock' ) . ' ' . $how );
		}
		$max = isset( $zone[ $age ] ) && is_numeric( $zone[ $age ] ) ? (int) $zone[ $age ] : -1;
		if ( $max > 0 ) {
			/* translators: %s: seconds */
			return self::item( 'error_cache', 'warn', $label, sprintf( __( 'Bunny overrides the cache time of the pages (%s seconds), so it may keep answers that ScrapeLock marked “no-store”, refusals among them.', 'scrapelock' ), number_format_i18n( $max ) ) . ' ' . $how );
		}
		return self::item( 'error_cache', 'ok', $label, __( 'Bunny does not cache error responses and follows the origin\'s Cache-Control.', 'scrapelock' ) );
	}

	/**
	 * 3.14.3: is the rule that sends the CDN secret among the Edge Rules of the pull zone, switched on? True also when
	 * Bunny's answer does not list them.
	 *
	 * @param array<mixed>|null $zone The pull zone as JSON.
	 * @return bool
	 */
	private static function sends_secret( $zone ) {
		$key = self::ZONE_FIELDS['edge_rules'];
		$our = PNCP_Bunny::list_ours();
		if ( ! isset( $zone[ $key ] ) || ! is_array( $zone[ $key ] ) || ! isset( $our[ PNCP_Bunny::SECRET_RULE ] ) ) {
			return true;
		}
		foreach ( $zone[ $key ] as $rule ) {
			if ( is_array( $rule ) && isset( $rule['Guid'] ) && is_scalar( $rule['Guid'] ) && in_array( strtolower( (string) $rule['Guid'] ), $our[ PNCP_Bunny::SECRET_RULE ]['guids'], true ) ) {
				return ! isset( $rule['Enabled'] ) || ! empty( $rule['Enabled'] );
			}
		}
		return false;
	}

	/**
	 * The items from this site's own settings: only through the CDN, the visitor's real IP, the import, the API's
	 * recent failures.
	 *
	 * @param array<mixed>|null $zone The pull zone as JSON (null = Bunny did not answer).
	 * @return array<int, array<string, mixed>>
	 */
	private static function local_items( $zone ) {
		$items  = array();
		$s      = PNCP_Options::stored();
		$secret = PNCP_Bunny::cdn_secret();
		$locked = PNCP_Lockdown::is_locked();
		// Only through the CDN: the secret, the rule that sends it, the setting, the server rules.
		$label = __( 'The server answers only Bunny', 'scrapelock' );
		$rule  = PNCP_Bunny::secret_rule_state();
		if ( '' === $secret ) {
			$items[] = self::item( 'origin_only', 'warn', $label, __( 'No CDN shared secret is set: the server cannot tell Bunny\'s requests from requests sent straight to its address, which go around every rule at Bunny.', 'scrapelock' ), self::link_fix( 'bots', 'pncp-sec-ip', __( 'Set a CDN shared secret', 'scrapelock' ) ) );
		} elseif ( PNCP_Bunny::secret_rule_moved() || ( 'on' === $rule && ! self::sends_secret( $zone ) ) ) {
			// 3.14.3: another pull zone than the one the rule was made at, or the rule is gone or off at Bunny.
			$items[] = self::item(
				'origin_only',
				PNCP_Origin::active() ? 'fail' : 'warn',
				$label,
				__( 'This pull zone does not send the CDN secret: the Edge Rule that adds it is missing or switched off there.', 'scrapelock' ) . ( PNCP_Origin::active() ? ' ' . __( '“Only through the CDN” is on, so every visitor who comes through this pull zone is refused.', 'scrapelock' ) : '' ),
				$locked ? array() : self::post_fix( PNCP_Bunny::ACTION, PNCP_Bunny::ACTION, 'secret_on', __( 'Send the CDN secret from Bunny', 'scrapelock' ), 'wp scrapelock bunny secret on' )
			);
		} elseif ( 'on' !== $rule ) {
			$items[] = self::item(
				'origin_only',
				'warn',
				$label,
				'stale' === $rule ? __( 'The Edge Rule at Bunny sends an older CDN secret; the next run sends the current one.', 'scrapelock' ) : __( 'A CDN shared secret is set, but Bunny does not send it yet.', 'scrapelock' ),
				$locked ? array() : self::post_fix( PNCP_Bunny::ACTION, PNCP_Bunny::ACTION, 'secret_on', __( 'Send the CDN secret from Bunny', 'scrapelock' ), 'wp scrapelock bunny secret on' )
			);
		} elseif ( ! PNCP_Origin::active() ) {
			$items[] = self::item( 'origin_only', 'warn', $label, __( 'Bunny sends the CDN secret, but “Only through the CDN” is off: requests sent straight to the server\'s address are still answered. Turn it on (Bots → Real visitor IP) from a page opened through Bunny.', 'scrapelock' ), self::link_fix( 'bots', 'pncp-sec-ip', __( 'Open “Only through the CDN”', 'scrapelock' ) ) );
		} elseif ( ! PNCP_Rules_State::in_use() ) {
			$items[] = self::item( 'origin_only', 'warn', $label, __( 'WordPress refuses requests that go around Bunny, but pages from Nginx\'s fastcgi cache and static files are served before WordPress runs. Install the server rules, which refuse them first.', 'scrapelock' ), self::link_fix( 'rules', '', __( 'Open the server rules', 'scrapelock' ) ) );
		} elseif ( PNCP_Rules_State::is_stale() ) {
			$items[] = self::item( 'origin_only', 'warn', $label, __( 'The server rules on the server are out of date: install the current ones so they hold the current CDN secret.', 'scrapelock' ), self::link_fix( 'rules', '', __( 'Open the server rules', 'scrapelock' ) ) );
		} else {
			$items[] = self::item( 'origin_only', 'ok', $label, __( 'Bunny sends the CDN secret, “Only through the CDN” is on and the server rules refuse requests without it, also before the page cache.', 'scrapelock' ) );
		}
		// The visitor's real IP from Bunny.
		$label  = __( 'Real visitor IP (X-Real-IP)', 'scrapelock' );
		$header = isset( $s['ip_header'] ) ? (string) $s['ip_header'] : 'remote_addr';
		if ( ! empty( $s['trust_bunny'] ) && in_array( $header, array( 'x_real_ip', 'x_forwarded_for' ), true ) ) {
			$items[] = self::item( 'real_ip', 'ok', $label, 'x_real_ip' === $header ? __( 'ScrapeLock reads the visitor from X-Real-IP, trusted only from Bunny\'s edge servers.', 'scrapelock' ) : __( 'ScrapeLock reads the visitor from X-Forwarded-For, trusted from Bunny\'s edge servers. X-Real-IP is the simpler choice behind Bunny.', 'scrapelock' ) );
		} else {
			$items[] = self::item( 'real_ip', 'warn', $label, __( 'ScrapeLock does not read the visitor\'s IP from Bunny: behind Bunny every visitor may appear with a Bunny address, and limits and blocks then hit Bunny itself.', 'scrapelock' ), self::post_fix( 'pncp_bunny_ip', 'pncp_bunny_ip', '', __( 'Use X-Real-IP from Bunny', 'scrapelock' ), 'wp scrapelock settings set ip_header x_real_ip; wp scrapelock settings set trust_bunny 1' ) );
		}
		// The import keeps up.
		$stale = PNCP_Bunny::import_stale();
		if ( '' !== $stale ) {
			$items[] = self::item( 'import', 'warn', __( 'Import of the logs', 'scrapelock' ), $stale . ' ' . PNCP_Bunny::cron_advice() );
		}
		// Recent failures of Bunny's API in the background runs.
		$b = self::backoff();
		if ( $b['fails'] > 0 ) {
			/* translators: 1: number of failed runs, 2: error message */
			$text = sprintf( __( 'The last %1$s background runs could not talk to Bunny: %2$s', 'scrapelock' ), number_format_i18n( $b['fails'] ), $b['message'] );
			if ( $b['until'] > time() ) {
				/* translators: %s: how long, e.g. "30 mins" */
				$text .= ' ' . sprintf( __( 'Cron waits %s before it asks Bunny again; “Import now” asks at once.', 'scrapelock' ), human_time_diff( time(), $b['until'] ) );
			}
			$items[] = self::item( 'api_errors', null === $zone ? 'fail' : 'warn', __( 'Bunny\'s API in the background', 'scrapelock' ), $text );
		}
		return $items;
	}

	/**
	 * Counts and keeps the result.
	 *
	 * @param string                           $zone  Pull zone.
	 * @param array<int, array<string, mixed>> $items Items.
	 * @return array{time:int, zone:string, fails:int, warns:int, items:array<int, array<string, mixed>>}
	 */
	private static function finish( $zone, $items ) {
		$out = array(
			'time'  => time(),
			'zone'  => (string) $zone,
			'fails' => count( wp_list_filter( $items, array( 'status' => 'fail' ) ) ),
			'warns' => count( wp_list_filter( $items, array( 'status' => 'warn' ) ) ),
			'items' => $items,
		);
		if ( false === get_option( self::RESULT, false ) ) {
			add_option( self::RESULT, $out, '', false );
		} else {
			update_option( self::RESULT, $out, false );
		}
		return $out;
	}

	/**
	 * The last result, or null.
	 *
	 * @return array{time:int, zone:string, fails:int, warns:int, items:array<int, array<string, mixed>>}|null
	 */
	public static function last() {
		$r = get_option( self::RESULT, null );
		return is_array( $r ) && isset( $r['items'] ) && is_array( $r['items'] ) ? $r : null;
	}

	/* ---------- wp-admin ---------- */

	/**
	 * The admin-post handler (action pncp_bunny_check): op "run" here, ops "shield_*" for PNCP_Bunny_Shield.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'run' === $op ) {
			$r = self::run();
			if ( $r['fails'] > 0 ) {
				/* translators: 1: problems, 2: points to check */
				self::done( new WP_Error( 'pncp_bunny_check', sprintf( __( 'Connection check: %1$s problems, %2$s points to check. See the list below.', 'scrapelock' ), number_format_i18n( $r['fails'] ), number_format_i18n( $r['warns'] ) ) ) );
			}
			/* translators: %s: points to check */
			self::done( $r['warns'] > 0 ? sprintf( __( 'Connection check: no problem, %s points to check. See the list below.', 'scrapelock' ), number_format_i18n( $r['warns'] ) ) : __( 'Connection check: everything is in order.', 'scrapelock' ) );
		}
		if ( 0 === strpos( $op, 'shield_' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above with check_admin_referer().
			$ack = ! empty( $_POST['ack'] );
			self::done( PNCP_Bunny_Shield::admin_op( substr( $op, 7 ), $ack ) );
		}
		self::done( new WP_Error( 'pncp_unknown', __( 'Unknown action.', 'scrapelock' ) ) );
	}

	/**
	 * Back to the Bunny card, with the result shown once (the card's own notice).
	 *
	 * @param string|WP_Error $result Message or error.
	 */
	private static function done( $result ) {
		$notice = is_wp_error( $result ) ? array( 'error', $result->get_error_message() ) : array( 'success', (string) $result );
		set_transient( 'pncp_bunny_msg_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		$back = wp_get_referer();
		if ( ! $back ) {
			$back = PNCP_Status::settings_url( array( 'tab' => 'bots' ) );
		}
		wp_safe_redirect( PNCP_Edge::reopen( remove_query_arg( array( 'pncp_message' ), $back ), 'pncp-bunny' ) );
		exit;
	}

	/**
	 * A small form that posts to admin-post.php.
	 *
	 * @param string                $action  admin-post action.
	 * @param string                $nonce   Nonce action.
	 * @param array<string, string> $fields  Fields.
	 * @param string                $label   Button.
	 * @param string                $css     Button class.
	 * @param string                $confirm Confirmation ('' = none).
	 * @param string                $extra   Markup before the button (already escaped).
	 */
	public static function form( $action, $nonce, $fields, $label, $css = 'button button-small', $confirm = '', $extra = '' ) {
		printf( '<form method="post" action="%s" class="pncp-bunny-form" style="display:inline-block;margin:0 4px 4px 0">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( $nonce, '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
		printf(
			'<button type="submit" class="%1$s"%3$s>%2$s</button></form>',
			esc_attr( $css ),
			esc_html( $label ),
			'' !== $confirm ? ' onclick="return window.confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');"' : ''
		);
	}

	/**
	 * The status word of an item.
	 *
	 * @param string $status ok | warn | fail | info.
	 * @return string
	 */
	public static function status_word( $status ) {
		$words = array(
			'ok'   => __( 'OK', 'scrapelock' ),
			'warn' => __( 'Check', 'scrapelock' ),
			'fail' => __( 'Problem', 'scrapelock' ),
			'info' => __( 'Note', 'scrapelock' ),
		);
		return isset( $words[ $status ] ) ? $words[ $status ] : $words['info'];
	}

	/**
	 * The "Connection check" part of the Bunny card: the last result and the button. Reads only stored options.
	 *
	 * @param bool $locked Site locked (Lockdown).
	 */
	public static function render( $locked ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<h3 id="pncp-bunny-check">' . esc_html__( 'Connection check', 'scrapelock' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Checks in one click: the API key and the pull zone, the Edge Rules, logging, that the server answers only Bunny, that Bunny does not cache refusals, and the real visitor IP. It changes nothing; the buttons next to a point fix it.', 'scrapelock' ) . '</p>';
		$last = self::last();
		if ( null !== $last ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Last check: %s', 'scrapelock' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) ) ) . '</p>';
			echo '<ul class="pncp-list-status pncp-bunny-check">';
			foreach ( $last['items'] as $item ) {
				$status = isset( $item['status'] ) ? (string) $item['status'] : 'info';
				echo '<li class="pncp-bunny-check-' . esc_attr( $status ) . ( in_array( $status, array( 'fail', 'warn' ), true ) ? ' pncp-edge-error' : '' ) . '" data-check="' . esc_attr( isset( $item['id'] ) ? (string) $item['id'] : '' ) . '">';
				echo '<strong>' . esc_html( self::status_word( $status ) . ' · ' . ( isset( $item['label'] ) ? (string) $item['label'] : '' ) ) . '</strong> ';
				echo esc_html( isset( $item['detail'] ) ? (string) $item['detail'] : '' );
				$fix = isset( $item['fix'] ) && is_array( $item['fix'] ) ? $item['fix'] : array();
				if ( $fix && ! $locked && 'ok' !== $status ) {
					echo '<br>';
					if ( 'post' === $fix['kind'] ) {
						self::form( (string) $fix['action'], (string) $fix['nonce'], '' !== (string) $fix['op'] ? array( 'op' => (string) $fix['op'] ) : array(), (string) $fix['label'], 'button button-small', (string) $fix['confirm'] );
					} elseif ( 'link' === $fix['kind'] ) {
						echo '<a class="button button-small" href="' . esc_url( (string) $fix['url'] ) . '">' . esc_html( (string) $fix['label'] ) . '</a>';
					}
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '<p>';
		self::form( self::ACTION, self::ACTION, array( 'op' => 'run' ), null === $last ? __( 'Run the connection check', 'scrapelock' ) : __( 'Check again', 'scrapelock' ) );
		echo '</p>';
	}

	/* ---------- WP-CLI ---------- */

	/**
	 * "wp scrapelock bunny check [--format=…]": the checklist; exits with 1 when a point is a problem.
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public static function cli( $args, $assoc_args ) {
		unset( $args );
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$r      = self::run();
		$rows   = array();
		foreach ( $r['items'] as $item ) {
			$fix    = isset( $item['fix'] ) && is_array( $item['fix'] ) ? $item['fix'] : array();
			$rows[] = array(
				'check'  => (string) $item['id'],
				'status' => (string) $item['status'],
				'detail' => (string) $item['detail'],
				'fix'    => 'ok' === $item['status'] || ! $fix ? '' : ( '' !== (string) $fix['cli'] ? (string) $fix['cli'] : (string) $fix['label'] ),
			);
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'check', 'status', 'detail', 'fix' ) );
		if ( $r['fails'] > 0 ) {
			/* translators: %d: number of problems */
			WP_CLI::error( sprintf( __( '%d problems found.', 'scrapelock' ), $r['fails'] ) );
		}
		if ( 'table' === $format ) {
			WP_CLI::success( $r['warns'] > 0 ? __( 'No problem; some points to check.', 'scrapelock' ) : __( 'Everything is in order.', 'scrapelock' ) );
		}
	}
}
