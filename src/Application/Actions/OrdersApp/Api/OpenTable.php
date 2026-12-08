<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\Reservation;
use Domain\Entities\Table;
use Domain\Enums\ReservationStatus;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Ramsey\Uuid\Uuid;

/**
 * `POST /orders-app/api/orders` `{tableId, adults, children, reservationId?}`: seat a party at a free table.
 *
 * There is no order yet to lock, so the table itself is: `pg_advisory_xact_lock(20261208, tableId)` is taken first
 * inside the transaction, and only then is "is anything open on this table?" asked (409 `taken`). That makes two
 * waiters opening one table serialise, and the second sees the first's order.
 *
 * With a `reservationId` the booking is re-checked against {@see ReservationLink} under the lock (422 otherwise),
 * linked to the order, marked `arrived`, and given this table when it named none.
 *
 * Refusals are returned values, never exceptions out of the transaction. Answers 201 with {@see OrderData::payload()}.
 */
final class OpenTable
{
    public const LOCK_NAMESPACE = 20261208;

    public function __construct(
        private EntityManager $em,
        private OrdersRepository $orders,
        private UsersRepository $users,
        private ReservationLink $link,
        private OrderData $orderData,
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        [$adults, $children, $errors] = SetGuests::parse($body);
        $tableId = SetGuests::whole($body['tableId'] ?? null);
        if ($tableId === null || $tableId < 1 || $tableId > 2147483647) {
            $errors['tableId'] = 'Άγνωστο τραπέζι';
        }
        $reservationId = null;
        if (($body['reservationId'] ?? null) !== null) {
            $reservationId = SetGuests::whole($body['reservationId']);
            if ($reservationId === null || $reservationId < 1) {
                $errors['reservationId'] = 'Άγνωστη κράτηση';
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία τραπεζιού', $errors);
        }

        $waiterId = isset($_SESSION['user']) ? $_SESSION['user']->getId() : null;
        $now = HoursSupport::now();

        $outcome = $this->em->wrapInTransaction(function () use ($tableId, $adults, $children, $reservationId, $waiterId, $now): array {
            $this->em->getConnection()->executeQuery(
                'SELECT pg_advisory_xact_lock(?, ?)',
                [self::LOCK_NAMESPACE, $tableId],
                [ParameterType::INTEGER, ParameterType::INTEGER],
            )->free();

            $table = $this->em->find(Table::class, $tableId);
            if ($table === null || !$table->getIsActive()) {
                return ['refusal' => [422, 'validation', 'Το τραπέζι δεν είναι διαθέσιμο', ['tableId' => 'Άγνωστο τραπέζι']]];
            }
            $waiter = $waiterId === null ? null : $this->users->find($waiterId);
            if ($waiter === null) {
                return ['refusal' => [401, 'unauthenticated', 'Απαιτείται σύνδεση']];
            }
            if ($this->orders->findOpenOrderOnTable($tableId) !== null) {
                return ['refusal' => [409, 'taken', 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία']];
            }

            $reservation = null;
            if ($reservationId !== null) {
                $reservation = $this->em->find(Reservation::class, $reservationId, LockMode::PESSIMISTIC_WRITE);
                if ($reservation === null || !$this->link->isCandidate($reservation, $table->getName(), $now)) {
                    return ['refusal' => [422, 'validation', 'Η κράτηση δεν μπορεί να συνδεθεί με αυτό το τραπέζι', ['reservationId' => 'Μη διαθέσιμη κράτηση']]];
                }
            }

            $order = $this->newOrder($table, $adults, $children, $waiter, $now);
            if ($reservation !== null) {
                $order->setReservation($reservation);
                $reservation->setStatusEnum(ReservationStatus::arrived);
                if ($reservation->getTables() === []) {
                    $reservation->setTables([$table->getName()]);
                }
            }
            $this->em->persist($order);
            $this->em->flush();

            return ['orderId' => $order->getId()];
        });

        if (isset($outcome['refusal'])) {
            $this->em->clear();
            [$status, $code, $message] = $outcome['refusal'];

            return JsonResponse::error($response, $status, $code, $message, $outcome['refusal'][3] ?? []);
        }

        return JsonResponse::ok($response, $this->orderData->payload($outcome['orderId']), 201);
    }

    private function newOrder(Table $table, int $adults, int $children, $waiter, DateTimeImmutable $now): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setStatus('OPEN');
        $order->setTable($table);
        $order->setAdults($adults);
        $order->setMinors($children);
        $order->setCreatedAt($now);
        $order->setWaiter($waiter);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setPaidAt(null);
        $order->setNotes('');
        $order->setOrderEntries([]);
        $order->setOrderEntryGroups([]);

        return $order;
    }
}
