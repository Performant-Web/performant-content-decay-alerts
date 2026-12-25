# Release read: v0.1 against SPEC

Commit read: `050fda4` (main, 2026-12-25). Issue #128.

This file records what was checked, how, and what was not. "Proof" names the test SPEC §12 assigns to the line; a test marked *(§12)* was matched to the SPEC table and the repo's test file names, not re-read line by line in this pass. `bin/check --gate` runs them all.

## What was checked

### Security look (read of `src/`, `uninstall.php`, main file)
- **Routes.** Every route in `src/Rest.php` is registered through one helper (`Rest::route`) whose `permission_callback` is `current_user_can( Admin\Screen::capability() )`. The REST cookie nonce covers the logged-in browser. Routes: `/google/key` (save, delete), `/google/properties`, `/google/property`, `/check`, `/import`, `/check/cancel`, `/status`, `/settings`, `/pages/ignore`.
- **Form handlers.** A grep for `$_POST`, `$_REQUEST`, `admin_post`, `wp_ajax` and `wp_verify_nonce` in `src/` finds none. The admin screen reads only `$_GET` (tab, filter, search; unslashed, marked read-only) and changes data only through REST. The only other superglobal is `$_SERVER['SERVER_SOFTWARE']`, sanitised.
- **Uploads.** The import file comes in through `$request->get_file_params()` in `Rest::import` (SPEC §13 limits: 2 MB, random name, deleted after the job).
- **SQL.** Every query in `src/` goes through `$wpdb->prepare` (with `%i` for table and column names); the places that build a string from prepared parts carry a phpcs note.
- **Output.** `src/Admin/` has 68 `esc_*` / `wp_kses*` calls.
- **Uninstall.** `uninstall.php` checks `WP_UNINSTALL_PLUGIN`, requires only `Requirements` and the autoloader, and walks sites through `Lifecycle::each_site` on multisite.
- **Not done:** a line-by-line read of every file for each SPEC flow, the WP-CLI commands (`src/Cli.php`) for capability/input handling (WP-CLI runs as the server user, so there is no capability check to find), and a read of multisite code beyond `uninstall.php`. The security specs (`tests/e2e/org/security.spec.ts`, `permissions.spec.ts`) cover routes and forms; they were not re-read.

