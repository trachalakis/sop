# Reports page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A back-office Reports screen with an Overview and a Per-waiter view over any of five periods, each figure carrying its comparison with the matching previous period.

**Architecture:** A read-only JSON API under `/admin/api/reports` over aggregate SQL — never a hydration loop — behind a Vue section rendered through `admin/bo_skeleton.twig`. One service decides what a period means, one SQL fragment decides what a line of money is, and one service answers both views so the overview and the per-waiter figures cannot disagree.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI 7, Doctrine ORM 3 (raw DBAL for the aggregates), PostgreSQL 17, Vue 3.5 `<script setup>`, Vite 6, Vitest 3, PHPUnit 11, DDEV.

**Spec:** `docs/superpowers/specs/2026-10-27-reports-page-design.md`

## Global Constraints

- The **trading day is 05:00 + 21 hours** (ends 02:00), matching `Application\Actions\Admin\Report`. Never a calendar day.
- `FORMAT_CHANGED_AT = '2024-01-01'`. A period ending before it is **not reported**; one straddling it reports the covered part and says so. Never silently included.
- A line total is `round(x, 1)` — **10 cents**, not the cent. Every comparison uses that precision.
- **Aggregates are SQL.** No figure may be computed by hydrating orders or entries.
- The SQL line total must reproduce `OrderEntry::getPrice()`'s **float** arithmetic, in the same operation order, including its **two literal weight branches**. The algebraically identical `price * weight / 1000` is forbidden: over the 372 weights in the old era the two forms differ for 2.8 million unit prices, and at 1 g the difference survives rounding as a whole 10 cents.
- **Sales** is every order in the window whatever its status — `PAID`, `OPEN`, `CLOSED`.
- **Self-meals and take-away are in sales and out of waiter stats**, as `OrdersReportService` has it. So **waiter sales do not sum to total sales**, and a waiter's share is a share of **waiter-attributed sales**, labelled as such.
- **Tables served** counts orders with a table. **Sales per guest** uses table orders that are not `isDrinksOnly()`, the covers rule of `OrdersReportService`. **Each KPI names its own denominator in its subtitle.**
- The **team figure** is the **pooled ratio** (team sales ÷ team tables), never the mean of waiter ratios.
- **Hour buckets** use the order's `created_at` (72% of entries have none). A **total** for `today`/`yesterday`, a **per-day average** for `week`/`month`.
- **Cancellations** belong to a period by the **order's** `created_at`, count **rows**, and **stay in sales** — reported beside it, never deducted.
- **Open tables are always live**: they ignore the period and the menu filter, and obey the waiter filter only in the per-waiter view.
- The **menu filter keeps an order if any entry belongs to the menu** (the legacy page uses whichever entry comes first). Agreement tests therefore run **unfiltered**.
- Every id — route placeholder and query alike — through `Application\Http\RouteId`.
- A present query key validates or **422**, except `period`, `view` and `menu`, which the **page** sanitises.
- Greek copy through `t()` from `frontend/src/admin/messages/el.js`; **no Greek literal in a `.vue`**. New CSS takes the `bo-` prefix with existing tokens and no raw hex.
- **`/admin/report` is not retired, linked-away from, or modified.** It also holds the owner's uncommitted work.

## Review Focus

1. **A custom range straddling `FORMAT_CHANGED_AT`** — reports only the covered part, flags it, and never silently includes 2023. Pinned in Task 1.
2. **A period whose comparison window is empty** (the first week of data, a custom range) — a delta against zero must render as "no comparison", not `+∞`, `NaN` or `+100%`. Pinned in Tasks 3 and 9.
3. **A waiter with no sales in the period** — "per table" and "per guest" divide by zero, and the share bar divides by a zero team total. Pinned in Task 6.
4. **Orders with a null waiter** (2,666 self-meals) — a naive `GROUP BY waiter_id` invents a phantom "no waiter" row that then appears in the waiter list and the share maths. Pinned in Task 4.
5. **A trading day crossing a DST change** — 05:00 + 21 hours is 20 or 22 wall-clock hours twice a year, and the hour buckets must not gain or lose one. Pinned in Task 1.

---

## Task 1: `ReportPeriod` — the trading day, the periods, the comparisons

