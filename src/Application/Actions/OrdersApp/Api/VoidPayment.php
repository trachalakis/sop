<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /orders-app/api/payments/{id}`: void a payment while its order is open. The row stays and stops counting;
 * the writer's recompute unticks whatever the money no longer supports. Voiding twice is a 200 no-op.
 */
final class VoidPayment
{
    public function __construct(private OrderWriter $writer, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $paymentId = (int) ($args['id'] ?? 0);
        $orderId = null;
        if ($paymentId >= 1 && $paymentId <= 2147483647) {
            $found = $this->em->getConnection()->fetchOne('SELECT order_id FROM order_payments WHERE id = ?', [$paymentId], [ParameterType::INTEGER]);
            $orderId = $found === false || $found === null ? null : (int) $found;
        }
        if ($orderId === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η πληρωμή δεν βρέθηκε');
        }

        $result = $this->writer->write($orderId, function (Order $order, $now, $user) use ($paymentId): array {
            foreach ($order->getPayments() as $payment) {
                if ($payment->getId() === $paymentId) {
                    if (!$payment->isVoided()) {
                        $payment->void($now, $user);
                    }

                    return [];
                }
            }

            return ['refusal' => [404, 'not_found', 'Η πληρωμή δεν βρέθηκε']];
        });

        return $this->writer->respond($response, $result);
    }
}
