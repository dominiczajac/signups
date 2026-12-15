<?php
/**
 * Budgeted HTTP calls made through WordPress.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shared transport with redirects disabled. */
final class Http_Client {
	/** Return only the status and JSON needed for provider handling. */
	public static function request( string $url, string $method = 'GET', array $headers = array(), ?array $payload = null, bool $allow_private = false, ?string $encoded = null ): array {
		$body = null;
		if ( null !== $payload || null !== $encoded ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = $encoded ?? (string) wp_json_encode( $payload );
		}
		list( $code, $raw, $retry_after ) = self::exchange( $url, $method, $headers + array( 'Accept' => 'application/json' ), $body, $allow_private );
		$data                             = json_decode( $raw, true, 16 );
		return array( $code, is_array( $data ) ? $data : array(), $retry_after );
	}

	/** Submit form fields to an API with text or JSON responses. */
	public static function form( string $url, array $fields ): array {
		return self::exchange(
			$url,
			'POST',
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query( $fields ),
			false
		);
	}

	/** Validate the shape of an administrator-supplied HTTPS API base. */
	public static function https_base( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! $parts || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] )
			|| array_intersect( array( 'user', 'pass', 'query', 'fragment' ), array_keys( $parts ) )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) {
			return '';
		}
		$host = strtolower( $parts['host'] );
		$path = $parts['path'] ?? '';
		if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host )
			|| ! preg_match( '~^(?:/[A-Za-z0-9_.-]+)*/?$~D', $path )
			|| array_intersect( array( '.', '..' ), explode( '/', $path ) ) ) {
			return '';
		}
		return 'https://' . $host . rtrim( $path, '/' );
	}

	/** Perform one bounded request without forwarding credentials to redirects. */
	private static function exchange( string $url, string $method, array $headers, ?string $body, bool $allow_private ): array {
		$args = array(
			'method'              => $method,
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => 262144,
			'user-agent'          => 'TickloomSignups/' . TICKLOOM_SIGNUPS_VERSION . '; ' . home_url( '/' ),
			'headers'             => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = $allow_private ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 0, '', 0 );
		}
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		$wait   = 0;
		if ( is_string( $header ) && '' !== $header ) {
			$wait = ctype_digit( $header ) ? (int) $header : max( 0, (int) strtotime( $header ) - time() );
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ), min( 2 * DAY_IN_SECONDS, $wait ) );
	}

	/** Normalize a list response for the editor. */
	public static function names( array $rows ): array {
		$options = array();
		foreach ( array_slice( $rows, 0, 250 ) as $row ) {
			$id   = $row['id'] ?? '';
			$id   = is_int( $id ) ? (string) $id : $id;
			$name = Form_Config::text( $row['name'] ?? '' );
			if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $id ) && '' !== $name ) {
				$options[ $id ] = array(
					'id'   => $id,
					'name' => $name,
				);
			}
		}
		return array_values( $options );
	}
}