**Files:**
- Create: `src/Application/Services/ReportPeriod.php`
- Test: `tests/Unit/ReportPeriodTest.php`

**Interfaces:**
- Produces: `ReportPeriod::for(string $period, ?string $from, ?string $to, DateTimeImmutable $now): self`; readonly `start`, `end`, `comparisonStart`, `comparisonEnd` (all `?DateTimeImmutable`), `label`, `comparisonLabel` (`string`), `truncatedAt` (`?DateTimeImmutable`), `reportable` (`bool`); `const FORMAT_CHANGED_AT = '2024-01-01'`; `const PERIODS = ['today','yesterday','week','month','custom']`; `static sanitise(?string $period): string` returning a member of `PERIODS` (`'today'` for anything else).

- [ ] **Step 1: Write the failing tests.** A pure class, so cover it densely. `today` at 2026-10-20 14:00 → start 2026-10-20 05:00, end 14:00, label carries "so far", comparison 2026-10-13 05:00→14:00 (**the same clock time**, not the whole day). `today` at 01:00 → the **previous** calendar day's trading day, as `Report`'s `format('G') <= 4` does. `yesterday` → a full 05:00→02:00 window, comparison the same weekday a week earlier. `week` → Monday 05:00 → now, one continuous range, comparison the previous week cut to the same number of days. `month` → the 1st at 05:00 → now, comparison the same number of days of the previous month. `month` at 01:00 on the 1st → the **previous** month. `custom` with `from`/`to` → 05:00 on `from` through 02:00 after `to`, `comparisonStart` null and `comparisonLabel` empty. A range ending before `FORMAT_CHANGED_AT` → `reportable` false. A range straddling it → `start` moved to the cutoff and `truncatedAt` set. A trading day crossing both DST transitions (2026-03-29 and 2026-10-25 in Europe/Athens) → `end` is exactly 21 hours after `start`. `sanitise('rubbish')` → `'today'`.
- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit --filter ReportPeriodTest`
- [ ] **Step 3: Implement `ReportPeriod`.** Construct from a `DateTimeImmutable` in the app's timezone; derive the trading day by subtracting 5 hours, taking the date, then adding 5. The labels are Greek and come from the spec's design file reading (`periodText`, `vs`); keep them in this class, not in `el.js`, because the API answers them.
- [ ] **Step 4: Run to verify it passes.**
- [ ] **Step 5: Commit.**

## Task 2: The money expression, and the test that proves it

**Files:**
- Create: `src/Application/Services/ReportSql.php`
- Test: `tests/Functional/ReportMoneyTest.php`

**Interfaces:**
- Produces: `ReportSql::lineTotal(string $entryAlias = 'e'): string` — a SQL expression for one `order_entries` row's total, including its extras as a correlated subquery; `ReportSql::orderTotal(string $orderAlias = 'o'): string` — the same summed over an order's entries.

- [ ] **Step 1: Write the failing test.** The keystone of this plan, so it is written first and it is strict.
  - `test_the_sql_line_total_equals_the_entity_for_every_order_in_a_busy_month`: for every order in **2024-08** (3,829 orders / 32,571 entries), compare `ReportSql::orderTotal()` against the hydrated `Order::getPrice()`. Assert **every** order matches, and on failure report the first ten with id, SQL value and PHP value. Not a sample.
  - `test_the_sql_sales_total_equals_the_legacy_service`: the SQL sum over 2024-08 equals `OrdersReportService::buildReport()`'s `sales` for the same orders. This is what "must agree with `/admin/report`" means, so it is a test rather than a claim.
  - `test_the_weight_branches_are_not_simplified`: a seeded entry at **weight 1 g, unit 50.00, quantity 1** totals **0.00**, not 0.10. This is the Global Constraint that the obvious simplification is wrong; `tests/Unit/OldPriceFormatTest.php` has the same shape for the PHP side.
  - `test_it_fails_rather_than_skips_when_the_month_is_absent`: assert the month's orders exist before comparing, so a database without that history fails legibly instead of passing empty. **This test is the one deliberate exception to §3's "seed your own data"** — it is a characterisation test against real history.
- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit --filter ReportMoneyTest`
- [ ] **Step 3: Implement `ReportSql`.** The constraint, not the technique: the arithmetic must reproduce PHP's IEEE-754 double arithmetic in the same order — `double precision` throughout, the two weight branches written literally — and then round to one decimal the way PHP's `round($x, 1)` does. Casting to `numeric` before rounding changes the rounding input, so whether and where to cast is yours to determine with the test as the judge. **Report which technique worked** in your task report; the next three tasks depend on it.
- [ ] **Step 4: Run to verify it passes.**
- [ ] **Step 5: Commit.**

