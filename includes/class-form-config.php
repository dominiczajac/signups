<?php
/**
 * Validate form configuration and derive its public revision.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Canonical configuration for every form entry point. */
final class Form_Config {

	/** Default configuration for new forms. */
	public static function defaults(): array {
		return array(
			'schema'        => 1,
			'fields'        => array(
				'email'      => array(
					'label'       => __( 'Email', 'tickloom-signups' ),
					'placeholder' => '',
				),
				'first_name' => array(
					'enabled'  => false,
					'required' => false,
					'label'    => __( 'First name', 'tickloom-signups' ),
				),
			),
			'button_label'  => __( 'Subscribe', 'tickloom-signups' ),
			'layout'        => 'stacked',
			'consents'      => array(
				array(
					'key'      => 'newsletter',
					'required' => true,
					'html'     => __( 'I agree to receive the newsletter.', 'tickloom-signups' ),
				),
			),
			'connection_id' => '',
			'target'        => array(
				'list_id'       => '',
				'tags'          => array(),
				'double_opt_in' => true,
			),
			'source_tags'   => array(
				'enabled'  => false,
				'template' => 'tickloom-{source_type}-{source_id}',
			),
			'success'       => array(
				'type'                   => 'message',
				'message'                => __( 'Thanks for signing up. Check your inbox for the next step.', 'tickloom-signups' ),
				'redirect_url'           => '',
				'download_attachment_id' => 0,
				'coupon_text'            => '',
				'close_container'        => true,
			),
			'style'         => array(
				'accent' => '#1a73e8',
				'radius' => 6,
				'text'   => '#111111',
				'bg'     => 'transparent',
			),
			'antispam'      => array(
				'honeypot'    => true,
				'min_seconds' => 3,
				'turnstile'   => false,
			),
		);
	}

