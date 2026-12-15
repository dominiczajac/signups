<?php
/**
 * Tickloom companion banners, editor navigation and review card.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-review-state.php';

/** Present shared suite controls on the Signups screens. */
final class Admin_Suite {
	private const REVIEW_ACTION = 'tickloom_signups_review_prompt_v2';
	private const REVIEW_URL    = 'https://wordpress.org/support/plugin/tickloom-signups/reviews/#new-post';

	public static function register(): void {
		add_action( 'admin_post_' . self::REVIEW_ACTION, array( self::class, 'review_response' ) );
	}

	public static function tabs( array $tabs ): void {
		?>
		<div class="tickloom-edit-tabs" data-tickloom-edit-tabs hidden>
			<div class="tickloom-edit-tabs-list" data-tickloom-tablist aria-label="<?php esc_attr_e( 'Editor sections', 'tickloom-signups' ); ?>">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<button id="<?php echo esc_attr( $id . '-tab' ); ?>" type="button" data-panel="<?php echo esc_attr( $id ); ?>" aria-controls="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></button>
				<?php endforeach; ?>
			</div>
			<button type="button" class="button" data-tickloom-show-all aria-pressed="false"><?php esc_html_e( 'Show all sections', 'tickloom-signups' ); ?></button>
		</div>
		<?php
	}

