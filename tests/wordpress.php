<?php
/** Run native WordPress contracts using the installed plugin and disposable database. */
if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Use a disposable local WordPress site.' );
}
require __DIR__ . '/contracts.php';

$assert = static function ( $ok, string $test ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $test );
	}
};
foreach ( array( 'tokens', 'providers', 'limits', 'persistence', 'csv', 'config_size' ) as $case ) {
	( 'tickloom_test_' . $case )( $assert );
}
echo "PASS Signup WordPress contracts\n";
