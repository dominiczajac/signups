<?php
/**
 * Mailchimp Marketing API adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Mailchimp Marketing API 3.0. */
final class Mailchimp implements Provider {
	public function id(): string {
		return 'mailchimp';
	}

	public function label(): string {
		return 'Mailchimp';
	}

	public function credential_fields(): array {
		return array( 'api_key' => __( 'API key', 'tickloom-signups' ) );
	}

	/** Validate the key suffix before constructing the API hostname. */
	public static function base( string $key ): string {
		return strlen( $key ) <= 160 && preg_match( '/^[a-zA-Z0-9]+-([a-z]{2}[0-9]{1,3})$/D', $key, $matches )
			? 'https://' . $matches[1] . '.api.mailchimp.com/3.0'
			: '';
	}

	private function call( array $creds, string $path, string $method = 'GET', ?array $body = null ): array {
		$key  = $creds['api_key'] ?? '';
		$base = self::base( $key );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication requires this encoding.
		return $base ? Http_Client::request( $base . $path, $method, array( 'Authorization' => 'Basic ' . base64_encode( 'tickloom:' . $key ) ), $body ) : array( 401, array(), 0 );
	}

	public function test( array $creds ): Result {
		return Result::http( $this->call( $creds, '/lists?count=1' )[0] );
	}

	public function lists( array $creds ): array {
		list( $code, $response ) = $this->call( $creds, '/lists?count=250&fields=lists.id,lists.name' );
		return 200 === $code ? Http_Client::names( (array) ( $response['lists'] ?? array() ) ) : array();
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		$path                                 = '/lists/' . rawurlencode( $target->list_id ) . '/members/' . md5( strtolower( $subscriber->email ) );
		list( $found, $member, $retry_after ) = $this->call( $creds, $path );
		if ( 200 === $found ) {
			$existing = $member['status'] ?? '';
			if ( 'subscribed' === $existing || 'pending' === $existing ) {
				return $this->tags( $creds, $path, $target, 'pending' === $existing ? 'pending_confirmation' : 'already_subscribed' );
			}
			return new Result( 'permanent_error', 'suppressed_contact' );
		}
		if ( 404 !== $found ) {
			return Result::http( $found, true, $retry_after );
		}
		$body = array(
			'email_address' => $subscriber->email,
			'status_if_new' => $target->double_opt_in ? 'pending' : 'subscribed',
		);
		if ( '' !== $subscriber->first_name ) {
			$body['merge_fields'] = array( 'FNAME' => $subscriber->first_name );
		}
		list( $code, $member ) = $this->call( $creds, $path, 'PUT', $body );
		if ( ! Result::http( $code )->accepted() ) {
			return Result::http( $code );
		}
		$status = $member['status'] ?? '';
		if ( ! in_array( $status, array( 'pending', 'subscribed' ), true ) ) {
			return new Result( 'permanent_error', 'unconfirmed_delivery' );
		}
		return $this->tags( $creds, $path, $target, 'pending' === $status ? 'pending_confirmation' : 'subscribed' );
	}

	private function tags( array $creds, string $path, Target $target, string $status ): Result {
		if ( ! $target->tags ) {
			return new Result( $status );
		}
		$tags = array_map(
			static fn( $tag ) => array(
				'name'   => $tag,
				'status' => 'active',
			),
			$target->tags
		);
		$code = $this->call( $creds, $path . '/tags', 'POST', array( 'tags' => $tags ) )[0];
		return new Result( $status, Result::http( $code )->accepted() ? '' : 'tags_failed' );
	}
}
