<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Predict;

use Application\Actions\Admin\Api\Predict\ListData;
use Domain\Entities\MenuItem;
use Tests\Support\DatabaseTestCase;
use Tests\Support\ForecastSeed;

/**
 * `ListData::payload()` -- the Forecast page's one builder (spec `2026-12-07-forecast-page-design`, "Backend").
 *
 * The history is seeded in 2033, far past the live data (2023-2026), and "now" is always explicit, so the model sees
 * only these rows. The target D = Wed 2033-06-15; its base days are the three Wednesdays before it:
 *
 *   D-21 2033-05-25  10 table orders x 2 covers, 1 gyros each; one order also has 1 "rare" item
 *   D-14 2033-06-01  10 table orders x 3 covers, 2 gyros each
 *   D-7  2033-06-08  12 table orders x 3 covers, 2 gyros each; + 1 fish (500 g), 5 of an inactive dish, a take-away
 *                    order (1 gyros) and a drinks-only table order (4 people, 1 beer: no covers)
 *   D    2033-06-15  11 table orders x 2 covers, 1 gyros each (the actual)
 *
 * Fewer than 7 tuning days, so the default settings (K=8, T=7, a=0.5); fewer than 14 range days, so error 0.35.
 * Base = 3/6*36 + 2/6*30 + 1/6*20 = 31.33; trend = 36 / (2/3*30 + 1/3*20) = 1.35, clamped to 1.3; factor 1.3.
 */
final class ListDataTest extends DatabaseTestCase
{
    private const D = '2033-06-15';

