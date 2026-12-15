<?php
/**
 * Site-local submission and consent tables.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Own the submission and consent tables. */
final class Storage {

	public const VERSION_OPTION   = 'tickloom_signups_db_version';
	private const PENDING_UPGRADE = 'tickloom_signups_data_upgrade';
	public const CRON             = 'tickloom_signups_daily';
	private const VERSION         = '3';
	public const STATUSES         = array( 'queued', 'subscribed', 'pending_confirmation', 'already_subscribed', 'confirmed', 'accepted_unverified', 'failed', 'erased' );

	/** Submission table for the current site. */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tickloom_signups_log';
	}

	/** Consent archive for the current site. */
	public static function version_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tickloom_signups_consent_versions';
	}

	/** Create tables and schedule retention on this site. */
	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate Tickloom Signups separately on each site.', 'tickloom-signups' ), '', array( 'back_link' => true ) );
		}
		self::upgrade();
		Secrets::site_key();
		Confirmation::schedule();
	}

	/** Clear this site's event on deactivation. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( Confirmation::CHECK );
	}

	/** Apply the current table schema. */
	public static function upgrade(): void {
		$previous = get_option( self::VERSION_OPTION );
		if ( self::VERSION === $previous ) {
			self::ensure_retention();
			self::upgrade_private_data();
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$log      = self::log_table();
		$versions = self::version_table();
		dbDelta(
			"CREATE TABLE $log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL,
				submission_id char(36) NOT NULL,
				created_at datetime NOT NULL,
				status varchar(24) NOT NULL,
				connection_id varchar(32) NOT NULL,
				source_type varchar(16) NOT NULL,
				source_id bigint(20) unsigned DEFAULT NULL,
				email_hmac char(64) NOT NULL,
				email_enc text DEFAULT NULL,
				consent_version_ids varchar(255) NOT NULL,
				page_url varchar(2048) NOT NULL,
				attempts tinyint unsigned NOT NULL,
				next_attempt_at datetime DEFAULT NULL,
				last_error varchar(255) DEFAULT NULL,
				response_json text DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY form_submission (form_id,submission_id),
				KEY form_id (form_id),
				KEY created_at (created_at),
				KEY email_hmac (email_hmac)
			) $charset;"
		);
		dbDelta(
			"CREATE TABLE $versions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL,
				consent_key varchar(32) NOT NULL,
				text_html text NOT NULL,
				text_hash char(64) NOT NULL,
				is_required tinyint unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY form_consent_text (form_id,consent_key,text_hash)
			) $charset;"
		);
		Confirmation_Store::install();
		if ( $previous ) {
			if ( ! Settings::get()['store_page_context'] ) {
				self::clear_page_context();
			}
			update_option( self::PENDING_UPGRADE, true, false );
		}
		update_option( self::VERSION_OPTION, self::VERSION, false );
		self::ensure_retention();
		self::upgrade_private_data();
	}

	private static function ensure_retention(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	private static function upgrade_private_data(): void {
		if ( ! get_option( self::PENDING_UPGRADE ) || ! Secrets::configured() ) {
			return;
		}
		global $wpdb;
		$lock = 'tickloom_signup_upgrade:' . substr( hash( 'sha256', DB_NAME . '|' . self::log_table() ), 0, 40 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize upgrades for this site's tables and options.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return;
		}
		try {
			if ( self::protect_legacy_data() ) {
				delete_option( self::PENDING_UPGRADE );
			}
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the site upgrade lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Move verifiable identities and old ciphertexts without assigning ambiguous legacy hashes. */
	private static function protect_legacy_data(): bool {
		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only legacy ciphertexts in bounded batches.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT l.id,l.email_hmac,l.email_enc,c.payload FROM %i l LEFT JOIN %i c ON c.log_id=l.id
					WHERE l.id > %d AND (l.email_enc LIKE %s OR c.payload LIKE %s) ORDER BY l.id LIMIT 100',
					self::log_table(),
					Confirmation_Store::table(),
					$after,
					'v1.%',
					'v1.%'
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || $wpdb->last_error ) {
				return false;
			}
			$batch = count( $rows );
			foreach ( $rows as $row ) {
				$after         = (int) $row['id'];
				$address       = Secrets::decrypt( (string) $row['email_enc'] );
				$pending       = Secrets::decrypt( (string) $row['payload'] );
				$contact       = json_decode( $pending, true );
				$pending_email = is_string( $contact['email'] ?? null ) ? $contact['email'] : '';
				$email         = '' !== $address ? $address : $pending_email;
				if ( ! is_email( $email ) || ! hash_equals( $row['email_hmac'], hash_hmac( 'sha256', strtolower( trim( $email ) ), Secrets::site_key() ) )
					|| ( null !== $row['payload'] && Secrets::canonical_email( $pending_email ) !== Secrets::canonical_email( $email ) ) ) {
					continue;
				}
				$hash = Secrets::email_hmac( $email );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migrate the matched log and its confirmation together without reviving cleared payloads.
				$result = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i l LEFT JOIN %i c ON c.log_id=l.id SET l.email_hmac=%s,l.email_enc=NULLIF(%s,\'\'),c.subject=%s,c.payload=NULLIF(%s,\'\')
						WHERE l.id=%d AND l.email_hmac=%s AND l.email_enc <=> NULLIF(%s,\'\') AND c.payload <=> NULLIF(%s,\'\')',
						self::log_table(),
						Confirmation_Store::table(),
						$hash,
						'' !== $address && Settings::get()['local_email'] ? Secrets::encrypt( $address ) : '',
						$hash,
						'' !== $pending ? Secrets::encrypt( $pending ) : '',
						$after,
						$row['email_hmac'],
						(string) $row['email_enc'],
						(string) $row['payload']
					)
				);
				if ( false === $result ) {
					return false;
				}
			}
		} while ( 100 === $batch );
		Connections::reseal();
		$settings = Settings::get();
		$secret   = str_starts_with( $settings['turnstile_enc'], 'v1.' ) ? Secrets::decrypt( $settings['turnstile_enc'] ) : '';
		if ( '' !== $secret ) {
			$settings['turnstile_enc'] = Secrets::encrypt( $secret );
			update_option( Settings::OPTION, $settings, false );
		}
		return true;
	}

	/** Reuse the version when an identical statement was already archived. */
	public static function consent_versions( int $form, array $consents ): array {
		global $wpdb;
		$result = array();
		foreach ( $consents as $item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic upsert into a plugin-owned table.
			$ok = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (form_id, consent_key, text_html, text_hash, is_required, created_at) VALUES (%d,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
					self::version_table(),
					$form,
					$item['key'],
					$item['html'],
					hash( 'sha256', ( empty( $item['required'] ) ? "optional\0" : "required\0" ) . $item['html'] ),
					empty( $item['required'] ) ? 0 : 1,
					gmdate( 'Y-m-d H:i:s' )
				)
			);
			if ( false === $ok || ! $wpdb->insert_id ) {
				throw new \RuntimeException( esc_html__( 'The consent record could not be saved.', 'tickloom-signups' ) );
			}
			$result[ $item['key'] ] = (int) $wpdb->insert_id;
		}
		return $result;
	}

	/** Get the log row bound to this form and UUID. */
	public static function find( int $form, string $uuid ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side idempotency must read the live unique row.
		return (array) $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE form_id=%d AND submission_id=%s LIMIT 1', self::log_table(), $form, $uuid ),
			ARRAY_A
		);
	}

	/** Read a private log entry for its confirmation handler. */
	public static function entry( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Load the consent reference of a claimed confirmation.
		return (array) $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', self::log_table(), $id ),
			ARRAY_A
		);
	}

	/** Advance the private report while keeping the masked public replay response. */
	public static function confirmation_result( int $id, string $status, string $code ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A privacy-erased or completed entry cannot be reopened by a delayed result.
		$wpdb->update(
			self::log_table(),
			array(
				'status'     => $status,
				'last_error' => '' === $code ? null : $code,
			) + ( 'failed' === $status || 'accepted_unverified' === $status ? array( 'page_url' => '' ) : array() ),
			array(
				'id'     => $id,
				'status' => 'pending_confirmation',
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/** Claim a UUID before the provider call. */
	public static function claim( array $record ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique key grants one provider call per form and UUID.
		$count = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (form_id,submission_id,created_at,status,connection_id,source_type,source_id,email_hmac,email_enc,consent_version_ids,page_url,attempts) VALUES (%d,%s,%s,'queued',%s,%s,NULLIF(%d,0),%s,NULLIF(%s,''),%s,%s,1)",
				self::log_table(),
				$record['form'],
				$record['uuid'],
				gmdate( 'Y-m-d H:i:s' ),
				$record['connection'],
				$record['source']['type'],
				$record['source']['id'],
				$record['email_hmac'],
				$record['email_enc'],
				implode( ',', $record['versions'] ),
				$record['page_url']
			)
		);
		return 1 === $count ? (int) $wpdb->insert_id : 0;
	}

	/** Store a sanitized provider outcome and the public replay response. */
	public static function finish( int $id, string $status, string $error, array $reply ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Finalize the one newly claimed log row.
		$wpdb->update(
			self::log_table(),
			array(
				'status'        => $status,
				'last_error'    => '' !== $error ? $error : null,
				'response_json' => wp_json_encode( $reply ),
			) + ( 'failed' === $status ? array( 'page_url' => '' ) : array() ),
			array(
				'id'     => $id,
				'status' => 'queued',
			),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/** Build the same allowlisted filters for the log table and export. */
	private static function filters( array $filter ): array {
		$terms  = array( '1=1' );
		$values = array( self::log_table() );
		foreach ( array(
			'form_id'    => '%d',
			'status'     => '%s',
			'email_hmac' => '%s',
		) as $field => $placeholder ) {
			if ( ! empty( $filter[ $field ] ) ) {
				$terms[]  = $field . '=' . $placeholder;
				$values[] = $filter[ $field ];
			}
		}
		if ( ! empty( $filter['from'] ) ) {
			$terms[]  = 'created_at >= %s';
			$values[] = $filter['from'] . ' 00:00:00';
		}
		if ( ! empty( $filter['to'] ) ) {
			$terms[]  = 'created_at <= %s';
			$values[] = $filter['to'] . ' 23:59:59';
		}
		return array( implode( ' AND ', $terms ), $values );
	}

	/** Count the rows matching a private log filter. */
	public static function count( array $filter ): int {
		global $wpdb;
		list( $where, $values ) = self::filters( $filter );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Conditions are fixed SQL fragments. All values are bound by prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, $values ) );
	}

	/** Qualify an admin log visit without reading any subscriber details. */
	public static function has_delivered_signup(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only existence of a successful delivery is needed.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE status IN ('subscribed','confirmed') LIMIT 1", self::log_table() ) );
	}

	/** Load recent rows for the private log table, CSV and Privacy API. */
	public static function rows( array $filter, int $offset, int $limit ): array {
		global $wpdb;
		list( $where, $values ) = self::filters( $filter );
		$values[]               = min( 250, max( 1, $limit ) );
		$values[]               = max( 0, $offset );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Conditions and placeholders are code-owned above. All values are bound.
		$sql = 'SELECT * FROM %i WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Conditions are fixed SQL fragments. All values are bound by prepare().
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Read archived consent statements for an exported row. */
	public static function consent_text( string $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_slice( wp_parse_id_list( explode( ',', $ids ) ), 0, 8 ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An archived statement is read by its primary key.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT consent_key,text_html,is_required FROM %i WHERE id=%d', self::version_table(), $id ), ARRAY_A );
			if ( $row ) {
				$label = null === $row['is_required'] ? '' : ( (int) $row['is_required'] ? __( ' (required)', 'tickloom-signups' ) : __( ' (optional)', 'tickloom-signups' ) );
				$out[] = $row['consent_key'] . $label . ' — ' . wp_strip_all_tags( $row['text_html'] );
			}
		}
		return $out;
	}

	/** Remove the person-linked record while keeping the form's consent wording. */
	public static function erase( int $id, string $hmac ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Erase only the exact Privacy API match.
		return false !== $wpdb->delete(
			self::log_table(),
			array(
				'id'         => $id,
				'email_hmac' => $hmac,
			),
			array( '%d', '%s' )
		);
	}

	/** Remove previously stored addresses when local storage is turned off. */
	public static function clear_email(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit setting change immediately clears all local address ciphertexts.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET email_enc=NULL WHERE email_enc IS NOT NULL', self::log_table() ) );
	}

	/** Remove saved paths when local page context is disabled. */
	public static function clear_page_context(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear this plugin's historical page context.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET page_url='' WHERE page_url<>''", self::log_table() ) );
	}

	/** Apply the site's retention window. */
	public static function retention(): void {
		global $wpdb;
		$days   = max( 1, min( 730, (int) Settings::get()['retention_days'] ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$short  = gmdate( 'Y-m-d H:i:s', time() - min( $days, 7 ) * DAY_IN_SECONDS );
		Confirmation_Store::expire();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete expired plugin rows via the created_at index.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created_at < %s OR (created_at < %s AND status IN ('failed','queued','accepted_unverified'))", self::log_table(), $cutoff, $short ) );
		Confirmation_Store::retention( $cutoff );
		$settings = Settings::get();
		if ( ! $settings['local_email'] ) {
			self::clear_email();
		}
		if ( ! $settings['store_page_context'] ) {
			self::clear_page_context();
		}
	}
}
