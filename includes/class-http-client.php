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
		$args = array(
			'method'              => $method,
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => 262144,
			'user-agent'          => 'TickloomSignups/' . TICKLOOM_SIGNUPS_VERSION . '; ' . home_url( '/' ),
			'headers'             => $headers + array( 'Accept' => 'application/json' ),
		);
		if ( null !== $payload || null !== $encoded ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $encoded ?? wp_json_encode( $payload );
		}
		$response = $allow_private ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 0, array() );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true, 16 );
		return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $data ) ? $data : array() );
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
