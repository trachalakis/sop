# Reports page — design

**Design file:** `design/05-back-office/BOReports.dc.html` (binding for layout and copy, except where §0.2
overrides it)
**Replaces, eventually:** `/admin/report` (`Application\Actions\Admin\Report`, `admin/report.twig`) — but **not in
this sub-project**; see §0.2 and §4.
**Pattern:** the sixth Vue section of the back-office redesign, same shape as Menus, Supplies, Recipes, Staff and
Languages — a JSON API under `/admin/api/reports`, a Vite entry, `admin/bo_skeleton.twig`.

## 0. Intent

The owner wants one screen that answers "how did we do, and who did it" for a day, a week or a month, with
yesterday's or last week's figure beside today's so a number means something. Today that question is answered by
`/admin/report`, which reports one trading day at a time, has no comparison, and renders twenty different figures
in one long page.

The new screen has two views. **Overview** is the house: sales, tables, averages, the shape of the day by hour,
what sold, who sold it, and what was cancelled. **Per waiter** is one person at a time against the team average,
which is the half the current page gestures at with a table and does not really answer.

Two things make this sub-project different from the five before it. First, it is **read-only** — there is no
write path, no refusal to render, no optimistic update. Second, the data is **large and derived**: 47,756 orders
and 368,942 order entries, with every price computed in PHP from the menu item price, a weight adjustment, extras
and a discount. The current page hydrates a day; this screen is asked for a month and a comparison month beside
it. That is the whole engineering problem, and §1.2 is about it.

### Goals

- One period control (Today / Yesterday / This week / This month / custom dates) that respects the **trading day**,
  not the calendar day.
- Every headline figure carries a comparison with the matching previous period, and says which period that is.
- A per-waiter view that compares one person to the team, not to zero.
- Honest empty states: this install has 53 orders in 2026, so "today" is usually empty, and that must look
  deliberate rather than broken.
- The figures must agree with `/admin/report` for the same trading day, or the owner cannot trust either.

### Non-goals

See §4. The big ones: no retiring of the legacy report, no payment-method panel, no cash drawer.

### Anti-goals — what would make this a failure even if it worked

- **A figure that disagrees with the old page for the same day.** Two reports and no way to tell which is right is
  worse than one report.
- **A number computed over a sample presented as a total.** Any figure whose data covers only part of the period
  must say so or not be shown.
- **A month view that takes ten seconds.** If the owner stops using the period control, the screen has failed at
  the thing it was built for.

## 0.1 What is actually there

Measured on the live database on 2026-10-27, not assumed.

