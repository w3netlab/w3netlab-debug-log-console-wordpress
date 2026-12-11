<?php
/**
 * Tests for log storage and reading.
 *
 * @package W3NetLab_Debug_Log_Console
 */

/**
 * Log manager tests.
 */
class Test_WDLC_Log_Manager extends WP_UnitTestCase {

	/**
	 * Active log path.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Create the protected storage.
	 */
	public function set_up() {
		parent::set_up();

		$this->path = WDLC_Log_Manager::prepare_storage();
		$this->assertIsString( $this->path );
	}

	/**
	 * Remove the protected storage.
	 */
	public function tear_down() {
		WDLC_Log_Manager::remove_storage();

		parent::tear_down();
	}

	/**
	 * Save log text and read it back.
	 *
	 * @param string $text Log text.
	 * @return array
	 */
	private function read( $text ) {
		file_put_contents( $this->path, $text );
		clearstatcache();

		return WDLC_Log_Manager::read_tail();
	}

	/**
	 * Letters whose bytes look like a line break stay on one line.
	 */
	public function test_non_english_text_is_not_split() {
		$line   = '[11-Dec-2026 10:00:00 UTC] PHP Warning:  Ошибка х загрузки Å';
		$result = $this->read( $line . "\r\nsecond\n" );

		$this->assertSame( array( $line, 'second' ), $result['lines'] );
	}

	/**
	 * A line with invalid bytes is still shown.
	 */
	public function test_invalid_bytes_do_not_hide_a_line() {
		$result = $this->read( "PHP Warning:  bad \xFF byte\n" );

		$this->assertStringStartsWith( 'PHP Warning:  bad ', esc_html( $result['lines'][0] ) );
		$this->assertStringEndsWith( ' byte', esc_html( $result['lines'][0] ) );
	}

	/**
	 * One line longer than the limit shows its end.
	 */
	public function test_very_long_last_line_is_shown() {
		$result = $this->read( "first\n" . str_repeat( 'a', WDLC_Log_Manager::MAX_BYTES + 10 ) . "END\n" );

		$this->assertTrue( $result['truncated'] );
		$this->assertCount( 1, $result['lines'] );
		$this->assertStringEndsWith( 'aEND', $result['lines'][0] );
	}

	/**
	 * Large logs stay within both limits and start with a complete line.
	 */
	public function test_large_log_is_limited() {
		$result = $this->read( str_repeat( str_repeat( 'b', 99 ) . "\n", 20000 ) );

		$this->assertTrue( $result['truncated'] );
		$this->assertCount( WDLC_Log_Manager::MAX_LINES, $result['lines'] );
		$this->assertSame( str_repeat( 'b', 99 ), $result['lines'][0] );
	}

	/**
	 * An empty log has no lines.
	 */
	public function test_empty_log() {
		$this->assertSame( array(), $this->read( '' )['lines'] );
	}

	/**
	 * Log lines and their severity.
	 *
	 * @return array
	 */
	public function data_levels() {
		return array(
			array( '[11-Dec-2026 10:00:00 UTC] PHP Notice:  a warning about a fatal error', 'notice' ),
			array( '[11-Dec-2026 10:00:00 Asia/Kolkata] PHP Deprecated:  Passing null, see the warning', 'deprecated' ),
			array( '[11-Dec-2026 10:00:00 UTC] PHP Warning:  Undefined variable $error', 'warning' ),
			array( '[11-Dec-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error: no warning', 'fatal' ),
			array( '[11-Dec-2026 10:00:00 UTC] PHP Parse error:  syntax error', 'fatal' ),
			array( '[11-Dec-2026 10:00:00 UTC] WordPress database error Unknown column', 'error' ),
			array( '[11-Dec-2026 10:00:00 UTC] my own message', 'other' ),
		);
	}

	/**
	 * Severity comes from the label, not from words in the message.
	 *
	 * @dataProvider data_levels
	 * @param string $line  Log line.
	 * @param string $level Expected severity.
	 */
	public function test_detect_level( $line, $level ) {
		$this->assertSame( $level, WDLC_Log_Manager::detect_level( $line ) );
	}

	/**
	 * Stack traces stay with their error.
	 */
	public function test_stack_trace_stays_in_one_entry() {
		$result  = $this->read( "[11-Dec-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error\nStack trace:\n#0 {main}\n[11-Dec-2026 10:00:01 UTC] PHP Notice:  x\n" );
		$entries = WDLC_Log_Manager::group_lines_into_entries( $result['lines'] );

		$this->assertCount( 2, $entries );
		$this->assertCount( 3, $entries[0]['lines'] );
	}

