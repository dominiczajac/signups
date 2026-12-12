<?php
/**
 * Validated submission data sent to a provider.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Request-local subscriber data. */
final class Subscriber {
	/** Keep the email and first name in request memory. */
	public function __construct(
		public readonly string $email,
		public readonly string $first_name,
		public readonly int $form_id,
		public readonly string $submission_id,
		public readonly array $consents,
		public readonly array $source,
		public readonly string $page_url,
		public readonly string $created_at
	) {}
}