| | |
|---|---|
| `orders` | **47,756** rows, 2023-05-05 → 2026-10-09. Statuses: `PAID` 47,740, `OPEN` 10, `CLOSED` 6. 45,872 carry `paid_at`. No `price` column — the total is derived. |
| `order_entries` | **368,942** rows. A busy month is ~3,800 orders / ~32,600 entries (2024-08); a quiet 2026 day is 1–2 orders. |
| By year | 2023: 15,387 · 2024: 16,914 · 2025: 15,402 · **2026: 53**. The bulk is historical; the present is nearly empty. |
| Guests | `orders.adults` and `orders.minors`, both `int`. `OrdersReportService` counts them only for table orders that are not `isDrinksOnly()` — the new screen must use the same rule or the numbers will not match. |
| Waiter | `orders.waiter_id` (`?User`). Null for employee self-meals, which `OrdersReportService` deliberately excludes. |
| Table time | derivable: `created_at` → `paid_at`. |
| Cancellations | `order_entry_cancellations`: **3,003** rows with `cancellation_reason` (free text) and `created_at`. **1,231 distinct reasons raw, 1,110 after trim + lower, 1,103 once final sigma is folded too** — free text with a long tail, not a vocabulary. Only **1** cancellation in the last 90 days. **The fold must match `frontend/src/admin/lib/text.js`'s `normalize()` exactly — lower, trim, strip Greek accents, and fold final sigma — written in ONE place.** `unaccent` is not installed, so a `translate()` over the accented vowels is the route. **Corrected twice after Task 4's review measured it.** The cause is not a PostgreSQL quirk: there is **no final-position capital sigma anywhere** in the 3,003 rows (the 30 containing `Σ` are all initial), so the sigma split is simply that **staff type both `λαθος` and `λαθοσ`** — real user input, which is why the fix is to fold rather than to correct the data. And **accents are the bigger half**: `ακυρο` is 176 rows across `ακυρο`/`άκυρο`, `λαθοσ τραπεζι` 149 across three spellings, and **`αλλο τραπεζι` at 55 rows would be the second chip** while under a sigma-only fold it appears as three separate ones that each miss the top six. Sigma alone gives 1,103 distinct; the full fold merges more. |
| Payment method | **Not available, on both columns.** `orders.payment_method` exists and is **NULL on all 47,756 rows** (checked after Task 4 surfaced the column). `order_entries._payment_method` is unmapped by Doctrine, holds CREDIT_CARD 37,933 / CASH 25,115 / `''` 36,963 / NULL 268,931, and **was last written on 2023-08-24**. `Order::getPaymentMethod()` is dead code: an unconditional `return 'BOTH';` sits above logic that calls `OrderEntry::getPaymentMethod()`, which **does not exist** — the early return is what stops it fataling. |
| Seating time | **Does not exist.** `Table` holds only id, isActive, name, position. A table is "open" only because an order exists, so there is no seated-but-not-ordered state and no "time from seating to first order". |
| Open tables | `OrdersRepository::findActiveTableOrders()`, already used by `Admin\Homepage`. |
| Drinks | `MenuItem::getIsDrink()` — so a drinks share of sales is computable. |
| Food cost | `RecipesRepository::findMenuItemRecipes()` + `Recipe::getFoodCost($date)`, as `OrdersReportService` already does. |
| Labour | `ScansReportService` over `scans` gives man-hours and salaries per role. The design shows neither. |
| Trading day | `Report` defines it as **05:00 + 21 hours** (ends 02:00). Not a calendar day. Everything here follows it. Only **15 orders** in the whole modern era fall in the 02:00–05:00 dead zone, so a continuous week/month range costs almost nothing (§1.1). |
| Real service hours | **10:00 → 01:00**, peaking at **13:00–14:00** (4,224 / 4,168 orders). The design's fixed 12:00–23:00 bars would hide 522 lunch orders and 157 after midnight. This is not a dinner-only restaurant. |
| Rounding | `OrderEntry::getPrice()` ends in `round($x, 1)` — **every line total is rounded to the nearest 10 cents**, then `Order::getPrice()` sums those floats. "To the cent" is the wrong tolerance for any comparison (§1.2). |
| Entry timestamps | **267,042 of 368,942 `order_entries` have a null `created_at`** (72%). Nothing may be bucketed by entry time; the order's time is the only one available. |
| Self-meals & take-away | 2,666 orders carry an `employee_id` and no table; 2,700 more are take-away (null table). `OrdersReportService` puts both in total sales and keeps a waiter-less order out of waiter stats — so **waiter sales do not sum to total sales** (§1.3). **Corrected after Task 4 measured it:** this row and `OrdersReportService`'s own comment both used to say those self-meals have *no waiter*. They do — **2,665 of the 2,666 carry a `user_id`**, and exactly **one** order in all 47,756 has none (id 48235, 2026-05-25). So an employee's meal keyed to a waiter stays in that waiter's sales, and having no table keeps it out of their tables and covers. Mirror the legacy **condition** (`waiter !== null`), never its comment. The phantom-row hazard is unchanged, because it is a property of `GROUP BY user_id`, not of how many rows hit it. |
| Permissions | **No `user_permissions` row matches `/admin/report`** — the nine rows cover `/orders-app/*`, `/reservations-app/*`, `/users-app/*`, shopping lists, print jobs and graph-ql. The legacy report is webmaster-only today, as every `/admin/*` page is. |

