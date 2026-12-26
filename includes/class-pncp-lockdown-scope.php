<?php
/**
 * 3.14.0 Lockdown: a lock of chosen parts only (advanced, off by default). By default the lock freezes everything,
 * as before. The owner may instead choose the parts that are frozen: plugins, themes and updates; users and roles;
 * settings and the look of the site; editing code files and uploading code; WooCommerce payment settings. With a
 * lock of chosen parts, administrators keep everything that is not frozen (content, for example). The choice is
 * signed with the lock's state (PNCP_Lockdown::scope()), so it cannot be changed in the database, and it can only
 * be changed while the site is unlocked for good, with a code from the app.
 *
 * Always kept, whatever is chosen: ScrapeLock itself (its settings, the lock, its files), the email address and
 * password of staff accounts, password resets and application passwords of staff.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * What a lock of chosen parts freezes.
 */
final class PNCP_Lockdown_Scope {

	/**
	 * The parts that can be chosen.
	 */
	const GROUPS = array( 'plugins', 'users', 'settings', 'files', 'payments' );

	/**
	 * The names of the parts, for the Lockdown tab.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'plugins'  => __( 'Plugins, themes and updates (installing, activating, switching, updating, deleting)', 'scrapelock' ),
			'users'    => __( 'Users and roles (new accounts, role changes, who may register)', 'scrapelock' ),
			'settings' => __( 'Settings and the look of the site (settings pages, site address, Customizer, menus, widgets, Site Editor templates, import and export)', 'scrapelock' ),
			'files'    => __( 'Code files (the plugin and theme file editors, and uploading PHP or other code files)', 'scrapelock' ),
			'payments' => __( 'WooCommerce payment settings (payment methods and bank accounts)', 'scrapelock' ),
		);
	}

	/**
	 * Is this part frozen while the site is locked? Always true with the default lock (everything).
	 *
	 * @param string $group A part of GROUPS.
	 * @return bool
	 */
	public static function frozen( $group ) {
		$scope = PNCP_Lockdown::scope();
		return null === $scope || in_array( (string) $group, $scope, true );
	}

	/**
	 * Only known parts, in their order.
	 *
	 * @param mixed $groups Posted or stored parts.
	 * @return string[]
	 */
	public static function sanitize( $groups ) {
		$groups = is_array( $groups ) ? array_map( 'strval', $groups ) : array();
		return array_values( array_intersect( self::GROUPS, $groups ) );
	}

	/**
	 * The capabilities a part takes away from administrators while locked.
	 *
	 * @param string $group Part.
	 * @return string[]
	 */
	public static function caps( $group ) {
		$caps = array(
			'plugins'  => array( 'activate_plugins', 'install_plugins', 'update_plugins', 'delete_plugins', 'install_themes', 'update_themes', 'delete_themes', 'switch_themes', 'update_core', 'update_languages', 'install_languages', 'manage_network_plugins', 'manage_network_themes', 'resume_plugins', 'resume_themes' ),
			'users'    => array( 'create_users', 'edit_users', 'promote_users', 'delete_users', 'remove_users', 'add_users', 'manage_network_users' ),
			'settings' => array( 'manage_options', 'edit_theme_options', 'customize', 'import', 'export', 'manage_network_options', 'manage_network', 'manage_sites', 'create_sites', 'delete_sites', 'upgrade_network', 'setup_network', 'export_others_personal_data', 'erase_others_personal_data' ),
			'files'    => array( 'edit_plugins', 'edit_themes', 'edit_files', 'unfiltered_upload' ),
			'payments' => array(),
		);
		return isset( $caps[ $group ] ) ? $caps[ $group ] : array();
	}

