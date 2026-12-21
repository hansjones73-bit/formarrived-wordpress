=== FormArrived ===
Contributors: tessarallc
Tags: forms, email, delivery, monitoring, notifications
Requires at least: 5.6
Tested up to: 6.7
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Form and Email Delivery Watchdog for WordPress [by Tessara](https://tessarallc.com/).

== Description ==

FormArrived observes your WordPress contact forms: it discovers your forms, counts submissions on the forms you choose to monitor, and records whether WordPress handed notification emails to your mailer (wp_mail() succeeded or failed) with scheduled WP-Cron site and form health checks. Results are reported to your FormArrived dashboard as metadata only, with zero visitor personal data. A wp_mail() success means WordPress handed the message to your mailer; it does not prove final inbox delivery. Inbox-arrival, SMTP and DNS deliverability checks are run separately by the FormArrived service.

Developed [by Tessara](https://tessarallc.com/).

**How it works:**

1. Connect your site with a connect token from your dashboard on [formarrived.com](https://formarrived.com/).
2. Enable monitoring for each form you want to watch (never-test forms such as checkout, login, and registration forms are automatically excluded).
3. WP-Cron runs scheduled checks: it re-discovers your forms, counts submissions per monitored form, and evaluates wp_mail() delivery outcomes.
4. Results are synced to FormArrived with HMAC-signed requests, and you can see delivery status in Settings > FormArrived and in your dashboard.

**Scheduled checks:**

* WP-Cron runs scheduled form discovery and `wp_mail()` delivery checks (hourly by default; twice daily or daily can be selected).
* A per-site **Pause auto-scan** toggle skips scheduled checks and automatic syncs. Manual checks still work.
* `wp_mail()` outcomes are counted through the WordPress `wp_mail_succeeded` and `wp_mail_failed` hooks. Recipients, subjects and message bodies are never read.

**Privacy and security:**

* No real visitor data is ever read, stored or sent to the service.
* The site credential is stored encrypted at rest using libsodium secretbox (or OpenSSL AES-256-GCM) keyed from your WordPress salts.
* All API requests are signed with HMAC-SHA256 and include a timestamp and nonce to prevent replay attacks.
* API requests never follow HTTP redirects and are pinned to the fixed FormArrived API endpoint.
* Forms are disabled for monitoring by default. You explicitly enable each form.
* Never-test forms (payment, checkout, donation, login, registration, password reset, account forms) cannot be enabled.

== Installation ==

1. Upload the `formarrived` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Go to **Settings > FormArrived** and connect your site with a connect token.

== Frequently Asked Questions ==

= Will FormArrived add entries to my form submission lists? =

No. FormArrived only observes submissions that real visitors make and counts them. It does not create submissions or entries.

= Does this plugin send my visitors' data anywhere? =

No. Only metadata is sent to the FormArrived service: your site ID, the form plugin name, the form ID, wp_mail() outcomes, timing, and the active mailer name. No visitor names, email addresses, or message content.

= Which form plugins are supported? =

Contact Form 7, WPForms, Gravity Forms, Elementor Forms, and native WordPress forms.

== External services ==

This plugin optionally connects to the **FormArrived API** (https://api.formarrived.com) to sync scheduled check results.

* **When is it contacted?** Only after the site owner explicitly opts in by connecting the site with a connect token on the FormArrived settings screen. No requests are made before opt-in.
* **What data is sent?** The site ID, form plugin name, form ID, wp_mail() outcomes, timing metadata, and active mailer name. No visitor names, email addresses, or message content are ever transmitted.
* **Terms of Service:** https://formarrived.com/terms.html
* **Privacy Policy:** https://formarrived.com/privacy.html
* **Refund Policy:** https://formarrived.com/refund.html
* **Support:** https://formarrived.com/support/

== Changelog ==

= 1.0.0 =
* Initial release.
* Connection handshake: connect with a single-use connect token created in the FormArrived dashboard; API requests never follow redirects; admin handlers check the nonce before the capability; prefix-complete multisite uninstall.
* Plugin Check hardening: local admin assets, wp_unslash/sanitize on nonces, opt-in guard before remote calls.
* Wave 2B: full plugin implementation (settings UI, WP-Cron checks, form integrations, HMAC-signed API sync, pause toggle, uninstall cleanup).
* Wave 2B fix: per-form Monitor toggles honoured (disabled forms are not counted or synced); unknown wp_mail() outcome shown as unknown / unverified instead of ok; heartbeat telemetry stored by the FormArrived API and shown in the dashboard.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
