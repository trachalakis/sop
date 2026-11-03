# Back-office Timesheets Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `/admin/timesheets` — a manager opens an employee's month, sees every day's shifts with hours and pay, and corrects the record (edit a time, add a shift, delete one), under the same lock the employee's live toggle uses.

**Architecture:** A Vue island on `bo_skeleton.twig` over a read payload (`ListTimesheet::payload`) and three write endpoints that run through the **existing** `HoursSupport::write($em, $personId, …)` — reusing its `pg_advisory_xact_lock(20261103, personId)` so a manager edit and the employee toggle serialise. No audit, no soft delete, **no `scans` migration** — editing sets `check_in`/`check_out`, adding creates a row, deleting hard-deletes via `ScansRepository::delete()`.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL (DDEV), Vue 3.5 + Vite 6 + Vitest, PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-03-timesheets-page-design.md`

## Global Constraints

- **`scans` is live payroll** — read-only outside the rolled-back test transaction; seed in tests; `beginTransaction()` never mutated. The live table has multi-day typos (one row 26,312 h), inverted rows and same-user overlaps (315) — the page must open and repair them, never choke on them.
- **No `scans` schema change** (editing is not audited, delete is a hard delete). The only migration is permissions.
- **Every scan write goes through `HoursSupport::write($em, $personId, $work, $clock)`** so it takes the shared per-person advisory lock. Pay = Σ `Scan::getSalary($now)` (snapshotted rate); never current-rate × hours.
- Money/minutes from `Scan::getMinutes($now)` / `getSalary($now)` (0 when `isUnaccountable()`). Every "now" and every stored instant built in **`Europe/Athens`**; `check_in`/`check_out` are `datetimetz` (offsets travel both ways). Timestamps in payloads ISO-8601 with offset.
- Writes carry `X-Requested-With`; `JsonResponse::ok/error` (validation 422, not_found 404, conflict 409). Greek via `|_` / `messages/el.js`. Session user via the `'SessionUser'` idiom. Routes in the admin group; `/admin/timesheets` + `admin/api/timesheets` get permission rows.
- Stage by name; never the owner's WIP files (`.ddev/config.yaml`, `CLAUDE.md`, the two iOS files, `MenuItemStatistics.php`, `Report.php`, `report.twig`, `user_scans.twig` — **except** Task 3 deletes `user_scans.twig` deliberately, which is fine: it stops being WIP when it is removed with its action).

## Review Focus

1. A person with **zero** scans in the viewed month → clean empty month, no crash (Task 1).
2. A **leaver** (inactive user) with scans in a past month appears in that month's roster (Task 1).
3. Editing an **already-out-of-bounds** entry (inverted / 26,312 h) toward a valid value succeeds; the 16 h stop applies to the new value only (Task 2).
4. A save on an entry that is part of a **pre-existing overlap** is not blocked by that overlap (only the edited entry vs other *closed* shifts is checked), so repair is possible (Task 2).
5. The month range runs from the **earliest scan** to now; a `?month=` outside it opens the current month, never 422 (Task 1).

---

### Task 1: The read — repository queries, `ListTimesheet::payload`, serializer **[full independent review]**

**Files:**
- Create: `src/Application/Actions/Admin/Api/Timesheets/ListTimesheet.php`, `src/Application/Serializers/TimesheetSerializer.php`
- Modify: `src/Domain/Repositories/ScansRepository.php` (add the queries below), `app/routes.php` (`GET /admin/api/timesheets`)
- Test: `tests/Functional/TimesheetApiTest.php` (create)

**Interfaces:**
- Produces: `ListTimesheet::payload(?int $personId, ?string $month, ?DateTimeInterface $now = null): array` — the single builder the page action and every write answer. Shape (from the design's returned object, §1.2/§1.6):
  `{person:{id,name,role,rateNow,since}, roster:[{id,name,role,minutes,pay,flagCount}], month:{key,label,current,range:[earliest,latest]}, kpis:{daysWorked,minutes,pay,needsLook}, days:[{date,weekday,weekend,shifts:[{id,in,out|null,minutes|null,pay|null,open,onShift,flag}],dayMinutes,dayPay}], issues:[{scanId,date,in,out,flag,why}], serverNow}`. `flag ∈ 'no_checkout'|'over12'|'under1'|'wrong'|null`; `needsLook` counts no_checkout+over12+under1 (not on_shift, not wrong-today).
- Repository (raw or DQL per house idiom; **all** read-only here): `scansForUserInMonth(User, int $year, int $month): Scan[]` (check_in ∈ the Athens month); `rosterForMonth(int $year, int $month): array` (every user with ≥1 scan that month — active or not — with their summable scans; current month also includes active users with none); `earliestScanMonth(): ?array{year,month}` (for the range floor).

- [ ] **Step 1: Write the failing tests** (verbatim names):

```php
public function test_month_pay_sums_snapshotted_rates_across_a_raise(): void        // 3 distinct rates
public function test_an_open_past_entry_is_zero_and_flags_no_checkout_but_today_is_on_shift(): void
public function test_over_12h_and_under_1h_flag_and_count_in_needs_look_both_sides(): void
public function test_an_inverted_or_future_entry_shows_zero_and_a_wrong_flag(): void
public function test_the_roster_includes_a_leaver_with_scans_in_a_past_month(): void   // Review Focus 2
public function test_a_person_with_no_scans_in_the_month_renders_empty(): void         // Review Focus 1
public function test_the_month_range_runs_from_the_earliest_scan_and_a_bad_month_opens_current(): void  // Review Focus 5
public function test_a_cross_midnight_shift_belongs_to_its_check_in_day(): void
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** Model `ListPrinters::payload()`'s shape and the Hours app's `getSalary($now)` summing. **Step 4: PASS + whole suite. Commit.**

