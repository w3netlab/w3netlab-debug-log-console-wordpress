<?php
/**
 * Protected log storage and file operations.
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the plugin-owned log file and debug-state marker.
 */
final class WDLC_Log_Manager {

	const PATH_OPTION       = 'wdlc_log_path';
	const MAX_BYTES         = 524288;
	const MAX_LINES         = 1500;
	const LARGE_BYTES       = 10485760;
	const MARKER_FILE       = '.wdlc-debug-enabled';
	const STORAGE_DIRECTORY = 'w3netlab-debug-log-console';

	/**
	 * Return the protected log directory.
	 *
	 * @return string
	 */
	public static function get_log_directory() {
		$directory = self::resolve_log_directory();

		return is_wp_error( $directory ) ? '' : $directory;
	}

	/**
	 * Return the protected debug-state marker path.
	 *
	 * @return string
	 */
	public static function get_debug_marker_path() {
		$directory = self::get_log_directory();

		return $directory ? trailingslashit( $directory ) . self::MARKER_FILE : '';
	}

	/**
	 * Create protected storage and return the log path.
	 *
	 * @return string|WP_Error
	 */
	public static function prepare_storage() {
		$directory = self::resolve_log_directory();

		if ( is_wp_error( $directory ) ) {
			return $directory;
		}

		if ( is_link( $directory ) ) {
			return new WP_Error(
				'wdlc_log_directory_symlink',
				__( 'The protected log directory path is occupied by a symbolic link.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return new WP_Error(
				'wdlc_log_directory_failed',
				__( 'The protected log directory could not be created.', 'w3netlab-debug-log-console' )
			);
		}

		if ( is_link( $directory ) || ! is_dir( $directory ) ) {
			return new WP_Error(
				'wdlc_log_directory_invalid',
				__( 'The protected log directory is not a regular directory.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! wp_is_writable( $directory ) ) {
			return new WP_Error(
				'wdlc_log_directory_not_writable',
				__( 'The protected log directory is not writable.', 'w3netlab-debug-log-console' )
			);
		}

		$protection_result = self::write_protection_files( $directory );

		if ( is_wp_error( $protection_result ) ) {
			return $protection_result;
		}

		$path = self::get_log_path();

		if ( $path ) {
			$file_result = self::ensure_log_file( $path );

			return is_wp_error( $file_result ) ? $file_result : $path;
		}

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$filename = 'debug-' . strtolower( wp_generate_password( 24, false, false ) ) . '.log';
			$path     = trailingslashit( $directory ) . $filename;

			if ( file_exists( $path ) || is_link( $path ) ) {
				continue;
			}

			$file_result = self::ensure_log_file( $path );

			if ( is_wp_error( $file_result ) ) {
				continue;
			}

			$normalized = wp_normalize_path( $path );
			$updated    = self::update_path_option( $normalized );

			if ( ! $updated && self::get_path_option() !== $normalized ) {
				@unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only the just-created, validated plugin-owned file when its option cannot be saved.

				return new WP_Error(
					'wdlc_log_path_save_failed',
					__( 'WordPress could not save the protected log path.', 'w3netlab-debug-log-console' )
				);
			}

			return $normalized;
		}

		return new WP_Error(
			'wdlc_log_file_failed',
			__( 'The protected log file could not be created.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Return the validated plugin-owned log path.
	 *
	 * @return string
	 */
	public static function get_log_path() {
		$path = self::get_path_option();

		if ( ! self::is_valid_log_path( $path ) ) {
			return '';
		}

		return wp_normalize_path( $path );
	}

	/**
	 * Validate a possible plugin-owned active log path.
	 *
	 * @param mixed $path Possible absolute log path.
	 * @return bool
	 */
	public static function is_valid_log_path( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		$path      = wp_normalize_path( $path );
		$directory = wp_normalize_path( self::get_log_directory() );

		if ( '' === $directory || wp_normalize_path( dirname( $path ) ) !== $directory ) {
			return false;
		}

		if ( ! preg_match( '/^debug-[a-z0-9]{24}\.log$/', basename( $path ) ) ) {
			return false;
		}

		return ! is_link( $path );
	}

	/**
	 * Restore a validated configured log path to the database.
	 *
	 * @param string $path Absolute plugin-owned log path.
	 * @return string|WP_Error
	 */
	public static function restore_log_path( $path ) {
		if ( ! self::is_valid_log_path( $path ) ) {
			return new WP_Error(
				'wdlc_log_path_recovery_invalid',
				__( 'A safe plugin-owned log path could not be recovered from the configuration.', 'w3netlab-debug-log-console' )
			);
		}

		$path      = wp_normalize_path( $path );
		$directory = self::get_log_directory();

		if ( ! $directory || is_link( $directory ) || ! is_dir( $directory ) || ! wp_is_writable( $directory ) ) {
			return new WP_Error(
				'wdlc_log_path_recovery_directory',
				__( 'The protected log directory is unavailable or not writable.', 'w3netlab-debug-log-console' )
			);
		}

		$protection_result = self::write_protection_files( $directory );

		if ( is_wp_error( $protection_result ) ) {
			return $protection_result;
		}

		$file_result = self::ensure_log_file( $path );

		if ( is_wp_error( $file_result ) ) {
			return $file_result;
		}

		$updated = self::update_path_option( $path );

		if ( ! $updated && self::get_path_option() !== $path ) {
			return new WP_Error(
				'wdlc_log_path_recovery_save',
				__( 'WordPress could not restore the protected log-path metadata.', 'w3netlab-debug-log-console' )
			);
		}

		return $path;
	}

	/**
	 * Return the single controlled archive path for the active log.
	 *
	 * @return string
	 */
	public static function get_rotated_log_path() {
		$path = self::get_log_path();

		if ( ! $path ) {
			return '';
		}

		return substr( $path, 0, -4 ) . '-previous.log';
	}

	/**
	 * Return information about the previous rotated log.
	 *
	 * @return array|WP_Error
	 */
	public static function get_rotated_log_info() {
		$path = self::get_rotated_log_path();

		if ( ! $path ) {
			return array(
				'path'     => $path,
				'exists'   => false,
				'size'     => 0,
				'modified' => 0,
			);
		}

		if ( is_link( $path ) ) {
			return new WP_Error(
				'wdlc_rotated_log_symlink',
				__( 'The previous-log archive path is occupied by a symbolic link.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! file_exists( $path ) ) {
			return array(
				'path'     => $path,
				'exists'   => false,
				'size'     => 0,
				'modified' => 0,
			);
		}

		if ( ! self::is_valid_rotated_log_path( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error(
				'wdlc_rotated_log_invalid',
				__( 'The previous-log archive is not a readable regular plugin-owned file.', 'w3netlab-debug-log-console' )
			);
		}

		$size     = filesize( $path );
		$modified = filemtime( $path );

		return array(
			'path'     => $path,
			'exists'   => true,
			'size'     => false === $size ? 0 : (int) $size,
			'modified' => false === $modified ? 0 : (int) $modified,
		);
	}

	/**
	 * Whether the plugin's protected debug-state marker is enabled.
	 *
	 * @return bool
	 */
	public static function is_debug_enabled() {
		$marker = self::get_debug_marker_path();

		return '' !== $marker && is_file( $marker ) && ! is_link( $marker );
	}

	/**
	 * Read when the current session started and when it ends.
	 *
	 * @return array Unix timestamps "started" and "expires". Zero means unknown or no end.
	 */
	public static function get_session_times() {
		$times = array(
			'started' => 0,
			'expires' => 0,
		);

		if ( ! self::is_debug_enabled() ) {
			return $times;
		}

		$contents = file_get_contents( self::get_debug_marker_path(), false, null, 0, 200 );

		if ( ! is_string( $contents ) ) {
			return $times;
		}

		$times['started'] = (int) strtotime( strtok( $contents, "\n" ) );

		if ( preg_match( '/^expires:(\d+)$/m', $contents, $matches ) ) {
			$times['expires'] = (int) $matches[1];
		}

		return $times;
	}

	/**
	 * Exclusively create or safely remove the protected debug-state marker.
	 *
	 * @param bool $enabled    Whether debugging should be enabled.
	 * @param int  $expires_at UTC Unix timestamp when logging ends, or zero for no end.
	 * @return true|WP_Error
	 */
	public static function set_debug_enabled( $enabled, $expires_at = 0 ) {
		$directory = self::get_log_directory();
		$marker    = self::get_debug_marker_path();

		if ( ! $directory || ! $marker ) {
			return new WP_Error(
				'wdlc_marker_path_unavailable',
				__( 'The protected debug-state marker path could not be resolved from the uploads directory.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! $enabled ) {
			if ( ! file_exists( $marker ) && ! is_link( $marker ) ) {
				return true;
			}

			if ( is_link( $marker ) || ! is_file( $marker ) ) {
				return new WP_Error(
					'wdlc_marker_invalid',
					__( 'The debug-state marker is not a regular plugin-owned file.', 'w3netlab-debug-log-console' )
				);
			}

			if ( ! @unlink( $marker ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Marker deletion must not be redirected by the wp_delete_file filter because it controls debugging state.
				return new WP_Error(
					'wdlc_marker_remove_failed',
					__( 'The protected debug-state marker could not be removed.', 'w3netlab-debug-log-console' )
				);
			}

			clearstatcache( true, $marker );

			return true;
		}

		if ( ! is_dir( $directory ) || ! wp_is_writable( $directory ) ) {
			return new WP_Error(
				'wdlc_marker_directory_unavailable',
				__( 'The protected log directory is unavailable or not writable.', 'w3netlab-debug-log-console' )
			);
		}

		// A new session replaces the running one, including its end time.
		if ( self::is_debug_enabled() ) {
			$removed = self::set_debug_enabled( false );

			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
		}

		if ( file_exists( $marker ) || is_link( $marker ) ) {
			return new WP_Error(
				'wdlc_marker_invalid',
				__( 'The debug-state marker path is occupied by an unexpected file.', 'w3netlab-debug-log-console' )
			);
		}

		$contents = gmdate( 'c' ) . "\n" . ( $expires_at > 0 ? 'expires:' . (int) $expires_at . "\n" : '' );
		$handle   = @fopen( $marker, 'x+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive creation prevents replacing another file at the validated marker path.

		if ( false === $handle ) {
			return new WP_Error(
				'wdlc_marker_write_failed',
				__( 'The protected debug-state marker could not be created.', 'w3netlab-debug-log-console' )
			);
		}

		$written = fwrite( $handle, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes only timestamps to an exclusively created plugin-owned marker.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the exclusively created marker stream.

		if ( strlen( $contents ) !== $written ) {
			@unlink( $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged -- Removes only the incomplete marker created by this request.
			return new WP_Error(
				'wdlc_marker_write_failed',
				__( 'The protected debug-state marker could not be written completely.', 'w3netlab-debug-log-console' )
			);
		}

		clearstatcache( true, $marker );

		return self::is_debug_enabled()
			? true
			: new WP_Error(
				'wdlc_marker_verify_failed',
				__( 'The protected debug-state marker could not be verified.', 'w3netlab-debug-log-console' )
			);
	}

	/**
	 * Read the end of the log without loading an unlimited file into memory.
	 *
	 * @return array|WP_Error
	 */
	public static function read_tail() {
		$path = self::get_log_path();

		if ( ! $path || ! file_exists( $path ) ) {
			return array(
				'lines'     => array(),
				'truncated' => false,
				'size'      => 0,
				'modified'  => 0,
			);
		}

		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error(
				'wdlc_log_not_readable',
				__( 'The log file is not a readable regular file.', 'w3netlab-debug-log-console' )
			);
		}

		$size = filesize( $path );

		if ( false === $size || 0 === $size ) {
			return array(
				'lines'     => array(),
				'truncated' => false,
				'size'      => 0,
				'modified'  => filemtime( $path ),
			);
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A seekable stream is required to read only a bounded tail of a potentially large log.

		if ( false === $handle ) {
			return new WP_Error(
				'wdlc_log_open_failed',
				__( 'The log file could not be opened.', 'w3netlab-debug-log-console' )
			);
		}

		$start     = max( 0, $size - self::MAX_BYTES );
		$truncated = $start > 0;

		if ( $start > 0 ) {
			fseek( $handle, $start );
			fgets( $handle );

			// One line can be longer than the whole limit. Show its end instead of nothing.
			if ( ftell( $handle ) >= $size ) {
				fseek( $handle, $start );
			}
		}

		$contents = (string) stream_get_contents( $handle, self::MAX_BYTES );

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the bounded tail-reading stream.

		// Not \R: without the u modifier it also splits inside some UTF-8 letters.
		$lines = preg_split( '/\r\n|\n|\r/', rtrim( $contents, "\r\n" ) );
		$lines = is_array( $lines ) && array( '' ) !== $lines ? $lines : array();

		if ( count( $lines ) > self::MAX_LINES ) {
			$lines     = array_slice( $lines, -self::MAX_LINES );
			$truncated = true;
		}

		$lines = array_map( array( __CLASS__, 'make_line_displayable' ), $lines );

		return array(
			'lines'     => $lines,
			'truncated' => $truncated,
			'size'      => $size,
			'modified'  => filemtime( $path ),
		);
	}

	/**
	 * Replace invalid UTF-8 bytes, because esc_html() returns nothing for them.
	 *
	 * The log file itself is never changed.
	 *
	 * @param string $line Log line.
	 * @return string
	 */
	private static function make_line_displayable( $line ) {
		if ( 1 === preg_match( '//u', $line ) || ! in_array( strtolower( get_option( 'blog_charset' ) ), array( 'utf-8', 'utf8' ), true ) ) {
			return $line;
		}

		if ( function_exists( 'wp_scrub_utf8' ) ) {
			return wp_scrub_utf8( $line );
		}

		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $line, 'UTF-8', 'UTF-8' );
		}

		return preg_replace( '/[^\x09\x20-\x7E]/', '?', $line );
	}

	/**
	 * Group physical log lines into complete entries for client-side filtering.
	 *
	 * @param array $lines Log lines.
	 * @return array
	 */
	public static function group_lines_into_entries( $lines ) {
		$entries = array();

		foreach ( $lines as $line ) {
			$line = (string) $line;

			if ( empty( $entries ) || self::is_log_entry_start( $line ) ) {
				$entries[] = array(
					'level' => self::detect_level( $line ),
					'lines' => array(),
				);
			}

			$entry_index                        = count( $entries ) - 1;
			$entries[ $entry_index ]['lines'][] = $line;
		}

		return $entries;
	}

	/**
	 * Determine whether a physical line starts a new log entry.
	 *
	 * @param string $line Log line.
	 * @return bool
	 */
	private static function is_log_entry_start( $line ) {
		if (
			preg_match(
				'/^\[(?:\d{2}-[A-Za-z]{3}-\d{4}|\d{4}-\d{2}-\d{2})[^\]]*\]\s+/',
				$line
			)
		) {
			return true;
		}

		return (bool) preg_match(
			'/^(?:PHP\s+)?(?:Fatal error|Parse error|Warning|Notice|Deprecated|Error|Uncaught\b)/i',
			ltrim( $line )
		);
	}

	/**
	 * Clear the plugin-owned log file.
	 *
	 * @return true|WP_Error
	 */
	public static function clear() {
		$path = self::get_log_path();

		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error(
				'wdlc_log_missing',
				__( 'The log file does not exist yet.', 'w3netlab-debug-log-console' )
			);
		}

		if ( is_link( $path ) || ! is_file( $path ) || ! wp_is_writable( $path ) ) {
			return new WP_Error(
				'wdlc_log_not_writable',
				__( 'The log file is not a writable regular file.', 'w3netlab-debug-log-console' )
			);
		}

		if ( false === file_put_contents( $path, '', LOCK_EX ) ) {
			return new WP_Error(
				'wdlc_log_clear_failed',
				__( 'The log file could not be cleared.', 'w3netlab-debug-log-console' )
			);
		}

		clearstatcache( true, $path );

		return true;
	}

	/**
	 * Move the active log to one protected archive and recreate the active file.
	 *
	 * @return true|WP_Error
	 */
	public static function rotate() {
		$path         = self::get_log_path();
		$rotated_path = self::get_rotated_log_path();

		if ( ! $path || ! $rotated_path || ! file_exists( $path ) ) {
			return new WP_Error(
				'wdlc_log_rotate_missing',
				__( 'The active log file is not available for rotation.', 'w3netlab-debug-log-console' )
			);
		}

		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) || ! wp_is_writable( $path ) ) {
			return new WP_Error(
				'wdlc_log_rotate_invalid',
				__( 'The active log is not a readable and writable regular file.', 'w3netlab-debug-log-console' )
			);
		}

		if (
			! self::is_valid_rotated_log_path( $rotated_path )
			|| file_exists( $rotated_path )
			|| is_link( $rotated_path )
		) {
			return new WP_Error(
				'wdlc_log_archive_exists',
				__( 'A previous-log archive already exists. Download and delete it before rotating again.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! @rename( $path, $rotated_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory rename atomically archives a potentially large log without copying it into memory.
			return new WP_Error(
				'wdlc_log_archive_rename',
				__( 'The active log could not be moved atomically to the protected archive.', 'w3netlab-debug-log-console' )
			);
		}

		$file_result = self::ensure_log_file( $path );

		if ( is_wp_error( $file_result ) ) {
			if ( ! file_exists( $path ) && ! is_link( $path ) ) {
				@rename( $rotated_path, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Best-effort rollback restores the validated active log after creation failure.
			}

			return new WP_Error(
				'wdlc_log_rotate_recreate',
				sprintf(
					/* translators: %s: active-log recreation error. */
					__( 'The log was archived, but a new active log could not be prepared: %s', 'w3netlab-debug-log-console' ),
					$file_result->get_error_message()
				)
			);
		}

		clearstatcache( true, $path );
		clearstatcache( true, $rotated_path );

		return true;
	}

	/**
	 * Delete the previous rotated log after explicit administrator approval.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_rotated_log() {
		$path = self::get_rotated_log_path();

		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error(
				'wdlc_rotated_log_missing',
				__( 'The previous-log archive does not exist.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! self::is_valid_rotated_log_path( $path ) || ! is_file( $path ) || ! wp_is_writable( $path ) ) {
			return new WP_Error(
				'wdlc_rotated_log_not_writable',
				__( 'The previous-log archive is not a writable regular plugin-owned file.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only the validated plugin-owned previous-log archive.
			return new WP_Error(
				'wdlc_rotated_log_delete_failed',
				__( 'The previous-log archive could not be deleted.', 'w3netlab-debug-log-console' )
			);
		}

		clearstatcache( true, $path );

		return true;
	}

	/**
	 * Detect a useful severity for client-side filtering.
	 *
	 * @param string $line Log line.
	 * @return string
	 */
	public static function detect_level( $line ) {
		$line = strtolower( $line );

		// Trust the label PHP writes, not words inside the message.
		if ( preg_match( '/^(?:\[[^\]]*\]\s*)?php\s+([a-z ]+?):/', $line, $matches ) ) {
			$label = $matches[1];

			if ( preg_match( '/fatal|parse|core error|compile error/', $label ) ) {
				return 'fatal';
			}

			foreach ( array( 'warning', 'deprecated', 'notice' ) as $level ) {
				if ( false !== strpos( $label, $level ) ) {
					return $level;
				}
			}
		}

		if ( false !== strpos( $line, 'fatal error' ) || false !== strpos( $line, 'parse error' ) ) {
			return 'fatal';
		}

		if ( false !== strpos( $line, 'warning' ) ) {
			return 'warning';
		}

		if ( false !== strpos( $line, 'deprecated' ) ) {
			return 'deprecated';
		}

		if ( false !== strpos( $line, 'notice' ) ) {
			return 'notice';
		}

		if ( false !== strpos( $line, 'error' ) || false !== strpos( $line, 'exception' ) ) {
			return 'error';
		}

		return 'other';
	}

	/**
	 * Remove plugin-owned log storage during uninstall.
	 *
	 * @return true|WP_Error
	 */
	public static function remove_storage() {
		$errors    = array();
		$path      = self::get_log_path();
		$archive   = self::get_rotated_log_path();
		$directory = self::get_log_directory();
		$marker    = self::set_debug_enabled( false );

		if ( is_wp_error( $marker ) ) {
			$errors[] = $marker->get_error_message();
		}

		if ( $path && file_exists( $path ) && ! is_link( $path ) && ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only the validated randomized plugin-owned log during uninstall.
			$errors[] = __( 'The protected log file could not be deleted.', 'w3netlab-debug-log-console' );
		}

		if ( $archive && file_exists( $archive ) && ! is_link( $archive ) && ! @unlink( $archive ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only the derived validated plugin-owned archive during uninstall.
			$errors[] = __( 'The protected previous-log archive could not be deleted.', 'w3netlab-debug-log-console' );
		}

		if ( $directory && ! self::delete_remaining_logs( $directory ) ) {
			$errors[] = __( 'At least one older protected log file could not be deleted.', 'w3netlab-debug-log-console' );
		} elseif ( $directory ) {
			foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $filename ) {
				$protection_path = trailingslashit( $directory ) . $filename;

				if (
					file_exists( $protection_path )
					&& ! is_link( $protection_path )
					&& ! @unlink( $protection_path ) // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only known plugin-created protection files during uninstall.
				) {
					$errors[] = sprintf(
						/* translators: %s: protection filename. */
						__( 'The protection file %s could not be deleted.', 'w3netlab-debug-log-console' ),
						$filename
					);
				}
			}

			if ( is_dir( $directory ) ) {
				@rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the plugin-owned directory only when it is empty.
			}
		}

		self::delete_path_option();

		return empty( $errors )
			? true
			: new WP_Error( 'wdlc_storage_remove_failed', implode( ' ', $errors ) );
	}

	/**
	 * Delete logs left behind when an earlier log path was replaced.
	 *
	 * @param string $directory Validated plugin storage directory.
	 * @return bool False when a log is still there and needs the protection files.
	 */
	private static function delete_remaining_logs( $directory ) {
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return true;
		}

		$filenames = scandir( $directory );
		$complete  = is_array( $filenames );

		foreach ( $complete ? $filenames : array() as $filename ) {
			if ( ! preg_match( '/^debug-[a-z0-9]{24}(?:-previous)?\.log$/', $filename ) ) {
				continue;
			}

			$path = trailingslashit( $directory ) . $filename;

			if ( is_link( $path ) || ! is_file( $path ) || ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only regular files with the plugin's own log filename pattern during uninstall.
				$complete = false;
			}
		}

		return $complete;
	}

	/**
	 * Ensure the log path is a regular writable file.
	 *
	 * @param string $path Absolute log path.
	 * @return true|WP_Error
	 */
	private static function ensure_log_file( $path ) {
		if ( file_exists( $path ) || is_link( $path ) ) {
			if ( is_link( $path ) || ! is_file( $path ) || ! wp_is_writable( $path ) ) {
				return new WP_Error(
					'wdlc_log_file_invalid',
					__( 'The protected log path is not a writable regular file.', 'w3netlab-debug-log-console' )
				);
			}

			return true;
		}

		$handle = @fopen( $path, 'x+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation prevents overwriting or racing an existing path.

		if ( false === $handle ) {
			return new WP_Error(
				'wdlc_log_file_create_failed',
				__( 'The protected log file could not be created.', 'w3netlab-debug-log-console' )
			);
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the exclusively created plugin-owned log.

		return true;
	}

	/**
	 * Validate the archive path derived from the active randomized log.
	 *
	 * @param mixed $path Possible archive path.
	 * @return bool
	 */
	private static function is_valid_rotated_log_path( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		$path      = wp_normalize_path( $path );
		$directory = wp_normalize_path( self::get_log_directory() );

		if ( '' === $directory || wp_normalize_path( dirname( $path ) ) !== $directory ) {
			return false;
		}

		if ( ! preg_match( '/^debug-[a-z0-9]{24}-previous\.log$/', basename( $path ) ) ) {
			return false;
		}

		return ! is_link( $path );
	}

	/**
	 * Add common web-server protection files.
	 *
	 * @param string $directory Log directory.
	 * @return true|WP_Error
	 */
	private static function write_protection_files( $directory ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n      <requestFiltering>\n        <hiddenSegments>\n          <add segment=\"w3netlab-debug-log-console\" />\n        </hiddenSegments>\n      </requestFiltering>\n    </security>\n  </system.webServer>\n</configuration>\n",
		);

		foreach ( $files as $filename => $contents ) {
			$path = trailingslashit( $directory ) . $filename;

			if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
				return new WP_Error(
					'wdlc_protection_file_invalid',
					sprintf(
						/* translators: %s: protection filename. */
						__( 'The protection path %s is occupied by an unexpected file.', 'w3netlab-debug-log-console' ),
						$filename
					)
				);
			}

			if ( false === file_put_contents( $path, $contents, LOCK_EX ) ) {
				return new WP_Error(
					'wdlc_protection_file_failed',
					sprintf(
						/* translators: %s: protection filename. */
						__( 'The protection file %s could not be written.', 'w3netlab-debug-log-console' ),
						$filename
					)
				);
			}
		}

		return true;
	}

	/**
	 * Resolve the canonical plugin storage directory at runtime.
	 *
	 * @return string|WP_Error
	 */
	private static function resolve_log_directory() {
		$switched = false;

		if ( is_multisite() ) {
			$main_site_id = (int) get_main_site_id();

			if ( get_current_blog_id() !== $main_site_id ) {
				switch_to_blog( $main_site_id );
				$switched = true;
			}
		}

		try {
			$uploads = wp_upload_dir( null, false );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		if (
			! is_array( $uploads )
			|| ! empty( $uploads['error'] )
			|| empty( $uploads['basedir'] )
			|| ! is_string( $uploads['basedir'] )
		) {
			return new WP_Error(
				'wdlc_upload_directory_unavailable',
				__( 'WordPress could not resolve a usable uploads directory for protected log storage.', 'w3netlab-debug-log-console' )
			);
		}

		$base_directory = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );

		if ( ! self::is_absolute_path( $base_directory ) ) {
			return new WP_Error(
				'wdlc_upload_directory_invalid',
				__( 'The resolved uploads directory is not an absolute filesystem path.', 'w3netlab-debug-log-console' )
			);
		}

		$directory = $base_directory . '/' . self::STORAGE_DIRECTORY;

		if ( is_link( $directory ) ) {
			return new WP_Error(
				'wdlc_upload_directory_symlink',
				__( 'The protected uploads subdirectory path is occupied by a symbolic link.', 'w3netlab-debug-log-console' )
			);
		}

		return $directory;
	}

	/**
	 * Determine whether a filesystem path is absolute.
	 *
	 * @param string $path Filesystem path.
	 * @return bool
	 */
	private static function is_absolute_path( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		if ( path_is_absolute( $path ) ) {
			return true;
		}

		return 1 === preg_match( '#^[a-zA-Z]:[\\\\/]#', $path );
	}

	/**
	 * Read the correctly scoped log-path option.
	 *
	 * @return mixed
	 */
	private static function get_path_option() {
		if ( ! is_multisite() ) {
			return get_option( self::PATH_OPTION, '' );
		}

		$path = get_site_option( self::PATH_OPTION, null );

		if ( null === $path ) {
			$path = get_option( self::PATH_OPTION, '' );

			if ( is_string( $path ) && '' !== $path ) {
				update_site_option( self::PATH_OPTION, $path );
				delete_option( self::PATH_OPTION );
			}
		}

		return $path;
	}

	/**
	 * Update the correctly scoped log-path option.
	 *
	 * @param string $path Normalized log path.
	 * @return bool
	 */
	private static function update_path_option( $path ) {
		return is_multisite()
			? update_site_option( self::PATH_OPTION, $path )
			: update_option( self::PATH_OPTION, $path, false );
	}

	/**
	 * Delete the correctly scoped log-path option.
	 *
	 * @return bool
	 */
	private static function delete_path_option() {
		return is_multisite()
			? delete_site_option( self::PATH_OPTION )
			: delete_option( self::PATH_OPTION );
	}
}
