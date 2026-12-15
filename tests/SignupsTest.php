<?php
/** Run the same contracts in the WordPress Core test suite. */
use Tickloom\Signups\Confirmation;
use Tickloom\Signups\Confirmation_Store;
use Tickloom\Signups\Connections;
use Tickloom\Signups\Form_Config;
use Tickloom\Signups\Forms;
use Tickloom\Signups\Http_Client;
use Tickloom\Signups\Privacy;
use Tickloom\Signups\Review_State;
use Tickloom\Signups\Secrets;
use Tickloom\Signups\Settings;
use Tickloom\Signups\Storage;
use Tickloom\Signups\Submit;
use Tickloom\Signups\Token;

final class SignupsTest extends WP_UnitTestCase {
	public function test_review_qualification_and_shared_clock(): void {
		require_once dirname( __DIR__ ) . '/includes/class-review-state.php';
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$original = get_current_user_id();
		wp_set_current_user( $admin );
		try {
			Review_State::observe_delivery_log();
			$this->assertFalse( get_user_option( Review_State::KEY, $admin ) );
			$this->assertSame( 0, Review_State::reserve() );
			$log = Storage::claim( array(
				'form' => 1,
				'uuid' => wp_generate_uuid4(),
				'connection' => '',
				'source' => array( 'type' => 'shortcode', 'id' => 0 ),
				'email_hmac' => '',
				'email_enc' => '',
				'versions' => array(),
				'page_url' => '',
			) );
			Storage::finish( $log, 'subscribed', '', array() );
			Review_State::observe_delivery_log();
			$this->assertSame( array( 'used_at' ), array_keys( get_user_option( Review_State::KEY, $admin ) ) );
			$this->assertSame( 0, Review_State::reserve() );
			$used = time() - 8 * DAY_IN_SECONDS;
			update_user_option( $admin, Review_State::KEY, array( 'used_at' => $used ) );
			Review_State::observe_delivery_log();
			$this->assertSame( $used, get_user_option( Review_State::KEY, $admin )['used_at'] );
			$clock_key = 'tickloom_review_prompt_clock_v2';
			$shared = array( 'last_shown' => time() - 15 * DAY_IN_SECONDS );
			update_user_option( $admin, $clock_key, $shared );
			$this->assertSame( 0, Review_State::reserve(), 'A companion used the shared 30-day slot.' );
			update_user_option( $admin, $clock_key, $shared + array( 'confirmed' => true ) );
			update_user_option( $admin, 'tickloom_popups_review_prompt', (string) ( time() + DAY_IN_SECONDS ) );
			$this->assertSame( 0, Review_State::reserve(), 'A legacy companion snooze still applies.' );
			delete_user_option( $admin, 'tickloom_popups_review_prompt' );
			$this->assertSame( 1, Review_State::reserve() );
			$this->assertSame( 0, Review_State::reserve(), 'An ignored card does not repeat.' );
			$this->assertTrue( Review_State::respond( 'later' ) );
			$state = get_user_option( Review_State::KEY, $admin );
			$this->assertGreaterThan( time() + 29 * DAY_IN_SECONDS, $state['remind_at'] );
			$this->assertTrue( Review_State::respond( 'later' ) );
			$this->assertSame( $state, get_user_option( Review_State::KEY, $admin ) );
			$this->assertSame( 0, Review_State::reserve() );
			$state['remind_at'] = time() - 1;
			update_user_option( $admin, Review_State::KEY, $state );
			update_user_option( $admin, $clock_key, array( 'last_shown' => time() - 31 * DAY_IN_SECONDS ) );
			$this->assertSame( 2, Review_State::reserve() );
			$this->assertTrue( Review_State::respond( 'already' ) );
			$this->assertTrue( get_user_option( $clock_key, $admin )['confirmed'] );
			$this->assertSame( 'reviewed', get_user_option( Review_State::KEY, $admin )['preference'] );
			$this->assertSame( 0, Review_State::reserve() );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->assertSame( 0, Review_State::reserve(), 'A second admin has a separate history.' );
		} finally {
			wp_set_current_user( $original );
		}
	}

	public function test_token_validation(): void {
		tickloom_test_tokens( array( $this, 'assertTrue' ) );
	}

	public function test_provider_response_mapping(): void {
		tickloom_test_providers( array( $this, 'assertTrue' ) );
	}

