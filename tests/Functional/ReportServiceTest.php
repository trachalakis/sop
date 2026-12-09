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
use Domain\Entities\User;
use Domain\Repositories\OrdersRepository;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/**
 * The overview aggregates: the headline figures with their comparisons, the shape of the day by hour, what sold,
 * who sold it and what was cancelled.
 *
 * Every test here seeds its own orders inside the rolled-back transaction and asserts against literals worked
 * out by hand. That is not a style preference: this install holds 53 orders in 2026 and 1 cancellation in the
 * last 90 days, so a test that read "today" from the live data would pass because the period is empty and keep
 * passing with the WHERE clause deleted.
 *
 * The seeded orders are placed in a period of the test's own choosing -- `ReportPeriod::for()` takes "now" as an
 * argument, so a test can be a Tuesday in the middle of an ordinary month and never depend on the clock.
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
     * The comparison half carries its own copy of every population predicate, and the test above cannot tell any
     * of them apart: every row in its comparison window is a table that ate, so `TABLES` and `COVERS` select the
     * same orders there. This is the window half's drinks-only table (see the guests test), in the comparison
     * window: its money is table money and not covers money, and its two guests are nobody's covers.
     *
     * The ratio this protects is `guestSales.comparison / guests.comparison`, the sales-per-guest delta the screen
     * prints. With the table in one half and out of the other, last week's figure reads high and nobody sees it.
     */
    public function test_a_drinks_only_table_in_the_comparison_window_is_a_table_and_not_covers(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 0,
            'lines' => [['unit' => 10.0]]]);
        // Last Tuesday, inside the comparison window: a table that ate (4 covers, 20.00)...
        $this->seed(['at' => '2026-02-10 11:00', 'table' => true, 'adults' => 3, 'minors' => 1,
            'lines' => [['unit' => 20.0]]]);
        // ...and a table that only drank (2 guests, 6.00): in the tables and their sales, in no covers.
        $this->seed(['at' => '2026-02-10 12:00', 'table' => true, 'adults' => 2, 'minors' => 0,
            'lines' => [['unit' => 6.0, 'drink' => true]]]);

        $kpis = $this->overview('today')['kpis'];

        $this->assertEqualsWithDelta(26.0, $kpis['sales']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(26.0, $kpis['tableSales']['comparison'], self::EPSILON);
        $this->assertSame(2, $kpis['tables']['comparison']);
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
        $this->assertEqualsWithDelta(0.0, $kpis['cancelledAmount']['comparison'], self::EPSILON);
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

        // The key is `cancelledAmount` because it is money. The **count** of the same rows is
        // `cancelledCount`, in the waiter panel -- one name never means both, or a card renders a count of
        // rows with a euro sign in front of it.
        $this->assertSame(
            ['sales', 'tableSales', 'tables', 'guestSales', 'guests', 'cancelledAmount'],
            array_keys($kpis)
        );
        // 10.00 x 2 cancelled, no discount applied; (20.00 x 500/1000 + 1.50) x 1 = 11.50.
        $this->assertEqualsWithDelta(31.5, $kpis['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta($legacy['cancellationsCost'], $kpis['cancelledAmount']['value'], self::EPSILON);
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

        $this->assertEqualsWithDelta(0.0, $kpis['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta($legacy['cancellationsCost'], $kpis['cancelledAmount']['value'], self::EPSILON);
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

        $this->assertEqualsWithDelta(10.0, $this->overview('today')['kpis']['cancelledAmount']['value'], self::EPSILON);
    }

    // ---------------------------------------------------------------- what sold: the categories

    /**
     * The categories are `menu_sections` by the money of **their own lines**, not of the orders that carry them:
     * the first order below spans two sections, so an aggregate that attributed an order's total to one section
     * would put 24.00 in whichever one it picked.
     *
     * The share is of the categories' own total, so the bars add up to 100% -- the same reasoning as the
     * per-waiter share being of waiter-attributed sales (spec 1.3), and what the design's own `pct` divides by.
     */
    public function test_categories_are_the_sections_own_lines_by_sales_with_their_share(): void
    {
        $grill = $this->sectionItem('Grill');
        $wine = $this->sectionItem('Wine');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'quantity' => 2, 'item' => $grill],
            ['unit' => 4.0, 'item' => $wine],
        ]]);
        $this->seed(['at' => '2026-02-17 13:00', 'lines' => [
            ['unit' => 6.0, 'item' => $grill],
            ['unit' => 2.0],
        ]]);

        $overview = $this->overview('today');
        $categories = $overview['categories'];

        // Grill 20.00 + 6.00, Wine 4.00, the default section 2.00 -- 32.00 in all, descending.
        $this->assertSame(
            [$this->sectionName($grill), $this->sectionName($wine), $this->sectionName($this->food())],
            array_column($categories, 'name')
        );
        $this->assertSame(
            [
                $grill->getMenuSection()->getId(),
                $wine->getMenuSection()->getId(),
                $this->food()->getMenuSection()->getId(),
            ],
            array_column($categories, 'id')
        );
        $this->assertEqualsWithDelta([26.0, 4.0, 2.0], array_column($categories, 'sales'), self::EPSILON);
        $this->assertEqualsWithDelta([0.8125, 0.125, 0.0625], array_column($categories, 'share'), self::EPSILON);
        // The panel is a breakdown of the headline figure, so it has to add up to it.
        $this->assertEqualsWithDelta(
            $overview['kpis']['sales']['value'],
            array_sum(array_column($categories, 'sales')),
            self::EPSILON
        );
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($categories, 'share')), self::EPSILON);
    }

    /**
     * The categories obey the window and the menu chip. The order the chip must drop is seeded **inside the
     * period**, so the assertion cannot pass with the filter deleted -- the mistake Task 3's own filter test
     * made and had to be repaired for.
     */
    public function test_categories_obey_the_window_and_the_menu_filter(): void
    {
        $other = $this->otherMenuItem();
        $grill = $this->sectionItem('Grill');

        $this->seed(['at' => '2026-02-17 12:00', 'lines' => [['unit' => 10.0, 'item' => $grill]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'lines' => [['unit' => 400.0, 'item' => $other]]]);
        $this->seed(['at' => '2026-02-16 13:00', 'lines' => [['unit' => 70.0, 'item' => $grill]]]);

        $mine = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());
        $all = $this->overview('today');

        $this->assertSame([$this->sectionName($grill)], array_column($mine['categories'], 'name'));
        $this->assertEqualsWithDelta([10.0], array_column($mine['categories'], 'sales'), self::EPSILON);
        $this->assertEqualsWithDelta([1.0], array_column($mine['categories'], 'share'), self::EPSILON);
        // Unfiltered, both menus' sections are there and yesterday's order still is not.
        $this->assertEqualsWithDelta([400.0, 10.0], array_column($all['categories'], 'sales'), self::EPSILON);
        $this->assertSame(
            [$other->getMenuSection()->getId(), $grill->getMenuSection()->getId()],
            array_column($all['categories'], 'id')
        );
    }

    /** A period with nothing in it answers an empty list, which is the common case on this install. */
    public function test_a_period_with_no_orders_has_no_categories_and_no_waiters(): void
    {
        $this->seed(['at' => '2026-02-16 13:00', 'table' => true, 'lines' => [['unit' => 10.0]]]);

        $overview = $this->overview('today');

        $this->assertSame([], $overview['categories']);
        $this->assertSame([], $overview['waiters']);
        $this->assertSame([], $overview['cancellations']['rows']);
        $this->assertSame([], $overview['cancellations']['reasons']);
        $this->assertSame(0, $overview['cancellations']['otherCount']);
        // And the seeded order proves the emptiness is the window and not an empty database.
        $this->assertEqualsWithDelta(10.0, $this->overview('yesterday')['kpis']['sales']['value'], self::EPSILON);
    }

    // ---------------------------------------------------------------- who sold it: the waiters

    /**
     * Review Focus 4. An order with no waiter -- the employee's own meal, keyed by nobody -- is in sales and in
     * no waiter's column, as `OrdersReportService` has it. Grouped without the guard it becomes a row with no id
     * and no name, which then appears in the list and in every share computed from it.
     *
     * It has to be seeded: exactly **one** order in this database has no waiter (measured 2026-10-27 -- the
     * 2,666 employee orders spec 0.1 describes nearly all carry a waiter as well), and it is in May 2026, which
     * no period this file reports covers.
     */
    public function test_a_self_meal_is_in_sales_and_out_of_the_waiter_list(): void
    {
        $maria = $this->waiter('Maria');
        $cook = $this->waiter('Cook');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 30.0]]]);
        // The self-meal with nobody's name on it: an employee, no waiter, no table.
        $this->seed(['at' => '2026-02-17 12:30', 'employee' => $cook, 'lines' => [['unit' => 8.0]]]);
        // And the shape 2,665 of the 2,666 employee orders really have: a meal for the cook, keyed by a waiter.
        // The legacy service counts that in the waiter's sales, and it has no table, so it joins neither their
        // tables nor their covers.
        $this->seed(['at' => '2026-02-17 13:00', 'employee' => $cook, 'waiter' => $maria,
            'lines' => [['unit' => 4.0]]]);

        $overview = $this->overview('today');

        $this->assertSame([$maria->getId()], array_column($overview['waiters'], 'id'));
        $this->assertSame([$maria->getFullName()], array_column($overview['waiters'], 'name'));
        $this->assertEqualsWithDelta(34.0, $overview['waiters'][0]['sales'], self::EPSILON);
        $this->assertSame(1, $overview['waiters'][0]['tables']);
        $this->assertEqualsWithDelta(42.0, $overview['kpis']['sales']['value'], self::EPSILON);
        // The load-bearing consequence (spec 1.3): waiter sales do not sum to total sales.
        $this->assertLessThan(
            $overview['kpis']['sales']['value'],
            array_sum(array_column($overview['waiters'], 'sales'))
        );
    }

    /**
     * `orders.user_id` has **no foreign key** -- `fk_table` is the only one on the table -- so a waiter can be
     * deleted while their orders keep pointing at them. That is not a hypothetical: **14,812 orders carry
     * `user_id = 54` and there is no `users` row 54**, 53 of them from 2024 on, and on the real trading
     * day 2024-05-17 that waiter is the biggest seller of the day.
     *
     * Reached by an inner join, those orders lose their row **and their money** from the panel while staying in
     * `kpis.sales`, which is indistinguishable from the legitimate "waiter sales do not sum to total sales"
     * rule and is spec 0's first anti-goal: a figure that disagrees with `/admin/report` on any day.
     * A deleted waiter is nameless; they are not nobody.
     */
    public function test_a_waiter_whose_user_row_was_deleted_keeps_their_row_and_their_money(): void
    {
        $maria = $this->waiter('Maria');
        $ghost = $this->waiter('Ghost');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 10.0, 'cancellations' => 1, 'reason' => 'λαθος']]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 4, 'waiter' => $ghost,
            'lines' => [['unit' => 1701.6, 'cancellations' => 1, 'reason' => 'ακυρο']]]);
        $ghostId = $ghost->getId();
        $this->forgetUser($ghost);

        $overview = $this->overview('today');

        // Their row, their money, their table and their cancellation -- with no name to put on it.
        $this->assertSame([$ghostId, $maria->getId()], array_column($overview['waiters'], 'id'));
        $this->assertSame(['', $maria->getFullName()], array_column($overview['waiters'], 'name'));
        $this->assertEqualsWithDelta(1701.6, $overview['waiters'][0]['sales'], self::EPSILON);
        $this->assertSame(1, $overview['waiters'][0]['tables']);
        $this->assertSame(4, $overview['waiters'][0]['guests']);
        $this->assertSame(1, $overview['waiters'][0]['cancelledCount']);
        // Every order here has a waiter, so the panel accounts for all of the day's money.
        $this->assertEqualsWithDelta(
            $overview['kpis']['sales']['value'],
            array_sum(array_column($overview['waiters'], 'sales')),
            self::EPSILON
        );

        // And the list says the same thing from the other side: this order **has** a waiter, nameless, which is
        // not what `null` means there -- `null` is the order nobody keyed.
        $rows = $overview['cancellations']['rows'];
        $this->assertSame(['', $maria->getFullName()], array_column($rows, 'waiter'));
        $this->assertSame(
            count($rows),
            array_sum(array_column($overview['waiters'], 'cancelledCount')),
            'a cancellation in the list and in no waiter\'s count'
        );
    }

    /**
     * All three panels measure the period and **not** the comparison window beside it.
     *
     * This is the leak direction, and it is the one the first round of these tests could not see: every window
     * test placed its out-of-period order outside *both* windows, so a pass that read
     * `inWindow OR inComparison` shipped green. The order below sits **inside the comparison window**, where it
     * is doing real work -- it is what `kpis.sales.comparison` measures -- so a panel that counted it would be
     * counting last Tuesday's lunch in today's chips.
     */
    public function test_the_three_panels_measure_the_period_and_not_the_comparison_window(): void
    {
        $grill = $this->sectionItem('Grill');
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 10.0, 'cancellations' => 1, 'reason' => 'λαθος']]]);
        // Last Tuesday, 12:00: inside the comparison window (2026-02-10 05:00 -> 14:30).
        $this->seed(['at' => '2026-02-10 12:00', 'table' => true, 'adults' => 5, 'waiter' => $nikos, 'lines' => [
            ['unit' => 400.0, 'item' => $grill, 'cancellations' => 2, 'reason' => 'ακυρο'],
        ]]);

        $overview = $this->overview('today');

        // The comparison is measured, so the window really is in play.
        $this->assertEqualsWithDelta(400.0, $overview['kpis']['sales']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(800.0, $overview['kpis']['cancelledAmount']['comparison'], self::EPSILON);

        $this->assertSame([$this->sectionName($this->food())], array_column($overview['categories'], 'name'));
        $this->assertEqualsWithDelta([10.0], array_column($overview['categories'], 'sales'), self::EPSILON);
        $this->assertSame([$maria->getId()], array_column($overview['waiters'], 'id'));
        $this->assertCount(1, $overview['cancellations']['rows']);
        $this->assertSame([['reason' => 'λαθος', 'count' => 1]], $overview['cancellations']['reasons']);
        $this->assertSame(0, $overview['cancellations']['otherCount']);
    }

    /**
     * Each of a waiter's three figures counts its own population, the same three the headline cards count: all
     * their orders for sales, the ones with a table for `perTable`, the ones with a table that are not
     * drinks-only for `perGuest`. Dividing their whole sales by their tables -- which the design's fixture does,
     * having no take-away in it -- would make a waiter who sold two coffees to go look better at the tables.
     */
    public function test_a_waiters_ratios_divide_their_own_table_and_guest_sales(): void
    {
        $maria = $this->waiter('Maria');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1,
            'waiter' => $maria, 'lines' => [['unit' => 30.0]]]);
        // A table that only drank: a table of theirs, and no covers.
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'waiter' => $maria,
            'lines' => [['unit' => 5.0, 'drink' => true]]]);
        // A take-away keyed to them, with guests on it: their sales, not their table and not their guests.
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 9, 'waiter' => $maria,
            'lines' => [['unit' => 20.0]]]);

        $row = $this->overview('today')['waiters'][0];

        $this->assertSame(2, $row['tables']);
        $this->assertSame(3, $row['guests']);
        $this->assertEqualsWithDelta(55.0, $row['sales'], self::EPSILON);
        // 35.00 over two tables, and 30.00 over three covers -- not 55.00 over either.
        $this->assertEqualsWithDelta(17.5, $row['perTable'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $row['perGuest'], self::EPSILON);
    }

    /** The waiter rows are the legacy service's own waiter stats, pinned against the page the owner reads. */
    public function test_the_waiter_rows_agree_with_the_legacy_services_waiter_stats(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');
        $orders = [
            $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 3, 'minors' => 1,
                'waiter' => $maria, 'lines' => [['unit' => 12.0], ['unit' => 3.0, 'drink' => true]]]),
            $this->seed(['at' => '2026-02-17 12:30', 'table' => false, 'adults' => 2, 'waiter' => $maria,
                'lines' => [['unit' => 9.0]]]),
            $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
                'lines' => [['unit' => 6.0, 'drink' => true]]]),
            $this->seed(['at' => '2026-02-17 13:30', 'lines' => [['unit' => 100.0]]]),
        ];

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport($orders, new DateTimeImmutable(self::NOW));
        $rows = [];
        foreach ($this->overview('today')['waiters'] as $row) {
            $rows[$row['id']] = $row;
        }

        $this->assertSame([$maria->getId(), $nikos->getId()], array_keys($legacy['waiterStats']));
        foreach ($legacy['waiterStats'] as $id => $stats) {
            $this->assertEqualsWithDelta($stats['sales'], $rows[$id]['sales'], self::EPSILON, 'sales of ' . $id);
            $this->assertSame($stats['covers'], $rows[$id]['guests'], 'covers of ' . $id);
        }
        // And the literals, so this cannot pass by comparing two wrong implementations: Maria 24.00 over one
        // table and four covers, Nikos 6.00 over one table and no covers at all.
        $this->assertEqualsWithDelta(24.0, $rows[$maria->getId()]['sales'], self::EPSILON);
        $this->assertSame(4, $rows[$maria->getId()]['guests']);
        $this->assertEqualsWithDelta(15.0, $rows[$maria->getId()]['perTable'], self::EPSILON);
        $this->assertSame(0, $rows[$nikos->getId()]['guests']);
        // The unattributed order is in sales and in neither row (spec 1.3).
        $this->assertEqualsWithDelta(130.0, $this->overview('today')['kpis']['sales']['value'], self::EPSILON);
    }

    /**
     * The panel accounts for every order that has a waiter, and for no other -- the invariant the hours grid
     * has and this panel did not. With every order keyed to somebody the rows' tables and guests **are** the
     * headline figures; the unattributed table added at the end makes them fall short by exactly its own
     * guests and its own table, which is the rule stated in the only direction that can be checked.
     */
    public function test_the_waiter_rows_account_for_every_order_that_has_a_waiter(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 3, 'minors' => 1,
            'waiter' => $maria, 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'waiter' => $nikos,
            'lines' => [['unit' => 6.0, 'drink' => true]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 9, 'waiter' => $nikos,
            'lines' => [['unit' => 7.0]]]);

        $attributed = $this->overview('today');

        $this->assertSame($attributed['kpis']['tables']['value'], array_sum(array_column($attributed['waiters'], 'tables')));
        $this->assertSame($attributed['kpis']['guests']['value'], array_sum(array_column($attributed['waiters'], 'guests')));
        $this->assertEqualsWithDelta(
            $attributed['kpis']['sales']['value'],
            array_sum(array_column($attributed['waiters'], 'sales')),
            self::EPSILON
        );
        $this->assertSame(4, $attributed['kpis']['guests']['value'], 'the covers rule drops the table that only drank');
        $this->assertSame(2, $attributed['kpis']['tables']['value']);

        // A table nobody keyed: in the headline figures, in no waiter's row, and the difference is exactly it.
        $this->seed(['at' => '2026-02-17 13:30', 'table' => true, 'adults' => 6, 'minors' => 2,
            'lines' => [['unit' => 30.0]]]);
        $overview = $this->overview('today');

        $this->assertSame(8, $overview['kpis']['guests']['value'] - array_sum(array_column($overview['waiters'], 'guests')));
        $this->assertSame(1, $overview['kpis']['tables']['value'] - array_sum(array_column($overview['waiters'], 'tables')));
        $this->assertEqualsWithDelta(
            30.0,
            $overview['kpis']['sales']['value'] - array_sum(array_column($overview['waiters'], 'sales')),
            self::EPSILON
        );
    }

    /**
     * Two sections or two waiters that sold exactly the same amount come out in the same order every time: the
     * categories by id, the waiters by name. Decision 11 of the first round claimed a deterministic tie-break
     * and only the chips' one was pinned -- reversing either of these left the suite green.
     */
    public function test_equal_sales_are_broken_by_a_fixed_tie_break(): void
    {
        $first = $this->sectionItem('Alpha');
        $second = $this->sectionItem('Beta');
        $zoe = $this->waiter('ZZZ');
        $anna = $this->waiter('AAA');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $zoe,
            'lines' => [['unit' => 9.0, 'item' => $first]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 2, 'waiter' => $anna,
            'lines' => [['unit' => 9.0, 'item' => $second]]]);

        $overview = $this->overview('today');

        $this->assertEqualsWithDelta([9.0, 9.0], array_column($overview['categories'], 'sales'), self::EPSILON);
        $this->assertSame(
            [$first->getMenuSection()->getId(), $second->getMenuSection()->getId()],
            array_column($overview['categories'], 'id'),
            'two sections level on sales come out by id'
        );
        $this->assertEqualsWithDelta([9.0, 9.0], array_column($overview['waiters'], 'sales'), self::EPSILON);
        $this->assertSame(
            [$anna->getId(), $zoe->getId()],
            array_column($overview['waiters'], 'id'),
            'two waiters level on sales come out by name'
        );
    }

    /**
     * A waiter who served no table divides by zero twice. The row answers 0.00 rather than `INF`, `NAN` or a
     * fatal -- Review Focus 3, which Task 6's share arithmetic leans on.
     */
    public function test_a_waiter_with_no_tables_has_ratios_of_zero_rather_than_a_division_by_zero(): void
    {
        $nikos = $this->waiter('Nikos');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => false, 'adults' => 4, 'waiter' => $nikos,
            'lines' => [['unit' => 12.0]]]);

        $row = $this->overview('today')['waiters'][0];

        $this->assertSame(0, $row['tables']);
        $this->assertSame(0, $row['guests']);
        $this->assertEqualsWithDelta(12.0, $row['sales'], self::EPSILON);
        $this->assertSame(0.0, $row['perTable']);
        $this->assertSame(0.0, $row['perGuest']);
    }

    /**
     * A waiter's `cancelledCount` is the **count of cancellation rows**, which is what the design's "2 items"
     * column shows and what spec 1.3 says a cancellation count is. The amount of the same three rows is 24.00,
     * so a row that published the money instead would still look plausible -- which is why the count and the
     * money have names that say which they are, and why this test pins the panel's keys as well as its
     * figures.
     */
    public function test_a_waiters_cancelled_count_is_a_count_of_rows_and_the_rows_are_ordered_by_sales(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria, 'lines' => [
            ['unit' => 10.0, 'cancellations' => 2],
            ['unit' => 4.0, 'cancellations' => 1],
        ]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 7.0]]]);

        $overview = $this->overview('today');

        $this->assertSame([$maria->getId(), $nikos->getId()], array_column($overview['waiters'], 'id'));
        $this->assertSame(
            ['id', 'name', 'tables', 'guests', 'sales', 'perTable', 'perGuest', 'cancelledCount'],
            array_keys($overview['waiters'][0]),
            'the count of rows is cancelledCount; the money of those rows is cancelledAmount'
        );
        $this->assertSame([3, 0], array_column($overview['waiters'], 'cancelledCount'));
        // The money of the same three rows, under the name that means money.
        $this->assertEqualsWithDelta(24.0, $overview['kpis']['cancelledAmount']['value'], self::EPSILON);
    }

    // ---------------------------------------------------------------- what was cancelled

    /**
     * A row per cancellation row, carrying what the design's line shows: the time, the item, the table, the
     * waiter, the reason **verbatim** and the amount. A take-away's cancellation has no table and no waiter,
     * and is listed all the same.
     */
    public function test_a_cancellation_row_carries_its_time_item_table_waiter_reason_and_amount(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2026-02-17 12:40', 'table' => true, 'adults' => 2, 'waiter' => $maria, 'lines' => [
            ['unit' => 9.5, 'cancellations' => 1, 'reason' => ' Took too long'],
        ]]);
        $this->seed(['at' => '2026-02-17 13:05', 'table' => false, 'lines' => [
            ['unit' => 14.0, 'drink' => true, 'cancellations' => 1, 'reason' => 'Entered by mistake'],
        ]]);

        $rows = $this->overview('today')['cancellations']['rows'];

        // Most recent first, as the design's list reads.
        $this->assertCount(2, $rows);
        $this->assertSame([
            [
                'time' => $this->atom('2026-02-17 13:05'),
                'item' => $this->itemName($this->drink()),
                'table' => null,
                'waiter' => null,
                'reason' => 'Entered by mistake',
            ],
            [
                'time' => $this->atom('2026-02-17 12:40'),
                'item' => $this->itemName($this->food()),
                'table' => $this->table()->getName(),
                'waiter' => $maria->getFullName(),
                // Verbatim: the leading space the waiter typed is folded for the chips, never for the row.
                'reason' => ' Took too long',
            ],
        ], array_map(
            static fn(array $row): array => array_diff_key($row, ['amount' => null]),
            $rows
        ));
        $this->assertEqualsWithDelta([14.0, 9.5], array_column($rows, 'amount'), self::EPSILON);
    }

    /**
     * The brief's own case: sold at 23:00 and keyed in at 03:30, which is in no trading day at all. A
     * cancellation belongs to the period of its **order**, so it lands beside the sale it refers to -- in
     * yesterday's list, and in no other.
     */
    public function test_a_cancellation_keyed_in_after_two_in_the_morning_is_listed_with_its_order(): void
    {
        $this->seed(['at' => '2026-02-16 23:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1, 'cancelledAt' => '2026-02-17 03:30', 'reason' => 'ακυρο'],
        ]]);

        $yesterday = $this->overview('yesterday');
        $today = $this->overview('today');

        $this->assertCount(1, $yesterday['cancellations']['rows']);
        $this->assertEqualsWithDelta(10.0, $yesterday['cancellations']['rows'][0]['amount'], self::EPSILON);
        $this->assertSame([['reason' => 'ακυρο', 'count' => 1]], $yesterday['cancellations']['reasons']);
        // The row's own stamp is 03:30, which is outside the window it is listed in -- that is the point.
        $this->assertSame($this->atom('2026-02-17 03:30'), $yesterday['cancellations']['rows'][0]['time']);
        $this->assertSame([], $today['cancellations']['rows'], 'keyed on the cancellation it would land here');
        $this->assertSame([], $today['cancellations']['reasons']);
        $this->assertEqualsWithDelta(0.0, $today['kpis']['cancelledAmount']['value'], self::EPSILON);
    }

    /**
     * The chips keep the top six groups and sum the rest into one number (spec 0.2 -- 1,231 distinct spellings
     * over 3,003 rows, so a chip per spelling is a thousand chips).
     *
     * The grouping is `ReportSql::folded()`, the fold the rest of the back office searches with: case,
     * whitespace, **accent** and **final sigma**. The last two are the half that matters and the half a
     * `lower(btrim(...))` fold misses. The staff type all four of `ακυρο`, `άκυρο`, `ακυροσ` and ` ΆΚΥΡΟ `, and
     * on the real data folding the first two together is what takes `ακυρο` to 176 rows and lifts
     * `αλλο τραπεζι` into the panel at all.
     *
     * The label is the group's **commonest verbatim spelling**, not the folded key: the key for these rows is
     * `ακυρο`, and `λαθοσ`, which is a misspelling to a Greek reader. Showing the owner a misspelling to
     * advertise our normalisation is the wrong trade, so the fold decides the grouping and the staff decide the
     * spelling.
     *
     * Nine groups go in at 9, 8, 7, 6, 5, 4, 3, 2 and 2 -- no tie across the sixth chip, where it would matter.
     * The three outside the top six hold **seven rows between them**, so `otherCount` summing them cannot be
     * mistaken for `otherCount` counting them.
     */
    public function test_the_reason_chips_fold_case_accents_and_the_final_sigma(): void
    {
        $reasons = array_merge(
            // Nine rows, four spellings. `Λάθος` is the commonest at five -- but only once the two that differ
            // by a stray space are counted as the one wording they are; split by it, the three `λαθος` rows
            // would take the label, and the chip would print the space.
            array_fill(0, 3, 'Λάθος '),
            array_fill(0, 2, 'Λάθος'),
            array_fill(0, 3, 'λαθος'),
            array_fill(0, 1, ' ΛΑΘΟΣ '),
            // Eight rows, two spellings level at four, so the label falls to the first alphabetically.
            array_fill(0, 4, 'άκυρο'),
            array_fill(0, 4, 'ακυρο'),
            array_fill(0, 7, 'λαθος τραπεζι'),
            array_fill(0, 6, 'κέρασμα'),
            array_fill(0, 5, 'δεν το ηθελε'),
            array_fill(0, 4, 'αργησε'),
            array_fill(0, 3, 'τελειωσε'),
            array_fill(0, 2, 'διπλο'),
            // A Greek word keyed on a keyboard that was not Greek: one real reason in this database reads
            // `akurö`, and `text.js` folds the umlaut away.
            ['akuro', 'akurö']
        );
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 1.0, 'reasons' => $reasons],
        ]]);

        $cancellations = $this->overview('today')['cancellations'];

        $this->assertSame([
            ['reason' => 'Λάθος', 'count' => 9],
            ['reason' => 'άκυρο', 'count' => 8],
            ['reason' => 'λαθος τραπεζι', 'count' => 7],
            ['reason' => 'κέρασμα', 'count' => 6],
            ['reason' => 'δεν το ηθελε', 'count' => 5],
            ['reason' => 'αργησε', 'count' => 4],
        ], $cancellations['reasons']);
        $this->assertSame(7, $cancellations['otherCount'], 'three τελειωσε, two διπλο and two akuro, summed');

        // The rows keep every spelling verbatim, which is what the fold above is folding.
        $verbatim = array_count_values(array_column($cancellations['rows'], 'reason'));
        $this->assertSame(3, $verbatim['Λάθος '], 'the stray space survives in the row');
        $this->assertSame(2, $verbatim['Λάθος']);
        $this->assertSame(3, $verbatim['λαθος']);
        $this->assertSame(1, $verbatim[' ΛΑΘΟΣ ']);
        $this->assertSame(1, $verbatim['akurö']);
        $this->assertCount(46, $cancellations['rows']);
    }

    /**
     * Two of the 3,003 cancellations in this database carry a reason that is nothing but whitespace. They are a
     * group like any other -- counted, chipped, and labelled with the empty string, which is the one honest
     * label for "nobody typed a reason". The copy for that chip belongs to `el.js` and not to a service, so
     * what this publishes is the absence itself rather than a Greek word for it.
     */
    public function test_a_reason_that_is_blank_is_a_group_like_any_other(): void
    {
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 2.0, 'reasons' => ['   ', '', 'λαθος']],
        ]]);

        $cancellations = $this->overview('today')['cancellations'];

        $this->assertSame(
            [['reason' => '', 'count' => 2], ['reason' => 'λαθος', 'count' => 1]],
            $cancellations['reasons']
        );
        $this->assertSame(0, $cancellations['otherCount']);
        // Verbatim in the list, whitespace and all, and in the money.
        $this->assertSame(['λαθος', '', '   '], array_column($cancellations['rows'], 'reason'));
        $this->assertEqualsWithDelta(6.0, $this->overview('today')['kpis']['cancelledAmount']['value'], self::EPSILON);
    }

    /**
     * The list is the card: its rows add up to `kpis.cancelledAmount` and its length is the "N items" the design puts
     * beside the figure. The fixture is the one the legacy formula is pinned on, so the amounts are the legacy
     * page's own -- and the sale itself is untouched, because a cancelled line stays in sales (spec 1.3).
     */
    public function test_the_cancellation_rows_add_up_to_the_cancelled_figure(): void
    {
        $order = $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [
            ['unit' => 10.0, 'quantity' => 3, 'discount' => 4.0, 'cancellations' => 2],
            ['unit' => 20.0, 'weight' => 500, 'extras' => [1.5], 'cancellations' => 1],
            ['unit' => 8.0, 'quantity' => 1],
        ]]);

        $legacy = $this->container->get(OrdersReportService::class)
            ->buildReport([$order], new DateTimeImmutable(self::NOW));
        $overview = $this->overview('today');
        $rows = $overview['cancellations']['rows'];

        // Two rows at 10.00 (the line discount is not applied) and one at 20.00 x 500/1000 + 1.50.
        $this->assertEqualsWithDelta([11.5, 10.0, 10.0], array_column($rows, 'amount'), self::EPSILON);
        $this->assertEqualsWithDelta(
            $overview['kpis']['cancelledAmount']['value'],
            array_sum(array_column($rows, 'amount')),
            self::EPSILON
        );
        $this->assertEqualsWithDelta($legacy['cancellationsCost'], array_sum(array_column($rows, 'amount')), self::EPSILON);
        $this->assertCount(3, $rows, 'the design\'s "N items" is the number of cancellation rows');
        $this->assertEqualsWithDelta(45.5, $overview['kpis']['sales']['value'], self::EPSILON);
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

        $this->assertEqualsWithDelta(10.0, $mine['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(5.0, $mine['kpis']['cancelledAmount']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(140.0, $theirs['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(90.0, $theirs['kpis']['cancelledAmount']['comparison'], self::EPSILON);
        $this->assertEqualsWithDelta(150.0, $all['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(95.0, $all['kpis']['cancelledAmount']['comparison'], self::EPSILON);
    }

    /**
     * The three panels obey the chip too. Each non-matching order is seeded **inside the period**, so deleting
     * the filter from any one of the three passes turns this red rather than leaving it true either way.
     */
    public function test_the_menu_filter_applies_to_the_categories_the_waiters_and_the_cancellation_list(): void
    {
        $other = $this->otherMenuItem();
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria, 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1, 'reason' => 'λαθος'],
        ]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 5, 'waiter' => $nikos, 'lines' => [
            ['unit' => 400.0, 'item' => $other, 'cancellations' => 1, 'reason' => 'ακυρο'],
        ]]);

        $mine = $this->overviewFor($this->period('today'), $this->food()->getMenuSection()->getMenu()->getId());
        $all = $this->overview('today');

        $this->assertSame([$this->sectionName($this->food())], array_column($mine['categories'], 'name'));
        $this->assertSame([$maria->getId()], array_column($mine['waiters'], 'id'));
        $this->assertSame([['reason' => 'λαθος', 'count' => 1]], $mine['cancellations']['reasons']);
        $this->assertEqualsWithDelta([10.0], array_column($mine['cancellations']['rows'], 'amount'), self::EPSILON);

        // Unfiltered, both orders are in all three panels -- which is what makes the assertions above a filter.
        $this->assertCount(2, $all['categories']);
        $this->assertSame([$nikos->getId(), $maria->getId()], array_column($all['waiters'], 'id'));
        $this->assertCount(2, $all['cancellations']['rows']);
        $this->assertSame(
            [['reason' => 'ακυρο', 'count' => 1], ['reason' => 'λαθος', 'count' => 1]],
            $all['cancellations']['reasons']
        );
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

    // ---------------------------------------------------------------- the open tables

    /**
     * "Open" is `OrdersRepository::findActiveTableOrders()`'s definition, the one the retired `/admin/`
     * dashboard used: status `OPEN` and a table. Take-away that is open is not a table, and a table that has been paid is not open.
     *
     * Every figure is checked against that repository -- count, guests and money -- over orders the test seeded
     * itself, with the install's own open orders set aside (see `quietLiveOpenOrders()`), so the agreement is
     * with the definition and not with whatever happens to be open on the day this runs. The money is the
     * entity's `getPrice()`, and the lines carry a weight, a discount and an extra on purpose: a total that
     * summed `unit * quantity` would agree on a plain order and nothing else.
     */
    public function test_open_means_open_with_a_table_and_agrees_with_the_repositorys_definition(): void
    {
        $this->quietLiveOpenOrders();
        $a = $this->newTable('A');
        $b = $this->newTable('B');
        $dressed = ['unit' => 12.5, 'weight' => 650, 'discount' => 0.3, 'extras' => [1.2]];
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $a, 'adults' => 2, 'minors' => 1,
            'lines' => [$dressed, ['unit' => 3.3, 'quantity' => 3]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'status' => 'OPEN', 'table' => $b, 'adults' => 4,
            'lines' => [['unit' => 8.0]]]);
        // Not tables: an open take-away, a paid table and a closed one.
        $this->seed(['at' => '2026-02-17 12:40', 'status' => 'OPEN', 'table' => false, 'adults' => 9,
            'lines' => [['unit' => 100.0]]]);
        $this->seed(['at' => '2026-02-17 12:50', 'status' => 'PAID', 'table' => $a, 'adults' => 7,
            'lines' => [['unit' => 200.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'status' => 'CLOSED', 'table' => $b, 'adults' => 6,
            'lines' => [['unit' => 400.0]]]);

        $panel = $this->openTables();

        $this->assertCount(2, $panel['rows']);
        $this->assertStringStartsWith('A-', $panel['rows'][0]['table']);
        $this->assertStringStartsWith('B-', $panel['rows'][1]['table']);
        $this->assertSame(2, $panel['count']);
        $this->assertSame(7, $panel['guests']);

        $dashboard = $this->container->get(OrdersRepository::class)->findActiveTableOrders();
        $this->assertCount($panel['count'], $dashboard);
        $this->assertSame(
            $panel['guests'],
            array_sum(array_map(static fn(Order $o): int => $o->getAdults() + $o->getMinors(), $dashboard))
        );
        $this->assertEqualsWithDelta(
            array_sum(array_map(static fn(Order $o): float => $o->getPrice(), $dashboard)),
            $panel['total'],
            self::EPSILON
        );
        // And the headline is the rows: the one statement answers both.
        $this->assertEqualsWithDelta($panel['total'], array_sum(array_column($panel['rows'], 'total')), self::EPSILON);
        $this->assertSame($panel['guests'], array_sum(array_column($panel['rows'], 'guests')));
    }

    /**
     * Live means live: the panel reports the present and not the period.
     *
     * The seeded open orders sit **outside today's window** (one a year ago, one in the comparison window --
     * which is the one a `window OR comparison` filter would keep, so it has to be here too) and one inside it.
     * The same call's `kpis` are asserted to count only the inside one, which is what proves the period was live
     * on this payload and would have dropped the other two.
     */
    public function test_the_open_tables_ignore_the_period_entirely(): void
    {
        $this->quietLiveOpenOrders();
        $this->seed(['at' => '2025-06-01 20:00', 'status' => 'OPEN', 'table' => $this->newTable('Old'),
            'adults' => 2, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-10 11:00', 'status' => 'OPEN', 'table' => $this->newTable('Prev'),
            'adults' => 3, 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $this->newTable('Now'),
            'adults' => 4, 'lines' => [['unit' => 40.0]]]);

        $overview = $this->overview('today');

        // The period did its job...
        $this->assertEqualsWithDelta(40.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(20.0, $overview['kpis']['sales']['comparison'], self::EPSILON);
        // ...and the panel did not look at it.
        $this->assertSame(3, $overview['openTables']['count']);
        $this->assertSame(9, $overview['openTables']['guests']);
        $this->assertEqualsWithDelta(70.0, $overview['openTables']['total'], self::EPSILON);
        $this->assertCount(3, $overview['openTables']['rows']);
        // A different period, a different window: the same panel.
        $this->assertSame(3, $this->overview('yesterday')['openTables']['count']);
        $this->assertSame(3, $this->overview('week')['openTables']['count']);
    }

    /**
     * The menu filter does not reach the panel either. The open order below has one entry, in a menu the filter
     * is not asking for; the same payload's `kpis` show the filter is live and has dropped it from the sales.
     */
    public function test_the_open_tables_ignore_the_menu_filter(): void
    {
        $this->quietLiveOpenOrders();
        $this->food();
        $menuId = $this->section()->getMenu()->getId();
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 2,
            'lines' => [['unit' => 15.0, 'item' => $this->otherMenuItem()]]]);

        $overview = $this->overview('today', $menuId);

        $this->assertEqualsWithDelta(0.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(1, $overview['openTables']['count']);
        $this->assertEqualsWithDelta(15.0, $overview['openTables']['total'], self::EPSILON);
    }

    /** The waiter is the one filter the panel honours, and it filters the headline as well as the rows. */
    public function test_a_waiter_id_filters_the_rows_and_the_headline(): void
    {
        $this->quietLiveOpenOrders();
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');
        $idle = $this->waiter('Idle');
        // One of Maria's is far outside the period: the waiter filter must not bring a period filter with it.
        $this->seed(['at' => '2025-01-05 19:00', 'status' => 'OPEN', 'table' => true, 'adults' => 2,
            'waiter' => $maria, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 3, 'minors' => 1,
            'waiter' => $maria, 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'status' => 'OPEN', 'table' => true, 'adults' => 5,
            'waiter' => $nikos, 'lines' => [['unit' => 40.0]]]);

        $marias = $this->openTables($maria->getId());

        $this->assertSame(2, $marias['count']);
        $this->assertSame(6, $marias['guests']);
        $this->assertEqualsWithDelta(30.0, $marias['total'], self::EPSILON);
        $this->assertSame([$maria->getFullName()], array_values(array_unique(array_column($marias['rows'], 'waiter'))));

        $nikoss = $this->openTables($nikos->getId());
        $this->assertSame(1, $nikoss['count']);
        $this->assertEqualsWithDelta(40.0, $nikoss['total'], self::EPSILON);

        // The unfiltered panel is everybody's, so the filter above was doing work.
        $this->assertSame(3, $this->openTables()['count']);
        $this->assertEqualsWithDelta(70.0, $this->openTables()['total'], self::EPSILON);

        // A waiter with nothing open answers an empty panel of zeroes -- not an error, not somebody else's tables.
        $this->assertSame(
            ['count' => 0, 'total' => 0.0, 'guests' => 0, 'rows' => []],
            $this->openTables($idle->getId())
        );
    }

    /**
     * The waiter's three states, as the waiter panel keeps them: named, **deleted** (the empty string -- 14,812
     * orders point at a `users` row that is gone) and nobody (`null`). An inner join to `users` would lose the
     * deleted waiter's table from the panel, and from their own filtered view, silently.
     */
    public function test_a_deleted_waiters_open_table_is_listed_nameless_and_nobodys_is_null(): void
    {
        $this->quietLiveOpenOrders();
        $maria = $this->waiter('Maria');
        $ghost = $this->waiter('Ghost');
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 2,
            'waiter' => $maria, 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 12:10', 'status' => 'OPEN', 'table' => true, 'adults' => 3,
            'waiter' => $ghost, 'lines' => [['unit' => 20.0]]]);
        $this->seed(['at' => '2026-02-17 12:20', 'status' => 'OPEN', 'table' => true, 'adults' => 4,
            'waiter' => null, 'lines' => [['unit' => 40.0]]]);
        $ghostId = $ghost->getId();
        $this->forgetUser($ghost);

        $panel = $this->openTables();

        $this->assertSame(3, $panel['count']);
        $this->assertSame([$maria->getFullName(), '', null], array_column($panel['rows'], 'waiter'));
        $this->assertEqualsWithDelta(70.0, $panel['total'], self::EPSILON);

        $theirs = $this->openTables($ghostId);
        $this->assertSame(1, $theirs['count']);
        $this->assertSame([''], array_column($theirs['rows'], 'waiter'));
        $this->assertEqualsWithDelta(20.0, $theirs['total'], self::EPSILON);
    }

    /**
     * Elapsed time is `created_at` to now, in whole minutes, **rounded down**: 70 minutes 59 seconds is "1h 10m",
     * and a rounding clock would say 71. A table created in the future, which a skewed till clock can produce,
     * is 0 and not a negative duration.
     */
    public function test_minutes_run_from_created_at_to_now_rounded_down(): void
    {
        $this->quietLiveOpenOrders();
        foreach (['2026-02-17 12:00:00', '2026-02-17 12:59:30', '2026-02-17 13:10:00', '2026-02-17 14:00:00'] as $at) {
            $this->seed(['at' => $at, 'status' => 'OPEN', 'table' => true, 'adults' => 1, 'lines' => [['unit' => 1.0]]]);
        }

        $panel = $this->openTables(null, '2026-02-17 13:10:59');

        // 70m59s, 11m29s (not 11m30s: 12:59:30 -> 13:10:59), 0m59s, and 49 minutes into the future.
        $this->assertSame([70, 11, 0, 0], array_column($panel['rows'], 'minutes'));
    }

    /** Elapsed time is real time: the night the clocks go forward an hour, 02:30 to 04:30 on the wall is 60 minutes. */
    public function test_minutes_are_real_elapsed_time_across_a_clock_change(): void
    {
        $this->quietLiveOpenOrders();
        // Athens 2026-03-29: 03:00 EET becomes 04:00 EEST.
        $this->seed(['at' => '2026-03-29 02:30:00', 'status' => 'OPEN', 'table' => true, 'adults' => 1,
            'lines' => [['unit' => 1.0]]]);

        $panel = $this->openTables(null, '2026-03-29 04:30:00');

        $this->assertSame([60], array_column($panel['rows'], 'minutes'));
    }

    /**
     * With no `now` given the panel measures to the **wall** clock. The decision is pinned twice: in the SQL, which
     * says why, and in behaviour, which says it works.
     *
     * Why: `now()` is frozen at the start of the transaction, so in a suite that wraps every test in one it is the
     * moment the test began, and elapsed time would be silently zero or short in every test that did not pass a
     * `$now`. In production a request is one short transaction and the two would barely differ -- which is exactly
     * how the mistake would survive.
     */
    public function test_with_no_now_the_panel_asks_the_wall_clock_and_not_the_transaction_start(): void
    {
        $log = new QueryLog($this->em);
        (new ReportService($log->em()->getConnection()))->openTables(null);

        $this->assertCount(1, $log->sql);
        $this->assertStringContainsString('clock_timestamp()', $log->sql[0]);
        $this->assertDoesNotMatchRegularExpression('/\bnow\s*\(/i', $log->sql[0]);
    }

    /**
     * The behaviour, with no sleep: the order is created **exactly sixty seconds before the database's clock**,
     * set in SQL so it has microsecond precision (Doctrine stores whole seconds). The wall clock reads at least
     * sixty seconds of age, so one minute. The transaction started strictly earlier than that clock reading, so
     * a panel measuring to `now()` would read a little *less* than sixty -- a minute short, in zero time.
     */
    public function test_with_no_now_a_table_sixty_seconds_old_is_one_minute_old(): void
    {
        $this->quietLiveOpenOrders();
        $order = $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 1,
            'lines' => [['unit' => 1.0]]]);
        $this->em->getConnection()->executeStatement(
            "UPDATE orders SET created_at = clock_timestamp() - interval '60 seconds' WHERE id = :id",
            ['id' => $order->getId()]
        );

        $this->assertSame(1, $this->openTables()['rows'][0]['minutes']);
    }

    /**
     * Guests are the head count -- `adults + minors` -- and not the covers rule. A table that only drank is
     * people at a table; the rule that keeps it out of the denominator of sales per guest was never a claim that
     * they have left. A null `adults` (the column allows it) counts as nobody rather than turning the whole
     * row's head count into null.
     */
    public function test_guests_are_the_head_count_even_for_a_table_that_only_drank(): void
    {
        $this->quietLiveOpenOrders();
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 4,
            'lines' => [['unit' => 3.0, 'drink' => true]]]);
        $this->seed(['at' => '2026-02-17 12:10', 'status' => 'OPEN', 'table' => true, 'adults' => 2, 'minors' => 1,
            'lines' => [['unit' => 9.0]]]);
        $this->seed(['at' => '2026-02-17 12:20', 'status' => 'OPEN', 'table' => true, 'adults' => 5, 'minors' => 2,
            'lines' => []]);
        $nulled = $this->seed(['at' => '2026-02-17 12:30', 'status' => 'OPEN', 'table' => true, 'adults' => 5,
            'minors' => 2, 'lines' => [['unit' => 1.0]]]);
        $this->em->getConnection()->executeStatement(
            'UPDATE orders SET adults = NULL WHERE id = :id',
            ['id' => $nulled->getId()]
        );

        $panel = $this->openTables();

        $this->assertSame([4, 3, 7, 2], array_column($panel['rows'], 'guests'));
        $this->assertSame(16, $panel['guests']);
    }

    /**
     * `orders.adults` is nullable, and every pass that counts guests reads it the same way: a null is nobody, and
     * the order's covers are its minors. Without that the order's money stays in a numerator while its covers
     * fall out of the denominator (`sum()` skips a null), so sales per guest and items per guest read high with
     * nothing to say why. The open-tables panel already guarded it (the test above); this pins the other five --
     * the headline, the hours, the waiters' list and totals, and the pace -- each of which gives a different
     * answer if its own `adults + minors` is the bare sum.
     *
     * The column is `NOT NULL` in the entity, so the state is built with an `UPDATE` inside the transaction.
     */
    public function test_a_null_adults_counts_as_nobody_in_every_pass_that_counts_guests(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1, 'waiter' => $maria,
            'lines' => [['unit' => 10.0]]]);
        $nulled = $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 5, 'minors' => 2,
            'waiter' => $maria, 'lines' => [['unit' => 20.0, 'quantity' => 3]]]);
        $this->em->getConnection()->executeStatement(
            'UPDATE orders SET adults = NULL WHERE id = :id',
            ['id' => $nulled->getId()]
        );

        $overview = $this->overview('today');
        $waiters = $this->waitersView('today', $maria->getId());

        // The headline: 3 + 2 covers over 70.00, not 3 covers over 70.00.
        $this->assertSame(5, $overview['kpis']['guests']['value']);
        $this->assertEqualsWithDelta(70.0, $overview['kpis']['guestSales']['value'], self::EPSILON);
        // Hours: the 12:00 bucket holds both orders.
        $this->assertSame(5, $this->hoursByHour($overview)[12]['guests']);
        // The waiters' list and the team figure it is divided against.
        $this->assertSame([5], array_column($waiters['list'], 'guests'));
        $this->assertSame(5, $waiters['team']['guests']);
        $this->assertSame(5, $waiters['selected']['kpis']['guests']['value']);
        // Pace: four items over five covers, for her and for the team.
        $this->assertEqualsWithDelta(0.8, $waiters['selected']['pace']['itemsPerGuest']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(0.8, $waiters['selected']['pace']['itemsPerGuest']['team'], self::EPSILON);
    }

    // There is deliberately no test of an open order whose `tables` row is missing: `orders.table_id` carries
    // `fk_table`, so the state cannot exist, and building it means dropping the constraint on a shared database.
    // The asymmetry with `user_id` (no foreign key; 14,812 orders point at a deleted user) is what the deleted
    // waiter test above covers and this does not need to.

    /** A row is its order's id plus the five things the design shows, and the oldest order leads. */
    public function test_a_row_carries_table_waiter_guests_minutes_and_total_oldest_first(): void
    {
        $this->quietLiveOpenOrders();
        $maria = $this->waiter('Maria');
        $late = $this->seed(['at' => '2026-02-17 13:00', 'status' => 'OPEN', 'table' => $this->newTable('Late'),
            'adults' => 1, 'lines' => [['unit' => 2.0]]]);
        $early = $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $this->newTable('Early'),
            'adults' => 2, 'minors' => 1, 'waiter' => $maria, 'lines' => [['unit' => 6.0, 'quantity' => 2]]]);

        $rows = $this->openTables(null, '2026-02-17 13:30:00')['rows'];

        $this->assertSame(['id', 'table', 'waiter', 'guests', 'minutes', 'total'], array_keys($rows[0]));
        $this->assertSame($early->getId(), $rows[0]['id']);
        $this->assertSame($late->getId(), $rows[1]['id']);
        $this->assertStringStartsWith('Early', $rows[0]['table']);
        $this->assertSame($maria->getFullName(), $rows[0]['waiter']);
        $this->assertSame(3, $rows[0]['guests']);
        $this->assertSame(90, $rows[0]['minutes']);
        $this->assertEqualsWithDelta(12.0, $rows[0]['total'], self::EPSILON);
        $this->assertStringStartsWith('Late', $rows[1]['table']);
        $this->assertNull($rows[1]['waiter']);
    }

    /** Two open orders on one table are two rows with two keys -- the table is not the identity of a row. */
    public function test_two_open_orders_on_one_table_have_distinct_row_ids(): void
    {
        $this->quietLiveOpenOrders();
        $shared = $this->newTable('Shared');
        $first = $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $shared, 'adults' => 2,
            'lines' => [['unit' => 4.0]]]);
        $second = $this->seed(['at' => '2026-02-17 12:30', 'status' => 'OPEN', 'table' => $shared, 'adults' => 3,
            'lines' => [['unit' => 6.0]]]);

        $rows = $this->openTables()['rows'];

        $this->assertSame([$first->getId(), $second->getId()], array_column($rows, 'id'));
        $this->assertSame($rows[0]['table'], $rows[1]['table']);
    }

    /**
     * One statement however many tables are open -- 1 and then 41 -- and the overview's seventh. Counted over
     * `$log->sql`: the panel reads through a CTE, which `QueryLog::selects()` cannot see.
     */
    public function test_the_panel_costs_one_statement_whatever_is_open(): void
    {
        $this->quietLiveOpenOrders();
        $waiters = [$this->waiter('Maria'), $this->waiter('Nikos'), $this->waiter('Eleni')];
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $this->newTable('First'),
            'adults' => 2, 'waiter' => $waiters[0], 'lines' => [['unit' => 10.0]]]);

        $small = new QueryLog($this->em);
        $smallPanel = (new ReportService($small->em()->getConnection()))->openTables(null);

        for ($i = 0; $i < 40; $i++) {
            $this->seed(['at' => '2026-02-17 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00',
                'status' => 'OPEN', 'table' => $this->newTable('T' . $i), 'adults' => 2,
                'waiter' => $waiters[$i % 3], 'lines' => [['unit' => 3.5, 'quantity' => 2]]]);
        }

        $large = new QueryLog($this->em);
        $largePanel = (new ReportService($large->em()->getConnection()))->openTables(null);

        $this->assertSame(1, $smallPanel['count']);
        $this->assertSame(41, $largePanel['count']);
        $this->assertCount(41, $largePanel['rows']);
        $this->assertCount(1, $small->sql, $small->dump());
        $this->assertCount(1, $large->sql, $large->dump());
    }


    // ---------------------------------------------------------------- the per-waiter view

    /**
     * Spec 1.3's hard requirement: **the overview and the per-waiter view must agree.** The team figure a waiter
     * is measured against is the same number the overview's KPI shows for the same period and the same filters.
     *
     * The two sides are reached independently -- the overview's cards come from `headlineFigures()` and
     * `cancelledFigures()`, two passes over `orders`, while the team comes from the waiter pass's own rows summed
     * -- so this compares two implementations and not one expression with itself. Every order below is keyed to
     * somebody, which is the condition under which the two populations are the same set; the test below this one
     * is the other half, where they are not.
     *
     * The literals are here too, so it cannot pass by two wrong implementations agreeing.
     */
    public function test_the_team_figures_are_the_overviews_own_kpis(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1, 'waiter' => $maria,
            'lines' => [['unit' => 100.0, 'cancellations' => 1]]]);
        // A table of hers that only drank: her table, and nobody's covers.
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'waiter' => $maria,
            'lines' => [['unit' => 20.0, 'drink' => true]]]);
        // A take-away of hers: her sales, and neither her table nor her covers.
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 5, 'waiter' => $maria,
            'lines' => [['unit' => 30.0]]]);
        $this->seed(['at' => '2026-02-17 13:30', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 10.0, 'cancellations' => 1]]]);

        $kpis = $this->overview('today')['kpis'];
        $team = $this->waitersView('today')['selected']['kpis'];

        $this->assertEqualsWithDelta($kpis['sales']['value'], $team['sales']['team'], self::EPSILON);
        $this->assertSame($kpis['tables']['value'], $team['tables']['team']);
        $this->assertSame($kpis['guests']['value'], $team['guests']['team']);
        $this->assertEqualsWithDelta(
            $kpis['tableSales']['value'] / $kpis['tables']['value'],
            $team['perTable']['team'],
            self::EPSILON
        );
        $this->assertEqualsWithDelta(
            $kpis['guestSales']['value'] / $kpis['guests']['value'],
            $team['perGuest']['team'],
            self::EPSILON
        );
        $this->assertEqualsWithDelta($kpis['cancelledAmount']['value'], $team['cancelledAmount']['team'], self::EPSILON);

        // And the numbers themselves: 160.00 over three tables and five covers, 130.00 of it at tables and
        // 110.00 of it at tables that ate.
        $this->assertEqualsWithDelta(160.0, $team['sales']['team'], self::EPSILON);
        $this->assertSame(3, $team['tables']['team']);
        $this->assertSame(5, $team['guests']['team']);
        $this->assertEqualsWithDelta(130.0 / 3, $team['perTable']['team'], self::EPSILON);
        $this->assertEqualsWithDelta(22.0, $team['perGuest']['team'], self::EPSILON);
        $this->assertEqualsWithDelta(110.0, $team['cancelledAmount']['team'], self::EPSILON);

        // The top-level `team` block is what the list's `share` is divided by and what the serializer reads, and
        // it is a different path from `selected.kpis.*.team` -- so it is held to the overview and to the
        // literals itself. Each of its four is a different figure of a different kind (money, count, count,
        // money), so a block that publishes one under another's name is not the same block.
        $block = $this->waitersView('today')['team'];

        $this->assertEqualsWithDelta($kpis['sales']['value'], $block['sales'], self::EPSILON);
        $this->assertSame($kpis['tables']['value'], $block['tables']);
        $this->assertSame($kpis['guests']['value'], $block['guests']);
        $this->assertEqualsWithDelta($kpis['cancelledAmount']['value'], $block['cancelledAmount'], self::EPSILON);
        $this->assertEqualsWithDelta(160.0, $block['sales'], self::EPSILON);
        $this->assertSame(3, $block['tables']);
        $this->assertSame(5, $block['guests']);
        $this->assertEqualsWithDelta(110.0, $block['cancelledAmount'], self::EPSILON);
    }

    /**
     * The six cards of the design's per-waiter row, each as the waiter's own value, the team's, and whether the
     * comparison is a share of the team or a comparison with the team's average (spec 1.3).
     */
    public function test_the_selected_waiters_kpis_carry_their_value_the_teams_and_which_comparison_it_is(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1, 'waiter' => $maria,
            'lines' => [['unit' => 100.0, 'cancellations' => 1]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 4, 'waiter' => $maria,
            'lines' => [['unit' => 20.0, 'drink' => true]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => false, 'adults' => 5, 'waiter' => $maria,
            'lines' => [['unit' => 30.0]]]);
        $this->seed(['at' => '2026-02-17 13:30', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 10.0, 'cancellations' => 1]]]);

        $selected = $this->waitersView('today', $maria->getId())['selected'];
        $kpis = $selected['kpis'];

        $this->assertSame($maria->getId(), $selected['id']);
        $this->assertSame($maria->getFullName(), $selected['name']);
        $this->assertSame(
            ['sales', 'tables', 'guests', 'perTable', 'perGuest', 'cancelledAmount'],
            array_keys($kpis)
        );
        $this->assertSame(
            ['share', 'share', 'share', 'average', 'average', 'share'],
            array_column($kpis, 'kind'),
            'the first three cards read "% of team" and the two ratios read "vs team avg"'
        );
        // Maria: 150.00 over two tables and three covers -- 120.00 of it at tables, 100.00 at tables that ate.
        $this->assertEqualsWithDelta(150.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertSame(2, $kpis['tables']['value']);
        $this->assertSame(3, $kpis['guests']['value']);
        $this->assertEqualsWithDelta(60.0, $kpis['perTable']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(100.0 / 3, $kpis['perGuest']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(100.0, $kpis['cancelledAmount']['value'], self::EPSILON);
        // And Nikos is the other side of every one of them.
        $nikosKpis = $this->waitersView('today', $nikos->getId())['selected']['kpis'];
        $this->assertEqualsWithDelta(10.0, $nikosKpis['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $nikosKpis['perTable']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(5.0, $nikosKpis['perGuest']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $nikosKpis['cancelledAmount']['value'], self::EPSILON);
        // The team is the same team whoever is selected -- it is the figure, not the waiter's view of it.
        $this->assertEqualsWithDelta($kpis['sales']['team'], $nikosKpis['sales']['team'], self::EPSILON);
    }

    /**
     * The team's ratio is the **pooled** one -- team sales over team tables -- and not the mean of the waiters'
     * own ratios. Spec 1.3 says so because the pooled ratio is what makes the agreement above hold: the mean of
     * two waiters' averages is not any figure the overview shows.
     *
     * The fixture is two waiters with **different table counts**, which is the only shape that tells the two
     * apart: 210.00 over three tables is 70.00, where the mean of 100.00 and 10.00 is 55.00.
     */
    public function test_the_teams_ratio_is_pooled_and_not_the_mean_of_the_waiters_own_ratios(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 100.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 3, 'waiter' => $maria,
            'lines' => [['unit' => 100.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 10.0]]]);

        $kpis = $this->waitersView('today', $nikos->getId())['selected']['kpis'];

        $this->assertEqualsWithDelta(100.0, $this->waitersView('today', $maria->getId())['selected']['kpis']['perTable']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $kpis['perTable']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(70.0, $kpis['perTable']['team'], self::EPSILON, 'the mean of their ratios is 55.00');
        // Covers too, and the covers differ between the two waiters as well as the tables: 210.00 over seven
        // covers is 30.00, where the mean of 40.00 and 5.00 is 22.50.
        $this->assertEqualsWithDelta(210.0 / 7, $kpis['perGuest']['team'], self::EPSILON);
        $this->assertEqualsWithDelta(5.0, $kpis['perGuest']['value'], self::EPSILON);
    }

    /**
     * A share is a share of **waiter-attributed** sales, never of `kpis.sales` (spec 1.3). Self-meals and
     * take-away without a waiter are in the total and in no waiter's column, so a "% of team" taken over the
     * total could never reach 100% -- and a percentage that cannot reach 100% is the kind of number that
     * destroys trust in a report.
     *
     * The self-meal below is half the day's money, so the two denominators are 100.00 and 200.00 and the
     * difference is not a rounding: Maria is 90% of the team and 45% of the till.
     */
    public function test_a_share_is_of_waiter_attributed_sales_and_not_of_the_overviews_total(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');
        $cook = $this->waiter('Cook');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 90.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 10.0]]]);
        // The one shape that has no waiter at all: an employee's meal nobody keyed.
        $this->seed(['at' => '2026-02-17 13:00', 'employee' => $cook, 'lines' => [['unit' => 100.0]]]);

        $view = $this->waitersView('today');
        $overview = $this->overview('today');

        $this->assertEqualsWithDelta(200.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(100.0, $view['team']['sales'], self::EPSILON);
        $this->assertLessThan(
            $overview['kpis']['sales']['value'],
            $view['team']['sales'],
            'the denominator is the waiter-attributed total, which this fixture makes smaller'
        );
        // 90 of 100, not 90 of 200.
        $this->assertEqualsWithDelta([0.9, 0.1], array_column($view['list'], 'share'), self::EPSILON);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($view['list'], 'share')), self::EPSILON);
        // The same number, said twice from one variable: the list's denominator and the selected waiter's team.
        $this->assertSame($view['team']['sales'], $view['selected']['kpis']['sales']['team']);
        $this->assertEqualsWithDelta(100.0, $view['selected']['kpis']['sales']['team'], self::EPSILON);
    }

    /** The list is who sold, biggest first, with what each of them sold and their share of the team. */
    public function test_the_list_carries_each_waiters_sales_tables_guests_and_share(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'minors' => 1, 'waiter' => $maria,
            'lines' => [['unit' => 30.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => false, 'adults' => 9, 'waiter' => $maria,
            'lines' => [['unit' => 45.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 4, 'waiter' => $nikos,
            'lines' => [['unit' => 25.0]]]);

        $list = $this->waitersView('today')['list'];

        $this->assertSame(['id', 'name', 'sales', 'tables', 'guests', 'share'], array_keys($list[0]));
        $this->assertSame([$maria->getId(), $nikos->getId()], array_column($list, 'id'));
        $this->assertSame([$maria->getFullName(), $nikos->getFullName()], array_column($list, 'name'));
        $this->assertEqualsWithDelta([75.0, 25.0], array_column($list, 'sales'), self::EPSILON);
        $this->assertSame([1, 1], array_column($list, 'tables'));
        $this->assertSame([3, 4], array_column($list, 'guests'), 'the take-away\'s nine are nobody\'s covers');
        $this->assertEqualsWithDelta([0.75, 0.25], array_column($list, 'share'), self::EPSILON);
    }

    /** With no waiter asked for, the screen opens on the biggest seller (spec 1.4) -- not on the first id. */
    public function test_waiter_id_null_selects_the_top_waiter_by_sales(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        // Maria is keyed first and sells less, so an implementation that took the first row would pick her.
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 12:30', 'table' => true, 'adults' => 2, 'waiter' => $nikos,
            'lines' => [['unit' => 90.0]]]);

        $view = $this->waitersView('today');

        $this->assertSame($nikos->getId(), $view['selected']['id']);
        $this->assertSame($nikos->getFullName(), $view['selected']['name']);
        $this->assertEqualsWithDelta(90.0, $view['selected']['kpis']['sales']['value'], self::EPSILON);
        // And asking for Maria by name gets Maria, so the default above is a choice and not the only answer.
        $this->assertSame($maria->getId(), $this->waitersView('today', $maria->getId())['selected']['id']);
    }

    /**
     * Review Focus 3. A waiter with no sales in the period divides by zero four times over -- their own tables,
     * their own covers, the team's sales for their share, and the pace's three ratios -- and every one of them
     * answers a zero rather than `INF`, `NAN` or a fatal.
     *
     * They are selected by id and they are **not in the list**, which is the state the screen is in when the
     * owner clicks yesterday's top seller and then switches the period to today. The period holds somebody
     * else's orders, so the team is not zero and the zeroes below are the waiter's own.
     */
    public function test_a_waiter_with_no_sales_in_the_period_is_zeroes_and_a_zero_share(): void
    {
        $maria = $this->waiter('Maria');
        $idle = $this->waiter('Idle');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 50.0]]]);
        // The idle waiter did work -- last Tuesday, which is the comparison window and not the period, so a
        // pass that read `in_window OR in_comparison` would answer their 500.00 here.
        $this->seed(['at' => '2026-02-10 12:00', 'paidAt' => '2026-02-10 14:00', 'table' => true, 'adults' => 2,
            'waiter' => $idle, 'lines' => [['unit' => 500.0, 'cancellations' => 1]]]);

        $view = $this->waitersView('today', $idle->getId());
        $selected = $view['selected'];

        $this->assertSame([$maria->getId()], array_column($view['list'], 'id'), 'the idle waiter sold nothing today');
        $this->assertSame($idle->getId(), $selected['id']);
        $this->assertSame($idle->getFullName(), $selected['name'], 'a waiter with no sales still has a name');
        foreach (['sales', 'perTable', 'perGuest', 'cancelledAmount'] as $figure) {
            $this->assertSame(0.0, $selected['kpis'][$figure]['value'], $figure . ' should be a zero, not a NaN');
        }
        $this->assertSame(0, $selected['kpis']['tables']['value']);
        $this->assertSame(0, $selected['kpis']['guests']['value']);
        // The team is measured all the same, so the zeroes above are the waiter and not an empty period.
        $this->assertEqualsWithDelta(50.0, $selected['kpis']['sales']['team'], self::EPSILON);
        $this->assertSame(0.0, $selected['pace']['tableMinutes']['value']);
        $this->assertSame(0, $selected['pace']['tableMinutes']['sampleSize']);
        $this->assertSame(0.0, $selected['pace']['itemsPerGuest']['value']);
        $this->assertSame(0.0, $selected['pace']['drinksShare']['value']);
        $this->assertSame([], $selected['categories']);
        $this->assertSame([], $selected['cancellations']['rows']);
        // Their hours are the period's hours, every one of them a zero bar -- the design's "Not on shift".
        $this->assertSame([5, 6, 7, 8, 9, 10, 11, 12, 13, 14], array_column($selected['hours'], 'hour'));
        $this->assertSame([0.0], array_values(array_unique(array_column($selected['hours'], 'sales'))));
    }

    /**
     * And the other zero: a team that sold nothing at all. Every line of the period is complimentary -- 14,867
     * modern entries carry `menu_item_price = 0` and spec 0.1.1 says they are genuinely free -- so the share's
     * denominator is 0.00 and so is the drinks share's.
     */
    public function test_a_team_that_sold_nothing_divides_no_share_by_zero(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 0.0, 'quantity' => 3]]]);

        $view = $this->waitersView('today');

        $this->assertSame(0.0, $view['team']['sales']);
        $this->assertSame([0.0], array_column($view['list'], 'share'));
        $this->assertSame(0.0, $view['selected']['kpis']['perTable']['value']);
        $this->assertSame(0.0, $view['selected']['kpis']['perTable']['team']);
        $this->assertSame(0.0, $view['selected']['pace']['drinksShare']['value']);
        $this->assertSame(0.0, $view['selected']['pace']['drinksShare']['team']);
        // The orders are real, though: three free items for two guests.
        $this->assertSame(1, $view['selected']['kpis']['tables']['value']);
        $this->assertEqualsWithDelta(1.5, $view['selected']['pace']['itemsPerGuest']['value'], self::EPSILON);
    }

    /**
     * The three pace figures spec 0.2 keeps: average table time, items per guest and drinks share of sales.
     * ("First order after seating", the fourth, is cut -- nothing records a seating time and an order is the
     * first thing that happens to a table.)
     *
     * **Average table time is a sample** (spec 1.3): 1,884 orders have no `paid_at`, so the figure covers only
     * the tables it could measure and carries how many that was. Maria has four tables here and three of them
     * are in it -- the fourth was never paid -- and her take-away is in neither, because a take-away is not a
     * table.
     *
     * The team figures are pooled like the KPI ratios: 75 minutes over four measured tables, where the mean of
     * the two waiters' own averages is 90.
     */
    public function test_the_pace_is_table_time_items_per_guest_and_the_drinks_share_each_against_the_team(): void
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        // 90 minutes, four items (three food and a drink) for four covers.
        $this->seed(['at' => '2026-02-17 12:00', 'paidAt' => '2026-02-17 13:30', 'table' => true, 'adults' => 2,
            'minors' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 10.0, 'quantity' => 3], ['unit' => 10.0, 'drink' => true]]]);
        // 30 minutes, two items for one cover.
        $this->seed(['at' => '2026-02-17 13:00', 'paidAt' => '2026-02-17 13:30', 'table' => true, 'adults' => 1,
            'waiter' => $maria, 'lines' => [['unit' => 5.0, 'quantity' => 2]]]);
        // A table of hers that was never paid: in her tables, in her items, and in no average time.
        $this->seed(['at' => '2026-02-17 14:00', 'paidAt' => null, 'table' => true, 'adults' => 3,
            'waiter' => $maria, 'lines' => [['unit' => 25.0]]]);
        // A take-away of hers, paid in ten minutes: not a table, so not a table time -- and its drink is
        // nonetheless a drink she sold.
        $this->seed(['at' => '2026-02-17 12:00', 'paidAt' => '2026-02-17 12:10', 'table' => false,
            'waiter' => $maria, 'lines' => [['unit' => 15.0, 'drink' => true]]]);
        // An hour at a table of hers that only drank: her table and her table time, and nobody's covers -- so
        // its two items are in neither half of her items per guest, where a numerator counted over the tables
        // rather than over the covers would hold them against a denominator that does not.
        $this->seed(['at' => '2026-02-17 11:00', 'paidAt' => '2026-02-17 12:00', 'table' => true, 'adults' => 5,
            'waiter' => $maria, 'lines' => [['unit' => 5.0, 'quantity' => 2, 'drink' => true]]]);
        // Nikos: one table, two hours, two items for two covers, one of them a drink -- so the team's drinks
        // are not the selected waiter's drinks.
        $this->seed(['at' => '2026-02-17 10:00', 'paidAt' => '2026-02-17 12:00', 'table' => true, 'adults' => 2,
            'waiter' => $nikos, 'lines' => [['unit' => 20.0], ['unit' => 5.0, 'drink' => true]]]);

        // Nobody's table: no waiter, five hours from opening to paying, four covers and thirty items of food and
        // drink. Every team figure below would move if it were counted -- the table time, the items per guest
        // and the drinks share -- so the literals hold only while the team is the waiter-attributed team
        // every other pass of the report uses.
        $this->seed(['at' => '2026-02-17 09:00', 'paidAt' => '2026-02-17 14:00', 'table' => true, 'adults' => 4,
            'waiter' => null,
            'lines' => [['unit' => 40.0, 'quantity' => 20], ['unit' => 20.0, 'quantity' => 10, 'drink' => true]]]);

        $pace = $this->waitersView('today', $maria->getId())['selected']['pace'];

        $this->assertSame(
            ['tableMinutes', 'itemsPerGuest', 'drinksShare'],
            array_keys($pace),
            'the fourth pace metric, "first order after seating", is cut (spec 0.2)'
        );
        // 90, 30 and 60 minutes averaged, over the three tables of four it could be measured over.
        $this->assertEqualsWithDelta(60.0, $pace['tableMinutes']['value'], self::EPSILON);
        $this->assertSame(3, $pace['tableMinutes']['sampleSize']);
        $this->assertSame(4, $this->waitersView('today', $maria->getId())['selected']['kpis']['tables']['value']);
        $this->assertEqualsWithDelta(75.0, $pace['tableMinutes']['team'], self::EPSILON, 'pooled: the mean is 90');
        $this->assertSame(4, $pace['tableMinutes']['teamSampleSize']);
        // Seven items over eight covers: the covers rule's own population, so the drinks-only table's two
        // items and the take-away's one are in neither half of the ratio.
        $this->assertEqualsWithDelta(0.875, $pace['itemsPerGuest']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(0.9, $pace['itemsPerGuest']['team'], self::EPSILON);
        // 35.00 of drink in 100.00 of her own lines; 40.00 in 125.00 of the team's.
        $this->assertEqualsWithDelta(0.35, $pace['drinksShare']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(0.32, $pace['drinksShare']['team'], self::EPSILON);
        // Nikos is the other side of all three.
        $nikosPace = $this->waitersView('today', $nikos->getId())['selected']['pace'];
        $this->assertEqualsWithDelta(120.0, $nikosPace['tableMinutes']['value'], self::EPSILON);
        $this->assertSame(1, $nikosPace['tableMinutes']['sampleSize']);
        $this->assertEqualsWithDelta(1.0, $nikosPace['itemsPerGuest']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(0.2, $nikosPace['drinksShare']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(75.0, $nikosPace['tableMinutes']['team'], self::EPSILON);
        $this->assertEqualsWithDelta(0.32, $nikosPace['drinksShare']['team'], self::EPSILON, 'one team, either way');
    }

    /**
     * The selected waiter's panels are **theirs**: the hours they sold in, the sections they sold from, the
     * cancellations off their orders and the tables of theirs that are open right now.
     *
     * The other waiter's orders are seeded **inside the period**, so a pass that forgot the waiter filter would
     * show them here rather than being invisible either way.
     */
    public function test_the_selected_waiters_panels_hold_their_own_orders_and_nobody_elses(): void
    {
        $this->quietLiveOpenOrders();
        $grill = $this->sectionItem('Grill');
        $cellar = $this->sectionItem('Cellar');
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria, 'lines' => [
            ['unit' => 10.0, 'item' => $grill, 'cancellations' => 1, 'reason' => 'λαθος'],
        ]]);
        $this->seed(['at' => '2026-02-17 13:00', 'table' => true, 'adults' => 5, 'waiter' => $nikos, 'lines' => [
            ['unit' => 400.0, 'item' => $cellar, 'cancellations' => 2, 'reason' => 'ακυρο'],
        ]]);
        $this->seed(['at' => '2026-02-17 13:30', 'status' => 'OPEN', 'table' => $this->newTable('Hers'),
            'adults' => 3, 'waiter' => $maria, 'lines' => [['unit' => 20.0, 'item' => $grill]]]);
        $this->seed(['at' => '2026-02-17 13:40', 'status' => 'OPEN', 'table' => $this->newTable('His'),
            'adults' => 4, 'waiter' => $nikos, 'lines' => [['unit' => 50.0, 'item' => $cellar]]]);

        $selected = $this->waitersView('today', $maria->getId())['selected'];
        $hours = [];
        foreach ($selected['hours'] as $bucket) {
            $hours[$bucket['hour']] = $bucket;
        }

        $this->assertEqualsWithDelta(10.0, $hours[12]['sales'], self::EPSILON);
        $this->assertEqualsWithDelta(20.0, $hours[13]['sales'], self::EPSILON, 'her open table is her money too');
        $this->assertSame(1, $hours[13]['tables']);
        $this->assertSame([$this->sectionName($grill)], array_column($selected['categories'], 'name'));
        $this->assertEqualsWithDelta([30.0], array_column($selected['categories'], 'sales'), self::EPSILON);
        $this->assertEqualsWithDelta([1.0], array_column($selected['categories'], 'share'), self::EPSILON);
        $this->assertSame([['reason' => 'λαθος', 'count' => 1]], $selected['cancellations']['reasons']);
        $this->assertEqualsWithDelta([10.0], array_column($selected['cancellations']['rows'], 'amount'), self::EPSILON);
        $this->assertSame(1, $selected['openTables']['count']);
        $this->assertStringStartsWith('Hers', $selected['openTables']['rows'][0]['table']);
        $this->assertEqualsWithDelta(20.0, $selected['openTables']['total'], self::EPSILON);

        // The overview sees both, which is what makes every assertion above a filter.
        $overview = $this->overview('today');
        $this->assertCount(2, $overview['categories']);
        $this->assertCount(3, $overview['cancellations']['rows']);
        $this->assertSame(2, $overview['openTables']['count']);
        $this->assertEqualsWithDelta(480.0, $overview['kpis']['sales']['value'], self::EPSILON);
    }

    /**
     * Every pass of this view measures the period and **not** the comparison window beside it -- the leak
     * direction, which the first round of these tests could not see because every window test placed its
     * out-of-period order outside *both* windows.
     *
     * The order below is in the comparison window, where it is doing real work (it is what the overview's delta
     * is measured against), and it is the selected waiter's own, in a different hour, a different section, with
     * its own cancellation reason and a paid-at two hours later. Every figure it would move is asserted.
     */
    public function test_the_per_waiter_view_measures_the_period_and_not_the_comparison_window(): void
    {
        $grill = $this->sectionItem('Grill');
        $maria = $this->waiter('Maria');

        $this->seed(['at' => '2026-02-17 12:00', 'paidAt' => '2026-02-17 12:30', 'table' => true, 'adults' => 2,
            'waiter' => $maria, 'lines' => [['unit' => 10.0, 'cancellations' => 1, 'reason' => 'λαθος']]]);
        // Last Tuesday at 10:00, inside the comparison window (2026-02-10 05:00 -> 14:30).
        $this->seed(['at' => '2026-02-10 10:00', 'paidAt' => '2026-02-10 12:00', 'table' => true, 'adults' => 8,
            'waiter' => $maria, 'lines' => [
                ['unit' => 400.0, 'item' => $grill, 'quantity' => 7, 'cancellations' => 2, 'reason' => 'ακυρο'],
                ['unit' => 90.0, 'drink' => true],
            ]]);

        $view = $this->waitersView('today', $maria->getId());
        $selected = $view['selected'];
        $hours = [];
        foreach ($selected['hours'] as $bucket) {
            $hours[$bucket['hour']] = $bucket;
        }

        // The comparison window really holds it, measured by the overview.
        $this->assertEqualsWithDelta(2890.0, $this->overview('today')['kpis']['sales']['comparison'], self::EPSILON);

        $this->assertEqualsWithDelta(10.0, $view['team']['sales'], self::EPSILON);
        $this->assertEqualsWithDelta([10.0], array_column($view['list'], 'sales'), self::EPSILON);
        $this->assertSame([1], array_column($view['list'], 'tables'));
        $this->assertEqualsWithDelta(10.0, $selected['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $selected['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(30.0, $selected['pace']['tableMinutes']['value'], self::EPSILON);
        $this->assertSame(1, $selected['pace']['tableMinutes']['sampleSize']);
        $this->assertEqualsWithDelta(0.5, $selected['pace']['itemsPerGuest']['value'], self::EPSILON);
        $this->assertSame(0.0, $selected['pace']['drinksShare']['value']);
        $this->assertSame([$this->sectionName($this->food())], array_column($selected['categories'], 'name'));
        $this->assertCount(1, $selected['cancellations']['rows']);
        $this->assertSame([['reason' => 'λαθος', 'count' => 1]], $selected['cancellations']['reasons']);
        $this->assertEqualsWithDelta(0.0, $hours[10]['sales'], self::EPSILON, 'last Tuesday\'s ten o\'clock');
    }

    /**
     * The menu chip reaches every pass of this view too, or the per-waiter screen reports a different restaurant
     * from the overview beside it. The order the chip must drop is the selected waiter's own and sits **inside
     * the period**, so no assertion here is true either way.
     */
    public function test_the_per_waiter_view_obeys_the_menu_filter(): void
    {
        $this->quietLiveOpenOrders();
        $other = $this->otherMenuItem();
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');

        $this->seed(['at' => '2026-02-17 12:00', 'paidAt' => '2026-02-17 12:30', 'table' => true, 'adults' => 2,
            'waiter' => $maria, 'lines' => [['unit' => 10.0, 'cancellations' => 1, 'reason' => 'λαθος']]]);
        // Hers, today, in the other menu, and two hours at the table: her sample size moves if the filter leaks.
        $this->seed(['at' => '2026-02-17 13:00', 'paidAt' => '2026-02-17 15:00', 'table' => true, 'adults' => 4,
            'waiter' => $maria, 'lines' => [
                ['unit' => 400.0, 'item' => $other, 'cancellations' => 1, 'reason' => 'ακυρο'],
            ]]);
        $this->seed(['at' => '2026-02-17 13:30', 'table' => true, 'adults' => 3, 'waiter' => $nikos,
            'lines' => [['unit' => 50.0, 'item' => $other]]]);

        $menuId = $this->food()->getMenuSection()->getMenu()->getId();
        $view = $this->waitersFor($this->period('today'), $maria->getId(), $menuId);
        $all = $this->waitersView('today', $maria->getId());

        $this->assertEqualsWithDelta(10.0, $view['team']['sales'], self::EPSILON);
        $this->assertSame([$maria->getId()], array_column($view['list'], 'id'), 'Nikos sold in the other menu only');
        $this->assertEqualsWithDelta([1.0], array_column($view['list'], 'share'), self::EPSILON);
        $this->assertEqualsWithDelta(10.0, $view['selected']['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(1, $view['selected']['kpis']['tables']['value']);
        $this->assertEqualsWithDelta(10.0, $view['selected']['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(30.0, $view['selected']['pace']['tableMinutes']['value'], self::EPSILON);
        $this->assertSame(1, $view['selected']['pace']['tableMinutes']['sampleSize']);
        $this->assertSame([$this->sectionName($this->food())], array_column($view['selected']['categories'], 'name'));
        $this->assertCount(1, $view['selected']['cancellations']['rows']);

        // Unfiltered, all of it is hers -- which is what the assertions above are a filter on.
        $this->assertEqualsWithDelta(460.0, $all['team']['sales'], self::EPSILON);
        $this->assertEqualsWithDelta(410.0, $all['selected']['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(2, $all['selected']['pace']['tableMinutes']['sampleSize']);
        $this->assertCount(2, $all['selected']['cancellations']['rows']);
        $this->assertCount(2, $all['selected']['categories']);
    }

    /**
     * A waiter whose `users` row has been deleted is a waiter all the same: `orders.user_id` carries no foreign
     * key and 14,812 orders point at a row that is gone (spec 0.1, and Task 4's own Critical fix). They keep
     * their place in the list, their money, and their own view when selected -- nameless, because the empty
     * string is what "the person who keyed this has been deleted" looks like and a label for it is copy.
     */
    public function test_a_deleted_waiter_is_listed_and_can_be_selected(): void
    {
        $maria = $this->waiter('Maria');
        $ghost = $this->waiter('Ghost');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2026-02-17 13:00', 'paidAt' => '2026-02-17 14:00', 'table' => true, 'adults' => 4,
            'waiter' => $ghost, 'lines' => [['unit' => 1701.6, 'cancellations' => 1]]]);
        $ghostId = $ghost->getId();
        $this->forgetUser($ghost);

        $view = $this->waitersView('today', $ghostId);

        $this->assertSame([$ghostId, $maria->getId()], array_column($view['list'], 'id'));
        $this->assertSame(['', $maria->getFullName()], array_column($view['list'], 'name'));
        $this->assertEqualsWithDelta([1701.6, 10.0], array_column($view['list'], 'sales'), self::EPSILON);
        $this->assertSame($ghostId, $view['selected']['id']);
        $this->assertSame('', $view['selected']['name']);
        $this->assertEqualsWithDelta(1701.6, $view['selected']['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(1701.6, $view['selected']['kpis']['cancelledAmount']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(60.0, $view['selected']['pace']['tableMinutes']['value'], self::EPSILON);
        $this->assertSame(1, $view['selected']['kpis']['tables']['value']);
        $this->assertEqualsWithDelta(1701.6 / 1711.6, $view['selected']['kpis']['sales']['value'] / $view['team']['sales'], self::EPSILON);

        // Selected by default they would be too, being the top seller -- and the deleted row is why that works
        // at all: an inner join to `users` would drop them, their money and the day's biggest number.
        $this->assertSame($ghostId, $this->waitersView('today')['selected']['id']);
        $this->assertEqualsWithDelta(1711.6, $this->waitersView('today')['team']['sales'], self::EPSILON);
    }

    /**
     * A waiter asked for by an id nothing in this database has ever used -- a stale bookmark -- is the same
     * answer as a waiter with no sales: zeroes, no name, and the team measured beside them. Task 7 validates the
     * id's shape; what it cannot do is tell a deleted waiter from one who never existed, because
     * `orders.user_id` has no foreign key and neither can.
     */
    public function test_a_waiter_id_nothing_has_ever_used_answers_zeroes_rather_than_nothing(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $maria,
            'lines' => [['unit' => 40.0]]]);
        $unused = (int) $this->em->getConnection()->fetchOne('SELECT max(id) + 1000 FROM users');

        $selected = $this->waitersView('today', $unused)['selected'];

        $this->assertSame($unused, $selected['id']);
        $this->assertSame('', $selected['name']);
        $this->assertSame(0.0, $selected['kpis']['sales']['value']);
        $this->assertEqualsWithDelta(40.0, $selected['kpis']['sales']['team'], self::EPSILON);
        $this->assertSame(0, $selected['pace']['tableMinutes']['sampleSize']);
        $this->assertSame(1, $selected['pace']['tableMinutes']['teamSampleSize']);
    }

    /** A period nobody sold in has an empty list and nothing selected -- the common case on this install. */
    public function test_a_period_with_no_waiters_has_an_empty_list_and_nothing_selected(): void
    {
        // Sales in the period, and not one of them keyed to anybody.
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'lines' => [['unit' => 10.0]]]);
        // And a waiter's order yesterday, so the emptiness is the window rather than an empty database.
        $this->seed(['at' => '2026-02-16 12:00', 'table' => true, 'adults' => 2, 'waiter' => $this->waiter('Maria'),
            'lines' => [['unit' => 70.0]]]);

        $log = new QueryLog($this->em);
        $view = (new ReportService($log->em()->getConnection()))->waiters($this->period('today'), null, null);

        $this->assertSame([], $view['list']);
        $this->assertNull($view['selected']);
        $this->assertSame(['sales' => 0.0, 'tables' => 0, 'guests' => 0, 'cancelledAmount' => 0.0], $view['team']);
        // One statement: there is nobody to ask a second question about.
        $this->assertCount(1, $log->sql, $log->dump());
        $this->assertCount(1, $this->waitersView('yesterday')['list']);
    }

    /**
     * A far-past period with no order in it goes through the ordinary queries (there is no cut-off since 2026-12-09)
     * and answers a well-formed view: the selected waiter's zeroes, their name, and their live open tables, because
     * an open table is owed money today whatever period the control is set to.
     */
    public function test_an_empty_far_past_period_answers_the_selected_waiter_zeroes_and_their_live_tables(): void
    {
        $this->quietLiveOpenOrders();
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => $this->newTable('Hers'),
            'adults' => 3, 'waiter' => $maria, 'lines' => [['unit' => 25.0]]]);
        // Somebody else's open table, so the live panel below is hers and not the house's.
        $this->seed(['at' => '2026-02-17 12:10', 'status' => 'OPEN', 'table' => $this->newTable('His'),
            'adults' => 2, 'waiter' => $this->waiter('Nikos'), 'lines' => [['unit' => 70.0]]]);
        $period = ReportPeriod::for('custom', '2019-08-01', '2019-08-31', $this->now());

        $view = $this->waitersFor($period, $maria->getId());

        $this->assertSame([], $view['list']);
        $this->assertSame(['sales' => 0.0, 'tables' => 0, 'guests' => 0, 'cancelledAmount' => 0.0], $view['team']);
        $this->assertSame($maria->getFullName(), $view['selected']['name']);
        $this->assertSame(0.0, $view['selected']['kpis']['sales']['value']);
        $this->assertSame(0.0, $view['selected']['kpis']['sales']['team']);
        foreach ($view['selected']['hours'] as $bucket) {
            $this->assertSame(0, $bucket['sales'] <=> 0, json_encode($bucket));
        }
        $this->assertSame([], $view['selected']['categories']);
        $this->assertSame([], $view['selected']['cancellations']['rows']);
        $this->assertSame(0, $view['selected']['pace']['tableMinutes']['sampleSize']);
        $this->assertSame(1, $view['selected']['openTables']['count']);
        $this->assertStringStartsWith('Hers', $view['selected']['openTables']['rows'][0]['table']);
        $this->assertEqualsWithDelta(25.0, $view['selected']['openTables']['total'], self::EPSILON);

        // With nobody selected and nobody who sold, there is nobody to show.
        $this->assertNull($this->waitersFor($period, null)['selected']);
    }

    /**
     * Six statements -- the waiter totals, the pace, the hours, the categories, the cancellation list and the
     * live open tables -- whatever the period holds. `ReportSql::orderTotal()` nests a correlated subquery
     * inside a correlated subquery, so a figure computed per waiter or per hour is spec 0's "month view that
     * takes ten seconds".
     *
     * Measured over one order and then over forty-one, three waiters and two sections: a per-row query would
     * show up as the count moving between the two.
     */
    public function test_the_per_waiter_view_costs_six_queries_whatever_the_period_holds(): void
    {
        $waiters = [$this->waiter('Maria'), $this->waiter('Nikos'), $this->waiter('Eleni')];
        $second = $this->sectionItem('Grill');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $waiters[0],
            'lines' => [['unit' => 10.0, 'cancellations' => 1]]]);

        $small = new QueryLog($this->em);
        $smallView = (new ReportService($small->em()->getConnection()))->waiters($this->period('week'), null, null);

        for ($i = 0; $i < 40; $i++) {
            $this->seed(['at' => '2026-02-16 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00',
                'table' => true, 'adults' => 2, 'waiter' => $waiters[$i % 3],
                'lines' => [['unit' => 3.5, 'quantity' => 2, 'cancellations' => 1,
                    'item' => $i % 2 === 0 ? $second : null, 'reason' => 'reason ' . $i]]]);
        }

        $large = new QueryLog($this->em);
        $largeView = (new ReportService($large->em()->getConnection()))->waiters($this->period('week'), null, null);

        $this->assertCount(1, $smallView['list']);
        $this->assertCount(3, $largeView['list']);
        $this->assertEqualsWithDelta(290.0, $largeView['team']['sales'], self::EPSILON);
        $this->assertCount(2, $largeView['selected']['categories']);
        $this->assertCount(6, $small->sql, $small->dump());
        $this->assertCount(6, $large->sql, $large->dump());
        $this->assertSame(
            [],
            array_values(array_filter($large->sql, static fn(string $sql): bool => !str_starts_with(ltrim($sql), 'WITH'))),
            'a report only reads: ' . $large->dump()
        );
    }

    // ---------------------------------------------------------------- no cut-off (removed 2026-12-09)

    /**
     * A far-past period with no order in it is computed by the ordinary queries and answers a well-formed payload
     * of zeroes and empty lists -- no division by zero, no `null` where a number belongs -- across every pass.
     */
    public function test_an_empty_far_past_period_answers_a_well_formed_zero_payload(): void
    {
        $this->quietLiveOpenOrders();
        $this->seed(['at' => '2026-02-17 12:00', 'status' => 'OPEN', 'table' => true, 'adults' => 3,
            'lines' => [['unit' => 10.0]]]);

        $log = new QueryLog($this->em);
        $service = new ReportService($log->em()->getConnection());
        $period = ReportPeriod::for('custom', '2019-03-01', '2019-03-31', $this->now());
        $overview = $service->overview($period, null);

        foreach ($overview['hours'] as $bucket) {
            $this->assertSame(0, $bucket['sales'] <=> 0, json_encode($bucket));
        }
        $this->assertSame([], $overview['categories']);
        $this->assertSame([], $overview['waiters']);
        $this->assertSame(['rows' => [], 'reasons' => [], 'otherCount' => 0], $overview['cancellations']);
        foreach ($overview['kpis'] as $name => $figure) {
            $this->assertSame(0, $figure['value'] <=> 0, sprintf('%s should be zero', $name));
            $this->assertNull($figure['comparison'], sprintf('%s should have nothing to compare with', $name));
        }
        // The live panel answers whatever the period.
        $this->assertSame(1, $overview['openTables']['count']);
        $this->assertSame(3, $overview['openTables']['guests']);
        // The ordinary path ran: the same seven statements as any other period.
        $this->assertCount(7, $log->sql, $log->dump());

        $this->assertSame([], $service->topItems($period));
        $this->assertSame(['orders' => 0, 'atTable' => 0, 'takeAway' => 0], $service->orderCounts($period));
        $this->assertSame([], iterator_to_array($service->orderRows($period), false));
        $waiters = $service->waiters($period);
        $this->assertSame([], $waiters['list']);
        $this->assertNull($waiters['selected']);

        // A dated period whose window and comparison both fall in the empty era: zero values and no comparison
        // (the comparison day held no order), never a percentage of nothing.
        $today = ReportPeriod::for('today', null, null, new DateTimeImmutable('2019-03-12 14:00', new DateTimeZone('Europe/Athens')));
        $this->assertNotNull($today->comparisonStart);
        foreach ($service->overview($today, null)['kpis'] as $name => $figure) {
            $this->assertSame(0, $figure['value'] <=> 0, sprintf('%s should be zero', $name));
            $this->assertNull($figure['comparison'], $name);
        }
    }

    /** An order from before 2024 is reported like any other: there is no era it cannot be priced in. */
    public function test_an_order_before_2024_is_reported(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed(['at' => '2019-08-15 12:00', 'table' => true, 'adults' => 4, 'waiter' => $maria,
            'lines' => [['unit' => 10.0]]]);
        $period = ReportPeriod::for('custom', '2019-08-01', '2019-08-31', $this->now());

        $overview = $this->overviewFor($period);
        $this->assertEqualsWithDelta(10.0, $overview['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(1, $overview['kpis']['tables']['value']);
        $this->assertSame(4, $overview['kpis']['guests']['value']);
        $this->assertCount(1, $overview['waiters']);

        $view = $this->waitersFor($period, null);
        $this->assertSame($maria->getId(), $view['selected']['id']);
        $this->assertEqualsWithDelta(10.0, $view['team']['sales'], self::EPSILON);

        $rows = iterator_to_array((new ReportService($this->em->getConnection()))->orderRows($period), false);
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(10.0, $rows[0]['total'], self::EPSILON);
    }

    /** A range across new year 2024 is reported whole: nothing is clipped. */
    public function test_a_range_across_new_year_2024_reports_both_sides(): void
    {
        // The live data has no order between 2023-11-06 and 2024-05-15 (the winter closure), so the two seeds are
        // the whole range.
        $this->seed(['at' => '2023-12-20 12:00', 'lines' => [['unit' => 10.0]]]);
        $this->seed(['at' => '2024-01-05 12:00', 'lines' => [['unit' => 7.0]]]);

        $overview = $this->overviewFor(ReportPeriod::for('custom', '2023-12-01', '2024-01-31', $this->now()));

        $this->assertEqualsWithDelta(17.0, $overview['kpis']['sales']['value'], self::EPSILON);
    }

    /**
     * The 2023 season, converted to the current price format by `migrations/convert_2023_orders_to_current_format.php`,
     * reports real money. Skipped on a database that holds no July 2023 order; on one that does, a zero here means
     * the conversion has not run.
     */
    public function test_the_converted_2023_season_reports_non_zero_sales(): void
    {
        $orders = (int) $this->em->getConnection()->fetchOne(
            "SELECT count(*) FROM orders WHERE created_at >= '2023-07-01' AND created_at < '2023-08-01' AND cancelled_at IS NULL"
        );
        if ($orders === 0) {
            $this->markTestSkipped('no July 2023 orders in this database');
        }

        $overview = $this->overviewFor(ReportPeriod::for('custom', '2023-07-01', '2023-07-31', $this->now()));

        $this->assertGreaterThan(0.0, $overview['kpis']['sales']['value']);
    }

    // ---------------------------------------------------------------- cost

    /**
     * Seven statements -- the figures, the hours, the cancelled total, the categories, the waiters, the
     * cancellation list and the live open tables -- however many orders the period holds. `ReportSql::orderTotal()` nests a correlated
     * subquery inside a correlated subquery, so a figure computed per order, or a panel that asks one question
     * per waiter or per section, is the failure mode spec 0 names as an anti-goal ("a month view that takes ten
     * seconds").
     *
     * The second measurement runs over forty-one orders, three waiters and two sections: a per-row query would
     * show up as the count moving between the two.
     */
    public function test_the_overview_costs_seven_queries_whatever_the_period_holds(): void
    {
        $waiters = [$this->waiter('Maria'), $this->waiter('Nikos'), $this->waiter('Eleni')];
        $second = $this->sectionItem('Grill');
        $this->seed(['at' => '2026-02-17 12:00', 'table' => true, 'adults' => 2, 'waiter' => $waiters[0], 'lines' => [
            ['unit' => 10.0, 'cancellations' => 1],
        ]]);

        $small = new QueryLog($this->em);
        $smallOverview = (new ReportService($small->em()->getConnection()))->overview($this->period('week'), null);

        for ($i = 0; $i < 40; $i++) {
            $this->seed(['at' => '2026-02-16 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00',
                'table' => true, 'adults' => 2, 'waiter' => $waiters[$i % 3],
                'lines' => [['unit' => 3.5, 'quantity' => 2, 'cancellations' => 1,
                    'item' => $i % 2 === 0 ? $second : null, 'reason' => 'reason ' . $i]]]);
        }

        $large = new QueryLog($this->em);
        $largeOverview = (new ReportService($large->em()->getConnection()))->overview($this->period('week'), null);

        $this->assertEqualsWithDelta(10.0, $smallOverview['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(290.0, $largeOverview['kpis']['sales']['value'], self::EPSILON);
        $this->assertCount(3, $largeOverview['waiters']);
        $this->assertCount(2, $largeOverview['categories']);
        $this->assertCount(41, $largeOverview['cancellations']['rows']);
        // Counted over every statement, not `QueryLog::selects()`: these seven read through a CTE, so they
        // begin with WITH and that helper's `SELECT` prefix test does not see them.
        $this->assertCount(7, $small->sql, $small->dump());
        $this->assertCount(7, $large->sql, $large->dump());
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
        foreach (['inWindow', 'inComparison', 'drinksOnly', 'matchesMenu', 'matchesWaiter'] as $predicate) {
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
            ReportPeriod::for('custom', '2019-01-01', '2019-01-31', $this->now()),
            null
        )['categories']);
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

    /** @return array<string, mixed> the whole overview payload */
    private function overview(string $period, ?int $menuId = null): array
    {
        return $this->overviewFor($this->period($period), $menuId);
    }

    private function overviewFor(ReportPeriod $period, ?int $menuId = null): array
    {
        return (new ReportService($this->em->getConnection()))->overview($period, $menuId);
    }

    /** @return array<string, mixed> the whole per-waiter payload */
    private function waitersView(string $period, ?int $waiterId = null, ?int $menuId = null): array
    {
        return $this->waitersFor($this->period($period), $waiterId, $menuId);
    }

    private function waitersFor(ReportPeriod $period, ?int $waiterId = null, ?int $menuId = null): array
    {
        return (new ReportService($this->em->getConnection()))->waiters($period, $menuId, $waiterId);
    }

    /** An instant as the payload spells it: ISO 8601 in the period's own timezone. */
    private function atom(string $at): string
    {
        return (new DateTimeImmutable($at, new DateTimeZone('Europe/Athens')))->format(DATE_ATOM);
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
     * @param array{at: string, paidAt?: ?string, status?: string, table?: bool|Table, adults?: int, minors?: int, waiter?: ?User,
     *     employee?: ?User,
     *     lines: array<array{unit?: float, quantity?: int, weight?: ?int, discount?: float, extras?: float[],
     *     drink?: bool, item?: ?MenuItem, cancellations?: int, reason?: string, reasons?: string[],
     *     cancelledAt?: string}>} $spec
     */
    private function seed(array $spec): Order
    {
        $createdAt = new DateTimeImmutable($spec['at'], new DateTimeZone('Europe/Athens'));

        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($createdAt);
        // `paid_at` is nullable and null on 1,884 orders, which is what makes average table time a sample, so a
        // test can ask for its own (`null` included) rather than inheriting `created_at` and a table time of 0.
        $order->setPaidAt(array_key_exists('paidAt', $spec) && $spec['paidAt'] === null
            ? null
            : new DateTimeImmutable($spec['paidAt'] ?? $spec['at'], new DateTimeZone('Europe/Athens')));
        $order->setStatus($spec['status'] ?? 'PAID');
        $order->setAdults($spec['adults'] ?? 0);
        $order->setMinors($spec['minors'] ?? 0);
        $order->setNotes('');
        $table = $spec['table'] ?? false;
        $order->setTable($table instanceof Table ? $table : ($table ? $this->table() : null));
        $order->setWaiter($spec['waiter'] ?? null);
        // The self-meal: an employee and no waiter, which is how 2,666 orders in this database are shaped.
        $order->setEmployee($spec['employee'] ?? null);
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

            // A reason is free text, one per cancellation row, and the list publishes it verbatim -- so a test
            // about the reasons spells every one of them out in `reasons`, and one that only needs a number of
            // cancellations asks for `cancellations` and gets the same reason on each.
            $reasons = $line['reasons']
                ?? array_fill(0, $line['cancellations'] ?? 0, $line['reason'] ?? 'λαθος');

            $cancellations = [];
            foreach ($reasons as $reason) {
                $cancellation = new OrderEntryCancellation();
                $cancellation->setOrderEntry($entry);
                $cancellation->setCancellationReason($reason);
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

    /** An item in a second section of the **same** menu, so the categories panel has more than one row. */
    private function sectionItem(string $name): MenuItem
    {
        $suffix = $this->suffix();
        $section = MenuEntitiesTest::makeSection($this->em, $this->section()->getMenu(), $name . ' ' . $suffix);
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item ' . $suffix);
        $this->em->flush();

        return $item;
    }

    /** The name the payload publishes for a section or an item: the default language's translation. */
    private function sectionName(MenuItem $item): string
    {
        return $item->getMenuSection()->getTranslation($this->defaultLanguage()->getIsoCode())->getName();
    }

    private function itemName(MenuItem $item): string
    {
        return $item->getTranslation($this->defaultLanguage()->getIsoCode())->getName();
    }

    private function waiter(string $name): User
    {
        $suffix = $this->suffix();

        return StaffEntitiesTest::makeUser($this->em, $name . ' ' . $suffix, 'report-' . $suffix . '@example.test');
    }

    /**
     * Delete a waiter's `users` row and leave their orders pointing at it, which is the state 14,812 orders in
     * this database are actually in: `orders.user_id` carries no foreign key, so nothing stopped it.
     *
     * By hand, because this is not something the application can do: the Staff page has no delete, so the rows
     * were removed by whoever removed them, and Doctrine would refuse to orphan a reference it believes in.
     */
    private function forgetUser(User $user): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE id = :id', ['id' => $user->getId()]);
        $this->em->detach($user);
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


    /** @return array<string, mixed> the live panel, with `$now` as `Y-m-d H:i:s` Athens time or the clock if null */
    private function openTables(?int $waiterId = null, ?string $now = null): array
    {
        return (new ReportService($this->em->getConnection()))->openTables(
            $waiterId,
            $now === null ? null : new DateTimeImmutable($now, new DateTimeZone('Europe/Athens'))
        );
    }

    /**
     * Set the install's own open orders aside for the rest of this test (inside the rolled-back transaction).
     *
     * The live panel is the one figure on this screen that has no window to keep a test's own orders apart from
     * the real ones -- this install holds seven open table orders, the oldest from May -- so an assertion on its
     * unfiltered count or total would be about the day the suite happens to run. They are marked paid rather
     * than deleted because `order_entries` points at them.
     */
    private function quietLiveOpenOrders(): void
    {
        $this->em->getConnection()->executeStatement("UPDATE orders SET status = 'PAID' WHERE status = 'OPEN'");
    }

    /** A table of its own, named so a row can be told from another's. */
    private function newTable(string $name): Table
    {
        $table = new Table();
        $table->setName($name . '-' . $this->suffix());
        $table->setPosition(1);
        $table->setIsActive(true);
        $this->em->persist($table);
        $this->em->flush();

        return $table;
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }
}
