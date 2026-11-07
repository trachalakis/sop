# Back-office Dashboard (B0) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the back-office Dashboard — the manager(=webmaster) home that takes over `/admin/` — a read-only, live board of today's trading, what's live right now, and staff today, assembled from the existing services.

**Architecture:** One read builder `Api\Dashboard\ListData::payload()` (`GET /admin/api/dashboard`) aggregates `ReportService` (KPIs, by-hour, top items, open tables), reservations, the take-out owed list, printer health, and scans over the current trading day; the repurposed `Admin\Homepage` renders a Vue section on the admin shell; small additive read-only methods fill the gaps the services don't yet expose.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 + Vite 6 + Vitest 3; DDEV; PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-07-dashboard-design.md` (its **Builder-check resolutions** are binding).

## Global Constraints

- **`/admin/` renders the Dashboard** (takes over the current 302-to-`/admin/reports`); Reports stays at `/admin/reports`; the admin sidebar gains a **Dashboard** link to `/admin/`, active there.
- **Manager ≡ webmaster.** `/admin/` is already webmaster-only (no page-permission change). `admin/api/dashboard` gets a roleless `user_permissions` row (webmaster-only, the established pattern).
- **Every figure comes from an existing service over the current trading day** (`ReportPeriod::for('today', null, null, $now)`, 05:00→02:00 `Europe/Athens`; build `$now` in that zone). **No disagreement with Reports** — the KPIs/chart/top-items reuse `ReportService` with the same populations/pricing. **Additive, read-only** service extensions only; no change to any existing figure's behaviour.
- **No "Needs attention" section**; **no delivery row** (no delivery system). Orders KPI sub is "N at table · M take-away".
- **No client clock**: "now"/today/figures from the payload's `serverNow`; a structural test globs the section for `Date.now(`/`new Date()`/`performance.now(`. **Live** poll (~15–30 s, mirror the attendance section's `useAttendance`); a failed poll shows a quiet stale notice.
- **Responsive** (two-column body → single column + 2-up KPI grid at ≤820px); Greek via `frontend/src/admin/messages/el.js`; `el-GR` formatting. Admin Vue-section pattern: `bo_skeleton.twig` (`section`,`pageTitle`,`activeNavLink`,`props`), entry `frontend/src/admin/sections/dashboard/main.js`, mirror the `reports`/`printers` sections.

## Review Focus