### 0.1.1 The price format era — the fact that shapes §1.2

The order data is in **two incompatible formats**, with a six-month hole between them:

| Era | Span | Entries | Shape |
|---|---|---|---|
| Old | 2023-05-05 → **2023-11-05** | 101,900 | `menu_item_price = 0` on **every** entry; the real money sits in `order_entries.price` (98,366 populated) |
| — | 2023-11-06 → 2024-05-15 | **0** | no orders at all |
| Modern | **2024-05-16** → 2026-10-09 | 267,042 | `menu_item_price > 0`; `order_entries.price` is never populated |

`OrderEntry::getPrice()` carries a `hack for 2023 order entry format` branch that returned the stored `price`
column — and it is **commented out**. So for the whole old era the method returns roughly `-discount`, and
**`/admin/report` already reports about zero sales for 2023.** That is a pre-existing bug, not something this
screen introduces, and it is the reason §1.2's "if they cannot be reconciled" is a certainty rather than a
conditional.

The 14,867 (2024) and 13,833 (2025) modern entries with `menu_item_price = 0` are **not** old-format rows: they
have a menu item and no discount, and are almost certainly complimentary items — "κέρασμα" is the fourth most
common cancellation reason. They are genuinely free and must stay in the figures at zero.

Because the hole is six months wide, any cutoff date inside it is equivalent. The spec fixes a **constant**,
`2024-01-01`, rather than detecting the format from the data: detection would silently change behaviour the day
someone backfills a row.

## 0.2 Where this screen departs from the design

