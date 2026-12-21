<?php
/**
 * 3.14.0: the "ScrapeLock Sites" page (Settings → ScrapeLock Sites): the sites this hub watches, and the hubs that
 * may read this site.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The admin page of Sites, its form actions and the refresh of one site (admin-ajax).
 */
final class PNCP_Hub_Admin {

	/**
	 * Page slug.
	 */
	const PAGE = 'scrapelock-sites';

	/**
	 * admin-post / admin-ajax action.
	 */
	const ACTION = 'pncp_hub';

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION . '_refresh', array( __CLASS__, 'ajax_refresh' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Adds the page to the Settings menu.
	 */
	public static function menu() {
		add_options_page(
			__( 'ScrapeLock Sites', 'scrapelock' ),
			__( 'ScrapeLock Sites', 'scrapelock' ),
			// As the ScrapeLock page: administrators keep only "read" while the site is locked, and still see it.
			PNCP_Lockdown::is_owner( get_current_user_id() ) ? 'read' : 'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * The page's address.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Style and script of the page.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'pncp-hub', PNCP_URL . 'assets/css/hub.css', array(), PNCP_VERSION );
		wp_enqueue_script( 'pncp-hub', PNCP_URL . 'assets/js/hub.js', array(), PNCP_VERSION, true );
		wp_localize_script(
			'pncp-hub',
			'pncpHub',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::ACTION . '_refresh' ),
				'i18n'    => array(
					'refreshing' => __( 'Refreshing…', 'scrapelock' ),
					'failed'     => __( 'No answer in time.', 'scrapelock' ),
					'confirm'    => __( 'Are you sure?', 'scrapelock' ),
				),
			)
		);
	}

	/* ---------- Actions ---------- */

	/**
	 * A message for the next page view of this user.
	 *
	 * @param string $type success | error | warning.
	 * @param string $text Text.
	 */
	private static function notice( $type, $text ) {
		set_transient( 'pncp_hub_notice_' . get_current_user_id(), array( $type, $text ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Back to the page.
	 */
	private static function back() {
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * A posted text field.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function field( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checked the nonce.
	}

	/**
	 * The form actions (admin-post.php?action=pncp_hub, field "do"): each has its own nonce.
	 */
	public static function handle() {
		$do = self::field( 'do' );
		if ( ! in_array( $do, array( 'code', 'cancel_code', 'perms', 'revoke', 'connect', 'disconnect', 'refresh', 'act' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'scrapelock' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( self::ACTION . '_' . $do );
		// Reading (a refresh) is allowed while locked, as the page itself; every change needs manage_options, which
		// Lockdown takes away while the site is locked.
		$allowed = 'refresh' === $do ? PNCP_Lockdown::can( 'manage_options' ) : current_user_can( 'manage_options' );
		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		call_user_func( array( __CLASS__, 'do_' . $do ) );
		self::back();
	}

	/**
	 * A new connection code: kept encrypted for a few minutes, shown once on the page.
	 */
	private static function do_code() {
		$r = PNCP_Hub::create_code();
		if ( is_wp_error( $r ) ) {
			self::notice( 'error', $r->get_error_message() );
			return;
		}
		set_transient( 'pncp_hub_shown_' . get_current_user_id(), PNCP_Hub::seal( $r['code'] ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Throws the pending code away.
	 */
	private static function do_cancel_code() {
		PNCP_Hub::cancel_code();
		self::notice( 'success', __( 'The connection code was cancelled.', 'scrapelock' ) );
	}

	/**
	 * Saves what a hub may do.
	 */
	private static function do_perms() {
		$perms = array();
		foreach ( array_keys( PNCP_Hub::permissions() ) as $perm ) {
			$perms[ $perm ] = '' !== self::field( 'perm_' . $perm ) ? 1 : 0;
		}
		$ips = '' !== self::field( 'ips' );
		$r   = PNCP_Hub::set_permissions( self::field( 'hub' ), $perms, $ips );
		self::notice( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : __( 'Saved.', 'scrapelock' ) );
	}

	/**
	 * Removes a hub.
	 */
	private static function do_revoke() {
		$r = PNCP_Hub::revoke_hub( self::field( 'hub' ) );
		self::notice( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : __( 'The hub can no longer read this site.', 'scrapelock' ) );
	}

	/**
	 * Connects a site with its code.
	 */
	private static function do_connect() {
		$code = isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? sanitize_textarea_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checked the nonce.
		$r    = PNCP_Hub::connect( $code );
		if ( is_wp_error( $r ) ) {
			/* translators: %s: error message */
			self::notice( 'error', sprintf( __( 'The site could not be connected: %s', 'scrapelock' ), $r->get_error_message() ) );
			return;
		}
		$site = PNCP_Hub::sites()[ $r ];
		/* translators: %s: site name or address */
		self::notice( 'success', sprintf( __( 'Connected: %s', 'scrapelock' ), '' !== (string) $site['name'] ? (string) $site['name'] : (string) $site['home'] ) );
	}

	/**
	 * Disconnects a site.
	 */
	private static function do_disconnect() {
		$r = PNCP_Hub::disconnect( self::field( 'site' ) );
		if ( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'scrapelock_hub_unknown', 'scrapelock_hub_locked' ), true ) ) {
			self::notice( 'error', $r->get_error_message() );
			return;
		}
		/* translators: %s: error message */
		self::notice( is_wp_error( $r ) ? 'warning' : 'success', is_wp_error( $r ) ? sprintf( __( 'Removed here, but the site could not be told (%s): revoke this hub on the site too.', 'scrapelock' ), $r->get_error_message() ) : __( 'Disconnected on both sides.', 'scrapelock' ) );
	}

	/**
	 * Refreshes every site (without JavaScript).
	 */
	private static function do_refresh() {
		$r = PNCP_Hub::refresh_all( 30 );
		/* translators: 1: sites refreshed, 2: sites that failed, 3: sites left for later */
		self::notice( $r['failed'] ? 'warning' : 'success', sprintf( __( 'Refreshed: %1$d. Failed: %2$d. Left for the next refresh: %3$d.', 'scrapelock' ), $r['done'], $r['failed'], $r['left'] ) );
	}

	/**
	 * A remote action.
	 */
	private static function do_act() {
		$action = self::field( 'remote' );
		if ( ! in_array( $action, array( 'emergency_start', 'emergency_stop', 'refresh_lists', 'purge_cdn' ), true ) ) {
			return;
		}
		$r = PNCP_Hub::remote_action( self::field( 'site' ), $action, max( 1, min( PNCP_Hub::MAX_HOURS, (int) self::field( 'hours' ) ) ) );
		/* translators: %s: error message */
		self::notice( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? sprintf( __( 'The site refused: %s', 'scrapelock' ), $r->get_error_message() ) : __( 'Done.', 'scrapelock' ) );
	}

	/**
	 * Refreshes one site (the page's script asks for each site on its own, so a slow one holds up only its row).
	 */
	public static function ajax_refresh() {
		check_ajax_referer( self::ACTION . '_refresh', 'nonce' );
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$id    = isset( $_POST['site'] ) && is_string( $_POST['site'] ) ? sanitize_key( wp_unslash( $_POST['site'] ) ) : '';
		$sites = PNCP_Hub::sites();
		if ( ! isset( $sites[ $id ] ) ) {
			wp_send_json_error( null, 404 );
		}
		$entry = PNCP_Hub::refresh_site( $id );
		wp_send_json_success(
			array(
				'row'    => self::row_html( $id, $sites[ $id ], $entry ),
				'totals' => self::totals_html(),
			)
		);
	}

	/* ---------- Page ---------- */

	/**
	 * A small form posting to admin-post with its nonce.
	 *
	 * @param string               $what    Action.
	 * @param array<string,string> $fields  Hidden fields.
	 * @param string               $label   Button.
	 * @param string               $css     Button class.
	 * @param bool                 $confirm Ask first.
	 * @param string               $extra   More HTML inside the form (already escaped).
	 * @return string
	 */
	private static function button( $what, $fields, $label, $css = 'button', $confirm = false, $extra = '' ) {
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pncp-hub-inline' . ( $confirm ? ' pncp-hub-confirm' : '' ) . '">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $what ) . '">';
		$html .= wp_nonce_field( self::ACTION . '_' . $what, '_wpnonce', true, false );
		foreach ( $fields as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		return $html . $extra . '<button type="submit" class="' . esc_attr( $css ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The form of a remote action.
	 *
	 * @param string $id      Site id.
	 * @param string $remote  Action.
	 * @param string $label   Button.
	 * @param bool   $confirm Ask first.
	 * @param string $extra   More HTML inside the form (already escaped).
	 * @return string
	 */
	private static function act( $id, $remote, $label, $confirm = false, $extra = '' ) {
		$fields = array(
			'site'   => $id,
			'remote' => $remote,
		);
		return self::button( 'act', $fields, $label, 'button', $confirm, $extra );
	}

	/**
	 * A date and time in the site's format, or a dash.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function when( $time ) {
		if ( (int) $time <= 0 ) {
			return '–';
		}
		/* translators: %s: time difference, e.g. "5 mins" */
		return sprintf( __( '%s ago', 'scrapelock' ), human_time_diff( (int) $time, time() ) );
	}

	/**
	 * The status words.
	 *
	 * @return array<string, string>
	 */
	private static function levels() {
		return array(
			'ok'      => __( 'OK', 'scrapelock' ),
			'warn'    => __( 'Check', 'scrapelock' ),
			'bad'     => __( 'Problem', 'scrapelock' ),
			'unknown' => __( 'Unknown', 'scrapelock' ),
		);
	}

	/**
	 * The totals across sites.
	 *
	 * @return string HTML.
	 */
	public static function totals_html() {
		$t     = PNCP_Hub::totals();
		$cards = array(
			array( 'sites', __( 'Sites', 'scrapelock' ), $t['sites'] ),
			array( 'ok', __( 'OK', 'scrapelock' ), $t['ok'] ),
			array( 'warn', __( 'To check', 'scrapelock' ), $t['warn'] ),
			array( 'bad', __( 'With problems or unreachable', 'scrapelock' ), $t['bad'] ),
			array( 'blocked', __( 'Blocked, 24 hours', 'scrapelock' ), $t['blocked_24h'] ),
			array( 'blocked', __( 'Blocked, 7 days', 'scrapelock' ), $t['blocked_7d'] ),
			array( 'blocked', __( 'Attacks, 7 days', 'scrapelock' ), $t['attacks_7d'] ),
			array( 'warn', __( 'In Emergency Mode', 'scrapelock' ), $t['emergency'] ),
		);
		$html  = '<div class="pncp-hub-totals" id="pncp-hub-totals">';
		foreach ( $cards as $card ) {
			$html .= '<div class="pncp-hub-total pncp-hub-' . esc_attr( $card[0] ) . '"><strong>' . esc_html( number_format_i18n( (int) $card[2] ) ) . '</strong><span>' . esc_html( $card[1] ) . '</span></div>';
		}
		return $html . '</div>';
	}

	/**
	 * One site's row.
	 *
	 * @param string               $id    Site id.
	 * @param array<string, mixed> $site  Site.
	 * @param array<string, mixed> $entry Stored status.
	 * @return string HTML.
	 */
	public static function row_html( $id, $site, $entry ) {
		$a      = PNCP_Hub::assess( $entry );
		$d      = ! empty( $entry['data'] ) ? $entry['data'] : array();
		$labels = self::levels();
		$name   = '' !== (string) $site['name'] ? (string) $site['name'] : (string) $site['home'];
		$html   = '<tr data-site="' . esc_attr( $id ) . '" class="pncp-hub-row pncp-hub-' . esc_attr( $a['level'] ) . '">';
		$html  .= '<td><strong>' . esc_html( $name ) . '</strong><br><a href="' . esc_url( (string) $site['home'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) $site['home'] ) . '</a>';
		$html  .= $d ? '<br><small>ScrapeLock ' . esc_html( (string) $d['version'] ) . '</small>' : '';
		$html  .= '</td><td><span class="pncp-hub-badge">' . esc_html( $labels[ $a['level'] ] ) . '</span></td>';
		if ( $d ) {
			$protection = empty( $d['enabled'] ) ? __( 'Off', 'scrapelock' ) : ( ! empty( $d['monitor'] ) ? __( 'Monitor only', 'scrapelock' ) : __( 'On', 'scrapelock' ) );
			$preset     = '' !== (string) $d['preset'] ? (string) $d['preset'] : __( 'custom', 'scrapelock' );
			$lockdown   = array(
				'locked'               => __( 'Locked', 'scrapelock' ),
				'unlocked'             => __( 'Unlocked', 'scrapelock' ),
				'unlocked_for_a_while' => __( 'Unlocked for a while', 'scrapelock' ),
				'not_set_up'           => __( 'Not set up', 'scrapelock' ),
				'off_from_server'      => __( 'Off from the server', 'scrapelock' ),
			);
			$html      .= '<td>' . esc_html( $protection ) . '<br><small>' . esc_html( $preset ) . '</small></td>';
			/* translators: %s: date and time */
			$html .= '<td>' . ( (int) $d['emergency_until'] > time() ? esc_html( sprintf( __( 'On until %s', 'scrapelock' ), wp_date( 'Y-m-d H:i', (int) $d['emergency_until'] ) ) ) : esc_html__( 'Off', 'scrapelock' ) ) . '</td>';
			$html .= '<td>' . esc_html( isset( $lockdown[ $d['lockdown'] ] ) ? $lockdown[ $d['lockdown'] ] : (string) $d['lockdown'] ) . '</td>';
			$html .= '<td>' . esc_html( number_format_i18n( (int) $d['blocked_24h'] ) ) . ' / ' . esc_html( number_format_i18n( (int) $d['blocked_7d'] ) ) . '</td>';
		} else {
			$html .= '<td>–</td><td>–</td><td>–</td><td>–</td>';
		}
		$html .= '<td>';
		if ( $a['problems'] ) {
			$html .= '<ul class="pncp-hub-problems">';
			foreach ( $a['problems'] as $problem ) {
				$html .= '<li>' . esc_html( $problem ) . '</li>';
			}
			$html .= '</ul>';
		}
		if ( $d ) {
			$more = '';
			if ( $d['attack_kinds'] ) {
				$kinds = PNCP_Attacks::categories();
				$more .= '<p><strong>' . esc_html__( 'Top attack kinds, 7 days', 'scrapelock' ) . '</strong></p><ul>';
				foreach ( $d['attack_kinds'] as $kind => $hits ) {
					$more .= '<li>' . esc_html( isset( $kinds[ $kind ] ) ? $kinds[ $kind ] : $kind ) . ': ' . esc_html( number_format_i18n( (int) $hits ) ) . '</li>';
				}
				$more .= '</ul>';
			}
			/* translators: 1: open vulnerable points, 2: all points */
			$more .= '<p>' . esc_html( sprintf( __( 'Vulnerable points open: %1$d of %2$d', 'scrapelock' ), (int) $d['vulnerable_open'], (int) $d['vulnerable_all'] ) ) . '</p>';
			/* translators: %s: time ago */
			$more .= '<p>' . esc_html( sprintf( __( 'IP lists updated: %s', 'scrapelock' ), $d['lists_updated'] < 0 ? __( 'not used', 'scrapelock' ) : self::when( (int) $d['lists_updated'] ) ) ) . '</p>';
			if ( ! empty( $d['crowdsec']['on'] ) ) {
				/* translators: %s: time ago */
				$more .= '<p>' . esc_html( sprintf( __( 'CrowdSec updated: %s', 'scrapelock' ), self::when( (int) $d['crowdsec']['synced'] ) ) ) . '</p>';
			}
			/* translators: %d: number of addresses */
			$more .= '<p>' . esc_html( sprintf( __( 'Temporarily blocked IPs: %d', 'scrapelock' ), (int) $d['blocked_ips'] ) ) . '</p>';
			if ( ! empty( $d['top_ips'] ) ) {
				$more .= '<p><strong>' . esc_html__( 'Top blocked IPs, 24 hours', 'scrapelock' ) . '</strong></p><ul>';
				foreach ( $d['top_ips'] as $ip => $n ) {
					$more .= '<li><code>' . esc_html( $ip ) . '</code> ' . esc_html( number_format_i18n( (int) $n ) ) . '</li>';
				}
				$more .= '</ul>';
			}
			$html .= '<details><summary>' . esc_html__( 'Details', 'scrapelock' ) . '</summary>' . $more . '</details>';
		}
		$html .= '</td><td>' . esc_html( self::when( isset( $entry['seen'] ) ? (int) $entry['seen'] : 0 ) ) . '</td><td class="pncp-hub-actions">';
		$html .= '<button type="button" class="button pncp-hub-refresh" data-site="' . esc_attr( $id ) . '">' . esc_html__( 'Refresh', 'scrapelock' ) . '</button> ';
		if ( $d && ! empty( $d['perms']['emergency'] ) ) {
			if ( (int) $d['emergency_until'] > time() ) {
				$html .= self::act( $id, 'emergency_stop', __( 'Stop Emergency Mode', 'scrapelock' ), true );
			} else {
				$hours = '<select name="hours" aria-label="' . esc_attr__( 'Hours', 'scrapelock' ) . '">';
				foreach ( array( 1, 6, 24 ) as $h ) {
					/* translators: %d: hours */
					$hours .= '<option value="' . esc_attr( (string) $h ) . '">' . esc_html( sprintf( _n( '%d hour', '%d hours', $h, 'scrapelock' ), $h ) ) . '</option>';
				}
				$hours .= '</select> ';
				$html  .= self::act( $id, 'emergency_start', __( 'Start Emergency Mode', 'scrapelock' ), true, $hours );
			}
		}
		if ( $d && ! empty( $d['perms']['lists'] ) ) {
			$html .= self::act( $id, 'refresh_lists', __( 'Refresh lists', 'scrapelock' ) );
		}
		if ( $d && ! empty( $d['perms']['purge'] ) ) {
			$html .= self::act( $id, 'purge_cdn', __( 'Purge CDN', 'scrapelock' ), true );
		}
		$html .= self::button( 'disconnect', array( 'site' => $id ), __( 'Disconnect', 'scrapelock' ), 'button-link button-link-delete', true );
		return $html . '</td></tr>';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to see this page.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		$uid    = get_current_user_id();
		$notice = get_transient( 'pncp_hub_notice_' . $uid );
		delete_transient( 'pncp_hub_notice_' . $uid );
		$shown = get_transient( 'pncp_hub_shown_' . $uid );
		delete_transient( 'pncp_hub_shown_' . $uid ); // The code is shown once.
		$shown  = false !== $shown ? PNCP_Hub::unseal( $shown ) : '';
		$locked = PNCP_Hub::locked();

		echo '<div class="wrap pncp-hub"><h1>' . esc_html__( 'ScrapeLock Sites', 'scrapelock' ) . '</h1>';
		if ( is_array( $notice ) && 2 === count( $notice ) ) {
			echo '<div class="notice notice-' . esc_attr( in_array( $notice[0], array( 'success', 'error', 'warning' ), true ) ? $notice[0] : 'info' ) . '"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
		}
		if ( ! PNCP_Hub::available() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This server\'s PHP has no cryptographic functions (sodium), so sites cannot be connected.', 'scrapelock' ) . '</p></div>';
		}
		if ( $locked ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'The site is locked with Lockdown: you can see and refresh the sites, but nothing can be connected, disconnected or changed until it is unlocked.', 'scrapelock' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'See the protection of all your ScrapeLock sites in one place. The sites talk to each other directly, over HTTPS, with signed requests; no other service is involved. A connected site shows its figures and states only (no visitor data, unless it allows its top IPs), and does nothing else unless its administrator allows it.', 'scrapelock' ) . '</p>';

		// The sites this hub watches.
		$sites  = PNCP_Hub::sites();
		$status = PNCP_Hub::statuses();
		echo '<h2>' . esc_html__( 'Sites this site watches', 'scrapelock' ) . '</h2>';
		if ( $sites ) {
			echo self::totals_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in totals_html().
			echo '<p>' . self::button( 'refresh', array(), __( 'Refresh all now', 'scrapelock' ), 'button pncp-hub-refresh-all' ) . ' <span class="description">' . esc_html__( 'Also refreshed every 15 minutes in the background.', 'scrapelock' ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
			echo '<table class="widefat striped pncp-hub-table"><thead><tr>';
			foreach ( array( __( 'Site', 'scrapelock' ), __( 'Status', 'scrapelock' ), __( 'Protection', 'scrapelock' ), __( 'Emergency Mode', 'scrapelock' ), __( 'Lockdown', 'scrapelock' ), __( 'Blocked 24 h / 7 d', 'scrapelock' ), __( 'Problems', 'scrapelock' ), __( 'Last seen', 'scrapelock' ), __( 'Actions', 'scrapelock' ) ) as $col ) {
				echo '<th scope="col">' . esc_html( $col ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $sites as $id => $site ) {
				echo self::row_html( $id, $site, isset( $status[ $id ] ) && is_array( $status[ $id ] ) ? $status[ $id ] : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in row_html().
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No site is connected yet.', 'scrapelock' ) . '</p>';
		}
		if ( ! $locked ) {
			echo '<h3>' . esc_html__( 'Connect a site', 'scrapelock' ) . '</h3><p>' . esc_html__( 'On the other site, open Settings → ScrapeLock Sites and click “Create a connection code”, then paste the code here. Both sites need ScrapeLock 3.14 or later.', 'scrapelock' ) . '</p>';
			$field = '<p><label for="pncp-hub-code" class="screen-reader-text">' . esc_html__( 'Connection code', 'scrapelock' ) . '</label><textarea id="pncp-hub-code" name="code" rows="3" class="large-text code" autocomplete="off" spellcheck="false" required></textarea></p>';
			echo self::button( 'connect', array(), __( 'Connect the site', 'scrapelock' ), 'button button-primary', false, $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
		}

		// The hubs that may read this site.
		echo '<hr><h2>' . esc_html__( 'Hubs that can read this site', 'scrapelock' ) . '</h2>';
		echo '<p>' . esc_html__( 'A hub reads this site\'s status: version, protection, preset, Emergency Mode, Lockdown, blocked requests, attack kinds, open vulnerable points, list updates and health warnings. It can do nothing else unless you allow it below, and never unlock Lockdown or change plugins, themes or users. While the site is locked, no change comes through a hub.', 'scrapelock' ) . '</p>';
		if ( '' !== $shown ) {
			echo '<div class="notice notice-success inline pncp-hub-code"><p><strong>' . esc_html__( 'Connection code (shown only now, valid for 30 minutes, works once):', 'scrapelock' ) . '</strong></p>';
			echo '<p><textarea readonly rows="3" class="large-text code">' . esc_textarea( $shown ) . '</textarea></p>';
			echo '<p>' . esc_html__( 'Paste it on the hub, in “Connect a site”. Anyone who has it can connect a hub to this site until it is used or expires: do not send it by email or chat.', 'scrapelock' ) . '</p></div>';
		} elseif ( PNCP_Hub::code_until() ) {
			/* translators: %s: time */
			echo '<p>' . esc_html( sprintf( __( 'A connection code waits until %s.', 'scrapelock' ), wp_date( 'H:i', PNCP_Hub::code_until() ) ) ) . ' ';
			echo self::button( 'cancel_code', array(), __( 'Cancel the code', 'scrapelock' ), 'button-link' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
		}
		if ( ! $locked && '' === $shown ) {
			echo '<p>' . self::button( 'code', array(), __( 'Create a connection code', 'scrapelock' ), 'button button-secondary' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
		}
		$hubs = PNCP_Hub::site_config()['hubs'];
		$seen = PNCP_Hub::seen();
		if ( $hubs ) {
			echo '<table class="widefat striped pncp-hub-table"><thead><tr><th scope="col">' . esc_html__( 'Hub', 'scrapelock' ) . '</th><th scope="col">' . esc_html__( 'Connected', 'scrapelock' ) . '</th><th scope="col">' . esc_html__( 'Last read', 'scrapelock' ) . '</th><th scope="col">' . esc_html__( 'Allowed', 'scrapelock' ) . '</th><th scope="col"></th></tr></thead><tbody>';
			foreach ( $hubs as $id => $hub ) {
				$boxes = '';
				foreach ( PNCP_Hub::permissions() as $perm => $label ) {
					$boxes .= '<label><input type="checkbox" name="perm_' . esc_attr( $perm ) . '" value="1"' . checked( ! empty( $hub['perms'][ $perm ] ), true, false ) . disabled( $locked, true, false ) . '> ' . esc_html( $label ) . '</label><br>';
				}
				$boxes .= '<label><input type="checkbox" name="ips" value="1"' . checked( ! empty( $hub['ips'] ), true, false ) . disabled( $locked, true, false ) . '> ' . esc_html__( 'Include the top blocked IP addresses (personal data)', 'scrapelock' ) . '</label><br>';
				echo '<tr><td><strong>' . esc_html( (string) $hub['name'] ) . '</strong><br>' . esc_html( (string) $hub['url'] ) . '</td>';
				echo '<td>' . esc_html( (int) $hub['created'] ? wp_date( 'Y-m-d H:i', (int) $hub['created'] ) : '–' ) . '</td>';
				echo '<td>' . esc_html( self::when( isset( $seen[ $id ] ) ? (int) $seen[ $id ] : 0 ) ) . '</td>';
				echo '<td>' . ( $locked ? $boxes : self::button( 'perms', array( 'hub' => $id ), __( 'Save', 'scrapelock' ), 'button button-small', false, $boxes ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above and in button().
				echo '<td>' . ( $locked ? '' : self::button( 'revoke', array( 'hub' => $id ), __( 'Revoke', 'scrapelock' ), 'button-link button-link-delete', true ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No hub can read this site.', 'scrapelock' ) . '</p>';
		}
		$log = array_slice( PNCP_Hub::log_entries(), 0, 20 );
		if ( $log ) {
			echo '<h3>' . esc_html__( 'Activity', 'scrapelock' ) . '</h3><table class="widefat striped"><tbody>';
			foreach ( $log as $row ) {
				echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', isset( $row['time'] ) ? (int) $row['time'] : 0 ) ) . '</td><td>' . esc_html( isset( $row['name'] ) && '' !== (string) $row['name'] ? (string) $row['name'] : ( isset( $row['user'] ) ? (string) $row['user'] : '' ) ) . '</td><td>' . esc_html( isset( $row['event'] ) ? (string) $row['event'] : '' ) . '</td><td>' . esc_html( isset( $row['detail'] ) ? (string) $row['detail'] : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
