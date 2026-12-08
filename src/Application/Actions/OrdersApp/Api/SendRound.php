<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Application\Services\Orders\RoundBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderEntryGroup;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/orders/{id}/rounds` `{clientKey, note, lines[]}`: send one round (spec "Rounds").
 *
 * Replay: inside the writer's transaction, after the order lock, a group with this `client_key` on THIS order builds
 * nothing and answers as the first call did (200, same `roundId` and `printLineIds`); on another order it is a 409.
 * A new round answers 201.
 */
final class SendRound
{
    public function __construct(
        private OrderWriter $writer,
        private EntityManager $em,
        private RoundBuilder $builder,
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $errors = [];
        $key = $body['clientKey'] ?? null;
        if (!is_string($key) || $key === '' || mb_strlen($key) > 36) {
            $errors['clientKey'] = 'Απαιτείται μοναδικό αναγνωριστικό αποστολής (έως 36 χαρακτήρες)';
        }
        $note = $body['note'] ?? '';
        if (!is_string($note) || mb_strlen(trim($note)) > 255) {
            $errors['note'] = 'Η σημείωση πρέπει να έχει έως 255 χαρακτήρες';
        } else {
            $body['note'] = trim($note);
        }
        $lines = $body['lines'] ?? null;
        if (!is_array($lines) || $lines === [] || count($lines) > RoundBuilder::MAX_LINES) {
            $errors['lines'] = 'Απαιτούνται από 1 έως ' . RoundBuilder::MAX_LINES . ' γραμμές';
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρος γύρος', $errors);
        }

        $replayed = false;
        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order, $now, $user) use ($body, &$replayed): array {
            $existing = $this->em->getRepository(OrderEntryGroup::class)->findOneBy(['clientKey' => $body['clientKey']]);
            if ($existing !== null) {
                if ($existing->getOrder()->getId() !== $order->getId()) {
                    return ['refusal' => [409, 'conflict', 'Το αναγνωριστικό αποστολής χρησιμοποιείται ήδη']];
                }
                $replayed = true;

                return ['roundId' => $existing->getId(), 'printLineIds' => self::printable($existing)];
            }

            $built = $this->builder->build($order, $body, $user, $now);
            if (isset($built['refusal'])) {
                return $built;
            }
            $order->setBillPrintedAt(null);
            $this->em->flush();   // line ids are needed for the answer
            if ($this->builder->touchedStock && function_exists('apcu_clear_cache')) {
                apcu_clear_cache();
            }

            return ['roundId' => $built['group']->getId(), 'printLineIds' => self::printable($built['group'])];
        });

        return $this->writer->respond($response, $result, $replayed ? 200 : 201);
    }

    /** @return list<int> the round's lines that are not held and still have something to print, id order */
    private static function printable(OrderEntryGroup $group): array
    {
        $ids = [];
        foreach ($group->getOrderEntries() as $entry) {
            if (!$entry->isHeld() && $entry->getQuantity() > 0) {
                $ids[] = $entry->getId();
            }
        }
        sort($ids);

        return $ids;
    }
}
