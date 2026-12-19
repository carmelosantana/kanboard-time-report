# Changelog

## 1.12.0 — Unreleased

- Agents can read time reports over MCP: the new `timereport_hours` tool returns the Time Report page's numbers for one project and date range. Needs McpServer 0.7.0.
- Replaying an upgrade no longer duplicates manual hours, reimports completions or clears newer cache entries.

## 1.11.0 — 2026-12-11

- List Time Report in Harbor's app launcher.
- Numeric columns were clipped on phones.
- Tidier form rows and user list.

## 1.10.0 — 2026-11-30

### Changed
- The description-sharing toggle and week-start preference use Harbor settings rows in Kanboard's Integrations forms.
- Reports and progress meters use Harbor 2.3.0 theme colors with standalone fallbacks. Report CSS and JavaScript load only on TimeReport routes, while the progress stylesheet remains available across Kanboard.

## 1.9.0 — 2026-11-30

### Changed
- AI summaries are attributed for Purser: the report summary and the per-row summaries carry their routing feature, the report's project (none when it spans several) and, for a task row, the task. The AiConnector recommendation asks for 1.7.0; AI Connector 1.4–1.6 still works, without Purser attribution.

## 1.8.0 — 2026-11-27

### Changed
- The AI summaries follow AI Connector's model routing: the report summary and the per-row summaries are two routable features, resolved for the report's project (or no project when the report spans several). The AI picker is AI Connector's shared one and posts `ai_profile`.
- AI Connector 1.4.0 or later is needed; with an older one the AI summaries stay hidden. The AiConnector recommendation asks for 1.4.0.

## 1.7.4 — 2026-11-25

### Security
- The report summary and the per-row summaries now count against AI Connector's AI limits: each AI request first passes its per-person hourly quota and longest-request cap, and a request past either is refused with the reason, before it reaches the provider.
- The AI summaries need AI Connector 1.3.0 or later; with an older one they stay hidden. The AiConnector recommendation asks for 1.3.0.

## 1.7.3 — 2026-11-25

### Security
- Dating undated time: members and custom roles date only the manual time they logged themselves, even on a subtask now assigned to them; project viewers are refused. Managers and admins still date everyone's.

## 1.7.2 — 2026-11-17

### Fixed
- CSV exports escape values that a spreadsheet would read as a formula.

## 1.7.1 — 2026-11-17

### Fixed
- **"Forbidden" after a report with an AI summary.** Changing users in the Users panel, or switching to "All users" in Edit filters, on a report that had a report-level AI summary answered Forbidden: the form values were read twice and the second read came back empty. They are now read once.

### Changed
- **One "Time Report" entry in the project ≡ menu.** "Generate report" and "Time Report" sat side by side and were hard to tell apart. The single entry opens the project's report for this month; change its range, breakdown or users with **Edit filters**. The header menu's "Time Report" still opens the report form.

## 1.7.0 — 2026-11-13

### Added
- **Date undated manual time from the report.** In the "Undated manual time" panel, tick tasks, choose a date and press **Apply date**: their undated time is reported on that day from then on. A project member can date their own subtasks; a project manager or admin can date anyone's.
- **Week start preference** on *My profile → Integrations*: Sunday (the default) or Monday. It drives the "This week" / "Last week" shortcuts and the per-week breakdown, and TimeInvoice's per-week lines follow it.

### Changed
- **Weeks now run Sunday to Saturday by default** (they ran Monday to Sunday). Choose Monday in the preference above to keep the old weeks.
- **"Undated manual time" moved below the report and is collapsed** to one line; click it to open the list.
- The date fields and the range shortcuts now use Kanboard's date format, the same one the calendar writes, so the calendar opens on the selected date. ISO dates are still accepted.

### Notes
- Per-week AI row summaries cached under Monday weeks are not reused for Sunday weeks; they are generated again on first open.

## 1.6.1 — 2026-11-12

### Fixed
- **Dating new manual time no longer takes hours out of an earlier period.** A task completed with only undated manual time is reported on its completion date. In 1.6.0, adding dated time to that task later switched that off, so the earlier period dropped to zero. The dated hours are now taken off the completed-task total instead: the earlier period keeps its hours and the new hours count once, on the day they were entered.
- **Two simultaneous edits to one subtask could log the same manual hours twice.** The ledger update now locks the subtask and runs in one transaction.
- A failure to update the ledger (a lock timeout, for example) no longer fails the subtask save; the ledger catches up on the next edit of that subtask.

### Changed
- The "Undated manual time" notice now says when that time is counted: once its task is completed, on the completion date, if the task has no timer-tracked time.

## 1.6.0 — 2026-11-12

