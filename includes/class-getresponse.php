<?php
/**
 * GetResponse API v3 adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Deliver contacts to a GetResponse list, called a campaign in the API. */
final class Getresponse implements Membership_Provider {

	public function id(): string {
		return 'getresponse';
	}

	public function label(): string {
		return 'GetResponse';
	}

	public function credential_fields(): array {
		return array( 'api_key' => __( 'API key', 'tickloom-signups' ) );
	}

	private function call( array $creds, string $path, string $method = 'GET', ?array $payload = null ): array {
		return Http_Client::request(
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Administrator-configured GetResponse API integration.
			'https://api.getresponse.com/v3' . $path,
			$method,
			array( 'X-Auth-Token' => 'api-key ' . $creds['api_key'] ),
			$payload
		);
	}

	public function test( array $creds ): Result {
		return Result::http( $this->call( $creds, '/campaigns?perPage=1' )[0] );
	}

	public function lists( array $creds ): array {
		list( $code, $rows ) = $this->call( $creds, '/campaigns?perPage=100' );
		if ( 200 !== $code ) {
			return array();
		}
		return Http_Client::names(
			array_map(
				static fn( $row ) => array(
					'id'   => $row['campaignId'] ?? '',
					'name' => $row['name'] ?? '',
				),
				$rows
			)
		);
	}

	/** Read membership in the exact list, including after an asynchronous import. */
	public function membership( array $creds, Subscriber $subscriber, Target $target ): Result {
		$filters                           = array(
			'query[email]'      => $subscriber->email,
			'query[campaignId]' => $target->list_id,
			'perPage'           => 10,
		);
		list( $code, $rows, $retry_after ) = $this->call( $creds, '/contacts?' . http_build_query( $filters ) );
		if ( 200 !== $code ) {
			return Result::http( $code, true, $retry_after );
		}
		foreach ( $rows as $row ) {
			if ( ( $row['campaign']['campaignId'] ?? '' ) === $target->list_id
				&& 0 === strcasecmp( (string) ( $row['email'] ?? '' ), $subscriber->email ) ) {
				return new Result( 'already_subscribed' );
			}
		}
		return new Result( 'unlisted' );
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		$membership = $this->membership( $creds, $subscriber, $target );
		if ( 'unlisted' !== $membership->status ) {
			return $membership;
		}
		$body = array(
			'email'    => $subscriber->email,
			'campaign' => array( 'campaignId' => $target->list_id ),
		);
		if ( '' !== $subscriber->first_name ) {
			$body['name'] = $subscriber->first_name;
		}
		$code = $this->call( $creds, '/contacts', 'POST', $body )[0];
		if ( 409 === $code ) {
			$membership = $this->membership( $creds, $subscriber, $target );
			if ( 'retryable_error' === $membership->status ) {
				// This lookup follows a write. A temporary read error must not replay delivery.
				return new Result( $membership->status, $membership->code );
			}
			return 'unlisted' === $membership->status ? Result::http( $code ) : $membership;
		}
		$result = Result::http( $code );
		return $result->accepted() ? new Result( 'pending_confirmation', 'awaiting_membership' ) : $result;
	}
}
