<?php
/**
 * Plugin Name:       MK Smart Backup & Restore
 * Plugin URI:        https://mktechnology.example.com/mk-smart-backup-restore
 * Description:       Lightweight, secure automatic daily website backup and restore. Full site files + database to Local Storage and Google Drive with rolling 3-day retention.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Malay Karmakar
 * Author URI:        https://mktechnology.example.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mk-smart-backup-restore
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MKSBR_VERSION', '1.0.0' );
define( 'MKSBR_PLUGIN_FILE', __FILE__ );
define( 'MKSBR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MKSBR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MKSBR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-utils.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-settings.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-local-storage.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-database-engine.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-file-engine.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-zip-manager.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-gdrive.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-retention.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-backup-manager.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-restore-engine.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-scheduler.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-ajax.php';
require_once MKSBR_PLUGIN_DIR . 'includes/class-mksbr-admin.php';

/**
 * Main plugin instance container.
 */
final class MK_Smart_Backup_Restore {

	/**
	 * @var MK_Smart_Backup_Restore|null
	 */
	private static $instance = null;

	/**
	 * @var MKSBR_Settings
	 */
	public $settings;

	/**
	 * @var MKSBR_Backup_Manager
	 */
	public $backup_manager;

	/**
	 * @var MKSBR_Scheduler
	 */
	public $scheduler;

	/**
	 * @var MKSBR_Admin
	 */
	public $admin;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings       = new MKSBR_Settings();
		$this->backup_manager = new MKSBR_Backup_Manager( $this->settings );
		$this->scheduler      = new MKSBR_Scheduler( $this->settings, $this->backup_manager );
		$this->admin          = new MKSBR_Admin( $this->settings, $this->backup_manager, $this->scheduler );
		new MKSBR_AJAX( $this->settings, $this->backup_manager, $this->scheduler );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'mksbr_handle_oauth_callback', array( $this, 'handle_oauth_callback' ), 10, 0 );
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'mk-smart-backup-restore', false, dirname( MKSBR_PLUGIN_BASENAME ) . '/languages' );
	}

	/**
	 * Handle the Google OAuth redirect delivered through a one-time cron hook.
	 */
	public function handle_oauth_callback() {
		$gdrive = new MKSBR_GDrive( $this->settings );
		$gdrive->handle_callback();
	}
}

/**
 * Activation: prepare defaults and the storage directory.
 */
function mksbr_activate() {
	$settings = new MKSBR_Settings();
	$settings->install_defaults();
	$storage = new MKSBR_Local_Storage( $settings );
	$storage->ensure_directory();

	if ( ! wp_next_scheduled( 'mksbr_maintenance_tick' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'mksbr_maintenance_tick' );
	}
}
register_activation_hook( __FILE__, 'mksbr_activate' );

/**
 * Deactivation: clear cron events and release any running lock.
 */
function mksbr_deactivate() {
	wp_clear_scheduled_hook( 'mksbr_daily_backup' );
	wp_clear_scheduled_hook( 'mksbr_maintenance_tick' );
	delete_option( 'mksbr_lock' );
}
register_deactivation_hook( __FILE__, 'mksbr_deactivate' );

function mk_smart_backup_restore() {
	return MK_Smart_Backup_Restore::instance();
}

add_action( 'plugins_loaded', 'mk_smart_backup_restore' );
