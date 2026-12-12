<?php
/**
 * Site secrets and authenticated encryption.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keep signing keys separate from the encryption key. */
final class Secrets {

	public const OPTION = 'tickloom_signups_secret';

	/** Obtain or atomically create the site signing secret. */
	public static function site_key(): string {
		$hex = get_option( self::OPTION, '' );
		if ( '' === $hex ) {
			add_option( self::OPTION, bin2hex( random_bytes( 32 ) ), '', false );
			$hex = get_option( self::OPTION, '' );
		}
		if ( ! is_string( $hex ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hex ) ) {
			throw new \RuntimeException( 'Invalid signup signing key.' );
		}
		return hex2bin( $hex );
	}

	/** Normalize the identity only for the local privacy lookup. */
	public static function email_hmac( string $email ): string {
		return hash_hmac( 'sha256', strtolower( trim( $email ) ), self::site_key() );
	}

	/** Report whether PHP can encrypt and decrypt stored data. */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' );
	}

	/** Derive the key from the WordPress authentication constants. */
	private static function encryption_key(): string {
		$auth   = defined( 'AUTH_KEY' ) && 'put your unique phrase here' !== AUTH_KEY ? AUTH_KEY : wp_salt( 'auth' );
		$secure = defined( 'SECURE_AUTH_KEY' ) && 'put your unique phrase here' !== SECURE_AUTH_KEY ? SECURE_AUTH_KEY : wp_salt( 'secure_auth' );
		return hash_hkdf( 'sha256', $auth . $secure, 32, 'tickloom-signups' );
	}

	/** Encrypt an option or an address. */
	public static function encrypt( string $plain ): string {
		if ( ! self::available() ) {
			throw new \RuntimeException( esc_html__( 'This host needs the PHP sodium extension to store encrypted data.', 'tickloom-signups' ) );
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode opaque binary ciphertext for WordPress option storage.
		return 'v1.' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::encryption_key() ) );
	}

	/** Return an empty string when the stored value cannot be read. */
	public static function decrypt( string $sealed ): string {
		if ( ! self::available() || ! str_starts_with( $sealed, 'v1.' ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode and authenticate the stored ciphertext below.
		$bytes = base64_decode( substr( $sealed, 3 ), true );
		$size  = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		if ( false === $bytes || strlen( $bytes ) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$value = sodium_crypto_secretbox_open( substr( $bytes, $size ), substr( $bytes, 0, $size ), self::encryption_key() );
		return is_string( $value ) ? $value : '';
	}
}