	public function test_form_and_site_rate_limits(): void {
		tickloom_test_limits( array( $this, 'assertTrue' ) );
	}

	public function test_idempotency_consent_and_privacy(): void {
		tickloom_test_persistence( array( $this, 'assertTrue' ) );
	}

	public function test_csv_formula_neutralization(): void {
		tickloom_test_csv( array( $this, 'assertTrue' ) );
	}

	public function test_unicode_consent_storage(): void {
		tickloom_test_config_size( array( $this, 'assertTrue' ) );
	}

	public function test_minimal_storage_and_separate_webhook_page_setting(): void {
		list( $conn ) = Connections::save( '', 'webhook', 'Privacy fixture', array( 'url' => 'https://example.com/tickloom-signup-fixture' ) );
		update_option( 'tickloom_signups_test_connection', $conn, false );
		$config = Form_Config::defaults();
		$config['connection_id'] = $conn;
		$config['antispam']['min_seconds'] = 0;
		$form = Forms::save( 0, 'Minimal', 'publish', $config );
		$observed = array();
		$fixture = static function ( $pre, $request, $url ) use ( &$observed ) {
			$observed[] = json_decode( $request['body'], true );
			return self::response( 202, array() );
		};
		add_filter( 'pre_http_request', $fixture, 20, 3 );
		try {
			$page = array( 'page_url' => home_url( '/offer/?details=omit#omit' ), 'first_name' => 'Not enabled' );
			foreach ( array( array( false, false ), array( true, false ), array( false, true ) ) as $index => list( $local, $webhook ) ) {
				update_option( Settings::OPTION, array( 'store_page_context' => $local, 'webhook_page_context' => $webhook ), false );
				$data = self::submission( $form, 'minimal' . $index . '@example.test', $page );
				$this->assertSame( 'ok', Submit::run( $data )['status'] );
				$row = Storage::find( $form, $data['submission_id'] );
				$this->assertNull( $row['email_enc'] );
				$this->assertSame( $local ? '/offer/' : '', $row['page_url'] );
				$this->assertSame( $webhook ? '/offer/' : '', $observed[ $index ]['page_url'] );
				$this->assertSame( '', $observed[ $index ]['first_name'] );
			}
		} finally {
			remove_filter( 'pre_http_request', $fixture, 20 );
		}
	}

