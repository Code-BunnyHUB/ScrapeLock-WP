<?php
/**
 * 3.14.0: the report (PNCP_Report_Data) as HTML for email clients (Gmail, Outlook, Apple Mail): one column of
 * tables, every style inline, system fonts, bars made of table cells (no SVG, no image, no font and no style
 * sheet from elsewhere; the only image is the optional logo, embedded in the email or as a data: address), and the
 * same report as plain text. Every value is escaped here.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report HTML.
 */
final class PNCP_Report_Html {

	/**
	 * Colours.
	 */
	const INK   = '#1d2327';
	const MUTED = '#646970';
	const LINE  = '#dcdcde';
	const PAPER = '#f6f7f7';
	const BLUE  = '#2271b1';
	const RED   = '#d63638';
	const GREEN = '#008a20';
	const AMBER = '#996800';
	const FONT  = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

	/**
	 * The report's title: the white-label one, else "Security report".
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	public static function title( $s ) {
		return '' !== (string) $s['title'] ? (string) $s['title'] : __( 'Security report', 'scrapelock' );
	}

	/**
	 * A number, localised.
	 *
	 * @param int|float $n Number.
	 * @return string
	 */
	private static function num( $n ) {
		return number_format_i18n( (float) $n );
	}

	/**
	 * A date, localised, in the site's time zone.
	 *
	 * @param int  $ts   Unix time.
	 * @param bool $time With the time.
	 * @return string
	 */
	private static function date( $ts, $time = false ) {
		$format = (string) get_option( 'date_format' ) . ( $time ? ' ' . (string) get_option( 'time_format' ) : '' );
		return (string) wp_date( $format, (int) $ts );
	}

	/**
	 * The email: a whole HTML document.
	 *
	 * @param array<string, mixed> $d    Report.
	 * @param array<string, mixed> $s    Settings.
	 * @param string               $logo Logo address (cid: or data:), '' = none.
	 * @return string
	 */
	public static function render( $d, $s, $logo = '' ) {
		return self::document( $d, $s, $logo, false );
	}

	/**
	 * A whole HTML document: the email, "wp scrapelock report html" and, with $printable, the printable page.
	 *
	 * @param array<string, mixed> $d     Report.
	 * @param array<string, mixed> $s     Settings.
	 * @param string               $logo  Logo address, '' = none.
	 * @param bool                 $printable The printable page: a "Print / Save as PDF" button and print styles.
	 * @return string
	 */
	public static function document( $d, $s, $logo = '', $printable = false ) {
		$lang = str_replace( '_', '-', determine_locale() );
		$head = '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . esc_html( self::title( $s ) . ' – ' . wp_specialchars_decode( (string) $d['site']['name'], ENT_QUOTES ) ) . '</title>';
		$bar  = '';
		if ( $printable ) {
			$head .= '<style>@page{margin:14mm}@media print{.pncp-report-toolbar{display:none!important}body{background:#fff!important}.pncp-report-sheet{border:0!important}}</style>';
			$bar   = '<div class="pncp-report-toolbar" style="max-width:680px;margin:0 auto;padding:12px 0;text-align:right;font-family:' . esc_attr( self::FONT ) . '"><button type="button" onclick="window.print()" style="font:inherit;font-size:14px;padding:6px 14px;border:1px solid ' . self::BLUE . ';background:' . self::BLUE . ';color:#fff;border-radius:3px;cursor:pointer">' . esc_html__( 'Print / Save as PDF', 'scrapelock' ) . '</button></div>';
		}
		return '<!DOCTYPE html><html lang="' . esc_attr( $lang ) . '"><head>' . $head . '</head><body style="margin:0;padding:0;background:' . self::PAPER . ';">' . $bar . self::fragment( $d, $s, $logo ) . '</body></html>';
	}

	/**
	 * The report itself (a table 680 px wide at most), also shown on the Report tab.
	 *
	 * @param array<string, mixed> $d    Report.
	 * @param array<string, mixed> $s    Settings.
	 * @param string               $logo Logo address, '' = none.
	 * @return string
	 */
	public static function fragment( $d, $s, $logo = '' ) {
		$o  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::PAPER . ';border-collapse:collapse;"><tr><td align="center" style="padding:16px 8px;">';
		$o .= '<table role="presentation" class="pncp-report-sheet" width="680" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:680px;background:#ffffff;border:1px solid ' . self::LINE . ';border-collapse:collapse;font-family:' . esc_attr( self::FONT ) . ';color:' . self::INK . ';font-size:14px;line-height:1.5;">';
		$o .= self::header( $d, $s, $logo );
		$o .= self::kpis( $d );
		$o .= self::section_blocked( $d );
		$o .= self::section_attacks( $d );
		$o .= self::section_ai_bots( $d );
		$o .= self::section_referrals( $d );
		$o .= self::section_pages( $d );
		$o .= self::section_security( $d );
		$o .= self::section_recommendations( $d );
		$o .= self::footer( $d, $s );
		$o .= '</table></td></tr></table>';
		return $o;
	}

