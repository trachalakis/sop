<?php

declare(strict_types=1);

namespace Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * The Reports page's aggregates, in SQL.
 *
 * One `ReportPeriod` in, one payload out. Every figure is an aggregating pass over the period's orders --
 * never a hydration loop, and never a query per order, per waiter or per hour. That is not tidiness: the money
 * of an order is `ReportSql::orderTotal()`, a correlated subquery nested inside a correlated subquery, and the
 * screen asks for a month (3,829 orders, 32,571 entries in the heaviest one) with a comparison month beside it.
 * An expression repeated per output column multiplies that cost by the number of columns, so each figure group
 * computes the totals **once per order** in a materialised CTE and aggregates the result.
 *
 * `overview()` currently answers `kpis` and `hours`; `categories`, `waiters`, `cancellations` and `openTables`
 * arrive with the tasks that build them.
 *
 * ## The populations, which are the whole correctness question
 *
 * Three headline figures, three different sets of orders (spec 1.3), and a figure computed over the wrong one
 * makes two numbers on the same screen disagree:
 *
 *  - **sales** -- every order in the window, whatever its status, table or waiter. `PAID`, `OPEN` and `CLOSED`
 *    alike: an open table's running total is money owed, and the legacy page counts it. Take-away and the
 *    employee's own meal are in it too.
 *  - **tables** -- orders that have a table. **tableSales** is the money of those same orders, which is what the
 *    design's "average per table" divides by `tables`.
 *  - **guests** -- `adults + minors` of table orders that are not `isDrinksOnly()`, the covers rule
 *    `OrdersReportService` uses. **guestSales** is the money of those same orders, which is what "sales per
 *    guest" divides by `guests`.
 *
 * The two ratios are not figures of their own: `tableSales / tables` and `guestSales / guests` are two divisions
 * the front end does from numbers it already has, and the same two divisions give their comparisons. Shipping
 * the ratios as well would be a second source for a number already in the payload.
 *
 * **cancelled** is the legacy page's cancellation formula (`ReportSql::cancelledAmount()`), which is deliberately
 * not the line total; a cancelled line stays in sales.
 *
 * ## The comparison
 *
 * Every figure carries the same figure from `ReportPeriod`'s comparison window, measured by the same rules --
 * or `null`, which means "there is nothing to compare with" and not "zero". It is `null` when the period has no
 * comparison window at all (a custom range) and when that window holds **no orders** after the filters, so the
 * screen can say so rather than render a delta against a closed week. A window that holds orders but none of a
 * figure -- no tables, nothing cancelled -- answers a measured `0`.
 *
 * ## The hours
 *
 * Buckets key on the **order's** `created_at`: 72% of `order_entries` have no timestamp at all (spec 0.1), so
 * the entry's time is not a choice. Every hour the period covers is present, at zero if nothing sold in it, in
 * trading-day order from the window's first hour.
 *
 * A bucket carries its **totals** and the number of days `days` the period covers that hour. The design's chart
 * shows a total for `today`/`yesterday` (where `days` is 1) and a per-day average for `week`/`month`
 * (`sales / days`), which is the division the front end does -- the same decision as the two KPI ratios, for the
 * same reason, and it keeps the one property worth having: **the buckets add up to the headline figure.** An
 * average that did not would be spec 0's first anti-goal, two numbers on one screen that disagree with no way to
 * tell which is wrong.
 *
 * `days` is counted per hour rather than per period: at Wednesday lunchtime a week has covered 19:00 twice and
 * 21:00 once, and a single divisor would quietly halve every evening bar of an open week.
 */
final class ReportService
{
    /** The figures `overview()` answers, and whether each one is money (a float) or a count (an int). */
    private const FIGURES = [
        'sales' => true,
        'tableSales' => true,
        'tables' => false,
        'guestSales' => true,
        'guests' => false,
        'cancelled' => true,
    ];

    public function __construct(private Connection $connection)
    {
    }

