<?php
/**
 * 3.14.0 Lockdown: the parts of the Lockdown tab added in 3.14.0. "Lockdown options" (the automatic lock, what is
 * frozen, the emailed code), "Protection checks" (every way the lock can be tampered with, its state now, and an
 * honest list of what the lock can and cannot stop), and the warning about tampering on every wp-admin page.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lockdown tab: options and protection checks.
 */
final class PNCP_Lockdown_Panel {

	/**
	 * Messages after an action (merged into the Lockdown tab's messages).
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function messages() {
		return array(
			'options'          => array( 'success', __( 'The Lockdown options were saved.', 'scrapelock' ) ),
			'scope_empty'      => array( 'error', __( 'Nothing was saved: tick at least one part to freeze, or choose "Everything".', 'scrapelock' ) ),
			'scope_quarantine' => array( 'error', __( 'Nothing was saved: with plugins, themes and updates not frozen, updates change files while the site is locked, and the quarantine would deactivate the updated plugins. Turn the quarantine off first, or freeze plugins, themes and updates.', 'scrapelock' ) ),
			'mail_invalid'     => array( 'error', __( 'Nothing was saved: type up to 3 valid email addresses for the emailed code, one per line, or leave the field empty.', 'scrapelock' ) ),
			'mailsent'         => array( 'success', __( 'An unlock code was emailed to the addresses set before the site was locked. It works once, for 10 minutes: type it in the unlock field.', 'scrapelock' ) ),
			'mailwait'         => array( 'error', __( 'A code was emailed less than 5 minutes ago, or 5 codes were emailed today already. Use the last code, or wait.', 'scrapelock' ) ),
			'mailfail'         => array( 'error', __( 'The code could not be emailed: WordPress could not send the email. Use the app or a recovery code.', 'scrapelock' ) ),
		);
	}

	/**
	 * The time left (see PNCP_Lockdown_Auto::countdown()), with its script.
	 *
	 * @param int $until End of the unlock.
	 * @return string HTML.
	 */
	public static function countdown( $until ) {
		PNCP_Lockdown_Auto::script();
		return PNCP_Lockdown_Auto::countdown( $until );
	}

