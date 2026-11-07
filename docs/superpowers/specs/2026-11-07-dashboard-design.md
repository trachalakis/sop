# Back-office Dashboard (B0) — design

**Date:** 2026-11-07
**Design reference:** `design/B0 - Dashboard/BODashboard.dc.html` (+ `README.md`). Laptop, responsive to mobile.
**Scope (owner's call):** the back-office **home page for the manager role (≡ webmaster)** — today's trading at a
glance, what's live right now, and staff today — **minus the "Needs attention / N things need you" section**, which is
deferred to a later round.
**Replaces:** the current `/admin/` behaviour (`Application\Actions\Admin\Homepage`, which **302-redirects to
`/admin/reports`**). The Dashboard **takes over `/admin/`**; Reports stays at `/admin/reports`.

## Intent

When a webmaster opens the back office they currently get bounced to the Reports page. This gives them a real home: a
read-only dashboard that shows **today's trading** (sales, guests, per-guest, orders; a sales-by-hour chart; the top
sellers), **what's happening right now** (open tables and their running total, reservations still to come, take-away
still to collect, printers offline), and **staff today** (who's on, hours, wage). It **measures nothing new** — every
figure is read from a service the app already has. It is the design's "today's trading, what's live right now" board,
with the "what needs you" column left out for now.

## Goals

- **The back-office front door**: `/admin/` renders the Dashboard (the webmaster already lands on `/admin/` after
  login, so they land here). A **"Dashboard"** link is added to the admin sidebar, marked active on `/admin/`.
- **Today's trading** (KPIs + sales-by-hour chart + top sellers), from `Application\Services\ReportService` over the
  **current trading day** (05:00→02:00 Europe/Athens, as Reports uses). KPIs carry the design's **comparison to the
  same weekday last week, up to the same time of day** (a `+/-%` delta), where that comparison is reportable.
- **"Right now"** — a live status panel: open tables + running total, reservations still to come today, take-away to
  collect (the unpaid list), printers offline. Each row links to the relevant screen.
- **Staff today** — on-shift count, hours worked today, wage so far (and its share of today's sales), and chips of
  who's on shift; links to "Who's working".
- **Live** (auto-refreshes on a poll, like the attendance page) and **responsive** to mobile (the design stacks its
  columns at ≤820px), Greek UI, on the admin shell.

## Non-goals

- **No "Needs attention" section** (the "N things need you" column — failed print jobs, no-checkout shifts, shopping
  not printed, out-of-stock, high food-cost). Deferred to a future round; leave a clean seam for it.
- **No delivery row.** The app has **no delivery system** (no delivery app/routes); the design's "Delivery out" live
  row and the "… · N delivery" fragment of the Orders KPI are dropped.
- No write actions, no new role, no new *kind* of measurement, and no change to how any **existing** figure behaves.
  Small **additive, read-only** extensions to the services **are** allowed where the design needs a slice they don't
  yet expose (a per-item sales ranking, the orders count, a trading-day scan window) — each must reuse the **same
  populations, pricing and trading-day window** the service already uses, so a Dashboard figure can never disagree
  with the Reports figure it mirrors. The Dashboard adds no second computation of an existing number.
- Not the Reports page: Reports keeps its own screen, period controls, CSV export and print at `/admin/reports`. The
  Dashboard is the fixed "today" board, not a configurable report.

## Anti-goals

- A second place that **computes** trading figures. Every KPI/chart/top-seller number comes from `ReportService`
  (the same service Reports uses), not a re-derivation — if the two disagree it is a bug.
- "Now"/"today"/running figures taken from the **client clock** (must come from the server payload).
- A dashboard that **breaks when a data source is empty or not reportable** (no orders yet today, no one on shift, a
  comparison week that predates `ReportPeriod::FORMAT_CHANGED_AT`): each panel must degrade to an empty/!!—!! state,
  not error.

## The sections (what each shows and where its data comes from)

Read from the code; all are existing read paths:

- **Page head** — "Dashboard" + a date line: the trading day in el-GR and the server "now" (no client clock). "Open
  since …" may be the first order's time of the trading day, or dropped if not cheap — builder's call.
- **KPIs (4 tiles)** — from `ReportService`/`ReportPeriod` for the current trading day:
  - **Sales** (money taken so far) with the same-weekday-last-week delta.
  - **Guests** (covers) with its delta.
  - **Per guest** (sales ÷ guests) with its delta.
  - **Orders** (count) with the sub "N at table · M take-away" (**no delivery**); no delta.
  The comparison is "last week at this hour": the same trading weekday one week back, bounded to the **same elapsed
  time** into the trading day, so a half-finished evening compares against a half-finished evening. Where the
  comparison period is not reportable (before `FORMAT_CHANGED_AT`), show the value with **no delta** rather than a
  wrong one.
- **Sales by hour** — the trading day's hourly sales bars (12 hours, the design's 12:00→00:00 shape generalised to the
  trading day), from `ReportService`'s by-hour data; hover shows the hour + amount; a total; zero/future hours muted.
- **Selling today** — the top sellers so far by money, from `ReportService`'s menu-item breakdown: rank, name,
  category, quantity, money. Links to `/admin/reports`.
- **Right now** (live): each row is a count/badge + title + sub + value + link:
  - **Open tables** + running total — dine-in orders still open (`ReportService`'s live open-tables panel, "the one
    thing it still shows"; or `OrdersRepository`). Links to the tables/orders screen.
  - **Reservations still to come** — today's remaining reservations (`ReservationsRepository`, trading day, occupying
    statuses, start still ahead of "now"), with the next one named. Links to `/reservations-app/` (or the reservations
    screen).
  - **Take-away to collect** — the unpaid take-out list (`OrdersRepository::findActiveTakeOutOrders()` / the take-out
    `ListData` owed total + count). Links to `/take-out/`.
  - **Printers offline** — printers not reporting (`Domain\Services\PrinterHealth` over `PrintersRepository`:
    `neverSeen`/`notSeen`). Links to `/admin/printers`.
  - (**No delivery row.**)
- **Staff today** — `on shift now` (`ScansRepository::countOnShiftNow()`), `hours today` and `wage today`
  (`ScansReportService` / the scans salary sum for the trading day), `wage as % of sales today`, and chips of the
  names on shift (the attendance roster). Links to `/admin/attendance`.

## Read API & page

- `GET /admin/api/dashboard` → `Application\Actions\Admin\Api\Dashboard\ListData::payload(?now)` — the one builder the
  page props and the poll answer, so first paint and first poll cannot disagree. It assembles the KPIs, chart, top
  sellers, the "right now" rows, and staff-today from the services above; `serverNow` is Athens ISO-8601 with offset.
- `GET /admin/` → the repurposed `Admin\Homepage` action renders `admin/bo_skeleton.twig` (`section: 'dashboard'`,
  `pageTitle`, `activeNavLink`, `props` = the payload) instead of redirecting. The Vue section is
  `frontend/src/admin/sections/dashboard/`. `/admin/report` and `/admin/reports` are unaffected; the sidebar
  (`src/templates/admin/partials/bo_shell.twig`) gains a Dashboard link to `/admin/` marked active there.
- **Live**: the section polls `GET /admin/api/dashboard` (interval in the range the attendance page uses, ~15–30 s);
  **no client clock** — every figure and "now" come from the payload's `serverNow`; a structural test globs the
  section for `Date.now(`/`new Date()`/`performance.now(`. A failed poll shows a quiet stale notice, not an error.
- **Responsive**: the design's laptop two-column body collapses to a single column and a 2-up KPI grid at ≤820px
  (the mockup's breakpoint); the admin shell already handles the sidebar on mobile.

## Permissions & deploy

- `/admin/` is already the webmaster front door (no permission row ⇒ webmaster-only), which matches "manager ≡
  webmaster" — so **no page-permission change** is needed. The new JSON path `/admin/api/dashboard` gets a
  `user_permissions` row (roleless ⇒ webmaster-only, the established pattern), via a small idempotent migration
  mirroring `add_api_permissions_for_*`. No new role, no schema change, no `sync_po_strings` (Vue copy via
  `messages/el.js`).
- Front-end: the admin section builds from `frontend/src/admin/sections/dashboard/main.js`; `bo_skeleton.twig` reads
  it through `vite_asset('src/admin/dashboard/main.js')` (the admin entry convention).

## Builder-check resolutions (binding)

The builder-check confirmed most panels are reachable as described; three needed a decision because the named service
doesn't yet expose the exact slice. Resolved (my calls), all honouring the relaxed non-goal above:

1. **Top sellers = per-menu-item ranking (new additive read).** `ReportService` only has `categories()` (grouped by
   `menu_sections`), not per item — but the design clearly shows **items** ("Grilled chicken", "Greek salad", …), so a
   category fallback is wrong and cutting the panel loses a core section. Add a **new per-item aggregation** to
   `ReportService` (e.g. `topItems(period, limit)`): the same order-entry population, pricing and period as
   `categories()`, grouped by menu item, returning rank/name/category/quantity/money, ordered by money. Pin it with a
   test that its summed money reconciles against `categories()`/`overview()` for the same period (so it can't drift
   from Reports).
2. **Orders KPI: publish the existing count + add a take-away count.** `headlineFigures()` already computes the total
   `orders` count but `figures()` drops it; expose it, and add a **take-away** count (orders in the period with
   `table IS NULL`). The tile value is the total; the sub is "N at table · M take-away" (**no delivery**). "At table"
   is the existing `kpis.tables` count. This is an additive expose, not a new figure.
3. **Staff hours/wage use the trading-day window (new additive scan query).** There is no trading-day scan query today
   (`scansCheckedInOnDay` is a calendar `[midnight,+1d)`, which Attendance uses). Because the tile shows **wage as % of
   today's (trading-day) sales**, wage and sales must share the **05:00→02:00** window, so add a trading-day-windowed
   scan read (a new `ScansRepository` method over the `ReportPeriod` bounds) and sum minutes/salary via
   `ScansReportService`. `on shift now` (count + name chips) stays **"now"-based** (`countOnShiftNow()` + the live
   roster), not day-windowed. Accept that the Dashboard's trading-day "hours today" can differ slightly from the
   Attendance page's calendar-day "hours today" for a shift that starts in the 00:00–05:00 small hours — the Dashboard
   is a trading-day board.

Everything else the builder-check verified reachable with no change: the KPI **comparisons** ("same weekday last week
up to the same elapsed time", with the `FORMAT_CHANGED_AT` null-comparison fallback) via `ReportPeriod::for('today')`
→ `overview()['kpis'][…].comparison`; the **by-hour** series via `overview()['hours']`; **open tables + running
total** via `ReportService::openTables(null, ?now)`; **reservations to come** via
`ReservationsRepository::reservationsForTradingDay()` (filter `occupies()` + start ahead of `now`, name the next);
**take-away to collect** via `OrdersRepository::findActiveTakeOutOrders()` / `TakeOutApp\Api\ListData`; **printers
offline** via `PrinterHealth` over all printers (count `neverSeen`/`notSeen`); the **on-shift** count/names via
`ScansRepository::countOnShiftNow()`; and the `/admin/` wiring (repurpose `Admin\Homepage`, add `/admin/api/dashboard`,
mirror the `reports`/`printers` Vue-section + `vite_asset` pattern).

## What's left to the builder

- The exact `ReportService`/`ReportPeriod` calls for today's figures, the by-hour series, the top sellers, and the
  "same weekday last week up to the same elapsed time" comparison (and the graceful no-delta fallback when the
  comparison is not reportable) — reuse what the Reports page's `Api\Reports\ListReport` already does rather than
  re-deriving.
- The precise "right now" queries (open tables + running total, reservations-to-come with the next named, take-away
  owed, printers offline) against the named services, and the staff-today figures from scans — all read-only, all
  from `serverNow`.
- The JSON payload shape (`ListData::payload`) for the page props and the poll, the poll interval and the stale
  handling (mirror the attendance section), the structural no-client-clock test, and the admin-shell/Vite wiring
  (mirror an existing admin Vue section such as `reports` or `printers`).
- The design's exact values (colours, radii, spacing, type, the dark sidebar), `el-GR` formatting, the empty/not-yet
  states for each panel, and the "Dashboard" sidebar link + active state.
- Whether "open since …" in the date line is worth deriving from the first order of the trading day.
