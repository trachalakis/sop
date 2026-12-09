<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Actions\OrdersApp\Api\OrderData;
use Application\Http\JsonResponse;
use Application\Services\Orders\RoundBuilder;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\User;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Ramsey\Uuid\Uuid;

/**
 * `POST /users-app/api/orders` `{clientKey, note, lines:[{itemId, quantity, note, weight?, choiceIds}]}`: an employee
 * orders their own meal from the "Stuff" menu (spec 2026-12-09 staff orders).
 *
 * The stored order is what the legacy `UsersApp\CreateOrder` (retired with its form) stored: no table, no waiter, `employee` = the session
 * user, `status = CLOSED`, `paid_at = now`, a per-day ticket number, ONE round and lines at family 1. Lines are
 * stored `is_paid = false` (the legacy form never sent `markAsPaid`). Lines are validated and priced by
 * {@see RoundBuilder} against the Stuff menu; nothing priced comes from the body, and `hold` is not accepted.
 *
 * One transaction, started with `pg_advisory_xact_lock(20261209, 0)` so two simultaneous staff orders cannot take the
 * same ticket number. A replayed `clientKey` builds nothing and answers the first order (200); a key that belongs to
 * another employee's order is a 409. Refusals are returned values, never exceptions out of the transaction, and the
 * Order is persisted only after the builder accepted every line.
 */
final class CreateStaffOrder
{
    public const LOCK_NAMESPACE = 20261209;

    public function __construct(
        private EntityManager $em,
        private OrdersRepository $orders,
        private UsersRepository $users,
        private RoundBuilder $builder,
        private StaffOrdersData $data,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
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
        } else {
            foreach (array_values($lines) as $i => $line) {
                if (is_array($line) && array_key_exists('hold', $line)) {
                    $errors['lines.' . $i] = 'Δεν υποστηρίζεται αναμονή';
                }
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη παραγγελία', $errors);
        }

        $builderBody = [
            'clientKey' => $key,
            'note' => $body['note'],
            'lines' => array_map(
                static fn($line) => is_array($line) ? ['family' => 1, 'hold' => false] + array_diff_key($line, ['family' => 1, 'hold' => 1]) : $line,
                array_values($lines),
            ),
        ];

        $userId = isset($_SESSION['user']) ? $_SESSION['user']->getId() : null;
        $replayed = false;
        $touchedStock = false;
        $now = HoursSupport::now();

        $result = $this->em->wrapInTransaction(function () use ($userId, $builderBody, $now, &$replayed, &$touchedStock): array {
            $this->em->getConnection()->executeQuery(
                'SELECT pg_advisory_xact_lock(?, ?)',
                [self::LOCK_NAMESPACE, 0],
                [ParameterType::INTEGER, ParameterType::INTEGER],
            )->free();

            $user = $userId === null ? null : $this->users->find($userId);
            if ($user === null) {
                return ['refusal' => [401, 'unauthenticated', 'Απαιτείται σύνδεση']];
            }

            $existing = $this->em->getRepository(OrderEntryGroup::class)->findOneBy(['clientKey' => $builderBody['clientKey']]);
            if ($existing !== null) {
                $owner = $existing->getOrder()->getEmployee();
                if ($owner === null || $owner->getId() !== $user->getId()) {
                    return ['refusal' => [409, 'conflict', 'Το αναγνωριστικό αποστολής χρησιμοποιείται ήδη']];
                }
                $replayed = true;

                return ['user' => $user, 'order' => $existing->getOrder()];
            }

            $order = $this->newOrder($user, $now);
            $built = $this->builder->build($order, $builderBody, $user, $now, StaffOrdersData::MENU_NAME);
            if (isset($built['refusal'])) {
                return $built;
            }
            $touchedStock = $this->builder->touchedStock;
            $this->em->persist($order);
            $this->em->flush();

            return ['user' => $user, 'order' => $order];
        });

        if (isset($result['refusal'])) {
            $this->em->clear();
            [$status, $code, $message] = $result['refusal'];

            return JsonResponse::error($response, $status, $code, $message, $result['refusal'][3] ?? []);
        }

        if ($touchedStock && function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }

        return JsonResponse::ok($response, $this->data->payload($result['user'], $now) + ['order' => $this->describe($result['order'])], $replayed ? 200 : 201);
    }

    private function newOrder(User $user, DateTimeImmutable $now): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setTable(null);
        $order->setAdults(0);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTicketNumber($this->orders->getNextTicketNumber($now));
        $order->setCreatedAt($now);
        $order->setWaiter(null);
        $order->setEmployee($user);
        $order->setReservation(null);
        $order->setStatus('CLOSED');
        $order->setPaidAt($now);
        $order->setOrderEntries([]);
        $order->setOrderEntryGroups([]);

        return $order;
    }

    /** @return array<string, mixed> what the ticket and the "order sent" view need */
    private function describe(Order $order): array
    {
        $language = $this->data->menuLanguage();
        $entries = [];
        foreach ($order->getOrderEntries() as $entry) {
            $entries[] = $entry;
        }
        usort($entries, static fn($a, $b): int => $a->getId() <=> $b->getId());

        $keep = array_flip(['id', 'name', 'quantity', 'total', 'unit', 'note', 'options', 'weight', 'isDrink', 'menuPosition', 'printerIds']);
        $lines = [];
        $total = 0;
        foreach ($entries as $entry) {
            $lines[] = array_intersect_key(OrderData::line($entry, $language), $keep);
            $total += (int) round($entry->getPrice() * 100);
        }
        $note = '';
        foreach ($order->getOrderEntryGroups() as $group) {
            $note = $group->getNotes();
            break;
        }

        return [
            'id' => $order->getId(),
            'ticketNumber' => $order->getTicketNumber(),
            'total' => $total,
            'note' => $note,
            'lines' => $lines,
        ];
    }
}
