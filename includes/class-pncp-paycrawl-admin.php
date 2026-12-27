<?php
/**
 * 3.14.0: the "Pay per crawl (HTTP 402)" part of the "Bots and limits" tab: what it does and does not do, its
 * settings and the access tokens (PNCP_Paycrawl). Its own admin-post form, so it never touches the tab's settings.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pay per crawl: the admin section.
 */
final class PNCP_Paycrawl_Admin {

	/**
	 * The element id of the folded part.
	 */
	const ID = 'pncp-acc-paycrawl';

	/**
	 * A new token, kept for its one showing (per user, a few minutes at most).
	 */
	const NEW_TOKEN = 'pncp_paycrawl_new_';

	/**
	 * The admin-post handler: save, add a token, revoke a token.
	 */
	public static function handle() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( PNCP_Paycrawl::ACTION );
		// 3.14.0 review fix: nothing is saved, made or revoked while Lockdown keeps the site locked (as the other cards).
		if ( PNCP_Lockdown::is_locked() ) {
			wp_safe_redirect(
				PNCP_Status::settings_url(
					array(
						'tab'           => 'bots',
						'pncp_paycrawl' => 'locked',
					)
				) . '#' . self::ID
			);
			exit;
		}
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$msg = 'error';
		if ( 'save' === $op ) {
			$modes = array();
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is checked against the three modes in PNCP_Paycrawl::sanitize().
			$posted = isset( $_POST['modes'] ) && is_array( $_POST['modes'] ) ? wp_unslash( $_POST['modes'] ) : array();
			foreach ( array_keys( PNCP_Paycrawl::groups() ) as $group ) {
				$modes[ $group ] = isset( $posted[ $group ] ) && is_string( $posted[ $group ] ) ? sanitize_key( $posted[ $group ] ) : 'block';
			}
			PNCP_Paycrawl::save(
				array(
					'enabled'   => ! empty( $_POST['enabled'] ),
					'modes'     => $modes,
					'price'     => isset( $_POST['price'] ) ? sanitize_text_field( wp_unslash( $_POST['price'] ) ) : '',
					'currency'  => isset( $_POST['currency'] ) ? sanitize_text_field( wp_unslash( $_POST['currency'] ) ) : '',
					'terms_url' => isset( $_POST['terms_url'] ) ? esc_url_raw( wp_unslash( $_POST['terms_url'] ) ) : '',
					'contact'   => isset( $_POST['contact'] ) ? sanitize_email( wp_unslash( $_POST['contact'] ) ) : '',
					'feeds'     => ! empty( $_POST['feeds'] ),
					'rest'      => ! empty( $_POST['rest'] ),
				)
			);
			$msg = 'saved';
		} elseif ( 'add' === $op ) {
			$made = PNCP_Paycrawl::add_token( isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '' );
			if ( is_wp_error( $made ) ) {
				$msg = 'full';
			} else {
				// 3.14.3: encrypted with the keys of wp-config.php, so a copy of the database does not give it.
				set_transient( self::NEW_TOKEN . get_current_user_id(), PNCP_Hub::available() ? PNCP_Hub::seal( $made['token'] ) : $made['token'], 5 * MINUTE_IN_SECONDS );
				$msg = 'token';
			}
		} elseif ( 'revoke' === $op ) {
			$id  = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
			$msg = PNCP_Paycrawl::revoke_token( $id ) ? 'revoked' : 'error';
		}
		wp_safe_redirect(
			PNCP_Status::settings_url(
				array(
					'tab'           => 'bots',
					'pncp_paycrawl' => $msg,
				)
			) . '#' . self::ID
		);
		exit;
	}

	/**
	 * The folded part, at the end of the "Bots and limits" tab.
	 */
	public static function render() {
		if ( ! PNCP_Lockdown::can( 'manage_options' ) ) {
			return;
		}
		$p = PNCP_Paycrawl::settings();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which message is shown.
		$msg         = isset( $_GET['pncp_paycrawl'] ) ? sanitize_key( wp_unslash( $_GET['pncp_paycrawl'] ) ) : '';
		$open        = '' !== $msg || ! empty( $p['enabled'] ) || PNCP_Admin_Sections::requested( self::ID );
		$s           = PNCP_Options::get();
		$locked      = PNCP_Lockdown::is_locked(); // 3.14.0 review fix: the forms are disabled while locked.
		$mode_labels = array(
			'block' => __( 'Block (the bot list decides, as before)', 'scrapelock' ),
			'pay'   => __( 'Answer with 402 and the terms', 'scrapelock' ),
			'allow' => __( 'Allow', 'scrapelock' ),
		);
		?>
		<details class="pncp-advanced pncp-acc pncp-acc--paycrawl" id="<?php echo esc_attr( self::ID ); ?>"<?php echo $open ? ' open' : ''; ?>>
		<summary><h2 class="pncp-advanced__title" id="pncp-sec-paycrawl"><?php esc_html_e( 'Pay per crawl (HTTP 402)', 'scrapelock' ); ?></h2></summary>
		<section aria-labelledby="pncp-sec-paycrawl">
		<?php self::render_message( $msg ); ?>
		<p><?php esc_html_e( 'Instead of only blocking AI crawlers, you can answer them with “402 Payment Required” and your licensing terms: price per page, currency, a link to your terms and a contact address. Crawlers you license get an access token from you and are let through.', 'scrapelock' ); ?></p>
		<p><strong><?php esc_html_e( 'What it does not do:', 'scrapelock' ); ?></strong> <?php esc_html_e( 'ScrapeLock takes no payments and holds no money. Today few AI crawlers pay at all; those that do pay through intermediaries that sit in front of your site (Cloudflare Pay per crawl, TollBit, x402 payment services). The 402 tells a crawler that your content is licensed and where the terms are; any agreement and payment happen between you and the licensee, outside WordPress. The price is information only.', 'scrapelock' ); ?></p>
		<?php // 3.14.0 review fix: one short line, the rest under "More" (t_311_texts). ?>
		<p class="description"><?php esc_html_e( 'Browsers, search engines, verified services and signed-in users never get a 402.', 'scrapelock' ); ?></p>
		<?php echo PNCP_Admin_Fields::more( __( '“Always allowed” entries never get one either, and AI search bots that “Allow AI search” lets through still pass. A bot that claims a name from an official address list but comes from elsewhere is still refused as fake. With a page cache, turn on the pre-cache check, or cached pages may be served to these crawlers. Your server rules and CDN rules stop refusing the groups set to 402 or Allow once you update them.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
		<?php if ( $locked ) : ?>
			<p class="pncp-inline-warning"><?php esc_html_e( 'The site is locked: these settings cannot be changed until it is unlocked.', 'scrapelock' ); ?></p>
		<?php endif; ?>
		<?php if ( empty( $s['enabled'] ) ) : ?>
			<p class="description"><?php esc_html_e( 'The protection is off: nothing here applies until it is on.', 'scrapelock' ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( PNCP_Paycrawl::ACTION ); ?>">
			<input type="hidden" name="op" value="save">
			<?php self::nonce(); ?>
			<fieldset<?php echo $locked ? ' disabled' : ''; ?>>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'scrapelock' ); ?></th>
					<td><label for="pncp-paycrawl-enabled"><input type="checkbox" id="pncp-paycrawl-enabled" name="enabled" value="1"<?php checked( ! empty( $p['enabled'] ) ); ?>> <?php esc_html_e( 'Use the modes below (off: every AI crawler is handled by the bot list, as before)', 'scrapelock' ); ?></label></td>
				</tr>
				<?php $labels = PNCP_Paycrawl::labels(); ?>
				<?php foreach ( PNCP_Paycrawl::groups() as $group => $needles ) : ?>
					<tr>
						<th scope="row"><label for="pncp-paycrawl-mode-<?php echo esc_attr( (string) $group ); ?>"><?php echo esc_html( isset( $labels[ $group ] ) ? $labels[ $group ] : (string) $group ); ?></label></th>
						<td>
							<select id="pncp-paycrawl-mode-<?php echo esc_attr( (string) $group ); ?>" name="modes[<?php echo esc_attr( (string) $group ); ?>]">
								<?php foreach ( $mode_labels as $mode => $label ) : ?>
									<option value="<?php echo esc_attr( $mode ); ?>"<?php selected( isset( $p['modes'][ $group ] ) ? $p['modes'][ $group ] : 'block', $mode ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php echo PNCP_Admin_Fields::more( implode( ', ', (array) $needles ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><label for="pncp-paycrawl-price"><?php esc_html_e( 'Price per page', 'scrapelock' ); ?></label></th>
					<td>
						<input type="text" inputmode="decimal" class="small-text" id="pncp-paycrawl-price" name="price" value="<?php echo esc_attr( (string) $p['price'] ); ?>" placeholder="0.01">
						<label for="pncp-paycrawl-currency" class="screen-reader-text"><?php esc_html_e( 'Currency', 'scrapelock' ); ?></label>
						<input type="text" class="small-text" id="pncp-paycrawl-currency" name="currency" value="<?php echo esc_attr( (string) $p['currency'] ); ?>" maxlength="3" pattern="[A-Za-z]{3}">
						<p class="description"><?php esc_html_e( 'Shown to crawlers only (the crawler-price header and the answer). Nothing is charged. Currency: a three-letter code (USD, EUR).', 'scrapelock' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pncp-paycrawl-terms"><?php esc_html_e( 'Licensing terms address', 'scrapelock' ); ?></label></th>
					<td>
						<input type="url" class="regular-text" id="pncp-paycrawl-terms" name="terms_url" value="<?php echo esc_attr( (string) $p['terms_url'] ); ?>" placeholder="https://">
						<p class="description"><?php esc_html_e( 'Sent as a Link header with rel="license" and named in robots.txt.', 'scrapelock' ); ?></p>
						<?php echo PNCP_Admin_Fields::more( __( 'An RSL licence file (.xml) is also given in robots.txt as a “License:” line.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pncp-paycrawl-contact"><?php esc_html_e( 'Contact email', 'scrapelock' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="pncp-paycrawl-contact" name="contact" value="<?php echo esc_attr( (string) $p['contact'] ); ?>">
						<p class="description"><?php esc_html_e( 'Shown in the 402 answer, for crawler operators who want a licence. Leave it empty to show none.', 'scrapelock' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Also answer with 402', 'scrapelock' ); ?></th>
					<td>
						<label for="pncp-paycrawl-feeds"><input type="checkbox" id="pncp-paycrawl-feeds" name="feeds" value="1"<?php checked( ! empty( $p['feeds'] ) ); ?>> <?php esc_html_e( 'Feeds (RSS / Atom)', 'scrapelock' ); ?></label><br>
						<label for="pncp-paycrawl-rest"><input type="checkbox" id="pncp-paycrawl-rest" name="rest" value="1"<?php checked( ! empty( $p['rest'] ) ); ?>> <?php esc_html_e( 'The REST API', 'scrapelock' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: these crawlers keep getting the 403 of the bot list there.', 'scrapelock' ); ?></p>
						<?php echo PNCP_Admin_Fields::more( __( 'Pages, searches and sitemaps always get the 402; GraphQL and static files never do.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save pay per crawl', 'scrapelock' ), 'primary', 'submit', false, array( 'id' => 'pncp-submit-paycrawl' ) ); ?>
			</fieldset>
		</form>

		<h3><?php esc_html_e( 'Accepted access tokens', 'scrapelock' ); ?></h3>
		<p class="description"><?php esc_html_e( 'A token lets an AI crawler of a group set to 402 through.', 'scrapelock' ); ?></p>
		<?php
		$pncp_more = sprintf(
			/* translators: %s: the name of a request header */
			__( 'Give it to the licensee: it sends it in “Authorization: Bearer <token>” or in the “%s: <token>” header (some servers do not pass Authorization to WordPress). Only a hash is stored: the token is shown once, when it is made.', 'scrapelock' ),
			PNCP_Paycrawl::HEADERS['token']
		);
		echo PNCP_Admin_Fields::more( $pncp_more ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields.
		?>
		<?php self::render_new_token(); ?>
		<?php self::render_tokens( $locked ); ?>
		<?php if ( ! $locked ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pncp-inline-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( PNCP_Paycrawl::ACTION ); ?>">
			<input type="hidden" name="op" value="add">
			<?php self::nonce(); ?>
			<label for="pncp-paycrawl-label"><?php esc_html_e( 'Who it is for', 'scrapelock' ); ?></label>
			<input type="text" class="regular-text" id="pncp-paycrawl-label" name="label" maxlength="80">
			<?php submit_button( __( 'Make a token', 'scrapelock' ), 'secondary', 'submit', false, array( 'id' => 'pncp-submit-paycrawl-add' ) ); ?>
		</form>
		<?php endif; ?>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: a number */
					__( '402 answers in the last 7 days: %s (in the Log as “Asked to license (HTTP 402)”).', 'scrapelock' ),
					number_format_i18n( PNCP_Paycrawl::count_recent( 7 ) )
				)
			);
			?>
		</p>
		</section>
		</details>
		<?php
	}

	/**
	 * The nonce field without its id="_wpnonce", which would repeat on the page (as PNCP_Admin's forms).
	 */
	private static function nonce() {
		echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( PNCP_Paycrawl::ACTION, '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
	}

	/**
	 * The notice after a form.
	 *
	 * @param string $msg Message key.
	 */
	private static function render_message( $msg ) {
		$texts = array(
			'saved'   => array( 'success', __( 'Pay per crawl saved.', 'scrapelock' ) ),
			'token'   => array( 'success', __( 'Token made.', 'scrapelock' ) ),
			'revoked' => array( 'success', __( 'Token revoked: it no longer lets anyone through.', 'scrapelock' ) ),
			/* translators: %d: the most tokens */
			'full'    => array( 'error', sprintf( __( 'At most %d access tokens can be kept. Revoke one first.', 'scrapelock' ), PNCP_Paycrawl::MAX_TOKENS ) ),
			'error'   => array( 'error', __( 'Nothing was changed.', 'scrapelock' ) ),
			'locked'  => array( 'error', __( 'The site is locked: the settings cannot be changed until it is unlocked.', 'scrapelock' ) ), // 3.14.0 review fix.
		);
		if ( isset( $texts[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $texts[ $msg ][0] ), esc_html( $texts[ $msg ][1] ) );
		}
	}

	/**
	 * The token just made, once: then it is gone.
	 */
	private static function render_new_token() {
		$key   = self::NEW_TOKEN . get_current_user_id();
		$token = get_transient( $key );
		$plain = PNCP_Hub::available() ? PNCP_Hub::unseal( $token ) : '';
		$token = '' !== $plain ? $plain : $token;
		if ( ! is_string( $token ) || ! PNCP_Paycrawl::well_formed( $token ) ) {
			return;
		}
		delete_transient( $key );
		?>
		<div class="notice notice-warning inline">
			<p><strong><?php esc_html_e( 'Copy this token now: it will not be shown again.', 'scrapelock' ); ?></strong></p>
			<p><label for="pncp-paycrawl-new" class="screen-reader-text"><?php esc_html_e( 'New token', 'scrapelock' ); ?></label><input type="text" readonly class="large-text code" id="pncp-paycrawl-new" value="<?php echo esc_attr( $token ); ?>" onfocus="this.select()"></p>
		</div>
		<?php
	}

	/**
	 * The tokens, with their revoke buttons (none while locked: 3.14.0 review fix).
	 *
	 * @param bool $locked Lockdown keeps the site locked.
	 */
	private static function render_tokens( $locked = false ) {
		$rows = PNCP_Paycrawl::tokens();
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No tokens yet.', 'scrapelock' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped pncp-paycrawl-tokens"><thead><tr><th scope="col">' . esc_html__( 'For', 'scrapelock' ) . '</th><th scope="col">' . esc_html__( 'Token', 'scrapelock' ) . '</th><th scope="col">' . esc_html__( 'Made', 'scrapelock' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'scrapelock' ) . '</span></th></tr></thead><tbody>';
		foreach ( $rows as $id => $row ) {
			echo '<tr><td>' . esc_html( '' !== $row['label'] ? $row['label'] : '—' ) . '</td><td><code>' . esc_html( $row['hint'] ) . '</code> <span class="description">(' . esc_html( $id ) . ')</span></td><td>' . esc_html( $row['created'] ? wp_date( get_option( 'date_format' ), $row['created'] ) : '—' ) . '</td><td>';
			if ( $locked ) {
				echo '</td></tr>';
				continue;
			}
			printf( '<form method="post" action="%s" class="pncp-inline-form">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="op" value="revoke"><input type="hidden" name="id" value="%s">', esc_attr( PNCP_Paycrawl::ACTION ), esc_attr( $id ) );
			self::nonce();
			submit_button( __( 'Revoke', 'scrapelock' ), 'link-delete small', 'submit', false, array( 'id' => 'pncp-submit-paycrawl-revoke-' . $id ) );
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}
}
