# SPEC: Performant Content Decay Alerts

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-content-decay-alerts` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | search-growth |
| Last updated | 2026-12-19 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`). The Google part also needs PHP's `openssl` extension; without it the import (F6) still works and the Connection tab says why |
| Research | factory `research/performant-content-decay-alerts.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfdecay_` (options, hooks, table); REST `performant-decay/v1`; namespace `Performant\ContentDecayAlerts`; CLI `wp performant-decay` |

## 1. One-liner

See which pages are losing clicks in Google Search, and which to refresh first. A weekly list from your own Search Console. No account.

(135 characters.)

## 2. The problem and who has it

Pages that once brought visitors from Google slowly stop doing so, and nobody notices until the total is down. Search Console has the numbers, but finding the pages means choosing two date ranges, sorting by the difference and repeating it every few weeks, and what it shows is easy to misread: a page that dips every January looks the same as one that is fading, and a page that went from 6 clicks to 2 looks like a 67% fall.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner or editor | "Which of my pages are losing visitors from Google, and which one do I fix first?" | A short list in WordPress, biggest loss first, with the numbers and an Edit link |
| Content or SEO lead | A weekly prompt for the refresh list, without building a spreadsheet | An email only when a page newly starts losing clicks; no false alarms from seasons or small numbers |
| Consultant or agency | A quick first look at a site they can't yet connect | A report from an exported file, with no Google key |

## 3. Evidence: the pains we fix

