<?php
/**
 * Admin pages: dashboard, settings, restore management, notices, assets.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Admin {

	const PAGE_DASHBOARD = 'mk-smart-backup';
	const PAGE_SETTINGS  = 'mksbr-settings';

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	/**
	 * @var MKSBR_Backup_Manager
	 */
	private $manager;

	/**
	 * @var MKSBR_Scheduler
	 */
	private $scheduler;

	public function __construct( MKSBR_Settings $settings, MKSBR_Backup_Manager $manager, MKSBR_Scheduler $scheduler ) {
		$this->settings  = $settings;
		$this->manager   = $manager;
		$this->scheduler = $scheduler;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_head', array( $this, 'menu_icon_styles' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_action( 'admin_post_mksbr_save_settings', array( $this, 'save_settings' ) );
		add_filter( 'plugin_action_links_' . MKSBR_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	public function register_menu() {
		$svg_path  = MKSBR_PLUGIN_DIR . 'admin/img/mksbr-menu-icon.svg';
		$menu_icon = is_readable( $svg_path )
			? 'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $svg_path ) )
			: 'dashicons-database-backup';

		add_menu_page(
			__( 'MK Smart Backup', 'mk-smart-backup-restore' ),
			__( 'MK Backup', 'mk-smart-backup-restore' ),
			'manage_options',
			self::PAGE_DASHBOARD,
			array( $this, 'render_dashboard' ),
			$menu_icon,
			76
		);

		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'MK Smart Backup', 'mk-smart-backup-restore' ),
			__( 'Dashboard', 'mk-smart-backup-restore' ),
			'manage_options',
			self::PAGE_DASHBOARD,
			array( $this, 'render_dashboard' )
		);

		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Backup Settings', 'mk-smart-backup-restore' ),
			__( 'Settings', 'mk-smart-backup-restore' ),
			'manage_options',
			self::PAGE_SETTINGS,
			array( $this, 'render_settings' )
		);
	}

	public function enqueue_assets( $hook ) {
		$pages = array( 'toplevel_page_' . self::PAGE_DASHBOARD, 'mk-backup_page_' . self::PAGE_SETTINGS );

		if ( ! in_array( $hook, $pages, true ) ) {
			return;
		}

		wp_enqueue_style( 'mksbr-admin', MKSBR_PLUGIN_URL . 'admin/css/mksbr-admin.css', array(), MKSBR_VERSION );
		wp_enqueue_script( 'mksbr-admin', MKSBR_PLUGIN_URL . 'admin/js/mksbr-admin.js', array( 'jquery' ), MKSBR_VERSION, true );

		wp_localize_script(
			'mksbr-admin',
			'mksbrData',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'mksbr_admin' ),
				'isRunning' => MKSBR_Utils::is_locked(),
				'i18n'      => array(
					'confirmRestore' => __( "WARNING: Restoring will replace ALL current website files and the database with this backup. This cannot be undone. An emergency snapshot of the current site will be attempted first.\n\nAre you absolutely sure you want to continue?", 'mk-smart-backup-restore' ),
					'confirmDelete'  => __( 'Delete this backup permanently from all storage locations?', 'mk-smart-backup-restore' ),
				),
			)
		);
	}

	/**
	 * Admin-menu icon states: brighten the custom SVG on hover and on the
	 * current page, matching native dashicon behavior.
	 */
	public function menu_icon_styles() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<style type="text/css">
			#adminmenu .toplevel_page_mk-smart-backup .wp-menu-image img {
				opacity: 1;
			}
			#adminmenu .toplevel_page_mk-smart-backup:hover .wp-menu-image img,
			#adminmenu .toplevel_page_mk-smart-backup.current .wp-menu-image img,
			#adminmenu .toplevel_page_mk-smart-backup.wp-has-current-submenu .wp-menu-image img {
				filter: brightness(0) invert(1);
			}
		</style>
		<?php
	}

	public function plugin_action_links( $links ) {
		$custom = array(
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE_DASHBOARD ) ), esc_html__( 'Dashboard', 'mk-smart-backup-restore' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ), esc_html__( 'Settings', 'mk-smart-backup-restore' ) ),
		);
		return array_merge( $custom, $links );
	}

	/* ---------------------------------------------------------------------
	 * Notices
	 * ------------------------------------------------------------------- */

	public function render_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		foreach ( MKSBR_Utils::get_events( 3 ) as $event ) {
			if ( time() - (int) $event['timestamp'] > WEEK_IN_SECONDS ) {
				continue;
			}
			$class = 'notice notice-' . ( in_array( $event['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $event['type'] : 'info' ) . ' is-dismissible';
			printf(
				'<div class="%1$s"><p><strong>%2$s</strong> %3$s</p></div>',
				esc_attr( $class ),
				esc_html__( 'MK Smart Backup:', 'mk-smart-backup-restore' ),
				esc_html( $event['message'] )
			);
		}

		$recovery = get_option( 'mksbr_last_recovery', '' );
		if ( $recovery && is_dir( $recovery ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s<br><code>%3$s</code></p></div>',
				esc_html__( 'MK Smart Backup:', 'mk-smart-backup-restore' ),
				esc_html__( 'An emergency snapshot from the last restore is available. See RECOVERY-INSTRUCTIONS.txt inside this folder:', 'mk-smart-backup-restore' ),
				esc_html( $recovery )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Dashboard
	 * ------------------------------------------------------------------- */

	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mk-smart-backup-restore' ) );
		}

		$local      = new MKSBR_Local_Storage( $this->settings );
		$history    = MKSBR_Utils::get_history();
		$successful = array_filter( $history, array( $this, 'is_success' ) );
		$last       = get_option( 'mksbr_last_backup', array() );
		$next       = $this->scheduler->next_backup_timestamp();
		$free       = $local->free_space();
		$gdrive_on  = $this->settings->get( 'gdrive_enabled' );

		$cards = array(
			array(
				'label' => __( 'Available Backups', 'mk-smart-backup-restore' ),
				'value' => number_format_i18n( count( $successful ) ),
				'icon'  => 'dashicons-archive',
			),
			array(
				'label' => __( 'Last Backup', 'mk-smart-backup-restore' ),
				'value' => ! empty( $last['time'] ) ? MKSBR_Utils::format_datetime( (int) $last['time'] ) : __( 'Never', 'mk-smart-backup-restore' ),
				'icon'  => 'dashicons-backup',
			),
			array(
				'label' => __( 'Next Scheduled Backup', 'mk-smart-backup-restore' ),
				'value' => $next ? MKSBR_Utils::format_datetime( $next ) : __( 'Automatic backup off', 'mk-smart-backup-restore' ),
				'icon'  => 'dashicons-clock',
			),
			array(
				'label' => __( 'Local Storage', 'mk-smart-backup-restore' ),
				'value' => $local->is_ready()
					? sprintf( '%1$s free', $free ? MKSBR_Utils::human_size( $free ) : __( 'Ready', 'mk-smart-backup-restore' ) )
					: __( 'Not available', 'mk-smart-backup-restore' ),
				'icon'  => 'dashicons-download',
			),
			array(
				'label' => __( 'Google Drive', 'mk-smart-backup-restore' ),
				'value' => $this->gdrive_card_value(),
				'icon'  => 'dashicons-cloud',
			),
		);
		?>
		<div class="wrap mksbr-wrap">
			<h1><?php esc_html_e( 'MK Smart Backup & Restore', 'mk-smart-backup-restore' ); ?> <span class="mksbr-version">v<?php echo esc_html( MKSBR_VERSION ); ?></span></h1>

			<?php if ( ! wp_next_scheduled( MKSBR_Scheduler::HOOK_TICK ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'WP-Cron maintenance is not scheduled. Deactivate and reactivate the plugin to repair scheduling.', 'mk-smart-backup-restore' ); ?></p></div>
			<?php endif; ?>

			<?php $zip_driver = ( new MKSBR_Zip_Manager() )->available_driver(); ?>
			<?php if ( 'ziparchive' === $zip_driver ) : ?>
				<p class="mksbr-muted"><?php esc_html_e( 'ZIP engine: PHP ZipArchive (best performance).', 'mk-smart-backup-restore' ); ?></p>
			<?php elseif ( 'cli' === $zip_driver ) : ?>
				<p class="mksbr-muted"><?php esc_html_e( 'ZIP engine: zip/unzip command-line tools (PHP zip extension not installed). For best performance, ask your host to enable the PHP "zip" extension.', 'mk-smart-backup-restore' ); ?></p>
			<?php elseif ( 'pclzip' === $zip_driver ) : ?>
				<p class="mksbr-muted"><?php esc_html_e( 'ZIP engine: PclZip fallback (slower; the PHP "zip" extension and zip/unzip commands are not available). Backups work, but installing the PHP "zip" extension is recommended.', 'mk-smart-backup-restore' ); ?></p>
			<?php else : ?>
				<div class="notice notice-error"><p>
					<strong><?php esc_html_e( 'Backups cannot run:', 'mk-smart-backup-restore' ); ?></strong>
					<?php esc_html_e( 'no ZIP engine is available on this server. Enable the PHP "zip" extension (ZipArchive) in your hosting PHP settings, or install the zip/unzip command-line tools, then retry.', 'mk-smart-backup-restore' ); ?>
				</p></div>
			<?php endif; ?>

			<div class="mksbr-cards">
				<?php foreach ( $cards as $card ) : ?>
					<div class="mksbr-card postbox">
						<span class="dashicons <?php echo esc_attr( $card['icon'] ); ?>"></span>
						<div>
							<span class="mksbr-card-label"><?php echo esc_html( $card['label'] ); ?></span>
							<span class="mksbr-card-value"><?php echo esc_html( $card['value'] ); ?></span>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="mksbr-columns">
				<div class="mksbr-col-main">
					<div class="postbox mksbr-box">
						<h2 class="mksbr-box-title"><?php esc_html_e( 'Backup Now', 'mk-smart-backup-restore' ); ?></h2>
						<p class="mksbr-muted"><?php esc_html_e( 'Creates a complete backup: all website files and the full database, saved to every enabled storage location.', 'mk-smart-backup-restore' ); ?></p>
						<div class="mksbr-actions">
							<button type="button" id="mksbr-backup-now" class="button button-primary button-hero">
								<span class="dashicons dashicons-database-export"></span>
								<?php esc_html_e( 'Backup Now', 'mk-smart-backup-restore' ); ?>
							</button>
							<button type="button" id="mksbr-cancel-backup" class="button mksbr-cancel <?php echo MKSBR_Utils::is_locked() ? '' : 'hidden'; ?>">
								<span class="dashicons dashicons-no"></span>
								<?php esc_html_e( 'Cancel Backup', 'mk-smart-backup-restore' ); ?>
							</button>
							<span id="mksbr-backup-state" class="mksbr-state <?php echo MKSBR_Utils::is_locked() ? 'is-running' : ''; ?>">
								<?php echo esc_html( MKSBR_Utils::is_locked() ? __( 'Backup in progress...', 'mk-smart-backup-restore' ) : '' ); ?>
							</span>
						</div>
						<div id="mksbr-progress" class="mksbr-progress <?php echo MKSBR_Utils::is_locked() ? 'is-visible' : ''; ?>">
							<div class="mksbr-progress-bar"><div id="mksbr-progress-fill" class="mksbr-progress-fill"></div></div>
							<span id="mksbr-progress-text" class="mksbr-progress-text"></span>
						</div>
					</div>

					<div class="postbox mksbr-box">
						<h2 class="mksbr-box-title"><?php esc_html_e( 'Automatic Daily Backup', 'mk-smart-backup-restore' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="mksbr_save_settings">
							<input type="hidden" name="mksbr_section" value="auto">
							<input type="hidden" name="redirect" value="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_DASHBOARD ) ); ?>">
							<?php wp_nonce_field( 'mksbr_settings' ); ?>
							<table class="form-table mksbr-compact" role="presentation">
								<tr>
									<th scope="row"><label for="mksbr-auto"><?php esc_html_e( 'Automatic backup', 'mk-smart-backup-restore' ); ?></label></th>
									<td>
										<label class="mksbr-switch">
											<input type="checkbox" id="mksbr-auto" name="auto_enabled" value="1" <?php checked( $this->settings->get( 'auto_enabled' ) ); ?>>
											<span class="mksbr-slider"></span>
											<span class="mksbr-switch-label"><?php echo $this->settings->get( 'auto_enabled' ) ? esc_html__( 'ON', 'mk-smart-backup-restore' ) : esc_html__( 'OFF', 'mk-smart-backup-restore' ); ?></span>
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="mksbr-time"><?php esc_html_e( 'Daily backup time', 'mk-smart-backup-restore' ); ?></label></th>
									<td>
										<input type="time" id="mksbr-time" name="backup_time" value="<?php echo esc_attr( $this->settings->get( 'backup_time' ) ); ?>" required>
										<p class="description">
											<?php
											printf(
												esc_html__( 'Site timezone: %s', 'mk-smart-backup-restore' ),
												esc_html( wp_timezone_string() )
											);
											?>
										</p>
									</td>
								</tr>
							</table>
							<?php submit_button( __( 'Save Schedule', 'mk-smart-backup-restore' ), 'primary', 'submit', false ); ?>
						</form>
					</div>

					<div class="postbox mksbr-box">
						<h2 class="mksbr-box-title"><?php esc_html_e( 'Backup History', 'mk-smart-backup-restore' ); ?></h2>
						<table class="widefat striped mksbr-table" id="mksbr-history-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Backup', 'mk-smart-backup-restore' ); ?></th>
									<th><?php esc_html_e( 'Date', 'mk-smart-backup-restore' ); ?></th>
									<th><?php esc_html_e( 'Size', 'mk-smart-backup-restore' ); ?></th>
									<th><?php esc_html_e( 'Storage', 'mk-smart-backup-restore' ); ?></th>
									<th><?php esc_html_e( 'Status', 'mk-smart-backup-restore' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'mk-smart-backup-restore' ); ?></th>
								</tr>
							</thead>
							<tbody id="mksbr-history-body">
								<?php $this->render_history_rows( $history ); ?>
							</tbody>
						</table>
					</div>
				</div>

				<div class="mksbr-col-side">
					<div class="postbox mksbr-box">
						<h2 class="mksbr-box-title"><?php esc_html_e( 'Storage Configuration', 'mk-smart-backup-restore' ); ?></h2>
						<ul class="mksbr-storage-list">
							<li>
								<span class="dashicons dashicons-download"></span>
								<div>
									<strong><?php esc_html_e( 'Local Storage', 'mk-smart-backup-restore' ); ?></strong>
									<span class="mksbr-badge <?php echo $this->settings->get( 'local_enabled' ) ? 'is-on' : 'is-off'; ?>">
										<?php echo $this->settings->get( 'local_enabled' ) ? esc_html__( 'Enabled', 'mk-smart-backup-restore' ) : esc_html__( 'Disabled', 'mk-smart-backup-restore' ); ?>
									</span>
									<p class="mksbr-muted"><?php echo esc_html( MKSBR_Local_Storage::get_directory() ); ?></p>
								</div>
							</li>
							<li>
								<span class="dashicons dashicons-cloud"></span>
								<div>
									<strong><?php esc_html_e( 'Google Drive', 'mk-smart-backup-restore' ); ?></strong>
									<span class="mksbr-badge <?php echo $gdrive_on ? 'is-on' : 'is-off'; ?>">
										<?php echo $gdrive_on ? esc_html__( 'Enabled', 'mk-smart-backup-restore' ) : esc_html__( 'Disabled', 'mk-smart-backup-restore' ); ?>
									</span>
									<p class="mksbr-muted"><?php esc_html_e( 'Connect, disconnect and configure the Drive folder in Settings.', 'mk-smart-backup-restore' ); ?></p>
								</div>
							</li>
						</ul>
						<p>
							<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ); ?>">
								<?php esc_html_e( 'Configure Storage', 'mk-smart-backup-restore' ); ?>
							</a>
						</p>
					</div>

					<div class="postbox mksbr-box">
						<h2 class="mksbr-box-title"><?php esc_html_e( 'Recent Activity', 'mk-smart-backup-restore' ); ?></h2>
						<ul class="mksbr-events">
							<?php
							$events = MKSBR_Utils::get_events( 8 );
							if ( empty( $events ) ) {
								echo '<li class="mksbr-muted">' . esc_html__( 'No activity yet.', 'mk-smart-backup-restore' ) . '</li>';
							}
							foreach ( $events as $event ) {
								printf(
									'<li class="mksbr-event is-%1$s"><span class="mksbr-event-dot"></span><span>%2$s</span><time>%3$s</time></li>',
									esc_attr( $event['type'] ),
									esc_html( $event['message'] ),
									esc_html( MKSBR_Utils::format_datetime( (int) $event['timestamp'] ) )
								);
							}
							?>
						</ul>
					</div>
				</div>
			</div>

			<div class="postbox mksbr-box">
				<h2 class="mksbr-box-title"><?php esc_html_e( 'Restore Management', 'mk-smart-backup-restore' ); ?></h2>
				<div class="notice notice-warning inline mksbr-restore-warning">
					<p><strong><?php esc_html_e( 'Caution:', 'mk-smart-backup-restore' ); ?></strong> <?php esc_html_e( 'Restoring replaces ALL current website files and the complete database with the selected backup. An emergency snapshot of the current site is created first, but restoration must be confirmed deliberately.', 'mk-smart-backup-restore' ); ?></p>
				</div>
				<p class="mksbr-muted"><?php esc_html_e( 'Choose a successful backup below. Backups stored on Google Drive are downloaded automatically before restoring.', 'mk-smart-backup-restore' ); ?></p>
				<table class="widefat striped mksbr-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Backup', 'mk-smart-backup-restore' ); ?></th>
							<th><?php esc_html_e( 'Date', 'mk-smart-backup-restore' ); ?></th>
							<th><?php esc_html_e( 'Size', 'mk-smart-backup-restore' ); ?></th>
							<th><?php esc_html_e( 'Location', 'mk-smart-backup-restore' ); ?></th>
							<th><?php esc_html_e( 'Restore', 'mk-smart-backup-restore' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php $this->render_restore_rows( array_values( $successful ) ); ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	private function is_success( $record ) {
		return 'success' === ( $record['status'] ?? '' );
	}

	private function gdrive_card_value() {
		if ( ! $this->settings->get( 'gdrive_enabled' ) ) {
			return __( 'Disabled', 'mk-smart-backup-restore' );
		}
		$tokens = get_option( 'mksbr_gdrive_tokens', array() );
		if ( empty( $tokens['refresh_token'] ) ) {
			return __( 'Not connected', 'mk-smart-backup-restore' );
		}
		return __( 'Connected', 'mk-smart-backup-restore' );
	}

	/**
	 * Render history table rows.
	 *
	 * @param array $history History records.
	 */
	private function render_history_rows( array $history ) {
		if ( empty( $history ) ) {
			printf( '<tr><td colspan="6" class="mksbr-muted">%s</td></tr>', esc_html__( 'No backups yet. Click "Backup Now" or enable automatic backups.', 'mk-smart-backup-restore' ) );
			return;
		}

		foreach ( $history as $record ) {
			$download_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=mksbr_download&backup=' . rawurlencode( $record['id'] ) ),
				'mksbr_download_' . $record['id']
			);
			$status_class = 'success' === ( $record['status'] ?? '' ) ? 'is-ok' : ( 'running' === ( $record['status'] ?? '' ) ? 'is-run' : 'is-fail' );
			?>
			<tr data-backup="<?php echo esc_attr( $record['id'] ); ?>">
				<td><code><?php echo esc_html( $record['base'] ?? $record['id'] ); ?></code></td>
				<td><?php echo esc_html( MKSBR_Utils::format_datetime( (int) ( $record['created'] ?? 0 ) ) ); ?></td>
				<td><?php echo esc_html( 'success' === ( $record['status'] ?? '' ) ? MKSBR_Utils::human_size( (int) ( $record['size'] ?? 0 ) ) : '—' ); ?></td>
				<td><?php echo esc_html( implode( ', ', (array) ( $record['locations'] ?? array() ) ) ? implode( ', ', (array) ( $record['locations'] ?? array() ) ) : '—' ); ?></td>
				<td><span class="mksbr-status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( ucfirst( (string) ( $record['status'] ?? '' ) ) ); ?></span></td>
				<td class="mksbr-row-actions">
					<?php if ( 'success' === ( $record['status'] ?? '' ) ) : ?>
						<a class="button button-small" href="<?php echo esc_url( $download_url ); ?>"><?php esc_html_e( 'Download', 'mk-smart-backup-restore' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button button-small mksbr-delete" data-backup="<?php echo esc_attr( $record['id'] ); ?>"><?php esc_html_e( 'Delete', 'mk-smart-backup-restore' ); ?></button>
				</td>
			</tr>
			<?php
		}
	}

	/**
	 * Render restore table rows for successful backups.
	 *
	 * @param array $records Successful records.
	 */
	private function render_restore_rows( array $records ) {
		if ( empty( $records ) ) {
			printf( '<tr><td colspan="5" class="mksbr-muted">%s</td></tr>', esc_html__( 'No successful backups available for restore yet.', 'mk-smart-backup-restore' ) );
			return;
		}

		foreach ( $records as $record ) {
			?>
			<tr data-backup="<?php echo esc_attr( $record['id'] ); ?>">
				<td><code><?php echo esc_html( $record['base'] ?? $record['id'] ); ?></code></td>
				<td><?php echo esc_html( MKSBR_Utils::format_datetime( (int) ( $record['created'] ?? 0 ) ) ); ?></td>
				<td><?php echo esc_html( MKSBR_Utils::human_size( (int) ( $record['size'] ?? 0 ) ) ); ?></td>
				<td><?php echo esc_html( implode( ', ', (array) ( $record['locations'] ?? array() ) ) ); ?></td>
				<td>
					<button type="button" class="button button-primary button-small mksbr-restore" data-backup="<?php echo esc_attr( $record['id'] ); ?>">
						<?php esc_html_e( 'Restore', 'mk-smart-backup-restore' ); ?>
					</button>
				</td>
			</tr>
			<?php
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mk-smart-backup-restore' ) );
		}

		$tokens       = get_option( 'mksbr_gdrive_tokens', array() );
		$connected    = ! empty( $tokens['refresh_token'] );
		$has_creds    = '' !== $this->settings->client_id() && '' !== $this->settings->client_secret();
		$gdrive       = new MKSBR_GDrive( $this->settings );
		$connect      = $gdrive->connect_url();
		$connect_url  = is_wp_error( $connect ) ? '' : (string) $connect;
		$connect_err  = is_wp_error( $connect ) ? $connect->get_error_message() : '';
		?>
		<div class="wrap mksbr-wrap">
			<h1><?php esc_html_e( 'MK Smart Backup — Settings', 'mk-smart-backup-restore' ); ?></h1>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mksbr_save_settings">
				<input type="hidden" name="mksbr_section" value="main">
				<input type="hidden" name="redirect" value="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ); ?>">
				<?php wp_nonce_field( 'mksbr_settings' ); ?>

				<h2 class="title"><?php esc_html_e( 'Automatic Backup', 'mk-smart-backup-restore' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic backup', 'mk-smart-backup-restore' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="auto_enabled" value="1" <?php checked( $this->settings->get( 'auto_enabled' ) ); ?>>
								<?php esc_html_e( 'Enable automatic daily backup', 'mk-smart-backup-restore' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="backup_time"><?php esc_html_e( 'Daily backup time', 'mk-smart-backup-restore' ); ?></label></th>
						<td>
							<input type="time" id="backup_time" name="backup_time" value="<?php echo esc_attr( $this->settings->get( 'backup_time' ) ); ?>" required>
							<p class="description"><?php printf( esc_html__( 'Runs daily at this time in the site timezone (%s).', 'mk-smart-backup-restore' ), esc_html( wp_timezone_string() ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="retention"><?php esc_html_e( 'Retention count', 'mk-smart-backup-restore' ); ?></label></th>
						<td>
							<input type="number" id="retention" name="retention" min="1" max="10" value="<?php echo esc_attr( (string) $this->settings->retention() ); ?>" class="small-text">
							<p class="description"><?php esc_html_e( 'Number of successful backups kept. Older backups are deleted automatically from Local Storage and Google Drive. Default: 3.', 'mk-smart-backup-restore' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'Storage', 'mk-smart-backup-restore' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Local storage', 'mk-smart-backup-restore' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="local_enabled" value="1" <?php checked( $this->settings->get( 'local_enabled' ) ); ?>>
								<?php esc_html_e( 'Save backups on this server', 'mk-smart-backup-restore' ); ?>
							</label>
							<p class="description"><code><?php echo esc_html( MKSBR_Local_Storage::get_directory() ); ?></code> — <?php esc_html_e( 'protected against direct public access.', 'mk-smart-backup-restore' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Google Drive', 'mk-smart-backup-restore' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="gdrive_enabled" value="1" <?php checked( $this->settings->get( 'gdrive_enabled' ) ); ?>>
								<?php esc_html_e( 'Upload backups to Google Drive', 'mk-smart-backup-restore' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gdrive_folder"><?php esc_html_e( 'Drive backup folder', 'mk-smart-backup-restore' ); ?></label></th>
						<td>
							<input type="text" id="gdrive_folder" name="gdrive_folder" value="<?php echo esc_attr( $this->settings->get( 'gdrive_folder' ) ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Folder created (or found) in your Drive; only this folder is ever touched.', 'mk-smart-backup-restore' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<hr>

			<h2 class="title"><?php esc_html_e( 'Google Drive Authentication', 'mk-smart-backup-restore' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Create OAuth 2.0 credentials in the Google Cloud Console (APIs & Services → Credentials, type "Web application") with the Drive API enabled and this exact Authorized redirect URI:', 'mk-smart-backup-restore' ); ?>
				<br><code><?php echo esc_html( $gdrive->redirect_uri() ); ?></code>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mksbr_save_settings">
				<input type="hidden" name="mksbr_section" value="gdrive">
				<input type="hidden" name="redirect" value="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ); ?>">
				<?php wp_nonce_field( 'mksbr_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gdrive_client_id"><?php esc_html_e( 'Client ID', 'mk-smart-backup-restore' ); ?></label></th>
						<td><input type="text" id="gdrive_client_id" name="gdrive_client_id" value="<?php echo esc_attr( $this->settings->client_id() ); ?>" class="regular-text" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gdrive_client_secret"><?php esc_html_e( 'Client Secret', 'mk-smart-backup-restore' ); ?></label></th>
						<td><input type="password" id="gdrive_client_secret" name="gdrive_client_secret" value="<?php echo esc_attr( $this->settings->client_secret() ); ?>" class="regular-text" autocomplete="new-password"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Credentials', 'mk-smart-backup-restore' ), 'secondary', 'submit', false ); ?>
			</form>

			<div class="mksbr-gdrive-connection">
				<?php if ( $connected ) : ?>
					<p><span class="mksbr-badge is-on"><?php esc_html_e( 'Connected', 'mk-smart-backup-restore' ); ?></span></p>
					<button type="button" id="mksbr-gdrive-disconnect" class="button"><?php esc_html_e( 'Disconnect Google Drive', 'mk-smart-backup-restore' ); ?></button>
				<?php else : ?>
					<?php if ( $connect_err ) : ?>
						<p class="mksbr-error"><?php echo esc_html( $connect_err ); ?></p>
					<?php endif; ?>
					<p>
						<?php if ( $has_creds ) : ?>
							<a id="mksbr-gdrive-connect" class="button button-primary" href="<?php echo esc_url( $connect_url ); ?>">
								<span class="dashicons dashicons-cloud"></span>
								<?php esc_html_e( 'Connect Google Drive', 'mk-smart-backup-restore' ); ?>
							</a>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Save your Client ID and Client Secret above to enable the Connect button.', 'mk-smart-backup-restore' ); ?></p>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>

			<hr>

			<h2 class="title"><?php esc_html_e( 'Notifications', 'mk-smart-backup-restore' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mksbr_save_settings">
				<input type="hidden" name="mksbr_section" value="notify">
				<input type="hidden" name="redirect" value="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ); ?>">
				<?php wp_nonce_field( 'mksbr_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Email notifications', 'mk-smart-backup-restore' ); ?></th>
						<td>
							<label><input type="checkbox" name="notify_success" value="1" <?php checked( $this->settings->get( 'notify_success' ) ); ?>> <?php esc_html_e( 'Backup completed successfully', 'mk-smart-backup-restore' ); ?></label><br>
							<label><input type="checkbox" name="notify_failure" value="1" <?php checked( $this->settings->get( 'notify_failure' ) ); ?>> <?php esc_html_e( 'Backup failed', 'mk-smart-backup-restore' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notify_email"><?php esc_html_e( 'Notification email', 'mk-smart-backup-restore' ); ?></label></th>
						<td><input type="email" id="notify_email" name="notify_email" value="<?php echo esc_attr( $this->settings->get( 'notify_email' ) ); ?>" class="regular-text"></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr>
			<h2 class="title"><?php esc_html_e( 'Manual Backup', 'mk-smart-backup-restore' ); ?></h2>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_DASHBOARD ) ); ?>"><?php esc_html_e( 'Open Dashboard to run a manual backup', 'mk-smart-backup-restore' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Save settings posted from the dashboard or the settings page.
	 */
	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mk-smart-backup-restore' ) );
		}
		check_admin_referer( 'mksbr_settings' );

		$raw = wp_unslash( $_POST );

		if ( isset( $raw['gdrive_client_id'] ) ) {
			update_option( 'mksbr_gdrive_client_id', MKSBR_Settings::encrypt( sanitize_text_field( $raw['gdrive_client_id'] ) ), false );
		}
		if ( isset( $raw['gdrive_client_secret'] ) && '' !== trim( (string) $raw['gdrive_client_secret'] ) ) {
			update_option( 'mksbr_gdrive_client_secret', MKSBR_Settings::encrypt( sanitize_text_field( $raw['gdrive_client_secret'] ) ), false );
		}

		$this->settings->save( is_array( $raw ) ? $raw : array() );
		$this->scheduler->schedule();

		MKSBR_Utils::notify( 'success', __( 'Settings saved.', 'mk-smart-backup-restore' ) );

		$redirect = isset( $raw['redirect'] ) ? esc_url_raw( wp_unslash( $raw['redirect'] ) ) : admin_url( 'admin.php?page=' . self::PAGE_DASHBOARD );
		wp_safe_redirect( add_query_arg( 'mksbr-saved', '1', $redirect ) );
		exit;
	}
}