## Task 3: Overview — the KPIs and the hour buckets

**Files:**
- Create: `src/Application/Services/ReportService.php`
- Test: `tests/Functional/ReportServiceTest.php`

**Interfaces:**
- Consumes: Task 1's `ReportPeriod`, Task 2's `ReportSql`.
- Produces: `ReportService::__construct(Connection $connection)`; `overview(ReportPeriod $period, ?int $menuId): array` whose `kpis` key holds `sales`, `tables`, `guests`, `cancelled` each as `{value: float, comparison: ?float}`, and whose `hours` key holds a list of `{hour: int, sales: float, tables: int, guests: int}`.

- [ ] **Step 1: Write the failing tests.** Seed orders in the rolled-back transaction — never assume the install has any (it has 53 in 2026). Cover: sales sums `OPEN`, `CLOSED` and `PAID` alike; tables counts only orders with a table; guests counts only table orders that are not drinks-only; a **comparison window with no orders** gives `comparison: null` rather than `0.0`, so the front end can say "no comparison" (Review Focus 2); hour buckets key on the **order's** `created_at`; `week` buckets are **per-day averages** and `today` buckets are totals; an hour with no sales is present with `sales: 0.0`, not absent; the menu filter keeps an order when **any** entry matches.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement `overview()`** — one query per figure group, none per order. **Step 4: Run → PASS. Step 5: Commit.**

## Task 4: Overview — categories, waiters, cancellations

**Files:**
- Modify: `src/Application/Services/ReportService.php`
- Test: `tests/Functional/ReportServiceTest.php`

**Interfaces:**
- Produces: `overview()` gains `categories` (`{id, name, sales, share}`), `waiters` (`{id, name, tables, sales, perTable, perGuest, cancelled}`) and `cancellations` (`{rows: [{time, item, table, waiter, reason, amount}], reasons: [{reason, count}], otherCount: int}`).

- [ ] **Step 1: Write the failing tests.** An order with a **null waiter** must not produce a waiter row (Review Focus 4) — seed a self-meal and assert the waiter list excludes it while `kpis.sales` includes it. `perTable` and `perGuest` are the waiter's own sales over the waiter's own tables and guests. Cancellations belong to the period by the **order's** `created_at`: seed an order at 23:00 whose cancellation row is stamped after 02:00 and assert it still counts. `reasons` is the **top six** by folded `lower(btrim(reason))` with the rest summed into `otherCount`; seed seven distinct reasons and assert six rows plus the remainder. A cancelled line **remains in** `kpis.sales`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: Run → PASS. Step 5: Commit.**

## Task 5: Open tables, live

**Files:**
- Modify: `src/Application/Services/ReportService.php`
- Test: `tests/Functional/ReportServiceTest.php`

**Interfaces:**
- Produces: `ReportService::openTables(?int $waiterId): array` → `{count, total, guests, rows: [{table, waiter, guests, minutes, total}]}`. **`overview()` gains an `openTables` key holding `openTables(null)`**, so Task 7 has one payload to answer with.

- [ ] **Step 1: Write the failing tests.** It uses `OrdersRepository::findActiveTableOrders()`'s definition of open. Assert it **ignores the period entirely** (seed an open order outside the period and assert it is still listed) and **ignores the menu filter**; that `waiterId` filters the rows; that `minutes` comes from `created_at` to now; and that an open order whose table row is missing does not break the panel.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: Run → PASS. Step 5: Commit.**

## Task 6: The per-waiter view

**Files:**
- Modify: `src/Application/Services/ReportService.php`
- Test: `tests/Functional/ReportServiceTest.php`

