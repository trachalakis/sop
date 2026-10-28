<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\OrdersReportService;
use Application\Services\ReportSql;
use DateTimeImmutable;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryExtra;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\Support\DatabaseTestCase;

/**
 * The keystone of the Reports page: the SQL money expression against the PHP that computes the same money.
 *
 * There is no `price` column on `orders` -- every figure the owner reads is derived from
 * `OrderEntry::getPrice()`, which the legacy `/admin/report` runs in PHP over a hydrated trading day. The new
 * screen is asked for a month plus a comparison month, so it computes the same money in SQL
 * (`Application\Services\ReportSql`). If the two ever disagree, the two pages report different sales for the same
 * day and the owner cannot tell which to trust -- so the two implementations are pinned against each other here,
 * order by order, over a full month of real history.
 *
 * Two deliberate departures from the suite's usual rules, both from spec 1.2:
 *
 *  - The month tests read **real historical data** instead of seeding their own. That is the one exception
 *    in this sub-project, and it comes with `test_it_fails_rather_than_skips_when_the_busy_month_is_absent`:
 *    a money test that quietly skips on a database without the history is the skip nobody notices.
 *  - They hydrate 3,829 orders, which production code must never do. The rule that aggregates are SQL binds
 *    production; this test exists precisely to compare the SQL with the hydrated entity.
 *
 * Everything else here seeds its own orders inside the rolled-back transaction and asserts against literals
 * worked out by hand, so a shape test cannot pass by comparing the code under test with itself.
 */
final class ReportMoneyTest extends DatabaseTestCase
{
    /**
     * The heaviest month of the modern price format (spec 0.1): measured at 3,829 orders / 32,571 entries on
     * the live database on 2026-10-27. Calendar month, not a trading day -- the comparison is between two
     * implementations over one set of orders, so the window only has to be the same on both sides.
     */
    private const BUSY_MONTH_START = '2024-08-01 00:00:00';
    private const BUSY_MONTH_END = '2024-09-01 00:00:00';

    /**
     * Floors, not the measured counts: a month that has lost a row is still a fair test, a month that has lost
     * its history is not. 3,829 / 32,571 were measured; anything near zero means this database cannot answer
     * the question and the test says so instead of passing over an empty loop.
     */
    private const BUSY_MONTH_ORDERS_FLOOR = 3000;
    private const BUSY_MONTH_ENTRIES_FLOOR = 30000;

    /**
     * Both implementations end in `round($x, 1)`, so every value either side can produce is the nearest double
     * to a multiple of 10 cents: a genuine disagreement is at least 0.1. This epsilon absorbs nothing but the
     * double -> text -> PHP float round trip, eight orders of magnitude below the smallest difference that
     * could mean anything.
     */
    private const EPSILON = 1e-9;

    private ?MenuItem $menuItem = null;

    // ---------------------------------------------------------------- the real month

    /**
     * Spec 1.2: the money test is a characterisation test against real history and must fail loudly rather than
     * skip when that history is absent. The assertion lives in the helper the two comparisons below share; this
     * test exists so that a database without the month goes red here first, with the reason attached.
     */
    public function test_it_fails_rather_than_skips_when_the_busy_month_is_absent(): void
    {
        $this->assertTheBusyMonthIsPresent();
    }

    /** The guard itself, so the two comparisons below cannot loop over an empty month and call it agreement. */
    private function assertTheBusyMonthIsPresent(): void
    {
        [$orders, $entries] = $this->busyMonthCounts();

        $this->assertGreaterThanOrEqual(
            self::BUSY_MONTH_ORDERS_FLOOR,
            $orders,
            sprintf(
                'This database holds %d orders in %s, far short of the 3,829 measured on 2026-10-27. The money '
                . 'test characterises real history and cannot run without it: restore the modern-era orders '
                . '(spec 0.1) rather than letting the comparison loop over nothing.',
                $orders,
                substr(self::BUSY_MONTH_START, 0, 7)
            )
        );
        $this->assertGreaterThanOrEqual(
            self::BUSY_MONTH_ENTRIES_FLOOR,
            $entries,
            sprintf('This database holds %d order entries in %s, short of the 32,571 measured.', $entries, substr(self::BUSY_MONTH_START, 0, 7))
        );
    }

