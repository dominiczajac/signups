<?php
/**
 * Sendy API adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect to the administrator's HTTPS Sendy installation. */
final class Sendy implements Membership_Provider {

	public function id(): string {
		return 'sendy';
	}

	public function label(): string {
		return 'Sendy';
	}

	public function credential_fields(): array {
		return array(
			'base_url' => __( 'Sendy installation URL', 'tickloom-signups' ),
			'api_key'  => __( 'API key', 'tickloom-signups' ),
			'brand_id' => __( 'Brand ID for loading lists (optional)', 'tickloom-signups' ),
		);
	}

	private function call( array $creds, string $path, array $fields = array() ): array {
		$base = Http_Client::https_base( $creds['base_url'] ?? '' );
		if ( '' === $base ) {
			return array( 400, '', 0 );
		}
		list( $code, $body, $retry_after ) = Http_Client::form( $base . $path, array( 'api_key' => $creds['api_key'] ) + $fields );
		return array( $code, trim( $body ), $retry_after );
	}

	public function test( array $creds ): Result {
		list( $code, $body ) = $this->call( $creds, '/api/brands/get-brands.php' );
		$result              = Result::http( $code );
		if ( ! $result->accepted() ) {
			return $result;
		}
		return is_array( json_decode( $body, true, 16 ) ) || 'No brands found' === $body
			? $result : new Result( 'permanent_error', 'sendy_api_error' );
	}

	public function lists( array $creds ): array {
		$brand = Form_Config::id( $creds['brand_id'] ?? 0 );
		if ( ! $brand ) {
			return array();
		}
		list( $code, $body ) = $this->call( $creds, '/api/lists/get-lists.php', array( 'brand_id' => $brand ) );
		$rows                = json_decode( $body, true, 16 );
		return 200 === $code && is_array( $rows ) ? Http_Client::names( $rows ) : array();
	}

	/** Read the real list status. A successful subscribe response can precede opt-in. */
	public function membership( array $creds, Subscriber $subscriber, Target $target ): Result {
		list( $code, $body, $retry_after ) = $this->call(
			$creds,
			'/api/subscribers/subscription-status.php',
			array(
				'email'   => $subscriber->email,
				'list_id' => $target->list_id,
			)
		);
		$result                            = Result::http( $code, true, $retry_after );
		if ( ! $result->accepted() ) {
			return $result;
		}
		return match ( rtrim( $body, '.' ) ) {
			'Subscribed'                                        => new Result( 'already_subscribed' ),
			'Unconfirmed'                                       => new Result( 'pending_confirmation' ),
			'Email does not exist in list' => new Result( 'unlisted' ),
			'Unsubscribed', 'Bounced', 'Soft bounced', 'Complained' => new Result( 'permanent_error', 'suppressed_contact' ),
			default                                             => new Result( 'permanent_error', 'sendy_api_error' ),
		};
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		$membership = $this->membership( $creds, $subscriber, $target );
		if ( 'unlisted' !== $membership->status ) {
			return $membership;
		}
		$fields = array(
			'email'   => $subscriber->email,
			'name'    => $subscriber->first_name,
			'list'    => $target->list_id,
			'boolean' => 'true',
		);
		if ( $target->verified ) {
			$fields['silent'] = 'true';
		}
		list( $code, $body ) = $this->call( $creds, '/subscribe', $fields );
		$result              = Result::http( $code );
		if ( ! $result->accepted() ) {
			return $result;
		}
		if ( 'Already subscribed' === rtrim( $body, '.' ) ) {
			return new Result( 'already_subscribed' );
		}
		if ( ! in_array( $body, array( '1', 'true' ), true ) ) {
			return new Result( 'permanent_error', 'sendy_api_error' );
		}
		$membership = $this->membership( $creds, $subscriber, $target );
		if ( 'already_subscribed' === $membership->status ) {
			return $result;
		}
		return in_array( $membership->status, array( 'unlisted', 'retryable_error', 'pending_confirmation' ), true )
			? new Result( 'pending_confirmation', 'awaiting_membership' ) : $membership;
	}
}