    /**
     * The overview: the headline figures with their comparisons, and the shape of the period by hour.
     *
     * @param ?int $menuId keeps an order when **any** of its entries belongs to that menu (spec 0.2 -- the
     *                     legacy page decides by whichever entry comes first, which is a coin toss for a mixed
     *                     order). The order is kept whole; its lines are not split between menus.
     * @return array{
     *     kpis: array<string, array{value: float|int, comparison: float|int|null}>,
     *     hours: list<array{hour: int, sales: float, tables: int, guests: int, days: int}>
     * }
     */
    public function overview(ReportPeriod $period, ?int $menuId = null): array
    {
        // Orders before the 2024 price format cannot be priced at all (spec 0.1.1), so a period that ends
        // before the cutoff answers zeroes without asking: there is no question to ask.
        if (!$period->reportable) {
            return ['kpis' => $this->figures([], false), 'hours' => []];
        }

        $counts = $this->headlineFigures($period, $menuId);
        $cancelled = $this->cancelledFigures($period, $menuId);
        $comparable = $period->comparisonStart !== null && ($counts['comparison_orders'] ?? 0) > 0;

        return [
            'kpis' => $this->figures($counts + $cancelled, $comparable),
            'hours' => $this->hours($period, $menuId),
        ];
    }

    /**
     * The payload's figures, from a flat row of `<figure>` / `comparison_<figure>` values.
     *
     * @param array<string, float|int> $row
     * @return array<string, array{value: float|int, comparison: float|int|null}>
     */
    private function figures(array $row, bool $comparable): array
    {
        $figures = [];
        foreach (self::FIGURES as $name => $isMoney) {
            $cast = $isMoney ? static fn($v): float => (float) $v : static fn($v): int => (int) $v;
            $figures[$name] = [
                'value' => $cast($row[$name] ?? 0),
                'comparison' => $comparable ? $cast($row['comparison_' . $name] ?? 0) : null,
            ];
        }

        return $figures;
    }

    /**
     * Sales, tables and guests for both windows at once, plus how many orders the comparison window holds --
     * which is what decides whether a comparison exists at all.
     *
     * One pass: the per-order total is computed once in a materialised CTE and the six sums read it, rather
     * than six copies of a nested correlated subquery.
     *
     * @return array<string, int|float>
     */
    private function headlineFigures(ReportPeriod $period, ?int $menuId): array
    {
        $total = ReportSql::orderTotal('o');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    {$this->inWindow('o')} AS in_window,
                    {$this->inComparison('o')} AS in_comparison,
                    o.table_id,
                    o.adults + o.minors AS guests,
                    {$this->drinksOnly('o')} AS drinks_only,
                    {$total} AS total
                FROM orders o
                WHERE ({$this->inWindow('o')} OR {$this->inComparison('o')}) AND {$this->matchesMenu('o')}
            )
            SELECT
                count(*) FILTER (WHERE in_window) AS orders,
                COALESCE(sum(total) FILTER (WHERE in_window), 0::double precision) AS sales,
                COALESCE(sum(total) FILTER (WHERE in_window AND table_id IS NOT NULL), 0::double precision) AS \"tableSales\",
                count(*) FILTER (WHERE in_window AND table_id IS NOT NULL) AS tables,
                COALESCE(sum(total) FILTER (WHERE in_window AND table_id IS NOT NULL AND NOT drinks_only), 0::double precision) AS \"guestSales\",
                COALESCE(sum(guests) FILTER (WHERE in_window AND table_id IS NOT NULL AND NOT drinks_only), 0) AS guests,
                count(*) FILTER (WHERE in_comparison) AS comparison_orders,
                COALESCE(sum(total) FILTER (WHERE in_comparison), 0::double precision) AS comparison_sales,
                COALESCE(sum(total) FILTER (WHERE in_comparison AND table_id IS NOT NULL), 0::double precision) AS \"comparison_tableSales\",
                count(*) FILTER (WHERE in_comparison AND table_id IS NOT NULL) AS comparison_tables,
                COALESCE(sum(total) FILTER (WHERE in_comparison AND table_id IS NOT NULL AND NOT drinks_only), 0::double precision) AS \"comparison_guestSales\",
                COALESCE(sum(guests) FILTER (WHERE in_comparison AND table_id IS NOT NULL AND NOT drinks_only), 0) AS comparison_guests
            FROM scoped";

