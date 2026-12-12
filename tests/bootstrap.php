<?php
/** Bootstrap the WordPress PHPUnit suite with Signups and mocked provider traffic. */
$tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $tests_dir || ! is_file( $tests_dir . '/includes/functions.php' ) ) {
	throw new RuntimeException( 'Set WP_TESTS_DIR to the WordPress core PHPUnit test library.' );
}
$config = getenv( 'WP_TESTS_CONFIG_FILE_PATH' );
if ( $config ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', $config );
}
if ( ! defined( 'WP_ENVIRONMENT_TYPE' ) ) {
	define( 'WP_ENVIRONMENT_TYPE', 'local' );
}
// A disposable, process-local key independent of the test site's wp-config defaults.
define( 'TICKLOOM_SIGNUPS_DATA_KEY', bin2hex( random_bytes( 32 ) ) );
require_once $tests_dir . '/includes/functions.php';
tests_add_filter( 'muplugins_loaded', static function () {
	require dirname( __DIR__ ) . '/tickloom-signups.php';
	require __DIR__ . '/fixtures/mock-http.php';
} );
require $tests_dir . '/includes/bootstrap.php';
\Tickloom\Signups\Storage::activate( false );
require __DIR__ . '/contracts.php';
