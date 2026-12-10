<?php
/**
 * ZIP archive manager: builds and verifies site archives without loading them into memory.
 *
 * Supports three drivers, used in this order:
 *  1. ZipArchive (PHP zip extension) — preferred.
 *  2. zip/unzip command-line binaries via proc_open.
 *  3. PclZip, bundled with WordPress.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Zip_Manager {

	/**
	 * Files that must never be written into the site root by a restore.
	 *
	 * @var string[]
	 */
	private $protected_entries = array( 'database.sql', 'backup-manifest.json' );

	/**
	 * Resolve the best available ZIP driver.
	 *
	 * @return string|false 'ziparchive'|'cli'|'pclzip'|false.
	 */
	public function available_driver() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		if ( class_exists( 'ZipArchive' ) ) {
			$cached = 'ziparchive';
		} elseif ( $this->cli_available( 'zip', '/\bZip\s+\d/i' ) && $this->cli_available( 'unzip', '/\bUnZip\s+\d/i' ) ) {
			$cached = 'cli';
		} elseif ( $this->pclzip_available() ) {
			$cached = 'pclzip';
		} else {
			$cached = false;
		}

		return $cached;
	}

	/**
	 * Whether the PclZip library bundled with WordPress is usable.
	 *
	 * @return bool
	 */
	private function pclzip_available() {
		return file_exists( ABSPATH . 'wp-admin/includes/class-pclzip.php' );
	}

	/**
	 * Whether a command-line binary exists and actually runs.
	 *
	 * The output must match a version banner (e.g. "Zip 3.0", "UnZip 6.00").
	 * A naive "contains the word zip" check is not enough: on Windows the
	 * error text "'zip' is not recognized..." would match.
	 *
	 * @param string $bin    Binary name (zip, unzip).
	 * @param string $banner Regex matching the tool's version banner.
	 * @return bool
	 */
	private function cli_available( $bin, $banner ) {
		static $cache = array();
		$key = $bin . '|' . $banner;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		$cache[ $key ] = false;

		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( in_array( 'proc_open', $disabled, true ) || in_array( 'proc_get_status', $disabled, true ) ) {
			return false;
		}

		$pipes = array();
		$proc  = @proc_open(
			escapeshellarg( $bin ) . ' -v 2>&1',
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		if ( is_resource( $proc ) ) {
			$out = stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $proc );
			$cache[ $key ] = (bool) preg_match( $banner, (string) $out );
		}

		return $cache[ $key ];
	}

	/**
	 * Error explaining what the site owner needs to install.
	 *
	 * @return WP_Error
	 */
	private function no_driver_error() {
		return new WP_Error(
			'mksbr_zip',
			__( 'No ZIP engine is available. Enable the PHP "zip" extension (ZipArchive), or make sure the zip/unzip command-line tools are installed, then try again.', 'mk-smart-backup-restore' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Build
	 * ------------------------------------------------------------------- */

	/**
	 * Build the complete backup archive: site files + database.sql + backup-manifest.json.
	 *
	 * @param string   $zip_path Absolute target zip path.
	 * @param string   $sql_path Absolute database dump path.
	 * @param array    $files    File list from MKSBR_File_Engine.
	 * @param array    $manifest Manifest data.
	 * @param callable $progress Progress callback (float 0..1, string message).
	 * @return array{path:string,size:int,file_count:int}|WP_Error
	 */
	public function build_archive( $zip_path, $sql_path, array $files, array $manifest, $progress = null ) {
		switch ( $this->available_driver() ) {
			case 'ziparchive':
				return $this->build_ziparchive( $zip_path, $sql_path, $files, $manifest, $progress );
			case 'cli':
				return $this->build_cli( $zip_path, $sql_path, $files, $manifest, $progress );
			case 'pclzip':
				return $this->build_pclzip( $zip_path, $sql_path, $files, $manifest, $progress );
			default:
				return $this->no_driver_error();
		}
	}

	private function build_ziparchive( $zip_path, $sql_path, array $files, array $manifest, $progress ) {
		if ( file_exists( $zip_path ) ) {
			@unlink( $zip_path );
		}

		$zip = new ZipArchive();
		$res = $zip->open( $zip_path, ZipArchive::CREATE );
		if ( true !== $res ) {
			return new WP_Error( 'mksbr_zip', sprintf( 'Could not create the backup archive (ZipArchive error %s).', $res ) );
		}
		$zip->setArchiveComment( 'MK Smart Backup & Restore ' . MKSBR_VERSION );

		$total = count( $files );
		$done  = 0;
		foreach ( $files as $file ) {
			if ( 0 === $done % 2000 && MKSBR_Utils::is_cancel_requested() ) {
				$zip->close();
				@unlink( $zip_path );
				return new WP_Error( 'mksbr_cancelled', __( 'Backup cancelled by user.', 'mk-smart-backup-restore' ) );
			}
			if ( ! $zip->addFile( $file['path'], $file['rel'] ) ) {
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
		$zip->addFromString( 'backup-manifest.json', (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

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
	 * Build using the zip command-line binary with a file list on stdin.
	 */
	private function build_cli( $zip_path, $sql_path, array $files, array $manifest, $progress ) {
		if ( file_exists( $zip_path ) ) {
			@unlink( $zip_path );
		}
		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.1, __( 'Archiving files with the zip command...', 'mk-smart-backup-restore' ) );
		}

		$list_file = tempnam( sys_get_temp_dir(), 'mksbr-list-' );
		if ( ! $list_file ) {
			return new WP_Error( 'mksbr_zip', __( 'Could not create a temporary file list for archiving.', 'mk-smart-backup-restore' ) );
		}

		$handle = fopen( $list_file, 'wb' );
		if ( ! $handle ) {
			@unlink( $list_file );
			return new WP_Error( 'mksbr_zip', __( 'Could not write the temporary file list for archiving.', 'mk-smart-backup-restore' ) );
		}
		foreach ( $files as $file ) {
			fwrite( $handle, $file['rel'] . "\n" );
		}
		fclose( $handle );

		$cmd = sprintf(
			'cd %s && %s -q -X %s -@ < %s 2>&1',
			escapeshellarg( untrailingslashit( ABSPATH ) ),
			escapeshellarg( 'zip' ),
			escapeshellarg( $zip_path ),
			escapeshellarg( $list_file )
		);

		$output = $this->run_command( $cmd, $code );

		@unlink( $list_file );

		if ( 0 !== $code ) {
			@unlink( $zip_path );
			return new WP_Error( 'mksbr_zip', sprintf( 'The zip command failed (exit %1$d): %2$s', $code, $this->first_line( $output ) ) );
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.85, __( 'Adding database dump to archive...', 'mk-smart-backup-restore' ) );
		}

		$cmd = sprintf(
			'%s -q -j %s %s 2>&1',
			escapeshellarg( 'zip' ),
			escapeshellarg( $zip_path ),
			escapeshellarg( $sql_path )
		);
		$output = $this->run_command( $cmd, $code );
		if ( 0 !== $code || ! is_readable( $sql_path ) ) {
			@unlink( $zip_path );
			return new WP_Error( 'mksbr_zip', __( 'Could not add the database dump to the archive.', 'mk-smart-backup-restore' ) );
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.9, __( 'Writing backup manifest...', 'mk-smart-backup-restore' ) );
		}

		$manifest_file = tempnam( dirname( $zip_path ), 'backup-manifest-' );
		if ( ! $manifest_file ) {
			@unlink( $zip_path );
			return new WP_Error( 'mksbr_zip', __( 'Could not write the backup manifest.', 'mk-smart-backup-restore' ) );
		}
		// The basename inside the archive must be exactly backup-manifest.json.
		$named = dirname( $manifest_file ) . '/backup-manifest.json';
		@unlink( $named );
		if ( ! @rename( $manifest_file, $named ) || false === file_put_contents( $named, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ) {
			@unlink( $zip_path );
			return new WP_Error( 'mksbr_zip', __( 'Could not write the backup manifest.', 'mk-smart-backup-restore' ) );
		}

		$cmd = sprintf(
			'%s -q -j %s %s 2>&1',
			escapeshellarg( 'zip' ),
			escapeshellarg( $zip_path ),
			escapeshellarg( $named )
		);
		$this->run_command( $cmd, $code );
		@unlink( $named );

		if ( 0 !== $code ) {
			@unlink( $zip_path );
			return new WP_Error( 'mksbr_zip', __( 'Could not add the backup manifest to the archive.', 'mk-smart-backup-restore' ) );
		}

		clearstatcache();
		return array(
			'path'       => $zip_path,
			'size'       => (int) @filesize( $zip_path ),
			'file_count' => count( $files ),
		);
	}

	/**
	 * Build using PclZip (bundled with WordPress).
	 */
	private function build_pclzip( $zip_path, $sql_path, array $files, array $manifest, $progress ) {
		if ( file_exists( $zip_path ) ) {
			@unlink( $zip_path );
		}
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.1, __( 'Archiving files (PclZip engine)...', 'mk-smart-backup-restore' ) );
		}

		// Normalize separators (Windows paths mix \ and /) so PclZip's
		// remove-path stripping and stored entry names are consistent.
		$zip       = new PclZip( wp_normalize_path( $zip_path ) );
		$site_root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$paths     = array();
		foreach ( $files as $file ) {
			$paths[] = wp_normalize_path( $file['path'] );
		}

		$result = $zip->create( $paths, PCLZIP_OPT_REMOVE_PATH, $site_root );
		if ( 0 === $result ) {
			return new WP_Error( 'mksbr_zip', sprintf( 'PclZip archiving failed: %s', $zip->errorInfo( true ) ) );
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.85, __( 'Adding database dump to archive...', 'mk-smart-backup-restore' ) );
		}
		$result = $zip->add( $sql_path, PCLZIP_OPT_REMOVE_ALL_PATH );
		if ( 0 === $result ) {
			return new WP_Error( 'mksbr_zip', __( 'Could not add the database dump to the archive.', 'mk-smart-backup-restore' ) );
		}

		$manifest_file = tempnam( dirname( $zip_path ), 'backup-manifest-' );
		$named         = dirname( $manifest_file ) . '/backup-manifest.json';
		@unlink( $named );
		if ( ! @rename( $manifest_file, $named ) || false === file_put_contents( $named, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ) {
			return new WP_Error( 'mksbr_zip', __( 'Could not write the backup manifest.', 'mk-smart-backup-restore' ) );
		}
		$result = $zip->add( $named, PCLZIP_OPT_REMOVE_ALL_PATH );
		@unlink( $named );
		if ( 0 === $result ) {
			return new WP_Error( 'mksbr_zip', __( 'Could not add the backup manifest to the archive.', 'mk-smart-backup-restore' ) );
		}

		clearstatcache();
		return array(
			'path'       => $zip_path,
			'size'       => (int) @filesize( $zip_path ),
			'file_count' => count( $files ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Verify
	 * ------------------------------------------------------------------- */

	/**
	 * Verify archive integrity: opens cleanly, contains manifest and database dump,
	 * and manifest matches expectations.
	 *
	 * @param string    $zip_path   Archive path.
	 * @param bool|null $require_db Whether database.sql must exist.
	 * @return array{manifest:array,file_count:int}|WP_Error
	 */
	public function verify_archive( $zip_path, $require_db = true ) {
		if ( ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}

		switch ( $this->available_driver() ) {
			case 'ziparchive':
				return $this->verify_ziparchive( $zip_path, $require_db );
			case 'cli':
				return $this->verify_cli( $zip_path, $require_db );
			case 'pclzip':
				return $this->verify_pclzip( $zip_path, $require_db );
			default:
				return $this->no_driver_error();
		}
	}

	private function verify_ziparchive( $zip_path, $require_db ) {
		$zip = new ZipArchive();
		$res = $zip->open( $zip_path, ZipArchive::CHECKCONS );
		if ( true !== $res ) {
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
		return array( 'manifest' => $manifest, 'file_count' => $count );
	}

	private function verify_cli( $zip_path, $require_db ) {
		$esc = escapeshellarg( $zip_path );

		$this->run_command( 'unzip -t ' . $esc . ' 2>&1', $code );
		if ( 0 !== $code ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive is corrupt or unreadable (unzip integrity test failed).', 'mk-smart-backup-restore' ) );
		}

		$manifest_json = $this->run_command( 'unzip -p ' . $esc . ' backup-manifest.json 2>&1', $code );
		if ( 0 !== $code || '' === trim( (string) $manifest_json ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing backup-manifest.json; it may not be an MK Smart backup.', 'mk-smart-backup-restore' ) );
		}

		$manifest = json_decode( (string) $manifest_json, true );
		if ( ! is_array( $manifest ) || empty( $manifest['id'] ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive manifest is invalid.', 'mk-smart-backup-restore' ) );
		}

		$listing = $this->run_command( 'unzip -l ' . $esc . ' 2>&1', $code );
		if ( 0 !== $code ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive could not be listed.', 'mk-smart-backup-restore' ) );
		}

		$entries = $this->parse_unzip_list( $listing );
		if ( $require_db && ! isset( $entries['database.sql'] ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing database.sql.', 'mk-smart-backup-restore' ) );
		}

		return array( 'manifest' => $manifest, 'file_count' => count( $entries ) );
	}

	private function verify_pclzip( $zip_path, $require_db ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		$zip  = new PclZip( wp_normalize_path( $zip_path ) );
		$list = $zip->listContent();
		if ( 0 === $list || ! is_array( $list ) ) {
			return new WP_Error( 'mksbr_verify', sprintf( 'Archive is corrupt or unreadable: %s', $zip->errorInfo( true ) ) );
		}

		$tmp_dir = MKSBR_Utils::tmp_dir() . '/verify-' . wp_generate_password( 8, false, false );
		wp_mkdir_p( $tmp_dir );

		$extracted = $zip->extract(
			PCLZIP_OPT_PATH,
			$tmp_dir,
			PCLZIP_OPT_BY_NAME,
			array( 'backup-manifest.json' )
		);
		if ( 0 === $extracted || ! is_readable( $tmp_dir . '/backup-manifest.json' ) ) {
			MKSBR_Utils::rrmdir( $tmp_dir );
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing backup-manifest.json; it may not be an MK Smart backup.', 'mk-smart-backup-restore' ) );
		}

		$manifest = json_decode( (string) file_get_contents( $tmp_dir . '/backup-manifest.json' ), true );
		MKSBR_Utils::rrmdir( $tmp_dir );
		if ( ! is_array( $manifest ) || empty( $manifest['id'] ) ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive manifest is invalid.', 'mk-smart-backup-restore' ) );
		}

		$count  = 0;
		$has_db = false;
		foreach ( $list as $entry ) {
			if ( ! empty( $entry['folder'] ) ) {
				continue;
			}
			$count++;
			if ( 'database.sql' === basename( $entry['filename'] ) && false === strpos( $entry['filename'], '/' ) ) {
				$has_db = true;
			}
		}

		if ( $require_db && ! $has_db ) {
			return new WP_Error( 'mksbr_verify', __( 'Archive is missing database.sql.', 'mk-smart-backup-restore' ) );
		}

		return array( 'manifest' => $manifest, 'file_count' => $count );
	}

	/* ---------------------------------------------------------------------
	 * Extract
	 * ------------------------------------------------------------------- */

	/**
	 * Extract site files from a verified archive into ABSPATH, skipping
	 * database.sql, the manifest, and anything inside the local backup dir.
	 *
	 * @param string   $zip_path Archive path.
	 * @param callable $progress Progress callback (float, string).
	 * @return array{files:int,skipped:int}|WP_Error
	 */
	public function extract_site_files( $zip_path, $progress = null ) {
		if ( ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}

		switch ( $this->available_driver() ) {
			case 'ziparchive':
				return $this->extract_ziparchive( $zip_path, $progress );
			case 'cli':
				return $this->extract_cli( $zip_path, $progress );
			case 'pclzip':
				return $this->extract_pclzip( $zip_path, $progress );
			default:
				return $this->no_driver_error();
		}
	}

	private function extract_ziparchive( $zip_path, $progress ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Could not open the backup archive.', 'mk-smart-backup-restore' ) );
		}

		$root       = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$backup_dir = wp_normalize_path( MKSBR_Local_Storage::get_directory() );
		$total      = $zip->numFiles;
		$restored   = 0;

		for ( $i = 0; $i < $total; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat ) {
				continue;
			}
			$name = $stat['name'];

			if ( preg_match( '#(^|/)\.\.(/|$)#', $name ) || '\\' === substr( $name, 0, 1 ) ) {
				continue;
			}
			if ( in_array( $name, $this->protected_entries, true ) || '.' === substr( $name, -1 ) ) {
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
		return array( 'files' => $restored, 'skipped' => 0 );
	}

	/**
	 * Validate a zip entry name for extraction into the site root.
	 *
	 * @param string $name Entry name.
	 * @return bool False when the entry must not be extracted.
	 */
	private function entry_is_unsafe( $name ) {
		if ( '' === $name || '/' === substr( $name, 0, 1 ) || '\\' === substr( $name, 0, 1 ) ) {
			return true;
		}
		if ( preg_match( '#(^|/)\.\.(/|$)#', $name ) ) {
			return true;
		}
		if ( preg_match( '#[a-zA-Z]:[\\\\/]#', $name ) ) {
			return true;
		}
		return false;
	}

	private function extract_cli( $zip_path, $progress ) {
		$esc     = escapeshellarg( $zip_path );
		$listing = $this->run_command( 'unzip -l ' . $esc . ' 2>&1', $code );
		if ( 0 !== $code ) {
			return new WP_Error( 'mksbr_restore', __( 'Could not open the backup archive.', 'mk-smart-backup-restore' ) );
		}

		$entries    = $this->parse_unzip_list( $listing );
		$backup_dir = wp_normalize_path( MKSBR_Local_Storage::get_directory() );
		$root       = wp_normalize_path( untrailingslashit( ABSPATH ) );

		foreach ( $entries as $name => $is_dir ) {
			if ( $this->entry_is_unsafe( $name ) ) {
				return new WP_Error( 'mksbr_restore', sprintf( 'Refusing to restore: unsafe entry "%s" found in the archive.', $name ) );
			}
			if ( 0 === strpos( wp_normalize_path( $root . '/' . $name ) . '/', $backup_dir . '/' ) ) {
				return new WP_Error( 'mksbr_restore', __( 'Refusing to restore: the archive contains backup storage files.', 'mk-smart-backup-restore' ) );
			}
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.2, sprintf( 'Restoring %s files (unzip engine)...', number_format_i18n( count( $entries ) ) ) );
		}

		$cmd = sprintf(
			'unzip -o %s -d %s -x %s %s 2>&1',
			$esc,
			escapeshellarg( untrailingslashit( ABSPATH ) ),
			escapeshellarg( 'database.sql' ),
			escapeshellarg( 'backup-manifest.json' )
		);
		$this->run_command( $cmd, $code );
		if ( 0 !== $code ) {
			return new WP_Error( 'mksbr_restore', sprintf( 'The unzip command failed (exit %d) while restoring files.', $code ) );
		}

		return array( 'files' => count( $entries ), 'skipped' => 0 );
	}

	private function extract_pclzip( $zip_path, $progress ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		$zip  = new PclZip( wp_normalize_path( $zip_path ) );
		$list = $zip->listContent();
		if ( 0 === $list || ! is_array( $list ) ) {
			return new WP_Error( 'mksbr_restore', sprintf( 'Could not open the backup archive: %s', $zip->errorInfo( true ) ) );
		}

		$backup_dir = wp_normalize_path( MKSBR_Local_Storage::get_directory() );
		$root       = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$names      = array();
		$count      = 0;

		foreach ( $list as $entry ) {
			$name = $entry['filename'];
			if ( $this->entry_is_unsafe( $name ) ) {
				return new WP_Error( 'mksbr_restore', sprintf( 'Refusing to restore: unsafe entry "%s" found in the archive.', $name ) );
			}
			if ( 0 === strpos( wp_normalize_path( $root . '/' . $name ) . '/', $backup_dir . '/' ) ) {
				return new WP_Error( 'mksbr_restore', __( 'Refusing to restore: the archive contains backup storage files.', 'mk-smart-backup-restore' ) );
			}
			if ( in_array( $name, $this->protected_entries, true ) ) {
				continue;
			}
			if ( empty( $entry['folder'] ) ) {
				$names[] = $name;
				$count++;
			}
		}

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 0.2, sprintf( 'Restoring %s files (PclZip engine)...', number_format_i18n( $count ) ) );
		}

		$result = $zip->extract(
			PCLZIP_OPT_PATH,
			wp_normalize_path( untrailingslashit( ABSPATH ) ),
			PCLZIP_OPT_BY_NAME,
			$names
		);
		if ( 0 === $result ) {
			return new WP_Error( 'mksbr_restore', sprintf( 'Failed extracting the archive: %s', $zip->errorInfo( true ) ) );
		}

		return array( 'files' => $count, 'skipped' => 0 );
	}

	/**
	 * Extract only the database.sql (and manifest) from an archive to a temp path.
	 *
	 * @param string $zip_path Archive path.
	 * @param string $target   Target file path.
	 * @return true|WP_Error
	 */
	public function extract_database( $zip_path, $target ) {
		if ( ! is_readable( $zip_path ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Backup archive not found or unreadable.', 'mk-smart-backup-restore' ) );
		}

		$dest = dirname( $target );

		switch ( $this->available_driver() ) {
			case 'ziparchive':
				$zip = new ZipArchive();
				if ( true !== $zip->open( $zip_path ) ) {
					return new WP_Error( 'mksbr_restore', __( 'Could not open the backup archive.', 'mk-smart-backup-restore' ) );
				}
				$ok = $zip->extractTo( $dest, array( 'database.sql' ) );
				$zip->close();
				break;

			case 'cli':
				$this->run_command(
					sprintf( 'unzip -o %s database.sql -d %s 2>&1', escapeshellarg( $zip_path ), escapeshellarg( $dest ) ),
					$code
				);
				$ok = 0 === $code;
				break;

			case 'pclzip':
				require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
				$zip  = new PclZip( wp_normalize_path( $zip_path ) );
				$rows = $zip->extract( PCLZIP_OPT_PATH, wp_normalize_path( $dest ), PCLZIP_OPT_BY_NAME, array( 'database.sql' ) );
				$ok   = 0 !== $rows && is_array( $rows );
				break;

			default:
				return $this->no_driver_error();
		}

		if ( ! $ok || ! is_readable( $dest . '/database.sql' ) ) {
			return new WP_Error( 'mksbr_restore', __( 'Archive does not contain a database dump.', 'mk-smart-backup-restore' ) );
		}
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Run a shell command, capturing stdout+stderr and the exit code.
	 *
	 * @param string $cmd  Command.
	 * @param int    $code Exit code (by reference).
	 * @return string Output.
	 */
	private function run_command( $cmd, &$code = 0 ) {
		$pipes = array();
		$proc  = @proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		if ( ! is_resource( $proc ) ) {
			$code = 127;
			return '';
		}

		$out = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = (int) proc_close( $proc );

		return (string) $out;
	}

	/**
	 * Parse `unzip -l` output into name => is_dir map.
	 *
	 * @param string $listing Raw output.
	 * @return array<string,bool>
	 */
	private function parse_unzip_list( $listing ) {
		$entries = array();
		foreach ( explode( "\n", (string) $listing ) as $line ) {
			if ( ! preg_match( '/^\s*\d+\s+\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(?::\d{2})?\s+(.+)$/', $line, $m )
				&& ! preg_match( '/^\s*\d+\s+\d{1,2}-\d{1,2}-\d{2,4}\s+\d{1,2}:\d{2}\s+(.+)$/', $line, $m ) ) {
				continue;
			}
			$name = rtrim( $m[1] );
			if ( '' === $name || 'Name' === $name || 0 === strpos( $name, '----' ) ) {
				continue;
			}
			$entries[ $name ] = '/' === substr( $name, -1 );
		}
		return $entries;
	}

	/**
	 * First non-empty line of a command output (for error messages).
	 *
	 * @param string $output Output.
	 * @return string
	 */
	private function first_line( $output ) {
		foreach ( explode( "\n", (string) $output ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				return $line;
			}
		}
		return '';
	}
}