### Added
- **Manual time is dated and counted.** Time typed into a subtask's "Time spent" field is now logged with who typed it and when (schema version 3, `timereport_manual_time`). It is counted on the day it was entered and only in reports whose range covers that day. Lowering the time takes it off the newest entry first.
- **Tracked / Manual / Total columns** on every breakdown, in the page, Markdown and CSV, with a total row on the page. "Manual" also holds the completed-task total used when a task has no dated time.
- Range shortcuts on both forms: This week, Last week, This month, Last month.
- The one-click project report uses the breakdown you last generated.
- Task rows link to the task.
- A generated report has its own address: it survives a refresh and can be bookmarked. A report-level AI summary is the exception — it is never reachable by a link, so opening one cannot spend AI credits.

### Changed
- **Reported totals now include dated manual time**, which was previously left out. TimeInvoice reads the same totals.
- The "Untracked subtask time" notice is now "Undated manual time" and lists only manual time that predates this version (it has no entry date, so no range can include it). Clear and re-enter it on the subtask to date it.
- A task with dated manual time is no longer also counted through its completed-task total.
- CSV breakdown columns are now `Label, Tracked, Manual, Hours, Tasks`.

### Fixed
- "Edit filters → Update" dropped a hand-picked user selection and the AI profile; the Users panel dropped the AI summary.
- A range with the dates reversed returned an empty report; the dates are now swapped.
- An empty range rendered an empty table; it now says no hours were logged.
- A `|` or line break in a task title broke the Markdown table.
- A refused CSV export redirected without saying why.
- The Copy button on a row summary was untranslated and said "Copied" even when the copy failed.
- The project list was loaded twice per page, one query per project; it is now one query.
- The "+AI" badge showed whenever AI was installed rather than when the report had an AI summary.

## 1.5.0 — 2026-10-07

### Added
- Progress on board cards: a subtask completion bar plus a thin time-vs-estimate meter (overrun shows in red), rendered through the `template:board:task:footer` hook. Replaces the third-party TaskProgressBar plugin.
- Project and milestone progress (core "is a milestone of" links) and XP with levels: completed subtask 10 XP, closed task 25 + 10 × complexity, level L at 50·L·(L−1). Agents' XP rolls into their owner's party total when the Agents plugin is installed.
- XP earned in range shown in the report's control bar, Markdown and CSV.
- Theme contract v1 (`docs/progress-contract.md`): `.tr-progress`, `.tr-track`, `.tr-level` with `data-tr-*` attributes. The pass track and level badge are emitted hidden for themes such as Battle Lobby.
- JSON-RPC: `getTaskProgress`, `getProjectProgress`, `getMilestoneProgress`, `getUserXp`, `getXpLeaderboard` (read-only, project-permission checked).
- Admins see a dismissible notice while TaskProgressBar is still installed; its bar is hidden so cards show one bar.

### Changed
- Schema version 2: `timereport_subtask_completions` (backfilled from timer ends or task dates) and `timereport_xp_cache`.

## 1.4.4 — 2026-09-21

### Fixed

- **AI summaries are now actually cached on MySQL and Postgres.** Cached summaries were written to `task_has_metadata` / `project_has_metadata`, whose `value` column is `VARCHAR(255)` on both engines — but a single cached entry serializes to over 500 characters, so every write failed with `SQLSTATE[22001]` ("Data too long for column 'value'", MySQL 1406) or truncated silently outside strict mode. Both caches now live in the plugin's own tables, added by a schema migration that runs automatically on upgrade. SQLite installs were unaffected.

### Changed

- **Day/week summaries are stored one row per entry** instead of one JSON map per project. This removes the read-modify-write of the whole map on every save, closes a lost-update window between concurrent requests, and retires the 200-entry cap that existed only to bound the single value — cached day/week summaries are no longer evicted.
- The superseded `timereport_ai_summary` and `timereport_ai_agg` metadata rows are deleted by the migration. They are a regenerable cache, nothing else reads them, and on MySQL most were truncated and unreadable.

## 1.4.3 — 2026-09-04

### Fixed

- **AI summaries now work with OpenAI (ChatGPT) profiles.** The summary JSON schema omitted `additionalProperties: false`, which OpenAI's strict Structured Outputs requires; OpenAI rejected the request with an HTTP 400 and the report showed *"The summary could not be generated."* The schema is now strict-mode compliant, so summaries generate on OpenAI as well as on the lenient providers (Anthropic, Ollama) where they already worked.

## 1.4.2 — 2026-08-29

### Fixed

- AI summary highlights that a model returned with a leading bullet marker (e.g. `- Shipped the API`) no longer render as a double bullet; the leading marker is stripped, and a bullet-only entry is dropped.

## 1.4.1 — 2026-08-28

### Fixed

