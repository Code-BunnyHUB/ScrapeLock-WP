<?php
/**
 * 3.14.0: hosting and VPS providers' networks (Hetzner, OVHcloud, DigitalOcean, Vultr, Contabo…) recognized by their
 * autonomous system numbers (ASN), as data centers. Off by default.
 *
 * A free IP-to-ASN database is downloaded in WP-Cron once a week (never while a visitor waits), only the ranges of
 * the providers in providers() are kept, and they are stored as small sorted binary tables, one per first byte (IPv4)
 * or first two bytes (IPv6), next to an autoloaded index. A visitor's lookup reads the index (autoloaded, no query),
 * then at most one table from APCu or the object cache (no file and no database access when either is there), and
 * searches it in O(log n).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * ASN / data-center lists.
 */
final class PNCP_Asn {

	/**
	 * Settings (autoloaded, small). All option names start with pncp_dc_, which uninstall.php removes.
	 */
	const SETTINGS = 'pncp_dc_asn_settings';

	/**
	 * Download state: source, date, counts, last error (not autoloaded).
	 */
	const STATE = 'pncp_dc_asn_state';

	/**
	 * The lookup index (autoloaded): stamp, the IPv4 /16 map, the IPv6 groups and the provider table.
	 */
	const INDEX = 'pncp_dc_asn_idx';

	/**
	 * Prefix of the downloaded ranges, one option per provider group (not autoloaded): the last good copy.
	 */
	const RAW = 'pncp_dc_asn_raw_';

	/**
	 * Prefix of the lookup tables (not autoloaded, hex).
	 */
	const TABLE = 'pncp_dc_asn_t_';

	/**
	 * The weekly download.
	 */
	const CRON = 'pncp_dc_asn_refresh';

	/**
	 * Record sizes in the lookup tables: IPv4 3 + 3 bytes and a provider byte; IPv6 6 + 6 bytes (bits 16–63) and one.
	 */
	const REC4 = 7;
	const REC6 = 13;

	/**
	 * Per-request memo of lookups: IP => result.
	 *
	 * @var array<string, array{asn:int, org:string, group:string, label:string}|null>
	 */
	private static $memo = array();

	/**
	 * Per-request copy of the tables read.
	 *
	 * @var array<string, string>
	 */
	private static $tables = array();

	/**
	 * Settings for this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $settings = null;

	/**
	 * The ZIP archive being read (its stream needs the archive open).
	 *
	 * @var ZipArchive|null
	 */
	private static $zip = null;

