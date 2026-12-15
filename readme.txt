=== Tickloom Signups ===
Contributors: ddoomm
Tags: newsletter, signup form, email marketing, email subscription, mailchimp
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Turn readers into newsletter subscribers with free WordPress signup forms. Connect your email service and offer a guide or coupon after signup.

== Description ==

Give readers a way to stay in touch while they are still on your page. Place a short signup form below an article, invite shoppers to join your list from a promo bar or offer a guide on a landing page. Choose where each signup goes and what the visitor sees next.

**Tickloom Signups is free and will stay free.** All features are included. Your email service handles newsletters and may charge for its own services.

= Grow your list with the tools you already use =

* **Keep your existing mailing list.** Connect Mailchimp, MailerLite, GetResponse, ActiveCampaign, Sendy or Brevo. A signed HTTPS webhook can deliver signups to another service you control.
* **Verify an address before adding it.** With email confirmation before delivery, WordPress waits for the recipient to confirm. You can offer a download or a coupon when the provider reports a new membership.
* **Design once and reuse the form.** Choose an inline or stacked layout. Preview labels, colors, consent text and button changes as you edit. Insert the same form with a block or shortcode.
* **See what happened to a signup.** Filter delivery records, check which consent text was accepted and export a CSV. Turn on email notifications if you want to hear about accepted signups.
* **Collect only what you need.** First names, long-term address storage, page paths and browser memory are optional and off by default. Choose a retention period and use WordPress privacy tools for local requests.
* **Keep the page cache on.** Each form requests a fresh token when someone interacts with it. A honeypot, a minimum completion time and request limits help filter automated submissions. Cloudflare Turnstile is optional.

= Use the same form across your site =

