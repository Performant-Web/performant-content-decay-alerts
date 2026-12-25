# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, the table, `Rule`, `Periods`, `Finalizer`, `PageMatcher`, `Hints`, the decay lab's fixtures (§12), F1, and F4 with the status header of F7 shown from rows the tests seed. Milestone 2: F2 and F3 (the connection and the check). Milestone 3: F5 (the weekly check and the email), WP-CLI, Copy diagnostics, the multisite suite. Milestone 4: F6 (the import). Open question 1 touches milestone 4 only; questions 2 to 4 touch milestone 2; question 5 the hints' links. Milestone 4 can wait without holding up the first three.

**Then: v0.2** (SPEC §7 "v0.2 scope", and every **v0.2** row of the parity table in SPEC §4: F8 history and F9 Download CSV). v0.2 issues do not wait for v0.1's release (Mike, 2026-12-25), so they are queued beside the v0.1 milestones.

**v0.2 build order** (after v0.1 milestone 3, whose report, swap and WP-CLI they build on; Mike's rule that v0.2 doesn't wait for a release still holds, so work on a step starts as soon as the code it names exists):
1. `History` (the entry, the cap of 10, the Change rule) and its write at the swap in `perfdecay_report` (F8; needs F3 step 4 and F6's swap). No UI yet.
2. `Admin\HistoryTab` and the fourth tab, then the `history` WP-CLI command (F8; needs milestone 1's `Admin\Screen`).
3. `Export\CsvWriter` (F9; needs `Pages` list queries from milestone 1).
4. `Admin\Download` and the button on both list tabs, with the 31,000-row budget test (F9).
5. Open question 6 (the byte-order mark in spreadsheet programs), checked before v0.2 is released.

**Next:** feedback from the first users, then the rows of the parity table still marked **later**, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
