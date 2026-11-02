# The employee Hours app — design

**Date:** 2026-11-03 · **Design file:** `design/07-employee-apps/Hours.dc.html` (phone, 390×844) · **Owner's
decisions, verbatim intent:** the phone button **replaces** card scanning ("scanning is dropped"); the **`Scan`
entity stays** — "this is where the hours and salary of the employees are kept"; a forgotten open shift gets
**no automatic action** — "we leave it to the manager to fix things in the back office, but this is a separate
project"; the admin `user_scans` screen is replaced by a future design file, not here.

## 0. What exists, verified on this install (2026-11-03)

- **`Scan`** (`src/Domain/Entities/Scan.php`): `check_in`, nullable `check_out`, **`hourly_rate` snapshotted at
  check-in**, `user`, `roles` (array of role names, snapshotted). `getInterval()`, `getSalary()` exist. This is
  the payroll record and is **not** renamed or migrated. **The builder check found its math wrong and the owner
  chose to fix it (2026-11-03):** `getSalary()`/`getInterval()` read only `DateInterval->h/->i` and ignore whole
  days — scan `#14238` ran 47.8 h and pays as 23.8 — and the live table holds ~20 scans over 24 h plus 4 with
  `check_out` before `check_in`. **The entity is corrected to count days** (and an inverted interval counts as
  zero, flagged, never negative); the admin screens and `ScansReportService`, which read the same methods, shift
  accordingly for those broken rows — the honest span until the manager repairs them. This is a code fix, not a
  migration: no row changes. **Amended at Task 1's review (2026-11-03), which measured the money over all 14,166
  live rows:** normal rows pay identically to the cent; the inverted four drop €132.37; but the over-24 h rows
  move **+€386,856**, because nine of them are check-out TYPOS (one checks out in 2028 — €197,343.75 for one
  shift; three run April→December 2025 at ~€41–44k each) that the old hours-only math accidentally paid as their
  intended shifts. Two consequences: **a check-out in the future counts zero and flags, like an inverted row**
  (its span is equally unknowable — the review's proposal, accepted), and **§3's deploy precondition is now
  load-bearing: repair the typo rows before the admin screens show these figures.** Also recorded: the seconds
  policy stands (the old salary math already dropped seconds per scan — nobody's pay changes; paying to the
  second would be ≈ €1 per employee per month, the owner's wage decision, not a defect), and 458 rows from 2021
  carry a NULL rate and have always thrown in `getSalary()` — pre-existing, outside the Hours app's 12-month
  window, the back-office project's list.
- **`users.hourly_rate`** is the wage source (`User::getHourlyRate()`); the snapshot at check-in means a raise
  never rewrites history.
- **The current flow is already a button, not a scanner**: `users_app/homepage.twig:102` binds `.start-stop` →
  `GET /users-app/clock` (`UsersApp\Clock`) — a GET that mutates; no open scan → create (snapshot rate+roles);
  open scan → set `check_out`. A commented-out guard at `Clock.php:47` shows multi-day open scans really happen.
  The only QR code in the repo (`admin/scan_invoice_qr.twig`) is **invoice** scanning — untouched.
- **`/users-app/scans`** (`UsersApp\Scans` + `scans.twig`): a Bootstrap month table over
  `ScansRepository::findUserScans()`, with prev/next month links and a salary sum.
- **Auth**: the users app runs behind `Authentication` + `Authorization`; permission row 4 `/users-app/*` →
  `employee` — the unanchored wildcard **covers any new path under `/users-app/`, so this sub-project needs no
  permissions migration**.
- The users app is legacy Bootstrap/jQuery on `users_app/skeleton.twig`; the admin Vue sections build from
  `frontend/src/admin/` via Vite (entries auto-discovered per directory).

## 0.1 Goals, non-goals, anti-goals

**Goals:** one honest button to start/end a shift on the employee's own phone; hours and pay per month, from the
same rows payroll reads; the running shift visible live. **Non-goals:** manager tooling (editing/closing others'
scans — the future back-office project; the legacy admin page remains the remedy meanwhile); the employee-app
Home/sign-in shell (`01-sign-in-and-home` — its own project); My orders (its own design file); schema changes of
any kind. **Anti-goals:** an employee editing their own recorded hours (pay disputes belong with the manager);
auto-closing or discarding a forgotten shift (no silent writes to payroll data); showing money the rows cannot
back (every € figure sums per-scan `getSalary()` at snapshotted rates, never current-rate × hours).

## 1. Decisions

### 1.1 Where it lives, and what dies

`GET /users-app/hours?month=` is the page. It is the **first screen of the new employee-app family**, so it sets
the pattern (my call): a new Vite namespace `frontend/src/users/` (own `sections/hours/main.js`, own
`messages/el.js`, shared tokens/styles reused from the design's family), rendered by a lean
`users_app/app_skeleton.twig` that calls `vite_asset()` — the admin `bo_skeleton` pattern, separate namespace.
Props = the `GET /users-app/api/hours` payload (first paint = first poll, the house rule).

**Dies:** `UsersApp\Clock` + its `GET /users-app/clock` route (a GET that mutates, replaced by the POST below);
`UsersApp\Scans` + `scans.twig` (`/users-app/scans` **302s to `/users-app/hours`** — the homepage link and
bookmarks keep working, the Supplies-page precedent); the homepage's `.start-stop` button + its bootbox/jQuery
block (the homepage's «Ώρες εργασίας» card links to the new page — one surface owns the button, my call; a stale
cached homepage's `GET /users-app/clock` after deploy gets 404, which is correct: better than a hidden second
write path).

### 1.2 The API

- `GET /users-app/api/hours?month=YYYY-MM` → `{me: {name, rateNow}, openShift: {checkInAt, elapsedMinutes,
  earnedSoFar} | null, months: [{month, shifts, minutes, money, current}], detail: {month, minutes, money, days:
  [{date, spans: [{in, out|null, minutes|null, money|null, open}], flagged}] }, serverNow}` — `detail` is **never
  null** (an empty month answers zeros and `days: []`; amended to match the build` — always the
  **session user's own rows**, never a user parameter (the one anti-leak rule). `month` defaults to the current
  month; an unknown/garbled `month` opens the default, never a 422 (the Reports precedent). All timestamps ISO
  8601 with offset; every "now" built in `Europe/Athens`.
- `POST /users-app/api/hours/toggle` — the one write. No open scan → create, snapshotting `hourly_rate` and role
  names exactly as `Clock` did. Open scan → set `check_out = now`. **The under-a-minute rule (from the design's
  mock): ending a shift less than 60 s after it started deletes the row** — it is a double-tap, not work; the
  answer says so and nothing is recorded. Answers the refreshed GET payload + `{result: started|ended|discarded,
  shift: {...}}`. Write requests carry `X-Requested-With` (house rule). A toggle while another device already
  toggled (double submit) acts on current state. *(Amended at Task 3's review: 409s DO exist — `stale`,
  `two_open`, and `changed` for a true race — the "no 409 needed" clause is superseded. The reviewer's further
  idea, an optional `expect: open|closed` body answering 409 `changed` on a mismatch so a doubled Start cannot
  silently discard, is recorded but NOT built: the button disables in flight and the toast says what happened;
  the owner can ask for `expect` if two-device toggling turns out real.)*
- **A forgotten open scan**: no auto-anything, and **past 24 h the button gates** (owner's decision,
  2026-11-03): the card still shows the shift with its date but stops showing elapsed money, says the shift was
  left open and the manager must fix it, and the toggle is disabled — End included. **The flow consequence,
  stated plainly: that employee cannot record hours until the manager repairs the stale scan** (via the legacy
  back-office page) — acceptable because the employee is standing in the restaurant when it bites, and the
  repair is immediate. Under 24 h, ending records what it records. The month view flags an open span «Δεν έχει
  κλείσει ακόμη» — the mock's "Ended by the manager" flag is **not buildable** (no column records edits) and
  waits for the back-office project.
- **No hourly rate set** (one live user): the shift **records at rate 0 and says so** — hours are never lost;
  the row and the card show «δεν έχει οριστεί ωρομίσθιο — ενημερώστε τον διαχειριστή», so the pay gap is visible,
  not silent (owner's decision, 2026-11-03). The entity's non-null `float` constructor takes `0.0`.
- **The toggle is race-proof without a migration** (my call): the write transaction takes
  `pg_advisory_xact_lock` keyed on the user id, so two near-simultaneous toggles serialise and the second sees
  the first's state. A user whose table already holds **two** open scans (the state
  `findLastUserCheckIn()` calls corrupt) gets a clean refusal naming the manager, never a 500 — repairing the
  rows is the back-office's job.

### 1.3 The figures (every one from the rows)

- **Money = Σ `getSalary()` per scan** — snapshotted rates, so a month spanning a raise sums correctly;
  `rateText` shows the user's **current** rate («9,00 € / ώρα»), labelled as current.
- The running shift is excluded from every total (the design: «Η βάρδια που τρέχει δεν μετράει ακόμη») but shown
  live on the card: elapsed + «κερδισμένα ως τώρα» ticking client-side from `serverNow` and `checkInAt` — never
  the client clock.
- **Months list**: every month with at least one scan in the trailing 12, newest first, current month marked «ως
  τώρα»; the year line is the calendar year-to-date sum.
- **Day detail**: the design's retention-of-display rule — day-by-day spans for the **last 3 months**; older
  months answer totals with `days: []` and the page shows the design's "totals only" note (the data is never
  deleted; this is display). A span crossing midnight belongs to its check-in day and renders «22:00 – 01:30».
- An open span in the detail shows `in` with no `out`, flagged.

### 1.4 Copy

Greek, in the new `frontend/src/users/messages/el.js`; the design's English is placeholder. The button pair
«Έναρξη βάρδιας» / «Λήξη βάρδιας»; the discard toast «Δεν καταγράφηκε τίποτα — η βάρδια κράτησε λιγότερο από ένα
λεπτό»; notes and tiles per the design. The page never says "payslip" of figures it does not source — the
totals-only note says the day detail is kept three months, full stop (my call: the mock's "what went on your
payslip" overclaims a payroll integration that does not exist).

## 2. Testable claims

1. Toggle with no open scan creates one whose `hourly_rate` and `roles` equal the user's at that instant; a rate
   change AFTER check-in does not move the recorded money (two scans, raise between them, different `getSalary()`).
2. Toggle with an open scan closes it; toggle again starts a new one. End within 60 s deletes the row and answers
   `discarded` — and ONLY within 60 s (both sides of the line).
3. The API never serves another user's rows: seed two users, assert user A's payload holds no trace of B under
   every parameter including a hostile `month`.
4. A multi-day open scan: the card names the date, nothing auto-closes it, and **both sides of the 24 h line**
   are pinned — at 23 h the card shows money and End works and records the real span; at 25 h the money is gone,
   the manager line shows, the toggle answers 409 and writes nothing.
4b. `getSalary()`/`getInterval()` count whole days (a 47.8 h fixture pays 47.8 h), an inverted interval counts
   zero and flags, and the admin screens' figures move with the entity — one fixture asserted through
   `ScansReportService` too, so the page and payroll agree by construction.
4c. A toggle for a user with no rate records `hourly_rate = 0.0` and the payload carries the no-rate flag.
4d. Two concurrent toggles serialise on the advisory lock (pinned at the SQL level, the FOR-UPDATE idiom's
   evidence standard); a user with two open scans gets the clean 409, not «Scan table is corrupt».
5. Money per month equals Σ per-scan `getSalary()` across a rate change (the coinciding-population rule: the
   fixture's two rates and the current rate are three different numbers).
6. Months older than 3 answer totals with `days: []`; newer answer spans; the boundary month pinned on both sides.
7. A midnight-spanning scan is listed under its check-in day with the design's span text.
8. `/users-app/scans` 302s to `/users-app/hours`; `GET /users-app/clock` is 404 for every verb; the `employee`
   wildcard row reaches the new paths (no permissions migration).
9. The elapsed/earned tick uses `serverNow` (skewed-clock fixture).
10. The homepage has no `.start-stop` binding and links to `/users-app/hours`.

## 3. Deploy

`cd frontend && npm ci && npm run build`; `composer install`. **No migrations.** Old cached homepages may still
call `GET /users-app/clock` until reloaded — it 404s and writes nothing; the next page load gets the new link.
**Re-run on production at deploy** (every figure below comes from a database copy whose newest row is
2026-04-05, so production has a season of rows since): the §3 guard query; open scans older than 24 h (each is an
employee who cannot clock in on day one); users with a NULL or 0 rate; users with two open scans.

**Day-one facts for the owner, now load-bearing:** (1) one user has an open scan since 2024-09-30 — on deploy
their toggle is gated, so repair that scan via the legacy back-office page first (or the same morning), or that
employee cannot clock in. (2) **Repair the nine check-out-typo rows before deploy** (ids in the Task 1 review's
table: #13393 → 2028, #1280 → 2022, #12489/#12729/#13634 → wrong months, plus four smaller), or the admin screens
will show ~€383k of typo-money the moment the entity fix is live — the future-dated typos display €0 flagged
thanks to the future-check-out rule (**until their written date arrives**: #13393 starts paying €197k on
2028-05-17 if never repaired), but past-dated ones show their written spans until repaired. The guard nothing
else enforces: before deploy, `SELECT id FROM scans WHERE check_out - check_in > interval '7 days'` must come
back empty or each id be acknowledged.

## 4. Left to the builder

The `app_skeleton.twig` shape (viewport, manifest-via-`vite_asset`, no sidebar — a phone page); the exact tile
layout per the design file's tokens; how `useHours` shares idioms with the admin sections' composables (copy the
patterns, do not import across the namespace); whether the months list paginates past 12 (it does not — YAGNI);
`ScansRepository` query additions (`findUserScans` exists; month-bounded and open-scan lookups may need one
method each, raw where the house style is raw).
