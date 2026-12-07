<?php

declare(strict_types=1);

namespace Tests\Unit\Forecast;

use Application\Services\Forecast\ForecastModel;
use PHPUnit\Framework\TestCase;

/**
 * The pure forecast model. Every expected number is worked out by hand in the comments next to it; day offsets
 * are calendar days relative to TODAY (−7 = the same weekday last week).
 */
final class ForecastModelTest extends TestCase
{
    private const TODAY = '2026-06-15';
    private const LIVE = 10800; // 08:00 Athens: 3 h after today's 05:00 start

    private static function d(int $offset): string
    {
        return (new \DateTimeImmutable(self::TODAY, new \DateTimeZone('UTC')))
            ->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    /** @param array<int, int|array{0:int,1:int}> $byOffset covers, or [covers, orders] */
    private static function series(array $byOffset): array
    {
        $days = [];
        foreach ($byOffset as $offset => $v) {
            [$covers, $orders] = is_array($v) ? $v : [$v, 20];
            $days[self::d($offset)] = ['covers' => $covers, 'orders' => $orders];
        }
        return $days;
    }

    /** @param array<int, list<array{0:int,1:int}>> $byOffset [covers, offset] */
    private static function bookings(array $byOffset): array
    {
        $out = [];
        foreach ($byOffset as $day => $list) {
            foreach ($list as [$covers, $offset]) {
                $out[self::d($day)][] = ['covers' => $covers, 'offset' => $offset];
            }
        }
        return $out;
    }

    /** Self-tuning is ON here (the production default is off) so the tuning rules stay pinned. */
    private static function model(array $days, array $excluded = [], array $bookings = [], int $live = self::LIVE): ForecastModel
    {
        return new ForecastModel($days, array_map(self::d(...), $excluded), $bookings, self::TODAY, $live, true);
    }

    public function testSelfTuningIsOffByDefaultAndTheDefaultSettingsAreUsed(): void
    {
        // The same series on which the tuner picks (3, 0, 0.0) -- see the range test below.
        $tuned = self::model(self::abSeries())->forecast(self::TODAY);
        $fixed = (new ForecastModel(self::abSeries(), [], [], self::TODAY, self::LIVE))->forecast(self::TODAY);

        self::assertSame(['weeks' => 3, 'trendDays' => 0, 'reservationWeight' => 0.0], $tuned['settings']);
        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $fixed['settings']);
    }

    /** Every day from $from to $to (inclusive) at $covers covers, 20 orders. */
    private static function flat(int $from, int $to, int $covers = 100): array
    {
        $out = [];
        for ($i = $from; $i <= $to; $i++) {
            $out[$i] = $covers;
        }
        return $out;
    }

    /**
     * The "A/B" history used for tuning, range and accuracy:
     *   H = −112…−106 at 100 (only there to give A a base), A = −56…−50 at 100, B = −7…−1 varying.
     * No 28-day window before any A or B day holds 7 forecastable days, so every A/B day is forecast with the
     * default settings; the 28 days before TODAY hold exactly the 7 B days, so TODAY is tuned.
     */
    private static function abSeries(): array
    {
        return self::series(
            self::flat(-112, -106) + self::flat(-56, -50)
            + [-7 => 110, -6 => 90, -5 => 100, -4 => 120, -3 => 100, -2 => 80, -1 => 100]
        );
    }

    public function testUsableNeedsTenOrdersAndNotExcluded(): void
    {
        $m = self::model(self::series([-1 => [50, 10], -2 => [50, 9], -3 => [50, 30]]), excluded: [-3]);

        self::assertTrue($m->isUsable(self::d(-1)));
        self::assertFalse($m->isUsable(self::d(-2)), 'fewer than MIN_ORDERS');
        self::assertFalse($m->isUsable(self::d(-3)), 'excluded');
        self::assertFalse($m->isUsable(self::d(-4)), 'no data');
    }