**Interfaces:**
- Produces: `ReportService::waiters(ReportPeriod $period, ?int $menuId, ?int $waiterId): array` → `{list: [{id, name, sales, tables, guests, share}], selected: {id, name, kpis, hours, pace, categories, cancellations, openTables}|null}`, where `kpis` entries are `{value, team, kind: 'share'|'average'}` and `pace` holds `tableMinutes`, `itemsPerGuest`, `drinksShare`, each `{value, team, sampleSize?}`.

- [ ] **Step 1: Write the failing tests.** The agreement test first: **the team figure equals the overview's KPI** for the same period and filters — one service, one query set. Then: `share` is of **waiter-attributed** sales, not of `overview.kpis.sales`, and a seeded self-meal makes the two differ, which the test asserts explicitly. A **waiter with no sales** gives `perTable`/`perGuest` of `0.0` and a `share` of `0.0`, never a division by zero (Review Focus 3). The team's `perTable` is the **pooled ratio**, which a fixture of two waiters with different table counts distinguishes from the mean of their ratios. `tableMinutes` carries a `sampleSize`, because 1,884 orders have no `paid_at`. `hours` includes zero hours. `waiterId` null selects the top waiter by sales.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: Run → PASS. Step 5: Commit.**

## Task 7: `GET /admin/api/reports`, and the permissions migration

**Files:**
- Create: `src/Application/Actions/Admin/Api/Reports/ListReport.php`, `src/Application/Actions/Admin/Api/Reports/ReportQuery.php`, `migrations/add_api_permissions_for_reports.php`
- Modify: `app/routes.php`, `app/dependencies.php`
- Test: `tests/Functional/ReportsApiTest.php`

**Interfaces:**
- Consumes: Tasks 1–6.
- Produces: `ReportQuery::parse(array $query, DateTimeImmutable $now): array{period: ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string,string>}`; `GET /admin/api/reports` answering `{period, filters, overview?, waiters?}`.

- [ ] **Step 1: Write the failing tests.** `view=overview` answers `overview` and no `waiters`, and the reverse. `period`, `view` and `menu` are **sanitised**, not refused — `?period=rubbish` answers 200 for today. `from`/`to` that are not dates, and `waiter` that is not a usable id, are **422** naming their own field. `waiter=999999` and `waiter=3000000000` both answer **422**, never a 500 from SQLSTATE 22003. A period before the cutoff answers 200 with `period.reportable` false and an empty body rather than 404. A period with no orders answers zeroes and empty lists. The payload for one request costs a **fixed number of queries** whatever the period holds — seed 5 orders, then 50, and assert the same count with `Tests\Support\QueryLog`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement**, registering the route in the admin group and binding `ReportService` in `app/dependencies.php`. **Step 4: Write and run the permissions migration** (copy `migrations/add_api_permissions_for_languages.php`): it grants `admin/api/reports` and `/admin/reports` to the roles allowed on `/admin/report`, which on this install is **nobody** — so it inserts nothing and must **say so** rather than looking like a silent no-op. Run it with `--dry-run` and report the output. **Step 5: Run → PASS. Step 6: Commit.**

## Task 8: CSV export

**Files:**
- Create: `src/Application/Actions/Admin/Api/Reports/ExportReport.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/ReportsApiTest.php`

**Interfaces:**
- Produces: `GET /admin/api/reports/export` answering `text/csv`.

- [ ] **Step 1: Write the failing tests.** The same query as Task 7. One row per order: time, table, waiter, **adults**, **minors**, items, total — the guest columns are there because the owner's own uncommitted edit to `report.twig` adds exactly that to the legacy page. The body opens with a **UTF-8 BOM**, because these are opened in Excel and Greek without one is mojibake; assert the first three bytes are `EF BB BF`. `Content-Disposition` carries a filename containing the period. A period before the cutoff exports a header row and nothing else. Route order: the fixed `/export` sub-path is registered **before** any `{id}` route in the group.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: Run → PASS. Step 5: Commit.**

## Task 9: The pure helpers and the Greek copy

**Files:**
- Create: `frontend/src/admin/sections/reports/reports.js`
- Modify: `frontend/src/admin/messages/el.js`
- Test: `frontend/src/admin/sections/reports/reports.test.js`

