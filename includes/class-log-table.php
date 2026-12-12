<?php
/**
 * WordPress list table for signup history.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** View attempted deliveries and recorded consent versions. */
final class Log_Table extends \WP_List_Table {

	private array $filters;

	/** Store the already validated filters. */
	public function __construct( array $filters ) {
		parent::__construct(
			array(
				'singular' => 'signup',
				'plural'   => 'signups',
				'ajax'     => false,
			)
		);
		$this->filters = $filters;
	}

	/** Translate known statuses. */
	public static function status( string $status ): string {
		return match ( $status ) {
			'queued' => __( 'Queued', 'tickloom-signups' ),
			'subscribed' => __( 'Subscribed', 'tickloom-signups' ),
			'pending_confirmation' => __( 'Pending confirmation', 'tickloom-signups' ),
			'already_subscribed' => __( 'Already subscribed', 'tickloom-signups' ),
			'confirmed' => __( 'Confirmed signup', 'tickloom-signups' ),
			'accepted_unverified' => __( 'Accepted, not verified', 'tickloom-signups' ),
			'erased' => __( 'Erased', 'tickloom-signups' ),
			default => __( 'Failed', 'tickloom-signups' ),
		};
	}

	/** Display only the relevant site fields. */
	public function get_columns(): array {
		$fields = array(
			'created_at'          => __( 'Date (UTC)', 'tickloom-signups' ),
			'form_id'             => __( 'Form', 'tickloom-signups' ),
			'status'              => __( 'Delivery status', 'tickloom-signups' ),
			'source'              => __( 'Source', 'tickloom-signups' ),
			'consent_version_ids' => __( 'Consent versions', 'tickloom-signups' ),
			'last_error'          => __( 'Delivery detail', 'tickloom-signups' ),
		);
		if ( ! empty( Settings::get()['local_email'] ) ) {
			$fields['email_enc'] = __( 'Stored email', 'tickloom-signups' );
		}
		return $fields;
	}

	/** Fetch and paginate recent results. */
	public function prepare_items(): void {
		$size                  = 30;
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'created_at' );
		$this->items           = Storage::rows( $this->filters, ( $this->get_pagenum() - 1 ) * $size, $size );
		$this->set_pagination_args(
			array(
				'total_items' => Storage::count( $this->filters ),
				'per_page'    => $size,
			)
		);
	}

	/** Escape values from the private log table. */
	public function column_default( $item, $column_name ): string {
		$value = match ( $column_name ) {
			'status' => self::status( $item['status'] ),
			'source' => $item['source_type'] . ( $item['source_id'] ? ' #' . $item['source_id'] : '' ),
			'email_enc' => ! empty( Settings::get()['local_email'] ) ? Secrets::decrypt( $item['email_enc'] ?? '' ) : '',
			default => $item[ $column_name ] ?? '',
		};
		return esc_html( (string) $value );
	}
}
