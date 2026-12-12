<?php
/**
 * Configured delivery target.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Audience, group or list selection. */
final class Target {
	/** Read a site's selected target. */
	public function __construct(
		public readonly string $list_id,
		public readonly array $tags,
		public readonly bool $double_opt_in,
		public readonly bool $verified = false
	) {}

	/** Build the provider target from saved form settings. */
	public static function from_config( array $config ): self {
		return new self( $config['list_id'], $config['tags'], $config['double_opt_in'] );
	}
}
