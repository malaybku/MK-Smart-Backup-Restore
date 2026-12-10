<?php
/**
 * Local storage manager: protected directory, file writes, downloads, disk space.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Local_Storage {

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	public function __construct( MKSBR_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Absolute path of the protected backups directory.
	 *
	 * @return string
	 */
	public static function get_directory() {
		$uploads = wp_get_upload_dir();
		return wp_normalize_path( trailingslashit( $uploads['basedir'] ) . 'mksbr-backups' );
	}

	/**
	 * Create the directory and its protection files when missing.
	 *
	 * @return bool
	 */
	public function ensure_directory() {
		$fs   = MKSBR_Utils::fs();
		$dir  = self::get_directory();
		$tmp  = MKSBR_Utils::tmp_dir();

		if ( ! $fs ) {
			return false;
		}

		foreach ( array( $dir, $tmp ) as $path ) {
			if ( ! $fs->is_dir( $path ) ) {
				if ( ! wp_mkdir_p( $path ) ) {
					return false;
				}
			}
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! $fs->exists( $htaccess ) ) {
			$rules  = "# MK Smart Backup & Restore - deny all direct access\n";
			$rules .= "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n";
			$fs->put_contents( $htaccess, $rules, FS_CHMOD_FILE );
		}

		$nginx = $dir . '/nginx.conf';
		if ( ! $fs->exists( $nginx ) ) {
			$fs->put_contents( $nginx, "# MK Smart Backup & Restore\nlocation ^~ /wp-content/uploads/mksbr-backups/ { deny all; return 404; }\n", FS_CHMOD_FILE );
		}

		$web_config = $dir . '/web.config';
		if ( ! $fs->exists( $web_config ) ) {
			$xml = "<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"*\" verbs=\"*\" />\n\t\t\t\t<add accessType=\"Allow\" users=\"?\" verbs=\"\" allowed=\"false\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n";
			$fs->put_contents( $web_config, $xml, FS_CHMOD_FILE );
		}

		foreach ( array( $dir, $tmp ) as $path ) {
			$index = trailingslashit( $path ) . 'index.php';
			if ( ! $fs->exists( $index ) ) {
				$fs->put_contents( $index, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
			}
		}

		return true;
	}

	/**
	 * Whether the storage directory exists and is writable.
	 *
	 * @return bool
	 */
	public function is_ready() {
		$fs  = MKSBR_Utils::fs();
		$dir = self::get_directory();
		return $fs && $fs->is_dir( $dir ) && $fs->is_writable( $dir );
	}

	/**
	 * Free disk space of the storage volume, when readable.
	 *
	 * @return int|null Bytes or null when unknown.
	 */
	public function free_space() {
		$dir = self::get_directory();
		if ( function_exists( 'disk_free_space' ) && is_dir( $dir ) ) {
			$free = @disk_free_space( $dir );
			return false === $free ? null : (int) $free;
		}
		return null;
	}

	/**
	 * Total size of all local backup archives.
	 *
	 * @return int
	 */
	public function total_size() {
		$total = 0;
		foreach ( $this->list_archives() as $archive ) {
			$total += (int) $archive['size'];
		}
		return $total;
	}

	/**
	 * List all archive files stored locally.
	 *
	 * @return array[] Arrays with path, name, size, modified.
	 */
	public function list_archives() {
		$fs      = MKSBR_Utils::fs();
		$dir     = self::get_directory();
		$archives = array();

		if ( ! $fs || ! $fs->is_dir( $dir ) ) {
			return $archives;
		}

		$entries = (array) $fs->dirlist( $dir, false );
		foreach ( $entries as $entry ) {
			if ( 'f' !== $entry['type'] || ! preg_match( '/^mk-backup-[\d\-]+\.zip$/', $entry['name'] ) ) {
				continue;
			}
			$archives[] = array(
				'name'     => $entry['name'],
				'path'     => wp_normalize_path( $dir . '/' . $entry['name'] ),
				'size'     => (int) $entry['size'],
				'modified' => (int) $entry['lastmodunix'],
			);
		}

		usort(
			$archives,
			static function ( $a, $b ) {
				return strcmp( $b['name'], $a['name'] );
			}
		);
		return $archives;
	}

	/**
	 * Find the local archive for a given backup ID, based on history metadata.
	 *
	 * @param string $backup_id Backup ID.
	 * @return string|false Absolute path or false.
	 */
	public function find_archive( $backup_id ) {
		$record = MKSBR_Utils::get_record( $backup_id );
		if ( $record && ! empty( $record['local_file'] ) ) {
			$fs   = MKSBR_Utils::fs();
			$path = self::get_directory() . '/' . $record['local_file'];
			if ( $fs && $fs->exists( $path ) ) {
				return wp_normalize_path( $path );
			}
		}
		$archives = $this->list_archives();
		if ( $record && ! empty( $record['base'] ) ) {
			foreach ( $archives as $archive ) {
				if ( 0 === strpos( $archive['name'], $record['base'] ) ) {
					return $archive['path'];
				}
			}
		}
		return false;
	}

	/**
	 * Store an uploaded/copied archive in the backups directory.
	 *
	 * @param string $source        Absolute source path.
	 * @param string $filename      Target filename.
	 * @return string|false Final path or false.
	 */
	public function store_archive( $source, $filename ) {
		if ( ! $this->ensure_directory() ) {
			return false;
		}
		$filename = sanitize_file_name( $filename );
		$target   = self::get_directory() . '/' . $filename;
		if ( ! @copy( $source, $target ) ) {
			return false;
		}
		@chmod( $target, FS_CHMOD_FILE );
		return wp_normalize_path( $target );
	}

	/**
	 * Delete a local archive file.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public function delete_archive( $path ) {
		if ( ! MKSBR_Utils::in_backup_dir( $path ) ) {
			return false;
		}
		$fs = MKSBR_Utils::fs();
		return $fs && $fs->exists( $path ) ? $fs->delete( $path ) : true;
	}

	/**
	 * Stream a local archive to the browser as a download (admin only, nonce verified by caller).
	 *
	 * @param string $path Absolute archive path.
	 */
	public function stream_download( $path ) {
		$path = wp_normalize_path( $path );
		if ( ! MKSBR_Utils::in_backup_dir( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'Backup file not found or not readable.', 'mk-smart-backup-restore' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		if ( ob_get_level() ) {
			ob_end_clean();
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			wp_die( esc_html__( 'Could not read the backup file.', 'mk-smart-backup-restore' ), 500 );
		}

		while ( ! feof( $handle ) ) {
			echo fread( $handle, 1024 * 512 );
			if ( connection_aborted() ) {
				break;
			}
		}
		fclose( $handle );
		exit;
	}
}
