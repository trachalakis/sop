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
entry under Staff (my call: it reads staff hours; the `activeNavLink` and icon are the builder's).

**Retires the entire legacy scans-write surface** — *a scope call the builder check forced, flagged for the
owner:* leaving any unaudited, unlocked writer of `scans` beside the new audited, locked one makes the audit a
lie (a legacy edit changes a time with no stamp, and this page then shows that already-changed value as the
clock's "original") and re-opens the toggle race. So `Admin\UserScans`, `CreateScan`, `UpdateScan`, `DeleteScan`
and the `scans.twig` list are deleted; `/admin/scans/user?id=&date=` and `/admin/scans` **302** to
`/admin/timesheets` (`id`→`person`, `date`→`month`); `user_scans.twig` (the owner's WIP, which this replaces)
goes with them. After this, the **only** writers of a `scans` check-in/out are the employee toggle and
`TimesheetWriter`, both under the lock. The all-employees overview the legacy list gave is now the roster (every
person, with month totals, one click from their month). Cost if wrong: the flat cross-person list is a click
deeper; a fast follow-up if the owner wants it back.

### 1.2 The month, a person at a time

The payload for one person + one month: the **roster** (every active person with their month hours, pay and a
flag count, for the left list), the **selected person** (name, role, current rate, and — my call, since there is
no hire date — "since" derived from their earliest scan; **"off on Mondays" is dropped**, no days-off data), the
**days** (each with its shifts), **KPIs** (days worked, hours, pay, needs-a-look count), the **issues** list
(the flagged entries), and `serverNow`. Months: **every month from the earliest scan to the current one** — *a correction to the draft's "trailing
3": the Hours app's 3-month limit is an employee convenience; the back office is the payroll system of record and
must reach all history.* The roster for a month is **everyone who has a scan in it, active or not** (a departed
employee still has a payslip for the months they worked); the current month defaults to active people. A garbled
`?month=`/`?person=` opens the current month / the first rostered person, never a 422 (the Reports precedent).
Timestamps ISO-8601 with offset.

### 1.3 Hours, pay and flags (from the rows, via the fixed entity)

- **Pay = Σ `getSalary($now)`** at snapshotted rates; the KPI's "at €X/h" shows the person's **current** rate as
  context only. The running total excludes open shifts.
- A shift's **minutes/pay** come from `getMinutes($now)`. **Flags**, per entry: *no check-out* (open & not
  today — counts as 0 hours/0 pay); *on shift now* (open & the check-in is today — hours tick, not yet
  "needs a look"); *over 12h* (> 720 min); *under 1h* (< 60 min); *changed* / *added* / *deleted-restored* from
  the audit columns. An **inverted or future** entry is already €0 via `isUnaccountable()` and shows a "wrong
  recording" flag. "Needs a look" counts no-check-out + over-12h + under-1h (the design's rule).
- Which day a shift is on: its **check-in** date; a cross-midnight check-out stays there and shows "+1".

### 1.4 The edit model — new audit columns, one migration (reconciled after the builder check)

The design shows, per surviving entry, "Changed by Sofia · reason · was 17:00 → 23:55" and "Added by …", and the
dialog shows "as the clock recorded it". Nothing stores that today, so `scans` gains (migration, **before** the
code, nullable, the repo's normal order):

- `original_check_in` / `original_check_out` `timestamptz` NULL — the clock's values, captured **once** the first
  time an entry is edited (so "was …" survives further edits); NULL means never edited.
- `edited_by` varchar(64) NULL, `edited_at` timestamptz NULL, `edit_reason` varchar(255) NULL — the last
  correction's who/when/why (the session user's full name, like `created_by` elsewhere; reason optional).
- `added_by` varchar(64) NULL — set when the entry was **created by hand** here (the design's "Added by …"),
  NULL for a clock entry.

- `deleted_at` timestamptz NULL, `deleted_by` varchar(64) NULL, `delete_reason` varchar(255) NULL — **delete
  is a soft delete.** *This reverses the draft's hard delete, which the builder rightly caught contradicting the
  anti-goal "no payroll edit without a trace": a hard-deleted row traces nothing.* A soft-deleted scan is
  excluded from every total and reader but retained, so a removed payslip entry can still be explained (and
  undone). The inline-audit columns are now trustworthy because §1.1 retired the only other writers.

`Scan` gains `applyEdit(DateTimeInterface $in, ?DateTimeInterface $out, string $by, ?string $reason, DateTimeInterface $at)`
(captures the originals on first call, sets check_in/out and the edit stamps), `markAddedByHand(string $by)`, and
`softDelete(string $by, ?string $reason, DateTimeInterface $at)`; the serializer reads the stamps for the trail.

**The `deleted_at IS NULL` filter is added to exactly these readers** (an enumerable set, not "branch-wide"):
`ScansRepository::{findUserScans, findOpenScans, findCheckInsByDate, deleteOpenScanYoungerThan, activityByUser}`,
`ScansReportService`, and the Hours app's `ListHours`. A test per reader pins that a soft-deleted scan is unseen;
one asserts the toggle cannot rediscover a soft-deleted young open scan.

### 1.5 The one write door, under the employee's lock

`Api\Timesheets\TimesheetWriter` (one door, the `HoursSupport::write()` pattern): a transaction that takes
**`pg_advisory_xact_lock(20261103, <the edited person's id>)`** — the **same key the toggle uses** — so a manager
edit and the employee's live toggle serialise instead of interleaving. Every write prunes nothing (retention is
the creation paths' job) and answers the refreshed `ListTimesheet::payload()`.

- The bodies carry **full ISO datetimes, not bare `HH:MM`** — *the builder check showed bare times cannot move
  an entry across days, cannot repair the live multi-day typos (one legacy row spans 26,312 h), and would zero
  the seconds on a reason-only save.* The client's time fields combine with an editable date into `checkIn` /
  `checkOut`; a drawer pre-fills from the stored instants (seconds included), so a reason-only save round-trips
  exactly.
- `POST /admin/api/timesheets/{personId}/entries` (add): `{checkIn, checkOut|null, reason?}` → a new scan,
  `hourly_rate` and `roles` snapshotted from the person's **current** rate/roles (a hand-added shift has no
  historical rate to recover; the audit shows it was added by hand), `added_by` = the session user.
- `PUT /admin/api/timesheets/entries/{scanId}` (edit): `{checkIn, checkOut|null, reason?}` → `applyEdit(...)`. An
  entry that is **already** out of bounds (inverted, future, over 16 h — the live typos) is **editable** (that is
  the point) and deletable; the 16 h stop applies only to the *new* value, so a manager can always correct toward
  sanity.
- `DELETE /admin/api/timesheets/entries/{scanId}`: soft delete (§1.4).
- **Validation (server is the authority; the client previews the same rules):** both times parse to real instants;
  `checkOut` empty ⇒ open (counts 0, or "on shift" if the check-in is today); **overlap** is the subject entry's
  `[in, out)` against the person's **other closed** shifts, compared as **real instants** (so a 22:00→02:00 shift
  clashes with a 01:00 start next day) → 409 `conflict` naming the clash — **open entries never participate**
  (you cannot know their span; the manager deletes one of a double check-in), and a pre-existing overlap between
  two *other* entries never blocks an unrelated save (only the entry under edit is checked), so repair is always
  possible; a resulting span **> 16 h** is a hard **422**; **> 12 h / < 1 h** are allowed but stay flagged; a
  check-out `≤` check-in means the check-out is the **next day**. `{scanId}` must be a real, not-soft-deleted scan
  (404); the person must be loadable. Unlike the employee toggle, a manager **may** add or leave a second open
  entry (they are the one repairing a `two_open` state, not locked out by it).
- Every instant is built in **`Europe/Athens`** (the Hours-app write-zone rule).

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
   originals. A reason-only save (times unchanged, to the second) leaves the instants byte-identical.
5. An add creates a scan with the **current** rate + roles snapshotted and `added_by` set; a **soft** delete
   drops it from every total and reader yet the row (and its audit) survive, and it can be undeleted.
6. A manager edit and a concurrent employee toggle on the **same person** serialise on the advisory lock (SQL
   pin); edits on **different** people do not wait on each other.
7. Overlap of the edited entry against another **closed** shift → 409 naming the clash; an **open** entry blocks
   nothing and is not blocked; a pre-existing overlap between two *other* entries does not block editing a third;
   > 16 h → 422; a check-out ≤ check-in stores as the next day; an unparseable time → 422; an already-out-of-bounds
   entry is still editable toward a valid value; none of the refusals writes anything.
8. A past month's roster includes a person with scans who is **no longer active** (a leaver's payslip survives);
   the current month defaults to active people; `?person=`/`?month=` outside range open the defaults, never 422.
   (Review-focus: a person with **zero** scans in the viewed month renders cleanly; the month range runs from the
   earliest scan to now.)
