<?php
/**
 * Cache-independent short-lived form tokens.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sign ephemeral form and fallback state. */
final class Token {

	private const TTL = 7200;

	/** Convert bytes to unpadded base64url. */
	private static function b64( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required encoding for URL-safe signed tokens.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/** Issue a token after the visitor interacts with the form. */
	public static function issue( int $form, string $revision, ?int $now = null ): string {
		$now ??= time();
		$body = self::b64(
			(string) wp_json_encode(
				array(
					'f'   => $form,
					'iat' => $now,
					'exp' => $now + self::TTL,
					'n'   => bin2hex( random_bytes( 8 ) ),
					'r'   => $revision,
				)
			)
		);
		return $body . '.' . self::b64( hash_hmac( 'sha256', $body, Secrets::site_key(), true ) );
	}

	/** Return the verified issue time or zero. */
	public static function verify( $token, int $form, string $revision, ?int $now = null ): int {
		$now ??= time();
		if ( ! is_string( $token ) || ! preg_match( '/^([A-Za-z0-9_-]{1,400})\.([A-Za-z0-9_-]{43})$/D', $token, $parts ) ) {
			return 0;
		}
		if ( ! hash_equals( self::b64( hash_hmac( 'sha256', $parts[1], Secrets::site_key(), true ) ), $parts[2] ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the authenticated token payload.
		$bytes = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
		$row   = false === $bytes ? null : json_decode( $bytes, true, 6 );
		return is_array( $row ) && ( $row['f'] ?? 0 ) === $form && ( $row['r'] ?? '' ) === $revision
			&& is_int( $row['iat'] ?? null ) && is_int( $row['exp'] ?? null ) && $row['iat'] <= $now
			&& $row['exp'] === $row['iat'] + self::TTL && $row['exp'] > $now ? $row['iat'] : 0;
	}

	/** Sign a short-lived fallback result without personal information. */
	public static function receipt( int $form, string $code, int $until ): string {
		return hash_hmac( 'sha256', 'receipt|' . $form . '|' . $code . '|' . $until, Secrets::site_key() );
	}

	/** Attest a source rendered by a companion's same-origin form frame. */
	public static function source( int $form, string $revision, string $type, int $id, int $until ): string {
		return $until . '.' . hash_hmac( 'sha256', "source|$form|$revision|$type|$id|$until", Secrets::site_key() );
	}

	public static function verify_source( $token, int $form, string $revision, array $source ): bool {
		if ( ! is_string( $token ) || ! preg_match( '/^(\d{1,12})\.[0-9a-f]{64}$/D', $token, $parts ) ) {
			return false;
		}
		$expires = (int) $parts[1];
		$now     = time();
		return $expires > $now && $expires <= $now + self::TTL
			&& hash_equals( self::source( $form, $revision, $source['type'], $source['id'], $expires ), $token );
	}
}
