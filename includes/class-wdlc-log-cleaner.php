<?php
/**
 * Optional clean-up of old logs.
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes old log content after a time the administrator chose. Off by default.
 */
final class WDLC_Log_Cleaner {

	const OPTION  = 'wdlc_log_retention_days';
	const HOOK    = 'wdlc_delete_old_logs';
	const CHOICES = array( 0, 7, 14, 30, 90 );

	/**
	 * Register the daily clean-up.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Number of days to keep old logs. Zero keeps them until they are deleted by hand.
	 *
	 * @return int
	 */
	public static function get_days() {
		$days = (int) ( is_multisite() ? get_site_option( self::OPTION, 0 ) : get_option( self::OPTION, 0 ) );

		return in_array( $days, self::CHOICES, true ) ? $days : 0;
	}

	/**
	 * Save the number of days and update the daily event.
	 *
	 * @param int $days One of the supported choices.
	 * @return bool
	 */
	public static function set_days( $days ) {
		$days = (int) $days;

		if ( ! in_array( $days, self::CHOICES, true ) ) {
			return false;
		}

		if ( is_multisite() ) {
			update_site_option( self::OPTION, $days );
		} else {
			update_option( self::OPTION, $days, false );
		}

		self::unschedule();

		return self::get_days() === $days && self::schedule();
	}

	/**
	 * Schedule the daily clean-up when it is turned on.
	 *
	 * @return bool
	 */
	public static function schedule() {
		if ( self::get_days() <= 0 ) {
			return true;
		}

		$switched  = WDLC_Plugin::switch_to_cron_site();
		$scheduled = wp_next_scheduled( self::HOOK )
			|| true === wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );

		if ( $switched ) {
			restore_current_blog();
		}

		return $scheduled;
	}

	/**
	 * Remove the daily clean-up.
	 *
	 * @return void
	 */
	public static function unschedule() {
		$switched = WDLC_Plugin::switch_to_cron_site();
		wp_clear_scheduled_hook( self::HOOK );

		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Delete log content that has not changed for the chosen time.
	 *
	 * The active log is never touched while logging is on.
	 *
	 * @return void
	 */
	public static function run() {
		$days = self::get_days();

		if ( $days <= 0 ) {
			return;
		}

		$limit = time() - ( $days * DAY_IN_SECONDS );
		$path  = WDLC_Log_Manager::get_log_path();

		clearstatcache();

		if (
			$path
			&& ! WDLC_Log_Manager::is_debug_enabled()
			&& is_file( $path )
			&& filesize( $path ) > 0
			&& filemtime( $path ) < $limit
		) {
			WDLC_Log_Manager::clear();
		}

		$archive = WDLC_Log_Manager::get_rotated_log_info();

		if ( ! is_wp_error( $archive ) && $archive['exists'] && $archive['modified'] > 0 && $archive['modified'] < $limit ) {
			WDLC_Log_Manager::delete_rotated_log();
		}
	}
}
