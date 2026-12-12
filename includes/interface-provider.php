<?php
/**
 * Provider contract.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One destination for a signup. */
interface Provider {
	public function id(): string;
	public function label(): string;
	public function credential_fields(): array;
	public function test( array $creds ): Result;
	public function lists( array $creds ): array;
	public function subscribe( array $creds, Subscriber $subscriber, Target $target ): Result;
}
