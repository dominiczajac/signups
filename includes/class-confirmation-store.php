<?php
/**
 * Atomic claims for site-verified signups.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Separate temporary contact data from the submission and consent history. */
final class Confirmation_Store {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tickloom_signups_confirmations';
	}

	public static function install(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				log_id bigint(20) unsigned NOT NULL,
				destination char(64) NOT NULL,
				subject char(64) NOT NULL,
				token_hash char(64) NOT NULL,
				revision char(64) NOT NULL,
				payload text DEFAULT NULL,
				state varchar(24) NOT NULL,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				next_check datetime DEFAULT NULL,
				checks tinyint unsigned NOT NULL DEFAULT 0,
				confirmed_at datetime DEFAULT NULL,
				PRIMARY KEY  (log_id),
				UNIQUE KEY destination_subject (destination,subject),
				UNIQUE KEY token_hash (token_hash),
				KEY next_check (state,next_check),
				KEY subject (subject),
				KEY expires_at (expires_at),
				KEY created_at (created_at)
			) $charset;"
		);
	}

	/** Reserve one verification per address and destination. */
	public static function reserve( int $log_id, string $destination, string $subject, string $token, string $revision, string $payload ): bool {
		global $wpdb;
		$table = self::table();
		$now   = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Allow replacement of an expired link or failed message.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE destination=%s AND subject=%s AND (state IN ('mail_failed','cancelled') OR (state IN ('awaiting_email','retry_delivery') AND expires_at <= %s))",
				$table,
				$destination,
				$subject,
				gmdate( 'Y-m-d H:i:s', $now )
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique key grants one email per destination and subject.
		$count = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (log_id,destination,subject,token_hash,revision,payload,state,created_at,expires_at) VALUES (%d,%s,%s,%s,%s,%s,'awaiting_email',%s,%s)",
				$table,
				$log_id,
				$destination,
				$subject,
				hash( 'sha256', $token ),
				$revision,
				$payload,
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now + 2 * DAY_IN_SECONDS )
			)
		);
		if ( false === $count ) {
			throw new \RuntimeException( 'Could not reserve signup verification.' );
		}
		return 1 === $count;
	}

	/** Find a valid confirmation link. The stored token is a one-way digest. */
	public static function by_token( string $token ): array {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the live bearer-token state.
		return (array) $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash=%s AND expires_at > %s',
				self::table(),
				hash( 'sha256', $token ),
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
	}

	/** Move one row from its expected state. A worker owns the row only on success. */
	public static function transition( int $log_id, string $from, string $to, array $fields = array(), ?int $checks = null ): bool {
		global $wpdb;
		$where = array(
			'log_id' => $log_id,
			'state'  => $from,
		);
		if ( null !== $checks ) {
			$where['checks'] = $checks;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set for a live confirmation or its read-back worker.
		return 1 === $wpdb->update(
			self::table(),
			array( 'state' => $to ) + $fields,
			$where
		);
	}

	/** Update the enrollment and its private report together. */
	public static function complete( int $log_id, string $from, string $state, string $status, string $confirmed_at, string $code ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically complete the enrollment and its report while their subject still matches.
		$count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i c JOIN %i l ON c.log_id=l.id
				SET c.state=%s, c.payload=NULL, c.next_check=NULL, c.confirmed_at=NULLIF(%s,''), l.status=%s, l.last_error=NULLIF(%s,''),
				l.page_url=IF(%s IN ('failed','accepted_unverified'),'',l.page_url)
				WHERE c.log_id=%d AND c.state=%s AND l.status='pending_confirmation' AND c.subject=l.email_hmac AND c.expires_at > %s",
				self::table(),
				Storage::log_table(),
				$state,
				$confirmed_at,
				$status,
				$code,
				$status,
				$log_id,
				$from,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return $count > 0;
	}

	/** Read a bounded batch due for a provider membership check. */
	public static function due(): array {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Each due row is claimed via compare-and-set.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE state IN ('waiting_provider','retry_delivery') AND next_check <= %s AND expires_at > %s ORDER BY next_check LIMIT 5",
				self::table(),
				$now,
				$now
			),
			ARRAY_A
		);
	}

	/** Find the next scheduled read-back for this site. */
	public static function next(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the first outstanding check without surfacing payloads.
		$next = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(next_check) FROM %i WHERE state IN ('waiting_provider','retry_delivery') AND expires_at > %s",
				self::table(),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return $next ? (int) strtotime( $next . ' UTC' ) : 0;
	}

	/** Remove all verification material for a Privacy API match. */
	public static function erase( string $subject ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Revoke pending links and verifications for the erased address.
		return false !== $wpdb->delete( self::table(), array( 'subject' => $subject ), array( '%s' ) );
	}

	/** Read only the contact payload belonging to the matching private log. */
	public static function contact( int $log_id, string $subject ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read by primary key within the verified subject.
		$payload = $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE log_id=%d AND subject=%s', self::table(), $log_id, $subject ) );
		$contact = json_decode( Secrets::decrypt( (string) $payload ), true );
		return is_array( $contact ) ? $contact : array();
	}

	/** Supplement scheduled cleanup on sites that handle signups but miss WP-Cron. */
	public static function maybe_expire(): void {
		if ( false === get_transient( 'tickloom_signups_expiry' ) ) {
			self::expire();
			set_transient( 'tickloom_signups_expiry', 1, HOUR_IN_SECONDS );
		}
	}

	/** Clear expired temporary details without keeping addresses until log retention. */
	public static function expire(): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Close pending reports when the associated link or check expires.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i l JOIN %i c ON c.log_id=l.id SET l.status='accepted_unverified', l.last_error='confirmation_expired', l.page_url=''
				WHERE c.expires_at <= %s AND l.status='pending_confirmation'",
				Storage::log_table(),
				self::table(),
				$now
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expired invitations can be replaced by a later signup.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE state IN ('awaiting_email','retry_delivery') AND expires_at <= %s", self::table(), $now ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear temporary addresses after their verification window.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET payload=NULL, next_check=NULL, state='unverified' WHERE expires_at <= %s AND payload IS NOT NULL", self::table(), $now ) );
	}

	public static function retention( string $cutoff ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Align confirmed-enrollment key retention with submission retention.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $cutoff ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove expired deduplication rows whose short-retention log has been removed.
		$wpdb->query( $wpdb->prepare( 'DELETE c FROM %i c LEFT JOIN %i l ON c.log_id=l.id WHERE l.id IS NULL AND c.expires_at <= %s', self::table(), Storage::log_table(), gmdate( 'Y-m-d H:i:s' ) ) );
	}
}
