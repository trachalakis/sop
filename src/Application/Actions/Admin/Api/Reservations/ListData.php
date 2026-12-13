<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Actions\ReservationsApp\Api\ListData as AppListData;
use Application\Http\JsonResponse;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/reservations`: today's reservations as a plain list, earliest first -- the back-office page's
 * props and the answer of its one write (the delete). "Today" is the Reservations app's own trading day
 * (`[05:00, next 05:00)` Athens), read through the app's builder so the two screens cannot disagree on which
 * bookings belong to the day. Every status is listed (a cancelled booking is still a row someone may want gone).
 */
final class ListData
{
    public function __construct(private AppListData $day)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    public function payload(?DateTimeInterface $now = null): array
    {
        $day = $this->day->payload(null, $now);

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

        return ['date' => $day['date'], 'serverNow' => $day['serverNow'], 'reservations' => $rows];
    }
}
