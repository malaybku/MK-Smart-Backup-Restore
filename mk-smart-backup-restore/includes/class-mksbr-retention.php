<?php
/**
 * Automatic retention manager: keeps only the newest N successful backup sets.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Retention {

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	/**
	 * @var MKSBR_Local_Storage
	 */
	private $local;

	/**
	 * @var MKSBR_GDrive
	 */
	private $gdrive;

	public function __construct( MKSBR_Settings $settings, MKSBR_Local_Storage $local, MKSBR_GDrive $gdrive ) {
		$this->settings = $settings;
		$this->local    = $local;
		$this->gdrive   = $gdrive;
	}

	/**
	 * Apply retention on completed, successful backups only.
	 * Never runs while a backup is in progress, and never touches a failed run.
	 *
	 * @return array{removed_local:string[],removed_drive:int}|WP_Error
	 */
	public function apply() {
		if ( MKSBR_Utils::is_locked() ) {
			return new WP_Error( 'mksbr_retention', __( 'Skipped retention cleanup: a backup is still running.', 'mk-smart-backup-restore' ) );
		}

		$keep = $this->settings->retention();
		$successful = $this->successful_backups();

		$removed_local  = array();
		$removed_drive  = 0;
		$expired        = array_slice( $successful, $keep );

		foreach ( $expired as $record ) {
			if ( ! empty( $record['local_file'] ) ) {
				$path = MKSBR_Local_Storage::get_directory() . '/' . $record['local_file'];
				if ( $this->local->delete_archive( $path ) ) {
					$removed_local[] = $record['local_file'];
				}
			}

			if ( ! empty( $record['gdrive_file_id'] ) && $this->settings->gdrive_ready() ) {
				$result = $this->gdrive->delete_file( $record['gdrive_file_id'] );
				if ( ! is_wp_error( $result ) ) {
					$removed_drive++;
				}
			}

			MKSBR_Utils::delete_history( $record['id'] );
		}

		if ( ! empty( $removed_local ) || $removed_drive > 0 ) {
			MKSBR_Utils::notify(
				'info',
				sprintf( 'Old backups cleaned automatically: %1$d local, %2$d Google Drive. Keeping the latest %3$d backups.', count( $removed_local ), $removed_drive, $keep )
			);
		}

		return array(
			'removed_local' => $removed_local,
			'removed_drive' => $removed_drive,
		);
	}

	/**
	 * Successful backups, newest first.
	 *
	 * @return array[]
	 */
	private function successful_backups() {
		return array_values(
			array_filter(
				MKSBR_Utils::get_history(),
				static function ( $record ) {
					return 'success' === ( $record['status'] ?? '' );
				}
			)
		);
	}
}
