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
 * `overview()` answers `kpis`, `hours`, `categories`, `waiters`, `cancellations` and `openTables`. The first five
 * report the period; the last reports **the present** -- see "The open tables" below.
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
 *
 * ## The three panels
 *
 * **categories** is `menu_sections` by the money of **their own lines**, so a mixed order is split between the
 * sections it bought from rather than attributed whole to one of them -- the only figure here that is a sum of
 * `lineTotal()` rather than of `orderTotal()`. The two agree **to the second rounding** `Order::getPrice()`
 * applies to the sum of its lines, which is why the panel adds up to the headline figure on any period a
 * person looks at; it is not an identity, and it should not be checked as one. Measured over the whole modern
 * era the panel's total is 2,336,187.4999999977 against the headline's 2,336,187.4999999963 -- 1.4e-9 apart in
 * absolute terms, 6e-16 in relative ones, which is float summation order and not a disagreement. A test over
 * that much money needs a **relative** tolerance; this class's own epsilon of 1e-9 is an absolute one, which
 * a day or a month stays comfortably inside.
 *
 * **waiters** is the legacy `OrdersReportService`'s waiter stats: a row only for an order that **has** a waiter,
 * which is the whole correctness question of this panel. An order with no waiter is in sales and in no waiter's
 * column, so **waiter sales do not sum to total sales** (spec 1.3) and a bare `GROUP BY user_id` would invent a
 * nameless waiter holding the difference.
 *
 * The guard is on the **waiter**, not on the employee, because that is the condition the legacy service tests.
 * Spec 0.1 reads as though the two were the same thing -- "2,666 orders carry an `employee_id` with no waiter
 * and no table" -- and they are not: measured on 2026-10-27, 2,666 orders carry an `employee_id` and no table,
 * **2,665 of them carry a waiter as well**, and exactly **one** order in the whole history has no waiter at all.
 * So an employee's meal keyed by a waiter is in that waiter's sales today, and stays there; what it never joins
 * is their tables or their covers, because it has no table. The legacy service's own comment ("self-meal orders
 * have no waiter and are excluded") is wrong about this database, and mirroring the condition rather than the
 * comment is what keeps the two pages agreeing.
 *
 * Each of the three figures counts the population its own card counts: every order of theirs for `sales`, the
 * ones with a table for `perTable`, the ones with a table that are not drinks-only for `perGuest`. A waiter who
 * served no table divides 0 by 0, and answers 0.00.
 *
 * **cancellations** is one row per `order_entry_cancellations` row, because the reason lives on that row and is
 * free text the list publishes verbatim. The chips are the same rows grouped by `ReportSql::folded()` -- the
 * fold the rest of the back office searches with, case and whitespace and **accent** and **final sigma**, which
 * takes 1,231 spellings to 967 where case and whitespace alone leave 1,110 -- and spec 0.2 rules a top six with
 * one "everything else" number rather than a chip each. A chip is labelled with its group's commonest verbatim
 * spelling, never with the folded key, which is a misspelling by construction. The grouping is done in PHP over
 * the rows the one statement already answered, so a chip cannot disagree with the list below it; the list is the
 * whole period (391 rows in the heaviest month ever recorded), and a caller that ever truncates it has to take
 * the counts into SQL.
 *
 * ## The open tables, which are live
 *
 * Every other panel here measures a period. **`openTables()` measures now**, and ignores the period, the
 * comparison window and the menu filter entirely -- the design labels it "live" and that is meant literally: an
 * open order from last Thursday is a table somebody is still owed money by today, however the screen's period
 * is set. The one filter it honours is the waiter, because the per-waiter view asks "which of *their* tables
 * are open".
 *
 * "Open" is `OrdersRepository::findActiveTableOrders()`'s definition -- `status = 'OPEN'` and a table -- which
 * `Admin\Homepage` already uses, so the Reports page and the dashboard cannot disagree about how many tables
 * are open. Nothing finer exists: no bill request and no partial payment is recorded (spec 0.2), and no seating
 * time (so a table with no order is not open as far as this database is concerned), which is why a row carries
 * a table, a waiter, guests, minutes and a total and no status.
 *
 * **guests** here is the head count, `adults + minors`, and **not** the covers rule the sales ratios use. That
 * rule exists to keep a drinks-only table out of the denominator of *sales per guest*; it was never a claim
 * that those people are not in the room. This panel is a count of the people at tables right now, and four
 * people nursing four coffees are four people.
 *
 * The waiter keeps the distinction the waiter panel keeps: `null` is an order nobody keyed, the empty string is
 * an order whose waiter has been deleted from `users`.
 *
 * **`orders.user_id` has no foreign key and `orders.table_id` does** (`fk_table`, 0 violating rows). That
 * asymmetry is why Task 4 needed a `LEFT JOIN` to `users` and this panel does not need one for `tables`: a
 * deleted waiter is a state the database allows, a missing table is one it refuses. The `tables` join is a
 * `LEFT JOIN` all the same -- it costs nothing and cannot lose a row -- but no test can reach the branch it
 * guards, and none pretends to.
 *
 * Each row carries the **order's id**, because two open orders can share a table and the table is therefore not
 * a key; a list rendered without one reuses its DOM between rows.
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

    /**
     * The two populations the figures below divide by, as predicates over a row of a `scoped` CTE -- which is
     * the contract every pass in this class keeps: a `scoped` row exposes `table_id` and `drinks_only`.
     *
     * They are constants and not three hand-written copies because spec 1.3's hard requirement is that the
     * overview and the per-waiter view **agree**, and the covers rule is the one most easily got subtly wrong:
     * `orders.adults` is set on take-away too, and a table that only drank is a table with no covers. Three
     * copies of it is how the two views stop agreeing, and the per-waiter view adds a fourth.
     */
    private const TABLES = 'table_id IS NOT NULL';
    private const COVERS = 'table_id IS NOT NULL AND NOT drinks_only';

    /**
     * How many cancellation reasons get a chip of their own, the rest being one number (spec 0.2). Six because
     * the reasons are free text with a long tail -- 1,110 distinct over 3,003 rows after folding -- and the
     * design's chip row holds about that many before it wraps into the list below it.
     */
    private const REASON_CHIPS = 6;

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
     *     hours: list<array{hour: int, sales: float, tables: int, guests: int, days: int}>,
     *     categories: list<array{id: int, name: string, sales: float, share: float}>,
     *     waiters: list<array{id: int, name: string, tables: int, guests: int, sales: float, perTable: float,
     *         perGuest: float, cancelled: int}>,
     *     cancellations: array{
     *         rows: list<array{time: string, item: ?string, table: ?string, waiter: ?string, reason: string,
     *             amount: float}>,
     *         reasons: list<array{reason: string, count: int}>,
     *         otherCount: int
     *     },
     *     openTables: array{count: int, total: float, guests: int, rows: list<array{id: int, table: ?string,
     *         waiter: ?string, guests: int, minutes: int, total: float}>}
     * }
     */
    public function overview(ReportPeriod $period, ?int $menuId = null): array
    {
        // Orders before the 2024 price format cannot be priced at all (spec 0.1.1), so a period that ends
        // before the cutoff answers zeroes without asking: there is no question to ask.
        if (!$period->reportable) {
            return [
                'kpis' => $this->figures([], false),
                'hours' => [],
                'categories' => [],
                'waiters' => [],
                'cancellations' => ['rows' => [], 'reasons' => [], 'otherCount' => 0],
                // Live, so there is a question to ask even when the period has none.
                'openTables' => $this->openTables(null),
            ];
        }

        $counts = $this->headlineFigures($period, $menuId);
        $cancelled = $this->cancelledFigures($period, $menuId);
        $comparable = $period->comparisonStart !== null && ($counts['comparison_orders'] ?? 0) > 0;

        return [
            'kpis' => $this->figures($counts + $cancelled, $comparable),
            'hours' => $this->hours($period, $menuId),
            'categories' => $this->categories($period, $menuId),
            'waiters' => $this->waiterRows($period, $menuId),
            'cancellations' => $this->cancellations($period, $menuId),
            'openTables' => $this->openTables(null),
        ];
    }

    /**
     * The tables with an order open right now: how many, what is owed on them, who is sitting at them, and a row
     * for each. Live -- it knows nothing of a period or a menu (see the class docblock).
     *
     * One statement, whatever the number of tables. The totals are window functions over the very rows
     * returned, so the headline cannot disagree with the list under it.
     *
     * @param ?int $waiterId only this waiter's tables -- including a waiter whose `users` row has been deleted,
     *                       because the filter is on `orders.user_id`, which needs no such row
     * @param ?DateTimeImmutable $now what "elapsed" is measured to; the database clock when omitted. A seam for
     *                       tests: a clock that cannot be held still cannot be asserted against a literal.
     * @return array{
     *     count: int,
     *     total: float,
     *     guests: int,
     *     rows: list<array{id: int, table: ?string, waiter: ?string, guests: int, minutes: int,
     *         total: float}>
     * }
     */
    public function openTables(?int $waiterId, ?DateTimeImmutable $now = null): array
    {
        // `ot` and not the `o` the other passes use, so the alias parameter is exercised rather than threaded.
        $total = ReportSql::orderTotal('ot');
        // `TABLES` is a predicate over a row exposing `table_id`; an `orders` row does. The joins below bring no
        // `table_id` of their own, so it cannot be ambiguous.
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    ot.id,
                    ot.created_at,
                    tt.name AS table_name,
                    CASE WHEN ot.user_id IS NULL THEN NULL ELSE COALESCE(tu.full_name, '') END AS waiter,
                    COALESCE(ot.adults, 0) + COALESCE(ot.minors, 0) AS guests,
                    GREATEST(0, floor(EXTRACT(EPOCH FROM (
                        COALESCE(CAST(:now AS timestamptz), clock_timestamp()) - ot.created_at
                    )) / 60))::int AS minutes,
                    {$total} AS total
                FROM orders ot
                LEFT JOIN tables tt ON tt.id = ot.table_id
                LEFT JOIN users tu ON tu.id = ot.user_id
                WHERE ot.status = 'OPEN'
                  AND " . self::TABLES . "
                  AND (CAST(:waiter AS int) IS NULL OR ot.user_id = CAST(:waiter AS int))
            )
            SELECT
                scoped.*,
                count(*) OVER () AS open_count,
                sum(total) OVER () AS open_total,
                sum(guests) OVER () AS open_guests
            FROM scoped
            ORDER BY created_at ASC, id ASC";

        $rows = $this->connection->fetchAllAssociative($sql, [
            'waiter' => $waiterId === null ? null : (string) $waiterId,
            'now' => $this->bound($now),
        ]);

        return [
            'count' => (int) ($rows[0]['open_count'] ?? 0),
            'total' => (float) ($rows[0]['open_total'] ?? 0),
            'guests' => (int) ($rows[0]['open_guests'] ?? 0),
            // Longest-waiting first: the table somebody should look at is the one at the top.
            'rows' => array_map(static fn(array $row): array => [
                // The order's id: two open orders can share a table, so nothing else is a stable key for a list.
                'id' => (int) $row['id'],
                'table' => $row['table_name'] === null ? null : (string) $row['table_name'],
                'waiter' => $row['waiter'] === null ? null : (string) $row['waiter'],
                'guests' => (int) $row['guests'],
                'minutes' => (int) $row['minutes'],
                'total' => (float) $row['total'],
            ], $rows),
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
                COALESCE(sum(total) FILTER (WHERE in_window AND " . self::TABLES . "), 0::double precision) AS \"tableSales\",
                count(*) FILTER (WHERE in_window AND " . self::TABLES . ") AS tables,
                COALESCE(sum(total) FILTER (WHERE in_window AND " . self::COVERS . "), 0::double precision) AS \"guestSales\",
                COALESCE(sum(guests) FILTER (WHERE in_window AND " . self::COVERS . "), 0) AS guests,
                count(*) FILTER (WHERE in_comparison) AS comparison_orders,
                COALESCE(sum(total) FILTER (WHERE in_comparison), 0::double precision) AS comparison_sales,
                COALESCE(sum(total) FILTER (WHERE in_comparison AND " . self::TABLES . "), 0::double precision) AS \"comparison_tableSales\",
                count(*) FILTER (WHERE in_comparison AND " . self::TABLES . ") AS comparison_tables,
                COALESCE(sum(total) FILTER (WHERE in_comparison AND " . self::COVERS . "), 0::double precision) AS \"comparison_guestSales\",
                COALESCE(sum(guests) FILTER (WHERE in_comparison AND " . self::COVERS . "), 0) AS comparison_guests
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
     * What sold: `menu_sections` by the money of their own lines, biggest first, each with its share.
     *
     * Keyed on the **line** rather than on the order, so the order that bought a steak and a glass of wine puts
     * 24.00 in the grill and 4.00 in the cellar instead of 28.00 in whichever one came first. That makes this
     * the one figure built from `lineTotal()`: `orderTotal()` cannot be split between sections.
     *
     * The share is of the categories' own total, so the bars add to 100%. The alternative, a share of
     * `kpis.sales`, is the same number to within the second rounding `Order::getPrice()` applies to the sum of
     * its lines -- every entry has a menu item (`order_entries.menu_item_id` is `NOT NULL`, measured) so no
     * money is outside a section -- but it could not be relied on to reach 100% and the design's own `pct`
     * divides by the panel's total.
     *
     * @return list<array{id: int, name: string, sales: float, share: float}>
     */
    private function categories(ReportPeriod $period, ?int $menuId): array
    {
        $line = ReportSql::lineTotal('ke');
        $name = $this->translatedName('menu_section_translations', 'menu_section_id', 'totals.id');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT ks.id AS id, {$line} AS total
                FROM order_entries ke
                JOIN orders ko ON ko.id = ke.order_id
                JOIN menu_items km ON km.id = ke.menu_item_id
                JOIN menu_sections ks ON ks.id = km.menu_section_id
                WHERE {$this->inWindow('ko')} AND {$this->matchesMenu('ko')}
            ),
            totals AS (
                SELECT id, COALESCE(sum(total), 0::double precision) AS sales FROM scoped GROUP BY id
            )
            SELECT totals.id, totals.sales, {$name} AS name
            FROM totals
            ORDER BY totals.sales DESC, totals.id ASC";

        $rows = $this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId));
        $total = array_sum(array_map(static fn(array $row): float => (float) $row['sales'], $rows));

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'sales' => (float) $row['sales'],
            // A period whose every section totalled nothing -- complimentary items only -- divides by zero.
            'share' => $total == 0.0 ? 0.0 : (float) $row['sales'] / $total,
        ], $rows);
    }

    /**
     * Who sold it: a row per waiter, biggest first.
     *
     * `user_id IS NOT NULL` is the whole panel, and it is the legacy service's own condition rather than a test
     * on `employee_id` -- see the class docblock for why those are not the same set. An order with no waiter is
     * in sales and in no waiter's column; grouped without the guard it becomes a row with no id and no name,
     * which then appears in the list and in every share taken over it.
     *
     * The join to `users` is a **`LEFT JOIN`**, and the difference between that and the guard above is 62% of a
     * real day's money. `orders.user_id` carries **no foreign key** -- `fk_table` is the only one on the table
     * -- so a waiter can be deleted while 14,812 orders go on pointing at them, which is exactly the state
     * `user_id = 54` is in, 53 of those orders inside the reportable era. An inner join drops their row *and
     * their money*, silently, into the gap the "waiter sales do not sum to total sales" rule already explains
     * away: on 2024-05-17 that is 1,701.60 of 2,757.30 and the top seller of the day. "Nobody keyed this order"
     * and "the person who keyed it has been deleted" are two different facts, so the first is dropped by the
     * `WHERE` and the second is kept, nameless -- the empty string, because a label for it is copy and copy
     * lives in `el.js`.
     *
     * The three money figures keep their own populations, matching the three headline cards: all of the
     * waiter's orders (their take-away included, as the legacy service has it), those with a table, and those
     * with a table that are not drinks-only. The two ratios are published rather than left to the caller because
     * the table sales they divide are not otherwise in the payload, and both answer 0.00 for a waiter who served
     * no table at all rather than dividing by zero.
     *
     * `cancelled` is a **count of cancellation rows**, counted once per order inside the pass, which is what
     * spec 1.3 means by a cancellation count and what the design's "2 items" column shows.
     *
     * @return list<array{id: int, name: string, tables: int, guests: int, sales: float, perTable: float,
     *     perGuest: float, cancelled: int}>
     */
    private function waiterRows(ReportPeriod $period, ?int $menuId): array
    {
        $total = ReportSql::orderTotal('wo');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    wo.user_id AS waiter,
                    wo.table_id,
                    wo.adults + wo.minors AS guests,
                    {$this->drinksOnly('wo')} AS drinks_only,
                    {$total} AS total,
                    (
                        SELECT count(*) FROM order_entry_cancellations wc
                        JOIN order_entries we ON we.id = wc.order_entry_id
                        WHERE we.order_id = wo.id
                    ) AS cancelled
                FROM orders wo
                WHERE wo.user_id IS NOT NULL AND {$this->inWindow('wo')} AND {$this->matchesMenu('wo')}
            ),
            totals AS (
                SELECT
                    waiter,
                    count(*) FILTER (WHERE " . self::TABLES . ") AS tables,
                    COALESCE(sum(guests) FILTER (WHERE " . self::COVERS . "), 0) AS guests,
                    COALESCE(sum(total), 0::double precision) AS sales,
                    COALESCE(sum(total) FILTER (WHERE " . self::TABLES . "), 0::double precision) AS table_sales,
                    COALESCE(sum(total) FILTER (WHERE " . self::COVERS . "), 0::double precision)
                        AS guest_sales,
                    COALESCE(sum(cancelled), 0) AS cancelled
                FROM scoped
                GROUP BY waiter
            )
            SELECT totals.*, COALESCE(wu.full_name, '') AS name
            FROM totals
            LEFT JOIN users wu ON wu.id = totals.waiter
            ORDER BY totals.sales DESC, COALESCE(wu.full_name, '') ASC, totals.waiter ASC";

        $rows = $this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId));

        return array_map(static function (array $row): array {
            $tables = (int) $row['tables'];
            $guests = (int) $row['guests'];

            return [
                'id' => (int) $row['waiter'],
                'name' => (string) $row['name'],
                'tables' => $tables,
                'guests' => $guests,
                'sales' => (float) $row['sales'],
                'perTable' => $tables === 0 ? 0.0 : (float) $row['table_sales'] / $tables,
                'perGuest' => $guests === 0 ? 0.0 : (float) $row['guest_sales'] / $guests,
                'cancelled' => (int) $row['cancelled'],
            ];
        }, $rows);
    }

    /**
     * What was cancelled: a row per cancellation, most recent first, and the folded top-six reasons.
     *
     * The rows belong to the period by the **order's** `created_at` like the figure they add up to, so a
     * cancellation keyed in at 03:30 is listed with the 23:00 sale it refers to -- in a window its own stamp
     * falls outside of, which is the point of the rule (spec 1.3). A row's `time` is nonetheless its own, since
     * two cancellations of one order happened at two different moments and the order's time is already on the
     * order.
     *
     * The amount is `ReportSql::cancelledUnit()`, the figure's own expression per row, so the list sums to the
     * card. The reasons are folded and counted here rather than in a second statement: the fold itself is SQL,
     * the counting is over rows this pass has already answered, and counting them anywhere else is a second
     * population that can drift from the list it labels.
     *
     * `waiter` keeps the distinction the waiter panel keeps, and for the same reason: `null` is an order nobody
     * keyed, the **empty string** is an order whose waiter has been deleted out of `users` (14,812 orders are in
     * that state). A single `LEFT JOIN` would collapse the two and make the list disagree with the panel beside
     * it, which is how `sum(waiters.cancelled)` came to read 1 against two rows of this list.
     *
     * @return array{
     *     rows: list<array{time: string, item: ?string, table: ?string, waiter: ?string, reason: string,
     *         amount: float}>,
     *     reasons: list<array{reason: string, count: int}>,
     *     otherCount: int
     * }
     */
    private function cancellations(ReportPeriod $period, ?int $menuId): array
    {
        $amount = ReportSql::cancelledUnit('xe');
        $item = $this->translatedName('menu_item_translations', 'menu_item_id', 'xm.id');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    xc.id AS id,
                    xc.created_at AS at,
                    xc.cancellation_reason AS reason,
                    " . ReportSql::folded('xc.cancellation_reason') . " AS folded,
                    {$amount} AS amount,
                    {$item} AS item,
                    xt.name AS table_name,
                    CASE WHEN xo.user_id IS NULL THEN NULL ELSE COALESCE(xu.full_name, '') END AS waiter
                FROM order_entry_cancellations xc
                JOIN order_entries xe ON xe.id = xc.order_entry_id
                JOIN orders xo ON xo.id = xe.order_id
                LEFT JOIN menu_items xm ON xm.id = xe.menu_item_id
                LEFT JOIN tables xt ON xt.id = xo.table_id
                LEFT JOIN users xu ON xu.id = xo.user_id
                WHERE {$this->inWindow('xo')} AND {$this->matchesMenu('xo')}
            )
            SELECT * FROM scoped ORDER BY at DESC, id DESC";

        $timezone = $period->start->getTimezone();
        $rows = [];
        $groups = [];
        foreach ($this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId)) as $row) {
            $folded = (string) $row['folded'];
            $spelling = (string) $row['reason'];
            $groups[$folded]['count'] = ($groups[$folded]['count'] ?? 0) + 1;
            // The vote for the chip's label is taken on the trimmed spelling: a stray space either side is not
            // a spelling, and letting it split the vote would both pick a less common wording and print the
            // stray space on the chip. The row below keeps the reason byte for byte all the same.
            $label = trim($spelling);
            $groups[$folded]['spellings'][$label] = ($groups[$folded]['spellings'][$label] ?? 0) + 1;
            $rows[] = [
                'time' => (new DateTimeImmutable((string) $row['at']))->setTimezone($timezone)->format(DATE_ATOM),
                'item' => $row['item'] === null ? null : (string) $row['item'],
                'table' => $row['table_name'] === null ? null : (string) $row['table_name'],
                'waiter' => $row['waiter'] === null ? null : (string) $row['waiter'],
                'reason' => (string) $row['reason'],
                'amount' => (float) $row['amount'],
            ];
        }

        $reasons = [];
        foreach ($groups as $folded => $group) {
            $reasons[] = [
                'reason' => self::commonestSpelling($group['spellings']),
                'count' => $group['count'],
                'folded' => (string) $folded,
            ];
        }
        // Commonest group first, and by the folded key where two groups tie, so which group gets the sixth chip
        // is not a matter of the order the rows happened to arrive in. The key rather than the label, because
        // the key is what the group is and the label is only how it is spelt.
        usort($reasons, static fn(array $a, array $b): int
            => [$b['count'], $a['folded']] <=> [$a['count'], $b['folded']]);

        $chips = array_map(
            static fn(array $reason): array => ['reason' => $reason['reason'], 'count' => $reason['count']],
            array_slice($reasons, 0, self::REASON_CHIPS)
        );

        return [
            'rows' => $rows,
            'reasons' => $chips,
            'otherCount' => array_sum(array_column(array_slice($reasons, self::REASON_CHIPS), 'count')),
        ];
    }

    /**
     * How a group of folded reasons is spelt on its chip: the spelling most of its rows use, the first
     * alphabetically where two spellings tie.
     *
     * Not the folded key, which is a misspelling by construction -- `λάθος` and `λαθος` fold to `λαθοσ`, a
     * final sigma where a Greek reader expects none. The fold exists to group; it was never a spelling, and
     * showing the owner a word their staff did not type, to advertise that the grouping worked, is the wrong
     * trade. So the fold decides what is one reason and the staff decide how it reads.
     *
     * @param array<string, int> $spellings every verbatim spelling in the group, and how many rows used it
     */
    private static function commonestSpelling(array $spellings): string
    {
        $best = '';
        $bestCount = -1;
        foreach ($spellings as $spelling => $count) {
            $spelling = (string) $spelling;
            if ($count > $bestCount || ($count === $bestCount && $spelling < $best)) {
                $best = $spelling;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * The name of a `menu_sections` or `menu_items` row, in the language the owner reads.
     *
     * The default language as `Domain\Services\DefaultLanguage` defines it -- the row flagged default, else the
     * first active one by position, else the first at all -- expressed as an ordering so one statement answers
     * it for every row without this service taking a dependency on the languages table. Where the default
     * language has no translation for a row the next best language's name is used, because a report with a
     * blank where a name should be reads as a broken screen rather than as a missing translation.
     *
     * The three arguments are this class's own literals, never a caller's.
     */
    private function translatedName(string $table, string $foreignKey, string $id): string
    {
        return "(
                SELECT nt.name FROM {$table} nt
                JOIN languages nl ON nl.id = nt.language_id
                WHERE nt.{$foreignKey} = {$id}
                ORDER BY nl.is_default DESC, nl.is_active DESC, nl.position ASC, nl.id ASC
                LIMIT 1
            )";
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
                count(*) FILTER (WHERE " . self::TABLES . ") AS tables,
                COALESCE(sum(guests) FILTER (WHERE " . self::COVERS . "), 0) AS guests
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
