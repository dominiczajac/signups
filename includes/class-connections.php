<?php
/**
 * Provider discovery and encrypted site connections.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keep credential material out of form configuration and REST responses. */
final class Connections {

	public const OPTION                     = 'tickloom_signups_connections';
	public const SITE_CONFIRMATION          = array( 'mailchimp', 'mailerlite', 'getresponse', 'activecampaign', 'sendy' );
	private const REQUIRE_SITE_CONFIRMATION = array( 'getresponse', 'activecampaign', 'sendy' );

	/** Register core providers and allow trusted site code to add an adapter. */
	public static function providers(): array {
		$builtins = array(
			'mailchimp'      => new Mailchimp(),
			'mailerlite'     => new Mailerlite(),
			'getresponse'    => new Getresponse(),
			'activecampaign' => new Activecampaign(),
			'sendy'          => new Sendy(),
			'brevo'          => new Brevo(),
			'webhook'        => new Webhook(),
		);
		return array_filter(
			(array) apply_filters( 'tickloom_signups_providers', $builtins ),
			static fn( $provider, $id ) => $provider instanceof Provider && is_string( $id ) && $id === $provider->id(),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/** Read connection records containing only encrypted credentials. */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		return array_filter(
			is_array( $raw ) ? $raw : array(),
			static fn( $row, $id ) => is_string( $id ) && preg_match( '/^conn_[a-f0-9]{12}$/D', $id ) && is_array( $row )
				&& is_string( $row['provider'] ?? null ) && is_string( $row['label'] ?? null ) && is_string( $row['sealed'] ?? null ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/** Load credentials for an authenticated settings action or delivery. */
	public static function open( string $id ): array {
		$row      = self::all()[ $id ] ?? array();
		$provider = self::providers()[ $row['provider'] ?? '' ] ?? null;
		$creds    = empty( $row['sealed'] ) ? null : json_decode( Secrets::decrypt( $row['sealed'] ), true, 6 );
		return $provider && is_array( $creds ) && $creds ? array( $provider, $creds ) : array();
	}

	/** Re-encrypt existing connections during the storage upgrade. */
	public static function reseal(): void {
		$rows    = self::all();
		$changed = false;
		foreach ( $rows as &$row ) {
			$plain = str_starts_with( $row['sealed'], 'v1.' ) ? Secrets::decrypt( $row['sealed'] ) : '';
			if ( '' !== $plain ) {
				$row['sealed'] = Secrets::encrypt( $plain );
				$changed       = true;
			}
		}
		unset( $row );
		if ( $changed ) {
			update_option( self::OPTION, $rows, false );
		}
	}

	/** Validate a publishable target without contacting the external service. */
	public static function validate_form( array $config ): void {
		$connection = self::open( $config['connection_id'] );
		if ( ! $connection ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose an available delivery connection before publishing.', 'tickloom-signups' ) );
		}
		list( $provider, $creds ) = $connection;
		$target                   = $config['target'];
		if ( 'webhook' !== $provider->id() && '' === $target['list_id'] ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose or enter the destination list, audience or group ID.', 'tickloom-signups' ) );
		}
		$verify = ! empty( $target['confirm_before_delivery'] );
		if ( $verify && ! in_array( $provider->id(), self::SITE_CONFIRMATION, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Confirmation before delivery needs a supported connection and PHP sodium.', 'tickloom-signups' ) );
		}
		if ( ! $verify && in_array( $provider->id(), self::REQUIRE_SITE_CONFIRMATION, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Enable confirmation before delivery for this connection.', 'tickloom-signups' ) );
		}
		if ( 'activecampaign' === $provider->id() ) {
			$list_id = Form_Config::id( $target['list_id'] );
			if ( ! $list_id || (string) $list_id !== $target['list_id'] ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter a numeric ActiveCampaign list ID.', 'tickloom-signups' ) );
			}
		}
		if ( 'brevo' === $provider->id() && ( ! Form_Config::id( $target['list_id'] ) || ( $target['double_opt_in']
			&& ( empty( $creds['template_id'] ) || empty( $creds['redirection_url'] ) ) ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Brevo needs a numeric list ID. Double opt-in also needs a template and confirmation URL.', 'tickloom-signups' ) );
		}
		if ( ! array_filter( $config['consents'], static fn( $row ) => $row['required'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Add at least one required consent statement before publishing.', 'tickloom-signups' ) );
		}
		$action = $config['success'];
		if ( ( 'redirect' === $action['type'] && ! $action['redirect_url'] )
			|| ( 'coupon' === $action['type'] && ! $action['coupon_text'] )
			|| ( 'download' === $action['type'] && 'attachment' !== get_post_type( $action['download_attachment_id'] ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Complete the selected success action before publishing.', 'tickloom-signups' ) );
		}
		$settings = Settings::get();
		if ( $config['antispam']['turnstile'] && ( '' === $settings['turnstile_key'] || '' === Secrets::decrypt( $settings['turnstile_enc'] ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Add the Turnstile site key and secret in Settings first.', 'tickloom-signups' ) );
		}
	}

	/** Save an encrypted connection and return any new webhook secret to the admin action. */
	public static function save( string $id, string $kind, string $label, array $fields, bool $rotate = false ): array {
		$records  = self::all();
		$previous = $records[ $id ] ?? array();
		$provider = self::providers()[ $kind ] ?? null;
		if ( ! $provider || ( '' !== $id && ( ! $previous || $previous['provider'] !== $kind ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose a supported connection.', 'tickloom-signups' ) );
		}
		if ( '' === $id && count( $records ) >= 30 ) {
			throw new \RuntimeException( esc_html__( 'Delete an unused connection before adding another.', 'tickloom-signups' ) );
		}
		$saved = $previous ? self::open( $id ) : array();
		$creds = $saved[1] ?? array();
		foreach ( $provider->credential_fields() as $key => $unused ) {
			$raw = is_string( $fields[ $key ] ?? null ) && strlen( $fields[ $key ] ) <= 2048 ? trim( $fields[ $key ] ) : '';
			if ( '' !== $raw ) {
				$creds[ $key ] = $raw;
			}
		}
		$secret = '';
		if ( 'webhook' === $kind ) {
			$creds['url'] = Webhook::url( $creds['url'] ?? '' );
			if ( '' === $creds['url'] ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter a public HTTPS webhook URL.', 'tickloom-signups' ) );
			}
			if ( $rotate || empty( $creds['secret'] ) ) {
				$secret          = bin2hex( random_bytes( 32 ) );
				$creds['secret'] = $secret;
			}
		} elseif ( in_array( $kind, array_merge( self::SITE_CONFIRMATION, array( 'brevo' ) ), true ) ) {
			$key = $creds['api_key'] ?? '';
			if ( '' === $key || strlen( $key ) > 1024 || preg_match( '/[\x00-\x20\x7f]/', $key ) || ( 'mailchimp' === $kind && ! Mailchimp::base( $key ) ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter a valid API credential.', 'tickloom-signups' ) );
			}
		}
		if ( in_array( $kind, array( 'activecampaign', 'sendy' ), true ) ) {
			$base = $creds['base_url'] ?? '';
			$base = 'activecampaign' === $kind ? Activecampaign::base( $base ) : Http_Client::https_base( $base );
			if ( '' === $base ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter the HTTPS API URL for this account or installation.', 'tickloom-signups' ) );
			}
			$creds['base_url'] = $base;
		}
		if ( 'sendy' === $kind && ! empty( $creds['brand_id'] ) && ! Form_Config::id( $creds['brand_id'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Enter a numeric Sendy brand ID.', 'tickloom-signups' ) );
		}
		if ( 'brevo' === $kind ) {
			$creds['template_id']     = Form_Config::id( $creds['template_id'] ?? 0 );
			$creds['redirection_url'] = esc_url_raw( $creds['redirection_url'] ?? '', array( 'https' ) );
			if ( $creds['redirection_url'] && ! str_starts_with( $creds['redirection_url'], 'https://' ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter an HTTPS confirmation URL.', 'tickloom-signups' ) );
			}
		}
		$id             = '' !== $id ? $id : 'conn_' . bin2hex( random_bytes( 6 ) );
		$label          = Form_Config::text( $label );
		$records[ $id ] = array(
			'provider' => $kind,
			'label'    => '' !== $label ? $label : $provider->label(),
			'sealed'   => Secrets::encrypt( (string) wp_json_encode( $creds ) ),
			'tail'     => isset( $creds['api_key'] ) ? substr( $creds['api_key'], -4 ) : '',
			'lists'    => $previous['lists'] ?? array(),
		);
		update_option( self::OPTION, $records, false );
		return array( $id, $secret );
	}

	/** Group forms by provider, account scope and destination, independent of API key rotation. */
	public static function destination( Provider $provider, array $creds, string $list_id ): string {
		$scope = match ( $provider->id() ) {
			'mailchimp'      => Mailchimp::base( $creds['api_key'] ?? '' ),
			'activecampaign' => Activecampaign::base( $creds['base_url'] ?? '' ),
			'sendy'          => Http_Client::https_base( $creds['base_url'] ?? '' ),
			default         => '',
		};
		return hash( 'sha256', $provider->id() . '|' . $scope . '|' . $list_id );
	}

	/** Refresh saved list names on explicit admin request. */
	public static function test( string $id ): Result {
		$conn = self::open( $id );
		if ( ! $conn ) {
			return new Result( 'permanent_error', 'unavailable_connection' );
		}
		list( $provider, $creds ) = $conn;
		$result                   = $provider->test( $creds );
		if ( $result->accepted() ) {
			$rows = self::all();
			if ( isset( $rows[ $id ] ) ) {
				$rows[ $id ]['lists'] = Http_Client::names( $provider->lists( $creds ) );
				update_option( self::OPTION, $rows, false );
			}
		}
		return $result;
	}

	/** Delete a site connection. Affected forms report it as unavailable. */
	public static function remove( string $id ): void {
		$rows = self::all();
		unset( $rows[ $id ] );
		update_option( self::OPTION, $rows, false );
	}

	/** Queue an encrypted one-time disclosure for the managing user. */
	public static function remember_secret( string $secret ): string {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::reveal_key( $token ), Secrets::encrypt( $secret ), 120 );
		return $token;
	}

	private static function reveal_key( string $token ): string {
		return 'tickloom_signups_reveal_' . get_current_user_id() . '_' . $token;
	}

	/** Consume a short-lived secret disclosure exactly once. */
	public static function reveal( string $token ): string {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			return '';
		}
		$key    = self::reveal_key( $token );
		$sealed = get_transient( $key );
		return is_string( $sealed ) && delete_transient( $key ) ? Secrets::decrypt( $sealed ) : '';
	}
}