Select a published form in [Tickloom Popups](https://wordpress.org/plugins/tickloom-popups/) or [Tickloom Notification & Promo Bars](https://wordpress.org/plugins/tickloom-notification-promo-bars/). Add [Tickloom Countdown Timers](https://wordpress.org/plugins/tickloom-countdown-timers/) alongside an offer with a deadline. Signups also works on its own.

== Installation ==

1. Install and activate Tickloom Signups on the site that will collect signups. On Multisite, activate it separately on each site.
2. Open **Tickloom Signups > Connections**, save the destination and select **Test connection** to load its audience, group or list names.
3. Create and publish a form with a connection and at least one required consent statement.
4. Insert the **Tickloom Signup Form** block or copy the form's shortcode, such as [tickloom_signup id="123"].
5. Keep the token and submission endpoints out of page and CDN caches. The rest of the page can remain cached.

== External services ==

Signup delivery goes to the destination you configure. Site-owned confirmation also uses the site's email transport. Optional Turnstile uses Cloudflare, and an enabled data layer can be consumed by tags you configure. Connecting or testing a provider makes an authenticated request to that provider.

= Mailchimp =

Tickloom sends the submitted email and optional first name to the selected Mailchimp audience. The site can send a confirmation link first or use Mailchimp's existing opt-in flow. The server uses the data center in your API key. [Terms](https://mailchimp.com/legal/terms/) · [Privacy](https://www.intuit.com/privacy/statement/) · [API](https://mailchimp.com/developer/marketing/api/lists/members/upsert-member).

= MailerLite =

Tickloom sends the submitted email and optional first name to the selected MailerLite group. The optional site confirmation precedes submission to MailerLite. MailerLite can also require confirmation according to its account settings for APIs and integrations. [Terms](https://www.mailerlite.com/legal/terms-of-service) · [Privacy](https://www.mailerlite.com/legal/privacy-policy) · [API](https://developers.mailerlite.com/api/subscribers).

= GetResponse =

WordPress verifies the email address before posting the email and optional name to the selected GetResponse list. WordPress checks membership in that list after the asynchronous import acknowledges the submission. GetResponse list settings can apply an additional confirmation step. [Terms](https://www.getresponse.com/legal) · [Privacy](https://www.getresponse.com/legal/privacy.html) · [API](https://apireference.getresponse.com/).

= ActiveCampaign =

WordPress verifies the email address before syncing the email, optional name and selected list membership with the configured ActiveCampaign account. [Terms](https://www.activecampaign.com/legal/terms-of-service) · [Privacy](https://www.activecampaign.com/legal/privacy-policy) · [API](https://developers.activecampaign.com/reference/update-list-status-for-contact).

= Sendy =

WordPress verifies the email address and then sends it and the optional name to the selected list on your HTTPS Sendy installation. The site checks membership using Sendy's subscriber status API. Sendy uses its own downstream delivery and privacy configuration. [Sendy privacy policy](https://sendy.co/privacy-policy) · [API](https://sendy.co/api).

= Brevo =

Tickloom sends the submitted email and optional first name to the selected Brevo list. Double opt-in uses the template and HTTPS confirmation page configured on the connection. [Terms](https://www.brevo.com/legal/termsofuse/) · [Privacy](https://www.brevo.com/legal/privacypolicy/) · [API](https://developers.brevo.com/reference/create-doi-contact).

= HTTPS webhook =

Your chosen endpoint receives the email, first name if collected, consent version IDs, source, form ID, submission ID and UTC timestamp. The page field is empty by default. If explicitly enabled for webhook deliveries, it contains the path only. Requests carry an HMAC signature in X-Tickloom-Signature. Its timestamp and raw body are joined by a period when computing the signature. Use a short timestamp tolerance and deduplicate by submission ID when processing messages. Keep the signing secret in the receiving service and review that service's terms and privacy policy. A connection test sends a signed test event without visitor data. By default, WordPress validates a public HTTPS destination and the plugin follows no redirects.

= Cloudflare Turnstile (optional) =

When a form requires verification, the browser loads Cloudflare's widget on interaction. WordPress checks its token with Cloudflare Siteverify before sending a signup. Cloudflare receives the data it needs to provide verification. [Terms](https://www.cloudflare.com/website-terms/) · [Privacy](https://www.cloudflare.com/privacypolicy/) · [Server-side validation](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).

== Frequently Asked Questions ==

= How do I add the form to a page, footer or sidebar? =

Choose the Tickloom Signup Form block and select a published form. You can also paste the shortcode from the editor into a shortcode-enabled area. Footer and sidebar placement depends on your theme.

= Can I use my own email service? =

Connect one of the six supported providers or send signups to a signed HTTPS webhook. You will need a working destination. Use your provider to manage unsubscribes and send newsletters.

= Which double opt-in options are available? =

WordPress confirmation before delivery is required for GetResponse, ActiveCampaign and Sendy, and optional for Mailchimp and MailerLite. Mailchimp also offers provider confirmation. MailerLite uses its API and integrations settings. For Brevo double opt-in, configure the template ID and HTTPS confirmation page. Review the provider settings to avoid sending two confirmation messages.

= Why is a signup missing from my list? =

Check the delivery log and the destination selected on the form. Ask the subscriber to check the inbox and spam folder for a confirmation email. Some providers process imports asynchronously. If delivery failed, run **Test connection** and check API permissions, provider limits and outbound HTTPS.

= How can I reduce spam? =

Enable the honeypot and set a minimum submission time. Review the form and site request limits before tightening them, especially if many visitors share a network. You can add Turnstile for forms that need extra protection.

= Can I measure signups in Google Tag Manager or GA4? =

Enable the optional data layer in Settings. Create a Google Tag Manager Custom Event trigger for `tickloom_signup` and connect it to your GA4 event tag. Check `tickloom_status` before counting a submission as a conversion. A pending request does not prove list membership. A form awaiting WordPress confirmation does not emit this event at submission. The event excludes names and email addresses. Configure consent and analytics in your own container.

= Can I use a cache plugin or Cloudflare? =

Yes. Exclude /wp-json/tickloom-signups/v1/* and the equivalent rest_route requests from page and CDN cache rules. Clear the pages that embed a form after changing it. The form fetches a short-lived token on interaction and checks its revision against the saved configuration.

= Do you store email addresses? =

Long-term email storage, first name collection, page path logging and browser memory are off by default. The local log records a keyed email hash, time, consent versions, source and delivery status. A site confirmation temporarily encrypts contact details, expires after two days and uses scheduled cleanup to physically remove expired details. Spam prevention uses a daily keyed hash of the network address for a ten-minute limit. Turning off local address or path storage clears that field from past submissions.

WordPress Privacy Tools cover locally identifiable records, including temporarily stored contact details, and erase associated confirmation links. Older records without a stored address cannot be assigned safely to an exact mailbox and remain in the local log until retention removes them. Requests for records held by your delivery service must be handled with that service.

= How does confirmation before delivery work? =

Enable **Confirm by email before delivery** in the form. WordPress sends a transactional confirmation message using the site's mail configuration. The recipient opens the link and uses the confirmation button. The success action is available after the provider reports new membership. The link also lets the recipient check the status of an import. The plugin retries temporary membership lookup errors that occur before any delivery attempt. Keep admin-post.php and the REST routes out of caches, and ensure WordPress can send email and run scheduled jobs.

= Can a browser remember a signup? =

Enable the browser memory option in Signups Settings to hide compatible Tickloom promotions for 30 days after a successful signup. The localStorage entry contains an expiry and the last form ID. Clear it through your browser's site data settings. Clear your page and CDN cache after changing the option.

= How do I configure the data protection key? =

The plugin requires PHP sodium and a secret held outside the database. Standard distinct, randomly generated WordPress AUTH_KEY and SECURE_AUTH_KEY values work. A host can also configure TICKLOOM_SIGNUPS_DATA_KEY in wp-config.php using 32 random bytes encoded as 64 hexadecimal characters. Keep that key fixed after setup. Changing the key used by Signups prevents access to existing encrypted data and breaks lookup of older email hashes. When upgrading an earlier install that needs a dedicated key, keep the old WordPress authentication constants in place until the migration has read the stored data.

= Does it work without JavaScript? =

The shortcode and block use a native HTML form fallback. A form that requires Cloudflare Turnstile uses JavaScript to complete that verification.

= Does the download action protect a file? =

It offers a convenient link to a Media Library file. Users who already have the URL can use it directly. The coupon action displays a code that you maintain in your store.

= Can I combine it with other Tickloom plugins? =

Compatible Tickloom Popups and Promo Bars versions can display a published form and react to an accepted signup. In a bar, the Inline layout keeps the email and button together when space allows. Explore [Tickloom Popups](https://wordpress.org/plugins/tickloom-popups/), [Tickloom Notification & Promo Bars](https://wordpress.org/plugins/tickloom-notification-promo-bars/) and [Tickloom Countdown Timers](https://wordpress.org/plugins/tickloom-countdown-timers/).

= How long is signup data kept? =

Confirmed and accepted logs are kept for 90 days by default. Failed and unverified attempts are deleted after seven days or sooner if the site's retention setting is shorter. Physical deletion uses WordPress scheduled jobs. Deactivation clears the scheduled event. Enable uninstall cleanup if you want to delete site data when uninstalling.

= When does Signups ask for a review? =

The form list may show a review card at least seven days after you first visit the submission log with a successful delivery. Tickloom stores this preference locally for each administrator and site. Compatible Tickloom versions share a 30-day interval between automatic cards, shortened to 14 days after you select Already reviewed for any companion plugin. Older companion releases still manage their own dashboard notices.

== Changelog ==

= 1.1.0 =
* Preview unsaved edits and check the form in different layouts before publishing.
* Organize the editor into tabs, add companion banners to the sidebar, and share the Tickloom review schedule.
* Minimize browser storage and page context by default, shorten failed-attempt retention, and improve Privacy Tools.
* Protect data with a deployment key and keep distinct mailboxes separate in local privacy records.
* Add GetResponse, ActiveCampaign and self-hosted Sendy connections.
* Add optional confirmation before delivery for Mailchimp and MailerLite, and require it for the new connections.
* Wait for new list membership before releasing a success action and record one confirmed signup per address and destination.

= 1.0.0 =
* Add reusable forms, a block and shortcode, four destinations and configurable success actions.
* Add consent versions, the local delivery log, CSV export and WordPress privacy tools.
* Add cache-independent submission tokens, honeypot, rate limits and optional Turnstile verification.
