<?php
/**
 * 3.14.4: the hooks of classes a visitor's request does not run, without loading those classes.
 *
 * Each method adds exactly the hooks that the class's own init() adds on a request that is not wp-admin, a scheduled
 * event or WP-CLI, in the same order. The callbacks name the class as text, so its file is read only if the hook
 * runs. When an init() changes, change its method here too (tests/t_3144_cleanup.php compares them).
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

final class PNCP_Lazy {

	/**
	 * PNCP_Geo::init().
	 */
	public static function geo() {
		add_action( PNCP_Ip::CRON, array( 'PNCP_Geo', 'maybe_refresh' ), 20 );
		add_action( 'update_option_' . PNCP_OPTION, array( 'PNCP_Geo', 'settings_saved' ), 10, 2 );
	}

	/**
	 * PNCP_Attack_Report::init().
	 */
	public static function attack_report() {
		add_action( 'admin_post_pncp_attack_export', array( 'PNCP_Attack_Report', 'handle_export' ) );
		add_action( 'admin_post_pncp_attack_block', array( 'PNCP_Attack_Report', 'handle_block' ) );
		add_action( 'admin_post_pncp_attack_report_send', array( 'PNCP_Attack_Report', 'handle_send' ) );
		add_action( 'pncp_attack_report_weekly', array( 'PNCP_Attack_Report', 'send_weekly' ) );
		add_action( 'wp_dashboard_setup', array( 'PNCP_Attack_Report', 'register_widget' ) );
		add_action( 'admin_enqueue_scripts', array( 'PNCP_Attack_Report', 'assets' ) );
		add_action( 'update_option_' . PNCP_OPTION, array( 'PNCP_Attack_Report', 'sync_schedule' ), 20, 0 );
		add_action( 'add_option_' . PNCP_OPTION, array( 'PNCP_Attack_Report', 'sync_schedule' ), 20, 0 );
		add_action( 'admin_init', array( 'PNCP_Attack_Report', 'sync_schedule' ), 20, 0 );
	}

	/**
	 * PNCP_Self_Check::init().
	 */
	public static function self_check() {
		add_action( 'http_api_curl', array( 'PNCP_Self_Check', 'curl_resolve' ), 10, 3 );
		add_filter( 'pre_http_request', array( 'PNCP_Self_Check', 'route_request' ), 1000, 3 );
		add_action( 'wp_ajax_pncp_selfcheck', array( 'PNCP_Self_Check', 'ajax' ) );
	}

	/**
	 * PNCP_Ai_Search_List::init().
	 */
	public static function ai_search_list() {
		add_action( 'admin_post_pncp_ai_search_list', array( 'PNCP_Ai_Search_List', 'handle' ) );
		add_action( 'admin_notices', array( 'PNCP_Ai_Search_List', 'render_result_notice' ) );
	}

	/**
	 * PNCP_Alerts::init().
	 */
	public static function alerts() {
		add_filter( 'cron_schedules', array( 'PNCP_Alerts', 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- As in PNCP_Alerts::init().
		add_action( 'pncp_alerts_tick', array( 'PNCP_Alerts', 'tick' ) );
		add_action( 'pncp_alerts_send', array( 'PNCP_Alerts', 'process' ) );
		PNCP_Defer::handle( 'alerts', array( 'PNCP_Alerts', 'store_deferred' ) );
		add_action( 'pncp_alert', array( 'PNCP_Alerts', 'notify' ), 10, 4 );
		add_action( 'update_option_' . PNCP_Options::EMERGENCY_OPTION, array( 'PNCP_Alerts', 'on_emergency' ), 10, 2 );
		add_action( 'add_option_' . PNCP_Options::EMERGENCY_OPTION, array( 'PNCP_Alerts', 'on_emergency_added' ), 10, 2 );
		add_action( PNCP_Surge::MAIL_ALERT, array( 'PNCP_Alerts', 'on_surge' ), 20, 2 );
		add_action( 'update_option_' . PNCP_Login::LOCKS_OPTION, array( 'PNCP_Alerts', 'on_locks' ), 10, 2 );
		add_action( 'add_option_' . PNCP_Login::LOCKS_OPTION, array( 'PNCP_Alerts', 'on_locks_added' ), 10, 2 );
		add_action( 'update_site_option_' . PNCP_Lockdown::LOG_OPTION, array( 'PNCP_Alerts', 'on_lockdown_log' ), 10, 3 );
		add_action( 'add_site_option_' . PNCP_Lockdown::LOG_OPTION, array( 'PNCP_Alerts', 'on_lockdown_log_added' ), 10, 2 );
		add_action( 'update_option_' . PNCP_OPTION, array( 'PNCP_Alerts', 'on_settings' ), 10, 2 );
		add_action( 'deactivate_' . plugin_basename( PNCP_FILE ), array( 'PNCP_Alerts', 'on_deactivate' ), 20 );
	}
}
