<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\ShoppingLists;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\ShoppingListAdminSerializer;
use Domain\Repositories\ShoppingListsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/shopping-lists/{id}` — the detail of one past list: its entries grouped by preferred supplier,
 * priced at the recorded `unit_cost` (see {@see ShoppingListAdminSerializer::detail()}). 404 when the id is unknown.
 */
final class ShowList
{
    public function __construct(private ShoppingListsRepository $lists)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = RouteId::from($args['id'] ?? null);
        $payload = $id === null ? null : $this->payload($id);
        if ($payload === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η λίστα δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $payload);
    }

    /** @return array<string, mixed>|null null when the id is unknown */
    public function payload(int $id): ?array
    {
        $list = $this->lists->findWithEntriesById($id);

        return $list === null ? null : ShoppingListAdminSerializer::detail($list);
    }
}