From the plugin pages, Google's documentation and the published guides read on the dates in §16, and the factory research of 2026-12-06 (one low-star review in this small category).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | Finding the pages that lost clicks is hand work, repeated: Google's own guide says to pick "Last 16 months", compare with the previous period or year over year, and order pages by "Clicks Difference"; a tutorial of November 2026 does it with two exports and a join by URL | [Google: Debugging drops in Google Search traffic](https://developers.google.cn/search/docs/monitor-debug/debugging-search-traffic-drops?hl=en), [tutorial](https://flaviocopes.com/apps/tutorials/find-pages-that-lost-google-clicks/) | The list, made by one button or once a week (F3, F4, F5) |
| P2 | The list of losing pages is a paid feature in Rank Math SEO (4+ million installs): its documentation marks "Top 5 Winning and Losing Posts" PRO, its free email report comes every 30 days, and a 7-day report is offered only on its Business and Agency plans | [Rank Math: Analytics](https://rankmath.com/kb/analytics/), [Rank Math: email reports](https://rankmath.com/kb/seo-email-reporting/) | The list and a weekly email are in v0.1 (F4, F5) |
| P3 | Connecting Google is fragile, or goes through somebody else's server: one plugin's FAQ asks "Why I get de-authorised every 1 or 2 weeks?" (its owner's Google project is still in "Testing"); a Site Kit support topic titled "Data Error in Search Console" (2020); the closest plugin's default connection goes through its maker's hosted service, which receives "token data" | [Search Console plugin](https://wordpress.org/plugins/search-console), [Site Kit topic](https://wordpress.org/support/topic/data-error-in-search-console-8/), [N.C Decay Scanner](https://wordpress.org/plugins/nc-decay-scanner/) | The owner's own service-account key: no sign-in session, and the site talks to Google directly (F2). A first report needs no key at all (F6) |
| P4 | False alarms. Google lists "Seasonality and changing interests" among the causes of a drop and says small fluctuations in position "can happen at any time"; a July 2026 article: "Not every traffic drop is a content problem"; a published weekly workflow flags a page on a percentage alone, with no minimum number of clicks | [Google, as P1](https://developers.google.cn/search/docs/monitor-debug/debugging-search-traffic-drops?hl=en), [MarTech](https://martech.org/before-you-refresh-that-page-run-this-test/), [n8n workflow](https://n8n.io/workflows/13838-detect-content-decay-from-google-search-console-and-alert-via-slack-and-email/) | Must never 1 to 3: a stated rule with a floor, a noise test and a year-ago check (F1); what the plugin can't tell is said in words |
| P5 | "Doesn’t work" (the category's one low-star review in the factory research: nothing happens, and no reason is given) | [review](https://wordpress.org/support/topic/doesnt-work-3310/) (linked from the factory research; not re-read on 2026-12-19) | Nothing fails silently (STANDARDS N10): every check records its result, and a failure shows its cause and fix on our screen (F3, F7) |
| P6 | A weekly email nobody asked for: one plugin in the category emails a "Weekly SEO Summary" to the admin address, "enabled by default" | [SEO Repair Kit](https://wordpress.org/plugins/seo-repair-kit/) | Must never 6: no email until the owner switches it on, and then only when there is something new (F5) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Rank Math SEO](https://wordpress.org/plugins/seo-by-rank-math/) | 4+ million | "5 days ago" on 2026-12-19 | 4.8/5 (7,543: 7,098 five-star, 148 four, 53 three, 44 two, 200 one; 3% are 1–2★) | Search Console data inside WordPress for a very large number of sites | Winning and losing posts, position history and the 7-day email are in its paid versions (P2). Google is connected through `oauth.rankmath.com` |
| [Site Kit by Google](https://wordpress.org/plugins/google-site-kit/) | 5+ million | "4 days ago" on 2026-12-19 | 4.2/5 (1,021: 741, 51, 37, 42, 150; 19% are 1–2★) | Free; Google's own plugin; Search Console's numbers inside WordPress | Its page describes no comparison of periods and no list of pages that lost clicks |
| [SEO Repair Kit](https://wordpress.org/plugins/seo-repair-kit/) | 2,000+ | "4 weeks ago" on 2026-12-19 | 5.0/5 (9, all five-star) | Clicks, impressions, positions, pages and queries ("KeyTrack") beside its other SEO tools | KeyTrack needs Site Kit installed and connected as well; its page names "thresholds" and a threshold email report without saying what they measure; its weekly summary email is "enabled by default" |
| [Search Console](https://wordpress.org/plugins/search-console) | 2,000+ | "1 year ago" on 2026-12-19; tested up to WordPress 6.8.13, with wordpress.org's warning that it hasn't been tested with the latest 3 major releases | 4.6/5 (9: 8 five-star, 1 one-star) | A dashboard chart, date filters, and a performance box on each post and page; its changelog adds a "previous comparison on post/page table" | Connects through the owner's own Google Cloud project; its FAQ says the owner is de-authorised every one or two weeks until that project is set to "Production" |
| [N.C Decay Scanner](https://wordpress.org/plugins/nc-decay-scanner/) | fewer than 10 | "4 months ago" on a page copy of 2026-11-11 | no reviews | The same job: pages losing clicks, impressions or position, scored and queued; scheduled scans; the queue, history and CSV export in the free version | The default connection passes through its maker's hosted service; its page gives no periods, thresholds or minimum clicks, so a flag can't be checked |
| [Stalemender](https://wordpress.org/plugins/stalemender/) | fewer than 10 | "2 weeks ago" on a page copy of 2026-12-11 | no reviews | Connects with the owner's service-account key, read-only; compares the last 28 days with the 28 before; weekly email, off by default | A staleness score mixing age, length and links with search data; no year-ago comparison on its page; an optional AI brief |

**Our angle in one sentence:** an honest list of the pages losing clicks, made from the owner's own Search Console by a rule anyone can check, that never calls a seasonal dip or a handful of clicks a decline.

**Parity with the closest competitor's free version.** Read from the wordpress.org pages on the dates in §16 (descriptions only; no plugin was installed). The closest free plugin is N.C Decay Scanner; rows from three others are added below it.

| Their free version | Ours | Where |
| --- | --- | --- |
| Google Search Console connection | v0.1, with the owner's own key instead of a hosted sign-in | F2 |
| Live scans for posts and pages | v0.1: Check now | F3 |
| Opportunity scoring from click loss, impression loss, ranking movement and demand | v0.1 as a plain rule, not a score: flagged or not by clicks, ranked by clicks lost, with impressions and position shown beside | F1, F4 |
| Priority bands, expected impact and refresh-effort guidance | not doing: nothing in the Search Console numbers supports an estimate of impact or effort; the order is clicks lost | F4 |
| Dashboard health summary | v0.1 as the status header on the plugin's own screen; no dashboard widget | F7 |
| Scan history (its FAQ: up to 10 scan summaries) | v0.2 (F8): the summaries of the last 10 reports; v0.1 keeps the latest report, and a log of checks | F3, F8 |
| Queue with filters | v0.1: filter by status, search by URL | F4 |
| Saved views, owners, workflow statuses and notes on a page | later; v0.1 has Ignore | F4 |
| CSV export | v0.1 from WP-CLI (`--format=csv`); a download button on the screen is v0.2 (F9) | F7, F9 |
| Optional scheduled scans via WP-Cron | v0.1: one automatic check a week, once the owner switches it on | F5 |
| Demo data | not doing: an uploaded export shows the site's real numbers without a connection | F6 |
| *Its paid add-on:* alerts | v0.1: the weekly email, once switched on | F5 |
| *Its paid add-on:* AI refresh briefs and drafts | not doing | §7 |
| *Stalemender:* connect with a service-account key, read-only | v0.1 | F2 |
| *Stalemender:* last 28 days against the 28 before | v0.1, and also against the same 28 days a year earlier | F1 |
| *Stalemender:* weekly email, off by default | v0.1 | F5 |
| *Stalemender:* freshness score from age, length, links, structure and broken links | not doing: v0.1 judges by search data only, and shows the post's last-updated date | F4 |
| *Stalemender:* WP-CLI commands and developer hooks | v0.1 | F7, §9 |
| *NicheTriage:* a report from an uploaded Search Console export, with no Google account | v0.1 | F6 |
| *NicheTriage:* keeps the 5 latest imports | v0.2 (F8), imports included; v0.1 keeps one report | F6, F8 |
| *Search Engine Insights:* per-page impressions and clicks | v0.1, in the list | F4 |
| *Search Engine Insights:* dashboard widget; keyword and country reports | not doing: Search Console and the plugins above show them | §7 |
| *Search Engine Insights:* choose which roles see the reports | v0.1 through the `perfdecay_capability` filter | §8 |
| Scan history (see the row above it) | **v0.2**: the summaries of the last 10 reports, as counts, on a History tab and in WP-CLI | F8 |
| CSV export (see Scan history, above) | **v0.2**: a Download CSV button on both list tabs | F9 |
| *NicheTriage:* keeps the 5 latest imports (see the row above) | **v0.2**: the summaries of the last 10 reports, imports included | F8 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Content Decay Alerts |
| Tags (up to 5) | content decay, search console, content audit, seo, traffic drop |
| Other phrases for the readme | pages losing traffic; pages losing clicks; content refresh; which posts to update; search console compare periods |

How these were chosen: wordpress.org's `content-decay` tag holds eight plugins, five with "decay" in the name (read 2026-12-19); Google's own guide is titled "Debugging drops in Google Search traffic"; the factory research's seed searches are `content decay`, `pages losing traffic search console` and `content refresh strategy`. Volumes were not measured (METHOD.md, known limits). "search console" names a product we work with (NAMING rule 4).

## 6. Must never

On top of STANDARDS §1. Checked against §4: none leaves the product worse than the category's free norm (scheduled scans and the email are optional in the two closest plugins too).

1. **Present noise as a decline.** A page is flagged only when its drop passes all three parts of the rule in F1: enough clicks before, a large enough share lost, and a loss bigger than chance explains. A page under the floor reads "Too few clicks to judge", never "Losing clicks". The rule's numbers are shown on the screen (F4).
2. **Flag a seasonal dip.** A page that is down on the previous period but level with the same period a year ago is never flagged. *Level with a year ago* means either: its year-ago clicks are at least the floor `M` and its current clicks are not down on them by the rule (F1); or its year-ago clicks are above 0 and its current clicks match or pass them. Where the year-ago number can't decide (it is 0, or under `M` and above the current clicks), the page is flagged as `recent` and its label says in words that it may be seasonal (F1, line 5).
3. **Judge days Search Console hasn't finished counting.** Only final data is read; the request never asks for `dataState: all`. The current period ends on the last day Google reports as final.
4. **Say why a page lost clicks as if it knew, or promise a recovery.** The hint beside a flagged page is a reading of two numbers and is worded with "may". A test greps the plugin's strings and readme for "guarantee" and "will recover".
5. **Change anything.** The plugin edits no post, and asks Google for the read-only scope `https://www.googleapis.com/auth/webmasters.readonly` only.
6. **Send an email nobody switched on, or more than one per weekly check.** Check now, WP-CLI and imports never send email.
7. **Contact anything before the owner asks.** No request is made until the owner saves a Google key, presses Check now or switches the weekly check on. Activation makes none. The only hosts ever contacted are `oauth2.googleapis.com` and `www.googleapis.com` (outbound-request test, STANDARDS N4).
8. **Send the Google key anywhere but Google, or show it.** The private key is used only to sign the token request to `https://oauth2.googleapis.com/token`, a fixed address: the `token_uri` inside an uploaded key file is checked, never followed. The key is never printed, exported, logged or put in Copy diagnostics; the screen shows only the service account's address.
9. **Show half a report.** The list changes in one step when a check or an import finishes. A check that fails or is cancelled leaves the last report as it was.
10. **Do unbounded work** (STANDARDS N8). Reading, judging and importing run only in the job runner, in time-limited batches, and the table and the log have row caps (§9).

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| The list: pages losing clicks in Google web search, by the stated rule, biggest loss first, with what changed and an Edit link | every page Search Console reports for the site, up to 10,000 per period |
| Connect Google with the owner's own service-account key, read-only | yes |
| Check now | yes |
| One automatic check a week | yes, once the owner switches it on |
| Email when pages newly start losing clicks | yes, once the owner switches it on; after the weekly check only |
| Ignore a page | yes |
| A report from an uploaded Search Console export, with no Google key | yes, two periods |
| WP-CLI, Copy diagnostics, Site Health info | yes |

The plugin does the whole job for one site: the list, each week, with the reason a page is on it. All of it is free: no account, no card, nothing sent to us.

**Not doing (v1), and why:**
- **Sign in with Google (one-click connect).** v0.1 connects with the owner's own Google service-account key, so the plugin talks to Google directly and no service of ours sits in between.
- **AI of any kind** (rewrite, brief, summary). "What to refresh first" is a sort order: clicks lost, largest first.
- **A decay score, impact estimate or effort estimate.** The Search Console numbers don't support one (parity table).
- **The search queries behind a page's drop.** Google leaves anonymized queries out of query tables, so a per-query breakdown adds up to less than the page's total (§16). Later, from support requests.
- **Charts.** History of the last 10 report summaries is v0.2 (F8); Search Console itself keeps 16 months.
- **Checks more often than weekly.** The periods are 28 days long; a daily check moves each by one day.
- **Image, video, news and Discover results.** v0.1 reads web search, the API's default.
- **Notes, owners and "done" on a page.** v0.1 has Ignore; a to-do workflow waits for support requests.
- **Editing a page, or changing anything in Search Console** (Must never 5).
- **Other subdomains of a domain property, and term, author or date archives as WordPress objects.** Their URLs on this site's host are listed and judged like any page; only posts, and the home page when a static front page is set, get a title and an Edit link.

**v0.2 scope** (decided 2026-12-25: v0.2 is written now and does not wait for v0.1's release). Everything in v0.1 stays as written; v0.2 adds, free like the rest:

Release 0.1.0, the first on wordpress.org, ships v0.1 and v0.2 together.

| Capability | In v0.2 |
| --- | --- |
| History: the summaries of the last 10 reports (counts only), on a History tab and in WP-CLI | **v0.2**, F8 |
| Download CSV of what the Losing clicks or All pages tab shows, with its filter | **v0.2**, F9 |

v0.2 makes no new request to Google, sends nothing off the site, adds no Composer or npm dependency and stores no new kind of data: the history lives inside the report's option (§9).

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\ContentDecayAlerts`, under `src/`), its empty and error states, and what it leaves out. Capability for every screen, route and action: `manage_options` (filter `perfdecay_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle`, the table, `Rule`, `Periods`, `Finalizer`, `PageMatcher`, `Hints`, the decay lab's fixtures (§12), F1, and F4 with the status header of F7 shown from rows the tests seed. Milestone 2: F2 and F3 (the connection and the check). Milestone 3: F5 (the weekly check and the email), WP-CLI, Copy diagnostics, the multisite suite. Milestone 4: F6 (the import). Open question 1 touches milestone 4 only; questions 2 to 4 touch milestone 2; question 5 the hints' links. Milestone 4 can wait without holding up the first three.

**Words used below.** *The owner* is a user with the capability above. *A page* is one row of the table: one URL exactly as Search Console reports it. *A report* is the set of live rows left by the last check or import that finished, with its facts in the option `perfdecay_report`. *A check* reads Search Console and makes a report (Check now, the weekly check, or `wp performant-decay check`). *An import* makes a report from an uploaded file. *The current period* is 28 days; *the previous period* is the 28 days before it; *the year-ago period* is the current period moved back 364 days (52 weeks, so the same weekdays). *Down* is the rule in F1. *Flagged* means the page's status is `declining`, `recent` or `slow`. *The status header* is the coloured line above the tabs (F7).

**F1 The rule.** Code: `Rule`, `Periods`, both pure (no database, no HTTP). Everything the plugin says about a page comes from here.

*The periods.* `Periods` takes `end`, the last day with final data (F3), and returns three inclusive ranges: current `end − 27` to `end`; previous `end − 55` to `end − 28`; year-ago `end − 391` to `end − 364`. Each is 28 days, so each holds every weekday four times.

*Down.* `Rule::down( ref, cur )` compares a count in an earlier period (`ref`) with the same count in the current period (`cur`), both whole numbers of 0 or more. It uses three constants: `M` = `perfdecay_min_clicks` (default 10), `D` = `perfdecay_min_drop` (default 20, a percentage, 0 to 100) and `K` = `perfdecay_noise` (default 3, a number of standard deviations, 1 to 5). It is true only when all four hold:
1. **Enough to judge:** `ref ≥ M`.
2. **A fall:** `cur < ref`.
3. **A real share:** `100 × (ref − cur) ≥ D × ref` (with the defaults, `5 × (ref − cur) ≥ ref`: the count fell by at least 20%).
4. **More than chance:** `(ref − cur)² ≥ K² × (ref + cur)` (with the defaults, `(ref − cur)² ≥ 9 × (ref + cur)`: if both periods had the same true average, `ref − cur` would have a standard deviation of about `√(ref + cur)`, so the fall is at least three of them; §16 gives the sources).

The test is exact integer arithmetic with the defaults; a filtered `K` that isn't whole is compared as a float. `M` is a whole number from 1 to 1,000; `D` may be fractional and is compared as a float like `K`. A filter value outside its range is ignored and the default used. The caps have ranges too: `perfdecay_max_rows` 500 to 10,000 and `perfdecay_max_ignored` 1 to 1,000 (filters may lower them, not raise them, so the row caps in §9 and §10 hold). There is no setting for the three numbers on the screen.

*Worked example* (the defaults): `ref` 100, `cur` 61. Enough: 100 ≥ 10. A fall: 61 < 100. Share: 100 × 39 = 3,900 ≥ 20 × 100 = 2,000. Chance: 39² = 1,521 ≥ 9 × 161 = 1,449. So `down( 100, 61 )` is true. With `cur` 62: 38² = 1,444 < 9 × 162 = 1,458, so it is false.

| `ref` | Largest `cur` that is down | The next `cur` is not down because |
| --- | --- | --- |
| 9 | none | under the floor |
| 10 | 0 | 1: 81 < 99 |
| 20 | 5 | 6: 196 < 234 |
| 50 | 24 | 25: 625 < 675 |
| 100 | 61 | 62: 1,444 < 1,458 |
| 200 | 144 | 145: 3,025 < 3,105 |
| 1,000 | 800 | 801: a fall of 19.9% |

*The status.* For each page, with `cur`, `prev` and `year` its clicks in the three periods. A period the report doesn't have, or a page absent from a period, counts as 0 (for a page absent from a *cut* period, see F3 step 3). The first matching line, top to bottom:

| # | `status` (stored) | Shown as | When | Flagged | Shown beside it |
| --- | --- | --- | --- | --- | --- |
| 1 | `ignored` | Ignored | the owner ignored the page (F4) | no | the Stop ignoring action |
| 2 | `low` | Too few clicks to judge | `prev < M` and `year < M` | no | "Fewer than <M> clicks in each earlier period, so a change can't be told from chance." |
| 3 | `declining` | Losing clicks | `down( prev, cur )`, and `year ≥ M`, and `down( year, cur )` | yes | the hint and its fix line (F4) |
| 4 | `dip` | Dip: level with a year ago | `down( prev, cur )`, and either `year ≥ M` (so, line 3 having failed, not down on it) or `0 < year ≤ cur` | no | "Down on the 28 days before, but not on the same days a year ago: this looks seasonal." |
| 5 | `recent` | Losing clicks (no year to compare) | `down( prev, cur )` (so `year = 0`, or `0 < year < M` and `year > cur`) | yes | the hint and its fix line, and: when `year` is 0, "No year-ago clicks for this page, so this may be seasonal."; otherwise "Only <year> clicks a year ago, fewer than <M>, so this may be seasonal." |
| 6 | `slow` | Down on a year ago | `year ≥ M` and `down( year, cur )` | yes | the hint and its fix line (F4) |
| 7 | `steady` | Steady or growing | none of the above | no | — |

*Clicks lost* (`lost`), the number the list is ranked by: for `declining` and `slow`, `year − cur`; for `recent`, `prev − cur`; otherwise 0. The period that number is measured against is the page's *reference period*: year-ago for `declining` and `slow`, previous for `recent`.

*The hint*, for flagged pages only, from impressions in the reference period (`ref_impr`) and the current period (`cur_impr`): `shown-less` when `Rule::down( ref_impr, cur_impr )`, otherwise `clicked-less`. F4 gives the words.

*The whole site.* With the three totals of clicks over every row of the report, ignored rows included, counting only clicks as read from Google or the file (a cut period's stand-in values of F3 step 3 are left out): `site_down` is `previous` when `down( prev_total, cur_total )`, else `year` when `down( year_total, cur_total )`, else `none`.

Out of scope: weighting by position, trend lines over more than these periods, any model.
- [ ] Given `end` 2026-12-17, then the current period is 2026-11-20 to 2026-12-17, the previous 2026-10-23 to 2026-11-19, and the year-ago 2025-11-21 to 2025-12-18.
- [ ] Given each line of the table of examples above, then `down` is true for the largest `cur` shown and false for the next.
- [ ] Given the lab's `basic` report (§12), then the eight pages have the statuses, `lost` and hints listed there: four flagged, one `dip`, one `low`, two `steady`.
- [ ] Given clicks 45 now, 180 in the previous period and 50 a year ago, then the status is `dip` and the page is not flagged; with no year-ago number it is `recent`.
- [ ] Given clicks 2 now and 9 in both earlier periods, then the status is `low`.
- [ ] Given clicks 9 now, 50 in the previous period and 9 a year ago, then the status is `dip` and the page is not flagged (Must never 2); with 10 a year ago it is also `dip` (not down on 10); with 2 now and 9 a year ago it is `recent` with "Only 9 clicks a year ago, fewer than 10, so this may be seasonal."; with 9 now and 0 a year ago it is `recent` with "No year-ago clicks for this page, so this may be seasonal."
- [ ] Given every combination of `prev`, `cur` and `year` from 0 to 60 (226,981 cases), then no page that is down on `prev` and level with a year ago (Must never 2's definition) is flagged, and every flagged page is `declining`, `recent` or `slow`.
- [ ] Given `perfdecay_min_drop` filtered to 50, then 61 against 100 is not down and 50 against 100 is.
- [ ] Given `perfdecay_min_drop` filtered to 0, then 120 against 100 is not down (no fall), and 0 against 0 is not down (under the floor).
- [ ] Given `perfdecay_noise` filtered to 2, then 66 against 100 is down (34² = 1,156 ≥ 4 × 166 = 664); given it filtered to 9, the default 3 is used.

**F2 Connect Google.** Code: `Google\Credentials`, `Google\Token`, `Google\Property`, the Connection tab of `Admin\Screen`. The tab explains, in numbered steps with the exact names of Google's screens, how to create a service account and key in the owner's own Google Cloud project, switch on the Search Console API, and add the account's address as a user of the property in Search Console (Settings → Users and permissions → Add user; the Restricted level is enough to read the Performance report, §15.4). The owner then pastes or uploads the JSON key (16 KB at most). On save, in this order:
1. The file is checked: `type` is `service_account`; `client_email` and `private_key` are present; `token_uri` equals `https://oauth2.googleapis.com/token`; and `openssl_pkey_get_private()` can read the private key (otherwise: "The private key in this file can't be read"). Otherwise it is refused with the reason, and nothing is stored or requested.
2. A token is requested (JWT, RS256, scope `https://www.googleapis.com/auth/webmasters.readonly`). If Google refuses or can't be reached, nothing is stored, and the message says which: "Google rejected this key (it may have been deleted or disabled)" or "Could not reach Google: <error>".
3. The key is stored in the option `perfdecay_google_key` (autoload off) and the token cached in a transient for 55 minutes.
4. The properties are listed (`GET https://www.googleapis.com/webmasters/v3/sites`). Entries whose `permissionLevel` is `siteUnverifiedUser` are left out. A property matches the site when it is `sc-domain:<d>` and the home URL's host is `<d>` or ends in `.<d>`, or when it is a URL-prefix property and the home URL with a trailing slash starts with it (scheme and host compared exactly: `www` and non-`www`, `http` and `https` are different). One match: chosen. A domain property and prefix properties: the domain property is chosen (the longest domain when several match). Several prefix properties and no domain property: the owner picks from a list, and the pick must be one of the matching properties. None: "This key can't see a Search Console property for <home URL>. In Search Console → Settings → Users and permissions, add <client_email>." with a Retry button; the key is kept. A 403 whose error reason is `SERVICE_DISABLED` or `accessNotConfigured` (§15.2 confirms the strings from a recorded answer): "The Search Console API is not switched on in your Google project", with Retry; the key is kept. Any other 403: the "can't see" message above. Any other failure of this call (a timeout, 5xx, 401): "Could not reach Google: <error>", with Retry; the key is kept. Retry repeats step 4, storing a single match the same way.

There are three states: *no key*; *key saved* (a key and no property yet); *connected* (a key and a property). Only *connected* allows a check. When the owner picks a property, the list is fetched from Google again and the choice must be on it. Saving a key is offered only in *no key*; `POST /google/key` in any other state answers 409 `perfdecay_has_key` (Disconnect first to change keys). In *key saved* the tab shows the account's address, the message of step 4, Retry, and Disconnect. Once connected, the tab shows "Connected as <client_email> to <property>", the two switches of F5, and Disconnect. Disconnect first cancels a running check (stop reason `cancelled`, F3), then deletes the key, the property and the token, switches the weekly check and the email off, and keeps the report. Out of scope: creating the Google project for the owner; signing in with a Google account; sharing a key with another plugin.
- [ ] Given a valid key with access to the site's property, when it is saved, then the tab shows "Connected as <client_email> to <property>" and the key appears nowhere.
- [ ] Given a file that isn't a service-account key, or whose `token_uri` is another host, then it is refused with the reason and nothing is stored or requested.
- [ ] Given the lab's token endpoint refuses the key, then nothing is stored and the first message of step 2 is shown.
- [ ] Given a home URL of `https://www.example.com` and only the prefix property `https://example.com/`, then no property matches and the "can't see" message is shown; with `sc-domain:example.com` it matches.
- [ ] Given two matching prefix properties, then the owner is asked, and the choice is stored in `perfdecay_google_property`.
- [ ] Given `openssl` is missing, then the tab says so and offers no key field; the import of F6 is still offered.
- [ ] Given a saved key whose account sees no matching property, then the tab offers Retry and Disconnect, and `POST /google/key` with another file answers 409 `perfdecay_has_key`.
- [ ] Given a key file whose `private_key` is not a readable key, then it is refused with "The private key in this file can't be read" and nothing is stored or requested.
- [ ] Given Disconnect while a check runs, then the check stops as `cancelled` with the last report unchanged, then the key is deleted.
- [ ] Given Disconnect, then the options `perfdecay_google_key` and `perfdecay_google_property` and the token transient are gone, `perfdecay_weekly` and `perfdecay_email` are off, the weekly event is unscheduled, and a later check answers 409 without a request to Google.

**F3 The check.** Code: `Google\Client`, `Jobs\CheckJob`, `Pages`, `Finalizer`, `PageMatcher`. Needs F2. Started by Check now, by the weekly event (F5) or by WP-CLI. One job runs at a time: a check or an import started while one runs answers 409. Calls to Google use `wp_safe_remote_post` directly (15-second timeout, so a batch stays within its 20 seconds; the first 2 MB of the body; at most one request a second), not CORE C7, which would write a log entry for every request; a check writes one summary entry to the event log, plus one for each failed call. A token older than 55 minutes is renewed first.

Every request is `POST https://www.googleapis.com/webmasters/v3/sites/<property, URL-encoded>/searchAnalytics/query`. `dataState` is never sent, so Google returns final data only (Must never 3). The job's steps, each a batch of the job runner:

1. **Dates.** Body: `startDate` ten days before today and `endDate` today, both as dates in `America/Los_Angeles` (Search Console counts days in Pacific time), `dimensions: ["date"]`, `type: "web"`. `end` is the latest date among the rows returned, whatever its numbers. No rows: the check stops as `no-data` (below).
2. **Read the three periods**, current, then previous, then year-ago. Body: the period's `startDate` and `endDate`, `dimensions: ["page"]`, `type: "web"`, `rowLimit: 500`, `startRow` 0, then 500, and so on. One request is one batch. A period ends when a response has fewer than 500 rows, or when 10,000 rows have been read for it (`perfdecay_max_rows`); in the second case the period is *cut*. Google returns rows with the most clicks first. A row is kept when its URL's host equals the home URL's host (compared in lower case), its path equals the home URL's path or starts with the home URL's path followed by `/` (so a site at `/blog` keeps `/blog/x` and not `/blogger/x`; the scheme is ignored), and the filter `perfdecay_skip_url` doesn't return true for it. Rows failing the host or path rule are skipped and counted per period; the report's *skipped* is the largest of the three counts, so no list of URLs is stored (a URL skipped in every period counts once). Rows left out by `perfdecay_skip_url` are not counted. When `perfdecay_max_rows` isn't a multiple of 500, the period's last request asks only for the remainder (`rowLimit` 250 for a cap of 750 after 500 read). Kept rows are written as *staging* rows (`gen` 1), one per URL, with that period's clicks and impressions rounded to whole numbers and its position to two decimals.
3. **Judge**, 500 staging rows a batch (`Finalizer`). For each row: a period it has no numbers for counts as 0 clicks and 0 impressions, except that a row missing from a *cut* current period gets the clicks of the last row read for that period (the most it could have had), and its current impressions and position stay null; such a page, if flagged, gets no hint (`hint` null), and the What changed column reads "Below the pages read: impressions unknown". A page missing from a cut year-ago period counts as 0 there, so it can be `recent` but never `dip` on that period (F1, line 5 says why in words). `ignored`, `flagged_since`, `notified` and the matched post are carried over from the live row with the same URL, if there is one; a carried-over post is kept only while it is still a published post of a viewable post type. A row not yet matched, matched as `other`, or whose post no longer qualifies goes through `PageMatcher`: the URL without its query string and fragment; equal to the home URL (one trailing slash ignored) is `home`, with `object_id` the static front page (`page_on_front`) when one is set, otherwise 0; otherwise `url_to_postid()`, and a published post of a viewable post type (`is_post_type_viewable()`, so pages and products count) is `post`; anything else is `other`. Term archives (categories, tags, including WordPress's default "Uncategorized" category), author and date archives are `other`: they are listed and judged by their URL like any page, with no title or Edit link. The plugin reads no term names, so "Uncategorized" gets no special handling and is never hidden. Then the status, `lost` and hint of F1. A page *becomes flagged* when its live row's status (before this report) was not `declining`, `recent` or `slow`, or it had no live row. `flagged_since` is kept while a page stays flagged, set to *the job's day* (the site's date when the job started, kept in its cursor) when it becomes flagged, and cleared when it no longer is; `notified` is cleared with it. The report's day, written at the swap, is the same job's day, so "new" (F4) survives a job that runs past midnight.
4. **Swap.** In one database transaction: live rows that are ignored and have no staging row are copied to staging with empty numbers, `flagged_since` null and `notified` 0, so an ignore outlasts a report without the page; the live rows are deleted; the staging rows become live. `perfdecay_report` is written straight after the commit. A reader never sees an empty list between the statements. Every job (check or import) starts by deleting any `gen` 1 rows and any `import-*.csv` other than its own file that a job that died left behind; deactivation deletes them too. The report records: the source `google`, `end` and the three ranges, the rule's three numbers `M`, `D` and `K` as used (the list's explanation, the labels and Stop ignoring use these stored values, not the filters' current ones), whether any year-ago row was kept (`has_year`), the totals of clicks per period and `site_down` (F1), the count of rows per status, which periods were cut, *skipped* (step 2), and the time. The summary entry goes to the event log.

| Google's answer | What happens | The check |
| --- | --- | --- |
| 200 | the rows are staged | continues |
| 401 | the token is discarded, a new one requested and the call repeated once; a second 401 is treated as the "other 403" line | — |
| 429, or a 403 whose error text contains "quota" or "rate" (§15.2) | — | stops as `quota`; status header amber: "Google's limit for this property is used up for now. Try again in 15 minutes." |
| any other 403 | — | stops as `access`; status header red: "The key no longer has access to this property", with the F2 fix |
| 400, or any other answer not listed | — | stops as `refused`; status header amber: "Google refused the request: <the first 200 characters of its message>" |
| 5xx, a timeout, a connection error, a body that isn't JSON | the same request is made again in the next batch | after 3 such failures in a row, stops as `unreachable`; status header amber: "Google isn't answering. Try again later." |
| a new token is refused | — | as the "other 403" line |
| the token address can't be reached | — | as the 5xx line |
| PHP's `openssl` extension is missing when a token must be signed | — | stops as `no-openssl`; status header red: "PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it." |
| the dates request returns no rows | — | stops as `no-data`; status header amber: "Search Console has no data for this property yet. A new property can take up to a week." |

Whenever a check stops or is cancelled, the staging rows are deleted and the last report stays, with its date (Must never 9). The stop reason (`quota`, `access`, `no-openssl`, `refused`, `unreachable`, `no-data`, or `cancelled` for Cancel) is kept in `perfdecay_state` and in the event log with its fix. `cancelled` adds no line to the status header and does not replace an earlier stored failure reason, so a header line stays until what it names is fixed. Cancel and Disconnect set a cancel flag that each batch reads when it starts; a swap batch that has already begun commits, and the job ends as finished.

Out of scope: search types other than web; the `query`, `country` and `device` dimensions; merging URL variants (`http` and `https`, with and without a fragment) into one page.
- [ ] Given a connected property and the lab's `basic` data, when Check now finishes, then exactly 4 requests went to `www.googleapis.com` (one for the dates, one for each period), none carried `dataState`, the report's `end` is 2026-12-17, and the eight pages have the statuses of the `basic` table (§12).
- [ ] Given the lab's dates answer ends on 2026-12-17 although today is 2026-12-19, then the current period sent is 2026-11-20 to 2026-12-17.
- [ ] Given 1,200 pages with clicks in the current period, then that period takes exactly 3 requests (`startRow` 0, 500 and 1,000), and 1,200 rows are staged for it.
- [ ] Given the same 1,200 pages and `perfdecay_max_rows` filtered to 1,000, then that period takes exactly 2 requests, the report marks it cut, and the status header is amber with the cap text of F7.
- [ ] Given a domain property whose rows include `https://shop.example.com/x` while the home URL is `https://example.com`, then that row is not stored and the report counts 1 skipped row.
- [ ] Given a page present a year ago and in the previous period and absent from the current rows (`/gone/` in `basic`), then its current clicks are 0 and its status is `declining`.
- [ ] Given each line of the answer table from the lab, then the check behaves as that line says, the previous report's rows and date are unchanged, and no staging row is left.
- [ ] Given a running check, when Cancel is pressed, then the job stops within one batch, the last report is unchanged, and a second Check now meanwhile answered 409.
- [ ] Given a report in which `/guide-a/` is ignored, when the next check finishes, then `/guide-a/` is still `ignored`; and when a later report has no row for it at all, a row for it remains with status `ignored`.

**F4 The list.** Code: `Admin\Screen` (CORE C3), `Hints`, `Pages`. Tools → Content Decay. The first tab, **Losing clicks**, shows the flagged pages, biggest `lost` first (ties: more current impressions first, then the lower `id`), 50 a page. Columns:
- **Page:** the post's title with Edit and View links (for `home` with a static front page, that page's title with Edit and View; for `home` without one and for `other`, the URL with a View link), the URL beneath, and, for a post, "Updated <date>" from its modified date. For a report from a check, when that date falls inside the current period the line adds "inside the period: its effect may not show yet"; an import has no dates, so the phrase is never added.
- **Status:** as the F1 table, with "new" beside it when `flagged_since` is the report's day.
- **What changed:** the hint.
- **Clicks:** current, and the reference period's, as "61, was 120 a year ago" or "24, was 50 in the 28 days before". A page that isn't flagged (on the All pages tab) has no reference period in F1; its columns compare with the previous period, or with the year-ago period when the report has no previous period (an import compared with "a year earlier").
- **Clicks lost**, **Impressions** (current and reference), **Position** (current and reference, one decimal), **Flagged since**.

| `hint` | Shown as | The fix line |
| --- | --- | --- |
| `shown-less` | Shown less often in search | "It may rank lower than it did, or fewer people may be searching for this. Compare the two positions: if the position is worse, look at what ranks above the page now and bring it up to date. If the position held, demand may have fallen, and a rewrite may not bring the clicks back." |
| `clicked-less` | Shown as often, clicked less | "The results page may now answer the question itself, or another result may be drawing the click. Search for the page's main topic and look at what appears above it, then at your title and description." |

Each hint has a "Learn more" link from the single map `Hints::GUIDES` (a key with no guide yet shows no link; a test asserts every link in the map is on `performantweb.com`). The wording above may be polished with the issue that builds `Hints`; the test asserts each key has a label and a fix line, that neither contains "will" or "guarantee", and that each fix line contains "may" (Must never 4).

Above the table, one line states the report: "Clicks from Google web search, 28 days to <end>, against the 28 days before and the same 28 days a year earlier." (for an import: "From the export you uploaded on <date>: two periods, as you chose them in Search Console."), and a closed "How this list is made" section gives the rule of F1 in plain words with its three numbers.

The second tab, **All pages**, shows every row with a status filter and a search that matches part of the URL; sortable by clicks lost and by current clicks; the same columns.

**Ignore** (row action and bulk action on both tabs) sets the page's status to `ignored` at once; while a check or an import runs it is refused with 409 `perfdecay_busy`, so no Ignore is lost at the swap. **Stop ignoring** computes its status again from the stored numbers; if the page is now flagged, `flagged_since` is set to today when empty, and `notified` is left as stored (a check cleared it while the page was ignored, so the page can be emailed again). The status header, the empty states and Copy diagnostics count from the live table, so they change at once; `perfdecay_report` keeps the counts as of the swap. An ignored page is never flagged, counted as losing clicks or emailed. At most 1,000 pages can be ignored (filter `perfdecay_max_ignored`); an Ignore that would pass the cap changes nothing and says "You can ignore at most 1,000 pages. Stop ignoring some first." This keeps the rows that outlast a report (F3 step 4) bounded.

Empty states. No report yet and *no key*: "No report yet. Connect Search Console to check each week, or upload an export for a first look. Nothing is sent anywhere until you do." with links to both. *Key saved*, no report: "Finish connecting on the Connection tab: choose the property, or press Retry." with a link to that tab and no import link. Connected, no report: "Connected. Press Check now for the first report." A report with nothing flagged: "No page is losing clicks by this rule. <n> are steady, <m> have too few clicks to judge." (n counts `steady` and `dip`, as the green status line does) A report with no rows: "Search Console shows no pages for this site in these periods."

Out of scope: columns on the posts list, an editor panel, a dashboard widget, an admin-bar item, export from the screen.
- [ ] Given the `basic` report, then the Losing clicks tab lists exactly `/gone/` (60), `/guide-a/` (59), `/guide-b/` (58) and `/new-post/` (26), in that order, with hints `shown-less`, `shown-less`, `clicked-less`, `shown-less`.
- [ ] Given `/guide-a/` is a published post, then its row shows the post's title, an Edit link and its modified date; `/gone/`, which matches no post, shows its URL and no Edit link.
- [ ] Given the owner ignores `/gone/`, then the tab lists three pages, the status header counts three, and Stop ignoring brings it back as `declining` with no request to Google.
- [ ] Given 1,000 ignored pages, when the owner ignores one more, then the answer is 409 with the cap text and nothing changes.
- [ ] Given a report made on 2026-12-19 in which `/guide-b/` is flagged for the first time, then its row shows "new" and Flagged since 2026-12-19; after a report a week later in which it is still flagged, the date is unchanged and "new" is gone.
- [ ] Given no report and no key, then the first empty state is shown and the screen made no outbound request.
- [ ] Given a saved key, no property chosen and no report, then the screen shows "Finish connecting on the Connection tab…", offers no import and no Check now, and offers Retry and Disconnect.
- [ ] Given an import running, then every tab shows its progress and Cancel; Cancel stops it within one batch, the last report is unchanged and no file is left.
- [ ] Given 31,000 rows, then both tabs render within §10 and paginate at 50.

**F5 The weekly check and the email.** Code: `Schedule`, `Email`. Two switches, both off until the owner ticks them, shown in one panel directly under the status header on every tab while connected (and on the Connection tab after connecting): "Check every week" and "Email me when pages start losing clicks", the second with the address beside it and usable only while the first is on.

*The weekly check.* While `perfdecay_weekly` is on, one recurring event (WordPress's `weekly` schedule, hook `perfdecay_weekly_check`) starts a check as F3. When the switch is turned on, the first run is due seven days after the last finished check, or at once if no check has ever finished (a report from an import doesn't count). A weekly check that stops as `quota` or `unreachable` is tried once more an hour later, then waits for the next week. If the weekly event fires while a check or an import runs, it starts nothing, writes "Weekly check skipped: another job was running" to the event log, and schedules the same one-hour retry. There is at most one retry a week, whatever the cause: a retry that fails or is skipped schedules nothing more. The retry is a weekly check in every other way: it can send either email. Switching it off, or Disconnect, removes the event and also switches the email off, so switching the weekly check on again never resumes email by itself.

*The email.* When a weekly check finishes and `perfdecay_email` is on, `Email` looks for flagged pages with `notified` 0. None: no email. Otherwise one message goes through `wp_mail()` to the site's administration email address (Settings → General; filter `perfdecay_email_to`), in plain text: subject "[<site name>] <n> pages started losing clicks"; the ten with the largest `lost`, each with its title or URL, its status, and its clicks now and in the reference period; "and <k> more"; how many other pages are still losing clicks; a link to the screen; and one line saying where to switch the email off. Then every page it counted gets `notified` 1, so a page is announced once for as long as it stays flagged. If `wp_mail()` returns false, nothing is marked, the failure goes to the event log, and the status header says so (F7); the next weekly check tries again.

*When the weekly check can't run.* If a weekly check stops as `access`, and the email is on, one message says so with the F2 fix: subject "[<site name>] Content Decay Alerts can't read Search Console". It is sent once, and not again until a check has finished; if `wp_mail()` returns false it is not marked as sent (the next failing weekly check tries again) and the same status header line shows. No other failure sends email; all of them show on the screen.

Out of scope: other recipients or channels; a digest when nothing is new; choosing the day or hour; HTML email.
- [ ] Given a fresh install that is then connected, then both switches are off, no event is scheduled, and no email is sent by Check now.
- [ ] Given both switches on and the `basic` data, when the weekly event runs, then exactly one email is sent to the admin address, naming `/gone/`, `/guide-a/`, `/guide-b/` and `/new-post/` in that order; when the event runs again on the same data, no email is sent.
- [ ] Given the next week's data is `basic-2` (§12: `/steady/` falls to 50 clicks), then exactly one email is sent, naming only `/steady/` and saying 4 other pages are still losing clicks.
- [ ] Given 14 newly flagged pages, then the email lists 10 and says "and 4 more", and all 14 are marked `notified`.
- [ ] Given the email switch on and the weekly switch then turned off, then no event is scheduled, `perfdecay_email` is off, and no email is sent; turning the weekly switch on again leaves the email off.
- [ ] Given a report from an import and no finished check, when the weekly switch is turned on, then the first check is due at once.
- [ ] Given an import running when the weekly event fires, then no check starts, the event log has the "skipped" line, and a retry is scheduled an hour later.
- [ ] Given `wp_mail()` fails, then no page is marked, the status header shows the email line of F7, and the next weekly check sends the email.
- [ ] Given the lab answers 403 to a weekly check, then one "can't read Search Console" email is sent; a second failing week sends none.
- [ ] Given the lab answers 429 to a weekly check and 200 an hour later, then the report is made by the retry, no failure shows, and with the email on the retry sends the email for newly flagged pages.
- [ ] Given the lab answers 429 to a weekly check and to its retry, then no third check is scheduled before next week.

**F6 Import an export.** Code: `Import\CsvReader`, `Jobs\ImportJob`. For an owner without a Google key. Offered on the Connection tab while the state is *no key*; refused with 409 once a key is saved. The owner makes a comparison of two date ranges in Search Console's Performance report, exports it, and uploads the Pages table as a CSV file (2 MB at most), choosing what the newer range was compared with: "the period just before" or "the same period a year earlier".

The upload is checked in the request: it must be readable as comma-separated UTF-8 text (a byte-order mark is allowed) with a header line, at least one data line, a first column whose first value begins with `http`, and the columns of a two-period export. It is then saved as `import-<random>.csv` in `wp_upload_dir()/performant-content-decay-alerts/` (created with an `index.php` and deny rules, STANDARDS §3.7), and `ImportJob` reads it 500 lines a batch, up to `perfdecay_max_rows` lines (past the cap it stops reading and marks both periods cut; a file isn't sorted, so pages it didn't read count as 0, with no stand-in value), writing staging rows: the newer range as the current period, the older as the previous or the year-ago period according to the owner's choice. The host rule, the judging and the swap are those of F3 steps 2 to 4; the report's source is `import`, it has no dates, and the file is deleted when the job ends, however it ends.

The layout, confirmed from an English export recorded on 2026-12-24 (§15.1; `Pages.csv` in the ZIP): nine columns, read by position and not by their headings, so that any interface language works: the URL, then clicks, impressions, CTR and position, each as a pair with the newer range first. CTR is not read. The recorded file has a full stop as decimal separator, LF line ends, no byte-order mark, no line end after the last line, and `0` in every column of a period in which a page had nothing.

Refused in the request, with 400 and nothing stored on disk or in the table (the first matching line):

| Refused with | When |
| --- | --- |
| "This file is larger than 2 MB." | size |
| "This file has one period. In Search Console, choose Compare in the date filter, then export again." | five columns |
| "This doesn't look like the Pages table of a Search Console export." | any other column count, no header line, no data line, or a first value that isn't a URL |

Inside the job, a line with the wrong number of columns or a number that can't be read is skipped and counted (the report records *bad lines*, and the line above the table says "<n> lines of the file could not be read" when it isn't 0). If the file is gone when a batch starts, the import stops as `file-lost`, with the amber header "The uploaded file could not be read any more. Upload it again." Stopped in the job: when the job has read the whole file and kept no row (every row fails the host rule), the import stops as `no-pages`, the staging rows and the file are deleted, the last report stays, and the status header is amber: "No page in the uploaded file belongs to <home URL>." Search Console's own export holds at most 1,000 rows (§16), so an import covers at most the 1,000 pages the export chose.

With "the period just before", a page can be `low`, `recent` or `steady`; with "a year earlier", `low`, `slow` or `steady` (F1, with the missing period as 0). Out of scope: the export's ZIP file as downloaded; Excel and Google Sheets exports; more than one stored import; dates read from the file; any email.
- [ ] Given the lab's `export-previous.csv` (the `basic` pages' current and previous numbers) uploaded as "the period just before", then the flagged pages are `/seasonal/` (135), `/gone/` (40), `/guide-a/` (39) and `/new-post/` (26), all `recent`, and the line above the table is the import's.
- [ ] Given `export-year.csv` uploaded as "a year earlier", then the flagged pages are `/gone/` (60), `/guide-a/` (59) and `/guide-b/` (58), all `slow`, and `/new-post/` is `low`.
- [ ] Given each line of the refusal table, then the upload answers 400 with that text and nothing is stored, on disk or in the table.
- [ ] Given a file whose every URL is on another host, then the import stops as `no-pages` with the header's text, the previous report is unchanged, and no file is left.
- [ ] Given an import that finished or failed, then no file is left in the plugin's uploads folder.
- [ ] Given a saved key, then the import is not offered and `POST /import` answers 409.
- [ ] Given an import, then no outbound request was made and no email was sent.

**F7 Screen, status, REST, WP-CLI.** Code: `Admin\Screen`, `Status`, `Rest`, `Cli`. Tools → Content Decay, one screen with three tabs (Losing clicks, All pages, Connection), server-rendered.

- **Status header** (`Status`), above the tabs: the first matching line, top to bottom.

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | the table could not be created | "The plugin's table could not be created: <database error>" | creation succeeds (tried again on each visit to the screen) |
| red | the last check stopped as `access` or `no-openssl` | "The key no longer has access to this property" + the F2 fix, or the `no-openssl` text of F3 | a check finishes, or Disconnect |
| amber | the last check stopped as `quota`, `unreachable`, `refused` or `no-data`, or the last import as `no-pages` or `file-lost` | the F3 or F6 text | a check or an import finishes, or Disconnect |
| amber | the weekly check is on and nothing has been tried for more than 8 days | "The weekly check hasn't run since <date>. WordPress's scheduler may not be running on this site." + "Site Health → Status lists scheduler problems. Check now runs it by hand." | a check is tried |
| amber | the last weekly email (either kind, F5) could not be sent | "The weekly email could not be sent. Check that this site can send mail." | an email is sent, a weekly check finishes with nothing to send, or the email is switched off |
| amber | the report's `site_down` isn't `none` | "Clicks are down across the whole site: <cur total> in the last 28 days against <total> <in the 28 before / a year ago>. When most pages fall together, look for one cause first (a Google update, a technical problem, the season) before refreshing single pages." | a report without it |
| amber | a period of the report was cut | "This site has more pages with search data than are read (<cap> per period). The pages with the most clicks were read, so pages with few clicks may be missing from the list." | a report without a cut period |
| green | a report exists | "Report of <date>: <n> pages losing clicks, <m> steady, <k> too few clicks to judge." (n counts flagged rows; m counts `steady` and `dip`; ignored pages are in none). When the report has no year-ago numbers it adds: "No data from a year ago, so a seasonal dip can't be told apart yet." | — |
| grey | otherwise | the F4 empty state | — |

- **What the screen offers in each state.** *No key*: on the Connection tab the key field and the import upload (F6); no Check now. *Key saved*: the account's address, the step 4 message, Retry, the property picker when there is a choice, and Disconnect; no Check now, no import. *Connected*: Check now, the switches panel (F5), and Disconnect; no import. While a check or an import runs, on every tab: its progress (the step, and rows read, judged or file lines read, from `GET /status`) and Cancel, in place of Check now and the upload.
- **The switches panel** of F5.
- **Foot of the screen, every tab:** "Keep data when the plugin is deleted" (off), and Copy diagnostics (CORE C8), which is also in Site Health → Info: the report's source, date and counts by status, which periods were cut, weekly check on or off, email on or off, Google connected or not (never the key or the account's address), the last check's result. The log lines C8 includes carry the time, kind, code and result only, never a URL.

REST, under `performant-decay/v1`, all `manage_options` with the REST nonce. The routes are for actions and progress only: the tabs are rendered by the server (CORE C3's list table, with query arguments for page, filter, search and order) and reloaded after an action. A route that starts a job answers 202; what Google then answers shows in `GET /status` and the status header. Errors use CORE C4's shape; the 409 codes are `perfdecay_busy`, `perfdecay_not_connected` (the state isn't *connected*), `perfdecay_no_key`, `perfdecay_has_key` and `perfdecay_ignore_cap`.

| Method and path | Does | Refuses with |
| --- | --- | --- |
| `POST /check` | starts a check | 409 busy, 409 not connected |
| `POST /check/cancel` | stops the running check or import | 200 even when none runs |
| `GET /status` | the running job's progress and the status header | — |
| `POST /import` (the file, and `compared_with`: `previous` or `year`) | F6 | 400 with the F6 text, 409 busy, 409 has key |
| `POST /pages/ignore` (`ids`, up to 50; `ignored`: true or false) | Ignore and Stop ignoring | 400 for an unknown id; 409 busy while a check or import runs; 409 `perfdecay_ignore_cap` when the ignored pages would pass the cap |
| `POST /settings` (`weekly`, `email`, `keep_data`) | the switches and the Keep data box | 409 not connected for `weekly` or `email` set to true; 400 for `email` true while `weekly` is false |
| `POST /google/key` | F2 steps 1 to 4; 200 with the new state (*key saved* or *connected*) and step 4's message, whatever step 4 found | 400 with the reason (step 1, or Google refused the key at step 2); 502 "Could not reach Google" at step 2; 409 has key |
| `GET /google/properties` | repeats F2 step 4 (Retry) | 409 no key; 502 with the F2 message when Google fails |
| `POST /google/property` (`siteUrl`) | lists the properties again and stores the owner's choice if it is among them | 400 when the choice isn't among them, 409 no key, 502 with the F2 message when Google fails |
| `DELETE /google/key` | Disconnect | — |

WP-CLI (a person at the shell counts as the owner for Must never 7; no command sends email):
- `wp performant-decay check` runs a check to the end in the CLI process, driving the same job batches, with a progress bar.
- `wp performant-decay list [--status=<status>|flagged] [--format=table|json|csv]`; columns: `url`, `status`, `hint`, `clicks`, `clicks_previous`, `clicks_year_ago`, `clicks_lost`, `impressions`, `position`, `flagged_since`. Without `--status` it lists the flagged pages, biggest loss first.
- `wp performant-decay import <file> --compared-with=<previous|year>` runs F6 on a file on the server: the file is checked as an upload is, copied into the plugin's uploads folder, and only that copy is deleted when the job ends; the owner's file is never changed.
- `wp performant-decay cleanup --network` removes the plugin's data from every site of a network, 100 sites at a time (§14).
- Exit codes: 0 when the command finished (`list` always; `check` and `import` when a report was made, whatever it holds); 1 when a check or import stopped (any line of the F3 table, `no-pages`, `file-lost`, or any reason in F6's refusal table, a non-UTF-8 file included), Google is not connected for `check`, a key is saved for `import`, or another job is running; 2 for a wrong argument, an unknown status, or a file that is missing or can't be opened on disk.

- [ ] Given a subscriber or a logged-out request, then the screen, every REST route and every action answer 403 or 401.
- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given the lab's `site-wide` data (every page's current clicks halved), then the header is amber with the whole-site text, naming 392 clicks against 779 in the 28 days before, and the pages are still listed.
- [ ] Given `wp performant-decay list --format=csv` on the `basic` report, then the output is valid CSV with the ten columns and exactly the four flagged rows.
- [ ] Given `wp performant-decay check` with no key, then nothing is requested and the exit code is 1; given `--status=nonsense`, the exit code is 2.
- [ ] Given `POST /settings` with `weekly` true while not connected, then the answer is 409 and nothing is scheduled.

**v0.2 features.** F8 and F9 continue the numbering. v0.2 is done when every box under them is ticked. Where F7 says "three tabs", v0.2 makes it four (F8); nothing else in F1 to F7 changes.

**F8 History of reports (v0.2).** Code: `History`, `Admin\HistoryTab`, the `history` command of `Cli`. Needs no connection and no request: it is made from the reports the plugin already makes.

*What is kept.* At each swap (F3 step 4, also for an import), `History::entry( report )` (pure) takes from the report's facts: `source`, the report's day, `end`, `M`, `D` and `K` as used, the count of rows per status, the clicks totals of the three periods (null for a period the report doesn't have), `site_down`, which periods were cut, *skipped* and *bad lines*. `perfdecay_report` is then written with one more key, `history`: this entry first, then the entries of the report it replaces (read before the write, inside the job's lock), at most 10 (`History::MAX`, a constant; older ones are dropped). A check or import that fails or is cancelled adds no entry (Must never 9). An entry holds no URL, title or per-page number, so it is under 1 KB and `history` under 10 KB. No new option, table or column: Keep data, Deactivate, Disconnect and Uninstall treat the history as part of the report (§9, §14).

*The tab.* **History**, the third of four tabs (Losing clicks, All pages, History, Connection), server-rendered. Above the table: "The last <n> reports, newest first. These are counts only; the lists themselves aren't kept. A count moves when pages cross the rule's lines, so it is not a measure of how the site is doing." Columns: Date; Source ("Search Console check" or "Uploaded export"); Period ends (the date, or "—" for an import); Pages losing clicks (declining, recent and slow); Change; Steady; Dip; Too few clicks; Ignored; Clicks in the current period (with the previous and year-ago totals beside it, "—" for a period the report doesn't have); Notes. *Change* is the difference in Pages losing clicks from the entry below it, shown as "+2", "−1" or "0", and only when that entry has the same source and the same `M`, `D` and `K`; otherwise "—" with the reason "Not comparable: the source or the rule's numbers differ." (so a filter that changed a number is never shown as a trend; Must never 1). *Notes* says "Clicks down across the whole site" when `site_down` isn't `none`, "Some pages with few clicks may be missing" when a period was cut, and "<n> lines of the file could not be read" for an import with bad lines. No chart, no colour for better or worse, no words about why a count moved (Must never 4).

*States.* No entry: "No history yet. Each finished check or import adds a line here, and the last 10 are kept." A report made before the update to v0.2 has no entry, and nothing is made up for it: when a report exists and the history has no entry, the line adds "The report on the Losing clicks tab was made before history was kept." A running check or import changes nothing here until its swap. Unreadable stored history (not a list, or an entry that isn't an object): the bad entries are skipped, the rest shown, one line "History could not be read" goes to the event log, and nothing is deleted; the next swap writes a clean list. The tab needs the screen's capability (`manage_options`); it has no REST route and no action.

*WP-CLI.* `wp performant-decay history [--format=table|json|csv]`, newest first; columns `day`, `source`, `end`, `flagged`, `steady`, `dip`, `low`, `ignored`, `clicks`, `clicks_previous`, `clicks_year_ago`, `site_down`, `cut`. Exit code 0, also with no entry (a header only for `csv`, `[]` for `json`); 2 for an unknown format. It sends nothing and asks Google nothing.

Out of scope: a chart; the lists of earlier reports; a per-page history; a different cap on the number of entries; email about history.
- [ ] Given the lab's `basic` check and then `basic-2` a week later, then the History tab lists 2 entries, newest first: the first has Pages losing clicks 5 (3 declining, 1 slow, 1 recent) and Change "+1", the second 4 and Change "—", and the Notes cells are empty.
- [ ] Given 11 finished reports, then 10 entries are kept and the oldest is gone from the tab, from `wp performant-decay history` and from `perfdecay_report`.
- [ ] Given a check that stops as `quota`, and a cancelled check, then neither adds an entry and the history is unchanged.
- [ ] Given an import after a check, then its entry says "Uploaded export" with "—" for Period ends, and its Change is "—"; given a check after it, its Change is "—" too.
- [ ] Given `perfdecay_min_drop` filtered to 30 for the second of two checks on the same data, then its Change is "—" and the reason is shown.
- [ ] Given the `site-wide` data, then the entry's Notes say "Clicks down across the whole site"; given the `large` data with `perfdecay_max_rows` at 1,000, then they say "Some pages with few clicks may be missing".
- [ ] Given a report with no `history` key (made by v0.1), then the tab shows the empty state with the "made before history was kept" line, and the next finished report writes the first entry.
- [ ] Given a stored history whose third entry isn't an object, then the tab shows the other entries, the event log has one "History could not be read" line, and the screen doesn't fail.
- [ ] Given an entry, then it contains no URL, title or page ID, and the History tab and the `history` command make no outbound request and no database query on `perfdecay_pages`.
- [ ] Given a subscriber or a logged-out request, then the History tab answers 403 or a login redirect, and shows no entry.
- [ ] Given `wp performant-decay history --format=csv` on 2 entries, then the output is valid CSV with the 13 columns and 2 rows; given `--format=nonsense`, the exit code is 2.

**F9 Download CSV (v0.2).** Code: `Export\CsvWriter`, `Admin\Download`. A **Download CSV** button above the table on the Losing clicks and All pages tabs, shown only while the table has live rows. It downloads what the tab shows, all of it and not the one page of 50: on Losing clicks the flagged pages; on All pages the pages the status filter, the search and the order show. The button is a link to `admin-post.php?action=perfdecay_download` with the tab, `status`, `s`, `orderby` and `order` of the screen and a nonce (`perfdecay_download`).

*The request.* `Download` checks, in this order: the capability (403), the nonce (403), the arguments (400 for an unknown tab, status or order), the table (409 "There is no report to download yet." when there are no live rows). It then streams `text/csv; charset=utf-8` as an attachment, `content-disposition` file name `content-decay-<home host>-<report day>.csv`. It reads the live rows only (`gen` 0), 1,000 rows a query, with `LIMIT` and `OFFSET` in the screen's order (ties by `id`), and writes each chunk with `fputcsv` before reading the next, so memory stays flat; the table's cap (§9) bounds the work at 31,000 rows. It makes no request to anyone, sends no email, writes nothing to the database or the event log, and works while a check or import runs (the live rows don't change until the swap). A report whose filter matches nothing still downloads: a header line only.

*The file.* A UTF-8 byte-order mark (open question 6), then a header line and one line per page, with the ten columns of `wp performant-decay list`, in that order and with those names: `url`, `status`, `hint`, `clicks`, `clicks_previous`, `clicks_year_ago`, `clicks_lost`, `impressions`, `position`, `flagged_since`. Whole numbers as digits; `position` as stored, two decimals; `flagged_since` as `YYYY-MM-DD`; a value that is null (a period the report doesn't have, an unknown hint, a page that isn't flagged) is an empty cell. `status` is the stored word (`declining`), not the label. `CsvWriter` writes a cell that begins with `=`, `+`, `-`, `@`, a tab or a carriage return with a single quote before it, so a spreadsheet doesn't read a URL as a formula. The Google key, the account's address and the post titles are never in the file.

*States.* *No report* or an empty table: no button; a direct request answers 409. *Not allowed:* 403, and no row is sent. *Bad argument:* 400, no file. *A very large table:* the file is as long as the rows (up to 31,000), within §10.

Out of scope: choosing columns; Excel or Google Sheets files; a download of the History tab (use `wp performant-decay history`); a download by email; saving a download anywhere on the server.
- [ ] Given the `basic` report, when Download CSV is pressed on Losing clicks, then the file has the header and exactly 4 lines, `/gone/`, `/guide-a/`, `/guide-b/` and `/new-post/` in that order, with `clicks_lost` 60, 59, 58 and 26, and the same columns and rows as `wp performant-decay list --format=csv`.
- [ ] Given the `basic` report, when Download CSV is pressed on All pages with the filter `dip`, then the file has the header and 1 line, `/seasonal/`; with no filter it has 8 lines.
- [ ] Given `/gone/`, then its line has `clicks` 0, `clicks_previous` 40, `clicks_year_ago` 60 and `impressions` 0; given an import compared with the previous period, then `clicks_year_ago` is an empty cell on every line.
- [ ] Given a URL in the table that begins with `=`, then its cell in the file begins with `'=`.
- [ ] Given 31,000 rows, then the download answers within §10, in 31 queries or fewer, and the peak memory doesn't grow with the number of rows.
- [ ] Given a filter that matches no page, then the file is the header line alone.
- [ ] Given no report, then the button isn't shown and a direct request answers 409 with the text above.
- [ ] Given a subscriber, a logged-out request, a missing nonce or a nonce made for another action, then the answer is 403 and the body holds no URL of the site's pages; given `status=nonsense`, the answer is 400.
- [ ] Given a download, then no outbound request was made, no email was sent, the database and the event log are unchanged, and the file contains neither the Google key nor the service account's address.
- [ ] Given a check running, then the download works and holds the last report's rows.

## 9. Design

- **Components** (21, one job each; CORE excluded): `Rule` (down, status, lost, hint, site_down), `Periods` (the three ranges from `end`), `Pages` (the table: staging writes, the swap, the list queries), `Finalizer` (the judging batch), `PageMatcher` (a URL to a post, the home page or `other`), `Hints` (label, fix line, guide link), `Google\Credentials` (validate, store, mask), `Google\Token` (sign, cache), `Google\Property` (match the site), `Google\Client` (the two API calls and their answers), `Jobs` (the two job definitions on CORE C5: `CheckJob`, `ImportJob`; `CheckRecord` writes what a check leaves in the run state and the event log), `Import\CsvReader` (check and read the file), `Schedule` (the weekly event and its retry), `Email` (who, what, when, `notified`), `Admin\Screen` (the three tabs and their actions), `Admin\PagesTable` (the list table of the two list tabs), `Admin\ConnectionTab` (the Connection tab's three states; its script is `assets/screen.js`), `Rest` (the routes), `Status` (the status header, Site Health info, the diagnostics block's content), `Cli`, `Lifecycle` (activation, migrations, per-site tables, uninstall, the uploads folder, the privacy-policy text).
- **v0.2 components** (4 more, 25 in all, one job each): `History` (an entry from a report, and the list of the last 10 inside `perfdecay_report`), `Admin\HistoryTab` (the History tab), `Export\CsvWriter` (a page row to a CSV line, with the formula guard) and `Admin\Download` (the `admin-post.php` action: checks, headers, streaming). `Cli` gains the `history` command and `Admin\Screen` the fourth tab; neither is a new component.
- **CORE:** C1, C2, C3, C4, C5, C6, C8, C12, C13. C7 is not used (F3). CORE is built inside this repo under `src/Core/`, in this plugin's namespace (CORE.md "Packaging": no shared `plugin-core` package exists; the same choice as `Lifecycle`). C6 is `Core\Events`: the log is the option `perfdecay_log`, per site, not autoloaded. C5 is `Core\Jobs`, with its scheduling on Action Scheduler or WP-Cron in `src/Core/Jobs/Queue.php` and its lock in `src/Core/Jobs/Lock.php`.
- **No Google library.** The token is a JWT built in PHP and signed with `openssl_sign` (SHA-256). Google's hosts are class constants; no filter can change them. The dev-only lab mu-plugin answers them through `pre_http_request`.
- **Table** `{prefix}perfdecay_pages`. At most `perfdecay_max_rows` (10,000) rows are read per period and a page is one row whatever the periods it appears in, so at most 30,000 live rows plus at most 1,000 ignored rows that outlast a report (F4), and as many staging rows while a job runs.

| Column | Type | Values |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED, primary key | |
| `gen` | TINYINT | 0 live, 1 staging |
| `url_hash` | CHAR(32) | MD5 of the URL exactly as Search Console or the file gives it; unique together with `gen` |
| `url` | TEXT | |
| `object_type` | VARCHAR(8) | `post`, `home`, `other` |
| `object_id` | BIGINT UNSIGNED | the post's ID; for `home`, the static front page's ID or 0; 0 for `other` |
| `cur_clicks`, `prev_clicks`, `year_clicks` | INT UNSIGNED, null | null until judged when the page was absent from that period; after judging, 0 or the cut period's value (F3 step 3); a period the report doesn't have stays null |
| `cur_impr`, `prev_impr`, `year_impr` | INT UNSIGNED, null | as above, 0 when absent, except that a page missing from a cut current period keeps `cur_impr` null (F3 step 3) |
| `cur_pos`, `prev_pos`, `year_pos` | DECIMAL(6,2), null | null when the page was absent from that period |
| `status` | VARCHAR(10) | empty until judged; then `ignored`, `low`, `declining`, `recent`, `dip`, `slow`, `steady` |
| `hint` | VARCHAR(12), null | `shown-less`, `clicked-less`; null when not flagged, and for a flagged page missing from a cut current period (F3 step 3) |
| `lost` | INT UNSIGNED | F1; 0 when not flagged |
| `flagged_since` | DATE, null | the site's date |
| `notified` | TINYINT(1) | 1 once the page was in an email |
| `ignored` | TINYINT(1) | 0, 1 |

Indexes: unique (`url_hash`, `gen`); (`gen`, `status`, `lost`); (`gen`, `cur_clicks`); (`gen`, `lost`).

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Schema version | option `perfdecay_db_version` (autoload on; CORE C12) | set on activation | yes unless "Keep data" (a kept table keeps its schema version, so a later install knows which migrations it needs) |
| Weekly check on or off | option `perfdecay_weekly` (autoload off) | off | yes |
| Email on or off | option `perfdecay_email` (autoload off) | off | yes |
| Google key (secret) | option `perfdecay_google_key` (autoload off) | none | yes, always, even with "Keep data" |
| Google property | option `perfdecay_google_property` (autoload off) | none | yes |
| Google access token | transient `perfdecay_google_token`, 55 minutes | none | yes |
| The report's facts (F3 step 4) | option `perfdecay_report` (autoload off, one JSON object) | empty | yes unless "Keep data" |
| Run state: the last check's result, reason and time; the stored failure reason behind the header (F3); `last_finished_check_at`; `last_import_result` (`finished`, `no-pages` or `file-lost`, with its time); whether this week's retry was used; when a check was last tried; when the weekly check was last switched on (`weekly_on_at`); whether the "can't read" email was sent; whether the last email failed | option `perfdecay_state` (autoload off, one JSON object) | empty | yes |
| Job progress, the running job's cursor (step, period, `startRow`, the cut flags, failures in a row) | CORE C5: options `perfdecay_job` (the state), `perfdecay_job_lock` and `perfdecay_job_cancel`, all autoload off | none | yes |
| The weekly event and its one retry | WP-Cron events (`perfdecay_weekly_check`, and a single event for the retry); only the job batches use CORE C5 | not scheduled | yes |
| Page rows | table `{prefix}perfdecay_pages` | empty | yes unless "Keep data" |
| Event log | CORE C6, 30 days, cap 1,000 entries, oldest dropped first | empty | yes unless "Keep data" |
| An import's file, while its job runs | `wp_upload_dir()/performant-content-decay-alerts/` | none | yes, with the folder |
| Keep data on uninstall | option `perfdecay_keep_data` (autoload off) | off | yes |
| Network cleaned (multisite only) | network option `perfdecay_cleaned` | not set | yes |

- **v0.2 stored data.** None new. `perfdecay_report` gains the key `history` (F8: at most 10 entries, under 10 KB, autoload off like the report), so it is removed on uninstall unless "Keep data", exactly as the report is, and `Lifecycle` and `uninstall.php` don't change. v0.2 needs no migration: `perfdecay_db_version` and the table are as in v0.1, and a report without `history` reads as an empty list. A download writes nothing.
- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfdecay_min_clicks`, `perfdecay_min_drop`, `perfdecay_noise` (the rule's three numbers, F1); `perfdecay_max_rows`; `perfdecay_max_ignored`; `perfdecay_capability`; `perfdecay_email_to` (the address, one string); `perfdecay_skip_url` (URL → true to leave a row out of the report). Action: `perfdecay_report_ready( array $report )`, fired after each swap with the contents of `perfdecay_report`.
- **Admin UI.** One submenu, Tools → Content Decay (STANDARDS N2). Empty, loading and error states are in each flow of §8. No settings page (design-guidance 13): the two switches sit on the main screen. No dashboard widget, no admin-bar item, no notice outside the screen, nothing in the editor or on the posts list.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Rule.php`, `src/Periods.php` | F1, F3, F4, F6 | administrator |
| `src/Pages.php`, `src/Finalizer.php`, `src/PageMatcher.php` | F3, F4, F6 | administrator |
| `src/Hints.php` | F4 | administrator |
| `src/Google/*` | F2, F3 | administrator |
| `src/Jobs/*` | F3, F5, F6, F7 (Cancel) | administrator |
| `src/Import/CsvReader.php` | F6 | administrator |
| `src/Schedule.php`, `src/Email.php` | F5 | administrator |
| `src/Admin/Screen.php` | F4, F7, and the tabs of F2, F5 and F6 | administrator, subscriber (refused) |
| `src/Admin/ConnectionTab.php`, `assets/screen.js` | F2 | administrator |
| `src/Rest.php` | F7 and every action of F2 to F6 | administrator, subscriber and logged-out (refused) |
| `src/Status.php` | F7, F3, F5 (the header conditions) | administrator |
| `src/Cli.php` | F7 | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |
| `src/History.php`, `src/Admin/HistoryTab.php` (v0.2) | F8 | administrator, subscriber and logged-out (refused) |
| `src/Export/CsvWriter.php`, `src/Admin/Download.php` (v0.2) | F9 | administrator, subscriber and logged-out (refused) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, and no script, style or markup of ours in the page (PR gate); time recorded, judged nightly | QUALITY.md §5, and the org pain suite's front-end check |
| Admin screens other than ours (except Site Health → Info); saving a post | +0 queries of ours, no HTTP request (the plugin hooks neither) | a test on those requests |
| Site Health → Info (our Copy diagnostics section) | 3 queries of ours or fewer, no HTTP request | a test on that screen |
| A read batch of a check | one request of up to 500 rows and at most 8 queries of ours; 20 seconds; at most one request a second | job runner test with the lab |
| A judging batch | 500 rows or 20 seconds, whichever comes first | job runner test |
| The swap | 3 statements, on at most 62,000 rows | job runner test on the 30,000-row fixture, nightly |
| An import batch | 500 lines or 20 seconds | job runner test |
| The email | one `wp_mail()` call, in the batch that ends a weekly check | a test on that batch |
| Idle | with the weekly check off, nothing is scheduled; with it on, one event a week | a test on the cron table |
| Our screen, 5,000 rows | 8 queries of ours or fewer; under 300 ms server time (nightly) | `perfdecay_test_seed_rows()` in `tests/fixtures/seed-report.php`, which seeds table rows directly |
| Our screen, 31,000 rows (the cap, with 1,000 ignored) | 8 queries of ours or fewer, the URL search included (it scans the `url` column); under 600 ms (nightly) | the same fixture at 31,000 rows |
| Autoloaded options | `perfdecay_db_version` only, under 100 bytes | autoload test (STANDARDS §4.3) |
| **v0.2** The History tab and `wp performant-decay history` | no query on `perfdecay_pages` and no new option read (the screen already reads `perfdecay_report`); the swap writes the history inside the report's one write, adding at most 10 KB to it | a test counting queries on the tab; a size test on 10 entries |
| **v0.2** Download CSV, 31,000 rows (the cap) | one query for every 1,000 rows (31 or fewer), no outbound request; flat memory (no growth with the rows); under 2 s server time (nightly); +0 queries on every other request (the action is hooked only for `admin-post.php?action=perfdecay_download`) | the 31,000-row fixture; a memory reading at 5,000 and at 31,000 rows |
| **v0.2** Front end, other admin screens | unchanged: +0 queries, no HTTP request | the same tests as for v0.1 |

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix (WordPress oldest-supported, most-common, newest).
- Runs alongside the factory conflict set, plus: Site Kit and Rank Math (each keeps its own Google connection; nothing is shared or read from them). Another plugin that connects with a service-account key keeps its own copy; the same key file can be pasted into both.
- Multisite: supported. Each site has its own table, key, switches and report. The table for a new site is created on `wp_initialize_site` and removed on `wp_uninitialize_site`; for a site that existed before network activation, `Lifecycle` creates it the first time our screen is opened or one of our WP-CLI commands runs on that site with no `perfdecay_db_version` (never on a front-end page load; activation itself loops over nothing). No network screen in v0.1.
- Editors: block and classic; nothing is added to either.
- WooCommerce: product URLs are matched like any published post; nothing WooCommerce-specific.
- The job runner on Action Scheduler and on plain WP-Cron gives the same results.

## 12. Tests that prove it

**The decay lab.** The sandbox has no network, so a dev-only mu-plugin answers Google's two hosts through `pre_http_request` from fixed files: the token endpoint (issued, refused, a timeout); the `sites` list (domain, prefix, two prefixes, none, API disabled); and `searchAnalytics/query`, which reads a named data set, honours `startDate`, `endDate`, `rowLimit` and `startRow`, and can be told to answer 400, 401 once, 403, 403 with a quota message, 429, 500 or a timeout. The lab fixes "today" at 2026-12-19 and its dates answer ends on 2026-12-17. Live APIs are never called from CI (QUALITY.md §4).

Data sets: `basic` (below); `basic-2` (the same, with `/steady/` at 50 current clicks, which makes it `declining` with `lost` 40); `site-wide` (every `basic` page's current clicks halved, rounded down: 392 in all against 779 before); `large` (1,200 pages, each with 10 clicks in every period, so `site_down` is `none` and the cut line of the header is the one shown); `subdomain` (`basic` plus one row on another host); `empty` (no rows for any date). Files: `export-previous.csv` and `export-year.csv` (the `basic` numbers as two-period exports), a one-period export, a file that isn't an export, and one over 2 MB.

`basic`, clicks (and impressions) per period:

| Page | Current | Previous | Year-ago | Status | `lost` | Hint |
| --- | --- | --- | --- | --- | --- | --- |
| `/guide-a/` | 61 (1,500) | 100 (2,800) | 120 (3,000) | `declining` | 59 | `shown-less` |
| `/guide-b/` | 62 (2,450) | 100 (2,500) | 120 (2,500) | `slow` | 58 | `clicked-less` |
| `/seasonal/` | 45 (900) | 180 (3,600) | 50 (1,000) | `dip` | 0 | — |
| `/new-post/` | 24 (400) | 50 (1,000) | absent | `recent` | 26 | `shown-less` |
| `/tiny/` | 1 (30) | 9 (200) | 8 (150) | `low` | 0 | — |
| `/steady/` | 95 (2,000) | 100 (2,100) | 90 (1,900) | `steady` | 0 | — |
| `/gone/` | absent | 40 (800) | 60 (1,200) | `declining` | 60 | `shown-less` |
| `/growing/` | 500 (9,000) | 200 (4,000) | 100 (2,000) | `steady` | 0 | — |

Totals of clicks: 788 current, 779 previous, 548 year-ago, so `site_down` is `none`. `/guide-a/` and `/steady/` are published posts in the fixture; the others match no post.

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3, F4 | Playwright `check.spec`; PHPUnit `FinalizerTest` | Check now on `basic` gives the list of F4 in order, with 4 requests |
| P2, F5 | PHPUnit `ScheduleTest`, `EmailTest`; Playwright `weekly.spec` | the weekly check and the email work with no licence code in the build; the F5 criteria |
| P3, F2, Must never 8 | PHPUnit `Google/CredentialsTest`, `TokenTest` (a test key generated in the run with `openssl_pkey_new`, the JWT verified with its public key), `PropertyTest`; Playwright `connect.spec` | the JWT verifies with the public key; the key never appears in HTML, REST responses, logs, diagnostics or CLI output; a foreign `token_uri` is refused; the F2 matching rules |
| P4, Must never 1, 2 | PHPUnit `RuleTest` | every line of the F1 tables; a `dip` is never flagged; clicks 9 now, 50 before and 9 a year ago give `dip`; the sweep of every `prev`, `cur` and `year` from 0 to 60 finds no page that is down on `prev`, level with a year ago and flagged; a page under the floor is `low` whatever its percentage |
| Must never 3 | PHPUnit `Google/ClientTest`; outbound-request logger | no request body carries `dataState`; the current period ends on the dates answer's last day |
| Must never 4 | PHPUnit `StringsTest`, `HintsTest` | no string or readme line contains "guarantee" or "will recover"; every hint has a label and a fix line |
| Must never 5 | PHPUnit `StringsTest`; `bin/check` scan | the only scope string is the read-only one; the source calls no function that writes a post |
| P6, Must never 6 | PHPUnit `EmailTest`; Playwright `org/no-email.spec` | no email with the switch off; at most one per weekly check; none from Check now, WP-CLI or an import |
| Must never 7 | outbound-request logger; Playwright `org/no-outbound.spec` | activation, a post published, and a visit to every tab make no outbound request; only the two hosts appear in any suite |
| P5, Must never 9, F3 | PHPUnit `CheckJobTest` | every line of the F3 answer table: its stop reason, text and log entry; the last report unchanged; no staging row left |
| Must never 10 | large fixture, nightly | read, judging and import batches stay inside §10 at 30,000 rows |
| F1 | PHPUnit `PeriodsTest`, `RuleTest` | the period dates; the filters change the three numbers |
| F6 | PHPUnit `Import/CsvReaderTest`, `ImportJobTest`; Playwright `import.spec` | the F6 criteria and every refusal; no file left behind |
| F7 | Playwright `screen.spec`, `permissions.spec`; PHPUnit `StatusTest`, `RestTest`, `CliTest` | tabs, filter, search, Ignore, Cancel; the status-header table; 400, 401, 403 and 409 answers; exit codes |
| §11 | PHPUnit multisite group `MultisiteTest` | two sites keep separate keys, tables, switches and reports; a new site gets its table; an older site gets it on first use; a deleted site leaves nothing |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty after uninstall; the Google key is gone even with "Keep data" |
| F8 (v0.2) | PHPUnit `HistoryTest` (the entry, the cap of 10, newest first, the Change rule, bad entries, no URL in an entry, a report without `history`), `CliTest`; Playwright `history.spec` | the F8 criteria; failed and cancelled checks add nothing; the tab makes no query on the table and no request |
| F9 (v0.2) | PHPUnit `Export/CsvWriterTest` (columns, nulls, the formula guard), `DownloadTest` (the order of checks and their codes, the filter, the header-only file, 31 queries at 31,000 rows); Playwright `download.spec` | the F9 criteria; the file equals `wp performant-decay list --format=csv` for the same rows; no write, no request, no email |
| Must never 7, 8 (v0.2) | outbound-request logger; PHPUnit `DownloadTest`, `StringsTest` | a download and a visit to the History tab make no request; no file or tab text holds the key or the account's address |
| §10 (v0.2) | PHPUnit budget tests on `perfdecay_report` size and the tab's queries; nightly 31,000-row download | the three v0.2 lines of §10 |

Edge cases to test, each with its expected result: a site in a subdirectory (rows outside the home path are skipped); a home URL on `www` with rows on the bare domain (skipped and counted); the same path as `http` and `https` (two pages, each judged alone); a URL with a fragment or a query string (stored as given; matched to its post without them); a URL with non-ASCII characters (stored as given); a property with no data a year ago (`has_year` false, no `declining` or `slow`, the green header's extra sentence); a response of exactly 500 rows followed by an empty one (two requests, the period not cut); a page whose post was trashed since the last report (shown as `other`, no Edit link); clicks returned as `61.0` (stored as 61); a token that expires between two requests (renewed, the check completes); a check started while an import runs (409); an export with a byte-order mark and one with CRLF line ends (both read); the job runner on Action Scheduler and on plain WP-Cron (the same report).

## 13. Privacy, security and outside connections

- **External requests**, each started by the owner (STANDARDS N4) and listed in the readme's "External services" section with what is sent:
  - *Google*, only for these actions of the owner: saving their key, Retry and picking a property (`www.googleapis.com`, the list of properties); Check now, `wp performant-decay check`, and the weekly check once they have switched it on (`www.googleapis.com`, the Search Analytics query); and, before any of them when the cached token is older than 55 minutes, a signed token request (`oauth2.googleapis.com`). What is sent: the token request, the property's name and date ranges. What comes back: clicks, impressions and position per page of the owner's own site.
  - Nothing is ever sent to us. There is no account with us, no card and no email address collected anywhere in the plugin.
- **v0.2:** no new outside connection, no new request and no new data. The history is counts of the owner's own report; the CSV goes only to the browser of the signed-in owner who pressed the button, and is never stored on the server. The readme's "External services" section is unchanged.
- **Email:** the one message of F5 goes through the site's own `wp_mail()` to the site's administration address, only after the owner switched it on. It holds page titles, URLs and counts. No address is stored by the plugin.
- **Personal data:** none stored. The rows are the site's own URLs with totals from Search Console; no search queries, no visitors. The service account's address identifies a machine account. No exporter or eraser is needed. `Lifecycle` registers privacy-policy text (CORE C13) naming Google as the outside service the owner may connect.
- **Security beyond STANDARDS §3:** the Google key is a secret (§3.6): autoload off, write-only in the UI and REST, masked everywhere, deleted on Disconnect and always on uninstall. The token endpoint and API host are constants, so an uploaded file cannot point the plugin at another server. Uploaded JSON is capped at 16 KB and parsed with `json_decode`. An uploaded export is capped at 2 MB, checked before it is saved, stored under a random name in the plugin's own uploads folder, read as text with `fgetcsv` only, never included or executed, and deleted when its job ends. URLs from Google or from a file are escaped on output and never requested.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the table (or, when a kept table exists, runs its migrations from the kept `perfdecay_db_version`) and sets `perfdecay_db_version` (failure shows on our screen, never a fatal). Makes no request and shows no notice. On a fresh install it schedules nothing. On reactivation, when `perfdecay_weekly` is on and the site is connected, it schedules the weekly event as F5 does when the switch is turned on; nothing else.
- **Upgrade:** versioned, idempotent migrations keyed on `perfdecay_db_version` (CORE C12); v0.1 is the first version.
- **v0.2:** upgrading from v0.1 runs no migration and changes no stored value; the history starts with the first report made afterwards (F8). Downgrading to a build without F8 leaves the extra `history` key in the report, which v0.1 ignores.
- **Deactivate:** stops a running job (its staging rows and any import file are deleted) and removes the weekly event. Keeps the table, the report, the log, the switches and the key. Reactivation is as Activate says.
- **Uninstall:** drops the table, the event log, every option and transient, the scheduled event and the uploads folder. With "Keep data" ticked, the table, `perfdecay_report`, `perfdecay_db_version` and the log stay; the Google key is deleted regardless.
- **Multisite:** as §11. Network deactivation walks the network's sites 100 at a time and does on each what Deactivate says. Uninstall walks all the sites in pages of 100, without a time guard. For a network too large to finish that way, the readme says to run `wp performant-decay cleanup --network` first: it does for each site what uninstall does (honouring that site's "Keep data"), then sets the network option `perfdecay_cleaned`. While that option is set, no table is created on any site, our screen shows only "This plugin's data was removed so it can be deleted. Delete the plugin, or deactivate and activate it again to start over.", and uninstall skips the walk; uninstall deletes the option, and activating the plugin again clears it.

## 15. Open questions

1. **The layout of Search Console's export.** *Answered for English on 2026-12-24 from a recorded export (`tests/fixtures/decay-lab/exports/`): F6's nine columns, newer range first, in a file named `Pages.csv`.* Still open: whether another interface language writes decimals with a comma. The headings are not read, so their language doesn't matter. *Checked with a second recording before release; until then a number written with a comma counts as a bad line.*
2. **How Google signals a used-up quota on `searchAnalytics/query`, and a switched-off API on the `sites` list:** the status codes and the error reason strings. Google's limits page says only that the caller gets a "quota exceeded" error; the reasons `SERVICE_DISABLED` and `accessNotConfigured` in F2 step 4 are Google's usual wording, not read from a recorded answer. *Read from recorded responses before the F2 messages and the F3 answer table are built; until then 429, and a 403 whose text contains "quota" or "rate", are treated alike, and a 403 without a known reason shows the "can't see" message.* *2026-12-24: not recorded; the interim rule above stays.*
3. **Whether the `page` dimension returns URLs with fragments or query strings for a WordPress site, and how often.** v0.1 stores them as separate pages. *Checked on recorded responses in milestone 2; if they are common, merging them is a later issue.* *2026-12-24: 0 of 20 page rows of a property we own (not a WordPress site) had a fragment or a query string. No WordPress property has been read yet, so v0.1 keeps storing them as separate pages. The shape of the answer is in `tests/fixtures/decay-lab/sets/recorded-page-excerpt.json`.*
4. **That a service account added as a Restricted user can call `searchAnalytics/query`.** Google's help says a Restricted user can view the Performance report; the API's own page lists only the scope. *Confirmed against a real property before the F2 instructions are written.* *2026-12-24: an Owner can; Restricted is still unread.*
5. **The guide addresses for `Hints::GUIDES`.** Until a guide exists its key shows no link.
6. **Whether the spreadsheet programs owners use read the download's UTF-8 correctly with and without a byte-order mark** (F9). *Checked by opening the file with non-ASCII URLs in the programs we can reach before v0.2 is released; until then the file starts with the mark, which F6 also accepts on the way in.*

## 16. Sources

Read on 2026-12-19. Where the copy served that day was older, its date is given as "page copy of".

- Search Analytics query (the address; scopes `webmasters.readonly` or `webmasters`; dates in Pacific time, both ends inclusive; `type` default `web`; `rowLimit` 1 to 25,000, default 1,000; `startRow` for paging; `dataState` omitted or `final` means final data only; rows sorted by clicks, descending; the API "does not guarantee to return all data rows but rather top ones"): https://developers.google.com/webmaster-tools/v1/searchanalytics/query (page copy of 2026-12-19).
- Search Analytics limits (1,200 queries a minute per site and per user; short-term load in 10-minute chunks, after which to wait 15 minutes; grouping by page and long date ranges cost more; exceeding a limit gives a "quota exceeded" error): https://developers.google.com/webmaster-tools/limits?hl=nl (page copy of 2026-12-19; the page is in English).
- Data "typically available after 2-3 days"; find the latest day by querying the past 10 days grouped by date; page with `startRow` until a response has no rows; at most 50,000 rows a day per search type: https://developers.google.com/webmaster-tools/v1/how-tos/all-your-data (page copy of 2026-12-18).
- "collected data should be available in 2-3 days"; a new site "can take up to a week"; daily data in California time: https://support.google.com/webmasters/answer/96568 (page copy of 2026-12-08).
- Causes of a drop, "Seasonality and changing interests" among them; "Last 16 months"; compare with the previous period or year over year; order pages by "Clicks Difference"; small fluctuations in position "can happen at any time"; changes can take days or months to show: https://developers.google.cn/search/docs/monitor-debug/debugging-search-traffic-drops?hl=en (the English page of Google Search Central, last updated 2025-12-10; read 2026-12-19).
- Each unique URL in a search result is counted separately when data is grouped by page: https://support.google.com/webmasters/answer/17011364 (page copy of 2026-12-18). Page data goes to the canonical URL, and anonymized queries are left out of query tables, so a breakdown by query adds up to less than the page's total: https://support.google.com/webmasters/answer/17011259 (page copy of 2026-12-16).
- Exports as Google Sheets, Excel or CSV; "Data is truncated to 1,000 rows"; the number and structure of tables "varies by report": https://support.google.com/webmasters/answer/12919797 (page copy of 2026-12-19).
- Permission levels; a Restricted user can view the Performance report; adding a user under Settings → Users and permissions: https://support.google.com/webmasters/answer/7687615 (page copy of 2026-12-18).
- An app that asks for sensitive scopes without verification is "limited to 100 new users until it is verified": https://support.google.com/cloud/answer/7454865 (page copy of 2026-12-19). Why v0.1 connects with the owner's own key.
- The difference of two independent Poisson counts has variance μ₁ + μ₂ (the Skellam distribution): https://en.wikipedia.org/wiki/Skellam_distribution (page copy of 2026-09-04). 99.73% of a normal distribution lies within three standard deviations, so about 0.13% lies beyond three on one side: https://en.wikipedia.org/wiki/68%E2%80%9395%E2%80%9399.7_rule (page copy of 2026-09-04). At an average of 10, the normal approximation to a Poisson count has a largest error of 0.083, or 0.021 with a continuity correction: https://www.johndcook.com/normal_approx_to_poisson.html (read 2026-12-19). Clicks come in bursts and vary more than this model, which is why the rule also asks for a 20% fall and a floor of 10.
- "flag any pages that have dropped more than 20% in traffic year-over-year"; compare the last 3 months with the same period a year earlier: https://ahrefs.com/blog/content-decay/ (page copy of 2026-12-18).
- "Not every traffic drop is a content problem"; kinds of decay read from clicks, impressions and position together; one-week fluctuations don't qualify; year-over-year comparisons "cancel out seasonality" (July 20, 2026): https://martech.org/before-you-refresh-that-page-run-this-test/ (page copy of 2026-12-18).
- Two 28-day windows that "Both start on a Thursday", joined by URL, a page missing from one counted as 0, no minimum clicks (November 2026): https://flaviocopes.com/apps/tutorials/find-pages-that-lost-google-clicks/ (read 2026-12-19).
- A weekly workflow comparing the last 7 days with the previous 28, flagging at 15%, 30% and 50% falls, with no minimum clicks: https://n8n.io/workflows/13838-detect-content-decay-from-google-search-console-and-alert-via-slack-and-email/ (page copy of 2026-12-19).
- WordPress's `weekly` schedule, added in 5.4.0: https://developer.wordpress.org/reference/functions/wp_get_schedules/ (page copy of 2026-12-02).
- Rank Math SEO: https://wordpress.org/plugins/seo-by-rank-math/ (version 1.0.285, installs, ratings by star, the PRO list, the `oauth.rankmath.com` connector in its External services section; page copy of 2026-12-19); https://rankmath.com/kb/analytics/ (read 2026-12-19); https://rankmath.com/kb/seo-email-reporting/ (page copy of 2026-12-18).
- Site Kit by Google: https://wordpress.org/plugins/google-site-kit/ (version 1.194.0, installs, ratings by star, description; page copy of 2026-12-19); the support topic "Data Error in Search Console", September 2020, resolved: https://wordpress.org/support/topic/data-error-in-search-console-8/ (page copy of 2026-11-01).
- SEO Repair Kit: https://wordpress.org/plugins/seo-repair-kit/ (version 2.1.15, installs, ratings, KeyTrack and its Site Kit requirement, the weekly summary "enabled by default"; read 2026-12-19).
- Search Console: https://wordpress.org/plugins/search-console (version 3.1.3, installs, ratings by star, tested-up-to warning, features, the FAQ on de-authorisation; read 2026-12-19).
- N.C Decay Scanner: https://wordpress.org/plugins/nc-decay-scanner/ (version 1.0.3, the free feature list, the hosted N.C Connect service and what it receives, the paid add-on; page copy of 2026-11-11). Stalemender: https://wordpress.org/plugins/stalemender/ (version 1.1.0; page copy of 2026-12-11). NicheTriage: https://wordpress.org/plugins/nichetriage/ (version 1.0.1, the export upload with no Google account, the 5 latest imports; read 2026-12-19 through https://wordpress.org/plugins/?p=410299). Search Engine Insights for Google Search Console: https://wordpress.org/plugins/search-engine-insights/ (version 2.6.5, 2,000+ installs, features; read 2026-12-19).
- The `content-decay` tag (eight plugins, each with fewer than 10 active installations): https://fon.wordpress.org/plugins/tags/content-decay/ (a locale copy of the same directory; read 2026-12-19).
- The category's low-star review ("Doesn't work") and the install figures of 2026-12-06: factory `research/performant-content-decay-alerts.md`. The review was not re-read on 2026-12-19.
