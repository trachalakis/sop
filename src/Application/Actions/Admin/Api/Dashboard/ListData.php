<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Dashboard;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\TimesheetSerializer;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use Application\Services\ScansReportService;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\ReservationsRepository;
use Domain\Repositories\ScansRepository;
use Domain\Services\PrinterHealth;
use IntlDateFormatter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/dashboard`: everything the back-office Dashboard draws, in one payload. The page's props are this
 * same payload, so first paint and every poll cannot disagree.
 *
 * Every figure is an existing service's, over the **current trading day** -- `ReportPeriod::for('today', ...)`,
 * 05:00 to 02:00 in Athens -- so the Dashboard cannot disagree with Reports for the same day:
 *
 *  - `kpis.sales|guests` are `ReportService::overview()`'s, their `delta` the percent change against the same
 *    weekday last week to the same time of day (the overview's own `comparison`). **`perGuest` is derived**, not a
 *    new service figure: total sales / total guests, and its delta from the same two figures' comparisons. A delta
 *    is **absent** when there is no comparison (null: the comparison day held no order) or it is zero (a percentage
 *    of nothing).
 *  - `kpis.orders` is `ReportService::orderCounts()`; it takes no delta.
 *  - `chart` is the overview's per-hour sales, `total` their sum (so the bars add up to the figure beside them).
 *  - `topItems` is `ReportService::topItems()` (the five biggest by money).
 *  - `rightNow` is live: open tables (`ReportService::openTables`), the trading day's reservations still to come
 *    (`occupies()` and starting after now; `next` names the earliest), take-away money owed (the open orders with
 *    no table, summed as `Order::getPrice()` like the Take-away app), and printers that are active but not
 *    answering (`PrinterHealth` NEVER_SEEN or NOT_SEEN -- a printer never heard from is not known to be working).
 *  - `staff`: `onNow` is the number of `names`, the people with an open shift `TimesheetSerializer::isOnShift()`
 *    calls running (one population, so the two always agree), hours and wage `ScansReportService::buildReport()`
 *    over the scans checked in within the trading day (closed shifts only, as everywhere else), and
 *    `wageShareOfSales` = wage / sales, 0 when nothing sold.
 *
 * A period before the format cutoff, or an empty source, answers zeroes and empty lists, never an error: `overview()`
 * and the other services already do. "Now" is built in Athens, since nothing sets PHP's default timezone.
 * `serverNow` is ISO 8601 with the offset; the client has no clock of its own.
 */
final class ListData
{
    private const TOP_ITEMS = 5;
    private const DATE_PATTERN = 'EEEE d MMMM';

    public function __construct(
        private ReportService $reports,
        private ScansReportService $scansReport,
        private ScansRepository $scans,
        private ReservationsRepository $reservations,
        private OrdersRepository $orders,
        private PrintersRepository $printers,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    public function payload(?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? new DateTimeImmutable('now', HoursSupport::zone()));
        $period = ReportPeriod::for('today', null, null, $now);

        $overview = $this->reports->overview($period);
        $counts = $this->reports->orderCounts($period);
        $kpis = $overview['kpis'];
        $sales = (float) $kpis['sales']['value'];

        $bars = array_map(
            static fn(array $hour): array => ['hour' => (int) $hour['hour'], 'money' => (float) $hour['sales']],
            $overview['hours']
        );

        return [
            'serverNow' => $now->format('c'),
            'dateLine' => self::dateLine($period, $now),
            'kpis' => [
                'sales' => self::kpi($kpis['sales']['value'], $kpis['sales']['comparison']),
                'guests' => self::kpi($kpis['guests']['value'], $kpis['guests']['comparison']),
                'perGuest' => self::perGuest($kpis['sales'], $kpis['guests']),
                'orders' => [
                    'value' => $counts['orders'],
                    'atTable' => $counts['atTable'],
                    'takeAway' => $counts['takeAway'],
                ],
            ],
            'chart' => [
                'bars' => $bars,
                'total' => array_sum(array_column($bars, 'money')),
            ],
            'topItems' => array_map(
                static fn(array $row): array => [
                    'rank' => $row['rank'],
                    'name' => $row['name'],
                    'category' => $row['category'],
                    'quantity' => $row['quantity'],
                    'money' => $row['money'],
                ],
                $this->reports->topItems($period, null, self::TOP_ITEMS)
            ),
            'rightNow' => [
                'openTables' => [
                    'count' => $overview['openTables']['count'],
                    'total' => $overview['openTables']['total'],
                    'guests' => $overview['openTables']['guests'],
                ],
                'reservations' => $this->reservationsLeft($period, $now),
                'takeAway' => $this->takeAwayOwed(),
                'printersOffline' => ['count' => $this->printersOffline($now)],
            ],
            'staff' => $this->staff($period, $now, $sales),
        ];
    }

    /**
     * @return array{value: float|int, delta?: float}
     */
    private static function kpi(float|int $value, float|int|null $comparison): array
    {
        $kpi = ['value' => $value];
        $delta = self::delta((float) $value, $comparison === null ? null : (float) $comparison);
        if ($delta !== null) {
            $kpi['delta'] = $delta;
        }

        return $kpi;
    }

    /**
     * Sales / guests, today and the comparison day, from the two figures' own values and comparisons. Zero guests is
     * a zero tile with no delta, never a division by zero.
     *
     * @param array{value: float|int, comparison: float|int|null} $sales
     * @param array{value: float|int, comparison: float|int|null} $guests
     * @return array{value: float, delta?: float}
     */
    private static function perGuest(array $sales, array $guests): array
    {
        $now = $guests['value'] > 0 ? (float) $sales['value'] / $guests['value'] : 0.0;
        $was = $sales['comparison'] !== null && $guests['comparison'] !== null && $guests['comparison'] > 0
            ? (float) $sales['comparison'] / $guests['comparison']
            : null;

        return self::kpi(round($now, 2), $was === null ? null : round($was, 2));
    }

    /** Percent change to one decimal; null when there is no comparison or nothing to take a percentage of. */
    private static function delta(float $value, ?float $comparison): ?float
    {
        if ($comparison === null || $comparison <= 0.0) {
            return null;
        }

        return round(($value - $comparison) / $comparison * 100, 1);
    }

    /**
     * What is still to come today: occupying bookings whose time is ahead of now, from a 05:00-to-05:00 partition (as
     * the Reservations app has it, so a 01:00 booking is last night's and a 03:00 one is not lost).
     *
     * @return array{count: int, guests: int, next: ?array{time: string, name: string, size: int}}
     */
    private function reservationsLeft(ReportPeriod $period, DateTimeImmutable $now): array
    {
        $upcoming = array_values(array_filter(
            $this->reservations->reservationsForTradingDay($period->start, $period->start->modify('+1 day')),
            static fn($r): bool => $r->getStatusEnum()->occupies() && $r->getDateTime() > $now
        ));

        $guests = 0;
        foreach ($upcoming as $r) {
            $guests += $r->getAdults() + $r->getMinors();
        }
        $next = $upcoming[0] ?? null;

        return [
            'count' => count($upcoming),
            'guests' => $guests,
            'next' => $next === null ? null : [
                'time' => HoursSupport::athens($next->getDateTime())->format('H:i'),
                'name' => $next->getName(),
                'size' => $next->getAdults() + $next->getMinors(),
            ],
        ];
    }

    /** @return array{count: int, total: float} */
    private function takeAwayOwed(): array
    {
        $owed = 0.0;
        $orders = $this->orders->findActiveTakeOutOrders();
        foreach ($orders as $order) {
            $owed += $order->getPrice();
        }

        return ['count' => count($orders), 'total' => round($owed, 2)];
    }

    private function printersOffline(DateTimeImmutable $now): int
    {
        $offline = 0;
        foreach ($this->printers->findAll() as $printer) {
            if (in_array(PrinterHealth::of($printer, $now), [PrinterHealth::NEVER_SEEN, PrinterHealth::NOT_SEEN], true)) {
                $offline++;
            }
        }

        return $offline;
    }

    /** @return array{onNow: int, names: list<string>, hoursToday: int, wageToday: float, wageShareOfSales: float} */
    private function staff(ReportPeriod $period, DateTimeImmutable $now, float $sales): array
    {
        $scans = $this->scans->scansForTradingDay($period->start, $period->end);
        $report = $this->scansReport->buildReport($scans, $now);

        // On shift now is ONE population, so the count and the chips cannot disagree: the open shifts that
        // TimesheetSerializer::isOnShift() calls running (checked in on now's Athens calendar day, as the sidebar badge
        // and the Attendance page have it), already begun, one entry per person. It is deliberately not the trading-day
        // window above: a 04:30 prep cook still in at 10:00 checked in before 05:00 and is genuinely on shift.
        $names = [];
        foreach ($this->scans->scansCheckedInOnDay($now) as $scan) {
            if ($scan->getCheckIn() <= $now && TimesheetSerializer::isOnShift($scan, $now)) {
                $names[$scan->getUser()->getId()] = $scan->getUser()->getFullName();
            }
        }
        $names = array_values($names);
        $wage = round($report['salaries'], 2);

        return [
            'onNow' => count($names),
            'names' => $names,
            'hoursToday' => $report['manHours'] * 60 + $report['manMinutes'],
            'wageToday' => $wage,
            'wageShareOfSales' => $sales > 0 ? $report['salaries'] / $sales : 0.0,
        ];
    }

    /** "Σάββατο 7 Νοεμβρίου · 16:45": the trading day's own date (a 01:00 look is still the evening before) and now. */
    private static function dateLine(ReportPeriod $period, DateTimeImmutable $now): string
    {
        $formatter = new IntlDateFormatter('el_GR', IntlDateFormatter::NONE, IntlDateFormatter::NONE, ReportPeriod::TIMEZONE, null, self::DATE_PATTERN);

        return $formatter->format($period->start) . ' · ' . $now->format('H:i');
    }
}
