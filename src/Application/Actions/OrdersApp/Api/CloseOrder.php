<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Services\Orders\OrderMoney;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/orders/{id}/close` (spec "Close"): needs due <= 0 and no held unit. An order that never had a
 * line is cancelled instead, so it is never a EUR 0 table in Reports; anything else becomes PAID with every line ticked.
 */
final class CloseOrder
{
    public function __construct(private OrderWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order, $now): array {
            $held = 0;
            foreach ($order->getOrderEntries() as $entry) {
                if ($entry->getQuantity() > 0 && $entry->isHeld()) {
                    $held += $entry->getQuantity();
                }
            }
            if ($held > 0) {
                return ['refusal' => [409, 'held', 'Υπάρχουν γραμμές σε αναμονή', ['held' => $held]]];
            }
            $due = OrderMoney::of($order)['due'];
            if ($due > 0) {
                return ['refusal' => [409, 'due', 'Το τραπέζι έχει υπόλοιπο', ['due' => $due]]];
            }

            if ($order->getOrderEntries()->isEmpty()) {
                $order->cancel($now);
            } else {
                $order->setStatus('PAID');
                $order->setPaidAt($now);
                foreach ($order->getOrderEntries() as $entry) {
                    $entry->setIsPaid(true);
                }
            }

            return ['closed' => true];
        });

        return $this->writer->respond($response, $result);
    }
}
