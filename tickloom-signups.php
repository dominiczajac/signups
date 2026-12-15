<?php
/**
 * Plugin Name: Tickloom Signups
 * Description: Collect newsletter signups with a lightweight WordPress form and send them to the email service you already use.
 * Version: 1.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * License: GPL-3.0-only
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: tickloom-signups
 *
 * @package TickloomSignups
 */

namespace Tickloom\Signups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TICKLOOM_SIGNUPS_VERSION', '1.1.0' );
const SLUG = 'tickloom-signups';
const FILE = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-secrets.php';
require_once __DIR__ . '/includes/class-form-config.php';
require_once __DIR__ . '/includes/class-forms.php';
require_once __DIR__ . '/includes/class-storage.php';
require_once __DIR__ . '/includes/class-token.php';
require_once __DIR__ . '/includes/class-limiter.php';
require_once __DIR__ . '/includes/interface-provider.php';
require_once __DIR__ . '/includes/interface-membership-provider.php';
require_once __DIR__ . '/includes/class-result.php';
require_once __DIR__ . '/includes/class-subscriber.php';
require_once __DIR__ . '/includes/class-target.php';
require_once __DIR__ . '/includes/class-http-client.php';
require_once __DIR__ . '/includes/class-mailchimp.php';
require_once __DIR__ . '/includes/class-mailerlite.php';
require_once __DIR__ . '/includes/class-getresponse.php';
require_once __DIR__ . '/includes/class-activecampaign.php';
require_once __DIR__ . '/includes/class-sendy.php';
require_once __DIR__ . '/includes/class-brevo.php';
require_once __DIR__ . '/includes/class-webhook.php';
require_once __DIR__ . '/includes/class-connections.php';
require_once __DIR__ . '/includes/class-confirmation-store.php';
require_once __DIR__ . '/includes/class-confirmation.php';
require_once __DIR__ . '/includes/class-submit.php';
require_once __DIR__ . '/includes/class-frontend.php';
require_once __DIR__ . '/includes/class-privacy.php';

register_activation_hook( __FILE__, array( Storage::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Storage::class, 'deactivate' ) );
add_action( 'init', array( Forms::class, 'register' ) );
add_action( 'init', array( Frontend::class, 'register' ) );
add_action( Storage::CRON, array( Storage::class, 'retention' ) );
Submit::register();
Confirmation::register();
Privacy::register();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
	add_action( 'admin_init', array( Storage::class, 'upgrade' ) );
}