	/**
	 * Uninstall also removes logs from earlier paths.
	 */
	public function test_uninstall_removes_older_logs() {
		$directory = WDLC_Log_Manager::get_log_directory();
		file_put_contents( $directory . '/debug-aaaaaaaaaaaaaaaaaaaaaaaa.log', 'old' );
		file_put_contents( $directory . '/debug-aaaaaaaaaaaaaaaaaaaaaaaa-previous.log', 'old' );

		$this->assertTrue( WDLC_Log_Manager::remove_storage() );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $directory );
	}

	/**
	 * Uninstall does not delete files it does not own.
	 */
	public function test_uninstall_keeps_unknown_files() {
		$directory = WDLC_Log_Manager::get_log_directory();
		file_put_contents( $directory . '/notes.txt', 'mine' );

		WDLC_Log_Manager::remove_storage();

		$this->assertFileExists( $directory . '/notes.txt' );
		wp_delete_file( $directory . '/notes.txt' );
		rmdir( $directory );
	}

	/**
	 * The marker keeps the start and end time, and a new session replaces both.
	 */
	public function test_session_times() {
		$this->assertSame(
			array(
				'started' => 0,
				'expires' => 0,
			),
			WDLC_Log_Manager::get_session_times()
		);

		$end = time() + 600;
		$this->assertTrue( WDLC_Log_Manager::set_debug_enabled( true, $end ) );
		$this->assertSame( $end, WDLC_Log_Manager::get_session_times()['expires'] );
		$this->assertEqualsWithDelta( time(), WDLC_Log_Manager::get_session_times()['started'], 5 );

		$this->assertTrue( WDLC_Log_Manager::set_debug_enabled( true ) );
		$this->assertSame( 0, WDLC_Log_Manager::get_session_times()['expires'] );
	}

	/**
	 * Old logs are deleted only when that is turned on and logging is off.
	 */
	public function test_old_logs_are_deleted_only_when_allowed() {
		$old = time() - ( 8 * DAY_IN_SECONDS );
		$this->read( "archive\n" );
		WDLC_Log_Manager::rotate();
		$archive = WDLC_Log_Manager::get_rotated_log_path();
		$this->read( "active\n" );
		touch( $this->path, $old );
		touch( $archive, $old );

		WDLC_Log_Cleaner::run();
		$this->assertStringEqualsFile( $this->path, "active\n", 'Off by default.' );
		$this->assertFileExists( $archive );

		$this->assertTrue( WDLC_Log_Cleaner::set_days( 14 ) );
		WDLC_Log_Cleaner::run();
		$this->assertStringEqualsFile( $this->path, "active\n", 'Not old enough.' );
		$this->assertFileExists( $archive );

		$this->assertTrue( WDLC_Log_Cleaner::set_days( 7 ) );
		WDLC_Log_Manager::set_debug_enabled( true );
		WDLC_Log_Cleaner::run();
		clearstatcache();
		$this->assertStringEqualsFile( $this->path, "active\n", 'Logging is on.' );
		$this->assertFileDoesNotExist( $archive );

		WDLC_Log_Manager::set_debug_enabled( false );
		WDLC_Log_Cleaner::run();
		$this->assertStringEqualsFile( $this->path, '' );
	}

	/**
	 * The daily event exists only while the clean-up is on.
	 */
	public function test_clean_up_event() {
		$this->assertTrue( WDLC_Log_Cleaner::set_days( 30 ) );
		$this->assertNotFalse( wp_next_scheduled( WDLC_Log_Cleaner::HOOK ) );
		$this->assertFalse( WDLC_Log_Cleaner::set_days( 5 ), 'Only the offered choices are accepted.' );
		$this->assertSame( 30, WDLC_Log_Cleaner::get_days() );
		$this->assertTrue( WDLC_Log_Cleaner::set_days( 0 ) );
		$this->assertFalse( wp_next_scheduled( WDLC_Log_Cleaner::HOOK ) );
	}

	/**
	 * Paths outside the storage folder are refused.
	 */
	public function test_unsafe_paths_are_refused() {
		$directory = WDLC_Log_Manager::get_log_directory();

		$this->assertTrue( WDLC_Log_Manager::is_valid_log_path( $this->path ) );
		$this->assertFalse( WDLC_Log_Manager::is_valid_log_path( '/etc/passwd' ) );
		$this->assertFalse( WDLC_Log_Manager::is_valid_log_path( $directory . '/../debug-aaaaaaaaaaaaaaaaaaaaaaaa.log' ) );
		$this->assertFalse( WDLC_Log_Manager::is_valid_log_path( $directory . '/index.php' ) );
		$this->assertFalse( WDLC_Log_Manager::is_valid_log_path( null ) );
	}

	/**
	 * Rotation keeps the old text and starts an empty log.
	 */
	public function test_rotate() {
		$this->read( "old\n" );

		$this->assertTrue( WDLC_Log_Manager::rotate() );
		$this->assertSame( "old\n", file_get_contents( WDLC_Log_Manager::get_rotated_log_path() ) );
		$this->assertSame( '', file_get_contents( $this->path ) );
		$this->assertWPError( WDLC_Log_Manager::rotate() );
	}
}
