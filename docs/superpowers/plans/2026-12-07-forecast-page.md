# Forecast page (Predict rebuild) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** replace the legacy `/admin/predict` with a Vue section over a self-tuning, SQL-aggregate forecast with
ranges, accuracy, day exclusion and print.

**Spec:** `docs/superpowers/specs/2026-12-07-forecast-page-design.md` (read it — the model rules, payload shape
and every constant are there and are binding).

**Stack:** PHP 8.4 / Slim 4 / Doctrine 3 / PostgreSQL (`ddev exec vendor/bin/phpunit`); Vue 3.5 + Vitest
(`cd frontend && npx vitest run`, `npm run build`).

## Global Constraints

- Trading day = `ReportPeriod::tradingDayOf` (05:00 Athens); money = `ReportSql`; `orders.cancelled_at IS NULL`;
  history floored at `ReportPeriod::FORMAT_CHANGED_AT`. No second spelling of any of these.
- Never hydrate orders for the forecast: raw SQL aggregates only.
- A forecast for day D uses only usable days strictly before `asOf = min(D, today)` — **no peeking**.
- No client clock in the section (`Date.now(` / `new Date()` / `performance.now(` banned by a structural test).
- Greek copy in `frontend/src/admin/messages/el.js`; design tokens/classes as the other `bo_` sections.
- The migrations (`add_forecast_excluded_days.php`, `add_api_permissions_for_predict.php`) are **already written
  and are run by the controller** — implementers do not run or edit them, and make no other schema change.
- Commit by file name only (never `git add -A` / `.` / `-u`); never touch `CLAUDE.md` or files outside the task.

## Review Focus

- A stray day (orders < 10) or an excluded day leaking into base / trend / tuning / range / accuracy. (Task 1)
- Peeking: data on or after asOf changing a forecast; a tuning replay using the caller's asOf. (Task 1)
- Reservations compared unlike-for-unlike (a morning count against a full-day usual); the term applied to a day
  beyond tomorrow. (Task 1)
- Empty/thin history: no same-weekday days, Base 0, fewer than 7 tuning days, fewer than 14 range days — no
  division by zero, `null` forecast, documented fallbacks. (Tasks 1–2)
- The 05:00 boundary and cancelled orders in the SQL reads; a garbled `?date=`; exclusion of today/future. (Task 2)

---

### Task 1: `ForecastModel` — the pure model

**Files:** create `src/Application/Services/Forecast/ForecastModel.php`; test
`tests/Unit/Forecast/ForecastModelTest.php`.

**Produces** (Task 2 consumes exactly this):

```php
final class ForecastModel
{
    public const MIN_ORDERS = 10;
    public const DEFAULT_SETTINGS = ['weeks' => 8, 'trendDays' => 7, 'reservationWeight' => 0.5];
    public const WEEKS = [3, 4, 6, 8]; public const TREND_DAYS = [0, 5, 7, 14]; public const RESERVATION_WEIGHTS = [0.0, 0.5];
    public const LOOKBACK_WEEKS = 104; public const TREND_CLAMP = [0.7, 1.3];
    public const TUNING_DAYS = 28; public const TUNING_MIN_DAYS = 7;
    public const RANGE_DAYS = 56; public const RANGE_MIN_DAYS = 14; public const RANGE_FALLBACK = 0.35;
    public const PAST_BOOKING_OFFSET = 25200; // 12:00 Athens = 7 h after the 05:00 day start

    /**
     * @param array<string, array{covers:int, orders:int}> $days      keyed 'Y-m-d' trading day
     * @param list<string>                                  $excluded  'Y-m-d'
     * @param array<string, list<array{covers:int, offset:int}>> $bookings per trading day; offset = seconds from
     *        that day's 05:00 start to the booking's created_at (negative = made before the day began)
     * @param string $today 'Y-m-d' current trading day
     * @param int    $liveOffset seconds from today's 05:00 start to serverNow
     */
    public function __construct(array $days, array $excluded, array $bookings, string $today, int $liveOffset);

    public function isUsable(string $day): bool;

    /** @return null|array{covers:float, base:float, factor:float, low:float, high:float, error:float, trend:float,
     *   settings:array{weeks:int,trendDays:int,reservationWeight:float},
     *   basedOn:list<array{day:string, covers:int, weight:float}>,      // weights sum to 1, newest first
     *   reservations:array{booked:int, usual:float, applied:bool, adjustment:float}} */
    public function forecast(string $target): ?array;

    /** @return array{days:list<array{day:string, forecast:float, actual:int, missPct:float}>, missPct:?float, baselineMissPct:?float} */
    public function accuracy(): array;   // usable days in the 28 before today, newest first

    /** @return array{0:int,1:int} low (floored, ≥0), high (ceiled) for an item count */
    public static function itemRange(float $count, float $error): array;
}
```

**Rules:** the spec's "The model" section, verbatim. Booked-by-cutoff = Σ `covers` of that day's bookings with
`offset < cutoffOffset`; the cutoff offset is `liveOffset` (+86400 × whole days from today to the target — i.e.
for tomorrow `liveOffset − 86400`) for today/tomorrow targets and their base days, `PAST_BOOKING_OFFSET` for a
past target and every replay. Memoise Base per (day, K) and each candidate's replayed covers per day.

