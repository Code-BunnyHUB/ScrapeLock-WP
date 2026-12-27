<?php
/**
 * 3.15.0: the code of the reader's mark. Instead of the user name, a page shows the site's name and a code such as
 * 7KQ2-M9XA-04TB: no name, email or number that says anything to anyone else. With the keys of this site the code
 * gives back the account and the quarter of an hour the page was opened (Log → "Find whose screenshot this is", or
 * wp scrapelock mark), also with up to two letters that cannot be read. Nothing is stored for it.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes and reads the codes.
 */
final class PNCP_Mark_Code {

	/**
	 * 32 letters and digits without I, L, O and U, which are misread (Crockford's base 32).
	 */
	const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/**
	 * The nonce action of the "Find whose screenshot this is" form.
	 */
	const ACTION = 'pncp_mark_find';

	/**
	 * The code of an account at a time: 60 bits (the user ID in 30, the quarter of an hour since PNCP_Trace::EPOCH in
	 * 20, ten zeros to check it by) mixed with the site's keys, so that it says nothing without them, looks different
	 * every quarter of an hour, and cannot be made up for another account.
	 *
	 * @param int      $user_id User.
	 * @param int|null $time    Unix time (null = now).
	 * @return string '' for an ID that does not fit (over 1,073,741,823), and on 32-bit PHP.
	 */
	public static function make( $user_id, $time = null ) {
		$user_id = (int) $user_id;
		$quarter = intdiv( max( 0, ( null === $time ? time() : (int) $time ) - PNCP_Trace::EPOCH ), 15 * MINUTE_IN_SECONDS );
		if ( PHP_INT_SIZE < 8 || $user_id < 1 || $user_id > 0x3FFFFFFF ) {
			return '';
		}
		$bits = ( $user_id << 30 ) | ( ( $quarter & 0xFFFFF ) << 10 );
		$bits = self::mix( $bits >> 30, $bits & 0x3FFFFFFF, array( 0, 1, 2, 3, 4, 5 ) );
		$code = '';
		for ( $i = 55; $i >= 0; $i -= 5 ) {
			$code .= self::ALPHABET[ ( $bits >> $i ) & 31 ];
		}
		return implode( '-', str_split( $code, 4 ) );
	}

	/**
	 * The accounts a code can belong to. A "?" stands for a letter that cannot be read (two at most: every letter is
	 * tried, and only codes that check out and name a possible time are kept).
	 *
	 * @param string $code Code as typed: any case, with or without dashes; O, I and L are read as 0 and 1.
	 * @return array<int, array{code:string, user_id:int, time:int}>|null Null when it is not twelve letters.
	 */
	public static function read( $code ) {
		$code = strtr( strtoupper( (string) preg_replace( '/[\s\-\x{2010}-\x{2015}]+/u', '', (string) $code ) ), 'OIL', '011' );
		if ( PHP_INT_SIZE < 8 || 1 !== preg_match( '/^[' . self::ALPHABET . '?]{12}$/D', $code ) || substr_count( $code, '?' ) > 2 ) {
			return null;
		}
		$tries = array( $code );
		while ( false !== strpos( $tries[0], '?' ) ) {
			$next = array();
			foreach ( $tries as $try ) {
				foreach ( str_split( self::ALPHABET ) as $letter ) {
					$next[] = substr_replace( $try, $letter, (int) strpos( $try, '?' ), 1 );
				}
			}
			$tries = $next;
		}
		$found = array();
		foreach ( $tries as $try ) {
			$bits = 0;
			foreach ( str_split( $try ) as $letter ) {
				$bits = ( $bits << 5 ) | (int) strpos( self::ALPHABET, $letter );
			}
			// The halves swapped and the rounds backwards undo mix().
			$bits = self::mix( $bits & 0x3FFFFFFF, $bits >> 30, array( 5, 4, 3, 2, 1, 0 ) );
			$user = $bits & 0x3FFFFFFF;
			$low  = $bits >> 30;
			$time = PNCP_Trace::EPOCH + ( $low >> 10 ) * 15 * MINUTE_IN_SECONDS;
			if ( 0 === ( $low & 0x3FF ) && $user > 0 && $time <= time() + HOUR_IN_SECONDS ) {
				$found[] = array(
					'code'    => implode( '-', str_split( $try, 4 ) ),
					'user_id' => $user,
					'time'    => $time,
				);
			}
		}
		return $found;
	}

	/**
	 * Mixes two halves of 30 bits with the site's keys (a Feistel network).
	 *
	 * @param int   $left   First half.
	 * @param int   $right  Second half.
	 * @param int[] $rounds Rounds, in order.
	 * @return int 60 bits.
	 */
	private static function mix( $left, $right, $rounds ) {
		$key = wp_salt( 'auth' );
		foreach ( $rounds as $round ) {
			$hash  = (int) hexdec( substr( hash_hmac( 'sha256', 'pncp-mark|' . $round . '|' . $right, $key ), 0, 8 ) ) & 0x3FFFFFFF;
			$next  = $left ^ $hash;
			$left  = $right;
			$right = $next;
		}
		return ( $left << 30 ) | $right;
	}

