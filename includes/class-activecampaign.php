<?php
/**
 * ActiveCampaign API v3 adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Apply list membership after a verified signup. */
final class Activecampaign implements Provider {

	public function id(): string {
		return 'activecampaign';
	}

	public function label(): string {
		return 'ActiveCampaign';
	}

	public function credential_fields(): array {
		return array(
			'base_url' => __( 'Account API URL', 'tickloom-signups' ),
			'api_key'  => __( 'API token', 'tickloom-signups' ),
		);
	}

	/** Accept the documented account API hosts, with or without the API path. */
	public static function base( string $url ): string {
		$base = Http_Client::https_base( $url );
		if ( ! preg_match( '~^https://[a-z0-9][a-z0-9-]*\.api-(?:us1|eu1|au1)\.com(?:/api/3)?$~D', $base ) ) {
			return '';
		}
		return str_ends_with( $base, '/api/3' ) ? $base : $base . '/api/3';
	}

	private function call( array $creds, string $path, string $method = 'GET', ?array $payload = null ): array {
		$base = self::base( $creds['base_url'] ?? '' );
		return '' !== $base ? Http_Client::request( $base . $path, $method, array( 'Api-Token' => $creds['api_key'] ), $payload )
			: array( 400, array(), 0 );
	}

	public function test( array $creds ): Result {
		return Result::http( $this->call( $creds, '/lists?limit=1' )[0] );
	}

	public function lists( array $creds ): array {
		list( $code, $body ) = $this->call( $creds, '/lists?limit=100' );
		return 200 === $code ? Http_Client::names( (array) ( $body['lists'] ?? array() ) ) : array();
	}

	/** Locate the exact address and inspect its membership of the selected list. */
	private function find( array $creds, Subscriber $subscriber, Target $target ): array {
		list( $code, $body, $retry_after ) = $this->call( $creds, '/contacts?email=' . rawurlencode( $subscriber->email ) . '&limit=10' );
		if ( 200 !== $code ) {
			return array( 0, Result::http( $code, true, $retry_after ) );
		}
		foreach ( (array) ( $body['contacts'] ?? array() ) as $contact ) {
			$id = Form_Config::id( $contact['id'] ?? 0 );
			if ( ! $id || 0 !== strcasecmp( (string) ( $contact['email'] ?? '' ), $subscriber->email ) ) {
				continue;
			}
			list( $code, $links, $retry_after ) = $this->call( $creds, '/contacts/' . $id . '/contactLists' );
			if ( 200 !== $code ) {
				return array( $id, Result::http( $code, true, $retry_after ) );
			}
			foreach ( (array) ( $links['contactLists'] ?? array() ) as $link ) {
				if ( (string) ( $link['list'] ?? '' ) === $target->list_id ) {
					return array( $id, self::status( (string) ( $link['status'] ?? '' ) ) );
				}
			}
			return array( $id, new Result( 'unlisted' ) );
		}
		return array( 0, new Result( 'unlisted' ) );
	}

	private static function status( string $status ): Result {
		return match ( $status ) {
			'1'     => new Result( 'already_subscribed' ),
			'0'     => new Result( 'pending_confirmation' ),
			default => new Result( 'permanent_error', 'suppressed_contact' ),
		};
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		$list = Form_Config::id( $target->list_id );
		if ( ! $list || ! $target->verified ) {
			return new Result( 'permanent_error', 'verification_required' );
		}
		list( $id, $membership ) = $this->find( $creds, $subscriber, $target );
		if ( 'unlisted' !== $membership->status ) {
			return $membership;
		}
		if ( ! $id ) {
			$contact = array( 'email' => $subscriber->email );
			if ( '' !== $subscriber->first_name ) {
				$contact['firstName'] = $subscriber->first_name;
			}
			list( $code, $body ) = $this->call( $creds, '/contact/sync', 'POST', array( 'contact' => $contact ) );
			$result              = Result::http( $code );
			if ( ! $result->accepted() ) {
				return $result;
			}
			$id = Form_Config::id( $body['contact']['id'] ?? 0 );
			if ( ! $id ) {
				return new Result( 'permanent_error', 'contact_id_missing' );
			}
		}
		list( $code, $body ) = $this->call(
			$creds,
			'/contactLists',
			'POST',
			array(
				'contactList' => array(
					'list'    => $list,
					'contact' => $id,
					'status'  => 1,
				),
			)
		);
		$result              = Result::http( $code );
		if ( ! $result->accepted() ) {
			return $result;
		}
		$member           = $body['contactList'] ?? array();
		$selected_list    = Form_Config::id( $member['list'] ?? 0 );
		$selected_contact = Form_Config::id( $member['contact'] ?? 0 );
		if ( $selected_list !== $list || $selected_contact !== $id ) {
			return new Result( 'retryable_error', 'membership_unavailable' );
		}
		$status = self::status( (string) ( $member['status'] ?? '' ) );
		return 'already_subscribed' === $status->status ? $result : $status;
	}
}
