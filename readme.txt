=== Performant Content Decay Alerts ===
Contributors: performantweb
Tags: content decay, search console, content audit, seo, traffic drop
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which pages are losing clicks in Google Search, and which to refresh first. A weekly list from your own Search Console. No account.

== Description ==

Performant Content Decay Alerts reads the clicks your own Google Search Console property reports for each page, and makes a weekly list of the pages that have started losing them, so you know which to refresh first. You connect with a read-only Google service-account key. No account with us is needed.

A page is listed when, compared with the 28 days before, it had at least 10 clicks, lost at least 20% of them, and lost more than chance would explain. The same 28 days a year earlier are checked too: a page that is down on the 28 days before but level with a year ago looks seasonal, so it is not listed. A page with fewer than 10 clicks in each earlier period reads "Too few clicks to judge", because a change that small can't be told from chance. The list shows the numbers beside each page, ordered by clicks lost.

On the screen (Tools → Content Decay) you get:

* four tabs: Losing clicks (the pages that have started losing clicks, with a status for each page), All pages, History, and Connection;
* the list of pages, with an Edit link for each post and a status for each page;
* Check now, to read Search Console and make a new list;
* Upload an export on the Connection tab, to make a list with no Google key;
* Check every week and Email me when pages start losing clicks, both off until you switch them on;
* Ignore, to leave a page out of the list;
* History, the counts of the last 10 reports;
* Download CSV, above the Losing clicks and All pages tables, for what the tab shows;
* the WP-CLI commands `check`, `import`, `list`, `history` and `cleanup --network`;
* Copy diagnostics, at the foot of every tab, for a support request.

What it doesn't do: it uses no AI and gives no score. It doesn't edit your posts. It sends nothing to us. The only requests it makes to other services are to Google, and only when you ask for them or when a weekly check you have switched on runs. A weekly email goes through your site's own mail to the administration address; it is not sent by us.

== Installation ==

1. Install the plugin and activate it. Activating makes no request to Google.
2. Go to Tools → Content Decay → Connection. The numbered steps there use Google's own screen names. They show how to create a service account and a JSON key in your own Google Cloud project, switch on the Search Console API, and add the account's address to your property in Search Console as a Restricted user. Then paste or upload the key (16 KB at most). The Google connection needs PHP's openssl extension; without it the Connection tab says so, and the upload still works.
3. If Google finds more than one property for your site, choose the one to use.
4. Press Check now and wait for the check to finish. Pages are judged only on final Search Console data.

== Frequently Asked Questions ==

= Why isn't my page on the list? =

A page is listed only when, against the 28 days before, it had at least 10 clicks, lost at least 20% of them, and lost more than chance explains. A page that is down on the 28 days before but level with the same days a year ago is treated as seasonal and is not listed. A page with fewer than 10 clicks in each earlier period reads "Too few clicks to judge". The rule's numbers are shown on the screen under "How this list is made".

= Why connect with a service-account key and not a Google sign-in? =

The plugin needs only read access to your Search Console data. A key you create in your own Google Cloud project, with the account added as a Restricted user of your property, gives that and nothing more: the plugin never asks to change anything. The key is stored on your site, is used only to sign the request for a token from Google, and is never shown or sent anywhere else.

= Can I try it without a Google key? =

Yes. In Search Console, open Performance, compare two date ranges, export the table and upload the Pages file on the Connection tab. It reads up to 10,000 pages from the file, the same limit a check uses for each period. The file must be 2 MB at most. It stays on your site, and it is deleted when its import ends.

= Does it send anything to you? =

No. The plugin contacts Google only, and only when you press Check now, save a key or pick a property, or when a weekly check you have switched on runs. Nothing is sent to us. See External services.

= Which permission does the key need in Search Console? =

The Restricted level is enough to read the Performance report. The Connection tab names it in its steps.

= How do I get help? =

