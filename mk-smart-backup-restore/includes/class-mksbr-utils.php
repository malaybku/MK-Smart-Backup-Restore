<?php
/**
 * Shared utilities.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Utils {

	const OPTION_HISTORY  = 'mksbr_history';
	const OPTION_PROGRESS = 'mksbr_progress';
	const OPTION_LOCK     = 'mksbr_lock';
	const OPTION_EVENTS   = 'mksbr_events';
	const OPTION_CANCEL   = 'mksbr_cancel';
	const TRANSIENT_NOTICES = 'mksbr_notices';

	/**
	 * Get the WP_Filesystem API, initializing credentials if needed.
	 *
	 * @return WP_Filesystem_Base|false
	 */
	public static function fs() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem || 'direct' !== $wp_filesystem->method ) {
			WP_Filesystem();
		}
		return $wp_filesystem;
	}

	/**
	 * Generate a unique backup ID.
	 *
	 * @return string
	 */
	public static function backup_id() {
		return 'mksbr-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false );
	}

	/**
	 * Build the archive base name for a backup: mk-backup-YYYY-MM-DD-HH-MM.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function archive_base( $timestamp = 0 ) {
		$timestamp = $timestamp ? $timestamp : time();
		$local     = self::to_site_time( $timestamp );
		return 'mk-backup-' . $local->format( 'Y-m-d-H-i' );
	}

	/**
	 * Convert a UTC timestamp to a DateTime in the site timezone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return DateTime
	 */
	public static function to_site_time( $timestamp ) {
		$dt = new DateTime( '@' . (int) $timestamp );
		$dt->setTimezone( wp_timezone() );
		return $dt;
	}

	/**
	 * Format a UTC timestamp for admin display in the site timezone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function format_datetime( $timestamp ) {
		if ( ! $timestamp ) {
			return __( 'Never', 'mk-smart-backup-restore' );
		}
		return self::to_site_time( $timestamp )->format( 'Y-m-d H:i:s T' );
	}

	/**
	 * Convert a "HH:MM" site-local time into the next UTC timestamp for cron scheduling.
	 *
	 * @param string $hm Time in site timezone, "HH:MM".
	 * @return int UTC timestamp.
	 */
	public static function next_occurrence_utc( $hm ) {
		$parts = explode( ':', $hm );
		$h     = isset( $parts[0] ) ? (int) $parts[0] : 2;
		$m     = isset( $parts[1] ) ? (int) $parts[1] : 0;
		$h     = min( 23, max( 0, $h ) );
		$m     = min( 59, max( 0, $m ) );

		$now = new DateTime( 'now', wp_timezone() );
		$run = new DateTime( 'now', wp_timezone() );
		$run->setTime( $h, $m, 0 );
		if ( $run <= $now ) {
			$run->modify( '+1 day' );
		}
		return $run->getTimestamp();
	}

	/**
	 * Human readable size.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	public static function human_size( $bytes ) {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		while ( $bytes >= 1024 && $i < count( $units ) - 1 ) {
			$bytes /= 1024;
			$i++;
		}
		return round( $bytes, 2 ) . ' ' . $units[ $i ];
	}

	/**
	 * Record an event shown in admin notices and the activity list.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 */
	public static function notify( $type, $message ) {
		$events   = get_option( self::OPTION_EVENTS, array() );
		$events[] = array(
			'type'      => sanitize_key( $type ),
			'message'   => sanitize_text_field( $message ),
			'timestamp' => time(),
		);
		if ( count( $events ) > 50 ) {
			$events = array_slice( $events, -50 );
		}
		update_option( self::OPTION_EVENTS, $events, false );
	}

	/**
	 * Get recent events, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array[]
	 */
	public static function get_events( $limit = 10 ) {
		$events = get_option( self::OPTION_EVENTS, array() );
		return array_slice( array_reverse( $events ), 0, $limit );
	}

	/**
	 * Append or replace a record in the backup history.
	 *
	 * @param array $record Backup record.
	 */
	public static function save_history( array $record ) {
		$history = get_option( self::OPTION_HISTORY, array() );
		$found   = false;
		foreach ( $history as $i => $item ) {
			if ( isset( $item['id'] ) && $item['id'] === $record['id'] ) {
				$history[ $i ] = array_merge( $item, $record );
				$found         = true;
				break;
			}
		}
		if ( ! $found ) {
			array_unshift( $history, $record );
		}
		usort(
			$history,
			static function ( $a, $b ) {
				return ( $b['created'] ?? 0 ) <=> ( $a['created'] ?? 0 );
			}
		);
		if ( count( $history ) > 60 ) {
			$history = array_slice( $history, 0, 60 );
		}
		update_option( self::OPTION_HISTORY, $history, false );
	}

	/**
	 * Remove a record from history.
	 *
	 * @param string $id Backup ID.
	 */
	public static function delete_history( $id ) {
		$history = array_values(
			array_filter(
				get_option( self::OPTION_HISTORY, array() ),
				static function ( $item ) use ( $id ) {
					return isset( $item['id'] ) && $item['id'] !== $id;
				}
			)
		);
		update_option( self::OPTION_HISTORY, $history, false );
	}

	/**
	 * Get the full backup history.
	 *
	 * @return array[]
	 */
	public static function get_history() {
		return get_option( self::OPTION_HISTORY, array() );
	}

	/**
	 * Find one history record.
	 *
	 * @param string $id Backup ID.
	 * @return array|null
	 */
	public static function get_record( $id ) {
		foreach ( self::get_history() as $item ) {
			if ( isset( $item['id'] ) && $item['id'] === $id ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Update the live progress/status option.
	 *
	 * @param array $data Partial data merged into the status.
	 */
	public static function set_progress( array $data ) {
		$current = get_option( self::OPTION_PROGRESS, array() );
		update_option( self::OPTION_PROGRESS, array_merge( $current, $data ), false );
	}

	/**
	 * Reset progress to an idle state.
	 */
	public static function reset_progress() {
		update_option(
			self::OPTION_PROGRESS,
			array(
				'running' => false,
				'step'    => '',
				'percent' => 0,
				'message' => '',
			),
			false
		);
	}

	/**
	 * Try to acquire the backup lock. Expired locks (> 90 minutes) are stolen.
	 *
	 * @param string $owner Identifier of the lock owner.
	 * @return bool True when acquired.
	 */
	public static function acquire_lock( $owner ) {
		$lock = get_option( self::OPTION_LOCK );
		if ( is_array( $lock ) ) {
			$age = time() - (int) ( $lock['time'] ?? 0 );
			if ( $age < 5400 ) {
				return false;
			}
			self::notify( 'warning', sprintf( 'A previous backup that started %s ago appeared stuck; its lock was released.', human_time_diff( (int) $lock['time'], time() ) ) );
		}
		update_option(
			self::OPTION_LOCK,
			array(
				'owner' => sanitize_key( $owner ),
				'time'  => time(),
			),
			false
		);
		return true;
	}

	/**
	 * Refresh the lock timestamp (heartbeat for long-running jobs).
	 */
	public static function heartbeat_lock() {
		$lock = get_option( self::OPTION_LOCK );
		if ( is_array( $lock ) ) {
			$lock['time'] = time();
			update_option( self::OPTION_LOCK, $lock, false );
		}
	}

	public static function release_lock() {
		delete_option( self::OPTION_LOCK );
	}

	/**
	 * Request the running backup/restore to stop at the next checkpoint.
	 */
	public static function request_cancel() {
		update_option( self::OPTION_CANCEL, array( 'time' => time() ), false );
	}

	public static function clear_cancel() {
		delete_option( self::OPTION_CANCEL );
	}

	public static function is_cancel_requested() {
		return (bool) get_option( self::OPTION_CANCEL, false );
	}

	public static function is_locked() {
		$lock = get_option( self::OPTION_LOCK );
		return is_array( $lock ) && ( time() - (int) ( $lock['time'] ?? 0 ) ) < 5400;
	}

	/**
	 * Whether a path is inside the local backups directory (excluded from archives).
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function in_backup_dir( $path ) {
		$dir = MKSBR_Local_Storage::get_directory();
		return $dir && 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( $dir ) );
	}

	/**
	 * Whether a path is the plugin's temporary working directory.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function in_tmp_dir( $path ) {
		$tmp = self::tmp_dir();
		return 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( $tmp ) );
	}

	/**
	 * Temporary working directory (inside the protected backups dir so it is never public).
	 *
	 * @return string
	 */
	public static function tmp_dir() {
		return MKSBR_Local_Storage::get_directory() . '/tmp';
	}

	/**
	 * Recursively delete a directory using the WP Filesystem API.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	public static function rrmdir( $dir ) {
		$fs = self::fs();
		if ( ! $fs || ! $dir ) {
			return false;
		}
		return $fs->rmdir( $dir, true );
	}
}