	/**
	 * Per-request copy of the index.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $index = null;

	/**
	 * Per-request copy of providers().
	 *
	 * @var array<string, array{0:string, 1:int[]}>|null
	 */
	private static $providers = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron' ), 10, 0 );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- A week.
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'maybe_schedule' ) );
			PNCP_Asn_Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'scrapelock asn', 'PNCP_Asn_Cli' );
		}
	}

	/**
	 * "weekly" exists since WordPress 5.4; here too for older versions and for a site that removed it.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_schedule( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'scrapelock' ),
			);
		}
		return $schedules;
	}

	/* ---------- Providers and sources ---------- */

	/**
	 * The provider groups: key => [name, ASNs]. The ASNs were checked against the names in IPLocate's IP to ASN
	 * database (December 2026). Filter `pncp_asn_providers` (add a group, or ASNs to one).
	 *
	 * @return array<string, array{0:string, 1:int[]}>
	 */
	public static function providers() {
		if ( null !== self::$providers ) {
			return self::$providers;
		}
		$groups = array(
			'hetzner'      => array( 'Hetzner', array( 24940, 213230, 212317 ) ),
			'ovh'          => array( 'OVHcloud', array( 16276 ) ),
			'digitalocean' => array( 'DigitalOcean', array( 14061 ) ),
			'linode'       => array( 'Akamai / Linode', array( 63949 ) ),
			'vultr'        => array( 'Vultr', array( 20473 ) ),
			'contabo'      => array( 'Contabo', array( 51167, 40021, 141995 ) ),
			'scaleway'     => array( 'Scaleway', array( 12876 ) ),
			'leaseweb'     => array( 'Leaseweb', array( 60781, 30633, 28753, 59253, 7203 ) ),
			'm247'         => array( 'M247', array( 9009 ) ),
			'alibaba'      => array( 'Alibaba Cloud', array( 45102, 37963, 134963 ) ),
			'tencent'      => array( 'Tencent Cloud', array( 132203, 45090 ) ),
			'huawei'       => array( 'Huawei Cloud', array( 136907, 55990 ) ),
			'oracle'       => array( 'Oracle Cloud', array( 31898 ) ),
			'bytedance'    => array( 'ByteDance / BytePlus', array( 396986, 138699 ) ),
			// IONOS, Hostinger, netcup, ColoCrossing, Psychz, Datacamp (CDN77), Hostwinds, G-Core, Zenlayer, IP Volume,
			// Cherry Servers, Kamatera, Unified Layer, GoDaddy, Interserver, RamNode, IT7, Private Layer, UpCloud, HostDime.
			'other'        => array( __( 'Other hosting and VPS providers', 'scrapelock' ), array( 8560, 47583, 197540, 36352, 40676, 60068, 54290, 199524, 21859, 202425, 59642, 36007, 46606, 26496, 19318, 3842, 25820, 51852, 202053, 33182 ) ),
			// Microsoft's network: Azure, but also Microsoft's own services (Bing's crawler, Outlook's link checks), so
			// not chosen by default.
			'microsoft'    => array( __( 'Microsoft (Azure and Microsoft\'s own services)', 'scrapelock' ), array( 8075 ) ),
		);
		$groups = apply_filters( 'pncp_asn_providers', $groups );
		$out    = array();
		foreach ( is_array( $groups ) ? $groups : array() as $key => $group ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $group ) || ! isset( $group[0], $group[1] ) || ! is_array( $group[1] ) ) {
				continue;
			}
			$asns = array_values( array_unique( array_filter( array_map( 'intval', $group[1] ), array( __CLASS__, 'valid_asn' ) ) ) );
			if ( $asns ) {
				$out[ $key ] = array( (string) $group[0], $asns );
			}
		}
		self::$providers = $out;
		return $out;
	}

	/**
	 * Is it a public ASN (not 0, not reserved / private)?
	 *
	 * @param int $asn ASN.
	 * @return bool
	 */
	public static function valid_asn( $asn ) {
		$asn = (int) $asn;
		return $asn > 0 && 23456 !== $asn && ! ( $asn >= 64496 && $asn <= 131071 ) && $asn < 4200000000;
	}

	/**
	 * The groups chosen by default when the option is turned on: all but Microsoft.
	 *
	 * @return string[]
	 */
	public static function default_groups() {
		return array_values( array_diff( array_keys( self::providers() ), array( 'microsoft' ) ) );
	}

	/**
	 * The sources: key => [name, URL, format, licence, homepage]. A source whose URL is a month's file gets the
	 * month (Y-m) through sprintf().
	 *
	 * Unverified here: DB-IP's download host could not be reached from the machine this was written on; its format
	 * ("start,end,asn,organization", gzip) is the one DB-IP documents for "IP to ASN Lite".
	 *
	 * @return array<string, array{name:string, url:string, format:string, licence:string, home:string}>
	 */
	public static function sources() {
		return array(
			'iplocate' => array(
				'name'    => 'IPLocate.io IP to ASN',
				'url'     => 'https://media.githubusercontent.com/media/iplocate/ip-address-databases/main/ip-to-asn/ip-to-asn.csv.zip', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A data file downloaded in WP-Cron, not an asset loaded by the site.
				'format'  => 'iplocate',
				'licence' => 'CC BY-SA 4.0',
				'home'    => 'https://www.iplocate.io',
			),
			'dbip'     => array(
				'name'    => 'DB-IP IP to ASN Lite',
				'url'     => 'https://download.db-ip.com/free/dbip-asn-lite-%s.csv.gz',
				'format'  => 'dbip',
				'licence' => 'CC BY 4.0',
				'home'    => 'https://db-ip.com',
			),
		);
	}

	/* ---------- Settings ---------- */

	/**
	 * Default settings: off.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'enabled' => 0,
			'groups'  => self::default_groups(),
			'action'  => 'limit',
			'limit'   => 15,
			'allow'   => '',
			'source'  => 'iplocate',
		);
	}

	/**
	 * The settings. Read without a database query: the option is autoloaded, and a site that never saved it has
	 * none in the autoloaded options (get_option() would ask the database for it on every request).
	 *
	 * @return array<string, mixed>
	 */
	public static function settings() {
		if ( null === self::$settings ) {
			// Read on every request while protection is on: no sanitize() (it lists the providers), only the types.
			// The values were cleaned when they were saved.
			$s              = self::autoloaded( self::SETTINGS );
			$s              = is_array( $s ) ? $s : array();
			self::$settings = array(
				'enabled' => empty( $s['enabled'] ) ? 0 : 1,
				'groups'  => isset( $s['groups'] ) && is_array( $s['groups'] ) ? array_values( array_map( 'strval', $s['groups'] ) ) : null,
				'action'  => isset( $s['action'] ) && 'block' === $s['action'] ? 'block' : 'limit',
				'limit'   => isset( $s['limit'] ) ? max( 0, min( 10000, (int) $s['limit'] ) ) : 15,
				'allow'   => isset( $s['allow'] ) ? (string) $s['allow'] : '',
				'source'  => isset( $s['source'] ) && is_string( $s['source'] ) ? $s['source'] : 'iplocate',
			);
		}
		return self::$settings;
	}

	/**
	 * The provider groups chosen (the default ones when the settings were never saved).
	 *
	 * @return string[]
	 */
	public static function groups() {
		$groups = self::settings()['groups'];
		return is_array( $groups ) ? $groups : self::default_groups();
	}

	/**
	 * An autoloaded option, or null when it is not among the autoloaded options (no query either way).
	 *
	 * @param string $name Option.
	 * @return mixed
	 */
	private static function autoloaded( $name ) {
		$all = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		return isset( $all[ $name ] ) ? get_option( $name ) : null;
	}

	/**
	 * Cleans settings.
	 *
	 * @param array<string, mixed> $in Raw values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $in ) {
		$d   = self::defaults();
		$out = array(
			'enabled' => empty( $in['enabled'] ) ? 0 : 1,
			'groups'  => $d['groups'],
			'action'  => isset( $in['action'] ) && in_array( $in['action'], array( 'limit', 'block' ), true ) ? (string) $in['action'] : 'limit',
			'limit'   => isset( $in['limit'] ) ? max( 0, min( 10000, (int) $in['limit'] ) ) : $d['limit'],
			'allow'   => isset( $in['allow'] ) ? self::clean_allow( (string) $in['allow'] ) : '',
			'source'  => isset( $in['source'] ) && isset( self::sources()[ (string) $in['source'] ] ) ? (string) $in['source'] : 'iplocate',
		);
		if ( isset( $in['groups'] ) && is_array( $in['groups'] ) ) {
			$out['groups'] = array_values( array_intersect( array_keys( self::providers() ), array_map( 'strval', $in['groups'] ) ) );
		}
		return $out;
	}

	/**
	 * The allow list, one entry per line: "AS12345" (or a number) and IPs / CIDRs. Anything else is dropped.
	 *
	 * @param string $raw Text.
	 * @return string
	 */
	public static function clean_allow( $raw ) {
		$lines = array();
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
			$line = trim( (string) preg_replace( '/\s*#.*$/', '', (string) $line ) );
			if ( preg_match( '/^(?:AS)?(\d{1,10})$/i', $line, $m ) && self::valid_asn( (int) $m[1] ) ) {
				$lines[] = 'AS' . (int) $m[1];
			} elseif ( '' !== $line && PNCP_Ip::valid_range( $line ) ) {
				$lines[] = $line;
			}
			if ( count( $lines ) >= 500 ) {
				break;
			}
		}
		return implode( "\n", array_values( array_unique( $lines ) ) );
	}

	/**
	 * The allow list split: [ASNs => true, CIDRs].
	 *
	 * @param string $allow The cleaned list.
	 * @return array{0:array<int, bool>, 1:string[]}
	 */
	public static function parse_allow( $allow ) {
		$asns  = array();
		$cidrs = array();
		foreach ( explode( "\n", (string) $allow ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^AS(\d+)$/', $line, $m ) ) {
				$asns[ (int) $m[1] ] = true;
			} elseif ( '' !== $line ) {
				$cidrs[] = $line;
			}
		}
		return array( $asns, $cidrs );
	}

	/**
	 * Saves the settings, rebuilds the lookup tables from the copy already downloaded, and schedules the
	 * downloads (or removes them).
	 *
	 * @param array<string, mixed> $in Raw values.
	 * @return array<string, mixed> The saved settings.
	 */
	public static function save_settings( $in ) {
		$s = self::sanitize( $in );
		update_option( self::SETTINGS, $s, true );
		self::$settings = null;
		self::forget();
		if ( $s['enabled'] ) {
			self::build();
			self::maybe_schedule();
		} else {
			self::drop_tables();
			wp_unschedule_hook( self::CRON );
		}
		return $s;
	}

	/**
	 * Keeps the weekly download scheduled while the option is on (admin_init), and asks for a first download soon
	 * when there is no copy yet.
	 */
	public static function maybe_schedule() {
		$s = self::settings();
		if ( empty( $s['enabled'] ) ) {
			if ( wp_next_scheduled( self::CRON ) ) {
				wp_unschedule_hook( self::CRON );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			$state = self::state();
			// No copy yet: in a minute (a background request, never this one); else a week after the last one.
			$when = $state['updated'] > 0 ? max( time() + MINUTE_IN_SECONDS, $state['updated'] + WEEK_IN_SECONDS ) : time() + MINUTE_IN_SECONDS;
			wp_schedule_event( $when, 'weekly', self::CRON );
		}
	}

	/**
	 * Asks for a download in the background, now (the "Update now" button).
	 *
	 * @return bool
	 */
	public static function schedule_now() {
		if ( wp_next_scheduled( self::CRON, array( 'now' ) ) ) {
			return true;
		}
		return (bool) wp_schedule_single_event( time(), self::CRON, array( 'now' ) );
	}

	/* ---------- State ---------- */

	/**
	 * The download state.
	 *
	 * @return array{updated:int, checked:int, source:string, file:string, rows:int, asns:int, v4:int, v6:int, error:string, fails:int, built:int, records:int}
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'updated' => isset( $state['updated'] ) ? (int) $state['updated'] : 0,
			'checked' => isset( $state['checked'] ) ? (int) $state['checked'] : 0,
			'source'  => isset( $state['source'] ) ? (string) $state['source'] : '',
			'file'    => isset( $state['file'] ) ? (string) $state['file'] : '',
			'rows'    => isset( $state['rows'] ) ? (int) $state['rows'] : 0,
			'asns'    => isset( $state['asns'] ) ? (int) $state['asns'] : 0,
			'v4'      => isset( $state['v4'] ) ? (int) $state['v4'] : 0,
			'v6'      => isset( $state['v6'] ) ? (int) $state['v6'] : 0,
			'error'   => isset( $state['error'] ) ? (string) $state['error'] : '',
			'fails'   => isset( $state['fails'] ) ? (int) $state['fails'] : 0,
			'built'   => isset( $state['built'] ) ? (int) $state['built'] : 0,
			'records' => isset( $state['records'] ) ? (int) $state['records'] : 0,
		);
	}

	/**
	 * Changes part of the state.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	private static function set_state( $changes ) {
		update_option( self::STATE, array_merge( self::state(), $changes ), false );
	}

	/* ---------- Download (WP-Cron, WP-CLI and the admin only) ---------- */

	/**
	 * The scheduled download. With the option off it does nothing (and removes its schedule).
	 */
	public static function cron() {
		if ( empty( self::settings()['enabled'] ) ) {
			wp_unschedule_hook( self::CRON );
			return;
		}
		self::update();
	}

	/**
	 * Downloads the chosen source, checks it, keeps the providers' ranges and rebuilds the lookup tables. On any
	 * failure the previous copy stays, and a retry is scheduled (1, 2, 4… hours, at most a day) while there is none.
	 *
	 * @param string|null $source Source key (null = the one in the settings).
	 * @return true|WP_Error
	 */
	public static function update( $source = null ) {
		$s      = self::settings();
		$source = null === $source ? (string) $s['source'] : (string) $source;
		$src    = isset( self::sources()[ $source ] ) ? self::sources()[ $source ] : null;
		if ( null === $src ) {
			return new WP_Error( 'pncp_asn_source', __( 'Unknown source.', 'scrapelock' ) );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' ); // The import needs about 15 MB more than WordPress.
		}
		$result = self::download_and_import( $source, $src );
		if ( is_wp_error( $result ) ) {
			$state = self::state();
			$fails = $state['fails'] + 1;
			self::set_state(
				array(
					'checked' => time(),
					'error'   => $result->get_error_message(),
					'fails'   => $fails,
				)
			);
			if ( 0 === $state['updated'] && ! wp_next_scheduled( self::CRON, array( 'retry' ) ) ) {
				wp_schedule_single_event( time() + min( DAY_IN_SECONDS, HOUR_IN_SECONDS * ( 1 << min( 5, $fails - 1 ) ) ), self::CRON, array( 'retry' ) );
			}
			return $result;
		}
		return true;
	}

	/**
	 * The download URLs of a source: this month's file and last month's for a monthly one. Filter
	 * `pncp_asn_source_url` ( string $url, string $source ).
	 *
	 * @param string                $key Source key.
	 * @param array<string, string> $src Source.
	 * @return string[]
	 */
	public static function urls( $key, $src ) {
		$urls = false === strpos( $src['url'], '%s' ) ? array( $src['url'] ) : array( sprintf( $src['url'], gmdate( 'Y-m' ) ), sprintf( $src['url'], gmdate( 'Y-m', (int) strtotime( 'first day of last month' ) ) ) );
		$out  = array();
		foreach ( $urls as $url ) {
			$url = (string) apply_filters( 'pncp_asn_source_url', $url, $key );
			if ( 0 === strpos( $url, 'https://' ) ) {
				$out[] = $url;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The largest download accepted, in bytes (filter `pncp_asn_max_download`, default 64 MB; the files are about
	 * 13 MB).
	 *
	 * @return int
	 */
	public static function max_download() {
		return max( 1024, (int) apply_filters( 'pncp_asn_max_download', 64 * MB_IN_BYTES ) );
	}

	/**
	 * Downloads to a temporary file, imports it, deletes the file.
	 *
	 * @param string                $key Source key.
	 * @param array<string, string> $src Source.
	 * @return true|WP_Error
	 */
	private static function download_and_import( $key, $src ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // Not loaded in WP-Cron.
		}
		$error = new WP_Error( 'pncp_asn_download', __( 'No download address.', 'scrapelock' ) );
		foreach ( self::urls( $key, $src ) as $url ) {
			$tmp = wp_tempnam( 'pncp-asn' );
			if ( ! $tmp ) {
				return new WP_Error( 'pncp_asn_tmp', __( 'No temporary file could be made.', 'scrapelock' ) );
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 120,
					'redirection'         => 3,
					'user-agent'          => 'ScrapeLock/' . PNCP_VERSION,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => self::max_download() + 1,
				)
			);
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( is_wp_error( $response ) || 200 !== $code ) {
				wp_delete_file( $tmp );
				$error = new WP_Error(
					'pncp_asn_download',
					is_wp_error( $response )
						/* translators: %s: error message */
						? sprintf( __( 'The download failed: %s', 'scrapelock' ), $response->get_error_message() )
						/* translators: %d: HTTP status code */
						: sprintf( __( 'The download failed: HTTP %d.', 'scrapelock' ), $code )
				);
				continue;
			}
			$result = self::import_file( $tmp, $src['format'] );
			wp_delete_file( $tmp );
			if ( is_wp_error( $result ) ) {
				return $result; // A file that came but is not usable: the next month's would not be better.
			}
			self::store( $result, $key, $url );
			return true;
		}
		return $error;
	}

	/**
	 * Reads a downloaded file (IPLocate: a ZIP with one CSV "network,asn,country_code,name,org,domain"; DB-IP: a
	 * gzip CSV "start,end,asn,organization"), keeps the rows of the ASNs in providers(), and checks the result.
	 *
	 * @param string $path   File.
	 * @param string $format iplocate | dbip.
	 * @return array{asn:array<int, array{o:string, 4:array<int, array{0:string, 1:string}>, 6:array<int, array{0:string, 1:string}>}>, rows:int, file:string}|WP_Error
	 */
	public static function import_file( $path, $format ) {
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file = 0.
		if ( $size < 64 || $size > self::max_download() ) {
			/* translators: %s: size, e.g. 12 MB */
			return new WP_Error( 'pncp_asn_size', sprintf( __( 'The file has an unexpected size (%s).', 'scrapelock' ), size_format( $size ) ) );
		}
		$name   = '';
		$handle = 'dbip' === $format ? self::open_gzip( $path ) : self::open_zip( $path, $name );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}
		$want = array();
		foreach ( self::providers() as $group ) {
			foreach ( $group[1] as $asn ) {
				$want[ $asn ] = true;
			}
		}
		$col    = 'dbip' === $format ? 2 : 1;
		$out    = array();
		$rows   = 0;
		$read   = 0;
		$kept   = 0;
		$cap    = (int) apply_filters( 'pncp_asn_max_ranges', 300000 );
		$max_in = 1024 * MB_IN_BYTES; // A decompressed file larger than this is not an IP to ASN database.
		while ( ! feof( $handle ) ) {
			$line = fgets( $handle, 4096 );
			if ( false === $line ) {
				break;
			}
			$read += strlen( $line );
			if ( $read > $max_in ) {
				self::close( $handle );
				return new WP_Error( 'pncp_asn_size', __( 'The file is too large once unpacked.', 'scrapelock' ) );
			}
			// The ASN column first, without parsing the whole line: most rows are other networks.
			$at = -1;
			for ( $i = 0; $i < $col && false !== $at; $i++ ) {
				$at = strpos( $line, ',', $at + 1 );
			}
			if ( false === $at ) {
				continue;
			}
			$end = strpos( $line, ',', $at + 1 );
			$asn = false === $end ? trim( substr( $line, $at + 1 ) ) : substr( $line, $at + 1, $end - $at - 1 );
			if ( ! ctype_digit( $asn ) ) {
				continue; // The header line, or a damaged one.
			}
			++$rows;
			$asn = (int) $asn;
			if ( ! isset( $want[ $asn ] ) ) {
				continue;
			}
			$row   = str_getcsv( trim( $line ), ',', '"', '\\' );
			$range = 'dbip' === $format ? self::range_of( $row[0], $row[1] ) : self::range_of_cidr( $row[0] );
			if ( null === $range ) {
				continue;
			}
			if ( ! isset( $out[ $asn ] ) ) {
				$org         = 'dbip' === $format ? ( isset( $row[3] ) ? $row[3] : '' ) : ( isset( $row[4] ) ? $row[4] : '' );
				$out[ $asn ] = array(
					'o' => substr( sanitize_text_field( (string) $org ), 0, 80 ),
					4   => array(),
					6   => array(),
				);
			}
			$fam                   = 4 === strlen( $range[0] ) ? 4 : 6;
			$out[ $asn ][ $fam ][] = $range;
			if ( ++$kept > $cap ) {
				self::close( $handle );
				return new WP_Error( 'pncp_asn_size', __( 'Far more ranges than expected for these providers: the file was not used.', 'scrapelock' ) );
			}
		}
		self::close( $handle );
		// A real database has hundreds of thousands of rows and most of these providers: a broken or truncated
		// download, or another file, must not replace the copy in use.
		$min_rows = (int) apply_filters( 'pncp_asn_min_rows', 100000 );
		$min_asns = (int) apply_filters( 'pncp_asn_min_asns', 15 );
		if ( $rows < $min_rows || count( $out ) < $min_asns ) {
			/* translators: 1: number of rows, 2: number of providers' networks */
			return new WP_Error( 'pncp_asn_invalid', sprintf( __( 'The file does not look like an IP to ASN database (%1$s rows, %2$s of the providers\' networks found): the previous copy is kept.', 'scrapelock' ), number_format_i18n( $rows ), number_format_i18n( count( $out ) ) ) );
		}
		foreach ( $out as $asn => $data ) {
			$out[ $asn ][4] = self::merge( $data[4] );
			$out[ $asn ][6] = self::merge( $data[6] );
		}
		return array(
			'asn'  => $out,
			'rows' => $rows,
			'file' => $name,
		);
	}

	/**
	 * Closes the stream read by import_file() (and its ZIP archive).
	 *
	 * @param resource $handle Stream.
	 */
	private static function close( $handle ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A stream being read.
		if ( self::$zip instanceof ZipArchive ) {
			self::$zip->close();
		}
		self::$zip = null;
	}

	/**
	 * Opens a gzip file (or a plain one) for reading.
	 *
	 * @param string $path File.
	 * @return resource|WP_Error
	 */
	private static function open_gzip( $path ) {
		$head = (string) file_get_contents( $path, false, null, 0, 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file.
		if ( "\x1f\x8b" !== $head ) {
			return new WP_Error( 'pncp_asn_format', __( 'The file is not a gzip file.', 'scrapelock' ) );
		}
		$handle = fopen( 'compress.zlib://' . $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A local temporary file, read as a stream.
		return $handle ? $handle : new WP_Error( 'pncp_asn_format', __( 'The file could not be read.', 'scrapelock' ) );
	}

	/**
	 * Opens the first CSV in a ZIP file: with ZipArchive when PHP has it, else its first entry is read directly
	 * (a ZIP entry is a raw deflate stream after a local header).
	 *
	 * @param string $path File.
	 * @param string $name The entry's name (out).
	 * @return resource|WP_Error
	 */
	private static function open_zip( $path, &$name ) {
		$bad = new WP_Error( 'pncp_asn_format', __( 'The file is not the expected ZIP file.', 'scrapelock' ) );
		// Filter `pncp_asn_use_ziparchive` (false: read the entry directly, as without the zip extension).
		if ( class_exists( 'ZipArchive' ) && apply_filters( 'pncp_asn_use_ziparchive', true ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return $bad;
			}
			for ( $i = 0, $n = $zip->count(); $i < $n; $i++ ) {
				$entry = (string) $zip->getNameIndex( $i );
				if ( preg_match( '/\.csv$/i', $entry ) ) {
					$name      = sanitize_file_name( basename( $entry ) );
					$stream    = $zip->getStream( $entry );
					self::$zip = $zip;
					return is_resource( $stream ) ? $stream : $bad;
				}
			}
			return $bad;
		}
		$fp = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A local temporary file, read as a stream.
		if ( ! $fp ) {
			return $bad;
		}
		$head = (string) fread( $fp, 30 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- As above.
		if ( 30 !== strlen( $head ) || "PK\x03\x04" !== substr( $head, 0, 4 ) ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
			return $bad;
		}
		$h = unpack( 'vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen', substr( $head, 4 ) );
		if ( ! is_array( $h ) || 8 !== (int) $h['method'] || ( (int) $h['flags'] & 1 ) ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
			return $bad; // Only deflate, not encrypted.
		}
		$name = sanitize_file_name( basename( (string) fread( $fp, max( 1, (int) $h['namelen'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- As above.
		if ( (int) $h['extralen'] > 0 ) {
			fread( $fp, (int) $h['extralen'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- As above.
		}
		if ( ! stream_filter_append( $fp, 'zlib.inflate', STREAM_FILTER_READ, array( 'window' => -15 ) ) ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
			return $bad;
		}
		return $fp;
	}

	/**
	 * A CIDR as its first and last address: IPv4 as 4 bytes, IPv6 as its first 64 bits (8 bytes; a range smaller
	 * than a /64 counts as its whole /64). Null for anything unusable: not a range, wider than a /8 (IPv4) or a /16
	 * (IPv6), IPv6 outside 2000::/3, an IPv4-mapped one.
	 *
	 * @param string $cidr CIDR.
	 * @return array{0:string, 1:string}|null
	 */
	public static function range_of_cidr( $cidr ) {
		$parts = explode( '/', trim( (string) $cidr ), 2 );
		$start = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		if ( false === $start || ! isset( $parts[1] ) || ! ctype_digit( $parts[1] ) ) {
			return null;
		}
		$bits = (int) $parts[1];
		$len  = strlen( $start );
		if ( $bits > $len * 8 ) {
			return null;
		}
		$end = $start;
		for ( $i = 0; $i < $len; $i++ ) {
			$keep        = max( 0, min( 8, $bits - $i * 8 ) );
			$mask        = ( 0xFF << ( 8 - $keep ) ) & 0xFF;
			$start[ $i ] = chr( ord( $start[ $i ] ) & $mask );
			$end[ $i ]   = chr( ord( $start[ $i ] ) | ( ~$mask & 0xFF ) );
		}
		return self::range_of_bin( $start, $end );
	}

	/**
	 * A range given as its first and last address (DB-IP).
	 *
	 * @param string $first First address.
	 * @param string $last  Last address.
	 * @return array{0:string, 1:string}|null
	 */
	public static function range_of( $first, $last ) {
		$start = @inet_pton( trim( (string) $first ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		$end   = @inet_pton( trim( (string) $last ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		if ( false === $start || false === $end || strlen( $start ) !== strlen( $end ) ) {
			return null;
		}
		return self::range_of_bin( $start, $end );
	}

	/**
	 * Checks a packed range and cuts IPv6 to 64 bits.
	 *
	 * @param string $start First address (4 or 16 bytes).
	 * @param string $end   Last address.
	 * @return array{0:string, 1:string}|null
	 */
	private static function range_of_bin( $start, $end ) {
		if ( strcmp( $start, $end ) > 0 ) {
			return null;
		}
		if ( 4 === strlen( $start ) ) {
			// Not wider than a /8, not 0.0.0.0/8, 127/8 or the multicast and reserved space.
			if ( $start[0] !== $end[0] || 0 === ord( $start[0] ) || 127 === ord( $start[0] ) || ord( $start[0] ) >= 224 ) {
				return null;
			}
			return array( $start, $end );
		}
		$start = substr( $start, 0, 8 );
		$end   = substr( $end, 0, 8 );
		// Global unicast (2000::/3) only, and not wider than a /16.
		if ( 0x20 !== ( ord( $start[0] ) & 0xE0 ) || substr( $start, 0, 2 ) !== substr( $end, 0, 2 ) ) {
			return null;
		}
		return array( $start, $end );
	}

	/**
	 * Sorts ranges and joins those that overlap or touch.
	 *
	 * @param array<int, array{0:string, 1:string}> $ranges Ranges of one length.
	 * @return array<int, array{0:string, 1:string}>
	 */
	public static function merge( $ranges ) {
		usort(
			$ranges,
			static function ( $a, $b ) {
				return strcmp( $a[0], $b[0] );
			}
		);
		$out = array();
		foreach ( $ranges as $r ) {
			$n = count( $out );
			if ( $n && strcmp( $r[0], self::next( $out[ $n - 1 ][1] ) ) <= 0 && ! self::is_max( $out[ $n - 1 ][1] ) ) {
				if ( strcmp( $r[1], $out[ $n - 1 ][1] ) > 0 ) {
					$out[ $n - 1 ][1] = $r[1];
				}
				continue;
			}
			if ( $n && self::is_max( $out[ $n - 1 ][1] ) ) {
				continue;
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * The next address (big-endian increment); the highest stays the highest.
	 *
	 * @param string $bin Packed.
	 * @return string
	 */
	public static function next( $bin ) {
		for ( $i = strlen( $bin ) - 1; $i >= 0; $i-- ) {
			$v = ord( $bin[ $i ] );
			if ( $v < 255 ) {
				$bin[ $i ] = chr( $v + 1 );
				return $bin;
			}
			$bin[ $i ] = "\0";
		}
		return str_repeat( chr( 255 ), strlen( $bin ) );
	}

	/**
	 * The previous address; the lowest stays the lowest.
	 *
	 * @param string $bin Packed.
	 * @return string
	 */
	public static function prev( $bin ) {
		for ( $i = strlen( $bin ) - 1; $i >= 0; $i-- ) {
			$v = ord( $bin[ $i ] );
			if ( $v > 0 ) {
				$bin[ $i ] = chr( $v - 1 );
				return $bin;
			}
			$bin[ $i ] = chr( 255 );
		}
		return str_repeat( "\0", strlen( $bin ) );
	}

	/**
	 * Is it the highest address of its length?
	 *
	 * @param string $bin Packed.
	 * @return bool
	 */
	private static function is_max( $bin ) {
		return str_repeat( chr( 255 ), strlen( $bin ) ) === $bin;
	}

	/**
	 * Keeps an imported database as the copy in use (one option per provider group), then rebuilds the tables.
	 *
	 * @param array{asn:array<int, array{o:string, 4:array<int, array{0:string, 1:string}>, 6:array<int, array{0:string, 1:string}>}>, rows:int, file:string} $data Imported.
	 * @param string                                                                                                                                         $key  Source key.
	 * @param string                                                                                                                                         $url  Where it came from.
	 */
	public static function store( $data, $key, $url = '' ) {
		$v4 = 0;
		$v6 = 0;
		foreach ( self::providers() as $group => $info ) {
			$raw = array();
			foreach ( $info[1] as $asn ) {
				if ( ! isset( $data['asn'][ $asn ] ) ) {
					continue;
				}
				$row         = $data['asn'][ $asn ];
				$raw[ $asn ] = array(
					'o' => $row['o'],
					4   => bin2hex( implode( '', array_map( 'implode', $row[4] ) ) ),
					6   => bin2hex( implode( '', array_map( 'implode', $row[6] ) ) ),
				);
				$v4         += count( $row[4] );
				$v6         += count( $row[6] );
			}
			update_option( self::RAW . $group, $raw, false );
		}
		self::set_state(
			array(
				'updated' => time(),
				'checked' => time(),
				'source'  => $key,
				'file'    => '' !== $data['file'] ? $data['file'] : basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
				'rows'    => (int) $data['rows'],
				'asns'    => count( $data['asn'] ),
				'v4'      => $v4,
				'v6'      => $v6,
				'error'   => '',
				'fails'   => 0,
			)
		);
		self::build();
	}

	/**
	 * The ranges of a group from the copy in use: ASN => [org, IPv4 ranges, IPv6 ranges].
	 *
	 * @param string $group Group key.
	 * @return array<int, array{o:string, 4:array<int, array{0:string, 1:string}>, 6:array<int, array{0:string, 1:string}>}>
	 */
	public static function raw( $group ) {
		$raw = get_option( self::RAW . $group, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $asn => $row ) {
			if ( ! is_array( $row ) || ! self::valid_asn( (int) $asn ) ) {
				continue;
			}
			$out[ (int) $asn ] = array(
				'o' => isset( $row['o'] ) ? (string) $row['o'] : '',
				4   => self::unpack_ranges( isset( $row[4] ) ? (string) $row[4] : '', 4 ),
				6   => self::unpack_ranges( isset( $row[6] ) ? (string) $row[6] : '', 8 ),
			);
		}
		return $out;
	}

	/**
	 * Hex of packed [start, end] pairs back to ranges.
	 *
	 * @param string $hex Hex.
	 * @param int    $len Bytes per address.
	 * @return array<int, array{0:string, 1:string}>
	 */
	private static function unpack_ranges( $hex, $len ) {
		if ( '' === $hex || ! ctype_xdigit( $hex ) || 0 !== strlen( $hex ) % ( 4 * $len ) ) {
			return array();
		}
		$bin = (string) hex2bin( $hex );
		$out = array();
		for ( $i = 0, $n = strlen( $bin ); $i < $n; $i += 2 * $len ) {
			$out[] = array( substr( $bin, $i, $len ), substr( $bin, $i + $len, $len ) );
		}
		return $out;
	}

	/* ---------- The lookup tables ---------- */

	/**
	 * The ranges never counted, whatever the lists say: the allow list's CIDRs, "Always allowed IPs", the trusted
	 * proxies, the server's own addresses, and the official addresses of the search engines, AI search services
	 * and CDNs (their crawlers and edges run in some of these networks, e.g. OpenAI's in Microsoft's).
	 *
	 * @param string[] $allow CIDRs of the allow list.
	 * @return array{4:array<int, array{0:string, 1:string}>, 6:array<int, array{0:string, 1:string}>}
	 */
	public static function excluded( $allow ) {
		$s      = PNCP_Options::get();
		$ranges = array_merge(
			(array) $allow,
			PNCP_Options::parse_list( (string) $s['allow_ips'] ),
			PNCP_Options::parse_list( (string) $s['trusted_proxies'] ),
			PNCP_Server_Ips::ips()
		);
		foreach ( array( 'google', 'bing', 'apple', 'duckduckgo', 'openai_search', 'openai_user', 'perplexity_bot', 'perplexity_user', 'anthropic', 'duckassist', 'mistral_user', 'cloudflare', 'bunny' ) as $list ) {
			$ranges = array_merge( $ranges, PNCP_Ip::list_of( $list ), PNCP_Ip::extra_ranges( $list ) );
		}
		$ranges = (array) apply_filters( 'pncp_asn_excluded_ranges', $ranges );
		$out    = array(
			4 => array(),
			6 => array(),
		);
		foreach ( $ranges as $range ) {
			$range = trim( (string) $range );
			if ( '' === $range ) {
				continue;
			}
			$r = self::exclusion_range( $range );
			if ( null !== $r ) {
				$fam           = 4 === strlen( $r[0] ) ? 4 : 6;
				$out[ $fam ][] = $r;
			}
		}
		$out[4] = self::merge( $out[4] );
		$out[6] = self::merge( $out[6] );
		return $out;
	}

	/**
	 * An address or CIDR of an exclusion as a range (IPv6: the /64s it touches; IPv4-mapped as IPv4).
	 *
	 * @param string $range Address or CIDR.
	 * @return array{0:string, 1:string}|null
	 */
	private static function exclusion_range( $range ) {
		$parts = explode( '/', $range, 2 );
		$bin   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		if ( false === $bin ) {
			return null;
		}
		$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : strlen( $bin ) * 8;
		if ( 16 === strlen( $bin ) && 0 === strpos( $bin, str_repeat( "\0", 10 ) . chr( 255 ) . chr( 255 ) ) ) {
			$bin  = substr( $bin, 12 );
			$bits = max( 0, $bits - 96 );
		}
		if ( $bits > strlen( $bin ) * 8 ) {
			return null;
		}
		$start = $bin;
		$end   = $bin;
		for ( $i = 0, $len = strlen( $bin ); $i < $len; $i++ ) {
			$keep        = max( 0, min( 8, $bits - $i * 8 ) );
			$mask        = ( 0xFF << ( 8 - $keep ) ) & 0xFF;
			$start[ $i ] = chr( ord( $bin[ $i ] ) & $mask );
			$end[ $i ]   = chr( ord( $start[ $i ] ) | ( ~$mask & 0xFF ) );
		}
		return 16 === strlen( $start ) ? array( substr( $start, 0, 8 ), substr( $end, 0, 8 ) ) : array( $start, $end );
	}

	/**
	 * Takes the excluded ranges out of sorted, non-overlapping ranges.
	 *
	 * @param array<int, array{0:string, 1:string, 2:int}> $ranges  Ranges with their provider.
	 * @param array<int, array{0:string, 1:string}>        $exclude Sorted, merged.
	 * @return array<int, array{0:string, 1:string, 2:int}>
	 */
	public static function subtract( $ranges, $exclude ) {
		if ( ! $exclude ) {
			return $ranges;
		}
		$out = array();
		$j   = 0;
		$m   = count( $exclude );
		foreach ( $ranges as $r ) {
			while ( $j < $m && strcmp( $exclude[ $j ][1], $r[0] ) < 0 ) {
				++$j; // Exclusions entirely before this range.
			}
			$start = $r[0];
			$k     = $j;
			$whole = false;
			while ( $k < $m && strcmp( $exclude[ $k ][0], $r[1] ) <= 0 ) {
				if ( strcmp( $exclude[ $k ][0], $start ) > 0 ) {
					$out[] = array( $start, self::prev( $exclude[ $k ][0] ), $r[2] );
				}
				if ( strcmp( $exclude[ $k ][1], $r[1] ) >= 0 ) {
					$whole = true; // The rest of the range is excluded.
					break;
				}
				$start = self::next( $exclude[ $k ][1] );
				++$k;
			}
			if ( ! $whole ) {
				$out[] = array( $start, $r[1], $r[2] );
			}
		}
		return $out;
	}

	/**
	 * Rebuilds the lookup tables from the copy in use and the settings (the groups chosen, the allow list and
	 * the automatic exclusions). With the option off, or no copy yet, there are no tables.
	 *
	 * @return int Number of records.
	 */
	public static function build() {
		$s = self::settings();
		if ( empty( $s['enabled'] ) ) {
			self::drop_tables();
			return 0;
		}
		list( $allow_asn, $allow_cidr ) = self::parse_allow( (string) $s['allow'] );
		$providers                      = self::providers();
		$table                          = array(); // Provider id => [asn, group, org, name].
		$all                            = array(
			4 => array(),
			6 => array(),
		);
		foreach ( self::groups() as $group ) {
			if ( ! isset( $providers[ $group ] ) ) {
				continue;
			}
			foreach ( self::raw( $group ) as $asn => $row ) {
				if ( isset( $allow_asn[ $asn ] ) || ! in_array( $asn, $providers[ $group ][1], true ) || count( $table ) >= 255 ) {
					continue;
				}
				$id           = count( $table ) + 1;
				$table[ $id ] = array( $asn, $group, $row['o'], $providers[ $group ][0] );
				foreach ( array( 4, 6 ) as $fam ) {
					foreach ( $row[ $fam ] as $r ) {
						$all[ $fam ][] = array( $r[0], $r[1], $id );
					}
				}
			}
		}
		$exclude = self::excluded( $allow_cidr );
		$tables  = array();
		$map4    = str_repeat( "\0", 8192 );
		$map6    = array();
		$records = 0;
		foreach ( array( 4, 6 ) as $fam ) {
			$ranges = self::subtract( self::flatten( $all[ $fam ] ), $exclude[ $fam ] );
			$glen   = 4 === $fam ? 1 : 2; // Bytes of the group key.
			foreach ( $ranges as $r ) {
				// Split at the groups' edges (a range never spans more than a /8 or a /16, see range_of_bin()).
				$start = $r[0];
				while ( true ) {
					$group_end = substr( $start, 0, $glen ) . str_repeat( chr( 255 ), strlen( $start ) - $glen );
					$end       = strcmp( $r[1], $group_end ) <= 0 ? $r[1] : $group_end;
					$key       = bin2hex( substr( $start, 0, $glen ) );
					if ( ! isset( $tables[ $fam ][ $key ] ) ) {
						$tables[ $fam ][ $key ] = '';
					}
					$tables[ $fam ][ $key ] .= substr( $start, $glen, 4 === $fam ? 3 : 6 ) . substr( $end, $glen, 4 === $fam ? 3 : 6 ) . chr( $r[2] );
					++$records;
					// The prefilter: IPv4 per /16, IPv6 per value of the third byte in its group.
					for ( $b = ord( $start[ $glen ] ), $last = ord( $end[ $glen ] ); $b <= $last; $b++ ) {
						if ( 4 === $fam ) {
							$pos               = ( ord( $start[0] ) << 8 ) | $b;
							$map4[ $pos >> 3 ] = chr( ord( $map4[ $pos >> 3 ] ) | ( 0x80 >> ( $pos & 7 ) ) );
						} else {
							if ( ! isset( $map6[ $key ] ) ) {
								$map6[ $key ] = str_repeat( "\0", 32 );
							}
							$map6[ $key ][ $b >> 3 ] = chr( ord( $map6[ $key ][ $b >> 3 ] ) | ( 0x80 >> ( $b & 7 ) ) );
						}
					}
					if ( strcmp( $end, $r[1] ) >= 0 ) {
						break;
					}
					$start = self::next( $end );
				}
			}
		}
		// The new tables under a new stamp: a request that still has the old index reads the old tables, which
		// are removed after the new index is in place.
		$stamp = substr( md5( uniqid( '', true ) ), 0, 8 );
		$names = array();
		foreach ( $tables as $fam => $groups ) {
			foreach ( $groups as $key => $bin ) {
				$name           = self::TABLE . $stamp . '_' . $fam . '_' . $key;
				$names[ $name ] = true;
				update_option( $name, bin2hex( $bin ), false );
			}
		}
		$old = self::index();
		update_option(
			self::INDEX,
			array(
				's'  => $stamp,
				'm4' => bin2hex( $map4 ),
				'm6' => array_map( 'bin2hex', $map6 ),
				'p'  => $table,
			),
			true
		);
		self::drop_tables( isset( $old['s'] ) ? (string) $old['s'] : '', $stamp );
		self::set_state(
			array(
				'built'   => time(),
				'records' => $records,
			)
		);
		self::forget();
		return $records;
	}

	/**
	 * Sorts ranges with their provider and makes them non-overlapping (where two overlap, the first one keeps the
	 * overlap: e.g. a provider's /16 and a customer's own network inside it).
	 *
	 * @param array<int, array{0:string, 1:string, 2:int}> $ranges Ranges.
	 * @return array<int, array{0:string, 1:string, 2:int}>
	 */
	public static function flatten( $ranges ) {
		usort(
			$ranges,
			static function ( $a, $b ) {
				$c = strcmp( $a[0], $b[0] );
				return 0 !== $c ? $c : strcmp( $b[1], $a[1] ); // The wider one first.
			}
		);
		$out = array();
		foreach ( $ranges as $r ) {
			$n = count( $out );
			if ( $n ) {
				$last = $out[ $n - 1 ];
				if ( strcmp( $r[0], $last[1] ) <= 0 ) {
					if ( strcmp( $r[1], $last[1] ) <= 0 || self::is_max( $last[1] ) ) {
						continue; // Inside the previous one.
					}
					$r[0] = self::next( $last[1] );
				}
				if ( $r[2] === $last[2] && self::next( $last[1] ) === $r[0] ) {
					$out[ $n - 1 ][1] = $r[1]; // Continues the previous one, same provider.
					continue;
				}
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * Removes the lookup tables: all of them, or those of one stamp but not those of another.
	 *
	 * @param string $stamp Only this stamp's ('' = every stamp).
	 * @param string $keep  Never this stamp's.
	 */
	public static function drop_tables( $stamp = '', $keep = '' ) {
		global $wpdb;
		$like = $wpdb->esc_like( self::TABLE . ( '' !== $stamp ? $stamp . '_' : '' ) ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin / cron only: the names of the tables to delete.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $like ) );
		foreach ( (array) $names as $name ) {
			if ( '' === $keep || 0 !== strpos( (string) $name, self::TABLE . $keep . '_' ) ) {
				delete_option( (string) $name );
			}
		}
		if ( '' === $stamp && '' === $keep ) {
			delete_option( self::INDEX );
		}
		self::forget();
	}

	/**
	 * Forgets this request's copies.
	 */
	public static function forget() {
		self::$memo      = array();
		self::$tables    = array();
		self::$settings  = null;
		self::$index     = null;
		self::$providers = null;
	}

	/**
	 * The index (autoloaded; empty when there is none).
	 *
	 * @return array<string, mixed>
	 */
	public static function index() {
		if ( null === self::$index ) {
			$index       = self::autoloaded( self::INDEX );
			self::$index = is_array( $index ) && isset( $index['s'], $index['m4'], $index['p'] ) ? $index : array();
		}
		return self::$index;
	}

	/* ---------- Lookups ---------- */

	/**
	 * Which provider's network an address is in, from the tables in use (also when the option is off but tables are
	 * left, e.g. for the log). Null when none.
	 *
	 * @param string $ip IP.
	 * @return array{asn:int, org:string, group:string, label:string}|null
	 */
	public static function lookup( $ip ) {
		$ip = (string) $ip;
		if ( array_key_exists( $ip, self::$memo ) ) {
			return self::$memo[ $ip ];
		}
		if ( count( self::$memo ) > 500 ) {
			self::$memo = array(); // A long CLI or cron run: keep it small.
		}
		self::$memo[ $ip ] = self::find( $ip );
		return self::$memo[ $ip ];
	}

	/**
	 * The lookup itself.
	 *
	 * @param string $ip IP.
	 * @return array{asn:int, org:string, group:string, label:string}|null
	 */
	private static function find( $ip ) {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid value = false.
		if ( false === $bin ) {
			return null;
		}
		if ( 16 === strlen( $bin ) && 0 === strpos( $bin, str_repeat( "\0", 10 ) . chr( 255 ) . chr( 255 ) ) ) {
			$bin = substr( $bin, 12 ); // IPv4-mapped.
		}
		$index = self::index();
		if ( ! $index ) {
			return null;
		}
		if ( 4 === strlen( $bin ) ) {
			$pos = ( ord( $bin[0] ) << 8 ) | ord( $bin[1] );
			$map = (string) $index['m4'];
			// The /16 map, as hex: four bits per digit, the highest bit first.
			if ( 16384 !== strlen( $map ) || 0 === ( hexdec( $map[ $pos >> 2 ] ) & ( 8 >> ( $pos & 3 ) ) ) ) {
				return null;
			}
			$fam  = 4;
			$key  = bin2hex( $bin[0] );
			$part = substr( $bin, 1, 3 );
			$rec  = self::REC4;
		} else {
			$key = bin2hex( substr( $bin, 0, 2 ) );
			$map = isset( $index['m6'][ $key ] ) ? (string) $index['m6'][ $key ] : '';
			$b   = ord( $bin[2] );
			if ( 64 !== strlen( $map ) || 0 === ( hexdec( $map[ $b >> 2 ] ) & ( 8 >> ( $b & 3 ) ) ) ) {
				return null;
			}
			$fam  = 6;
			$part = substr( $bin, 2, 6 );
			$rec  = self::REC6;
		}
		$data = self::table( (string) $index['s'], $fam, $key );
		$half = intdiv( $rec - 1, 2 );
		$n    = (int) ( strlen( $data ) / $rec );
		// The last record that starts at or before the address.
		$lo = 0;
		$hi = $n - 1;
		$at = -1;
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( strcmp( substr( $data, $mid * $rec, $half ), $part ) <= 0 ) {
				$at = $mid;
				$lo = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}
		if ( $at < 0 || strcmp( $part, substr( $data, $at * $rec + $half, $half ) ) > 0 ) {
			return null;
		}
		$id = ord( $data[ $at * $rec + $rec - 1 ] );
		if ( ! isset( $index['p'][ $id ] ) || ! is_array( $index['p'][ $id ] ) ) {
			return null;
		}
		list( $asn, $group, $org, $label ) = array_pad( array_values( $index['p'][ $id ] ), 4, '' );
		return array(
			'asn'   => (int) $asn,
			'org'   => (string) $org,
			'group' => (string) $group,
			'label' => '' !== (string) $label ? (string) $label : (string) $org,
		);
	}

	/**
	 * One lookup table, binary: from this request's copy, the object cache or APCu, else the database (once,
	 * then kept in the store).
	 *
	 * @param string $stamp Stamp of the index.
	 * @param int    $fam   4 or 6.
	 * @param string $key   Group key (hex).
	 * @return string
	 */
	private static function table( $stamp, $fam, $key ) {
		$name = self::TABLE . $stamp . '_' . $fam . '_' . $key;
		if ( isset( self::$tables[ $name ] ) ) {
			return self::$tables[ $name ];
		}
		$explaining = class_exists( 'PNCP_Bots', false ) && PNCP_Bots::explaining();
		$ext        = wp_using_ext_object_cache();
		$apcu       = ! $ext && PNCP_Log::apcu_ok();
		$data       = false;
		if ( $ext ) {
			$data = wp_cache_get( $name, 'pncp' );
		} elseif ( $apcu ) {
			$data = apcu_fetch( PNCP_Log::apcu_key( $name ) );
		}
		if ( ! is_string( $data ) ) {
			$hex  = get_option( $name, '' );
			$data = is_string( $hex ) && '' !== $hex && ctype_xdigit( $hex ) && 0 === strlen( $hex ) % 2 ? (string) hex2bin( $hex ) : '';
			if ( ! $explaining ) {
				if ( $ext ) {
					wp_cache_set( $name, $data, 'pncp', DAY_IN_SECONDS );
				} elseif ( $apcu ) {
					apcu_store( PNCP_Log::apcu_key( $name ), $data, DAY_IN_SECONDS );
				}
			}
		}
		self::$tables[ $name ] = $data;
		return $data;
	}

	/**
	 * The visitor's provider for the checks: as lookup(), but only with the option on, never for a signed-in
	 * user, and never for an address on an official list (checked when the tables were built). '' when none.
	 *
	 * @param string $ip IP.
	 * @return string e.g. "Hetzner (AS24940)".
	 */
	public static function name( $ip ) {
		$hit = self::match( $ip );
		return null === $hit ? '' : $hit['label'] . ' (AS' . $hit['asn'] . ')';
	}

	/**
	 * As name(), the whole result.
	 *
	 * @param string $ip IP.
	 * @return array{asn:int, org:string, group:string, label:string}|null
	 */
	public static function match( $ip ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || '' === (string) $ip ) {
			return null;
		}
		$explaining = class_exists( 'PNCP_Bots', false ) && PNCP_Bots::explaining();
		// As PNCP_Bots::check() reads it (get_current_user_id()): the user is known by the time a request is checked.
		if ( ! $explaining && function_exists( 'is_user_logged_in' ) && did_action( 'plugins_loaded' ) && is_user_logged_in() ) {
			return null;
		}
		return self::lookup( $ip );
	}

	/**
	 * The stricter page limit (PNCP_Bots::check(), "count as suspicious"): one counter with data centers, at the
	 * lower of the two limits.
	 *
	 * @param array<string, int> $stricter The stricter limits so far.
	 * @param string             $ip       IP.
	 * @return array<string, int>
	 */
	public static function stricter( $stricter, $ip ) {
		$s = self::settings();
		if ( 'limit' !== $s['action'] || (int) $s['limit'] <= 0 || null === self::match( $ip ) ) {
			return $stricter;
		}
		$limit                       = (int) $s['limit'];
		$stricter['rate_datacenter'] = isset( $stricter['rate_datacenter'] ) ? min( (int) $stricter['rate_datacenter'], $limit ) : $limit;
		return $stricter;
	}

	/**
	 * "Block on content pages": a page or a search (not a feed, a static file or the site's metadata) from a
	 * chosen provider's network.
	 *
	 * @param string $context page | search | rest | graphql | sitemap.
	 * @param string $ip      IP.
	 * @return bool
	 */
	public static function blocks( $context, $ip ) {
		return in_array( $context, array( 'page', 'search' ), true ) && 'block' === self::settings()['action'] && null !== self::match( $ip );
	}

	/**
	 * The provider of an address for the admin's views ('' when none or no tables): "Hetzner · AS24940".
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function describe( $ip ) {
		$ip = PNCP_Ip::normalize( (string) $ip );
		if ( '' === $ip ) {
			return '';
		}
		$hit = self::lookup( $ip );
		return null === $hit ? '' : $hit['label'] . ' · AS' . $hit['asn'];
	}
}
