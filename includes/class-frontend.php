<?php
/**
 * Dynamic block, shortcode, and accessible form markup.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Render the same form through each WordPress integration. */
final class Frontend {

	/** Register server-rendered entry points. */
	public static function register(): void {
		wp_register_style( SLUG, plugins_url( 'assets/signup.css', FILE ), array(), TICKLOOM_SIGNUPS_VERSION );
		wp_register_script(
			SLUG,
			plugins_url( 'assets/signup.js', FILE ),
			array(),
			TICKLOOM_SIGNUPS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			SLUG . '-editor',
			plugins_url( 'assets/block.js', FILE ),
			array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-i18n' ),
			TICKLOOM_SIGNUPS_VERSION,
			true
		);
		wp_set_script_translations( SLUG . '-editor', SLUG );
		register_block_type( dirname( __DIR__ ) . '/blocks/signup', array( 'render_callback' => array( self::class, 'block' ) ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor' ) );
		add_shortcode( 'tickloom_signup', array( self::class, 'shortcode' ) );
		add_action( 'wp_head', array( self::class, 'expire_companion_marker' ), 1 );
	}

	/** Clean up before released companion scripts read their version-one marker. */
	public static function expire_companion_marker(): void {
		if ( ! defined( 'Tickloom\\Popups\\VERSION' ) && ! defined( 'Tickloom\\PromoBars\\VERSION' ) ) {
			return;
		}
		$enabled = Settings::get()['remember_subscriber'] ? 'true' : 'false';
		wp_print_inline_script_tag(
			"try { const key = 'tickloom.subscriber'; const value = localStorage.getItem(key); if (value && (!$enabled || !(JSON.parse(value)?.until > Date.now()))) localStorage.removeItem(key); } catch {}"
		);
	}

	/** Expose only published form choices to the WordPress editor. */
	public static function editor(): void {
		$forms = array();
		foreach ( Forms::choices() as $id => $title ) {
			$forms[] = array(
				'id'    => $id,
				'title' => $title,
			);
		}
		wp_add_inline_script( SLUG . '-editor', 'window.tickloomSignupsForms = ' . wp_json_encode( $forms, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}

	/** Render a saved form in a dynamic block. */
	public static function block( array $attributes ): string {
		return self::render( Form_Config::id( $attributes['formId'] ?? 0 ), 'block' );
	}

	/** Render a saved form through the documented shortcode. */
	public static function shortcode( $attributes ): string {
		$attrs = shortcode_atts( array( 'id' => '' ), (array) $attributes, 'tickloom_signup' );
		return self::render( Form_Config::id( $attrs['id'] ), 'shortcode' );
	}

	/** Render trusted form markup for WordPress and companion frames. */
	public static function render( int $id, string $source, int $source_id = 0 ): string {
		$config = Forms::published( $id );
		if ( ! $config || empty( Connections::all()[ $config['connection_id'] ] ) ) {
			return '';
		}
		return self::form_markup( $config, $id, $source, $source_id );
	}

	/** Use the production fields and styles with a local, simulated result. */
	public static function design_preview( array $config, string $state ): string {
		wp_enqueue_style( SLUG );
		$success = match ( $state ) {
			'confirmed' => Submit::success( $config, false ),
			'pending' => array(
				'status'  => 'pending_confirmation',
				'message' => __( 'Thanks. Check your inbox to confirm your signup.', 'tickloom-signups' ),
				'action'  => array( 'type' => 'message' ),
			),
			'error' => Submit::error( 'invalid_email' ),
			default => array(),
		};
		return self::form_markup( $config, 0, 'shortcode', 0, $success );
	}

	/** Render the fields once for both the public form and its inert editor preview. */
	private static function form_markup( array $config, int $id, string $source, int $source_id, ?array $simulated = null ): string {
		$preview       = null !== $simulated;
		$source        = in_array( $source, array( 'block', 'shortcode', 'popup', 'bar', 'auto' ), true ) ? $source : 'shortcode';
		$confirm       = ! empty( $config['target']['confirm_before_delivery'] );
		$revision      = Form_Config::revision( $config );
		$source_ticket = $confirm && $source_id && in_array( $source, array( 'popup', 'bar' ), true )
			? Token::source( $id, $revision, $source, $source_id, time() + 2 * HOUR_IN_SECONDS ) : '';
		if ( ! $preview ) {
			wp_enqueue_style( SLUG );
			wp_enqueue_script( SLUG );
		}

		$element      = wp_unique_id( 'tickloom-signup-' );
		$success      = $preview ? $simulated : self::receipt( $id, $config );
		$opts         = Settings::get();
		$return       = is_singular() ? get_permalink( get_queried_object_id() ) : home_url( '/' );
		$local_return = Settings::same_site( $return );
		$return       = '' !== $local_return ? $local_return : home_url( '/' );
		$style        = $config['style'];
		$background   = sanitize_hex_color( $style['bg'] );
		$text         = '--tl-signup-accent:' . sanitize_hex_color( $style['accent'] ) . ';--tl-signup-text:' . sanitize_hex_color( $style['text'] )
			. ';--tl-signup-bg:' . ( $background ? $background : 'transparent' ) . ';--tl-signup-radius:' . absint( $style['radius'] ) . 'px';
		$verify       = ! empty( $config['antispam']['turnstile'] );
		ob_start();
		?>
		<form class="tickloom-signup tickloom-signup--<?php echo esc_attr( $config['layout'] ); ?>"
			style="<?php echo esc_attr( $text ); ?>"
			<?php if ( ! $preview ) : ?>
			method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-form="<?php echo esc_attr( (string) $id ); ?>" data-source="<?php echo esc_attr( $source . ':' . $source_id ); ?>"
			data-token-url="<?php echo esc_url( wp_make_link_relative( rest_url( Submit::API . '/token' ) ) ); ?>"
			data-submit-url="<?php echo esc_url( wp_make_link_relative( rest_url( Submit::API . '/submit' ) ) ); ?>"
			data-remember-subscriber="<?php echo $opts['remember_subscriber'] ? '1' : '0'; ?>"
				<?php
				if ( $confirm ) :
					?>
				data-confirm-before-delivery="1"<?php endif; ?>
			data-download="<?php echo esc_attr__( 'Download your file', 'tickloom-signups' ); ?>"
			data-error="<?php echo esc_attr__( 'The signup could not be completed. Try again in a moment.', 'tickloom-signups' ); ?>"
			data-verification="<?php echo esc_attr__( 'Complete the verification and try again.', 'tickloom-signups' ); ?>"
			<?php endif; ?>
			<?php
			if ( $success && 'error' !== $success['status'] ) :
				?>
				data-complete="<?php echo esc_attr( $success['status'] ); ?>"<?php endif; ?>>
			<?php if ( ! $preview ) : ?>
			<input type="hidden" name="action" value="tickloom_signups_submit">
			<input type="hidden" name="form_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<input type="hidden" name="revision" value="<?php echo esc_attr( $revision ); ?>">
			<input type="hidden" name="return_to" value="<?php echo esc_url( $return ); ?>">
			<input type="hidden" name="source_type" value="<?php echo esc_attr( $source ); ?>">
			<input type="hidden" name="source_id" value="<?php echo esc_attr( (string) $source_id ); ?>">
				<?php if ( '' !== $source_ticket ) : ?>
				<input type="hidden" name="source_ticket" value="<?php echo esc_attr( $source_ticket ); ?>">
			<?php endif; ?>
			<?php endif; ?>
			<div class="tickloom-signup__fields">
				<div class="tickloom-signup__email">
					<label for="<?php echo esc_attr( $element . '-email' ); ?>"><?php echo esc_html( $config['fields']['email']['label'] ); ?></label>
					<input type="email" name="email" id="<?php echo esc_attr( $element . '-email' ); ?>" autocomplete="email" maxlength="254"
						aria-describedby="<?php echo esc_attr( $element . '-status' ); ?>" required
						placeholder="<?php echo esc_attr( $config['fields']['email']['placeholder'] ); ?>">
				</div>
				<?php $name = $config['fields']['first_name']; ?>
				<?php if ( $name['enabled'] ) : ?>
					<div class="tickloom-signup__name">
						<label for="<?php echo esc_attr( $element . '-name' ); ?>"><?php echo esc_html( $name['label'] ); ?></label>
						<input type="text" name="first_name" id="<?php echo esc_attr( $element . '-name' ); ?>" autocomplete="given-name" maxlength="100"
							aria-describedby="<?php echo esc_attr( $element . '-status' ); ?>" 
							<?php
							if ( $name['required'] ) {
								echo 'required'; }
							?>
							>
					</div>
				<?php endif; ?>
				<button type="<?php echo $preview ? 'button' : 'submit'; ?>" class="tickloom-signup__submit"><?php echo esc_html( $config['button_label'] ); ?></button>
			</div>
			<?php foreach ( $config['consents'] as $consent ) : ?>
				<?php $consent_id = $element . '-consent-' . $consent['key']; ?>
				<div class="tickloom-signup__consent">
					<input type="checkbox" name="<?php echo esc_attr( 'consents[' . $consent['key'] . ']' ); ?>" value="1"
						id="<?php echo esc_attr( $consent_id ); ?>" aria-describedby="<?php echo esc_attr( $element . '-status' ); ?>"
						<?php
						if ( $consent['required'] ) {
							echo 'required'; }
						?>
						>
					<label for="<?php echo esc_attr( $consent_id ); ?>">
						<?php echo Form_Config::consent_html( $consent['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Narrow consent allowlist is applied on every render. ?>
					</label>
				</div>
			<?php endforeach; ?>
			<?php if ( $config['antispam']['honeypot'] ) : ?>
				<div class="tickloom-signup__trap" aria-hidden="true">
					<label for="<?php echo esc_attr( $element . '-hp' ); ?>"><?php esc_html_e( 'Leave this field empty', 'tickloom-signups' ); ?></label>
					<input type="text" name="hp" id="<?php echo esc_attr( $element . '-hp' ); ?>" autocomplete="off" tabindex="-1">
				</div>
			<?php endif; ?>
			<?php if ( $preview && $verify ) : ?>
				<div class="tickloom-signup__challenge"><?php esc_html_e( 'The verification widget appears here on the published form.', 'tickloom-signups' ); ?></div>
			<?php elseif ( $verify ) : ?>
				<div class="tickloom-signup__challenge" data-sitekey="<?php echo esc_attr( $opts['turnstile_key'] ); ?>"></div>
				<noscript><p><?php esc_html_e( 'This form uses verification. Turn on JavaScript to complete your signup.', 'tickloom-signups' ); ?></p></noscript>
			<?php endif; ?>
			<div class="tickloom-signup__status" id="<?php echo esc_attr( $element . '-status' ); ?>" role="status" aria-live="polite" tabindex="-1">
				<?php if ( $success ) : ?>
					<p><?php echo esc_html( $success['message'] ); ?></p>
					<?php if ( 'download' === $success['action']['type'] ) : ?>
						<a href="<?php echo esc_url( $success['action']['url'] ); ?>"><?php esc_html_e( 'Download your file', 'tickloom-signups' ); ?></a>
					<?php elseif ( 'coupon' === $success['action']['type'] ) : ?>
						<code><?php echo esc_html( $success['action']['coupon'] ); ?></code>
					<?php elseif ( $preview && 'redirect' === $success['action']['type'] ) : ?>
						<p><?php esc_html_e( 'Redirects to', 'tickloom-signups' ); ?> <code><?php echo esc_html( $success['action']['url'] ); ?></code></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/** Read a signed browser fallback notice for the current form. */
	private static function receipt( int $id, array $config ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only receipt display. The signature, id and UTC expiry are verified below.
		$form  = isset( $_GET['tickloom_form'] ) && is_string( $_GET['tickloom_form'] ) ? Form_Config::id( sanitize_text_field( wp_unslash( $_GET['tickloom_form'] ) ) ) : 0;
		$until = isset( $_GET['tickloom_until'] ) && is_string( $_GET['tickloom_until'] ) ? Form_Config::id( sanitize_text_field( wp_unslash( $_GET['tickloom_until'] ) ) ) : 0;
		$code  = isset( $_GET['tickloom_signup'] ) && is_string( $_GET['tickloom_signup'] ) ? sanitize_key( wp_unslash( $_GET['tickloom_signup'] ) ) : '';
		$sig   = isset( $_GET['tickloom_receipt'] ) && is_string( $_GET['tickloom_receipt'] ) ? sanitize_text_field( wp_unslash( $_GET['tickloom_receipt'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$now = time();
		if ( $form !== $id || $until < $now || $until > $now + 180 || ! preg_match( '/^[a-z_]{1,30}$/D', $code )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $sig ) || ! hash_equals( Token::receipt( $id, $code, $until ), $sig ) ) {
			return array();
		}
		if ( 'subscribed' === $code && ! empty( $config['target']['confirm_before_delivery'] ) ) {
			return array();
		}
		return in_array( $code, array( 'subscribed', 'pending_confirmation' ), true )
			? Submit::success( $config, 'pending_confirmation' === $code ) : Submit::error( $code );
	}
}
