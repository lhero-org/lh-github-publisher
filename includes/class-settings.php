<?php
/**
 * LH_GHP_Settings
 *
 * Encrypted storage for the GitHub PAT and default org/user, shared by every
 * ability and by the admin UI. Settings are network-wide site options on
 * Multisite, regular options on single-site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Settings {

	use LH_GHP_Identity;

	const OPTION_PAT = 'lh_ghp_pat';
	const OPTION_ORG = 'lh_ghp_org';

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	// -------------------------------------------------------------------------
	// Options helpers (network-aware)
	// -------------------------------------------------------------------------

	public function get_option( string $key ): string {
		return is_multisite()
			? (string) get_site_option( $key, '' )
			: (string) get_option( $key, '' );
	}

	public function update_option( string $key, string $value ): void {
		if ( is_multisite() ) {
			update_site_option( $key, $value );
		} else {
			update_option( $key, $value, false );
		}
	}

	/**
	 * Retrieve and decrypt a secret option. Falls back to the raw value if it
	 * doesn't look encrypted, so legacy plaintext values are handled gracefully.
	 */
	public function get_secret( string $key ): string {
		$stored = $this->get_option( $key );
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, 'lhenc:' ) ) {
			return $stored; // legacy plaintext fallback
		}
		return $this->decrypt( substr( $stored, 6 ) );
	}

	/**
	 * Encrypt and store a secret option.
	 */
	public function update_secret( string $key, string $value ): void {
		if ( '' === $value ) {
			$this->update_option( $key, '' );
			return;
		}
		$encrypted = $this->encrypt( $value );
		$this->update_option( $key, '' !== $encrypted ? 'lhenc:' . $encrypted : $value );
	}

	private function encrypt( string $plaintext ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$key    = $this->derive_key();
		$iv     = openssl_random_pseudo_bytes( 16 );
		$cipher = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		return false === $cipher ? '' : base64_encode( $iv . $cipher );
	}

	private function decrypt( string $encoded ): string {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( $encoded, true );
		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}
		$key    = $this->derive_key();
		$iv     = substr( $raw, 0, 16 );
		$cipher = substr( $raw, 16 );
		$plain  = openssl_decrypt( $cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Derive a 32-byte encryption key from WordPress secret keys and salts.
	 * Tied to this WordPress install — changing salts will invalidate stored values.
	 */
	private function derive_key(): string {
		$salt = '';
		foreach ( [ 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'AUTH_SALT' ] as $const ) {
			if ( defined( $const ) ) {
				$salt .= constant( $const );
			}
		}
		return substr( hash( 'sha256', $salt . self::return_plugin_namespace(), true ), 0, 32 );
	}

	// -------------------------------------------------------------------------
	// Public accessors
	// -------------------------------------------------------------------------

	public function get_pat(): string {
		return $this->get_secret( self::OPTION_PAT );
	}

	public function get_org(): string {
		return $this->get_secret( self::OPTION_ORG );
	}

	public function is_configured(): bool {
		return '' !== $this->get_pat() && '' !== $this->get_org();
	}
}
