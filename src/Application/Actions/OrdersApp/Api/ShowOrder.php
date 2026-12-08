<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `GET /orders-app/api/orders/{id}`: one table order, 404 when there is none (or it is a take-away order). */
final class ShowOrder
{
    public function __construct(private OrderData $data)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $payload = $this->data->payload((int) ($args['id'] ?? 0));
        if ($payload === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η παραγγελία δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $payload);
    }
}