	public function test_case_sensitive_identity_and_pending_privacy_tools(): void {
		global $wpdb;
		$form = $this->form( 'mailchimp', 'audience', array( 'api_key' => 'fixture-us20' ) );
		$config = Forms::published( $form );
		$config['fields']['first_name']['enabled'] = true;
		Forms::save( $form, 'Contact privacy', 'publish', $config );
		$tokens = array();
		$mail = static function ( $pre, $args ) use ( &$tokens ) {
			preg_match( '/[?&]key=([a-f0-9]{64})/', $args['message'], $match );
			$tokens[] = $match[1];
			return true;
		};
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		try {
			$upper = self::submission( $form, 'Example@example.TEST', array( 'first_name' => 'Upper' ) );
			$lower = self::submission( $form, 'example@example.test', array( 'first_name' => 'Lower' ) );
			foreach ( array( $upper, $lower ) as $data ) {
				$this->assertSame( 'pending_confirmation', Submit::run( $data )['status'] );
			}
			$this->assertCount( 2, $tokens );
			$this->assertSame( Secrets::email_hmac( $upper['email'] ), Secrets::email_hmac( 'Example@example.test' ) );
			$this->assertNotSame( Secrets::email_hmac( $upper['email'] ), Secrets::email_hmac( $lower['email'] ) );
			$contact = Privacy::export( 'Example@example.test' )['data'];
			$this->assertCount( 1, $contact );
			$fields = array_column( $contact[0]['data'], 'value', 'name' );
			$this->assertSame( 'Upper', $fields['First name'] );
			$this->assertSame( 'Example@example.test', $fields['Email'] );
			$this->assertStringStartsWith( 'v2.', Confirmation_Store::by_token( $tokens[0] )['payload'] );
			$this->assertFalse( Privacy::erase( $upper['email'] )['items_retained'] );
			$this->assertSame( array(), Confirmation_Store::by_token( $tokens[0] ) );
			$this->assertSame( array(), Storage::find( $form, $upper['submission_id'] ) );
			$this->assertSame( 'awaiting_email', Confirmation_Store::by_token( $tokens[1] )['state'] );
			$lower_id = (int) Confirmation_Store::by_token( $tokens[1] )['log_id'];
			$wpdb->update( Confirmation_Store::table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'log_id' => $lower_id ) );
			Confirmation_Store::expire();
			$this->assertSame( array(), Confirmation_Store::contact( $lower_id, Secrets::email_hmac( $lower['email'] ) ) );
			$this->assertSame( 'accepted_unverified', Storage::entry( $lower_id )['status'] );
		} finally {
			remove_filter( 'pre_wp_mail', $mail );
		}
	}

	public function test_consent_required_flag_and_short_failure_retention(): void {
		global $wpdb;
		$text = array( 'key' => 'news', 'html' => 'Receive updates', 'required' => false );
		$optional = Storage::consent_versions( 1, array( $text ) )['news'];
		$text['required'] = true;
		$required = Storage::consent_versions( 1, array( $text ) )['news'];
		$this->assertNotSame( $optional, $required );
		$this->assertStringContainsString( '(required)', Storage::consent_text( (string) $required )[0] );
		$claim = array( 'form' => 1, 'connection' => '', 'source' => array( 'type' => 'shortcode', 'id' => 0 ), 'email_hmac' => '', 'email_enc' => '', 'versions' => array( $required ), 'page_url' => '/offer/' );
		$failed = Storage::claim( $claim + array( 'uuid' => wp_generate_uuid4() ) );
		$ok = Storage::claim( $claim + array( 'uuid' => wp_generate_uuid4() ) );
		Storage::finish( $failed, 'failed', '', array() );
		Storage::finish( $ok, 'subscribed', '', array() );
		$this->assertSame( '', Storage::entry( $failed )['page_url'] );
		foreach ( array( $failed, $ok ) as $id ) {
			$wpdb->update( Storage::log_table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
		}
		Storage::retention();
		$this->assertSame( array(), Storage::entry( $failed ) );
		$this->assertSame( 'subscribed', Storage::entry( $ok )['status'] );
	}

	public function test_upgrade_protects_legacy_data_with_a_verified_exact_address(): void {
		global $wpdb;
		$seal = static function ( string $data ): string {
			$auth = defined( 'AUTH_KEY' ) && 'put your unique phrase here' !== AUTH_KEY ? AUTH_KEY : wp_salt( 'auth' );
			$secure = defined( 'SECURE_AUTH_KEY' ) && 'put your unique phrase here' !== SECURE_AUTH_KEY ? SECURE_AUTH_KEY : wp_salt( 'secure_auth' );
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 'v1.' . base64_encode( $nonce . sodium_crypto_secretbox( $data, $nonce, hash_hkdf( 'sha256', $auth . $secure, 32, 'tickloom-signups' ) ) );
		};
		$credentials = wp_json_encode( array( 'api_key' => 'previous-us20' ) );
		$conn = 'conn_123456789abc';
		update_option( Connections::OPTION, array( $conn => array( 'provider' => 'mailchimp', 'label' => 'Existing', 'sealed' => $seal( $credentials ) ) ), false );
		update_option( Settings::OPTION, array( 'local_email' => true ), false );
		$email = 'Mailbox@example.test';
		$legacy = hash_hmac( 'sha256', strtolower( $email ), Secrets::site_key() );
		$claim = array( 'form' => 1, 'connection' => $conn, 'source' => array( 'type' => 'shortcode', 'id' => 0 ), 'email_hmac' => $legacy, 'versions' => array(), 'page_url' => home_url( '/legacy/' ) );
		$known = Storage::claim( $claim + array( 'uuid' => wp_generate_uuid4(), 'email_enc' => $seal( $email ) ) );
		$unknown = Storage::claim( $claim + array( 'uuid' => wp_generate_uuid4(), 'email_enc' => '' ) );
		$proof = bin2hex( random_bytes( 32 ) );
		$payload = $seal( wp_json_encode( array( 'email' => $email, 'first_name' => 'Pending' ) ) );
		$this->assertTrue( Confirmation_Store::reserve( $known, str_repeat( 'a', 64 ), $legacy, $proof, str_repeat( 'b', 64 ), $payload ) );
		update_option( Storage::VERSION_OPTION, '2', false );
		Storage::upgrade();
		Storage::upgrade();
		$this->assertSame( '3', get_option( Storage::VERSION_OPTION ) );
		$this->assertStringStartsWith( 'v2.', Connections::all()[ $conn ]['sealed'] );
		$this->assertSame( 'previous-us20', Connections::open( $conn )[1]['api_key'] );
		$this->assertSame( '', Storage::entry( $known )['page_url'] );
		$this->assertSame( $email, Secrets::decrypt( Storage::entry( $known )['email_enc'] ) );
		$this->assertSame( Secrets::email_hmac( $email ), Confirmation_Store::by_token( $proof )['subject'] );
		$this->assertStringStartsWith( 'v2.', Confirmation_Store::by_token( $proof )['payload'] );
		$this->assertCount( 1, Privacy::export( $email )['data'] );
		$this->assertSame( array(), Privacy::export( strtolower( $email ) )['data'] );
		$this->assertSame( $legacy, Storage::entry( $unknown )['email_hmac'] );
		$this->assertSame( '', Storage::entry( $unknown )['page_url'] );
	}

	private static function response( int $code, $body ): array {
		return array( 'headers' => array(), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'response' => array( 'code' => $code ) );
	}

	private function form( string $provider, string $list, array $credentials, string $name = 'Confirmation test' ): int {
		list( $connection ) = Connections::save( '', $provider, $name, $credentials );
		$config = Form_Config::defaults();
		$config['connection_id'] = $connection;
		$config['target']['list_id'] = $list;
		$config['target']['confirm_before_delivery'] = true;
		$config['antispam']['min_seconds'] = 0;
		$config['success']['type'] = 'coupon';
		$config['success']['coupon_text'] = 'CONFIRMED-ONLY';
		Connections::validate_form( $config );
		return Forms::save( 0, $name, 'publish', $config );
	}

	private static function submission( int $form, string $email, array $extra = array() ): array {
		$source = array( 'type' => 'bar', 'id' => 51 );
		$rev = Form_Config::revision( Forms::published( $form ) );
		return $extra + array(
			'form_id'       => $form,
			'email'         => $email,
			'submission_id' => wp_generate_uuid4(),
			'token'         => Token::issue( $form, $rev ),
			'consents'      => array( 'newsletter' => true ),
			'source'        => $source,
			'source_ticket' => Token::source( $form, $rev, $source['type'], $source['id'], time() + HOUR_IN_SECONDS ),
		);
	}

	public function test_site_verification_delivers_once_across_forms_and_preserves_consent(): void {
		$credentials = array( 'api_key' => 'fixture-us20' );
		$form = $this->form( 'mailchimp', 'audience', $credentials );
		$second = $this->form( 'mailchimp', 'audience', $credentials, 'Second placement' );
		update_option( Settings::OPTION, array( 'notification' => 'alerts@example.test' ), false );
		$requests = 0;
		$writes = 0;
		$emails = array();
		$events = array();
		$mail = static function ( $pre, $args ) use ( &$emails ) {
			$emails[] = $args['message'];
			return true;
		};
		$event = static function ( $id, $context ) use ( &$events ) { $events[$id] = $context; };
		$fixture = function ( $pre, $request, $url ) use ( &$requests, &$writes, &$emails ) {
			$this->assertStringStartsWith( 'https://us20.api.mailchimp.com/3.0/lists/audience/members/', $url );
			++$requests;
			if ( 'GET' === $request['method'] ) {
				return self::response( 404, array() );
			}
			++$writes;
			preg_match( '/[?&]key=([a-f0-9]{64})/', $emails[0], $match );
			$this->assertSame( 'sending', Confirmation::accept( $match[1] )['state'], 'A concurrent reader cannot send again.' );
			$body = json_decode( $request['body'], true );
			$this->assertSame( 'subscribed', $body['status_if_new'] );
			return self::response( 200, array( 'status' => 'subscribed' ) );
		};
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		add_filter( 'pre_http_request', $fixture, 20, 3 );
		add_action( 'tickloom_signups_confirmed', $event, 10, 2 );
		try {
			$data = self::submission( $form, 'site-doi@example.test' );
			$reply = Submit::run( $data );
			$this->assertSame( 'pending_confirmation', $reply['status'] );
			$this->assertSame( array( 'type' => 'message' ), $reply['action'] );
			$this->assertSame( 0, $requests );
			$this->assertSame( $reply, Submit::run( $data ) );
			$other = self::submission( $second, $data['email'], array( 'source_ticket' => 'invalid' ) );
			$this->assertSame( $reply, Submit::run( $other ) );
			$this->assertCount( 1, $emails, 'Two forms on the same list share one verification.' );
			preg_match( '/[?&]key=([a-f0-9]{64})/', $emails[0], $match );
			$this->assertNotEmpty( $match );
			$this->assertSame( array(), Confirmation::accept( str_repeat( '0', 64 ) ) );
			$this->assertSame( 'awaiting_email', Confirmation_Store::by_token( $match[1] )['state'] );
			$this->assertSame( 'confirmed', Confirmation::accept( $match[1] )['state'] );
			$this->assertSame( 'confirmed', Confirmation::accept( $match[1] )['state'] );
			$this->assertSame( 1, $writes );
			$this->assertCount( 1, $events );
			$this->assertCount( 2, $emails, 'One invitation and one notification, including after a replay.' );
			$this->assertStringContainsString( '#' . $form, $emails[1] );
			$this->assertStringNotContainsString( $data['email'], $emails[1] );
			$this->assertSame( array( 'type' => 'bar', 'id' => 51 ), array_values( $events )[0]['source'] );
			$this->assertNull( Confirmation_Store::by_token( $match[1] )['payload'] );
			$this->assertSame( 'confirmed', Storage::find( $form, $data['submission_id'] )['status'] );
			$this->assertSame( 'shortcode', Storage::find( $second, $other['submission_id'] )['source_type'] );
			$this->assertCount( 2, Privacy::export( $data['email'] )['data'] );
			$this->assertTrue( Privacy::erase( $data['email'] )['items_removed'] );
			$this->assertSame( array(), Confirmation::accept( $match[1] ) );
		} finally {
			remove_filter( 'pre_wp_mail', $mail );
			remove_filter( 'pre_http_request', $fixture, 20 );
			remove_action( 'tickloom_signups_confirmed', $event );
		}
	}

	public function test_getresponse_accepts_import_then_waits_for_exact_list(): void {
		global $wpdb;
		$form = $this->form( 'getresponse', 'fixture-list', array( 'api_key' => 'fixture' ) );
		$email = 'getresponse-doi@example.test';
		$token = '';
		$writes = 0;
		$available = false;
		$mail = static function ( $pre, $args ) use ( &$token ) {
			preg_match( '/[?&]key=([a-f0-9]{64})/', $args['message'], $match );
			$token = $match[1];
			return true;
		};
		$fixture = function ( $pre, $request, $url ) use ( $email, &$writes, &$available ) {
			$this->assertStringStartsWith( 'https://api.getresponse.com/v3/contacts', $url );
			$this->assertSame( 'api-key fixture', $request['headers']['X-Auth-Token'] );
			if ( 'POST' === $request['method'] ) {
				$body = json_decode( $request['body'], true );
				$this->assertSame( array( 'email' => $email, 'campaign' => array( 'campaignId' => 'fixture-list' ) ), $body );
				++$writes;
				return self::response( 202, '' );
			}
			$list = $available ? 'fixture-list' : 'different-list';
			return self::response( 200, array( array( 'email' => $email, 'campaign' => array( 'campaignId' => $list ) ) ) );
		};
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		add_filter( 'pre_http_request', $fixture, 20, 3 );
		try {
			$data = self::submission( $form, $email );
			$this->assertSame( 'pending_confirmation', Submit::run( $data )['status'] );
			$this->assertSame( 'waiting_provider', Confirmation::accept( $token )['state'] );
			$this->assertSame( 'pending_confirmation', Storage::find( $form, $data['submission_id'] )['status'] );
			$this->assertNotFalse( wp_next_scheduled( Confirmation::CHECK ) );
			$id = (int) Confirmation_Store::by_token( $token )['log_id'];
			$wpdb->update( Confirmation_Store::table(), array( 'next_check' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'log_id' => $id ) );
			Confirmation::check_due();
			$this->assertSame( 'waiting_provider', Confirmation_Store::by_token( $token )['state'] );
			$available = true;
			$wpdb->update( Confirmation_Store::table(), array( 'next_check' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'log_id' => $id ) );
			Confirmation::check_due();
			$this->assertSame( 'confirmed', Confirmation_Store::by_token( $token )['state'] );
			$this->assertSame( 1, $writes, 'Read-back never repeats the queued import.' );
		} finally {
			remove_filter( 'pre_http_request', $fixture, 20 );
			remove_filter( 'pre_wp_mail', $mail );
		}
	}

	public function test_editing_consent_revokes_the_previous_invitation(): void {
		$form = $this->form( 'mailchimp', 'another-audience', array( 'api_key' => 'fixture-us20' ) );
		$tokens = array();
		$mail = static function ( $pre, $args ) use ( &$tokens ) {
			preg_match( '/[?&]key=([a-f0-9]{64})/', $args['message'], $match );
			$tokens[] = $match[1];
			return true;
		};
		$no_calls = static fn() => new WP_Error( 'unexpected', 'The previous consent must not be used.' );
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		add_filter( 'pre_http_request', $no_calls, 20 );
		try {
			$initial = self::submission( $form, 'revised-doi@example.test' );
			Submit::run( $initial );
			$this->assertCount( 1, $tokens );
			$config = Forms::published( $form );
			$config['consents'][0]['html'] = 'A different consent statement.';
			Forms::save( $form, 'Revised consent', 'publish', $config );
			$this->assertSame( 'cancelled', Confirmation::accept( $tokens[0] )['state'] );
			$this->assertNull( Confirmation_Store::by_token( $tokens[0] )['payload'] );
			$this->assertSame( 'confirmation_form_changed', Storage::find( $form, $initial['submission_id'] )['last_error'] );
			Submit::run( self::submission( $form, $initial['email'] ) );
			$this->assertCount( 2, $tokens );
			$this->assertNotSame( $tokens[0], $tokens[1] );
			$this->assertSame( 'awaiting_email', Confirmation_Store::by_token( $tokens[1] )['state'] );
		} finally {
			remove_filter( 'pre_wp_mail', $mail );
			remove_filter( 'pre_http_request', $no_calls, 20 );
		}
	}

	public function test_preflight_failure_retries_without_repeating_an_uncertain_write(): void {
		global $wpdb;
		$form = $this->form( 'mailchimp', 'retry-audience', array( 'api_key' => 'fixture-us20' ) );
		$token = '';
		$lookups = 0;
		$writes = 0;
		$fail_write = false;
		$mail = static function ( $pre, $args ) use ( &$token ) {
			preg_match( '/[?&]key=([a-f0-9]{64})/', $args['message'], $match );
			$token = $match[1];
			return true;
		};
		$http = static function ( $pre, $args ) use ( &$lookups, &$writes, &$fail_write ) {
			if ( 'GET' === $args['method'] ) {
				if ( 1 === ++$lookups ) {
					return array_replace( self::response( 429, array() ), array( 'headers' => array( 'retry-after' => '180' ) ) );
				}
				return self::response( 404, array() );
			}
			++$writes;
			return $fail_write ? self::response( 503, array() ) : self::response( 200, array( 'status' => 'subscribed' ) );
		};
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		add_filter( 'pre_http_request', $http, 20, 2 );
		try {
			Submit::run( self::submission( $form, 'retry-doi@example.test' ) );
			$row = Confirmation::accept( $token );
			$this->assertSame( 'retry_delivery', $row['state'] );
			$this->assertGreaterThanOrEqual( time() + 175, strtotime( $row['next_check'] . ' UTC' ) );
			$this->assertSame( 0, $writes );
			$wpdb->update( Confirmation_Store::table(), array( 'next_check' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'log_id' => (int) $row['log_id'] ) );
			Confirmation::check_due();
			$this->assertSame( 'confirmed', Confirmation_Store::by_token( $token )['state'] );
			$this->assertSame( 1, $writes );
			$fail_write = true;
			Submit::run( self::submission( $form, 'uncertain-doi@example.test' ) );
			$this->assertSame( 'unverified', Confirmation::accept( $token )['state'] );
			Confirmation::check_due();
			$this->assertSame( 2, $writes, 'A response error after a write is never silently replayed.' );
		} finally {
			remove_filter( 'pre_wp_mail', $mail );
			remove_filter( 'pre_http_request', $http, 20 );
		}
	}

	public function test_getresponse_does_not_retry_delivery_when_conflict_lookup_fails(): void {
		$form   = $this->form( 'getresponse', 'fixture-list', array( 'api_key' => 'fixture' ) );
		$token  = '';
		$reads  = 0;
		$writes = 0;
		$mail = static function ( $pre, $args ) use ( &$token ) {
			preg_match( '/[?&]key=([a-f0-9]{64})/', $args['message'], $match );
			$token = $match[1];
			return true;
		};
		$http = static function ( $pre, $args ) use ( &$reads, &$writes ) {
			if ( 'GET' === $args['method'] ) {
				return self::response( 1 === ++$reads ? 200 : 503, array() );
			}
			++$writes;
			return self::response( 409, array() );
		};
		add_filter( 'pre_wp_mail', $mail, 10, 2 );
		add_filter( 'pre_http_request', $http, 20, 2 );
		try {
			Submit::run( self::submission( $form, 'getresponse-conflict@example.test' ) );
			$this->assertSame( 'unverified', Confirmation::accept( $token )['state'] );
			Confirmation::check_due();
			$this->assertSame( 2, $reads );
			$this->assertSame( 1, $writes );
		} finally {
			remove_filter( 'pre_wp_mail', $mail );
			remove_filter( 'pre_http_request', $http, 20 );
		}
	}

	public function test_sendy_and_activecampaign_require_verified_list_membership(): void {
		$registry = Connections::providers();
		$credentials = array( 'base_url' => 'https://mailer.example.test/sendy', 'api_key' => 'fixture' );
		$member = false;
		$sendy_writes = 0;
		$active_writes = 0;
		$fixture = function ( $pre, $request, $url ) use ( &$member, &$sendy_writes, &$active_writes ) {
			if ( str_contains( $url, 'mailer.example.test' ) ) {
				parse_str( $request['body'], $sent );
				$this->assertSame( 'fixture', $sent['api_key'] );
				$this->assertSame( 'application/x-www-form-urlencoded', $request['headers']['Content-Type'] );
				if ( str_ends_with( $url, '/subscription-status.php' ) ) {
					$this->assertSame( 'opaqueList', $sent['list_id'] );
					return self::response( 200, $member ? 'Subscribed' : 'Email does not exist in list' );
				}
				$this->assertSame( 'https://mailer.example.test/sendy/subscribe', $url );
				$this->assertSame( 'true', $sent['silent'] );
				$this->assertSame( 'true', $sent['boolean'] );
				++$sendy_writes;
				$member = true;
				return self::response( 200, '1' );
			}
			$this->assertStringStartsWith( 'https://fixture.api-us1.com/api/3/', $url );
			$this->assertSame( 'fixture', $request['headers']['Api-Token'] );
			if ( str_contains( $url, '/contacts?email=' ) ) {
				return self::response( 200, array( 'contacts' => array() ) );
			}
			if ( str_ends_with( $url, '/contact/sync' ) ) {
				return self::response( 201, array( 'contact' => array( 'id' => '20' ) ) );
			}
			$this->assertStringEndsWith( '/contactLists', $url );
			$this->assertSame( array( 'contactList' => array( 'list' => 10, 'contact' => 20, 'status' => 1 ) ), json_decode( $request['body'], true ) );
			++$active_writes;
			return self::response( 201, array( 'contactList' => array( 'list' => '10', 'contact' => '20', 'status' => '1' ) ) );
		};
		add_filter( 'pre_http_request', $fixture, 20, 3 );
		try {
			$person = new \Tickloom\Signups\Subscriber( 'adapters@example.test', 'Studio', 10, wp_generate_uuid4(), array(), array(), '', gmdate( 'c' ) );
			$sendy = new \Tickloom\Signups\Target( 'opaqueList', array(), false, true );
			$this->assertSame( 'subscribed', $registry['sendy']->subscribe( $credentials, $person, $sendy )->status );
			$this->assertSame( 'already_subscribed', $registry['sendy']->subscribe( $credentials, $person, $sendy )->status );
			$this->assertSame( 1, $sendy_writes );
			$active = array( 'base_url' => 'https://fixture.api-us1.com/api/3', 'api_key' => 'fixture' );
			$this->assertSame( 'permanent_error', $registry['activecampaign']->subscribe( $active, $person, new \Tickloom\Signups\Target( '10', array(), false ) )->status );
			$this->assertSame( 'subscribed', $registry['activecampaign']->subscribe( $active, $person, new \Tickloom\Signups\Target( '10', array(), false, true ) )->status );
			$this->assertSame( 1, $active_writes );
			$this->assertSame( '', Http_Client::https_base( 'https://mailer.example.test/../other' ) );
			$this->assertSame( '', Http_Client::https_base( 'https://account:token@mailer.example.test/' ) );
		} finally {
			remove_filter( 'pre_http_request', $fixture, 20 );
		}
	}
}
