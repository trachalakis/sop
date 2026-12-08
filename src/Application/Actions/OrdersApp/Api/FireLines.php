<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/orders/{id}/fire` `{lineIds:[int]}` or `{all:true}`: release held lines to the kitchen.
 *
 * Every id must be a line of this order (422, nothing changed). `printLineIds` lists every targeted line that is now
 * not held and has quantity > 0 - lines fired by an earlier call included, so a retry after a lost answer still prints.
 */
final class FireLines
{
    public const MAX_IDS = 500;

    public function __construct(private OrderWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $all = ($body['all'] ?? false) === true;
        $ids = [];
        if (!$all) {
            $raw = $body['lineIds'] ?? null;
            if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_IDS) {
                return JsonResponse::error($response, 422, 'validation', 'Δώστε γραμμές ή all', ['lineIds' => 'Απαιτείται λίστα γραμμών']);
            }
            foreach ($raw as $value) {
                $id = SetGuests::whole($value);
                if ($id === null || $id < 1) {
                    return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη γραμμή', ['lineIds' => 'Μη έγκυρος αριθμός γραμμής']);
                }
                $ids[$id] = true;
            }
        }

        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order) use ($all, $ids): array {
            $lines = [];
            foreach ($order->getOrderEntries() as $entry) {
                $lines[$entry->getId()] = $entry;
            }
            foreach (array_keys($ids) as $id) {
                if (!isset($lines[$id])) {
                    return ['refusal' => [422, 'validation', 'Η γραμμή δεν ανήκει στην παραγγελία', ['lineIds' => 'Άγνωστη γραμμή ' . $id]]];
                }
            }

            $targets = [];
            foreach ($lines as $id => $entry) {
                if ($all ? ($entry->isHeld() && $entry->getQuantity() > 0) : isset($ids[$id])) {
                    $targets[$id] = $entry;
                }
            }
            $print = [];
            foreach ($targets as $id => $entry) {
                $entry->setHeld(false);
                if ($entry->getQuantity() > 0) {
                    $print[] = $id;
                }
            }
            sort($print);

            return ['printLineIds' => $print];
        });

        return $this->writer->respond($response, $result);
    }
}
