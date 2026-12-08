<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Shared plumbing of the line routes: the JSON body, and the owning order of a line read as a bare column. */
final class LineSupport
{
    /** @return array<mixed>|null null when the body is not a JSON object/array (answer 400) */
    public static function body(Request $request): ?array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : null;
    }

    public static function badBody(Response $response): Response
    {
        return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
    }

    public static function notFound(Response $response): Response
    {
        return JsonResponse::error($response, 404, 'not_found', 'Η γραμμή δεν βρέθηκε');
    }

    /** `order_entries.order_id` of a line, with no entity hydrated (so nothing is cached before the lock). */
    public static function ownerOrderId(EntityManager $em, int $lineId): ?int
    {
        if ($lineId < 1 || $lineId > 2147483647) {
            return null;
        }
        $id = $em->getConnection()->fetchOne('SELECT order_id FROM order_entries WHERE id = ?', [$lineId], [ParameterType::INTEGER]);

        return $id === false || $id === null ? null : (int) $id;
    }

    public static function find(Order $order, int $lineId): ?OrderEntry
    {
        foreach ($order->getOrderEntries() as $entry) {
            if ($entry->getId() === $lineId) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array{refusal: array} */
    public static function changed(): array
    {
        return ['refusal' => [409, 'changed', 'Η γραμμή άλλαξε, δείτε την ξανά']];
    }
}
