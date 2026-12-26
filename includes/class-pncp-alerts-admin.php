<?php
/**
 * 3.14.0: the "Alerts" card of the Attacks tab (PNCP_Alerts): the channels with their last delivery and a
 * "Save and send a test message" button each, the events, and how often. A form of its own (admin-post.php),
 * so saving it changes nothing else. Secrets are never printed back: a saved one shows as "••••abcd", an empty
 * field keeps it, and a tick removes it.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Alerts card and its handler.
 */
final class PNCP_Alerts_Admin {

	const ACTION = 'pncp_alerts_save';

	/**
	 * Registers the handler.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
	}

	/**
	 * wp-admin: the five-minute run stays scheduled while a channel is on.
	 */
	public static function admin_init() {
		if ( wp_doing_ajax() || ! get_option( PNCP_Alerts::OPTION ) ) {
			return;
		}
		PNCP_Alerts::ensure_cron();
	}

	/**
	 * Where the card is.
	 *
	 * @param array<string, string> $args Query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return PNCP_Status::settings_url( array_merge( array( 'tab' => 'attacks' ), $args ) ) . '#pncp-alerts';
	}

	/**
	 * The card.
	 */
	public static function render_section() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			return;
		}
		$s       = PNCP_Alerts::settings();
		$secrets = PNCP_Alerts::secrets();
		$status  = PNCP_Alerts_Send::status();
		$queue   = PNCP_Alerts::queue();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which confirmation to show.
		$done = isset( $_GET['pncp_alerts'] ) ? sanitize_key( wp_unslash( $_GET['pncp_alerts'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which confirmation to show.
		$tested = isset( $_GET['pncp_alerts_ch'] ) ? sanitize_key( wp_unslash( $_GET['pncp_alerts_ch'] ) ) : '';
		?>
		<section class="pncp-card pncp-card--wide pncp-alerts" id="pncp-alerts" aria-labelledby="pncp-alerts-title">
		<h2 id="pncp-alerts-title"><?php esc_html_e( 'Alerts to email, Telegram, Slack and webhooks', 'scrapelock' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Short messages when something needs your attention. Off until you turn a channel on.', 'scrapelock' ); ?></p>
		<?php echo PNCP_Admin_Fields::more( __( 'They are sent in the background (never while a visitor waits), the same event within the waiting time becomes one message with a count, and failed deliveries are tried again. ScrapeLock\'s own emails (Emergency Mode, Lockdown, sign-ins) are sent as before.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
		<?php
		if ( 'saved' === $done ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Alert settings saved.', 'scrapelock' ) . '</p></div>';
		} elseif ( 'invalid' === $done ) {
			$errors = get_transient( 'pncp_alerts_errors_' . get_current_user_id() );
			$names  = array(
				'telegram_token' => __( 'Telegram bot token', 'scrapelock' ),
				'chat_id'        => __( 'Telegram chat id', 'scrapelock' ),
				'slack_url'      => __( 'Slack webhook address', 'scrapelock' ),
				'webhook_url'    => __( 'webhook address', 'scrapelock' ),
			);
			$shown  = array();
			foreach ( is_array( $errors ) ? $errors : array() as $error ) {
				$shown[] = isset( $names[ $error ] ) ? $names[ $error ] : PNCP_Alerts_Send::label( (string) $error );
			}
			/* translators: %s: list of fields */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Saved, except what is not valid or not set up (a channel stays off until it is): %s', 'scrapelock' ), implode( ', ', $shown ) ) ) . '</p></div>';
		} elseif ( 'locked' === $done ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Not saved: the site is locked (Lockdown).', 'scrapelock' ) . '</p></div>';
		} elseif ( in_array( $done, array( 'test_ok', 'test_fail' ), true ) && in_array( $tested, PNCP_Alerts::CHANNELS, true ) ) {
			$row = isset( $status[ $tested ] ) ? $status[ $tested ] : array();
			if ( 'test_ok' === $done ) {
				/* translators: %s: channel name */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( 'Test message sent to %s.', 'scrapelock' ), PNCP_Alerts_Send::label( $tested ) ) ) . '</p></div>';
			} else {
				/* translators: 1: channel name, 2: error */
				echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'The test message to %1$s was not sent: %2$s', 'scrapelock' ), PNCP_Alerts_Send::label( $tested ), isset( $row['error'] ) && '' !== $row['error'] ? (string) $row['error'] : __( 'the channel is not set up.', 'scrapelock' ) ) ) . '</p></div>';
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<?php wp_nonce_field( self::ACTION, '_pncp_alerts_nonce' ); ?>
		<table class="form-table" role="presentation">
		<?php
		foreach ( PNCP_Alerts::CHANNELS as $ch ) {
			self::render_channel( $ch, $s, $secrets, isset( $status[ $ch ] ) ? $status[ $ch ] : array() );
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Events', 'scrapelock' ); ?></th>
			<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Events', 'scrapelock' ); ?></legend>
			<?php foreach ( PNCP_Alerts::groups() as $group => $label ) : ?>
				<?php // 3.14.3: an unticked box sends nothing; the 0 tells it from an event this form did not show (a new one keeps its default). ?>
				<input type="hidden" name="pncp_alerts[events][<?php echo esc_attr( $group ); ?>]" value="0">
				<label><input type="checkbox" name="pncp_alerts[events][<?php echo esc_attr( $group ); ?>]" value="1" <?php checked( ! empty( $s['events'][ $group ] ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
			<?php endforeach; ?>
			</fieldset></td>
		</tr>
		<tr>
			<th scope="row"><label for="pncp-alerts-dedupe"><?php esc_html_e( 'Waiting time', 'scrapelock' ); ?></label></th>
			<td>
				<input type="number" id="pncp-alerts-dedupe" name="pncp_alerts[dedupe]" min="1" max="1440" class="small-text" value="<?php echo esc_attr( (string) $s['dedupe'] ); ?>"> <?php esc_html_e( 'minutes', 'scrapelock' ); ?>
				<p class="description"><?php esc_html_e( 'The same event again within this time is sent once, with how many times it happened.', 'scrapelock' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pncp-alerts-per-hour"><?php esc_html_e( 'Messages per hour', 'scrapelock' ); ?></label></th>
			<td>
				<input type="number" id="pncp-alerts-per-hour" name="pncp_alerts[per_hour]" min="1" max="120" class="small-text" value="<?php echo esc_attr( (string) $s['per_hour'] ); ?>">
				<p class="description"><?php esc_html_e( 'At most this many per channel; more wait for the next hour.', 'scrapelock' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pncp-alerts-list-hours"><?php esc_html_e( 'List downloads failing for', 'scrapelock' ); ?></label></th>
			<td><input type="number" id="pncp-alerts-list-hours" name="pncp_alerts[list_hours]" min="1" max="168" class="small-text" value="<?php echo esc_attr( (string) $s['list_hours'] ); ?>"> <?php esc_html_e( 'hours', 'scrapelock' ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="pncp-alerts-summary-hour"><?php esc_html_e( 'Daily summary at', 'scrapelock' ); ?></label></th>
			<td><select id="pncp-alerts-summary-hour" name="pncp_alerts[summary_hour]">
			<?php for ( $h = 0; $h < 24; $h++ ) : ?>
				<option value="<?php echo esc_attr( (string) $h ); ?>" <?php selected( (int) $s['summary_hour'], $h ); ?>><?php echo esc_html( sprintf( '%02d:00', $h ) ); ?></option>
			<?php endfor; ?>
			</select></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'IP addresses', 'scrapelock' ); ?></th>
			<td><label><input type="checkbox" name="pncp_alerts[mask_ips]" value="1" <?php checked( ! empty( $s['mask_ips'] ) ); ?>> <?php esc_html_e( 'Hide the last part of IPs in the messages (always hidden while Traffic hides IPs)', 'scrapelock' ); ?></label>
			<p class="description"><?php esc_html_e( 'Messages carry no other visitor data: only blocked IPs, usernames of this site\'s accounts, and counts.', 'scrapelock' ); ?></p></td>
		</tr>
		</table>
		<?php
		if ( $queue['items'] ) {
			/* translators: %d: number of messages */
			echo '<p class="description">' . esc_html( sprintf( _n( '%d message waits to be sent.', '%d messages wait to be sent.', count( $queue['items'] ), 'scrapelock' ), count( $queue['items'] ) ) ) . '</p>';
		}
		submit_button( __( 'Save alert settings', 'scrapelock' ), 'primary', 'submit', true, array( 'id' => 'pncp-alerts-save' ) );
		?>
		</form>
		</section>
		<?php
	}

	/**
	 * One channel's rows.
	 *
	 * @param string                $ch      Channel.
	 * @param array<string, mixed>  $s       Settings.
	 * @param array<string, string> $secrets Secrets.
	 * @param array<string, mixed>  $row     Last delivery.
	 */
	private static function render_channel( $ch, $s, $secrets, $row ) {
		$id    = 'pncp-alerts-' . $ch;
		$label = PNCP_Alerts_Send::label( $ch );
		?>
		<tr class="pncp-alerts-channel pncp-alerts-channel--<?php echo esc_attr( $ch ); ?>">
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<label><input type="checkbox" id="<?php echo esc_attr( $id . '-on' ); ?>" name="pncp_alerts[channels][<?php echo esc_attr( $ch ); ?>][on]" value="1" <?php checked( ! empty( $s['channels'][ $ch ]['on'] ) ); ?>>
				<?php
				/* translators: %s: channel name */
				echo esc_html( sprintf( __( 'Send alerts to %s', 'scrapelock' ), $label ) );
				?>
				</label>
				<?php
				switch ( $ch ) {
					case 'email':
						?>
						<p><label for="<?php echo esc_attr( $id . '-to' ); ?>"><?php esc_html_e( 'Addresses (comma separated; empty: the administration address)', 'scrapelock' ); ?></label><br>
						<input type="text" class="regular-text" id="<?php echo esc_attr( $id . '-to' ); ?>" name="pncp_alerts[channels][email][to]" value="<?php echo esc_attr( (string) $s['channels']['email']['to'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>"></p>
						<?php
						break;
					case 'telegram':
						self::secret_field( $id . '-token', 'telegram_token', __( 'Bot token (from @BotFather)', 'scrapelock' ), $secrets['telegram_token'] );
						?>
						<p><label for="<?php echo esc_attr( $id . '-chat' ); ?>"><?php esc_html_e( 'Chat id (a number, negative for groups, or @channelname)', 'scrapelock' ); ?></label><br>
						<input type="text" class="regular-text" id="<?php echo esc_attr( $id . '-chat' ); ?>" name="pncp_alerts[channels][telegram][chat_id]" value="<?php echo esc_attr( (string) $s['channels']['telegram']['chat_id'] ); ?>"></p>
						<?php
						break;
					case 'slack':
						self::secret_field( $id . '-url', 'slack_url', __( 'Incoming webhook address (https://hooks.slack.com/services/…)', 'scrapelock' ), $secrets['slack_url'] );
						break;
					case 'webhook':
						self::secret_field( $id . '-url', 'webhook_url', __( 'Address (https://…): receives a POST with JSON', 'scrapelock' ), $secrets['webhook_url'] );
						self::secret_field( $id . '-secret', 'webhook_secret', __( 'Signing secret (optional): adds the header X-ScrapeLock-Signature: sha256=HMAC of “timestamp.body”', 'scrapelock' ), $secrets['webhook_secret'] );
						break;
				}
				?>
				<p class="pncp-alerts-status">
				<?php
				if ( empty( $row['at'] ) ) {
					esc_html_e( 'Nothing sent yet.', 'scrapelock' );
				} elseif ( ! empty( $row['ok'] ) ) {
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Last delivery: %s, OK.', 'scrapelock' ), wp_date( 'Y-m-d H:i', (int) $row['at'] ) ) );
				} else {
					/* translators: 1: date and time, 2: error */
					echo '<span class="pncp-badge pncp-badge--bad">' . esc_html( sprintf( __( 'Last delivery: %1$s, failed: %2$s', 'scrapelock' ), wp_date( 'Y-m-d H:i', (int) $row['at'] ), (string) $row['error'] ) ) . '</span>';
				}
				?>
				</p>
				<p><button type="submit" class="button" name="pncp_alerts_test" value="<?php echo esc_attr( $ch ); ?>" id="<?php echo esc_attr( $id . '-test' ); ?>"><?php esc_html_e( 'Save and send a test message', 'scrapelock' ); ?></button></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * A secret's field: empty, with the saved value masked next to it, and a box to remove it.
	 *
	 * @param string $id    Field id.
	 * @param string $key   Secret key.
	 * @param string $label Label.
	 * @param string $value Saved value.
	 */
	private static function secret_field( $id, $key, $label, $value ) {
		?>
		<p><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label><br>
		<input type="password" class="regular-text" id="<?php echo esc_attr( $id ); ?>" name="pncp_alerts_secret[<?php echo esc_attr( $key ); ?>]" value="" autocomplete="new-password" spellcheck="false">
		<?php if ( '' !== $value ) : ?>
			<br><span class="description">
			<?php
			/* translators: %s: masked secret, e.g. ••••abcd */
			echo esc_html( sprintf( __( 'Saved: %s (leave empty to keep it)', 'scrapelock' ), PNCP_Alerts_Send::mask( $value ) ) );
			?>
			</span>
			<label><input type="checkbox" name="pncp_alerts_forget[<?php echo esc_attr( $key ); ?>]" value="1"> <?php esc_html_e( 'Remove', 'scrapelock' ); ?></label>
		<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Saves the card (and sends the test message its button asked for).
	 */
	public static function handle() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION, '_pncp_alerts_nonce' );
		if ( PNCP_Lockdown::is_locked() ) {
			wp_safe_redirect( self::url( array( 'pncp_alerts' => 'locked' ) ) );
			exit;
		}
		$input   = isset( $_POST['pncp_alerts'] ) && is_array( $_POST['pncp_alerts'] ) ? wp_unslash( $_POST['pncp_alerts'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in save_input().
		$secrets = isset( $_POST['pncp_alerts_secret'] ) && is_array( $_POST['pncp_alerts_secret'] ) ? wp_unslash( $_POST['pncp_alerts_secret'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in save_input().
		$forget  = isset( $_POST['pncp_alerts_forget'] ) && is_array( $_POST['pncp_alerts_forget'] ) ? array_map( 'sanitize_key', array_keys( wp_unslash( $_POST['pncp_alerts_forget'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the keys, sanitized.
		$errors  = self::save_input( (array) $input, (array) $secrets, $forget );
		$test    = isset( $_POST['pncp_alerts_test'] ) ? sanitize_key( wp_unslash( $_POST['pncp_alerts_test'] ) ) : '';
		$args    = array( 'pncp_alerts' => $errors ? 'invalid' : 'saved' );
		if ( in_array( $test, PNCP_Alerts::CHANNELS, true ) ) {
			$result = PNCP_Alerts::send_test( $test );
			$args   = array(
				'pncp_alerts'    => true === $result ? 'test_ok' : 'test_fail',
				'pncp_alerts_ch' => $test,
			);
		}
		if ( $errors ) {
			set_transient( 'pncp_alerts_errors_' . get_current_user_id(), $errors, 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Sanitizes and saves the card's input. A channel is saved "on" only when it is set up.
	 *
	 * @param array<string, mixed> $input   Settings input.
	 * @param array<string, mixed> $secrets Secrets typed (empty: keep the saved one).
	 * @param string[]             $forget  Secrets to remove.
	 * @return string[] What was not accepted.
	 */
	public static function save_input( $input, $secrets, $forget ) {
		$errors = array();
		$keep   = PNCP_Alerts::secrets();
		$new    = $keep;
		$checks = array(
			'telegram_token' => array( 'PNCP_Alerts_Send', 'valid_token' ),
			'slack_url'      => array( 'PNCP_Alerts_Send', 'valid_slack' ),
			'webhook_url'    => array( 'PNCP_Alerts_Send', 'valid_webhook' ),
			'webhook_secret' => null,
		);
		foreach ( $checks as $key => $check ) {
			if ( in_array( $key, $forget, true ) ) {
				$new[ $key ] = '';
				continue;
			}
			$value = isset( $secrets[ $key ] ) && is_string( $secrets[ $key ] ) ? trim( sanitize_text_field( $secrets[ $key ] ) ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( in_array( $key, array( 'slack_url', 'webhook_url' ), true ) ) {
				$value = esc_url_raw( $value, array( 'https' ) );
			}
			if ( null !== $check && ! call_user_func( $check, $value ) ) {
				$errors[] = $key;
				continue;
			}
			$new[ $key ] = 'webhook_secret' === $key ? substr( $value, 0, 200 ) : $value;
		}
		if ( $new !== $keep ) {
			PNCP_Alerts::save_secrets( $new );
		}
		$s = PNCP_Alerts::normalize( $input );
		foreach ( PNCP_Alerts::CHANNELS as $ch ) {
			if ( ! empty( $s['channels'][ $ch ]['on'] ) && ! PNCP_Alerts::configured( $ch, $s, $new ) ) {
				$s['channels'][ $ch ]['on'] = 0;
				$errors[]                   = $ch;
			}
		}
		if ( isset( $input['channels']['telegram']['chat_id'] ) && '' !== trim( (string) $input['channels']['telegram']['chat_id'] ) && '' === $s['channels']['telegram']['chat_id'] ) {
			$errors[] = 'chat_id';
		}
		PNCP_Alerts::save( $s );
		return array_values( array_unique( $errors ) );
	}
}
