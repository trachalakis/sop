<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Http\JsonResponse;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Reservation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /admin/api/reservations/{id}`: removes the booking for good -- a HARD delete, unlike the Reservations
 * app, which only cancels. An order opened from the booking keeps existing and simply loses the link
 * (`orders.reservation_id` has no foreign key to do that for us). 404 when the booking is already gone.
 * Answers {@see ListData::payload()} for the day on screen (`?date=`, today when absent).
 */
final class DeleteReservation
{
    public function __construct(private EntityManager $em, private ListData $list)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $reservation = $id > 0 ? $this->em->find(Reservation::class, $id) : null;
        if ($reservation === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κράτηση δεν βρέθηκε');
        }

        $this->em->wrapInTransaction(function () use ($reservation, $id): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE orders SET reservation_id = NULL WHERE reservation_id = :id',
                ['id' => $id]
            );
            $this->em->remove($reservation);
        });
        // Orders already in memory may still point at the deleted row.
        $this->em->clear();

        $date = $request->getQueryParams()['date'] ?? null;

        return JsonResponse::ok($response, $this->list->payload(is_string($date) ? $date : null));
    }
}
