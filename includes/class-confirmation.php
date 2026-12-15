<?php
/**
 * Optional site-owned double opt-in and delivery after confirmation.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Issue transactional confirmation links and release the configured action once enrolled. */
final class Confirmation {

	public const CHECK    = 'tickloom_signups_verify_membership';
	private const ACTION  = 'tickloom_signups_confirm';
	private const BACKOFF = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS );

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'serve' ) );
		add_action( self::CHECK, array( self::class, 'check_due' ) );
	}

	/** Reserve before sending the transactional email. Public acceptance stays neutral. */
	public static function invite( int $log_id, string $subject, array $config, array $connection, Subscriber $subscriber ): void {
		Confirmation_Store::maybe_expire();
		list( $provider, $creds ) = $connection;
		if ( ! in_array( $provider->id(), Connections::SITE_CONFIRMATION, true ) ) {
			Storage::confirmation_result( $log_id, 'failed', 'unsupported_confirmation' );
			return;
		}
		$token       = bin2hex( random_bytes( 32 ) );
		$destination = Connections::destination( $provider, $creds, $config['target']['list_id'] );
		$payload     = Secrets::encrypt(
			(string) wp_json_encode(
				array(
					'email'      => $subscriber->email,
					'first_name' => $subscriber->first_name,
				)
			)
		);
		if ( ! Confirmation_Store::reserve( $log_id, $destination, $subject, $token, Form_Config::revision( $config ), $payload ) ) {
			Storage::confirmation_result( $log_id, 'accepted_unverified', 'enrollment_already_claimed' );
			return;
		}
		$link = add_query_arg(
			array(
				'action' => self::ACTION,
				'key'    => $token,
			),
			admin_url( 'admin-post.php' )
		);
		try {
			$sent = wp_mail(
				$subscriber->email,
				__( 'Confirm your signup', 'tickloom-signups' ),
				sprintf(
					/* translators: %s: link to finish confirming a signup. */
					__( "Open this link to confirm your signup. It expires in two days.\n\n%s\n\nIf you did not request this, you can ignore this email.", 'tickloom-signups' ),
					$link
				)
			);
		} catch ( \Throwable $exception ) {
			$sent = false;
		}
		if ( ! $sent ) {
			self::finish( $log_id, 'awaiting_email', 'mail_failed', 'confirmation_email_failed' );
		}
	}

	/** Reload the saved form, bound consent data and original destination. */
	private static function delivery( array $row ): array {
		$entry   = Storage::entry( (int) $row['log_id'] );
		$payload = json_decode( Secrets::decrypt( (string) $row['payload'] ), true, 12 );
		if ( 'pending_confirmation' !== ( $entry['status'] ?? '' ) || ! hash_equals( $row['subject'], $entry['email_hmac'] )
			|| empty( $payload['email'] ) || ! is_email( $payload['email'] ) ) {
			return array();
		}
		$config = Forms::published( (int) $entry['form_id'] );
		if ( empty( $config['target']['confirm_before_delivery'] ) || Form_Config::revision( $config ) !== $row['revision'] ) {
			return array();
		}
		$connection = Connections::open( $entry['connection_id'] );
		if ( ! $connection ) {
			return array();
		}
		list( $provider, $creds ) = $connection;
		$target                   = new Target( $config['target']['list_id'], $config['target']['tags'], false, true );
		if ( ! hash_equals( $row['destination'], Connections::destination( $provider, $creds, $target->list_id ) ) ) {
			return array();
		}
		$subscriber = new Subscriber(
			$payload['email'],
			$payload['first_name'],
			(int) $entry['form_id'],
			$entry['submission_id'],
			array(),
			array(
				'type' => $entry['source_type'],
				'id'   => (int) $entry['source_id'],
			),
			$entry['page_url'],
			gmdate( 'c', (int) strtotime( $entry['created_at'] . ' UTC' ) )
		);
		return array( $provider, $creds, $subscriber, $target );
	}

	/** Consume a verified link for delivery. Subsequent posts only read its status. */
	public static function accept( string $token ): array {
		$row = Confirmation_Store::by_token( $token );
		if ( ! $row ) {
			return array();
		}
		$id = (int) $row['log_id'];
		if ( 'awaiting_email' === $row['state'] && Confirmation_Store::transition( $id, 'awaiting_email', 'sending' ) ) {
			$delivery = self::delivery( $row );
			if ( ! $delivery ) {
				self::finish( $id, 'sending', 'cancelled', 'confirmation_form_changed' );
			} else {
				self::deliver( $row, $delivery );
			}
		}
		return Confirmation_Store::by_token( $token );
	}

	private static function deliver( array $row, array $delivery ): void {
		$id = (int) $row['log_id'];
		list( $provider, $creds, $subscriber, $target ) = $delivery;
		try {
			$result = $provider->subscribe( $creds, $subscriber, $target );
		} catch ( \Throwable $exception ) {
			$result = new Result( 'retryable_error', 'delivery_error' );
		}
		if ( 'retryable_error' === $result->status && $result->before_delivery ) {
			self::defer( $row, 'sending', 'retry_delivery', (int) $row['checks'], $result->retry_after );
			return;
		}
		if ( $provider instanceof Membership_Provider && 'awaiting_membership' === $result->code && 'pending_confirmation' === $result->status ) {
			self::defer( $row, 'sending', 'waiting_provider', 0 );
			return;
		}
		$state = match ( $result->status ) {
			'subscribed'         => 'confirmed',
			'already_subscribed' => 'existing',
			'retryable_error', 'pending_confirmation' => 'unverified',
			default              => 'failed',
		};
		self::finish( $id, 'sending', $state, $result->code );
	}

	/** Retry failed lookups and read membership after an acknowledged import. */
	public static function check_due(): void {
		foreach ( Confirmation_Store::due() as $row ) {
			$id             = (int) $row['log_id'];
			$retry_delivery = 'retry_delivery' === $row['state'];
			$claimed        = $retry_delivery ? 'sending' : 'checking';
			if ( ! Confirmation_Store::transition( $id, $row['state'], $claimed, array(), (int) $row['checks'] ) ) {
				continue;
			}
			$delivery = self::delivery( $row );
			if ( $retry_delivery ) {
				if ( $delivery ) {
					self::deliver( $row, $delivery );
				} else {
					self::finish( $id, 'sending', 'cancelled', 'confirmation_form_changed' );
				}
				continue;
			}
			if ( ! $delivery || ! ( $delivery[0] instanceof Membership_Provider ) ) {
				self::finish( $id, 'checking', 'unverified', 'membership_unavailable' );
				continue;
			}
			list( $provider, $creds, $subscriber, $target ) = $delivery;
			try {
				$result = $provider->membership( $creds, $subscriber, $target );
			} catch ( \Throwable $exception ) {
				$result = new Result( 'retryable_error', 'membership_unavailable' );
			}
			if ( 'already_subscribed' === $result->status ) {
				self::finish( $id, 'checking', 'confirmed' );
			} elseif ( 'permanent_error' === $result->status ) {
				self::finish( $id, 'checking', 'unverified', $result->code );
			} else {
				self::defer( $row, 'checking', 'waiting_provider', (int) $row['checks'], $result->retry_after );
			}
		}
		self::schedule();
	}

	/** Enqueue a known-safe retry or an exact membership read-back. */
	private static function defer( array $row, string $from, string $to, int $checks, int $retry_after = 0 ): void {
		$id   = (int) $row['log_id'];
		$next = isset( self::BACKOFF[ $checks ] ) ? time() + max( self::BACKOFF[ $checks ], $retry_after ) : 0;
		if ( ! $next || $next >= strtotime( $row['expires_at'] . ' UTC' ) ) {
			if ( 'retry_delivery' === $to ) {
				self::finish( $id, $from, 'cancelled', 'delivery_preflight_unavailable' );
			} else {
				self::finish( $id, $from, 'unverified', 'membership_unavailable' );
			}
			return;
		}
		Confirmation_Store::transition(
			$id,
			$from,
			$to,
			array(
				'checks'     => $checks + 1,
				'next_check' => gmdate( 'Y-m-d H:i:s', $next ),
			)
		);
		self::schedule();
	}

	/** Restore the next provider check, including after reactivation. */
	public static function schedule(): void {
		$next = Confirmation_Store::next();
		if ( ! $next ) {
			return;
		}
		$pending = wp_next_scheduled( self::CHECK );
		if ( $pending && $pending <= $next ) {
			return;
		}
		if ( $pending ) {
			wp_unschedule_event( $pending, self::CHECK );
		}
		wp_schedule_single_event( max( time() + 1, $next ), self::CHECK );
	}

	/** Only the process winning this transition can record a new conversion. */
	private static function finish( int $id, string $from, string $state, string $code = '' ): void {
		$at     = time();
		$status = match ( $state ) {
			'confirmed'  => 'confirmed',
			'existing'   => 'already_subscribed',
			'unverified' => 'accepted_unverified',
			default      => 'failed',
		};
		$code = preg_match( '/^[a-z0-9_]{1,60}$/D', $code ) ? $code : '';
		$done = Confirmation_Store::complete( $id, $from, $state, $status, 'confirmed' === $state ? gmdate( 'Y-m-d H:i:s', $at ) : '', $code );
		if ( ! $done || 'confirmed' !== $state ) {
			return;
		}
		$entry = Storage::entry( $id );
		if ( 'confirmed' === ( $entry['status'] ?? '' ) ) {
			do_action(
				'tickloom_signups_confirmed',
				hash_hmac( 'sha256', 'confirmed:' . $id, Secrets::site_key() ),
				array(
					'log_id'       => $id,
					'form_id'      => (int) $entry['form_id'],
					'source'       => array(
						'type' => $entry['source_type'],
						'id'   => (int) $entry['source_id'],
					),
					'confirmed_at' => $at,
				)
			);
			Submit::notify( (int) $entry['form_id'] );
		}
	}

	/** Display a cookieless confirmation page. Prefetching GET cannot enroll a contact. */
	public static function serve(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The opaque mail link authorizes the public POST. Match the entire bearer token.
		$values = 'post' === $method ? $_POST : $_GET;
		$token  = isset( $values['key'] ) && is_string( $values['key'] ) ? wp_unslash( $values['key'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		if ( ! in_array( $method, array( 'get', 'post' ), true ) ) {
			status_header( 405 );
			exit;
		}
		Confirmation_Store::maybe_expire();
		$row             = 'post' === $method ? self::accept( $token ) : Confirmation_Store::by_token( $token );
		$message         = __( 'This signup link is unavailable or has expired.', 'tickloom-signups' );
		$retry           = false;
		$action          = array( 'type' => 'message' );
		$subscriber_form = 0;
		if ( $row && 'get' === $method ) {
			$message = __( 'Continue to confirm your signup or view the result.', 'tickloom-signups' );
			$retry   = true;
		} elseif ( 'confirmed' === ( $row['state'] ?? '' ) ) {
			$entry  = Storage::entry( (int) $row['log_id'] );
			$config = Forms::published( (int) ( $entry['form_id'] ?? 0 ) );
			if ( 'confirmed' === ( $entry['status'] ?? '' ) && $config && Form_Config::revision( $config ) === $row['revision'] ) {
				$reply           = Submit::success( $config, false );
				$message         = $reply['message'];
				$action          = $reply['action'];
				$subscriber_form = (int) $entry['form_id'];
			}
		} elseif ( 'existing' === ( $row['state'] ?? '' ) ) {
			$message = __( 'Your email has been verified.', 'tickloom-signups' );
			$entry   = Storage::entry( (int) $row['log_id'] );
			if ( 'already_subscribed' === ( $entry['status'] ?? '' ) ) {
				$subscriber_form = (int) $entry['form_id'];
			}
		} elseif ( in_array( $row['state'] ?? '', array( 'waiting_provider', 'retry_delivery', 'checking', 'sending' ), true ) ) {
			$message = __( 'Your email is verified. Return to this link to check your signup after the email service completes it.', 'tickloom-signups' );
			$retry   = true;
		} elseif ( 'unverified' === ( $row['state'] ?? '' ) ) {
			$message = __( 'Your email is verified. The site could not verify the signup with its email service.', 'tickloom-signups' );
		} elseif ( 'cancelled' === ( $row['state'] ?? '' ) ) {
			$message = __( 'This signup form has changed. Open the original page and submit the current form.', 'tickloom-signups' );
		}
		$destination = 'redirect' === $action['type'] ? Settings::same_site( $action['url'] ?? '' ) : '';
		$title       = __( 'Confirm your signup', 'tickloom-signups' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo esc_html( $title ); ?></title>
			<?php if ( '' !== $destination ) : ?>
				<noscript><meta http-equiv="refresh" content="<?php echo esc_attr( '0;url=' . $destination ); ?>"></noscript>
			<?php endif; ?>
		</head>
		<body>
		<main <?php if ( $subscriber_form ) : ?>
			data-tickloom-confirmed-form="<?php echo esc_attr( (string) $subscriber_form ); ?>"
				data-remember-subscriber="<?php echo Settings::get()['remember_subscriber'] ? '1' : '0'; ?>"
			data-redirect-to="<?php echo esc_url( $destination ); ?>"
		<?php endif; ?>>
			<h1><?php echo esc_html( $title ); ?></h1>
			<p role="status"><?php echo esc_html( $message ); ?></p>
			<?php if ( $retry ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="key" value="<?php echo esc_attr( $token ); ?>">
					<button type="submit"><?php esc_html_e( 'Continue', 'tickloom-signups' ); ?></button>
				</form>
			<?php elseif ( 'coupon' === $action['type'] ) : ?>
				<p><code><?php echo esc_html( $action['coupon'] ); ?></code></p>
			<?php elseif ( 'download' === $action['type'] ) : ?>
				<p><a href="<?php echo esc_url( $action['url'] ); ?>"><?php esc_html_e( 'Download your file', 'tickloom-signups' ); ?></a></p>
			<?php elseif ( '' !== $destination ) : ?>
				<p><a href="<?php echo esc_url( $destination ); ?>"><?php esc_html_e( 'Continue', 'tickloom-signups' ); ?></a></p>
			<?php endif; ?>
		</main>
		<?php
		if ( $subscriber_form ) {
			wp_print_scripts( array( SLUG ) );
		}
		?>
		</body>
		</html>
		<?php
		exit;
	}
}