### Task 2: The write — `TimesheetWriter` + Add/Edit/Delete, over `HoursSupport::write` **[full independent review]**

**Files:**
- Create: `src/Application/Actions/Admin/Api/Timesheets/TimesheetWriter.php`, `…/{AddEntry,EditEntry,DeleteEntry}.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/TimesheetWriteApiTest.php` (create)

**Interfaces:**
- Consumes: `HoursSupport::write($em, $personId, $work, $clock)`; `Scan::{setCheckIn,setCheckOut,getMinutes}`; `new Scan($rate, $in, $out, $user, $roles)`; `ScansRepository::delete`; Task 1's `ListTimesheet::payload`.
- Produces: `POST /admin/api/timesheets/{personId}/entries` (add), `PUT /admin/api/timesheets/entries/{scanId}` (edit), `DELETE /admin/api/timesheets/entries/{scanId}` (delete). Bodies `{checkIn, checkOut|null}` are **full ISO datetimes** built Athens-side. Each runs inside `HoursSupport::write` keyed on the entry's person, validates, mutates, and answers the refreshed `ListTimesheet::payload($personId, <that month>)` + `{result}`. `TimesheetWriter::validate(?Scan $self, int $personId, DateTimeInterface $in, ?DateTimeInterface $out, array $sameDayScans): ?array` returns field errors or null.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_add_creates_a_scan_with_current_rate_and_roles(): void
public function test_edit_sets_the_times_and_nothing_else(): void
public function test_delete_removes_the_row_from_the_database(): void                  // re-find is null; total drops
public function test_overlap_with_a_closed_shift_is_409_and_writes_nothing(): void
public function test_an_open_entry_neither_blocks_nor_is_blocked(): void
public function test_a_pre_existing_overlap_does_not_block_editing_a_third_entry(): void  // Review Focus 4
public function test_over_16h_is_422_but_12h_and_1h_save_and_stay_flagged(): void
public function test_checkout_at_or_before_checkin_stores_as_next_day(): void
public function test_an_out_of_bounds_entry_is_editable_toward_a_valid_value(): void    // Review Focus 3
public function test_an_unparseable_or_missing_time_is_422(): void
public function test_a_manager_edit_and_a_concurrent_toggle_on_the_same_person_serialise(): void  // SQL/lock pin
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** Overlap = the subject's `[in, out)` vs the person's other **closed** same-span scans as instants (open entries exempt both ways); >16 h hard 422; the lock comes from reusing `HoursSupport::write`. **Step 4: PASS + whole suite. Commit.**

### Task 3: The page, the legacy retirement, permissions, sidebar

