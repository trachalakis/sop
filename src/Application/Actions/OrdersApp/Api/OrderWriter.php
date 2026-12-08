<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Services\Orders\OrderMoney;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\User;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The ONE door for every write on an existing table order (spec "Backend"): one transaction, the order row (and a
 * second one for a line move) locked `FOR UPDATE` lower id first, a 404/409 guard, the caller's `$work`, and then
 * every line's `is_paid` recomputed from {@see OrderMoney} so a tick can never outlive the money that justified it.
 *
 * `$work(Order $order, DateTimeImmutable $now, User $user, ?Order $other): array` returns either
 * `['refusal' => [status, code, message, fields?]]` or extra keys for the answer. A refusal is a returned VALUE, never
 * an exception out of the transaction (that would close the EntityManager in ORM 3); it must be returned BEFORE
 * `$work` mutates anything, and as a safeguard the unit of work is cleared when one comes back, so nothing half-done
 * can be flushed later. New lines `$work` creates must be added to the order's `getOrderEntries()` collection.
 *
 * One Athens `$now` per request, built after the locks are held.
 */
final class OrderWriter
{
    public function __construct(
        private EntityManager $em,
        private UsersRepository $users,
        private OrderData $orderData,
    ) {
    }

    /**
     * @param callable(Order, DateTimeImmutable, User, ?Order): array<string, mixed> $work
     * @return array<string, mixed> `['refusal' => ...]` or `['orderId' => int] + extra`
     */
    public function write(int $orderId, callable $work, ?int $otherOrderId = null): array
    {
        $user = $this->sessionUser();
        if ($user === null) {
            return ['refusal' => [401, 'unauthenticated', 'Απαιτείται σύνδεση']];
        }

        $result = $this->em->wrapInTransaction(function () use ($orderId, $otherOrderId, $work, $user): array {
            $ids = array_values(array_unique(array_filter([$orderId, $otherOrderId], static fn($id): bool => $id !== null)));
            sort($ids);

            /** @var array<int, Order> $locked */
            $locked = [];
            foreach ($ids as $id) {
                $order = $this->em->find(Order::class, $id, LockMode::PESSIMISTIC_WRITE);
                if ($order === null || $order->getTable() === null) {
                    return ['refusal' => [404, 'not_found', 'Η παραγγελία δεν βρέθηκε']];
                }
                if ($order->getStatus() !== 'OPEN' || $order->getCancelledAt() !== null) {
                    return ['refusal' => [409, 'closed', 'Το τραπέζι έχει ήδη κλείσει']];
                }
                $locked[$id] = $order;
            }

            $now = HoursSupport::now();
            $extra = $work($locked[$orderId], $now, $user, $otherOrderId === null ? null : $locked[$otherOrderId]);
            if (isset($extra['refusal'])) {
                return $extra;
            }

            // New lines have no id until they are written, and OrderMoney names lines by id.
            $this->em->flush();
            foreach ($locked as $order) {
                $paid = array_flip(OrderMoney::of($order)['paidLineIds']);
                foreach ($order->getOrderEntries() as $entry) {
                    $entry->setIsPaid(isset($paid[$entry->getId()]));   // an unchanged value is not an UPDATE
                }
            }
            $this->em->flush();

            return ['orderId' => $orderId] + $extra;
        });

        if (isset($result['refusal'])) {
            $this->em->clear();
        }

        return $result;
    }

    /** @param array<string, mixed> $result what {@see self::write()} returned */
    public function respond(Response $response, array $result, int $successStatus = 200): Response
    {
        if (isset($result['refusal'])) {
            [$status, $code, $message] = $result['refusal'];

            return JsonResponse::error($response, $status, $code, $message, $result['refusal'][3] ?? []);
        }

        $orderId = $result['orderId'];
        unset($result['orderId']);
        $payload = $this->orderData->payload($orderId);
        if ($payload === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η παραγγελία δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $payload + $result, $successStatus);
    }

    private function sessionUser(): ?User
    {
        $id = isset($_SESSION['user']) ? $_SESSION['user']->getId() : null;

        return $id === null ? null : $this->users->find($id);
    }
}
