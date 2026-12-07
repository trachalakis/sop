<?php

declare(strict_types=1);

namespace Application\Services\Forecast;

/**
 * The self-tuning covers forecast (spec `2026-12-07-forecast-page-design`, "The model"). Pure: no database, no
 * clock, no I/O — the caller hands in the daily series, the excluded days, the bookings, today and the live offset.
 *
 * A forecast for day D uses only usable days strictly before asOf = min(D, today). Base per (day, asOf, K), each
 * candidate's replayed covers per day, the tuned settings and the range error per asOf are all memoised, so a
 * request's handful of forecasts plus accuracy() are lookups over a few thousand cheap sums.
 *
 * Internally days are integer day numbers (days since the Unix epoch, UTC); only the edges speak 'Y-m-d'.
 */
final class ForecastModel
{
    public const MIN_ORDERS = 10;
    public const DEFAULT_SETTINGS = ['weeks' => 8, 'trendDays' => 7, 'reservationWeight' => 0.5];
    public const WEEKS = [3, 4, 6, 8];
    public const TREND_DAYS = [0, 5, 7, 14];
    public const RESERVATION_WEIGHTS = [0.0, 0.5];
    public const LOOKBACK_WEEKS = 104;
    public const TREND_CLAMP = [0.7, 1.3];
    public const TUNING_DAYS = 28;
    public const TUNING_MIN_DAYS = 7;
    public const RANGE_DAYS = 56;
    public const RANGE_MIN_DAYS = 14;
    public const RANGE_FALLBACK = 0.35;
    public const PAST_BOOKING_OFFSET = 25200; // 12:00 Athens = 7 h after the 05:00 day start

    private const P80 = 0.8;
    private const TIE_EPSILON = 1e-9;

    /** @var array<int, int> usable day → covers */
    private array $usable = [];
    /** @var array<int, list<array{covers:int, offset:int}>> */
    private array $bookings = [];
    private int $today;

    /** @var list<array{weeks:int,trendDays:int,reservationWeight:float}> */
    private array $candidates;

    private array $baseMemo = [];
    private array $trendMemo = [];
    private array $replayMemo = [];
    private array $tuneMemo = [];
    private array $tunedMemo = [];
    private array $errorMemo = [];

    /**
     * @param array<string, array{covers:int, orders:int}> $days      keyed 'Y-m-d' trading day
     * @param list<string>                                  $excluded  'Y-m-d'
     * @param array<string, list<array{covers:int, offset:int}>> $bookings per trading day; offset = seconds from
     *        that day's 05:00 start to the booking's created_at (negative = made before the day began)
     * @param string $today 'Y-m-d' current trading day
     * @param int    $liveOffset seconds from today's 05:00 start to serverNow
     * @param bool   $selfTuning OFF by default, by measurement (2026-12-07): with bookings as known at noon, picking
     *        the best of the 33 candidates over the last 28 days scored 16.1% against the fixed DEFAULT_SETTINGS'
     *        15.1% on the 2025 season and 12.9–13.6% against 13.8% on 2024 -- the candidates are too close, so the
     *        pick is mostly noise. The trend term is the part that learns from recent forecast-vs-actual. The
     *        mechanism stays, tested, for a re-test once more seasons exist.
     */
    public function __construct(
        array $days,
        array $excluded,
        array $bookings,
        string $today,
        private readonly int $liveOffset,
        private readonly bool $selfTuning = false,
    ) {
        $this->today = self::toInt($today);
        $out = [];
        foreach ($excluded as $day) {
            $out[self::toInt($day)] = true;
        }
        foreach ($days as $day => $row) {
            $n = self::toInt((string) $day);
            if ((int) $row['orders'] >= self::MIN_ORDERS && !isset($out[$n])) {
                $this->usable[$n] = (int) $row['covers'];
            }
        }
        foreach ($bookings as $day => $list) {
            $this->bookings[self::toInt((string) $day)] = $list;
        }

        $this->candidates = [self::DEFAULT_SETTINGS];
        foreach (self::WEEKS as $k) {
            foreach (self::TREND_DAYS as $t) {
                foreach (self::RESERVATION_WEIGHTS as $a) {
                    $this->candidates[] = ['weeks' => $k, 'trendDays' => $t, 'reservationWeight' => $a];
                }
            }
        }
    }

    public function isUsable(string $day): bool
    {
        return isset($this->usable[self::toInt($day)]);
    }

