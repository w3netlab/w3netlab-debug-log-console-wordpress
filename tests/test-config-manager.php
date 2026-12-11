<?php
/**
 * Tests for the wp-config.php editing rules.
 *
 * These tests work on text only. They never touch a real wp-config.php.
 *
 * @package W3NetLab_Debug_Log_Console
 */

/**
 * Configuration manager tests.
 */
class Test_WDLC_Config_Manager extends WP_UnitTestCase {

	const LOG    = '/srv/uploads/w3netlab-debug-log-console/debug-abcdefghijklmnopqrstuvwx.log';
	const MARKER = '/srv/uploads/w3netlab-debug-log-console/.wdlc-debug-enabled';

	/**
	 * Call a private static method.
	 *
	 * @param string $name Method name.
	 * @param mixed  ...$arguments Arguments.
	 * @return mixed
	 */
	private function call( $name, ...$arguments ) {
		$method = new ReflectionMethod( 'WDLC_Config_Manager', $name );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( null, ...$arguments );
	}

	/**
	 * Build a normal wp-config.php with custom debug lines.
	 *
	 * @param string $debug_lines Debug lines.
	 * @return string
	 */
	private function config( $debug_lines ) {
		return "<?php\ndefine( 'DB_NAME', 'example' );\n\$table_prefix = 'wp_';\n\n"
			. $debug_lines
			. "\n\n/* That's all, stop editing! Happy publishing. */\n\n"
			. "if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\n\n"
			. "require_once ABSPATH . 'wp-settings.php';\n";
	}

	/**
	 * Preserve the manual settings and add the managed block.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private function enable( $contents ) {
		$analysis = $this->call( 'analyze_debug_definitions', $contents );

		if ( $analysis['names'] ) {
			$this->assertTrue( $analysis['resolvable'] );
			$contents = $this->call( 'preserve_debug_definitions', $contents, $analysis['external_definitions'] );
			$this->assertIsString( $contents );
		}

		$block   = $this->call( 'build_managed_block', self::LOG, self::MARKER );
		$updated = $this->call( 'insert_managed_block', $contents, $block, $this->call( 'analyze_debug_definitions', $contents ) );
		$this->assertIsString( $updated );

		return $updated;
	}

	/**
	 * Remove the managed block and restore the manual settings.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private function disable( $contents ) {
		return $this->call( 'restore_preserved_definitions', $this->call( 'strip_managed_block', $contents ) );
	}

	/**
	 * Settings the plugin can preserve.
	 *
	 * @return array
	 */
	public function data_supported_settings() {
		return array(
			'WordPress default'        => array( "define( 'WP_DEBUG', false );" ),
			'all three'                => array( "define( 'WP_DEBUG', true );\ndefine( 'WP_DEBUG_LOG', '/tmp/x.log' );\ndefine( 'WP_DEBUG_DISPLAY', false );" ),
			'comment after slashes'    => array( "define( 'WP_DEBUG', false ); // Turn on for support." ),
			'comment after hash'       => array( "define( 'WP_DEBUG', false ); # off" ),
			'block comment, same line' => array( "define( 'WP_DEBUG', false ); /* off */" ),
			'non-English comment'      => array( "define( 'WP_DEBUG', false ); // отладка х" ),
			'guarded setting'          => array( "if ( ! defined( 'WP_DEBUG' ) ) {\n\tdefine( 'WP_DEBUG', false );\n}" ),
			'nothing set'              => array( '' ),
		);
	}

	/**
	 * Turning on and off again gives back exactly the same file.
	 *
	 * @dataProvider data_supported_settings
	 * @param string $debug_lines Debug lines.
	 */
	public function test_enable_and_disable_restores_the_exact_file( $debug_lines ) {
		foreach ( array( "\n", "\r\n" ) as $line_ending ) {
			$original = str_replace( "\n", $line_ending, $this->config( $debug_lines ) );
			$enabled  = $this->enable( $original );

			$this->assertTrue( $this->call( 'has_valid_syntax', $enabled ) );
			$this->assertSame( 1, substr_count( $enabled, WDLC_Config_Manager::BEGIN_MARKER ) );
			$this->assertSame( $original, $this->disable( $enabled ) );
		}
	}

