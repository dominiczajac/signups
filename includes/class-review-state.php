<?php
/**
 * Site-local review preferences and the shared Tickloom review clock.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Match the clock and database lock used by the companion review cards. */
final class Review_State {
	public const KEY     = 'tickloom_signups_review_prompt_v2';
	private const CLOCK  = 'tickloom_review_prompt_clock_v2';
	private const LEGACY = array(
		'tickloom-countdown-timers'        => 'tickloom_ect_review_prompt',
		'tickloom-notification-promo-bars' => 'tickloom_pb_review_prompt',
		'tickloom-popups'                  => 'tickloom_popups_review_prompt',
	);

	private static function read( int $user, string $key, bool $fresh = false ): array {
		global $wpdb;
		$key = $wpdb->get_blog_prefix() . $key;
		if ( $fresh ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current preference while holding the same database lock as the companions.
			$value = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id LIMIT 1', $wpdb->usermeta, $user, $key ) ) );
		} else {
			$value = get_user_meta( $user, $key, true );
		}
		return is_array( $value ) ? $value : array();
	}

	private static function write( int $user, string $key, array $value ): bool {
		return (bool) update_user_option( $user, $key, $value ) || self::read( $user, $key, true ) === $value;
	}

	private static function sqlite(): bool {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
	}

	private static function locked( int $user, int $wait, callable $work ): mixed {
		if ( $user <= 0 || ! defined( 'DB_NAME' ) || self::sqlite() ) {
			return null;
		}
		global $wpdb;
		$key    = 'tickloom_review_' . md5( DB_NAME . '|' . $wpdb->get_blog_prefix() . '|' . $user );
		$errors = $wpdb->suppress_errors( true );
		$owner  = 0;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize reservations across the independent plugins.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d) AS acquired, CONNECTION_ID() AS owner_id', $key, $wait ), ARRAY_A );
			if ( '1' !== (string) ( $row['acquired'] ?? '' ) || empty( $row['owner_id'] ) ) {
				return null;
			}
			$owner = (int) $row['owner_id'];
			wp_cache_delete( $user, 'user_meta' );
			$result = $work( time() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fail closed if WordPress reconnected and lost the lock.
			return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT (CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID())', $owner, $key ) ) ? $result : null;
		} finally {
			if ( $owner ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only the lock acquired by this connection.
				$wpdb->get_var( $wpdb->prepare( 'SELECT IF(CONNECTION_ID() = %d, RELEASE_LOCK(%s), 0)', $owner, $key ) );
			}
			$wpdb->suppress_errors( $errors );
		}
	}

	/** Observe one qualifying visit without storing any subscriber or campaign data. */
	public static function observe_delivery_log(): void {
		$user  = get_current_user_id();
		$state = self::read( $user, self::KEY );
		if ( ! $state && Storage::has_delivered_signup() ) {
			self::locked(
				$user,
				1,
				static function ( int $now ) use ( $user ): void {
					if ( ! self::read( $user, self::KEY, true ) ) {
						self::write( $user, self::KEY, array( 'used_at' => $now ) );
					}
				}
			);
		}
	}

	private static function next_display( array $state, int $now ): int {
		$used = (int) ( $state['used_at'] ?? 0 );
		if ( ! $used || $used > $now - 7 * DAY_IN_SECONDS || ! empty( $state['preference'] ) ) {
			return 0;
		}
		$shown  = (int) ( $state['shown'] ?? 0 );
		$remind = (int) ( $state['remind_at'] ?? 0 );
		return 0 === $shown ? 1 : ( 1 === $shown && $remind && $remind <= $now ? 2 : 0 );
	}

	/** Record the shown card and shared timestamp only when the renderer claims a slot. */
	public static function reserve(): int {
		$user = get_current_user_id();
		if ( ! self::next_display( self::read( $user, self::KEY ), time() ) ) {
			return 0;
		}
		return (int) self::locked(
			$user,
			0,
			static function ( int $now ) use ( $user ): int {
				$state   = self::read( $user, self::KEY, true );
				$display = self::next_display( $state, $now );
				if ( ! $display ) {
					return 0;
				}
				foreach ( self::LEGACY as $key ) {
					$value = get_user_option( $key, $user );
					$value = is_scalar( $value ) ? (string) $value : '';
					$until = str_starts_with( $value, 'dismissed:' ) ? substr( $value, 10 ) : $value;
					if ( ctype_digit( $until ) && (int) $until > $now ) {
						return 0;
					}
				}
				$clock = self::read( $user, self::CLOCK, true );
				$days  = empty( $clock['confirmed'] ) ? 30 : 14;
				if ( (int) ( $clock['last_shown'] ?? 0 ) > $now - $days * DAY_IN_SECONDS ) {
					return 0;
				}
				$next          = $state;
				$next['shown'] = $display;
				if ( ! self::write( $user, self::KEY, $next ) ) {
					return 0;
				}
				$clock['last_shown'] = $now;
				if ( ! self::write( $user, self::CLOCK, $clock ) ) {
					self::write( $user, self::KEY, $state );
					return 0;
				}
				return $display;
			}
		);
	}

	public static function respond( string $choice ): bool {
		$user   = get_current_user_id();
		$change = static function ( int $now ) use ( $user, $choice ): bool {
			$state = self::read( $user, self::KEY, true );
			if ( 'later' === $choice ) {
				if ( 1 !== ( $state['shown'] ?? 0 ) || ! empty( $state['remind_at'] ) || ! empty( $state['preference'] ) ) {
					return true;
				}
				$state['remind_at'] = $now + 30 * DAY_IN_SECONDS;
			} else {
				$state['preference'] = 'already' === $choice || 'reviewed' === ( $state['preference'] ?? '' ) ? 'reviewed' : 'muted';
			}
			if ( ! self::write( $user, self::KEY, $state ) ) {
				return false;
			}
			if ( 'already' === $choice ) {
				$clock = self::read( $user, self::CLOCK, true );
				if ( empty( $clock['confirmed'] ) ) {
					$clock['confirmed'] = true;
					return self::write( $user, self::CLOCK, $clock );
				}
			}
			return true;
		};
		// SQLite cannot reserve a card, so manual actions can run without the shared MySQL lock.
		return $user > 0 && self::sqlite() && 'later' !== $choice ? $change( time() ) : true === self::locked( $user, 1, $change );
	}

	/** Remove owned preferences while retaining the clock for installed companions. */
	public static function clean(): void {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix();
		delete_metadata( 'user', 0, $prefix . self::KEY, '', true );
		// Uninstall runs through wp-admin/includes/plugin.php.
		foreach ( get_plugins() as $plugin ) {
			if ( isset( self::LEGACY[ $plugin['TextDomain'] ?? '' ] ) ) {
				return;
			}
		}
		delete_metadata( 'user', 0, $prefix . self::CLOCK, '', true );
	}
}