    public function testBaseSkipsUnusableDaysLooksPastGapsAndRenormalises(): void
    {
        // Same weekday as TODAY: −7 missing, −14 = 120, −21 stray (9 orders), −28 excluded, −35 = 60, −42 = 30.
        // Usable: −14, −35, −42 → n = 3 < K = 8 → weights 3,2,1 / 6.
        // Base = (3·120 + 2·60 + 1·30) / 6 = (360 + 120 + 30) / 6 = 85.
        // Trend window [−7, 0) holds nothing → 1. Tuning: only −14 has a base in [−28, 0) → default.
        // Range: [−56, 0) has 2 forecastable days (−14, −35) < 14 → 0.35 → low 85·0.65 = 55.25, high 114.75.
        $m = self::model(self::series([-14 => 120, -21 => [500, 9], -28 => 500, -35 => 60, -42 => 30]), excluded: [-28]);
        $f = $m->forecast(self::TODAY);

        self::assertNotNull($f);
        self::assertEqualsWithDelta(85.0, $f['base'], 1e-9);
        self::assertEqualsWithDelta(85.0, $f['covers'], 1e-9);
        self::assertEqualsWithDelta(1.0, $f['factor'], 1e-9);
        self::assertEqualsWithDelta(1.0, $f['trend'], 1e-9);
        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $f['settings']);
        self::assertEqualsWithDelta(0.35, $f['error'], 1e-9);
        self::assertEqualsWithDelta(55.25, $f['low'], 1e-9);
        self::assertEqualsWithDelta(114.75, $f['high'], 1e-9);
        self::assertSame([self::d(-14), self::d(-35), self::d(-42)], array_column($f['basedOn'], 'day'));
        self::assertSame([120, 60, 30], array_column($f['basedOn'], 'covers'));
        $w = array_column($f['basedOn'], 'weight');
        self::assertEqualsWithDelta(3 / 6, $w[0], 1e-9);
        self::assertEqualsWithDelta(2 / 6, $w[1], 1e-9);
        self::assertEqualsWithDelta(1 / 6, $w[2], 1e-9);
    }

    public function testBaseTakesTheLastKWithLinearWeights(): void
    {
        // Nine same-weekday days −14…−70 at 90, 80, …, 10 (−7 left empty so the trend stays 1).
        // Tuning days in [−28, 0): −14, −21, −28 → 3 < 7 → default K = 8: the 8 newest, weights 8…1 / 36:
        // (8·90 + 7·80 + 6·70 + 5·60 + 4·50 + 3·40 + 2·30 + 1·20) / 36 = (720+560+420+300+200+120+60+20)/36 = 2400/36.
        $byOffset = [];
        foreach (range(2, 10) as $i => $week) {
            $byOffset[-7 * $week] = 90 - 10 * $i;
        }
        $f = self::model(self::series($byOffset))->forecast(self::TODAY);

        self::assertEqualsWithDelta(2400 / 36, $f['base'], 1e-9);
        self::assertCount(8, $f['basedOn']);
        self::assertSame(self::d(-14), $f['basedOn'][0]['day']);
        self::assertEqualsWithDelta(8 / 36, $f['basedOn'][0]['weight'], 1e-9);
        self::assertSame(self::d(-63), $f['basedOn'][7]['day']);
        self::assertEqualsWithDelta(1 / 36, $f['basedOn'][7]['weight'], 1e-9);
        self::assertEqualsWithDelta(1.0, array_sum(array_column($f['basedOn'], 'weight')), 1e-9);
    }

    public function testNullWithoutSameWeekdayHistory(): void
    {
        // History on other weekdays only, and a same-weekday stray day (9 orders): nothing to base TODAY on.
        $m = self::model(self::series([-1 => 100, -2 => 100, -6 => 100, -14 => [100, 9]]));
        self::assertNull($m->forecast(self::TODAY));
        self::assertNull(self::model([])->forecast(self::TODAY));
    }

    public function testBaseOfZeroGivesFactorOne(): void
    {
        // −14 = 0 covers (10 orders, usable) → Base 0. Booked today 4 (offset 0 < LIVE), usual 0 →
        // term 0.5·(4 − 0) = 2 → covers = max(0, 0·1 + 2) = 2; factor = 1 because Base is 0.
        $f = self::model(self::series([-14 => [0, 10]]), bookings: self::bookings([0 => [[4, 0]]]))
            ->forecast(self::TODAY);

        self::assertEqualsWithDelta(0.0, $f['base'], 1e-9);
        self::assertEqualsWithDelta(2.0, $f['covers'], 1e-9);
        self::assertEqualsWithDelta(1.0, $f['factor'], 1e-9);
    }

    /** @return array<string, array{int, int, float, float}> Fri −3 covers, Sat −2 covers, trend, covers */
    public static function trendCases(): array
    {
        // Monday base = −14 = 100. Window [−7, 0): Fri −3 (own base Fri −10 = 100) and
        // Sat −2 (own base Sat −9 = 60, Sat −16 = 30 → (2·60 + 1·30)/3 = 50).
        // Thu −8 (1000 vs its base 10) is outside the 7-day window and must not count.
        return [
            'inside' => [120, 60, 1.2, 120.0],   // (120 + 60)/(100 + 50) = 180/150 = 1.2 → 100·1.2
            'clamp high' => [300, 60, 1.3, 130.0], // 360/150 = 2.4 → 1.3
            'clamp low' => [10, 20, 0.7, 70.0],    // 30/150 = 0.2 → 0.7
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trendCases')]
    public function testTrendUsesEachDaysOwnBaseAndClamps(int $fri, int $sat, float $trend, float $covers): void
    {
        // Tuning days with a base in [−28, 0): −3, −2, −9, −8 → 4 < 7 → default (T = 7).
        $days = self::series([
            -14 => 100,
            -3 => $fri, -10 => 100,
            -2 => $sat, -9 => 60, -16 => 30,
            -8 => 1000, -15 => 10,
        ]);
        $f = self::model($days)->forecast(self::TODAY);

        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $f['settings']);
        self::assertEqualsWithDelta($trend, $f['trend'], 1e-9);
        self::assertEqualsWithDelta($covers, $f['covers'], 1e-9);
        self::assertEqualsWithDelta($covers / 100, $f['factor'], 1e-9);
    }

    public function testReservationsToday(): void
    {
        // Cutoff = LIVE (10800). Today: 10 @3600 counts, 4 @20000 not → 10. Base day −14: 6 @0 counts,
        // 8 @50000 not → usual 6. Term 0.5·(10 − 6) = 2 → 100 + 2 = 102.
        $f = self::model(
            self::series([-14 => 100]),
            bookings: self::bookings([0 => [[10, 3600], [4, 20000]], -14 => [[6, 0], [8, 50000]]]),
        )->forecast(self::TODAY);

        self::assertSame(10, $f['reservations']['booked']);
        self::assertEqualsWithDelta(6.0, $f['reservations']['usual'], 1e-9);
        self::assertTrue($f['reservations']['applied']);
        self::assertEqualsWithDelta(2.0, $f['reservations']['adjustment'], 1e-9);
        self::assertEqualsWithDelta(102.0, $f['covers'], 1e-9);
    }

    public function testReservationsTomorrowUseTheShiftedCutoff(): void
    {
        // Tomorrow's cutoff = 10800 − 86400 = −75600 (before its own 05:00).
        // Tomorrow: 10 @−80000 counts, 5 @−70000 not → 10. Base day −13 (= +1 − 14): 4 @−90000 counts,
        // 20 @−1000 not → usual 4. Term 0.5·(10 − 4) = 3 → 103.
        $f = self::model(
            self::series([-13 => 100]),
            bookings: self::bookings([1 => [[10, -80000], [5, -70000]], -13 => [[4, -90000], [20, -1000]]]),
        )->forecast(self::d(1));

        self::assertSame(10, $f['reservations']['booked']);
        self::assertEqualsWithDelta(4.0, $f['reservations']['usual'], 1e-9);
        self::assertTrue($f['reservations']['applied']);
        self::assertEqualsWithDelta(103.0, $f['covers'], 1e-9);
    }

    public function testReservationsForAPastDayUseTheNoonCutoff(): void
    {
        // Past target −7: cutoff PAST_BOOKING_OFFSET = 25200 both sides (not LIVE).
        // −7: 8 @25199 + 7 @20000 count (20000 would NOT under LIVE), 50 @25200 not → 15. −21: 2 @100 → usual 2.
        // Term 0.5·(15 − 2) = 6.5 → 100 + 6.5 = 106.5.
        $f = self::model(
            self::series([-21 => 100]),
            bookings: self::bookings([-7 => [[8, 25199], [7, 20000], [50, 25200]], -21 => [[2, 100]]]),
        )->forecast(self::d(-7));

        self::assertSame(15, $f['reservations']['booked']);
        self::assertEqualsWithDelta(2.0, $f['reservations']['usual'], 1e-9);
        self::assertTrue($f['reservations']['applied']);
        self::assertEqualsWithDelta(106.5, $f['covers'], 1e-9);
    }

    public function testNoReservationsTermTwoDaysOut(): void
    {
        // Today+2: booked 30 is shown, but the term is not applied → covers = Base = 100 (−12 = +2 − 14).
        $f = self::model(self::series([-12 => 100]), bookings: self::bookings([2 => [[30, -200000]]]))
            ->forecast(self::d(2));

        self::assertSame(30, $f['reservations']['booked']);
        self::assertFalse($f['reservations']['applied']);
        self::assertEqualsWithDelta(0.0, $f['reservations']['adjustment'], 1e-9);
        self::assertEqualsWithDelta(100.0, $f['covers'], 1e-9);
    }

    public function testTuningPicksTheLowestErrorAndAZeroWeightIsNotApplied(): void
    {
        // Every day −70…−1 at 100, and 10 booked before noon on each of −28…−1.
        // Any a = 0 candidate replays exactly 100 on each tuning day → Σ error 0. Any a = 0.5 candidate is off on
        // −28 at least (booked 10, its priors −35… hold no bookings → usual 0 → +5), so the default loses and
        // the first a = 0 candidate in grid order wins: (3, 0, 0.0).
        // Today: booked 40, usual (K = 3 over −7, −14, −21, each 10) = 10, but a = 0 → not applied → 100.
        $bookings = [0 => [[40, 0]]];
        for ($i = -28; $i <= -1; $i++) {
            $bookings[$i] = [[10, 0]];
        }
        $f = self::model(self::series(self::flat(-70, -1)), bookings: self::bookings($bookings))->forecast(self::TODAY);

        self::assertSame(['weeks' => 3, 'trendDays' => 0, 'reservationWeight' => 0.0], $f['settings']);
        self::assertSame(40, $f['reservations']['booked']);
        self::assertEqualsWithDelta(10.0, $f['reservations']['usual'], 1e-9);
        self::assertFalse($f['reservations']['applied']);
        self::assertEqualsWithDelta(0.0, $f['reservations']['adjustment'], 1e-9);
        self::assertEqualsWithDelta(100.0, $f['covers'], 1e-9);
    }

    public function testTieGoesToTheDefault(): void
    {
        // Flat history, no bookings: all 32 candidates replay every day exactly → all tie at 0 → default.
        $f = self::model(self::series(self::flat(-70, -1)))->forecast(self::TODAY);
        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $f['settings']);
        self::assertEqualsWithDelta(100.0, $f['covers'], 1e-9);
    }

    public function testFewerThanSevenTuningDaysKeepTheDefault(): void
    {
        // Mondays −7…−42 at 100; 10 booked on −7, −14, −21. Tuning days with a base in [−28, 0): −7, −14, −21,
        // −28 → 4 < 7, so the default stays even though (3, 0, 0.0) would replay them exactly.
        // Base (K = 8, 6 days, weights 6…1 / 21) = 100; trend: −7 vs its own base 100 → 1.
        // Usual = (6·10 + 5·10 + 4·10)/21 = 150/21; booked today 0 → term 0.5·(0 − 150/21) = −75/21.
        // Covers = 100 − 75/21 = 2025/21 ≈ 96.43.
        $f = self::model(
            self::series([-7 => 100, -14 => 100, -21 => 100, -28 => 100, -35 => 100, -42 => 100]),
            bookings: self::bookings([-7 => [[10, 0]], -14 => [[10, 0]], -21 => [[10, 0]]]),
        )->forecast(self::TODAY);

        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $f['settings']);
        self::assertEqualsWithDelta(150 / 21, $f['reservations']['usual'], 1e-9);
        self::assertEqualsWithDelta(-75 / 21, $f['reservations']['adjustment'], 1e-9);
        self::assertEqualsWithDelta(2025 / 21, $f['covers'], 1e-9);
        self::assertEqualsWithDelta(2025 / 2100, $f['factor'], 1e-9);
    }

    public function testTodayIsTunedAndTheRangeIsTheP80Miss(): void
    {
        // Tuning for TODAY over the 7 B days (Base 100 each, every K alike: ≤ 3 priors per weekday; a moot):
        //   T=0: forecasts all 100 → errors 10,10,0,20,0,20,0 = 60
        //   T=7: forecasts 100,110,100,100,105,104,100 (running Σactual/Σ100) → 10,20,0,20,5,24,0 = 79
        //   T=5: forecasts 100,110,100,100,105,104,98 → 10,20,0,20,5,24,2 = 81;  T=14 = T=7 = 79
        //   → first lowest in grid order: (3, 0, 0.0).
        // Base K=3 for TODAY: −7 = 110, −56 = 100, −112 = 100 → (3·110 + 2·100 + 1·100)/6 = 630/6 = 105; trend 1.
        // Range: [−56, 0) has A (7) + B (7) = 14 days, each forecast with the default:
        //   A: 100 vs 100 → 0 (×7). B relative misses: 10/110, 20/90, 0, 20/120, 5/100, 24/80, 0.
        //   Sorted: nine zeros, .05, .0909, .1667, .2222, .3 → nearest-rank p80 = ceil(0.8·14) = 12th = 20/120 = 1/6.
        //   low = 105·5/6 = 87.5, high = 105·7/6 = 122.5.
        $f = self::model(self::abSeries())->forecast(self::TODAY);

        self::assertSame(['weeks' => 3, 'trendDays' => 0, 'reservationWeight' => 0.0], $f['settings']);
        self::assertEqualsWithDelta(105.0, $f['covers'], 1e-9);
        self::assertEqualsWithDelta(1 / 6, $f['error'], 1e-9);
        self::assertEqualsWithDelta(87.5, $f['low'], 1e-9);
        self::assertEqualsWithDelta(122.5, $f['high'], 1e-9);
    }

    public function testAPastTargetIsTunedAsOfThatDay(): void
    {
        // As of −1, [−29, −1) holds B −7…−2 = 6 days → default (8, 7, 0.5), not TODAY's (3, 0, 0.0).
        // Base: −50 = 100, −106 = 100 → 100; trend (110+90+100+120+100+80)/600 = 1 → 100.
        // Range: [−57, −1) holds 7 A + 6 B = 13 < 14 → 0.35 → 65 … 135.
        $f = self::model(self::abSeries())->forecast(self::d(-1));

        self::assertSame(ForecastModel::DEFAULT_SETTINGS, $f['settings']);
        self::assertEqualsWithDelta(100.0, $f['covers'], 1e-9);
        self::assertEqualsWithDelta(0.35, $f['error'], 1e-9);
        self::assertEqualsWithDelta(65.0, $f['low'], 1e-9);
        self::assertEqualsWithDelta(135.0, $f['high'], 1e-9);
    }

    public function testAccuracyAndBaseline(): void
    {
        // Each B day's own tuned forecast is the default's (see above): −1…−7 → 100,104,105,100,100,110,100
        // against actuals 100,80,100,120,100,90,110.
        // missPct: 0, 24/80 = 30, 5/100 = 5, 20/120 = 16.67, 0, 20/90 = 22.22, 10/110 = 9.09.
        // Summary = Σ|miss| ÷ Σ actual = (0 + 24 + 5 + 20 + 0 + 20 + 10)/700 = 79/700 = 11.29 → 11.3.
        // Baseline (8, 0, 0): Base 100 for every B day → misses 0, 20, 0, 20, 0, 10, 10 = 60/700 = 8.57 → 8.6.
        $a = self::model(self::abSeries())->accuracy();

        self::assertSame(array_map(self::d(...), range(-1, -7)), array_column($a['days'], 'day'));
        self::assertSame([100, 80, 100, 120, 100, 90, 110], array_column($a['days'], 'actual'));
        foreach ([100, 104, 105, 100, 100, 110, 100] as $i => $expected) {
            self::assertEqualsWithDelta($expected, $a['days'][$i]['forecast'], 1e-9);
        }
        self::assertSame([0.0, 30.0, 5.0, 16.7, 0.0, 22.2, 9.1], array_column($a['days'], 'missPct'));
        self::assertSame(11.3, $a['missPct']);
        self::assertSame(8.6, $a['baselineMissPct']);
    }

    public function testAccuracyWithNoDaysIsNull(): void
    {
        $a = self::model(self::series([-100 => 100]))->accuracy();
        self::assertSame([], $a['days']);
        self::assertNull($a['missPct']);
        self::assertNull($a['baselineMissPct']);
    }

    public function testNoPeeking(): void
    {
        // A past target: change the target day, everything after it, its late bookings and later exclusions.
        $days = self::abSeries();
        $bookings = self::bookings([-3 => [[5, 1000]], -10 => [[3, 0]]]);
        $before = self::model($days, [], $bookings)->forecast(self::d(-3));

        $mutated = $days;
        foreach ([-3, -2, -1, 0, 1] as $o) {
            $mutated[self::d($o)] = ['covers' => 999, 'orders' => 99];
        }
        $mutatedBookings = $bookings;
        $mutatedBookings[self::d(-3)][] = ['covers' => 77, 'offset' => 25200];
        $mutatedBookings[self::d(-2)] = [['covers' => 50, 'offset' => 0]];
        $after = self::model($mutated, [-2, -1], $mutatedBookings)->forecast(self::d(-3));

        self::assertNotNull($before);
        self::assertSame($before, $after);

        // TODAY: today's own figures and bookings made after now change nothing.
        $todayBefore = self::model($days, [], $bookings)->forecast(self::TODAY);
        $mutatedBookings = $bookings;
        $mutatedBookings[self::TODAY] = [['covers' => 40, 'offset' => self::LIVE]];
        $todayAfter = self::model($days + [self::TODAY => ['covers' => 999, 'orders' => 99]], [0], $mutatedBookings)
            ->forecast(self::TODAY);
        self::assertSame($todayBefore, $todayAfter);
    }

    public function testNoPeekingOnAnIrregularSeries(): void
    {
        $days = [];
        $bookings = [];
        for ($i = -200; $i <= -1; $i++) {
            $days[self::d($i)] = ['covers' => 60 + (($i * 37) % 90 + 90) % 90, 'orders' => 8 + (($i * 13) % 20 + 20) % 20];
            $bookings[self::d($i)] = [['covers' => (($i * 7) % 11 + 11) % 11, 'offset' => (($i * 4999) % 60000 + 60000) % 60000 - 20000]];
        }
        $target = self::d(-20);
        $before = self::model($days, [-150, -40], $bookings)->forecast($target);

        foreach ($days as $day => $row) {
            if ($day >= $target) {
                $days[$day] = ['covers' => 5, 'orders' => 50];
                // On the target itself only a booking made after noon may change; later days change wholesale.
                $bookings[$day] = $day === $target
                    ? [...$bookings[$day], ['covers' => 30, 'offset' => 30000]]
                    : [['covers' => 30, 'offset' => 0]];
            }
        }
        $after = self::model($days, [-150, -40, -19, -5], $bookings)->forecast($target);

        self::assertNotNull($before);
        self::assertEquals($before['settings'], $after['settings']);
        self::assertSame($before['covers'], $after['covers']);
        self::assertSame($before['error'], $after['error']);
        self::assertSame($before['basedOn'], $after['basedOn']);
    }

    public function testItemRange(): void
    {
        // 100, e .2 → ±max(20, √100 = 10) = 20 → [80, 120]
        self::assertSame([80, 120], ForecastModel::itemRange(100.0, 0.2));
        // 4, e .1 → ±max(.4, 2) = 2 → [2, 6]
        self::assertSame([2, 6], ForecastModel::itemRange(4.0, 0.1));
        // 2.5, e .35 → ±max(.875, √2.5 ≈ 1.581) → floor(.919) = 0, ceil(4.081) = 5
        self::assertSame([0, 5], ForecastModel::itemRange(2.5, 0.35));
        // 1, e 2 → ±max(2, 1) = 2 → low −1 floored to 0, high 3
        self::assertSame([0, 3], ForecastModel::itemRange(1.0, 2.0));
        self::assertSame([0, 0], ForecastModel::itemRange(0.0, 0.35));
    }
}