        $row = $this->connection->fetchAssociative($sql, $this->parameters($sql, $period, $menuId));

        return array_map(static fn($value) => $value === null ? 0 : $value + 0, $row ?: []);
    }

    /**
     * What was cancelled in both windows, by the **order's** `created_at` so a cancellation always lands beside
     * the sale it refers to however long after the fact it was keyed in (spec 1.3).
     *
     * Its own pass, starting from the entries that were cancelled at all: 3,003 rows in the whole history, so
     * reaching them through every order in the period would be the expensive way round.
     *
     * @return array<string, float>
     */
    private function cancelledFigures(ReportPeriod $period, ?int $menuId): array
    {
        $amount = ReportSql::cancelledAmount('ce');
        $o = 'co';
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    {$this->inWindow($o)} AS in_window,
                    {$this->inComparison($o)} AS in_comparison,
                    {$amount} AS amount
                FROM order_entries ce
                JOIN orders {$o} ON {$o}.id = ce.order_id
                WHERE " . ReportSql::hasCancellations('ce') . "
                  AND ({$this->inWindow($o)} OR {$this->inComparison($o)}) AND {$this->matchesMenu($o)}
            )
            SELECT
                COALESCE(sum(amount) FILTER (WHERE in_window), 0::double precision) AS cancelled,
                COALESCE(sum(amount) FILTER (WHERE in_comparison), 0::double precision) AS comparison_cancelled
            FROM scoped";

        $row = $this->connection->fetchAssociative($sql, $this->parameters($sql, $period, $menuId));

        return [
            'cancelled' => (float) ($row['cancelled'] ?? 0),
            'comparison_cancelled' => (float) ($row['comparison_cancelled'] ?? 0),
        ];
    }

    /**
     * One bucket per hour the period covers, in trading-day order, zeroes included.
     *
     * The grid is arithmetic over the window and the sales are one grouped pass; the two are merged here. An
     * hour the database answers for but the grid did not predict is kept rather than dropped -- a bucket list
     * that silently lost money would stop adding up to the headline figure, which is the one property these
     * totals are published for.
     *
     * @return list<array{hour: int, sales: float, tables: int, guests: int, days: int}>
     */
    private function hours(ReportPeriod $period, ?int $menuId): array
    {
        $total = ReportSql::orderTotal('o');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    EXTRACT(HOUR FROM o.created_at AT TIME ZONE CAST(:timezone AS text))::int AS hour,
                    o.table_id,
                    o.adults + o.minors AS guests,
                    {$this->drinksOnly('o')} AS drinks_only,
                    {$total} AS total
                FROM orders o
                WHERE {$this->inWindow('o')} AND {$this->matchesMenu('o')}
            )
            SELECT
                hour,
                COALESCE(sum(total), 0::double precision) AS sales,
                count(*) FILTER (WHERE table_id IS NOT NULL) AS tables,
                COALESCE(sum(guests) FILTER (WHERE table_id IS NOT NULL AND NOT drinks_only), 0) AS guests
            FROM scoped
            GROUP BY hour";

        $sold = [];
        foreach ($this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId)) as $row) {
            $sold[(int) $row['hour']] = $row;
        }

        $days = $this->daysPerHour($period);
        $buckets = [];
        foreach ($days + array_fill_keys(array_keys($sold), 1) as $hour => $dayCount) {
            $row = $sold[$hour] ?? [];
            $buckets[] = [
                'hour' => $hour,
                'sales' => (float) ($row['sales'] ?? 0),
                'tables' => (int) ($row['tables'] ?? 0),
                'guests' => (int) ($row['guests'] ?? 0),
                'days' => $dayCount,
            ];
        }

        // Trading-day order: the window's own first hour first, so a day reads 05:00 -> 01:00 and a week,
        // which covers all twenty-four, reads 05:00 -> 04:00.
        $first = (int) $period->start->format('G');
        usort($buckets, static fn(array $a, array $b): int
            => ($a['hour'] - $first + 24) % 24 <=> ($b['hour'] - $first + 24) % 24);

        return $buckets;
    }

    /**
     * How many days of the period cover each hour of the clock, keyed by hour.
     *
     * Pure date arithmetic over the window, because the database cannot answer it: an hour nothing sold in is
     * still an hour the period covered, and a period's first and last day are half days. A trading day gives 21
     * hours one day each (05:00 through 01:00 -- both Athens DST transitions fall in the 02:00-05:00 dead zone,
     * so this is 21 hours in every week of the year); a week gives all twenty-four, the later hours of the last
     * day excepted.
     *
     * Counted on the wall clock rather than by stepping through instants, and the wall clock is where the DST
     * nights land. The exposure is exactly one hour, and only in one direction: a period containing a
     * **spring-forward** night credits every one of its days with an 03:00, though that night has none, so
     * hour 03's divisor is one too many. A **fall-back** night agrees -- its two 03:00 hours fall on the same
     * date, which this counts once -- and every other hour of both nights is untouched.
     *
     * That bound is a property of **Europe/Athens**, not of this arithmetic: the EU transitions at 01:00 UTC
     * land on 03:00/04:00 local, inside the 02:00-05:00 dead zone a trading day never reaches, which holds
     * **15 orders in the whole modern era** (13 at 02:00, 1 at 03:00, 1 at 04:00 -- measured). The timezone
     * comes from `$period->start`, so a zone whose transition falls in service hours would move the error
     * somewhere that matters, and a correction would then have to decide what an hour that did not happen
     * averages over.
     *
     * The hour the window ends in counts only if the window actually reaches into it, and the hour it ends on
     * the stroke of does not count at all.
     *
     * @return array<int, int>
     */
    private function daysPerHour(ReportPeriod $period): array
    {
        $firstHour = (int) $period->start->format('G');
        $lastHour = (int) $period->end->format('G');
        // The closing hour is only covered if the window reaches past its first instant.
        $reachesIntoLastHour = $period->end->format('i:s') !== '00:00';

        $firstDate = $period->start->format('Y-m-d');
        $lastDate = $period->end->format('Y-m-d');
        $midnightToMidnight = (new DateTimeImmutable($firstDate, new DateTimeZone('UTC')))
            ->diff(new DateTimeImmutable($lastDate, new DateTimeZone('UTC')));
        $wholeDaysBetween = max(0, (int) $midnightToMidnight->days - 1);

        $days = [];
        if ($firstDate === $lastDate) {
            $hours = $this->hourRange($firstHour, $lastHour, $reachesIntoLastHour);
            // A window that has not reached its second instant yet -- `today` at exactly 05:00 -- still covers
            // the hour it opened in, as a bar at zero rather than an empty chart.
            foreach ($hours ?: [$firstHour] as $hour) {
                $days[$hour] = 1;
            }

            return $days;
        }

        foreach ($this->hourRange($firstHour, 23, true) as $hour) {
            $days[$hour] = 1;
        }
        foreach ($this->hourRange(0, $lastHour, $reachesIntoLastHour) as $hour) {
            $days[$hour] = ($days[$hour] ?? 0) + 1;
        }
        if ($wholeDaysBetween > 0) {
            for ($hour = 0; $hour < 24; $hour++) {
                $days[$hour] = ($days[$hour] ?? 0) + $wholeDaysBetween;
            }
        }

        return $days;
    }

    /** @return list<int> the hours from `$from` to `$to`, the last one included only if `$inclusive` */
    private function hourRange(int $from, int $to, bool $inclusive): array
    {
        $hours = [];
        for ($hour = $from; $hour < $to + ($inclusive ? 1 : 0); $hour++) {
            $hours[] = $hour;
        }

        return $hours;
    }

    /**
     * The bounds, as strings with their offset so the session timezone cannot shift them, and the timezone
     * name the hours are bucketed in -- the one the period was built in, which is the one the owner reads a
     * clock in.
     *
     * The comparison bounds are NULL for a custom range. A comparison against NULL is NULL, which is not true,
     * so every `in_comparison` test is simply false and the one SQL text serves both cases: the path that runs
     * with a comparison is the same path that runs without one.
     *
     * Only the placeholders a given statement actually carries are passed to it: DBAL binds named parameters by
     * matching them against the SQL, and a key with nothing to bind to is an error rather than a convenience.
     *
     * @return array<string, ?string>
     */
    private function parameters(string $sql, ReportPeriod $period, ?int $menuId): array
    {
        $parameters = [
            'start' => $this->bound($period->start),
            'end' => $this->bound($period->end),
            'comparisonStart' => $this->bound($period->comparisonStart),
            'comparisonEnd' => $this->bound($period->comparisonEnd),
            'menu' => $menuId === null ? null : (string) $menuId,
            'timezone' => $period->start->getTimezone()->getName(),
        ];

        return array_filter(
            $parameters,
            // Whole placeholders only. `str_contains(':menu')` would also match a `:menuId` added later and
            // bind a parameter the statement does not carry, which DBAL rejects; and the leading `(?<!:)`
            // keeps a `::text` cast from reading as a placeholder named `text`.
            static fn($value, string $name): bool
                => preg_match('/(?<!:):' . preg_quote($name, '/') . '\b/', $sql) === 1,
            ARRAY_FILTER_USE_BOTH
        );
    }

    private function bound(?DateTimeImmutable $at): ?string
    {
        return $at?->format('Y-m-d H:i:sP');
    }

    /**
     * Half open, so an order at the stroke of the end belongs to the next period and not to both.
     *
     * The four predicates below are interpolated into statements that alias `orders` for themselves -- the
     * cancellations pass joins it as `co` -- so each one is told which alias it is being built around, and
     * checks it through `ReportSql::alias()` rather than trusting it. The same reasoning as `ReportSql`'s own:
     * an alias is SQL, and the collision case does not fail, it answers quietly wrong numbers.
     */
    private function inWindow(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "({$o}.created_at >= CAST(:start AS timestamptz) AND {$o}.created_at < CAST(:end AS timestamptz))";
    }

    private function inComparison(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "({$o}.created_at >= CAST(:comparisonStart AS timestamptz)"
            . " AND {$o}.created_at < CAST(:comparisonEnd AS timestamptz))";
    }

    /**
     * `Order::isDrinksOnly()` in SQL: true when no entry carries a menu item that is not a drink. An order with
     * no entries at all is drinks-only to the entity too -- its loop has nothing to fall out of -- so it brings
     * no guests, which is what the covers rule says about a table that ordered nothing.
     */
    private function drinksOnly(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "NOT EXISTS (
                    SELECT 1 FROM order_entries de JOIN menu_items dm ON dm.id = de.menu_item_id
                    WHERE de.order_id = {$o}.id AND dm.is_drink = false
                )";
    }

    /** Any entry in the menu keeps the order; no menu filter keeps everything. */
    private function matchesMenu(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "(CAST(:menu AS int) IS NULL OR EXISTS (
                    SELECT 1 FROM order_entries fe
                    JOIN menu_items fm ON fm.id = fe.menu_item_id
                    JOIN menu_sections fs ON fs.id = fm.menu_section_id
                    WHERE fe.order_id = {$o}.id AND fs.menu_id = CAST(:menu AS int)
                ))";
    }
}