| The design shows | Ruling |
|---|---|
| A **Payment methods** panel (Card / Cash / Other) with a stacked bar and per-method totals | **Cut.** The data was abandoned in August 2023 (§0.1) and the accessor that would read it is dead code calling a method that does not exist. Showing a split over 17% of entries, none of them recent, would be a number the owner acts on and should not. Re-earning this panel means a decision about recording payment method at the till, which is a product change and not this screen's business |
| **"Cash in drawer expected"** — float + cash taken | **Cut, and it is the reason the panel above cannot be half-built.** This figure exists to be counted against real money in a real drawer. A wrong one is worse than none |
| **Service pace**: average table time · first order after seating · items per guest · drinks share of sales | **Three of four built.** Table time is `created_at`→`paid_at`, items per guest and drinks share are derivable. **"First order after seating" is cut**: nothing records a seating time, and an order *is* the first thing that happens to a table (§0.1) |
| An open-tables row reading **"Table 2, 5 — Seated · no order yet"** | **Cut**, same reason: a table with no order is not open as far as this database is concerned. The panel lists tables that have an order |
| **Cancellation reason chips**, one per reason | **Built as a top-6 plus "everything else", and the chip shows the commonest VERBATIM spelling of its group rather than the folded key** — the folded key reads `λαθοσ`, a misspelling, and showing the owner a misspelling to advertise our own normalisation is the wrong trade (ruled after Task 4's review). The fold stays the grouping key. Note the honest shape: in one real month the "everything else" bucket is **298 of 391 rows**, because there are 1,110 distinct reasons — the six chips are a minority of what happened, and the panel must not imply otherwise. The reasons are free text — 1,110 distinct after folding over 3,003 rows — so a chip per reason is a thousand chips. Chips fold on trim + lowercase and show the folded form; the list below keeps each row's reason verbatim |
| **Export CSV** and **Print day report** buttons | **Built.** CSV exports the period's orders, one row each, with the columns the overview shows. The print view reuses the existing legacy print route rather than a new template — see §1.6 |
| **Custom dates** button | **Built**, as two date inputs in a popover. The period control and custom dates are one piece of URL state: `?period=custom&from=&to=` |
| A **menu filter** chip group (All / À la carte / Take-away / Delivery) | **Built, from the real menus table**, not four hard-coded chips. `Report` already filters by menu id |
| The design's **Overview and Per waiter** as the only two views | Kept. The legacy page's food cost, discounts, labour, served plates/drinks, total weight, take-away split and standard deviation have **no home on this screen**, which is why §4 keeps the legacy page alive rather than retiring it |
| Hourly buckets **12:00–23:00** (12 fixed bars) | **Built from the trading day**, 05:00–02:00, and the chart shows only hours the period actually covers. A restaurant that serves lunch has sales before 12:00, and the legacy page's own lunch/dinner filter splits on 18:00 |
| A waiter **shift line** ("On shift · 17:00 – close") | **Cut.** It would have to come from `scans`, which is labour data this screen otherwise does not touch (§4 keeps labour out of scope). The waiter's name and the period text carry enough |
| Open-table **status chips** — "Part paid", "Wants the bill", "Ordered" | **Cut to one state.** Nothing records a bill request or a partial payment; an order is open or it is paid. The row shows the table, waiter, guests, elapsed time and current total, which is what the data supports |
| The **menu filter** keeping an order whose *first* entry matches | **Changed deliberately.** `Report` returns on the first entry carrying a menu item, so an order is kept or dropped by whichever line happens to come first — a coin toss for a mixed order. The new filter keeps an order if **any** entry belongs to the menu, which is what a person means by "show me take-away". This breaks exact agreement with the legacy page for mixed-menu orders, so §1.2's agreement test runs **unfiltered** |
| KPI deltas against "last Tuesday", "the Monday before", "last week", "the same days in September" | **Built, and the comparison window is part of the API's answer** (§1.3), not a label the front end guesses. "This month" compares against **the same number of days** in the previous month, as the design's "the same days in September" says — not the whole previous month |

## 1. Back end

### 1.1 The trading day and the period model

One place decides what a period means: `Application\Services\ReportPeriod`. It takes the period name (plus
`from`/`to` for custom) and a "now", and answers a value object carrying `start`, `end`, `comparisonStart`,
`comparisonEnd`, a `label` (the design's `periodText`) and a `comparisonLabel` (the design's `vs`).

- The trading day runs **05:00 to 02:00** (05:00 + 21h), matching `Report`. A request at 01:00 belongs to
  yesterday's trading day, which is what `Report` already does with its `format('G') <= 4` check.
- `today` ends at `min(now, start + 21h)`, and its label says **"so far"** while the day is still open, as the
  design does.
- `week` is Monday-to-now of the current trading week; `month` is the 1st-to-now.
- Comparison windows: `today` → the same weekday one week earlier; `yesterday` → the same weekday one week
  earlier; `week` → the previous week, same number of days; `month` → the previous month, **same number of days**.
- `custom` has **no comparison**, and the API says so rather than inventing one.
- `week` and `month` are **one continuous range** (05:00 on the first day → now), not a union of per-day trading
  windows. The difference is the 02:00–05:00 gap, which a continuous range includes and no daily report ever
  showed: **15 orders in the whole modern era** (§0.1). Simplicity wins over a discrepancy that size.
- `today`'s comparison is cut at **the same clock time** a week earlier, not the whole day. Comparing a half day
  against a full one makes "so far" always look like a collapse.
- The trading day governs everything, so at 01:00 on the 1st of a month, `month` still means the **previous**
  month — the same rule that makes `Report` show yesterday at 01:00.
- `custom` `from`/`to` are **whole trading days**: 05:00 on `from` through 02:00 after `to`.

### 1.2 The money expression — the central problem

`OrderEntry::getPrice()` computes a line total in PHP: the menu item price, scaled by `weight/1000` when a weight
is set, plus each extra, minus the line discount. `Order::getPrice()` sums its entries. There is no `price`
column, so **no sales figure can be read; every one is computed.**

The legacy page hydrates one trading day. This screen is asked for a month — ~32,600 entries in a busy one — plus
a comparison period beside it, plus hourly buckets, plus a per-waiter split. Hydrating that is the wrong shape.

So: **the aggregates are computed in SQL, and the SQL expression of a line total is written once, in one place,
and pinned against the PHP implementation by a test that compares them over real historical data.** That test is
the most important one in this sub-project. If the two drift, the new page and the old page disagree about money
and the owner cannot tell which is wrong.

The builder owns the formulation. What the spec fixes:

- One named SQL fragment for a line total, used by every aggregate, living beside the service that owns it.
- **It must reproduce `round(x, 1)` per line** — to 10 cents, not to the cent (§0.1) — and then sum. The test must
  include a line whose raw total lands exactly on a half case (`x.x5`).

  **Corrected after Task 2 measured it.** This spec originally prescribed casting to `numeric` before rounding, on
  the reasoning that the hazard was float-versus-numeric rather than the rounding mode. The mode claim holds; the
  cast prescription was wrong and would have shipped wrong money. A direct `float8 → numeric` cast **pre-rounds to
  15 digits and invents ties**: `25.549999999999997` becomes `25.55` and then rounds to `25.6`, where PHP gives
  `25.5` — 44 wrong lines in a single month. Float scaling (`floor(abs*10+0.5)/10`) loses the other way, on 2
  lines. What matches is **`round((<double expr>)::text::numeric, 1)::double precision`**: PHP's `round($x, 1)`
  rounds the shortest decimal that uniquely identifies the double, half away from zero, and PostgreSQL has printed
  exactly that shortest decimal since version 12 — so the text route hands `numeric` the same digits PHP sees. Zero
  mismatches over 238,664 adversarial values and all 267,041 modern entries. It depends on `extra_float_digits >= 1`
  (the default since 12), which `ReportMoneyTest` asserts by name rather than assuming.
- A test that runs both implementations over **a full busy month of real orders** — 2024-08 is the heaviest at
  3,829 orders / 32,571 entries — and asserts equality **order by order**, not a sample of ten.
- **The old era is out of scope for that test, and out of scope for the screen.** §0.1.1 establishes that every
  pre-2023-11-06 entry has `menu_item_price = 0` with the money in a column the live code no longer reads, so
  there is nothing to reconcile *to*: a test demanding equality there would pass only by reproducing the bug.
  Therefore:
  - `ReportPeriod` carries a constant `FORMAT_CHANGED_AT = 2024-01-01` (any date in the empty six-month hole is
    equivalent).
  - A period ending before it is **not reported**. A period straddling it reports only the part at or after it and
    **says so on screen** — never silently.
  - The API expresses this as a **flag in the payload** (`period.truncatedAt`), not a 422: a date the owner typed
    into a date input is not a malformed request, and §1.4's rule is that a page sanitises where an endpoint
    refuses.
  - The "must agree with `/admin/report`" requirement applies **from the cutoff onward only**. Before it the
    legacy page is wrong, and the spec says so rather than implying both are right.
- The money test is **the one deliberate exception to §3's "do not assume data"**: it is a characterisation test
  against real history, and if the 2024-08 era is absent it must **fail loudly rather than skip**. A skipped money
  test is the one skip nobody notices.

### 1.3 The aggregates

`Application\Services\ReportService` answers one period. Every figure is one or a few aggregate queries, never a
hydration loop.

**Who counts, and in which denominator.** These are not details; they decide every `WHERE` clause, and getting one
wrong makes two figures on the same screen disagree.

- **Sales** is every order created in the window, **whatever its status** — `PAID`, `OPEN` and `CLOSED` alike,
  matching the legacy page. An open table's running total is real money owed.
- **Self-meals and take-away stay in sales and out of waiter stats**, as `OrdersReportService` already has it.
  The consequence is load-bearing: **waiter sales do not sum to total sales** (§0.1). So the per-waiter view's
  share is a share of **waiter-attributed sales**, not of the overview's sales total, and the screen labels it
  that way. A "% of team" that cannot reach 100% is the kind of number that destroys trust in a report.
- **Tables served** counts orders **with a table**. **Average per table** divides table-order sales by that count.
  **Sales per guest** divides sales for table orders that are not `isDrinksOnly()` by the guests of those same
  orders — the covers rule `OrdersReportService` uses. Three KPIs, three different populations, and **each one's
  subtitle names its own denominator**, the way the design's "168 guests · 2.9 per table" line already does.
- The **team figure** a waiter is compared against is the **pooled ratio** (team sales ÷ team tables), not the mean
  of the waiters' own ratios. The design says "team avg"; a pooled ratio is what makes §1.3's agreement
  requirement hold.

**Hour buckets.** Bucketed by the **order's** `created_at` — 72% of entries have no timestamp at all (§0.1), so
entry time is not a choice. For `today` and `yesterday` a bucket is a **total**; for `week` and `month` it is a
**per-day average**, as the design's own "Average per hour over the week" says, and the y-axis label says which.
Buckets cover the hours the period actually spans (§0.2), not a fixed 12:00–23:00.

**Cancellations** belong to the period by **the order's** `created_at`, not the cancellation's, so a cancellation
always lands in the same period as the sale it refers to. The count is **cancellation rows** — what the design's
"N items" means — and the amount follows the legacy formula (unit price without the line discount, times the row
count). A cancelled line **remains in sales**, because `getPrice()` never reduces the quantity: cancellations are
reported *beside* sales, never deducted from them. That is today's behaviour, and changing it would make the two
pages disagree on every day that has one.

The payload shape (per view) is §1.4's business; what it must contain:

**Overview**
- KPIs: sales, tables served, average per table, sales per guest (with the guest count and guests per table),
  cancelled-after-sending total. Each with its comparison value, so the front end computes the delta from two
  numbers rather than being handed a percentage.
- Sales by hour: one bucket per hour the period covers, each with sales, tables and guests, so the hover line can
  say what the design's says.
- Sales by category: `menu_sections` by sales, with each section's share.
- Waiters: per waiter — tables, sales, sales per table, sales per guest, cancelled count. Guests follow §0.1's
  rule (table orders, not drinks-only).
- Cancellations: the period's rows with time, item name, table, waiter, reason and amount; plus the folded top-6
  reason counts and an "everything else" bucket.
- Open tables: live, from `findActiveTableOrders()` — count, total on the tables, guests, and a row per table with
  its waiter, guests, elapsed time and current total.

**Per waiter**
- The waiter list with each one's sales, tables, guests and share of team sales.
- The selected waiter's KPIs against the team: sales, tables, guests, sales per table, sales per guest, cancelled —
  each as the waiter's value, the team's value, and whether the comparison is a share or an average (the design
  shows "% of team" for the first three and "vs team avg" for the next two).
- That waiter's hourly buckets, including zero hours, which the design renders as a grey bar and "Not on shift".
- Service pace: average table time, items per guest, drinks share of sales — each with the team figure beside it
  (§0.2 cuts the fourth). **Average table time is a sample**: 1,884 orders have no `paid_at`, so the figure covers
  only those that do and must say over how many tables it was measured. §0's anti-goals forbid presenting a sample
  as a total.
- That waiter's categories, cancellations and open tables.

A hard requirement: **the overview and the per-waiter view must agree.** The team figure a waiter is compared
against is the same number the overview's KPI shows for the same period and filters. One service, one query set.

### 1.4 JSON API

One read endpoint, because there is nothing to write:

| Method & path | Query | Answer |
|---|---|---|
| `GET /admin/api/reports` | `view=overview\|waiters`, `period=today\|yesterday\|week\|month\|custom`, `from`, `to`, `menu`, `waiter` | `{period, filters, overview?, waiters?}` |

- Conventions from CLAUDE.md: the action lives in `src/Application/Actions/Admin/Api/Reports/`, answers through
  `Application\Http\JsonResponse`, and the section needs a `user_permissions` row for `admin/api/reports`.
- **Every id through `Application\Http\RouteId`** — `menu` and `waiter` are ids in a query string, and an `int4`
  overflow has produced a 500 instead of a 404 in this codebase four times.
- A present query key that does not validate is **422**, never a silent fallback — except `period`, `view` and
  `menu`, which a stale bookmark can carry and which a *page* should sanitise rather than refuse (the Languages
  page settled the same question the same way: an endpoint 422s, a page sanitises).
- `view=waiters` without a `waiter` answers the list plus the top waiter by sales, so the screen opens on
  something.
- A period with no orders answers zeroes and empty lists, **not** 404. On this install that is the common case.
- `period.truncatedAt` carries §1.2's format cutoff when the requested range reaches before it, so the screen can
  say which part it is not reporting.
- The **open-tables panel is always live**: it ignores the period entirely (the design labels it "live") and
  ignores the menu filter; in the per-waiter view it is filtered to that waiter.

### 1.5 Page action

`Application\Actions\Admin\Reports` renders `admin/bo_skeleton.twig` with `section: 'reports'`,
`pageTitle: 'Αναφορές'`, `activeNavLink: 'reports'`, and `props: {data, menus}` — the first paint comes from the
server so the screen is not empty for a round trip, exactly as the five shipped sections do. URL state: `/admin/reports?view=&period=&from=&to=&menu=&waiter=`.

*(Corrected during Task 10. This said `props: {data, filters, menus}`. There is no separate `filters` prop:
`data` is the API payload and already carries `filters`, so a second copy could disagree with it — and this
sub-project has already paid once for a field whose meaning depended on where you read it. The composable
reads `props.data.filters`.)*

A permissions migration grants **both** `admin/api/reports` and `/admin/reports` to the roles allowed on the
legacy `/admin/report`. On this install that is **nobody**: no `user_permissions` row matches it (§0.1), so the
migration inserts nothing and must **say so** rather than looking like a silent no-op — the same shape as
`migrations/add_api_permissions_for_languages.php`.

The sidebar (`admin/partials/bo_shell.twig`) gains a Reports link. The design's sidebar also shows a **Settings**
entry that does not exist yet; leave it out.

### 1.6 Export CSV and print

Two volumes Task 7 must handle, measured in Task 4: the **cancellation list is uncapped** by design, so a
whole-era custom range returns **3,001 rows** in the payload and needs a cap or pagination; and the **categories
panel publishes every section** (28 in a busy month, 43 era-wide) where the design shows seven plus "everything
else" — capping in SQL would break the sum-to-headline property, so the cap belongs to the screen.

- **CSV** is a second route, `GET /admin/api/reports/export`, taking the same query as §1.4 and answering
  `text/csv` with a `Content-Disposition` filename carrying the period. One row per order: time, table, waiter,
  guests (adults/minors — the owner's own uncommitted edit to `report.twig` adds exactly this to the legacy
  page, so it is wanted), items, total. UTF-8 with a BOM, because the owner opens these in Excel and Greek
  without a BOM is mojibake.
- **Print day report** reuses the existing legacy print route rather than a new template. If no suitable route
  exists, the button renders the browser's print dialog against a print stylesheet on the Vue page, and the spec
  prefers that over a new Twig print template.

## 2. Front end

### 2.1 Files

`frontend/src/admin/sections/reports/`, one test file each: `reports.js` (pure helpers — money and percentage
formatting, delta tone, bucket scaling, the y-axis step), `useReports.js` (the composable: URL state, one fetch,
a sequence token), `PeriodBar.vue`, `KpiRow.vue`, `HourChart.vue`, `CategoryBars.vue`, `WaiterTable.vue`,
`CancellationList.vue`, `OpenTables.vue`, `WaiterDetail.vue`, `ReportsApp.vue`, `main.js`. New CSS goes in
`frontend/src/admin/styles/components.css` with the `bo-` prefix and existing tokens only.

**Before writing the chart, load the `dataviz` skill.** The design fixes the chart's form and its colours come
from the token table, so the skill's job here is the mark spec, the axis and the interaction rules — not a new
palette.

### 2.2 The screen

Greek throughout, through `t()` — §2.3's rule. The design's English is the layout, not the copy.

The two views are the design's: a view segmented control in the header beside the title and the period text, the
period control and menu chips on a second row, Export and Print on the right. The body is the design's card grid,
with §0.2's cuts.

Behaviour the design implies and the builder must get right:

- **The hour chart's hover is the screen's one interaction.** Hovering or clicking a bar updates a status line
  below it; the bar under the pointer and the peak bar both carry a label. It must work by keyboard — the design
  makes each bar a `<button>`, which is the right instinct, so arrow keys should move between them.
- **A delta is a comparison, not a colour.** More sales than last week is good; more cancellations is not. The
  tone of each delta is a property of the metric, decided in `reports.js`, and `Cancelled` is the one where up is
  bad. The design gets this right for cancellations by rendering them neutral; prefer explicit.
- **Zero is not missing.** An hour with no sales is a zero-height bar, not a gap; a waiter not on shift gets the
  design's grey bar and "Not on shift". A period with nothing in it gets an empty state that names the period.
- **The per-waiter view is a selection, not a drill-down.** Clicking a waiter row in the overview switches view
  and selects them; the waiter list stays on screen so the next one is one click away.

### 2.3 Copy and CSS

Greek copy lives in `frontend/src/admin/messages/el.js` under `reports:`; **no Greek literal in a `.vue`**. Money
formats once, in `reports.js`, and the euro sign goes before the number as the design has it. New CSS rules take
the `bo-` prefix and existing tokens — no raw hex. `frontend/tests/styles.test.js` is where a layout rule gets
pinned, since jsdom applies no stylesheet; the Languages section learned that the hard way with a table that
clipped its own content at two widths.

## 3. Testing

- The money test of §1.2 is the one that matters: SQL against PHP, **per line rounded to 10 cents**, order by
  order, over the busy modern month — and it **fails rather than skips** if that history is missing. It does
  **not** cover the old era, which §0.1.1 shows there is nothing to reconcile to; instead a separate test asserts
  the screen **refuses** periods before the cutoff.
- Period arithmetic: every period and its comparison window, across a DST boundary, at 04:59 and 05:01, and on
  the 1st and 31st of a month. `ReportPeriod` is pure, so these are cheap and there should be many.
- **The suite must not assume today has data.** This install has 53 orders in 2026 and 1 cancellation in 90 days;
  tests that pass only because a period is empty are the defect this programme has paid a fix round for in every
  one of the last fourteen tasks. Every aggregate test seeds its own orders in the rolled-back transaction, and
  asserts against what it seeded.
- Query counts: a pinned number per view, independent of how many orders the period holds. A report whose cost
  grows per order is the failure §0's anti-goals name.
- The overview/per-waiter agreement of §1.3 gets its own test: same period, same filters, the team figure equal.

## 4. Non-goals

- **Retiring `/admin/report`.** It carries food cost, discounts, labour from scans, served plates and drinks,
  total weight, the take-away split, the lunch/dinner service filter and a standard deviation — **none of which
  has a home on the new screen**. It also has the owner's uncommitted work in it right now. The new page is
  additive; retiring the old one is a later sub-project, after the owner confirms what they actually use.
- **Payment methods and the cash drawer** (§0.2). Re-earning them starts at the till, not here.
- **Recording a seating time**, which would make "first order after seating" and a seated-but-not-ordered state
  possible. A product change.
- **Caching.** Measure first. A closed trading day is immutable and an obvious cache candidate, but
  `/admin/graph-ql`'s 12-hour APCu cache has already caused one stale-data incident in this programme, and a
  reports page that lies about today is worse than a slow one.
- **Reservations, covers forecasting, and anything predictive.** The screen reports what happened.
- **Fixing `Admin\Homepage`'s floor plan**, which keys occupied tables by `getTable()->getId()` and looks them up
  by `$table->getName()` — a pre-existing bug found while reading the open-tables prior art. Worth its own
  one-line fix elsewhere.
