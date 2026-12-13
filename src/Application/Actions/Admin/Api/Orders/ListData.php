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

/**
 * `GET /admin/api/orders?date=&kind=&offset=` - the back-office Orders list: ONE trading day's orders (owner,
 * 2026-12-13: no ranges - the page follows the back-office Reservations page, a day with previous / next arrows).
 * {@see self::payload()} is the one builder: the page action and every fetch answer it, so first paint and a refresh
 * cannot disagree.
 *
 * A day is the trading day `[05:00, next 05:00)` Athens - the full 24 hours, so every order falls on exactly one day
 * (Reports stop at 02:00; an order rung up between 02:00 and 05:00 is listed here and not counted there). "Today" is
 * the trading day too, so at 02:30 it is still yesterday's calendar date. A day is
 * clamped into [minDate, today], where `minDate` is the trading day of the earliest order in the database (today when
 * there is none) - no order exists outside that span. A missing or garbled date opens today - never a 422.
 */
final class ListData
{
    public const LIMIT = 100;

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
            $str('date'),
            $str('kind'),
            $offset !== null && ctype_digit($offset) && strlen($offset) < 9 ? (int) $offset : 0,
            $now
        );
    }

    public function payload(?string $date, ?string $kind, ?int $offset = 0, ?DateTimeInterface $now = null): array
    {
        $zone = new DateTimeZone(ReportPeriod::TIMEZONE);
        $nowAthens = $now === null
            ? new DateTimeImmutable('now', $zone)
            : DateTimeImmutable::createFromInterface($now)->setTimezone($zone);

        $today = ReportPeriod::tradingDayOf($nowAthens)->format('Y-m-d');
        $floor = $this->floor($nowAthens, $today);
        $day = self::validDay($date);
        $day = $day === null ? $today : max($floor, min($today, $day));

        // The whole [05:00, next 05:00), so an order rung up between 02:00 and 05:00 still appears on its day.
        $start = new DateTimeImmutable($day . ' 05:00:00', $zone);
        $end = $start->modify('+1 day');

        $kind = in_array($kind, ['table', 'takeaway'], true) ? $kind : null;
        $offset = max(0, $offset ?? 0);

        $agg = $this->orders->summaryAggregate($start, $end, $kind);
        $counts = $this->orders->kindCounts($start, $end);
        $rows = $this->orders->summaryRows($start, $end, $kind, self::LIMIT, $offset);

        return [
            'serverNow' => $nowAthens->format(DATE_ATOM),
            'date' => $day,
            'today' => $today,
            'minDate' => $floor,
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
                'notPaid' => round($agg['notPaid'], 2),
                'paidCount' => $agg['paidCount'],
                'unpaidCount' => $agg['unpaidCount'],
                'voidedCount' => $agg['voidedCount'],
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

    private static function validDay(?string $d): ?string
    {
        if ($d === null || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $d;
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
