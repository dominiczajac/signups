<?php
/**
 * Provider results without response bodies or personal information.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A normalized delivery outcome. */
final class Result {

	public const OK = array( 'subscribed', 'pending_confirmation', 'already_subscribed' );

	/** Accept only machine-readable status and error codes. */
	public function __construct( public readonly string $status, public readonly string $code = '' ) {}

	/** Map an HTTP status to the shared contract. */
	public static function http( int $status ): self {
		if ( $status >= 200 && $status < 300 ) {
			return new self( 'subscribed' );
		}
		if ( 0 === $status || 429 === $status || $status >= 500 ) {
			return new self( 'retryable_error', $status ? 'http_' . $status : 'network_error' );
		}
		return new self( 'permanent_error', 'http_' . $status );
	}

	/** Whether the destination acknowledged the submission. */
	public function accepted(): bool {
		return in_array( $this->status, self::OK, true );
	}
}