    /** @return null|array{covers:float, base:float, factor:float, low:float, high:float, error:float, trend:float,
     *   settings:array{weeks:int,trendDays:int,reservationWeight:float},
     *   basedOn:list<array{day:string, covers:int, weight:float}>,
     *   reservations:array{booked:int, usual:float, applied:bool, adjustment:float}} */
    public function forecast(string $target): ?array
    {
        $t = self::toInt($target);
        $asOf = min($t, $this->today);
        $settings = $this->tune($asOf);
        $r = $this->compute($t, $asOf, $settings);
        if ($r === null) {
            return null;
        }
        $e = $this->rangeError($asOf);

        return [
            'covers' => $r['covers'],
            'base' => $r['base'],
            'factor' => $r['base'] > 0 ? $r['covers'] / $r['base'] : 1.0,
            'low' => max(0.0, $r['covers'] * (1 - $e)),
            'high' => $r['covers'] * (1 + $e),
            'error' => $e,
            'trend' => $r['trend'],
            'settings' => $settings,
            'basedOn' => array_map(
                fn (array $b) => ['day' => self::toDay($b[0]), 'covers' => $this->usable[$b[0]], 'weight' => $b[1]],
                $r['days'],
            ),
            'reservations' => [
                'booked' => $r['booked'],
                'usual' => $r['usual'],
                'applied' => $r['applied'],
                'adjustment' => $r['adjustment'],
            ],
        ];
    }

    /** @return array{days:list<array{day:string, forecast:float, actual:int, missPct:float}>, missPct:?float, baselineMissPct:?float} */
    public function accuracy(): array
    {
        $baseline = ['weeks' => 8, 'trendDays' => 0, 'reservationWeight' => 0.0];
        $rows = [];
        $missSum = 0.0;
        $baselineMissSum = 0.0;
        $actualSum = 0;
        for ($p = $this->today - 1; $p >= $this->today - self::TUNING_DAYS; $p--) {
            if (!isset($this->usable[$p])) {
                continue;
            }
            $f = $this->tunedCovers($p);
            if ($f === null) {
                continue;
            }
            $actual = $this->usable[$p];
            $missSum += abs($f - $actual);
            $baselineMissSum += abs((float) $this->replay($baseline, $p) - $actual);
            $actualSum += $actual;
            $rows[] = [
                'day' => self::toDay($p),
                'forecast' => $f,
                'actual' => $actual,
                'missPct' => round(self::relativeMiss($f, $actual) * 100, 1),
            ];
        }

        // The summary is Σ|miss| ÷ Σ actual (not a mean of the per-day percentages, which a quiet day would dominate).
        return [
            'days' => $rows,
            'missPct' => $actualSum > 0 ? round($missSum / $actualSum * 100, 1) : null,
            'baselineMissPct' => $actualSum > 0 ? round($baselineMissSum / $actualSum * 100, 1) : null,
        ];
    }

    /** @return array{0:int,1:int} low (floored, ≥0), high (ceiled) for an item count */
    public static function itemRange(float $count, float $error): array
    {
        $delta = max($error * $count, sqrt(max(0.0, $count)));

        return [max(0, (int) floor($count - $delta)), (int) ceil($count + $delta)];
    }

    // ---------------------------------------------------------------------------------------------------------

    /**
     * The forecast of $target as of $asOf with fixed settings. Null when Base has no days.
     *
     * @return null|array{covers:float, base:float, trend:float, days:list<array{0:int,1:float}>, booked:int,
     *   usual:float, applied:bool, adjustment:float}
     */
    private function compute(int $target, int $asOf, array $settings): ?array
    {
        $base = $this->base($target, $asOf, $settings['weeks']);
        if ($base === null) {
            return null;
        }
        $trend = $this->trend($asOf, $settings['weeks'], $settings['trendDays']);

        // Like-for-like cutoff: noon for a past target, else serverNow shifted onto each day's own clock.
        $inRange = $target <= $this->today + 1;
        $cutoff = $target < $this->today
            ? self::PAST_BOOKING_OFFSET
            : $this->liveOffset - 86400 * ($target - $this->today);
        $booked = $this->bookedBy($target, $cutoff);
        $usual = 0.0;
        foreach ($base['days'] as [$day, $weight]) {
            $usual += $weight * $this->bookedBy($day, $cutoff);
        }
        $a = (float) $settings['reservationWeight'];
        $applied = $inRange && $a > 0;
        $adjustment = $applied ? $a * ($booked - $usual) : 0.0;

        return [
            'covers' => max(0.0, $base['value'] * $trend + $adjustment),
            'base' => $base['value'],
            'trend' => $trend,
            'days' => $base['days'],
            'booked' => $booked,
            'usual' => $usual,
            'applied' => $applied,
            'adjustment' => $adjustment,
        ];
    }

    /**
     * Linear-weighted mean of the last K usable same-weekday days before asOf (newest ×n … oldest ×1, where n ≤ K
     * is how many were found), looking back at most LOOKBACK_WEEKS weeks from the target.
     *
     * @return null|array{value:float, days:list<array{0:int,1:float}>}
     */
    private function base(int $target, int $asOf, int $k): ?array
    {
        $key = "$target|$asOf|$k";
        if (array_key_exists($key, $this->baseMemo)) {
            return $this->baseMemo[$key];
        }
        $found = [];
        for ($w = 1; $w <= self::LOOKBACK_WEEKS && count($found) < $k; $w++) {
            $p = $target - 7 * $w;
            if ($p < $asOf && isset($this->usable[$p])) {
                $found[] = $p;
            }
        }
        $n = count($found);
        if ($n === 0) {
            return $this->baseMemo[$key] = null;
        }
        $sumWeights = $n * ($n + 1) / 2;
        $weighted = 0;
        $days = [];
        foreach ($found as $i => $p) {
            $weighted += ($n - $i) * $this->usable[$p];
            $days[] = [$p, ($n - $i) / $sumWeights];
        }

        return $this->baseMemo[$key] = ['value' => $weighted / $sumWeights, 'days' => $days];
    }