	/**
	 * Settings the plugin must leave alone.
	 *
	 * @return array
	 */
	public function data_unsupported_settings() {
		return array(
			'const'                       => array( 'const WP_DEBUG = false;' ),
			'const list'                  => array( "const OTHER = 1, WP_DEBUG_LOG = '/tmp/x.log';" ),
			'expression'                  => array( "define( 'WP_DEBUG', (bool) getenv( 'DEBUG' ) );" ),
			'condition'                   => array( "if ( \$debug ) {\n\tdefine( 'WP_DEBUG', true );\n}" ),
			'two statements on one line'  => array( "define( 'WP_DEBUG', true ); define( 'OTHER', true );" ),
			'comment over several lines'  => array( "define( 'WP_DEBUG', true ); /* first\nsecond */" ),
			'same setting more than once' => array( "define( 'WP_DEBUG', true );\ndefine( 'WP_DEBUG', false );" ),
		);
	}

	/**
	 * Unsupported settings are reported and never changed.
	 *
	 * @dataProvider data_unsupported_settings
	 * @param string $debug_lines Debug lines.
	 */
	public function test_unsupported_settings_are_reported( $debug_lines ) {
		$analysis = $this->call( 'analyze_debug_definitions', $this->config( $debug_lines ) );

		$this->assertNotEmpty( $analysis['names'] );
		$this->assertFalse( $analysis['resolvable'] );
	}

	/**
	 * Class constants and imports are not debug settings.
	 */
	public function test_other_const_uses_are_ignored() {
		$contents = "<?php\nuse const Example\\WP_DEBUG;\nclass Example {\n\tconst WP_DEBUG = true;\n}\nconst COPY = WP_DEBUG;\n";

		$this->assertSame( array(), $this->call( 'analyze_debug_definitions', $contents )['names'] );
	}

	/**
	 * A comment that is not valid UTF-8 cannot be restored exactly, so it is refused.
	 */
	public function test_invalid_utf8_source_is_refused() {
		$contents = $this->config( "define( 'WP_DEBUG', false ); // caf\xE9" );
		$analysis = $this->call( 'analyze_debug_definitions', $contents );

		$this->assertWPError( $this->call( 'preserve_debug_definitions', $contents, $analysis['external_definitions'] ) );
	}

	/**
	 * Text inside a comment is not a place to insert code.
	 */
	public function test_commented_code_is_not_an_insertion_point() {
		$contents = $this->config( "/*\nrequire_once ABSPATH . 'wp-settings.php';\n*/" );
		$enabled  = $this->enable( $contents );

		$this->assertTrue( $this->call( 'has_valid_syntax', $enabled ) );
		$this->assertGreaterThan( strpos( $enabled, "*/\n" ), strpos( $enabled, WDLC_Config_Manager::BEGIN_MARKER ) );
		$this->assertTrue( $this->call( 'is_managed_block_position_valid', $enabled, array() ) );
		$this->assertSame( $contents, $this->disable( $enabled ) );
	}

	/**
	 * The block causes no PHP warning when the constants already exist.
	 *
	 * The test environment has already defined all three constants.
	 */
	public function test_block_does_not_redefine_constants() {
		if ( ! defined( 'WP_DEBUG_LOG' ) ) {
			define( 'WP_DEBUG_LOG', false );
		}

		$block    = $this->call( 'build_managed_block', self::LOG, self::MARKER );
		$warnings = array();
		$file     = wp_tempnam( 'wdlc' );
		file_put_contents( $file, "<?php\n" . $block );

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Collects warnings from the generated block.
			static function ( $code, $message ) use ( &$warnings ) {
				$warnings[] = $message;
				return true;
			}
		);
		include $file;
		restore_error_handler();
		wp_delete_file( $file );