	/* ---------- Pieces ---------- */

	/**
	 * A row of the sheet with padding.
	 *
	 * @param string $html  Content (escaped).
	 * @param string $style More styles.
	 * @return string
	 */
	private static function row( $html, $style = '' ) {
		return '<tr><td style="padding:0 24px 16px 24px;' . $style . '">' . $html . '</td></tr>';
	}

	/**
	 * A section heading.
	 *
	 * @param string $text Title.
	 * @return string
	 */
	private static function heading( $text ) {
		return '<tr><td style="padding:20px 24px 8px 24px;border-top:1px solid ' . self::LINE . ';"><h2 style="margin:0;font-size:17px;line-height:1.3;color:' . self::INK . ';font-weight:600;">' . esc_html( $text ) . '</h2></td></tr>';
	}

	/**
	 * A muted note.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function note( $text ) {
		return '<p style="margin:0 0 8px 0;color:' . self::MUTED . ';font-size:13px;">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function para( $text ) {
		return '<p style="margin:0 0 8px 0;">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A bar: a table whose first cell is as wide as the share.
	 *
	 * @param int|float $value Value.
	 * @param int|float $max   Largest value of the list.
	 * @param string    $color Colour.
	 * @return string
	 */
	private static function bar( $value, $max, $color ) {
		$pct = $max > 0 ? (int) round( 100 * $value / $max ) : 0;
		$pct = $value > 0 ? max( 1, min( 100, $pct ) ) : 0;
		$o   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr>';
		if ( $pct > 0 ) {
			$o .= '<td width="' . $pct . '%" bgcolor="' . $color . '" style="width:' . $pct . '%;background:' . $color . ';height:10px;font-size:1px;line-height:1px;">&nbsp;</td>';
		}
		if ( $pct < 100 ) {
			$o .= '<td bgcolor="' . self::PAPER . '" style="background:' . self::PAPER . ';height:10px;font-size:1px;line-height:1px;">&nbsp;</td>';
		}
		return $o . '</tr></table>';
	}

	/**
	 * A list with bars: label, bar, number (and an optional note under the label).
	 *
	 * @param array<int, array{label:string, hits:int, note?:string}> $rows  Rows.
	 * @param string                                                  $color Bar colour.
	 * @param string                                                  $head  Heading of the label column.
	 * @param string                                                  $count Heading of the number column.
	 * @return string
	 */
	private static function bars( $rows, $color, $head, $count ) {
		if ( ! $rows ) {
			return '';
		}
		$max = 0;
		foreach ( $rows as $row ) {
			$max = max( $max, (int) $row['hits'] );
		}
		$th = 'text-align:left;font-size:12px;color:' . self::MUTED . ';font-weight:600;padding:4px 0;border-bottom:1px solid ' . self::LINE . ';';
		$o  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 8px 0;">';
		$o .= '<tr><th style="' . $th . '">' . esc_html( $head ) . '</th><th width="30%" style="' . $th . 'width:30%;">&nbsp;</th><th width="70" style="' . $th . 'text-align:right;width:70px;">' . esc_html( $count ) . '</th></tr>';
		foreach ( $rows as $row ) {
			$label = '<span style="word-break:break-word;">' . esc_html( (string) $row['label'] ) . '</span>';
			if ( ! empty( $row['note'] ) ) {
				$label .= '<br><span style="font-size:12px;color:' . self::MUTED . ';">' . esc_html( (string) $row['note'] ) . '</span>';
			}
			$o .= '<tr><td style="padding:5px 8px 5px 0;border-bottom:1px solid ' . self::PAPER . ';vertical-align:middle;">' . $label . '</td>';
			$o .= '<td style="padding:5px 8px;border-bottom:1px solid ' . self::PAPER . ';vertical-align:middle;">' . self::bar( (int) $row['hits'], $max, $color ) . '</td>';
			$o .= '<td style="padding:5px 0;border-bottom:1px solid ' . self::PAPER . ';text-align:right;white-space:nowrap;vertical-align:middle;">' . esc_html( self::num( (int) $row['hits'] ) ) . '</td></tr>';
		}
		return $o . '</table>';
	}

