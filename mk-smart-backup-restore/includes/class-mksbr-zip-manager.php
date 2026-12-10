<?php
/**
 * ZIP archive manager: builds and verifies site archives without loading them into memory.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Zip_Manager {

	/**
	 * Build the complete backup archive: site files + database.sql + backup-manifest.json.
	 *
	 * @param string   $zip_path    Absolute target zip path.
	 * @param string   $sql_path    Absolute database dump path.
	 * @param array    $files       File list from MKSBR_File_Engine.
	 * @param array    $manifest    Manifest data (id, created, sizes...).
	 * @param callable $progress    Progress callback (float 0..1, string message).
	 * @return array{path:string,size:int,file_count:int}|WP_Error
	 */
	public function build_archive( $zip_path, $sql_path, array $files, array $manifest, $progress = null ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'mksbr_zip', __( 'PHP ZipArchive extension is required but not available on this server.', 'mk-smart-backup-restore' ) );
		}

		$total = count( $files );
		$zip   = new ZipArchive();
		// ZipArchive::OVERWRITE does not exist in all versions; delete the target first.
		if ( file_exists( $zip_path ) ) {
			@unlink( $zip_path );
		}

		$res = $zip->open( $zip_path, ZipArchive::CREATE );
		if ( true !== $res ) {
			return new WP_Error( 'mksbr_zip', sprintf( 'Could not create the backup archive (ZipArchive error %s).', $res ) );
		}

		$zip->setArchiveComment( 'MK Smart Backup & Restore ' . MKSBR_VERSION );

		$done = 0;
		foreach ( $files as $file ) {
			$local = $file['rel'];
			if ( 0 === $done % 2000 && MKSBR_Utils::is_cancel_requested() ) {
				$zip->close();
				@unlink( $zip_path );
				return new WP_Error( 'mksbr_cancelled', __( 'Backup cancelled by user.', 'mk-smart-backup-restore' ) );
			}
			if ( ! $zip->addFile( $file['path'], $local ) ) {
				$zip->close();
				return new WP_Error( 'mksbr_zip', sprintf( 'Failed adding "%s" to the archive.', $file['rel'] ) );
			}
			$done++;
			if ( 0 === $done % 500 ) {
				if ( is_callable( $progress ) ) {
					call_user_func( $progress, 0.05 + 0.75 * ( $done / max( 1, $total ) ), sprintf( 'Archiving files... %1$s / %2$s', number_format_i18n( $done ), number_format_i18n( $total ) ) );
				}
				MKSBR_Utils::heartbeat_lock();
			}
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.85, __( 'Adding database dump to archive...', 'mk-smart-backup-restore' ) );
		}

		if ( ! is_readable( $sql_path ) || ! $zip->addFile( $sql_path, 'database.sql' ) ) {
			$zip->close();
			return new WP_Error( 'mksbr_zip', __( 'Could not add the database dump to the archive.', 'mk-smart-backup-restore' ) );
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.9, __( 'Writing backup manifest...', 'mk-smart-backup-restore' ) );
		}

		$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$zip->addFromString( 'backup-manifest.json', (string) $manifest_json );

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.95, __( 'Finalizing archive (this can take a while)...', 'mk-smart-backup-restore' ) );
		}

		if ( ! $zip->close() ) {
			return new WP_Error( 'mksbr_zip', __( 'Could not finalize the backup archive. Check available disk space.', 'mk-smart-backup-restore' ) );
		}

		clearstatcache();
		return array(
			'path'       => $zip_path,
			'size'       => (int) @filesize( $zip_path ),
			'file_count' => $total,
		);
	}

	/**
	 * Verify archive integrity: opens cleanly, contains manifest and database dump,
	 * and manifest matches expectations.
	 *
	 * @param string    $zip_path      Archive path.
	 * @param bool|null $require_db    Whether database.sql must exist.
	 * @return array{manifest:array,file_count:int}|WP_Error
	 */
	public function verify_archive( $zip_path, $require_db = true ) {
		if ( ! class_exists( 'ZipArchive' ) || ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}

		$zip = new ZipArchive();
		$res = $zip->open( $zip_path, ZipArchive::CHECKCONS );
		if ( true !== $res ) {
			// Retry without the integrity flag for archives from other sources.
			$res = $zip->open( $zip_path );
		}
		if ( true !== $res ) {
			return new WP_Error( 'mksbr_verify', sprintf( 'Archive is corrupt or unreadable (ZipArchive error %s).', $res ) );
		}

		$count = $zip->numFiles;
		if ( $count < 2 ) {
			$zip->close();
			return new WP_Error( 'mksbr_verify', __( 'Archive does not contain enough entries to be a valid backup.', 'mk-smart-backup-restore' ) );
		}

		$manifest_json = $zip->getFromName( 'backup-manifest.json' );
		if ( false === $manifest_json ) {
			$zip->close();
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing backup-manifest.json; it may not be an MK Smart backup.', 'mk-smart-backup-restore' ) );
		}

		$manifest = json_decode( $manifest_json, true );
		if ( ! is_array( $manifest ) || empty( $manifest['id'] ) ) {
			$zip->close();
			return new WP_Error( 'mksbr_verify', __( 'Archive manifest is invalid.', 'mk-smart-backup-restore' ) );
		}

		if ( $require_db && false === $zip->getFromName( 'database.sql', 20 ) ) {
			$zip->close();
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing database.sql.', 'mk-smart-backup-restore' ) );
		}

		$zip->close();
		return array(
			'manifest'   => $manifest,
			'file_count' => $count,
		);
	}

	/**
	 * Extract site files from a verified archive into ABSPATH, skipping
	 * database.sql, the manifest, and anything inside the local backup dir.
	 *
	 * @param string   $zip_path Archive path.
	 * @param callable $progress Progress callback (float, string).
	 * @return array{files:int}|WP_Error
	 */
	public function extract_site_files( $zip_path, $progress = null ) {
		if ( ! class_exists( 'ZipArchive' ) || ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Could not open the backup archive.', 'mk-smart-backup-restore' ) );
		}

		$root        = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$backup_dir  = wp_normalize_path( MKSBR_Local_Storage::get_directory() );
		$total       = $zip->numFiles;
		$restored    = 0;
		$skipped     = 0;

		// Files that must never be overwritten by a restore.
		$protected = array( 'database.sql', 'backup-manifest.json' );

		for ( $i = 0; $i < $total; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat ) {
				continue;
			}
			$name = $stat['name'];

			// Never extract anything that escapes the site root.
			if ( preg_match( '#(^|/)\.\.(/|$)#', $name ) || '\\' === substr( $name, 0, 1 ) ) {
				continue;
			}

			if ( in_array( $name, $protected, true ) || '.' === substr( $name, -1 ) ) {
				continue;
			}

			$target = wp_normalize_path( $root . '/' . $name );
			if ( 0 === strpos( $target . '/', $backup_dir . '/' ) ) {
				continue;
			}

			$dir = dirname( $target );
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}

			if ( false === $zip->extractTo( $root, array( $name ) ) ) {
				$zip->close();
				return new WP_Error( 'mksbr_restore', sprintf( 'Failed extracting "%s" from the archive.', $name ) );
			}
			$restored++;

			if ( is_callable( $progress ) && 0 === $restored % 200 ) {
				call_user_func( $progress, min( 0.95, $restored / max( 1, $total ) ), sprintf( 'Restoring files... %1$s / %2$s', number_format_i18n( $restored ), number_format_i18n( $total ) ) );
			}
		}

		$zip->close();
		return array( 'files' => $restored, 'skipped' => $skipped );
	}

	/**
	 * Extract only the database.sql (and manifest) from an archive to a temp path.
	 *
	 * @param string $zip_path  Archive path.
	 * @param string $target    Target file path.
	 * @return true|WP_Error
	 */
	public function extract_database( $zip_path, $target ) {
		if ( ! class_exists( 'ZipArchive' ) || ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Could not open the backup archive.', 'mk-smart-backup-restore' ) );
		}
		$ok = $zip->extractTo( dirname( $target ), array( 'database.sql' ) );
		$zip->close();
		if ( ! $ok || ! is_readable( dirname( $target ) . '/database.sql' ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Archive does not contain a database dump.', 'mk-smart-backup-restore' ) );
		}
		return true;
	}
}
