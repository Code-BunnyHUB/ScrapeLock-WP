<?php
/**
 * 3.14.0 Lockdown: an unlock code by email, as a fallback for the authenticator app (off by default).
 *
 * The owner sets up to three addresses while the site is unlocked, with a code from the app. They are signed with
 * the lock's state, so they cannot be changed in the database or while the site is locked. While locked, a
 * signed-in administrator can ask for a code on the unlock screen: 10 digits, sent to those addresses only, valid
 * for 10 minutes, for that account only, once. At most one email every 5 minutes and 5 a day; 5 wrong tries end
 * the code. The code is typed in the unlock field and checked like the others (the limits on wrong codes, one
 * check at a time). Only a keyed hash of it is stored, signed, so a code cannot be planted in the database.
 *
 * It is weaker than the app alone: whoever has an administrator's password and the mailbox can unlock.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The emailed unlock code.
 */
final class PNCP_Lockdown_Mailcode {

	const OPTION    = 'pncp_lockdown_mailcode';
	const TTL       = 600;  // Seconds a code is valid.
	const GAP       = 300;  // Seconds between two emails at least.
	const PER_DAY   = 5;    // Emails a day at most.
	const TRIES     = 5;    // Wrong tries before the code ends.
	const MAX_MAILS = 3;    // Addresses at most.

	/**
	 * The addresses signed in the lock's state.
	 *
	 * @return string[]
	 */
	public static function addresses() {
		$list = PNCP_Lockdown::state()['mailcode'];
		return is_array( $list ) ? array_values( array_filter( array_map( 'strval', $list ), 'is_email' ) ) : array();
	}