### Used by hand
Dev stack on `most-common` (PHP 8.3, WordPress 7.2), Chrome driven by hand through devtools (not a Playwright script), the decay lab's `basic` set served by its mu-plugin (copied in for this session, removed after). The lab's service-account key is the test key from `tests/e2e/fixtures/test-key.php`. Batches of the check were run with WP-CLI, as `check.spec.ts` does, because loopback to `wp-cron.php` is not reliable in the sandbox.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate (fresh) | Active with no notice; screen shows "No report yet. Connect Search Console … Nothing is sent anywhere until you do." plus the three tabs. | Not opened. |
| Connect: paste key, Save key | Connection tab shows five numbered steps, the key box, a file chooser and the export upload. After Save: "Connected as decay-lab@decay-lab.iam.gserviceaccount.com to sc-domain:localhost." The key is not shown anywhere. | Not opened. |
| Check now | Progress line "Asking Google for the latest day with final data…" with a Cancel button. After the batches (6): green header "Report of December 25, 2026: 4 pages losing clicks, 3 steady, 1 too few clicks to judge." List order `/gone/`, `/guide-a/`, `/guide-b/`, `/new-post/`, as the lab table says. | List shows, per row, only the URL with View and Ignore; status, what changed and the numbers sit behind the row's ▾ toggle. The toggle opens a clean label/value list. Page is 390 px wide with no sideways scroll. |
| Losing clicks, All pages tabs | All pages: search box, Bulk actions, status filter, sortable Clicks and Clicks lost, 8 items. | All pages: search box and button stack and fit; same collapsed rows. |
| Ignore | Ignoring `/gone/` from All pages: header became "3 pages losing clicks", row stored as `status=ignored, ignored=1`; other seven rows unchanged. | Not done. |
| Check every week | Ticking it reloads the page and shows it ticked; the plugin's weekly event was scheduled and `perfdecay_weekly` = 1. The email box becomes usable and unticked. | Box and label fit on two lines. |
| Import (upload an export) | Screen seen (steps, file chooser, period choice, button). **Not run:** the browser tool here has no file upload. Covered by `import.spec.ts`, `ImportJobTest`, `CsvReaderTest` *(§12)*. | Not opened. |
| Deactivate, reactivate | Deactivate removed the weekly event and kept table, report, log, key and switches. Reactivation with the switch on and a connected key rescheduled the event. | n/a |
| Uninstall (`wp plugin uninstall --skip-delete`) | No `perfdecay_*` option, no table, no uploads folder left (the one remaining option was the lab's own). | n/a |

Console: the only error on any page was one `ERR_NAME_NOT_RESOLVED` (admin-bar avatar, no network). No notices or warnings were looked for in `debug.log` by hand; `bin/check` does that.

### Things seen (none a certain defect; no issue opened, no code changed)
1. At 1280 px the "What changed" column is narrow, so the hint and fix line (about 13 lines) make each flagged row very tall while Clicks, Clicks lost, Impressions and Position columns are mostly empty space.
2. At 390 px a closed row shows only the URL. Status and clicks lost are hidden until the row is opened (standard WordPress behaviour).
3. While a check runs on the Connection tab, the "Connected. Press Check now for the first report." header stays above the progress line until the page is reloaded.
4. One navigation in the browser to the All pages tab hit the tool's 10 s timeout once and loaded fine on reload; not reproduced, and the page was otherwise quick (about 0.05 s, 30 queries per Query Monitor).
5. Not seen: layout shift while loading, or content moving after load, on any screen opened.

## Must never (SPEC §6)

| # | Proof |
| --- | --- |
| 1 | `RuleTest`; seen: `/tiny/` reads "too few clicks to judge", not flagged (header "1 too few clicks to judge"). |
| 2 | `RuleTest` (the 226,981-case sweep); seen: `/seasonal/` stored as `dip`, absent from Losing clicks. |
| 3 | `Google/ClientTest`, outbound-request logger *(§12)*. |
| 4 | `StringsTest`, `HintsTest`; seen: hint text says "may". |
| 5 | `StringsTest` and the `bin/check` scan; read: no post-writing function was looked for by hand beyond grep for the REST routes above, which write only plugin options and the plugin table. |
| 6 | `EmailTest`; `fresh-install.spec` is named in SPEC §12 but not present in `tests/e2e/` at this commit (see "Gaps"). Seen: the email box starts unticked; no mail was sent in this session. |
| 7 | Outbound logger and `org/no-outbound.spec.ts`. Seen: activation and every tab opened before saving the key showed no connection step. |
| 8 | `Google/CredentialsTest`, `TokenTest`, `connect.spec`; seen: the key is not on the Connection tab after saving. |
| 9 | `CheckJobTest`; seen: the list changed in one step when the check ended. |
| 10 | Job runner and batches (`Core/Jobs`); the 30,000-row nightly check was not run here. |

## v0.1 scope and parity rows (SPEC §7 and §4)

| Row | Proof |
| --- | --- |
| The list, biggest loss first, Edit link | `check.spec`, `FinalizerTest`; seen at both widths. |
| Connect Google (own key, read-only) / Stalemender service-account row | `connect.spec`, `Google/*Test`; seen. |
| Check now / live scans | `check.spec`; seen. |
| One check a week / optional scheduled scans | `ScheduleTest`, `weekly.spec`; seen (switch, event). |
| Email when pages newly start losing clicks / alerts / weekly email off by default | `EmailTest`, `weekly.spec`; email box seen off. Mail itself not sent here. |
| Ignore a page | `check.spec`, `PagesTest`; seen. |
| Report from an uploaded export / NicheTriage row | `import.spec`, `ImportJobTest`, `CsvReaderTest`; screen seen, upload not run by hand. |
| WP-CLI, Copy diagnostics, Site Health info / WP-CLI and hooks row / CSV export from WP-CLI | `CliTest`, `CliImportTest`, `StatusTest`; "Copy diagnostics" seen closed on every screen. The WP-CLI output and Site Health page were not opened by hand. |
| Plain rule, ranked by clicks lost, impressions and position beside | `RuleTest`; seen (columns present). |
| Health summary (status header) | `StatusTest`; seen. |
| Queue with filters, search | `screen.spec`, `PagesQueryTest`; filter and search box seen, search not used by hand. |
| Last 28 days against the 28 before and a year earlier | `PeriodsTest`; seen: "28 days to December 17, 2026, against the 28 days before and the same 28 days a year earlier". |
| Per-page impressions and clicks | seen in the list. |
| Roles via `perfdecay_capability` | `permissions.spec`, `ScreenTest`; the filter exists in `Admin\Screen::capability()`. |
| Not-doing and later rows (priority bands, history, notes, AI, demo data, freshness score, dashboard widget) | Nothing of them found on any screen. |

## Gaps (not checked or not found)
- `fresh-install.spec` (SPEC §12, Must never 6 and 7) does not exist in `tests/e2e/`; `org/no-outbound.spec.ts` and `org/lifecycle.spec.ts` may cover part of it. Not confirmed.
- No Playwright script was written; the by-hand run used the browser tool directly. Screenshots were looked at but not saved to the repo.
- Import by hand, WP-CLI by hand, Site Health, the real email, a multisite site, a large report, and the other two dev images (oldest, newest) were not tried.
- Only the Losing clicks, All pages and Connection tabs were opened at 390 px in part (Losing clicks and All pages fully; Connection only at 1280 px).
