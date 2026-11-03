# Who's working (Attendance) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A read-only back-office screen that shows, for a chosen day, who checked in and out — live on today, with history — over the existing `scans` table.

**Architecture:** One read endpoint `GET /admin/api/attendance?day=` whose `payload()` the page props and every poll answer (the house pattern). A Vue section on `bo_skeleton.twig` polls it on today, navigates days, and reflows to cards on phones. No writes, no schema change — corrections are made on the Timesheets page this links to.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 `<script setup>` + Vite 6 + Vitest 3; DDEV.

**Spec:** `docs/superpowers/specs/2026-11-03-whos-working-attendance-design.md`

## Global Constraints

- Pay/hours come **only** from the `Scan` methods and the snapshotted rate, so a shift prices identically here and
  on Timesheets. Running-shift math is **server-side** from the payload's `serverNow` (minutes = `intdiv(serverNow
  − checkIn, 60)`, pay = minutes/60 × snapshotted rate, same money rounding as Hours/Timesheets); the client never
  computes "now"/"today" or ticks between polls.
- A shift's **day** is its **check-in**'s Athens calendar day (`HoursSupport::athens()` / `TIMEZONE`); nothing sets
  PHP's default zone. `scans.check_in/out` are `datetimetz`; the day query binds offset-carrying midnights exactly
  as `ScansRepository::findUserScans` does.
- A missing/garbled/future `day` opens **today**, never 422 (as `ListTimesheet` does for `person`/`month`).
- All user-visible copy is Greek through `|_` / `messages/el.js`; dates/times format `el-GR` on `Europe/Athens`
  (the jsdom `en-GB` default is the test trap).
- New back-office section conventions: route under the admin group; `JsonResponse::ok`; a `user_permissions` row
  per path; the Vue entry at `frontend/src/admin/sections/attendance/main.js`; shared `admin/lib`
  (`urlState`, `api`, `errors`, `toast`). Read-only: no write endpoints, no `X-Requested-With` writes.
- Never stage the owner's 8 uncommitted WIP files; commit by name; CLAUDE.md is the controller's.

## Review Focus

- **Shift crossing midnight** — checkout shows "+1" and the shift stays on its **check-in** day (pinned in Task 1).
- **Split shift** — two rows for one person, "first/second shift" sub-line, rate line shows the day total (Task 1).
- **Forgotten check-out (open + past day)** — hours/pay "—", **0** in totals, named in the banner; distinct from a
  **running** (open + today) shift, which accrues and is counted (Task 1).
- **Day bounds** — previous stops at the earliest scan day, next stops at today, the date picker clamps to
  `[earliest, today]`; an empty day in range renders "Nobody checked in" (Tasks 1 & 3).
- **Phone reflow** — the per-day table becomes one card per person under the breakpoint; `serverNow`-driven "on
  shift now" and running hours are correct regardless of device zone (Task 3).

---

## Task 1: The read payload

**Files:**
- Modify: `src/Domain/Repositories/ScansRepository.php` (add `scansCheckedInOnDay`, `earliestScanDay`)
- Create: `src/Application/Actions/Admin/Api/Attendance/ListAttendance.php`, `src/Application/Serializers/AttendanceSerializer.php`
- Modify: `app/routes.php` (add `GET /admin/api/attendance` in the admin group)
- Test: `tests/Functional/AttendanceApiTest.php`

**Interfaces:**
- Consumes: `Scan` (`getMinutes/getSalary/isUnaccountable/getCheckIn/getCheckOut/getUser/getHourlyRate`),
  `HoursSupport::athens()`/`TIMEZONE`, the money rounding + `roleOf` helpers the Timesheets/Hours serializers use.
- Produces: `ListAttendance::payload(?string $day, ?DateTimeInterface $now = null): array` — the one builder the
  page action (Task 2) and the poll (Task 3) both call. Payload shape:
  `{ day:{key:'YYYY-MM-DD', label, today:bool, hasPrev:bool, hasNext:bool, min:'YYYY-MM-DD', max:'YYYY-MM-DD'},
     serverNow:ISO-8601-with-offset,
     summary:{people:int, shifts:int, minutes:int, pay:float},
     onShiftNow:[{scanId, name, initials, role, inAt:'HH:MM', minutes:int}],
     rows:[{scanId, name, initials, role, sub, inAt:'HH:MM', outAt:'HH:MM'|null, pastMidnight:bool,
            minutes:int|null, pay:float|null, rate:float, dayPay:float|null, status:'on_shift'|'no_checkout'|'finished', shiftIndex:int, shiftsForPerson:int}],
     totals:{people, shifts, minutes, pay, openCount, missingCount},
     banner:{missing:[{scanId, name, inAt}]}|null }`
  (chip/colour/label text are the client's; this carries numbers + the machine `status`).

- [ ] **Step 1: Write the failing tests.** `AttendanceApiTest` (live DB, so exact-set assertions use an empty-2019
  day and seeded ids, per the Timesheets suite's convention):
  - a finished shift reports `getMinutes()` minutes and `getSalary()` pay (snapshot, not current×hours), status `finished`;
  - an open shift on **today** is `on_shift`, minutes = `intdiv(serverNow−checkIn,60)` for an injected `$now`, counted in totals;
  - an open shift on a **past** day is `no_checkout`, minutes/pay null, **excluded** from totals, present in `banner.missing`;
  - a shift checked in at 23:30 that ends 00:35 next day sits on the **check-in** day with `pastMidnight:true` and `outAt:'00:35'`;
  - two shifts for one person give two rows with `shiftIndex` 1/2, `shiftsForPerson:2`, and `dayPay` = their sum;
  - a zero-rate closed row is `finished` with pay 0.0 (matches Timesheets), not hidden;
  - `summary.people` counts distinct persons, `shifts` counts rows;
  - a missing/garbled/future `day` opens today; `day.hasPrev` false when the day equals `earliestScanDay`, `hasNext` false on today; `day.min`=earliest scan day, `max`=today.
- [ ] **Step 2: Run to verify failure.**
- [ ] **Step 3: Implement.** `scansCheckedInOnDay(DateTimeInterface $dayStartAthens)` returns the day's scans with
  the user fetch-joined, bounding `check_in` to `[dayMidnightAthens, +1 day)` with offset-carrying binds like
  `findUserScans`; `earliestScanDay(): ?string` returns the Athens `YYYY-MM-DD` of the earliest `check_in`.
  `AttendanceSerializer` maps a `Scan` + `$now` to a row (status from open/today/past per the spec; running math
  server-side), and builds `onShiftNow`, `totals`, `banner`, `summary`. `ListAttendance::payload` resolves the day
  (default/clamp to `[earliest, today]`), builds the Athens `$now`, and assembles the payload. Route it.
- [ ] **Step 4: Run tests; whole PHP suite. Commit.**

**Review:** full independent review (payroll figures).

## Task 2: The page, permissions, sidebar

**Files:**
- Create: `src/Application/Actions/Admin/Attendance.php`, `migrations/add_api_permissions_for_attendance.php`,
  placeholder `frontend/src/admin/sections/attendance/main.js`
- Modify: `app/routes.php` (`GET /admin/attendance`), `src/templates/admin/partials/bo_shell.twig` (link
  «Ποιος δουλεύει» under Staff, before Timesheets)
- Test: `tests/Functional/AttendancePageTest.php`, `AdminRoutesTest.php`

**Interfaces:** Consumes `ListAttendance::payload`. `Admin\Attendance` renders `bo_skeleton.twig` with
`section: 'attendance'`, `pageTitle`, `activeNavLink: 'attendance'`, props = `ListAttendance::payload($day)` (read
`?day=` from the query, sanitised; never 422). Mirror `Admin\Timesheets`.

- [ ] **Step 1: Failing tests:** the page renders the skeleton with the payload; `GET /admin/attendance` resolves;
  the permissions migration inserts both `/admin/attendance` and `admin/api/attendance` (roles copied from a legacy
  row if any — none here, so roleless/webmaster-only and it says so).
- [ ] **Step 2: Verify failure. Step 3: Implement** (placeholder `main.js` parsing props, mounting nothing, so
  `vite_asset` resolves before Task 3). Copy the Timesheets permissions migration shape.
- [ ] **Step 4: migration `--dry-run` → apply → re-run; `sync_po_strings`; PASS + whole suite + `npm run build`. Commit.**

**Review:** self-verified (controller spot-review).

## Task 3: The Vue section — live day view, navigation, mobile

**Files:**
- Create: `frontend/src/admin/sections/attendance/{AttendanceApp.vue, OnShiftStrip.vue, DayTable.vue, DayBar.vue, useAttendance.js}` + Vitest beside each, real `main.js`, `fixtures.js`
- Modify: `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`

**Interfaces:** Consumes Task 1's payload; URL state `?day=` via `useUrlState`. `useAttendance()` holds the
payload, the selected day, and a **poll (~15 s) that runs only while the day is today**; it re-applies each answer
and bumps a request token so a slow poll can't overwrite newer figures (as `useQueue`/`useTimesheets` do). Day
navigation (prev/next/today/date-pick) sets `?day=` and re-reads.

- [ ] **Step 1: Failing component tests:** `OnShiftStrip` lists `onShiftNow` with running hours from the payload
  (not the client clock); `DayTable` shows in/out/hours/pay/rate and the three status chips, "+1" on a
  past-midnight checkout, the split-shift sub-line and day-total rate line, and the "Nobody checked in" empty
  state; `DayBar` disables prev at `day.min`, next on today, offers "Back to today" only when not today, and the
  date picker is clamped to `[min,max]`; the forgotten-check-out **banner** renders from `banner.missing`; the
  totals row reads `totals`; the poll fires only on today and re-applies answers; `el-GR` day/time formatting (the
  `en-GB` jsdom default is the trap); the page never edits a row.
- [ ] **Step 2: Verify failure. Step 3: Implement** replicating the design file's values and layout; `DayTable`
  reflows to **one card per person** under the phone breakpoint (CSS in `components.css`); mirror the
  `reports`/`timesheets` sections and shared `admin/lib`. Real `main.js` replaces the placeholder.
- [ ] **Step 4: `npm test` + `npm run build`. Commit.**

**Review:** self-verified (controller spot-review); the final whole-branch review covers the integration.
