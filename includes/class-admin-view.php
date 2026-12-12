<?php
/**
 * Accessible tabbed administration and live form preview.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Render the editor without exposing credentials. */
final class Admin_View {

	/** Render the requested admin screen. */
	public static function screen( string $tab, $flash ): void {
		$tabs = array(
			'forms'           => __( 'Forms', 'tickloom-signups' ),
			'connections'     => __( 'Connections', 'tickloom-signups' ),
			'log'             => __( 'Log', 'tickloom-signups' ),
			'settings'        => __( 'Settings', 'tickloom-signups' ),
			'troubleshooting' => __( 'Troubleshooting', 'tickloom-signups' ),
		);
		?>
		<div class="wrap tickloom-signups-admin">
			<h1>Tickloom Signups</h1>
			<?php if ( is_array( $flash ) ) : ?>
				<div class="notice <?php echo esc_attr( $flash[0] ? 'notice-success' : 'notice-error' ); ?>"><p><?php echo esc_html( $flash[1] ); ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Tickloom Signups', 'tickloom-signups' ); ?>">
				<?php foreach ( $tabs as $name => $label ) : ?>
					<a class="nav-tab<?php echo esc_attr( $name === $tab ? ' nav-tab-active' : '' ); ?>" href="<?php echo esc_url( Admin::url( $name ) ); ?>"
						<?php
						if ( $name === $tab ) {
							echo 'aria-current="page"'; }
						?>
						><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="tickloom-signups-layout">
				<div class="tickloom-signups-main">
					<?php
					if ( 'forms' === $tab && ! $flash ) {
						Admin_Suite::review();
					}
					match ( $tab ) {
						'connections' => self::connections(),
						'log' => self::log(),
						'settings' => self::settings(),
						'troubleshooting' => self::diagnostics(),
						default => self::forms(),
					};
					Admin_Suite::review_links();
		?>
				</div>
				<aside class="tickloom-signups-sidebar" aria-label="<?php esc_attr_e( 'Signups sidebar', 'tickloom-signups' ); ?>">
					<?php
					if ( 'forms' === $tab ) {
						$id = Form_Config::id( Admin::query( 'edit' ) );
						if ( ( $id && Forms::post( $id ) ) || ( ! $id && Admin::query( 'new' ) ) ) {
							self::preview( $id );
						}
					}
					Admin_Suite::companions();
					?>
				</aside>
			</div>
		</div>
		<?php
	}

	/** Print a simple labeled input. */
	private static function field( string $name, string $label, $value = '', string $type = 'text', int $limit = 160 ): void {
		$id = 'tickloom-signups-' . sanitize_html_class( str_replace( array( '[', ']' ), array( '-', '' ), $name ) );
		?>
		<label class="tickloom-signups-field" for="<?php echo esc_attr( $id ); ?>">
			<span><?php echo esc_html( $label ); ?></span>
			<input id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" type="<?php echo esc_attr( $type ); ?>"
				value="<?php echo esc_attr( (string) $value ); ?>" maxlength="<?php echo esc_attr( (string) $limit ); ?>"
				<?php
				if ( 'password' === $type ) {
					echo 'autocomplete="new-password"'; }
				?>
				>
		</label>
		<?php
	}