	/**
	 * Is the emailed code turned on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return array() !== self::addresses() && '' === PNCP_Lockdown::tampered();
	}

	/**
	 * Addresses as typed: at most MAX_MAILS valid ones, or null when one is not valid.
	 *
	 * @param string $text One per line or separated by commas.
	 * @return string[]|null
	 */
	public static function parse( $text ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) as $item ) {
			$mail = sanitize_email( $item );
			if ( '' === $mail || ! is_email( $mail ) ) {
				return null;
			}
			$out[] = strtolower( $mail );
		}
		$out = array_values( array_unique( $out ) );
		return count( $out ) > self::MAX_MAILS ? null : $out;
	}

	/**
	 * An address with most of it hidden (j•••@example.com).
	 *
	 * @param string $mail Address.
	 * @return string
	 */
	public static function mask( $mail ) {
		$parts = explode( '@', (string) $mail, 2 );
		return 2 === count( $parts ) ? substr( $parts[0], 0, 1 ) . '•••@' . $parts[1] : '•••';
	}

	/**
	 * Does a typed code look like an emailed one (10 digits; app codes have 6, recovery codes 8 characters)?
	 *
	 * @param string $code Typed.
	 * @return bool
	 */
	public static function shape( $code ) {
		$digits = (string) preg_replace( '/[\s-]/', '', (string) $code );
		return 10 === strlen( $digits ) && ctype_digit( $digits );
	}

	/**
	 * The keyed hash of a code for an account (keys from wp-config.php).
	 *
	 * @param string $code    Code (digits).
	 * @param int    $user_id Account.
	 * @return string
	 */
	private static function hash( $code, $user_id ) {
		return hash_hmac( 'sha256', $code . '|' . (int) $user_id, PNCP_Seal::key_material() . '|pncp_lockdown_mailcode' );
	}

	/**
	 * The stored record, if its signature matches.
	 *
	 * @return array<string, mixed>
	 */
	private static function record() {
		$stored = get_site_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['sig'] ) ) {
			return array();
		}
		$sig = (string) $stored['sig'];
		unset( $stored['sig'] );
		return PNCP_Seal::valid( $stored, $sig ) ? $stored : array();
	}

	/**
	 * Saves the record, signed (not autoloaded).
	 *
	 * @param array<string, mixed> $record Record.
	 * @return bool
	 */
	private static function save( $record ) {
		$record['sig'] = PNCP_Seal::sign( $record );
		return is_multisite() ? update_site_option( self::OPTION, $record ) : update_option( self::OPTION, $record, false );
	}

	/**
	 * Sends a new code (handle(), op mailcode, while locked, for a signed-in administrator).
	 *
	 * @param int $user_id Account that asked.
	 * @return string Message code: mailsent, mailwait, mailfail or error.
	 */
	public static function send( $user_id ) {
		$to = self::addresses();
		if ( ! $to || ! PNCP_Lockdown::is_owner( $user_id ) ) {
			return 'error';
		}
		$code = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$code .= (string) random_int( 0, 9 );
		}
		// 3.14.3: one request at a time, as the codes are checked: several sent together no longer pass the limits.
		$result = PNCP_Lockdown::exclusive(
			static function () use ( $code, $user_id ) {
				return self::keep( $code, $user_id );
			}
		);
		if ( '' !== $result ) {
			return null === $result ? 'busy' : (string) $result;
		}
		$user  = get_userdata( (int) $user_id );
		$login = $user ? $user->user_login : '';
		$site  = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		/* translators: 1: user name, 2: the code, 3: minutes */
		$text = sprintf( __( 'The account %1$s asked for a code to unlock the site (ScrapeLock Lockdown). The code is: %2$s. It works once, for that account only, for %3$d minutes. Type it in the unlock field.', 'scrapelock' ), $login, substr( $code, 0, 5 ) . ' ' . substr( $code, 5 ), (int) ( self::TTL / MINUTE_IN_SECONDS ) )
			. "\n\n" . __( 'If it was not you, do not use it: someone knows that account\'s password. Sign in, sign out all other sessions on the Lockdown page and change the password.', 'scrapelock' )
			/* translators: %s: IP address */
			. "\n\n" . sprintf( __( 'Asked from the IP address %s.', 'scrapelock' ), PNCP_Ip::client_ip() );
		$sent = wp_mail( $to, $site . ': ' . __( 'Code to unlock the site', 'scrapelock' ), $text );
		PNCP_Lockdown::record( 'mailcode', implode( ', ', array_map( array( __CLASS__, 'mask' ), $to ) ) );
		return $sent ? 'mailsent' : 'mailfail';
	}

	/**
	 * Keeps a new code, within the limits (inside the lock of the code checks).
	 *
	 * @param string $code    The code.
	 * @param int    $user_id Account that asked.
	 * @return string '' when kept, else a message code: mailwait or savefail.
	 */
	private static function keep( $code, $user_id ) {
		$now = time();
		// The row as another request stored it a moment ago, not the copy read earlier in this one.
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':' . self::OPTION, 'site-options' );
		} else {
			wp_cache_delete( self::OPTION, 'options' );
		}
		$record = self::record();
		$sends  = isset( $record['sends'] ) && is_array( $record['sends'] ) ? array_map( 'intval', $record['sends'] ) : array();
		$sends  = array_values(
			array_filter(
				$sends,
				static function ( $t ) use ( $now ) {
					return $t > $now - DAY_IN_SECONDS && $t <= $now;
				}
			)
		);
		if ( ( $sends && max( $sends ) > $now - self::GAP ) || count( $sends ) >= self::PER_DAY ) {
			return 'mailwait';
		}
		$sends[] = $now;
		$saved   = self::save(
			array(
				'h'     => self::hash( $code, $user_id ),
				'u'     => (int) $user_id,
				'exp'   => $now + self::TTL,
				'tries' => 0,
				'sends' => $sends,
			)
		);
		if ( ! $saved ) {
			return 'savefail';
		}
		return '';
	}

	/**
	 * Checks an emailed code (inside PNCP_Lockdown's code check, one request at a time). A correct one is used up.
	 *
	 * @param string $code    Typed.
	 * @param int    $user_id Account.
	 * @return string 'mail' (correct), 'savefail' (correct, but could not be used up) or '' (wrong).
	 */
	public static function check( $code, $user_id ) {
		$record = self::record();
		if ( ! self::enabled() || ! isset( $record['h'], $record['u'], $record['exp'], $record['tries'] ) || '' === (string) $record['h'] ) {
			return '';
		}
		if ( (int) $record['exp'] < time() || (int) $record['tries'] >= self::TRIES || (int) $record['u'] !== (int) $user_id ) {
			return '';
		}
		$digits = (string) preg_replace( '/[\s-]/', '', (string) $code );
		if ( hash_equals( (string) $record['h'], self::hash( $digits, $user_id ) ) ) {
			$record['h']   = '';
			$record['exp'] = 0;
			return self::save( $record ) ? 'mail' : 'savefail'; // Not used up: not accepted.
		}
		++$record['tries'];
		self::save( $record );
		return '';
	}
}
