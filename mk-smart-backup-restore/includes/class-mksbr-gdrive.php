<?php
/**
 * Google Drive storage manager.
 *
 * Implements the Google Drive API v3 REST interface over the WordPress HTTP API
 * with OAuth 2.0 authorization-code flow, token refresh, resumable chunked
 * uploads, and safe retention cleanup scoped to our own backup files only.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_GDrive {

	const API_ROOT      = 'https://www.googleapis.com/drive/v3';
	const UPLOAD_ROOT   = 'https://www.googleapis.com/upload/drive/v3';
	const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
	const CHUNK_SIZE    = 5 * 1024 * 1024; // 5 MB, multiple of 256 KB as the API requires.

	/**
	 * @var MKSBR_Settings
	 */
	private $settings;

	public function __construct( MKSBR_Settings $settings ) {
		$this->settings = $settings;
	}

	/* ---------------------------------------------------------------------
	 * Connection / OAuth
	 * ------------------------------------------------------------------- */

	/**
	 * Build the Google OAuth consent URL for the Connect button.
	 *
	 * @return string|WP_Error
	 */
	public function connect_url() {
		if ( '' === $this->settings->client_id() || '' === $this->settings->client_secret() ) {
			return new WP_Error( 'mksbr_gdrive_creds', __( 'Google Drive API credentials (Client ID and Secret) are required before connecting.', 'mk-smart-backup-restore' ) );
		}

		$state = wp_generate_password( 24, false, false );
		set_transient( 'mksbr_gdrive_state', $state, 15 * MINUTE_IN_SECONDS );

		$args = array(
			'client_id'     => $this->settings->client_id(),
			'redirect_uri'  => $this->redirect_uri(),
			'response_type' => 'code',
			'scope'         => 'https://www.googleapis.com/auth/drive.file',
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state,
			'include_granted_scopes' => 'false',
		);

		return add_query_arg( array_map( 'rawurlencode', $args ), self::AUTH_ENDPOINT );
	}

	/**
	 * OAuth redirect URI registered in the Google Cloud Console.
	 *
	 * @return string
	 */
	public function redirect_uri() {
		return admin_url( 'admin-ajax.php?action=mksbr_gdrive_callback' );
	}

	/**
	 * Handle the OAuth callback (runs on the mksbr_gdrive_callback AJAX request).
	 */
	public function handle_callback() {
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';

		$saved_state = get_transient( 'mksbr_gdrive_state' );
		delete_transient( 'mksbr_gdrive_state' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to connect Google Drive.', 'mk-smart-backup-restore' ), 403 );
		}

		$redirect = admin_url( 'admin.php?page=mksbr-settings' );

		if ( $error || ! $code || ! $state || ! hash_equals( (string) $saved_state, $state ) ) {
			MKSBR_Utils::notify( 'error', __( 'Google Drive connection failed: invalid or expired authorization response.', 'mk-smart-backup-restore' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$tokens = $this->exchange_code( $code );
		if ( is_wp_error( $tokens ) ) {
			MKSBR_Utils::notify( 'error', sprintf( 'Google Drive connection failed: %s', $tokens->get_error_message() ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		update_option( 'mksbr_gdrive_tokens', $tokens, false );
		MKSBR_Utils::notify( 'success', __( 'Google Drive connected successfully.', 'mk-smart-backup-restore' ) );

		$folder = $this->ensure_folder();
		if ( is_wp_error( $folder ) ) {
			MKSBR_Utils::notify( 'warning', sprintf( 'Google Drive backup folder could not be created: %s', $folder->get_error_message() ) );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Exchange an authorization code for access + refresh tokens.
	 *
	 * @param string $code Authorization code.
	 * @return array|WP_Error
	 */
	private function exchange_code( $code ) {
		$response = wp_remote_post(
			self::TOKEN_ENDPOINT,
			array(
				'timeout' => 30,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $this->settings->client_id(),
					'client_secret' => $this->settings->client_secret(),
					'redirect_uri'  => $this->redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		return $this->parse_token_response( $response, true );
	}

	/**
	 * Get a valid access token, refreshing it when required.
	 *
	 * @return string|WP_Error
	 */
	public function get_access_token() {
		$tokens = get_option( 'mksbr_gdrive_tokens', array() );
		if ( empty( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'mksbr_gdrive_auth', __( 'Google Drive is not connected.', 'mk-smart-backup-restore' ) );
		}

		$expires = (int) ( $tokens['expires_at'] ?? 0 );
		if ( ! empty( $tokens['access_token'] ) && $expires > time() + 120 ) {
			return $tokens['access_token'];
		}

		$response = wp_remote_post(
			self::TOKEN_ENDPOINT,
			array(
				'timeout' => 30,
				'body'    => array(
					'client_id'     => $this->settings->client_id(),
					'client_secret' => $this->settings->client_secret(),
					'refresh_token' => $tokens['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);

		$parsed = $this->parse_token_response( $response, false );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$tokens['access_token'] = $parsed['access_token'];
		$tokens['expires_at']   = time() + (int) ( $parsed['expires_in'] ?? 3600 );
		update_option( 'mksbr_gdrive_tokens', $tokens, false );

		return $tokens['access_token'];
	}

	/**
	 * Parse an OAuth token endpoint response.
	 *
	 * @param array|WP_Error $response      HTTP response.
	 * @param bool           $want_refresh  Whether a refresh token is required.
	 * @return array|WP_Error
	 */
	private function parse_token_response( $response, $want_refresh ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'mksbr_gdrive_auth', sprintf( 'Token request failed: %s', $response->get_error_message() ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			$message = isset( $body['error_description'] ) ? $body['error_description'] : ( isset( $body['error'] ) ? $body['error'] : __( 'Unknown error', 'mk-smart-backup-restore' ) );
			return new WP_Error( 'mksbr_gdrive_auth', sprintf( 'Google rejected the token request: %s', $message ) );
		}
		if ( $want_refresh && empty( $body['refresh_token'] ) ) {
			return new WP_Error( 'mksbr_gdrive_auth', __( 'Google did not return a refresh token. Reconnect and make sure to grant offline access.', 'mk-smart-backup-restore' ) );
		}
		return $body;
	}

	/**
	 * Disconnect Google Drive: revoke the token and drop all stored credentials.
	 */
	public function disconnect() {
		$tokens = get_option( 'mksbr_gdrive_tokens', array() );
		if ( ! empty( $tokens['access_token'] ) ) {
			wp_remote_post(
				'https://oauth2.googleapis.com/revoke',
				array(
					'timeout' => 15,
					'body'    => array( 'token' => $tokens['access_token'] ),
				)
			);
		}
		delete_option( 'mksbr_gdrive_tokens' );
		delete_option( 'mksbr_gdrive_folder_id' );
		MKSBR_Utils::notify( 'info', __( 'Google Drive disconnected.', 'mk-smart-backup-restore' ) );
	}

	/**
	 * Fetch information about the connected account and storage quota.
	 *
	 * @return array|WP_Error
	 */
	public function get_storage_status() {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			'https://www.googleapis.com/drive/v3/about?fields=user,storageQuota',
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['user']['emailAddress'] ) ) {
			return new WP_Error( 'mksbr_gdrive_api', __( 'Could not read Google Drive account information.', 'mk-smart-backup-restore' ) );
		}

		return array(
			'email'    => $body['user']['emailAddress'],
			'total'    => isset( $body['storageQuota']['limit'] ) ? (int) $body['storageQuota']['limit'] : 0,
			'used'     => isset( $body['storageQuota']['usage'] ) ? (int) $body['storageQuota']['usage'] : 0,
			'folder'   => $this->settings->get( 'gdrive_folder' ),
			'folder_id' => get_option( 'mksbr_gdrive_folder_id', '' ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Folders and files
	 * ------------------------------------------------------------------- */

	/**
	 * Find or create the configured backup folder, caching its ID.
	 *
	 * @return string|WP_Error Folder ID.
	 */
	public function ensure_folder() {
		$cached = get_option( 'mksbr_gdrive_folder_id', '' );
		if ( $cached ) {
			// Verify the folder still exists.
			$check = $this->api_get( '/files/' . rawurlencode( $cached ), array( 'fields' => 'id,name,trashed' ) );
			if ( ! is_wp_error( $check ) && empty( $check['trashed'] ) ) {
				return $cached;
			}
		}

		$name = $this->settings->get( 'gdrive_folder' );

		$found = $this->api_get(
			'/files',
			array(
				'q'      => sprintf( "mimeType = 'application/vnd.google-apps.folder' and name = '%s' and trashed = false", addslashes( $name ) ),
				'fields' => 'files(id,name)',
				'pageSize' => 5,
			)
		);

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		if ( ! empty( $found['files'][0]['id'] ) ) {
			update_option( 'mksbr_gdrive_folder_id', $found['files'][0]['id'], false );
			return $found['files'][0]['id'];
		}

		$created = $this->api_post_json(
			'/files',
			array(
				'name'     => $name,
				'mimeType' => 'application/vnd.google-apps.folder',
			)
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		update_option( 'mksbr_gdrive_folder_id', $created['id'], false );
		return $created['id'];
	}

	/**
	 * List our backup files stored in the Drive folder (oldest first).
	 *
	 * @return array[]|WP_Error Each item: id, name, size, created.
	 */
	public function list_backups() {
		$folder = $this->ensure_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$listed = $this->api_get(
			'/files',
			array(
				'q'        => sprintf( "'%s' in parents and trashed = false", $folder ),
				'fields'   => 'files(id,name,size,createdTime,appProperties)',
				'orderBy'  => 'createdTime asc',
				'pageSize' => 100,
			)
		);

		if ( is_wp_error( $listed ) ) {
			return $listed;
		}

		$backups = array();
		foreach ( (array) ( $listed['files'] ?? array() ) as $file ) {
			if ( ! preg_match( '/^mk-backup-[\d\-]+\.zip$/', (string) ( $file['name'] ?? '' ) ) ) {
				continue;
			}
			$backups[] = array(
				'id'      => $file['id'],
				'name'    => $file['name'],
				'size'    => isset( $file['size'] ) ? (int) $file['size'] : 0,
				'created' => isset( $file['createdTime'] ) ? strtotime( $file['createdTime'] ) : 0,
			);
		}

		return $backups;
	}

	/**
	 * Upload a local file with the resumable upload protocol in chunks.
	 *
	 * @param string   $file     Local file path.
	 * @param string   $name     Drive file name.
	 * @param array    $props    App properties (e.g. backup_id).
	 * @param callable $progress Progress callback (float 0..1, string).
	 * @return string|WP_Error Uploaded file ID.
	 */
	public function upload_file( $file, $name, array $props = array(), $progress = null ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$folder = $this->ensure_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$size = (int) @filesize( $file );
		if ( $size <= 0 ) {
			return new WP_Error( 'mksbr_gdrive_upload', __( 'Backup file is empty or unreadable.', 'mk-smart-backup-restore' ) );
		}

		// Step 1: initialize the resumable session.
		$init = wp_remote_request(
			self::UPLOAD_ROOT . '/files?uploadType=resumable&supportsAllDrives=true',
			array(
				'method'  => 'POST',
				'timeout' => 30,
				'headers' => array(
					'Authorization'   => 'Bearer ' . $token,
					'Content-Type'    => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'  => 'application/zip',
					'X-Upload-Content-Length' => (string) $size,
				),
				'body'    => wp_json_encode(
					array(
						'name'          => $name,
						'parents'       => array( $folder ),
						'appProperties' => $props,
					)
				),
			)
		);

		if ( is_wp_error( $init ) ) {
			return $init;
		}
		$code = (int) wp_remote_retrieve_response_code( $init );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'mksbr_gdrive_upload', sprintf( 'Google Drive rejected the upload session (HTTP %1$d): %2$s', $code, wp_remote_retrieve_body( $init ) ) );
		}

		$upload_url = wp_remote_retrieve_header( $init, 'location' );
		if ( ! $upload_url ) {
			return new WP_Error( 'mksbr_gdrive_upload', __( 'Google Drive did not return an upload session URL.', 'mk-smart-backup-restore' ) );
		}

		// Step 2: stream the file in chunks.
		$handle = fopen( $file, 'rb' );
		if ( ! $handle ) {
			return new WP_Error( 'mksbr_gdrive_upload', __( 'Could not read the backup file for upload.', 'mk-smart-backup-restore' ) );
		}

		$offset = 0;
		while ( $offset < $size ) {
			$chunk  = (string) fread( $handle, self::CHUNK_SIZE );
			$length = strlen( $chunk );
			$end    = $offset + $length - 1;

			$response = wp_remote_request(
				$upload_url,
				array(
					'method'  => 'PUT',
					'timeout' => 120,
					'headers' => array(
						'Content-Length' => (string) $length,
						'Content-Range'  => sprintf( 'bytes %1$d-%2$d/%3$d', $offset, $end, $size ),
					),
					'body'    => $chunk,
				)
			);

			if ( is_wp_error( $response ) ) {
				fclose( $handle );
				return $response;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 308 === $status ) {
				$range = wp_remote_retrieve_header( $response, 'range' );
				if ( $range && preg_match( '/bytes=0-(\d+)/', $range, $m ) ) {
					$offset = (int) $m[1] + 1;
					fseek( $handle, $offset );
				} else {
					$offset += $length;
				}
			} elseif ( $status >= 200 && $status < 300 ) {
				$offset = $size;
				$body   = json_decode( wp_remote_retrieve_body( $response ), true );
				fclose( $handle );
				if ( is_callable( $progress ) ) {
					call_user_func( $progress, 1, __( 'Google Drive upload complete.', 'mk-smart-backup-restore' ) );
				}
				return isset( $body['id'] ) ? $body['id'] : '';
			} else {
				fclose( $handle );
				return new WP_Error( 'mksbr_gdrive_upload', sprintf( 'Google Drive upload failed (HTTP %1$d): %2$s', $status, wp_remote_retrieve_body( $response ) ) );
			}

			if ( is_callable( $progress ) ) {
				call_user_func( $progress, $offset / $size, sprintf( 'Uploading to Google Drive... %s of %s', size_format( $offset ), size_format( $size ) ) );
			}
			MKSBR_Utils::heartbeat_lock();
		}

		fclose( $handle );
		return new WP_Error( 'mksbr_gdrive_upload', __( 'Google Drive upload ended unexpectedly.', 'mk-smart-backup-restore' ) );
	}

	/**
	 * Download a Drive file to a local path (used for restoring from Drive).
	 *
	 * @param string   $file_id  Drive file ID.
	 * @param string   $target   Local target path.
	 * @param callable $progress Progress callback (float, string).
	 * @return true|WP_Error
	 */
	public function download_file( $file_id, $target, $progress = null ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$meta = $this->api_get( '/files/' . rawurlencode( $file_id ), array( 'fields' => 'id,name,size,mimeType' ) );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}

		$size   = isset( $meta['size'] ) ? (int) $meta['size'] : 0;
		$url    = self::API_ROOT . '/files/' . rawurlencode( $file_id ) . '?alt=media';

		$fs = MKSBR_Utils::fs();
		if ( ! $fs ) {
			return new WP_Error( 'mksbr_gdrive_download', __( 'Filesystem API unavailable.', 'mk-smart-backup-restore' ) );
		}

		$handle = fopen( $target, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'mksbr_gdrive_download', __( 'Could not create the local copy of the backup.', 'mk-smart-backup-restore' ) );
		}

		// Stream the download in ranged chunks to avoid loading the file into memory.
		$chunk_bytes = 5 * 1024 * 1024;
		$offset      = 0;

		while ( $offset < $size ) {
			$length   = min( $chunk_bytes, $size - $offset );
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 300,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Range'         => sprintf( 'bytes=%1$d-%2$d', $offset, $offset + $length - 1 ),
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				fclose( $handle );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code && 206 !== $code ) {
				fclose( $handle );
				return new WP_Error( 'mksbr_gdrive_download', sprintf( 'Google Drive download failed (HTTP %d).', $code ) );
			}

			$body = wp_remote_retrieve_body( $response );
			if ( '' === $body ) {
				fclose( $handle );
				return new WP_Error( 'mksbr_gdrive_download', __( 'Google Drive returned an empty chunk.', 'mk-smart-backup-restore' ) );
			}

			fwrite( $handle, $body );
			$offset += strlen( $body );

			if ( is_callable( $progress ) && $size > 0 ) {
				call_user_func( $progress, min( 0.99, $offset / $size ), sprintf( 'Downloading from Google Drive... %s of %s', size_format( $offset ), size_format( $size ) ) );
			}
			MKSBR_Utils::heartbeat_lock();
		}

		fclose( $handle );

		if ( is_callable( $progress ) ) {
			call_user_func( $progress, 1, __( 'Backup downloaded from Google Drive.', 'mk-smart-backup-restore' ) );
		}
		return true;
	}

	/**
	 * Delete one of our backup files from Drive by ID (name is validated first).
	 *
	 * @param string $file_id Drive file ID.
	 * @return true|WP_Error
	 */
	public function delete_file( $file_id ) {
		$meta = $this->api_get( '/files/' . rawurlencode( $file_id ), array( 'fields' => 'id,name,parents' ) );
		if ( is_wp_error( $meta ) ) {
			return 404 === (int) $meta->get_error_code() ? true : $meta;
		}

		// Safety: only delete files that are our backups inside our folder.
		if ( ! preg_match( '/^mk-backup-[\d\-]+\.zip$/', (string) ( $meta['name'] ?? '' ) ) ) {
			return new WP_Error( 'mksbr_gdrive_delete', sprintf( 'Refusing to delete "%s": it is not an MK Smart backup file.', $meta['name'] ?? '' ) );
		}

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_request(
			self::API_ROOT . '/files/' . rawurlencode( $file_id ) . '?supportsAllDrives=true',
			array(
				'method'  => 'DELETE',
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		return new WP_Error( 'mksbr_gdrive_delete', sprintf( 'Google Drive delete failed (HTTP %d).', $code ) );
	}

	/**
	 * Delete backups older than the newest N backup sets, Drive-side only.
	 *
	 * @param int $keep Number of backups to keep.
	 * @return array{deleted:int}|WP_Error
	 */
	public function apply_retention( $keep ) {
		$backups = $this->list_backups();
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}

		$deleted = 0;
		$total   = count( $backups );
		for ( $i = 0; $i < $total - $keep; $i++ ) {
			$result = $this->delete_file( $backups[ $i ]['id'] );
			if ( ! is_wp_error( $result ) ) {
				$deleted++;
			}
		}

		return array( 'deleted' => $deleted );
	}

	/* ---------------------------------------------------------------------
	 * Low-level API helpers
	 * ------------------------------------------------------------------- */

	private function api_get( $path, array $params = array() ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$url = add_query_arg( $params, self::API_ROOT . $path );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		return $this->parse_api_response( $response );
	}

	private function api_post_json( $path, array $data ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$response = wp_remote_post(
			self::API_ROOT . $path,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=UTF-8',
				),
				'body'    => wp_json_encode( $data ),
			)
		);
		return $this->parse_api_response( $response );
	}

	private function parse_api_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$message = $body['error']['message'] ?? sprintf( 'HTTP %d', $code );
			$err     = new WP_Error( 'mksbr_gdrive_api', sprintf( 'Google Drive API error: %s', $message ) );
			$err->add_data( $code, 'http_code' );
			return $err;
		}
		return is_array( $body ) ? $body : array();
	}
}