	/**
	 * "Email me a code", under the unlock form, while locked and only when the owner turned it on.
	 *
	 * @param string $action Where the form posts (admin-post.php, or the unlock screen).
	 */
	public static function mail_form( $action ) {
		if ( ! PNCP_Lockdown::is_locked() || ! PNCP_Lockdown_Mailcode::enabled() || '' !== PNCP_Lockdown::tampered() ) {
			return;
		}
		$to = implode( ', ', array_map( array( 'PNCP_Lockdown_Mailcode', 'mask' ), PNCP_Lockdown_Mailcode::addresses() ) );
		printf( '<form method="post" action="%s" class="pncp-ld-form pncp-ld-mailform">', esc_url( $action ) );
		if ( false !== strpos( $action, 'admin-post.php' ) ) {
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( PNCP_Lockdown::ACTION ) );
		}
		echo '<input type="hidden" name="op" value="mailcode">';
		echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( PNCP_Lockdown::ACTION, '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
		/* translators: %s: email addresses, mostly hidden */
		echo '<p class="description">' . esc_html( sprintf( __( 'No phone at hand? Email a code to %s (it works once, for 10 minutes; at most one email every 5 minutes).', 'scrapelock' ), $to ) ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Email me an unlock code', 'scrapelock' ) . '</button></p></form>';
	}

	/**
	 * The options as posted (op options, in PNCP_Lockdown::handle(), after the nonce): the changes to save, or a
	 * message code when something is not valid.
	 *
	 * @param array<string, mixed> $state The state now.
	 * @return array<string, mixed>|string
	 */
	public static function posted( $state ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in PNCP_Lockdown::handle().
		$night = isset( $_POST['auto_night'] ) ? (int) $_POST['auto_night'] : -1;
		$idle  = isset( $_POST['auto_idle'] ) ? absint( $_POST['auto_idle'] ) : 0;
		$mode  = isset( $_POST['scope_mode'] ) ? sanitize_key( wp_unslash( $_POST['scope_mode'] ) ) : 'all';
		$parts = isset( $_POST['scope'] ) && is_array( $_POST['scope'] ) ? PNCP_Lockdown_Scope::sanitize( array_map( 'sanitize_key', wp_unslash( $_POST['scope'] ) ) ) : array();
		$mails = isset( $_POST['mailcode'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mailcode'] ) ) : '';
		// phpcs:enable
		$scope = 'some' === $mode ? $parts : null;
		if ( is_array( $scope ) && ! $scope ) {
			return 'scope_empty';
		}
		if ( is_array( $scope ) && ! in_array( 'plugins', $scope, true ) && ! empty( $state['quarantine'] ) ) {
			return 'scope_quarantine';
		}
		$list = PNCP_Lockdown_Mailcode::parse( $mails );
		if ( null === $list ) {
			return 'mail_invalid';
		}
		return array(
			'auto'     => array(
				'night' => $night >= 0 && $night <= 23 ? $night : -1,
				'idle'  => in_array( $idle, PNCP_Lockdown_Auto::IDLE, true ) ? $idle : 0,
			),
			'scope'    => $scope,
			'mailcode' => $list,
		);
	}

	/**
	 * The options saved, for the Lockdown log.
	 *
	 * @param array<string, mixed> $changes What posted() returned.
	 * @return string
	 */
	public static function summary( $changes ) {
		$scope = is_array( $changes['scope'] ) ? implode( '+', $changes['scope'] ) : 'all';
		return sprintf( 'frozen: %s; night: %d; idle: %d h; email: %d', $scope, (int) $changes['auto']['night'], (int) $changes['auto']['idle'], count( (array) $changes['mailcode'] ) );
	}

	/**
	 * "Lockdown options": a form while the site is unlocked for good, what is set otherwise.
	 */
	public static function render_options() {
		$auto   = PNCP_Lockdown_Auto::settings();
		$scope  = PNCP_Lockdown::scope();
		$mails  = PNCP_Lockdown_Mailcode::addresses();
		$labels = PNCP_Lockdown_Scope::labels();
		$form   = ! PNCP_Lockdown::is_locked() && ! PNCP_Lockdown::unlocked_until() && '' === PNCP_Lockdown::tampered();
		?>
		<div class="pncp-ld-box pncp-ld-options">
			<h2><?php esc_html_e( 'Lockdown options', 'scrapelock' ); ?></h2>
			<?php if ( PNCP_Lockdown_Auto::on() && ! PNCP_Seal::can_write_guard() ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( PNCP_Lockdown_Auto::no_guard_text() ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $form ) : ?>
				<ul class="pncp-ld-optlist">
					<li><?php echo esc_html( PNCP_Lockdown_Auto::on() ? PNCP_Lockdown_Auto::next_text() : __( 'Automatic lock: off.', 'scrapelock' ) ); ?></li>
					<li><?php echo esc_html( null === $scope ? __( 'Frozen while locked: everything (recommended).', 'scrapelock' ) : __( 'Frozen while locked: only the chosen parts:', 'scrapelock' ) . ' ' . implode( '; ', array_intersect_key( $labels, array_flip( $scope ) ) ) ); ?></li>
					<?php /* translators: %s: email addresses, mostly hidden */ ?>
					<li><?php echo esc_html( $mails ? sprintf( __( 'Emailed unlock code: on, to %s.', 'scrapelock' ), implode( ', ', array_map( array( 'PNCP_Lockdown_Mailcode', 'mask' ), $mails ) ) ) : __( 'Emailed unlock code: off.', 'scrapelock' ) ); ?></li>
				</ul>
				<p class="description"><?php esc_html_e( 'These options can be changed only while the site is unlocked "until I lock it again", with a code from the app: they are signed with the lock, so nobody can change them while it is locked.', 'scrapelock' ); ?></p>
			</div>
				<?php
				return;
			endif;
			printf( '<form method="post" action="%s" class="pncp-ld-form">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="op" value="options">', esc_attr( PNCP_Lockdown::ACTION ) );
			echo preg_replace( '/ id="_wpnonce"/', '', wp_nonce_field( PNCP_Lockdown::ACTION, '_wpnonce', true, false ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
			?>
			<h3><?php esc_html_e( 'Lock again automatically', 'scrapelock' ); ?></h3>
			<p class="description"><?php esc_html_e( 'When you unlock "until I lock it again" and forget to lock: the site locks by itself, with no code needed. Only after you have locked it once; the lock is emailed to you. Unlocking "for a while" always ends by itself at the time you chose.', 'scrapelock' ); ?></p>
			<p><label for="pncp-ld-auto-night"><?php esc_html_e( 'Every night at', 'scrapelock' ); ?></label><br>
			<select id="pncp-ld-auto-night" name="auto_night">
				<option value="-1"<?php selected( -1, $auto['night'] ); ?>><?php esc_html_e( 'Off', 'scrapelock' ); ?></option>
				<?php for ( $h = 0; $h < 24; $h++ ) : ?>
					<option value="<?php echo (int) $h; ?>"<?php selected( $h, $auto['night'] ); ?>><?php echo esc_html( PNCP_Lockdown_Auto::hour_text( $h ) ); ?></option>
				<?php endfor; ?>
			</select></p>
			<p><label for="pncp-ld-auto-idle"><?php esc_html_e( 'After this long without an administrator in wp-admin', 'scrapelock' ); ?></label><br>
			<select id="pncp-ld-auto-idle" name="auto_idle">
				<option value="0"<?php selected( 0, $auto['idle'] ); ?>><?php esc_html_e( 'Off', 'scrapelock' ); ?></option>
				<?php foreach ( PNCP_Lockdown_Auto::IDLE as $hours ) : ?>
					<?php /* translators: %d: hours */ ?>
					<option value="<?php echo (int) $hours; ?>"<?php selected( $hours, $auto['idle'] ); ?>><?php echo esc_html( sprintf( _n( '%d hour', '%d hours', $hours, 'scrapelock' ), $hours ) ); ?></option>
				<?php endforeach; ?>
			</select></p>

			<details class="pncp-ld-advanced"<?php echo null !== $scope ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Advanced: what is frozen', 'scrapelock' ); ?></summary>
				<p><label><input type="radio" name="scope_mode" value="all"<?php checked( null === $scope ); ?>> <strong><?php esc_html_e( 'Everything (recommended)', 'scrapelock' ); ?></strong></label><br>
				<span class="description"><?php esc_html_e( 'Plugins, themes, updates, users, settings, code files, payment settings and, for administrators, content too.', 'scrapelock' ); ?></span></p>
				<p><label><input type="radio" name="scope_mode" value="some"<?php checked( null !== $scope ); ?>> <strong><?php esc_html_e( 'Only the parts I tick', 'scrapelock' ); ?></strong></label><br>
				<span class="description"><?php esc_html_e( 'Administrators keep everything that is not ticked, content included. Staff roles that keep their work (shop managers) stay as they are.', 'scrapelock' ); ?></span></p>
				<fieldset class="pncp-ld-scope">
					<?php foreach ( $labels as $key => $label ) : ?>
						<label><input type="checkbox" name="scope[]" value="<?php echo esc_attr( $key ); ?>"<?php checked( null === $scope || in_array( $key, $scope, true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
					<?php endforeach; ?>
				</fieldset>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'A lighter lock protects less. Whoever can install, activate or edit a plugin or theme can run any code on the server: with plugins, themes and updates or code files not ticked, someone with a stolen administrator password can get around the lock. Users not ticked lets them create administrators. ScrapeLock itself, the lock, and the email address, password and application passwords of staff accounts stay frozen whatever you tick.', 'scrapelock' ); ?></p></div>
			</details>

			<h3><?php esc_html_e( 'Emailed unlock code (fallback)', 'scrapelock' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Optional: while locked, an administrator can ask for a code by email on the unlock screen. It goes only to the addresses below (up to 3), as they were when the site was locked; it works once, for 10 minutes, at most one email every 5 minutes and 5 a day. It is weaker than the app alone: whoever has an administrator password and one of these mailboxes can unlock. Leave empty to keep it off.', 'scrapelock' ); ?></p>
			<p><label for="pncp-ld-mailcode"><?php esc_html_e( 'Addresses, one per line', 'scrapelock' ); ?></label><br>
			<textarea id="pncp-ld-mailcode" name="mailcode" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $mails ) ); ?></textarea></p>
			<p><label for="pncp-ld-options-code"><?php esc_html_e( 'Code from the authenticator app', 'scrapelock' ); ?></label><br>
			<input type="text" id="pncp-ld-options-code" name="code" class="regular-text pncp-ld-code" autocomplete="one-time-code" inputmode="numeric" required></p>
			<?php submit_button( __( 'Save Lockdown options', 'scrapelock' ), 'secondary', 'submit', false, array( 'id' => 'pncp-lockdown-options-submit' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * The checks against tampering, each with its state now: [ok|warn|error, label, text].
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	public static function checks() {
		$locked = PNCP_Lockdown::is_locked();
		$tamper = PNCP_Lockdown::tampered();
		$rows   = array();
		if ( PNCP_Lockdown::server_unlocked() ) {
			$rows[] = array( 'error', __( 'SCRAPELOCK_UNLOCK', 'scrapelock' ), __( 'SCRAPELOCK_UNLOCK is set in wp-config.php: the lock is off for everybody. If you did not add it, someone can change the files of the site: check the server and remove the line.', 'scrapelock' ) );
		}
		if ( '' !== $tamper ) {
			$texts  = array(
				'replay' => __( 'The Lockdown data in the database is older than the guard file or the lock line in wp-config.php (put back from a backup, or changed directly). It was not accepted: the site stays locked.', 'scrapelock' ),
				'forged' => __( 'The Lockdown data in the database was deleted or changed while the signed copy of the lock is still there. It was not accepted: the site stays locked.', 'scrapelock' ),
				'keys'   => __( 'The Lockdown data no longer matches its signature: the keys in wp-config.php were changed, or the database was changed directly. Its codes cannot be trusted.', 'scrapelock' ),
			);
			$rows[] = array( 'error', __( 'Lockdown data', 'scrapelock' ), isset( $texts[ $tamper ] ) ? $texts[ $tamper ] : $texts['keys'] );
		} else {
			$rows[] = array( 'ok', __( 'Lockdown data', 'scrapelock' ), __( 'Signed with the keys in wp-config.php, and the signature matches.', 'scrapelock' ) );
		}
		if ( $locked || PNCP_Lockdown::unlocked_until() ) {
			if ( ! PNCP_Seal::guard_installed() ) {
				$rows[] = array( '' !== PNCP_Seal::beacon_path() ? 'warn' : 'error', __( 'Guard file', 'scrapelock' ), __( 'The guard file in wp-content/mu-plugins is missing (deleted, or it could not be written). The site stays locked: the lock is kept in the database, signed. But the active plugins and the theme are no longer held from the start of every request. Unlock for a while and lock again to write it again; if you did not delete it, someone can change the files of the site.', 'scrapelock' ) );
			} elseif ( '' === $tamper && ! PNCP_Seal::guard_genuine() ) {
				$rows[] = array( 'error', __( 'Guard file', 'scrapelock' ), __( 'The guard file or its data is not the one ScrapeLock wrote (changed by hand or by another program). A guard file that does not match its signature is not followed; the site stays locked through the signed data in the database. If you did not change it, someone can change the files of the site.', 'scrapelock' ) );
			} else {
				$rows[] = array( 'ok', __( 'Guard file', 'scrapelock' ), __( 'In place and unchanged: it keeps ScrapeLock, the active plugins and the theme as they were when the site was locked, from the start of every request.', 'scrapelock' ) );
			}
			if ( PNCP_Seal::needs_config() && 'current' !== PNCP_Seal::config_status() ) {
				$rows[] = array( 'warn', __( 'Lock line in wp-config.php', 'scrapelock' ), __( 'The optional lock line is not in wp-config.php (see "a second copy of the lock" above): with it, the lock survives even if the guard file and the database are both changed.', 'scrapelock' ) );
			}
		}
		if ( PNCP_Seal::keys_in_config() || ( defined( 'SCRAPELOCK_KEY' ) && is_string( SCRAPELOCK_KEY ) && strlen( SCRAPELOCK_KEY ) >= 32 ) ) {
			$rows[] = array( 'ok', __( 'Keys', 'scrapelock' ), __( 'The keys Lockdown signs and encrypts with are in wp-config.php, not in the database.', 'scrapelock' ) );
		} else {
			$rows[] = array( 'warn', __( 'Keys', 'scrapelock' ), __( 'The keys Lockdown signs and encrypts with are kept by WordPress in the database: someone who can change the database could forge the lock. Add AUTH_KEY and AUTH_SALT (or SCRAPELOCK_KEY) to wp-config.php.', 'scrapelock' ) );
		}
		if ( null !== PNCP_Lockdown::scope() ) {
			$rows[] = array( 'warn', __( 'What is frozen', 'scrapelock' ), __( 'Only the chosen parts are frozen (Lockdown options). The parts not ticked are not protected while locked.', 'scrapelock' ) );
		}
		if ( PNCP_Lockdown_Mailcode::enabled() ) {
			$rows[] = array( 'warn', __( 'Emailed code', 'scrapelock' ), __( 'The emailed unlock code is on: whoever has an administrator password and one of its mailboxes can unlock.', 'scrapelock' ) );
		}
		return $rows;
	}

	/**
	 * "Protection checks" on the Lockdown tab, with what the lock can and cannot stop.
	 */
	public static function render_tamper() {
		if ( ! PNCP_Lockdown::configured() && ! PNCP_Lockdown::is_locked() ) {
			return;
		}
		$icons = array(
			'ok'    => 'yes-alt',
			'warn'  => 'warning',
			'error' => 'dismiss',
		);
		?>
		<div class="pncp-ld-box pncp-ld-tamper">
			<h2><?php esc_html_e( 'Protection checks', 'scrapelock' ); ?></h2>
			<ul class="pncp-ld-checks">
				<?php foreach ( self::checks() as $row ) : ?>
					<li class="is-<?php echo esc_attr( $row[0] ); ?>"><span class="dashicons dashicons-<?php echo esc_attr( $icons[ $row[0] ] ); ?>" aria-hidden="true"></span> <strong><?php echo esc_html( $row[1] ); ?>:</strong> <?php echo esc_html( $row[2] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<details>
				<summary><?php esc_html_e( 'What Lockdown can and cannot stop', 'scrapelock' ); ?></summary>
				<h3><?php esc_html_e( 'It stops', 'scrapelock' ); ?></h3>
				<ul class="pncp-ld-ways">
					<li><?php esc_html_e( 'Changes through WordPress by anyone, an administrator included: someone with a stolen password or session, a vulnerable plugin acting for a signed-in user, the REST API, XML-RPC, application passwords and WP-CLI.', 'scrapelock' ); ?></li>
					<li><?php esc_html_e( 'Changes made directly in the database (for example through SQL injection in another plugin): protected settings are put back, administrators added behind WordPress\'s back cannot sign in, and Lockdown data that was deleted, changed or put back from a backup is not accepted. The site stays locked and you get an email.', 'scrapelock' ); ?></li>
					<li><?php esc_html_e( 'Deleting the guard file alone: the lock is kept in the database, signed; the site stays locked (this page then shows a warning).', 'scrapelock' ); ?></li>
				</ul>
				<h3><?php esc_html_e( 'It cannot stop', 'scrapelock' ); ?></h3>
				<ul class="pncp-ld-ways">
					<li><?php esc_html_e( 'Someone who can change the files of the site (FTP, SSH, the hosting panel, or malware that already runs as PHP). They can add SCRAPELOCK_UNLOCK or new keys to wp-config.php, delete or change ScrapeLock and the guard file, or simply change any file. Lockdown then warns where it can (this page, the file check, email), but it is code on the same server: it cannot protect itself from the server. Protect file access with strong passwords and keep the server up to date.', 'scrapelock' ); ?></li>
					<li><?php esc_html_e( 'Someone who can change both the database and the files: they control the site.', 'scrapelock' ); ?></li>
					<li><?php esc_html_e( 'What it does not freeze: content and orders made by staff who keep their work, comments and customers. With a lock of chosen parts, everything you did not tick.', 'scrapelock' ); ?></li>
					<li><?php esc_html_e( 'Anyone who has your authenticator app (or a recovery code, or an emailed code if you turned that on) and an administrator password: to the lock, that is you.', 'scrapelock' ); ?></li>
				</ul>
			</details>
		</div>
		<?php
	}

	/**
	 * A warning on every wp-admin page for administrators while a check fails that keeps the site locked (or that
	 * opens it): the Lockdown data or the guard file were changed. On the Lockdown tab the checks show it already.
	 *
	 * @return string HTML ('' when everything is in order).
	 */
	public static function tamper_notice() {
		$errors = array();
		foreach ( self::checks() as $row ) {
			if ( 'error' === $row[0] && __( 'SCRAPELOCK_UNLOCK', 'scrapelock' ) !== $row[1] ) {
				$errors[] = $row[1];
			}
		}
		if ( ! $errors ) {
			return '';
		}
		return '<div class="notice notice-error"><p><strong>' . esc_html__( 'ScrapeLock Lockdown: something was changed outside WordPress.', 'scrapelock' ) . '</strong> '
			/* translators: %s: what failed (Lockdown data, Guard file) */
			. esc_html( sprintf( __( 'Failed checks: %s.', 'scrapelock' ), implode( ', ', $errors ) ) . ' ' . ( PNCP_Lockdown::is_locked() ? __( 'The site stays locked.', 'scrapelock' ) : __( 'Check the Lockdown page before you lock the site again.', 'scrapelock' ) ) )
			. ' <a href="' . esc_url( PNCP_Lockdown::page_url() ) . '">' . esc_html__( 'Protection checks', 'scrapelock' ) . '</a></p></div>';
	}
}
