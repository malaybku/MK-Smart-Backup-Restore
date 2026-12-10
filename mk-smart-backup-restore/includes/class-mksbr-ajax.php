<?php
/**
 * AJAX endpoints: backup progress, run, delete, download, Drive connect, restore.
 *
 * All handlers require manage_options and a valid nonce.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_AJAX {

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

		add_action( 'wp_ajax_mksbr_run_backup', array( $this, 'run_backup' ) );
		add_action( 'wp_ajax_mksbr_cancel_backup', array( $this, 'cancel_backup' ) );
		add_action( 'wp_ajax_mksbr_backup_status', array( $this, 'backup_status' ) );
		add_action( 'wp_ajax_mksbr_delete_backup', array( $this, 'delete_backup' ) );
		add_action( 'wp_ajax_mksbr_restore', array( $this, 'restore' ) );
		add_action( 'wp_ajax_mksbr_gdrive_disconnect', array( $this, 'gdrive_disconnect' ) );
		add_action( 'wp_ajax_mksbr_gdrive_status', array( $this, 'gdrive_status' ) );
		add_action( 'wp_ajax_mksbr_gdrive_callback', array( $this, 'gdrive_callback' ) );

		add_action( 'admin_post_mksbr_download', array( $this, 'download_backup' ) );
	}

	/**
	 * Verify an AJAX nonce and capabilities; send JSON error on failure.
	 *
	 * @param string $action Nonce action.
	 */
	private function verify( $action ) {
		if ( ! check_ajax_referer( $action, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'mk-smart-backup-restore' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to perform this action.', 'mk-smart-backup-restore' ) ), 403 );
		}
	}

	/**
	 * Run a manual backup. Long-running; the UI polls mksbr_backup_status.
	 */
	public function run_backup() {
		$this->verify( 'mksbr_admin' );

		$result = $this->manager->run_backup( 'manual' );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf( 'Backup completed successfully (%s).', MKSBR_Utils::human_size( $result['size'] ) ),
				'record'  => $this->format_record( $result ),
			)
		);
	}

	/**
	 * Request the running backup to stop at the next checkpoint.
	 */
	public function cancel_backup() {
		$this->verify( 'mksbr_admin' );

		if ( ! MKSBR_Utils::is_locked() ) {
			// Nothing running: make sure no stale lock or cancel flag remains.
			MKSBR_Utils::release_lock();
			MKSBR_Utils::clear_cancel();
			wp_send_json_success( array( 'message' => __( 'No backup is running.', 'mk-smart-backup-restore' ) ) );
		}

		MKSBR_Utils::request_cancel();
		MKSBR_Utils::notify( 'info', __( 'Backup cancellation requested; stopping at the next checkpoint.', 'mk-smart-backup-restore' ) );

		wp_send_json_success( array( 'message' => __( 'Cancelling the backup...', 'mk-smart-backup-restore' ) ) );
	}

	/**
	 * Return current backup progress/history snapshot for polling.
	 */
	public function backup_status() {
		$this->verify( 'mksbr_admin' );

		$progress = get_option( MKSBR_Utils::OPTION_PROGRESS, array() );
		$next     = $this->scheduler->next_backup_timestamp();
		$last     = get_option( 'mksbr_last_backup', array() );

		wp_send_json_success(
			array(
				'progress'     => $progress,
				'locked'       => MKSBR_Utils::is_locked(),
				'next_backup'  => $next ? MKSBR_Utils::format_datetime( $next ) : '',
				'last_backup'  => ! empty( $last['time'] ) ? MKSBR_Utils::format_datetime( (int) $last['time'] ) : '',
				'history'      => array_map( array( $this, 'format_record' ), array_slice( MKSBR_Utils::get_history(), 0, 15 ) ),
			)
		);
	}

	/**
	 * Delete one backup from all locations.
	 */
	public function delete_backup() {
		$this->verify( 'mksbr_admin' );

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		$result    = $this->manager->delete_backup( $backup_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		MKSBR_Utils::notify( 'info', sprintf( 'Backup %s deleted.', $backup_id ) );
		wp_send_json_success( array( 'message' => __( 'Backup deleted.', 'mk-smart-backup-restore' ) ) );
	}

	/**
	 * Start a restore (confirmation flag required).
	 */
	public function restore() {
		$this->verify( 'mksbr_admin' );

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		$confirm   = ! empty( $_POST['confirm'] );

		$engine = new MKSBR_Restore_Engine( $this->settings );
		$result = $engine->restore( $backup_id, $confirm );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf( 'Restoration completed successfully (%1$s files restored). Emergency snapshot saved.', number_format_i18n( $result['files'] ) ),
				'result'  => array(
					'backup_id' => $result['backup_id'],
					'files'     => $result['files'],
					'snapshot'  => $result['snapshot'],
				),
			)
		);
	}

	/**
	 * Download a local backup through admin-post (streams the file).
	 */
	public function download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to download backups.', 'mk-smart-backup-restore' ), 403 );
		}

		$backup_id = isset( $_GET['backup'] ) ? sanitize_text_field( wp_unslash( $_GET['backup'] ) ) : '';
		check_admin_referer( 'mksbr_download_' . $backup_id );

		$storage = new MKSBR_Local_Storage( $this->settings );
		$path    = $storage->find_archive( $backup_id );

		if ( ! $path ) {
			$record = MKSBR_Utils::get_record( $backup_id );
			if ( $record && ! empty( $record['gdrive_file_id'] ) && $this->settings->gdrive_ready() ) {
				$engine = new MKSBR_Restore_Engine( $this->settings );
				$path   = $engine->resolve_archive( $backup_id );
			}
		}

		if ( ! $path || is_wp_error( $path ) ) {
			wp_die( esc_html__( 'Backup file not found.', 'mk-smart-backup-restore' ), 404 );
		}

		$storage->stream_download( $path );
	}

	/**
	 * Disconnect Google Drive.
	 */
	public function gdrive_disconnect() {
		$this->verify( 'mksbr_admin' );

		$gdrive = new MKSBR_GDrive( $this->settings );
		$gdrive->disconnect();

		wp_send_json_success( array( 'message' => __( 'Google Drive disconnected.', 'mk-smart-backup-restore' ) ) );
	}

	/**
	 * Return Drive connection/storage status for the dashboard card.
	 */
	public function gdrive_status() {
		$this->verify( 'mksbr_admin' );

		if ( ! $this->settings->get( 'gdrive_enabled' ) ) {
			wp_send_json_success( array( 'connected' => false, 'enabled' => false ) );
		}

		$gdrive = new MKSBR_GDrive( $this->settings );
		$status = $gdrive->get_storage_status();

		if ( is_wp_error( $status ) ) {
			wp_send_json_success(
				array(
					'connected' => false,
					'enabled'   => true,
					'error'     => $status->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'connected' => true,
				'enabled'   => true,
				'email'     => $status['email'],
				'total'     => MKSBR_Utils::human_size( $status['total'] ),
				'used'      => MKSBR_Utils::human_size( $status['used'] ),
				'folder'    => $status['folder'],
			)
		);
	}

	/**
	 * OAuth callback lands on admin-ajax (unauthenticated by design); the
	 * handler enforces its own capability check on the originating user.
	 */
	public function gdrive_callback() {
		$gdrive = new MKSBR_GDrive( $this->settings );
		$gdrive->handle_callback();
	}

	/**
	 * Normalize a history record for JSON output.
	 *
	 * @param array $record Record.
	 * @return array
	 */
	private function format_record( array $record ) {
		return array(
			'id'         => $record['id'] ?? '',
			'base'       => $record['base'] ?? '',
			'status'     => $record['status'] ?? '',
			'created'    => MKSBR_Utils::format_datetime( (int) ( $record['created'] ?? 0 ) ),
			'size'       => MKSBR_Utils::human_size( (int) ( $record['size'] ?? 0 ) ),
			'size_bytes' => (int) ( $record['size'] ?? 0 ),
			'locations'  => implode( ', ', (array) ( $record['locations'] ?? array() ) ),
			'local'      => ! empty( $record['local_file'] ),
			'gdrive'     => ! empty( $record['gdrive_file_id'] ),
			'message'    => $record['message'] ?? '',
			'trigger'    => $record['trigger'] ?? '',
		);
	}
}