	public static function companions(): void {
		$plugins = array(
			'tickloom-countdown-timers'        => array( 'Tickloom Countdown Timers', 'email-countdown-timer.php', 'tickloom-timers', 'manage_options', 'EMAIL_COUNTDOWN_TIMER_VERSION' ),
			'tickloom-notification-promo-bars' => array( 'Tickloom Notification & Promo Bars', 'tickloom-notification-promo-bars.php', 'tickloom-notification-promo-bars', 'manage_tickloom_bars', 'Tickloom\\PromoBars\\VERSION' ),
			'tickloom-popups'                  => array( 'Tickloom Popups', 'tickloom-popups.php', 'tickloom-popups', 'manage_tickloom_popups', 'Tickloom\\Popups\\VERSION' ),
		);
		?>
		<section class="tickloom-signups-card tickloom-companions" aria-labelledby="tickloom-companions-title">
			<h2 id="tickloom-companions-title"><?php esc_html_e( 'Other Tickloom plugins', 'tickloom-signups' ); ?></h2>
			<ul class="tickloom-companions-list">
				<?php
				foreach ( $plugins as $slug => list( $name, $entry, $menu, $capability, $version ) ) :
					$file      = $slug . '/' . $entry;
					$active    = defined( $version ) || is_plugin_active( $file );
					$installed = $active || is_file( WP_PLUGIN_DIR . '/' . $file );
					$url       = 'https://wordpress.org/plugins/' . $slug . '/';
					/* translators: %s: companion plugin name. */
					$label = sprintf( __( 'View %s on WordPress.org', 'tickloom-signups' ), $name );
					if ( $active && current_user_can( $capability ) ) {
						$url = add_query_arg( 'page', $menu, admin_url( 'admin.php' ) );
						/* translators: %s: companion plugin name. */
						$label = sprintf( __( 'Open %s', 'tickloom-signups' ), $name );
					} elseif ( $installed && current_user_can( 'activate_plugins' ) ) {
						$url = add_query_arg( 's', $name, is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
						/* translators: %s: companion plugin name. */
						$label = sprintf( __( 'Manage %s in WordPress', 'tickloom-signups' ), $name );
					} elseif ( ! $installed && current_user_can( 'install_plugins' ) ) {
						$installer = is_multisite() ? network_admin_url( 'update.php' ) : admin_url( 'update.php' );
						$url       = wp_nonce_url(
							add_query_arg(
								array(
									'action' => 'install-plugin',
									'plugin' => $slug,
								),
								$installer
							),
							'install-plugin_' . $slug
						);
						/* translators: %s: companion plugin name. */
						$label = sprintf( __( 'Install %s', 'tickloom-signups' ), $name );
					}
					?>
					<li class="tickloom-companion">
						<a class="tickloom-companion-link" href="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" title="<?php echo esc_attr( $label ); ?>" referrerpolicy="no-referrer">
							<img src="<?php echo esc_url( plugins_url( 'assets/companions/' . $slug . '.webp', FILE ) ); ?>" alt="" decoding="async" loading="lazy" width="640" height="640">
						</a>
						<div class="tickloom-companion-info">
							<strong><?php echo esc_html( $name ); ?></strong>
							<span class="tickloom-companion-status <?php echo $active ? 'tickloom-companion-status--active' : 'tickloom-companion-status--inactive'; ?>"><?php echo $active ? esc_html__( 'Active', 'tickloom-signups' ) : esc_html__( 'Inactive', 'tickloom-signups' ); ?></span>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	private static function can_review(): bool {
		return Admin::allowed() && current_user_can( 'manage_options' ) && ! is_network_admin() && ! is_user_admin();
	}

	private static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	}

	public static function observe_delivery_log(): void {
		if ( self::can_review() && 'get' === self::method() ) {
			Review_State::observe_delivery_log();
		}
	}

	public static function review_response(): void {
		if ( ! self::can_review() || 'post' !== self::method() ) {
			wp_die( esc_html__( 'You cannot change this preference.', 'tickloom-signups' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REVIEW_ACTION );
		$choice = isset( $_POST['review_choice'] ) && is_string( $_POST['review_choice'] ) ? sanitize_key( wp_unslash( $_POST['review_choice'] ) ) : '';
		if ( ! in_array( $choice, array( 'rate', 'already', 'later', 'dismiss' ), true ) ) {
			wp_die( esc_html__( 'Choose a review reminder action.', 'tickloom-signups' ), '', array( 'response' => 400 ) );
		}
		$saved = Review_State::respond( $choice );
		if ( 'rate' === $choice ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The WordPress.org review destination is fixed and receives no request data.
			wp_redirect( self::REVIEW_URL, 303 );
			exit;
		}
		if ( ! $saved ) {
			wp_die(
				esc_html__( 'The review preference could not be saved. Please try again.', 'tickloom-signups' ),
				'',
				array(
					'response'  => 503,
					'back_link' => true,
				)
			);
		}
		wp_safe_redirect( Admin::url( 'forms', array( 'tickloom-review-saved' => '1' ) ) . '#tickloom-review-links', 303 );
		exit;
	}

	private static function review_fields(): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::REVIEW_ACTION ) . '">';
		wp_nonce_field( self::REVIEW_ACTION, '_wpnonce', false );
	}

	/** Reserve only on an ordinary visit to the primary form list. */
	public static function review(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection. Skip editor, preview and action redirects.
		if ( ! self::can_review() || 'get' !== self::method() || array_diff( array_keys( $_GET ), array( 'page', 'tab', 'list_page' ) ) ) {
			return;
		}
		$tab = Admin::query( 'tab' );
		if ( '' !== $tab && 'forms' !== $tab ) {
			return;
		}
		$display = Review_State::reserve();
		if ( ! $display ) {
			return;
		}
		?>
		<section class="tickloom-signups-card tickloom-review-card" aria-labelledby="tickloom-review-heading" data-tickloom-review-card>
			<h2 id="tickloom-review-heading"><?php esc_html_e( 'Have you used Tickloom Signups on your site?', 'tickloom-signups' ); ?></h2>
			<p><?php esc_html_e( 'Share an honest review on WordPress.org. Tell others what you used it for and what could be better.', 'tickloom-signups' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::review_fields(); ?>
				<button class="button" type="submit" name="review_choice" value="rate"><?php esc_html_e( 'Write a review', 'tickloom-signups' ); ?></button>
				<button class="button" type="submit" name="review_choice" value="already"><?php esc_html_e( 'Already reviewed', 'tickloom-signups' ); ?></button>
				<?php if ( 1 === $display ) : ?>
					<button class="button" type="submit" name="review_choice" value="later"><?php esc_html_e( 'Remind me later', 'tickloom-signups' ); ?></button>
				<?php endif; ?>
				<button class="button" type="submit" name="review_choice" value="dismiss"><?php esc_html_e( 'Don\'t ask again', 'tickloom-signups' ); ?></button>
			</form>
		</section>
		<?php
	}

	public static function review_links(): void {
		if ( ! self::can_review() ) {
			return;
		}
		?>
		<footer id="tickloom-review-links" class="tickloom-review-links" aria-label="<?php esc_attr_e( 'Plugin reviews', 'tickloom-signups' ); ?>">
			<?php if ( '1' === Admin::query( 'tickloom-review-saved' ) ) : ?>
				<p role="status"><?php esc_html_e( 'Review preference saved.', 'tickloom-signups' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::review_fields(); ?>
				<button class="button-link" type="submit" name="review_choice" value="rate"><?php esc_html_e( 'Write a review', 'tickloom-signups' ); ?></button>
				<button class="button-link" type="submit" name="review_choice" value="already"><?php esc_html_e( 'Already reviewed', 'tickloom-signups' ); ?></button>
			</form>
		</footer>
		<?php
	}
}