	/**
	 * With a lock of chosen parts: is any of these capabilities (the one asked for and the ones it needs) in a
	 * frozen part?
	 *
	 * @param string[] $check Capabilities.
	 * @return bool
	 */
	public static function refuses( $check ) {
		foreach ( self::GROUPS as $group ) {
			if ( self::frozen( $group ) && array() !== array_intersect( $check, self::caps( $group ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The part a protected option belongs to ('always': ScrapeLock's own, frozen whatever is chosen).
	 *
	 * @param string $option Option.
	 * @return string
	 */
	public static function option_group( $option ) {
		global $wpdb;
		$option = (string) $option;
		// 3.14.0 review fix: and every other protected option of ScrapeLock's own (pncp_…, the settings of the 3.14.0
		// features): its protection is part of every lock, as its main settings.
		if ( in_array( $option, array( PNCP_OPTION, PNCP_Edge::CONFIG, PNCP_Bunny::CONFIG, PNCP_Lockdown::OPTION ), true ) || 0 === strpos( $option, 'pncp_' ) ) {
			return 'always';
		}
		if ( in_array( $option, array( 'active_plugins', 'template', 'stylesheet', 'active_sitewide_plugins' ), true ) ) {
			return 'plugins';
		}
		if ( in_array( $option, array( 'default_role', 'users_can_register', 'site_admins', 'registration', $wpdb->get_blog_prefix() . 'user_roles' ), true ) ) {
			return 'users';
		}
		if ( in_array( $option, self::payment_options(), true ) ) {
			return 'payments';
		}
		return 'settings';
	}

	/**
	 * Is this protected option kept while locked?
	 *
	 * @param string $option Option.
	 * @return bool
	 */
	public static function option_frozen( $option ) {
		$group = self::option_group( (string) $option );
		return 'always' === $group || self::frozen( $group );
	}

	/**
	 * WooCommerce's payment options. Filter pncp_lockdown_payment_options adds those of other payment plugins.
	 *
	 * @return string[]
	 */
	public static function payment_options() {
		$names = array( 'woocommerce_bacs_accounts', 'woocommerce_bacs_settings', 'woocommerce_cheque_settings', 'woocommerce_cod_settings', 'woocommerce_paypal_settings', 'woocommerce_gateway_order' );
		/**
		 * Filters the options that belong to "WooCommerce payment settings" in a lock of chosen parts.
		 *
		 * @param string[] $names Option names.
		 */
		$more = apply_filters( 'pncp_lockdown_payment_options', $names );
		return array_values( array_unique( array_merge( $names, array_filter( array_map( 'strval', is_array( $more ) ? $more : array() ), 'strlen' ) ) ) );
	}

	/**
	 * Plugins not frozen: they may be activated and deactivated, but ScrapeLock itself stays active while locked.
	 *
	 * @param mixed  $value     New value.
	 * @param mixed  $old_value Old value.
	 * @param string $option    Option.
	 * @return mixed
	 */
	public static function keep_own_plugin( $value, $old_value, $option ) {
		$own = plugin_basename( PNCP_FILE );
		if ( 'active_plugins' === $option && is_array( $old_value ) && in_array( $own, $old_value, true ) ) {
			$value = is_array( $value ) ? array_values( $value ) : array();
			if ( ! in_array( $own, $value, true ) ) {
				$value[] = $own;
				PNCP_Lockdown_Activity::note( 'deactivate:' . $own );
			}
		} elseif ( 'active_sitewide_plugins' === $option && is_array( $old_value ) && isset( $old_value[ $own ] ) ) {
			$value = is_array( $value ) ? $value : array();
			if ( ! isset( $value[ $own ] ) ) {
				$value[ $own ] = $old_value[ $own ];
				PNCP_Lockdown_Activity::note( 'deactivate:' . $own );
			}
		}
		return $value;
	}

	/**
	 * Is this a name of a file that a web server may run as code (also with a second extension, file.php.jpg)?
	 *
	 * @param string $name File name.
	 * @return bool
	 */
	public static function code_name( $name ) {
		$name = strtolower( wp_basename( (string) $name ) );
		return (bool) preg_match( '/\.(php\d?|phtml|phar|pht|phps|pgif|shtml|cgi|pl|py|sh|asp|aspx|jsp)(\.|$)/', $name ) || in_array( $name, array( '.htaccess', '.user.ini', 'php.ini', 'web.config' ), true );
	}

	/**
	 * While locked (code files frozen): no upload of a code file through WordPress, by anybody (media library,
	 * forms of other plugins that use WordPress's upload handling).
	 *
	 * @param array<string, mixed> $file The upload.
	 * @return array<string, mixed>
	 */
	public static function refuse_code_upload( $file ) {
		if ( ! is_array( $file ) || ! isset( $file['name'] ) || ! self::code_name( (string) $file['name'] ) || ! PNCP_Lockdown::is_locked() || ! self::frozen( 'files' ) ) {
			return $file;
		}
		PNCP_Lockdown_Activity::note( 'upload:' . sanitize_file_name( (string) $file['name'] ) );
		$file['error'] = __( 'This site is locked: code files (PHP and similar) cannot be uploaded until it is unlocked on the Lockdown page.', 'scrapelock' );
		return $file;
	}

	/**
	 * A lock where plugins, themes and updates are not frozen: after an update the file check takes a new
	 * fingerprint instead of reporting the updated files.
	 */
	public static function updated_while_locked() {
		if ( PNCP_Lockdown::is_locked() && ! self::frozen( 'plugins' ) ) {
			PNCP_Integrity::mark_stale();
		}
	}

	/**
	 * 3.14.3: a lock where code files are not frozen: a plugin or theme file is being saved in the editor by an
	 * account that may: the file check then takes a new fingerprint too. WordPress has no hook after the save, so
	 * at the end of the request.
	 */
	public static function edited_while_locked() {
		if ( PNCP_Lockdown::is_locked() && ! self::frozen( 'files' ) && ( current_user_can( 'edit_plugins' ) || current_user_can( 'edit_themes' ) ) ) {
			add_action( 'shutdown', array( 'PNCP_Integrity', 'mark_stale' ), 0, 0 );
		}
	}
}
