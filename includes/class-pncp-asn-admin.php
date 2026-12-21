<?php
/**
 * 3.14.0: the settings of the hosting providers' networks (PNCP_Asn): a folded part of the "Bots and limits" tab
 * with a form of its own (admin-post, manage_options, nonce).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin part of PNCP_Asn.
 */
final class PNCP_Asn_Admin {

	/**
	 * The admin-post action and nonce.
	 */
	const ACTION = 'pncp_asn';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Saves the form, or asks for a download.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( PNCP_Lockdown::is_locked() ) {
			self::done( 'error', __( 'The site is locked with Lockdown: unlock it to change this setting.', 'scrapelock' ) );
		}
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'update' === $op ) {
			if ( empty( PNCP_Asn::settings()['enabled'] ) ) {
				self::done( 'error', __( 'Turn the option on first.', 'scrapelock' ) );
			}
			PNCP_Asn::schedule_now();
			self::done( 'success', __( 'The download runs in the background within a minute or two; reload this page to see the result.', 'scrapelock' ) );
		}
		$in = array(
			'enabled' => ! empty( $_POST['enabled'] ),
			'groups'  => isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['groups'] ) ) : array(),
			'action'  => isset( $_POST['asn_action'] ) ? sanitize_key( wp_unslash( $_POST['asn_action'] ) ) : 'limit',
			'limit'   => isset( $_POST['limit'] ) ? absint( wp_unslash( $_POST['limit'] ) ) : 0,
			'allow'   => isset( $_POST['allow'] ) ? sanitize_textarea_field( wp_unslash( $_POST['allow'] ) ) : '',
			'source'  => isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'iplocate',
		);
		$s  = PNCP_Asn::save_settings( $in );
		if ( $s['enabled'] && 0 === PNCP_Asn::state()['updated'] ) {
			PNCP_Asn::schedule_now();
			self::done( 'success', __( 'Saved. The providers\' networks are downloaded in the background within a minute or two.', 'scrapelock' ) );
		}
		self::done( 'success', __( 'Saved.', 'scrapelock' ) );
	}

	/**
	 * Back to the settings, with the message.
	 *
	 * @param string $type    success | error.
	 * @param string $message Text.
	 */
	private static function done( $type, $message ) {
		set_transient( 'pncp_asn_msg_' . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
		wp_safe_redirect( PNCP_Status::settings_url( array( 'tab' => 'bots' ) ) . '#pncp-sec-asn' );
		exit;
	}

	/**
	 * A short state for the summary line.
	 *
	 * @return string
	 */
	private static function summary() {
		$s     = PNCP_Asn::settings();
		$state = PNCP_Asn::state();
		if ( empty( $s['enabled'] ) ) {
			return __( 'Off', 'scrapelock' );
		}
		if ( 0 === $state['updated'] ) {
			return __( 'On, waiting for the first download', 'scrapelock' );
		}
		return 'block' === $s['action']
			/* translators: %s: number of address ranges */
			? sprintf( _n( 'On: %s range blocked on content pages', 'On: %s ranges blocked on content pages', $state['records'], 'scrapelock' ), number_format_i18n( $state['records'] ) )
			/* translators: %s: number of address ranges */
			: sprintf( _n( 'On: %s range with the stricter limit', 'On: %s ranges with the stricter limit', $state['records'], 'scrapelock' ), number_format_i18n( $state['records'] ) );
	}

	/**
	 * The folded part, after the settings form (a form of its own).
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = PNCP_Asn::settings();
		$state  = PNCP_Asn::state();
		$notice = get_transient( 'pncp_asn_msg_' . get_current_user_id() );
		if ( false !== $notice ) {
			delete_transient( 'pncp_asn_msg_' . get_current_user_id() );
		}
		$locked = PNCP_Lockdown::is_locked();
		$open   = is_array( $notice ) || PNCP_Admin_Sections::requested( 'pncp-sec-asn' );
		printf(
			'<details class="pncp-advanced" id="pncp-sec-asn"%1$s><summary><h2 class="pncp-advanced__title">%2$s</h2> <span class="pncp-advanced__state">%3$s</span></summary>',
			$open ? ' open' : '',
			esc_html__( 'Hosting providers\' networks (ASN lists)', 'scrapelock' ),
			esc_html( self::summary() )
		);
		echo '<section class="pncp-card pncp-card--wide pncp-asn">';
		if ( is_array( $notice ) && isset( $notice[0], $notice[1] ) ) {
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', 'error' === $notice[0] ? 'error' : 'success', esc_html( (string) $notice[1] ) );
		}
		echo PNCP_Admin_Fields::para( __( 'Treats visitors from hosting and VPS providers (Hetzner, OVHcloud, Vultr, Contabo…) as data centers. Saves only itself.', 'scrapelock' ), __( 'People rarely browse from a rented server; scrapers very often do. The data center limit above knows the clouds that publish their addresses (AWS, Google Cloud, Oracle, DigitalOcean, Linode). With this on, the networks of the providers chosen below count as data centers too, recognised by their autonomous system number (ASN) in a free IP to ASN database that is downloaded once a week in the background. Their visitors get the stricter limit (and a harder human check), or are refused on content pages. Some VPNs rent servers from these providers, so their users are affected too: “Stricter limit” is meant for that. Verified search engines and AI search bots, payment callbacks, signed-in users, “Always allowed IPs”, the server\'s own addresses and the official addresses of the search engines and CDNs are never affected. This form saves only itself, not the settings above.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		if ( $locked ) {
			echo '<p class="description">' . esc_html__( 'The site is locked: unlock it on the Lockdown tab to change this setting.', 'scrapelock' ) . '</p>';
		}
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="save">';
		wp_nonce_field( self::ACTION );
		$disabled = $locked ? ' disabled' : '';
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Hosting providers', 'scrapelock' ) . '</th><td>';
		printf( '<p><label><input type="checkbox" name="enabled" value="1"%1$s%2$s> %3$s</label></p>', checked( ! empty( $s['enabled'] ), true, false ), esc_attr( $disabled ), esc_html__( 'Treat the networks of these providers as data centers', 'scrapelock' ) );
		echo '<fieldset class="pncp-asn__groups"><legend class="screen-reader-text">' . esc_html__( 'Providers', 'scrapelock' ) . '</legend>';
		foreach ( PNCP_Asn::providers() as $key => $group ) {
			printf(
				'<label style="display:inline-block;min-width:16em;margin:0 1em .3em 0"><input type="checkbox" name="groups[]" value="%1$s"%2$s%3$s> %4$s <span class="description">(%5$s)</span></label>',
				esc_attr( $key ),
				checked( in_array( $key, PNCP_Asn::groups(), true ), true, false ),
				esc_attr( $disabled ),
				esc_html( $group[0] ),
				esc_html( 'AS' . implode( ', AS', array_slice( $group[1], 0, 3 ) ) . ( count( $group[1] ) > 3 ? ', …' : '' ) )
			);
		}
		echo '</fieldset>';
		echo PNCP_Admin_Fields::para( __( 'Microsoft is not chosen by default: its network also carries Microsoft\'s own services.', 'scrapelock' ), __( 'Tencent and Alibaba also carry link previews of their chat apps (WeChat, DingTalk): leave them out if many of your readers share links there.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'What happens', 'scrapelock' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'What happens', 'scrapelock' ) . '</legend>';
		$actions = array(
			'limit' => __( 'Count as suspicious: the stricter page limit below and a harder human check', 'scrapelock' ),
			'block' => __( 'Refuse them on content pages (403); feeds, files and the API are not affected', 'scrapelock' ),
		);
		foreach ( $actions as $value => $label ) {
			printf( '<p><label><input type="radio" name="asn_action" value="%1$s"%2$s%3$s> %4$s</label></p>', esc_attr( $value ), checked( $s['action'], $value, false ), esc_attr( $disabled ), esc_html( $label ) );
		}
		printf(
			'<p><label for="pncp-asn-limit">%1$s</label> <input type="number" class="small-text" id="pncp-asn-limit" name="limit" min="0" max="10000" value="%2$d"%3$s></p>',
			esc_html__( 'Pages per minute from these networks (0 = only the data center limit above):', 'scrapelock' ),
			(int) $s['limit'],
			esc_attr( $disabled )
		);
		echo PNCP_Admin_Fields::para( __( 'One counter with the data center limit above; the lower of the two applies.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '</fieldset></td></tr><tr><th scope="row"><label for="pncp-asn-allow">' . esc_html__( 'Never treat as data centers', 'scrapelock' ) . '</label></th><td>';
		printf( '<textarea id="pncp-asn-allow" name="allow" rows="3" class="large-text code" spellcheck="false"%1$s>%2$s</textarea>', esc_attr( $disabled ), esc_textarea( (string) $s['allow'] ) );
		echo PNCP_Admin_Fields::para( __( 'One per line: an ASN (AS12345) or an IP / CIDR, e.g. your own servers or monitoring.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '</td></tr><tr><th scope="row"><label for="pncp-asn-source">' . esc_html__( 'Source', 'scrapelock' ) . '</label></th><td>';
		printf( '<select id="pncp-asn-source" name="source"%s>', esc_attr( $disabled ) );
		foreach ( PNCP_Asn::sources() as $key => $src ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $s['source'], $key, false ), esc_html( $src['name'] . ' (' . $src['licence'] . ')' ) );
		}
		echo '</select>';
		echo PNCP_Admin_Fields::para( __( 'Downloaded once a week in the background (about 13 MB); only the chosen providers\' ranges are kept.', 'scrapelock' ), __( 'IPLocate.io: a ZIP from GitHub, updated daily, licensed CC BY-SA 4.0 (IP address data powered by IPLocate.io, https://www.iplocate.io). DB-IP: this month\'s file from db-ip.com, licensed CC BY 4.0 (IP to ASN Lite by DB-IP, https://db-ip.com). No data about your visitors is sent: only the file is downloaded. If a download fails or the file does not look right, the previous copy stays in use.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Status', 'scrapelock' ) . '</th><td>';
		self::render_status( $state );
		echo '</td></tr></table>';
		if ( ! $locked ) {
			echo '<p class="submit">';
			submit_button( __( 'Save these settings', 'scrapelock' ), 'primary', 'submit', false );
			echo '</p>';
		}
		echo '</form>';
		if ( ! $locked && ! empty( $s['enabled'] ) ) {
			printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="update">';
			echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( self::ACTION, '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
			submit_button( __( 'Download now', 'scrapelock' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</section></details>';
	}

	/**
	 * The download state.
	 *
	 * @param array<string, mixed> $state PNCP_Asn::state().
	 */
	private static function render_status( $state ) {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		if ( (int) $state['updated'] > 0 ) {
			$sources = PNCP_Asn::sources();
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: date, 2: source name, 3: number of networks, 4: number of IPv4 ranges, 5: number of IPv6 ranges, 6: number of ranges in use */
						__( 'Downloaded %1$s from %2$s: %3$s networks, %4$s IPv4 and %5$s IPv6 ranges; %6$s ranges in use.', 'scrapelock' ),
						wp_date( $format, (int) $state['updated'] ),
						isset( $sources[ $state['source'] ] ) ? $sources[ $state['source'] ]['name'] : (string) $state['source'],
						number_format_i18n( (int) $state['asns'] ),
						number_format_i18n( (int) $state['v4'] ),
						number_format_i18n( (int) $state['v6'] ),
						number_format_i18n( (int) $state['records'] )
					)
				)
			);
		} else {
			echo '<p>' . esc_html__( 'Not downloaded yet.', 'scrapelock' ) . '</p>';
		}
		if ( '' !== (string) $state['error'] ) {
			printf(
				'<p class="pncp-asn__error"><strong>%1$s</strong> %2$s</p>',
				/* translators: %s: date */
				esc_html( sprintf( __( 'Last attempt (%s) failed:', 'scrapelock' ), wp_date( $format, (int) $state['checked'] ) ) ),
				esc_html( (string) $state['error'] )
			);
		}
		$next = wp_next_scheduled( PNCP_Asn::CRON );
		if ( $next ) {
			/* translators: %s: date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Next download: %s.', 'scrapelock' ), wp_date( $format, (int) $next ) ) ) . '</p>';
		}
	}

	/**
	 * A provider note for an IP in the admin's tables, '' when none: " Hetzner · AS24940" in a small span.
	 *
	 * @param string $ip IP.
	 * @return string HTML.
	 */
	public static function ip_note( $ip ) {
		$text = PNCP_Asn::describe( (string) $ip );
		return '' === $text ? '' : ' <span class="pncp-badge pncp-asn__badge" title="' . esc_attr__( 'Hosting provider\'s network (ASN)', 'scrapelock' ) . '">' . esc_html( $text ) . '</span>';
	}
}
