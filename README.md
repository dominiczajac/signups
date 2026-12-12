# Tickloom Signups

Tickloom Signups connects a reusable WordPress signup form to Mailchimp, MailerLite, Brevo or an HTTPS webhook. It includes a local consent history, configurable retention and a native block and shortcode.

Build the WordPress installer with Python 3 and run the WordPress-Extra checks before opening a PR. The ZIP contains the runtime PHP, static browser assets, block metadata, license and directory readme.

    python3 scripts/build.py
    composer install
    vendor/bin/phpcs --standard=WordPress-Extra tickloom-signups.php uninstall.php includes

[WordPress readme](readme.txt) · [Tickloom integration contract](docs/tickloom-contract.md)