	/**
	 * Per day: one bar per day (the dates in the site's format, without the year).
	 *
	 * @param array<string, int> $per_day Y-m-d => count.
	 * @param string             $color   Colour.
	 * @param string             $count   Heading of the number column.
	 * @return string
	 */
	private static function days( $per_day, $color, $count ) {
		$rows = array();
		foreach ( $per_day as $day => $n ) {
			$ts     = strtotime( $day . ' 12:00:00 UTC' );
			$rows[] = array(
				'label' => false === $ts ? (string) $day : (string) wp_date( 'D j M', $ts, new DateTimeZone( 'UTC' ) ),
				'hits'  => (int) $n,
			);
		}
		return self::bars( $rows, $color, __( 'Day', 'scrapelock' ), $count );
	}

	/**
	 * Header: logo, title, site, period.
	 *
	 * @param array<string, mixed> $d    Report.
	 * @param array<string, mixed> $s    Settings.
	 * @param string               $logo Logo address.
	 * @return string
	 */
	private static function header( $d, $s, $logo ) {
		$o = '<tr><td style="padding:24px 24px 8px 24px;">';
		if ( '' !== $logo ) {
			// esc_url() would drop data: and cid: addresses; both are built by PNCP_Report from a local file.
			$o .= '<img src="' . esc_attr( $logo ) . '" alt="" style="display:block;max-width:200px;max-height:60px;height:auto;border:0;margin:0 0 12px 0;">';
		}
		$o .= '<h1 style="margin:0 0 4px 0;font-size:22px;line-height:1.25;color:' . self::INK . ';font-weight:700;">' . esc_html( self::title( $s ) ) . '</h1>';
		$o .= '<p style="margin:0;color:' . self::MUTED . ';">' . esc_html(
			sprintf(
				/* translators: 1: site name, 2: first day, 3: last day */
				__( '%1$s · %2$s – %3$s', 'scrapelock' ),
				wp_specialchars_decode( (string) $d['site']['name'], ENT_QUOTES ),
				self::date( (int) $d['first_day'] ),
				self::date( (int) $d['to'] )
			)
		) . '<br><a href="' . esc_url( (string) $d['site']['url'] ) . '" style="color:' . self::BLUE . ';">' . esc_html( untrailingslashit( preg_replace( '#^https?://#', '', (string) $d['site']['url'] ) ) ) . '</a></p>';
		$o .= '</td></tr>';
		$o .= self::status_row( $d );
		return $o;
	}

