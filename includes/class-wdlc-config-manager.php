<?php
/**
 * Manages the debug settings in wp-config.php.
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Safely manages the plugin-owned block and explicitly preserved definitions.
 */
final class WDLC_Config_Manager {

	const BEGIN_MARKER             = '/* BEGIN W3NetLab Debug Log Console */';
	const END_MARKER               = '/* END W3NetLab Debug Log Console */';
	const LEGACY_BEGIN_MARKER      = '/* BEGIN Debug Log Console for WordPress */';
	const LEGACY_END_MARKER        = '/* END Debug Log Console for WordPress */';
	const CONFIGURED_PATH_CONSTANT = 'WDLC_CONFIGURED_LOG_PATH';
	const MARKER_PATH_CONSTANT     = 'WDLC_DEBUG_MARKER_PATH';
	const PRESERVED_BEGIN_PREFIX   = '/* BEGIN WDLC PRESERVED DEBUG DEFINITION ';
	const PRESERVED_SOURCE_PREFIX  = '/* WDLC PRESERVED SOURCE ';
	const PRESERVED_END_PREFIX     = '/* END WDLC PRESERVED DEBUG DEFINITION ';
	const DEBUG_CONSTANTS          = array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY' );

	/**
	 * Locate the wp-config.php file WordPress is using.
	 *
	 * @return string|false
	 */
	public static function get_config_path() {
		$root_config = ABSPATH . 'wp-config.php';

		if ( file_exists( $root_config ) ) {
			return $root_config;
		}

		$parent_directory = dirname( untrailingslashit( ABSPATH ) );
		$parent_config    = $parent_directory . '/wp-config.php';

		// WordPress ignores a parent wp-config.php that belongs to another installation.
		if ( file_exists( $parent_config ) && ! file_exists( $parent_directory . '/wp-settings.php' ) ) {
			return $parent_config;
		}

		return false;
	}

	/**
	 * Return configuration status for the admin screen.
	 *
	 * @return array
	 */
	public static function get_status() {
		$path = self::get_config_path();

		$status = array(
			'path'                          => $path ? wp_normalize_path( $path ) : '',
			'exists'                        => false !== $path,
			'readable'                      => false,
			'writable'                      => false,
			'file_mods_allowed'             => wp_is_file_mod_allowed( 'wdlc_edit_wp_config' ),
			'setup_allowed'                 => false,
			'self_ending'                   => false,
			'only_default_definition'       => false,
			'managed'                       => false,
			'managed_enabled'               => false,
			'marker_enabled'                => false,
			'marker_control_ready'          => false,
			'managed_position_valid'        => false,
			'runtime_configuration_ready'   => false,
			'runtime_configuration_error'   => false,
			'legacy_managed'                => false,
			'host_configuration'            => false,
			'host_configuration_error'      => false,
			'configured_log_path'           => '',
			'configured_marker_path'        => '',
			'external_definitions'          => array(),
			'external_definition_details'   => array(),
			'conflicts_resolvable'          => false,
			'guarded_definitions'           => array(),
			'preserved_configuration'       => false,
			'preserved_definitions'         => array(),
			'preserved_configuration_error' => '',
		);

		if ( ! $path ) {
			return self::apply_runtime_configuration_status( $status );
		}

		$status['readable'] = is_readable( $path );
		$status['writable'] = wp_is_writable( $path );

		// Respect DISALLOW_FILE_MODS for setup. Removing the plugin's own block stays possible.
		$status['setup_allowed'] = $status['writable'] && $status['file_mods_allowed'];

		if ( ! $status['readable'] ) {
			return self::apply_runtime_configuration_status( $status );
		}

		$contents = file_get_contents( $path );

		if ( false === $contents ) {
			return self::apply_runtime_configuration_status( $status );
		}

		$block                            = self::get_managed_block( $contents );
		$status['managed']                = '' !== $block;
		$status['legacy_managed']         = $status['managed'] && false === strpos( $block, '$wdlc_debug_enabled' );
		$status['self_ending']            = false !== strpos( $block, '$wdlc_debug_expires' );
		$status['configured_log_path']    = self::extract_configured_log_path_from_block( $block );
		$status['configured_marker_path'] = self::extract_marker_path_from_block( $block );
		$status['marker_enabled']         = WDLC_Log_Manager::is_debug_enabled();

		$without_block = self::strip_managed_block( $contents );
		$preserved     = self::inspect_preserved_definitions( $without_block );

		if ( is_wp_error( $preserved ) ) {
			$status['preserved_configuration_error'] = $preserved->get_error_message();
			$preserved                               = array();
		}

		$status['preserved_definitions']   = $preserved;
		$status['preserved_configuration'] = ! empty( $preserved );

		$analysis_contents                     = self::mask_managed_block_for_analysis( $contents );
		$analysis                              = self::analyze_debug_definitions( $analysis_contents );
		$status['external_definitions']        = $analysis['names'];
		$status['external_definition_details'] = $analysis['external_definitions'];
		$status['guarded_definitions']         = $analysis['guarded_definitions'];
		$status['conflicts_resolvable']        = ! empty( $analysis['names'] )
			&& $analysis['resolvable']
			&& $status['setup_allowed']
			&& empty( $status['preserved_configuration_error'] )
			&& ! array_intersect( $analysis['names'], wp_list_pluck( $preserved, 'name' ) );

		// The setting every new WordPress site has.
		$status['only_default_definition'] = $status['conflicts_resolvable']
			&& array( 'WP_DEBUG' ) === $analysis['names']
			&& 'false' === $analysis['external_definitions'][0]['display_value'];

		$status['managed_position_valid'] = self::is_managed_block_position_valid(
			$contents,
			$analysis['guarded_definitions']
		);

		if ( $status['legacy_managed'] ) {
			$status['managed_enabled'] = (bool) preg_match(
				'/define\s*\(\s*([\'"])WP_DEBUG\1\s*,\s*true\s*\)\s*;/i',
				$block
			);
		} elseif (
			$status['managed']
			&& '' !== $status['configured_log_path']
			&& '' !== $status['configured_marker_path']
		) {
			$runtime_matches = self::runtime_values_match(
				$status['configured_log_path'],
				$status['marker_enabled']
			);

			$status['runtime_configuration_ready'] = $runtime_matches
				&& $status['managed_position_valid']
				&& empty( $status['external_definitions'] )
				&& empty( $status['preserved_configuration_error'] );
			$status['runtime_configuration_error'] = ! $status['runtime_configuration_ready'];
			$status['marker_control_ready']        = $status['runtime_configuration_ready'];
			$status['managed_enabled']             = $status['marker_enabled']
				&& $status['runtime_configuration_ready'];
		}

		return self::apply_runtime_configuration_status( $status );
	}

