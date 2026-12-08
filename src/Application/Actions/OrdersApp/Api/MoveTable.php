<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\Table;
use Domain\Repositories\OrdersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/orders/{id}/move` `{tableId}`: seat the whole order at another, free table (spec "Move a table").
 *
 * Inside the writer's transaction both table advisory locks ({@see OpenTable::LOCK_NAMESPACE}, lower id first) are
 * taken before "is anything open there?" is asked, so a move and an open cannot both claim the table (409 `taken`).
 * A linked booking's `tables` follows: the old table's name is replaced by the new one, or `[new]` if the list is empty.
 */
final class MoveTable
{
    public function __construct(private OrderWriter $writer, private EntityManager $em, private OrdersRepository $orders)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = LineSupport::body($request);
        if ($body === null) {
            return LineSupport::badBody($response);
        }
        $tableId = SetGuests::whole($body['tableId'] ?? null);
        if ($tableId === null || $tableId < 1 || $tableId > 2147483647) {
            return JsonResponse::error($response, 422, 'validation', 'Άγνωστο τραπέζι', ['tableId' => 'Άγνωστο τραπέζι']);
        }

        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order) use ($tableId): array {
            $current = $order->getTable();
            $ids = array_unique([$current->getId(), $tableId]);
            sort($ids);
            foreach ($ids as $id) {
                $this->em->getConnection()->executeQuery(
                    'SELECT pg_advisory_xact_lock(?, ?)',
                    [OpenTable::LOCK_NAMESPACE, $id],
                    [ParameterType::INTEGER, ParameterType::INTEGER],
                )->free();
            }

            $target = $this->em->find(Table::class, $tableId);
            if ($target === null || !$target->getIsActive()) {
                return ['refusal' => [422, 'validation', 'Το τραπέζι δεν είναι διαθέσιμο', ['tableId' => 'Άγνωστο τραπέζι']]];
            }
            if ($target->getId() === $current->getId()) {
                return ['refusal' => [422, 'validation', 'Η παραγγελία είναι ήδη σε αυτό το τραπέζι', ['tableId' => 'Επιλέξτε άλλο τραπέζι']]];
            }
            if ($this->orders->findOpenOrderOnTable($tableId) !== null) {
                return ['refusal' => [409, 'taken', 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία']];
            }

            $reservation = $order->getReservation();
            if ($reservation !== null) {
                $old = $current->getName();
                $names = $reservation->getTables();
                if ($names === [] || in_array($old, $names, true)) {
                    $replaced = [];
                    foreach ($names as $name) {
                        $replaced[] = $name === $old ? $target->getName() : $name;
                    }
                    $reservation->setTables($replaced === [] ? [$target->getName()] : array_values(array_unique($replaced)));
                }
            }
            $order->setTable($target);

            return [];
        });

        return $this->writer->respond($response, $result);
    }
}