    private ForecastSeed $seed;
    private ListData $list;
    private MenuItem $gyros;
    private MenuItem $fish;
    private MenuItem $rare;
    private MenuItem $old;
    private MenuItem $beer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed = new ForecastSeed($this->em);
        $this->seed->clearExcluded();
        $this->list = $this->container->get(ListData::class);
    }

    private function seedHistory(): void
    {
        $grill = $this->seed->section('Grill');
        $drinks = $this->seed->section('Drinks');
        $this->gyros = $this->seed->item($grill, 'Gyros', 5.0);
        $this->fish = $this->seed->item($grill, 'Fish', 40.0);
        $this->rare = $this->seed->item($grill, 'Rare', 3.0);
        $this->old = $this->seed->item($grill, 'Old dish', 6.0, active: false);
        $this->beer = $this->seed->item($drinks, 'Beer', 4.0, drink: true);

        $this->seed->order('2033-05-25 19:00', true, 2, [[$this->gyros, 1, 5.0], [$this->rare, 1, 3.0]]);
        $this->seed->orders(9, '2033-05-25 20:00', true, 2, [[$this->gyros, 1, 5.0]]);
        $this->seed->orders(10, '2033-06-01 20:00', true, 3, [[$this->gyros, 2, 5.0]]);
        $this->seed->orders(11, '2033-06-08 20:00', true, 3, [[$this->gyros, 2, 5.0]]);
        $this->seed->order('2033-06-08 19:00', true, 3, [[$this->gyros, 2, 5.0], [$this->fish, 1, 40.0, 500], [$this->old, 5, 6.0]]);
        $this->seed->order('2033-06-08 21:00', false, 0, [[$this->gyros, 1, 5.0]]);
        $this->seed->order('2033-06-08 22:00', true, 4, [[$this->beer, 1, 4.0]]);
        $this->seed->orders(11, '2033-06-15 20:00', true, 2, [[$this->gyros, 1, 5.0]]);
    }

    private function payload(?string $date, string $now): array
    {
        return $this->list->payload($date, ForecastSeed::at($now));
    }

    /** Σ weight × figure(day) × factor, the derivation the payload documents, over [day => figure]. */
    private static function derived(array $figures, float $factor = 1.3): float
    {
        $weights = ['2033-06-08' => 3 / 6, '2033-06-01' => 2 / 6, '2033-05-25' => 1 / 6];
        $sum = 0.0;
        foreach ($weights as $day => $w) {
            $sum += $w * ($figures[$day] ?? 0);
        }

        return $sum * $factor;
    }

    public function test_payload_shape(): void
    {
        $this->seedHistory();
        $this->seed->reservation('2033-06-17 20:00', '2033-06-10 12:00', 3, 1); // Friday: shown, not applied (today+2)
        $p = $this->payload(self::D, '2033-06-15 12:00');

        $this->assertSame(
            ['serverNow', 'today', 'date', 'dateLabel', 'isPast', 'staleDays', 'week', 'prevWeek', 'nextWeek', 'day', 'accuracy', 'excluded'],
            array_keys($p)
        );
        $this->assertSame('2033-06-15T12:00:00+03:00', $p['serverNow']);
        $this->assertSame(self::D, $p['today']);
        $this->assertSame(self::D, $p['date']);
        $this->assertSame('Τετάρτη 15 Ιουνίου 2033', $p['dateLabel']);
        $this->assertFalse($p['isPast']);
        $this->assertSame(7, $p['staleDays']);
        $this->assertSame('2033-06-08', $p['prevWeek']);
        $this->assertSame('2033-06-22', $p['nextWeek']);

        $this->assertSame(
            ['2033-06-13', '2033-06-14', '2033-06-15', '2033-06-16', '2033-06-17', '2033-06-18', '2033-06-19'],
            array_column($p['week'], 'day')
        );
        foreach ($p['week'] as $cell) {
            $this->assertSame(['day', 'label', 'covers', 'actual', 'booked', 'excluded'], array_keys($cell));
            $this->assertNull($cell['actual'], 'nothing before today has orders in this week');
            $this->assertFalse($cell['excluded']);
        }
        $this->assertSame('Τετ 15/6', $p['week'][2]['label']);
        $this->assertSame(4, $p['week'][4]['booked']);
        $this->assertSame(0, $p['week'][2]['booked']);
        $this->assertNull($p['week'][0]['covers'], 'no Monday history');
        $this->assertSame(['value', 'low', 'high'], array_keys($p['week'][2]['covers']));

        $day = $p['day'];
        $this->assertSame(['forecast', 'actual', 'reservations', 'basedOn', 'trend', 'settings', 'sections'], array_keys($day));
        $this->assertSame(['covers', 'sales', 'takeAway', 'perCover'], array_keys($day['forecast']));
        $this->assertNull($day['actual']);
        $this->assertSame(['booked' => 0, 'usual' => 0.0, 'applied' => true, 'adjustment' => 0.0], $day['reservations']);
        $this->assertSame(['weeks' => 8, 'trendDays' => 7, 'reservationWeight' => 0.5], $day['settings']);
        $this->assertSame(1.3, $day['trend']);
        $this->assertSame(['day', 'label', 'covers', 'weight'], array_keys($day['basedOn'][0]));
        $this->assertSame(['id', 'name', 'count', 'low', 'high', 'actual', 'items'], array_keys($day['sections'][0]));
        $this->assertSame(['id', 'name', 'count', 'low', 'high', 'weightKg', 'actual'], array_keys($day['sections'][0]['items'][0]));

        $this->assertSame(['days', 'missPct', 'baselineMissPct'], array_keys($p['accuracy']));
        $this->assertSame([], $p['excluded']);
    }

    public function test_covers_sales_and_take_away_are_the_weighted_base_times_the_factor(): void
    {
        $this->seedHistory();
        $day = $this->payload(self::D, '2033-06-15 12:00')['day'];

        $this->assertSame([
            ['day' => '2033-06-08', 'label' => 'Τετ 8 Ιουν 2033', 'covers' => 36, 'weight' => 0.5],
            ['day' => '2033-06-01', 'label' => 'Τετ 1 Ιουν 2033', 'covers' => 30, 'weight' => 0.3333],
            ['day' => '2033-05-25', 'label' => 'Τετ 25 Μαΐ 2033', 'covers' => 20, 'weight' => 0.1667],
        ], $day['basedOn']);

        $covers = (18 + 10 + 20 / 6) * 1.3;
        $this->assertSame(['value' => round($covers, 1), 'low' => round($covers * 0.65, 1), 'high' => round($covers * 1.35, 1)], $day['forecast']['covers']);

        // Sales per base day: 25th 10x5 + 3, 1st 10x10, 8th 12x10 + 20 (fish 500 g) + 30 (old dish) + 5 (take-away) + 4.
        $sales = self::derived(['2033-05-25' => 53.0, '2033-06-01' => 100.0, '2033-06-08' => 179.0]);
        $this->assertEqualsWithDelta($sales, $day['forecast']['sales']['value'], 0.0051);
        $this->assertEqualsWithDelta($sales * 0.65, $day['forecast']['sales']['low'], 0.0051);
        $this->assertEqualsWithDelta($sales * 1.35, $day['forecast']['sales']['high'], 0.0051);
        $this->assertEqualsWithDelta(self::derived(['2033-06-08' => 5.0]), $day['forecast']['takeAway']['value'], 0.0051);
        $this->assertEqualsWithDelta($sales / $covers, $day['forecast']['perCover']['value'], 0.0051);
        $this->assertEqualsWithDelta($sales / $covers * 0.65, $day['forecast']['perCover']['low'], 0.0051);
    }

    public function test_item_forecast_is_the_weighted_base_times_the_factor_and_hides_inactive_and_zero_items(): void
    {
        $this->seedHistory();
        $sections = $this->payload(self::D, '2033-06-15 12:00')['day']['sections'];
        $iso = $this->defaultLanguageIso();

        $this->assertSame(['Grill ' . $iso, 'Drinks ' . $iso], array_column($sections, 'name'));
        [$grill, $drinks] = $sections;

        // Rare (1/6 x 1 x 1.3 = 0.22) rounds to 0; the inactive dish is left out whatever it sold.
        $this->assertSame([$this->gyros->getId(), $this->fish->getId()], array_column($grill['items'], 'id'));
        [$gyros, $fish] = $grill['items'];

        $count = self::derived(['2033-05-25' => 10, '2033-06-01' => 20, '2033-06-08' => 25]);
        $this->assertSame('Gyros ' . $iso, $gyros['name']);
        $this->assertSame(round($count, 1), $gyros['count']);
        $this->assertSame([(int) floor($count * 0.65), (int) ceil($count * 1.35)], [$gyros['low'], $gyros['high']]);
        $this->assertNull($gyros['weightKg']);
        $this->assertNull($gyros['actual']);

        $this->assertSame(0.7, $fish['count']);                          // 0.5 x 1 x 1.3 = 0.65
        $this->assertSame([0, 2], [$fish['low'], $fish['high']]);        // ∓ max(0.35 x 0.65, √0.65)
        $this->assertEqualsWithDelta(0.325, $fish['weightKg'], 0.0051);  // 0.5 x 500 g x 1.3

        $this->assertSame(round($count + 0.65, 1), $grill['count']);
        $this->assertNull($grill['actual']);
        $this->assertSame([$this->beer->getId()], array_column($drinks['items'], 'id'));
    }

    public function test_a_past_day_carries_its_actuals_beside_the_same_forecast(): void
    {
        $this->seedHistory();
        $live = $this->payload(self::D, '2033-06-15 12:00');
        $past = $this->payload(self::D, '2033-06-16 12:00');

        $this->assertTrue($past['isPast']);
        $this->assertSame('2033-06-16', $past['today']);
        $this->assertSame($live['day']['forecast'], $past['day']['forecast'], 'no peeking: the day itself changes nothing');
        $this->assertSame(['covers' => 22, 'sales' => 55.0, 'takeAway' => 0.0, 'perCover' => 2.5], $past['day']['actual']);

        $this->assertSame([null, null, 22, null, null, null, null], array_column($past['week'], 'actual'));

        [$grill, $drinks] = $past['day']['sections'];
        $this->assertSame(11, $grill['actual']);
        $this->assertSame([11, 0], array_column($grill['items'], 'actual'));
        $this->assertSame(0, $drinks['actual']);

        // Yesterday's actual feeds accuracy: D is the one usable day in the 28 before today with a forecast.
        $this->assertSame(['2033-06-15', '2033-06-08', '2033-06-01'], array_column($past['accuracy']['days'], 'day'));
        $this->assertSame(22, $past['accuracy']['days'][0]['actual']);
    }

    public function test_a_garbled_date_opens_today_and_a_future_date_is_honoured(): void
    {
        foreach ([null, 'abc', '2033-02-30', '2033-6-1', "2033-06-01\0", '2033-06-01 '] as $garbled) {
            $p = $this->payload($garbled, '2033-06-15 03:00'); // before 05:00: still the 14th's trading day
            $this->assertSame('2033-06-14', $p['date'], var_export($garbled, true));
            $this->assertSame('2033-06-14', $p['today']);
        }

        $p = $this->payload('2033-07-20', '2033-06-15 12:00');
        $this->assertSame('2033-07-20', $p['date']);
        $this->assertFalse($p['isPast']);
        $this->assertSame('2033-07-18', $p['week'][0]['day']);

        $p = $this->payload('2025-02-03', '2033-06-15 12:00');
        $this->assertSame('2025-02-03', $p['date']);
        $this->assertTrue($p['isPast']);
    }

    public function test_an_excluded_day_leaves_the_history_but_keeps_its_figures(): void
    {
        $this->seedHistory();
        $this->em->getConnection()->executeStatement(
            "INSERT INTO forecast_excluded_days (day, note) VALUES ('2033-06-08', 'Γάμος')"
        );

        $p = $this->payload(self::D, '2033-06-15 12:00');
        $this->assertSame(['2033-06-01', '2033-05-25'], array_column($p['day']['basedOn'], 'day'));
        $this->assertSame(14, $p['staleDays']);
        $this->assertSame([['day' => '2033-06-08', 'label' => 'Τετ 8 Ιουν 2033', 'note' => 'Γάμος']], $p['excluded']);

        $week = $this->payload('2033-06-08', '2033-06-15 12:00')['week'];
        $this->assertTrue($week[2]['excluded']);
        $this->assertSame(36, $week[2]['actual'], 'an excluded day still shows what it did');
        $this->assertNotNull($week[2]['covers'], 'and is still forecast');
    }

    public function test_with_no_history_every_forecast_is_null_and_nothing_fails(): void
    {
        $p = $this->payload(null, '2040-06-01 12:00');

        $this->assertSame('2040-06-01', $p['date']);
        $this->assertNull($p['staleDays']);
        $this->assertSame([null, null, null, null, null, null, null], array_column($p['week'], 'covers'));
        $this->assertSame(
            ['forecast' => null, 'actual' => null, 'reservations' => null, 'basedOn' => [], 'trend' => null, 'settings' => null, 'sections' => []],
            $p['day']
        );
        $this->assertSame(['days' => [], 'missPct' => null, 'baselineMissPct' => null], $p['accuracy']);
        $this->assertSame([], $p['excluded']);
    }
}