9. `/admin/scans/user` and `/admin/scans` 302 to `/admin/timesheets` (`id`→`person`, `date`→`month`); `UserScans`,
   `CreateScan`, `UpdateScan`, `DeleteScan`, `scans.twig` and `user_scans.twig` are gone; `/admin/scans/create|update|delete`
   are 404 for every verb — so the only scans writers left are the toggle and `TimesheetWriter`.
10. The permissions migration inserts `/admin/timesheets` and `admin/api/timesheets` with the roles the legacy
    `/admin/scans/user` row allowed (if none, both roleless and the page is webmaster-only until the Staff matrix
    grants it — and the script says so).

## 3. Deploy order

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_scan_edit_audit_columns.php` — **before** the code (nullable columns, the entity
   maps them); `--dry-run`, idempotent.
3. `ddev exec php migrations/add_api_permissions_for_timesheets.php`.
4. `ddev exec php migrations/sync_po_strings.php` (the sidebar's new literal).

## 3.1 Calls the owner should check while reading (opted out of questions, so decided and marked)

1. **The whole legacy scans-write surface is retired** (§1.1), not just the per-employee view the draft scoped —
   because a second, unaudited, unlocked writer makes the new audit a lie. The flat all-employees list is
   replaced by the roster. *If you want the flat list back, it is a small follow-up.*
2. **Delete is a soft delete** (§1.4), reversing the draft's hard delete — a removed payslip entry stays
   explainable and undoable, honouring the anti-goal the draft contradicted.
3. **All months and leavers are reachable** (§1.2), not the design mock's trailing three of active staff — a
   payroll record must reach history and departed people.
4. Pay sums the **snapshotted** per-scan rate, not the mock's flat rate; the KPI's "/h" is the current rate as
   context.

## 4. Left to the builder

The `ListTimesheet::payload()` shape (follow the design's returned object — roster, who, kpis, issues, days,
bars; drop the bar chart's data to what the days already give); the time-parse helper (the design's `parse()` —
"17:05"/"1705"/"5" → minutes — is the client's; the server takes `HH:MM` or minutes and says which it wants); the
exact sidebar wording/icon and `activeNavLink`; whether the roster shows inactive people (default **active
only**, claim 8); Greek copy beyond the few literals quoted here; the day-bar as a presentational component;
whether "since"-from-earliest-scan is worth a query or dropped if it costs one (builder's call — it is cosmetic).
