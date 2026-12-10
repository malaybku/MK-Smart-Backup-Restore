<?php
/**
 * Website file backup engine: iterates the site tree excluding backup artifacts.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_File_Engine {

	/**
	 * Directories (relative to ABSPATH) always excluded from file backups.
	 *
	 * @var string[]
	 */
	private $excluded_dirs = array(
		'wp-content/cache',
		'wp-content/upgrade',
		'wp-content/upgrade-temp-backup',
		'wp-content/updraft',
		'node_modules',
		'.git',
	);

	/**
	 * Collect all file paths inside ABSPATH, excluding backup directories and temp noise.
	 *
	 * @param callable $progress Optional progress callback (float, string).
	 * @return array[]|WP_Error Each item: path (absolute), rel (relative to ABSPATH), size.
	 */
	public function collect_files( $progress = null ) {
		$root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		if ( ! is_dir( $root ) ) {
			return new WP_Error( 'mksbr_fs', __( 'WordPress root directory is not readable.', 'mk-smart-backup-restore' ) );
		}

		if ( ! class_exists( 'RecursiveIteratorIterator' ) ) {
			return new WP_Error( 'mksbr_fs', __( 'PHP SPL iterators are unavailable on this server.', 'mk-smart-backup-restore' ) );
		}

		$backup_dir = MKSBR_Local_Storage::get_directory();
		$tmp_dir    = MKSBR_Utils::tmp_dir();
		$content_dir = wp_normalize_path( WP_CONTENT_DIR );

		$dir_iter = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO );
		$iter     = new RecursiveIteratorIterator( $dir_iter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		$files    = array();
		$count    = 0;

		try {
			foreach ( $iter as $file ) {
				$path = wp_normalize_path( $file->getPathname() );

				if ( 0 === $count % 5000 && MKSBR_Utils::is_cancel_requested() ) {
					return new WP_Error( 'mksbr_cancelled', __( 'Backup cancelled by user.', 'mk-smart-backup-restore' ) );
				}

				if ( MKSBR_Utils::in_backup_dir( $path ) || MKSBR_Utils::in_tmp_dir( $path ) ) {
					continue;
				}
				if ( ! $file->isFile() ) {
					continue;
				}

				$rel = ltrim( substr( $path, strlen( $root ) ), '/' );
				if ( $this->is_excluded( $rel, $root, $backup_dir, $tmp_dir, $content_dir ) ) {
					continue;
				}

				$files[] = array(
					'path' => $path,
					'rel'  => $rel,
					'size' => $file->getSize(),
				);
				$count++;

				if ( is_callable( $progress ) && 0 === $count % 2000 ) {
					call_user_func( $progress, 0, sprintf( 'Scanned %s files...', number_format_i18n( $count ) ) );
				}
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'mksbr_fs', sprintf( 'File scan failed: %s', $e->getMessage() ) );
		}

		return $files;
	}

	/**
	 * Whether a relative path should be excluded.
	 *
	 * @param string $rel        Relative path.
	 * @param string $root       Site root.
	 * @param string $backup_dir Backups dir.
	 * @param string $tmp_dir    Temp dir.
	 * @param string $content_dir Content dir.
	 * @return bool
	 */
	private function is_excluded( $rel, $root, $backup_dir, $tmp_dir, $content_dir ) {
		if ( MKSBR_Utils::in_backup_dir( wp_normalize_path( $root . '/' . $rel ) ) || MKSBR_Utils::in_tmp_dir( wp_normalize_path( $root . '/' . $rel ) ) ) {
			return true;
		}

		foreach ( $this->excluded_dirs as $excluded ) {
			if ( 0 === strpos( $rel, $excluded . '/' ) ) {
				return true;
			}
		}

		if ( preg_match( '/\.mksbr-tmp(\.|$)|\.mksbr-part$/', $rel ) ) {
			return true;
		}

		if ( 0 === strpos( wp_normalize_path( $root . '/' . $rel ) . '/', wp_normalize_path( $backup_dir ) . '/' ) ) {
			return true;
		}
		if ( 0 === strpos( wp_normalize_path( $root . '/' . $rel ) . '/', wp_normalize_path( $tmp_dir ) . '/' ) ) {
			return true;
		}

		return false;
	}
}