**Interfaces:**
- Produces: `money(n)`, `money0(n)`, `percent(n)`, `delta(value, comparison, metric)` → `{text, tone: 'good'|'bad'|'neutral'}`, `barHeights(buckets, pixels)` → `{heights, top, mid}`, `axisStep(max)`, `shareWidth(part, whole)`, `periodLabel(period)`.

- [ ] **Step 1: Write the failing tests.** `delta` with a **null comparison** returns the "no comparison" text and a neutral tone — never `NaN`, `+∞` or `+100%` (Review Focus 2). `delta` is **metric-aware**: the same +20% is `good` for `sales` and `bad` for `cancelled`. `money(0)` renders `€0,00` rather than an empty string. `shareWidth(5, 0)` is `'0%'`, not a division by zero. `axisStep` returns the spec's design-file ladder (100 / 200 / 500 / 1000 by magnitude) and `barHeights` scales to the tallest bucket with a minimum of 2px so a non-zero hour is visible. Assert the **literal Greek**, not an `el.js` expression — a test that builds its expectation from the same key it renders only proves `t()` is deterministic.
- [ ] **Step 2: Run to verify failure.** `cd frontend && npm test`
- [ ] **Step 3: Implement** and add the `reports:` block to `el.js`, matching the register of the five shipped section blocks.
- [ ] **Step 4: Run → PASS. Step 5: Commit.**

## Task 10: `useReports.js`

**Files:**
- Create: `frontend/src/admin/sections/reports/useReports.js`
- Test: `frontend/src/admin/sections/reports/useReports.test.js`

**Interfaces:**
- Consumes: `lib/{api,urlState,toast,errors}.js`, Task 9's helpers.
- Produces: `useReports(props)` returning `{view, period, from, to, menuId, waiterId, data, loading, reload(), pickWaiter(id)}`.

- [ ] **Step 1: Write the failing tests** (only `api` mocked). It is read-only, so there is no write path and no refusal. One `watch` over all six pieces of URL state fetches **once** per change, carrying a **sequence token** so a slow answer cannot land over a newer one — resolve two fetches out of order and assert the older is discarded. `pickWaiter` sets `view` and `waiterId` together, producing **one** fetch, not two. A failed fetch toasts and leaves the previous data on screen. The URL carries `view`, `period`, `from`, `to`, `menu`, `waiter`; `useUrlState` hands back a string or null and deletes empty values, so `period` must default rather than be trusted.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** on the `useSupplies` pattern. **Step 4: Run → PASS. Step 5: Commit.**

## Task 11: `PeriodBar.vue` and `KpiRow.vue`

**Files:**
- Create: `frontend/src/admin/sections/reports/{PeriodBar,KpiRow}.vue`
- Modify: `frontend/src/admin/styles/components.css`
- Test: one Vitest file each

**Interfaces:**
- Produces: `PeriodBar` props `{view, period, from, to, menus, menuId, periodText}`, emits `update:view`, `update:period`, `update:range`, `update:menuId`, `export`, `print`. `KpiRow` props `{kpis}` where each is `{label, value: string, delta: {text, tone}|null, vs: string}` — **already formatted**. The service answers `{value: float, comparison: ?float}` (Task 3), and `ReportsApp` maps one onto the other with Task 9's `money()` and `delta()`; no component formats money itself, so the euro sign is decided in one place.

- [ ] **Step 1: Read `design/05-back-office/BOReports.dc.html`** before writing markup — it is the binding layout for both.
- [ ] **Step 2: Write the failing tests.** The view and period controls are `role="tablist"` with `aria-selected`; the menu chips are `aria-pressed`. Custom dates reveal two date inputs and emit `update:range` **once** with both. The header's two buttons emit `export` and `print` once each; they are buttons the page acts on, not links the bar follows. A KPI card renders its label, value, delta chip and the `vs` line, and a **null delta** renders the no-comparison text with a neutral chip. Each KPI's `vs` line **names its own denominator** — assert the guests card says guests and per-table, as the design's own line does.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement**, reusing `BoSegmented`, `BoChip` and `BoField`. **Step 5: Run → PASS. Step 6: Commit.**

## Task 12: `HourChart.vue`

