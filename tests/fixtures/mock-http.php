<?php
/** Local-only fixture for mocked provider deliveries. */
if ( 'local' !== wp_get_environment_type() ) {
	return;
}
add_filter(
	'pre_http_request',
	static function ( $pre, $request, $url ) {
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
