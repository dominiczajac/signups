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

	/** Preserve the mailbox and normalize the case-insensitive domain. */
	public static function canonical_email( string $email ): string {
		$email = trim( $email );
		$at    = strrpos( $email, '@' );
		return false === $at ? $email : substr( $email, 0, $at + 1 ) . strtolower( substr( $email, $at + 1 ) );
	}

	/** Use a separate, off-database key for the version-two privacy identity. */
	public static function email_hmac( string $email ): string {
		return hash_hmac( 'sha256', self::canonical_email( $email ), self::key( 'email-identity' ) );
	}

	/** Check the prerequisites for protecting contact and credential data. */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' );
	}

	public static function configured(): bool {
		return self::available() && '' !== self::key_material();
	}

	/** Read deployment secrets only. WordPress may store its fallback salts in the database. */
	private static function key_material(): string {
		if ( defined( 'TICKLOOM_SIGNUPS_DATA_KEY' ) ) {
			$key = TICKLOOM_SIGNUPS_DATA_KEY;
			return is_string( $key ) && preg_match( '/^[a-f0-9]{64}$/Di', $key ) && count( array_unique( str_split( strtolower( $key ) ) ) ) >= 8 ? hex2bin( $key ) : '';
		}
		// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction,WordPress.WP.I18n.TextDomainMismatch -- Compare the WordPress core placeholder in its own text domain.
		$core_placeholder = translate( 'put your unique phrase here', 'default' );
		$auth             = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$secure           = defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '';
		foreach ( array( $auth, $secure ) as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) < 48 || count( array_unique( str_split( $value ) ) ) < 16
				|| in_array( $value, array( 'put your unique phrase here', $core_placeholder ), true ) ) {
				return '';
			}
		}
		return $auth !== $secure ? hash( 'sha256', $auth, true ) . hash( 'sha256', $secure, true ) : '';
	}

	private static function key( string $purpose ): string {
		$material = self::key_material();
		if ( '' === $material ) {
			throw new \RuntimeException( esc_html__( 'Configure a secure Signups data key in wp-config.php before storing credentials or accepting signups.', 'tickloom-signups' ) );
		}
		return hash_hkdf( 'sha256', $material, 32, 'tickloom-signups/v2/' . $purpose, self::site_key() );
	}

	/** Read old envelopes only after a new off-database key has been configured. */
	private static function legacy_key(): string {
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
		return 'v2.' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key( 'encryption' ) ) );
	}

	/** Return an empty string when the stored value cannot be read. */
	public static function decrypt( string $sealed ): string {
		$version = substr( $sealed, 0, 3 );
		if ( ! self::configured() || ! in_array( $version, array( 'v1.', 'v2.' ), true ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode and authenticate the stored ciphertext below.
		$bytes = base64_decode( substr( $sealed, 3 ), true );
		$size  = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		if ( false === $bytes || strlen( $bytes ) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$key   = 'v1.' === $version ? self::legacy_key() : self::key( 'encryption' );
		$value = sodium_crypto_secretbox_open( substr( $bytes, $size ), substr( $bytes, 0, $size ), $key );
		return is_string( $value ) ? $value : '';
	}
}
