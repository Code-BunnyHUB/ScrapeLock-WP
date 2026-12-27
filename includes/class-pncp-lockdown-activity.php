<?php
/**
 * 3.14.0 Lockdown: the activity log. Who tried what while the site was locked: the change that was refused, the
 * account, the IP address, where it came from (wp-admin, REST API, WP-CLI…) and when. Shown on the Lockdown tab,
 * exported as CSV, kept for a limited time and number of rows. Each new row also fires
 * do_action( 'pncp_alert', 'lockdown', 'lockdown_blocked', $title, $lines ) for the alert channels (3.14.0 review fix:
 * the four arguments of PNCP_Alerts::notify()).
 *
 * The same attempt (same thing, account and IP) is written at most once every 10 minutes: code that retries on
 * every request does not write to the database on every request.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Blocked attempts while locked.
 */
final class PNCP_Lockdown_Activity {

	const OPTION = 'pncp_lockdown_activity';
	const CSV    = 'pncp_lockdown_activity_csv';
	const ROWS   = 500; // At most (filter pncp_lockdown_activity_rows).
	const DAYS   = 90;  // Kept for (filter pncp_lockdown_activity_days).

	/**
	 * How many rows are kept at most.
	 *
	 * @return int
	 */
	public static function max_rows() {
		/**
		 * Filters how many rows the Lockdown activity log keeps (10 to 5000).
		 *
		 * @param int $rows Rows.
		 */
		return max( 10, min( 5000, (int) apply_filters( 'pncp_lockdown_activity_rows', self::ROWS ) ) );
	}

	/**
	 * How many days rows are kept.
	 *
	 * @return int
	 */
	public static function max_days() {
		/**
		 * Filters how many days the Lockdown activity log keeps a row (1 to 365).
		 *
		 * @param int $days Days.
		 */
		return max( 1, min( 365, (int) apply_filters( 'pncp_lockdown_activity_days', self::DAYS ) ) );
	}

