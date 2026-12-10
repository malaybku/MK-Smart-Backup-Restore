<?php
/**
 * Backup manager: orchestrates a full backup run (DB + files + ZIP + storage).
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Backup_Manager {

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
	 * Run a complete backup. Safe to call from cron or an AJAX request.
	 *
	 * @param string $trigger cron|manual.
	 * @return array|WP_Error Backup record on success.
	 */
	public function run_backup( $trigger = 'manual' ) {
		if ( ! current_user_can( 'manage_options' ) && 'cron' !== $trigger ) {
			return new WP_Error( 'mksbr_forbidden', __( 'You are not allowed to run backups.', 'mk-smart-backup-restore' ) );
		}

		if ( ! MKSBR_Utils::acquire_lock( $trigger ) ) {
			return new WP_Error( 'mksbr_locked', __( 'A backup is already running. Please wait for it to finish.', 'mk-smart-backup-restore' ) );
		}

		$this->local()->ensure_directory();
		@set_time_limit( 0 );
		@ignore_user_abort( false );
		MKSBR_Utils::clear_cancel();

		// Pre-flight: refuse to start when disk space is critically low.
		$free = $this->local()->free_space();
		if ( null !== $free && $free < 104857600 ) {
			MKSBR_Utils::release_lock();
			return new WP_Error( 'mksbr_disk_full', sprintf( 'Backup cannot start: only %s of disk space is free. At least 100 MB is required; free up space and try again.', size_format( max( 0, $free ) ) ) );
		}

		// Clean stale temp working directories from earlier interrupted runs.
		$this->clean_stale_tmp();

		$backup_id  = MKSBR_Utils::backup_id();
		$base       = MKSBR_Utils::archive_base();
		$started    = time();
		$tmp_dir    = MKSBR_Utils::tmp_dir() . '/' . $backup_id;

		wp_mkdir_p( $tmp_dir );

		$record = array(
			'id'            => $backup_id,
			'base'          => $base,
			'trigger'       => $trigger,
			'status'        => 'running',
			'created'       => $started,
			'finished'      => 0,
			'size'          => 0,
			'file_count'    => 0,
			'local_file'    => '',
			'gdrive_file_id'=> '',
			'locations'     => array(),
			'wp_version'    => get_bloginfo( 'version' ),
			'php_version'   => PHP_VERSION,
			'message'       => '',
		);

		MKSBR_Utils::set_progress(
			array(
				'running'   => true,
				'backup_id' => $backup_id,
				'step'      => 'prepare',
				'percent'   => 2,
				'message'   => __( 'Preparing backup...', 'mk-smart-backup-restore' ),
				'trigger'   => $trigger,
				'started'   => $started,
			)
		);
		MKSBR_Utils::save_history( $record );

		try {
			$result = $this->execute( $backup_id, $base, $tmp_dir, $record, $trigger );
		} catch ( Exception $e ) {
			$result = new WP_Error( 'mksbr_backup_exception', $e->getMessage() );
		} catch ( Error $e ) {
			$result = new WP_Error( 'mksbr_backup_exception', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			$cancelled = 'mksbr_cancelled' === $result->get_error_code();

			$record['status']   = $cancelled ? 'cancelled' : 'failed';
			$record['message']  = $result->get_error_message();
			$record['finished'] = time();
			MKSBR_Utils::save_history( $record );
			MKSBR_Utils::set_progress(
				array(
					'running' => false,
					'step'    => $cancelled ? 'cancelled' : 'failed',
					'percent' => 100,
					'message' => $cancelled ? __( 'Backup cancelled.', 'mk-smart-backup-restore' ) : sprintf( 'Backup failed: %s', $result->get_error_message() ),
				)
			);
			MKSBR_Utils::release_lock();
			MKSBR_Utils::clear_cancel();

			if ( $cancelled ) {
				MKSBR_Utils::notify( 'info', __( 'Backup cancelled by user. Existing backups were kept and no partial files remain.', 'mk-smart-backup-restore' ) );
			} else {
				$this->notify_failure( $result->get_error_message(), $trigger );
			}

			if ( is_dir( $tmp_dir ) ) {
				MKSBR_Utils::rrmdir( $tmp_dir );
			}
			return $result;
		}

		$record = $result;
		$record['status']   = 'success';
		$record['finished'] = time();
		$record['message']  = '';
		MKSBR_Utils::save_history( $record );

		update_option(
			'mksbr_last_backup',
			array(
				'id'   => $record['id'],
				'time' => $record['finished'],
				'size' => $record['size'],
			),
			false
		);

		MKSBR_Utils::set_progress(
			array(
				'running' => false,
				'step'    => 'done',
				'percent' => 100,
				'message' => sprintf( 'Backup completed successfully (%s).', MKSBR_Utils::human_size( $record['size'] ) ),
			)
		);
		MKSBR_Utils::release_lock();
		MKSBR_Utils::clear_cancel();

		if ( is_dir( $tmp_dir ) ) {
			MKSBR_Utils::rrmdir( $tmp_dir );
		}

		$this->notify_success( $record, $trigger );

		// Retention runs only after a verified successful backup.
		$retention = new MKSBR_Retention( $this->settings, $this->local(), $this->gdrive() );
		$retention->apply();

		return $record;
	}

	/**
	 * The actual backup steps.
	 *
	 * @return array|WP_Error Updated record.
	 */
	private function execute( $backup_id, $base, $tmp_dir, array $record, $trigger ) {
		$zip_manager = new MKSBR_Zip_Manager();
		$db_engine   = new MKSBR_Database_Engine();
		$file_engine = new MKSBR_File_Engine();

		MKSBR_Utils::set_progress( array( 'step' => 'database', 'percent' => 5, 'message' => __( 'Exporting database...', 'mk-smart-backup-restore' ) ) );

		$sql_path = $tmp_dir . '/database.sql';
		$export   = $db_engine->export(
			$sql_path,
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'percent' => (int) ( 5 + 15 * $pct ), 'message' => $message ) );
				MKSBR_Utils::heartbeat_lock();
			}
		);
		if ( is_wp_error( $export ) ) {
			return $export;
		}

		if ( ! is_readable( $sql_path ) || 0 >= (int) @filesize( $sql_path ) ) {
			return new WP_Error( 'mksbr_db_empty', __( 'Database export produced an empty file; backup aborted.', 'mk-smart-backup-restore' ) );
		}

		MKSBR_Utils::set_progress( array( 'step' => 'files', 'percent' => 20, 'message' => __( 'Scanning website files...', 'mk-smart-backup-restore' ) ) );

		$files = $file_engine->collect_files(
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'message' => $message ) );
				MKSBR_Utils::heartbeat_lock();
			}
		);
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		MKSBR_Utils::set_progress( array( 'step' => 'zip', 'percent' => 25, 'message' => __( 'Creating backup archive...', 'mk-smart-backup-restore' ) ) );

		$zip_path = $tmp_dir . '/' . $base . '.zip';
		$manifest = array(
			'id'           => $backup_id,
			'base'         => $base,
			'created'      => gmdate( 'c', $record['created'] ),
			'wp_version'   => get_bloginfo( 'version' ),
			'php_version'  => PHP_VERSION,
			'site_url'     => home_url(),
			'db_tables'    => $export['tables'],
			'db_rows'      => $export['rows'],
			'db_size'      => $export['size'],
			'file_count'   => count( $files ),
			'plugin_version' => MKSBR_VERSION,
			'integrity'    => array(
				'database_file_bytes' => $export['size'],
				'files_listed'        => count( $files ),
			),
		);

		$archive = $zip_manager->build_archive(
			$zip_path,
			$sql_path,
			$files,
			$manifest,
			function ( $pct, $message ) {
				MKSBR_Utils::set_progress( array( 'percent' => (int) max( 25, min( 70, 25 + 45 * $pct ) ), 'message' => $message ) );
				MKSBR_Utils::heartbeat_lock();
			}
		);
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}

		// Verify before it is treated as a valid backup.
		MKSBR_Utils::set_progress( array( 'step' => 'verify', 'percent' => 70, 'message' => __( 'Verifying archive integrity...', 'mk-smart-backup-restore' ) ) );
		$verified = $zip_manager->verify_archive( $zip_path );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$record['file_count'] = $archive['file_count'];
		$record['size']       = $archive['size'];

		$stored_local = false;
		if ( $this->settings->get( 'local_enabled' ) ) {
			MKSBR_Utils::set_progress( array( 'step' => 'local', 'percent' => 75, 'message' => __( 'Saving to local storage...', 'mk-smart-backup-restore' ) ) );
			$final_path = $this->local()->store_archive( $zip_path, $base . '.zip' );
			if ( is_wp_error( $final_path ) || ! $final_path ) {
				return new WP_Error( 'mksbr_local', __( 'Could not save the backup to local storage.', 'mk-smart-backup-restore' ) );
			}
			$stored_local = true;
			$record['local_file'] = $base . '.zip';
			$record['locations'][] = 'local';
			$record['size'] = (int) @filesize( $final_path );
		}

		$uploaded_drive = false;
		if ( $this->settings->gdrive_ready() ) {
			MKSBR_Utils::set_progress( array( 'step' => 'gdrive', 'percent' => 80, 'message' => __( 'Uploading to Google Drive...', 'mk-smart-backup-restore' ) ) );
			$file_id = $this->gdrive()->upload_file(
				$zip_path,
				$base . '.zip',
				array( 'backup_id' => $backup_id ),
				function ( $pct, $message ) {
					MKSBR_Utils::set_progress( array( 'percent' => (int) max( 80, min( 97, 80 + 17 * $pct ) ), 'message' => $message ) );
					MKSBR_Utils::heartbeat_lock();
				}
			);
			if ( is_wp_error( $file_id ) ) {
				MKSBR_Utils::notify( 'error', sprintf( 'Google Drive upload failed: %s', $file_id->get_error_message() ) );
				$record['message'] = sprintf( 'Backup saved locally but Google Drive upload failed: %s', $file_id->get_error_message() );
			} else {
				$uploaded_drive = true;
				$record['gdrive_file_id'] = $file_id;
				$record['locations'][] = 'gdrive';
				MKSBR_Utils::notify( 'success', sprintf( 'Google Drive upload completed: %s (%s).', $base . '.zip', MKSBR_Utils::human_size( $record['size'] ) ) );
			}
		}

		if ( ! $stored_local && ! $uploaded_drive ) {
			return new WP_Error( 'mksbr_no_destination', __( 'No storage destination succeeded. Enable Local Storage or connect Google Drive.', 'mk-smart-backup-restore' ) );
		}

		return $record;
	}

	/**
	 * Delete a backup from every location where it exists.
	 *
	 * @param string $backup_id Backup ID.
	 * @return true|WP_Error
	 */
	public function delete_backup( $backup_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mksbr_forbidden', __( 'You are not allowed to delete backups.', 'mk-smart-backup-restore' ) );
		}

		$record = MKSBR_Utils::get_record( $backup_id );
		if ( ! $record ) {
			return new WP_Error( 'mksbr_not_found', __( 'Backup not found.', 'mk-smart-backup-restore' ) );
		}

		$errors = array();

		if ( ! empty( $record['local_file'] ) ) {
			$path = MKSBR_Local_Storage::get_directory() . '/' . $record['local_file'];
			$this->local()->delete_archive( $path );
		}

		if ( ! empty( $record['gdrive_file_id'] ) && $this->settings->gdrive_ready() ) {
			$result = $this->gdrive()->delete_file( $record['gdrive_file_id'] );
			if ( is_wp_error( $result ) ) {
				$errors[] = $result->get_error_message();
			}
		}

		MKSBR_Utils::delete_history( $backup_id );

		if ( ! empty( $errors ) ) {
			return new WP_Error( 'mksbr_delete', implode( ' ', $errors ) );
		}
		return true;
	}

	/**
	 * Remove leftover temp working directories from interrupted runs.
	 * Restore downloads are kept (they may be in use); everything else goes.
	 */
	private function clean_stale_tmp() {
		$fs  = MKSBR_Utils::fs();
		$tmp = MKSBR_Utils::tmp_dir();
		if ( ! $fs || ! $fs->is_dir( $tmp ) ) {
			return;
		}

		foreach ( (array) $fs->dirlist( $tmp, false ) as $entry ) {
			if ( 'd' !== $entry['type'] || 0 === strpos( (string) $entry['name'], 'restore-' ) ) {
				continue;
			}
			MKSBR_Utils::rrmdir( wp_normalize_path( $tmp . '/' . $entry['name'] ) );
		}
	}

	private function notify_success( array $record, $trigger ) {
		if ( $this->settings->get( 'notify_success' ) ) {
			$this->email(
				sprintf( '[%s] Backup completed successfully', get_bloginfo( 'name' ) ),
				sprintf(
					"A backup of your website completed successfully.\n\nBackup ID: %s\nDate: %s\nSize: %s\nLocations: %s\nTrigger: %s\n",
					$record['id'],
					MKSBR_Utils::format_datetime( $record['finished'] ),
					MKSBR_Utils::human_size( $record['size'] ),
					implode( ', ', $record['locations'] ),
					$trigger
				)
			);
		}
		MKSBR_Utils::notify( 'success', sprintf( 'Backup completed successfully (%s, %s).', $record['id'], MKSBR_Utils::human_size( $record['size'] ) ) );
	}

	private function notify_failure( $message, $trigger ) {
		if ( $this->settings->get( 'notify_failure' ) ) {
			$this->email(
				sprintf( '[%s] Backup FAILED', get_bloginfo( 'name' ) ),
				sprintf( "A backup of your website failed.\n\nTrigger: %s\nError: %s\n\nExisting backups were kept.", $trigger, $message )
			);
		}
	}

	private function email( $subject, $body ) {
		$to = $this->settings->get( 'notify_email' );
		if ( $to && is_email( $to ) ) {
			wp_mail( $to, $subject, $body );
		}
	}
}
