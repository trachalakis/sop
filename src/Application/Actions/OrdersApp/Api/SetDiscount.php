<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /orders-app/api/lines/{id}/discount` `{amount}` (integer cents) or `{onTheHouse: true}` (spec "Discount").
 *
 * The bound is the line's undiscounted total as `OrderEntry::getPrice()` reports it with the discount zeroed - no
 * second pricing formula. `amount: 0` clears the discount; "on the house" is the whole bound with reason `ON_THE_HOUSE`.
 */
final class SetDiscount
{
    public const ON_THE_HOUSE = 'ON_THE_HOUSE';

    public function __construct(private OrderWriter $writer, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = LineSupport::body($request);
        if ($body === null) {
            return LineSupport::badBody($response);
        }

        $hasAmount = array_key_exists('amount', $body);
        $hasHouse = array_key_exists('onTheHouse', $body);
        if ($hasAmount === $hasHouse) {
            return JsonResponse::error($response, 422, 'validation', 'Δώστε ποσό ή onTheHouse', ['amount' => 'Απαιτείται ακριβώς ένα από τα amount, onTheHouse']);
        }
        $amount = null;
        if ($hasHouse) {
            if ($body['onTheHouse'] !== true) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη τιμή', ['onTheHouse' => 'Αναμενόταν true']);
            }
        } else {
            $amount = is_int($body['amount']) ? $body['amount'] : null;
            if ($amount === null || $amount < 0 || $amount > 2147483647) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρο ποσό', ['amount' => 'Απαιτείται ακέραιο ποσό σε λεπτά']);
            }
        }

        $lineId = (int) ($args['id'] ?? 0);
        $orderId = LineSupport::ownerOrderId($this->em, $lineId);
        if ($orderId === null) {
            return LineSupport::notFound($response);
        }

        $result = $this->writer->write($orderId, function (Order $order) use ($lineId, $amount): array {
            $line = LineSupport::find($order, $lineId);
            if ($line === null) {
                return LineSupport::changed();
            }
            if ($line->getQuantity() < 1) {
                return ['refusal' => [422, 'validation', 'Η γραμμή έχει ακυρωθεί', ['amount' => 'Η γραμμή δεν έχει ποσότητα']]];
            }

            $before = $line->getDiscount();
            $line->setDiscount(0.0);
            $bound = (int) round($line->getPrice() * 100);
            $line->setDiscount($before);

            if ($amount !== null && $amount > $bound) {
                return ['refusal' => [422, 'validation', 'Η έκπτωση ξεπερνά τη γραμμή', ['amount' => 'Έως ' . $bound . ' λεπτά']]];
            }

            if ($amount === null) {
                $line->setDiscount($bound / 100);
                $line->setDiscountReason(self::ON_THE_HOUSE);
            } else {
                $line->setDiscount($amount / 100);
                $line->setDiscountReason(null);
            }

            return [];
        });

        return $this->writer->respond($response, $result);
    }
}
