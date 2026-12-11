<?php
/**
 * Loads the WordPress test library and the plugin.
 *
 * @package W3NetLab_Debug_Log_Console
 */

$wdlc_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit';

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $wdlc_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/w3netlab-debug-log-console.php';
	}
);

require $wdlc_tests_dir . '/includes/bootstrap.php';
