<?php
/**
 * Backup scheduler: WP-Cron based daily scheduling with locking and drift recovery.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Scheduler {

	const HOOK_DAILY = 'mksbr_daily_backup';
	const HOOK_TICK  = 'mksbr_maintenance_tick';

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	/**
	 * @var MKSBR_Backup_Manager
	 */
	private $manager;

	public function __construct( MKSBR_Settings $settings, MKSBR_Backup_Manager $manager ) {
		$this->settings = $settings;
		$this->manager  = $manager;

		add_action( self::HOOK_DAILY, array( $this, 'run_daily_backup' ) );
		add_action( self::HOOK_TICK, array( $this, 'maintenance_tick' ) );
		add_action( 'init', array( $this, 'maybe_reschedule' ) );
	}

	/**
	 * (Re)schedule the daily event at the configured site-local time.
	 */
	public function schedule() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );

		if ( ! $this->settings->get( 'auto_enabled' ) ) {
			return false;
		}

		$next = MKSBR_Utils::next_occurrence_utc( $this->settings->get( 'backup_time' ) );
		wp_schedule_event( $next, 'daily', self::HOOK_DAILY );
		return $next;
	}

	/**
	 * Keep the schedule correct after settings changes or plugin updates.
	 */
	public function maybe_reschedule() {
		if ( ! $this->settings->get( 'auto_enabled' ) ) {
			if ( wp_next_scheduled( self::HOOK_DAILY ) ) {
				wp_clear_scheduled_hook( self::HOOK_DAILY );
			}
			return;
		}

		$scheduled = wp_next_scheduled( self::HOOK_DAILY );
		$expected  = MKSBR_Utils::next_occurrence_utc( $this->settings->get( 'backup_time' ) );

		// Reschedule when the event is missing, missed, or drifted from the configured time.
		if ( ! $scheduled ) {
			$this->schedule();
			return;
		}

		$scheduled_local = MKSBR_Utils::to_site_time( $scheduled );
		$expected_local  = MKSBR_Utils::to_site_time( $expected );
		if ( $scheduled_local->format( 'H:i' ) !== $expected_local->format( 'H:i' ) ) {
			$this->schedule();
		}
	}

	/**
	 * The daily cron callback.
	 */
	public function run_daily_backup() {
		if ( ! $this->settings->get( 'auto_enabled' ) ) {
			return;
		}
		$this->manager->run_backup( 'cron' );

		// Schedule the next occurrence relative to the configured time.
		$this->schedule();
	}

	/**
	 * Hourly maintenance: recover a missed schedule and clean orphan temp files.
	 */
	public function maintenance_tick() {
		$this->maybe_reschedule();

		// If automatic backups are on but the schedule drifted (server sleep, disabled cron),
		// and the last backup is older than 26 hours, run it now.
		if ( $this->settings->get( 'auto_enabled' ) && ! MKSBR_Utils::is_locked() ) {
			$last    = get_option( 'mksbr_last_backup', array() );
			$last_id = isset( $last['id'] ) ? $last['id'] : '';
			$record  = $last_id ? MKSBR_Utils::get_record( $last_id ) : null;
			$last_success = $record ? (int) $record['created'] : 0;

			if ( $last_success && ( time() - $last_success ) > 26 * HOUR_IN_SECONDS && ! wp_next_scheduled( self::HOOK_DAILY ) ) {
				$this->schedule();
			}
		}

		$this->clean_tmp();
	}

	/**
	 * Remove temporary working directories older than 24 hours.
	 */
	private function clean_tmp() {
		$fs  = MKSBR_Utils::fs();
		$tmp = MKSBR_Utils::tmp_dir();
		if ( ! $fs || ! $fs->is_dir( $tmp ) ) {
			return;
		}

		$entries = (array) $fs->dirlist( $tmp, false );
		foreach ( $entries as $entry ) {
			if ( 'd' !== $entry['type'] ) {
				continue;
			}
			$path  = wp_normalize_path( $tmp . '/' . $entry['name'] );
			$age   = time() - (int) $entry['lastmodunix'];
			$named_restore = 0 === strpos( $entry['name'], 'restore-' );
			if ( $age > DAY_IN_SECONDS && ! $named_restore ) {
				MKSBR_Utils::rrmdir( $path );
			}
		}
	}

	/**
	 * Next scheduled backup timestamp in UTC (0 when disabled).
	 *
	 * @return int
	 */
	public function next_backup_timestamp() {
		if ( ! $this->settings->get( 'auto_enabled' ) ) {
			return 0;
		}
		return (int) wp_next_scheduled( self::HOOK_DAILY );
	}
}
