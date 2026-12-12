<?php
/** Run the same contracts in the WordPress Core test suite. */
final class SignupsTest extends WP_UnitTestCase {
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
}
