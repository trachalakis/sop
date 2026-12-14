<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Actions\ReservationsApp\Api\ListData as AppListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\ReservationSerializer;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Reservation;
use Domain\Repositories\ReservationsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/reservations?date=YYYY-MM-DD`: one day's reservations as a plain list, earliest first -- the
 * back-office page's props and the answer of its one write (the delete). A day is the Reservations app's own
 * trading day (`[05:00, next 05:00)` Athens), read through the app's builder so the two screens cannot disagree on
 * which bookings belong to it. Any real date, past or future, is honoured; a missing or garbled one opens today
 * (never a 422). `today` is the current trading day, for the page's "back to today". Every status is listed (a
 * cancelled booking is still a row someone may want gone). A row carries everything the page's details drawer
 * shows, so opening one costs no request: `email` and `createdAt` are the two fields the app's own row lacks.
 */
final class ListData
{
    public function __construct(private AppListData $day, private ReservationsRepository $reservations)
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

        // The app's builder decides WHICH bookings are the day's; the rows are built from the same entities.
        $entities = [];
        $ids = array_column($day['reservations'], 'id');
        foreach ($ids === [] ? [] : $this->reservations->findBy(['id' => $ids]) as $entity) {
            $entities[$entity->getId()] = $entity;
        }
        $rows = [];
        foreach ($ids as $id) {
            if (isset($entities[$id])) {
                $rows[] = self::row($entities[$id]);
            }
        }

        return [
            'date' => $day['date'],
            'today' => $today,
            'serverNow' => $day['serverNow'],
            // The active tables by name, in floor order: what the edit form offers.
            'tables' => array_column($day['tables'], 'name'),
            'reservations' => $rows,
        ];
    }

    /**
     * One booking as the page lists it -- the day list and the search results share it. Built over the Reservations
     * app's own row, so times, tables and status read the same on both screens.
     */
    public static function row(Reservation $reservation): array
    {
        $r = ReservationSerializer::row($reservation, false);
        $start = new DateTimeImmutable($r['dateTime']);

        return [
            'id' => $r['id'],
            'time' => $start->format('H:i'),
            // A booking after midnight still belongs to the trading day that started the day before.
            'nextDay' => (int) $start->format('G') < 5,
            'name' => $r['name'],
            'telephone' => $r['telephone'],
            'adults' => $r['adults'],
            'minors' => $r['minors'],
            'tables' => $r['tables'],
            'status' => $r['status'],
            'notes' => trim($r['customerRequests'] . "\n" . $r['comments']),
            // Details only (the drawer): the booking's own calendar day, its length and end, and the two texts apart.
            'day' => $start->format('Y-m-d'),
            'endTime' => (new DateTimeImmutable($r['endTime']))->format('H:i'),
            'durationMinutes' => $r['durationMinutes'],
            'customerRequests' => $r['customerRequests'],
            'comments' => $r['comments'],
            'email' => trim((string) $reservation->getEmailAddress()),
            'createdAt' => HoursSupport::athens($reservation->getCreatedAt())->format('Y-m-d H:i'),
        ];
    }
}
