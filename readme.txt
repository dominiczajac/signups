=== Tickloom Signups ===
Contributors: ddoomm
Tags: newsletter, mailchimp, signup form, email subscribe, gdpr
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Collect email signups with a lightweight WordPress form and use the newsletter service you already have.

== Description ==

Create a signup form, connect your email provider and place the form in a block, with a shortcode, or in a compatible Tickloom popup or bar. Tickloom Signups keeps the public page cacheable and sends the signup directly to the configured destination from WordPress.

* Use a stacked form or a compact inline layout. Set labels, colors, consent statements and what visitors see after submitting.
* Connect Mailchimp, MailerLite, Brevo or a signed HTTPS webhook.
* Keep a local history of delivery and accepted consent versions. Store encrypted email addresses only if you enable the setting.
* Show a confirmation, open a page on your site, offer a public media file, or display a coupon code.
* Check the token route and site settings in Troubleshooting. Configure an optional subscriber flag for compatible Tickloom campaigns and a data layer event without names or email addresses.

Tickloom Signups is free and does not send newsletter campaigns. Use your connected service for sending and managing your audience.

== Installation ==

1. Install and activate Tickloom Signups on the site that will collect signups. On Multisite, activate it separately on each site.
2. Open **Tickloom Signups > Connections**, save the destination and select **Test connection** to load its audience, group or list names.
3. Create and publish a form with a connection and at least one required consent statement.
4. Insert the **Tickloom Signup Form** block or copy the form's shortcode, such as [tickloom_signup id="123"].
5. Keep the token and submission endpoints out of page and CDN caches. The rest of the page can remain cached.

== External services ==

Only your configured provider receives signup data. Connecting or testing a provider makes an authenticated request to that provider. The plugin does not load a provider's form script on your website.

= Mailchimp =

Tickloom sends the submitted email and optional first name to the selected Mailchimp audience. If configured, it sets the new subscriber's opt-in status and applies the entered tags. The server uses the data center in your API key. [Terms](https://mailchimp.com/legal/terms/) · [Privacy](https://www.intuit.com/privacy/statement/) · [API](https://mailchimp.com/developer/marketing/api/lists/members/upsert-member).

= MailerLite =

Tickloom sends the submitted email and optional first name to the selected MailerLite group. Manage double opt-in for API and integrations in your MailerLite account. [Terms](https://www.mailerlite.com/legal/terms-of-service) · [Privacy](https://www.mailerlite.com/legal/privacy-policy) · [API](https://developers.mailerlite.com/api/subscribers).

= Brevo =

Tickloom sends the submitted email and optional first name to the selected Brevo list. Double opt-in uses the template and HTTPS confirmation page configured on the connection. [Terms](https://www.brevo.com/legal/termsofuse/) · [Privacy](https://www.brevo.com/legal/privacypolicy/) · [API](https://developers.brevo.com/reference/create-doi-contact).

= HTTPS webhook =

Your chosen endpoint receives the email, optional first name, consent version IDs, source, form ID, submission ID, UTC timestamp and the page URL without its query string. Requests carry an HMAC signature in X-Tickloom-Signature. Its timestamp and raw body are joined by a period when computing the signature. Keep the signing secret in the receiving service and review that service's terms and privacy policy. A connection test sends a signed test event without visitor data. The site's administrator controls the destination. By default, WordPress validates a public HTTPS destination and the plugin follows no redirects.

= Cloudflare Turnstile (optional) =

When a form requires verification, the browser loads Cloudflare's widget on interaction. WordPress checks its token with Cloudflare Siteverify before sending a signup. Cloudflare receives the data it needs to provide verification. [Terms](https://www.cloudflare.com/website-terms/) · [Privacy](https://www.cloudflare.com/privacypolicy/) · [Server-side validation](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).

== Frequently Asked Questions ==

= Can I use a cache plugin or Cloudflare? =

Yes. Exclude /wp-json/tickloom-signups/v1/* and the equivalent rest_route requests from page and CDN cache rules. Clear the pages that embed a form after changing it. The form fetches a short-lived token on interaction and checks its revision against the saved configuration.

= Do you store email addresses? =

Local email storage is off by default. The log still records a keyed email hash, UTC time, consent versions, source, page path and delivery status. If you turn on local email storage, addresses are encrypted using PHP sodium. Turning that setting off clears the locally stored address ciphertexts. The selected delivery service still receives the address. WordPress Privacy Tools export or erase the locally identifiable record. Requests to your delivery service are managed with that service.

= What happens if I change the WordPress authentication keys? =

Changing AUTH_KEY or SECURE_AUTH_KEY in wp-config.php makes the previously encrypted connection credentials and local email addresses unreadable. Connection secrets must then be entered again. If WordPress supplies keys through its salts, changing those values has the same effect.

= Does it work without JavaScript? =

The shortcode and block use a native HTML form fallback. A form that requires Cloudflare Turnstile uses JavaScript to complete that verification.

= Does the download action protect a file? =

It offers a convenient link to a Media Library file. Users who already have the URL can use it directly. The coupon action displays a code that you maintain in your store.

= Can I combine it with other Tickloom plugins? =

Compatible Tickloom Popups and Promo Bars versions can display a published form and react to an accepted signup. In a bar, the Inline layout keeps the email and button together when space allows. Explore [Tickloom Popups](https://wordpress.org/plugins/tickloom-popups/), [Tickloom Notification & Promo Bars](https://wordpress.org/plugins/tickloom-notification-promo-bars/) and [Tickloom Countdown Timers](https://wordpress.org/plugins/tickloom-countdown-timers/).

= How long is signup data kept? =

The default log retention period is 90 days. Set the period for your site in Settings. Deactivation clears the scheduled retention event. Choose the uninstall cleanup option if you want to delete site data when uninstalling.

== Changelog ==

= 1.0.0 =
* Add reusable forms, a block and shortcode, four destinations and configurable success actions.
* Add consent versions, the local delivery log, CSV export and WordPress privacy tools.
* Add cache-independent submission tokens, honeypot, rate limits and optional Turnstile verification.
