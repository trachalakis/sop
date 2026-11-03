# The back-office Timesheets page (B11) — design

**Date:** 2026-11-03 · **Design file:** `design/08-back-office/B11 - Timesheets/BOTimesheets.dc.html` (laptop,
its own subfolder with `support.js` + `vendor/` — a React export, a REFERENCE mockup per its README, replicate
values not markup) · **Owner's instruction:** "just use the design file" (opted out of brainstorming; the calls
below are mine, marked, for the owner to check while reading).

One month of one employee, day by day, hours and pay, where a manager **corrects** recorded shifts — fixes a
time, adds a missed shift, removes a wrong one — with the correction kept on the entry. It is the redesign of the
legacy per-employee scans screen and the long-deferred "the manager repairs it in the back office" tooling every
earlier sub-project pointed at.

## 0. What exists, verified on this install (2026-11-03)

- **`scans`** is the payroll record: `check_in`/`check_out` **`timestamptz`** (mapped `datetimetz` since the Hours
  app — offsets travel both ways), `hourly_rate` double (snapshotted at check-in), `user_id` (FK), `roles`
  jsonb (snapshotted role names). **No audit columns** — nothing records who changed an entry, why, or its
  original value. `Scan::getMinutes(?$now)` (whole days; **0 when `isUnaccountable()`** = inverted or
  ends-in-future), `getSalary(?$now)`, `isInverted()`, `endsInFuture($now)` all exist (Hours app, 2026-11-03).
