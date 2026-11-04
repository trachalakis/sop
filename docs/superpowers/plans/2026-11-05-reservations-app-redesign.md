# Reservations app redesign — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the legacy `/reservations-app` UI with the new responsive app — R1 tablet timeline (the main view), R2 phone day-list, R3 phone form — over the existing `Reservation`/`Table` data, adding a stored booking length, a customer-requests field, and a normalised four-status model.

**Architecture:** One read `payload(?date,?now)` the three screens and every write answer; a trading-day (05:00–02:00 Athens) window; a single server-owned overlap predicate; a Vue app (R1 tablet + R2/R3 phone layouts) on the users-app skeleton. Reuses `Reservation`/`Table`; adds two columns and normalises `status`.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 + Vite 6 + Vitest 3; DDEV.

**Spec:** `docs/superpowers/specs/2026-11-05-reservations-app-redesign-design.md` (read its **Builder-check resolutions** — they are binding). Design sources: `design/03-reservations-app/source/{R1,R2,R3}*.dc.html`.

## Global Constraints

- **Today + upcoming only; trading day 05:00→02:00 Athens** (reuse `Application\Services\ReportPeriod`'s trading-day
  notion / `TIMEZONE`; NOT `findByDate`'s `DATE(date_time)`). Server owns `serverNow` and the date; bad/missing
  date → today, never 422. No client clock for "now".
- **Statuses:** `ReservationStatus` enum `pending | arrived | cancelled | no_show`; a new booking is always
  `pending`; **cancel-only, no hard delete**. `tables` = list of table **names** (decoded **defensively** — a
  legacy serialized value / `N;` / NULL → empty).
- **Overlap** = one server-owned predicate: same table name, both `pending`/`arrived`, half-open interval overlap
  on `duration_minutes`; joined booking conflicts on either name; marks both; **warning only, never a block**; on
  the read payload AND write responses.
- **Resize:** server clamps `duration_minutes` to 15-min steps, ≥ 30, ≤ end of trading day (02:00) from start.
- Reuse the `/reservations-app/*` permission row (`employee`, `terminal`); writes carry `X-Requested-With`;
  `JsonResponse::ok/error`. Front end under the users namespace (`frontend/src/users/sections/reservations/`,
  entry `users/reservations`, built by the existing glob), on `users_app/app_skeleton.twig`; Greek, `el-GR`.
- Never stage the owner's uncommitted WIP files; commit by name; CLAUDE.md is the controller's.

## Review Focus

- **Trading-day boundary:** a 01:00 booking belongs to the night before; the window is `[05:00, next 02:00)` Athens
  (T2).
- **Defensive `tables` decode:** a serialized/`N;`/NULL legacy value never crashes the payload (T1/T2).
- **Overlap predicate:** cancelled/no_show don't occupy; joined booking conflicts on either table; marks both; warning-only (T2).
- **Resize clamp:** 15-min steps, ≥30, ≤02:00-from-start, server-authoritative (T3).
- **Status normalise migration** is idempotent and total (every legacy value → one of the four) (T1).

---

## Task 1: Schema, status enum, entity

**Files:** Create `src/Domain/Enums/ReservationStatus.php`, `migrations/add_reservation_duration_and_requests.php`, `migrations/normalise_reservation_status.php`. Modify `src/Domain/Entities/Reservation.php`. Test `tests/Functional/ReservationEntityTest.php` (or unit).

- `ReservationStatus`: `pending|arrived|cancelled|no_show` with a `::occupies()` (pending/arrived true) and a `::fromLegacy(string)` mapping (uppercase/`CONFIRMED`→pending, etc.).
- Migrations (each `--dry-run`, idempotent): add `duration_minutes` INT NOT NULL DEFAULT 120 (existing rows → 120); add `customer_requests` VARCHAR NULL; normalise `status` to the four lower-case values (`CONFIRMED`→pending, `ARRIVED`→arrived, `NO_SHOW`→no_show, else→pending) printing per-value counts.
- `Reservation`: map `durationMinutes` (int) and `customerRequests` (?string); keep `status` as string but read/write through `ReservationStatus`; add a **defensive `getTables(): string[]`** that tolerates a PHP-serialized / `N;` / empty legacy value → `[]`.
- [ ] Tests: the entity round-trips the new fields; `getTables()` returns `[]` for a serialized legacy string and for `N;`; `ReservationStatus::fromLegacy` maps every live value; the migrations' `--dry-run` reports counts and rolls back. Run suite. Commit.

**Review:** full (live-data migration + defensive decode).

## Task 2: Read payload, trading-day query, overlap predicate

**Files:** Create `src/Application/Actions/ReservationsApp/Api/ListData.php` (`payload(?string $date, ?DateTimeInterface $now = null)`), `src/Application/Serializers/ReservationSerializer.php`, `src/Domain/Services/ReservationOverlap.php` (the one predicate). Modify `src/Domain/Repositories/ReservationsRepository.php` (add `reservationsForTradingDay(DateTimeImmutable $start, $end)`), `app/routes.php` (`GET /reservations-app/api/data`). Test `tests/Functional/ReservationsDataApiTest.php`.

**Interfaces — payload:** `{ date, serverNow, window:{start,end}, tables:[{id,name,position}], reservations:[{id,name,telephone,adults,minors,dateTime,durationMinutes,endTime,status,tables,customerRequests,comments,overlap:bool}] }`. Bad/missing date → today (trading day). `ReservationOverlap::conflicts($a,$b)` and a `flag(reservations[])` that sets `overlap` on both sides of every clash (pending/arrived, shared name, half-open on duration). `reservationsForTradingDay` queries `date_time` in `[05:00, next 02:00)` Athens (reuse `ReportPeriod` boundary).

- [ ] Tests (functional, seed rows, inject `$now`): a 01:00 booking shows on the previous trading day, a 04:00 one on neither-tonight; `tables` list is active tables by position; overlap flags both of two pending bookings sharing a table+time, not a cancelled/no_show one, and a joined booking clashes on either table; a serialized legacy `tables` row decodes to `[]`; bad date → today. Run suite. Commit.

**Review:** full (trading-day + overlap money-equivalent correctness).

## Task 3: Write API — create, edit, status, tables, duration

**Files:** Create `src/Application/Actions/ReservationsApp/Api/{CreateReservation,UpdateReservation,SetStatus,AssignTables,SetDuration}.php` (or a consolidated writer + thin actions), `src/Application/Actions/ReservationsApp/Api/ReservationWriter.php`. Modify `app/routes.php`. Test `tests/Functional/ReservationsWriteApiTest.php`.

- Create (always `pending`): name (required), telephone (optional → `''`), adults, minors, dateTime, tables?, customerRequests?, comments?; duration defaults 120; no past-datetime rejection; no uppercasing (trim only). Edit the same fields. SetStatus to one of the four (existing booking only). AssignTables (names of **active** tables; unknown active-table name → `validation`; empty = clears; two = joined). SetDuration → clamp (15-min steps, ≥30, ≤02:00-from-start). Each answers the refreshed `payload()` + the overlap warnings. `X-Requested-With`.
- [ ] Tests: create is pending with duration 120; telephone optional; SetDuration clamps (29→30, not-multiple→snapped, past-02:00→capped); AssignTables joins/clears/422s on unknown; SetStatus to each; a save that overlaps answers `overlap` warnings but **still saves**. Run suite. Commit.

**Review:** full (write path + clamp + overlap warnings).

## Task 4: Page, skeleton, permissions, legacy retirement

**Files:** Create `src/Application/Actions/ReservationsApp/ReservationsApp.php` (renders the skeleton with `payload()` props), placeholder `frontend/src/users/sections/reservations/main.js`. Modify `app/routes.php`. Delete the legacy `Homepage`, `CreateReservation`, `UpdateReservation`, `AssignReservationTables`, `ToggleTableLock` actions, `src/templates/reservations_app/{homepage,create_reservation,update_reservation}.twig`, and the legacy `/`, `/create`, `/update`, `/assign-tables`, `/data` routes — **after confirming** the only consumers are those twigs (grep shows all legacy calls live in `homepage.twig`; verify no iOS/other link). Test `tests/Functional/ReservationsAppPageTest.php`.

- `GET /reservations-app/` renders `users_app/app_skeleton.twig` (`section: 'reservations'`, props = `ListData::payload()`). The `/*` permission row already covers `/api/...`. `is_table_locked`/`ToggleTableLock` are dropped from the UI (column left as-is).
- [ ] Tests: the page renders with the payload; the legacy routes/actions/twigs are gone; the `/reservations-app/*` permission row still admits `employee`/`terminal`. `npm run build` emits the placeholder entry. Run suite + build. Commit.

**Review:** self-verified (controller spot-review).

## Task 5: R1 — the timeline (tablet/web)

**Files:** `frontend/src/users/sections/reservations/{ReservationsApp.vue, Timeline.vue, BookingBlock.vue, BookingDrawer.vue, useReservations.js}` + Vitest beside each, real `main.js`, `fixtures.js`; `frontend/src/users/messages/el.js`, styles.

- `useReservations` holds the payload, the selected date, the poll (refresh the now-line + arrivals), and the writes; URL/date state. Replicate R1's source: tables down the side, time across the top, blocks positioned by start/duration, the red **now line** from `serverNow`, the **"No table yet"** row, click a block → `BookingDrawer`, click an empty slot → new booking at that table+time, **drag the right edge** → `SetDuration` with a **live overlap preview** (re-run the shared predicate client-side) clamped to 15-min/≥30/≤02:00; the **Lunch/Dinner/All-day** and **Timeline/List** display toggles. Overlap-flagged blocks show the soft warning.
- [ ] Tests: blocks position by start+duration; the now line uses `serverNow` not the client clock; drag snaps to 15-min and clamps; click-empty opens a create at that table/time; the drawer edits + sets status (cancel, not delete); overlap warning renders; `el-GR` time formatting. Run tests + build. Commit.

**Review:** self-verified (controller spot-review; the final whole-branch review covers integration).

## Task 6: R2 — the day as a list (phone)

**Files:** `frontend/src/users/sections/reservations/{DayList.vue, BookingRow.vue, ActionSheet.vue}` + tests; wire into `ReservationsApp.vue` (phone layout); `el.js`, styles.

- Replicate R2: the day's bookings as a list, filters **Pending / Arrived / No table** (+ an **All** view incl. cancelled/no_show; "No table" excludes cancelled/no_show), a per-booking **action sheet** (set status, assign a table, open the form). Responsive: R1 timeline on tablet/wide, R2 list on phone.
- [ ] Tests: filters partition correctly; the action sheet sets status and opens the form; empty states; `el-GR`. Run tests + build. Commit.

**Review:** self-verified.

## Task 7: R3 — the booking form (phone), create & edit

**Files:** `frontend/src/users/sections/reservations/{BookingForm.vue}` (+ a shared steppers/table-chips component) + tests; wire from R2/R1; `el.js`, styles.

- Replicate R3: status line (read-only on create: "Pending"; editable once the booking exists), name, telephone (optional), adults/children steppers, date, time, **table chips** (flat, no areas; joining two = "— 2 tables joined"), customer requests, manager comments. **Create and edit** the same form (prefilled on edit). On choosing a table+time that collides, show the **soft overlap warning** (never blocks Save). Posts to the write API; applies the refreshed payload.
- [ ] Tests: a new booking saves as pending with the typed fields; editing prefills and updates; the overlap warning shows but Save still works; telephone optional; steppers; `el-GR`. Run tests + build, then the whole PHP suite once (last task). Commit.

**Review:** self-verified; the final whole-branch review covers the integration.

---

## Deploy order
1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_reservation_duration_and_requests.php`; `ddev exec php migrations/normalise_reservation_status.php` (both `--dry-run` first).
3. The `/reservations-app/*` permission row already admits `employee`/`terminal`; no new grant.
