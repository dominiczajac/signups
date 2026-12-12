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
				esc_html__( 'When you submit a signup form, we send the email address, optional first name and configured signup details to our selected email service or webhook. If the site sends a confirmation link first, these details are temporarily encrypted and sent to the email service after confirmation. The link expires after two days and scheduled cleanup removes expired contact details. We keep a local submission record with the date, delivery status, consent statement version and a keyed email hash. Long-term storage of the encrypted address is optional. The site may remember a submitted form in your browser. If enabled, Cloudflare Turnstile verifies the submission, and our tag manager can receive signup events without names or email addresses. Review the services and retention period configured for this site.', 'tickloom-signups' )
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
		$rows = Storage::rows( array( 'email_hmac' => Secrets::email_hmac( $email ) ), max( 0, $page - 1 ) * 50, 50 );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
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
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < 50,
		);
	}

	/** Remove the local identifying fields and keep the anonymous consent record. */
	public static function erase( string $email ): array {
		$hmac = Secrets::email_hmac( $email );
		Confirmation_Store::erase( $hmac );
		$rows = Storage::rows( array( 'email_hmac' => $hmac ), 0, 50 );
		$done = 0;
		foreach ( $rows as $row ) {
			$done += Storage::erase( (int) $row['id'], $hmac ) ? 1 : 0;
		}
		return array(
			'items_removed'  => $done > 0,
			'items_retained' => $done < count( $rows ),
			'messages'       => array(),
			'done'           => $done < count( $rows ) || count( $rows ) < 50,
		);
	}
}
