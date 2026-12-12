<?php
/**
 * Brevo API adapter.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Brevo Contacts API 3.0 with optional double opt-in. */
final class Brevo implements Provider {

	public function id(): string {
		return 'brevo';
	}

	public function label(): string {
		return 'Brevo';
	}

	public function credential_fields(): array {
		return array(
			'api_key'         => __( 'API key', 'tickloom-signups' ),
			'template_id'     => __( 'Double opt-in template ID', 'tickloom-signups' ),
			'redirection_url' => __( 'Double opt-in confirmation URL', 'tickloom-signups' ),
		);
	}

	private function call( array $creds, string $path, string $method = 'GET', ?array $body = null ): array {
		return Http_Client::request( 'https://api.brevo.com/v3' . $path, $method, array( 'api-key' => $creds['api_key'] ), $body );
	}

	public function test( array $creds ): Result {
		return Result::http( $this->call( $creds, '/contacts/lists?limit=1' )[0] );
	}

	public function lists( array $creds ): array {
		$lists = array();
		for ( $offset = 0; $offset < 250; $offset += 50 ) {
			list( $code, $reply ) = $this->call( $creds, '/contacts/lists?limit=50&offset=' . $offset );
			$batch                = 200 === $code ? (array) ( $reply['lists'] ?? array() ) : array();
			$lists                = array_merge( $lists, $batch );
			if ( count( $batch ) < 50 ) {
				break;
			}
		}
		return Http_Client::names( $lists );
	}

	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result {
		$list = Form_Config::id( $target->list_id );
		if ( ! $list ) {
			return new Result( 'permanent_error', 'invalid_list' );
		}
		list( $found, $existing ) = $this->call( $creds, '/contacts/' . rawurlencode( $subscriber->email ) );
		if ( 200 === $found ) {
			if ( ! empty( $existing['emailBlacklisted'] ) ) {
				return new Result( 'permanent_error', 'suppressed_contact' );
			}
			if ( in_array( $list, (array) ( $existing['listIds'] ?? array() ), true ) ) {
				return new Result( 'already_subscribed' );
			}
		} elseif ( 404 !== $found ) {
			return Result::http( $found );
		}
		$body = array( 'email' => $subscriber->email );
		if ( '' !== $subscriber->first_name ) {
			$body['attributes'] = array( 'FIRSTNAME' => $subscriber->first_name );
		}
		if ( $target->double_opt_in ) {
			$template = Form_Config::id( $creds['template_id'] ?? 0 );
			$url      = $creds['redirection_url'] ?? '';
			if ( ! $template || '' === $url ) {
				return new Result( 'permanent_error', 'doi_setup_required' );
			}
			$body  += array(
				'includeListIds' => array( $list ),
				'templateId'     => $template,
				'redirectionUrl' => $url,
			);
			$result = Result::http( $this->call( $creds, '/contacts/doubleOptinConfirmation', 'POST', $body )[0] );
			return $result->accepted() ? new Result( 'pending_confirmation' ) : $result;
		}
		$body += array(
			'listIds'       => array( $list ),
			'updateEnabled' => true,
		);
		return Result::http( $this->call( $creds, '/contacts', 'POST', $body )[0] );
	}
}
