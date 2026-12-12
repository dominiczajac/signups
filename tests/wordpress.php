<?php
/** Native WordPress provider and persistence regression checks. */
use Tickloom\Signups\Admin;
use Tickloom\Signups\Brevo;
use Tickloom\Signups\Connections;
use Tickloom\Signups\Form_Config;
use Tickloom\Signups\Forms;
use Tickloom\Signups\Limiter;
use Tickloom\Signups\Mailchimp;
use Tickloom\Signups\Mailerlite;
use Tickloom\Signups\Privacy;
use Tickloom\Signups\Result;
use Tickloom\Signups\Secrets;
use Tickloom\Signups\Settings;
use Tickloom\Signups\Storage;
use Tickloom\Signups\Submit;
use Tickloom\Signups\Subscriber;
use Tickloom\Signups\Target;
use Tickloom\Signups\Token;
use Tickloom\Signups\Webhook;

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Use a disposable local WordPress site.' );
}
if ( ! class_exists( Admin::class ) ) {
	require WP_PLUGIN_DIR . '/tickloom-signups/includes/class-admin.php';
}

function tickloom_test_assert( $ok, string $test ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $test );
	}
}

$now = time();
$token = Token::issue( 10, 'rhash', $now );
tickloom_test_assert( $now === Token::verify( $token, 10, 'rhash', $now + 1 ), 'valid token' );
tickloom_test_assert( 0 === Token::verify( $token, 11, 'rhash', $now + 1 ) && 0 === Token::verify( $token, 10, 'other', $now + 1 ), 'form and consent binding' );
tickloom_test_assert( 0 === Token::verify( substr( $token, 1 ), 10, 'rhash', $now + 1 ), 'tampered token rejected' );
tickloom_test_assert( 0 === Token::verify( $token, 10, 'rhash', $now + 7200 ), 'expiry' );
tickloom_test_assert( '' === Webhook::url( 'https://127.0.0.1/fixture' ) && '' === Webhook::url( 'http://example.com/fixture' ), 'HTTPS webhook policy' );

foreach ( array( 200 => 'subscribed', 201 => 'subscribed', 400 => 'permanent_error', 401 => 'permanent_error', 404 => 'permanent_error', 429 => 'retryable_error', 500 => 'retryable_error', 0 => 'retryable_error' ) as $code => $status ) {
	tickloom_test_assert( $status === Result::http( $code )->status, 'shared HTTP mapping' );
}
$fixture = static function ( $pre, $request, $url ) {
	$code = 404;
	$data = array();
	if ( 'https://us20.api.mailchimp.com/3.0/lists/audience/members/' . md5( 'visitor@example.test' ) === $url && 'PUT' === $request['method'] ) {
		$body = json_decode( $request['body'], true );
		tickloom_test_assert( 'pending' === $body['status_if_new'] && 'Studio' === $body['merge_fields']['FNAME'], 'Mailchimp new member body' );
		$code = 200;
		$data = array( 'status' => 'pending' );
	} elseif ( str_starts_with( $url, 'https://us20.api.mailchimp.com/3.0/' ) && str_ends_with( $url, '/tags' ) ) {
		$body = json_decode( $request['body'], true );
		tickloom_test_assert( array( 'name' => 'launch', 'status' => 'active' ) === $body['tags'][0], 'Mailchimp tags body' );
		$code = 204;
	} elseif ( 'https://connect.mailerlite.com/api/subscribers' === $url && 'POST' === $request['method'] ) {
		$body = json_decode( $request['body'], true );
		tickloom_test_assert( array( '112' ) === $body['groups'] && 'Studio' === $body['fields']['name'], 'MailerLite group and name' );
		$code = 201;
		$data = array( 'data' => array( 'status' => 'unconfirmed' ) );
	} elseif ( 'https://api.brevo.com/v3/contacts/doubleOptinConfirmation' === $url && 'POST' === $request['method'] ) {
		$body = json_decode( $request['body'], true );
		tickloom_test_assert( array( 12 ) === $body['includeListIds'] && 3 === $body['templateId'] && 'Studio' === $body['attributes']['FIRSTNAME'], 'Brevo DOI body and endpoint' );
		$code = 201;
	} elseif ( 'https://api.brevo.com/v3/contacts' === $url && 'POST' === $request['method'] ) {
		$body = json_decode( $request['body'], true );
		tickloom_test_assert( array( 12 ) === $body['listIds'] && true === $body['updateEnabled'], 'Brevo direct signup body' );
		$code = 201;
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code ) );
};
add_filter( 'pre_http_request', $fixture, 20, 3 );
$person = new Subscriber( 'visitor@example.test', 'Studio', 10, wp_generate_uuid4(), array(), array(), '', gmdate( 'c' ) );
tickloom_test_assert( 'pending_confirmation' === ( new Mailchimp() )->subscribe( array( 'api_key' => 'fixture-us20' ), $person, new Target( 'audience', array( 'launch' ), true ) )->status, 'Mailchimp response' );
tickloom_test_assert( 'pending_confirmation' === ( new Mailerlite() )->subscribe( array( 'api_key' => 'fixture' ), $person, new Target( '112', array(), false ) )->status, 'MailerLite response' );
tickloom_test_assert( 'pending_confirmation' === ( new Brevo() )->subscribe( array( 'api_key' => 'fixture', 'template_id' => 3, 'redirection_url' => 'https://example.com/' ), $person, new Target( '12', array(), true ) )->status, 'Brevo DOI' );
tickloom_test_assert( 'subscribed' === ( new Brevo() )->subscribe( array( 'api_key' => 'fixture' ), $person, new Target( '12', array(), false ) )->status, 'Brevo direct signup' );
remove_filter( 'pre_http_request', $fixture, 20 );