    /**
     * The one that matters: every line and every order of the busy month, SQL against the hydrated entity.
     *
     * Lines are compared as well as orders because `Order::getPrice()` rounds the sum: two wrong line totals
     * 10 cents apart in opposite directions would cancel out and leave the order total looking right.
     */
    public function test_the_sql_line_total_equals_the_entity_for_every_order_in_a_busy_month(): void
    {
        $this->assertTheBusyMonthIsPresent();

        $sqlLines = $this->sqlLineTotalsOfTheBusyMonth();
        $sqlOrders = $this->sqlOrderTotalsOfTheBusyMonth();
        $orders = $this->hydrateBusyMonth('SELECT o, e, x FROM ' . Order::class . ' o
            LEFT JOIN o.orderEntries e LEFT JOIN e.orderEntryExtras x
            WHERE o.createdAt >= :start AND o.createdAt < :end ORDER BY o.createdAt ASC');

        $this->assertCount(count($sqlOrders), $orders, 'the SQL and the DQL disagree about which orders are in the month');

        $orderMismatches = [];
        $lineMismatches = [];
        $linesCompared = 0;

        foreach ($orders as $order) {
            $id = $order->getId();
            $this->assertArrayHasKey($id, $sqlOrders, sprintf('order %d was hydrated but the SQL did not return it', $id));
            if (abs($sqlOrders[$id] - $order->getPrice()) > self::EPSILON) {
                $orderMismatches[] = sprintf('order %d: SQL %.17g, PHP %.17g', $id, $sqlOrders[$id], $order->getPrice());
            }

            foreach ($order->getOrderEntries() as $entry) {
                $entryId = $entry->getId();
                $this->assertArrayHasKey($entryId, $sqlLines, sprintf('entry %d was hydrated but the SQL did not return it', $entryId));
                $linesCompared++;
                if (abs($sqlLines[$entryId] - $entry->getPrice()) > self::EPSILON) {
                    $lineMismatches[] = sprintf(
                        'entry %d: SQL %.17g, PHP %.17g (unit %s, quantity %d, weight %s, discount %s, %d extras)',
                        $entryId,
                        $sqlLines[$entryId],
                        $entry->getPrice(),
                        var_export($entry->getMenuItemPrice(), true),
                        $entry->getQuantity(),
                        var_export($entry->getWeight(), true),
                        var_export($entry->getDiscount(), true),
                        count($entry->getOrderEntryExtras())
                    );
                }
            }
        }

        $this->assertSame(count($sqlLines), $linesCompared, 'the SQL and the DQL disagree about which entries are in the month');

        if ($lineMismatches !== [] || $orderMismatches !== []) {
            $this->fail(sprintf(
                "ReportSql disagrees with OrderEntry::getPrice() on %d of %d lines and with Order::getPrice() on "
                . "%d of %d orders.\nFirst ten lines:\n%s\nFirst ten orders:\n%s",
                count($lineMismatches),
                $linesCompared,
                count($orderMismatches),
                count($orders),
                implode("\n", array_slice($lineMismatches, 0, 10)) ?: '  (none)',
                implode("\n", array_slice($orderMismatches, 0, 10)) ?: '  (none)'
            ));
        }
    }

    /**
     * "The figures must agree with /admin/report" (spec 0), as a test rather than a claim: the SQL sum over the
     * busy month against `OrdersReportService::buildReport()`'s `sales`, which is what the legacy page prints.
     */
    public function test_the_sql_sales_total_equals_the_legacy_service(): void
    {
        $this->assertTheBusyMonthIsPresent();

        // The joins the service needs, fetched up front: it reads menu items, sections, extras and
        // cancellations per entry, and 32,571 lazy loads would make this test cost minutes.
        $orders = $this->hydrateBusyMonth('SELECT o, e, x, c, mi, ms FROM ' . Order::class . ' o
            LEFT JOIN o.orderEntries e LEFT JOIN e.orderEntryExtras x LEFT JOIN e.orderEntryCancellations c
            LEFT JOIN e.menuItem mi LEFT JOIN mi.menuSection ms
            WHERE o.createdAt >= :start AND o.createdAt < :end ORDER BY o.createdAt ASC');

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport($orders, new DateTimeImmutable(self::BUSY_MONTH_END));

        $sql = (float) $this->connection()->fetchOne(
            'SELECT sum(' . ReportSql::orderTotal('o') . ') FROM orders o WHERE o.created_at >= :start AND o.created_at < :end',
            $this->busyMonthBounds()
        );

        // Neither side rounds the total, and they accumulate 3,829 doubles in their own order, so the residue
        // is the one thing a tolerance has to allow for. 1e-6 is six orders of magnitude below a single cent:
        // one line total off by the smallest step either implementation can take (10 cents) fails this.
        $this->assertEqualsWithDelta($legacy['sales'], $sql, 1e-6, sprintf(
            'the SQL reports %.2f of sales for the busy month and the legacy service reports %.2f',
            $sql,
            $legacy['sales']
        ));
        // And to the cent, which is what the owner reads, they are the same number.
        $this->assertSame(round($legacy['sales'], 2), round($sql, 2));
        $this->assertGreaterThan(0.0, $sql, 'a month of real orders cannot total nothing');
    }

    // ---------------------------------------------------------------- the shapes

    /**
     * Every awkward shape, as [label => [unit, quantity, weight, discount, extras, expected]].
     *
     * The expectations are literals worked out by hand from the formula, not read off either implementation:
     * the test asserts that the SQL, the entity and the literal all agree, so it cannot pass by comparing the
     * code under test with itself.
     *
     * @return array<string, array{float, int, ?int, float, float[], float}>
     */
    public static function shapes(): array
    {
        return [
            'a plain line'                 => [1.50, 1, null, 0.0, [], 1.5],
            'a quantity above one'         => [1.50, 7, null, 0.0, [], 10.5],
            // 24.00 - 24.00 * (1000 - 650) / 1000
            'a weight under a kilo'        => [24.00, 1, 650, 0.0, [], 15.6],
            // 24.00 + 24.00 * (1400 - 1000) / 1000
            'a weight over a kilo'         => [24.00, 1, 1400, 0.0, [], 33.6],
            'a weight of exactly a kilo'   => [24.00, 2, 1000, 0.0, [], 48.0],
            'an extra that costs money'    => [2.00, 1, null, 0.0, [0.50], 2.5],
            // (2.00 + 0.50 + 1.20) * 3: the extras go on the unit price, before the quantity
            'several extras'               => [2.00, 3, null, 0.0, [0.50, 1.20], 11.1],
            'a negative extra'             => [9.50, 1, null, 0.0, [-3.50], 6.0],
            'a discount'                   => [10.50, 2, null, 1.50, [], 19.5],
            // A negative discount is a surcharge, and the live data has them: -4.00 * 2 - (-20.00)
            'a negative discount'          => [-4.00, 2, null, -20.0, [], 12.0],
            'a complimentary item'         => [0.0, 1, null, 0.0, [], 0.0],
            // 18.00 - 18.00 * 0.18 = 14.76, + 0.50 - 1.00 = 14.26, * 3 = 42.78, - 2.40 = 40.38
            'everything at once'           => [18.00, 3, 820, 2.40, [0.50, -1.00], 40.4],
            // Spec 1.2 asks for a raw total landing exactly on a half case. 1.05 is a hair above the tie as a
            // double and 8.45 a hair below it, and PHP rounds both away from zero -- so a "round the exact
            // binary value" technique would get 8.45 wrong.
            'a half case above the tie'    => [1.05, 1, null, 0.0, [], 1.1],
            'a half case below the tie'    => [8.45, 1, null, 0.0, [], 8.5],
            // The Global Constraint, and the reason the weight branches are copied literally rather than
            // simplified to price * weight / 1000: written the obvious way this line totals 0.10.
            'the weight where the branches diverge' => [50.00, 1, 1, 0.0, [], 0.0],
            // The same artefact at a quantity: 3 * 0.049999999999997 rounds to 10 cents, so the expectation
            // is 0.1 and not 0.0. Pinning it stops a "fix" that trims the artefact at the unit price.
            'the same, at a quantity'      => [50.00, 3, 1, 0.0, [], 0.1],
            // Entry 165165 of the live data: 42.00 at 325 g is 13.65 in decimal but 13.649999999999999 as a
            // double, and PHP rounds it down. Postgres' own float -> numeric cast rounds it up, which is why
            // ReportSql goes through the float's text.
            'a weighed line just under a tie'  => [42.00, 1, 325, 0.0, [], 13.6],
            // Entry 165105: 70.00 at 365 g, 25.549999999999997 as a double.
            'another weighed line under a tie' => [70.00, 1, 365, 0.0, [], 25.5],
            // Entry 169182: getPrice() guards the weight with `!= null`, which is false for 0 as well as for
            // null, so a weight of 0 is no weight at all and not a line worth nothing.
            'a weight of zero'             => [95.00, 1, 0, 0.0, [], 95.0],
            // Entries 34415 and 36324 shape: no items and a discount is negative money, and the screen must
            // not silently drop it.
            'a quantity of zero with a discount' => [0.0, 0, null, 50.0, [], -50.0],
            // Three extras, where PHP folds them one at a time into the unit price and the SQL adds their sum.
            'three extras'                 => [0.70, 1, null, 0.0, [0.10, 0.20, 0.30], 1.3],
        ];
    }

    /**
     * @param float[] $extras
     */
    #[DataProvider('shapes')]
    public function test_the_sql_line_total_matches_the_entity_and_the_expected_total(float $unit, int $quantity, ?int $weight, float $discount, array $extras, float $expected): void
    {
        [$order, $entries] = $this->seedOrder([compact('unit', 'quantity', 'weight', 'discount', 'extras')]);

        $this->assertSame($expected, $entries[0]->getPrice(), 'OrderEntry::getPrice() no longer computes what this shape is pinned to');
        $this->assertSame($expected, $this->sqlLineTotal($entries[0]->getId()), 'ReportSql::lineTotal() disagrees with the expected total');
        $this->assertSame($expected, $this->sqlOrderTotal($order->getId()), 'ReportSql::orderTotal() disagrees over a single-line order');
    }

    /**
     * `order_entries.discount` is nullable, and a NULL subtracted from the line makes the whole line NULL, which
     * `sum()` then drops without a word. None of the 368,942 rows is NULL today; this is the one that would be.
     * The entity maps the column as a non-nullable `float`, so such a row would be a TypeError for PHP and there
     * is nothing of `getPrice()`'s to compare with -- the SQL prices it as an undiscounted line rather than
     * lose the line.
     *
     * The seeded discount is 3.00, so the line is 22.00 until the column is NULLed and 25.00 after: the test
     * cannot pass by a discount that was never there. The UPDATE writes a value into a column that is already
     * nullable, inside this test's own rolled-back transaction.
     */
    public function test_a_null_discount_is_no_discount_and_the_line_is_not_dropped(): void
    {
        [$order, $entries] = $this->seedOrder([['unit' => 12.5, 'quantity' => 2, 'discount' => 3.0]]);
        $id = $entries[0]->getId();

        $this->assertSame(22.0, $this->sqlLineTotal($id), 'the fixture: 25.00 less a discount of 3.00');

        $this->connection()->executeStatement('UPDATE order_entries SET discount = NULL WHERE id = :id', ['id' => $id]);

        $this->assertSame(25.0, $this->sqlLineTotal($id), 'a NULL discount must price as a discount of 0');
        $this->assertSame(25.0, $this->sqlOrderTotal($order->getId()), 'and the order must not lose the line');
    }

    /**
     * The Global Constraint, pinned from both ends: the literal branches give 0.00 at a weight of 1 g, and the
     * simplification that looks equivalent gives 0.10 on this very database.
     *
     * Without the second half this test could pass against a simplified expression on a machine where the two
     * forms happened to agree. The 10 cents is not theoretical: `migrations/lib/old_price_format.php` measured
     * the two forms differing for 2.8 million unit prices across the 372 weights in the historical data.
     */
    public function test_the_weight_branches_are_not_simplified(): void
    {
        [, $entries] = $this->seedOrder([['unit' => 50.00, 'quantity' => 1, 'weight' => 1]]);
        $id = $entries[0]->getId();

        $this->assertSame(0.0, $entries[0]->getPrice());
        $this->assertSame(0.0, $this->sqlLineTotal($id), 'ReportSql simplified the weight branches: 50.00 at 1 g must total 0.00');

        // The expression ReportSql must not contain, run against the same row.
        $simplified = 'round(((e.quantity::double precision * ((e.menu_item_price * e.weight::double precision / 1000::double precision)'
            . ' + 0::double precision)) - e.discount)::text::numeric, 1)::double precision';
        $this->assertSame(
            0.1,
            (float) $this->connection()->fetchOne("SELECT {$simplified} FROM order_entries e WHERE e.id = :id", ['id' => $id]),
            'the simplified weight expression no longer differs here, so this test can no longer prove anything'
        );
    }

    /**
     * The rounding technique, pinned against the two that fail.
     *
     * PHP 8.4's `round($x, 1)` rounds the shortest decimal that identifies the double, half away from zero.
     * Postgres' `float8 -> numeric` cast goes through 15 significant digits first, which invents a tie that is
     * not there; scaling by 10 in floating point loses one in the other direction. Both are tested here, so a
     * later "simplification" of ReportSql's rounding goes red with the reason attached.
     */
    public function test_the_rounding_is_neither_a_numeric_cast_nor_a_float_scaling(): void
    {
        // Entry 165165: 42.00 at 325 g is 13.649999999999999 as a double. Both rivals round it up.
        [, $bothWrong] = $this->seedOrder([['unit' => 42.00, 'quantity' => 1, 'weight' => 325]]);
        // Entry 165105: 70.00 at 365 g is 25.549999999999997, which only the numeric cast rounds up.
        [, $castWrong] = $this->seedOrder([['unit' => 70.00, 'quantity' => 1, 'weight' => 365]]);

        $raw = '((e.quantity::double precision * (e.menu_item_price - (e.menu_item_price * ((1000 - e.weight)::double precision'
            . ' / 1000::double precision)))) - e.discount)';
        $rivals = sprintf(
            'SELECT round((%1$s)::numeric, 1)::double precision AS numeric_cast,'
            . ' (sign(%1$s) * floor(abs(%1$s) * 10::double precision + 0.5::double precision) / 10::double precision) AS float_scaling'
            . ' FROM order_entries e WHERE e.id = :id',
            $raw
        );

        $this->assertSame(13.6, $bothWrong[0]->getPrice());
        $this->assertSame(13.6, $this->sqlLineTotal($bothWrong[0]->getId()));
        $row = $this->connection()->fetchAssociative($rivals, ['id' => $bothWrong[0]->getId()]);
        $this->assertSame(13.7, (float) $row['numeric_cast'], 'the float -> numeric cast no longer rounds this line up, so this test can no longer prove anything');
        $this->assertSame(13.7, (float) $row['float_scaling'], 'scaling by 10 no longer rounds this line up, so this test can no longer prove anything');

        $this->assertSame(25.5, $castWrong[0]->getPrice());
        $this->assertSame(25.5, $this->sqlLineTotal($castWrong[0]->getId()));
        $row = $this->connection()->fetchAssociative($rivals, ['id' => $castWrong[0]->getId()]);
        $this->assertSame(25.6, (float) $row['numeric_cast'], 'the float -> numeric cast no longer rounds this line up, so this test can no longer prove anything');
        $this->assertSame(25.5, (float) $row['float_scaling']);
    }

    /**
     * The session has to print doubles at full precision, because that text is what ReportSql rounds.
     *
     * Postgres has printed the shortest round-tripping decimal since 12, at the default
     * `extra_float_digits = 1`. Turn it down to 0 and a double a hair below a tie prints as the tie itself:
     * 0.049999999999999996 becomes '0.05' and ReportSql starts rounding it to 10 cents while PHP rounds it to
     * nothing. That is a session setting, so it is worth one test rather than a comment.
     */
    public function test_the_session_prints_doubles_at_full_precision(): void
    {
        $this->assertSame(
            '0.049999999999999996',
            $this->connection()->fetchOne("SELECT (0.049999999999999996::double precision)::text"),
            'this session prints doubles to fewer digits than round-trip (extra_float_digits), which breaks ReportSql near a tie'
        );
        $this->assertSame(0.0, round(0.049999999999999996, 1), 'PHP no longer rounds this double to nothing');
    }

    /**
     * The expression is only right on PHP 8.4 and later, so the interpreter is pinned here as well as in
     * `composer.json`.
     *
     * Up to 8.3 `round()` pre-rounded to about 15 significant digits before rounding to the requested places;
     * 8.4 took that out and rounds the shortest decimal that identifies the double. The whole difference lands
     * on money: `round(13.649999999999999, 1)` is 13.7 on 8.2 and 8.3 and 13.6 on 8.4 and 8.5 (measured in this
     * container, which carries all four). So on an 8.3 host `OrderEntry::getPrice()` itself computes different
     * money, the faithful mirror would be the `round(x::numeric, 1)` cast this file rejects, and the two
     * implementations would disagree on 44 lines a month without a word from anything.
     *
     * `composer.json`'s `"php": "^8.4"` stops a deploy; this stops a green suite on the wrong interpreter. The
     * version assertion names the hazard and the two value assertions catch it even on a build that lies about
     * its version.
     */
    public function test_the_interpreter_rounds_the_way_this_expression_assumes(): void
    {
        $this->assertGreaterThanOrEqual(
            80400,
            PHP_VERSION_ID,
            sprintf(
                'ReportSql mirrors PHP 8.4\'s round(), and this is PHP %s. Up to 8.3 round() pre-rounds to 15 '
                . 'significant digits, so getPrice() and ReportSql would disagree on every line whose raw total '
                . 'sits a hair under a 10-cent tie. Run on 8.4 or later (composer.json requires ^8.4).',
                PHP_VERSION
            )
        );
        $this->assertSame(13.6, round(13.649999999999999, 1), 'this interpreter rounds like PHP 8.3 (13.7), which ReportSql does not mirror');
        $this->assertSame(25.5, round(25.549999999999997, 1), 'this interpreter rounds like PHP 8.3 (25.6), which ReportSql does not mirror');
    }

    // ---------------------------------------------------------------- orderTotal

    /**
     * `Order::getPrice()` rounds every line before summing, and rounds again at the end. Three lines of 1.05
     * are 1.1 each and 3.3 together; rounding the raw sum once instead would give 3.2.
     */
    public function test_the_order_total_rounds_every_line_before_summing_them(): void
    {
        $line = ['unit' => 1.05, 'quantity' => 1];
        [$order, $entries] = $this->seedOrder([$line, $line, $line]);

        $this->assertSame(3.3, $order->getPrice());
        $this->assertSame(3.3, $this->sqlOrderTotal($order->getId()));
        $this->assertSame([1.1, 1.1, 1.1], array_map(fn(OrderEntry $e) => $this->sqlLineTotal($e->getId()), $entries));
    }

    /** An order with no entries is 0.00 and not NULL, which is what the sum of no rows would be. */
    public function test_an_order_with_no_entries_totals_nothing(): void
    {
        [$order] = $this->seedOrder([]);

        $this->assertSame(0.0, $order->getPrice());
        $this->assertSame(0.0, $this->sqlOrderTotal($order->getId()));
    }

    /**
     * The aliases are interpolated into SQL, so they are checked rather than trusted -- including against the
     * two names ReportSql uses for its own subqueries, which are the dangerous ones: they do not fail, they
     * correlate the subquery to itself and answer with money that is quietly wrong.
     */
    public function test_it_refuses_an_alias_that_is_not_a_plain_identifier(): void
    {
        $accepted = [];
        $aliases = ['e; DROP TABLE orders', 'e.x', '1e', '', 'e"', 'o)', 'order_entries e',
            'report_entry', 'report_extra', 'REPORT_ENTRY', 'Report_Extra'];
        foreach ($aliases as $alias) {
            foreach ([ReportSql::lineTotal(...), ReportSql::orderTotal(...)] as $method) {
                try {
                    $method($alias);
                    $accepted[] = $alias;
                } catch (InvalidArgumentException) {
                }
            }
        }

        $this->assertSame([], $accepted, 'ReportSql interpolated these aliases into SQL without checking them');
        // And a legitimate alias still lands where the caller put it.
        $this->assertStringContainsString('report_o1.id', ReportSql::orderTotal('report_o1'));
        $this->assertStringContainsString('entry_42.menu_item_price', ReportSql::lineTotal('entry_42'));
    }

    // ---------------------------------------------------------------- helpers

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->em->getConnection();
    }

    /** @return array{start: string, end: string} the month's bounds with their offset, so the session timezone cannot shift them */
    private function busyMonthBounds(): array
    {
        return [
            'start' => (new DateTimeImmutable(self::BUSY_MONTH_START))->format('Y-m-d H:i:sP'),
            'end' => (new DateTimeImmutable(self::BUSY_MONTH_END))->format('Y-m-d H:i:sP'),
        ];
    }

    /** @return array{int, int} orders and entries in the busy month */
    private function busyMonthCounts(): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT (SELECT count(*) FROM orders o WHERE o.created_at >= :start AND o.created_at < :end) AS orders,
                    (SELECT count(*) FROM order_entries e JOIN orders o ON o.id = e.order_id
                      WHERE o.created_at >= :start AND o.created_at < :end) AS entries',
            $this->busyMonthBounds()
        );

