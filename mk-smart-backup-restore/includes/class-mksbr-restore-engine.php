<?php
/**
 * Restore engine: integrity-checked, snapshot-first restoration.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Restore_Engine {

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	/**
	 * @var MKSBR_Local_Storage|null
	 */
	private $local;

	/**
	 * @var MKSBR_GDrive|null
	 */
	private $gdrive;

	public function __construct( MKSBR_Settings $settings ) {
		$this->settings = $settings;
	}

	private function local() {
		if ( null === $this->local ) {
			$this->local = new MKSBR_Local_Storage( $this->settings );
		}
		return $this->local;
	}

	private function gdrive() {
		if ( null === $this->gdrive ) {
			$this->gdrive = new MKSBR_GDrive( $this->settings );
		}
		return $this->gdrive;
	}

	/**
	 * Get a local path to the archive of a backup, downloading from Drive when needed.
	 *
	 * @param string $backup_id Backup ID.
	 * @return string|WP_Error Absolute archive path.
	 */
	public function resolve_archive( $backup_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mksbr_forbidden', __( 'You are not allowed to restore backups.', 'mk-smart-backup-restore' ) );
		}

		$record = MKSBR_Utils::get_record( $backup_id );
		if ( ! $record ) {
			return new WP_Error( 'mksbr_not_found', __( 'Backup not found in the history. It may have been removed by retention.', 'mk-smart-backup-restore' ) );
		}

		$local_path = $this->local()->find_archive( $backup_id );
		if ( $local_path ) {
			return $local_path;
		}

		if ( empty( $record['gdrive_file_id'] ) || ! $this->settings->gdrive_ready() ) {
			return new WP_Error( 'mksbr_restore_missing', __( 'This backup is no longer available in any storage location.', 'mk-smart-backup-restore' ) );
		}

		$this->local()->ensure_directory();
		$tmp_dir = MKSBR_Utils::tmp_dir() . '/restore-' . sanitize_file_name( $backup_id );
		wp_mkdir_p( $tmp_dir );

		$target = $tmp_dir . '/' . ( $record['base'] ?? 'mk-backup' ) . '.zip';
		MKSBR_Utils::set_progress( array( 'step' => 'download', 'percent' => 2, 'message' => __( 'Downloading backup from Google Drive...', 'mk-smart-backup-restore' ) ) );

		$downloaded = $this->gdrive()->download_file(
			$record['gdrive_file_id'],
			$target,
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'percent' => (int) ( 2 + 18 * $pct ), 'message' => $message ) );
			}
		);
		if ( is_wp_error( $downloaded ) ) {
			return $downloaded;
		}

		return wp_normalize_path( $target );
	}

	/**
	 * Run the full restore for one backup.
	 *
	 * @param string $backup_id Backup ID.
	 * @param bool   $confirm   Explicit administrator confirmation.
	 * @return array|WP_Error Summary.
	 */
	public function restore( $backup_id, $confirm ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mksbr_forbidden', __( 'You are not allowed to restore backups.', 'mk-smart-backup-restore' ) );
		}
		if ( ! $confirm ) {
			return new WP_Error( 'mksbr_confirm', __( 'Restoration requires explicit confirmation: the current website files and database will be replaced.', 'mk-smart-backup-restore' ) );
		}
		if ( MKSBR_Utils::is_locked() ) {
			return new WP_Error( 'mksbr_locked', __( 'A backup is running. Wait for it to finish before restoring.', 'mk-smart-backup-restore' ) );
		}

		if ( ! MKSBR_Utils::acquire_lock( 'restore' ) ) {
			return new WP_Error( 'mksbr_locked', __( 'A backup or restore is already running.', 'mk-smart-backup-restore' ) );
		}

		@set_time_limit( 0 );

		$record = MKSBR_Utils::get_record( $backup_id );
		$archive = $this->resolve_archive( $backup_id );
		if ( is_wp_error( $archive ) ) {
			MKSBR_Utils::release_lock();
			return $archive;
		}

		MKSBR_Utils::set_progress(
			array(
				'running'   => true,
				'step'      => 'verify',
				'percent'   => 20,
				'message'   => __( 'Verifying backup integrity...', 'mk-smart-backup-restore' ),
				'trigger'   => 'restore',
			)
		);

		$zip_manager = new MKSBR_Zip_Manager();
		$verified    = $zip_manager->verify_archive( $archive );
		if ( is_wp_error( $verified ) ) {
			MKSBR_Utils::release_lock();
			return $verified;
		}

		// Emergency snapshot of the current database and critical files.
		MKSBR_Utils::set_progress( array( 'step' => 'snapshot', 'percent' => 25, 'message' => __( 'Creating emergency snapshot of the current site...', 'mk-smart-backup-restore' ) ) );
		$snapshot = $this->create_emergency_snapshot();
		if ( is_wp_error( $snapshot ) ) {
			// Not fatal: continue but warn.
			MKSBR_Utils::notify( 'warning', sprintf( 'Emergency snapshot could not be created: %s. Restoring anyway.', $snapshot->get_error_message() ) );
			$snapshot_path = '';
		} else {
			$snapshot_path = $snapshot;
		}

		$errors = array();

		// 1. Restore files.
		MKSBR_Utils::set_progress( array( 'step' => 'files', 'percent' => 35, 'message' => __( 'Restoring website files...', 'mk-smart-backup-restore' ) ) );
		$extracted = $zip_manager->extract_site_files(
			$archive,
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'percent' => (int) max( 35, min( 65, 35 + 30 * $pct ) ), 'message' => $message ) );
				MKSBR_Utils::heartbeat_lock();
			}
		);
		if ( is_wp_error( $extracted ) ) {
			$this->finish_restore( false, $snapshot_path, $backup_id, $extracted->get_error_message() );
			return $extracted;
		}

		// 2. Restore database.
		MKSBR_Utils::set_progress( array( 'step' => 'database', 'percent' => 65, 'message' => __( 'Restoring database...', 'mk-smart-backup-restore' ) ) );
		$tmp_dir = dirname( $archive ) . '/db-' . sanitize_file_name( $backup_id );
		wp_mkdir_p( $tmp_dir );
		$sql_target = $tmp_dir . '/database.sql';

		$extract_db = $zip_manager->extract_database( $archive, $sql_target );
		if ( is_wp_error( $extract_db ) ) {
			MKSBR_Utils::rrmdir( $tmp_dir );
			$this->finish_restore( false, $snapshot_path, $backup_id, $extract_db->get_error_message() );
			return $extract_db;
		}

		$db_engine = new MKSBR_Database_Engine();
		$imported  = $db_engine->import(
			$sql_target,
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'percent' => (int) max( 65, min( 95, 65 + 30 * $pct ) ), 'message' => $message ) );
				MKSBR_Utils::heartbeat_lock();
			}
		);

		// Verify the database import produced content.
		if ( ! is_wp_error( $imported ) ) {
			global $wpdb;
			$options_table = $wpdb->prefix . 'options';
			$check = $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM ' . $options_table . ' LIMIT 1' ) );
			if ( null === $check && '' !== $wpdb->last_error ) {
				$imported = new WP_Error( 'mksbr_restore_db', sprintf( 'Database verification failed after import: %s', $wpdb->last_error ) );
			}
		}

		if ( is_wp_error( $imported ) ) {
			MKSBR_Utils::rrmdir( $tmp_dir );
			$this->finish_restore( false, $snapshot_path, $backup_id, $imported->get_error_message() );
			return $imported;
		}

		MKSBR_Utils::rrmdir( $tmp_dir );

		// 3. Clean up temporary download of a Drive archive.
		if ( MKSBR_Utils::in_tmp_dir( $archive ) && basename( dirname( $archive ) ) !== 'tmp' ) {
			MKSBR_Utils::rrmdir( dirname( $archive ) );
		}

		$this->finish_restore( true, $snapshot_path, $backup_id, '' );

		return array(
			'backup_id'  => $backup_id,
			'files'      => $extracted['files'],
			'snapshot'   => $snapshot_path,
			'created'    => $record['created'] ?? 0,
		);
	}

	/**
	 * Emergency snapshot: current database dump + wp-config.php copy into the tmp dir.
	 *
	 * @return string|WP_Error Snapshot path.
	 */
	private function create_emergency_snapshot() {
		$dir = MKSBR_Utils::tmp_dir() . '/emergency-' . gmdate( 'Ymd-His' );
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'mksbr_snapshot', __( 'Could not create the emergency snapshot directory.', 'mk-smart-backup-restore' ) );
		}

		$db_engine = new MKSBR_Database_Engine();
		$dumped    = $db_engine->export( $dir . '/emergency-database.sql' );
		if ( is_wp_error( $dumped ) ) {
			return $dumped;
		}

		if ( is_readable( ABSPATH . 'wp-config.php' ) ) {
			@copy( ABSPATH . 'wp-config.php', $dir . '/wp-config.php' );
		}

		$readme  = "EMERGENCY SNAPSHOT - created before a restoration.\n";
		$readme .= "Created: " . current_time( 'mysql' ) . "\n";
		$readme .= "Files in this folder:\n";
		$readme .= "- emergency-database.sql : full database of the site BEFORE the restore.\n";
		$readme .= "- wp-config.php          : copy of the current configuration.\n\n";
		$readme .= "If the restore fails and the site is broken:\n";
		$readme .= "1. Import emergency-database.sql with phpMyAdmin or WP-CLI: wp db import <file>.\n";
		$readme .= "2. Compare wp-config.php with the restored one and restore DB_ settings if needed.\n";
		$readme .= "3. Delete this folder once the site is stable.\n";
		file_put_contents( $dir . '/RECOVERY-INSTRUCTIONS.txt', $readme );

		return wp_normalize_path( $dir );
	}

	/**
	 * Record the restore outcome and release the lock.
	 */
	private function finish_restore( $success, $snapshot_path, $backup_id, $message ) {
		MKSBR_Utils::set_progress(
			array(
				'running' => false,
				'step'    => $success ? 'restored' : 'restore-failed',
				'percent' => 100,
				'message' => $success ? __( 'Restoration completed successfully.', 'mk-smart-backup-restore' ) : sprintf( 'Restoration failed: %s', $message ),
			)
		);
		MKSBR_Utils::release_lock();

		if ( $success ) {
			MKSBR_Utils::notify( 'success', sprintf( 'Restoration completed successfully from backup %s. Please log in again if needed.', $backup_id ) );
			if ( $this->settings->get( 'notify_success' ) ) {
				wp_mail(
					$this->settings->get( 'notify_email' ),
					sprintf( '[%s] Restore completed', get_bloginfo( 'name' ) ),
					sprintf( "The website was restored from backup %s on %s.\nEmergency snapshot: %s", $backup_id, MKSBR_Utils::format_datetime( time() ), $snapshot_path ? $snapshot_path : 'n/a' )
				);
			}
		} else {
			MKSBR_Utils::notify( 'error', sprintf( 'Restoration of backup %s failed: %s', $backup_id, $message ) );
			if ( $snapshot_path ) {
				update_option( 'mksbr_last_recovery', $snapshot_path, false );
			}
			if ( $this->settings->get( 'notify_failure' ) ) {
				$body  = "A restoration failed on your website.\n\nBackup: {$backup_id}\nError: {$message}\n";
				if ( $snapshot_path ) {
					$body .= "\nAn emergency snapshot taken just before the restore is available at:\n{$snapshot_path}\n\nRecovery instructions are inside that folder (RECOVERY-INSTRUCTIONS.txt).\n";
				}
				wp_mail( $this->settings->get( 'notify_email' ), sprintf( '[%s] Restore FAILED', get_bloginfo( 'name' ) ), $body );
			}
		}
	}
}