	/**
	 * Enable or disable plugin-managed WordPress debugging.
	 *
	 * @param bool   $enabled           Whether debugging should be enabled.
	 * @param string $log_path          Absolute log path when enabling.
	 * @param bool   $resolve_conflicts Whether to preserve supported manual definitions.
	 * @param int    $expires_at        UTC Unix timestamp when logging ends, or zero for no end.
	 * @return true|WP_Error
	 */
	public static function set_enabled( $enabled, $log_path = '', $resolve_conflicts = false, $expires_at = 0 ) {
		if ( ! $enabled ) {
			$marker_result = WDLC_Log_Manager::set_debug_enabled( false );

			if ( is_wp_error( $marker_result ) ) {
				return $marker_result;
			}

			$status = self::get_status();

			return ! empty( $status['legacy_managed'] )
				? self::remove_managed_block()
				: true;
		}

		if ( empty( $log_path ) || ! self::is_absolute_path( $log_path ) ) {
			return new WP_Error(
				'wdlc_invalid_log_path',
				__( 'A valid absolute log path is required to enable debugging.', 'w3netlab-debug-log-console' )
			);
		}

		$marker_path = WDLC_Log_Manager::get_debug_marker_path();

		if ( ! self::is_absolute_path( $marker_path ) ) {
			return new WP_Error(
				'wdlc_invalid_marker_path',
				__( 'The protected debug-state marker path is invalid.', 'w3netlab-debug-log-console' )
			);
		}

		$status = self::get_status();

		if (
			empty( $status['external_definitions'] )
			&& empty( $status['preserved_configuration_error'] )
			&& ! empty( $status['managed'] )
			&& empty( $status['legacy_managed'] )
			&& ! empty( $status['marker_control_ready'] )
			&& ! empty( $status['managed_position_valid'] )
			&& wp_normalize_path( $log_path ) === $status['configured_log_path']
			&& wp_normalize_path( $marker_path ) === $status['configured_marker_path']
		) {
			$upgrade_result = self::upgrade_managed_block( $status, $log_path, $marker_path );

			return is_wp_error( $upgrade_result )
				? $upgrade_result
				: WDLC_Log_Manager::set_debug_enabled( true, $expires_at );
		}

		if ( empty( $status['file_mods_allowed'] ) ) {
			return new WP_Error(
				'wdlc_file_mods_not_allowed',
				__( 'This site does not allow file changes from the dashboard (DISALLOW_FILE_MODS), so wp-config.php was not changed.', 'w3netlab-debug-log-console' )
			);
		}

		$path = self::get_config_path();

		if ( ! $path ) {
			return new WP_Error(
				'wdlc_config_missing',
				__( 'The plugin could not locate wp-config.php.', 'w3netlab-debug-log-console' )
			);
		}

		$original = self::read_config( $path );

		if ( is_wp_error( $original ) ) {
			return $original;
		}

		$contents  = self::strip_managed_block( $original );
		$contents  = self::restore_empty_standard_debug_guard( $contents );
		$preserved = self::inspect_preserved_definitions( $contents );

		if ( is_wp_error( $preserved ) ) {
			return $preserved;
		}

		$analysis = self::analyze_debug_definitions( $contents );
		$external = $analysis['names'];

		if ( ! empty( $external ) ) {
			if ( ! $resolve_conflicts ) {
				return new WP_Error(
					'wdlc_external_debug_constants',
					sprintf(
						/* translators: %s: comma-separated list of constants. */
						__( 'These debug constants are managed outside this plugin: %s. Review and approve the conflict-resolution option before enabling logging.', 'w3netlab-debug-log-console' ),
						implode( ', ', $external )
					)
				);
			}

			if (
				! $analysis['resolvable']
				|| array_intersect( $external, wp_list_pluck( $preserved, 'name' ) )
			) {
				return new WP_Error(
					'wdlc_debug_conflicts_unsafe',
					__( 'The detected debug definitions cannot be preserved automatically because their syntax is ambiguous or duplicates an already preserved setting. No changes were made.', 'w3netlab-debug-log-console' )
				);
			}

			$contents = self::preserve_debug_definitions( $contents, $analysis['external_definitions'] );

			if ( is_wp_error( $contents ) ) {
				return $contents;
			}
		}

		$final_analysis = self::analyze_debug_definitions( $contents );

		if ( ! empty( $final_analysis['names'] ) ) {
			return new WP_Error(
				'wdlc_debug_conflicts_remain',
				__( 'At least one active debug definition remains after conflict resolution. No configuration changes were written.', 'w3netlab-debug-log-console' )
			);
		}

		$block   = self::build_managed_block( $log_path, $marker_path );
		$updated = self::insert_managed_block( $contents, $block, $final_analysis );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		if ( $updated !== $original ) {
			$result = self::write_config( $path, $updated, $original );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$marker_result = WDLC_Log_Manager::set_debug_enabled( true, $expires_at );

		if ( is_wp_error( $marker_result ) && $updated !== $original ) {
			WDLC_Log_Manager::set_debug_enabled( false );
			$rollback = self::write_config( $path, $original, $updated );

			if ( is_wp_error( $rollback ) ) {
				return new WP_Error(
					'wdlc_enable_rollback_failed',
					sprintf(
						/* translators: 1: marker error, 2: rollback error. */
						__( 'The debug marker could not be created (%1$s), and the previous configuration could not be restored automatically (%2$s). Plugin-managed debugging remains inactive. The managed configuration may be incomplete; contact your hosting provider before trying again.', 'w3netlab-debug-log-console' ),
						$marker_result->get_error_message(),
						$rollback->get_error_message()
					)
				);
			}
		}

		return $marker_result;
	}

	/**
	 * Replace a working block from an older version with the current one.
	 *
	 * The older block keeps working, so a file that cannot be changed is not an error.
	 *
	 * @param array  $status      Current configuration status.
	 * @param string $log_path    Absolute log path.
	 * @param string $marker_path Absolute debug-state marker path.
	 * @return true|WP_Error Error only when the file could not be put back after a failed write.
	 */
	private static function upgrade_managed_block( $status, $log_path, $marker_path ) {
		if ( $status['self_ending'] || $status['host_configuration'] || ! $status['setup_allowed'] ) {
			return true;
		}

		$path     = self::get_config_path();
		$original = $path ? self::read_config( $path ) : false;

		if ( ! is_string( $original ) ) {
			return true;
		}

		$old_block = self::get_managed_block( $original );
		$new_block = str_replace( "\n", self::detect_line_ending( $original ), self::build_managed_block( $log_path, $marker_path ) );

		if ( '' === $old_block || 1 !== substr_count( $original, $old_block ) ) {
			return true;
		}

		$result = self::write_config( $path, str_replace( $old_block, $new_block, $original ), $original );

		return is_wp_error( $result ) && self::read_config( $path ) !== $original ? $result : true;
	}

	/**
	 * Remove only this plugin's managed block.
	 *
	 * @return true|WP_Error
	 */
	public static function remove_managed_block() {
		$marker_result = WDLC_Log_Manager::set_debug_enabled( false );
		$path          = self::get_config_path();

		if ( ! $path ) {
			return is_wp_error( $marker_result )
				? $marker_result
				: new WP_Error(
					'wdlc_config_missing',
					__( 'The plugin could not locate wp-config.php.', 'w3netlab-debug-log-console' )
				);
		}

		$original = self::read_config( $path );

		if ( is_wp_error( $original ) ) {
			return $original;
		}

		$updated   = self::strip_managed_block( $original );
		$updated   = self::restore_empty_standard_debug_guard( $updated );
		$preserved = self::inspect_preserved_definitions( $updated );

		if ( is_wp_error( $preserved ) ) {
			return $preserved;
		}

		if ( ! empty( $preserved ) ) {
			$analysis = self::analyze_debug_definitions( $updated );

			if ( array_intersect( $analysis['names'], wp_list_pluck( $preserved, 'name' ) ) ) {
				return new WP_Error(
					'wdlc_preserved_definition_restore_conflict',
					__( 'A new manual definition conflicts with a setting preserved by Debug Log Console. Restoration is paused to protect the original configuration; contact your hosting provider or site administrator for assistance.', 'w3netlab-debug-log-console' )
				);
			}
		}

		$updated = self::restore_preserved_definitions( $updated );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		if ( $updated !== $original ) {
			$result = self::write_config( $path, $updated, $original );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return is_wp_error( $marker_result ) ? $marker_result : true;
	}

	/**
	 * Build the managed configuration block.
	 *
	 * Each WordPress constant is defined only when it is still free. Otherwise PHP
	 * would print a warning on every page of a site that sets it somewhere else.
	 *
	 * The block also checks the end time saved in the marker, so logging stops on
	 * time even when the plugin can no longer run.
	 *
	 * @param string $log_path    Absolute log path.
	 * @param string $marker_path Absolute debug-state marker path.
	 * @return string
	 */
	private static function build_managed_block( $log_path, $marker_path ) {
		$log_path    = wp_normalize_path( $log_path );
		$marker_path = wp_normalize_path( $marker_path );

		$exported_marker_path = var_export( $marker_path, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Safely serializes a filesystem path into generated PHP configuration.
		$exported_log_path    = var_export( $log_path, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Safely serializes a filesystem path into generated PHP configuration.

		return self::BEGIN_MARKER . "\n"
			. "define( '" . self::CONFIGURED_PATH_CONSTANT . "', " . $exported_log_path . " );\n"
			. "define( '" . self::MARKER_PATH_CONSTANT . "', " . $exported_marker_path . " );\n"
			. '$wdlc_debug_enabled = is_file( ' . self::MARKER_PATH_CONSTANT . " );\n"
			. "\$wdlc_debug_expires = array();\n"
			. "if ( \$wdlc_debug_enabled && preg_match( '/^expires:(\\d+)\$/m', (string) @file_get_contents( " . self::MARKER_PATH_CONSTANT . " ), \$wdlc_debug_expires ) ) {\n"
			. "\t\$wdlc_debug_enabled = time() < (int) \$wdlc_debug_expires[1];\n"
			. "}\n"
			. "if ( ! defined( 'WP_DEBUG' ) ) {\n"
			. "\tdefine( 'WP_DEBUG', \$wdlc_debug_enabled );\n"
			. "}\n"
			. "if ( ! defined( 'WP_DEBUG_LOG' ) ) {\n"
			. "\tdefine( 'WP_DEBUG_LOG', \$wdlc_debug_enabled ? " . self::CONFIGURED_PATH_CONSTANT . " : false );\n"
			. "}\n"
			. "if ( ! defined( 'WP_DEBUG_DISPLAY' ) ) {\n"
			. "\tdefine( 'WP_DEBUG_DISPLAY', false );\n"
			. "}\n"
			. "unset( \$wdlc_debug_enabled, \$wdlc_debug_expires );\n"
			. self::END_MARKER;
	}

	/**
	 * Build the exact marker-controlled block for a host-managed config file.
	 *
	 * @param string $log_path Absolute protected log path.
	 * @return string|WP_Error
	 */
	public static function get_host_configuration_block( $log_path ) {
		$marker_path = WDLC_Log_Manager::get_debug_marker_path();

		if (
			empty( $log_path )
			|| ! self::is_absolute_path( $log_path )
			|| ! WDLC_Log_Manager::is_valid_log_path( $log_path )
			|| ! self::is_absolute_path( $marker_path )
		) {
			return new WP_Error(
				'wdlc_host_configuration_path',
				__( 'The host configuration block could not be generated because its protected paths are invalid.', 'w3netlab-debug-log-console' )
			);
		}

		return self::build_managed_block( $log_path, $marker_path );
	}

	/**
	 * Recover the configured plugin-owned log path from runtime or wp-config.php.
	 *
	 * @return string
	 */
	public static function get_configured_log_path() {
		if ( defined( self::CONFIGURED_PATH_CONSTANT ) ) {
			$runtime_path = constant( self::CONFIGURED_PATH_CONSTANT );

			if ( WDLC_Log_Manager::is_valid_log_path( $runtime_path ) ) {
				return wp_normalize_path( $runtime_path );
			}
		}

		$path = self::get_config_path();

		if ( ! $path || ! is_readable( $path ) ) {
			return '';
		}

		$contents = file_get_contents( $path );

		if ( false === $contents ) {
			return '';
		}

		return self::extract_configured_log_path_from_block( self::get_managed_block( $contents ) );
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
	 * Insert the managed block at a safe configuration anchor.
	 *
	 * @param string $contents Configuration contents.
	 * @param string $block    Block to insert.
	 * @param array  $analysis Token-aware definition analysis.
	 * @return string|WP_Error
	 */
	private static function insert_managed_block( $contents, $block, $analysis ) {
		$line_ending = self::detect_line_ending( $contents );
		$anchors     = array();

		foreach ( $analysis['guarded_definitions'] as $definition ) {
			$anchors[] = (int) $definition['guard_start'];
		}

		$patterns = array(
			'/^[ \t]*\/\*\s*That(?:\'|’)?s all,[^\r\n]*\*\/[ \t]*$/mi',
			'/^[ \t]*if\s*\(\s*!\s*defined\s*\(\s*([\'"])ABSPATH\1\s*\)\s*\)\s*\{/mi',
			'/^[ \t]*require_once\s+ABSPATH\s*\.\s*([\'"])\/?wp-settings\.php\1\s*;/mi',
		);

		$anchors = array_merge( $anchors, self::find_code_anchors( $contents, $patterns ) );

		if ( empty( $anchors ) ) {
			return new WP_Error(
				'wdlc_config_anchor_missing',
				__( 'The plugin could not identify a safe insertion point in wp-config.php. No changes were made.', 'w3netlab-debug-log-console' )
			);
		}

		$offset = min( $anchors );
		$before = substr( $contents, 0, $offset );
		$after  = substr( $contents, $offset );

		if ( '' !== $before && ! preg_match( '/\R\z/', $before ) ) {
			$before .= $line_ending;
		}

		return $before
			. str_replace( "\n", $line_ending, $block )
			. $line_ending
			. $after;
	}

	/**
	 * Find the first place each pattern matches real code.
	 *
	 * A match inside a longer comment or a string is ignored, because text
	 * inserted there would break the configuration file.
	 *
	 * @param string $contents Configuration contents.
	 * @param array  $patterns Regular expressions that match from the start of a line.
	 * @return array Byte offsets.
	 */
	private static function find_code_anchors( $contents, $patterns ) {
		$token_starts = array();
		$offset       = 0;

		foreach ( token_get_all( $contents ) as $token ) {
			$token_starts[ $offset ] = true;
			$offset                 += strlen( is_array( $token ) ? $token[1] : $token );
		}

		$anchors = array();

		foreach ( $patterns as $pattern ) {
			if ( ! preg_match_all( $pattern, $contents, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}

			foreach ( $matches[0] as $match ) {
				$code_offset = $match[1] + strspn( $match[0], " \t" );

				if ( isset( $token_starts[ $code_offset ] ) ) {
					$anchors[] = $match[1];
					break;
				}
			}
		}

		return $anchors;
	}

	/**
	 * Extract the plugin-managed block.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private static function get_managed_block( $contents ) {
		$blocks = array();

		foreach ( self::managed_marker_pairs() as $markers ) {
			$pattern = '/'
				. preg_quote( $markers['begin'], '/' )
				. '.*?'
				. preg_quote( $markers['end'], '/' )
				. '/s';

			if ( preg_match( $pattern, $contents, $match, PREG_OFFSET_CAPTURE ) ) {
				$blocks[] = array(
					'block'  => $match[0][0],
					'offset' => $match[0][1],
				);
			}
		}

		if ( empty( $blocks ) ) {
			return '';
		}

		usort(
			$blocks,
			static function ( $first, $second ) {
				return $first['offset'] <=> $second['offset'];
			}
		);

		return $blocks[0]['block'];
	}

	/**
	 * Remove the plugin-managed block.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private static function strip_managed_block( $contents ) {
		foreach ( self::managed_marker_pairs() as $markers ) {
			$pattern = '/[ \t]*'
				. preg_quote( $markers['begin'], '/' )
				. '.*?'
				. preg_quote( $markers['end'], '/' )
				. '[ \t]*(?:\r?\n)?/s';

			$contents = preg_replace( $pattern, '', $contents );
		}

		return $contents;
	}

	/**
	 * Restore an empty guarded WP_DEBUG fallback.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private static function restore_empty_standard_debug_guard( $contents ) {
		$pattern = '/^([ \t]*)if\s*\(\s*!\s*defined\s*\(\s*([\'"])WP_DEBUG\2\s*\)\s*\)\s*\{\s*\}/mi';

		return preg_replace_callback(
			$pattern,
			static function ( $matches ) {
				$indent = $matches[1];

				return $indent . "if ( ! defined( 'WP_DEBUG' ) ) {\n"
					. $indent . "\tdefine( 'WP_DEBUG', false );\n"
					. $indent . '}';
			},
			$contents
		);
	}

	/**
	 * Mask the managed block while preserving every byte offset.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private static function mask_managed_block_for_analysis( $contents ) {
		foreach ( self::managed_marker_pairs() as $markers ) {
			$pattern = '/'
				. preg_quote( $markers['begin'], '/' )
				. '.*?'
				. preg_quote( $markers['end'], '/' )
				. '/s';

			$contents = preg_replace_callback(
				$pattern,
				static function ( $matches ) {
					return preg_replace( '/[^\r\n]/', ' ', $matches[0] );
				},
				$contents
			);
		}

		return $contents;
	}

	/**
	 * Return supported plugin-owned block markers.
	 *
	 * @return array
	 */
	private static function managed_marker_pairs() {
		return array(
			array(
				'begin' => self::BEGIN_MARKER,
				'end'   => self::END_MARKER,
			),
			array(
				'begin' => self::LEGACY_BEGIN_MARKER,
				'end'   => self::LEGACY_END_MARKER,
			),
		);
	}

	/**
	 * Analyze active debug definitions with PHP token awareness.
	 *
	 * @param string $contents Configuration contents.
	 * @return array
	 */
	private static function analyze_debug_definitions( $contents ) {
		$tokens       = token_get_all( $contents );
		$offsets      = array();
		$brace_depths = array();
		$offset       = 0;
		$brace_depth  = 0;
		$count        = count( $tokens );

		foreach ( $tokens as $index => $token ) {
			$offsets[ $index ]      = $offset;
			$brace_depths[ $index ] = $brace_depth;
			$offset                += strlen( is_array( $token ) ? $token[1] : $token );

			if ( '{' === $token ) {
				++$brace_depth;
			} elseif ( '}' === $token ) {
				$brace_depth = max( 0, $brace_depth - 1 );
			}
		}

		$definitions = array();

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if ( is_array( $token ) && T_CONST === $token[0] && 0 === $brace_depths[ $index ] ) {
				$definitions = array_merge( $definitions, self::find_const_debug_definitions( $tokens, $index ) );
				continue;
			}

			if (
				! is_array( $token )
				|| ! preg_match( '/(?:^|\\\\)define$/i', $token[1] )
			) {
				continue;
			}

			$open_index = self::next_significant_token_index( $tokens, $index + 1 );

			if ( null === $open_index || '(' !== $tokens[ $open_index ] ) {
				continue;
			}

			$name_index = self::next_significant_token_index( $tokens, $open_index + 1 );

			if (
				null === $name_index
				|| ! is_array( $tokens[ $name_index ] )
				|| T_CONSTANT_ENCAPSED_STRING !== $tokens[ $name_index ][0]
			) {
				continue;
			}

			$constant = strtoupper( trim( $tokens[ $name_index ][1], "'\"" ) );

			if ( ! in_array( $constant, self::DEBUG_CONSTANTS, true ) ) {
				continue;
			}

			$detail = self::unsupported_definition( $constant );

			$previous_index = self::previous_significant_token_index( $tokens, $index - 1 );

			if (
				'define' !== strtolower( $token[1] )
				|| (
					null !== $previous_index
					&& (
						'\\' === $tokens[ $previous_index ]
						|| (
							is_array( $tokens[ $previous_index ] )
							&& in_array( $tokens[ $previous_index ][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true )
						)
					)
				)
			) {
				$definitions[] = $detail;
				continue;
			}

			$comma_index = self::next_significant_token_index( $tokens, $name_index + 1 );
			$value_index = null === $comma_index ? null : self::next_significant_token_index( $tokens, $comma_index + 1 );
			$close_index = null === $value_index ? null : self::next_significant_token_index( $tokens, $value_index + 1 );
			$semi_index  = null === $close_index ? null : self::next_significant_token_index( $tokens, $close_index + 1 );

			if (
				null === $comma_index
				|| ',' !== $tokens[ $comma_index ]
				|| null === $value_index
				|| null === $close_index
				|| ')' !== $tokens[ $close_index ]
				|| null === $semi_index
				|| ';' !== $tokens[ $semi_index ]
			) {
				$definitions[] = $detail;
				continue;
			}

			$value_token = $tokens[ $value_index ];
			$value_safe  = false;

			if (
				is_array( $value_token )
				&& T_STRING === $value_token[0]
				&& in_array( strtolower( $value_token[1] ), array( 'true', 'false' ), true )
			) {
				$value_safe              = true;
				$detail['display_value'] = strtolower( $value_token[1] );
			} elseif (
				'WP_DEBUG_LOG' === $constant
				&& is_array( $value_token )
				&& T_CONSTANT_ENCAPSED_STRING === $value_token[0]
			) {
				$value_safe              = true;
				$detail['display_value'] = "'" . self::decode_php_string_literal( $value_token[1] ) . "'";
			}

			if ( ! $value_safe ) {
				$definitions[] = $detail;
				continue;
			}

			$statement_start = $offsets[ $index ];
			$statement_end   = $offsets[ $semi_index ] + 1;
			$guard           = self::get_simple_guard_info(
				$tokens,
				$offsets,
				$brace_depths,
				$index,
				$semi_index,
				$constant,
				$contents
			);

			if ( $guard ) {
				$detail['safe']         = true;
				$detail['type']         = 'guarded';
				$detail['guard_start']  = $guard['start'];
				$detail['guard_length'] = $guard['length'];
				$detail['source']       = substr( $contents, $guard['start'], $guard['length'] );
				$definitions[]          = $detail;
				continue;
			}

			$line_start = self::line_start_offset( $contents, $statement_start );
			$line_end   = self::line_end_offset( $contents, $statement_end );
			$before     = substr( $contents, $line_start, $statement_start - $line_start );
			$source     = substr( $contents, $line_start, $line_end - $line_start );

			if (
				0 !== $brace_depths[ $index ]
				||
				'' !== trim( $before )
				|| ! self::is_rest_of_line_comment( $tokens, $offsets, $semi_index, $line_end )
				|| false !== strpos( $source, '<?' )
				|| false !== strpos( $source, '?>' )
			) {
				$definitions[] = $detail;
				continue;
			}

			$detail['safe']   = true;
			$detail['type']   = 'unguarded';
			$detail['start']  = $line_start;
			$detail['length'] = $line_end - $line_start;
			$detail['source'] = $source;
			$definitions[]    = $detail;
		}

		$external = array_values(
			array_filter(
				$definitions,
				static function ( $definition ) {
					return 'guarded' !== $definition['type'];
				}
			)
		);
		$guarded  = array_values(
			array_filter(
				$definitions,
				static function ( $definition ) {
					return 'guarded' === $definition['type'];
				}
			)
		);
		$names    = array_values( array_unique( wp_list_pluck( $external, 'name' ) ) );
		$counts   = array_count_values( wp_list_pluck( $external, 'name' ) );

		foreach ( $external as &$definition ) {
			if ( isset( $counts[ $definition['name'] ] ) && $counts[ $definition['name'] ] > 1 ) {
				$definition['safe'] = false;
			}
		}
		unset( $definition );

		return array(
			'names'                => $names,
			'definitions'          => $definitions,
			'external_definitions' => $external,
			'guarded_definitions'  => $guarded,
			'resolvable'           => ! empty( $external ) && ! in_array( false, wp_list_pluck( $external, 'safe' ), true ),
		);
	}

	/**
	 * Describe a debug definition that must not be changed automatically.
	 *
	 * @param string $constant Debug constant name.
	 * @return array
	 */
	private static function unsupported_definition( $constant ) {
		return array(
			'name'          => $constant,
			'display_value' => __( 'Unsupported value or syntax', 'w3netlab-debug-log-console' ),
			'safe'          => false,
			'type'          => 'unsupported',
			'start'         => 0,
			'length'        => 0,
			'source'        => '',
			'guard_start'   => 0,
			'guard_length'  => 0,
		);
	}

	/**
	 * Find debug constants set by one top-level const statement.
	 *
	 * @param array $tokens      PHP tokens.
	 * @param int   $const_index Index of the const keyword.
	 * @return array
	 */
	private static function find_const_debug_definitions( $tokens, $const_index ) {
		$definitions = array();
		$count       = count( $tokens );

		for ( $index = $const_index + 1; $index < $count && ';' !== $tokens[ $index ]; $index++ ) {
			if (
				! is_array( $tokens[ $index ] )
				|| T_STRING !== $tokens[ $index ][0]
				|| ! in_array( $tokens[ $index ][1], self::DEBUG_CONSTANTS, true )
			) {
				continue;
			}

			$next_index = self::next_significant_token_index( $tokens, $index + 1 );

			if ( null !== $next_index && '=' === $tokens[ $next_index ] ) {
				$definitions[] = self::unsupported_definition( $tokens[ $index ][1] );
			}
		}

		return $definitions;
	}

	/**
	 * Whether only spaces and comments follow a statement on its own line.
	 *
	 * @param array $tokens     PHP tokens.
	 * @param array $offsets    Token byte offsets.
	 * @param int   $semi_index Index of the statement semicolon.
	 * @param int   $line_end   Offset where the line ends.
	 * @return bool
	 */
	private static function is_rest_of_line_comment( $tokens, $offsets, $semi_index, $line_end ) {
		$count = count( $tokens );

		for ( $index = $semi_index + 1; $index < $count && $offsets[ $index ] < $line_end; $index++ ) {
			$token = $tokens[ $index ];

			if ( ! is_array( $token ) ) {
				return false;
			}

			if ( T_WHITESPACE === $token[0] ) {
				continue;
			}

			if (
				! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true )
				|| $offsets[ $index ] + strlen( rtrim( $token[1], "\r\n" ) ) > $line_end
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Recognize a supported top-level fallback guard.
	 *
	 * @param array  $tokens       PHP tokens.
	 * @param array  $offsets      Token byte offsets.
	 * @param array  $brace_depths Token brace depths.
	 * @param int    $define_index define() token index.
	 * @param int    $semi_index   Statement semicolon index.
	 * @param string $constant     Debug constant name.
	 * @param string $contents     Configuration contents.
	 * @return array|false
	 */
	private static function get_simple_guard_info(
		$tokens,
		$offsets,
		$brace_depths,
		$define_index,
		$semi_index,
		$constant,
		$contents
	) {
		$open_brace    = self::previous_significant_token_index( $tokens, $define_index - 1 );
		$outer_close   = null === $open_brace ? null : self::previous_significant_token_index( $tokens, $open_brace - 1 );
		$defined_close = null === $outer_close ? null : self::previous_significant_token_index( $tokens, $outer_close - 1 );
		$guard_name    = null === $defined_close ? null : self::previous_significant_token_index( $tokens, $defined_close - 1 );
		$defined_open  = null === $guard_name ? null : self::previous_significant_token_index( $tokens, $guard_name - 1 );
		$defined_token = null === $defined_open ? null : self::previous_significant_token_index( $tokens, $defined_open - 1 );
		$negation      = null === $defined_token ? null : self::previous_significant_token_index( $tokens, $defined_token - 1 );
		$outer_open    = null === $negation ? null : self::previous_significant_token_index( $tokens, $negation - 1 );
		$if_index      = null === $outer_open ? null : self::previous_significant_token_index( $tokens, $outer_open - 1 );
		$close_brace   = self::next_significant_token_index( $tokens, $semi_index + 1 );
		$after_guard   = null === $close_brace ? null : self::next_significant_token_index( $tokens, $close_brace + 1 );

		if (
			null === $if_index
			|| ! is_array( $tokens[ $if_index ] )
			|| T_IF !== $tokens[ $if_index ][0]
			|| 0 !== $brace_depths[ $if_index ]
			|| '(' !== $tokens[ $outer_open ]
			|| '!' !== $tokens[ $negation ]
			|| ! is_array( $tokens[ $defined_token ] )
			|| T_STRING !== $tokens[ $defined_token ][0]
			|| 'defined' !== strtolower( $tokens[ $defined_token ][1] )
			|| '(' !== $tokens[ $defined_open ]
			|| ! is_array( $tokens[ $guard_name ] )
			|| T_CONSTANT_ENCAPSED_STRING !== $tokens[ $guard_name ][0]
			|| strtoupper( self::decode_php_string_literal( $tokens[ $guard_name ][1] ) ) !== $constant
			|| ')' !== $tokens[ $defined_close ]
			|| ')' !== $tokens[ $outer_close ]
			|| '{' !== $tokens[ $open_brace ]
			|| '}' !== $tokens[ $close_brace ]
		) {
			return false;
		}

		if (
			null !== $after_guard
			&& is_array( $tokens[ $after_guard ] )
			&& in_array( $tokens[ $after_guard ][0], array( T_ELSE, T_ELSEIF ), true )
		) {
			return false;
		}

		$guard_start = self::line_start_offset( $contents, $offsets[ $if_index ] );
		$guard_end   = self::line_end_offset( $contents, $offsets[ $close_brace ] + 1 );
		$before      = substr( $contents, $guard_start, $offsets[ $if_index ] - $guard_start );
		$after       = substr( $contents, $offsets[ $close_brace ] + 1, $guard_end - ( $offsets[ $close_brace ] + 1 ) );

		if ( '' !== trim( $before ) || '' !== trim( $after ) ) {
			return false;
		}

		return array(
			'start'  => $guard_start,
			'length' => $guard_end - $guard_start,
		);
	}

	/**
	 * Replace safely recognized definitions with exact, reversible data blocks.
	 *
	 * @param string $contents    Configuration contents.
	 * @param array  $definitions Analyzed definitions.
	 * @return string|WP_Error
	 */
	private static function preserve_debug_definitions( $contents, $definitions ) {
		if ( empty( $definitions ) ) {
			return $contents;
		}

		foreach ( $definitions as $definition ) {
			if (
				empty( $definition['safe'] )
				|| empty( $definition['source'] )
				|| ! isset( $definition['start'], $definition['length'] )
			) {
				return new WP_Error(
					'wdlc_debug_definition_not_preservable',
					__( 'At least one manual debug definition could not be preserved safely. No changes were made.', 'w3netlab-debug-log-console' )
				);
			}
		}

		usort(
			$definitions,
			static function ( $first, $second ) {
				return $second['start'] <=> $first['start'];
			}
		);

		foreach ( $definitions as $definition ) {
			$expected = substr( $contents, $definition['start'], $definition['length'] );

			if ( $expected !== $definition['source'] ) {
				return new WP_Error(
					'wdlc_debug_definition_changed',
					__( 'wp-config.php changed while its debug definitions were being prepared. Reload the page and try again.', 'w3netlab-debug-log-console' )
				);
			}

			$replacement = self::build_preserved_definition_block(
				$definition['name'],
				$definition['source'],
				self::detect_line_ending( $contents )
			);

			if ( is_wp_error( $replacement ) ) {
				return $replacement;
			}

			$contents = substr_replace( $contents, $replacement, $definition['start'], $definition['length'] );
		}

		return $contents;
	}

	/**
	 * Build a comment-only recovery block containing an exact definition.
	 *
	 * @param string $constant    Debug constant name.
	 * @param string $source      Exact source line or lines.
	 * @param string $line_ending File line ending.
	 * @return string|WP_Error
	 */
	private static function build_preserved_definition_block( $constant, $source, $line_ending ) {
		$encoded = wp_json_encode( $source );

		// Text that is not valid UTF-8 is changed by the encoder, so it could not be restored exactly.
		if ( false === $encoded || json_decode( $encoded ) !== $source ) {
			return new WP_Error(
				'wdlc_preserved_definition_encode_failed',
				__( 'A manual debug definition could not be encoded safely for exact restoration. No changes were made.', 'w3netlab-debug-log-console' )
			);
		}

		$hash = hash( 'sha256', $source );

		return self::PRESERVED_BEGIN_PREFIX . $constant . ' ' . $hash . ' */' . $line_ending
			. self::PRESERVED_SOURCE_PREFIX . $encoded . ' */' . $line_ending
			. self::PRESERVED_END_PREFIX . $constant . ' ' . $hash . ' */';
	}

	/**
	 * Inspect and validate every preserved definition block.
	 *
	 * @param string $contents Configuration contents.
	 * @return array|WP_Error
	 */
	private static function inspect_preserved_definitions( $contents ) {
		$begin_count = substr_count( $contents, self::PRESERVED_BEGIN_PREFIX );

		if ( 0 === $begin_count ) {
			return array();
		}

		$matched = preg_match_all(
			self::get_preserved_definition_pattern(),
			$contents,
			$matches,
			PREG_SET_ORDER
		);

		if ( false === $matched || $matched !== $begin_count ) {
			return new WP_Error(
				'wdlc_preserved_definition_damaged',
				__( 'A preserved debug-setting marker is incomplete or has changed. Automatic changes are paused to protect the original configuration; contact your hosting provider or site administrator for assistance.', 'w3netlab-debug-log-console' )
			);
		}

		$definitions = array();

		foreach ( $matches as $match ) {
			$source = json_decode( $match[3] );

			if (
				! is_string( $source )
				|| JSON_ERROR_NONE !== json_last_error()
				|| ! hash_equals( $match[2], hash( 'sha256', $source ) )
			) {
				return new WP_Error(
					'wdlc_preserved_definition_checksum',
					__( 'A preserved debug setting failed verification. Automatic restoration was stopped; contact your hosting provider or site administrator for assistance.', 'w3netlab-debug-log-console' )
				);
			}

			$verification = self::analyze_debug_definitions( "<?php\n" . $source );

			if (
				1 !== count( $verification['definitions'] )
				|| empty( $verification['definitions'][0]['safe'] )
				|| $match[1] !== $verification['definitions'][0]['name']
			) {
				return new WP_Error(
					'wdlc_preserved_definition_invalid',
					__( 'A preserved debug setting is no longer in a supported format. Automatic restoration was stopped; contact your hosting provider or site administrator for assistance.', 'w3netlab-debug-log-console' )
				);
			}

			$definitions[] = array(
				'name'          => $match[1],
				'display_value' => $verification['definitions'][0]['display_value'],
				'source'        => $source,
				'hash'          => $match[2],
			);
		}

		$names = wp_list_pluck( $definitions, 'name' );

		if ( count( $names ) !== count( array_unique( $names ) ) ) {
			return new WP_Error(
				'wdlc_preserved_definition_duplicate',
				__( 'Duplicate preserved debug settings were found. Automatic restoration was stopped to avoid creating conflicting constants.', 'w3netlab-debug-log-console' )
			);
		}

		return $definitions;
	}

	/**
	 * Restore exact definitions from all verified preservation blocks.
	 *
	 * @param string $contents Configuration contents.
	 * @return string|WP_Error
	 */
	private static function restore_preserved_definitions( $contents ) {
		$definitions = self::inspect_preserved_definitions( $contents );

		if ( is_wp_error( $definitions ) ) {
			return $definitions;
		}

		if ( empty( $definitions ) ) {
			return $contents;
		}

		$restored = preg_replace_callback(
			self::get_preserved_definition_pattern(),
			static function ( $matches ) {
				return json_decode( $matches[3] );
			},
			$contents
		);

		if ( null === $restored || false !== strpos( $restored, self::PRESERVED_BEGIN_PREFIX ) ) {
			return new WP_Error(
				'wdlc_preserved_definition_restore_failed',
				__( 'The preserved debug settings could not be restored safely. No configuration changes were written.', 'w3netlab-debug-log-console' )
			);
		}

		return $restored;
	}

	/**
	 * Return the exact preservation-block pattern with CRLF-safe line matching.
	 *
	 * @return string
	 */
	private static function get_preserved_definition_pattern() {
		$line_ending = '(?:\r\n|\n|\r)';

		return '/^[ \t]*\/\* BEGIN WDLC PRESERVED DEBUG DEFINITION '
			. '(WP_DEBUG(?:_LOG|_DISPLAY)?) ([a-f0-9]{64}) \*\/[ \t]*' . $line_ending
			. '^[ \t]*\/\* WDLC PRESERVED SOURCE (".*") \*\/[ \t]*' . $line_ending
			. '^[ \t]*\/\* END WDLC PRESERVED DEBUG DEFINITION \1 \2 \*\/[ \t]*'
			. '(?=' . $line_ending . '|$)/mi';
	}

	/**
	 * Find the start of the physical line containing an offset.
	 *
	 * @param string $contents Configuration contents.
	 * @param int    $offset   Byte offset.
	 * @return int
	 */
	private static function line_start_offset( $contents, $offset ) {
		$before     = substr( $contents, 0, $offset );
		$last_lf    = strrpos( $before, "\n" );
		$last_cr    = strrpos( $before, "\r" );
		$last_break = max( false === $last_lf ? -1 : $last_lf, false === $last_cr ? -1 : $last_cr );

		return $last_break + 1;
	}

	/**
	 * Find the end of the physical line without consuming its line ending.
	 *
	 * @param string $contents Configuration contents.
	 * @param int    $offset   Byte offset.
	 * @return int
	 */
	private static function line_end_offset( $contents, $offset ) {
		$length = strlen( $contents );

		for ( $index = $offset; $index < $length; $index++ ) {
			if ( "\r" === $contents[ $index ] || "\n" === $contents[ $index ] ) {
				return $index;
			}
		}

		return $length;
	}

	/**
	 * Detect the line-ending style used by a configuration file.
	 *
	 * @param string $contents Configuration contents.
	 * @return string
	 */
	private static function detect_line_ending( $contents ) {
		return false !== strpos( $contents, "\r\n" ) ? "\r\n" : "\n";
	}

	/**
	 * Find the next token that is not whitespace or a comment.
	 *
	 * @param array $tokens PHP tokens.
	 * @param int   $index  Starting index.
	 * @return int|null
	 */
	private static function next_significant_token_index( $tokens, $index ) {
		$count = count( $tokens );

		for ( ; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if (
				is_array( $token )
				&& in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			) {
				continue;
			}

			return $index;
		}

		return null;
	}

	/**
	 * Find the previous token that is not whitespace or a comment.
	 *
	 * @param array $tokens PHP tokens.
	 * @param int   $index  Starting index.
	 * @return int|null
	 */
	private static function previous_significant_token_index( $tokens, $index ) {
		for ( ; $index >= 0; $index-- ) {
			$token = $tokens[ $index ];

			if (
				is_array( $token )
				&& in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			) {
				continue;
			}

			return $index;
		}

		return null;
	}

	/**
	 * Confirm that the managed block loads before every recognized fallback.
	 *
	 * @param string $contents            Configuration contents.
	 * @param array  $guarded_definitions Recognized guarded fallbacks.
	 * @return bool
	 */
	private static function is_managed_block_position_valid( $contents, $guarded_definitions ) {
		$block_starts = array();

		foreach ( self::managed_marker_pairs() as $markers ) {
			$position = strpos( $contents, $markers['begin'] );

			if ( false !== $position ) {
				$block_starts[] = $position;
			}
		}

		if ( empty( $block_starts ) ) {
			return false;
		}

		$block_start = min( $block_starts );

		foreach ( $guarded_definitions as $definition ) {
			if ( isset( $definition['guard_start'] ) && $block_start >= (int) $definition['guard_start'] ) {
				return false;
			}
		}

		$patterns = array(
			'/^[ \t]*\/\*\s*That(?:\'|’)?s all,[^\r\n]*\*\/[ \t]*$/mi',
			'/^[ \t]*require_once\s+ABSPATH\s*\.\s*([\'"])\/?wp-settings\.php\1\s*;/mi',
		);

		foreach ( self::find_code_anchors( $contents, $patterns ) as $anchor ) {
			if ( $block_start >= $anchor ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify that the constants loaded by WordPress match the marker state.
	 *
	 * @param string $log_path Absolute configured log path.
	 * @param bool   $enabled  Current protected-marker state.
	 * @return bool
	 */
	private static function runtime_values_match( $log_path, $enabled ) {
		if (
			! defined( 'WP_DEBUG' )
			|| ! defined( 'WP_DEBUG_LOG' )
			|| ! defined( 'WP_DEBUG_DISPLAY' )
			|| false !== WP_DEBUG_DISPLAY
		) {
			return false;
		}

		if ( $enabled ) {
			return true === WP_DEBUG
				&& is_string( WP_DEBUG_LOG )
				&& wp_normalize_path( $log_path ) === wp_normalize_path( WP_DEBUG_LOG );
		}

		return false === WP_DEBUG && false === WP_DEBUG_LOG;
	}

	/**
	 * Recognize a marker-controlled block loaded from a host-managed file.
	 *
	 * @param array $status Configuration status collected from standard paths.
	 * @return array
	 */
	private static function apply_runtime_configuration_status( $status ) {
		if ( ! defined( self::CONFIGURED_PATH_CONSTANT ) ) {
			return $status;
		}

		$runtime_path = constant( self::CONFIGURED_PATH_CONSTANT );

		if ( ! WDLC_Log_Manager::is_valid_log_path( $runtime_path ) ) {
			return $status;
		}

		$runtime_path = wp_normalize_path( $runtime_path );

		if ( empty( $status['configured_log_path'] ) ) {
			$status['configured_log_path'] = $runtime_path;
		}

		if ( ! empty( $status['managed'] ) ) {
			return $status;
		}

		$expected_marker_path = wp_normalize_path( WDLC_Log_Manager::get_debug_marker_path() );

		if ( ! defined( self::MARKER_PATH_CONSTANT ) ) {
			$status['host_configuration_error'] = true;
			return $status;
		}

		$runtime_marker_path = constant( self::MARKER_PATH_CONSTANT );

		if (
			! is_string( $runtime_marker_path )
			|| wp_normalize_path( $runtime_marker_path ) !== $expected_marker_path
		) {
			$status['host_configuration_error'] = true;
			return $status;
		}

		$status['configured_marker_path'] = $expected_marker_path;

		$marker_enabled = WDLC_Log_Manager::is_debug_enabled();
		$runtime_ready  = self::runtime_values_match( $runtime_path, $marker_enabled );

		if ( ! $runtime_ready ) {
			$status['host_configuration_error'] = true;
			return $status;
		}

		$status['host_configuration']   = true;
		$status['managed']              = true;
		$status['managed_enabled']      = $marker_enabled;
		$status['marker_control_ready'] = true;
		// The loaded values match, so the block is in a working position.
		$status['managed_position_valid']      = true;
		$status['runtime_configuration_ready'] = true;

		return $status;
	}

	/**
	 * Extract the configured path from a plugin-owned block.
	 *
	 * @param string $block Plugin-owned configuration block.
	 * @return string
	 */
	private static function extract_configured_log_path_from_block( $block ) {
		if ( ! is_string( $block ) || '' === $block ) {
			return '';
		}

		$tokens = token_get_all( "<?php\n" . $block );
		$names  = array( self::CONFIGURED_PATH_CONSTANT, 'WP_DEBUG_LOG' );

		foreach ( $names as $name ) {
			$path = self::extract_string_from_define( $tokens, $name );

			if ( WDLC_Log_Manager::is_valid_log_path( $path ) ) {
				return wp_normalize_path( $path );
			}
		}

		return '';
	}

	/**
	 * Extract and validate the marker path from one plugin-owned block.
	 *
	 * @param string $block Plugin-owned configuration block.
	 * @return string
	 */
	private static function extract_marker_path_from_block( $block ) {
		if ( ! is_string( $block ) || '' === $block ) {
			return '';
		}

		$tokens = token_get_all( "<?php\n" . $block );
		$path   = self::extract_string_from_define( $tokens, self::MARKER_PATH_CONSTANT );

		if ( '' === $path ) {
			$path = self::extract_string_from_function_call( $tokens, 'is_file' );
		}

		$path          = is_string( $path ) ? wp_normalize_path( $path ) : '';
		$expected_path = wp_normalize_path( WDLC_Log_Manager::get_debug_marker_path() );

		return $expected_path === $path ? $path : '';
	}

	/**
	 * Extract the first literal string value following a named define().
	 *
	 * @param array  $tokens PHP tokens.
	 * @param string $name   Constant name.
	 * @return string
	 */
	private static function extract_string_from_define( $tokens, $name ) {
		$count = count( $tokens );

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if (
				! is_array( $token )
				|| T_STRING !== $token[0]
				|| 'define' !== strtolower( $token[1] )
			) {
				continue;
			}

			$open_index = self::next_significant_token_index( $tokens, $index + 1 );
			$name_index = null === $open_index ? null : self::next_significant_token_index( $tokens, $open_index + 1 );

			if (
				null === $name_index
				|| ! is_array( $tokens[ $name_index ] )
				|| T_CONSTANT_ENCAPSED_STRING !== $tokens[ $name_index ][0]
				|| strtoupper( self::decode_php_string_literal( $tokens[ $name_index ][1] ) ) !== strtoupper( $name )
			) {
				continue;
			}

			for ( $value_index = $name_index + 1; $value_index < $count; $value_index++ ) {
				$value_token = $tokens[ $value_index ];

				if ( ')' === $value_token ) {
					break;
				}

				if ( is_array( $value_token ) && T_CONSTANT_ENCAPSED_STRING === $value_token[0] ) {
					return self::decode_php_string_literal( $value_token[1] );
				}
			}
		}

		return '';
	}

	/**
	 * Extract the first literal argument from a named function call.
	 *
	 * @param array  $tokens PHP tokens.
	 * @param string $name   Function name.
	 * @return string
	 */
	private static function extract_string_from_function_call( $tokens, $name ) {
		$count = count( $tokens );

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if (
				! is_array( $token )
				|| T_STRING !== $token[0]
				|| strtolower( $name ) !== strtolower( $token[1] )
			) {
				continue;
			}

			$open_index  = self::next_significant_token_index( $tokens, $index + 1 );
			$value_index = null === $open_index ? null : self::next_significant_token_index( $tokens, $open_index + 1 );

			if (
				null !== $value_index
				&& is_array( $tokens[ $value_index ] )
				&& T_CONSTANT_ENCAPSED_STRING === $tokens[ $value_index ][0]
			) {
				return self::decode_php_string_literal( $tokens[ $value_index ][1] );
			}
		}

		return '';
	}

	/**
	 * Decode a PHP string literal produced by var_export().
	 *
	 * @param string $literal Single- or double-quoted token text.
	 * @return string
	 */
	private static function decode_php_string_literal( $literal ) {
		if ( ! is_string( $literal ) || strlen( $literal ) < 2 ) {
			return '';
		}

		$quote = $literal[0];
		$value = substr( $literal, 1, -1 );

		if ( "'" === $quote ) {
			return str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $value );
		}

		return stripcslashes( $value );
	}

	/**
	 * Read wp-config.php.
	 *
	 * @param string $path Configuration path.
	 * @return string|WP_Error
	 */
	private static function read_config( $path ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error(
				'wdlc_config_not_readable',
				__( 'wp-config.php is not readable by WordPress.', 'w3netlab-debug-log-console' )
			);
		}

		$contents = file_get_contents( $path );

		if ( false === $contents ) {
			return new WP_Error(
				'wdlc_config_read_failed',
				__( 'WordPress could not read wp-config.php.', 'w3netlab-debug-log-console' )
			);
		}

		return $contents;
	}

	/**
	 * Write and verify a narrowly transformed wp-config.php.
	 *
	 * @param string $path              Configuration path.
	 * @param string $contents          New contents.
	 * @param string $expected_original Contents originally read by this operation.
	 * @return true|WP_Error
	 */
	private static function write_config( $path, $contents, $expected_original ) {
		if (
			! is_string( $contents )
			|| ! is_string( $expected_original )
			|| '' === trim( $contents )
			|| false === strpos( $contents, '<?php' )
		) {
			return new WP_Error(
				'wdlc_config_contents_invalid',
				__( 'The transformed wp-config.php content is invalid. No changes were written.', 'w3netlab-debug-log-console' )
			);
		}

		if ( self::has_valid_syntax( $expected_original ) && ! self::has_valid_syntax( $contents ) ) {
			return new WP_Error(
				'wdlc_config_syntax_invalid',
				__( 'The updated wp-config.php would contain a PHP syntax error, so no changes were written. Contact your hosting provider or site administrator for assistance.', 'w3netlab-debug-log-console' )
			);
		}

		if ( is_link( $path ) || ! is_file( $path ) ) {
			return new WP_Error(
				'wdlc_config_file_invalid',
				__( 'Automatic setup requires wp-config.php to be a regular file. Contact the hosting provider for host-managed configuration.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! wp_is_writable( $path ) ) {
			return new WP_Error(
				'wdlc_config_not_writable',
				__( 'wp-config.php is not writable. Ask your hosting provider to correct file ownership before enabling automatic control.', 'w3netlab-debug-log-console' )
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$method = get_filesystem_method( array(), dirname( $path ) );

		if ( 'direct' !== $method ) {
			return new WP_Error(
				'wdlc_filesystem_not_direct',
				__( 'This server requires FTP or SSH credentials to modify wp-config.php. Ask your hosting provider to enable safe direct file access for WordPress.', 'w3netlab-debug-log-console' )
			);
		}

		if ( ! WP_Filesystem() ) {
			return new WP_Error(
				'wdlc_filesystem_init_failed',
				__( 'WordPress could not initialize direct filesystem access.', 'w3netlab-debug-log-console' )
			);
		}

		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || 'direct' !== $wp_filesystem->method ) {
			return new WP_Error(
				'wdlc_filesystem_not_direct',
				__( 'WordPress did not provide direct filesystem access to wp-config.php. Contact the hosting provider for assistance.', 'w3netlab-debug-log-console' )
			);
		}

		$current = $wp_filesystem->get_contents( $path );

		if ( $expected_original !== $current ) {
			return new WP_Error(
				'wdlc_config_changed',
				__( 'wp-config.php changed during this request. Reload the settings page and try again.', 'w3netlab-debug-log-console' )
			);
		}

		$permissions = fileperms( $path );
		$permissions = false === $permissions ? ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) : ( $permissions & 0777 );
		$written     = self::filesystem_put_contents( $wp_filesystem, $path, $contents, $permissions );

		if ( ! $written ) {
			$current = $wp_filesystem->get_contents( $path );

			if ( $expected_original !== $current ) {
				$restored = self::filesystem_put_contents(
					$wp_filesystem,
					$path,
					$expected_original,
					$permissions
				);
				$current  = $wp_filesystem->get_contents( $path );

				if ( ! $restored || $expected_original !== $current ) {
					return new WP_Error(
						'wdlc_config_write_and_restore_failed',
						__( 'WordPress could not complete the configuration update or restore the original content. Plugin-managed debugging remains inactive; contact your hosting provider before trying again.', 'w3netlab-debug-log-console' )
					);
				}
			}

			return new WP_Error(
				'wdlc_config_write_failed',
				__( 'WordPress could not write the transformed wp-config.php content. The original content was retained.', 'w3netlab-debug-log-console' )
			);
		}

		$verified = $wp_filesystem->get_contents( $path );

		if ( $contents !== $verified ) {
			$restored = self::filesystem_put_contents(
				$wp_filesystem,
				$path,
				$expected_original,
				$permissions
			);
			$current  = $wp_filesystem->get_contents( $path );

			if ( ! $restored || $expected_original !== $current ) {
				return new WP_Error(
					'wdlc_config_verify_and_restore_failed',
					__( 'Configuration verification failed and the original content could not be restored. Plugin-managed debugging remains inactive; contact your hosting provider before trying again.', 'w3netlab-debug-log-console' )
				);
			}

			return new WP_Error(
				'wdlc_config_verify_failed',
				__( 'wp-config.php verification failed, so the original content was restored.', 'w3netlab-debug-log-console' )
			);
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true );
		}

		return true;
	}

	/**
	 * Whether PHP can parse the contents. The code is not executed.
	 *
	 * @param string $contents PHP file contents.
	 * @return bool
	 */
	private static function has_valid_syntax( $contents ) {
		try {
			token_get_all( $contents, TOKEN_PARSE );
		} catch ( ParseError $error ) {
			return false;
		}

		return true;
	}

	/**
	 * Write through the direct WordPress filesystem.
	 *
	 * @param object $filesystem WordPress direct filesystem object.
	 * @param string $path       Absolute regular-file path.
	 * @param string $contents   Complete file contents.
	 * @param int    $permissions File permissions.
	 * @return bool
	 */
	private static function filesystem_put_contents( $filesystem, $path, $contents, $permissions ) {
		try {
			return (bool) $filesystem->put_contents( $path, $contents, $permissions );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}
