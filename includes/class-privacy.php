<?php
/**
 * WordPress Privacy API hooks.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Export and erase site-owned signup data. */
final class Privacy {

	/** Hook into WordPress privacy requests. */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy' ) );
	}

	/** Recommend wording that reflects the configured data flow. */
	public static function policy(): void {
		wp_add_privacy_policy_content(
			'Tickloom Signups',
			wpautop(
				esc_html__( 'When you submit a signup form, our selected email service or webhook receives your email address and any enabled fields. A site confirmation uses our email delivery service and temporarily stores encrypted contact details. Its link expires after two days. The local log holds a keyed email hash, consent version, time and delivery details. The default log retention is 90 days, with failed attempts kept up to seven days. Scheduled cleanup enforces retention. Spam prevention uses a daily keyed hash of the network address for a ten-minute limit. The plugin does not retain the raw IP. The site can opt in to keeping an encrypted address, saving or sharing the page path, enabling Cloudflare Turnstile, or exposing an event without e-mail or name to its tag manager. If enabled, this browser can remember a successful signup for 30 days to hide related promotions. You can clear it in your browser’s site data settings. Privacy Tools cover records held by this site. Contact our site to ask about data held by the configured services.', 'tickloom-signups' )
			)
		);
	}

	/** Add the exporter to the site Privacy Tools. */
	public static function exporters( array $exporters ): array {
		$exporters[ SLUG ] = array(
			'exporter_friendly_name' => 'Tickloom Signups',
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/** Add the eraser to the site Privacy Tools. */
	public static function erasers( array $erasers ): array {
		$erasers[ SLUG ] = array(
			'eraser_friendly_name' => 'Tickloom Signups',
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/** Export consent evidence and submission details for the requester. */
	public static function export( string $email, int $page = 1 ): array {
		if ( ! Secrets::configured() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$hmac = Secrets::email_hmac( $email );
		$rows = Storage::rows( array( 'email_hmac' => $hmac ), max( 0, $page - 1 ) * 50, 50 );
		$data = array();
		foreach ( $rows as $row ) {
			$item    = array(
				'group_id'    => SLUG,
				'group_label' => 'Tickloom Signups',
				'item_id'     => 'tickloom-signup-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Form ID', 'tickloom-signups' ),
						'value' => $row['form_id'],
					),
					array(
						'name'  => __( 'Submitted at (UTC)', 'tickloom-signups' ),
						'value' => $row['created_at'],
					),
					array(
						'name'  => __( 'Status', 'tickloom-signups' ),
						'value' => $row['status'],
					),
					array(
						'name'  => __( 'Page', 'tickloom-signups' ),
						'value' => $row['page_url'],
					),
					array(
						'name'  => __( 'Accepted consent statements', 'tickloom-signups' ),
						'value' => implode( "\n", Storage::consent_text( $row['consent_version_ids'] ) ),
					),
					array(
						'name'  => __( 'Source', 'tickloom-signups' ),
						'value' => $row['source_type'] . ( $row['source_id'] ? ' #' . $row['source_id'] : '' ),
					),
				),
			);
			$contact = Confirmation_Store::contact( (int) $row['id'], $hmac );
			$address = Secrets::decrypt( (string) $row['email_enc'] );
			foreach ( array(
				__( 'Email', 'tickloom-signups' )      => $contact['email'] ?? $address,
				__( 'First name', 'tickloom-signups' ) => $contact['first_name'] ?? '',
			) as $label => $value ) {
				if ( is_string( $value ) && '' !== $value ) {
					$item['data'][] = array(
						'name'  => $label,
						'value' => $value,
					);
				}
			}
			$data[] = $item;
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < 50,
		);
	}

	/** Remove the matching local records and revoke outstanding confirmations. */
	public static function erase( string $email ): array {
		$hmac = Secrets::configured() ? Secrets::email_hmac( $email ) : '';
		if ( '' === $hmac || ! Confirmation_Store::erase( $hmac ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'Tickloom Signups could not verify removal of local records. Check the data key and database, then retry.', 'tickloom-signups' ) ),
				'done'           => true,
			);
		}
		$rows = Storage::rows( array( 'email_hmac' => $hmac ), 0, 50 );
		$done = 0;
		foreach ( $rows as $row ) {
			$done += Storage::erase( (int) $row['id'], $hmac ) ? 1 : 0;
		}
		return array(
			'items_removed'  => $done > 0,
			'items_retained' => $done < count( $rows ),
			'messages'       => $done < count( $rows ) ? array( __( 'Some Tickloom Signups records could not be removed. Check the database, then retry.', 'tickloom-signups' ) ) : array(),
			'done'           => $done < count( $rows ) || count( $rows ) < 50,
		);
	}
}
