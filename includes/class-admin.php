<?php
/**
 * Administrative routes, writes and CSV export.
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-admin-view.php';
require_once __DIR__ . '/class-admin-suite.php';
require_once __DIR__ . '/class-design-preview.php';

/** Authentication boundary for site administration. */
final class Admin {

	private const NONCE = 'tickloom_signups_manage';

	/** Register the private editor and form actions. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_tickloom_signups_manage', array( self::class, 'action' ) );
		add_action( 'admin_post_tickloom_signups_design_preview', array( self::class, 'design_preview' ) );
		Admin_Suite::register();
	}

	/** Add the dedicated editor and screens. */
	public static function menu(): void {
		$hook = add_menu_page( 'Tickloom Signups', 'Tickloom Signups', Settings::capability(), SLUG, array( self::class, 'render' ), 'dashicons-email-alt' );
		add_action(
			'load-' . $hook,
			static function (): void {
				wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), TICKLOOM_SIGNUPS_VERSION );
				wp_enqueue_script( SLUG . '-admin', plugins_url( 'assets/admin.js', FILE ), array(), TICKLOOM_SIGNUPS_VERSION, true );
				if ( in_array( self::query( 'tab' ), array( '', 'forms' ), true ) && ( self::query( 'edit' ) || self::query( 'new' ) ) ) {
					wp_enqueue_script( SLUG . '-admin-tabs', plugins_url( 'assets/admin-tabs.js', FILE ), array(), TICKLOOM_SIGNUPS_VERSION, true );
					Design_Preview::assets();
				}
			}
		);
	}

	/** Limit administrative actions to this site's configured role. */
	public static function allowed(): bool {
		return current_user_can( Settings::capability() );
	}

	/** Build a local settings URL. */
	public static function url( string $tab = 'forms', array $args = array() ): string {
		return add_query_arg(
			array(
				'page' => SLUG,
				'tab'  => $tab,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	/** Read a bounded read-only navigation field. */
	public static function query( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation or scoped one-time disclosure.
		return isset( $_GET[ $field ] ) && is_string( $_GET[ $field ] ) ? sanitize_text_field( wp_unslash( $_GET[ $field ] ) ) : '';
	}

	/** Print the common authenticated form fields. */
	public static function nonce(): void {
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="tickloom_signups_manage">';
	}

	/** Display saved or unsaved design fields without opening a connection or submitting a signup. */
	public static function design_preview(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! self::allowed() || 'post' !== $method ) {
			wp_die( esc_html__( 'You cannot preview this signup form.', 'tickloom-signups' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate and sanitize each preview field through the same form validator as Save.
		$input = isset( $_POST['config'] ) && is_array( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : array();
		try {
			$config = Form_Config::create( $input );
		} catch ( \InvalidArgumentException $error ) {
			wp_die( esc_html__( 'Check the signup form fields.', 'tickloom-signups' ), '', array( 'response' => 422 ) );
		}
		$state = Design_Preview::choice( 'tickloom_preview_state', array( 'form', 'error', 'pending', 'confirmed' ) );
		Design_Preview::headers();
		Design_Preview::assets();
		$markup = Frontend::design_preview( $config, $state );
		?>
		<!doctype html><html <?php language_attributes(); ?>>
		<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Signup form design preview', 'tickloom-signups' ); ?></title>
			<?php Design_Preview::print_styles( array( SLUG ) ); ?>
		</head>
		<body class="tickloom-preview-document" data-tickloom-preview-document>
		<header class="tickloom-preview-document-header"><?php esc_html_e( 'Signup form', 'tickloom-signups' ); ?></header>
		<main class="tickloom-preview-document-main">
			<?php echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Frontend escapes individual values and allowlists consent markup. ?>
		</main>
		<?php Design_Preview::print_scripts(); ?>
		</body></html>
		<?php
		exit;
	}

	/** Handle only known authenticated POST commands. */
	public static function action(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! self::allowed() || 'post' !== $method ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'tickloom-signups' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Gate above verifies capability and nonce. Each action validates its specific fields before use.
		$input = wp_unslash( $_POST );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$command = sanitize_key( is_string( $input['command'] ?? null ) ? $input['command'] : '' );
		$id      = Form_Config::id( $input['form_id'] ?? 0 );
		$conn    = Form_Config::text( $input['connection_id'] ?? '', 32 );
		$url     = self::url();
		$message = __( 'Settings saved.', 'tickloom-signups' );
		$success = true;
		try {
			switch ( $command ) {
				case 'publish':
				case 'save_draft':
					$url    = self::url( 'forms', $id ? array( 'edit' => $id ) : array( 'new' => 1 ) );
					$config = Form_Config::create( is_array( $input['config'] ?? null ) ? $input['config'] : array() );
					$status = 'publish' === $command ? 'publish' : 'draft';
					if ( 'publish' === $status ) {
						Connections::validate_form( $config );
					}
					$id  = Forms::save( $id, Form_Config::text( $input['title'] ?? '' ), $status, $config );
					$url = self::url( 'forms', array( 'edit' => $id ) );
					break;
				case 'trash_form':
					if ( Forms::post( $id ) ) {
						wp_trash_post( $id );
					}
					break;
				case 'save_connection':
				case 'rotate_secret':
					$url                   = self::url( 'connections', $conn ? array( 'edit' => $conn ) : array() );
					$record                = Connections::all()[ $conn ] ?? array();
					$kind                  = 'rotate_secret' === $command ? 'webhook' : Form_Config::text( $input['provider'] ?? '', 40 );
					$label                 = 'rotate_secret' === $command ? ( $record['label'] ?? '' ) : Form_Config::text( $input['label'] ?? '' );
					$fields                = is_array( $input['credentials'][ $kind ] ?? null ) ? $input['credentials'][ $kind ] : array();
					list( $conn, $secret ) = Connections::save( $conn, $kind, $label, $fields, 'rotate_secret' === $command );
					$url                   = self::url( 'connections', $secret ? array( 'reveal' => Connections::remember_secret( $secret ) ) : array() );
					break;
				case 'test_connection':
					$url     = self::url( 'connections' );
					$result  = Connections::test( $conn );
					$success = $result->accepted();
					$message = $success ? __( 'Connection verified and destination list refreshed.', 'tickloom-signups' ) : __( 'The connection could not be verified. Check the credentials and provider settings.', 'tickloom-signups' );
					break;
				case 'delete_connection':
					$url = self::url( 'connections' );
					Connections::remove( $conn );
					break;
				case 'save_settings':
					$url = self::url( 'settings' );
					self::save_settings( is_array( $input['settings'] ?? null ) ? $input['settings'] : array() );
					break;
				case 'export':
					self::csv( self::filters( is_array( $input['filter'] ?? null ) ? $input['filter'] : array() ) );
					exit;
				default:
					throw new \InvalidArgumentException( esc_html__( 'This action is unavailable.', 'tickloom-signups' ) );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			$success = false;
			$message = $error->getMessage();
		} catch ( \Throwable $error ) {
			$success = false;
			$message = __( 'The action could not be completed.', 'tickloom-signups' );
		}
		set_transient( 'tickloom_signups_flash_' . get_current_user_id(), array( $success, $message ), 60 );
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/** Store settings and clear local email ciphertext when requested. */
	private static function save_settings( array $input ): void {
		$settings = Settings::get();
		foreach ( array( 'local_email', 'data_layer', 'delete_on_uninstall', 'store_page_context', 'webhook_page_context', 'remember_subscriber' ) as $field ) {
			$settings[ $field ] = Form_Config::enabled( $input[ $field ] ?? false );
		}
		if ( $settings['local_email'] && ! Secrets::configured() ) {
			throw new \RuntimeException( esc_html__( 'Local email storage needs PHP sodium and a secure data key. See Troubleshooting.', 'tickloom-signups' ) );
		}
		$settings['retention_days'] = min( 730, max( 1, absint( $input['retention_days'] ?? 90 ) ) );
		$settings['form_limit']     = min( 300, max( 1, absint( $input['form_limit'] ?? 5 ) ) );
		$settings['site_limit']     = min( 900, max( 1, absint( $input['site_limit'] ?? 30 ) ) );
		$settings['notification']   = sanitize_email( Form_Config::text( $input['notification'] ?? '', 254 ) );
		$settings['turnstile_key']  = Form_Config::text( $input['turnstile_key'] ?? '', 150 );
		$secret                     = Form_Config::text( $input['turnstile_secret'] ?? '', 200 );
		if ( '' !== $secret ) {
			$settings['turnstile_enc'] = Secrets::encrypt( $secret );
		}
		if ( Form_Config::enabled( $input['remove_turnstile_secret'] ?? false ) ) {
			$settings['turnstile_enc'] = '';
		}
		update_option( Settings::OPTION, $settings, false );
		if ( ! $settings['local_email'] ) {
			Storage::clear_email();
		}
		if ( ! $settings['store_page_context'] ) {
			Storage::clear_page_context();
		}
	}

	/** Validate the same filters for the log screen and export. */
	public static function filters( array $input ): array {
		$status = $input['status'] ?? '';
		$filter = array(
			'form_id' => Form_Config::id( $input['form_id'] ?? 0 ),
			'status'  => in_array( $status, Storage::STATUSES, true ) ? $status : '',
		);
		foreach ( array( 'from', 'to' ) as $field ) {
			$value            = $input[ $field ] ?? '';
			$filter[ $field ] = is_string( $value ) && preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts )
				&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : '';
		}
		return $filter;
	}

	/** Prevent CSV cells from becoming spreadsheet formulas. */
	public static function csv_cell( $value ): string {
		$text = (string) $value;
		return preg_match( '/^(?:[\t\r\n]|[\x00-\x20]*[=+\-@])/', $text ) ? "'" . $text : $text;
	}

	/** Stream only the requested local fields. */
	private static function csv( array $filter ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tickloom-signups.csv"' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the authorized CSV response without creating a file.
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			return;
		}
		$email = ! empty( Settings::get()['local_email'] );
		$keys  = array( 'id', 'form_id', 'created_at', 'status', 'connection_id', 'source_type', 'source_id', 'consent_version_ids', 'page_url' );
		fputcsv( $out, $email ? array_merge( $keys, array( 'email' ) ) : $keys, ',', '"', '' );
		$offset = 0;
		do {
			$rows = Storage::rows( $filter, $offset, 200 );
			foreach ( $rows as $row ) {
				$values = array_map( static fn( $key ) => self::csv_cell( $row[ $key ] ), $keys );
				if ( $email ) {
					$values[] = self::csv_cell( Secrets::decrypt( $row['email_enc'] ?? '' ) );
				}
				fputcsv( $out, $values, ',', '"', '' );
			}
			$offset += 200;
			$batch   = count( $rows );
		} while ( 200 === $batch );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the response stream.
		fclose( $out );
	}

	/** Render the requested private screen after checking the role. */
	public static function render(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You cannot access these settings.', 'tickloom-signups' ) );
		}
		$tab       = self::query( 'tab' );
		$tab       = in_array( $tab, array( 'forms', 'connections', 'log', 'settings', 'troubleshooting' ), true ) ? $tab : 'forms';
		$flash_key = 'tickloom_signups_flash_' . get_current_user_id();
		$flash     = get_transient( $flash_key );
		if ( $flash ) {
			delete_transient( $flash_key );
		}
		Admin_View::screen( $tab, $flash );
	}
}