- **Manager edits already exist, in legacy form**: `/admin/scans/user` (`Admin\UserScans` + `user_scans.twig` —
  the per-employee month view, and **the owner's WIP file they said a future design would replace: this is it**),
  plus `/admin/scans/create|update|delete` (`CreateScan`/`UpdateScan`/`DeleteScan`). So writing scans by hand is
  proven capability; this page gives it a real UI and the audit trail the raw forms never had.
- **The one guarded write path** into scans is the employee toggle (`HoursSupport::write()`,
  `pg_advisory_xact_lock(20261103, userId)`); the Task-3 review explicitly left "admin writers bypass the lock"
  to **this** project.
- Pay across the app is **Σ per-scan `getSalary()`** (snapshotted rates), never current-rate × hours —
  `ScansReportService`, the Hours app, the legacy admin actions all do this.
- `ScansRepository::findUserScans(User, DatePeriod)` filters `check_in ∈ [start, end)` (the midnight rule: a
  shift belongs to its check-in day). `users` has **no hire date and no stored weekly days-off**.
- The back-office pattern: a Vue island on `bo_skeleton.twig` with props = a `…::payload()` the page and every
  write answer; routes under `/admin/api/<section>`; `JsonResponse::ok/error`; `X-Requested-With` on writes;
  Greek via `|_` / `messages/el.js`; a `user_permissions` row per path; `Europe/Athens` for every "now".

## 0.1 Goals, non-goals, anti-goals

**Goals:** a manager opens an employee's month, sees every day's shifts with hours and pay, spots the entries
that need attention (forgotten check-out, absurd length), and fixes them — edit a time, add a shift, delete
one — each correction stamped with who, when and why, keeping the original value visible. **Non-goals:** the
employee's own view (the Hours app owns that); approving/locking a month for payroll (no such concept today);
the all-employees legacy `/admin/scans` list and its raw create/update/delete forms (left as they are, out of
scope); weekly-days-off rostering, hire dates, Sunday/night/overtime rates (the footer says pay is gross at the
Staff rate, nothing more). **Anti-goals:** a payroll edit with no trace of who made it (hence the audit columns);
a manager edit racing the employee's live toggle into a corrupt double state (hence the shared advisory lock);
showing money the rows cannot back (every figure sums `getSalary()`; an unaccountable or open entry shows €0).

## 1. Decisions

### 1.1 Where it lives, and what it retires

`/admin/timesheets?person=&month=` is the Vue section `frontend/src/admin/sections/timesheets/` (action
`Admin\Timesheets`, props = `Api\Timesheets\ListTimesheet::payload($person, $month)`). Sidebar: a **Timesheets**
entry under Staff (my call: it reads staff hours; the `activeNavLink` and icon are the builder's). **Retires**
`Admin\UserScans` + `user_scans.twig` (the owner's WIP — this replaces it); `/admin/scans/user` **302s** to
`/admin/timesheets`. The other legacy scans endpoints (`/admin/scans`, `…/create|update|delete`) are **left
untouched** — out of scope, and nothing here depends on them.

### 1.2 The month, a person at a time

The payload for one person + one month: the **roster** (every active person with their month hours, pay and a
flag count, for the left list), the **selected person** (name, role, current rate, and — my call, since there is
no hire date — "since" derived from their earliest scan; **"off on Mondays" is dropped**, no days-off data), the
**days** (each with its shifts), **KPIs** (days worked, hours, pay, needs-a-look count), the **issues** list
(the flagged entries), and `serverNow`. Months: the trailing **3** (the design's three; matches the Hours app's
3-month detail retention). A garbled `?month=`/`?person=` opens the current month / the first person, never a
422 (the Reports precedent). Timestamps ISO-8601 with offset.

### 1.3 Hours, pay and flags (from the rows, via the fixed entity)

- **Pay = Σ `getSalary($now)`** at snapshotted rates; the KPI's "at €X/h" shows the person's **current** rate as
  context only. The running total excludes open shifts.
- A shift's **minutes/pay** come from `getMinutes($now)`. **Flags**, per entry: *no check-out* (open & not
  today — counts as 0 hours/0 pay); *on shift now* (open & the check-in is today — hours tick, not yet
  "needs a look"); *over 12h* (> 720 min); *under 1h* (< 60 min); *changed* / *added* / *deleted-restored* from
  the audit columns. An **inverted or future** entry is already €0 via `isUnaccountable()` and shows a "wrong
  recording" flag. "Needs a look" counts no-check-out + over-12h + under-1h (the design's rule).
- Which day a shift is on: its **check-in** date; a cross-midnight check-out stays there and shows "+1".

### 1.4 The edit model — new audit columns, one migration (my call, from the design's trail)

The design shows, per surviving entry, "Changed by Sofia · reason · was 17:00 → 23:55" and "Added by …", and the
dialog shows "as the clock recorded it". Nothing stores that today, so `scans` gains (migration, **before** the
code, nullable, the repo's normal order):

- `original_check_in` / `original_check_out` `timestamptz` NULL — the clock's values, captured **once** the first
  time an entry is edited (so "was …" survives further edits); NULL means never edited.
- `edited_by` varchar(64) NULL, `edited_at` timestamptz NULL, `edit_reason` varchar(255) NULL — the last
  correction's who/when/why (the session user's full name, like `created_by` elsewhere; reason optional).
- `added_by` varchar(64) NULL — set when the entry was **created by hand** here (the design's "Added by …"),
  NULL for a clock entry.

`Scan` gains `applyEdit(DateTimeInterface $in, ?DateTimeInterface $out, string $by, ?string $reason, DateTimeInterface $at)`
(captures the originals on first call, sets check_in/out and the edit stamps) and `markAddedByHand(string $by)`;
the serializer reads the stamps for the trail. **Delete is a hard delete** (my call: it matches the legacy
`DeleteScan` and the design, which removes the entry from view entirely; the design shows no deleted-entry
trail, and a branch-wide soft-delete filter on every scans reader is scope this does not need) — the toast says
it came off the month.

### 1.5 The one write door, under the employee's lock

`Api\Timesheets\TimesheetWriter` (one door, the `HoursSupport::write()` pattern): a transaction that takes
**`pg_advisory_xact_lock(20261103, <the edited person's id>)`** — the **same key the toggle uses** — so a manager
edit and the employee's live toggle serialise instead of interleaving. Every write prunes nothing (retention is
the creation paths' job) and answers the refreshed `ListTimesheet::payload()`.

- `POST /admin/api/timesheets/{personId}/entries` (add): body `{date, checkIn, checkOut|null}` → a new scan on
  that date, `hourly_rate` snapshotted from the person's **current** rate (my call: a hand-added shift has no
  historical rate to recover; the audit shows it was added by hand), roles snapshotted from the person's current
  roles, `added_by` = the session user. Validated as below.
- `PUT /admin/api/timesheets/entries/{scanId}` (edit): body `{checkIn, checkOut|null, reason?}` → `applyEdit(...)`.
- `DELETE /admin/api/timesheets/entries/{scanId}`: hard delete.
- **Validation (server is the authority; the client previews with the same rules):** a time must parse to a real
  `HH:MM`; `checkOut` empty ⇒ open (counts 0, or "on shift" if today); the entry must **not overlap** another of
  that person's shifts on the same day (409 `conflict`, naming the clash); a span **> 16 h** is a hard **422**
  ("check the times"); **> 12 h / < 1 h** are allowed but stay flagged; a check-out `≤` check-in means **+1 day**
  (crosses midnight). `{scanId}` must belong to a real scan (404); the edited person must exist and be loadable.
- Both times are built in **`Europe/Athens`** and stored on the scan's date (the Hours-app write-zone rule).

### 1.6 The screen (replicate the design's values, Greek copy)

Left: the roster list (avatar initials, name, role, month hours + pay, a "N to check" flag). Main: the selected
person's header (name, role, rate, "since"), four KPI tiles, the "needs a look" banner listing flagged entries
(each opens its edit dialog), a day-bar chart (hover a bar → that day's hours/pay; purely presentational, from
the days), the **day-by-day table** (day · in → out · hours · pay · flag chips · a per-row Edit; a day-off row
offers "Add a shift"; an "only the entries that need a look" filter), and the month total. The **edit dialog**:
in/out text inputs with ±15-min nudge buttons, an optional reason, a live hours/pay preview, the validation
messages, the audit trail ("as the clock recorded it", "last changed by … on …"), Save, and Delete behind a
confirm. The footer states pay is gross at the Staff rate.

## 2. Testable claims

1. Month pay = Σ `getSalary()` across a rate change (three distinct rates: two snapshots + current).
2. An open past entry counts 0 hours/0 pay and flags "no check-out"; an open entry whose check-in is today shows
   ticking hours and does **not** count as "needs a look".
3. Over-12h flags and counts in "needs a look"; under-1h likewise; an inverted/future entry shows €0 and a
   "wrong recording" flag (both sides of each threshold).
4. An edit captures the originals the **first** time only, so two successive edits still show the clock's "was";
   `edited_by`/`at`/`reason` hold the latest; `applyEdit` on an already-edited entry does not overwrite the
   originals.
5. An add creates a scan on the given date with the **current** rate + roles snapshotted and `added_by` set; a
   delete removes it and the month total drops by its pay.
6. A manager edit and a concurrent employee toggle on the **same person** serialise on the advisory lock (SQL
   pin); edits on **different** people do not wait on each other.
7. Overlap → 409 naming the clash; > 16 h → 422; a check-out ≤ check-in stores as +1 day; an unparseable time →
   422; none of these writes anything (row unchanged).
8. The payload never shows a person who is not active in the roster, and `?person=`/`?month=` outside the window
   open the defaults, never 422. (Review-focus: a person with **zero** scans in the month renders cleanly.)
9. `/admin/scans/user` 302s to `/admin/timesheets`; `UserScans` and `user_scans.twig` are gone (404 for the
   action's verbs that no longer exist).
10. The permissions migration inserts `/admin/timesheets` and `admin/api/timesheets` with the roles the legacy
    `/admin/scans/user` row allowed (if none, both roleless and the page is webmaster-only until the Staff matrix
    grants it — and the script says so).

## 3. Deploy order

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_scan_edit_audit_columns.php` — **before** the code (nullable columns, the entity
   maps them); `--dry-run`, idempotent.
3. `ddev exec php migrations/add_api_permissions_for_timesheets.php`.
4. `ddev exec php migrations/sync_po_strings.php` (the sidebar's new literal).

## 4. Left to the builder

The `ListTimesheet::payload()` shape (follow the design's returned object — roster, who, kpis, issues, days,
bars; drop the bar chart's data to what the days already give); the time-parse helper (the design's `parse()` —
"17:05"/"1705"/"5" → minutes — is the client's; the server takes `HH:MM` or minutes and says which it wants); the
exact sidebar wording/icon and `activeNavLink`; whether the roster shows inactive people (default **active
only**, claim 8); Greek copy beyond the few literals quoted here; the day-bar as a presentational component;
whether "since"-from-earliest-scan is worth a query or dropped if it costs one (builder's call — it is cosmetic).
