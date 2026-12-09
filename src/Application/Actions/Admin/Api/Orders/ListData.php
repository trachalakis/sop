<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Orders;

use Application\Http\JsonResponse;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Domain\Repositories\OrdersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * `GET /admin/api/orders?period=&from=&to=&kind=&offset=` - the back-office Orders list. {@see self::payload()} is the
 * one builder: the page action and every fetch answer it, so first paint and a refresh cannot disagree.
 *
 * B13's period tokens are `today|yesterday|last7|last30|custom`; they are mapped onto {@see ReportPeriod} here (never
 * passed through its own `sanitise`). "Today" is the TRADING day (05:00 to 02:00 Athens), so at 02:30 it is still
 * yesterday's calendar date. The Last-30-days preset spans 30 trading days, but a custom range may reach back to the
 * trading day of the earliest order in the database (today when there is none): `minDate = floor`, and a custom range
 * is clamped into [floor, today]. There is no reporting cut-off (removed 2026-12-09). Anything unusable (garbled
 * token, bad or reversed dates) opens today - never a 422.
 */
final class ListData
{
    public const LIMIT = 100;
    public const HISTORY_DAYS = 30;
    private const PRESETS = ['today', 'yesterday', 'last7', 'last30', 'custom'];

    public function __construct(private OrdersRepository $orders)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payloadFromQuery($request->getQueryParams()));
    }

    /** The one parser for the query, shared by the API and the page action. */
    public function payloadFromQuery(array $q, ?DateTimeInterface $now = null): array
    {
        $str = static fn(string $k): ?string => isset($q[$k]) && is_string($q[$k]) ? $q[$k] : null;
        $offset = $str('offset');

        return $this->payload(
            $str('period'),
            $str('from'),
            $str('to'),
            $str('kind'),
            $offset !== null && ctype_digit($offset) && strlen($offset) < 9 ? (int) $offset : 0,
            $now
        );
    }

    public function payload(
        ?string $period,
        ?string $from,
        ?string $to,
        ?string $kind,
        ?int $offset = 0,
        ?DateTimeInterface $now = null
    ): array {
        $zone = new DateTimeZone(ReportPeriod::TIMEZONE);
        $nowAthens = $now === null
            ? new DateTimeImmutable('now', $zone)
            : DateTimeImmutable::createFromInterface($now)->setTimezone($zone);

        $today = ReportPeriod::tradingDayOf($nowAthens)->format('Y-m-d');
        $min = self::shift($today, -(self::HISTORY_DAYS - 1)); // the Last-30-days preset start
        $floor = $this->floor($nowAthens, $today);               // the custom-range floor (pick any date back to here)

        [$preset, $fromKey, $toKey] = $this->resolve($period, $from, $to, $today, $min, $floor);
        $window = $this->window($preset, $fromKey, $toKey, $nowAthens);
        if ($window === null) { // cannot happen for validated keys; belt and braces
            [$preset, $fromKey, $toKey] = ['today', $today, $today];
            $window = ReportPeriod::for('today', null, null, $nowAthens);
        }

        $kind = in_array($kind, ['table', 'takeaway'], true) ? $kind : null;
        $offset = max(0, $offset ?? 0);

        $agg = $this->orders->summaryAggregate($window->start, $window->end, $kind);
        $counts = $this->orders->kindCounts($window->start, $window->end);
        $rows = $this->orders->summaryRows($window->start, $window->end, $kind, self::LIMIT, $offset);

        $days = (int) (new DateTimeImmutable($fromKey))->diff(new DateTimeImmutable($toKey))->days + 1;

        return [
            'serverNow' => $nowAthens->format(DATE_ATOM),
            'period' => [
                'preset' => $preset,
                'from' => $fromKey,
                'to' => $toKey,
                'minDate' => $floor,
                'maxDate' => $today,
                'days' => $days,
                'rangeLine' => $window->label,
                'singleDay' => $fromKey === $toKey,
                'toToday' => $toKey === $today,
            ],
            'kinds' => [
                ['key' => 'all', 'count' => $counts['all']],
                ['key' => 'table', 'count' => $counts['table']],
                ['key' => 'takeaway', 'count' => $counts['takeaway']],
            ],
            'kpis' => [
                'orders' => $agg['orders'],
                'sales' => round($agg['sales'], 2),
                // Sales over PAID orders; null (the UI's "—") when none were paid.
                'averageOrder' => $agg['paidCount'] > 0 ? round($agg['sales'] / $agg['paidCount'], 2) : null,
                // The range's per-trading-day note; null for a single day or a range with no trading day.
                'salesPerDay' => $fromKey !== $toKey && $agg['tradingDays'] > 0
                    ? round($agg['sales'] / $agg['tradingDays'], 2) : null,
                'notPaid' => round($agg['notPaid'], 2),
                'paidCount' => $agg['paidCount'],
                'unpaidCount' => $agg['unpaidCount'],
                'voidedCount' => $agg['voidedCount'],
                'tradingDays' => $agg['tradingDays'],
            ],
            'rows' => array_map(fn(array $r) => $this->row($r, $zone), $rows),
            'total' => $agg['orders'],
            'limit' => self::LIMIT,
            'offset' => $offset,
        ];
    }

    /** The trading day of the earliest order in the database, never after today; today when there is no order. */
    private function floor(DateTimeImmutable $nowAthens, string $today): string
    {
        $earliest = $this->orders->earliestCreatedAt();
        if ($earliest === null) {
            return $today;
        }

        return min($today, ReportPeriod::tradingDayOf($earliest->setTimezone($nowAthens->getTimezone()))->format('Y-m-d'));
    }

    /** @return array{0: string, 1: string, 2: string} preset, from, to (Y-m-d, inside [min, today]) */
    private function resolve(?string $period, ?string $from, ?string $to, string $today, string $min, string $floor): array
    {
        $period = in_array($period, self::PRESETS, true) ? $period : 'today';

        switch ($period) {
            case 'yesterday':
                $y = self::shift($today, -1);

                return ['yesterday', $y, $y];
            case 'last7':
                return ['last7', self::shift($today, -6), $today];
            case 'last30':
                return ['last30', $min, $today];
            case 'custom':
                $f = self::validDay($from);
                $t = self::validDay($to);
                if ($f === null || $t === null || $f > $t) {
                    return ['today', $today, $today];
                }
                $clamp = static fn(string $d): string => max($floor, min($today, $d));

                return ['custom', $clamp($f), $clamp($t)];
            default:
                return ['today', $today, $today];
        }
    }

    private function window(string $preset, string $from, string $to, DateTimeImmutable $now): ?ReportPeriod
    {
        try {
            return match ($preset) {
                'today', 'yesterday' => ReportPeriod::for($preset, null, null, $now),
                default => ReportPeriod::for('custom', $from, $to, $now),
            };
        } catch (Throwable) {
            return null;
        }
    }

    private static function validDay(?string $d): ?string
    {
        if ($d === null || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $d;
    }

    private static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    private function row(array $r, DateTimeZone $zone): array
    {
        $people = $r['adults'] + $r['minors'];
        if ($r['kind'] === 'takeaway') {
            $where = 'Παραλαβή' . ($r['ticketNumber'] !== null ? ' #' . $r['ticketNumber'] : '');
            if ($r['customerName'] !== null && $r['customerName'] !== '') {
                $where .= ' · ' . $r['customerName'];
            }
        } else {
            $where = '«' . ($r['tableName'] ?? '—') . '»' . ($people > 0 ? ' · ' . $people . ($people === 1 ? ' άτομο' : ' άτομα') : '');
        }

        $created = new DateTimeImmutable($r['createdAt']);

        return [
            'id' => $r['id'],
            'no' => '#' . $r['id'],
            'kind' => $r['kind'],
            'where' => $where,
            'waiter' => $r['waiter'],
            'items' => $r['items'],
            'total' => round($r['total'], 2),
            'status' => $r['voided'] ? 'voided' : ($r['paid'] ? 'paid' : 'unpaid'),
            'createdAt' => $r['createdAt'],
            'tradingDay' => ReportPeriod::tradingDayOf($created->setTimezone($zone))->format('Y-m-d'),
        ];
    }
}
