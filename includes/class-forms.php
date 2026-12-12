<?php
/**
 * Private signup posts and their validated configuration.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Store forms behind the dedicated editor. */
final class Forms {

	public const TYPE              = 'tickloom_signup_form';
	public const META              = '_tickloom_signups_config';
	private const MAX_CONFIG_BYTES = 131072;

	/** Register the private editor-backed post type. */
	public static function register(): void {
		register_post_type(
			self::TYPE,
			array(
				'label'               => __( 'Signup forms', 'tickloom-signups' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'can_export'          => false,
				'exclude_from_search' => true,
				'capabilities'        => array_fill_keys(
					array( 'create_posts', 'edit_posts', 'edit_post', 'delete_posts', 'delete_post', 'read_post', 'publish_posts' ),
					'do_not_allow'
				),
			)
		);
	}

	/** Find a form post, optionally only when publicly usable. */
	public static function post( int $id, bool $published = false ): ?\WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && self::TYPE === $post->post_type && ( ! $published || ( 'publish' === $post->post_status && '' === $post->post_password ) ) ? $post : null;
	}

	/** Read the stored configuration. */
	public static function config( int $id ): array {
		$raw = get_post_meta( $id, self::META, true );
		$row = is_string( $raw ) && strlen( $raw ) <= self::MAX_CONFIG_BYTES ? json_decode( $raw, true, 16 ) : null;
		return is_array( $row ) && 1 === ( $row['schema'] ?? 0 ) ? $row : array();
	}

	/** Load a published form for front-end use. */
	public static function published( int $id ): array {
		return self::post( $id, true ) ? self::config( $id ) : array();
	}

	/** List forms for the editor and companion pickers. */
	public static function choices( bool $published = true, int $page = 1 ): array {
		// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded list, paginated in the private forms table.
		$posts = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => $published ? 'publish' : array( 'publish', 'draft' ),
				'has_password'   => false,
				'posts_per_page' => 50,
				'paged'          => max( 1, $page ),
				'orderby'        => 'title ID',
				'order'          => 'ASC',
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$out[ $post->ID ] = $post->post_title;
		}
		return $out;
	}

	/** Persist config before exposing new forms. */
	public static function save( int $id, string $title, string $status, array $config ): int {
		if ( $id && ! self::post( $id ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This signup form is unavailable.', 'tickloom-signups' ) );
		}
		$json = wp_json_encode( $config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_CONFIG_BYTES ) {
			throw new \InvalidArgumentException( esc_html__( 'The form settings exceed the size limit.', 'tickloom-signups' ) );
		}
		$already_published = $id && 'publish' === get_post_status( $id );
		$post_id           = wp_insert_post(
			array(
				'ID'          => $id,
				'post_type'   => self::TYPE,
				'post_title'  => '' !== $title ? $title : __( 'Untitled form', 'tickloom-signups' ),
				'post_status' => $already_published ? $status : 'draft',
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			throw new \RuntimeException( esc_html__( 'The form could not be saved.', 'tickloom-signups' ) );
		}
		if ( ! update_post_meta( $post_id, self::META, wp_slash( $json ) ) && get_post_meta( $post_id, self::META, true ) !== $json ) {
			throw new \RuntimeException( esc_html__( 'The form settings could not be stored.', 'tickloom-signups' ) );
		}
		Storage::consent_versions( (int) $post_id, $config['consents'] );
		if ( ! $already_published && 'publish' === $status && is_wp_error(
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				),
				true
			)
		) ) {
			throw new \RuntimeException( esc_html__( 'The form could not be published.', 'tickloom-signups' ) );
		}
		return (int) $post_id;
	}
}