		$this->assertSame( array(), $warnings );
		$this->assertFalse( isset( $wdlc_debug_enabled ) );
	}

	/**
	 * Marker files and the state the block must give.
	 *
	 * @return array
	 */
	public function data_markers() {
		return array(
			'no marker'          => array( null, false ),
			'end time in future' => array( "2026-12-11T10:00:00+00:00\nexpires:" . ( time() + 600 ) . "\n", true ),
			'end time passed'    => array( "2026-12-11T10:00:00+00:00\nexpires:" . ( time() - 1 ) . "\n", false ),
			'no end time'        => array( "2026-12-11T10:00:00+00:00\n", true ),
			'unreadable text'    => array( "expires:abc\n", true ),
		);
	}

	/**
	 * The block works on its own, without WordPress or the plugin.
	 *
	 * @dataProvider data_markers
	 * @param string|null $marker_text Marker contents, or null for no marker.
	 * @param bool        $expected    Whether logging must be on.
	 */
	public function test_block_checks_the_end_time_itself( $marker_text, $expected ) {
		$marker = get_temp_dir() . 'wdlc-marker-' . wp_generate_password( 8, false );
		$script = wp_tempnam( 'wdlc' );

		if ( null !== $marker_text ) {
			file_put_contents( $marker, $marker_text );
		}

		file_put_contents(
			$script,
			"<?php\nerror_reporting( E_ALL ); ini_set( 'display_errors', '1' );\n"
				. $this->call( 'build_managed_block', self::LOG, $marker )
				. "\necho json_encode( array( WP_DEBUG, WP_DEBUG_LOG, WP_DEBUG_DISPLAY, isset( \$wdlc_debug_enabled ) ) );"
		);
		$output = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Runs the generated block in a clean PHP process.
		wp_delete_file( $script );
		wp_delete_file( $marker );

		$this->assertSame( array( $expected, $expected ? self::LOG : false, false, false ), json_decode( $output, true ), (string) $output );
	}

	/**
	 * Blocks written by version 1.0.0 are still understood and removed.
	 */
	public function test_block_from_version_1_0_0_is_recognized() {
		$directory = WDLC_Log_Manager::get_log_directory();
		$log_path  = $directory . '/debug-abcdefghijklmnopqrstuvwx.log';
		$old_block = "/* BEGIN W3NetLab Debug Log Console */\n"
			. "define( 'WDLC_CONFIGURED_LOG_PATH', '$log_path' );\n"
			. "define( 'WDLC_DEBUG_MARKER_PATH', '$directory/.wdlc-debug-enabled' );\n"
			. "\$wdlc_debug_enabled = is_file( WDLC_DEBUG_MARKER_PATH );\n"
			. "define( 'WP_DEBUG', \$wdlc_debug_enabled );\n"
			. "define( 'WP_DEBUG_LOG', \$wdlc_debug_enabled ? WDLC_CONFIGURED_LOG_PATH : false );\n"
			. "define( 'WP_DEBUG_DISPLAY', false );\n"
			. "unset( \$wdlc_debug_enabled );\n"
			. "/* END W3NetLab Debug Log Console */\n";
		$original  = $this->config( '' );
		$contents  = str_replace( "/* That's all", $old_block . "/* That's all", $original );

		foreach ( array( $old_block, $this->call( 'build_managed_block', $log_path, $directory . '/.wdlc-debug-enabled' ) ) as $block ) {
			$this->assertSame( $log_path, $this->call( 'extract_configured_log_path_from_block', $block ) );
			$this->assertSame( $directory . '/.wdlc-debug-enabled', $this->call( 'extract_marker_path_from_block', $block ) );
		}

		$this->assertTrue( $this->call( 'is_managed_block_position_valid', $contents, array() ) );
		$this->assertSame( $original, $this->call( 'strip_managed_block', $contents ) );
	}

	/**
	 * A change that would break the file is not written.
	 */
	public function test_broken_syntax_is_never_written() {
		$path     = wp_tempnam( 'wdlc-config' );
		$original = $this->config( '' );
		file_put_contents( $path, $original );

		$result = $this->call( 'write_config', $path, $original . "\n*/ broken", $original );

		$this->assertWPError( $result );
		$this->assertSame( 'wdlc_config_syntax_invalid', $result->get_error_code() );
		$this->assertStringEqualsFile( $path, $original );
		wp_delete_file( $path );
	}
}
