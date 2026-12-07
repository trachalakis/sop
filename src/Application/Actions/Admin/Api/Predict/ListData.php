<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Predict;

use Application\Http\JsonResponse;
use Application\Services\Forecast\ForecastModel;
use Application\Services\Forecast\ForecastReads;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Domain\Entities\ForecastExcludedDay;
use Domain\Repositories\ForecastExcludedDaysRepository;
use IntlDateFormatter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/predict?date=YYYY-MM-DD` -- the Forecast page (spec `2026-12-07-forecast-page-design`, "Backend").
 * {@see self::payload()} is the one builder: the page props, every re-read and both exclusion writes answer it.
 *
 * A missing or garbled date opens today (the trading day), never a 422; any well-formed past or future date is
 * honoured. One {@see ForecastModel} per request, over the daily series, the excluded days and the bookings; the
 * covers forecast is the model's, and every other figure (sales, take-away, each item's count and weight) is derived
 * the same way: Σ over the forecast's `basedOn` days of weight × that day's figure, × the forecast's `factor` (so
 * trend and bookings reach them consistently). Ranges use the forecast's `error`: value × (1 ∓ error) for covers and
 * money, {@see ForecastModel::itemRange()} for item counts.
 *
 * Actual figures appear only for days before today that had any orders (an excluded day included: it stops being
 * history, not being a day). Money is numbers; the client formats. No hydrated orders: {@see ForecastReads}.
 */
final class ListData
{
    private const DATE_LABEL = 'EEEE d MMMM y';
    private const CELL_LABEL = 'EEE d/M';
    private const LIST_LABEL = 'EEE d MMM y';

    /** Extra history loaded beyond the deepest look-back, per the plan. */
    private const MARGIN_WEEKS = 8;
    /**
     * How far before the earliest forecast target the model can reach before its own 104-week base look-back: a
     * range sample (56 days) of tuned forecasts, each tuned over 28 days, each with a trend of up to 14 days.
     */
    private const REPLAY_DEPTH_DAYS = ForecastModel::RANGE_DAYS + ForecastModel::TUNING_DAYS + 14;

    public function __construct(private ForecastReads $reads, private ForecastExcludedDaysRepository $excluded)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload(self::queryDate($request->getQueryParams())));
    }

    /** `?date=` as a string, or null. Shared by the page action and the writes. */
    public static function queryDate(array $query): ?string
    {
        return isset($query['date']) && is_string($query['date']) ? $query['date'] : null;
    }

    /** A real calendar 'Y-m-d', else null. */
    public static function validDay(?string $day): ?string
    {
        if ($day === null || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $day;
    }

    /** "Now" in Athens: the caller's instant, or the wall clock. */
    public static function athensNow(?DateTimeInterface $now = null): DateTimeImmutable
    {
        $zone = new DateTimeZone(ReportPeriod::TIMEZONE);

        return $now === null
            ? new DateTimeImmutable('now', $zone)
            : DateTimeImmutable::createFromInterface($now)->setTimezone($zone);
    }

    public function payload(?string $date, ?DateTimeInterface $now = null): array
    {
        $nowAthens = self::athensNow($now);
        $dayStart = ReportPeriod::tradingDayOf($nowAthens);
        $today = $dayStart->format('Y-m-d');
        $liveOffset = $nowAthens->getTimestamp() - $dayStart->getTimestamp();
        $date = self::validDay($date) ?? $today;

        $monday = self::shift($date, -((int) self::utc($date)->format('N') - 1));
        $week = array_map(static fn(int $i): string => self::shift($monday, $i), range(0, 6));
        $asOf = min($date, $today);

        // History: back from the earliest thing the model can be asked about, out to the latest day shown.
        $earliest = self::shift(min($monday, $today), -self::REPLAY_DEPTH_DAYS);
        $from = max(
            ReportPeriod::FORMAT_CHANGED_AT,
            self::shift($earliest, -7 * (ForecastModel::LOOKBACK_WEEKS + self::MARGIN_WEEKS)),
        );
        $to = max($week[6], $today);
        $series = $this->reads->dailySeries($from, $to);
        $bookings = $this->reads->bookings($from, max($to, self::shift($today, 1)));
        $excludedRows = $this->excluded->newestFirst();
        $excludedDays = array_map(static fn(ForecastExcludedDay $d): string => $d->getDay(), $excludedRows);

        $model = new ForecastModel($series, $excludedDays, $bookings, $today, $liveOffset);
        $hasActual = static fn(string $d): bool => $d < $today && ($series[$d]['orders'] ?? 0) > 0;

        $cells = [];
        foreach ($week as $d) {
            $f = $model->forecast($d);
            $cells[] = [
                'day' => $d,
                'label' => self::label($d, self::CELL_LABEL),
                'covers' => $f === null ? null : self::range($f['covers'], $f['error'], 1),
                'actual' => $hasActual($d) ? $series[$d]['covers'] : null,
                'booked' => array_sum(array_column($bookings[$d] ?? [], 'covers')),
                'excluded' => in_array($d, $excludedDays, true),
            ];
        }

        $accuracy = $model->accuracy();

        return [
            'serverNow' => $nowAthens->format(DATE_ATOM),
            'today' => $today,
            'date' => $date,
            'dateLabel' => self::label($date, self::DATE_LABEL),
            'isPast' => $date < $today,
            'staleDays' => $this->staleDays($model, $series, $asOf),
            'week' => $cells,
            'prevWeek' => self::shift($date, -7),
            'nextWeek' => self::shift($date, 7),
            'day' => $this->day($model, $date, $hasActual($date) ? $series[$date] : null),
            'accuracy' => [
                'days' => array_map(static fn(array $r): array => [
                    'day' => $r['day'],
                    'label' => self::label($r['day'], self::LIST_LABEL),
                    'forecast' => round($r['forecast'], 1),
                    'actual' => $r['actual'],
                    'missPct' => $r['missPct'],
                ], $accuracy['days']),
                'missPct' => $accuracy['missPct'],
                'baselineMissPct' => $accuracy['baselineMissPct'],
            ],
            'excluded' => array_map(static fn(ForecastExcludedDay $d): array => [
                'day' => $d->getDay(),
                'label' => self::label($d->getDay(), self::LIST_LABEL),
                'note' => $d->getNote(),
            ], $excludedRows),
        ];
    }

    /**
     * The selected day's detail. `forecast` and every model-derived field are null (lists empty) when the model has
     * no history for it; `actual` is present for a past day with orders whatever the forecast.
     *
     * @param null|array{covers:int, orders:int} $actualRow
     */
    private function day(ForecastModel $model, string $date, ?array $actualRow): array
    {
        $f = $model->forecast($date);
        $basedOn = $f['basedOn'] ?? [];
        $days = array_column($basedOn, 'day');
        if ($actualRow !== null) {
            $days[] = $date;
        }
        $figures = $days === [] ? [] : $this->reads->dayFigures($days);
        $items = $f === null || $days === [] ? [] : $this->reads->itemFigures($days);

        $actual = null;
        if ($actualRow !== null) {
            $sales = $figures[$date]['sales'] ?? 0.0;
            $covers = $actualRow['covers'];
            $actual = [
                'covers' => $covers,
                'sales' => round($sales, 2),
                'takeAway' => round($figures[$date]['takeAway'] ?? 0.0, 2),
                'perCover' => $covers > 0 ? round($sales / $covers, 2) : null,
            ];
        }

        if ($f === null) {
            return [
                'forecast' => null,
                'actual' => $actual,
                'reservations' => null,
                'basedOn' => [],
                'trend' => null,
                'settings' => null,
                'sections' => [],
            ];
        }

        $weighted = static function (callable $value) use ($basedOn, $f): float {
            $sum = 0.0;
            foreach ($basedOn as $b) {
                $sum += $b['weight'] * $value($b['day']);
            }

            return $sum * $f['factor'];
        };
        $sales = $weighted(static fn(string $d): float => $figures[$d]['sales'] ?? 0.0);
        $takeAway = $weighted(static fn(string $d): float => $figures[$d]['takeAway'] ?? 0.0);
        $e = $f['error'];

        return [
            'forecast' => [
                'covers' => self::range($f['covers'], $e, 1),
                'sales' => self::range($sales, $e, 2),
                'takeAway' => self::range($takeAway, $e, 2),
                'perCover' => $f['covers'] > 0 ? self::range($sales / $f['covers'], $e, 2) : null,
            ],
            'actual' => $actual,
            'reservations' => [
                'booked' => $f['reservations']['booked'],
                'usual' => round($f['reservations']['usual'], 1),
                'applied' => $f['reservations']['applied'],
                'adjustment' => round($f['reservations']['adjustment'], 1),
            ],
            'basedOn' => array_map(static fn(array $b): array => [
                'day' => $b['day'],
                'label' => self::label($b['day'], self::LIST_LABEL),
                'covers' => $b['covers'],
                'weight' => round($b['weight'], 4),
            ], $basedOn),
            'trend' => round($f['trend'], 4),
            'settings' => $f['settings'],
            'sections' => $this->sections($weighted, $items, $e, $actual !== null ? ($items[$date] ?? []) : null),
        ];
    }

    /**
     * Rows keyed by menu item id across all menus, grouped by the item's current section; sections by menu then
     * position, items by forecast count (desc). Inactive items (absent from the catalogue) and items whose count
     * rounds to 0 are left out.
     *
     * @param callable(callable(string):float):float $weighted
     * @param array<string, array<int, array{quantity:int, grams:int, money:float}>> $items
     * @param null|array<int, array{quantity:int, grams:int, money:float}> $actuals the day's own, when it has actuals
     */
    private function sections(callable $weighted, array $items, float $e, ?array $actuals): array
    {
        $sections = [];
        foreach ($this->reads->catalogue() as $item) {
            $id = $item['id'];
            $count = $weighted(static fn(string $d): float => (float) ($items[$d][$id]['quantity'] ?? 0));
            if (round($count) == 0) {
                continue;
            }
            $grams = $weighted(static fn(string $d): float => (float) ($items[$d][$id]['grams'] ?? 0));
            [$low, $high] = ForecastModel::itemRange($count, $e);
            $sid = $item['sectionId'];
            $sections[$sid] ??= ['id' => $sid, 'name' => $item['sectionName'], 'raw' => 0.0, 'items' => []];
            $sections[$sid]['raw'] += $count;
            $sections[$sid]['items'][] = [
                'id' => $id,
                'name' => $item['name'],
                'count' => round($count, 1),
                'low' => $low,
                'high' => $high,
                'weightKg' => $grams > 0 ? round($grams / 1000, 2) : null,
                'actual' => $actuals === null ? null : ($actuals[$id]['quantity'] ?? 0),
            ];
        }

        $out = [];
        foreach ($sections as $section) {
            $rows = $section['items'];
            usort($rows, static fn(array $a, array $b): int => [$b['count'], $a['id']] <=> [$a['count'], $b['id']]);
            [$low, $high] = ForecastModel::itemRange($section['raw'], $e);
            $out[] = [
                'id' => $section['id'],
                'name' => $section['name'],
                'count' => round($section['raw'], 1),
                'low' => $low,
                'high' => $high,
                'actual' => $actuals === null ? null : array_sum(array_column($rows, 'actual')),
                'items' => $rows,
            ];
        }

        return $out;
    }

    /** Days from the last usable day before asOf to asOf; null when there is none in the loaded history. */
    private function staleDays(ForecastModel $model, array $series, string $asOf): ?int
    {
        $last = null;
        foreach (array_keys($series) as $d) {
            $d = (string) $d;
            if ($d < $asOf && $model->isUsable($d) && ($last === null || $d > $last)) {
                $last = $d;
            }
        }

        return $last === null ? null : (int) self::utc($last)->diff(self::utc($asOf))->days;
    }

    /** @return array{value:float, low:float, high:float} */
    private static function range(float $value, float $error, int $precision): array
    {
        return [
            'value' => round($value, $precision),
            'low' => round(max(0.0, $value * (1 - $error)), $precision),
            'high' => round($value * (1 + $error), $precision),
        ];
    }

    private static function label(string $day, string $pattern): string
    {
        $formatter = new IntlDateFormatter('el_GR', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern);

        return (string) $formatter->format(self::utc($day)->setTime(12, 0));
    }

    private static function utc(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }

    private static function shift(string $day, int $days): string
    {
        return self::utc($day)->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