	/**
	 * Where the request came from.
	 *
	 * @return string
	 */
	private static function via() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		return is_admin() ? 'admin' : 'site';
	}

	/**
	 * Notes a blocked attempt.
	 *
	 * @param string $what What was refused (as in the Lockdown log: option:name, install:file, page:file…).
	 */
	public static function note( $what ) {
		if ( ! did_action( 'plugins_loaded' ) || ! function_exists( 'wp_get_current_user' ) ) {
			// Too early to know the account: noted once WordPress has loaded.
			add_action(
				'init',
				static function () use ( $what ) {
					self::note( $what );
				}
			);
			return;
		}
		$user = wp_get_current_user();
		$ip   = (string) PNCP_Ip::client_ip();
		// 3.14.3: uploads of visitors once per IP, whatever the file is called: a new name each time filled the log.
		$kind = ! $user->exists() && 0 === strpos( (string) $what, 'upload:' ) ? 'upload:' : (string) $what;
		$key  = 'pncp_ld_act_' . md5( $kind . '|' . $user->ID . '|' . $ip );
		if ( get_site_transient( $key ) ) {
			return;
		}
		set_site_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$row  = array(
			'time' => time(),
			'what' => substr( sanitize_text_field( (string) $what ), 0, 200 ),
			'user' => $user->exists() ? (string) $user->user_login : '',
			'uid'  => (int) $user->ID,
			'ip'   => $ip,
			'via'  => self::via(),
			'uri'  => substr( $uri, 0, 200 ),
		);
		$rows = self::rows();
		array_unshift( $rows, $row );
		self::store( $rows );
		$lines = array( self::label( $row['what'] ) );
		if ( '' !== $row['user'] ) {
			/* translators: %s: username */
			$lines[] = sprintf( __( 'By: %s', 'scrapelock' ), $row['user'] );
		}
		if ( '' !== $row['ip'] ) {
			$lines[] = 'IP: ' . PNCP_Alerts::ip_text( $row['ip'] ) . ' (' . $row['via'] . ')';
		}
		/**
		 * A change was refused while the site was locked (ScrapeLock Lockdown). For alert channels: the form
		 * PNCP_Alerts::notify() takes (3.14.0 review fix: before, two arguments, which made notify() fail).
		 *
		 * @param string   $group 'lockdown'.
		 * @param string   $key   'lockdown_blocked' (its own tick in the alert settings, off by default).
		 * @param string   $title Title.
		 * @param string[] $lines What, by whom, from where.
		 */
		do_action( 'pncp_alert', 'lockdown', 'lockdown_blocked', __( 'A change was refused while the site was locked (Lockdown)', 'scrapelock' ), $lines );
	}

	/**
	 * The rows, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows() {
		$rows = get_site_option( self::OPTION, array() );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * Saves the rows within the limits (not autoloaded: read only on the Lockdown tab and when a row is added).
	 *
	 * @param array<int, array<string, mixed>> $rows Rows, newest first.
	 */
	private static function store( $rows ) {
		$since = time() - self::max_days() * DAY_IN_SECONDS;
		$rows  = array_slice(
			array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $since ) {
						return isset( $row['time'] ) && (int) $row['time'] >= $since;
					}
				)
			),
			0,
			self::max_rows()
		);
		if ( is_multisite() ) {
			update_site_option( self::OPTION, $rows );
		} else {
			update_option( self::OPTION, $rows, false );
		}
	}

	/**
	 * Hourly: rows older than the limit go.
	 */
	public static function prune() {
		$rows = self::rows();
		if ( $rows ) {
			$last = end( $rows );
			if ( isset( $last['time'] ) && (int) $last['time'] < time() - self::max_days() * DAY_IN_SECONDS ) {
				self::store( $rows );
			}
		}
	}

	/**
	 * What was refused, in words.
	 *
	 * @param string $what As noted.
	 * @return string
	 */
	public static function label( $what ) {
		$parts  = explode( ':', (string) $what, 2 );
		$detail = isset( $parts[1] ) ? $parts[1] : '';
		$labels = array(
			'option'     => __( 'Change a protected setting', 'scrapelock' ),
			'install'    => __( 'Install or update a plugin, theme or WordPress', 'scrapelock' ),
			'delete'     => __( 'Delete a plugin or theme', 'scrapelock' ),
			'role'       => __( 'Change the role of an account', 'scrapelock' ),
			'login'      => __( 'Change the email or password of a staff account', 'scrapelock' ),
			'post'       => __( 'Change a Site Editor template', 'scrapelock' ),
			'page'       => __( 'Open a frozen page in wp-admin', 'scrapelock' ),
			'upload'     => __( 'Upload a code file', 'scrapelock' ),
			'code'       => __( 'Unlock with a wrong code', 'scrapelock' ),
			'deactivate' => __( 'Deactivate ScrapeLock', 'scrapelock' ),
		);
		$label  = isset( $labels[ $parts[0] ] ) ? $labels[ $parts[0] ] : $parts[0];
		return '' !== $detail && 'code' !== $parts[0] ? $label . ' (' . $detail . ')' : $label;
	}

	/**
	 * The box on the Lockdown tab.
	 *
	 * @param string $fmt Date format.
	 */
	public static function render( $fmt ) {
		$rows = self::rows();
		?>
		<div class="pncp-ld-box pncp-ld-activity">
			<h2><?php esc_html_e( 'Blocked attempts while locked', 'scrapelock' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Every change the lock refused, with the account and the IP address that tried it.', 'scrapelock' ); ?></p>
			<?php
			/* translators: 1: number of days, 2: number of rows */
			echo PNCP_Admin_Fields::more( sprintf( __( 'The same attempt is noted once every 10 minutes. Kept for %1$d days, at most %2$d rows.', 'scrapelock' ), self::max_days(), self::max_rows() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
			?>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'Nothing was blocked so far.', 'scrapelock' ); ?></p>
			<?php else : ?>
				<div class="pncp-ld-scroll">
				<table class="widefat striped pncp-ld-log">
					<thead><tr><th><?php esc_html_e( 'When', 'scrapelock' ); ?></th><th><?php esc_html_e( 'Blocked', 'scrapelock' ); ?></th><th><?php esc_html_e( 'User', 'scrapelock' ); ?></th><th><?php esc_html_e( 'IP', 'scrapelock' ); ?></th><th><?php esc_html_e( 'From', 'scrapelock' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( array_slice( $rows, 0, 50 ) as $row ) : ?>
							<tr>
								<td><?php echo esc_html( wp_date( $fmt, (int) $row['time'] ) ); ?></td>
								<td><?php echo esc_html( self::label( (string) $row['what'] ) ); ?></td>
								<td><?php echo esc_html( '' !== (string) $row['user'] ? (string) $row['user'] : __( '(not signed in)', 'scrapelock' ) ); ?></td>
								<td><?php echo esc_html( (string) $row['ip'] ); ?></td>
								<td><?php echo esc_html( (string) $row['via'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<?php /* translators: %d: number of rows */ ?>
				<p><?php echo esc_html( sprintf( _n( '%d row in total.', '%d rows in total.', count( $rows ), 'scrapelock' ), count( $rows ) ) ); ?>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::CSV ), self::CSV ) ); ?>"><?php esc_html_e( 'Download as CSV', 'scrapelock' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A CSV cell: quoted, and text that a spreadsheet would run as a formula starts with a quote mark.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * The CSV export (administrators, with a nonce; also while locked: it only reads).
	 */
	public static function csv() {
		if ( ! PNCP_Lockdown::is_owner( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Only administrators can lock and unlock the site.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CSV );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="scrapelock-lockdown-activity-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$lines = array( implode( ',', array_map( array( __CLASS__, 'cell' ), array( 'time_utc', 'blocked', 'detail', 'user', 'user_id', 'ip', 'from', 'path' ) ) ) );
		foreach ( self::rows() as $row ) {
			$lines[] = implode(
				',',
				array_map(
					array( __CLASS__, 'cell' ),
					array( gmdate( 'Y-m-d H:i:s', (int) $row['time'] ), self::label( (string) $row['what'] ), (string) $row['what'], (string) $row['user'], (int) $row['uid'], (string) $row['ip'], (string) $row['via'], (string) $row['uri'] )
				)
			);
		}
		echo implode( "\r\n", $lines ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, every cell quoted in cell().
		exit;
	}
}
