<?php
/**
 * Plugin Name:       W3NetLab Debug Log Console
 * Description:       Temporarily enable hidden debug logging, auto-disable it, and inspect complete log entries from the dashboard.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            W3NetLab
 * Author URI:        https://w3netlab.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       w3netlab-debug-log-console
 * Network:           true
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WDLC_VERSION', '1.2.0' );
define( 'WDLC_FILE', __FILE__ );
define( 'WDLC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WDLC_URL', plugin_dir_url( __FILE__ ) );

require_once WDLC_PATH . 'includes/class-wdlc-config-manager.php';
require_once WDLC_PATH . 'includes/class-wdlc-log-manager.php';
require_once WDLC_PATH . 'includes/class-wdlc-log-cleaner.php';
require_once WDLC_PATH . 'includes/class-wdlc-admin.php';

/**
 * Main plugin bootstrap.
 */
final class WDLC_Plugin {

	const AUTO_DISABLE_OPTION       = 'wdlc_auto_disable_at';
	const AUTO_DISABLE_ERROR_OPTION = 'wdlc_auto_disable_error';
	const ENABLE_VERIFY_OPTION      = 'wdlc_enable_verification_pending';

	/**
	 * Register plugin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		WDLC_Admin::init();
		WDLC_Log_Cleaner::init();

		add_action( 'init', array( __CLASS__, 'maybe_enforce_expiration' ), 1 );
		add_action( 'wdlc_auto_disable_debug', array( __CLASS__, 'auto_disable_debug' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WDLC_FILE ), array( __CLASS__, 'plugin_action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( WDLC_FILE ), array( __CLASS__, 'plugin_action_links' ) );
	}

	/**
	 * Clear stale activation state and restart the clean-up of old logs.
	 *
	 * @return void
	 */
	public static function activate() {
		self::delete_auto_disable_error();
		self::delete_enable_verification();
		WDLC_Log_Cleaner::schedule();
	}

	/**
	 * Add the plugin action link.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array
	 */
	public static function plugin_action_links( $links ) {
		$url = is_multisite()
			? network_admin_url( 'settings.php?page=' . WDLC_Admin::PAGE_SLUG )
			: admin_url( 'tools.php?page=' . WDLC_Admin::PAGE_SLUG );

		$settings_link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Settings', 'w3netlab-debug-log-console' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Disable logging and remove the managed configuration.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::clear_auto_disable_event();
		self::delete_auto_disable_at();
		self::delete_auto_disable_error();
		self::delete_enable_verification();
		WDLC_Log_Cleaner::unschedule();

		WDLC_Config_Manager::remove_managed_block();
	}

	/**
	 * Enforce an overdue automatic shutoff.
	 *
	 * @return void
	 */
	public static function maybe_enforce_expiration() {
		// Visitors' requests need no database query while nothing is being logged.
		if ( ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) && ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		$expires_at = self::get_auto_disable_at();

		if ( $expires_at <= 0 ) {
			$session    = WDLC_Log_Manager::get_session_times();
			$expires_at = $session['expires'];
		}

		if ( $expires_at <= 0 || $expires_at > time() ) {
			return;
		}

		if ( ! WDLC_Log_Manager::is_debug_enabled() ) {
			self::clear_auto_disable_event();
			self::delete_auto_disable_at();
			self::delete_auto_disable_error();
			self::delete_enable_verification();
			return;
		}

		self::auto_disable_debug();
	}

	/**
	 * Disable managed debugging when the selected duration expires.
	 *
	 * @return void
	 */
	public static function auto_disable_debug() {
		$result = WDLC_Config_Manager::set_enabled( false );

		if ( is_wp_error( $result ) ) {
			$message = sprintf(
				/* translators: %s: automatic shutoff error. */
				__( 'Automatic shutoff could not remove the debug-state marker: %s', 'w3netlab-debug-log-console' ),
				$result->get_error_message()
			);

			if ( ! self::is_auto_disable_scheduled() ) {
				$retry = self::schedule_auto_disable_event( time() + ( 5 * MINUTE_IN_SECONDS ) );

				if ( is_wp_error( $retry ) ) {
					$message .= ' ' . sprintf(
						/* translators: %s: retry scheduling error. */
						__( 'A retry could not be scheduled: %s', 'w3netlab-debug-log-console' ),
						$retry->get_error_message()
					);
				}
			}

			self::set_auto_disable_error( $message );
			return;
		}

		self::clear_auto_disable_event();
		self::delete_auto_disable_at();
		self::delete_auto_disable_error();
		self::delete_enable_verification();
	}

	/**
	 * Whether logging without an end time has been on for more than a day.
	 *
	 * @return bool
	 */
	public static function needs_shutoff_reminder() {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! WDLC_Log_Manager::is_debug_enabled() ) {
			return false;
		}

		$session = WDLC_Log_Manager::get_session_times();

