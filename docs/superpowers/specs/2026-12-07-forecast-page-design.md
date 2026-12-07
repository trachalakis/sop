# Forecast page (Predict rebuild) — design

**Date:** 2026-12-07
**Scope:** replace the legacy `/admin/predict` page with a Vue back-office section that forecasts a trading
day's covers, sales and per-item counts, shows how accurate it has been, and tunes itself. Ingredient needs
(forecast × recipes) are **parked** — there are 3 recipes and no menu item is linked to one.

## Intent & why

The owner uses the page to know what a coming day will look like (covers, what will sell) and prints the item
counts for the kitchen. Today's page is slow (hydrates every order of 8 days), midnight-bounded instead of the
05:00 trading day, English, untested, and gives one number with no hint of how far to trust it. A backtest on
the 2025 season (202 regular days, covers, average miss) drove the model choices below:

| Model | Miss |
|---|---|
| current: last 8 same weekdays, linear weights | 24.8% |
| median / trimmed mean | worse than current — **rejected** (the season climbs 125 → 326 covers/day; recency wins) |
| current × recent trend | 16.2% |
| + half-weight reservations (day-of only: 74% of bookings are same-day) | 14.8% |
| + self-tuning over the last 28 days | 14.0% |

Per-item counts miss by ~40% even with the best model, so items need a range more than a number.

## Goals / non-goals / anti-goals

- **Goals:** fast SQL-aggregate forecast on the trading day; a week strip + one day's detail; a low–high range;
  forecast-vs-actual for past days and "based on these days"; self-tuning settings; manual "exclude this day";
  reservations shown always and applied to today/tomorrow; print kept; Greek; tested.
- **Non-goals:** ingredient needs / shopping-list pre-fill (parked); a stored log of forecasts as issued; machine
  learning; weather/holiday inputs; "same weeks last year" / seasonal-shape blending (the DB holds three seasons, 2023–2025, so it is testable — the owner chose to ship without it; a later seasonal candidate for the self-tuner is the natural follow-up); the old
  page's total weight, food cost, plates and drinks figures (dropped: food cost has no recipes behind it).
- **Anti-goals:** a past day's forecast that peeks at that day or anything after it; a second definition of the
  trading day or of money (reuse `ReportPeriod` / `ReportSql`); a client clock.

## Approaches considered

1. **Fixed improved formula** (trend + reservations, constants in code) — simplest, 14.7%; constants go stale.
2. **Self-tuning by walk-forward selection** (chosen) — the same formula, but its three settings are re-picked
   from the last 28 trading days on every read. Stateless: everything is recomputed from order history, so there
   is nothing to train, store or reset. 14.0%.
3. **Stored forecast log + learned model** — needs a snapshot job (the app has no scheduler); a learned
   model on ~3 seasons (~570 days) mostly lacks the inputs that explain the remaining error (weather, holidays,
   events). Rejected for now.

## The model (`Application\Services\Forecast\ForecastModel` — pure, no DB, unit-tested)

Input: a per-trading-day series `{day → covers, orders, booked}`, the excluded days, a target day and `today`
(the current trading day). All day keys are Athens trading days (`ReportPeriod::tradingDayOf`, 05:00 rule).

- **Usable day** = `orders ≥ MIN_ORDERS (10)` and not excluded. (A stray test order or a one-table off-season day
  must not count as "a Saturday".) Only usable days feed the base, trend, tuning, range and accuracy summary.
- **asOf** = `min(target, today)`. A forecast uses only usable days **strictly before asOf**.
- **Base(K)** = linear-weighted mean (most recent ×K … oldest ×1, renormalised when fewer exist) of the last K
  usable days with the target's weekday before asOf, looking back ≤ 104 weeks. None found → no forecast (`null`).
- **Trend(T)** = Σ actual covers ÷ Σ Base(K) covers over the usable days in the T calendar days before asOf,
  clamped to `[0.7, 1.3]`; `T = 0` or no such days → 1. Each of those days' Base(K) is **its own**: its own
  weekday, its own asOf (= that day), no peeking. Base(K) per (day, K) is memoised — it is the only expensive
  term and everything else (trend, tuning, range, accuracy) is sums over it.
- **Reservations(a)** — only when `target ∈ {today, today+1}` or `target < today`:
  `+ a × (booked(target) − Base-weighted booked of the same K days)`, compared **like for like by lead time**
  (74% of bookings are made on the day, so a morning count against a full-day "usual" would wrongly push the
  forecast down). `booked(day, cutoff)` = Σ adults+minors of that trading day's reservations whose status is not
  `cancelled`/`no_show` and whose `created_at` is before `cutoff`. For today/tomorrow the cutoff is `serverNow`
  for the target and, for each base day, the same instant shifted back by the whole days between them. For a
  **past** target (accuracy, tuning, range replays) both sides use a fixed **12:00 Athens of the day itself** —
  a "midday forecast", the conservative case (measured: 15.9% → 15.1% at noon, 14.5% by 17:00). Further-out
  days: no adjustment. `reservations.applied` is true iff the term is in effect (in-range target **and** the
  chosen `a > 0`); the booked figure is shown either way.
