<?php
/**
 * WordPress admin interface.
 *
 * @package W3NetLab_Debug_Log_Console
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the administration page and handles its protected actions.
 */
final class WDLC_Admin {

	const PAGE_SLUG = 'w3netlab-debug-log-console';

	/**
	 * Registered administration-page hook suffixes.
	 *
	 * @var array
	 */
	private static $page_hooks = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'verify_pending_enable' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'add_network_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_dashboard_reminder' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'render_dashboard_reminder' ) );

		add_action( 'admin_post_wdlc_toggle_debug', array( __CLASS__, 'handle_toggle' ) );
		add_action( 'admin_post_wdlc_restore_manual_debug', array( __CLASS__, 'handle_restore_manual_debug' ) );
		add_action( 'admin_post_wdlc_prepare_host_setup', array( __CLASS__, 'handle_prepare_host_setup' ) );
		add_action( 'admin_post_wdlc_repair_log_path', array( __CLASS__, 'handle_repair_log_path' ) );
		add_action( 'admin_post_wdlc_clear_log', array( __CLASS__, 'handle_clear' ) );
		add_action( 'admin_post_wdlc_save_retention', array( __CLASS__, 'handle_save_retention' ) );
		add_action( 'admin_post_wdlc_rotate_log', array( __CLASS__, 'handle_rotate' ) );
		add_action( 'admin_post_wdlc_download_log', array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_post_wdlc_download_rotated_log', array( __CLASS__, 'handle_download_rotated' ) );
		add_action( 'admin_post_wdlc_delete_rotated_log', array( __CLASS__, 'handle_delete_rotated' ) );
	}

	/**
	 * Verify on the next request that the managed constants took precedence.
	 *
	 * @return void
	 */
	public static function verify_pending_enable() {
		$pending = WDLC_Plugin::get_enable_verification();

		if ( empty( $pending ) ) {
			return;
		}

		if (
			wp_doing_ajax()
			|| get_current_user_id() !== absint( $pending['user_id'] )
		) {
			return;
		}

		$config = WDLC_Config_Manager::get_status();

		if ( ! empty( $config['managed_enabled'] ) && ! empty( $config['runtime_configuration_ready'] ) ) {
			WDLC_Plugin::delete_enable_verification();
			return;
		}

		WDLC_Log_Manager::set_debug_enabled( false );
		WDLC_Plugin::clear_auto_disable_event();
		WDLC_Plugin::delete_auto_disable_at();
		WDLC_Plugin::delete_auto_disable_error();
		WDLC_Plugin::delete_enable_verification();

		set_transient(
			'wdlc_notice_' . absint( $pending['user_id'] ),
			array(
				'type'    => 'error',
				'message' => __(
					'The active WordPress debug settings did not match the requested configuration, so logging remains disabled. Contact your hosting provider if the problem continues.',
					'w3netlab-debug-log-console'
				),
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Add the single-site Tools submenu.
	 *
	 * @return void
	 */
	public static function add_admin_menu() {
		if ( is_multisite() ) {
			return;
		}

		$hook = add_management_page(
			__( 'W3NetLab Debug Log Console', 'w3netlab-debug-log-console' ),
			__( 'Debug Log Console', 'w3netlab-debug-log-console' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);

		if ( $hook ) {
			self::$page_hooks[] = $hook;
		}
	}

	/**
	 * Add a Network Settings submenu for multisite.
	 *
	 * @return void
	 */
	public static function add_network_admin_menu() {
		$hook = add_submenu_page(
			'settings.php',
			__( 'W3NetLab Debug Log Console', 'w3netlab-debug-log-console' ),
			__( 'Debug Log Console', 'w3netlab-debug-log-console' ),
			'manage_network_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);

		if ( $hook ) {
			self::$page_hooks[] = $hook;
		}
	}

	/**
	 * Load assets only on this plugin's page.
	 *
	 * @param string $hook_suffix Current administration-page hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, self::$page_hooks, true ) ) {
			return;
		}

		wp_enqueue_style(
			'wdlc-admin',
			WDLC_URL . 'assets/css/admin.css',
			array(),
			WDLC_VERSION
		);

		wp_enqueue_script(
			'wdlc-admin',
			WDLC_URL . 'assets/js/admin.js',
			array( 'wp-i18n' ),
			WDLC_VERSION,
			true
		);

		wp_set_script_translations( 'wdlc-admin', 'w3netlab-debug-log-console' );
	}

	/**
	 * Render the dashboard page.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( self::page_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'w3netlab-debug-log-console' ) );
		}

		$config              = WDLC_Config_Manager::get_status();
		$log_path            = WDLC_Log_Manager::get_log_path();
		$log_result          = WDLC_Log_Manager::read_tail();
		$runtime_on          = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$display_off         = ! self::are_errors_displayed();
		$expires_at          = WDLC_Plugin::get_auto_disable_at();
		$remaining           = max( 0, $expires_at - time() );
		$shutoff_error       = WDLC_Plugin::get_auto_disable_error();
		$can_control         = current_user_can( self::control_capability() );
		$file_exists         = $log_path && file_exists( $log_path );
		$current_url         = self::page_url();
		$needs_consent       = ! empty( $config['conflicts_resolvable'] ) && empty( $config['only_default_definition'] );
		$configuration_ready = $config['setup_allowed']
			|| (
				$config['marker_control_ready']
				&& $log_path
				&& wp_normalize_path( $log_path ) === $config['configured_log_path']
			);
		$rotated_log         = WDLC_Log_Manager::get_rotated_log_info();

		if ( is_wp_error( $log_result ) ) {
			$log_error  = $log_result->get_error_message();
			$log_result = array(
				'lines'     => array(),
				'truncated' => false,
				'size'      => 0,
				'modified'  => 0,
			);
		} else {
			$log_error = '';
		}

		if ( is_wp_error( $rotated_log ) ) {
			$rotated_error = $rotated_log->get_error_message();
			$rotated_log   = array(
				'path'     => '',
				'exists'   => false,
				'size'     => 0,
				'modified' => 0,
			);
		} else {
			$rotated_error = '';
		}

		?>
		<div class="wrap wdlc-wrap">
			<div class="wdlc-heading">
				<div>
					<h1><?php esc_html_e( 'W3NetLab Debug Log Console', 'w3netlab-debug-log-console' ); ?></h1>
					<p><?php esc_html_e( 'Run time-limited troubleshooting with hidden debug logging, automatic shutoff, bounded log viewing, complete stack-trace filtering, downloads, clearing, and controlled rotation.', 'w3netlab-debug-log-console' ); ?></p>
				</div>
				<span class="wdlc-version"><?php echo esc_html( 'v' . WDLC_VERSION ); ?></span>
			</div>

			<?php self::render_notice(); ?>

			<?php if ( $shutoff_error ) : ?>
				<div class="notice notice-error inline">
					<p>
						<strong><?php esc_html_e( 'Automatic shutoff needs attention.', 'w3netlab-debug-log-console' ); ?></strong>
						<?php echo esc_html( $shutoff_error ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( WDLC_Plugin::needs_shutoff_reminder() ) : ?>
				<div class="notice notice-warning inline">
					<p><?php echo esc_html( self::reminder_text() ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $config['external_definitions'] ) && empty( $config['only_default_definition'] ) ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<strong><?php esc_html_e( 'Manual debug configuration detected.', 'w3netlab-debug-log-console' ); ?></strong>
						<?php
						if ( ! empty( $config['conflicts_resolvable'] ) ) {
							esc_html_e( 'Debug Log Console can temporarily preserve the supported settings below and manage debugging after you approve the change.', 'w3netlab-debug-log-console' );
						} else {
							printf(
								/* translators: %s: debug constant names. */
								esc_html__( 'Logging cannot be enabled automatically while these definitions cannot be changed safely: %s', 'w3netlab-debug-log-console' ),
								esc_html( implode( ', ', $config['external_definitions'] ) )
							);
						}
						?>
					</p>
					<ul class="wdlc-definition-list">
						<?php foreach ( $config['external_definition_details'] as $definition ) : ?>
							<li>
								<code><?php echo esc_html( $definition['name'] ); ?></code>
								<span aria-hidden="true">=</span>
								<code><?php echo esc_html( $definition['display_value'] ); ?></code>
							</li>
						<?php endforeach; ?>
					</ul>

					<?php if ( ! empty( $config['conflicts_resolvable'] ) ) : ?>
						<p><?php esc_html_e( 'The exact original statements will be stored in clearly marked comments and restored on normal deactivation or deletion. Compatible top-level “if not defined” fallbacks remain unchanged.', 'w3netlab-debug-log-console' ); ?></p>
						<p><strong><?php esc_html_e( 'Important:', 'w3netlab-debug-log-console' ); ?></strong> <?php esc_html_e( 'Restoring the original values may turn debugging or frontend error display back on if those values were previously true.', 'w3netlab-debug-log-console' ); ?></p>
					<?php else : ?>
						<p>
							<strong><?php esc_html_e( 'Next step:', 'w3netlab-debug-log-console' ); ?></strong>
							<?php esc_html_e( 'Logging remains disabled because these definitions cannot be changed safely. Ask your hosting provider or site administrator to resolve them, then reload this page.', 'w3netlab-debug-log-console' ); ?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $config['runtime_configuration_error'] ) ) : ?>
				<div class="notice notice-error inline">
					<p>
						<strong><?php esc_html_e( 'The managed configuration is not taking effect.', 'w3netlab-debug-log-console' ); ?></strong>
						<?php esc_html_e( 'The plugin will not report logging as enabled unless the loaded WP_DEBUG, WP_DEBUG_LOG, and WP_DEBUG_DISPLAY values exactly match the protected marker state.', 'w3netlab-debug-log-console' ); ?>
					</p>
					<?php if ( ! empty( $config['managed'] ) && empty( $config['managed_position_valid'] ) ) : ?>
						<p>
							<?php
							echo esc_html(
								$config['setup_allowed']
									? __( 'Click Enable debug logging to move and rebuild the managed block before the compatible fallback settings.', 'w3netlab-debug-log-console' )
									: __( 'The managed configuration is read only and is loading in the wrong order. Logging remains disabled until the hosting provider corrects it.', 'w3netlab-debug-log-console' )
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $config['preserved_configuration_error'] ) ) : ?>
				<div class="notice notice-error inline">
					<p>
						<strong><?php esc_html_e( 'Preserved debug settings need attention.', 'w3netlab-debug-log-console' ); ?></strong>
						<?php echo esc_html( $config['preserved_configuration_error'] ); ?>
					</p>
					<p><?php esc_html_e( 'Debugging remains off. Contact your hosting provider if the preserved settings cannot be restored from this page.', 'w3netlab-debug-log-console' ); ?></p>
				</div>
			<?php elseif ( ! empty( $config['preserved_configuration'] ) ) : ?>
				<div class="notice notice-success inline wdlc-preserved-notice">
					<p>
						<strong><?php esc_html_e( 'Original manual debug settings are safely preserved.', 'w3netlab-debug-log-console' ); ?></strong>
						<?php esc_html_e( 'They remain inactive while Debug Log Console manages debugging and will be restored during normal plugin deactivation or deletion.', 'w3netlab-debug-log-console' ); ?>
					</p>
					<p><?php esc_html_e( 'After restoration, the original values take effect again and may re-enable debugging or frontend error display.', 'w3netlab-debug-log-console' ); ?></p>
					<ul class="wdlc-definition-list">
						<?php foreach ( $config['preserved_definitions'] as $definition ) : ?>
							<li>
								<code><?php echo esc_html( $definition['name'] ); ?></code>
								<span aria-hidden="true">=</span>
								<code><?php echo esc_html( $definition['display_value'] ); ?></code>
							</li>
						<?php endforeach; ?>
					</ul>

					<?php if ( $can_control && ! empty( $config['writable'] ) && empty( $config['external_definitions'] ) ) : ?>
						<details class="wdlc-action-confirmation">
							<summary class="button"><?php esc_html_e( 'Restore original settings', 'w3netlab-debug-log-console' ); ?></summary>
							<div class="wdlc-action-confirmation-panel">
								<p><?php esc_html_e( 'Disable plugin-managed logging, remove its wp-config.php block, and restore the exact manual definitions shown above?', 'w3netlab-debug-log-console' ); ?></p>
								<div class="wdlc-action-confirmation-actions">
									<a href="<?php echo esc_url( $current_url ); ?>" class="button"><?php esc_html_e( 'Cancel', 'w3netlab-debug-log-console' ); ?></a>
									<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
										<input type="hidden" name="action" value="wdlc_restore_manual_debug">
										<?php wp_nonce_field( 'wdlc_restore_manual_debug' ); ?>
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Yes, restore original settings', 'w3netlab-debug-log-console' ); ?></button>
									</form>
								</div>
							</div>
						</details>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="wdlc-status-grid">
				<?php
				self::status_card(
					__( 'WordPress debugging', 'w3netlab-debug-log-console' ),
					$runtime_on ? __( 'Enabled', 'w3netlab-debug-log-console' ) : __( 'Disabled', 'w3netlab-debug-log-console' ),
					$runtime_on ? 'active' : 'inactive'
				);
				self::status_card(
					__( 'Frontend display', 'w3netlab-debug-log-console' ),
					$display_off ? __( 'Hidden', 'w3netlab-debug-log-console' ) : __( 'Visible — unsafe', 'w3netlab-debug-log-console' ),
					$display_off ? 'active' : 'danger'
				);
				self::status_card(
					__( 'Configuration access', 'w3netlab-debug-log-console' ),
					$config['host_configuration']
						? __( 'Host managed', 'w3netlab-debug-log-console' )
						: self::configuration_access_label( $config ),
					$config['setup_allowed'] || $config['host_configuration'] ? 'active' : 'warning'
				);
				self::status_card(
					__( 'Log size', 'w3netlab-debug-log-console' ),
					size_format( (int) $log_result['size'], 2 ),
					'neutral'
				);
				?>
			</div>

			<div class="wdlc-card wdlc-control-card">
				<div class="wdlc-card-heading">
					<div>
						<h2><?php esc_html_e( 'Debug logging control', 'w3netlab-debug-log-console' ); ?></h2>
						<p><?php esc_html_e( 'First-time setup writes one managed block to wp-config.php; normal toggles use a protected state marker.', 'w3netlab-debug-log-console' ); ?></p>
					</div>
					<span class="wdlc-pill <?php echo esc_attr( $config['managed_enabled'] ? 'is-on' : 'is-off' ); ?>">
						<?php echo $config['managed_enabled'] ? esc_html__( 'Configured on', 'w3netlab-debug-log-console' ) : esc_html__( 'Configured off', 'w3netlab-debug-log-console' ); ?>
					</span>
				</div>

				<dl class="wdlc-details">
					<div>
						<dt><?php esc_html_e( 'Configuration file', 'w3netlab-debug-log-console' ); ?></dt>
						<dd><code><?php echo esc_html( $config['path'] ? $config['path'] : __( 'Not found', 'w3netlab-debug-log-console' ) ); ?></code></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Protected log file', 'w3netlab-debug-log-console' ); ?></dt>
						<dd><code><?php echo esc_html( $log_path ? $log_path : __( 'Not prepared', 'w3netlab-debug-log-console' ) ); ?></code></dd>
					</div>
					<?php if ( $expires_at > 0 && $config['managed_enabled'] ) : ?>
						<div>
							<dt><?php esc_html_e( 'Automatic shutoff', 'w3netlab-debug-log-console' ); ?></dt>
							<dd>
								<time
									class="wdlc-auto-shutoff-time"
									datetime="<?php echo esc_attr( gmdate( 'c', $expires_at ) ); ?>"
									data-expires-at="<?php echo esc_attr( $expires_at ); ?>"
								>
									<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $expires_at ) ); ?>
								</time>
								<?php if ( $expires_at <= time() ) : ?>
									<span class="wdlc-overdue">
										<?php esc_html_e( 'Overdue — WordPress will retry automatically.', 'w3netlab-debug-log-console' ); ?>
									</span>
								<?php endif; ?>
							</dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Remaining time', 'w3netlab-debug-log-console' ); ?></dt>
							<dd>
								<span
									class="wdlc-auto-shutoff-countdown"
									data-expires-at="<?php echo esc_attr( $expires_at ); ?>"
								>
									<?php
									echo esc_html(
										sprintf(
											'%02d:%02d:%02d',
											(int) floor( $remaining / HOUR_IN_SECONDS ),
											(int) floor( ( $remaining % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS ),
											(int) ( $remaining % MINUTE_IN_SECONDS )
										)
									);
									?>
								</span>
							</dd>
						</div>
					<?php endif; ?>
				</dl>

				<?php self::render_path_recovery_notice( $config, $log_path, $can_control ); ?>
				<?php self::render_host_configuration( $config, $log_path, $can_control ); ?>

				<?php if ( $can_control ) : ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="wdlc-control-form">
						<input type="hidden" name="action" value="wdlc_toggle_debug">
						<input type="hidden" name="enabled" value="<?php echo esc_attr( $config['managed_enabled'] ? '0' : '1' ); ?>">
						<?php wp_nonce_field( 'wdlc_toggle_debug' ); ?>

						<?php if ( ! $config['managed_enabled'] ) : ?>
							<label for="wdlc-duration">
								<?php esc_html_e( 'Automatically disable after', 'w3netlab-debug-log-console' ); ?>
							</label>
							<select name="duration" id="wdlc-duration">
								<option value="3600"><?php esc_html_e( '1 hour (recommended)', 'w3netlab-debug-log-console' ); ?></option>
								<option value="600"><?php esc_html_e( '10 minutes', 'w3netlab-debug-log-console' ); ?></option>
								<option value="1800"><?php esc_html_e( '30 minutes', 'w3netlab-debug-log-console' ); ?></option>
								<option value="21600"><?php esc_html_e( '6 hours', 'w3netlab-debug-log-console' ); ?></option>
								<option value="86400"><?php esc_html_e( '24 hours', 'w3netlab-debug-log-console' ); ?></option>
								<option value="0"><?php esc_html_e( 'Until manually disabled', 'w3netlab-debug-log-console' ); ?></option>
							</select>

							<?php if ( $needs_consent ) : ?>
								<label class="wdlc-conflict-consent">
									<input type="checkbox" name="resolve_conflicts" value="1" required>
									<span><?php esc_html_e( 'I approve temporarily preserving these settings and understand that their original values return when the plugin restores them.', 'w3netlab-debug-log-console' ); ?></span>
								</label>
							<?php endif; ?>
						<?php endif; ?>

						<button
							type="submit"
							class="button <?php echo esc_attr( $config['managed_enabled'] ? 'button-secondary' : 'button-primary' ); ?>"
							<?php
							disabled(
								! $config['managed_enabled']
								&& (
									! $configuration_ready
									|| ! empty( $config['preserved_configuration_error'] )
									|| ( ! empty( $config['external_definitions'] ) && empty( $config['conflicts_resolvable'] ) )
									|| ( ! $log_path && ! $config['setup_allowed'] )
								)
							);
							?>
						>
							<?php
							if ( $config['managed_enabled'] ) {
								esc_html_e( 'Disable debug logging', 'w3netlab-debug-log-console' );
							} elseif ( $needs_consent ) {
								esc_html_e( 'Resolve conflicts and enable logging', 'w3netlab-debug-log-console' );
							} else {
								esc_html_e( 'Enable debug logging', 'w3netlab-debug-log-console' );
							}
							?>
						</button>

						<?php if ( ! empty( $config['only_default_definition'] ) ) : ?>
							<p class="description wdlc-default-setting-note">
								<?php esc_html_e( 'The normal WP_DEBUG line in wp-config.php is kept as a comment and put back when you deactivate the plugin.', 'w3netlab-debug-log-console' ); ?>
							</p>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			</div>

			<div class="wdlc-card wdlc-log-card">
				<?php self::render_large_log_notice( $log_result, $rotated_log, $can_control ); ?>
				<?php self::render_rotated_log_panel( $rotated_log, $rotated_error, $can_control, $current_url ); ?>

				<div class="wdlc-card-heading wdlc-log-heading">
					<div>
						<h2><?php esc_html_e( 'Debug log', 'w3netlab-debug-log-console' ); ?></h2>
						<p>
							<?php
							if ( ! empty( $log_result['modified'] ) ) {
								printf(
									/* translators: %s: date and time. */
									esc_html__( 'Last modified: %s', 'w3netlab-debug-log-console' ),
									esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $log_result['modified'] ) )
								);
							} else {
								esc_html_e( 'No entries have been recorded yet.', 'w3netlab-debug-log-console' );
							}
							?>
						</p>
					</div>
					<div class="wdlc-log-actions">
						<a href="<?php echo esc_url( $current_url ); ?>" class="button"><?php esc_html_e( 'Refresh', 'w3netlab-debug-log-console' ); ?></a>

						<?php if ( $file_exists ) : ?>
							<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
								<input type="hidden" name="action" value="wdlc_download_log">
								<?php wp_nonce_field( 'wdlc_download_log' ); ?>
								<button type="submit" class="button"><?php esc_html_e( 'Download', 'w3netlab-debug-log-console' ); ?></button>
							</form>

							<details class="wdlc-clear-confirmation">
								<summary class="button wdlc-danger-button"><?php esc_html_e( 'Clear log', 'w3netlab-debug-log-console' ); ?></summary>
								<div class="wdlc-clear-confirmation-panel" role="group" aria-labelledby="wdlc-clear-confirmation-message">
									<p id="wdlc-clear-confirmation-message">
										<?php esc_html_e( 'Clear all content from the current log file? This cannot be undone.', 'w3netlab-debug-log-console' ); ?>
									</p>
									<div class="wdlc-clear-confirmation-actions">
										<a href="<?php echo esc_url( $current_url ); ?>" class="button"><?php esc_html_e( 'Cancel', 'w3netlab-debug-log-console' ); ?></a>
										<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="wdlc-clear-form">
											<input type="hidden" name="action" value="wdlc_clear_log">
											<?php wp_nonce_field( 'wdlc_clear_log' ); ?>
											<button type="submit" class="button wdlc-danger-button"><?php esc_html_e( 'Yes, clear log', 'w3netlab-debug-log-console' ); ?></button>
										</form>
									</div>
								</div>
							</details>
						<?php endif; ?>
					</div>
				</div>

				<div class="wdlc-log-toolbar">
					<label>
						<span class="screen-reader-text"><?php esc_html_e( 'Search log', 'w3netlab-debug-log-console' ); ?></span>
						<input type="search" id="wdlc-log-search" placeholder="<?php esc_attr_e( 'Search log…', 'w3netlab-debug-log-console' ); ?>">
					</label>
					<label>
						<span class="screen-reader-text"><?php esc_html_e( 'Filter by level', 'w3netlab-debug-log-console' ); ?></span>
						<select id="wdlc-level-filter">
							<option value="all"><?php esc_html_e( 'All levels', 'w3netlab-debug-log-console' ); ?></option>
							<option value="fatal"><?php esc_html_e( 'Fatal', 'w3netlab-debug-log-console' ); ?></option>
							<option value="error"><?php esc_html_e( 'Error', 'w3netlab-debug-log-console' ); ?></option>
							<option value="warning"><?php esc_html_e( 'Warning', 'w3netlab-debug-log-console' ); ?></option>
							<option value="deprecated"><?php esc_html_e( 'Deprecated', 'w3netlab-debug-log-console' ); ?></option>
							<option value="notice"><?php esc_html_e( 'Notice', 'w3netlab-debug-log-console' ); ?></option>
							<option value="other"><?php esc_html_e( 'Other', 'w3netlab-debug-log-console' ); ?></option>
						</select>
					</label>
					<span id="wdlc-visible-count" class="wdlc-visible-count" role="status"></span>
				</div>

				<?php if ( $log_error ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $log_error ); ?></p></div>
				<?php elseif ( empty( $log_result['lines'] ) ) : ?>
					<div class="wdlc-empty-log">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<p><?php esc_html_e( 'The log is empty. That is usually good news.', 'w3netlab-debug-log-console' ); ?></p>
					</div>
				<?php else : ?>
					<?php
					$log_entries = WDLC_Log_Manager::group_lines_into_entries( $log_result['lines'] );
					$line_number = 0;
					?>
					<?php if ( $log_result['truncated'] ) : ?>
						<div class="wdlc-truncated-notice">
							<?php
							printf(
								/* translators: %d: maximum lines shown. */
								esc_html__( 'For performance, only the newest %d lines within the final 512 KB are displayed.', 'w3netlab-debug-log-console' ),
								(int) WDLC_Log_Manager::MAX_LINES
							);
							?>
						</div>
					<?php endif; ?>

					<div class="wdlc-log-viewer" id="wdlc-log-viewer" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Log entries', 'w3netlab-debug-log-console' ); ?>" dir="ltr">
						<?php foreach ( $log_entries as $entry ) : ?>
							<div class="wdlc-log-entry" data-level="<?php echo esc_attr( $entry['level'] ); ?>">
								<?php foreach ( $entry['lines'] as $line ) : ?>
									<?php
									$line_level = WDLC_Log_Manager::detect_level( $line );
									++$line_number;
									?>
									<div class="wdlc-log-line level-<?php echo esc_attr( $line_level ); ?>">
										<span class="wdlc-line-number"><?php echo esc_html( $line_number ); ?></span>
										<code><?php echo esc_html( $line ); ?></code>
									</div>
								<?php endforeach; ?>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ( $can_control ) : ?>
					<?php self::render_retention_form(); ?>
				<?php endif; ?>
			</div>

			<div class="wdlc-help">
				<p>
					<strong><?php esc_html_e( 'Safety note:', 'w3netlab-debug-log-console' ); ?></strong>
					<?php esc_html_e( 'Debug logs can contain file paths, database queries, email addresses, or other sensitive diagnostic data. Download and share them carefully.', 'w3netlab-debug-log-console' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the choice to delete old logs automatically.
	 *
	 * @return void
	 */
	private static function render_retention_form() {
		$current = WDLC_Log_Cleaner::get_days();
		?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="wdlc-retention-form">
			<input type="hidden" name="action" value="wdlc_save_retention">
			<?php wp_nonce_field( 'wdlc_save_retention' ); ?>
			<label for="wdlc-retention"><?php esc_html_e( 'Delete old logs automatically', 'w3netlab-debug-log-console' ); ?></label>
			<select name="retention" id="wdlc-retention" aria-describedby="wdlc-retention-help">
				<?php foreach ( WDLC_Log_Cleaner::CHOICES as $days ) : ?>
					<option value="<?php echo esc_attr( $days ); ?>" <?php selected( $current, $days ); ?>>
						<?php
						echo esc_html(
							0 === $days
								? __( 'Never', 'w3netlab-debug-log-console' )
								: sprintf(
									/* translators: %d: number of days. */
									_n( 'After %d day', 'After %d days', $days, 'w3netlab-debug-log-console' ),
									$days
								)
						);
						?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Save', 'w3netlab-debug-log-console' ); ?></button>
			<p class="description" id="wdlc-retention-help">
				<?php esc_html_e( 'The log is deleted only while logging is off and nothing was added to it for this time. The previous-log archive is deleted by its age.', 'w3netlab-debug-log-console' ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Text for logging without an end time that has been on for a day.
	 *
	 * @return string
	 */
	private static function reminder_text() {
		return __( 'Debug logging has been on for more than 24 hours and has no end time. Switch it off when you no longer need it: the log keeps growing and can contain sensitive data.', 'w3netlab-debug-log-console' );
	}

	/**
	 * Show the reminder on the dashboard home screen only.
	 *
	 * @return void
	 */
	public static function render_dashboard_reminder() {
		$screen = get_current_screen();

		if (
			! $screen
			|| ! in_array( $screen->id, array( 'dashboard', 'dashboard-network' ), true )
			|| ! current_user_can( self::control_capability() )
			|| ! WDLC_Plugin::needs_shutoff_reminder()
		) {
			return;
		}

		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php echo esc_html( self::reminder_text() ); ?>
				<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Open Debug Log Console', 'w3netlab-debug-log-console' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Describe whether the plugin may change wp-config.php.
	 *
	 * @param array $config Configuration status.
	 * @return string
	 */
	private static function configuration_access_label( $config ) {
		if ( ! $config['exists'] ) {
			return __( 'Not found', 'w3netlab-debug-log-console' );
		}

		if ( ! $config['file_mods_allowed'] ) {
			return __( 'Changes not allowed', 'w3netlab-debug-log-console' );
		}

		return $config['writable']
			? __( 'Writable', 'w3netlab-debug-log-console' )
			: __( 'Read only', 'w3netlab-debug-log-console' );
	}

	/**
	 * Whether PHP currently prints errors on the page.
	 *
	 * WordPress defaults WP_DEBUG_DISPLAY to true but applies it only while WP_DEBUG
	 * is on, so the effective PHP setting is the reliable source.
	 *
	 * @return bool
	 */
	private static function are_errors_displayed() {
		$display = strtolower( trim( (string) ini_get( 'display_errors' ) ) );

		return ! in_array( $display, array( '', '0', 'off', 'no', 'false', 'stderr' ), true );
	}

	/**
	 * Render log-path recovery.
	 *
	 * @param array  $config      Configuration status.
	 * @param string $log_path    Validated saved log path.
	 * @param bool   $can_control Whether the user can repair global state.
	 * @return void
	 */
	private static function render_path_recovery_notice( $config, $log_path, $can_control ) {
		if (
			$log_path
			|| (
				empty( $config['managed'] )
				&& empty( $config['configured_log_path'] )
				&& ! WDLC_Log_Manager::is_debug_enabled()
			)
		) {
			return;
		}

		?>
		<div class="notice notice-error inline wdlc-recovery-notice">
			<p>
				<strong><?php esc_html_e( 'Protected log-path metadata is missing or invalid.', 'w3netlab-debug-log-console' ); ?></strong>
				<?php esc_html_e( 'The log viewer has stopped safely and no empty path was passed to a file operation.', 'w3netlab-debug-log-console' ); ?>
			</p>

			<?php if ( ! empty( $config['configured_log_path'] ) && $can_control ) : ?>
				<p><?php esc_html_e( 'The plugin found a valid path in its managed configuration block and can restore the missing database record.', 'w3netlab-debug-log-console' ); ?></p>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="wdlc_repair_log_path">
					<?php wp_nonce_field( 'wdlc_repair_log_path' ); ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Restore log path', 'w3netlab-debug-log-console' ); ?></button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'Disable debug logging, then enable it again to create a new protected log path. For host-managed configuration, contact the hosting provider.', 'w3netlab-debug-log-console' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render host-managed configuration guidance.
	 *
	 * @param array  $config      Configuration status.
	 * @param string $log_path    Validated saved log path.
	 * @param bool   $can_control Whether the user can prepare storage.
	 * @return void
	 */
	private static function render_host_configuration( $config, $log_path, $can_control ) {
		if ( ! empty( $config['host_configuration'] ) ) {
			?>
			<div class="notice notice-success inline">
				<p>
					<strong><?php esc_html_e( 'Host-managed configuration detected.', 'w3netlab-debug-log-console' ); ?></strong>
					<?php esc_html_e( 'The host-managed configuration block is valid. Debug toggles and automatic shutoff use the protected marker and do not need write access to the configuration file.', 'w3netlab-debug-log-console' ); ?>
				</p>
			</div>
			<?php
			return;
		}

		if ( ! empty( $config['setup_allowed'] ) ) {
			return;
		}

		if ( ! empty( $config['host_configuration_error'] ) ) {
			?>
			<div class="notice notice-error inline">
				<p>
					<strong><?php esc_html_e( 'The host-managed configuration block loaded, but its debug values are being overridden.', 'w3netlab-debug-log-console' ); ?></strong>
					<?php esc_html_e( 'Logging remains disabled. Ask the hosting provider to resolve the conflicting debug definitions or configuration order.', 'w3netlab-debug-log-console' ); ?>
				</p>
				<?php if ( WDLC_Log_Manager::is_debug_enabled() && $can_control ) : ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
						<input type="hidden" name="action" value="wdlc_toggle_debug">
						<input type="hidden" name="enabled" value="0">
						<?php wp_nonce_field( 'wdlc_toggle_debug' ); ?>
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Reset debug marker', 'w3netlab-debug-log-console' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php
		}

		if ( ! empty( $config['managed'] ) ) {
			if ( ! empty( $config['marker_control_ready'] ) && ! $log_path ) {
				?>
				<div class="wdlc-inline-warning">
					<?php esc_html_e( 'Restore the missing log-path metadata using the action above before enabling logging again.', 'w3netlab-debug-log-console' ); ?>
				</div>
				<?php
				return;
			}

			$managed_path_ready = ! empty( $config['marker_control_ready'] )
				&& $log_path
				&& wp_normalize_path( $log_path ) === $config['configured_log_path'];

			if ( $managed_path_ready ) {
				?>
				<div class="wdlc-inline-warning">
					<strong><?php esc_html_e( 'The plugin cannot change its existing block in wp-config.php.', 'w3netlab-debug-log-console' ); ?></strong>
					<?php esc_html_e( 'Marker-based enable, disable, and automatic shutoff remain available. Changing the configured log path will require help from your hosting provider.', 'w3netlab-debug-log-console' ); ?>
				</div>
				<?php
				return;
			}
			?>
			<div class="notice notice-error inline">
				<p>
					<strong><?php esc_html_e( 'The existing read-only plugin block is incomplete or points to outdated protected paths.', 'w3netlab-debug-log-console' ); ?></strong>
					<?php esc_html_e( 'Ask your hosting provider to replace it with the complete generated configuration below.', 'w3netlab-debug-log-console' ); ?>
				</p>
			</div>
			<?php
		}

		?>
		<div class="wdlc-host-setup">
			<h3><?php esc_html_e( 'Host-managed configuration', 'w3netlab-debug-log-console' ); ?></h3>
			<p>
				<?php
				if ( $config['file_mods_allowed'] ) {
					esc_html_e( 'Automatic setup is unavailable because the standard wp-config.php file is missing or not writable. The plugin will not change permissions or search for hosting-specific configuration files.', 'w3netlab-debug-log-console' );
				} else {
					esc_html_e( 'Automatic setup is unavailable because this site does not allow file changes from the dashboard (DISALLOW_FILE_MODS).', 'w3netlab-debug-log-console' );
				}
				?>
			</p>
			<p>
				<?php esc_html_e( 'Contact your hosting provider to complete the configuration using the generated block.', 'w3netlab-debug-log-console' ); ?>
			</p>

			<?php if ( ! $log_path ) : ?>
				<?php if ( $can_control ) : ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
						<input type="hidden" name="action" value="wdlc_prepare_host_setup">
						<?php wp_nonce_field( 'wdlc_prepare_host_setup' ); ?>
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Prepare host setup', 'w3netlab-debug-log-console' ); ?></button>
					</form>
				<?php endif; ?>
			<?php else : ?>
				<?php $host_block = WDLC_Config_Manager::get_host_configuration_block( $log_path ); ?>

				<?php if ( is_wp_error( $host_block ) ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $host_block->get_error_message() ); ?></p></div>
				<?php else : ?>
					<ol>
						<li><?php esc_html_e( 'Send the generated block below to your hosting provider.', 'w3netlab-debug-log-console' ); ?></li>
						<li><?php esc_html_e( 'Ask the provider to resolve conflicting debug definitions and install the block before WordPress loads.', 'w3netlab-debug-log-console' ); ?></li>
						<li><?php esc_html_e( 'After the provider confirms completion, reload this page and enable debug logging.', 'w3netlab-debug-log-console' ); ?></li>
					</ol>
					<textarea class="large-text code wdlc-host-code" rows="19" readonly spellcheck="false" dir="ltr" aria-label="<?php esc_attr_e( 'Generated configuration block', 'w3netlab-debug-log-console' ); ?>"><?php echo esc_textarea( $host_block ); ?></textarea>
					<p class="description"><?php esc_html_e( 'The block is intended for the hosting provider and remains controlled by the protected debug marker.', 'w3netlab-debug-log-console' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the large-log warning.
	 *
	 * @param array $log_result  Bounded active-log result.
	 * @param array $rotated_log Previous archive information.
	 * @param bool  $can_control Whether the user can rotate the log.
	 * @return void
	 */
	private static function render_large_log_notice( $log_result, $rotated_log, $can_control ) {
		if ( (int) $log_result['size'] < WDLC_Log_Manager::LARGE_BYTES ) {
			return;
		}

		?>
		<div class="notice notice-warning inline wdlc-large-log-notice">
			<p>
				<strong><?php esc_html_e( 'Large debug log detected.', 'w3netlab-debug-log-console' ); ?></strong>
				<?php
				printf(
					/* translators: %s: formatted active log size. */
					esc_html__( 'The active log is %s. The viewer remains memory-safe because it reads only the bounded tail, but the file can continue consuming disk space.', 'w3netlab-debug-log-console' ),
					esc_html( size_format( (int) $log_result['size'], 2 ) )
				);
				?>
			</p>

			<?php if ( ! empty( $rotated_log['exists'] ) ) : ?>
				<p><?php esc_html_e( 'A previous-log archive already exists. Download and delete that archive before rotating again.', 'w3netlab-debug-log-console' ); ?></p>
			<?php elseif ( $can_control ) : ?>
				<details class="wdlc-action-confirmation">
					<summary class="button"><?php esc_html_e( 'Rotate large log', 'w3netlab-debug-log-console' ); ?></summary>
					<div class="wdlc-action-confirmation-panel">
						<p><?php esc_html_e( 'Archive the current log and start a new empty active log? The archive will remain available for download until you delete it.', 'w3netlab-debug-log-console' ); ?></p>
						<div class="wdlc-action-confirmation-actions">
							<a href="<?php echo esc_url( self::page_url() ); ?>" class="button"><?php esc_html_e( 'Cancel', 'w3netlab-debug-log-console' ); ?></a>
							<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
								<input type="hidden" name="action" value="wdlc_rotate_log">
								<?php wp_nonce_field( 'wdlc_rotate_log' ); ?>
								<button type="submit" class="button button-primary"><?php esc_html_e( 'Yes, rotate log', 'w3netlab-debug-log-console' ); ?></button>
							</form>
						</div>
					</div>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the previous-log archive.
	 *
	 * @param array  $rotated_log  Previous archive information.
	 * @param string $rotated_error Archive validation error.
	 * @param bool   $can_control  Whether the user can manage the archive.
	 * @param string $current_url  Current plugin page URL.
	 * @return void
	 */
	private static function render_rotated_log_panel( $rotated_log, $rotated_error, $can_control, $current_url ) {
		if ( $rotated_error ) {
			?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $rotated_error ); ?></p></div>
			<?php
			return;
		}

		if ( empty( $rotated_log['exists'] ) ) {
			return;
		}

		?>
		<div class="wdlc-archive-panel">
			<div>
				<strong><?php esc_html_e( 'Previous-log archive', 'w3netlab-debug-log-console' ); ?></strong>
				<span>
					<?php
					printf(
						/* translators: 1: archive size, 2: local modified date and time. */
						esc_html__( '%1$s · created %2$s', 'w3netlab-debug-log-console' ),
						esc_html( size_format( (int) $rotated_log['size'], 2 ) ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $rotated_log['modified'] ) )
					);
					?>
				</span>
			</div>

			<?php if ( $can_control ) : ?>
				<div class="wdlc-archive-actions">
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
						<input type="hidden" name="action" value="wdlc_download_rotated_log">
						<?php wp_nonce_field( 'wdlc_download_rotated_log' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Download archive', 'w3netlab-debug-log-console' ); ?></button>
					</form>

					<details class="wdlc-action-confirmation">
						<summary class="button wdlc-danger-button"><?php esc_html_e( 'Delete archive', 'w3netlab-debug-log-console' ); ?></summary>
						<div class="wdlc-action-confirmation-panel">
							<p><?php esc_html_e( 'Permanently delete the previous-log archive? This cannot be undone.', 'w3netlab-debug-log-console' ); ?></p>
							<div class="wdlc-action-confirmation-actions">
								<a href="<?php echo esc_url( $current_url ); ?>" class="button"><?php esc_html_e( 'Cancel', 'w3netlab-debug-log-console' ); ?></a>
								<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
									<input type="hidden" name="action" value="wdlc_delete_rotated_log">
									<?php wp_nonce_field( 'wdlc_delete_rotated_log' ); ?>
									<button type="submit" class="button wdlc-danger-button"><?php esc_html_e( 'Yes, delete archive', 'w3netlab-debug-log-console' ); ?></button>
								</form>
							</div>
						</div>
					</details>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle enable/disable request.
	 *
	 * @return void
	 */
	public static function handle_toggle() {
		self::authorize_action( 'wdlc_toggle_debug', self::control_capability() );

		$enabled           = isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_action() verifies the action nonce immediately above.
		$duration          = isset( $_POST['duration'] ) ? absint( $_POST['duration'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_action() verifies the action nonce immediately above.
		$resolve_conflicts = isset( $_POST['resolve_conflicts'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['resolve_conflicts'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_action() verifies the action nonce immediately above.
		$allowed_durations = array( 0, 600, 1800, 3600, 21600, 86400 );

		if ( ! in_array( $duration, $allowed_durations, true ) ) {
			$duration = 3600;
		}

		if ( $enabled ) {
			$config = WDLC_Config_Manager::get_status();

			// The normal setting of a new site needs no extra approval.
			$resolve_conflicts = $resolve_conflicts || ! empty( $config['only_default_definition'] );

			if ( ! empty( $config['external_definitions'] ) && ! $resolve_conflicts ) {
				self::redirect_with_notice(
					'error',
					__( 'Approve the conflict-resolution checkbox before preserving manual debug settings.', 'w3netlab-debug-log-console' )
				);
			}

			$log_path = WDLC_Log_Manager::prepare_storage();

			if ( is_wp_error( $log_path ) ) {
				self::redirect_with_notice( 'error', $log_path->get_error_message() );
			}

			WDLC_Plugin::clear_auto_disable_event();
			WDLC_Plugin::delete_auto_disable_at();
			WDLC_Plugin::delete_auto_disable_error();

			$expires = 0;

			if ( $duration > 0 ) {
				$expires   = time() + $duration;
				$scheduled = WDLC_Plugin::schedule_auto_disable_event( $expires );

				if ( is_wp_error( $scheduled ) || ! $scheduled ) {
					$message = is_wp_error( $scheduled )
						? $scheduled->get_error_message()
						: __( 'WordPress did not accept the automatic shutoff event.', 'w3netlab-debug-log-console' );

					self::redirect_with_notice(
						'error',
						sprintf(
							/* translators: %s: cron scheduling error. */
							__( 'Debug logging was not enabled because automatic shutoff could not be scheduled: %s', 'w3netlab-debug-log-console' ),
							$message
						)
					);
				}

				if ( ! WDLC_Plugin::set_auto_disable_at( $expires ) ) {
					WDLC_Plugin::clear_auto_disable_event();

					self::redirect_with_notice(
						'error',
						__( 'Debug logging was not enabled because the automatic shutoff timestamp could not be saved.', 'w3netlab-debug-log-console' )
					);
				}
			}

			$result = WDLC_Config_Manager::set_enabled( true, $log_path, $resolve_conflicts, $expires );
		} else {
			$result = WDLC_Config_Manager::set_enabled( false );
			WDLC_Plugin::delete_enable_verification();
		}

		if ( is_wp_error( $result ) ) {
			if ( $enabled ) {
				WDLC_Plugin::clear_auto_disable_event();
				WDLC_Plugin::delete_auto_disable_at();
				WDLC_Plugin::delete_enable_verification();
			}

			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		if ( ! $enabled ) {
			WDLC_Plugin::clear_auto_disable_event();
			WDLC_Plugin::delete_auto_disable_at();
		} elseif ( ! WDLC_Plugin::set_enable_verification( get_current_user_id() ) ) {
			WDLC_Log_Manager::set_debug_enabled( false );
			WDLC_Plugin::clear_auto_disable_event();
			WDLC_Plugin::delete_auto_disable_at();

			self::redirect_with_notice(
				'error',
				__( 'Debug logging was not enabled because its runtime verification could not be scheduled. The protected marker was removed.', 'w3netlab-debug-log-console' )
			);
		}

		WDLC_Plugin::delete_auto_disable_error();

		self::redirect_with_notice(
			'success',
			$enabled
				? __( 'Debug logging is enabled. Errors remain hidden from website visitors.', 'w3netlab-debug-log-console' )
				: __( 'Debug logging is disabled.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Restore preserved debug definitions.
	 *
	 * @return void
	 */
	public static function handle_restore_manual_debug() {
		self::authorize_action( 'wdlc_restore_manual_debug', self::control_capability() );

		WDLC_Plugin::clear_auto_disable_event();
		WDLC_Plugin::delete_auto_disable_at();
		WDLC_Plugin::delete_auto_disable_error();

		$result = WDLC_Config_Manager::remove_managed_block();

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'The plugin-managed configuration was removed and the original manual debug settings were restored.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Prepare storage for host-managed configuration.
	 *
	 * @return void
	 */
	public static function handle_prepare_host_setup() {
		self::authorize_action( 'wdlc_prepare_host_setup', self::control_capability() );

		$result = WDLC_Log_Manager::prepare_storage();

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'Protected storage is ready. Send the generated block to your hosting provider.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Restore missing log-path metadata.
	 *
	 * @return void
	 */
	public static function handle_repair_log_path() {
		self::authorize_action( 'wdlc_repair_log_path', self::control_capability() );

		$configured_path = WDLC_Config_Manager::get_configured_log_path();
		$result          = WDLC_Log_Manager::restore_log_path( $configured_path );

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'The protected log-path metadata was restored successfully.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Handle log clearing.
	 *
	 * @return void
	 */
	public static function handle_clear() {
		self::authorize_action( 'wdlc_clear_log', self::page_capability() );

		$result = WDLC_Log_Manager::clear();

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'The log content was cleared successfully.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Save when old logs are deleted.
	 *
	 * @return void
	 */
	public static function handle_save_retention() {
		self::authorize_action( 'wdlc_save_retention', self::control_capability() );

		$days = isset( $_POST['retention'] ) ? absint( $_POST['retention'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_action() verifies the action nonce immediately above.

		if ( ! WDLC_Log_Cleaner::set_days( $days ) ) {
			self::redirect_with_notice(
				'error',
				__( 'The setting for old logs could not be saved.', 'w3netlab-debug-log-console' )
			);
		}

		self::redirect_with_notice(
			'success',
			$days > 0
				? __( 'Old logs will be deleted automatically.', 'w3netlab-debug-log-console' )
				: __( 'Logs will be kept until you delete them.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Rotate the active log.
	 *
	 * @return void
	 */
	public static function handle_rotate() {
		self::authorize_action( 'wdlc_rotate_log', self::page_capability() );

		$result = WDLC_Log_Manager::rotate();

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'The active log was rotated. Its previous content is available in the protected archive.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Delete the protected previous-log archive.
	 *
	 * @return void
	 */
	public static function handle_delete_rotated() {
		self::authorize_action( 'wdlc_delete_rotated_log', self::page_capability() );

		$result = WDLC_Log_Manager::delete_rotated_log();

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice(
			'success',
			__( 'The previous-log archive was deleted successfully.', 'w3netlab-debug-log-console' )
		);
	}

	/**
	 * Stream a protected log download.
	 *
	 * @return void
	 */
	public static function handle_download() {
		self::authorize_action( 'wdlc_download_log', self::page_capability() );

		$path = WDLC_Log_Manager::get_log_path();
		$name = 'wordpress-debug-log-' . gmdate( 'Y-m-d-His' ) . '.log';

		self::stream_download( $path, $name );
	}

	/**
	 * Stream the protected previous-log archive.
	 *
	 * @return void
	 */
	public static function handle_download_rotated() {
		self::authorize_action( 'wdlc_download_rotated_log', self::page_capability() );

		$info = WDLC_Log_Manager::get_rotated_log_info();

		if ( is_wp_error( $info ) || empty( $info['exists'] ) ) {
			wp_die(
				esc_html__( 'The previous-log archive is not available for download.', 'w3netlab-debug-log-console' ),
				esc_html__( 'Archive unavailable', 'w3netlab-debug-log-console' ),
				array( 'response' => 404 )
			);
		}

		$name = 'wordpress-debug-log-previous-' . gmdate( 'Y-m-d-His' ) . '.log';

		self::stream_download( $info['path'], $name );
	}

	/**
	 * Stream a validated log download.
	 *
	 * @param string $path          Validated protected file path.
	 * @param string $download_name Suggested download filename.
	 * @return void
	 */
	private static function stream_download( $path, $download_name ) {
		if ( ! $path || is_link( $path ) || ! is_readable( $path ) || ! is_file( $path ) ) {
			wp_die(
				esc_html__( 'The log file is not available for download.', 'w3netlab-debug-log-console' ),
				esc_html__( 'Log unavailable', 'w3netlab-debug-log-console' ),
				array( 'response' => 404 )
			);
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A locked stream is required to download a potentially large log without loading it into memory.

		if ( false === $handle || ! flock( $handle, LOCK_SH ) ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the direct streaming handle opened above.
			}

			wp_die( esc_html__( 'The log file could not be locked for a consistent download.', 'w3netlab-debug-log-console' ) );
		}

		$download_name = sanitize_file_name( $download_name );

		while ( ob_get_level() > 0 ) {
			if ( ! @ob_end_clean() ) {
				break;
			}
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $download_name . '"' );

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded chunks prevent large-log memory exhaustion.

			if ( false === $chunk ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw protected file download.

			if ( '' === $chunk ) {
				break;
			}
		}

		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the direct streaming handle opened above.
		exit;
	}

	/**
	 * Render one status summary card.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $state Visual state.
	 * @return void
	 */
	private static function status_card( $label, $value, $state ) {
		?>
		<div class="wdlc-status-card">
			<span class="wdlc-status-dot is-<?php echo esc_attr( $state ); ?>" aria-hidden="true"></span>
			<div>
				<span><?php echo esc_html( $label ); ?></span>
				<strong><?php echo esc_html( $value ); ?></strong>
			</div>
		</div>
		<?php
	}

	/**
	 * Display and consume the current user's action notice.
	 *
	 * @return void
	 */
	private static function render_notice() {
		$key    = 'wdlc_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}

		delete_transient( $key );

		$type = isset( $notice['type'] ) && 'error' === $notice['type'] ? 'error' : 'success';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible wdlc-action-notice">
			<p><?php echo esc_html( $notice['message'] ); ?></p>
		</div>
		<?php
	}

	/**
	 * Authorize an admin-post request.
	 *
	 * @param string $nonce_action Nonce action.
	 * @param string $capability   Required capability.
	 * @return void
	 */
	private static function authorize_action( $nonce_action, $capability ) {
		if ( ! current_user_can( $capability ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'w3netlab-debug-log-console' ),
				esc_html__( 'Permission denied', 'w3netlab-debug-log-console' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( $nonce_action );
	}

	/**
	 * Save an action notice and redirect to the plugin page.
	 *
	 * @param string $type    success|error.
	 * @param string $message Notice message.
	 * @return void
	 */
	private static function redirect_with_notice( $type, $message ) {
		set_transient(
			'wdlc_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => wp_strip_all_tags( $message ),
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Build the correct administration page URL.
	 *
	 * @return string
	 */
	private static function page_url() {
		if ( is_multisite() ) {
			return network_admin_url( 'settings.php?page=' . self::PAGE_SLUG );
		}

		return admin_url( 'tools.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Capability required to view and manage the log.
	 *
	 * @return string
	 */
	private static function page_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Capability required to control global debug settings.
	 *
	 * @return string
	 */
	private static function control_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}
}
