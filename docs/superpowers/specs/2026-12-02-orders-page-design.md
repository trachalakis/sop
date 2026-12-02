# Back-office Orders page (B13) — design

**Date:** 2026-12-02
**Design reference:** `design/B13 - Orders/BOOrders.dc.html` (+ README). Laptop-first.
**Scope note:** the owner said **"replace the legacy page and dive in"** — they opted out of further
questions, so every decision below is the builder's (mine), taken from the design and the codebase; they are
binding for the plan. The design file is the visual + behavioural source of truth for look and interactions.

## Intent

A back-office screen to **browse every order over a chosen date period** — tables and take-away — with the money
each represents, filter by where it came from, and open any single order to see its lines and a short history, and
reprint its bill. It is the owner's "what did we take, and which orders" view, complementary to Reports (which is
totals and charts). It **replaces the legacy `/admin/orders`** page (today a dead visual stub) and takes its path.

## Goals

- **A period of orders**, chosen with presets (Today / Yesterday / Last 7 days / Last 30 days / Custom) and two
  date inputs, over the restaurant's trading day. The window and the "reportable" floor come from the app's
  `ReportPeriod` (05:00→02:00 Athens, 21 h), so figures line up with Reports.
- **KPI cards** (4): Orders (count in the period+kind, with a voided note), Sales (money **collected** = paid,
  not voided), Average order (value = sales ÷ paid count; a range adds a "€X/ημέρα" note = sales ÷ trading-days),
  Not paid (money owed = unpaid, not voided). (See resolution #4 for the exact formulas.)
- **A kind filter** (tablist with counts): All / Tables / Take-away. Counts are period-wide (not narrowed by the
  current kind). The KPIs and the table follow the selected kind.
- **An orders table**: columns Order (`#id` + where + a short when on narrow), Waiter, Items, Total (right),
  Payment (a Paid / Not paid / Voided pill), Time (time + day). Rows are newest-first, clickable to the drawer;
  an unpaid row is tinted, a voided row greyed. Client-side "Show N more" pagination.
- **An order drawer** (right slide-in): the where + `#id` header, a details grid (Payment, Waiter, Opened,
  Closed, Guests/Items), "What was ordered" (each line's qty · name · note · money, then Total), a short
  **History** derived from the order's own columns, and **"Print the bill again"**.
- Back-office admin shell (dark sidebar), Greek UI, laptop-first, responsive to ≤820px per the mock.
- A prominent **"Παραγγελίες" (Orders)** sidebar entry near the top (the design puts it first), with an icon.

## Non-goals

- **No Delivery.** The data model has only table vs no-table (take-away); there is no delivery concept. The
  design's Delivery filter is **dropped** — kinds are All / Tables / Take-away.
- **No card/cash breakdown.** `Order::getPaymentMethod()` is stubbed to `'BOTH'` and `OrderEntry` has no payment
  method, so the method cannot be shown reliably. The payment pill is **Paid / Not paid / Voided** only (the
  design's "Paid · card/cash" collapses to "Paid"). Reviving card/cash is a separate task.
- **No editing.** The page is read-only plus reprint: no reopen, no void/delete, no line edits. The legacy
  write actions `/admin/orders/open` and `/admin/orders/delete` (unlinked GET mutations that redirect to
  `/admin/reports`) are **left untouched and unlinked** — out of scope.
- **Not a second Reports.** No charts, no per-item breakdown, no CSV. A "Sales reports" link points to Reports.
- **No live polling.** It is a browsing tool over mostly-settled data; loaded on open, re-read on a period/kind
  change. (Today's open tables are shown with their running total, like Reports, but the page does not auto-refresh.)

## Anti-goals

- Numbers that contradict Reports on what they share: both exclude **voided** (`cancelled_at IS NOT NULL`) orders
  from sales, both use the same trading-day window and the same per-order money math (`ReportSql`). Where this
  page differs from Reports it does so **deliberately and labelled** (see "Sales vs Reports" below).
- A huge payload: the date range is capped to the **last 30 days** (the design's own min date), which bounds the
  list and lets the whole matched set paginate client-side.
- Times/days taken from the client clock (derive from the server's `serverNow`, like every other admin section).

## Sales vs Reports (a deliberate, labelled difference)

Reports' "Sales" counts **all non-cancelled** order revenue in the window, including a still-open table's running
total. This page splits that into **Sales = money collected (paid, not voided)** and **Not paid = money owed
(unpaid, not voided)**, because an orders browser is a cash-oriented view and the design asks for the split. The
two reconcile: Reports' Sales ≈ this page's Sales + Not paid. For a past period (everything paid) they match; the
difference is only today's open tables. This is documented in the page copy ("N orders paid", "still open · not in
sales") so the owner is never surprised.

## Data model (the builder's calls)

- **Orders** = the existing `Order` entity. **Kind**: `table !== null` → *table*; `table === null` → *take-away*.
  **Guests** = `adults + minors`. **Voided** = `cancelledAt !== null` (status `CANCELLED`). **Paid** = the
  `Order::isPaid()` rule (every entry paid, or price 0); **Unpaid** = not paid and not voided.
- **Order reference** (the "no" column): `#<id>` (globally unique, stable). The **take-away ticket number**
  (`ticketNumber`, per-day) appears in the *where* label, e.g. `Παραλαβή #<ticketNumber>`.
- **Where label**: table → `«<table name>» · N άτομα`; take-away → `Παραλαβή #<ticketNumber>` plus the customer
  name when the order came from an accepted online request (`TakeOutRequest.customerName`, looked up in a batch
  via `TakeOutRequestsRepository::findAcceptedByOrders`), else no name.
- **Items** = Σ line quantities. **Total** = the order total (`ReportSql::orderTotal()` / `Order::getPrice()`).
- **Lines** (drawer): each `OrderEntry` → quantity, name (`menuItem` translation in the default language),
  note (entry `notes` + any extras' names), line money (`OrderEntry::getPrice()`). A partially-cancelled line
  shows at its current (reduced) quantity — cancellations already reduced `quantity`.
- **History** (drawer): derived from the order's own columns, no stored event log:
  - opened: `createdAt` — "Άνοιξε από <waiter>" (table) / "Καταχωρήθηκε από <waiter>" (take-away);
  - then, exactly one of: voided → "Ακυρώθηκε" at `cancelledAt`; paid → "Πληρώθηκε" at `paidAt`; unpaid →
    a "still open / not paid" note (table: still at the table; take-away: waiting to be collected).
- The list/KPIs are built from **raw SQL over the range** (a new range query, reusing `ReportSql`'s line/order
  total and the `inWindow` cancelled rule), NOT by hydrating every order — only the drawer hydrates one `Order`.

## Period & window

- Presets map onto `ReportPeriod`: Today → `for('today')`, Yesterday → `for('yesterday')`, Last 7 days →
  `for('custom', today−6, today)`, Last 30 days → `for('custom', today−29, today)`, Custom → `for('custom',
  from, to)`. All honour the 05:00→02:00 trading day and the reportable floor.
- The date inputs clamp to **[today−29, today]** (the design's min/max). A `from` after `to` drags the other end
  (with a transient status note, as the mock does). This 30-day cap is always well after `FORMAT_CHANGED_AT`
  (2024-01-01), so reportability never bites in practice; if a range somehow isn't reportable the page says so
  (like Reports) rather than drawing zeroes.
- `rangeLine` text follows the mock: a single day reads "Σήμερα · <weekday d Mon> · ..." or just the day label;
  a range reads "<from> – <to> · N ημέρες".

## Read / write API & page (mirror the admin Vue-section pattern)

- **Page** `GET /admin/orders?period=&from=&to=&kind=&order=` → `Admin\Orders` action (repurposed from the stub)
  renders `admin/bo_skeleton.twig` (`section: 'orders'`, `pageTitle: 'Παραγγελίες'`, `activeNavLink: 'orders'`,
  props = the read payload). Vue section `frontend/src/admin/sections/orders/`. The old `admin/orders.twig` stub
  is **deleted** (nothing else renders it).
- **Read** `GET /admin/api/orders?period=&from=&to=&kind=` → `Api\Orders\ListData::payload(?period, ?from, ?to,
  ?kind, ?now)` — the one builder the page props and every re-read use. A query it cannot parse opens **today**,
  never 422 (the Reports/Attendance precedent). Shape:
  ```
  { serverNow,
    period: { preset, from, to, minDate, maxDate, days, rangeLine, reportable },
    kinds:  [ {key:'all'|'table'|'takeaway', label, count} ],            // period-wide counts
    kpis:   { orders, sales, averageOrder, notPaid, paidCount, unpaidCount, voidedCount, tradingDays, singleDay, toToday },
    rows:   [ {id, no:'#<id>', kind, where, waiter, items, total, status:'paid'|'unpaid'|'voided', createdAt, dayLabel} ] }
  ```
  `rows` is the full matched set (period ∩ kind), newest-first; the client paginates it (limit 40, "show more").
  Timestamps ISO-8601 with offset, Athens. Money as numbers (cents or euros — builder's choice, formatted client-side).
- **Drawer read** `GET /admin/api/orders/{id}` → `Api\Orders\ShowOrder::payload(int $id, ?now)` — hydrates the one
  order and returns `{ no, where, status, waiter, opened, closed, sizeLabel, guestsOrItems, lines:[{qty,name,note,money}],
  total, history:[{at,text,kind}] }`, or **404** when the id is unknown. This is the only endpoint that loads lines.
- **Reprint** reuses the **existing browser-compose path** (as `view_order.twig` and the take-out reprint do):
  the drawer loads the order via GraphQL `order(id:)`, composes the bill with the production receipt composer
  (`/assets/js/epos-2.24.0.js` + `receipt-canvas.js`, loaded on demand), and POSTs `{printer, xml, title}` to
  `POST /admin/print-jobs/create` (`PrintJobCreator`), targeting the **receipt printer(s)**. It reports **queued**
  (a transient status line), never "sent". Title e.g. `Απόδειξη · Παραγγελία #<id>`. No new server endpoint.
- **Permissions**: a migration adds roleless `/admin/orders` + `admin/api/orders` rows (webmaster-only until the
  Staff matrix grants them), mirroring the other pages; the unanchored `/admin/orders` row also covers
  `/admin/orders/view|open|delete` (pre-existing, unlinked). No `sync_po_strings` (Vue copy via `messages/el.js`);
  the sidebar `'Παραγγελίες'` literal already exists in `po_strings`.

## Front end (mirror the other admin sections)

- `useOrders(props)` holds the payload, `?period=&from=&to=&kind=&order=` via `useUrlState`, the client-side list
  limit (+40 "show more", reset on any period/kind change), the transient status line, and the drawer fetch. A
  period/kind change re-reads `GET /admin/api/orders`; opening a row fetches `GET /admin/api/orders/{id}`.
- Pure helpers (`orders.js`): the money/number formatting, the row/pill presentation, the `rangeLine`, the KPI
  derivations the client needs — unit-tested. **No client clock** — "today"/day labels/the range line derive from
  `serverNow`; a structural `noClientClock.test.js` globs the section (bans `Date.now(`/`new Date(`/`performance.now(`).
- Components: `OrdersApp.vue` (period row, KPIs, kind filter, table, drawer), `PeriodBar`, `KpiCards`, `KindTabs`,
  `OrdersTable`, `OrderDrawer`. `el-GR` formatting; Greek copy in `messages/el.js`.
- Replicate the design's values (colours/radii/spacing/type from the mock), the sidebar highlight behaviour the
  other pages have (the Orders link is a plain top-level nav item, no client `?`-sync needed — it is not a
  query-tabbed page), the unpaid-row tint, the voided-row grey, the empty state, and the footer note + Reports link.

## Sidebar

- Move the **Παραγγελίες** link out of the "Περισσότερα" (More) group and into the **main** group near the top
  (after Dashboard, before Menus — the design's position), given an `orders` icon (a clipboard/list SVG in the
  mock's style). `activeNavLink: 'orders'` highlights it. Remove the old no-icon entry from the More group.

## Builder-check resolutions (binding)

1. **Pagination is server-side (not the mock's client-side slice).** Real data may be thousands of orders over 30
   days, too large to ship whole. So: KPIs and kind counts come from SQL **aggregates** over the whole period
   (cheap); `rows` is a **paginated page** (`limit` default 100, `offset`), and the payload carries `total`
   (matched count). "Show N more" re-fetches `GET /admin/api/orders?…&offset=`. Same UX, bounded payload. `rows`
   carry `createdAt` (ISO+offset) and the row's `tradingDay` (ISO date); the client formats day/time labels
   (el-GR) from those and `serverNow` — no per-row Greek string built server-side, and no client clock.
2. **The list range SQL is a new query, not `orderRows`/`inWindow`.** It selects orders with `created_at` in the
   window **including voided**, computing per order: kind (`table_id IS NULL`), `items` (Σ qty), `total`
   (`ReportSql::orderTotal`), **paid** (`NOT EXISTS (entry WHERE NOT is_paid AND ReportSql::lineTotal(entry) <> 0)`
   — matches `Order::isPaid()`), `voided` (`cancelled_at IS NOT NULL`, ignoring `status`, as Reports does; a legacy
   `status='CANCELLED'` with NULL `cancelled_at` is treated as live), `ticket_number`, `adults`/`minors`, waiter
   name, table name, and the take-away customer name via `LEFT JOIN take_out_requests r ON r.order_id = o.id AND
   r.status = 'ACCEPTED'` (pick one if several; NULL name omitted). **Orders with 0 line-items are excluded**
   (empty shells). A **parity test** pins the SQL paid-flag + total against hydrated `Order::isPaid()`/`getPrice()`.
3. **Trading-day "today" and period tokens.** "Today" and all offsets are `ReportPeriod::tradingDayOf($serverNow)`,
   never the calendar date (00:00–04:59 Athens belongs to the previous trading day). B13's own `period` tokens are
   `today | yesterday | last7 | last30 | custom`; `ListData` maps them to `ReportPeriod` (`today`/`yesterday`
   direct; `last7`/`last30`/`custom` → `ReportPeriod::for('custom', from, to)`) — it does **not** pass them through
   `ReportPeriod::sanitise`. `from`/`to` are clamped to **[today−29, today]** in `ListData` (ReportPeriod doesn't
   clamp); a bad/reversed custom range is caught and opens **today**, never 422. The 02:00–05:00 gap drops orders
   from no trading day, exactly as Reports — accepted, not widened. `!reportable` → empty rows + a flag the page
   shows (never zeroes); in practice the 30-day cap is always after `FORMAT_CHANGED_AT`.
4. **KPI formulas (correcting the mock-vs-spec clash).** **Orders** = matched count **including voided** (noted
   "N ακυρωμένες, εκτός πωλήσεων") — this intentionally differs from Reports' order count; the anti-goal is about
   **sales money**, not this count. **Sales** = Σ paid, non-voided totals. **Average order VALUE = sales ÷ paid
   count** (both single-day and range — per the mock; the range note adds "€X/ημέρα" = sales ÷ `tradingDays`);
   "—" when paid count is 0. **Not paid** = Σ unpaid non-voided totals, "—" when none. **`tradingDays` = count of
   distinct trading-days in the range that have ≥1 order** (data-driven; the mock's hard-coded "Mondays closed" is
   **dropped** — the app has no closed-day concept — and so is that footer sentence, replaced by a neutral note);
   div-by-zero guarded. Money travels as **euro numbers (2dp)**, formatted client-side.
5. **Reprint ports the production bill composer.** The drawer's "Print the bill again" reuses **`ReceiptBuilder`**
   (`/assets/js/receipt-builder.js` + `epos-2.24.0.js` — the exact modules `admin/view_order.twig` uses), loaded
   on demand by a new `admin/lib` loader mirroring take-out's `COMPOSER_SCRIPTS`. It fetches the order via GraphQL
   `order(id:)` in the shape ReceiptBuilder needs, composes the **complete bill** (all families, default language
   via `DefaultLanguage`/the `languages` query, the receipt logo as `view_order.twig` fetches it), and POSTs
   `{printer, xml, title:'Απόδειξη · Παραγγελία #<id>'}` to `POST /admin/print-jobs/create` for **each active
   receipt printer** (`is_receipt_printer`). Reports **queued** via a transient status line; no receipt printer,
   no printable lines, or a 409 → a status notice, never a crash. No family/copies/paper choice. **Fallback if this
   port proves too large in its task:** the drawer's button links to the existing `/admin/orders/view?id=<id>`
   page (kept as an orphan) for the reprint — recorded so the task can degrade rather than block.
6. **Drawer details.** Lines exclude **quantity-0** (fully-cancelled) entries. Line name = menuItem default-language
   translation (`DefaultLanguage`), with a fallback label when the menuItem/translation is missing (no crash); note
   = entry `notes` + extras' names; a weighted (per-kg) line renders as an ordinary line (no special weight UI).
   **Closed** = paid → `paidAt · (paidAt−createdAt) min`; voided → "Ακυρώθηκε <cancelledAt>"; unpaid → "ακόμη
   ανοιχτή · N′" with N = (serverNow − createdAt) minutes from `serverNow`. **History** derives from the columns
   (opened by waiter at `createdAt`; then paid at `paidAt` / voided at `cancelledAt` / an open note) — the mock's
   "tickets printed" and "voided by <actor>" lines are **dropped on purpose** (no stored data; `Order` has no
   `cancelled_by`). A paid order with NULL `paidAt` shows the paid line with no time (guarded). `ShowOrder` takes
   `now` for "σήμερα". A `?order=` deep-link fetches by id regardless of the loaded period; an unknown id → **404**
   → close the drawer and clear `?order=`.
7. **Remove the legacy GET-mutation routes.** `/admin/orders/open` (`OpenOrder`) and `/admin/orders/delete`
   (`DeleteOrder`) are **removed** (routes + action classes): they are unlinked GET mutations (delete-via-URL) that
   the new page's unanchored `/admin/orders` permission grant would silently expose to any granted role. `/admin/
   orders/view` (`ViewOrder` + `view_order.twig`) is **kept** as an unlinked orphan (a read page + the reprint
   fallback; retiring it would move a GraphQL floor query and touch 4 tests — out of scope). `UserOrders`
   (`/admin/users/orders`) is unrelated and untouched.
8. **Sidebar / permissions / copy.** Move the **Παραγγελίες** link from the "Περισσότερα" group into the **main**
   group after Dashboard, before Menus, as `nav.link(activeNavLink, 'orders', '/admin/orders', 'Παραγγελίες'|_,
   false, icons.orders)` with a new `orders` clipboard icon; drop the old More-group entry. The `'Παραγγελίες'`
   literal already exists in `po_strings` (it was already a `|_` literal), so **no `sync_po_strings`**. The drawer
   reuses the existing admin drawer/overlay pattern (as `staff/PersonDrawer`/`menus/ItemDrawer` do) for
   overlay/focus/escape. **Status messages** (transient): date-clamp ("Η αρχή/το τέλος μετακινήθηκε"), the Custom
   hint ("Διάλεξε τις δύο ημερομηνίες"), and the reprint "queued" line. `rangeLine` for today is "Σήμερα · <day
   label>" — the mock's fabricated "open since 12:00" part is **dropped** (no opening-time source).

## What's left to the builder

- The exact raw-SQL range query for the list (reusing `ReportSql` expressions; deriving the per-order paid flag to
  match `Order::isPaid()`; including voided orders so they can be shown and counted but excluded from sales),
  and how KPIs/kind-counts are aggregated from it in PHP.
- The precise KPI formulas per the mock (single-day vs range notes; average = sales ÷ paid-count on a day, sales ÷
  trading-days over a range; "Not paid" = Σ unpaid totals; voided counted in Orders but noted "not in sales").
- The drawer's reprint wiring (which existing composer module to import in an admin Vue section, and the receipt-
  printer selection), modelled on `view_order.twig` and the take-out reprint.
- The exact Greek copy (presets, kinds, KPI labels/notes, pill text, drawer labels, history sentences, empty
  state, footer), modelled on the mock's English.
- The design's exact colours/radii/spacing/type, the ≤820px responsive behaviour (the mock hides Waiter/Items/Time
  columns and shows the short when-line), and the empty states.
