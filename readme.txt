=== Performant Content Decay Alerts ===
Tags: content decay, search console, content audit, seo, traffic drop
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which pages are losing clicks in Google Search, and which to refresh first. A weekly list from your own Search Console. No account.

== Description ==

Performant Content Decay Alerts is in development and not yet released.

== External services ==

The plugin contacts Google only after you save a Google service-account key or press Check now, or when a weekly check you have switched on runs. Activating the plugin makes no request.

* `oauth2.googleapis.com`: exchanges a signed token request for an access token, so the plugin can read your Search Console data. Sent: the service account's signed request. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy
* `www.googleapis.com`: lists the Search Console properties your key can see, and reads the Performance report for the chosen property (read-only). Sent: the access token and the property and date range. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy

== Changelog ==

= 0.1.0 =
* In development.