**Tests (pinned numbers, hand-computed in the test):** linear weights incl. fewer-than-K renormalisation; base
skips unusable/excluded days and looks back past gaps; `null` with no same-weekday history; trend ratio + both
clamps + `T=0`; trend's inner bases use each day's own weekday/asOf; reservations term for today, tomorrow
(shifted offset), past (noon offset), none for today+2; `applied` false when chosen `a` is 0; tuning picks the
lowest-error candidate, default under 7 days, tie → default; a past target is tuned as of that day; **no
peeking** (mutating any day ≥ asOf leaves `forecast()` identical); range p80 + fallback; `itemRange`; `accuracy()`
miss and baseline (K=8,T=0,a=0) over the same days, `null` percentages when there are none; Base 0 → factor 1.

Unit suite green; commit.

### Task 2: Backend — reads, payload, exclusion API

**Files:** create `src/Application/Services/Forecast/ForecastReads.php` (raw SQL over the DBAL `Connection`),
`src/Domain/Entities/ForecastExcludedDay.php`, `src/Domain/Repositories/ForecastExcludedDaysRepository.php`,
`src/Application/Actions/Admin/Api/Predict/ListData.php`, `.../ExcludeDay.php`, `.../IncludeDay.php`; modify
`app/routes.php` (admin group: `GET /api/predict`, `PUT` + `DELETE /api/predict/excluded/{day:\d{4}-\d{2}-\d{2}}`),
`app/dependencies.php` (repository binding). Tests in `tests/Functional/` (`DatabaseTestCase`).

**Consumes:** Task 1's `ForecastModel` exactly as declared. **Produces:** the spec's payload (Backend section) —
Task 3 consumes it; `ListData::payload(?string $date, ?DateTimeImmutable $now = null): array`.

**Steps:** `ForecastReads`: `dailySeries(from, to)` (orders + covers per trading day, drinks-only rule per spec),
`bookings(from, to)` (per trading day `{covers, offset}`), `dayFigures(list<string> $days)` (sales + take-away
sales per day), `itemFigures(list<string> $days)` (per day × menu item: quantity, Σ quantity×weight, line
money), `catalogue()` (active items → section id/name/menu/position, default-language names). `ListData` builds
one `ForecastModel` per request, forecasts the 7 week days and the selected day, derives sales / take-away /
items as Σ `basedOn.weight × value(day)` × `factor` with ranges (`error`; `itemRange` for items), adds actuals
for past days, `accuracy`, `excluded`, `staleDays`. Money as the Reports payloads format it (numbers, the client
formats). Exclusion writes: validate per spec (422 / 404), upsert/delete, answer `ListData::payload($_GET date)`.
**Leave `Admin\Predict`, `predict.twig` and `OrdersRepository::findByDate` untouched** (Task 3 retires them).

**Tests:** series respects 05:00 (04:59 belongs to the previous day) and drops cancelled orders and drinks-only
covers; bookings offsets; payload shape + garbled date → today + future date honoured; item forecast =
weighted base × factor on a seeded history; inactive and rounds-to-zero items hidden; past day carries actuals;
exclusion upsert / 422 (today, future, pre-floor) / 404 and its effect on the next forecast; an empty database →
`null` forecasts, no error. Seed in far-past or isolated dates as the other functional tests do (the suite reads
the live dev DB). Full `phpunit` green; commit.

### Task 3: Front end — the section, and retiring the legacy page

**Files:** create `frontend/src/admin/sections/predict/` (`main.js`, `PredictApp.vue`, `usePredict.js`,
`predict.js` pure helpers, `WeekStrip.vue`, `DayDetail.vue`, `AccuracyPanel.vue`, `forecastTicket.js`,
`predict.css`, tests incl. `noClientClock.test.js`); modify `frontend/src/admin/messages/el.js` (`predict`
block), `src/Application/Actions/Admin/Predict.php` (render `admin/bo_skeleton.twig`, `section:'predict'`,
`activeNavLink:'predict'`, `pageTitle`, props = `ListData::payload`), `tests/Functional/PrintJobTitleSweepTest.php`
(drop `predict.twig`); delete `src/templates/admin/predict.twig`; remove `OrdersRepository::findByDate` and its
test in `ReportExcludesCancelledTest` if nothing else calls it.

**Consumes:** Task 2's payload and routes.

**Steps:** mirror the Reports/Orders sections (`useUrlState` `?date=`, today = empty key; request token; writes
apply the answered payload). Week strip, day detail, accuracy panel, exclude/re-include with note, empty and
stale states per the spec's Front end section. Print: reuse `sections/reports/PrinterPicker.vue` (move to
`components/` if cleaner, updating Reports' import + tests) fed with **active utility printers** (GraphQL
`PRINTERS_QUERY`, filter `isActive && isUtilityPrinter`), `lib/composerScripts.js`, ticket per spec, POST
`/admin/print-jobs/create` with `title`; reports queued, never throws. A page-render functional test for
`/admin/predict` (props == API payload). Full `vitest` + `npm run build` + `phpunit` green; commit.

### Task 4 (controller): docs

`CLAUDE.md` Forecast bullet + migration lines via git plumbing (the owner's uncommitted `design/` lines stay
unstaged); update the memory index.
