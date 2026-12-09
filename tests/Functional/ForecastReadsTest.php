<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\Forecast\ForecastReads;
use Domain\Entities\Order;
use Tests\Support\DatabaseTestCase;
use Tests\Support\ForecastSeed;

/**
 * The Forecast page's raw-SQL reads (spec `2026-12-07-forecast-page-design`, "Backend"). Seeded in 2033, far past the
 * live history (2023-2026), so exact assertions see only the test's own rows.
 */
final class ForecastReadsTest extends DatabaseTestCase
{
    private ForecastReads $reads;
    private ForecastSeed $seed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reads = $this->container->get(ForecastReads::class);
        $this->seed = new ForecastSeed($this->em);
    }

    public function test_series_follows_the_05_00_trading_day(): void
    {
        $food = $this->seed->item($this->seed->section('Grill'), 'Gyros');

        $this->seed->order('2033-06-15 04:59:59', true, 2, [[$food, 1, 5.0]]); // the 14th's night
        $this->seed->order('2033-06-15 05:00:00', true, 3, [[$food, 1, 5.0]]); // the 15th opens
        $this->seed->order('2033-06-16 01:30:00', true, 4, [[$food, 1, 5.0]]); // still the 15th

        $this->assertSame(
            [
                '2033-06-14' => ['covers' => 2, 'orders' => 1],
                '2033-06-15' => ['covers' => 7, 'orders' => 2],
            ],
            $this->reads->dailySeries('2033-06-14', '2033-06-16')
        );
        // The window is inclusive of its trading days and exclusive beyond them.
        $this->assertSame(['2033-06-15' => ['covers' => 7, 'orders' => 2]], $this->reads->dailySeries('2033-06-15', '2033-06-15'));
    }

    public function test_series_drops_cancelled_orders_and_counts_covers_only_for_food_at_a_table(): void
    {
        $section = $this->seed->section('Mixed');
        $food = $this->seed->item($section, 'Gyros');
        $beer = $this->seed->item($section, 'Beer', 4.0, drink: true);

        $this->seed->order('2033-06-15 20:00', true, 2, [[$food, 1, 5.0], [$beer, 2, 4.0]]);           // 2 covers
        $this->seed->order('2033-06-15 20:05', true, 5, [[$beer, 3, 4.0]]);                           // drinks only: 0
        $this->seed->order('2033-06-15 20:10', true, 6, []);                                          // empty: 0
        $this->seed->order('2033-06-15 20:15', false, 3, [[$food, 1, 5.0]]);                          // take-away: 0
        $this->seed->order('2033-06-15 20:20', true, 9, [[$food, 1, 5.0]], '2033-06-15 20:30');        // cancelled: out
        $this->seed->order('2033-06-15 20:25', true, 1, [[$food, 1, 5.0]], minors: 2);                // 3 covers

        $this->assertSame(['2033-06-15' => ['covers' => 5, 'orders' => 5]], $this->reads->dailySeries('2033-06-15', '2033-06-15'));
    }

    public function test_a_pre_2024_window_is_read_as_given(): void
    {
        // There is no history floor (removed 2026-12-09): a read covers exactly the window its caller asks for.
        $food = $this->seed->item($this->seed->section('Old'), 'Gyros');
        $this->seed->order('2019-06-01 20:00', true, 2, [[$food, 3, 5.0]]);

        $this->assertSame(['2019-06-01' => ['covers' => 2, 'orders' => 1]], $this->reads->dailySeries('2019-01-01', '2019-12-31'));
        $this->assertEquals(['2019-06-01' => ['sales' => 15.0, 'takeAway' => 0.0]], $this->reads->dayFigures(['2019-06-01']));
        // A window with nothing in it is empty, not an error.
        $this->assertSame([], $this->reads->dailySeries('2018-01-01', '2018-12-31'));
        $this->assertSame([], $this->reads->dailySeries('2019-12-31', '2019-01-01'));
    }

    public function test_bookings_carry_covers_and_offsets_from_the_trading_day_start(): void
    {
        $this->seed->reservation('2033-06-15 20:00', '2033-06-15 09:00', 2, 1);              // +4 h
        $this->seed->reservation('2033-06-15 21:00', '2033-06-14 22:00', 4);                 // the evening before: -7 h
        $this->seed->reservation('2033-06-16 01:00', '2033-06-15 05:00', 3);                 // after midnight: still the 15th, 0
        $this->seed->reservation('2033-06-15 20:00', '2033-06-15 10:00', 6, 0, 'cancelled'); // out
        $this->seed->reservation('2033-06-15 20:00', '2033-06-15 10:00', 7, 0, 'no_show');   // out
        $this->seed->reservation('2033-06-16 05:00', '2033-06-16 04:00', 2, 0, 'arrived');   // the 16th: -1 h

        $this->assertSame(
            [
                '2033-06-15' => [
                    ['covers' => 4, 'offset' => -25200],
                    ['covers' => 3, 'offset' => 0],
                    ['covers' => 3, 'offset' => 14400],
                ],
                '2033-06-16' => [['covers' => 2, 'offset' => -3600]],
            ],
            $this->reads->bookings('2033-06-15', '2033-06-16')
        );
    }

    public function test_day_and_item_figures_for_the_listed_days_only(): void
    {
        $section = $this->seed->section('Grill');
        $food = $this->seed->item($section, 'Gyros');
        $fish = $this->seed->item($section, 'Fish', 40.0);

        $a = $this->seed->order('2033-06-15 20:00', true, 2, [[$food, 2, 5.0], [$fish, 1, 40.0, 500]]); // 10 + 20
        $this->seed->order('2033-06-15 21:00', false, 0, [[$food, 3, 5.0]]);                            // take-away 15
        $this->seed->order('2033-06-15 22:00', true, 2, [[$food, 9, 5.0]], '2033-06-15 22:10');          // cancelled
        $this->seed->order('2033-06-16 20:00', true, 2, [[$food, 1, 5.0], [$fish, 2, 40.0, 1500]]);      // 5 + 120
        $this->seed->order('2033-06-17 20:00', true, 2, [[$food, 7, 5.0]]);                             // not listed

        $order = $this->em->find(Order::class, $a);
        $this->assertEqualsWithDelta(30.0, $order->getPrice(), 0.001, 'the fixture prices as the entity does');

        $this->assertEquals(
            [
                '2033-06-15' => ['sales' => 45.0, 'takeAway' => 15.0],
                '2033-06-16' => ['sales' => 125.0, 'takeAway' => 0.0],
            ],
            $this->reads->dayFigures(['2033-06-16', '2033-06-15', 'garbage'])
        );
        $this->assertEquals(
            [
                '2033-06-15' => [
                    $food->getId() => ['quantity' => 5, 'grams' => 0, 'money' => 25.0],
                    $fish->getId() => ['quantity' => 1, 'grams' => 500, 'money' => 20.0],
                ],
                '2033-06-16' => [
                    $food->getId() => ['quantity' => 1, 'grams' => 0, 'money' => 5.0],
                    $fish->getId() => ['quantity' => 2, 'grams' => 3000, 'money' => 120.0],
                ],
            ],
            $this->reads->itemFigures(['2033-06-15', '2033-06-16'])
        );
        $this->assertSame([], $this->reads->itemFigures([]));
    }

    public function test_catalogue_lists_active_items_in_the_default_language(): void
    {
        $section = $this->seed->section('Grill');
        $live = $this->seed->item($section, 'Gyros');
        $gone = $this->seed->item($section, 'Old dish', active: false);

        $rows = array_column($this->reads->catalogue(), null, 'id');
        $this->assertArrayHasKey($live->getId(), $rows);
        $this->assertArrayNotHasKey($gone->getId(), $rows);
        $iso = $this->defaultLanguageIso();
        $this->assertSame([
            'id' => $live->getId(),
            'name' => 'Gyros ' . $iso,
            'sectionId' => $section->getId(),
            'sectionName' => 'Grill ' . $iso,
            'menuId' => $section->getMenu()->getId(),
            'sectionPosition' => 1,
        ], $rows[$live->getId()]);
    }
}