- **Per-row summaries now honor the selected AI profile.** The per-row summary request never forwarded the chosen profile, so generation always used the default provider. The selected profile is now forwarded and used on a miss or **Regenerate**. The per-row cache stays keyed by row identity and content hash only — it is shared across profiles, so the last generation wins.
- **Day/week summaries composed over out-of-date work are now badged.** When a member task's cached summary was outdated and the aggregate had not been generated yet, the composed narrative could be returned without the **"may be outdated"** badge. Such aggregates are now flagged as outdated (and not cached as current) without any extra AI spend, and re-compose cleanly once the member summaries are regenerated.

### Changed

- **Faster CSV export.** The per-row **Summary** column now gathers each task's content a single time for the whole report instead of once per row, removing redundant queries on wide per-task exports. The CSV output is unchanged.

## 1.4.0 — 2026-08-28

### Added

- **Per-row AI summaries.** Each row of the per-day, per-week, and per-task breakdowns can be expanded to a narrative summary and highlights of the work it covers, so you can understand — and paste — the work behind any single day or task. Summaries load on demand, are cached (they survive across different reports), and carry a **"may be outdated"** badge with one-click **Regenerate** when the underlying work has changed since they were written.
- **The AI now sees the actual work.** Summaries are grounded in each task's completed **subtasks** (title and hours), a far stronger signal than the task title alone. Day/week summaries are composed from the cached per-task summaries.
- **Admin opt-in to send task descriptions** (Settings → Integrations, off by default). When on, each completed task's description is included in the data sent to the AI provider for richer summaries; flipping it correctly invalidates cached summaries. Comments are never sent.
- **Inline control bar** on the results page: a one-line summary of the current view with **Edit filters** to change project, date range, breakdown, scope, detail and AI options and regenerate in place — no round-trip through the form.
- **Generate all summaries** fills every visible row (cache-respecting, with progress), and **Copy as Markdown** now includes whatever per-row summaries are loaded. The CSV export gains a **Summary** column populated from cache.
- **Native datepicker** on the report form's date fields.

### Notes

- Per-row summaries apply to the day/week/task breakdowns; the *by user* and *total only* breakdowns keep a single report-level summary.
- The deduped hours/attribution and scope-denial behavior from 1.3.0 is unchanged.

## 1.3.0 — 2026-08-27

### Fixed

- **Hours logged by one person could be billed to another.** Kanboard stores a task's `time_spent` as the sum of *all* its subtasks' time, across every user and every period. The report treated that pool as the task owner's whenever the people who actually tracked the time were filtered out — so a task you merely owned could add someone else's hours to your report. Time is now attributed to whoever tracked it, and a task's own total is only ever used when nobody tracked time on it at all, in any period. Reports may show fewer hours than before; the earlier figures were overstated.
- **The untracked-time warning could report time that was in fact tracked.** A subtask's recorded time is a shared pool, but it was being compared against only one person's tracked hours — so when the person who logged the time was not the person the subtask was assigned to, the difference was reported as untracked. The comparison now uses every logger's tracked time.
- Unassigned tasks (no owner) no longer contribute their time to any user's report.

### Added

- Report on other users' hours: project managers and administrators can include any user who logged time in the project, then refine the set from a **Users** panel on the results page to bill everyone or a subset.
- New **By user** breakdown, grouping hours per person.
- Completed-task detail gains an **Assignee** column when the report covers more than one user; single-user reports are unchanged.

### Security

- Members and viewers keep the self-only report. A request to include others without permission narrows to your own hours and says so on the page, and a CSV export of such a request is refused rather than silently downloaded.

## 1.2.0 — 2026-08-23

- Added **Generate report** and **Time Report** links to each project's ≡ menu: "Generate report" jumps straight to that project's report for the current month grouped by task; "Time Report" opens the report form with the project pre-selected.
- The report form now accepts a `project_id` in the URL and pre-selects that project.

## 1.1.0 — 2026-08-22

- Show the day of week on report dates (e.g. `Mon 2026-08-10`) on-screen and in the Copy-as-Markdown output; the CSV export keeps bare ISO dates.
- Click (or press Enter/Space on) any hours value — the per-period rows, the completed-task rows, and the grand total — to copy it to the clipboard, with a brief flash and a "Copied ✓" badge, for quick single-value data entry.

## 1.0.0 — 2026-08-21

- Initial release: self-only consultant hours report for one project over a date range.
- Deduped hours union of subtask time entries and task-level time_spent.
- Breakdowns by day, week, task, or total; optional completed-task detail.
- Delivery: on-screen HTML, Copy-as-Markdown, CSV export.
- Optional AI narrative summary via AiConnector (degrades to fully manual when absent).
- Warn on-screen when a subtask has manually-entered time that isn't date-tracked (and so isn't counted), showing the untracked amount per task.
