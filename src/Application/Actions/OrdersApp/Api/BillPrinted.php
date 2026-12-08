<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `POST /orders-app/api/orders/{id}/bill-printed`: stamp `bill_printed_at` (the table reads `attention` while due > 0). */
final class BillPrinted
{
    public function __construct(private OrderWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order, $now): array {
            $order->setBillPrintedAt($now);

            return [];
        });

        return $this->writer->respond($response, $result);
    }
}
