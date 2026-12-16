<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Application\Services\Orders\RoundBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryExtra;
use Domain\Entities\OrderEntryGroup;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/lines/{id}/move` `{quantity, targetOrderId}`: move a line (or part of one) to another open
 * table order (spec "Move a line"). Both orders are locked lower id first by the writer. The moved units land in a new
 * round on the target noted "Μεταφορά από τραπέζι X", in family 1. A whole move re-parents the line (discount, held,
 * cancellations travel); a partial move splits it and is refused for a discounted line. Answers the SOURCE order plus
 * `targetOrderId`.
 */
final class MoveLine
{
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
        if ($quantity === null || $quantity < 1 || $quantity > 99) {
            $errors['quantity'] = 'Η ποσότητα πρέπει να είναι από 1 έως 99';
        }
        $targetId = SetGuests::whole($body['targetOrderId'] ?? null);
        if ($targetId === null || $targetId < 1 || $targetId > 2147483647) {
            $errors['targetOrderId'] = 'Άγνωστο τραπέζι προορισμού';
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη μεταφορά', $errors);
        }

        $lineId = (int) ($args['id'] ?? 0);
        $sourceId = LineSupport::ownerOrderId($this->em, $lineId);
        if ($sourceId === null) {
            return LineSupport::notFound($response);
        }
        if ($sourceId === $targetId) {
            return JsonResponse::error($response, 422, 'validation', 'Το τραπέζι προορισμού είναι το ίδιο', ['targetOrderId' => 'Επιλέξτε άλλο τραπέζι']);
        }

        $result = $this->writer->write($sourceId, function (Order $source, $now, $user, ?Order $target) use ($lineId, $quantity): array {
            $line = LineSupport::find($source, $lineId);
            if ($line === null) {
                return LineSupport::changed();
            }
            $stored = $line->getQuantity();
            if ($stored < 1) {
                return ['refusal' => [422, 'validation', 'Η γραμμή έχει ακυρωθεί', ['quantity' => 'Η γραμμή δεν έχει ποσότητα']]];
            }
            if ($quantity > $stored) {
                return ['refusal' => [422, 'validation', 'Η ποσότητα ξεπερνά τη γραμμή', ['quantity' => 'Έως ' . $stored]]];
            }
            $whole = $quantity === $stored;
            if (!$whole && $line->getDiscount() != 0.0) {
                return ['refusal' => [422, 'validation', 'Μια γραμμή με έκπτωση μεταφέρεται ολόκληρη', ['quantity' => 'Η γραμμή έχει έκπτωση']]];
            }

            $group = new OrderEntryGroup();
            $group->setCreatedAt($now);
            $group->setNotes('Μεταφορά από τραπέζι ' . ($source->getTable()?->getName() ?? ''));
            $group->setOrder($target);
            $group->setUser($user);
            $group->setOrderEntries([]);
            $this->em->persist($group);
            RoundBuilder::append($target, 'OrderEntryGroups', $group);

            if ($whole) {
                $oldGroup = $line->getOrderEntryGroup();
                RoundBuilder::detach($source, 'OrderEntries', $line);
                if ($oldGroup !== null) {
                    RoundBuilder::detach($oldGroup, 'OrderEntries', $line);
                }
                $line->setOrder($target);
                $line->setOrderEntryGroup($group);
                $line->setFamily(1);
                RoundBuilder::append($target, 'OrderEntries', $line);
                RoundBuilder::append($group, 'OrderEntries', $line);
            } else {
                $line->setQuantity($stored - $quantity);
                $copy = new OrderEntry();
                $copy->setOrder($target);
                $copy->setOrderEntryGroup($group);
                $copy->setMenuItem($line->getMenuItem());
                $copy->setMenuItemPrice($line->getMenuItemPrice());
                $copy->copyVatFrom($line);
                $copy->setQuantity($quantity);
                $copy->setWeight($line->getWeight());
                $copy->setNotes($line->getNotes());
                $copy->setHeld($line->isHeld());
                $copy->setTiming($line->getTiming());
                $copy->setFamily(1);
                $copy->setDiscount(0.0);
                $copy->setDiscountReason(null);
                $copy->setIsPaid(false);
                $extras = [];
                foreach ($line->getOrderEntryExtras() as $extra) {
                    $new = new OrderEntryExtra();
                    $new->setName($extra->getName());
                    $new->setPrice($extra->getPrice());
                    $new->setOrderEntry($copy);
                    $extras[] = $new;
                }
                $copy->setOrderEntryExtras($extras);
                $copy->setOrderEntryCancellations([]);
                $this->em->persist($copy);
                RoundBuilder::append($target, 'OrderEntries', $copy);
                RoundBuilder::append($group, 'OrderEntries', $copy);
            }

            return ['targetOrderId' => $target->getId()];
        }, $targetId);

        return $this->writer->respond($response, $result);
    }
}
