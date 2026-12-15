<?php
/**
 * Optional provider membership lookup contract.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Look up membership after a provider acknowledges an asynchronous add. */
interface Membership_Provider extends Provider {
	public function membership( array $creds, Subscriber $subscriber, Target $target ): Result;
}
