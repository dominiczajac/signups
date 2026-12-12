<?php
/**
 * Site-local settings and same-site URL normalization.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Site settings shared by the admin and public form. */
final class Settings {

	public const OPTION = 'tickloom_signups_settings';

	/** Resolve the managing capability supplied by trusted site code. */
	public static function capability(): string {
		$value = apply_filters( 'tickloom_signups_capability', 'manage_options' );
		return is_string( $value ) && preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $value ) ? $value : 'manage_options';
	}

	/** Read options without exposing secrets in public markup. */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return ( is_array( $saved ) ? $saved : array() ) + array(
			'local_email'          => false,
			'retention_days'       => 90,
			'form_limit'           => 5,
			'site_limit'           => 30,
			'turnstile_key'        => '',
			'turnstile_enc'        => '',
			'data_layer'           => false,
			'store_page_context'   => false,
			'webhook_page_context' => false,
			'remember_subscriber'  => false,
			'notification'         => '',
			'delete_on_uninstall'  => false,
		);
	}

	/** Accept only the path component of a same-origin URL. */
	public static function page_path( $value ): string {
		$url  = self::same_site( $value, true );
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return '' === $url ? '' : ( is_string( $path ) && '' !== $path ? $path : '/' );
	}

	/** Compare the scheme, host and port. */
	private static function origin( array $parts ): array {
		$scheme = strtolower( $parts['scheme'] ?? '' );
		$port   = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		return array( $scheme, strtolower( $parts['host'] ?? '' ), $port );
	}

	/** Accept same-origin HTTP(S) addresses or root-relative paths. */
	public static function same_site( $value, bool $strip_query = false ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $value ) ) {
			return '';
		}
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return '';
		}
		if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) {
			$site  = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
			$value = $site . $value;
		}
		$url = wp_parse_url( $value );
		if ( ! is_array( $url ) || isset( $url['user'] ) || isset( $url['pass'] ) || self::origin( $url ) !== self::origin( $home ) ) {
			return '';
		}
		$value = $strip_query ? substr( $value, 0, strcspn( $value, '?#' ) ) : $value;
		return esc_url_raw( $value, array( 'https', 'http' ) );
	}
}
