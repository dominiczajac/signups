# Tickloom Signups

Tickloom Signups connects a reusable WordPress signup form to Mailchimp, MailerLite, GetResponse, ActiveCampaign, Sendy, Brevo or an HTTPS webhook. It includes a local consent history, configurable retention and confirmation before list delivery.

Build the WordPress installer with Python 3 and run the WordPress-Extra checks before opening a PR. The ZIP contains the runtime PHP, static browser assets, block metadata, license and directory readme.

    python3 scripts/build.py
    composer install
    vendor/bin/phpcs --standard=WordPress-Extra tickloom-signups.php uninstall.php includes

Run the integration tests with the [WordPress Core PHPUnit library](https://make.wordpress.org/core/handbook/testing/automated-testing/phpunit/). Point `WP_TESTS_CONFIG_FILE_PATH` at a configuration for a disposable database.

    WP_TESTS_DIR=/path/to/wp-tests vendor/bin/phpunit --bootstrap tests/bootstrap.php tests/SignupsTest.php

[WordPress readme](readme.txt) · [Tickloom integration contract](docs/tickloom-contract.md)
