<?php
/**
 * Uninstall routine: removes plugin data. Backup archive files are kept on the
 * server unless the site owner deletes them first (safety first).
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$mksbr_options = array(
	'mksbr_settings',
	'mksbr_history',
	'mksbr_progress',
	'mksbr_lock',
	'mksbr_events',
	'mksbr_last_backup',
	'mksbr_last_recovery',
	'mksbr_gdrive_tokens',
	'mksbr_gdrive_client_id',
	'mksbr_gdrive_client_secret',
	'mksbr_gdrive_folder_id',
);

foreach ( $mksbr_options as $mksbr_option ) {
	delete_option( $mksbr_option );
}

delete_transient( 'mksbr_gdrive_state' );

wp_clear_scheduled_hook( 'mksbr_daily_backup' );
wp_clear_scheduled_hook( 'mksbr_maintenance_tick' );