**Files:**
- Create: `frontend/src/admin/sections/reports/HourChart.vue`
- Modify: `frontend/src/admin/styles/components.css`, `frontend/tests/styles.test.js`
- Test: `frontend/src/admin/sections/reports/HourChart.test.js`

**Interfaces:**
- Produces: props `{buckets, note, hovered, emptyLabel}`, emits `update:hovered`.

- [ ] **Step 1: Load the `dataviz` skill** before writing the chart. The design fixes the form and the tokens fix the colours, so the skill's job here is the mark spec, the axis and the interaction rules.
- [ ] **Step 2: Write the failing tests.** Each bar is a `<button>` with an `aria-label` naming its hour and amount. Hovering **and** clicking emit `update:hovered`; **arrow keys move between bars**, which is the whole reason the design made them buttons. The hovered bar and the peak bar both carry a visible label. A zero bucket renders a minimum-height bar, not a gap. An empty `buckets` renders `emptyLabel` and no chart. The y-axis shows top, middle and 0.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement**; new CSS takes the `bo-` prefix with existing tokens, and the bar height is the one `:style` the spec allows. **Step 5: Pin the layout** in `frontend/tests/styles.test.js` — jsdom applies no stylesheet, and the Languages section shipped a table that clipped itself at two widths for exactly that reason. **Step 6: Run → PASS. Step 7: Commit.**

## Task 13: `CategoryBars.vue`, `WaiterTable.vue`, `CancellationList.vue`, `OpenTables.vue`

**Files:**
- Create: those four under `frontend/src/admin/sections/reports/`
- Modify: `frontend/src/admin/styles/components.css`
- Test: one Vitest file each

**Interfaces:**
- Produces: `CategoryBars` props `{rows, title, subtitle}`. `WaiterTable` props `{rows}`, emits `open(id)`. `CancellationList` props `{rows, reasons, otherCount, summary}`. `OpenTables` props `{data, waiterName}`.

- [ ] **Step 1: Write the failing tests.** `WaiterTable` emits `open` **once** with the waiter's id and renders the six columns the design names. `CancellationList` renders the top-six reason chips with their counts plus an "everything else" chip when `otherCount` is above zero, and each row keeps its **verbatim** reason while the chips show the folded form. `OpenTables` renders its three tiles and a row per table, and an **empty list** renders the design's "no open tables" sentence rather than three zeroes with nothing under them. `CategoryBars` with one row renders a full-width bar, and with an empty list renders its empty state.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement**, reusing `BoEmpty` for the empty states. **Step 4: Run → PASS. Step 5: Commit.**

## Task 14: `WaiterDetail.vue`

**Files:**
- Create: `frontend/src/admin/sections/reports/WaiterDetail.vue`
- Test: `frontend/src/admin/sections/reports/WaiterDetail.test.js`

**Interfaces:**
- Consumes: Tasks 12 and 13's components, Task 9's helpers.
- Produces: props `{list, selected, periodText}`, emits `pick(id)`.

- [ ] **Step 1: Write the failing tests.** The picker list shows each waiter's sales, tables, guests and share bar, and `aria-pressed` marks the selected one. A KPI of kind `share` renders "% of team" and one of kind `average` renders "vs team avg", as the design distinguishes them. A `pace` row shows the team figure beneath its own, and `tableMinutes` renders its **sample size** — the spec's anti-goals forbid presenting a sample as a total. `selected: null` renders the empty state and no KPI cards. A waiter with **zero sales** renders zeroes and a 0% share without `NaN` anywhere in the output — assert the rendered text contains no `NaN`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement. Step 4: Run → PASS. Step 5: Commit.**

## Task 15: `ReportsApp.vue`, the entry, the page action, the sidebar

**Files:**
- Create: `frontend/src/admin/sections/reports/{ReportsApp.vue,main.js}`, `src/Application/Actions/Admin/Reports.php`
- Modify: `app/routes.php`, `src/templates/admin/partials/bo_shell.twig`, `CLAUDE.md`
- Test: `frontend/src/admin/sections/reports/ReportsApp.test.js`, `tests/Functional/ReportsPageTest.php`

