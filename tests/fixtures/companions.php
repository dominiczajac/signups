<?php
/** Seed campaigns in separately installed companion plugins. */
use Tickloom\Signups\Form_Config;
use Tickloom\Signups\Forms;
use Tickloom\Signups\Settings;

if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'The fixture requires a disposable local site.' );
}
$settings = Settings::get();
$settings['data_layer'] = true;
update_option( Settings::OPTION, $settings, false );
$config = Form_Config::defaults();
$config['connection_id'] = get_option( 'tickloom_signups_test_connection' );
$config['antispam']['min_seconds'] = 1;
$config['success']['message'] = 'Thanks for joining from the popup.';
$popup_form = Forms::save( 0, 'Popup signup', 'publish', $config );
$config['layout'] = 'inline';
$config['success']['message'] = 'Thanks for joining from the bar.';
$config['success']['close_container'] = false;
$bar_form = Forms::save( 0, 'Bar signup', 'publish', $config );
$popup_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'signup-popup', 'post_title' => 'Popup signup fixture' ) );
$bar_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'signup-bar', 'post_title' => 'Bar signup fixture' ) );
$popup = \Tickloom\Popups\Repository::save( 0, 0, 'Signup popup', 'publish', array(
	'message_html' => '<h2>Join the studio newsletter</h2>',
	'open_after' => '1',
	'targeting_controls' => '1',
	'display_scope' => 'site',
	'include_rules' => (string) $popup_page,
	'form_choice' => 'signups:' . $popup_form,
	'subscriber_controls' => '1',
	'hide_for_subscribers' => '1',
) );
$bar = \Tickloom\PromoBars\Repository::save( 0, 0, 'Signup bar', 'publish', array(
	'message_html' => '<p>Newsletter offers</p>',
	'display_scope' => 'site',
	'include_paths' => (string) $bar_page,
	'position' => 'top',
	'form_choice' => 'signups:' . $bar_form,
	'subscriber_controls' => '1',
	'hide_for_subscribers' => '1',
) );
$redirect_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'signup-redirect', 'post_title' => 'Redirect signup fixture' ) );
$destination = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'signup-thanks', 'post_title' => 'Signup completed' ) );
$config['success']['type'] = 'redirect';
$config['success']['redirect_url'] = get_permalink( $destination );
$redirect_form = Forms::save( 0, 'Redirect signup', 'publish', $config );
$redirect = \Tickloom\Popups\Repository::save( 0, 0, 'Redirect popup', 'publish', array(
	'message_html' => '<h2>Get studio news</h2>',
	'form_choice' => 'signups:' . $redirect_form,
) );
$legacy = \Tickloom\Popups\Repository::save( 0, 0, 'Built-in form', 'publish', array(
	'message_html' => '<h2>Join the local list</h2>',
	'lead_controls' => '1',
	'collect_email' => '1',
	'lead_consent' => 'I agree to receive the studio newsletter.',
) );
echo wp_json_encode( array(
	'popup' => array( 'id' => $popup, 'form' => $popup_form, 'page' => get_permalink( $popup_page ) ),
	'bar' => array( 'id' => $bar, 'form' => $bar_form, 'page' => get_permalink( $bar_page ) ),
	'redirect' => array( 'id' => $redirect, 'page' => get_permalink( $redirect_page ), 'destination' => get_permalink( $destination ) ),
	'legacy' => array( 'id' => $legacy, 'page' => get_permalink( $redirect_page ) ),
) );