	/**
	 * Protection and Lockdown, in one line of badges.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function status_row( $d ) {
		$st = isset( $d['status'] ) ? (array) $d['status'] : array();
		if ( empty( $st['enabled'] ) ) {
			$prot = array( __( 'Protection off', 'scrapelock' ), self::RED );
		} elseif ( ! empty( $st['emergency'] ) ) {
			$prot = array( __( 'Emergency Mode', 'scrapelock' ), self::AMBER );
		} elseif ( ! empty( $st['monitor'] ) ) {
			$prot = array( __( 'Monitor only: nothing is blocked', 'scrapelock' ), self::AMBER );
		} else {
			$prot = array( __( 'Protection on', 'scrapelock' ), self::GREEN );
		}
		$ld = isset( $d['lockdown'] ) ? (array) $d['lockdown'] : array();
		if ( ! empty( $ld['locked'] ) ) {
			$lock = array( __( 'Lockdown: locked', 'scrapelock' ), self::GREEN );
		} elseif ( ! empty( $ld['unlocked_until'] ) ) {
			/* translators: %s: date and time */
			$lock = array( sprintf( __( 'Lockdown: open until %s', 'scrapelock' ), self::date( (int) $ld['unlocked_until'], true ) ), self::AMBER );
		} elseif ( ! empty( $ld['configured'] ) ) {
			$lock = array( __( 'Lockdown: unlocked', 'scrapelock' ), self::AMBER );
		} else {
			$lock = array( __( 'Lockdown: not set up', 'scrapelock' ), self::MUTED );
		}
		$badge = static function ( $b ) {
			return '<span style="display:inline-block;margin:0 6px 6px 0;padding:2px 10px;border:1px solid ' . $b[1] . ';color:' . $b[1] . ';border-radius:12px;font-size:12px;font-weight:600;">' . esc_html( $b[0] ) . '</span>';
		};
		return self::row( $badge( $prot ) . $badge( $lock ) );
	}

	/**
	 * The four key figures.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function kpis( $d ) {
		$tiles = array(
			array( isset( $d['blocked']['total'] ) ? $d['blocked']['total'] : 0, ! empty( $d['status']['monitor'] ) ? __( 'requests that would be blocked', 'scrapelock' ) : __( 'requests blocked', 'scrapelock' ) ),
			array( isset( $d['attacks']['total'] ) ? $d['attacks']['total'] : 0, __( 'attacks', 'scrapelock' ) ),
			array( isset( $d['ai_bots']['blocked_total'] ) ? $d['ai_bots']['blocked_total'] : 0, __( 'AI crawler requests refused', 'scrapelock' ) ),
			array( isset( $d['ai_referrals']['total'] ) ? $d['ai_referrals']['total'] : 0, __( 'visits from AI assistants', 'scrapelock' ) ),
		);
		$o     = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;border-spacing:0;"><tr>';
		foreach ( $tiles as $i => $tile ) {
			$o .= '<td width="25%" valign="top" style="width:25%;padding:12px 8px;background:' . self::PAPER . ';border-left:' . ( $i ? '4px solid #ffffff' : '0' ) . ';text-align:center;">';
			$o .= '<div style="font-size:22px;font-weight:700;line-height:1.2;color:' . self::INK . ';">' . esc_html( self::num( (int) $tile[0] ) ) . '</div>';
			$o .= '<div style="font-size:12px;line-height:1.3;color:' . self::MUTED . ';">' . esc_html( $tile[1] ) . '</div></td>';
		}
		return self::row( $o . '</tr></table>' );
	}

	/**
	 * "A shorter period" note, when a record keeps fewer days than the report covers.
	 *
	 * @param array<string, mixed> $d    Report.
	 * @param int                  $span Days covered.
	 * @param string               $what Which record.
	 * @return string
	 */
	private static function coverage( $d, $span, $what ) {
		if ( (int) $span >= (int) $d['days'] ) {
			return '';
		}
		/* translators: 1: name of the record, 2: number of days */
		return self::note( sprintf( _n( '%1$s keeps %2$s day: these figures cover that day only.', '%1$s keeps %2$s days: these figures cover those days only.', (int) $span, 'scrapelock' ), $what, self::num( (int) $span ) ) );
	}

	/* ---------- Sections ---------- */

	/**
	 * What was blocked.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_blocked( $d ) {
		$b = isset( $d['blocked'] ) ? (array) $d['blocked'] : array();
		$o = self::heading( __( 'What was blocked', 'scrapelock' ) );
		if ( empty( $b['available'] ) ) {
			return $o . self::row( self::note( __( 'The Log is not available.', 'scrapelock' ) ) );
		}
		$html  = self::coverage( $d, (int) $b['covered'], __( 'The Log', 'scrapelock' ) );
		$html .= ! empty( $d['status']['monitor'] ) ? self::note( __( '“Monitor only” is on: these requests were let through and only logged as “Would block”.', 'scrapelock' ) ) : '';
		$html .= self::para(
			! empty( $d['status']['monitor'] )
				/* translators: 1: number of requests, 2: number of IP addresses */
				? sprintf( __( '%1$s requests would have been refused, from %2$s IP addresses.', 'scrapelock' ), self::num( (int) $b['total'] ), self::num( (int) $b['ips'] ) )
				/* translators: 1: number of requests, 2: number of IP addresses */
				: sprintf( __( '%1$s requests refused, from %2$s IP addresses.', 'scrapelock' ), self::num( (int) $b['total'] ), self::num( (int) $b['ips'] ) )
		);
		if ( (int) $b['total'] > 0 ) {
			$html .= self::days( (array) $b['per_day'], self::BLUE, __( 'Requests', 'scrapelock' ) );
			$rows  = array();
			foreach ( (array) $b['reasons'] as $r ) {
				$rows[] = array(
					'label' => (string) $r['label'],
					'hits'  => (int) $r['hits'],
				);
			}
			$html .= self::bars( $rows, self::BLUE, __( 'Why', 'scrapelock' ), __( 'Requests', 'scrapelock' ) );
		}
		return $o . self::row( $html );
	}

	/**
	 * Attacks.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_attacks( $d ) {
		$a = isset( $d['attacks'] ) ? (array) $d['attacks'] : array();
		$o = self::heading( __( 'Attacks', 'scrapelock' ) );
		if ( empty( $a['available'] ) ) {
			return $o . self::row( self::note( __( 'The attack record is off or not created yet (Log tab).', 'scrapelock' ) ) );
		}
		$html = self::coverage( $d, (int) $a['covered'], __( 'The attack record', 'scrapelock' ) );
		/* translators: 1: attacks, 2: refused, 3: IP addresses, 4: failed sign-ins */
		$html .= self::para( sprintf( __( '%1$s attacks (%2$s refused) from %3$s IP addresses; %4$s failed sign-ins.', 'scrapelock' ), self::num( (int) $a['total'] ), self::num( (int) $a['blocked'] ), self::num( (int) $a['unique_ips'] ), self::num( (int) $a['login_failed'] ) ) );
		if ( (int) $a['total'] <= 0 ) {
			return $o . self::row( $html );
		}
		$html .= self::days( (array) $a['per_day'], self::RED, __( 'Attacks', 'scrapelock' ) );
		$rows  = array();
		foreach ( (array) $a['categories'] as $r ) {
			$rows[] = array(
				'label' => (string) $r['label'],
				/* translators: %s: number of IP addresses */
				'note'  => sprintf( _n( '%s IP address', '%s IP addresses', (int) $r['ips'], 'scrapelock' ), self::num( (int) $r['ips'] ) ),
				'hits'  => (int) $r['hits'],
			);
		}
		$html .= self::bars( $rows, self::RED, __( 'Kind of attack', 'scrapelock' ), __( 'Attacks', 'scrapelock' ) );
		$rows  = array();
		foreach ( (array) $a['paths'] as $r ) {
			$note = (string) $r['kind'];
			if ( '' !== (string) $r['point'] ) {
				/* translators: %s: name of the vulnerable point */
				$note .= ' · ' . sprintf( __( 'can be locked: %s', 'scrapelock' ), (string) $r['point'] );
			}
			$rows[] = array(
				'label' => (string) $r['path'],
				'note'  => $note,
				'hits'  => (int) $r['hits'],
			);
		}
		$html .= self::bars( $rows, self::RED, __( 'Addresses attacked most', 'scrapelock' ), __( 'Attacks', 'scrapelock' ) );
		$rows  = array();
		foreach ( (array) $a['ips'] as $r ) {
			$rows[] = array(
				'label' => (string) $r['ip'] . ( '' !== (string) $r['country'] ? ' (' . (string) $r['country'] . ')' : '' ),
				'hits'  => (int) $r['hits'],
			);
		}
		$html .= self::bars( $rows, self::RED, __( 'Networks that attacked most', 'scrapelock' ), __( 'Attacks', 'scrapelock' ) );
		return $o . self::row( $html );
	}

	/**
	 * AI crawlers.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_ai_bots( $d ) {
		$a    = isset( $d['ai_bots'] ) ? (array) $d['ai_bots'] : array();
		$o    = self::heading( __( 'AI crawlers', 'scrapelock' ) );
		$html = '';
		if ( ! empty( $a['available'] ) ) {
			$html .= self::coverage( $d, (int) $a['covered'], __( 'The Log', 'scrapelock' ) );
			/* translators: %s: number of requests */
			$html .= self::para( sprintf( __( 'Requests of AI crawlers refused: %s.', 'scrapelock' ), self::num( (int) $a['blocked_total'] ) ) );
			$rows  = array();
			foreach ( (array) $a['blocked'] as $r ) {
				$rows[] = array(
					'label' => (string) $r['name'],
					'hits'  => (int) $r['hits'],
				);
			}
			$html .= self::bars( $rows, self::BLUE, __( 'Refused', 'scrapelock' ), __( 'Requests', 'scrapelock' ) );
			if ( (int) $a['fake'] > 0 ) {
				/* translators: %s: number of requests */
				$html .= self::para( sprintf( __( 'Fake AI search bots (a known name from an address that is not theirs) refused: %s requests.', 'scrapelock' ), self::num( (int) $a['fake'] ) ) );
			}
		}
		if ( ! empty( $a['traffic'] ) ) {
			/* translators: %s: number of requests */
			$html .= self::para( sprintf( __( 'Requests of AI crawlers let through: %s.', 'scrapelock' ), self::num( (int) $a['allowed_total'] ) ) );
			$rows  = array();
			foreach ( (array) $a['allowed'] as $r ) {
				$rows[] = array(
					'label' => (string) $r['name'],
					'hits'  => (int) $r['hits'],
				);
			}
			$html .= self::bars( $rows, self::AMBER, __( 'Let through', 'scrapelock' ), __( 'Requests', 'scrapelock' ) );
		} else {
			$html .= self::note( __( 'Turn on Traffic to also see the AI crawlers that were let through (AI search bots you allow, for example).', 'scrapelock' ) );
		}
		return $o . self::row( $html );
	}

	/**
	 * Visits from AI assistants.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_referrals( $d ) {
		$r = isset( $d['ai_referrals'] ) ? (array) $d['ai_referrals'] : array();
		$o = self::heading( __( 'Visits from AI assistants', 'scrapelock' ) );
		if ( empty( $r['enabled'] ) ) {
			return $o . self::row( self::note( __( 'Not counted: the count of visits from AI assistants is off (Log tab).', 'scrapelock' ) ) );
		}
		/* translators: %s: number of visits */
		$html = self::para( sprintf( __( 'Readers who came from ChatGPT, Perplexity, Claude, Gemini, Copilot and other assistants: %s.', 'scrapelock' ), self::num( (int) $r['total'] ) ) );
		$rows = array();
		foreach ( (array) $r['platforms'] as $p ) {
			$rows[] = array(
				'label' => (string) $p['name'],
				'hits'  => (int) $p['hits'],
			);
		}
		$html .= self::bars( $rows, self::GREEN, __( 'Assistant', 'scrapelock' ), __( 'Visits', 'scrapelock' ) );
		$rows  = array();
		foreach ( (array) $r['pages'] as $p ) {
			$rows[] = array(
				'label' => (string) $p['path'],
				'hits'  => (int) $p['hits'],
			);
		}
		$html .= self::bars( $rows, self::GREEN, __( 'Pages they led to', 'scrapelock' ), __( 'Visits', 'scrapelock' ) );
		return $o . self::row( $html );
	}

	/**
	 * The pages bots read or tried to read.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_pages( $d ) {
		$p = isset( $d['bot_pages'] ) ? (array) $d['bot_pages'] : array();
		if ( empty( $p['refused'] ) && empty( $p['ai_read'] ) ) {
			return '';
		}
		$o    = self::heading( __( 'Pages bots were after', 'scrapelock' ) );
		$html = '';
		$rows = array();
		foreach ( (array) $p['refused'] as $r ) {
			$rows[] = array(
				'label' => (string) $r['path'],
				/* translators: %s: number of IP addresses */
				'note'  => sprintf( _n( '%s IP address', '%s IP addresses', (int) $r['ips'], 'scrapelock' ), self::num( (int) $r['ips'] ) ),
				'hits'  => (int) $r['hits'],
			);
		}
		if ( $rows ) {
			$html .= self::coverage( $d, (int) $p['covered'], __( 'The Log', 'scrapelock' ) );
			$html .= self::bars( $rows, self::BLUE, __( 'Your pages bots were refused', 'scrapelock' ), __( 'Requests', 'scrapelock' ) );
		}
		$rows = array();
		foreach ( (array) $p['ai_read'] as $r ) {
			$rows[] = array(
				'label' => (string) $r['path'],
				'hits'  => (int) $r['hits'],
			);
		}
		if ( $rows ) {
			if ( (int) $p['ai_read_day'] < (int) $d['days'] ) {
				/* translators: %s: number of days */
				$html .= self::note( sprintf( _n( 'Traffic keeps single requests %s day: the pages below cover that day only.', 'Traffic keeps single requests %s days: the pages below cover those days only.', (int) $p['ai_read_day'], 'scrapelock' ), self::num( (int) $p['ai_read_day'] ) ) );
			}
			$html .= self::bars( $rows, self::AMBER, __( 'Pages AI crawlers read', 'scrapelock' ), __( 'Requests', 'scrapelock' ) );
		}
		return $o . self::row( $html );
	}

	/**
	 * Lockdown and the vulnerable points still open.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_security( $d ) {
		$o    = self::heading( __( 'Lockdown and vulnerable points', 'scrapelock' ) );
		$ld   = isset( $d['lockdown'] ) ? (array) $d['lockdown'] : array();
		$html = '';
		if ( ! empty( $ld['locked'] ) ) {
			$html .= self::para( __( 'The site is locked: plugins, themes, users and settings cannot be changed until it is unlocked with the authenticator app.', 'scrapelock' ) );
		} elseif ( ! empty( $ld['configured'] ) ) {
			$html .= self::para( __( 'Lockdown is set up but the site is not locked now.', 'scrapelock' ) );
		} else {
			$html .= self::para( __( 'Lockdown is not set up.', 'scrapelock' ) );
		}
		$pt = isset( $d['points'] ) ? (array) $d['points'] : array();
		if ( ! isset( $pt['open'] ) ) {
			return $o . self::row( $html );
		}
		if ( ! $pt['open'] ) {
			return $o . self::row( $html . self::para( __( 'Every vulnerable point ScrapeLock knows is locked.', 'scrapelock' ) ) );
		}
		/* translators: 1: open points, 2: all points */
		$html .= self::para( sprintf( __( '%1$s of %2$s vulnerable points are still open or only partly locked:', 'scrapelock' ), self::num( count( $pt['open'] ) ), self::num( (int) $pt['total'] ) ) );
		$th    = 'text-align:left;font-size:12px;color:' . self::MUTED . ';font-weight:600;padding:4px 8px 4px 0;border-bottom:1px solid ' . self::LINE . ';';
		$td    = 'padding:5px 8px 5px 0;border-bottom:1px solid ' . self::PAPER . ';vertical-align:top;';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 8px 0;"><tr><th style="' . $th . '">' . esc_html__( 'Point', 'scrapelock' ) . '</th><th style="' . $th . '">' . esc_html__( 'State', 'scrapelock' ) . '</th><th style="' . $th . '">' . esc_html__( 'Risk of locking it', 'scrapelock' ) . '</th><th style="' . $th . 'text-align:right;">' . esc_html__( 'Attacks', 'scrapelock' ) . '</th></tr>';
		foreach ( $pt['open'] as $r ) {
			$html .= '<tr><td style="' . $td . '">' . esc_html( (string) $r['label'] ) . '</td><td style="' . $td . 'white-space:nowrap;">' . esc_html( (string) $r['state'] ) . '</td><td style="' . $td . 'white-space:nowrap;">' . esc_html( (string) $r['risk'] ) . '</td><td style="' . $td . 'text-align:right;' . ( (int) $r['hits'] > 0 ? 'color:' . self::RED . ';font-weight:600;' : '' ) . '">' . esc_html( self::num( (int) $r['hits'] ) ) . '</td></tr>';
		}
		$html .= '</table>';
		return $o . self::row( $html );
	}

	/**
	 * Recommendations.
	 *
	 * @param array<string, mixed> $d Report.
	 * @return string
	 */
	private static function section_recommendations( $d ) {
		$o    = self::heading( __( 'Recommendations', 'scrapelock' ) );
		$recs = isset( $d['recommendations'] ) ? (array) $d['recommendations'] : array();
		if ( ! $recs ) {
			return $o . self::row( self::para( __( 'Nothing to do: the protection is set up well.', 'scrapelock' ) ) );
		}
		$html = '<ol style="margin:0;padding:0 0 0 20px;">';
		foreach ( $recs as $r ) {
			$html .= '<li style="margin:0 0 6px 0;' . ( ! empty( $r['critical'] ) ? 'color:' . self::RED . ';font-weight:600;' : '' ) . '">' . esc_html( (string) $r['text'] ) . '</li>';
		}
		return $o . self::row( $html . '</ol>' );
	}

	/**
	 * Footer: the white-label text, the link to the full report, when it was made.
	 *
	 * @param array<string, mixed> $d Report.
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	private static function footer( $d, $s ) {
		$html = '';
		if ( '' !== (string) $s['footer'] ) {
			$html .= '<p style="margin:0 0 8px 0;">' . nl2br( esc_html( (string) $s['footer'] ) ) . '</p>';
		}
		$html .= '<p style="margin:0 0 4px 0;"><a href="' . esc_url( PNCP_Report::tab_url() ) . '" style="color:' . self::BLUE . ';">' . esc_html__( 'Open the report in WordPress', 'scrapelock' ) . '</a></p>';
		/* translators: %s: date and time */
		$made = sprintf( __( 'Made on %s.', 'scrapelock' ), self::date( (int) $d['generated'], true ) );
		if ( '' === (string) $s['title'] && '' === (string) $s['footer'] ) {
			$made .= ' ' . __( 'Sent by ScrapeLock.', 'scrapelock' );
		}
		$html .= '<p style="margin:0;">' . esc_html( $made ) . '</p>';
		return '<tr><td style="padding:16px 24px 24px 24px;border-top:1px solid ' . self::LINE . ';color:' . self::MUTED . ';font-size:12px;">' . $html . '</td></tr>';
	}

	/* ---------- Plain text ---------- */

	/**
	 * The report as plain text (the email's text part).
	 *
	 * @param array<string, mixed> $d Report.
	 * @param array<string, mixed> $s Settings.
	 * @return string
	 */
	public static function text( $d, $s ) {
		$l   = array();
		$l[] = self::title( $s );
		/* translators: 1: site name, 2: first day, 3: last day */
		$l[]  = sprintf( __( '%1$s · %2$s – %3$s', 'scrapelock' ), wp_specialchars_decode( (string) $d['site']['name'], ENT_QUOTES ), self::date( (int) $d['first_day'] ), self::date( (int) $d['to'] ) );
		$l[]  = '';
		$list = static function ( $title, $rows, $key = 'label' ) use ( &$l ) {
			if ( ! $rows ) {
				return;
			}
			$l[] = $title;
			foreach ( $rows as $r ) {
				$l[] = '- ' . (string) $r[ $key ] . ': ' . number_format_i18n( (int) $r['hits'] );
			}
		};
		/* translators: %s: number */
		$l[] = sprintf( __( 'Requests blocked: %s', 'scrapelock' ), self::num( isset( $d['blocked']['total'] ) ? (int) $d['blocked']['total'] : 0 ) );
		$list( __( 'Why', 'scrapelock' ), isset( $d['blocked']['reasons'] ) ? (array) $d['blocked']['reasons'] : array() );
		/* translators: %s: number */
		$l[] = sprintf( __( 'Attacks: %s', 'scrapelock' ), self::num( isset( $d['attacks']['total'] ) ? (int) $d['attacks']['total'] : 0 ) );
		$list( __( 'Kind of attack', 'scrapelock' ), isset( $d['attacks']['categories'] ) ? (array) $d['attacks']['categories'] : array() );
		/* translators: %s: number */
		$l[] = sprintf( __( 'AI crawler requests refused: %s', 'scrapelock' ), self::num( isset( $d['ai_bots']['blocked_total'] ) ? (int) $d['ai_bots']['blocked_total'] : 0 ) );
		$list( __( 'Refused', 'scrapelock' ), isset( $d['ai_bots']['blocked'] ) ? (array) $d['ai_bots']['blocked'] : array(), 'name' );
		$list( __( 'Let through', 'scrapelock' ), isset( $d['ai_bots']['allowed'] ) ? (array) $d['ai_bots']['allowed'] : array(), 'name' );
		/* translators: %s: number */
		$l[] = sprintf( __( 'Visits from AI assistants: %s', 'scrapelock' ), self::num( isset( $d['ai_referrals']['total'] ) ? (int) $d['ai_referrals']['total'] : 0 ) );
		$list( __( 'Assistant', 'scrapelock' ), isset( $d['ai_referrals']['platforms'] ) ? (array) $d['ai_referrals']['platforms'] : array(), 'name' );
		$list( __( 'Your pages bots were refused', 'scrapelock' ), isset( $d['bot_pages']['refused'] ) ? (array) $d['bot_pages']['refused'] : array(), 'path' );
		$list( __( 'Pages AI crawlers read', 'scrapelock' ), isset( $d['bot_pages']['ai_read'] ) ? (array) $d['bot_pages']['ai_read'] : array(), 'path' );
		if ( ! empty( $d['points']['open'] ) ) {
			$l[] = __( 'Vulnerable points still open:', 'scrapelock' );
			foreach ( $d['points']['open'] as $r ) {
				$l[] = '- ' . $r['label'] . ' (' . $r['state'] . ')';
			}
		}
		if ( ! empty( $d['recommendations'] ) ) {
			$l[] = '';
			$l[] = __( 'Recommendations', 'scrapelock' );
			foreach ( $d['recommendations'] as $i => $r ) {
				$l[] = ( $i + 1 ) . '. ' . $r['text'];
			}
		}
		if ( '' !== (string) $s['footer'] ) {
			$l[] = '';
			$l[] = (string) $s['footer'];
		}
		$l[] = '';
		$l[] = PNCP_Report::tab_url();
		return implode( "\n", $l );
	}
}
