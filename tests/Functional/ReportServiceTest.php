<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\OrdersReportService;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use Application\Services\ReportSql;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryCancellation;
use Domain\Entities\OrderEntryExtra;
use Domain\Entities\Table;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/**
 * The overview aggregates: the four headline figures with their comparisons, and the shape of the day by hour.
 *
 * Every test here seeds its own orders inside the rolled-back transaction and asserts against literals worked
 * out by hand. That is not a style preference: this install holds 53 orders in 2026 and 1 cancellation in the
 * last 90 days, so a test that read "today" from the live data would pass because the period is empty and keep
 * passing with the WHERE clause deleted.
 *
 * The seeded orders are placed in a period of the test's own choosing -- `ReportPeriod::for()` takes "now" as an
 * argument, so a test can be a Tuesday in the middle of a reportable month and never depend on the clock.
 */
final class ReportServiceTest extends DatabaseTestCase
{
    /**
     * A Tuesday, 14:30, well inside the modern price format (spec 0.1.1) and far from a DST boundary. Every
     * period in this file is built against this instant, so the windows are literals the assertions can name.
     *
     *  - `today`      2026-02-17 05:00 -> 14:30, comparison Tuesday 2026-02-10 05:00 -> 14:30
     *  - `yesterday`  2026-02-16 05:00 -> 2026-02-17 02:00, comparison 2026-02-09 05:00 -> 2026-02-10 02:00
     *  - `week`       2026-02-16 05:00 (Monday) -> 2026-02-17 14:30, comparison a week earlier
     */
    private const NOW = '2026-02-17 14:30:00';

    /** Money either side of this is the same money: both implementations round every line to 10 cents. */
    private const EPSILON = 1e-9;

    private ?MenuSection $section = null;
    private ?MenuItem $food = null;
    private ?MenuItem $drink = null;
    private ?Table $table = null;

    // ---------------------------------------------------------------- the headline figures

