<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Actions\ReservationsApp\Api\ListData as AppListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/reservations?date=YYYY-MM-DD`: one day's reservations as a plain list, earliest first -- the
 * back-office page's props and the answer of its one write (the delete). A day is the Reservations app's own
 * trading day (`[05:00, next 05:00)` Athens), read through the app's builder so the two screens cannot disagree on
 * which bookings belong to it. Any real date, past or future, is honoured; a missing or garbled one opens today
 * (never a 422). `today` is the current trading day, for the page's "back to today". Every status is listed (a
 * cancelled booking is still a row someone may want gone).
 */
final class ListData
{
    public function __construct(private AppListData $day)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $date = $request->getQueryParams()['date'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($date) ? $date : null));
    }

    public function payload(?string $date = null, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? new DateTimeImmutable('now', HoursSupport::zone()));
        $day = $this->day->payload($date, $now);
        $today = ReportPeriod::lastTradingDay($now)->format('Y-m-d');

        $rows = [];
        foreach ($day['reservations'] as $r) {
            $start = new DateTimeImmutable($r['dateTime']);
            $rows[] = [
                'id' => $r['id'],
                'time' => $start->format('H:i'),
                // A booking after midnight still belongs to the trading day that started the day before.
                'nextDay' => $start->format('Y-m-d') !== $day['date'],
                'name' => $r['name'],
                'telephone' => $r['telephone'],
                'adults' => $r['adults'],
                'minors' => $r['minors'],
                'tables' => $r['tables'],
                'status' => $r['status'],
                'notes' => trim($r['customerRequests'] . "\n" . $r['comments']),
            ];
        }

        return ['date' => $day['date'], 'today' => $today, 'serverNow' => $day['serverNow'], 'reservations' => $rows];
    }
}
