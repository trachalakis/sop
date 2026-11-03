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
  proven capability; this page gives it a real UI (the owner's call: edits are not audited).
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
Staff rate, nothing more) — and nothing built on the **shift planner** (`WorkShift`/`DailyRoleSlot`), which the
owner is deprecating (2026-11-03); the dropped "off on Mondays" would have come from it, so its absence is now
deliberate, not just a data gap. The entity stays named `Scan`/`scans` (a rename is a big, benefit-free refactor
on live payroll — the owner's call, 2026-11-03). **Anti-goals:** a manager edit racing the employee's live toggle into a corrupt double state (hence the shared
advisory lock); showing money the rows cannot back (every figure sums `getSalary()`; an unaccountable or open
entry shows €0). *(Editing is deliberately NOT audited — the owner's instruction — so "who changed it" is not
tracked and deleting removes the row outright.)*

## 1. Decisions

### 1.1 Where it lives, and what it retires

`/admin/timesheets?person=&month=` is the Vue section `frontend/src/admin/sections/timesheets/` (action
`Admin\Timesheets`, props = `Api\Timesheets\ListTimesheet::payload($person, $month)`). Sidebar: a **Timesheets**
entry under Staff (my call: it reads staff hours; the `activeNavLink` and icon are the builder's).

**Retires the legacy per-employee scans view** this replaces: `Admin\UserScans` + `user_scans.twig` (the
owner's WIP, which they said a redesign would take over) are deleted and `/admin/scans/user?id=&date=` **302s**
to `/admin/timesheets` (`id`→`person`, `date`→`month`). The raw `/admin/scans` list and its
`create|update|delete` forms are **left alone** — out of scope. *(The draft briefly proposed retiring all of
them, on the argument that an un-audited legacy writer would corrupt this page's audit trail; with auditing
dropped per the owner, that argument is gone, so the scope narrows back.)* **Known pre-existing limitation,
unchanged by this work:** the legacy `UpdateScan`/`DeleteScan` write `scans` without the advisory lock, so they
can still race the employee toggle — they did before this project and this project does not touch them.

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
  "needs a look"); *over 12h* (> 720 min); *under 1h* (< 60 min); *no rate* (a closed shift with minutes but `hourly_rate`
  0/null — €0, "set it in Staff", decided after *wrong*). An **inverted or future** entry is already €0 via
  `isUnaccountable()` and shows a "wrong recording" flag. *(No "changed / added" chips: the owner dropped
  auditing, so the page does not mark or trace who edited an entry — §1.4.)* "Needs a look" is **one number** = every flagged entry that wants attention — no-check-out + over-12h + under-1h + *wrong* (inverted/future, €0) + *no rate* (closed, minutes>0, rate 0/null, so €0) — i.e. `issues.length`; on-shift-now and clean rows are excluded. *(Amended at Task 1: the design's three-flag rule predated the `wrong`/`no_rate` concepts; folding them into the one count keeps the KPI, the roster flag count and the banner in agreement and matches the intent — surface what a manager must fix. The `no_rate` flag is new, from the live 2021–22 zero-rate rows.)*
- Which day a shift is on: its **check-in** date; a cross-midnight check-out stays there and shows "+1".

### 1.4 The edit model — no auditing, no schema change (owner's instruction)

The owner's decision: **editing a shift is not audited.** So the design's "Changed by Sofia · was 17:00 → 23:55",
"Added by …" and "as the clock recorded it" trail are **dropped**, and with them every column that would have
stored them — `scans` gets **no new columns and no migration at all**. A shift is just its `check_in` /
`check_out`; editing sets them, adding creates a row, **deleting hard-deletes it** (the existing
`ScansRepository::delete()`, matching the legacy `DeleteScan`). No soft-delete, so no reader needs a
`deleted_at` filter. `Scan` needs **no new methods** — the writer uses the existing `setCheckIn` / `setCheckOut`
and the constructor. *(This reverses the draft's audit columns and soft delete; with no audit requirement, the
anti-goal that justified them is gone too — see §0.1.)*

### 1.5 The one write door, under the employee's lock

`Api\Timesheets\TimesheetWriter` (one door, the `HoursSupport::write()` pattern): a transaction that takes
**`pg_advisory_xact_lock(20261103, <the edited person's id>)`** — the **same key the toggle uses** — so a manager
edit and the employee's live toggle serialise instead of interleaving. Every write prunes nothing (retention is
the creation paths' job) and answers the refreshed `ListTimesheet::payload()`.

- The bodies carry **full ISO datetimes, not bare `HH:MM`** — *the builder check showed bare times cannot move
  an entry across days or repair the live multi-day typos (one legacy row spans 26,312 h).* The client's time
  fields combine with an editable date into `checkIn` / `checkOut`; the drawer pre-fills from the stored
  instants.
- `POST /admin/api/timesheets/{personId}/entries` (add): `{checkIn, checkOut|null}` → a new scan, `hourly_rate`
  and `roles` snapshotted from the person's **current** rate/roles (a hand-added shift has no historical rate to
  recover).
- `PUT /admin/api/timesheets/entries/{scanId}` (edit): `{checkIn, checkOut|null}` → sets the times. An entry that
  is **already** out of bounds (inverted, future, over 16 h — the live typos) is **editable** (that is the point)
  and deletable; the 16 h stop applies only to the *new* value, so a manager can always correct toward sanity.
- `DELETE /admin/api/timesheets/entries/{scanId}`: hard delete (§1.4).
- **Validation (server is the authority; the client previews the same rules):** both times parse to real instants;
  `checkOut` empty ⇒ open (counts 0, or "on shift" if the check-in is today); **overlap** is the subject entry's
  `[in, out)` against the person's **other closed** shifts, compared as **real instants** (so a 22:00→02:00 shift
  clashes with a 01:00 start next day) → 409 `conflict` naming the clash — **open entries never participate**
  (you cannot know their span; the manager deletes one of a double check-in), and a pre-existing overlap between
  two *other* entries never blocks an unrelated save (only the entry under edit is checked), so repair is always
  possible; a resulting span **> 16 h** is a hard **422**; **> 12 h / < 1 h** are allowed but stay flagged; a
  check-out `≤` check-in means the check-out is the **next day**. `{scanId}` must be a real scan (404); the person must be loadable. Unlike the employee toggle, a manager **may** add or leave a second open
  entry (they are the one repairing a `two_open` state, not locked out by it).
- Every instant is built in **`Europe/Athens`** (the Hours-app write-zone rule).

### 1.6 The screen (replicate the design's values, Greek copy)

Left: the roster list (avatar initials, name, role, month hours + pay, a "N to check" flag). Main: the selected
person's header (name, role, rate, "since"), four KPI tiles, the "needs a look" banner listing flagged entries
(each opens its edit dialog), a day-bar chart (hover a bar → that day's hours/pay; purely presentational, from
the days), the **day-by-day table** (day · in → out · hours · pay · flag chips · a per-row Edit; a day-off row
offers "Add a shift"; an "only the entries that need a look" filter), and the month total. The **edit dialog**:
in/out text inputs (with a date) and ±15-min nudge buttons, a live hours/pay preview, the validation messages,
Save, and Delete behind a confirm. *(No reason field and no audit-trail lines — auditing is dropped, §1.4.)* The footer states pay is gross at the Staff rate.

## 2. Testable claims

1. Month pay = Σ `getSalary()` across a rate change (three distinct rates: two snapshots + current).
2. An open past entry counts 0 hours/0 pay and flags "no check-out"; an open entry whose check-in is today shows
   ticking hours and does **not** count as "needs a look".
3. Over-12h flags and counts in "needs a look"; under-1h likewise; an inverted/future entry shows €0 and a
   "wrong recording" flag (both sides of each threshold).
4. An edit sets the entry's `check_in`/`check_out` to the posted instants and nothing else — no audit column
   exists to write, and `scans` has no new columns.
5. An add creates a scan with the **current** rate + roles snapshotted; a delete **removes the row from the
   database** (a re-fetch cannot find it) and the month total drops by its pay.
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
9. `/admin/scans/user` 302s to `/admin/timesheets` (`id`→`person`, `date`→`month`); `UserScans` and
   `user_scans.twig` are gone; the raw `/admin/scans` list and its create/update/delete forms are untouched.
10. The permissions migration inserts `/admin/timesheets` and `admin/api/timesheets` with the roles the legacy
    `/admin/scans/user` row allowed (if none, both roleless and the page is webmaster-only until the Staff matrix
    grants it — and the script says so).

## 3. Deploy order

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_api_permissions_for_timesheets.php`. **(No scans migration — editing is not
   audited, so no new columns; the only schema touch is permissions.)**
3. `ddev exec php migrations/sync_po_strings.php` (the sidebar's new literal).

## 3.1 Calls the owner should check while reading (opted out of questions, so decided and marked)

1. **Editing is not audited and delete removes the row outright** (§1.4, your two instructions) — so the
   design's "changed by / added by / was …" trail is dropped and `scans` gets no new columns and no migration.
2. **All months and leavers are reachable** (§1.2), not the design mock's trailing three of active staff — a
   payroll record must reach history and departed people.
3. Pay sums the **snapshotted** per-scan rate, not the mock's flat rate; the KPI's "/h" is the current rate as
   context.
4. The legacy raw `/admin/scans` list + create/update/delete forms are **left alone** (§1.1); only the
   per-employee view this replaces is retired. A known pre-existing quirk: those legacy writers still bypass the
   advisory lock, as they always have.

## 4. Left to the builder

The `ListTimesheet::payload()` shape (follow the design's returned object — roster, who, kpis, issues, days,
bars; drop the bar chart's data to what the days already give); the time-parse helper (the design's `parse()` —
"17:05"/"1705"/"5" → minutes — is the client's; the server takes `HH:MM` or minutes and says which it wants); the
exact sidebar wording/icon and `activeNavLink`; whether the roster shows inactive people (default **active
only**, claim 8); Greek copy beyond the few literals quoted here; the day-bar as a presentational component;
whether "since"-from-earliest-scan is worth a query or dropped if it costs one (builder's call — it is cosmetic).