    /**
     * Sales is every order in the window whatever its status -- an open table's running total is real money
     * owed, and the legacy page counts it (spec 1.3).
     */
    public function test_sales_sums_open_closed_and_paid_orders_alike(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'PAID', 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'status' => 'OPEN', 'lines' => [['unit' => 5.5]]]);
        $this->seed(['at' => '2026-02-17 13:30', 'status' => 'CLOSED', 'lines' => [['unit' => 2.2, 'quantity' => 2]]]);

        $kpis = $this->overview('today')['kpis'];

        // 10.00 + 5.50 + 4.40
        $this->assertEqualsWithDelta(19.9, $kpis['sales']['value'], self::EPSILON);
    }

    /**
     * Both windows are half open: an order at `start` is in the period, an order at `end` belongs to the next
     * one. Pinned on the comparison window too, which closes at the same clock time a week earlier -- an
     * inclusive edge there would quietly inflate the figure a delta is measured against.
     */
    public function test_the_windows_include_their_start_and_exclude_their_end(): void
    {
        $this->seed(['at' => '2026-02-17 05:00:00', 'lines' => [['unit' => 7.0]]]);
        $this->seed(['at' => '2026-02-17 14:30:00', 'lines' => [['unit' => 100.0]]]);
        $this->seed(['at' => '2026-02-17 04:59:59', 'lines' => [['unit' => 200.0]]]);
        $this->seed(['at' => '2026-02-10 05:00:00', 'lines' => [['unit' => 3.0]]]);
        $this->seed(['at' => '2026-02-10 14:30:00', 'lines' => [['unit' => 400.0]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(7.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(3.0, $kpis['sales']['comparison'], self::EPSILON);
    }

    /** Tables served counts orders with a table; take-away and the employee's own meal are sales without one. */
    public function test_tables_counts_only_orders_with_a_table(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'lines' => [['unit' => 40.0]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertSame(2, $kpis['tables']['value']);
        $this->assertEqualsWithDelta(70.0, $kpis['sales']['value'], self::EPSILON);
        // The average per table divides table sales by table orders, not all sales by them (spec 1.3).
        $this->assertEqualsWithDelta(30.0, $kpis['tableSales']['value'], self::EPSILON);
    }

    /**
     * Guests are the covers rule `OrdersReportService` already uses: table orders that are not drinks-only.
     * An order with no entries is drinks-only to `isDrinksOnly()`, whose loop has nothing to fall out of.
     */
    public function test_guests_counts_only_table_orders_that_are_not_drinks_only(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1,
            'lines' => [['unit' => 10.0], ['unit' => 3.0, 'drink' => true]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'minors' => 0,
            'lines' => [['unit' => 6.0, 'drink' => true]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 9, 'minors' => 9,
            'lines' => [['unit' => 8.0]]]);
        $this->seed(['at' => '2026-02-17 13:30', 'table' => true, 'adults' => 7, 'minors' => 7, 'lines' => []]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertSame(3, $kpis['guests']['value']);
        // Sales per guest divides the sales of those same orders by those guests: 13.00, not 27.00.
        $this->assertEqualsWithDelta(13.0, $kpis['guestSales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(27.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertSame(3, $kpis['tables']['value']);
    }

    /** Guests follow `orders.adults + orders.minors`, and the legacy service's covers are the same number. */
    public function test_the_guest_rule_is_the_one_the_legacy_report_uses(): void
    {
        $orders = [
            $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 3, 'minors' => 2,
                'lines' => [['unit' => 10.0], ['unit' => 3.0, 'drink' => true]]]),
            $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'minors' => 1,
                'lines' => [['unit' => 6.0, 'drink' => true]]]),
            $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 2, 'minors' => 0,
                'lines' => [['unit' => 8.0]]]),
        ];

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport($orders, new DateTimeImmutable(self::NOW));
        $kpis = $this->overview('today')['kpis'];

        $this->assertSame($legacy['coversAdults'] + $legacy['coversMinors'], $kpis['guests']['value']);
        $this->assertEqualsWithDelta($legacy['sales'], $kpis['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(
            $legacy['sales'] - $legacy['salesTakeAway'],
            $kpis['tableSales']['value'],
            self::EPSILON
        );
        $this->assertSame(5, $kpis['guests']['value'], 'the legacy service and this one agree on a number that is wrong');
    }

    // ---------------------------------------------------------------- the comparison

    /** The comparison window is measured, figure by figure, by the same rules as the period itself. */
    public function test_every_figure_carries_the_same_figure_from_the_comparison_window(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 0,
            'lines' => [['unit' => 10.0]]]);
        // Last Tuesday, inside the comparison window (05:00 -> 14:30).
        $this->seed(['at' => '2026-02-10 11:00', 'table' => true, 'adults' => 3, 'minors' => 1,
            'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-10 13:00', 'table' => false, 'lines' => [['unit' => 5.0]]]);
        // Last Tuesday but after 14:30: the comparison is cut at the same clock time (spec 1.1).
        $this->seed(['at' => '2026-02-10 20:00', 'table' => true, 'adults' => 8, 'minors' => 0,
            'lines' => [['unit' => 500.0]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(10.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(25.0, $kpis['sales']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(20.0, $kpis['tableSales']['comparison'], self::EPSILON);
        $this->assertSame(1, $kpis['tables']['comparison']);
        $this->assertSame(4, $kpis['guests']['comparison']);
        $this->assertEqualsWithDelta(20.0, $kpis['guestSales']['comparison'], self::EPSILON);
    }

    /**
     * A comparison window with no orders answers `null`, not `0.0`, so the screen can say "no comparison"
     * instead of rendering a delta against a zero that only means "we were shut".
     */
    public function test_a_comparison_window_with_no_orders_is_null_rather_than_zero(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.0]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(10.0, $kpis['sales']['value'], self::EPSILON);
        foreach ($kpis as $name => $figure) {
            $this->assertNull($figure['comparison'], sprintf('%s compared itself against an empty week', $name));
        }
    }

    /**
     * A comparison window that holds orders but none of this figure answers a measured zero. The distinction is
     * the whole point of the `null`: "nothing was cancelled last Tuesday" is not "there was no last Tuesday".
     */
    public function test_a_comparison_window_with_orders_but_no_tables_is_a_measured_zero(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-10 12:00', 'table' => false, 'lines' => [['unit' => 4.0]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(4.0, $kpis['sales']['comparison'], self::EPSILON);
        $this->assertSame(0, $kpis['tables']['comparison']);
        $this->assertSame(0, $kpis['guests']['comparison']);
        $this->assertEqualsWithDelta(0.0, $kpis['guestSales']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(0.0, $kpis['cancelled']['comparison'], self::EPSILON);
    }

    /** A custom range has no comparison window at all, and the answer says so rather than inventing one. */
    public function test_a_custom_range_has_no_comparison(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'lines' => [['unit' => 10.0]]]);

        $kpis = $this->overviewFor(ReportPeriod::for('custom', '2026-02-17', '2026-02-17', $this->now()))['kpis'];

        $this->assertEqualsWithDelta(10.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertNull($kpis['sales']['comparison']);
    }

    // ---------------------------------------------------------------- the hours

    /**
     * Buckets key on the **order's** `created_at`. 72% of `order_entries` have none at all (spec 0.1), so the
     * entry's time is not a choice -- and this test makes the wrong choice fail: the seeded entries carry a
     * timestamp three hours away from their order's.
     */
    public function test_hour_buckets_key_on_the_orders_created_at_and_not_the_entrys(): void
    {
        $order = $this->seed(['at' => '2026-02-17 13:10', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 12.0]]]);
        $this->setEntryTimestamps($order, '2026-02-17 10:10');
        // A table that drank and ate nothing, in the same hour: sales and a table, but no covers -- the
        // bucket's guests are the KPI's guests, counted by the same rule, or the hover line disagrees with
        // the card above it.
        $this->seed(['at' => '2026-02-17 13:40', 'table' => true, 'adults' => 6, 'minors' => 2,
            'lines' => [['unit' => 5.0, 'drink' => true]]]);
        // And a take-away in the same hour with covers keyed on it, which no bucket counts either.
        $this->seed(['at' => '2026-02-17 13:50', 'table' => false, 'adults' => 4, 'lines' => [['unit' => 3.0]]]);

        $hours = $this->hoursByHour($this->overview('today'));

        $this->assertEqualsWithDelta(20.0, $hours[13]['sales'], self::EPSILON);
        $this->assertEqualsWithDelta(0.0, $hours[10]['sales'], self::EPSILON);
        $this->assertSame(2, $hours[13]['tables']);
        $this->assertSame(2, $hours[13]['guests']);
    }

    /** An hour the period covers but nothing sold in is present with zero, not absent (the chart needs the gap). */
    public function test_every_hour_the_trading_day_covers_is_present_even_at_zero(): void
    {
        $this->seed(['at' => '2026-02-16 21:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 30.0]]]);

        $overview = $this->overview('yesterday');
        $hours = $overview['hours'];

        // A trading day is exactly 21 hours: 05:00 through 01:59, in that order.
        $this->assertSame(
            [5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 0, 1],
            array_column($hours, 'hour')
        );
        $byHour = $this->hoursByHour($overview);
        $this->assertEqualsWithDelta(30.0, $byHour[21]['sales'], self::EPSILON);
        foreach ([5, 12, 20, 22, 23, 0, 1] as $quiet) {
            $this->assertSame(0.0, $byHour[$quiet]['sales'], sprintf('hour %d should be a zero bar', $quiet));
            $this->assertSame(0, $byHour[$quiet]['tables']);
            $this->assertSame(0, $byHour[$quiet]['guests']);
        }
        foreach ($hours as $bucket) {
            $this->assertSame(1, $bucket['days'], 'one trading day contributes one day to every one of its hours');
        }
    }

    /** `today` stops at the clock: the hours after it have not happened and are not drawn as empty ones. */
    public function test_an_open_day_covers_only_the_hours_it_has_reached(): void
    {
        $this->seed(['at' => '2026-02-17 06:00', 'lines' => [['unit' => 1.0]]]);

        $hours = array_column($this->overview('today')['hours'], 'hour');

        $this->assertSame([5, 6, 7, 8, 9, 10, 11, 12, 13, 14], $hours);
    }

    /**
     * The one window with no width: `today` at exactly 05:00, before a second of the trading day has elapsed.
     * The hour it opened in is still an hour it covers, as a bar at zero -- an empty chart would read as a
     * broken screen rather than as a restaurant that has just unlocked the door.
     */
    public function test_a_day_that_has_only_just_opened_covers_the_hour_it_opened_in(): void
    {
        $this->seed(['at' => '2026-02-17 05:00:00', 'lines' => [['unit' => 10.0]]]);

        $overview = (new ReportService($this->em->getConnection()))->overview(
            ReportPeriod::for('today', null, null, new DateTimeImmutable('2026-02-17 05:00:00', new DateTimeZone('Europe/Athens'))),
            null
        );

        $this->assertSame([['hour' => 5, 'sales' => 0.0, 'tables' => 0, 'guests' => 0, 'days' => 1]], $overview['hours']);
        $this->assertEqualsWithDelta(0.0, $overview['kpis']['sales']['value'], self::EPSILON, 'a window of no width holds nothing');
    }

    /**
     * For `week` and `month` a bucket is a per-day average, and the average is the bucket's total over the days
     * the period covers that hour -- which is why `days` is published beside it rather than divided away.
     */
    public function test_a_week_bucket_carries_the_days_that_contributed_so_the_average_is_derivable(): void
    {
        // Monday and Tuesday, 20:00. Monday 20:00 is in the week; Tuesday 20:00 has not happened yet at 14:30.
        $this->seed(['at' => '2026-02-16 20:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 40.0]]]);
        $this->seed(['at' => '2026-02-16 13:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 3, 'lines' => [['unit' => 30.0]]]);

        $week = $this->hoursByHour($this->overview('week'));
        $day = $this->hoursByHour($this->overview('yesterday'));

        // 13:00 happened on both days of this week; 20:00 only on Monday.
        $this->assertSame(2, $week[13]['days']);
        $this->assertSame(1, $week[20]['days']);
        $this->assertEqualsWithDelta(40.0, $week[13]['sales'], self::EPSILON);
        $this->assertEqualsWithDelta(20.0, $week[13]['sales'] / $week[13]['days'], self::EPSILON, 'the per-day average');
        $this->assertSame(5, $week[13]['guests']);
        $this->assertSame(2, $week[13]['tables']);

        // The same hour on one trading day is a total over one day -- the same number, undivided.
        $this->assertSame(1, $day[13]['days']);
        $this->assertEqualsWithDelta(10.0, $day[13]['sales'], self::EPSILON);
    }

    /**
     * A month's divisor is counted day by day: every whole day between the first and the last covers all
     * twenty-four hours, the first covers 05:00 onwards and the last only what it has reached. At 14:30 on the
     * 17th that is seventeen days for the lunch hours and sixteen for the evening ones -- a single divisor for
     * the whole period would quietly shrink every evening bar.
     */
    public function test_a_month_counts_every_day_that_covers_an_hour(): void
    {
        $this->seed(['at' => '2026-02-03 13:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 34.0]]]);
        $this->seed(['at' => '2026-02-11 13:30', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 17.0]]]);

        $month = $this->hoursByHour($this->overview('month'));

        // 1 February 05:00 -> 17 February 14:30: seventeen days reach 13:00, sixteen reach 20:00, and sixteen
        // reach the small hours (every day but the first, whose own small hours are before the month opened).
        $this->assertSame(17, $month[13]['days']);
        $this->assertSame(17, $month[14]['days']);
        $this->assertSame(16, $month[15]['days']);
        $this->assertSame(16, $month[20]['days']);
        $this->assertSame(16, $month[3]['days']);
        $this->assertSame(16, $month[0]['days']);
        $this->assertSame(17, $month[5]['days']);
        $this->assertEqualsWithDelta(51.0, $month[13]['sales'], self::EPSILON);
        $this->assertEqualsWithDelta(3.0, $month[13]['sales'] / $month[13]['days'], self::EPSILON, 'the per-day average');
        $this->assertSame(2, $month[13]['tables']);
    }

    /** A week covers every hour, including the 02:00-05:00 dead zone a single trading day leaves out. */
    public function test_a_week_covers_the_dead_zone_a_trading_day_does_not(): void
    {
        $this->seed(['at' => '2026-02-17 03:30', 'lines' => [['unit' => 9.0]]]);

        $week = $this->hoursByHour($this->overview('week'));
        $hours = array_column($this->overview('week')['hours'], 'hour');

        $this->assertSame([5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 0, 1, 2, 3, 4], $hours);
        $this->assertEqualsWithDelta(9.0, $week[3]['sales'], self::EPSILON);
        $this->assertSame(1, $week[3]['days']);
        // And that order is not in yesterday's trading day, which ends at 02:00.
        $this->assertEqualsWithDelta(0.0, $this->overview('yesterday')['kpis']['sales']['value'], self::EPSILON);
    }

    /**
     * The hours must add up to the headline figure. Two numbers on one screen that disagree is spec 0's first
     * anti-goal, and publishing the totals rather than the averages is what makes this checkable at all.
     */
    public function test_the_hour_buckets_add_up_to_the_headline_figures(): void
    {
        $this->seed(['at' => '2026-02-16 12:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.05]]]);
        $this->seed(['at' => '2026-02-16 23:40', 'table' => true, 'adults' => 3, 'lines' => [['unit' => 7.7, 'quantity' => 3]]]);
        // A take-away keyed with covers on it: `orders.adults` is set whether or not there is a table, so the
        // hour grid's guests have to drop it exactly as the KPI does.
        $this->seed(['at' => '2026-02-17 03:00', 'table' => false, 'adults' => 8, 'minors' => 2, 'lines' => [['unit' => 4.0]]]);
        $this->seed(['at' => '2026-02-17 13:45', 'table' => true, 'adults' => 1, 'lines' => [['unit' => 2.5], ['unit' => 1.2, 'drink' => true]]]);
        // Every population the three figures count has to be represented here or the invariant is vacuous:
        // a table that only drank (sales and a table, no guests) and a take-away (sales, neither).
        $this->seed(['at' => '2026-02-16 19:20', 'table' => true, 'adults' => 4, 'minors' => 1, 'lines' => [['unit' => 6.5, 'drink' => true]]]);

        $overview = $this->overview('week');

        $this->assertEqualsWithDelta(
            $overview['kpis']['sales']['value'],
            array_sum(array_column($overview['hours'], 'sales')),
            self::EPSILON
        );
        $this->assertSame($overview['kpis']['tables']['value'], array_sum(array_column($overview['hours'], 'tables')));
        $this->assertSame($overview['kpis']['guests']['value'], array_sum(array_column($overview['hours'], 'guests')));
        $this->assertGreaterThan(0.0, $overview['kpis']['sales']['value'], 'the seeded week cannot total nothing');
    }

    // ---------------------------------------------------------------- cancellations

    /**
     * The cancelled figure is the legacy page's own formula, which is not `getPrice()`: the unit price without
     * the line discount, times the number of cancellation rows (spec 1.3). Pinned against the service that
     * prints it today, and against a literal, so it cannot pass by comparing the code under test with itself.
     */
    public function test_cancelled_follows_the_legacy_formula_and_not_the_line_total(): void
    {
        $order = $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'quantity' => 3, 'discount' => 4.0, 'cancellations' => 2],
            ['unit' => 20.0, 'weight' => 500, 'extras' => [1.5], 'cancellations' => 1],
            ['unit' => 8.0, 'quantity' => 1],
        ]]);

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport([$order], new DateTimeImmutable(self::NOW));
        $kpis = $this->overview('today')['kpis'];

        // 10.00 x 2 cancelled, no discount applied; (20.00 x 500/1000 + 1.50) x 1 = 11.50.
        $this->assertEqualsWithDelta(31.5, $kpis['cancelled']['value'], self::EPSILON);
        $this->assertEqualsWithDelta($legacy['cancellationsCost'], $kpis['cancelled']['value'], self::EPSILON);
        // And the sale itself is untouched: 3 x 10.00 - 4.00 + 1 x 11.50 + 8.00.
        $this->assertEqualsWithDelta(45.5, $kpis['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta($legacy['sales'], $kpis['sales']['value'], self::EPSILON);
    }

    /** A weight of 0 is no weight to `getPrice()` and a free line to the legacy cancellation formula. */
    public function test_cancelled_mirrors_the_legacy_formulas_strict_weight_guard(): void
    {
        $order = $this->seed(['at' => '2026-02-17 12:00', 'lines' => [
            ['unit' => 30.0, 'weight' => 0, 'cancellations' => 1],
        ]]);

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport([$order], new DateTimeImmutable(self::NOW));
        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(0.0, $kpis['cancelled']['value'], self::EPSILON);
        $this->assertEqualsWithDelta($legacy['cancellationsCost'], $kpis['cancelled']['value'], self::EPSILON);
        // The same weight is ignored by the line total, which is the disagreement the mirror preserves.
        $this->assertEqualsWithDelta(30.0, $kpis['sales']['value'], self::EPSILON);
    }

    /**
     * A cancellation belongs to the period of the **order**, not of the cancellation row, so it always lands
     * beside the sale it refers to however long after the fact it was keyed in.
     */
    public function test_a_cancellation_belongs_to_the_period_of_its_order(): void
    {
        // Sold today, cancelled tomorrow: counted today.
        $this->seed(['at' => '2026-02-17 12:00', 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1, 'cancelledAt' => '2026-02-18 12:00'],
        ]]);
        // Sold last week, cancelled today: not counted today.
        $this->seed(['at' => '2026-02-09 12:00', 'lines' => [
            ['unit' => 100.0, 'cancellations' => 1, 'cancelledAt' => '2026-02-17 12:00'],
        ]]);

        $this->assertEqualsWithDelta(10.0, $this->overview('today')['kpis']['cancelled']['value'], self::EPSILON);
    }

    // ---------------------------------------------------------------- the menu filter

    /**
     * The new filter keeps an order if **any** entry belongs to the menu (spec 0.2). The legacy page returns on
     * whichever entry comes first, which decides a mixed order by a coin toss; this test seeds exactly that
     * order, with the other menu's line first.
     */
    public function test_the_menu_filter_keeps_an_order_when_any_entry_belongs_to_the_menu(): void
    {
        $other = $this->otherMenuItem();

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 6.0, 'item' => $other],
            ['unit' => 4.0],
        ]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 5, 'lines' => [
            ['unit' => 50.0, 'item' => $other],
        ]]);

        $mine = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());
        $theirs = $this->overviewFor($this->period('today'), $other->getMenuSection()->getMenu()->getId());
        $all = $this->overview('today');

        // The mixed order is kept whole by either menu -- it is the order that is filtered, not the line.
        $this->assertEqualsWithDelta(10.0, $mine['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(1, $mine['kpis']['tables']['value']);
        $this->assertSame(2, $mine['kpis']['guests']['value']);
        $this->assertEqualsWithDelta(60.0, $theirs['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(2, $theirs['kpis']['tables']['value']);
        $this->assertEqualsWithDelta(60.0, $all['kpis']['sales']['value'], self::EPSILON);
    }

    /**
     * The filter applies to the comparison window and to the hour buckets too, or the deltas and the chart
     * lie about a period the cards are right about.
     *
     * The order that must not be counted is seeded **inside the period**, at 13:00 today. An other-menu order
     * placed only in the comparison window would leave the hours assertion unable to fail: the hours are
     * computed over the period alone, so it would be absent from them filter or no filter.
     */
    public function test_the_menu_filter_applies_to_the_comparison_and_the_hours(): void
    {
        $other = $this->otherMenuItem();
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 5,
            'lines' => [['unit' => 400.0, 'item' => $other]]]);
        $this->seed(['at' => '2026-02-10 12:00', 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-10 13:00', 'lines' => [['unit' => 300.0, 'item' => $other]]]);

        $overview = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());
        $hours = $this->hoursByHour($overview);

        $this->assertEqualsWithDelta(20.0, $overview['kpis']['sales']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, array_sum(array_column($overview['hours'], 'sales')), self::EPSILON);
        $this->assertEqualsWithDelta(0.0, $hours[13]['sales'], self::EPSILON, 'the other menu\'s hour');
        $this->assertSame(0, $hours[13]['tables']);
        $this->assertSame(0, $hours[13]['guests']);
        // And the buckets still add up to the headline figure under a filter.
        $this->assertSame($overview['kpis']['tables']['value'], array_sum(array_column($overview['hours'], 'tables')));
        $this->assertSame($overview['kpis']['guests']['value'], array_sum(array_column($overview['hours'], 'guests')));
    }

    /**
     * The cancelled card obeys the chip like every other card. Its figure is reached from the cancelled
     * entries rather than from the period's orders, which is a second place the filter has to be applied --
     * and a card that ignored the chip while the five beside it honoured it is the kind of disagreement
     * nobody can explain to the owner.
     */
    public function test_the_menu_filter_applies_to_the_cancelled_figure(): void
    {
        $other = $this->otherMenuItem();
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1],
        ]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 70.0, 'item' => $other, 'cancellations' => 2],
        ]]);
        // Last Tuesday, so the comparison is filtered too: one in each menu again.
        $this->seed(['at' => '2026-02-10 12:00', 'lines' => [['unit' => 5.0, 'cancellations' => 1]]]);
        $this->seed(['at' => '2026-02-10 12:30', 'lines' => [['unit' => 90.0, 'item' => $other, 'cancellations' => 1]]]);

        $mine = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());
        $theirs = $this->overviewFor($this->period('today'), $other->getMenuSection()->getMenu()->getId());
        $all = $this->overview('today');

        $this->assertEqualsWithDelta(10.0, $mine['kpis']['cancelled']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(5.0, $mine['kpis']['cancelled']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(140.0, $theirs['kpis']['cancelled']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(90.0, $theirs['kpis']['cancelled']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(150.0, $all['kpis']['cancelled']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(95.0, $all['kpis']['cancelled']['comparison'], self::EPSILON);
    }

    /** A menu filter that matches nothing in the comparison window leaves no comparison, not a zero. */
    public function test_a_menu_filter_that_empties_the_comparison_window_leaves_no_comparison(): void
    {
        $other = $this->otherMenuItem();
        $this->seed(['at' => '2026-02-17 12:00', 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-10 12:00', 'lines' => [['unit' => 20.0, 'item' => $other]]]);

        $overview = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());

        $this->assertEqualsWithDelta(10.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertNull($overview['kpis']['sales']['comparison']);
    }

    // ---------------------------------------------------------------- the format cutoff

    /**
     * Orders before 2024 are in a price format `getPrice()` cannot read (spec 0.1.1), so a period that ends
     * before the cutoff answers zeroes and empty lists -- and answers them without asking the database, because
     * there is no question to ask.
     */
    public function test_a_period_before_the_price_format_cutoff_answers_zeroes_without_querying(): void
    {
        $this->seed(['at' => '2023-08-15 12:00', 'table' => true, 'adults' => 4, 'lines' => [['unit' => 10.0]]]);

        $log = new QueryLog($this->em);
        $service = new ReportService($log->em()->getConnection());
        $period = ReportPeriod::for('custom', '2023-08-01', '2023-08-31', $this->now());
        $overview = $service->overview($period, null);

        $this->assertFalse($period->reportable, 'ReportPeriod should refuse a range that ends before the cutoff');
        $this->assertSame([], $overview['hours']);
        foreach ($overview['kpis'] as $name => $figure) {
            $this->assertSame(0, $figure['value'] <=> 0, sprintf('%s should be zero', $name));
            $this->assertNull($figure['comparison'], sprintf('%s should have nothing to compare with', $name));
        }
        $this->assertSame([], $log->sql, 'the unreportable era was queried anyway: ' . $log->dump());

        // The same seeded order, in a reportable custom range, proves the zeroes above are the gate and not
        // an empty database.
        $reportable = ReportPeriod::for('custom', '2024-08-01', '2024-08-31', $this->now());
        $this->assertTrue($reportable->reportable);
    }

    /** A range that straddles the cutoff is reported from the cutoff on, which is what `truncatedAt` says. */
    public function test_a_range_that_straddles_the_cutoff_reports_the_reportable_part(): void
    {
        $this->seed(['at' => '2023-12-20 12:00', 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2024-01-05 12:00', 'lines' => [['unit' => 7.0]]]);

        $period = ReportPeriod::for('custom', '2023-12-01', '2024-01-31', $this->now());
        $overview = $this->overviewFor($period);

        $this->assertNotNull($period->truncatedAt);
        $this->assertEqualsWithDelta(7.0, $overview['kpis']['sales']['value'], self::EPSILON);
    }

    // ---------------------------------------------------------------- cost

    /**
     * Three aggregating passes -- the figures, the hours and the cancellations -- however many orders the
     * period holds. `ReportSql::orderTotal()` nests a correlated subquery inside a correlated subquery, so a
     * figure computed per order, or an hour grid that evaluates it per column, is the failure mode spec 0 names
     * as an anti-goal ("a month view that takes ten seconds").
     */
    public function test_the_overview_costs_three_queries_whatever_the_period_holds(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1],
        ]]);

        $small = new QueryLog($this->em);
        $smallOverview = (new ReportService($small->em()->getConnection()))->overview($this->period('week'), null);

        for ($i = 0; $i < 40; $i++) {
            $this->seed(['at' => '2026-02-16 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00',
                'table' => true, 'adults' => 2, 'lines' => [['unit' => 3.5, 'quantity' => 2, 'cancellations' => 1]]]);
        }

        $large = new QueryLog($this->em);
        $largeOverview = (new ReportService($large->em()->getConnection()))->overview($this->period('week'), null);

        $this->assertEqualsWithDelta(10.0, $smallOverview['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(290.0, $largeOverview['kpis']['sales']['value'], self::EPSILON);
        // Counted over every statement, not `QueryLog::selects()`: these three read through a CTE, so they
        // begin with WITH and that helper's `SELECT` prefix test does not see them.
        $this->assertCount(3, $small->sql, $small->dump());
        $this->assertCount(3, $large->sql, $large->dump());
        $this->assertSame(
            [],
            array_values(array_filter($large->sql, static fn(string $sql): bool => !str_starts_with(ltrim($sql), 'WITH'))),
            'a report only reads: ' . $large->dump()
        );
    }

    /**
     * The aliases the statements are built around are checked by `ReportSql`'s own guard rather than by a
     * second, weaker copy of it: they are interpolated into SQL, and the collision case does not fail -- it
     * answers quietly wrong money. The cancellations pass aliases `orders` as `co`, so the parameter these
     * predicates take is exercised by every cancellation test above.
     */
    public function test_the_alias_guard_is_reportsqls_and_not_a_copy(): void
    {
        $this->assertSame('co', ReportSql::alias('co'));

        $accepted = [];
        foreach (['report_entry', 'REPORT_CANCELLATION', 'o; DROP TABLE orders', 'o.x', '', '1o'] as $alias) {
            try {
                ReportSql::alias($alias);
                $accepted[] = $alias;
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame([], $accepted, 'ReportService would interpolate these into SQL unchecked');

        // And the service's own predicates refuse one, rather than passing it through to the SQL. Reached by
        // reflection: no call site offers a bad alias today, so nothing else can show the guard is live.
        foreach (['inWindow', 'inComparison', 'drinksOnly', 'matchesMenu'] as $predicate) {
            $method = new \ReflectionMethod(ReportService::class, $predicate);
            $service = new ReportService($this->em->getConnection());
            $this->assertStringContainsString('co.', $method->invoke($service, 'co'));
            try {
                $method->invoke($service, 'report_entry');
                $this->fail(sprintf('%s() interpolated a reserved alias into SQL', $predicate));
            } catch (InvalidArgumentException) {
            }
        }
    }

    /**
     * The parameter filter binds whole placeholders, not prefixes.
     *
     * Tasks 4 to 6 add ids to these same statements, and the day one of them is called `:menuId` a
     * `str_contains(':menu')` test would bind `:menu` to a statement that does not carry it -- which DBAL
     * refuses, from a call site that looks unrelated. Reached through reflection because the failure mode
     * belongs to a future caller rather than to any statement this class sends today.
     */
    public function test_the_parameter_filter_matches_whole_placeholders_and_not_prefixes(): void
    {
        $parameters = new \ReflectionMethod(ReportService::class, 'parameters');
        $service = new ReportService($this->em->getConnection());
        $bind = fn(string $sql): array
            => array_keys($parameters->invoke($service, $sql, $this->period('today'), 7));

        $this->assertSame(['start', 'end'], $bind('WHERE x >= CAST(:start AS timestamptz) AND x < CAST(:end AS timestamptz)'));
        $this->assertSame(['menu'], $bind('WHERE m = CAST(:menu AS int)'));
        $this->assertSame(['comparisonStart'], $bind('WHERE x >= CAST(:comparisonStart AS timestamptz)'));
        $this->assertSame([], $bind('WHERE m = CAST(:menuId AS int) AND h = :startHour AND e = :ending'));
    }

    /** The service is wired, so the action of task 7 can ask the container for it. */
    public function test_the_container_builds_the_service(): void
    {
        $service = $this->container->get(ReportService::class);

        $this->assertInstanceOf(ReportService::class, $service);
        $this->assertSame([], $service->overview(
            ReportPeriod::for('custom', '2023-01-01', '2023-01-31', $this->now()),
            null
        )['hours']);
    }

    // ---------------------------------------------------------------- helpers

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('Europe/Athens'));
    }

    private function period(string $period): ReportPeriod
    {
        return ReportPeriod::for($period, null, null, $this->now());
    }

    /** @return array{kpis: array<string, array{value: float|int, comparison: float|int|null}>, hours: list<array<string, float|int>>} */
    private function overview(string $period, ?int $menuId = null): array
    {
        return $this->overviewFor($this->period($period), $menuId);
    }

    private function overviewFor(ReportPeriod $period, ?int $menuId = null): array
    {
        return (new ReportService($this->em->getConnection()))->overview($period, $menuId);
    }

    /** @return array<int, array<string, float|int>> the hour buckets keyed by their hour */
    private function hoursByHour(array $overview): array
    {
        $byHour = [];
        foreach ($overview['hours'] as $bucket) {
            $byHour[$bucket['hour']] = $bucket;
        }

        return $byHour;
    }

    /**
     * One seeded order, flushed inside the test's transaction.
     *
     * @param array{at: string, status?: string, table?: bool, adults?: int, minors?: int,
     *     lines: array<array{unit?: float, quantity?: int, weight?: ?int, discount?: float, extras?: float[],
     *     drink?: bool, item?: MenuItem, cancellations?: int, cancelledAt?: string}>} $spec
     */
    private function seed(array $spec): Order
    {
        $createdAt = new DateTimeImmutable($spec['at'], new DateTimeZone('Europe/Athens'));

        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($createdAt);
        $order->setPaidAt($createdAt);
        $order->setStatus($spec['status'] ?? 'PAID');
        $order->setAdults($spec['adults'] ?? 0);
        $order->setMinors($spec['minors'] ?? 0);
        $order->setNotes('');
        $order->setTable(($spec['table'] ?? false) ? $this->table() : null);
        $order->setWaiter(null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber(null);

        $entries = [];
        foreach ($spec['lines'] as $line) {
            $entry = new OrderEntry();
            $entry->setOrder($order);
            $entry->setMenuItem($line['item'] ?? (($line['drink'] ?? false) ? $this->drink() : $this->food()));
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

            $cancellations = [];
            for ($i = 0; $i < ($line['cancellations'] ?? 0); $i++) {
                $cancellation = new OrderEntryCancellation();
                $cancellation->setOrderEntry($entry);
                $cancellation->setCancellationReason('λαθος');
                $cancellation->setCreatedAt(new DateTimeImmutable(
                    $line['cancelledAt'] ?? $spec['at'],
                    new DateTimeZone('Europe/Athens')
                ));
                $cancellations[] = $cancellation;
            }
            $entry->setOrderEntryCancellations($cancellations);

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
            foreach ($entry->getOrderEntryCancellations() as $cancellation) {
                $this->em->persist($cancellation);
            }
        }
        $this->em->flush();

        return $order;
    }

    /**
     * `order_entries.created_at` is not mapped by Doctrine at all, so a test that wants an entry timestamped
     * away from its order has to write the column directly. 72% of the rows in production have none.
     */
    private function setEntryTimestamps(Order $order, string $at): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE order_entries SET created_at = CAST(:at AS timestamptz) WHERE order_id = :order',
            ['at' => (new DateTimeImmutable($at, new DateTimeZone('Europe/Athens')))->format('Y-m-d H:i:sP'),
                'order' => $order->getId()]
        );
    }

    private function food(): MenuItem
    {
        if ($this->food === null) {
            $this->food = MenuEntitiesTest::makeItem($this->em, $this->section(), 'Report food ' . $this->suffix());
            $this->em->flush();
        }

        return $this->food;
    }

    private function drink(): MenuItem
    {
        if ($this->drink === null) {
            $this->drink = MenuEntitiesTest::makeItem($this->em, $this->section(), 'Report drink ' . $this->suffix(), 3.0, 2);
            $this->drink->setIsDrink(true);
            $this->em->flush();
        }

        return $this->drink;
    }

    /** An item in a second menu, for the menu filter: a different menu, not merely a different section. */
    private function otherMenuItem(): MenuItem
    {
        $suffix = $this->suffix();
        $menu = MenuEntitiesTest::makeMenu($this->em, 'other ' . $suffix);
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Report other ' . $suffix);
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Report other item ' . $suffix);
        $this->em->flush();

        return $item;
    }

    private function section(): MenuSection
    {
        if ($this->section === null) {
            $suffix = $this->suffix();
            $menu = MenuEntitiesTest::makeMenu($this->em, $suffix);
            $this->section = MenuEntitiesTest::makeSection($this->em, $menu, 'Report section ' . $suffix);
            $this->em->flush();
        }

        return $this->section;
    }

    private function table(): Table
    {
        if ($this->table === null) {
            $table = new Table();
            $table->setName('R' . $this->suffix());
            $table->setPosition(1);
            $table->setIsActive(true);
            $this->em->persist($table);
            $this->em->flush();
            $this->table = $table;
        }

        return $this->table;
    }


    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }
}
