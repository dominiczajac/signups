<?php
/**
 * Shared REST and non-JavaScript signup pipeline.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validate, send and acknowledge submissions. */
final class Submit {

	public const API = 'tickloom-signups/v1';

	/** Register the public, deliberately cookieless routes. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( self::class, 'headers' ), 10, 3 );
		add_action( 'admin_post_tickloom_signups_submit', array( self::class, 'fallback' ) );
		add_action( 'admin_post_nopriv_tickloom_signups_submit', array( self::class, 'fallback' ) );
	}

	/** Attach no-store even to WordPress validation errors. */
	public static function headers( \WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
		if ( str_starts_with( $request->get_route(), '/' . self::API . '/' ) ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
		}
		return $response;
	}

	/** Install the token and submission handlers under the plugin namespace. */
	public static function routes(): void {
		register_rest_route(
			self::API,
			'/token',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'get_token' ),
				'args'                => array(
					'form'     => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
						'maximum'  => 9007199254740991,
					),
					'revision' => array(
						'type'      => 'string',
						'pattern'   => '^[a-f0-9]{64}$',
						'maxLength' => 64,
					),
				),
			)
		);
		register_rest_route(
			self::API,
			'/submit',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_submit' ),
			)
		);
	}

	/** Issue tokens for the current form revision, never for stale consent HTML. */
	public static function get_token( \WP_REST_Request $request ): \WP_REST_Response {
		$id     = Form_Config::id( $request['form'] );
		$config = Forms::published( $id );
		if ( ! $config ) {
			return new \WP_REST_Response( self::error( 'unavailable' ), 404 );
		}
		$revision = Form_Config::revision( $config );
		if ( isset( $request['revision'] ) && $request['revision'] !== $revision ) {
			return new \WP_REST_Response( self::error( 'stale_form' ), 409 );
		}
		$now = time();
		return new \WP_REST_Response(
			array(
				'token'        => Token::issue( $id, $revision, $now ),
				'issued_at'    => $now,
				'min_seconds'  => $config['antispam']['min_seconds'],
				'page_context' => self::needs_page_context( $config ),
			)
		);
	}

	/** Handle JSON submissions and same-origin browser requests. */
	public static function rest_submit( \WP_REST_Request $request ): \WP_REST_Response {
		$origin = $request->get_header( 'origin' );
		if ( ( null !== $origin && '' === Settings::same_site( $origin ) ) || strlen( $request->get_body() ) > 16384 ) {
			return new \WP_REST_Response( self::error( 'invalid_request' ), 400 );
		}
		$data                          = $request->get_json_params();
		$result                        = self::run( is_array( $data ) ? $data : array(), false );
		$opts                          = Settings::get();
		$result['remember_subscriber'] = (bool) $opts['remember_subscriber'];
		$result['data_layer']          = (bool) $opts['data_layer'];
		$status                        = 'error' !== $result['status'] ? 200 : match ( $result['code'] ) {
			'rate_limited' => 429,
			'unavailable'  => 404,
			'stale_form', 'in_progress' => 409,
			'expired_token' => 403,
			default         => 422,
		};
		return new \WP_REST_Response( $result, $status );
	}

	private static function needs_page_context( array $config ): bool {
		$settings = Settings::get();
		$provider = Connections::all()[ $config['connection_id'] ]['provider'] ?? '';
		return $settings['store_page_context'] || ( $settings['webhook_page_context'] && 'webhook' === $provider );
	}

	/** Return only translated code-owned messages. */
	public static function error( string $code ): array {
		$message = match ( $code ) {
			'invalid_email'      => __( 'Enter a valid email address.', 'tickloom-signups' ),
			'name_required'      => __( 'Enter your first name.', 'tickloom-signups' ),
			'consent_required'   => __( 'Check each required consent to continue.', 'tickloom-signups' ),
			'expired_token', 'stale_form' => __( 'Refresh the page and try again. This form may have changed.', 'tickloom-signups' ),
			'rate_limited'       => __( 'Too many attempts. Try again later.', 'tickloom-signups' ),
			'unavailable'        => __( 'This signup form is unavailable.', 'tickloom-signups' ),
			'in_progress'        => __( 'Your request is still being processed. Try again shortly.', 'tickloom-signups' ),
			'too_early'          => __( 'Please wait a moment and try again.', 'tickloom-signups' ),
			'verification'       => __( 'Complete the verification and try again.', 'tickloom-signups' ),
			default              => __( 'The signup could not be completed. Try again in a moment.', 'tickloom-signups' ),
		};
		return array(
			'status'          => 'error',
			'code'            => $code,
			'message'         => $message,
			'action'          => array( 'type' => 'message' ),
			'close_container' => false,
		);
	}

	/** Make a consistent public acknowledgement for new and existing contacts. */
	public static function success( array $config, bool $pending ): array {
		$entry = $config['success'];
		$type  = $entry['type'];
		if ( $pending && ! empty( $config['target']['confirm_before_delivery'] ) ) {
			$type = 'message';
		}
		$action = array( 'type' => $type );
		if ( 'redirect' === $type ) {
			$action['url'] = $entry['redirect_url'];
		} elseif ( 'download' === $type ) {
			$url    = wp_get_attachment_url( $entry['download_attachment_id'] );
			$action = $url ? array(
				'type' => 'download',
				'url'  => esc_url_raw( $url, array( 'https', 'http' ) ),
			) : array( 'type' => 'message' );
		} elseif ( 'coupon' === $type ) {
			$action['coupon'] = $entry['coupon_text'];
		}
		return array(
			'status'          => $pending ? 'pending_confirmation' : 'ok',
			'code'            => $pending ? 'pending_confirmation' : 'subscribed',
			'message'         => $pending ? __( 'Thanks. Check your inbox to confirm your signup.', 'tickloom-signups' ) : $entry['message'],
			'action'          => $action,
			'close_container' => $entry['close_container'],
		);
	}

	/** Use a fresh Cloudflare verification only when the form requires it. */
	private static function turnstile( $token ): bool {
		$settings = Settings::get();
		$secret   = Secrets::decrypt( $settings['turnstile_enc'] );
		if ( ! is_string( $token ) || '' === $token || strlen( $token ) > 2048 || '' === $secret ) {
			return false;
		}
		list( $code, $body ) = Http_Client::request(
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- This is the documented server-side verification API for a separately enabled service.
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			'POST',
			array(),
			array(
				'secret'   => $secret,
				'response' => $token,
			)
		);
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return 200 === $code && true === ( $body['success'] ?? false )
			&& 'tickloom_signup' === ( $body['action'] ?? '' ) && ( $body['hostname'] ?? '' ) === $host;
	}

	/** Check a previously claimed submission before sending to a provider. */
	private static function replay( array $row, string $hmac ): array {
		if ( ! $row || ! hash_equals( $row['email_hmac'], $hmac ) ) {
			return self::error( 'invalid_request' );
		}
		if ( 'queued' === $row['status'] ) {
			return self::error( 'in_progress' );
		}
		$result = json_decode( $row['response_json'] ?? '', true, 8 );
		return is_array( $result ) ? $result : self::error( 'provider_error' );
	}

	/** Accept one signup. All validation also applies to the browser fallback. */
	public static function run( array $data, bool $fallback = false ): array {
		$id     = Form_Config::id( $data['form_id'] ?? 0 );
		$config = Forms::published( $id );
		if ( ! $config ) {
			return self::error( 'unavailable' );
		}
		$revision = Form_Config::revision( $config );
		if ( $fallback ) {
			if ( ( $data['revision'] ?? '' ) !== $revision ) {
				return self::error( 'stale_form' );
			}
			$iat = 0;
		} else {
			$iat = Token::verify( $data['token'] ?? '', $id, $revision );
			if ( ! $iat ) {
				return self::error( 'expired_token' );
			}
		}
		if ( $config['antispam']['honeypot'] && '' !== ( $data['hp'] ?? '' ) ) {
			return self::error( 'invalid_request' );
		}
		if ( $iat && time() - $iat < $config['antispam']['min_seconds'] ) {
			return self::error( 'too_early' );
		}
		if ( ! Limiter::take( $id ) ) {
			return self::error( 'rate_limited' );
		}
		if ( $config['antispam']['turnstile'] && ! self::turnstile( $data['turnstile'] ?? '' ) ) {
			return self::error( 'verification' );
		}
		$mail = $data['email'] ?? '';
		if ( ! is_string( $mail ) || strlen( $mail ) > 254 || ! is_email( trim( $mail ) ) ) {
			return self::error( 'invalid_email' );
		}
		$mail = Secrets::canonical_email( $mail );
		$name = $config['fields']['first_name']['enabled'] ? Form_Config::text( $data['first_name'] ?? '', 100 ) : '';
		if ( $config['fields']['first_name']['required'] && '' === $name ) {
			return self::error( 'name_required' );
		}

		$accepted = array();
		foreach ( $config['consents'] as $row ) {
			$value = $data['consents'][ $row['key'] ] ?? false;
			if ( ! ( true === $value || ( $fallback && '1' === $value ) ) ) {
				if ( $row['required'] ) {
					return self::error( 'consent_required' );
				}
				continue;
			}
			$accepted[] = $row;
		}
		if ( ! $accepted ) {
			return self::error( 'consent_required' );
		}
		$uuid = $fallback ? wp_generate_uuid4() : ( $data['submission_id'] ?? '' );
		if ( ! is_string( $uuid ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) ) {
			return self::error( 'invalid_request' );
		}
		if ( ! Secrets::configured() ) {
			return self::error( 'provider_error' );
		}
		$hmac     = Secrets::email_hmac( $mail );
		$previous = Storage::find( $id, $uuid );
		if ( $previous ) {
			return self::replay( $previous, $hmac );
		}
		$conn = Connections::open( $config['connection_id'] );
		if ( ! $conn ) {
			return self::error( 'provider_error' );
		}
		$source  = $data['source']['type'] ?? 'shortcode';
		$source  = in_array( $source, array( 'block', 'shortcode', 'popup', 'bar', 'auto' ), true ) ? $source : 'shortcode';
		$source  = array(
			'type' => $source,
			'id'   => in_array( $source, array( 'popup', 'bar' ), true ) ? Form_Config::id( $data['source']['id'] ?? 0 ) : 0,
		);
		$confirm = ! empty( $config['target']['confirm_before_delivery'] );
		if ( $confirm && in_array( $source['type'], array( 'popup', 'bar' ), true )
			&& ( ! $source['id'] || ! Token::verify_source( $data['source_ticket'] ?? '', $id, $revision, $source ) ) ) {
			$source = array(
				'type' => 'shortcode',
				'id'   => 0,
			);
		}
		$opts = Settings::get();
		$page = self::needs_page_context( $config ) ? Settings::page_path( $data['page_url'] ?? '' ) : '';
		try {
			$versions = Storage::consent_versions( $id, $accepted );
			$enc      = ! empty( $opts['local_email'] ) ? Secrets::encrypt( $mail ) : '';
			$log      = Storage::claim(
				array(
					'form'       => $id,
					'uuid'       => $uuid,
					'email_hmac' => $hmac,
					'email_enc'  => $enc,
					'connection' => $config['connection_id'],
					'source'     => $source,
					'versions'   => $versions,
					'page_url'   => $opts['store_page_context'] ? $page : '',
				)
			);
		} catch ( \Throwable $exception ) {
			return self::error( 'provider_error' );
		}
		if ( ! $log ) {
			return self::replay( Storage::find( $id, $uuid ), $hmac );
		}
		$consents = array();
		foreach ( $versions as $key => $version ) {
			$consents[] = array(
				'key'        => $key,
				'version_id' => $version,
			);
		}
		$subscriber = new Subscriber( $mail, $name, $id, $uuid, $consents, $source, $opts['webhook_page_context'] && 'webhook' === $conn[0]->id() ? $page : '', gmdate( 'c' ) );
		if ( $confirm ) {
			$public = self::success( $config, true );
			Storage::finish( $log, 'pending_confirmation', '', $public );
			try {
				Confirmation::invite( $log, $hmac, $config, $conn, $subscriber );
			} catch ( \Throwable $exception ) {
				Storage::confirmation_result( $log, 'failed', 'confirmation_email_failed' );
			}
			return $public;
		}
		list( $provider, $creds ) = $conn;
		try {
			$result = $provider->subscribe( $creds, $subscriber, Target::from_config( $config['target'] ) );
		} catch ( \Throwable $exception ) {
			$result = new Result( 'retryable_error', 'delivery_error' );
		}
		$public = $result->accepted() ? self::success( $config, 'pending_confirmation' === $result->status ) : self::error( 'provider_error' );
		$error  = preg_match( '/^[a-z0-9_]{1,60}$/D', $result->code ) ? $result->code : '';
		Storage::finish( $log, $result->accepted() ? $result->status : 'failed', $error, $public );
		if ( $result->accepted() ) {
			do_action(
				'tickloom_signups_subscribed',
				$log,
				array(
					'form_id' => $id,
					'status'  => $result->status,
					'source'  => $source,
				)
			);
			if ( 'already_subscribed' !== $result->status ) {
				self::notify( $id );
			}
		}
		return $public;
	}

	/** Send an optional receipt without the subscriber's contact details. */
	public static function notify( int $id ): void {
		$recipient = Settings::get()['notification'];
		if ( ! is_string( $recipient ) || ! is_email( $recipient ) ) {
			return;
		}
		wp_mail(
			$recipient,
			__( 'A Tickloom signup was received', 'tickloom-signups' ),
			sprintf(
				/* translators: %d: form ID. */
				__( 'A signup was received for form #%d. Open Tickloom Signups in WordPress for delivery details.', 'tickloom-signups' ),
				$id
			)
		);
	}

	/** Handle a native browser form with a signed, non-identifying status redirect. */
	public static function fallback(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method ) {
			wp_die( esc_html__( 'This action requires a form submission.', 'tickloom-signups' ), '', array( 'response' => 405 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public form fallback. It checks same-origin, bounded values, a form revision, spam protection, and consent in the shared pipeline.
		$mail    = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? wp_unslash( $_POST['email'] ) : '';
		$id      = isset( $_POST['form_id'] ) && is_string( $_POST['form_id'] ) ? Form_Config::id( wp_unslash( $_POST['form_id'] ) ) : 0;
		$referer = isset( $_POST['return_to'] ) && is_string( $_POST['return_to'] ) ? Settings::same_site( wp_unslash( $_POST['return_to'] ) ) : '';
		$origin  = isset( $_SERVER['HTTP_ORIGIN'] ) && is_string( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$form    = array(
			'form_id'       => $id,
			'email'         => $mail,
			'first_name'    => isset( $_POST['first_name'] ) && is_string( $_POST['first_name'] ) ? wp_unslash( $_POST['first_name'] ) : '',
			'revision'      => isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? wp_unslash( $_POST['revision'] ) : '',
			'hp'            => isset( $_POST['hp'] ) && is_string( $_POST['hp'] ) ? wp_unslash( $_POST['hp'] ) : '',
			'consents'      => isset( $_POST['consents'] ) && is_array( $_POST['consents'] ) ? array_slice( wp_unslash( $_POST['consents'] ), 0, 8, true ) : array(),
			'source'        => array(
				'type' => isset( $_POST['source_type'] ) && is_string( $_POST['source_type'] ) ? wp_unslash( $_POST['source_type'] ) : 'shortcode',
				'id'   => isset( $_POST['source_id'] ) && is_string( $_POST['source_id'] ) ? wp_unslash( $_POST['source_id'] ) : 0,
			),
			'source_ticket' => isset( $_POST['source_ticket'] ) && is_string( $_POST['source_ticket'] ) ? wp_unslash( $_POST['source_ticket'] ) : '',
			'page_url'      => $referer,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result = $origin && '' === Settings::same_site( $origin ) ? self::error( 'invalid_request' ) : self::run( $form, true );
		nocache_headers();
		if ( 'error' !== $result['status'] && 'redirect' === $result['action']['type'] ) {
			wp_safe_redirect( $result['action']['url'], 303 );
			exit;
		}
		$until = time() + 180;
		wp_safe_redirect(
			add_query_arg(
				array(
					'tickloom_signup'  => $result['code'],
					'tickloom_form'    => $id,
					'tickloom_until'   => $until,
					'tickloom_receipt' => Token::receipt( $id, $result['code'], $until ),
				),
				'' !== $referer ? $referer : home_url( '/' )
			),
			303
		);
		exit;
	}
}
