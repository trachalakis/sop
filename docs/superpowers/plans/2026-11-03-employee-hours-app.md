# Employee Hours App Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `/users-app/hours` — one honest button to start/end a shift on the employee's phone, hours and pay per month from the same `scans` rows payroll reads, with the entity's day-dropping salary math fixed.

**Architecture:** The `Scan` entity stays the record; its math is corrected once (`getMinutes()`) and every consumer sums that. One POST toggles under an advisory lock; one GET serves the page and its month views. A new `frontend/src/users/` Vite namespace renders on a lean phone skeleton — the employee-app family's first screen.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL (DDEV), Vue 3.5 + Vite 6 + Vitest, PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-03-employee-hours-app-design.md` (second draft, post builder-check)

## Global Constraints

- **`scans` is live payroll data** (user 5 has an open scan since 2024-09-30; ~20 rows exceed 24 h; 4 run backwards; one user has no rate). Read it, never modify it; tests run in the rolled-back transaction of `tests/Support/DatabaseTestCase.php`; `beginTransaction()` never mutated away.
- **No schema changes, no migrations.** The `/users-app/*` permission row (id 4, `employee`) covers every new path.
- The API serves **only the session user's rows** — no user parameter exists anywhere (spec §1.2's anti-leak rule).
- Money = Σ per-scan `getSalary()` at snapshotted rates, **never** current-rate × hours (spec §1.3).
- Every "now" built with `Europe/Athens`; payload timestamps ISO 8601 with offset; the page measures against `serverNow`, never the client clock.
- Greek copy: `|_` literals in Twig; `frontend/src/users/messages/el.js` for Vue (a NEW namespace — never import from `frontend/src/admin/`). The design's English strings are placeholders. Month/day names render in Greek (`el-GR`), not the mock's `en-GB`.
- The owner's eight WIP files are never staged; `src/templates/admin/user_scans.twig` is among them — Task 1 changes its *figures* through the entity, never the file.
- Write requests carry `X-Requested-With: XMLHttpRequest`; errors per `JsonResponse` conventions.

## Review Focus

