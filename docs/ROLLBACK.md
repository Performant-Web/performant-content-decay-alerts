# Rolling back Performant Content Decay Alerts

This note is for a site owner or support person who needs to undo an install or an update. Every claim here is checked against the code it names (`src/Lifecycle.php`, `src/Core/Jobs.php`, `src/Core/Events.php`, `src/Google/Credentials.php`, `src/Google/Token.php`, `src/Schedule.php`, `uninstall.php`).

## Going back to the previous zip

Version 0.1.0 is the first release, so there is no earlier version to go back to. For 0.1.0, going back means deactivating and deleting the plugin (see "Removing it" below).

For a later release:

1. Keep the zip of the version you want back, from its release page.
2. Deactivate the current version: Plugins → Deactivate. This stops a check or import that is running and removes the weekly event (see "What deactivating does").
3. Delete the current version: Plugins → Delete. In WordPress, deleting a plugin runs its uninstall, so the rows in "What is left behind" are removed. Turn "Keep data" on first if you want the table and the report kept. Either way the switches and the Google key are removed, so the key must be pasted again after the rollback.
4. Install the old zip: Plugins → Add New → Upload Plugin, or `wp plugin install <file>.zip --activate`.
5. Open Tools → Content Decay. With "Keep data" on, the report is shown; tick the two switches again if you want them, and paste the key on the Connection tab.

Check the release notes before going back across a version that changed the table. The plugin keeps its table version in `perfdecay_db_version`.

## What deactivating does

Deactivation runs on the current site only (on a network, each site, 100 at a time):

- Removes the weekly check (`perfdecay_weekly_check`), so no weekly check or email runs while the plugin is deactivated.
- Stops a running check or import. Its staging rows and any import file (`import-*.csv` in the plugin's uploads folder) are deleted.
- Keeps the table, the report, the log, both switches (`perfdecay_weekly`, `perfdecay_email`) and the Google key. Activating again reschedules the weekly check when the switch is on and the site is connected.
- Does not delete the cached Google access token (a transient, `perfdecay_google_token`); it expires on its own after 55 minutes.

Deactivation makes no request to Google and sends nothing.

## What is left behind

Uninstalling (Plugins → Delete) on a single site:

| Item | Where | With "Keep data" off | With "Keep data" on |
| --- | --- | --- | --- |
| Pages table | `{prefix}perfdecay_pages` | dropped | kept |
| Report | option `perfdecay_report` | deleted | kept |
| Event log | option `perfdecay_log` | deleted | kept |
| Table version | option `perfdecay_db_version` | deleted | kept |
| Weekly and email switches | options `perfdecay_weekly`, `perfdecay_email` | deleted | deleted |
| Keep data switch | option `perfdecay_keep_data` | deleted | deleted |
| Connection state | option `perfdecay_state` | deleted | deleted |
| Google property | option `perfdecay_google_property` | deleted | deleted |
| Google key | option `perfdecay_google_key` | deleted | deleted, always |
| Running-job records | options `perfdecay_job`, `perfdecay_job_lock`, `perfdecay_job_cancel` | deleted | deleted |
| Access token | transient `perfdecay_google_token` | deleted | deleted |
| Weekly event | cron hook `perfdecay_weekly_check` | removed | removed |
| Queued batches | Action Scheduler and cron hook `perfdecay_job_batch`, group `perfdecay` | removed | removed |
| Import files | the plugin's folder in the uploads folder | deleted | deleted |

"Keep data" is a switch on the Connection tab. The Google key is deleted in every case, so a kept site needs its key pasted again.

On a multisite network, uninstall repeats this for each site, 100 sites at a time. Before deleting a large network, run `wp performant-decay cleanup --network` first: it does what uninstall does for each site (honouring that site's "Keep data"), then sets the network option `perfdecay_cleaned`. While that option is set, the plugin creates no table and its screen says its data was removed; deleting the plugin then finishes the job.

The plugin does not store personal data or visitor data (see the privacy text under Tools → Privacy). It keeps no copy of the emails it sent.

## Removing it

Use Plugins → Delete for a single site, after deciding on "Keep data". To remove the plugin without keeping anything, turn "Keep data" off first, then delete. To keep the report for a later install, turn it on first.

If the plugin files are gone but the database rows remain (for example after a manual file removal), reinstall the same version, activate it, and then delete it with "Keep data" off.

## Checking the result

- `wp option list --search='perfdecay_%'` lists the options still in the database. After an uninstall with "Keep data" off, it should be empty.
- `wp db query "SHOW TABLES LIKE '%perfdecay_pages'"` shows whether the table is still there.
- `wp cron event list | grep perfdecay` shows whether the weekly event is still scheduled.
