<?php
/** Seed real published block and shortcode forms. */
use Tickloom\Signups\Connections;
use Tickloom\Signups\Form_Config;
use Tickloom\Signups\Forms;

if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'The fixture requires a disposable local site.' );
}
list( $connection, $secret ) = Connections::save( '', 'webhook', 'Test destination', array( 'url' => 'https://example.com/tickloom-signup-fixture' ) );
update_option( 'tickloom_signups_test_connection', $connection, false );
update_option( 'tickloom_signups_test_deliveries', array( 'requests' => 0 ), false );
$base = Form_Config::defaults();
$base['connection_id'] = $connection;
$base['antispam']['min_seconds'] = 1;
$base['fields']['first_name']['enabled'] = true;
$base['consents'][0]['key'] = 'email';
$base['success']['message'] = 'Thanks for joining the studio newsletter.';
$base['success']['type'] = 'coupon';
$base['success']['coupon_text'] = 'STUDIO20';
$block_id = Forms::save( 0, 'Studio signup', 'publish', $base );
$shortcode_id = Forms::save( 0, 'Studio shortcode signup', 'publish', $base );
$confirm = $base;
list( $confirm['connection_id'] ) = Connections::save( '', 'mailchimp', 'Verification fixture', array( 'api_key' => 'browser-fixture-us90' ) );
$confirm['target']['list_id'] = 'browser-audience';
$confirm['target']['confirm_before_delivery'] = true;
$confirm['success']['coupon_text'] = 'AFTER-DOI';
$verified_form = Forms::save( 0, 'Site verification fixture', 'publish', $confirm );
delete_option( 'tickloom_signups_test_confirmation_url' );
update_option( 'tickloom_signups_test_verified_deliveries', 0, false );
$pages = array();
$page_ids = array();
foreach ( array(
	'block' => '<!-- wp:tickloom/signup-form {"formId":' . $block_id . '} /-->',
	'shortcode' => '[tickloom_signup id="' . $shortcode_id . '"]',
	'verification' => '[tickloom_signup id="' . $verified_form . '"]',
	'plain' => '<p>A page without a signup form.</p>',
) as $type => $content ) {
	$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'signup-' . $type, 'post_title' => 'Studio ' . $type, 'post_content' => $content ) );
	$pages[ $type ] = get_permalink( $id );
	$page_ids[ $type ] = $id;
}
echo wp_json_encode( array( 'forms' => array( $block_id, $shortcode_id ), 'pages' => $pages, 'page_ids' => $page_ids ) );
