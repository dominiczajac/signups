<?php
/** Local-only fixture for mocked provider deliveries. */
if ( 'local' !== wp_get_environment_type() ) {
	return;
}
add_filter(
	'pre_http_request',
	static function ( $pre, $request, $url ) {
		if ( 'https://us90.api.mailchimp.com/3.0/lists/browser-audience/members/' . md5( 'browser-doi@example.test' ) === $url ) {
			$code = 'PUT' === $request['method'] ? 200 : 404;
			if ( 200 === $code ) {
				update_option( 'tickloom_signups_test_verified_deliveries', 1 + (int) get_option( 'tickloom_signups_test_verified_deliveries' ), false );
			}
			return array( 'headers' => array(), 'body' => '{"status":"subscribed"}', 'response' => array( 'code' => $code ) );
		}
		if ( 'https://example.com/tickloom-signup-fixture' !== $url ) {
			return $pre;
		}
		$mock = json_decode( $request['body'] ?? '{}', true );
		$sign = $request['headers']['X-Tickloom-Signature'] ?? '';
		$ok   = preg_match( '/^t=([0-9]+),v1=([a-f0-9]{64})$/D', $sign, $parts );
		$conn = \Tickloom\Signups\Connections::open( get_option( 'tickloom_signups_test_connection', '' ) );
		$ok   = $ok && $conn && hash_equals( hash_hmac( 'sha256', $parts[1] . '.' . $request['body'], $conn[1]['secret'] ), $parts[2] );
		if ( ! $ok || ! is_array( $mock ) || ! in_array( $mock['event'], array( 'signup', 'connection_test' ), true ) ) {
			return new WP_Error( 'invalid_fixture_request', 'Webhook fixture received an unexpected request.' );
		}
		$count = get_option( 'tickloom_signups_test_deliveries', array( 'requests' => 0 ) );
		++$count['requests'];
		$count['source'] = $mock['source'] ?? array();
		$count['has_name'] = ! empty( $mock['first_name'] );
		$count['consents'] = $mock['consents'] ?? array();
		update_option( 'tickloom_signups_test_deliveries', $count, false );
		return array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 202 ) );
	},
	10,
	3
);
add_filter(
	'pre_wp_mail',
	static function ( $pre, $args ) {
		if ( ! in_array( 'browser-doi@example.test', (array) ( $args['to'] ?? array() ), true )
			|| ! preg_match( '~https?://\S+/wp-admin/admin-post\.php\?action=tickloom_signups_confirm&key=[a-f0-9]{64}~', $args['message'], $match ) ) {
			return $pre;
		}
		update_option( 'tickloom_signups_test_confirmation_url', $match[0], false );
		return true;
	},
	10,
	2
);