**Interfaces:**
- Consumes: Tasks 9–14.
- Produces: `/admin/reports?view=&period=&from=&to=&menu=&waiter=` rendering `admin/bo_skeleton.twig` with `section: 'reports'`, `pageTitle: 'Αναφορές'`, `activeNavLink: 'reports'`, `props: {data, filters, menus}`.

- [ ] **Step 1: Stub `main.js` and build**, so the Vite manifest resolves the entry before the page test asserts its filename. (`vite.config.js` skips a section directory with no `main.js`, so the entry does not exist until you create it.)
- [ ] **Step 2: Write the failing page test.** Renders `bo-app`, the Greek title, the `assets/sections/reports-*.js` script, `data-props` keys `['data','filters','menus']`. `?view=waiters` is reflected. A junk `period` falls back to today **without reaching a query**. A period before the cutoff renders the page with the not-reportable flag rather than erroring.
- [ ] **Step 3: Run to verify failure. Step 4: Implement** the page action and register `$group->get('/reports', Reports::class);`.
- [ ] **Step 5: Write the failing mount tests** (`api` mocked only). Both views mount only while on screen. Clicking a waiter row in the overview switches to the per-waiter view **and** selects that waiter in one fetch. The period control drives one fetch. A failed fetch leaves the previous figures on screen with a toast. **Drive the lifecycle, not just the mount**: a fetch answering after a period change must not overwrite the newer one — the Languages section shipped a Critical that 21 mount-only tests could not see.
- [ ] **Step 6: Implement `ReportsApp.vue`** and the real `main.js`, overwriting the stub. Handle `PeriodBar`'s two header emits: `export` opens `/admin/api/reports/export` with the current query (Task 8), and **`print` calls `window.print()` against a print stylesheet on this page** — §1.6 prefers that to a new Twig print template, so there is no new route and no second copy of the layout. Add the print rules to `components.css` behind `@media print`: the sidebar, the period bar and both header buttons are hidden, and the cards do not break across pages. Pin them in `frontend/tests/styles.test.js`, since jsdom renders no stylesheet and a mount test cannot see a `@media print` block. **Add the Reports link** to `bo_shell.twig` (the design's sidebar also shows a Settings entry; leave it out — it does not exist).
- [ ] **Step 7: Update `CLAUDE.md`** with a Reports bullet after the Languages one and the new migration in run order. Stage it with `git add -p`, taking only your own hunks and leaving the owner's trailing `design/` paragraph alone.
- [ ] **Step 8: Run `npm test && npm run build`, then `ddev exec vendor/bin/phpunit`. Step 9: Commit.**

---

## Deploy order (after merge)

1. `ddev exec php migrations/add_api_permissions_for_reports.php` — inserts nothing on this install and says so.
2. `cd frontend && npm ci && npm run build` — the legacy admin skeleton reads the same manifest, so a missing build breaks every admin page.
3. `composer install`.

**Optional, and separate:** `ddev exec php migrations/convert_2023_order_entries_to_current_price_format.php --force` converts the 2023 price format (committed at `ec0d05c`, dry-run verified, not yet run). The reports page does **not** depend on it — `FORMAT_CHANGED_AT` holds either way. Once it has run, lifting the cutoff becomes possible, which is a later decision and not this plan's.

## Manual checklist (owner, at 1280px and 390px)

- [ ] `/admin/reports` opens on Today with the five KPI cards; each delta names which period it compares with.
- [ ] Switch to Yesterday, This week, This month — the hour chart's note changes from a total to an average, and the figures move.
- [ ] Pick a custom range inside 2025; then one that starts in 2023 and confirm the screen says it is not reporting the part before 2024.
- [ ] Compare Yesterday's sales figure against `/admin/report` for the same day. **They must match.**
- [ ] Hover the hour chart, then walk it with the arrow keys; the status line follows.
- [ ] Click a waiter row; the per-waiter view opens on that waiter with the team figures beside theirs.
- [ ] Pick a waiter with no sales in the period — zeroes, no blank cards, nothing reading NaN.
- [ ] Export CSV and open it in Excel: the Greek is readable and the adults/minors columns are there.
- [ ] Filter by one menu and confirm the waiter shares still add up to a sensible total.
- [ ] 390px: the KPI cards stack, the hour chart scrolls or shrinks without clipping its axis, and the waiter table stays readable.