1. **A brand-new employee with zero scans ever** — the card says «Καμία βάρδια ακόμη», months list empty, nothing crashes. Test in Tasks 3 and 5.
2. **A legacy zero-length row** (`check_out == check_in`) renders 0 λ. and €0,00 without a flag or crash. Test in Task 3.
3. **A shift spanning the Athens DST fold** (2026-10-25): minutes come from the UTC difference, display stays local. Test in Task 1.
4. **Greek month and day names** — one pinned literal («Νοέμβριος», «Σάβ»), because the mock's locale is `en-GB`. Tests in Tasks 5 and 6.
5. **A user whose PAST rows carry rate 0** (the no-rate user's history): money shows €0,00 with the no-rate flag on those rows, totals stay numeric. Test in Task 3.

---

### Task 1: The payroll math — days counted, inversion neutralised **[full independent review]**

**Files:**
- Modify: `src/Domain/Entities/Scan.php:72-91`, `src/Application/Services/ScansReportService.php:21-48`
- Test: `tests/Functional/ScanPayrollMathTest.php` (create); update any existing test pinning the broken figures

**Interfaces:**
- Produces: `Scan::getMinutes(): ?int` — null while open; otherwise total minutes **including whole days** (`days*1440 + h*60 + i`, seconds dropped); **0 when the interval is inverted** (`check_out < check_in`). `Scan::isInverted(): bool`. `getSalary()` = `getMinutes()/60 * hourlyRate` (0 while open). `getInterval()` unchanged (consumers format spans from it). `ScansReportService::buildReport()` sums `getMinutes()` instead of its own `->h/->i/->s` arithmetic (it has the same day-dropping bug independently).

- [ ] **Step 1: Write the failing tests:**

```php
public function test_a_shift_over_24_hours_pays_its_whole_span(): void      // 47.8 h at €9 → €430.20, not €214.20 (the live #14238 shape)
public function test_an_inverted_scan_counts_zero_and_flags(): void          // the 4 live backwards rows' shape; getSalary 0.0, never negative
public function test_an_open_scan_has_null_minutes_and_zero_salary(): void
public function test_the_report_service_agrees_with_the_entity(): void      // buildReport over the 47.8 h fixture: manHours moves with the fix
public function test_a_dst_spanning_shift_counts_utc_minutes(): void        // Review Focus 3: 2026-10-25 03:30→04:30 EET/EEST boundary
```

- [ ] **Step 2: Run to verify failure** (the 47.8 h case passes TODAY at the wrong number — write the assertions at the RIGHT number so they fail red).
- [ ] **Step 3: Implement** `getMinutes()`/`isInverted()`, rewire `getSalary()` and `buildReport()`.
- [ ] **Step 4: Run the whole suite** — existing tests over `Admin\Scans`/`UserScans`/`ScansReportService` fixtures that pinned day-dropped figures move; update them to the corrected numbers, each with a one-line comment citing the spec's §0 amendment.
- [ ] **Step 5: Commit.**

### Task 2: The read API

**Files:**
- Create: `src/Application/Actions/UsersApp/Api/ListHours.php`, `src/Application/Serializers/HoursSerializer.php`
- Modify: `src/Domain/Repositories/ScansRepository.php` (month-bounded fetch if `findUserScans` does not fit), `app/routes.php`
- Test: `tests/Functional/HoursApiTest.php` (create)

**Interfaces:**
- Consumes: Task 1's `getMinutes()`/`getSalary()` (the stale flag and every figure derive from rows alone — no toggle needed).
- Produces: `GET /users-app/api/hours?month=YYYY-MM` → the spec §1.2 payload verbatim: `{me: {name, rateNow, hasRate}, openShift: {checkInAt, elapsedMinutes, earnedSoFar, stale} | null, months: [...], detail: {...} | null, serverNow}`. `ListHours::payload(User $user, ?string $month): array` is the single builder (the page action and Task 3's toggle answer it). Unknown `month` → current month, never 422. `stale: true` past 24 h, and then `earnedSoFar` is **absent**, not zero.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_payload_never_leaks_another_users_rows(): void     // claim 3, incl. a hostile month parameter
public function test_months_money_sums_snapshotted_rates(): void            // claim 5: two rates + a third current rate, all different
public function test_day_detail_stops_at_three_months_totals_stay(): void   // claim 6, boundary month both sides
public function test_a_midnight_spanning_scan_lists_under_its_check_in_day(): void  // claim 7
public function test_a_stale_open_shift_hides_the_money(): void             // the card payload: stale flag, no earnedSoFar
public function test_a_new_hire_and_a_zero_length_row_render_quietly(): void    // Review Focus 1 + 2
public function test_zero_rate_history_flags_rows_and_keeps_totals_numeric(): void  // Review Focus 5
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: PASS + whole suite. Commit.**

### Task 3: The toggle **[full independent review]**

**Files:**
- Create: `src/Application/Actions/UsersApp/Api/ToggleShift.php`, `src/Application/Actions/UsersApp/Api/HoursSupport.php`
- Modify: `src/Domain/Repositories/ScansRepository.php`, `app/routes.php` (users-app group)
- Test: `tests/Functional/HoursToggleTest.php` (create)

**Interfaces:**
- Consumes: Task 1's `getMinutes()`; Task 2's `ListHours::payload()` (every toggle answers the refreshed payload).
- Produces: `POST /users-app/api/hours/toggle` → Task 2's refreshed payload + `{result: 'started'|'ended'|'discarded', shift?}`. `ScansRepository::openScansFor(User): array` (every `check_out IS NULL` row, newest first — replaces `findLastUserCheckIn`'s throw for this path). `HoursSupport::write(Closure)` wraps the transaction and takes `pg_advisory_xact_lock` keyed on the user id before reading.

- [ ] **Step 1: Write the failing tests** (seed users fresh; never touch live rows):

```php
public function test_start_snapshots_rate_and_roles_at_that_instant(): void      // claim 1: raise after check-in moves nothing
public function test_end_closes_and_next_start_opens_anew(): void               // claim 2 first half
public function test_an_end_under_sixty_seconds_deletes_and_says_discarded(): void  // both sides of 60 s (claim 2)
public function test_the_toggle_gates_past_24_hours(): void                     // claim 4: 23 h end works and records; 25 h → 409, nothing written
public function test_a_user_with_no_rate_records_zero_and_flags(): void         // claim 4c
public function test_two_open_scans_answer_a_clean_409_naming_the_manager(): void   // claim 4d second half — never «Scan table is corrupt»
public function test_concurrent_toggles_serialise_on_the_advisory_lock(): void  // claim 4d: SQL-level pin (the FOR-UPDATE evidence standard)
```

- [ ] **Step 2: Run to verify failure.**
- [ ] **Step 3: Implement.** The 24 h gate reads the open scan's age; its 409 carries `fields.status: 'stale'` and the Greek manager sentence. Route inside the users-app group (the wildcard permission covers it).
- [ ] **Step 4: Run to PASS, then the whole suite. Commit.**

### Task 4: The page takes its place — skeleton, routes, homepage

**Files:**
- Create: `src/Application/Actions/UsersApp/Hours.php`, `src/templates/users_app/app_skeleton.twig`, `frontend/src/users/sections/hours/main.js` (placeholder — Task 5 replaces), `frontend/src/users/messages/el.js` (empty shell)
- Delete: `src/Application/Actions/UsersApp/{Clock,Scans}.php`, `src/templates/users_app/scans.twig`
- Modify: `app/routes.php`, `frontend/vite.config.js:16` (the sections glob covers ONLY `src/admin/sections` — add the `src/users/sections` namespace), `src/templates/users_app/homepage.twig`
- Test: `tests/Functional/HoursPageTest.php` (create), `tests/Functional/AdminRoutesTest.php` if it covers users-app routes

**Interfaces:**
- Consumes: Task 2's `payload()`.
- Produces: `GET /users-app/hours?month=` renders `app_skeleton.twig` (lean: viewport, `vite_asset('src/users/sections/hours/main.js')`, no sidebar) with `props`; `GET /users-app/scans` **302s** to `/users-app/hours`; `GET /users-app/clock` is gone (404); the homepage's «Ώρες εργασίας» card links to `/users-app/hours`, its `.start-stop` button and the bootbox block are deleted.

- [ ] **Step 1: Write the failing tests** — claims 8 and 10: the redirect, the 404 on every verb for `/users-app/clock`, the page rendering with props, the homepage free of `.start-stop` and linking to `/users-app/hours` (template-source assertions, the sweep idiom).
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (placeholder `main.js` keeps `vite_asset()` from throwing — the Task 5 note from the print-queue branch). **Step 4: PASS + whole suite + `npm run build`. Commit.**

### Task 5: The Vue home view — card, toggle, tiles, months

**Files:**
- Create: `frontend/src/users/sections/hours/{HoursApp.vue,ShiftCard.vue,useHours.js}` + tests, real `main.js`, styles (tokens per the design file)
- Modify: `frontend/src/users/messages/el.js`
- Test: Vitest beside each file

**Interfaces:**
- Consumes: Task 2's payload; Task 3's toggle. URL state `?month=` (the shared `urlState` idiom, copied — not imported — from the admin sections).
- Produces: `useHours()` — payload state, `toggle()` (button disabled while the request is out), a 1-second display tick computing elapsed/earned from `serverNow` + `checkInAt` (claim 9: never the client clock).

- [ ] **Step 1: Write the failing component tests:**

```js
it('shows the four card states: off, on with live money, stale-gated, no-rate')   // gated: no money, manager line, button disabled
it('ticks elapsed and earned from serverNow, not the client clock')               // skewed-clock fixture
it('toggle disables while in flight and applies the answered payload')
it('the discarded toast shows the under-a-minute copy verbatim')
it('month tiles and the months list render Greek month names')                    // Review Focus 4: «Νοέμβριος»
it('the running shift is not counted in the tiles')
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement per the design file** (`design/07-employee-apps/Hours.dc.html` — the clock card's state colours, tiles, months list, year line). **Step 4: PASS (`cd frontend && npm test`) + `npm run build`. Commit.**

### Task 6: The Vue month view

**Files:**
- Create: `frontend/src/users/sections/hours/MonthView.vue` + test
- Modify: `HoursApp.vue`, `el.js`
- Test: Vitest

**Interfaces:** Consumes Task 2's `detail` shape; `?month=` drives it; back returns to the home view.

- [ ] **Step 1: Write the failing tests:**

```js
it('renders day rows with spans, money, and the still-open flag')
it('a midnight-spanning row reads 22:00 – 01:30 under its check-in day')
it('an old month shows totals and the three-month note, no rows')
it('day names are Greek')                                                        // «Σάβ 31»
it('back returns home and clears ?month=')
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement per the design.** **Step 4: PASS + build, then the whole PHP suite once (nothing PHP changed — the plan's final gate). Commit.**

---

## Deploy order (spec §3)

1. `cd frontend && npm ci && npm run build`; `composer install`. **No migrations.**
2. **Day one:** repair user 5's open-since-2024 scan via the legacy back-office page (or that employee's toggle is gated); expect the ~20 multi-day rows to show corrected, longer spans on the admin screens immediately.

## Manual checklist (owner)

- Start a shift on a phone, watch the elapsed/earned tick, end it; start and end within a minute and see «Δεν καταγράφηκε τίποτα…».
- Set a user's rate mid-month and confirm old shifts keep their money.
- Open a month older than three and see totals with the note.
- Confirm the homepage links to the new page and the old scans URL redirects.
