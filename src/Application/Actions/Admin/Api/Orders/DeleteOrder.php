<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Orders;

use Application\Http\JsonResponse;
use Doctrine\ORM\EntityManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /admin/api/orders/{id}`: removes an order for good -- a HARD delete of ANY order (open, paid or voided),
 * unlike the floor apps, which only cancel. The order, its lines (with their extras and cancellation records), its
 * rounds and its payments are gone, so it stops counting in Reports, the Dashboard and the Forecast. Not audited.
 *
 * Only `order_payments` (cascade) and `take_out_requests` (set null) have a foreign key to the order; every other
 * child row is deleted here, children first, in one transaction behind a row lock. What is deliberately NOT touched:
 * stock (a tracked item's quantity is not given back -- nobody can say whether the food was made), a booking the
 * order was opened from (it stays `arrived`), and a take-away request (it stays accepted, without an order).
 *
 * 404 when the order is already gone. Answers {@see ListData::payload()} for the day and menu tab on screen.
 */
final class DeleteOrder
{
    public function __construct(private EntityManager $em, private ListData $list)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $db = $this->em->getConnection();

        $deleted = $id > 0 && $db->transactional(static function () use ($db, $id): bool {
            if ($db->fetchOne('SELECT id FROM orders WHERE id = :id FOR UPDATE', ['id' => $id]) === false) {
                return false;
            }
            $lines = 'SELECT id FROM order_entries WHERE order_id = :id';
            $db->executeStatement("DELETE FROM order_entry_extras WHERE order_entry_id IN ({$lines})", ['id' => $id]);
            $db->executeStatement("DELETE FROM order_entry_cancellations WHERE order_entry_id IN ({$lines})", ['id' => $id]);
            $db->executeStatement('DELETE FROM order_entries WHERE order_id = :id', ['id' => $id]);
            $db->executeStatement('DELETE FROM order_entry_groups WHERE order_id = :id', ['id' => $id]);
            $db->executeStatement('DELETE FROM orders WHERE id = :id', ['id' => $id]);

            return true;
        });
        if (!$deleted) {
            return JsonResponse::error($response, 404, 'not_found', 'Η παραγγελία δεν βρέθηκε');
        }
        // Entities already in memory may still be the deleted rows.
        $this->em->clear();

        return JsonResponse::ok($response, $this->list->payloadFromQuery($request->getQueryParams()));
    }
}
