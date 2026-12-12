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

	public const VERSION_OPTION = 'tickloom_signups_db_version';
	public const CRON           = 'tickloom_signups_daily';
	private const VERSION       = '2';
	public const STATUSES       = array( 'queued', 'subscribed', 'pending_confirmation', 'already_subscribed', 'confirmed', 'accepted_unverified', 'failed', 'erased' );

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
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
		Confirmation::schedule();
	}

	/** Clear this site's event on deactivation. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( Confirmation::CHECK );
	}

	/** Apply the current table schema. */
	public static function upgrade(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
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
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY form_consent_text (form_id,consent_key,text_hash)
			) $charset;"
		);
		Confirmation_Store::install();
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/** Reuse the version when an identical statement was already archived. */
	public static function consent_versions( int $form, array $consents ): array {
		global $wpdb;
		$result = array();
		foreach ( $consents as $item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic upsert into a plugin-owned table.
			$ok = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (form_id, consent_key, text_html, text_hash, created_at) VALUES (%d,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
					self::version_table(),
					$form,
					$item['key'],
					$item['html'],
					hash( 'sha256', $item['html'] ),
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
			),
			array(
				'id'     => $id,
				'status' => 'pending_confirmation',
			),
			array( '%s', '%s' ),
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
			),
			array(
				'id'     => $id,
				'status' => 'queued',
			),
			array( '%s', '%s', '%s' ),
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
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT consent_key,text_html FROM %i WHERE id=%d', self::version_table(), $id ), ARRAY_A );
			if ( $row ) {
				$out[] = $row['consent_key'] . ' — ' . wp_strip_all_tags( $row['text_html'] );
			}
		}
		return $out;
	}

	/** Preserve consent evidence after removing identifiers and stored result data. */
	public static function erase( int $id, string $hmac ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove identifiable fields from a Privacy API match.
		return 1 === $wpdb->update(
			self::log_table(),
			array(
				'email_hmac'    => '',
				'email_enc'     => null,
				'submission_id' => wp_generate_uuid4(),
				'page_url'      => '',
				'response_json' => null,
				'last_error'    => null,
				'status'        => 'erased',
			),
			array(
				'id'         => $id,
				'email_hmac' => $hmac,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/** Remove previously stored addresses when local storage is turned off. */
	public static function clear_email(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit setting change immediately clears all local address ciphertexts.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET email_enc=NULL WHERE email_enc IS NOT NULL', self::log_table() ) );
	}

	/** Apply the site's retention window. */
	public static function retention(): void {
		global $wpdb;
		$days   = max( 1, min( 730, (int) Settings::get()['retention_days'] ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete expired plugin rows via the created_at index.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::log_table(), $cutoff ) );
		Confirmation_Store::retention( $cutoff );
	}
}
