<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Actions\ReservationsApp\Api\ReservationRefusal;
use Application\Actions\ReservationsApp\Api\ReservationWriter;
use Application\Http\JsonResponse;
use Doctrine\ORM\EntityManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/reservations/{id}`: the back-office edit form. The body carries only what changed, out of `name`,
 * `telephone`, `adults`, `minors`, `dateTime` (Athens wall time, no offset), `customerRequests`, `comments`,
 * `status`, `tables` (active table names) and `durationMinutes`. Every rule is the Reservations app's own
 * ({@see ReservationWriter::editAll()}: one write, validated first; the duration is snapped and capped there; a
 * cancelled or no-show booking loses its tables), so the two screens cannot write a booking differently.
 * 422 `fields` on a refusal, 404 when the booking is gone, 400 for a body that is not an object.
 * Answers {@see ListData::payload()} for the day on screen (`?date=`), which may no longer hold the booking.
 */
final class EditReservation
{
    public function __construct(private ReservationWriter $writer, private ListData $list, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        try {
            $this->writer->editAll((int) ($args['id'] ?? 0), $body);
        } catch (ReservationRefusal $refusal) {
            return ReservationWriter::refuse($response, $refusal);
        }
        $this->em->clear();

        $date = $request->getQueryParams()['date'] ?? null;

        return JsonResponse::ok($response, $this->list->payload(is_string($date) ? $date : null));
    }
}