	/** Validate a canonical WordPress identifier. */
	public static function id( $value ): int {
		if ( is_string( $value ) && preg_match( '/^[1-9][0-9]{0,15}$/D', $value ) && (string) (int) $value === $value ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value > 0 && $value <= 9007199254740991 ? $value : 0;
	}

	/** Normalize a plain text field. */
	public static function text( $value, int $max = 160 ): string {
		return is_string( $value ) && strlen( $value ) <= $max * 4 ? mb_substr( sanitize_text_field( $value ), 0, $max ) : '';
	}

	/** Use the default when an optional label is blank. */
	private static function label( $input, string $fallback, int $max = 160 ): string {
		$text = self::text( $input, $max );
		return '' === $text ? $fallback : $text;
	}

	/** Read the boolean values emitted by HTML and JSON. */
	public static function enabled( $value ): bool {
		return in_array( $value, array( true, '1', 'on' ), true );
	}

	/** Preserve formatting and safe links in the consent statement. */
	public static function consent_html( string $value ): string {
		return wp_kses(
			$value,
			array(
				'a'      => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
				'strong' => array(),
				'em'     => array(),
			),
			array( 'https', 'http', 'mailto' )
		);
	}

	/** Accept the form editor fields after its capability and nonce checks. */
	public static function create( array $input ): array {
		$base     = self::defaults();
		$out      = $base;
		$email    = $input['fields']['email'] ?? array();
		$name     = $input['fields']['first_name'] ?? array();
		$target   = $input['target'] ?? array();
		$success  = $input['success'] ?? array();
		$style    = $input['style'] ?? array();
		$antispam = $input['antispam'] ?? array();

		$out['fields']['email']      = array(
			'label'       => self::label( $email['label'] ?? '', $base['fields']['email']['label'] ),
			'placeholder' => self::text( $email['placeholder'] ?? '' ),
		);
		$out['fields']['first_name'] = array(
			'enabled'  => self::enabled( $name['enabled'] ?? false ),
			'required' => self::enabled( $name['enabled'] ?? false ) && self::enabled( $name['required'] ?? false ),
			'label'    => self::label( $name['label'] ?? '', $base['fields']['first_name']['label'] ),
		);
		$out['button_label']         = self::label( $input['button_label'] ?? '', $base['button_label'], 80 );
		$out['layout']               = 'inline' === ( $input['layout'] ?? '' ) ? 'inline' : 'stacked';
		$consents                    = array();
		foreach ( array_slice( (array) ( $input['consents'] ?? $base['consents'] ), 0, 8 ) as $row ) {
			$html = is_string( $row['html'] ?? null ) ? $row['html'] : '';
			$key  = is_string( $row['key'] ?? null ) ? $row['key'] : '';
			if ( '' === trim( $html ) && '' === $key ) {
				continue;
			}
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $key ) || isset( $consents[ $key ] ) || strlen( $html ) > 4000 ) {
				throw new \InvalidArgumentException( esc_html__( 'Use a distinct consent key and a statement of up to 4,000 bytes for each consent.', 'tickloom-signups' ) );
			}
			$html = self::consent_html( $html );
			if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter a consent statement.', 'tickloom-signups' ) );
			}
			$consents[ $key ] = array(
				'key'      => $key,
				'required' => self::enabled( $row['required'] ?? false ),
				'html'     => $html,
			);
		}
		$out['consents'] = array_values( $consents );

		$conn = $input['connection_id'] ?? '';
		if ( '' !== $conn && ( ! is_string( $conn ) || ! preg_match( '/^conn_[a-f0-9]{12}$/D', $conn ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose a saved connection.', 'tickloom-signups' ) );
		}
		$out['connection_id'] = $conn;
		$list                 = $target['list_id'] ?? '';
		if ( ! is_string( $list ) || ! preg_match( '/^[A-Za-z0-9_-]{0,64}$/D', $list ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Enter a valid audience, group or list ID.', 'tickloom-signups' ) );
		}
		$tags          = $target['tags'] ?? array();
		$tags          = is_string( $tags ) && strlen( $tags ) <= 2400 ? preg_split( '/[,\r\n]+/', $tags ) : (array) $tags;
		$out['target'] = array(
			'list_id'       => $list,
			'tags'          => array_values( array_unique( array_filter( array_map( static fn( $tag ) => self::text( $tag, 80 ), array_slice( $tags, 0, 20 ) ), 'strlen' ) ) ),
			'double_opt_in' => self::enabled( $target['double_opt_in'] ?? false ),
		);
		if ( self::enabled( $target['confirm_before_delivery'] ?? false ) ) {
			$out['target']['confirm_before_delivery'] = true;
		}

		$action         = $success['type'] ?? 'message';
		$out['success'] = array(
			'type'                   => in_array( $action, array( 'message', 'redirect', 'download', 'coupon' ), true ) ? $action : 'message',
			'message'                => self::label( $success['message'] ?? '', $base['success']['message'], 400 ),
			'redirect_url'           => Settings::same_site( $success['redirect_url'] ?? '' ),
			'download_attachment_id' => self::id( $success['download_attachment_id'] ?? 0 ),
			'coupon_text'            => self::text( $success['coupon_text'] ?? '', 100 ),
			'close_container'        => self::enabled( $success['close_container'] ?? false ),
		);
		foreach ( array( 'accent', 'text', 'bg' ) as $field ) {
			$color                  = self::text( $style[ $field ] ?? '', 12 );
			$hex                    = sanitize_hex_color( $color );
			$out['style'][ $field ] = $hex ? $hex : $base['style'][ $field ];
		}
		$out['style']['radius'] = min( 48, max( 0, absint( $style['radius'] ?? 6 ) ) );
		$out['antispam']        = array(
			'honeypot'    => self::enabled( $antispam['honeypot'] ?? false ),
			'min_seconds' => min( 30, max( 0, absint( $antispam['min_seconds'] ?? 3 ) ) ),
			'turnstile'   => self::enabled( $antispam['turnstile'] ?? false ),
		);
		return $out;
	}

	/** Bind cached HTML and submission tokens to the exact saved form. */
	public static function revision( array $config ): string {
		return hash( 'sha256', (string) wp_json_encode( $config ) );
	}
}
