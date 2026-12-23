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

== Frequently Asked Questions ==

= Deleting the plugin from a large network =

On a network with many sites, run `wp performant-decay cleanup --network` first, then delete the plugin.

== External services ==

The plugin contacts Google only when you save a Google service-account key, press Retry, pick a property, press Check now or run `wp performant-decay check`, or when a weekly check you have switched on runs. Activating the plugin makes no request. Nothing is ever sent to us.

* `oauth2.googleapis.com`: exchanges a signed token request for an access token, so the plugin can read your Search Console data. Sent: the service account's signed token request (its address and the read-only Search Console scope, signed with your key; the key itself never leaves your site). Comes back: an access token, kept for 55 minutes. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy
* `www.googleapis.com`: lists the Search Console properties your key can see, and reads the Performance report for the chosen property (read-only). Sent: the access token, the property's name and date ranges. Comes back: clicks, impressions and position per page of your own site. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy

== Changelog ==

= 0.1.0 =
* In development.
* Site Health → Info has a Performant Content Decay Alerts section: the report's source, date and counts, the weekly check and email settings, the last check's result and the log, never the Google key or any page address.