**Files:**
- Create: `src/Application/Actions/Admin/Timesheets.php`, `migrations/add_api_permissions_for_timesheets.php`, placeholder `frontend/src/admin/sections/timesheets/main.js`
- Delete: `src/Application/Actions/Admin/UserScans.php`, `src/templates/admin/user_scans.twig`
- Modify: `app/routes.php` (add `GET /admin/timesheets`; `/admin/scans/user` → 302 to `/admin/timesheets?person={id}&month={date→YYYY-MM}`; remove the `UserScans` route), `src/templates/admin/partials/bo_shell.twig` (Timesheets link under Staff)
- Test: `tests/Functional/TimesheetPageTest.php` (create), `AdminRoutesTest.php`

**Interfaces:** Consumes Task 1's `payload()`. `Admin\Timesheets` renders `bo_skeleton.twig` with `section: 'timesheets'`, props = `ListTimesheet::payload($person, $month)`.

- [ ] **Step 1: Write the failing tests:** the page renders the skeleton with the payload; `/admin/scans/user?id=7&date=2026-10-01` 302s to `/admin/timesheets?person=7&month=2026-10`; `UserScans` route gone; the permissions migration inserts both paths (roles copied from the legacy `/admin/scans/user` row if any — else roleless, webmaster-only, and it says so). The raw `/admin/scans` list and its create/update/delete are **left alone** (assert they still resolve).
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (placeholder `main.js` so `vite_asset()` doesn't throw before Task 4). **Step 4: migration `--dry-run` → apply → re-run; `sync_po_strings`; PASS + whole suite + `npm run build`. Commit.**

### Task 4: The Vue month view

**Files:**
- Create: `frontend/src/admin/sections/timesheets/{TimesheetsApp.vue,RosterList.vue,DayBar.vue,useTimesheets.js}` + tests, real `main.js`
- Modify: `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`
- Test: Vitest beside each file

**Interfaces:** Consumes Task 1's payload; URL state `?person=&month=` (the shared `urlState` idiom). `useTimesheets()` holds the payload, the selected person/month, the only-flagged filter, and the write calls (Task 2 endpoints), re-applying each answer.

- [ ] **Step 1: Write the failing component tests:** roster list selects a person (`?person=`); KPI tiles read the payload; the day table shows in→out/hours/pay/flag chips, a day-off row offers "Add a shift", the only-flagged filter hides clean rows; relative/"on shift" from `serverNow` not the client clock; the needs-a-look banner lists issues and each opens the dialog; the day-bar is presentational from `days`; a leaver's past month renders.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement per the design file** (replicate its values; Greek copy, `el-GR` month/day names — the `en-GB` mock is a trap). **Step 4: PASS + build. Commit.**

### Task 5: The Vue edit dialog — add, edit, delete

**Files:**
- Create: `frontend/src/admin/sections/timesheets/EditDialog.vue` + test
- Modify: `TimesheetsApp.vue`, `useTimesheets.js`, `el.js`
- Test: Vitest

**Interfaces:** Opens from a row's Edit or a day's "Add"; fields are a **date** + in/out times with ±15-min nudges; a live hours/pay preview; the server's validation messages echoed; Save and Delete-behind-confirm. No reason field, no audit trail (dropped). Posts full ISO datetimes.

- [ ] **Step 1: Write the failing tests:** the ±15 nudge; the live preview (hours/pay from the typed times, €0/"no check-out" when out is blank, "on shift" when blank & today); a >16h preview shows the error and disables Save; editing an out-of-bounds entry opens and lets the manager set a valid value; Delete asks to confirm then calls DELETE; add from a day-off row posts the chosen date; a 409/422 from the server shows under the field and writes nothing locally; the dialog closes on success and the month re-reads.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: PASS + build, then the whole PHP suite once (last task). Commit.**

---

## Deploy order (spec §3)

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_api_permissions_for_timesheets.php` (no scans migration — editing is not audited).
3. `ddev exec php migrations/sync_po_strings.php`.

## Manual checklist (owner)

- Open a month with a forgotten clock-out; edit the check-out; watch the flag clear and the total rise.
- Add a missed shift on a day off; delete it; confirm it is gone from the DB (not hidden).
- Open the live 26,312 h typo row and correct its check-out to a sane time (it must open, not choke).
- Confirm `/admin/scans/user` bookmarks land on the new page.
