<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `GET /orders-app/api/menu`: the "Default" menu the waiter orders from. */
final class ShowMenu
{
    public function __construct(private MenuData $data)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->data->payload());
    }
}