	/**
	 * What a code shows, as rows to print: the account (or that it was deleted) and when the page was opened.
	 *
	 * @param array<int, array{code:string, user_id:int, time:int}> $found From read().
	 * @return array<int, array{code:string, user_id:int, account:string, url:string, opened:string}>
	 */
	public static function rows( $found ) {
		$rows = array();
		$many = count( $found ) > 1;
		foreach ( $found as $row ) {
			$user = get_userdata( $row['user_id'] );
			if ( ! $user && $many ) {
				continue; // One of several guesses, for an account that does not exist.
			}
			$rows[] = array(
				'code'    => $row['code'],
				'user_id' => $row['user_id'],
				/* translators: %d: user ID */
				'account' => $user ? $user->user_login : sprintf( __( 'Account #%d (deleted since)', 'scrapelock' ), $row['user_id'] ),
				'url'     => $user ? admin_url( 'user-edit.php?user_id=' . (int) $user->ID ) : '',
				'opened'  => wp_date( 'Y-m-d H:i', $row['time'] ) . ' – ' . wp_date( 'H:i', $row['time'] + 15 * MINUTE_IN_SECONDS ),
			);
		}
		return $rows;
	}

	/**
	 * Why a code gave nothing.
	 *
	 * @param array<int, mixed>|null $found From read().
	 * @return string
	 */
	public static function problem( $found ) {
		return null === $found
			? __( 'A code has 12 letters and digits, e.g. 7KQ2-M9XA-04TB. Put a ? for one or two you cannot read.', 'scrapelock' )
			: __( 'Not a code of this site: check each letter. Or the keys in wp-config.php changed since.', 'scrapelock' );
	}

	/**
	 * The "Find whose screenshot this is" card on the Log tab (administrators). Nothing is stored.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = PNCP_Options::get();
		$posted = isset( $_POST['pncp_mark_code'], $_POST['_pncp_mark'] ) && is_string( $_POST['pncp_mark_code'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_pncp_mark'] ) ), self::ACTION );
		$code   = $posted ? mb_substr( sanitize_text_field( wp_unslash( $_POST['pncp_mark_code'] ) ), 0, 40 ) : '';
		$found  = $posted ? self::read( $code ) : array();
		$rows   = $found ? self::rows( $found ) : array();
		?>
		<details class="pncp-card pncp-trace" id="pncp-mark-find"<?php echo $posted ? ' open' : ''; ?>>
			<summary><h2 class="pncp-tester__title"><?php esc_html_e( 'Find whose screenshot this is', 'scrapelock' ); ?></h2></summary>
			<?php echo PNCP_Admin_Fields::para( __( 'Type the code seen on a screenshot or photo to see which account opened the page, and when.', 'scrapelock' ), __( 'The code is the one “Show who is reading over protected pages” prints over the page when it is set to show a code. Capital or small letters, with or without dashes. Put a ? for one or two letters you cannot read. The time is when the page was opened, to a quarter of an hour. It shows whose account opened the page, not who held the phone or the keyboard.', 'scrapelock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PNCP_Admin_Fields. ?>
			<?php if ( empty( $s['user_mark'] ) || 'code' !== $s['user_mark_show'] ) : ?>
				<p class="description"><?php esc_html_e( 'The code is off now. Turn it on under On the page → Members and readers.', 'scrapelock' ); ?></p>
			<?php endif; ?>
			<form method="post" action="#pncp-mark-find" data-pncp-nodirty>
				<?php wp_nonce_field( self::ACTION, '_pncp_mark' ); ?>
				<p><label for="pncp-mark-code"><?php esc_html_e( 'Code on the screenshot', 'scrapelock' ); ?></label>
				<input type="text" id="pncp-mark-code" name="pncp_mark_code" class="regular-text code" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX-XXXX" value="<?php echo esc_attr( $code ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Find', 'scrapelock' ); ?></button></p>
			</form>
			<?php if ( $posted && ! $rows ) : ?>
				<p role="status"><strong><?php echo esc_html( self::problem( $found ) ); ?></strong></p>
			<?php elseif ( $rows ) : ?>
				<table class="widefat striped">
					<thead><tr><th scope="col"><?php esc_html_e( 'Account', 'scrapelock' ); ?></th><th scope="col"><?php esc_html_e( 'Page opened', 'scrapelock' ); ?></th><th scope="col"><?php esc_html_e( 'Code', 'scrapelock' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td>
									<?php
									if ( '' !== $row['url'] ) {
										echo '<a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['account'] ) . '</a> (#' . (int) $row['user_id'] . ')';
									} else {
										echo esc_html( $row['account'] );
									}
									?>
								</td>
								<td><?php echo esc_html( $row['opened'] ); ?></td>
								<td><code><?php echo esc_html( $row['code'] ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</details>
		<?php
	}
}
