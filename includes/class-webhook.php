<?php
/**
 * Signed HTTPS webhook adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Deliver a signup to an explicitly configured HTTPS service. */
final class Webhook implements Provider {

	public function id(): string {
		return 'webhook';
	}

	public function label(): string {
		return __( 'Webhook', 'tickloom-signups' );
	}

	public function credential_fields(): array {
		return array( 'url' => __( 'HTTPS webhook URL', 'tickloom-signups' ) );
	}

	/** Validate both the saved and current destination. */
	public static function url( string $input ): string {
		$url   = esc_url_raw( $input, array( 'https' ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || 'https' !== ( $parts['scheme'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		if ( self::allow_private( $url ) ) {
			return $url;
		}
		$host = trim( $parts['host'], '[]' );
		if ( ! wp_http_validate_url( $url ) || ! self::public_host( $host ) ) {
			return '';
		}
		return $url;
	}

	/** Check both IPv4 and IPv6 records, including for the site's own hostname. */
	private static function public_host( string $host ): bool {
		$flags = defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ? FILTER_FLAG_GLOBAL_RANGE : ( FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, $flags );
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed DNS lookup rejects the destination without writing its hostname to the PHP log.
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		if ( ! is_array( $records ) ) {
			return false;
		}
		$addresses = array_merge( array_column( $records, 'ip' ), array_column( $records, 'ipv6' ) );
		foreach ( $addresses as $address ) {
			if ( false === filter_var( $address, FILTER_VALIDATE_IP, $flags ) ) {
				return false;
			}
		}
		return ! empty( $addresses );
	}

	private static function allow_private( string $url ): bool {
		return true === apply_filters( 'tickloom_signups_allow_private_webhook', false, $url );
	}

	private function deliver( array $creds, array $fields ): Result {
		$url    = self::url( $creds['url'] ?? '' );
		$secret = $creds['secret'] ?? '';
		if ( '' === $url || '' === $secret ) {
			return new Result( 'permanent_error', 'invalid_webhook' );
		}
		$body = wp_json_encode( $fields );
		if ( ! is_string( $body ) ) {
			return new Result( 'permanent_error', 'invalid_body' );
		}
		$time = time();
		$sig  = hash_hmac( 'sha256', $time . '.' . $body, $secret );
		$code = Http_Client::request(
			$url,
			'POST',
			array( 'X-Tickloom-Signature' => 't=' . $time . ',v1=' . $sig ),
			null,
			self::allow_private( $url ),
			$body
		)[0];
		return Result::http( $code );
	}

	public function test( array $creds ): Result {
		return $this->deliver(
			$creds,
			array(
				'event'      => 'connection_test',
				'version'    => 1,
				'created_at' => gmdate( 'c' ),
			)
		);
	}

	public function lists( array $creds ): array {
		return array();
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		return $this->deliver(
			$creds,
			array(
				'event'         => 'signup',
				'version'       => 1,
				'form_id'       => $subscriber->form_id,
				'submission_id' => $subscriber->submission_id,
				'email'         => $subscriber->email,
				'first_name'    => $subscriber->first_name,
				'consents'      => $subscriber->consents,
				'source'        => $subscriber->source,
				'page_url'      => $subscriber->page_url,
				'created_at'    => $subscriber->created_at,
			)
		);
	}
}
