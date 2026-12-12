<?php
/**
 * Opt-in site cleanup when the plugin is uninstalled.
 *
 * @package TickloomSignups
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/** Delete site-owned Tickloom Signups data after explicit opt-in. */
function tickloom_signups_clean_site(): void {
	global $wpdb;
	$settings = get_option( 'tickloom_signups_settings', array() );
	wp_clear_scheduled_hook( 'tickloom_signups_daily' );
	wp_clear_scheduled_hook( 'tickloom_signups_verify_membership' );
	if ( empty( $settings['delete_on_uninstall'] ) ) {
		return;
	}
	require_once __DIR__ . '/includes/class-review-state.php';
	\Tickloom\Signups\Review_State::clean();
	do {
		// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded uninstall pass.
		$ids = get_posts(
			array(
				'post_type'      => 'tickloom_signup_form',
				'post_status'    => array( 'publish', 'draft', 'trash' ),
				'fields'         => 'ids',
				'posts_per_page' => 100,
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
		$batch = count( $ids );
	} while ( 100 === $batch );
	foreach ( array( 'tickloom_signups_log', 'tickloom_signups_consent_versions', 'tickloom_signups_confirmations' ) as $suffix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop only this site's plugin-owned tables after explicit cleanup opt-in.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix ) );
	}
	foreach ( array( 'settings', 'db_version', 'secret', 'connections', 'data_upgrade' ) as $suffix ) {
		delete_option( 'tickloom_signups_' . $suffix );
	}
	delete_transient( 'tickloom_signups_expiry' );
	foreach ( array( 'rl', 'reveal', 'flash' ) as $suffix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall-only enumeration of this plugin's transient keys for deletion through WordPress.
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_tickloom_signups_' . $suffix . '_' ) . '%' ) );
		foreach ( $keys as $key ) {
			delete_transient( substr( $key, strlen( '_transient_' ) ) );
		}
	}
}

/** Apply the site-specific setting when WordPress uninstalls the plugin. */
function tickloom_signups_clean_installation(): void {
	if ( ! is_multisite() ) {
		tickloom_signups_clean_site();
		return;
	}
	$offset = 0;
	do {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $offset,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			tickloom_signups_clean_site();
			restore_current_blog();
		}
		$offset += 100;
		$batch   = count( $sites );
	} while ( 100 === $batch );
}

tickloom_signups_clean_installation();