- **Empty / not-yet-trading state** — no orders yet today, nobody on shift, no reservations/take-away/offline printers: every panel renders an empty state, nothing errors (Task 2 payload test + Task 3 render test).
- **Comparison not reportable** — last week predates `FORMAT_CHANGED_AT`: KPI shows the value with **no delta**, never a wrong one (Task 1/2 — reuse `overview()`'s existing null-comparison).
- **Top-items must reconcile with Reports** — `topItems()` summed money agrees with `categories()`/`overview()` for the same period (Task 1 test).
- **Trading-day consistency** — staff wage and "% of sales" share the 05:00→02:00 window (both trading-day), not wage-calendar-day ÷ sales-trading-day (Task 2 test).
- **Trading day rolls** — a dashboard left open past 02:00/05:00 shows the new trading day on the next poll because the payload's day comes from `serverNow`, not the client (Task 3 — the poll re-reads with no client date).

---

## Task 1: `ReportService` additive reads — top items + order counts

**Files:**
- Modify: `src/Application/Services/ReportService.php` (add `topItems()` and `orderCounts()`; do not change existing methods' behaviour).
- Test: `tests/Functional/ReportServiceDashboardTest.php` (or extend the existing ReportService test).

**Interfaces:**
- Produces:
  - `ReportService::topItems(ReportPeriod $period, ?int $menuId = null, int $limit = 5): array` — a per-**menu-item** ranking over the period, the **same order-entry population and pricing as `categories()`** but grouped by menu item. Each row `{rank:int, id:int, name:string, category:string, quantity:int, money:float}`, ordered by `money` desc, capped at `$limit`. Empty array when the period is not reportable or has no sales.
  - `ReportService::orderCounts(ReportPeriod $period, ?int $menuId = null): array` → `{orders:int, atTable:int, takeAway:int}` over the period's in-window orders (mirror `headlineFigures()`'s `in_window` predicate): `orders` = total count (the figure `figures()` currently drops), `atTable` = orders with a table, `takeAway` = orders with `table_id IS NULL`. Zeroes when not reportable.

- [ ] **Step 1 (topItems test):** seed (or use a known trading-day fixture the existing ReportService tests use) a period with orders across ≥2 menu items in ≥2 categories; assert `topItems()` returns rows ordered by money desc, each with the item name + its category + summed quantity + money, and that **Σ row money == the sum of `categories()` sales for the same period** (reconciliation — it cannot drift from Reports). Assert `[]` for a non-reportable period.
- [ ] **Step 2:** Run `ddev exec vendor/bin/phpunit --filter ReportServiceDashboardTest` → FAIL.
- [ ] **Step 3:** Implement `topItems()` — a new aggregating SQL pass joining order entries → menu items → sections over the period's `[start,end)` with the same filters `categories()` uses (read `categories()` and reuse its population/pricing expressions; group by menu item; order by money; limit). Then `orderCounts()` reusing `headlineFigures()`'s `in_window` filter (`orders` total, `atTable` via the existing `TABLES` predicate, `takeAway` = `table_id IS NULL`).
- [ ] **Step 4 (orderCounts test):** assert over a known period `orders == atTable + takeAway` (every take-out order has no table, every dine-in has one) and that `atTable` equals the overview's `kpis.tables.value` for the same period. Run → PASS.
- [ ] **Step 5:** Run the full ReportService suite to confirm no existing figure changed. Commit.

**Review:** full (touches the money-reporting service).

## Task 2: Dashboard read payload, trading-day scans, route, permission, page shell

**Files:**
- Create: `src/Application/Actions/Admin/Api/Dashboard/ListData.php`; `migrations/add_api_permissions_for_dashboard.php`; placeholder `frontend/src/admin/sections/dashboard/main.js`.
- Modify: `src/Domain/Repositories/ScansRepository.php` (add `scansForTradingDay()`); `src/Application/Actions/Admin/Homepage.php` (render the section instead of redirecting); `src/templates/admin/partials/bo_shell.twig` (Dashboard link); `app/routes.php` (`GET /admin/api/dashboard`).
- Test: `tests/Functional/DashboardApiTest.php`, `tests/Functional/DashboardPageTest.php` (and update whatever test currently asserts `/admin/` 302s to `/admin/reports`).

**Interfaces:**
- Consumes: `ReportService::overview/openTables/topItems/orderCounts` (Task 1), `ReportPeriod::for('today',…)`, `ReservationsRepository::reservationsForTradingDay`, `OrdersRepository::findActiveTakeOutOrders` (or `TakeOutApp\Api\ListData`), `PrinterHealth`, `ScansRepository::countOnShiftNow` + the new `scansForTradingDay`, `ScansReportService::buildReport`.
- Produces:
  - `ScansRepository::scansForTradingDay(\DateTimeImmutable $start, \DateTimeImmutable $end): array` — scans checked in within the trading-day `[start,end)` (DATETIMETZ bounds), mirroring `scansCheckedInOnDay` but over the `ReportPeriod` window.
  - `Api\Dashboard\ListData::payload(?\DateTimeInterface $now = null): array` →
    `{ serverNow:ISO+offset, dateLine:string(el-GR trading day + now),
       kpis: { sales:{value,delta?}, guests:{value,delta?}, perGuest:{value,delta?}, orders:{value, atTable, takeAway} },
       chart: { bars:[{hour, money}], total },
       topItems: [{rank,name,category,quantity,money}],
       rightNow: { openTables:{count,total,guests}, reservations:{count,guests,next:{time,name,size}|null}, takeAway:{count,total}, printersOffline:{count} },
       staff: { onNow:int, names:[string], hoursToday:minutes, wageToday:float, wageShareOfSales:float } }`.
    KPI deltas come from `overview()`'s existing `comparison` (absent/null when not reportable → the tile shows no delta). `rightNow`/`staff` from the services above; `wageShareOfSales` = `wageToday / kpis.sales.value` (both trading-day), guarded for zero sales. `serverNow`/`dateLine` Athens.

- [ ] **Step 1 (payload test):** with `?now` fixed to a trading day that has data, assert the payload carries the four KPIs (sales/guests/perGuest with deltas where reportable, orders with atTable+takeAway summing to orders), a non-empty `chart.bars` + `total`, `topItems` rows, each `rightNow` sub-object, and `staff` with `onNow`, names, `hoursToday`, `wageToday`, and `wageShareOfSales == wageToday/sales` (same trading-day window). A second test with `?now` in an **empty** 2019 trading day returns zeroed/empty panels (no error, no delta).
- [ ] **Step 2:** Run `--filter DashboardApiTest` → FAIL.
- [ ] **Step 3:** Implement `scansForTradingDay` (mirror `scansCheckedInOnDay`, bind the `[start,end)` of `ReportPeriod::for('today')`), then `ListData::payload` assembling every section (build `$now` in the Athens zone; staff hours/wage from `scansForTradingDay` through `ScansReportService::buildReport`; on-shift names from the open scans in that set, count from `countOnShiftNow`; `reservations` filters `occupies()` + start ahead of `$now`, names the earliest). Add route `GET /admin/api/dashboard` → `ListData` inside the admin group; `admin/api/dashboard` migration (mirror `add_api_permissions_for_reports.php`, roleless).
- [ ] **Step 4 (page shell test):** `GET /admin/` renders `bo_skeleton.twig` with `section="dashboard"` and `data-props` = the payload (no longer a 302). Repurpose `Admin\Homepage`; add the Dashboard link to `bo_shell.twig`; placeholder `main.js`; update the test that asserted the old 302. Run → PASS; `cd frontend && npm run build`.
- [ ] **Step 5:** Run `ddev exec vendor/bin/phpunit --filter 'Dashboard'` + the permission migration `--dry-run`. Commit.

**Review:** full (the aggregator + trading-day consistency + the `/admin/` front-door change).

## Task 3: Vue — the Dashboard section

**Files:**
- Create under `frontend/src/admin/sections/dashboard/`: `main.js` (real mount), `DashboardApp.vue`, `useDashboard.js`, `KpiTiles.vue`, `SalesByHour.vue`, `TopItems.vue`, `RightNow.vue`, `StaffToday.vue`, `dashboard.css`, `fixtures.js`; Vitest beside each; `noClientClock.test.js`.
- Modify: `frontend/src/admin/messages/el.js` (new `dashboard` namespace).

**Interfaces:**
- Consumes: `GET /admin/api/dashboard` (Task 2) — props + poll. Mirror `frontend/src/admin/sections/attendance/useAttendance.js` for the poll (interval, `seq`/token guard, quiet stale notice, re-read with no `?day=` so the server's trading day is authoritative) and `reports`/`printers` for the admin-section structure.
- Produces: `useDashboard(props)` → payload refs + a ~15–30 s poll (request-token guard, stale notice); every figure from `serverNow`/the payload, never the client clock.

- [ ] **Step 1 (tests):** `KpiTiles.test.js` — renders the four KPIs, shows a delta chip only when the KPI carries one (none when the comparison is absent), and the Orders sub "N at table · M take-away". `useDashboard.test.js` — the poll re-reads `/admin/api/dashboard` and a stale poll is dropped by the token; the stale notice shows on a failed poll. `SalesByHour.test.js` — bars from `chart.bars` with the total; hover shows the hour+amount; the figure doesn't change when the fake clock advances (comes from the payload). `RightNow.test.js`/`StaffToday.test.js` — render the payload's rows and the empty states; wage share renders from the payload.
- [ ] **Step 2:** `cd frontend && npx vitest run src/admin/sections/dashboard` → FAIL.
- [ ] **Step 3:** Build the section: `DashboardApp.vue` (responsive two-column body → single column + 2-up KPI grid ≤820px, per the design), `useDashboard`, and the five panels (`KpiTiles`, `SalesByHour` as an inline bar chart mirroring the existing report/employee-home chart style — no charting lib, `TopItems`, `RightNow`, `StaffToday`). Greek copy in `el.js`. Replicate the design's values (dark sidebar is the shell's; the body is the mockup). Empty states per panel.
- [ ] **Step 4:** `noClientClock.test.js` globs the section sources and bans `Date.now(`/`new Date()`/`performance.now(`. Run vitest → PASS; `npm run build` emits `src/admin/sections/dashboard/main.js`; run the whole PHP suite once (last task) → green.
- [ ] **Step 5:** Commit.

**Review:** self-verified; the final whole-branch review covers the integration.
