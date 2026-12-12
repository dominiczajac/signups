<?php
/**
 * MailerLite API adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** MailerLite subscriber and group support. */
final class Mailerlite implements Membership_Provider {

	public function id(): string {
		return 'mailerlite';
	}

	public function label(): string {
		return 'MailerLite';
	}

	public function credential_fields(): array {
		return array( 'api_key' => __( 'API token', 'tickloom-signups' ) );
	}

	private function call( array $creds, string $path, string $method = 'GET', ?array $body = null ): array {
		return Http_Client::request( 'https://connect.mailerlite.com/api' . $path, $method, array( 'Authorization' => 'Bearer ' . $creds['api_key'] ), $body );
	}

	public function test( array $creds ): Result {
		return Result::http( $this->call( $creds, '/groups?limit=1' )[0] );
	}

	public function lists( array $creds ): array {
		list( $code, $response ) = $this->call( $creds, '/groups?limit=100' );
		return 200 === $code ? Http_Client::names( (array) ( $response['data'] ?? array() ) ) : array();
	}

	/** Check exact group membership when the account performs its own opt-in. */
	public function membership( array $creds, Subscriber $subscriber, Target $target ): Result {
		list( $code, $body, $retry_after ) = $this->call( $creds, '/subscribers/' . rawurlencode( $subscriber->email ) );
		if ( 404 === $code ) {
			return new Result( 'unlisted' );
		}
		if ( 200 !== $code ) {
			return Result::http( $code, true, $retry_after );
		}
		$groups = array_map( 'strval', array_column( (array) ( $body['data']['groups'] ?? array() ), 'id' ) );
		if ( ! in_array( $target->list_id, $groups, true ) ) {
			return new Result( 'unlisted' );
		}
		return match ( $body['data']['status'] ?? '' ) {
			'active'      => new Result( 'already_subscribed' ),
			'unconfirmed' => new Result( 'pending_confirmation' ),
			default       => new Result( 'permanent_error', 'suppressed_contact' ),
		};
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		list( $found, $member, $retry_after ) = $this->call( $creds, '/subscribers/' . rawurlencode( $subscriber->email ) );
		if ( 200 === $found ) {
			$existing = $member['data']['status'] ?? '';
			$groups   = array_map( 'strval', array_column( (array) ( $member['data']['groups'] ?? array() ), 'id' ) );
			if ( ! in_array( $existing, array( 'active', 'unconfirmed' ), true ) ) {
				return new Result( 'permanent_error', 'suppressed_contact' );
			}
			if ( in_array( $target->list_id, $groups, true ) ) {
				return new Result( 'unconfirmed' === $existing ? 'pending_confirmation' : 'already_subscribed' );
			}
		} elseif ( 404 !== $found ) {
			return Result::http( $found, true, $retry_after );
		}
		$body = array(
			'email'  => $subscriber->email,
			'groups' => array( $target->list_id ),
		);
		if ( '' !== $subscriber->first_name ) {
			$body['fields'] = array( 'name' => $subscriber->first_name );
		}
		list( $code, $created ) = $this->call( $creds, '/subscribers', 'POST', $body );
		$result                 = Result::http( $code );
		if ( ! $result->accepted() ) {
			return $result;
		}
		return match ( $created['data']['status'] ?? '' ) {
			'active'      => $result,
			'unconfirmed' => new Result( 'pending_confirmation', $target->verified ? 'awaiting_membership' : '' ),
			default       => new Result( 'permanent_error', 'unconfirmed_delivery' ),
		};
	}
}
