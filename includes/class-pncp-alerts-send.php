<?php
/**
 * 3.14.0: delivery of the alerts (PNCP_Alerts): email (wp_mail), Telegram (Bot API sendMessage), Slack (incoming
 * webhook) and a webhook of the owner's own (JSON, optionally signed with HMAC-SHA256).
 *
 * Only ever called from a scheduled event, WP-CLI or wp-admin (PNCP_Alerts::process(), the test button), with a
 * short timeout. The result of the last delivery of each channel is kept for the screen and WP-CLI, without the
 * token or address: an error text that contains a secret has it replaced by "***".
 *
 * The remote endpoints and their answers, as documented by each service, are in one place: endpoint(), payload()
 * and check().
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends one message to one channel.
 */
final class PNCP_Alerts_Send {

	/**
	 * Seconds to wait for a service.
	 */
	const TIMEOUT = 5;

	/**
	 * Telegram Bot API (https://core.telegram.org/bots/api#sendmessage).
	 */
	const TELEGRAM_API = 'https://api.telegram.org/bot';

	/**
	 * The hosts of Slack's incoming webhooks (https://api.slack.com/messaging/webhooks).
	 */
	const SLACK_HOSTS = array( 'hooks.slack.com' );

	/**
	 * Headers of a signed webhook.
	 */
	const SIG_HEADER  = 'X-ScrapeLock-Signature';
	const TIME_HEADER = 'X-ScrapeLock-Timestamp';

	/**
	 * The name of a channel, for people.
	 *
	 * @param string $ch Channel.
	 * @return string
	 */
	public static function label( $ch ) {
		$labels = array(
			'email'    => __( 'Email', 'scrapelock' ),
			'telegram' => 'Telegram',
			'slack'    => 'Slack',
			'webhook'  => __( 'Webhook', 'scrapelock' ),
		);
		return isset( $labels[ $ch ] ) ? $labels[ $ch ] : (string) $ch;
	}