- **covers** = `max(0, Base × Trend + reservations term)`; **factor** = covers ÷ Base covers (1 when Base is 0).
- **Sales, take-away sales, each item's count and weight** = their own Base(K) × **factor** (so trend and
  bookings reach the items consistently). Items/sections unseen on a base day contribute 0 for that day.
- **Self-tuning — built, but OFF (owner's decision 2026-12-07, by measurement).** Validating the finished model
  with bookings as known at noon (the table above used final bookings): fixed `(8, 7, 0.5)` scored **15.1%** on
  2025 and **13.8%** on 2024; self-tuning scored 16.1% and 12.9–13.6%. No variant (28/56-day window, 6 or 33
  candidates, a 5–10% switching margin) beat the fixed settings in both seasons — the candidates are too close,
  so the pick is noise. `ForecastModel` therefore takes `selfTuning = false` and uses `DEFAULT_SETTINGS`; the
  trend term is the part that learns from recent forecast-vs-actual. The mechanism below stays in the code, unit
  tested, for a re-test with more seasons. The range held the actual on 83% of 2025 days (target 80%).
- **Self-tuning (the disabled mechanism):** candidates `K ∈ {3,4,6,8} × T ∈ {0,5,7,14} × a ∈ {0,0.5}` (32). For asOf, replay each
  candidate's covers forecast for every usable day in the 28 calendar days before asOf (each replay with its own
  asOf = that day) and pick the lowest Σ|forecast − actual|. Fewer than 7 such days → default `(8, 7, 0.5)`. Ties
  → the default first, then candidate order. The choice is made per asOf, so a past day's forecast uses the
  settings that would have been chosen then. Candidate replays themselves involve no tuning, so this is two
  levels, not three: precompute every candidate's covers forecast for every usable day in the ~90 days before
  today once per request (32 × ~90 cheap sums over memoised bases), then tuning, range and accuracy are lookups.
  The **accuracy list and the range sample use each day's own tuned forecast** (honest walk-forward).
- **Range:** `e` = 80th-percentile relative miss of the model's own replayed covers forecasts over the usable days
  in the 56 calendar days before asOf (fallback 0.35 under 14 days). Covers/sales: `value × (1 ∓ e)`. Items:
  `count ∓ max(e × count, √count)`, low floored at 0, low rounded down and high up.

Constants live in one place (`ForecastModel`), named.

## Backend