    /** Σ actual ÷ Σ own Base(K) over usable days in [asOf − T, asOf), clamped; 1 when T = 0 or nothing to sum. */
    private function trend(int $asOf, int $k, int $t): float
    {
        if ($t === 0) {
            return 1.0;
        }
        $key = "$asOf|$k|$t";
        if (isset($this->trendMemo[$key])) {
            return $this->trendMemo[$key];
        }
        $actual = 0;
        $expected = 0.0;
        $any = false;
        for ($p = $asOf - $t; $p < $asOf; $p++) {
            if (!isset($this->usable[$p])) {
                continue;
            }
            $base = $this->base($p, $p, $k);
            if ($base === null) {
                continue;
            }
            $any = true;
            $actual += $this->usable[$p];
            $expected += $base['value'];
        }
        $ratio = ($any && $expected > 0) ? $actual / $expected : 1.0;

        return $this->trendMemo[$key] = min(self::TREND_CLAMP[1], max(self::TREND_CLAMP[0], $ratio));
    }

    private function bookedBy(int $day, int $cutoff): int
    {
        $sum = 0;
        foreach ($this->bookings[$day] ?? [] as $b) {
            if ((int) $b['offset'] < $cutoff) {
                $sum += (int) $b['covers'];
            }
        }
        return $sum;
    }

    /** A candidate's covers forecast for past day $p, as of $p itself. */
    private function replay(array $settings, int $p): ?float
    {
        $key = $settings['weeks'] . '|' . $settings['trendDays'] . '|' . $settings['reservationWeight'] . '|' . $p;
        if (!array_key_exists($key, $this->replayMemo)) {
            $this->replayMemo[$key] = $this->compute($p, $p, $settings)['covers'] ?? null;
        }
        return $this->replayMemo[$key];
    }

    /** Usable days in [asOf − $span, asOf) that have a Base (the same days for every K, since K ≥ 1). */
    private function forecastableDays(int $asOf, int $span): array
    {
        $out = [];
        for ($p = $asOf - $span; $p < $asOf; $p++) {
            if (isset($this->usable[$p]) && $this->base($p, $p, self::WEEKS[0]) !== null) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @return array{weeks:int,trendDays:int,reservationWeight:float} */
    private function tune(int $asOf): array
    {
        if (isset($this->tuneMemo[$asOf])) {
            return $this->tuneMemo[$asOf];
        }
        if (!$this->selfTuning) {
            return $this->tuneMemo[$asOf] = self::DEFAULT_SETTINGS;
        }
        $days = $this->forecastableDays($asOf, self::TUNING_DAYS);
        if (count($days) < self::TUNING_MIN_DAYS) {
            return $this->tuneMemo[$asOf] = self::DEFAULT_SETTINGS;
        }
        $best = null;
        $bestError = INF;
        foreach ($this->candidates as $candidate) {
            $error = 0.0;
            foreach ($days as $p) {
                $error += abs($this->replay($candidate, $p) - $this->usable[$p]);
            }
            if ($error < $bestError - self::TIE_EPSILON) {
                $best = $candidate;
                $bestError = $error;
            }
        }

        return $this->tuneMemo[$asOf] = $best;
    }

    /** Day $p's own walk-forward forecast: tuned as of $p, replayed as of $p. */
    private function tunedCovers(int $p): ?float
    {
        if (!array_key_exists($p, $this->tunedMemo)) {
            $this->tunedMemo[$p] = $this->replay($this->tune($p), $p);
        }
        return $this->tunedMemo[$p];
    }

    /** Nearest-rank 80th percentile of the tuned forecasts' relative misses over the 56 days before asOf. */
    private function rangeError(int $asOf): float
    {
        if (isset($this->errorMemo[$asOf])) {
            return $this->errorMemo[$asOf];
        }
        $misses = [];
        foreach ($this->forecastableDays($asOf, self::RANGE_DAYS) as $p) {
            $misses[] = self::relativeMiss((float) $this->tunedCovers($p), $this->usable[$p]);
        }
        if (count($misses) < self::RANGE_MIN_DAYS) {
            return $this->errorMemo[$asOf] = self::RANGE_FALLBACK;
        }
        sort($misses);

        return $this->errorMemo[$asOf] = $misses[(int) ceil(self::P80 * count($misses)) - 1];
    }

    private static function relativeMiss(float $forecast, int $actual): float
    {
        if ($actual === 0) {
            return $forecast == 0.0 ? 0.0 : 1.0;
        }
        return abs($forecast - $actual) / $actual;
    }

    private static function toInt(string $day): int
    {
        return intdiv((new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(), 86400);
    }

    private static function toDay(int $n): string
    {
        return gmdate('Y-m-d', $n * 86400);
    }
}