		return 0 === $session['expires']
			&& 0 === self::get_auto_disable_at()
			&& $session['started'] > 0
			&& time() - $session['started'] > DAY_IN_SECONDS;
	}

	/**
	 * Read the automatic shutoff timestamp.
	 *
	 * @return int
	 */
	public static function get_auto_disable_at() {
		if ( is_multisite() ) {
			$value = get_site_option( self::AUTO_DISABLE_OPTION, null );

			if ( null === $value ) {
				$value = (int) get_option( self::AUTO_DISABLE_OPTION, 0 );

				if ( $value > 0 ) {
					update_site_option( self::AUTO_DISABLE_OPTION, $value );
					delete_option( self::AUTO_DISABLE_OPTION );
				}
			}
		} else {
			$value = get_option( self::AUTO_DISABLE_OPTION, 0 );
		}

		return (int) $value;
	}

	/**
	 * Save and verify the automatic shutoff timestamp.
	 *
	 * @param int $timestamp UTC Unix timestamp.
	 * @return bool
	 */
	public static function set_auto_disable_at( $timestamp ) {
		$timestamp = (int) $timestamp;
		$updated   = is_multisite()
			? update_site_option( self::AUTO_DISABLE_OPTION, $timestamp )
			: update_option( self::AUTO_DISABLE_OPTION, $timestamp, false );

		return $updated || self::get_auto_disable_at() === $timestamp;
	}

	/**
	 * Delete the automatic shutoff timestamp.
	 *
	 * @return bool
	 */
	public static function delete_auto_disable_at() {
		return is_multisite()
			? delete_site_option( self::AUTO_DISABLE_OPTION )
			: delete_option( self::AUTO_DISABLE_OPTION );
	}

	/**
	 * Read a persistent automatic-shutoff error.
	 *
	 * @return string
	 */
	public static function get_auto_disable_error() {
		$value = is_multisite()
			? get_site_option( self::AUTO_DISABLE_ERROR_OPTION, '' )
			: get_option( self::AUTO_DISABLE_ERROR_OPTION, '' );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Save a persistent automatic-shutoff error.
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	public static function set_auto_disable_error( $message ) {
		$message = sanitize_text_field( $message );

		return is_multisite()
			? update_site_option( self::AUTO_DISABLE_ERROR_OPTION, $message )
			: update_option( self::AUTO_DISABLE_ERROR_OPTION, $message, false );
	}

	/**
	 * Delete a persistent automatic-shutoff error.
	 *
	 * @return bool
	 */
	public static function delete_auto_disable_error() {
		return is_multisite()
			? delete_site_option( self::AUTO_DISABLE_ERROR_OPTION )
			: delete_option( self::AUTO_DISABLE_ERROR_OPTION );
	}

	/**
	 * Save the administrator whose enable request needs next-request checking.
	 *
	 * @param int $user_id Administrator user ID.
	 * @return bool
	 */
	public static function set_enable_verification( $user_id ) {
		$value = array(
			'user_id' => absint( $user_id ),
			'created' => time(),
		);

		$updated = is_multisite()
			? update_site_option( self::ENABLE_VERIFY_OPTION, $value )
			: update_option( self::ENABLE_VERIFY_OPTION, $value, false );

		return $updated || self::get_enable_verification() === $value;
	}

	/**
	 * Read a pending enable verification.
	 *
	 * @return array
	 */
	public static function get_enable_verification() {
		$value = is_multisite()
			? get_site_option( self::ENABLE_VERIFY_OPTION, array() )
			: get_option( self::ENABLE_VERIFY_OPTION, array() );

		if ( ! is_array( $value ) || empty( $value['user_id'] ) ) {
			return array();
		}

		return array(
			'user_id' => absint( $value['user_id'] ),
			'created' => isset( $value['created'] ) ? absint( $value['created'] ) : 0,
		);
	}

	/**
	 * Delete a completed or cancelled enable verification.
	 *
	 * @return bool
	 */
	public static function delete_enable_verification() {
		return is_multisite()
			? delete_site_option( self::ENABLE_VERIFY_OPTION )
			: delete_option( self::ENABLE_VERIFY_OPTION );
	}

	/**
	 * Schedule automatic shutoff on the main site of a multisite network.
	 *
	 * @param int $timestamp UTC Unix timestamp.
	 * @return bool|WP_Error True on success, false if scheduling failed, or an error.
	 */
	public static function schedule_auto_disable_event( $timestamp ) {
		$switched = self::switch_to_cron_site();
		$result   = wp_schedule_single_event(
			(int) $timestamp,
			'wdlc_auto_disable_debug',
			array(),
			true
		);

		if ( $switched ) {
			restore_current_blog();
		}

		return $result;
	}

	/**
	 * Clear automatic-shutoff events from the canonical cron site.
	 *
	 * @return int|false|WP_Error
	 */
	public static function clear_auto_disable_event() {
		$switched = self::switch_to_cron_site();
		$result   = wp_clear_scheduled_hook( 'wdlc_auto_disable_debug', array(), true );

		if ( $switched ) {
			restore_current_blog();
		}

		return $result;
	}

	/**
	 * Whether an automatic-shutoff event exists on the canonical cron site.
	 *
	 * @return bool
	 */
	public static function is_auto_disable_scheduled() {
		$switched = self::switch_to_cron_site();
		$next     = wp_next_scheduled( 'wdlc_auto_disable_debug' );

		if ( $switched ) {
			restore_current_blog();
		}

		return false !== $next;
	}

	/**
	 * Switch multisite cron operations to the network's main site.
	 *
	 * @return bool Whether a blog switch occurred.
	 */
	public static function switch_to_cron_site() {
		if ( ! is_multisite() ) {
			return false;
		}

		$main_site_id = (int) get_main_site_id();

		if ( get_current_blog_id() === $main_site_id ) {
			return false;
		}

		switch_to_blog( $main_site_id );

		return true;
	}
}

register_activation_hook( __FILE__, array( 'WDLC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WDLC_Plugin', 'deactivate' ) );

WDLC_Plugin::init();
