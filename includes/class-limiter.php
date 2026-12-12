<?php
/**
 * Site-local transient rate limits.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Limit both site-wide and per-form attempts per remote address. */
final class Limiter {

	private const WINDOW = 600;

	/** Test and increment the two related limits in one critical section. */
	public static function take( int $form, ?int $now = null ): bool {
		global $wpdb;
		$now ??= time();
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip    = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
		$day   = hash_hmac( 'sha256', gmdate( 'Y-m-d', $now ), Secrets::site_key(), true );
		$hash  = hash_hmac( 'sha256', $ip, $day );
		$key   = 'tickloom_signups_rl_' . $hash;
		$lock  = 'tickloom_signup_limit:' . substr( $hash, 0, 40 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Use a short-lived database lock so concurrent requests cannot bypass transient counters.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return false;
		}
		try {
			$settings = Settings::get();
			$limits   = (array) apply_filters(
				'tickloom_signups_rate_limits',
				array(
					'form' => (int) $settings['form_limit'],
					'site' => (int) $settings['site_limit'],
				),
				$form
			);
			$form_max = min( 300, max( 1, (int) ( $limits['form'] ?? 5 ) ) );
			$site_max = min( 900, max( 1, (int) ( $limits['site'] ?? 30 ) ) );
			$previous = get_transient( $key );
			$counter  = is_array( $previous ) && ( $previous['until'] ?? 0 ) > $now
				? $previous
				: array(
					'until' => $now + self::WINDOW,
					'total' => 0,
					'forms' => array(),
				);
			$visits   = (int) ( $counter['forms'][ $form ] ?? 0 );
			if ( (int) $counter['total'] >= $site_max || $visits >= $form_max ) {
				return false;
			}
			++$counter['total'];
			$counter['forms'][ $form ] = $visits + 1;
			set_transient( $key, $counter, max( 1, $counter['until'] - $now ) );
			return true;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the site-local counter lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