$original_ip = $_SERVER['REMOTE_ADDR'] ?? '';
$_SERVER['REMOTE_ADDR'] = '192.0.2.19';
$limit = static fn() => array( 'form' => 2, 'site' => 3 );
add_filter( 'tickloom_signups_rate_limits', $limit );
tickloom_test_assert( Limiter::take( 1, $now ) && Limiter::take( 1, $now ) && ! Limiter::take( 1, $now ), 'form limit' );
tickloom_test_assert( Limiter::take( 2, $now ) && ! Limiter::take( 3, $now ) && Limiter::take( 1, $now + 601 ), 'site limit and window' );
$_SERVER['REMOTE_ADDR'] = $original_ip;
remove_filter( 'tickloom_signups_rate_limits', $limit );

list( $connection ) = Connections::save( '', 'webhook', 'Contract fixture', array( 'url' => 'https://example.com/tickloom-signup-fixture' ) );
update_option( 'tickloom_signups_test_connection', $connection, false );
update_option( 'tickloom_signups_test_deliveries', array( 'requests' => 0 ), false );
$base = Form_Config::defaults();
$base['connection_id'] = $connection;
$base['antispam']['min_seconds'] = 0;
$id = Forms::save( 0, 'Submission contract', 'publish', $base );
$data = array(
	'form_id' => $id,
	'token' => Token::issue( $id, Form_Config::revision( $base ) ),
	'submission_id' => wp_generate_uuid4(),
	'email' => 'privacy@example.test',
	'consents' => array( 'newsletter' => true ),
);
tickloom_test_assert( 'consent_required' === Submit::run( array_replace( $data, array( 'consents' => array() ) ) )['code'], 'required consent' );
$first = Submit::run( $data );
$again = Submit::run( $data );
tickloom_test_assert( 'ok' === $first['status'] && $first === $again, 'real database idempotency' );
tickloom_test_assert( 1 === get_option( 'tickloom_signups_test_deliveries' )['requests'], 'one delivery' );
$row = Storage::find( $id, $data['submission_id'] );
tickloom_test_assert( ! $row['email_enc'] && Secrets::email_hmac( $data['email'] ) === $row['email_hmac'], 'no stored email by default' );
$base['consents'][0]['html'] = 'A revised consent statement.';
Forms::save( $id, 'Submission contract', 'publish', $base );
$version = Storage::consent_versions( $id, $base['consents'] )['newsletter'];
tickloom_test_assert( (int) $row['consent_version_ids'] !== $version && 'expired_token' === Submit::run( $data )['code'], 'consent version and stale cached form' );
$export = Privacy::export( 'privacy@example.test' );
tickloom_test_assert( 1 === count( $export['data'] ) && str_contains( wp_json_encode( $export ), 'I agree to receive the newsletter.' ), 'privacy export retains original consent' );
tickloom_test_assert( Privacy::erase( 'privacy@example.test' )['items_removed'] && ! Privacy::export( 'privacy@example.test' )['data'], 'privacy erasure' );
tickloom_test_assert( "'=SUM(A1)" === Admin::csv_cell( '=SUM(A1)' ) && "' +1" === Admin::csv_cell( ' +1' ) && 'normal' === Admin::csv_cell( 'normal' ), 'CSV formula guard' );
echo "PASS Signup WordPress contracts\n";