	/** Print a select with an associated label. */
	private static function select( string $name, string $label, array $choices, $value ): void {
		?>
		<label class="tickloom-signups-field"><span><?php echo esc_html( $label ); ?></span>
			<select name="<?php echo esc_attr( $name ); ?>">
				<?php foreach ( $choices as $key => $title ) : ?>
					<option value="<?php echo esc_attr( (string) $key ); ?>" <?php selected( (string) $key, (string) $value ); ?>><?php echo esc_html( $title ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/** Print a real optional input with its visible description. */
	private static function check( string $name, string $label, $value ): void {
		?>
		<p><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( (bool) $value ); ?>> <?php echo esc_html( $label ); ?></label></p>
		<?php
	}

	/** Start an authenticated settings form. */
	private static function open(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		Admin::nonce();
	}

	/** Form list and editor. */
	private static function forms(): void {
		$id = Form_Config::id( Admin::query( 'edit' ) );
		if ( $id || Admin::query( 'new' ) ) {
			self::form_editor( $id );
			return;
		}
		$page = max( 1, absint( Admin::query( 'list_page' ) ) );
		$rows = Forms::choices( false, $page );
		?>
		<section class="tickloom-signups-card">
			<h2><?php esc_html_e( 'Signup forms', 'tickloom-signups' ); ?></h2>
			<p><a class="button button-primary" href="<?php echo esc_url( Admin::url( 'forms', array( 'new' => 1 ) ) ); ?>"><?php esc_html_e( 'Add form', 'tickloom-signups' ); ?></a></p>
			<?php
			if ( ! $rows ) :
				?>
				<p><?php esc_html_e( 'Create a form to start collecting signups.', 'tickloom-signups' ); ?></p><?php endif; ?>
			<ul class="tickloom-signups-list">
				<?php foreach ( $rows as $form_id => $title ) : ?>
					<li>
						<a href="<?php echo esc_url( Admin::url( 'forms', array( 'edit' => $form_id ) ) ); ?>"><?php echo esc_html( $title ); ?></a>
						<span><?php echo esc_html( 'publish' === get_post_status( $form_id ) ? __( 'Published', 'tickloom-signups' ) : __( 'Draft', 'tickloom-signups' ) ); ?></span>
						<?php self::open(); ?>
						<input type="hidden" name="form_id" value="<?php echo esc_attr( (string) $form_id ); ?>">
						<button class="button" name="command" value="trash_form"><?php esc_html_e( 'Move to trash', 'tickloom-signups' ); ?></button>
						</form>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php
			if ( $page > 1 ) :
				?>
				<a href="<?php echo esc_url( Admin::url( 'forms', array( 'list_page' => $page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous page', 'tickloom-signups' ); ?></a><?php endif; ?>
			<?php
			if ( 50 === count( $rows ) ) :
				?>
				<a href="<?php echo esc_url( Admin::url( 'forms', array( 'list_page' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next page', 'tickloom-signups' ); ?></a><?php endif; ?>
		</section>
		<?php
	}

	/** Display the form configuration and live appearance preview. */
	private static function form_editor( int $id ): void {
		$post = Forms::post( $id );
		if ( $id && ! $post ) {
			echo '<p>' . esc_html__( 'This signup form is unavailable.', 'tickloom-signups' ) . '</p>';
			return;
		}
		$form     = Forms::config( $id );
		$form     = $form ? $form : Form_Config::defaults();
		$selected = $form['connection_id'];
		$conns    = Connections::all();
		$choices  = array( '' => __( 'Choose a connection', 'tickloom-signups' ) );
		foreach ( $conns as $conn => $record ) {
			$choices[ $conn ] = $record['label'];
		}
		?>
		<p><a href="<?php echo esc_url( Admin::url() ); ?>"><?php esc_html_e( 'Back to forms', 'tickloom-signups' ); ?></a></p>
		<div class="tickloom-signups-editor" data-signup-editor>
			<?php self::open(); ?>
				<?php
				Admin_Suite::tabs(
					array(
						'tickloom-signups-fields'     => __( 'Form fields', 'tickloom-signups' ),
						'tickloom-signups-appearance' => __( 'Appearance', 'tickloom-signups' ),
						'tickloom-signups-consents'   => __( 'Consents', 'tickloom-signups' ),
						'tickloom-signups-delivery'   => __( 'Delivery', 'tickloom-signups' ),
						'tickloom-signups-success'    => __( 'After submission', 'tickloom-signups' ),
						'tickloom-signups-antispam'   => __( 'Spam protection', 'tickloom-signups' ),
					)
				);
				?>
				<input type="hidden" name="form_id" value="<?php echo esc_attr( (string) $id ); ?>">
				<section id="tickloom-signups-fields" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'Form fields', 'tickloom-signups' ); ?></h2>
					<?php
					self::field( 'title', __( 'Form name', 'tickloom-signups' ), $post ? $post->post_title : '' );
					self::field( 'config[fields][email][label]', __( 'Email label', 'tickloom-signups' ), $form['fields']['email']['label'] );
					self::field( 'config[fields][email][placeholder]', __( 'Email placeholder', 'tickloom-signups' ), $form['fields']['email']['placeholder'] );
					self::check( 'config[fields][first_name][enabled]', __( 'Ask for a first name', 'tickloom-signups' ), $form['fields']['first_name']['enabled'] );
					self::check( 'config[fields][first_name][required]', __( 'Require first name', 'tickloom-signups' ), $form['fields']['first_name']['required'] );
					self::field( 'config[fields][first_name][label]', __( 'First name label', 'tickloom-signups' ), $form['fields']['first_name']['label'] );
					self::field( 'config[button_label]', __( 'Button label', 'tickloom-signups' ), $form['button_label'], 'text', 80 );
					self::select(
						'config[layout]',
						__( 'Layout', 'tickloom-signups' ),
						array(
							'stacked' => __( 'Stacked', 'tickloom-signups' ),
							'inline'  => __( 'Inline', 'tickloom-signups' ),
						),
						$form['layout']
					);
					?>
				</section>
				<section id="tickloom-signups-consents" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'Consents', 'tickloom-signups' ); ?></h2>
					<p><?php esc_html_e( 'Published forms need at least one required consent. A changed statement creates a new consent version.', 'tickloom-signups' ); ?></p>
					<?php
					for ( $i = 0; $i < 8; ++$i ) :
						$row = $form['consents'][ $i ] ?? array();
						?>
						<details 
						<?php
						if ( $row ) {
							echo 'open'; }
						?>
						>
							<summary><?php echo esc_html( sprintf( /* translators: %d is the consent position. */ __( 'Consent %d', 'tickloom-signups' ), $i + 1 ) ); ?></summary>
							<?php self::field( "config[consents][$i][key]", __( 'Consent key', 'tickloom-signups' ), $row['key'] ?? '', 'text', 32 ); ?>
							<label class="tickloom-signups-field"><span><?php esc_html_e( 'Consent statement', 'tickloom-signups' ); ?></span>
								<textarea name="<?php echo esc_attr( "config[consents][$i][html]" ); ?>" rows="3" maxlength="4000"><?php echo esc_textarea( $row['html'] ?? '' ); ?></textarea></label>
							<?php self::check( "config[consents][$i][required]", __( 'Required consent', 'tickloom-signups' ), $row['required'] ?? false ); ?>
						</details>
					<?php endfor; ?>
				</section>
				<section id="tickloom-signups-delivery" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'Delivery', 'tickloom-signups' ); ?></h2>
					<?php self::select( 'config[connection_id]', __( 'Connection', 'tickloom-signups' ), $choices, $selected ); ?>
					<label class="tickloom-signups-field"><span><?php esc_html_e( 'Audience, group or list ID', 'tickloom-signups' ); ?></span>
						<input name="config[target][list_id]" list="tickloom-signups-destinations" value="<?php echo esc_attr( $form['target']['list_id'] ); ?>" maxlength="64">
					</label>
					<datalist id="tickloom-signups-destinations">
						<?php foreach ( $conns as $conn => $record ) : ?>
							<?php foreach ( (array) ( $record['lists'] ?? array() ) as $list ) : ?>
								<option value="<?php echo esc_attr( $list['id'] ); ?>" data-connection="<?php echo esc_attr( $conn ); ?>"><?php echo esc_html( $list['name'] ); ?></option>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</datalist>
					<p class="description"><?php esc_html_e( 'Test the connection to load destination names. You can also paste an ID. Webhooks do not need a list.', 'tickloom-signups' ); ?></p>
					<?php self::field( 'config[target][tags]', __( 'Mailchimp tags, separated by commas', 'tickloom-signups' ), implode( ', ', $form['target']['tags'] ), 'text', 2400 ); ?>
					<div data-signup-doi><?php self::check( 'config[target][double_opt_in]', __( 'Request double opt-in (Mailchimp or Brevo)', 'tickloom-signups' ), $form['target']['double_opt_in'] ); ?></div>
					<p class="description"><?php esc_html_e( 'MailerLite uses its account setting for API and integrations. For Brevo, add the template ID and confirmation URL to the connection.', 'tickloom-signups' ); ?></p>
					<?php self::check( 'config[target][confirm_before_delivery]', __( 'Confirm by email before delivery', 'tickloom-signups' ), ! empty( $form['target']['confirm_before_delivery'] ) ); ?>
					<p class="description"><?php esc_html_e( 'WordPress emails a confirmation link and waits for the recipient before contacting the list. Required for GetResponse, ActiveCampaign and Sendy, optional for Mailchimp and MailerLite. The configured success action becomes available after a new list membership is confirmed.', 'tickloom-signups' ); ?></p>
				</section>
				<section id="tickloom-signups-success" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'After submission', 'tickloom-signups' ); ?></h2>
					<?php
					self::select(
						'config[success][type]',
						__( 'Success action', 'tickloom-signups' ),
						array(
							'message'  => __( 'Show a message', 'tickloom-signups' ),
							'redirect' => __( 'Redirect to a page', 'tickloom-signups' ),
							'download' => __( 'Show a media download link', 'tickloom-signups' ),
							'coupon'   => __( 'Show a coupon code', 'tickloom-signups' ),
						),
						$form['success']['type']
					);
					self::field( 'config[success][message]', __( 'Success message', 'tickloom-signups' ), $form['success']['message'], 'text', 400 );
					self::field( 'config[success][redirect_url]', __( 'Same-site redirect URL', 'tickloom-signups' ), $form['success']['redirect_url'], 'text', 2048 );
					self::field( 'config[success][download_attachment_id]', __( 'Media Library attachment ID', 'tickloom-signups' ), $form['success']['download_attachment_id'] ? $form['success']['download_attachment_id'] : '', 'number' );
					self::field( 'config[success][coupon_text]', __( 'Public coupon code', 'tickloom-signups' ), $form['success']['coupon_text'], 'text', 100 );
					self::check( 'config[success][close_container]', __( 'Close a linked popup or bar after signup', 'tickloom-signups' ), $form['success']['close_container'] );
					?>
				</section>
				<section id="tickloom-signups-appearance" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'Appearance', 'tickloom-signups' ); ?></h2>
					<?php
					foreach ( array(
						'accent' => __( 'Button color', 'tickloom-signups' ),
						'text'   => __( 'Text color', 'tickloom-signups' ),
						'bg'     => __( 'Background color', 'tickloom-signups' ),
					) as $color => $name ) :
						?>
						<div class="tickloom-signups-color" data-color>
							<?php self::field( 'config[style][' . $color . ']', $name, $form['style'][ $color ], 'text', 12 ); ?>
							<input type="color" aria-label="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( sanitize_hex_color( $form['style'][ $color ] ) ? $form['style'][ $color ] : '#ffffff' ); ?>">
						</div>
					<?php endforeach; ?>
					<?php
					self::field( 'config[style][radius]', __( 'Corner radius in pixels', 'tickloom-signups' ), $form['style']['radius'], 'number' );
					?>
				</section>
				<section id="tickloom-signups-antispam" class="tickloom-signups-card" data-tickloom-panel>
					<h2><?php esc_html_e( 'Spam protection', 'tickloom-signups' ); ?></h2>
					<?php
					self::check( 'config[antispam][honeypot]', __( 'Enable the honeypot', 'tickloom-signups' ), $form['antispam']['honeypot'] );
					self::field( 'config[antispam][min_seconds]', __( 'Minimum seconds before submitting', 'tickloom-signups' ), $form['antispam']['min_seconds'], 'number' );
					self::check( 'config[antispam][turnstile]', __( 'Require Cloudflare Turnstile', 'tickloom-signups' ), $form['antispam']['turnstile'] );
					?>
				</section>
				<p><button class="button button-primary" name="command" value="publish"><?php echo esc_html( $post && 'publish' === $post->post_status ? __( 'Save form', 'tickloom-signups' ) : __( 'Publish form', 'tickloom-signups' ) ); ?></button>
				<button class="button" name="command" value="save_draft"><?php esc_html_e( 'Save as draft', 'tickloom-signups' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/** Keep the live preview and embed code alongside the editor tabs. */
	private static function preview( int $id ): void {
		$form = Forms::config( $id );
		$form = $form ? $form : Form_Config::defaults();
		?>
			<section class="tickloom-signups-card tickloom-signups-preview">
				<h2><?php esc_html_e( 'Live preview', 'tickloom-signups' ); ?></h2>
				<div data-preview>
					<div data-preview-field="email"><label for="tickloom-preview-email"><?php echo esc_html( $form['fields']['email']['label'] ); ?></label><input id="tickloom-preview-email" type="email" placeholder="<?php echo esc_attr( $form['fields']['email']['placeholder'] ); ?>"></div>
					<div data-preview-field="name" 
					<?php
					if ( ! $form['fields']['first_name']['enabled'] ) {
						echo 'hidden'; }
					?>
					><label for="tickloom-preview-name"><?php echo esc_html( $form['fields']['first_name']['label'] ); ?></label><input id="tickloom-preview-name" type="text"></div>
					<button type="button" class="button"><?php echo esc_html( $form['button_label'] ); ?></button>
				</div>
				<?php if ( $id ) : ?>
					<label class="tickloom-signups-field"><span><?php esc_html_e( 'Shortcode', 'tickloom-signups' ); ?></span>
						<input readonly data-shortcode value="<?php echo esc_attr( '[tickloom_signup id="' . $id . '"]' ); ?>">
					</label>
					<button type="button" class="button" data-copy><?php esc_html_e( 'Copy shortcode', 'tickloom-signups' ); ?></button>
					<p role="status" data-copy-status data-copied="<?php esc_attr_e( 'Shortcode copied.', 'tickloom-signups' ); ?>"></p>
				<?php endif; ?>
			</section>
		<?php
	}

	/** Render connections and the one-time webhook secret. */
	private static function connections(): void {
		$records  = Connections::all();
		$registry = Connections::providers();
		$id       = Admin::query( 'edit' );
		$row      = $records[ $id ] ?? array();
		$secret   = Connections::reveal( Admin::query( 'reveal' ) );
		?>
		<section class="tickloom-signups-card">
			<h2><?php esc_html_e( 'Email service connections', 'tickloom-signups' ); ?></h2>
			<?php if ( '' !== $secret ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Copy this webhook signing secret now. You can rotate it later.', 'tickloom-signups' ); ?></p>
				<p><code><?php echo esc_html( $secret ); ?></code></p></div>
			<?php endif; ?>
			<ul class="tickloom-signups-list">
				<?php foreach ( $records as $conn => $record ) : ?>
					<li>
						<a href="<?php echo esc_url( Admin::url( 'connections', array( 'edit' => $conn ) ) ); ?>"><?php echo esc_html( $record['label'] ); ?></a>
						<span><?php echo esc_html( ( $registry[ $record['provider'] ] ?? null )?->label() ?? $record['provider'] ); ?></span>
						<?php
						if ( ! empty( $record['tail'] ) ) :
							?>
							<bdi><?php echo esc_html( '••••' . $record['tail'] ); ?></bdi><?php endif; ?>
						<?php self::open(); ?>
						<input type="hidden" name="connection_id" value="<?php echo esc_attr( $conn ); ?>">
						<button name="command" value="test_connection" class="button"><?php esc_html_e( 'Test connection', 'tickloom-signups' ); ?></button>
						<?php
						if ( 'webhook' === $record['provider'] ) :
							?>
							<button name="command" value="rotate_secret" class="button"><?php esc_html_e( 'Rotate webhook secret', 'tickloom-signups' ); ?></button><?php endif; ?>
						<button name="command" value="delete_connection" class="button"><?php esc_html_e( 'Remove', 'tickloom-signups' ); ?></button>
						</form>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<section class="tickloom-signups-card">
			<h2><?php echo esc_html( $row ? __( 'Edit connection', 'tickloom-signups' ) : __( 'Add a connection', 'tickloom-signups' ) ); ?></h2>
			<?php self::open(); ?>
			<input type="hidden" name="connection_id" value="<?php echo esc_attr( $row ? $id : '' ); ?>">
			<?php self::field( 'label', __( 'Connection name', 'tickloom-signups' ), $row['label'] ?? '' ); ?>
			<?php if ( $row ) : ?>
				<input type="hidden" name="provider" value="<?php echo esc_attr( $row['provider'] ); ?>">
			<?php else : ?>
				<?php self::select( 'provider', __( 'Email service', 'tickloom-signups' ), array_map( static fn( $p ) => $p->label(), $registry ), 'mailchimp' ); ?>
			<?php endif; ?>
			<div data-credential-editor>
				<?php
				foreach ( $registry as $key => $provider ) :
					if ( $row && $row['provider'] !== $key ) {
						continue; }
					?>
					<fieldset data-provider="<?php echo esc_attr( $key ); ?>">
						<legend><?php echo esc_html( $provider->label() ); ?></legend>
						<?php foreach ( $provider->credential_fields() as $field => $label ) : ?>
							<?php self::field( 'credentials[' . $key . '][' . $field . ']', $label, '', 'api_key' === $field ? 'password' : 'text', 2048 ); ?>
						<?php endforeach; ?>
					</fieldset>
				<?php endforeach; ?>
			</div>
			<?php
			if ( $row ) :
				?>
				<p class="description"><?php esc_html_e( 'Leave a credential blank to keep its stored value.', 'tickloom-signups' ); ?></p><?php endif; ?>
			<p><button class="button button-primary" name="command" value="save_connection"><?php esc_html_e( 'Save connection', 'tickloom-signups' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	/** Render site privacy and spam settings. */
	private static function settings(): void {
		$value = Settings::get();
		?>
		<section class="tickloom-signups-card">
			<h2><?php esc_html_e( 'Site settings', 'tickloom-signups' ); ?></h2>
			<?php self::open(); ?>
			<?php
			self::check( 'settings[local_email]', __( 'Keep an encrypted local copy of email addresses', 'tickloom-signups' ), $value['local_email'] );
			self::check( 'settings[store_page_context]', __( 'Keep the signup page path in the local log', 'tickloom-signups' ), $value['store_page_context'] );
			self::check( 'settings[webhook_page_context]', __( 'Include the signup page path in webhook deliveries', 'tickloom-signups' ), $value['webhook_page_context'] );
			self::check( 'settings[remember_subscriber]', __( 'Remember successful signups in this browser for 30 days so compatible promotions can stay hidden', 'tickloom-signups' ), $value['remember_subscriber'] );
			self::field( 'settings[retention_days]', __( 'Keep submission logs for this many days', 'tickloom-signups' ), $value['retention_days'], 'number' );
			self::field( 'settings[form_limit]', __( 'Attempts per form and address within 10 minutes', 'tickloom-signups' ), $value['form_limit'], 'number' );
			self::field( 'settings[site_limit]', __( 'Attempts across forms per address within 10 minutes', 'tickloom-signups' ), $value['site_limit'], 'number' );
			self::field( 'settings[turnstile_key]', __( 'Turnstile site key', 'tickloom-signups' ), $value['turnstile_key'] );
			self::field( 'settings[turnstile_secret]', __( 'Turnstile secret', 'tickloom-signups' ), '', 'password', 200 );
			self::check( 'settings[remove_turnstile_secret]', __( 'Remove stored Turnstile secret', 'tickloom-signups' ), false );
			self::check( 'settings[data_layer]', __( 'Push signup events without names or email addresses to dataLayer', 'tickloom-signups' ), $value['data_layer'] );
			self::field( 'settings[notification]', __( 'Notify this email address of accepted signups (optional)', 'tickloom-signups' ), $value['notification'], 'email', 254 );
			self::check( 'settings[delete_on_uninstall]', __( 'Delete forms, connections, settings and logs when uninstalling', 'tickloom-signups' ), $value['delete_on_uninstall'] );
			?>
			<p class="description"><?php esc_html_e( 'Turning off local address or page path storage clears that field from past submissions. Failed attempts are kept for at most seven days with working scheduled cleanup. Clear page and CDN caches after changing browser memory settings.', 'tickloom-signups' ); ?></p>
			<p><button class="button button-primary" name="command" value="save_settings"><?php esc_html_e( 'Save settings', 'tickloom-signups' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	/** Render the filtered WordPress log table. */
	private static function log(): void {
		Admin_Suite::observe_delivery_log();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once __DIR__ . '/class-log-table.php';
		$filter = Admin::filters(
			array(
				'form_id' => Admin::query( 'form_id' ),
				'status'  => Admin::query( 'status' ),
				'from'    => Admin::query( 'from' ),
				'to'      => Admin::query( 'to' ),
			)
		);
		$table  = new Log_Table( $filter );
		$table->prepare_items();
		?>
		<section class="tickloom-signups-card">
			<h2><?php esc_html_e( 'Submission log', 'tickloom-signups' ); ?></h2>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="tickloom-signups-filters">
				<input type="hidden" name="page" value="tickloom-signups"><input type="hidden" name="tab" value="log">
				<?php self::field( 'form_id', __( 'Form ID', 'tickloom-signups' ), $filter['form_id'] ? $filter['form_id'] : '', 'number' ); ?>
				<?php self::select( 'status', __( 'Status', 'tickloom-signups' ), array( '' => __( 'All statuses', 'tickloom-signups' ) ) + array_combine( Storage::STATUSES, array_map( array( Log_Table::class, 'status' ), Storage::STATUSES ) ), $filter['status'] ); ?>
				<?php self::field( 'from', __( 'From date (UTC)', 'tickloom-signups' ), $filter['from'], 'date' ); ?>
				<?php self::field( 'to', __( 'To date (UTC)', 'tickloom-signups' ), $filter['to'], 'date' ); ?>
				<button class="button"><?php esc_html_e( 'Filter log', 'tickloom-signups' ); ?></button>
			</form>
			<?php self::open(); ?>
			<?php
			foreach ( $filter as $field => $value ) :
				?>
				<input type="hidden" name="<?php echo esc_attr( 'filter[' . $field . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"><?php endforeach; ?>
			<p><button class="button" name="command" value="export"><?php esc_html_e( 'Export CSV', 'tickloom-signups' ); ?></button></p>
			</form>
			<?php $table->display(); ?>
		</section>
		<?php
	}

	/** Render diagnostics without exposing paths, credentials or email addresses. */
	private static function diagnostics(): void {
		$now     = wp_next_scheduled( Storage::CRON );
		$id      = (int) array_key_first( Forms::choices() );
		$vendors = array(
			'WordPress'                                   => get_bloginfo( 'version' ),
			'PHP'                                         => PHP_VERSION,
			'Tickloom Signups'                            => TICKLOOM_SIGNUPS_VERSION,
			'Tickloom Countdown Timers'                   => defined( 'EMAIL_COUNTDOWN_TIMER_VERSION' ) ? EMAIL_COUNTDOWN_TIMER_VERSION : '',
			'Tickloom Popups'                             => defined( 'Tickloom\\Popups\\VERSION' ) ? constant( 'Tickloom\\Popups\\VERSION' ) : '',
			'Tickloom Notification & Promo Bars'          => defined( 'Tickloom\\PromoBars\\VERSION' ) ? constant( 'Tickloom\\PromoBars\\VERSION' ) : '',
			__( 'Sodium encryption', 'tickloom-signups' ) => Secrets::available() ? __( 'Available', 'tickloom-signups' ) : __( 'Unavailable', 'tickloom-signups' ),
			__( 'Data protection key', 'tickloom-signups' ) => Secrets::configured() ? __( 'Ready', 'tickloom-signups' ) : __( 'Configuration required', 'tickloom-signups' ),
			__( 'Next retention task', 'tickloom-signups' ) => $now ? gmdate( 'Y-m-d H:i:s', $now ) . ' UTC' : __( 'Not scheduled', 'tickloom-signups' ),
		);
		$report  = array();
		foreach ( $vendors as $label => $version ) {
			$report[] = $label . ' — ' . ( $version ? $version : __( 'Inactive', 'tickloom-signups' ) );
		}
		?>
		<section class="tickloom-signups-card">
			<h2><?php esc_html_e( 'Troubleshooting', 'tickloom-signups' ); ?></h2>
			<p><?php esc_html_e( 'Keep normal page caching enabled. Exclude the Tickloom Signups REST path and its rest_route equivalent from page and CDN cache rules. Clear pages with an embedded form after editing that form or its consent copy.', 'tickloom-signups' ); ?></p>
			<p><code>/wp-json/tickloom-signups/v1/*</code> · <code>?rest_route=/tickloom-signups/v1/*</code></p>
			<p><?php esc_html_e( 'For hosting errors, verify that PHP sodium is installed and that outbound HTTPS to the selected service is permitted. Check the scheduled retention event in WP-Cron.', 'tickloom-signups' ); ?></p>
			<?php if ( ! Secrets::configured() ) : ?>
				<p><?php esc_html_e( 'Ask your host to configure strong WordPress authentication keys or set TICKLOOM_SIGNUPS_DATA_KEY to a randomly generated 32-byte secret encoded as 64 hex characters in wp-config.php. Keep the existing authentication keys in place when migrating stored data.', 'tickloom-signups' ); ?></p>
			<?php endif; ?>
			<?php if ( $id ) : ?>
				<button type="button" class="button" data-cache-probe="<?php echo esc_url( add_query_arg( 'form', $id, rest_url( Submit::API . '/token' ) ) ); ?>"
					data-failed="<?php esc_attr_e( 'The token route could not be reached.', 'tickloom-signups' ); ?>"><?php esc_html_e( 'Check cache headers', 'tickloom-signups' ); ?></button>
				<p role="status" data-cache-result></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Publish a form to check its public token route.', 'tickloom-signups' ); ?></p>
			<?php endif; ?>
			<label class="tickloom-signups-field"><span><?php esc_html_e( 'Copy-safe diagnostic report', 'tickloom-signups' ); ?></span>
				<textarea readonly rows="9" data-shortcode><?php echo esc_textarea( implode( "\n", $report ) ); ?></textarea>
			</label>
			<button type="button" class="button" data-copy><?php esc_html_e( 'Copy report', 'tickloom-signups' ); ?></button>
			<p role="status" data-copy-status data-copied="<?php esc_attr_e( 'Report copied.', 'tickloom-signups' ); ?>"></p>
		</section>
		<?php
	}
}
