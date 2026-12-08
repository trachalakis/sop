<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Application\Services\Orders\RoundBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderEntryCancellation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /orders-app/api/lines/{id}/quantity` `{quantity, expected, reason?}`: change a sent line (spec "Change a sent line").
 *
 * Down by n: a reason is required and n `OrderEntryCancellation` rows are written (one per unit - the reports multiply
 * by the row count), tracked stock comes back, and a line that reaches 0 stays (not held any more). Up by n: stock goes
 * down, the item must still be orderable, and the answer adds `printLineId`/`printQuantity` unless the line is held.
 * Any change zeroes the discount. `expected` is the quantity the waiter saw; a different stored value is 409 `changed`.
 */
final class ChangeQuantity
{
    public const MAX = 99;
    public const REASON_MAX = 255;

    public function __construct(private OrderWriter $writer, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = LineSupport::body($request);
        if ($body === null) {
            return LineSupport::badBody($response);
        }

        $errors = [];
        $quantity = SetGuests::whole($body['quantity'] ?? null);
        if ($quantity === null || $quantity < 0 || $quantity > self::MAX) {
            $errors['quantity'] = 'Η ποσότητα πρέπει να είναι από 0 έως ' . self::MAX;
        }
        $expected = SetGuests::whole($body['expected'] ?? null);
        if ($expected === null || $expected < 0 || $expected > 2147483647) {
            $errors['expected'] = 'Μη έγκυρη τρέχουσα ποσότητα';
        }
        $reason = $body['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            $errors['reason'] = 'Μη έγκυρος λόγος';
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη αλλαγή ποσότητας', $errors);
        }
        $reason = is_string($reason) ? trim($reason) : '';

        $lineId = (int) ($args['id'] ?? 0);
        $orderId = LineSupport::ownerOrderId($this->em, $lineId);
        if ($orderId === null) {
            return LineSupport::notFound($response);
        }

        $print = null;
        $result = $this->writer->write($orderId, function (Order $order, $now, $user) use ($lineId, $quantity, $expected, $reason, &$print): array {
            $line = LineSupport::find($order, $lineId);
            if ($line === null || $line->getQuantity() !== $expected) {
                return LineSupport::changed();
            }
            $stored = $line->getQuantity();
            if ($quantity === $stored) {
                return ['refusal' => [422, 'validation', 'Η ποσότητα δεν άλλαξε', ['quantity' => 'Η ποσότητα δεν άλλαξε']]];
            }
            $item = $line->getMenuItem();
            $touched = false;

            if ($quantity < $stored) {
                if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
                    return ['refusal' => [422, 'validation', 'Απαιτείται λόγος ακύρωσης', ['reason' => 'Απαιτείται λόγος έως ' . self::REASON_MAX . ' χαρακτήρες']]];
                }
                $n = $stored - $quantity;
                for ($i = 0; $i < $n; $i++) {
                    $row = new OrderEntryCancellation();
                    $row->setOrderEntry($line);
                    $row->setCancellationReason($reason);
                    $row->setCreatedAt($now);
                    $row->setUser($user);
                    $this->em->persist($row);
                    RoundBuilder::append($line, 'OrderEntryCancellations', $row);
                }
                if ($item->getTrackAvailableQuantity()) {
                    $item->setAvailableQuantity(($item->getAvailableQuantity() ?? 0) + $n);
                    $touched = true;
                }
                if ($quantity === 0) {
                    $line->setHeld(false);
                }
            } else {
                $n = $quantity - $stored;
                if (!$item->getIsActive() || !$item->getInStock()) {
                    return ['refusal' => [422, 'validation', 'Το προϊόν δεν είναι διαθέσιμο', ['quantity' => 'Το προϊόν δεν είναι διαθέσιμο']]];
                }
                if ($item->getTrackAvailableQuantity()) {
                    $item->setAvailableQuantity(($item->getAvailableQuantity() ?? 0) - $n);
                    $touched = true;
                }
                if (!$line->isHeld()) {
                    $print = ['printLineId' => $line->getId(), 'printQuantity' => $n];
                }
            }

            $line->setQuantity($quantity);
            $line->setDiscount(0.0);
            $line->setDiscountReason(null);
            if ($touched && function_exists('apcu_clear_cache')) {
                apcu_clear_cache();
            }

            return [];
        });

        if (!isset($result['refusal']) && $print !== null) {
            $result += $print;
        }

        return $this->writer->respond($response, $result);
    }
}