Open Copy diagnostics at the foot of the screen, copy it and paste it into your support request. It holds no key, no email address and no page address.

= Deleting the plugin from a large network =

On a network with many sites, run `wp performant-decay cleanup --network` first, then delete the plugin.

== External services ==

The plugin contacts Google only when you save a Google service-account key, press Retry, pick a property, press Check now or run `wp performant-decay check`, or when a weekly check you have switched on runs. Activating the plugin makes no request. Nothing is ever sent to us.

* `oauth2.googleapis.com`: exchanges a signed token request for an access token, so the plugin can read your Search Console data. Sent: the service account's signed token request (its address and the read-only Search Console scope, signed with your key; the key itself never leaves your site). Comes back: an access token, kept for 55 minutes. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy
* `www.googleapis.com`: lists the Search Console properties your key can see, and reads the Performance report for the chosen property (read-only). Sent: the access token, the property's name and date ranges. Comes back: clicks, impressions and position per page of your own site. Terms: https://policies.google.com/terms . Privacy: https://policies.google.com/privacy

== Developers ==

The plugin's hooks and WP-CLI commands are public. Each filter value outside its range is ignored and the default used.

Filters (for a theme or a mu-plugin; put them in `functions.php` or a plugin of your own):

* `perfdecay_min_clicks`: the clicks a page needs in an earlier period before it is judged. Default 10, from 1 to 1000.
* `perfdecay_min_drop`: the share of clicks a page must lose, as a percentage. Default 20, from 0 to 100.
* `perfdecay_noise`: how many standard deviations a loss must be to be bigger than chance. Default 3, from 1 to 5.
* `perfdecay_max_rows`: the most rows read for each period. Default 10000, from 500 to 10000; a filter can lower it, not raise it.
* `perfdecay_max_ignored`: the most ignored pages kept across a report. Default 1000, from 1 to 1000; a filter can lower it, not raise it.
* `perfdecay_capability`: the capability needed to use the screen and its actions. Default `manage_options`.
* `perfdecay_email_to`: the address the weekly email is sent to, as one string. Default the site's administration email address.
* `perfdecay_skip_url`: called with `false` and a page's URL; return `true` to leave that page out of the report.

Action:

* `perfdecay_report_ready( array $report )`: runs when a check or an import has made a new report.
* `perfdecay_loaded`: runs once the plugin has loaded, with no arguments.

WP-CLI (`wp performant-decay`):

* `check`: runs a check to the end, with a progress bar. Exit code 0 when a report was made, whatever it holds. Exit code 1 when the check stopped, Google is not connected, or another check or import is running.
* `list [--status=<status>|flagged] [--format=table|json|csv]`: lists the pages, the flagged ones by default, biggest loss first. Exit code 0. Exit code 2 for an unknown status.
* `history [--format=table|json|csv]`: the counts of the last 10 reports, newest first. Exit code 0. Exit code 2 for an unknown format.
* `cleanup --network`: removes the plugin's data from every site of a network, 100 sites at a time, so that the plugin can be deleted. See the FAQ.

== Changelog ==

= 0.1.0 =
* First release. See which pages are losing clicks, and which to refresh first, from your own Search Console.
* History tab and `wp performant-decay history`: the counts of the last 10 reports, with no request to Google.
* Download CSV on the Losing clicks and All pages tabs: a file of what the tab shows, with its filter and order.
* The Connection tab can build a report from an uploaded Search Console export, with no Google key.
* `wp performant-decay import <file> --compared-with=previous|year` builds the same report from an export already on the server, with no Google key. The file is never changed.
* Tools → Privacy offers suggested privacy-policy text that names Google Search Console and what the plugin keeps on your site.
* Site Health → Info has a Performant Content Decay Alerts section: the report's source, date and counts, the weekly check and email settings, the last check's result and the log, never the Google key or any page address.
* Screen readers name each checkbox in the pages table after its page ("Select <address>").
