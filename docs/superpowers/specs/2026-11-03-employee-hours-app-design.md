# The employee Hours app — design

**Date:** 2026-11-03 · **Design file:** `design/07-employee-apps/Hours.dc.html` (phone, 390×844) · **Owner's
decisions, verbatim intent:** the phone button **replaces** card scanning ("scanning is dropped"); the **`Scan`
entity stays** — "this is where the hours and salary of the employees are kept"; a forgotten open shift gets
**no automatic action** — "we leave it to the manager to fix things in the back office, but this is a separate
project"; the admin `user_scans` screen is replaced by a future design file, not here.

## 0. What exists, verified on this install (2026-11-03)

- **`Scan`** (`src/Domain/Entities/Scan.php`): `check_in`, nullable `check_out`, **`hourly_rate` snapshotted at
  check-in**, `user`, `roles` (array of role names, snapshotted). `getInterval()`, `getSalary()` exist. This is
  the payroll record and is **not** renamed or migrated.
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
  [{date, spans: [{in, out|null, minutes|null, money|null, open}], flagged}] } | null, serverNow}` — always the
  **session user's own rows**, never a user parameter (the one anti-leak rule). `month` defaults to the current
  month; an unknown/garbled `month` opens the default, never a 422 (the Reports precedent). All timestamps ISO
  8601 with offset; every "now" built in `Europe/Athens`.
- `POST /users-app/api/hours/toggle` — the one write. No open scan → create, snapshotting `hourly_rate` and role
  names exactly as `Clock` did. Open scan → set `check_out = now`. **The under-a-minute rule (from the design's
  mock): ending a shift less than 60 s after it started deletes the row** — it is a double-tap, not work; the
  answer says so and nothing is recorded. Answers the refreshed GET payload + `{result: started|ended|discarded,
  shift: {...}}`. Write requests carry `X-Requested-With` (house rule). A toggle while another device already
  toggled (double submit) acts on current state — no 409 needed: the button is idempotent in intent (it ends up
  with the user's actual state on screen either way).
- **A forgotten open scan**: no auto-anything. The card says «Σε βάρδια από …» with the *date* when `check_in`
  is not today; ending it records what it records; the manager repairs via the legacy back-office page until its
  redesign. The month view flags an old open span «Δεν έχει κλείσει ακόμη» — the mock's "Ended by the manager"
  flag is **not buildable** (no column records edits) and waits for the back-office project.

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
4. A multi-day open scan: the card names the date, nothing auto-closes it, `End` records the real span, the month
   detail flags it.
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

## 4. Left to the builder

The `app_skeleton.twig` shape (viewport, manifest-via-`vite_asset`, no sidebar — a phone page); the exact tile
layout per the design file's tokens; how `useHours` shares idioms with the admin sections' composables (copy the
patterns, do not import across the namespace); whether the months list paginates past 12 (it does not — YAGNI);
`ScansRepository` query additions (`findUserScans` exists; month-bounded and open-scan lookups may need one
method each, raw where the house style is raw).