        return [(int) $row['orders'], (int) $row['entries']];
    }

    /** @return array<int, float> keyed by entry id */
    private function sqlLineTotalsOfTheBusyMonth(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT e.id, ' . ReportSql::lineTotal('e') . ' AS total FROM order_entries e
              JOIN orders o ON o.id = e.order_id
              WHERE o.created_at >= :start AND o.created_at < :end',
            $this->busyMonthBounds()
        );

        return $this->totalsByIdThatAreNotNull($rows, 'entry');
    }

    /** @return array<int, float> keyed by order id */
    private function sqlOrderTotalsOfTheBusyMonth(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT o.id, ' . ReportSql::orderTotal('o') . ' AS total FROM orders o
              WHERE o.created_at >= :start AND o.created_at < :end',
            $this->busyMonthBounds()
        );

        return $this->totalsByIdThatAreNotNull($rows, 'order');
    }

    /**
     * Keyed by id and cast only after the NULLs have been ruled out.
     *
     * `(float) null` is 0.0, so casting first would turn an expression that returns NULL -- a missing COALESCE,
     * a NULL column reached through an outer join -- into a plausible zero, and every comparison against an
     * order or a line that really is worth nothing would pass. The masking is what let a missing COALESCE
     * survive the whole suite once.
     *
     * @param array<array{id: int|string, total: string|float|null}> $rows
     * @return array<int, float>
     */
    private function totalsByIdThatAreNotNull(array $rows, string $what): array
    {
        $nulls = array_column(array_values(array_filter($rows, fn(array $row) => $row['total'] === null)), 'id');
        $this->assertSame([], $nulls, sprintf('ReportSql returned NULL rather than a total for these %s ids', $what));

        return array_map('floatval', array_column($rows, 'total', 'id'));
    }

    /** @return Order[] */
    private function hydrateBusyMonth(string $dql): array
    {
        return $this->em->createQuery($dql)
            ->setParameter('start', new DateTimeImmutable(self::BUSY_MONTH_START))
            ->setParameter('end', new DateTimeImmutable(self::BUSY_MONTH_END))
            ->getResult();
    }

    /** Not cast before the NULL is ruled out -- see totalsByIdThatAreNotNull(): `(float) null` is a plausible 0.0. */
    private function sqlLineTotal(int $entryId): float
    {
        $total = $this->connection()->fetchOne(
            'SELECT ' . ReportSql::lineTotal('e') . ' FROM order_entries e WHERE e.id = :id',
            ['id' => $entryId]
        );
        $this->assertNotNull($total, sprintf('ReportSql::lineTotal() returned NULL for entry %d', $entryId));

        return (float) $total;
    }

    private function sqlOrderTotal(int $orderId): float
    {
        $total = $this->connection()->fetchOne(
            'SELECT ' . ReportSql::orderTotal('o') . ' FROM orders o WHERE o.id = :id',
            ['id' => $orderId]
        );
        $this->assertNotNull($total, sprintf('ReportSql::orderTotal() returned NULL for order %d', $orderId));

        return (float) $total;
    }

    /**
     * One seeded order, flushed inside the test's transaction.
     *
     * @param array<array{unit?: float, quantity?: int, weight?: ?int, discount?: float, extras?: float[]}> $lines
     * @return array{Order, list<OrderEntry>}
     */
    private function seedOrder(array $lines): array
    {
        $createdAt = new DateTimeImmutable('2025-06-15 20:00:00');

        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($createdAt);
        $order->setPaidAt($createdAt);
        $order->setStatus('PAID');
        $order->setAdults(2);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable(null);
        $order->setWaiter(null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber(null);

        $entries = [];
        foreach ($lines as $line) {
            $entry = new OrderEntry();
            $entry->setOrder($order);
            $entry->setMenuItem($this->menuItem());
            $entry->setMenuItemPrice($line['unit'] ?? 1.0);
            $entry->setQuantity($line['quantity'] ?? 1);
            $entry->setWeight($line['weight'] ?? null);
            $entry->setDiscount($line['discount'] ?? 0.0);
            $entry->setDiscountReason(null);
            $entry->setNotes('');
            $entry->setFamily(1);
            $entry->setTiming(1);
            $entry->setIsPaid(true);
            $entry->setOrderEntryGroup(null);

            $extras = [];
            foreach ($line['extras'] ?? [] as $i => $price) {
                $extra = new OrderEntryExtra();
                $extra->setName('Extra ' . $i);
                $extra->setPrice($price);
                $extra->setOrderEntry($entry);
                $extras[] = $extra;
            }
            $entry->setOrderEntryExtras($extras);

            $entries[] = $entry;
        }

        $order->setOrderEntries($entries);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        foreach ($entries as $entry) {
            $this->em->persist($entry);
            foreach ($entry->getOrderEntryExtras() as $extra) {
                $this->em->persist($extra);
            }
        }
        $this->em->flush();

        return [$order, $entries];
    }

    /** A menu item of this test's own, because `order_entries.menu_item_id` is NOT NULL. */
    private function menuItem(): MenuItem
    {
        if ($this->menuItem === null) {
            $suffix = bin2hex(random_bytes(3));
            $menu = MenuEntitiesTest::makeMenu($this->em, $suffix);
            $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Report money ' . $suffix);
            $this->menuItem = MenuEntitiesTest::makeItem($this->em, $section, 'Report money item ' . $suffix);
            $this->em->flush();
        }

        return $this->menuItem;
    }
}
