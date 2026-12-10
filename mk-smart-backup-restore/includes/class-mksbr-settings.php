<?php
/**
 * Settings storage and sanitization.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Settings {

	const OPTION = 'mksbr_settings';

	/**
	 * @var array
	 */
	private $settings;

	public function __construct() {
		$this->settings = wp_parse_args( get_option( self::OPTION, array() ), $this->defaults() );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public function defaults() {
		return array(
			'auto_enabled'       => false,
			'backup_time'        => '02:00',
			'local_enabled'      => true,
			'gdrive_enabled'     => false,
			'gdrive_folder'      => 'MK Smart Backups',
			'retention'          => 3,
			'notify_success'     => true,
			'notify_failure'     => true,
			'notify_email'       => get_option( 'admin_email' ),
		);
	}

	/**
	 * Create defaults on activation if missing.
	 */
	public function install_defaults() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $this->defaults(), '', false );
		}
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		if ( array_key_exists( $key, $this->settings ) ) {
			return $this->settings[ $key ];
		}
		$defaults = $this->defaults();
		return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $default;
	}

	public function all() {
		return $this->settings;
	}

	/**
	 * Sanitize and persist a settings array from a settings form.
	 *
	 * Forms post a `mksbr_section` field so only the keys belonging to the
	 * submitted section are written; every other key keeps its current value.
	 * Sections: 'auto' (dashboard schedule), 'main' (settings: automatic +
	 * storage), 'notify', 'gdrive' (credentials only, no-op here), 'all'
	 * (legacy full save when no section is posted).
	 *
	 * @param array $raw Raw POST input.
	 * @return array Sanitized settings.
	 */
	public function save( array $raw ) {
		$defaults = $this->defaults();
		$section  = isset( $raw['mksbr_section'] ) ? sanitize_key( $raw['mksbr_section'] ) : 'all';

		if ( 'gdrive' === $section ) {
			return $this->settings;
		}

		$sanitized = $this->settings;

		if ( 'all' === $section || 'auto' === $section || 'main' === $section ) {
			$sanitized['auto_enabled'] = ! empty( $raw['auto_enabled'] );

			$time = isset( $raw['backup_time'] ) ? sanitize_text_field( $raw['backup_time'] ) : '02:00';
			if ( preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $time ) ) {
				$sanitized['backup_time'] = sprintf( '%02d:%02d', (int) substr( $time, 0, strpos( $time, ':' ) ), (int) substr( $time, strpos( $time, ':' ) + 1 ) );
			} else {
				$sanitized['backup_time'] = $defaults['backup_time'];
			}
		}

		if ( 'all' === $section || 'main' === $section || 'storage' === $section ) {
			$sanitized['local_enabled']  = ! empty( $raw['local_enabled'] );
			$sanitized['gdrive_enabled'] = ! empty( $raw['gdrive_enabled'] );

			$folder = isset( $raw['gdrive_folder'] ) ? sanitize_text_field( $raw['gdrive_folder'] ) : '';
			$sanitized['gdrive_folder'] = $folder ? $folder : $defaults['gdrive_folder'];
		}

		if ( 'all' === $section || 'main' === $section ) {
			$retention = isset( $raw['retention'] ) ? absint( $raw['retention'] ) : 3;
			$sanitized['retention'] = min( 10, max( 1, $retention ? $retention : 3 ) );
		}

		if ( 'all' === $section || 'notify' === $section ) {
			$sanitized['notify_success'] = ! empty( $raw['notify_success'] );
			$sanitized['notify_failure'] = ! empty( $raw['notify_failure'] );

			$email = isset( $raw['notify_email'] ) ? sanitize_email( $raw['notify_email'] ) : '';
			$sanitized['notify_email'] = $email && is_email( $email ) ? $email : get_option( 'admin_email' );
		}

		update_option( self::OPTION, $sanitized, false );
		$this->settings = $sanitized;
		return $sanitized;
	}

	/**
	 * Number of backups to retain.
	 *
	 * @return int
	 */
	public function retention() {
		return (int) $this->get( 'retention', 3 );
	}

	/**
	 * Whether Google Drive is enabled AND connected.
	 *
	 * @return bool
	 */
	public function gdrive_ready() {
		if ( ! $this->get( 'gdrive_enabled' ) ) {
			return false;
		}
		$tokens = get_option( 'mksbr_gdrive_tokens', array() );
		return ! empty( $tokens['refresh_token'] ) && ! empty( $this->client_id() );
	}

	/**
	 * Decrypted Google OAuth client ID.
	 *
	 * @return string
	 */
	public function client_id() {
		return self::decrypt( get_option( 'mksbr_gdrive_client_id', '' ) );
	}

	/**
	 * Decrypted Google OAuth client secret.
	 *
	 * @return string
	 */
	public function client_secret() {
		return self::decrypt( get_option( 'mksbr_gdrive_client_secret', '' ) );
	}

	/**
	 * Symmetric key derived from WordPress salts.
	 *
	 * @return string
	 */
	public static function secret_key() {
		return wp_salt( 'auth' ) . wp_salt( 'nonce' );
	}

	/**
	 * Encrypt a secret at rest.
	 *
	 * @param string $value Plain value.
	 * @return string Encrypted value, or plain when OpenSSL is unavailable.
	 */
	public static function encrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value || ! function_exists( 'openssl_encrypt' ) ) {
			return $value;
		}
		$key    = hash( 'sha256', self::secret_key(), true );
		$iv     = substr( hash( 'sha256', self::secret_key() . 'iv', true ), 0, 16 );
		$enc    = openssl_encrypt( $value, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return false === $enc ? $value : 'enc:' . base64_encode( $enc );
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function decrypt( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, 'enc:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return (string) $value;
		}
		$key = hash( 'sha256', self::secret_key(), true );
		$iv  = substr( hash( 'sha256', self::secret_key() . 'iv', true ), 0, 16 );
		$dec = openssl_decrypt( base64_decode( substr( $value, 4 ) ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return false === $dec ? '' : $dec;
	}
}
