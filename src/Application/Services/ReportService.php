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
 * report the period; the last reports **the present** -- see "The open tables" below. `waiters()` answers the
 * same period through one person, out of the same passes -- see "The per-waiter view".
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
 * **cancelledAmount** is the legacy page's cancellation formula (`ReportSql::cancelledAmount()`), which is
 * deliberately not the line total; a cancelled line stays in sales. It is money wherever it appears -- in the
 * KPIs, in the team block and on the per-waiter card -- and the **count** of the same rows is
 * `cancelledCount`, in the overview's waiter panel. Neither name ever means the other thing: the design calls
 * both of them "Cancelled", and a payload that did the same would hand the front end a number whose unit
 * depends on which panel is reading it.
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
 * ## The per-waiter view
 *
 * `waiters()` answers the same period through one person: the list of who sold, each with their share of the
 * team, and one of them measured against it card by card -- plus their own hours, sections, cancellations and
 * open tables, which are the overview's own passes with a waiter predicate on them.
 *
 * Spec 1.3's hard requirement is that **the two views agree**: the team figure a waiter is compared against is
 * the number the overview's KPI shows for the same period and filters. Three decisions carry it, and all three
 * are structural rather than careful:
 *
 *  - The team is the **waiter-attributed** total -- the overview's own waiter rows, summed -- and not
 *    `kpis.sales`. Self-meals and take-away with nobody's name on them are in the till and in no waiter's
 *    column, so a share of the till could not reach 100% on any period, and a percentage that cannot reach
 *    100% is a figure an owner stops believing. The denominator is published as `team` beside the list that
 *    divides by it, so the payload says what it divided by. The two totals are the same number whenever every
 *    order was keyed by somebody, which is the normal state of this database: exactly one order in 47,756 has
 *    no waiter at all.
 *    "The same number" is the same to **float summation order** and no closer: the two are the sum of the same
 *    orders added in a different order, and over the whole of 2025 they read 1266444.7000000090 against
 *    1266444.6999999976 -- 1.14e-8 apart, 9e-15 in relative terms, with no waiter-less money in the period. A
 *    test over that much money needs a **relative** tolerance, as the categories note above says; an
 *    absolute epsilon such as the test file's 1e-9 is one a day or a month stays inside and a year does not,
 *    and a red from it over a long period is not a defect.
 *  - Every ratio is the **pooled** one -- team sales over team tables -- because `waiterFigures()` is applied
 *    to a waiter's row and to the element-wise sum of every row. The mean of the waiters' own ratios is no
 *    figure the overview shows, and a second expression for the team is how it would get in.
 *  - The panels are the **same passes**, filtered. `hours()`, `categories()` and `cancellations()` take a
 *    waiter rather than growing per-view copies, which is the same reasoning as `TABLES` and `COVERS` being
 *    constants: a fourth copy of a predicate is how two screens come to disagree.
 *
 * `pace()` is this view's own pass, and the one figure here that is honest about being partial: average table
 * time is measured over the tables that have a `paid_at` (1,884 orders have none) and carries how many that
 * was, for the waiter and for the team. Spec 0.2 cuts the design's fourth pace metric, "first order after
 * seating": nothing records a seating time, and an order is the first thing that happens to a table.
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
 * the retired `/admin/` dashboard used too, so this panel inherited a definition the back office already
 * agreed on rather than inventing one. Nothing finer exists: no bill request and no partial payment is recorded (spec 0.2), and no seating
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
        'cancelledAmount' => true,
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
     * The per-waiter view's six cards (spec 1.3), each one money or a count, and whether the comparison with
     * the team is a **share** of it ("% of team") or a comparison with its **average** ("vs team avg").
     *
     * The first three and the last are sums, so a share of the team's own total is the honest comparison; the
     * two ratios are averages, where a share would be meaningless (a waiter who takes 40.00 a table is not "80%
     * of" a team that takes 50.00). The design draws exactly this distinction and the front end needs to be told
     * which it is, because both are published as two bare numbers.
     */
    private const WAITER_FIGURES = [
        'sales' => ['share', true],
        'tables' => ['share', false],
        'guests' => ['share', false],
        'perTable' => ['average', true],
        'perGuest' => ['average', true],
        'cancelledAmount' => ['share', true],
    ];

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
     *         perGuest: float, cancelledCount: int}>,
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
     * The VAT in the period's sales, by the rate each line was sold at.
     *
     * The same population and pricing as {@see categories()} -- the period's in-window order entries, each priced
     * through `ReportSql::lineTotal()` -- regrouped by VAT rate, so `totals.gross + unrated.gross` is the
     * categories' total for the same period and menu chip.
     *
     * **Which rate.** An order line keeps the percentage its item was sold at (`order_entries.vat_percent`, copied
     * by `OrderEntry::setMenuItem()`), and that copy is what counts: re-pricing a rate, deleting it, or moving the
     * item to another rate does not restate a line that has one. A line with **no copy** -- every line written
     * before 2026-12-16, and any sold while its item named no rate -- falls back to the rate its item names
     * **today**, so history can still be read once the owner has given the items their rates; that part does move
     * with the item. A line with neither has no VAT to compute: its sales are published apart, as `unrated`, never
     * as 0%.
     *
     * **Menu prices include VAT**, so a rate's sales are the GROSS figure: `net = gross / (1 + rate / 100)` and
     * `vat = gross - net`, each rounded to the cent **per row** (a report's summary, not a per-line fiscal
     * computation), and the totals are the sums of those rounded rows so the table adds up on screen.
     *
     * A row is a rate **at a percentage**: a rate re-priced inside the period is two rows under the one name. Rows
     * come in the owner's order (the Settings page's list), then by percentage; a rate that has since been deleted
     * keeps its row, last, with `id` null and an empty name (the percentage is the label). A rate nothing sold
     * under is absent.
     *
     * @return array{
     *     rows: list<array{id: ?int, name: string, rate: float, gross: float, net: float, vat: float}>,
     *     totals: array{gross: float, net: float, vat: float},
     *     unrated: array{gross: float, items: int}
     * }
     */
    public function vat(ReportPeriod $period, ?int $menuId = null): array
    {
        $line = ReportSql::lineTotal('ve');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    CASE WHEN ve.vat_percent IS NOT NULL THEN ve.vat_rate_id ELSE vm.vat_rate_id END AS rate_id,
                    COALESCE(ve.vat_percent, now_rate.rate) AS percent,
                    vm.id AS item_id,
                    {$line} AS total
                FROM order_entries ve
                JOIN orders vo ON vo.id = ve.order_id
                JOIN menu_items vm ON vm.id = ve.menu_item_id
                LEFT JOIN vat_rates now_rate ON now_rate.id = vm.vat_rate_id
                WHERE {$this->inWindow('vo')} AND {$this->matchesMenu('vo')}
            ),
            totals AS (
                SELECT rate_id, percent, COALESCE(sum(total), 0::double precision) AS gross, count(DISTINCT item_id) AS items
                FROM scoped GROUP BY rate_id, percent
            )
            SELECT totals.rate_id, totals.percent, totals.gross, totals.items, vr.name
            FROM totals
            LEFT JOIN vat_rates vr ON vr.id = totals.rate_id
            ORDER BY vr.position ASC NULLS LAST, vr.id ASC NULLS LAST, totals.percent ASC NULLS LAST";

        $found = $this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId));

        $rows = [];
        $unrated = ['gross' => 0.0, 'items' => 0];
        foreach ($found as $row) {
            $gross = round((float) $row['gross'], 2);
            if ($row['percent'] === null) {
                $unrated = ['gross' => $gross, 'items' => (int) $row['items']];
                continue;
            }
            $rate = (float) $row['percent'];
            $net = round($gross / (1 + $rate / 100), 2);
            $rows[] = [
                'id' => $row['rate_id'] === null ? null : (int) $row['rate_id'],
                'name' => (string) ($row['name'] ?? ''),
                'rate' => $rate,
                'gross' => $gross,
                'net' => $net,
                'vat' => round($gross - $net, 2),
            ];
        }
        $sum = static fn(string $key): float => round(array_sum(array_column($rows, $key)), 2);

        return [
            'rows' => $rows,
            'totals' => ['gross' => $sum('gross'), 'net' => $sum('net'), 'vat' => $sum('vat')],
            'unrated' => $unrated,
        ];
    }

    /**
     * What sold, by **menu item**: the Dashboard's ranking, biggest money first.
     *
     * The same population and pricing as {@see categories()} -- the period's in-window order entries, each
     * priced through `ReportSql::lineTotal()` -- regrouped by item instead of by section, so the ranking's
     * money sums to the categories' sales for the same period and menu chip and the two screens cannot disagree.
     * The ties break on the item id so the order is stable between polls.
     *
     * @return list<array{rank: int, id: int, name: string, category: string, quantity: int, money: float}>
     */
    public function topItems(ReportPeriod $period, ?int $menuId = null, int $limit = 5): array
    {
        if ($limit < 1) {
            return [];
        }

        $line = ReportSql::lineTotal('ke');
        $itemName = $this->translatedName('menu_item_translations', 'menu_item_id', 'totals.id');
        $sectionName = $this->translatedName('menu_section_translations', 'menu_section_id', 'totals.section_id');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT km.id AS id, km.menu_section_id AS section_id, ke.quantity AS quantity, {$line} AS total
                FROM order_entries ke
                JOIN orders ko ON ko.id = ke.order_id
                JOIN menu_items km ON km.id = ke.menu_item_id
                JOIN menu_sections ks ON ks.id = km.menu_section_id
                WHERE {$this->inWindow('ko')} AND {$this->matchesMenu('ko')}
            ),
            totals AS (
                SELECT id, section_id, COALESCE(sum(quantity), 0) AS quantity,
                       COALESCE(sum(total), 0::double precision) AS money
                FROM scoped GROUP BY id, section_id
            )
            SELECT totals.id, totals.quantity, totals.money, {$itemName} AS name, {$sectionName} AS category
            FROM totals
            ORDER BY totals.money DESC, totals.id ASC
            LIMIT {$limit}";

        $rows = $this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId));

        $ranked = [];
        foreach (array_values($rows) as $i => $row) {
            $ranked[] = [
                'rank' => $i + 1,
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'category' => (string) $row['category'],
                'quantity' => (int) $row['quantity'],
                'money' => (float) $row['money'],
            ];
        }

        return $ranked;
    }

    /**
     * How many orders the period holds, and how they split: the count `figures()` computes and drops
     * (`orders`) beside the at-table count that is `kpis.tables` -- both read through the same `in_window`
     * and `TABLES` predicates as {@see headlineFigures()} -- and the take-away remainder.
     *
     * @return array{orders: int, atTable: int, takeAway: int}
     */
    public function orderCounts(ReportPeriod $period, ?int $menuId = null): array
    {
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT o.table_id
                FROM orders o
                WHERE {$this->inWindow('o')} AND {$this->matchesMenu('o')}
            )
            SELECT
                count(*) AS orders,
                count(*) FILTER (WHERE " . self::TABLES . ") AS \"atTable\",
                count(*) FILTER (WHERE table_id IS NULL) AS \"takeAway\"
            FROM scoped";

        $row = $this->connection->fetchAssociative($sql, $this->parameters($sql, $period, $menuId)) ?: [];

        return [
            'orders' => (int) ($row['orders'] ?? 0),
            'atTable' => (int) ($row['atTable'] ?? 0),
            'takeAway' => (int) ($row['takeAway'] ?? 0),
        ];
    }

    /**
     * The per-waiter view: everybody with their share of the team, and one of them measured against it.
     *
     * The team is the **waiter-attributed** total -- the same rows the overview's waiter panel publishes, summed
     * -- and never `kpis.sales`, because self-meals and take-away without a waiter are in the till and in
     * nobody's column (spec 1.3). A "% of team" over the till could not reach 100% on any period, and a
     * percentage that cannot reach 100% is the kind of figure that makes an owner stop believing a report. So
     * the denominator is published as `team` beside the list that divides by it, and again on each card as
     * `team`, from the one variable: the payload says what it divided by rather than leaving the reader to guess.
     *
     * The two are the same number whenever every order in the period was keyed by somebody, which is the normal
     * state of this database -- exactly **one** order in 47,756 has no waiter at all (spec 0.1) -- and that is
     * where spec 1.3's hard requirement bites: **the overview and this view must agree.** The team figure is the
     * number the overview's KPI shows for the same period and filters, so the ratios are the **pooled** ones
     * (team sales over team tables), never the mean of the waiters' own ratios, which is no figure the overview
     * has. It holds structurally rather than by care: `waiterFigures()` is applied to a waiter's row and to the
     * element-wise sum of every row, so a waiter's ratio and the team's are one expression.
     *
     * @param ?int $waiterId whose view this is; `null` opens on the biggest seller, so the screen has somebody
     *                       to show (spec 1.4). A waiter who sold nothing in the period -- including one
     *                       `users` has no row for, which no validation can tell from a deleted one, since
     *                       `orders.user_id` has no foreign key -- is **not** in the list and is still answered:
     *                       zeroes, their name, their empty hour grid and their live open tables, never a `null`
     *                       where a number belongs. `selected` is `null` only when nobody was asked for and
     *                       nobody sold.
     * @return array{
     *     list: list<array{id: int, name: string, sales: float, tables: int, guests: int, share: float}>,
     *     team: array{sales: float, tables: int, guests: int, cancelledAmount: float},
     *     selected: ?array{
     *         id: int, name: string,
     *         kpis: array<string, array{value: float|int, team: float|int, kind: string}>,
     *         hours: list<array{hour: int, sales: float, tables: int, guests: int, days: int}>,
     *         pace: array{
     *             tableMinutes: array{value: float, team: float, sampleSize: int, teamSampleSize: int},
     *             itemsPerGuest: array{value: float, team: float},
     *             drinksShare: array{value: float, team: float}
     *         },
     *         categories: list<array{id: int, name: string, sales: float, share: float}>,
     *         cancellations: array{rows: list<array<string, mixed>>, reasons: list<array{reason: string,
     *             count: int}>, otherCount: int},
     *         openTables: array{count: int, total: float, guests: int, rows: list<array<string, mixed>>}
     *     }
     * }
     */
    public function waiters(ReportPeriod $period, ?int $menuId = null, ?int $waiterId = null): array
    {
        $rows = $this->waiterTotals($period, $menuId);

        $teamRow = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if ($column !== 'waiter' && $column !== 'name') {
                    $teamRow[$column] = ($teamRow[$column] ?? 0) + $value;
                }
            }
        }
        $team = self::waiterFigures($teamRow);

        $list = array_map(static fn(array $row): array => [
            'id' => (int) $row['waiter'],
            'name' => (string) $row['name'],
            'sales' => (float) $row['sales'],
            'tables' => (int) $row['tables'],
            'guests' => (int) $row['guests'],
            // A team that sold nothing -- every line complimentary, which 14,867 modern entries are -- divides
            // by zero, and a share of nothing is 0% rather than a NaN the screen would render as "NaN%".
            'share' => $team['sales'] == 0.0 ? 0.0 : (float) $row['sales'] / $team['sales'],
        ], $rows);

        $answer = [
            'list' => $list,
            'team' => [
                'sales' => $team['sales'],
                'tables' => $team['tables'],
                'guests' => $team['guests'],
                'cancelledAmount' => $team['cancelledAmount'],
            ],
            'selected' => null,
        ];

        // Nobody asked for and nobody to pick: the list is ordered by sales, so its head is the biggest seller.
        $id = $waiterId ?? (isset($rows[0]) ? (int) $rows[0]['waiter'] : null);
        if ($id === null) {
            return $answer;
        }

        $own = [];
        foreach ($rows as $row) {
            if ((int) $row['waiter'] === $id) {
                $own = $row;
                break;
            }
        }

        $pace = $this->pace($period, $menuId, $id);
        $answer['selected'] = [
            'id' => $id,
            // From their own row where they have one, so the list and the heading cannot print two names; the
            // pass above answers it for a waiter with nothing in the period, out of the same column with the
            // same empty-string fallback for a `users` row that is gone.
            'name' => (string) ($own['name'] ?? $pace['name']),
            'kpis' => self::waiterKpis(self::waiterFigures($own), $team),
            'hours' => $this->hours($period, $menuId, $id),
            'pace' => self::paceFigures($pace),
            'categories' => $this->categories($period, $menuId, $id),
            'cancellations' => $this->cancellations($period, $menuId, $id),
            'openTables' => $this->openTables($id),
        ];

        return $answer;
    }

    /**
     * One row per order of the period, oldest first -- the CSV export's rows, and the one pass here that is not an
     * aggregate. A Generator over one statement: the whole modern era is 47,756 orders, so the caller writes each
     * row as it arrives and nothing here holds more than the row in hand. Nothing is hydrated.
     *
     * The same scope as every other pass -- `inWindow()`, `matchesMenu()` and `matchesWaiter()`, and the money is
     * `ReportSql::orderTotal()`, so a row's total is the figure that order contributed to the overview. A period
     * with no orders answers no rows.
     *
     * `items` is the sum of the entries' quantities (the plates carried, not the lines they were keyed on). The
     * waiter is `null` when nobody keyed the order and `''` when the order points at a `users` row that is gone,
     * the same two answers the cancellation list gives: `orders.user_id` has no foreign key and 14,812 orders point
     * at a missing row, so the join to `users` is a LEFT one and an inner join would drop whole orders.
     *
     * @return \Generator<int, array{id: int, at: DateTimeImmutable, table: ?string, waiterId: ?int, waiter: ?string,
     *     adults: int, minors: int, items: int, total: float}>
     */
    public function orderRows(ReportPeriod $period, ?int $menuId = null, ?int $waiterId = null): \Generator
    {
        $total = ReportSql::orderTotal('o');
        $sql = "SELECT
                    o.id,
                    o.created_at AS at,
                    ot.name AS table_name,
                    o.user_id AS waiter_id,
                    CASE WHEN o.user_id IS NULL THEN NULL ELSE COALESCE(ou.full_name, '') END AS waiter,
                    o.adults,
                    o.minors,
                    COALESCE((SELECT sum(oi.quantity) FROM order_entries oi WHERE oi.order_id = o.id), 0) AS items,
                    {$total} AS total
                FROM orders o
                LEFT JOIN tables ot ON ot.id = o.table_id
                LEFT JOIN users ou ON ou.id = o.user_id
                WHERE {$this->inWindow('o')} AND {$this->matchesMenu('o')} AND {$this->matchesWaiter('o')}
                ORDER BY o.created_at ASC, o.id ASC";

        $timezone = $period->start->getTimezone();
        $rows = $this->connection->executeQuery($sql, $this->parameters($sql, $period, $menuId, $waiterId));
        foreach ($rows->iterateAssociative() as $row) {
            yield [
                'id' => (int) $row['id'],
                'at' => (new DateTimeImmutable((string) $row['at']))->setTimezone($timezone),
                'table' => $row['table_name'] === null ? null : (string) $row['table_name'],
                'waiterId' => $row['waiter_id'] === null ? null : (int) $row['waiter_id'],
                'waiter' => $row['waiter'] === null ? null : (string) $row['waiter'],
                'adults' => (int) $row['adults'],
                'minors' => (int) $row['minors'],
                'items' => (int) $row['items'],
                'total' => (float) $row['total'],
            ];
        }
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
                    COALESCE(o.adults, 0) + COALESCE(o.minors, 0) AS guests,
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
                COALESCE(sum(amount) FILTER (WHERE in_window), 0::double precision) AS \"cancelledAmount\",
                COALESCE(sum(amount) FILTER (WHERE in_comparison), 0::double precision)
                    AS \"comparison_cancelledAmount\"
            FROM scoped";

        $row = $this->connection->fetchAssociative($sql, $this->parameters($sql, $period, $menuId));

        return [
            'cancelledAmount' => (float) ($row['cancelledAmount'] ?? 0),
            'comparison_cancelledAmount' => (float) ($row['comparison_cancelledAmount'] ?? 0),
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
    private function categories(ReportPeriod $period, ?int $menuId, ?int $waiterId = null): array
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
                  AND {$this->matchesWaiter('ko')}
            ),
            totals AS (
                SELECT id, COALESCE(sum(total), 0::double precision) AS sales FROM scoped GROUP BY id
            )
            SELECT totals.id, totals.sales, {$name} AS name
            FROM totals
            ORDER BY totals.sales DESC, totals.id ASC";

        $rows = $this->connection->fetchAllAssociative(
            $sql,
            $this->parameters($sql, $period, $menuId, $waiterId)
        );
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
     * `user_id = 54` is in, 53 of those orders from 2024 on. An inner join drops their row *and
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
     * `cancelledCount` is a **count of cancellation rows**, counted once per order inside the pass, which is
     * what spec 1.3 means by a cancellation count and what the design's "2 items" column shows. The money of
     * those same rows is the per-waiter view's `cancelledAmount`, out of this same pass.
     *
     * @return list<array{id: int, name: string, tables: int, guests: int, sales: float, perTable: float,
     *     perGuest: float, cancelledCount: int}>
     */
    private function waiterRows(ReportPeriod $period, ?int $menuId): array
    {
        return array_map(static function (array $row): array {
            $figures = self::waiterFigures($row);

            return [
                'id' => (int) $row['waiter'],
                'name' => (string) $row['name'],
                'tables' => $figures['tables'],
                'guests' => $figures['guests'],
                'sales' => $figures['sales'],
                'perTable' => $figures['perTable'],
                'perGuest' => $figures['perGuest'],
                // The count of cancellation rows, which is what the design's "2 items" column shows. The
                // money of the same rows is `cancelledAmount`, on the per-waiter card and in the KPIs; one
                // name never means both, because a field whose meaning depends on where it is read is how a
                // screen comes to print a count of rows with a euro sign in front of it.
                'cancelledCount' => (int) $row['cancelled_count'],
            ];
        }, $this->waiterTotals($period, $menuId));
    }

    /**
     * One row per waiter with every column either view needs, biggest seller first: the raw pass both the
     * overview's panel and the per-waiter view read, which is spec 1.3's "one service, one query set".
     *
     * `cancelled_count` is a **count** of cancellation rows and `cancelled_amount` their money by the legacy formula
     * (`ReportSql::cancelledAmount()`, which is deliberately not a line total); the overview's panel publishes
     * the first and the per-waiter card the second, from the one pass, so the "N items" beside a figure can
     * never belong to a different set of rows than the figure.
     *
     * @return list<array<string, mixed>> keyed `waiter`, `name`, `tables`, `guests`, `sales`, `table_sales`,
     *     `guest_sales`, `cancelled_count`, `cancelled_amount`
     */
    private function waiterTotals(ReportPeriod $period, ?int $menuId): array
    {
        $total = ReportSql::orderTotal('wo');
        $amount = ReportSql::cancelledAmount('wa');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    wo.user_id AS waiter,
                    wo.table_id,
                    COALESCE(wo.adults, 0) + COALESCE(wo.minors, 0) AS guests,
                    {$this->drinksOnly('wo')} AS drinks_only,
                    {$total} AS total,
                    (
                        SELECT count(*) FROM order_entry_cancellations wc
                        JOIN order_entries we ON we.id = wc.order_entry_id
                        WHERE we.order_id = wo.id
                    ) AS cancelled_count,
                    (
                        SELECT COALESCE(sum({$amount}), 0::double precision)
                        FROM order_entries wa
                        WHERE wa.order_id = wo.id AND " . ReportSql::hasCancellations('wa') . "
                    ) AS cancelled_amount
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
                    COALESCE(sum(cancelled_count), 0) AS cancelled_count,
                    COALESCE(sum(cancelled_amount), 0::double precision) AS cancelled_amount
                FROM scoped
                GROUP BY waiter
            )
            SELECT totals.*, COALESCE(wu.full_name, '') AS name
            FROM totals
            LEFT JOIN users wu ON wu.id = totals.waiter
            ORDER BY totals.sales DESC, COALESCE(wu.full_name, '') ASC, totals.waiter ASC";

        return $this->connection->fetchAllAssociative($sql, $this->parameters($sql, $period, $menuId));
    }

    /**
     * The six figures of a `waiterTotals()` row -- and of the element-wise **sum** of every such row, which is
     * what makes the team's two ratios the pooled ones and not the mean of the waiters' own.
     *
     * That is the whole of spec 1.3's agreement requirement expressed as code rather than as care: there is one
     * expression for "sales per table", it is applied to one waiter's columns and to the team's, and the team's
     * columns are the sum of the waiters'. A second copy for the team is how the mean sneaks in.
     *
     * Each figure counts the population its own card counts -- every order of theirs for `sales`, the ones with
     * a table for `perTable`, the ones with a table that are not drinks-only for `perGuest` -- so a waiter who
     * served no table divides 0 by 0 and answers 0.00. An empty row (no orders at all in the
     * period) is every figure at zero, never a `null` where the screen draws a number.
     *
     * @param array<string, mixed> $row a `waiterTotals()` row, their sum, or `[]`
     * @return array{sales: float, tables: int, guests: int, perTable: float, perGuest: float,
     *     cancelledAmount: float}
     */
    private static function waiterFigures(array $row): array
    {
        $tables = (int) ($row['tables'] ?? 0);
        $guests = (int) ($row['guests'] ?? 0);

        return [
            'sales' => (float) ($row['sales'] ?? 0),
            'tables' => $tables,
            'guests' => $guests,
            'perTable' => $tables === 0 ? 0.0 : (float) $row['table_sales'] / $tables,
            'perGuest' => $guests === 0 ? 0.0 : (float) $row['guest_sales'] / $guests,
            'cancelledAmount' => (float) ($row['cancelled_amount'] ?? 0),
        ];
    }

    /**
     * The waiter's six cards: their figure, the team's, and which comparison the design draws between them.
     *
     * Both sides come from `waiterFigures()`, so a card cannot compare a waiter's rule with the team's.
     *
     * @param array{sales: float, tables: int, guests: int, perTable: float, perGuest: float,
     *     cancelledAmount: float} $own
     * @param array{sales: float, tables: int, guests: int, perTable: float, perGuest: float,
     *     cancelledAmount: float} $team
     * @return array<string, array{value: float|int, team: float|int, kind: string}>
     */
    private static function waiterKpis(array $own, array $team): array
    {
        $kpis = [];
        foreach (self::WAITER_FIGURES as $name => [$kind, $isMoney]) {
            $cast = $isMoney ? static fn($v): float => (float) $v : static fn($v): int => (int) $v;
            $kpis[$name] = [
                'value' => $cast($own[$name]),
                'team' => $cast($team[$name]),
                'kind' => $kind,
            ];
        }

        return $kpis;
    }

    /**
     * Service pace: how long a table of theirs lasts, how many items a guest of theirs orders, and how much of
     * what they sell is drink -- each beside the team's own, pooled over everybody with a waiter's name on their
     * orders.
     *
     * Three of the design's four. **"First order after seating" is cut** (spec 0.2): nothing in this database
     * records a seating time -- `Table` holds an id, a name, a position and a flag -- and an order is the first
     * thing that happens to a table, so the figure would be zero by construction.
     *
     *  - **Average table time** is `created_at` to `paid_at` in minutes, over their orders **with a table**, and
     *    it is a **sample**: 1,884 orders have no `paid_at` at all (1,881 of them with a table), so the figure
     *    covers only the tables it could be measured over and says how many that was. Spec 0's anti-goals forbid
     *    presenting a sample as a total, and `avg()` with `count(minutes)` cannot disagree about which rows they
     *    are -- both ignore exactly the nulls. Nothing clamps a negative duration: no order in the database is
     *    paid before it is created, and a till clock that produced one should show as the nonsense it is rather
     *    than as a tidy zero.
     *  - **Items per guest** is the sum of `order_entries.quantity` -- a line of three is three items, which is
     *    what the till keyed -- over the **covers** population, the same orders whose guests the denominator
     *    counts. Any other pairing divides the items of a table by the guests of a different set of tables.
     *  - **Drinks share of sales** is `MenuItem::getIsDrink()` lines over all their lines, so it is a share of
     *    the money the lines account for rather than of `sales`. The two agree to the second rounding
     *    `Order::getPrice()` applies to the sum of its lines -- the same relationship the categories panel has
     *    with the headline figure -- and a numerator and a denominator from two different expressions could not
     *    be relied on to stay inside 0 and 1, which is the one property a share has to have.
     *
     * One statement, and the name of the selected waiter comes out of it as a scalar subquery rather than a
     * second question: the whole team is in the CTE (that is what a pooled team figure needs) and `mine` picks
     * the row the cards are about. A waiter with no orders in the period is no rows at all, so every figure of
     * theirs is the empty case, which is zeroes.
     *
     * @return array<string, mixed> the measurements, plus `name`
     */
    private function pace(ReportPeriod $period, ?int $menuId, int $waiterId): array
    {
        $line = ReportSql::lineTotal('pe');
        $minutes = "CASE WHEN po.paid_at IS NULL THEN NULL ELSE
                    EXTRACT(EPOCH FROM (po.paid_at - po.created_at))::double precision / 60::double precision
                END";
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    po.user_id = CAST(:waiter AS int) AS mine,
                    po.table_id,
                    COALESCE(po.adults, 0) + COALESCE(po.minors, 0) AS guests,
                    {$this->drinksOnly('po')} AS drinks_only,
                    {$minutes} AS minutes,
                    pa.items,
                    pa.drink_sales,
                    pa.line_sales
                FROM orders po
                LEFT JOIN LATERAL (
                    SELECT
                        COALESCE(sum(pe.quantity), 0) AS items,
                        COALESCE(sum({$line}) FILTER (WHERE pm.is_drink), 0::double precision) AS drink_sales,
                        COALESCE(sum({$line}), 0::double precision) AS line_sales
                    FROM order_entries pe
                    JOIN menu_items pm ON pm.id = pe.menu_item_id
                    WHERE pe.order_id = po.id
                ) pa ON true
                WHERE po.user_id IS NOT NULL AND {$this->inWindow('po')} AND {$this->matchesMenu('po')}
            )
            SELECT
                COALESCE(avg(minutes) FILTER (WHERE mine AND " . self::TABLES . "), 0::double precision)
                    AS minutes,
                count(minutes) FILTER (WHERE mine AND " . self::TABLES . ") AS minutes_sample,
                COALESCE(avg(minutes) FILTER (WHERE " . self::TABLES . "), 0::double precision) AS team_minutes,
                count(minutes) FILTER (WHERE " . self::TABLES . ") AS team_minutes_sample,
                COALESCE(sum(items) FILTER (WHERE mine AND " . self::COVERS . "), 0) AS items,
                COALESCE(sum(guests) FILTER (WHERE mine AND " . self::COVERS . "), 0) AS item_guests,
                COALESCE(sum(items) FILTER (WHERE " . self::COVERS . "), 0) AS team_items,
                COALESCE(sum(guests) FILTER (WHERE " . self::COVERS . "), 0) AS team_item_guests,
                COALESCE(sum(drink_sales) FILTER (WHERE mine), 0::double precision) AS drink_sales,
                COALESCE(sum(line_sales) FILTER (WHERE mine), 0::double precision) AS line_sales,
                COALESCE(sum(drink_sales), 0::double precision) AS team_drink_sales,
                COALESCE(sum(line_sales), 0::double precision) AS team_line_sales,
                COALESCE((
                    SELECT pu.full_name FROM users pu WHERE pu.id = CAST(:waiter AS int)
                ), '') AS name
            FROM scoped";

        return $this->connection->fetchAssociative($sql, $this->parameters($sql, $period, $menuId, $waiterId)) ?: [];
    }

    /**
     * The three pace figures as the payload publishes them, from `pace()`'s measurements or from nothing at all.
     *
     * Only the table time carries a sample size, because only the table time is a sample: every order has
     * entries to count items from and lines to total, and 1,884 of them have no `paid_at`. The team's average
     * table time is as much a sample as the waiter's, so it says over how many tables it was taken too --
     * otherwise "40 min against a team average of 80" reads as a fact about the team rather than about three of
     * their tables.
     *
     * @param array<string, mixed> $row
     */
    private static function paceFigures(array $row): array
    {
        $ratio = static function (string $top, string $bottom) use ($row): float {
            $divisor = (float) ($row[$bottom] ?? 0);

            return $divisor == 0.0 ? 0.0 : (float) ($row[$top] ?? 0) / $divisor;
        };

        return [
            'tableMinutes' => [
                'value' => (float) ($row['minutes'] ?? 0),
                'team' => (float) ($row['team_minutes'] ?? 0),
                'sampleSize' => (int) ($row['minutes_sample'] ?? 0),
                'teamSampleSize' => (int) ($row['team_minutes_sample'] ?? 0),
            ],
            'itemsPerGuest' => [
                'value' => $ratio('items', 'item_guests'),
                'team' => $ratio('team_items', 'team_item_guests'),
            ],
            'drinksShare' => [
                'value' => $ratio('drink_sales', 'line_sales'),
                'team' => $ratio('team_drink_sales', 'team_line_sales'),
            ],
        ];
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
     * it, which is how `sum(waiters.cancelledCount)` came to read 1 against two rows of this list.
     *
     * @return array{
     *     rows: list<array{time: string, item: ?string, table: ?string, waiter: ?string, reason: string,
     *         amount: float}>,
     *     reasons: list<array{reason: string, count: int}>,
     *     otherCount: int
     * }
     */
    private function cancellations(ReportPeriod $period, ?int $menuId, ?int $waiterId = null): array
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
                  AND {$this->matchesWaiter('xo')}
            )
            SELECT * FROM scoped ORDER BY at DESC, id DESC";

        $timezone = $period->start->getTimezone();
        $rows = [];
        $groups = [];
        $cancelled = $this->connection->fetchAllAssociative(
            $sql,
            $this->parameters($sql, $period, $menuId, $waiterId)
        );
        foreach ($cancelled as $row) {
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
    private function hours(ReportPeriod $period, ?int $menuId, ?int $waiterId = null): array
    {
        $total = ReportSql::orderTotal('o');
        $sql = "WITH scoped AS MATERIALIZED (
                SELECT
                    EXTRACT(HOUR FROM o.created_at AT TIME ZONE CAST(:timezone AS text))::int AS hour,
                    o.table_id,
                    COALESCE(o.adults, 0) + COALESCE(o.minors, 0) AS guests,
                    {$this->drinksOnly('o')} AS drinks_only,
                    {$total} AS total
                FROM orders o
                WHERE {$this->inWindow('o')} AND {$this->matchesMenu('o')} AND {$this->matchesWaiter('o')}
            )
            SELECT
                hour,
                COALESCE(sum(total), 0::double precision) AS sales,
                count(*) FILTER (WHERE " . self::TABLES . ") AS tables,
                COALESCE(sum(guests) FILTER (WHERE " . self::COVERS . "), 0) AS guests
            FROM scoped
            GROUP BY hour";

        $sold = [];
        $bucketed = $this->connection->fetchAllAssociative(
            $sql,
            $this->parameters($sql, $period, $menuId, $waiterId)
        );
        foreach ($bucketed as $row) {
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
    private function parameters(string $sql, ReportPeriod $period, ?int $menuId, ?int $waiterId = null): array
    {
        $parameters = [
            'start' => $this->bound($period->start),
            'end' => $this->bound($period->end),
            'comparisonStart' => $this->bound($period->comparisonStart),
            'comparisonEnd' => $this->bound($period->comparisonEnd),
            'menu' => $menuId === null ? null : (string) $menuId,
            'waiter' => $waiterId === null ? null : (string) $waiterId,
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
    /**
     * Every order-selecting query here picks its rows through this and {@see inComparison()} (the one other, the open
     * tables panel, filters `status = 'OPEN'`, which a cancelled order no longer is), so the whole-order cancel
     * exclusion lives in exactly these two predicates: a cancelled order (`cancelled_at` set) is never in any window,
     * so its money is never a sale, a table, a cover, an hourly bucket, a waiter's total or a line sold.
     */
    private function inWindow(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "({$o}.cancelled_at IS NULL AND {$o}.created_at >= CAST(:start AS timestamptz)"
            . " AND {$o}.created_at < CAST(:end AS timestamptz))";
    }

    private function inComparison(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "({$o}.cancelled_at IS NULL AND {$o}.created_at >= CAST(:comparisonStart AS timestamptz)"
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

    /**
     * One waiter's orders, or everybody's when there is no waiter to narrow to -- the per-waiter view's filter
     * over the same passes the overview reads, which is what keeps the two views from being two query sets that
     * can drift (spec 1.3).
     *
     * On `orders.user_id`, which needs no `users` row: a waiter whose row has been deleted keeps their orders,
     * their panels and their own view (14,812 orders point at a row that is gone).
     */
    private function matchesWaiter(string $orderAlias): string
    {
        $o = ReportSql::alias($orderAlias);

        return "(CAST(:waiter AS int) IS NULL OR {$o}.user_id = CAST(:waiter AS int))";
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
