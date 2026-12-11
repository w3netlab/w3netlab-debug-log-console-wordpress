<?php
/**
 * Uninstall cleanup for W3NetLab Debug Log Console.
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wdlc-config-manager.php';
require_once __DIR__ . '/includes/class-wdlc-log-manager.php';

$wdlc_switched_for_cron = false;

if ( is_multisite() && (int) get_main_site_id() !== get_current_blog_id() ) {
	switch_to_blog( (int) get_main_site_id() );
	$wdlc_switched_for_cron = true;
}

wp_clear_scheduled_hook( 'wdlc_auto_disable_debug', array(), true );
wp_clear_scheduled_hook( 'wdlc_delete_old_logs', array(), true );

if ( $wdlc_switched_for_cron ) {
	restore_current_blog();
}

WDLC_Config_Manager::remove_managed_block();
WDLC_Log_Manager::remove_storage();

if ( is_multisite() ) {
	delete_site_option( 'wdlc_auto_disable_at' );
	delete_site_option( 'wdlc_log_retention_days' );
	delete_site_option( 'wdlc_auto_disable_error' );
	delete_site_option( 'wdlc_enable_verification_pending' );
	delete_site_transient( 'wdlc_activation_redirect' );
} else {
	delete_option( 'wdlc_auto_disable_at' );
	delete_option( 'wdlc_log_retention_days' );
	delete_option( 'wdlc_auto_disable_error' );
	delete_option( 'wdlc_enable_verification_pending' );
	delete_transient( 'wdlc_activation_redirect' );
}