- **`ForecastRepository`-style reads** (raw SQL, `orders.cancelled_at IS NULL`, history floored at
  `ReportPeriod::FORMAT_CHANGED_AT`): (1) the daily series over the lookback window — orders count and covers
  (`adults + minors` where `table_id IS NOT NULL` and the order is not drinks-only — `Order::isDrinksOnly()` is
  "no entry whose menu item is not a drink", i.e. `EXISTS(entry JOIN menu_items WHERE NOT is_drink)` keeps the
  order's covers; an order with no entries counts as drinks-only, as the entity does); (2) reservations per day
  with `created_at`, so booked-by-cutoff can be computed; (3) for a **given list of days only**: sales and
  take-away sales (`ReportSql::orderTotal`) and per menu item quantity, Σ quantity×weight and line money
  (`ReportSql::lineTotal`). Never hydrate orders.
- **`Api\Predict\ListData::payload(?date, ?now)`** — the one builder for the page props and every re-read/write
  answer. `GET /admin/api/predict?date=YYYY-MM-DD`; a missing/garbled date opens today, never 422; any
  well-formed past or future date is honoured. Payload:
  - `serverNow`, `today`, `date`, `dateLabel`, `isPast`, `staleDays` (days since the last usable day before asOf;
    the page warns above 14 — e.g. the winter closure);
  - `week`: the Mon–Sun week containing `date`, 7 cells `{day, label, covers:{value,low,high}|null, actual|null
    (past usable days), booked, excluded}`; `prevWeek`/`nextWeek` dates;
  - `day`: `{forecast: {covers, sales, takeAway, perCover}|null (each {value,low,high}), actual:{…}|null (past
    days), reservations:{booked, usual, applied:bool, adjustment}, basedOn:[{day,label,covers,weight}], trend,
    settings:{weeks:K, trendDays:T, reservationWeight:a}, sections:[{id,name,count,low,high,actual|null,
    items:[{id,name,count,low,high,weightKg|null,actual|null}]}]}` — rows are keyed by menu item id across
    **all menus** (an item belongs to one section, a section to one menu, so nothing appears twice), grouped by
    the item's **current** section; sections ordered by menu id then position; items by forecast
    count desc; names in the default language; **inactive menu items and items whose forecast rounds to 0 are
    left out** (but a past day's actual for a listed item is shown);
  - `accuracy`: `{days:[{day,label,forecast,actual,missPct}] (usable days in the 28 before today, newest first),
    missPct (Σ|miss| ÷ Σ actual), baselineMissPct (the old model — K=8,T=0,a=0 — over the same days)}`;
  - `excluded`: `[{day,label,note}]` newest first.
- **Exclude a day:** table `forecast_excluded_days (day date PRIMARY KEY, note varchar(255) NULL, created_at
  timestamptz NOT NULL)`, entity `ForecastExcludedDay`. `PUT /admin/api/predict/excluded/{day}` `{note?}` (upsert;
  only a day **before today** and on/after the floor — today, a future day or a pre-floor day → 422) and
  `DELETE` (unknown → 404). An excluded day still shows its actual figures in the strip and the day detail
  (flagged excluded, forecast still computed for it); it only stops being history — it is out of the base,
  trend, tuning, range sample and the accuracy list; both answer
  `ListData::payload(?date)` for the date on screen (sent as `?date=`).
- **Page action** `Admin\Predict` is rewritten to render `bo_skeleton.twig` (`section:'predict'`, `activeNavLink:
  'predict'`, props = `ListData::payload`). `predict.twig` is deleted; `PrintJobTitleSweepTest` drops it.
  `OrdersRepository::findByDate` is removed if nothing else calls it (its cancelled-exclusion test moves to the
  new daily-series read). `OrdersReportService` stays (Dashboard).
- **Migrations** (`--dry-run`, idempotent): `add_forecast_excluded_days.php` (before the code);
  `add_api_permissions_for_predict.php` (adds `admin/api/predict` with the roles allowed on `/admin/predict`;
  roleless if none).

## Front end (`frontend/src/admin/sections/predict/`)

- `PredictApp.vue` on `bo_skeleton`; `usePredict.js` holds the payload, `?date=` via `useUrlState` (today = the
  empty key), a request token against stale answers, and the two exclusion writes. No poll. **No client clock**
  (structural `noClientClock.test.js` over the section); Greek in `messages/el.js` (`predict` block).
- **Week strip**: 7 day cards (weekday, date, forecast covers with range, booked, actual when past, an
  "excluded" mark), prev/next week, a date picker, a "today" button. Clicking a card selects the day.
- **Day detail**: KPI tiles (covers, sales, take-away, per cover — value + range; on a past day actual beside
  forecast with the miss); a "how this was worked out" panel (the based-on days with their covers, trend as
  ±%, bookings line, settings in plain words); the sections/items table (count, range, kg where sold by weight,
  actual on past days); exclude / re-include this day (past days only) with an optional note.
- **Accuracy panel**: the 28-day miss vs. the old model's, and the per-day list (forecast · actual · miss).
- **Print**: reuse the Reports `PrinterPicker` and `lib/composerScripts.js` (move the picker to shared
  `components/` if needed), but list **active utility printers** as today. Ticket = `ΠΡΟΒΛΕΨΗ`, the date, then
  per section the items `name  x<rounded count>` (non-zero only), 576px canvas → `ReceiptBuilder.canvasToEposXml`
  → `POST /admin/print-jobs/create {printer, xml, title:'Πρόβλεψη · <date>'}`; reports **queued**, never throws.
- States: no history → "no forecast yet" empty state; `staleDays > 14` → a notice naming the last trading day.

## Tests

- `ForecastModel` unit tests with pinned numbers: weights, trend clamp, reservations only for today/tomorrow/
  past, usable-day threshold, exclusion, tuning pick + tie + <7-day default, range, **no peeking** (changing data
  on or after asOf leaves the forecast unchanged).
- Functional: the series reads (trading-day boundary at 05:00, cancelled orders out), `ListData` shape, garbled
  date → today, the exclusion writes (upsert, 422, 404) and their effect on a forecast, page props == API.
- Front end: strip/day/accuracy render, past-day actuals, exclude flow, print composes and queues, no client clock.
- Full `phpunit` + `vitest` + `npm run build` green.

## Left to the builder

File/class split inside `Services\Forecast`, SQL shape, component split, copy wording, CSS (design tokens as the
other sections), whether the picker moves to shared components.