	/**
	 * Is this a Telegram bot token ("123456:ABC-…")?
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public static function valid_token( $token ) {
		return (bool) preg_match( '/^\d{3,20}:[A-Za-z0-9_-]{20,80}$/', (string) $token );
	}

	/**
	 * Is this a Slack incoming webhook address (https://hooks.slack.com/…)?
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function valid_slack( $url ) {
		$parts = wp_parse_url( (string) $url );
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'], $parts['path'] ) && 'https' === $parts['scheme'] && in_array( strtolower( $parts['host'] ), (array) apply_filters( 'pncp_alerts_slack_hosts', self::SLACK_HOSTS ), true ) && strlen( $parts['path'] ) > 10;
	}

	/**
	 * Is this a usable webhook address (https, a public host)?
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function valid_webhook( $url ) {
		$url   = (string) $url;
		$parts = wp_parse_url( $url );
		// The address itself is checked again when sending (wp_safe_remote_post(): no local or private address).
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && 'https' === $parts['scheme'] && ! isset( $parts['user'] ) && strlen( $url ) <= 500 && 'localhost' !== strtolower( $parts['host'] );
	}

	/**
	 * A secret as the screen shows it: its last four characters, or for an address its host and the last four.
	 *
	 * @param string $secret Secret.
	 * @return string '' when there is none.
	 */
	public static function mask( $secret ) {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return '';
		}
		$tail = strlen( $secret ) > 12 ? substr( $secret, -4 ) : '';
		$host = 0 === strpos( $secret, 'http' ) ? wp_parse_url( $secret, PHP_URL_HOST ) : '';
		return ( $host ? 'https://' . $host . '/' : '' ) . '••••' . $tail;
	}

	/**
	 * Sends a message to one channel and records the result.
	 *
	 * @param string                $ch      Channel.
	 * @param array<string, mixed>  $item    Item (g, k, t, l, n, first, last).
	 * @param string                $text    Plain text.
	 * @param array<string, mixed>  $s       Settings.
	 * @param array<string, string> $secrets Secrets.
	 * @return true|WP_Error
	 */
	public static function deliver( $ch, $item, $text, $s, $secrets ) {
		if ( 'email' === $ch ) {
			$result = self::email( $item, $text, $s );
		} else {
			$request = self::request( $ch, $item, $text, $s, $secrets );
			if ( is_wp_error( $request ) ) {
				$result = $request;
			} else {
				$response = wp_safe_remote_post( $request['url'], $request['args'] );
				$result   = self::check( $ch, $response );
			}
		}
		if ( is_wp_error( $result ) ) {
			$result = new WP_Error( $result->get_error_code(), self::scrub( $result->get_error_message(), $secrets ), $result->get_error_data() );
		}
		self::record( $ch, $result );
		return $result;
	}

	/**
	 * The HTTP request of a channel: its address and wp_remote_post() arguments.
	 *
	 * @param string                $ch      Channel.
	 * @param array<string, mixed>  $item    Item.
	 * @param string                $text    Plain text.
	 * @param array<string, mixed>  $s       Settings.
	 * @param array<string, string> $secrets Secrets.
	 * @return array{url:string, args:array<string, mixed>}|WP_Error
	 */
	public static function request( $ch, $item, $text, $s, $secrets ) {
		$headers = array( 'Content-Type' => 'application/json; charset=utf-8' );
		switch ( $ch ) {
			case 'telegram':
				if ( ! self::valid_token( $secrets['telegram_token'] ) || '' === (string) $s['channels']['telegram']['chat_id'] ) {
					return new WP_Error( 'pncp_alerts_setup', __( 'The bot token or chat id is missing or not valid.', 'scrapelock' ) );
				}
				$url  = self::TELEGRAM_API . $secrets['telegram_token'] . '/sendMessage';
				$body = array(
					'chat_id'                  => (string) $s['channels']['telegram']['chat_id'],
					'text'                     => self::cut( $text, 4000 ), // Telegram's limit is 4096 characters.
					'disable_web_page_preview' => true,
				);
				break;
			case 'slack':
				if ( ! self::valid_slack( $secrets['slack_url'] ) ) {
					return new WP_Error( 'pncp_alerts_setup', __( 'The Slack webhook address is missing or not valid.', 'scrapelock' ) );
				}
				$url  = $secrets['slack_url'];
				$body = array( 'text' => self::slack_escape( self::cut( $text, 3000 ) ) );
				break;
			case 'webhook':
				if ( ! self::valid_webhook( $secrets['webhook_url'] ) ) {
					return new WP_Error( 'pncp_alerts_setup', __( 'The webhook address is missing or not valid (it must start with https://).', 'scrapelock' ) );
				}
				$url  = $secrets['webhook_url'];
				$body = self::webhook_payload( $item, $text );
				break;
			default:
				return new WP_Error( 'pncp_alerts_channel', __( 'Unknown channel.', 'scrapelock' ) );
		}
		$json = (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( 'webhook' === $ch && '' !== $secrets['webhook_secret'] ) {
			$time                         = (string) time();
			$headers[ self::TIME_HEADER ] = $time;
			$headers[ self::SIG_HEADER ]  = 'sha256=' . self::signature( $time, $json, $secrets['webhook_secret'] );
		}
		return array(
			'url'  => $url,
			'args' => array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'ScrapeLock/' . PNCP_VERSION . '; ' . home_url( '/' ),
				'headers'     => $headers,
				'body'        => $json,
				'data_format' => 'body',
			),
		);
	}

	/**
	 * The signature of a webhook body: HMAC-SHA256 of "timestamp.body" with the secret, in hex. The receiver
	 * computes the same and compares (and refuses an old timestamp).
	 *
	 * @param string $time   Timestamp header.
	 * @param string $body   Raw body.
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function signature( $time, $body, $secret ) {
		return hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}

	/**
	 * The JSON of the webhook.
	 *
	 * @param array<string, mixed> $item Item.
	 * @param string               $text Plain text.
	 * @return array<string, mixed>
	 */
	public static function webhook_payload( $item, $text ) {
		return array(
			'source'  => 'scrapelock',
			'version' => PNCP_VERSION,
			'site'    => home_url( '/' ),
			'event'   => (string) $item['k'],
			'group'   => (string) $item['g'],
			'title'   => (string) $item['t'],
			'details' => array_values( array_map( 'strval', (array) $item['l'] ) ),
			'count'   => (int) $item['n'],
			'first'   => gmdate( 'c', (int) $item['first'] ),
			'last'    => gmdate( 'c', (int) $item['last'] ),
			'text'    => $text,
		);
	}

	/**
	 * Slack treats &, < and > as markup: escaped as its documentation asks.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function slack_escape( $text ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}

	/**
	 * At most $max characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * What the service answered: true, or an error (its data holds the HTTP code and Telegram's retry_after).
	 *
	 * @param string         $ch       Channel.
	 * @param array|WP_Error $response Response of wp_remote_post().
	 * @return true|WP_Error
	 */
	public static function check( $ch, $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'pncp_alerts_http', $response->get_error_message(), array( 'code' => 0 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 'telegram' === $ch ) {
			$json = json_decode( $body, true );
			if ( 200 === $code && is_array( $json ) && ! empty( $json['ok'] ) ) {
				return true;
			}
			$data = array( 'code' => $code );
			if ( is_array( $json ) && isset( $json['parameters']['retry_after'] ) ) {
				$data['retry_after'] = (int) $json['parameters']['retry_after'];
			}
			$why = is_array( $json ) && isset( $json['description'] ) ? (string) $json['description'] : '';
			/* translators: 1: HTTP status code, 2: the service's explanation */
			return new WP_Error( 'pncp_alerts_refused', sprintf( __( 'HTTP %1$d %2$s', 'scrapelock' ), $code, self::short( $why ) ), $data );
		}
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		$data = array( 'code' => $code );
		$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		if ( $wait > 0 ) {
			$data['retry_after'] = $wait;
		}
		/* translators: 1: HTTP status code, 2: the service's explanation */
		return new WP_Error( 'pncp_alerts_refused', sprintf( __( 'HTTP %1$d %2$s', 'scrapelock' ), $code, self::short( $body ) ), $data );
	}

	/**
	 * A short, plain error text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function short( $text ) {
		return self::cut( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ), 120 );
	}

	/**
	 * Seconds until the next try, or -1 when trying again cannot help (a refused token or address: 4xx except
	 * 408 and 429). Backoff: 1, 2, 4, 8 minutes…, at most an hour; Telegram's or the Retry-After header's wait
	 * when it is longer.
	 *
	 * @param WP_Error $error Error.
	 * @param int      $tries Tries so far.
	 * @return int
	 */
	public static function retry_after( $error, $tries ) {
		$data = $error->get_error_data();
		$code = is_array( $data ) && isset( $data['code'] ) ? (int) $data['code'] : 0;
		if ( 'pncp_alerts_setup' === $error->get_error_code() || ( $code >= 400 && $code < 500 && ! in_array( $code, array( 408, 429 ), true ) ) ) {
			return -1;
		}
		$wait = min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * (int) pow( 2, max( 0, $tries - 1 ) ) );
		if ( is_array( $data ) && ! empty( $data['retry_after'] ) ) {
			$wait = max( $wait, min( HOUR_IN_SECONDS, (int) $data['retry_after'] ) );
		}
		return $wait;
	}

	/**
	 * Email: wp_mail() to the addresses given (or the administration address).
	 *
	 * @param array<string, mixed> $item Item.
	 * @param string               $text Plain text.
	 * @param array<string, mixed> $s    Settings.
	 * @return true|WP_Error
	 */
	private static function email( $item, $text, $s ) {
		$to = PNCP_Alerts::email_recipients( $s );
		if ( '' === $to ) {
			return new WP_Error( 'pncp_alerts_setup', __( 'No valid email address.', 'scrapelock' ) );
		}
		$failed = null;
		$catch  = static function ( $error ) use ( &$failed ) {
			$failed = $error;
		};
		add_action( 'wp_mail_failed', $catch );
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$ok   = wp_mail( array_map( 'trim', explode( ',', $to ) ), '[' . $site . '] ScrapeLock: ' . (string) $item['t'], $text );
		remove_action( 'wp_mail_failed', $catch );
		if ( $ok ) {
			return true;
		}
		return new WP_Error( 'pncp_alerts_mail', $failed instanceof WP_Error ? $failed->get_error_message() : __( 'wp_mail() could not send the email.', 'scrapelock' ) );
	}

	/**
	 * An error text without any secret in it.
	 *
	 * @param string                $text    Text.
	 * @param array<string, string> $secrets Secrets.
	 * @return string
	 */
	public static function scrub( $text, $secrets ) {
		foreach ( $secrets as $secret ) {
			if ( strlen( (string) $secret ) >= 6 ) {
				$text = str_replace( (string) $secret, '***', $text );
			}
		}
		return (string) preg_replace( '#bot\d{3,20}:[A-Za-z0-9_-]+#', 'bot***', $text );
	}

	/**
	 * Records the result of a delivery, and counts it toward the channel's hourly limit.
	 *
	 * @param string        $ch     Channel.
	 * @param true|WP_Error $result Result.
	 */
	private static function record( $ch, $result ) {
		$status = self::status();
		$now    = time();
		$row    = isset( $status[ $ch ] ) ? $status[ $ch ] : array();
		$sent   = array();
		foreach ( isset( $row['sent'] ) ? (array) $row['sent'] : array() as $at ) {
			if ( (int) $at > $now - HOUR_IN_SECONDS ) {
				$sent[] = (int) $at;
			}
		}
		$sent[]        = $now;
		$row           = array(
			'at'      => $now,
			'ok'      => true === $result ? 1 : 0,
			'error'   => is_wp_error( $result ) ? self::cut( $result->get_error_message(), 300 ) : '',
			'last_ok' => true === $result ? $now : ( isset( $row['last_ok'] ) ? (int) $row['last_ok'] : 0 ),
			'sent'    => $sent,
		);
		$status[ $ch ] = $row;
		if ( false === get_option( PNCP_Alerts::STATUS, false ) ) {
			add_option( PNCP_Alerts::STATUS, $status, '', false );
		} else {
			update_option( PNCP_Alerts::STATUS, $status, false );
		}
	}

	/**
	 * Last delivery per channel.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function status() {
		wp_cache_delete( PNCP_Alerts::STATUS, 'options' );
		$status = get_option( PNCP_Alerts::STATUS, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * May the channel send another message this hour?
	 *
	 * @param string $ch  Channel.
	 * @param int    $max Messages per hour.
	 * @return bool
	 */
	public static function allowed( $ch, $max ) {
		$status = self::status();
		$count  = 0;
		foreach ( isset( $status[ $ch ]['sent'] ) ? (array) $status[ $ch ]['sent'] : array() as $at ) {
			if ( (int) $at > time() - HOUR_IN_SECONDS ) {
				++$count;
			}
		}
		return $count < max( 1, (int) $max );
	}
}
