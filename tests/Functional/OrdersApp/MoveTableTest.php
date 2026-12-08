<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\MoveTable;
use DI\ContainerBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Reservation;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/** `POST /orders-app/api/orders/{id}/move`. */
final class MoveTableTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function moveTable(int $orderId, ?array $body): array
    {
        return $this->call('POST', '/orders-app/api/orders/' . $orderId . '/move', $body);
    }

    public function test_the_order_moves_with_its_lines_and_payments_and_the_old_table_is_free(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $from = $this->table('F');
        $to = $this->table('G');
        $order = $this->openOrder($from, [[$item, 2, ['held' => true]]]);
        $this->pay($order, 300, null);
        $orderId = $order->getId();
        $fromId = $from->getId();
        $toId = $to->getId();
        $toName = $to->getName();

        [$status, $body] = $this->moveTable($orderId, ['tableId' => $toId]);

        $this->assertSame(200, $status);
        $this->assertSame(['id' => $toId, 'name' => $toName], $body['table']);
        $this->assertSame(1000, $body['total']);
        $this->assertSame(300, $body['paid']);
        $this->assertSame(2, $body['heldCount'], 'held lines travel');
        $this->assertSame($toId, $this->reload($orderId)->getTable()->getId());

        $second = $this->openOrder($this->em->find(\Domain\Entities\Table::class, $fromId));
        $this->assertNotSame($orderId, $second->getId(), 'the vacated table can be opened again');
    }

    public function test_an_occupied_target_is_409_taken_and_nothing_moves(): void
    {
        $from = $this->table('F');
        $to = $this->table('G');
        $order = $this->openOrder($from);
        $this->openOrder($to);

        [$status, $body] = $this->moveTable($order->getId(), ['tableId' => $to->getId()]);

        $this->assertSame(409, $status);
        $this->assertSame('taken', $body['error']['code']);
        $this->assertSame($from->getId(), $this->reload($order->getId())->getTable()->getId());
    }

    public function test_inactive_unknown_same_and_garbled_targets_are_422(): void
    {
        $from = $this->table('F');
        $off = $this->table('O', false);
        $order = $this->openOrder($from);
        $id = $order->getId();

        foreach ([$off->getId(), 2000000000, $from->getId()] as $tableId) {
            [$status, $body] = $this->moveTable($id, ['tableId' => $tableId]);
            $this->assertSame(422, $status);
            $this->assertSame('validation', $body['error']['code']);
        }
        foreach ([[], ['tableId' => 'x'], ['tableId' => 0]] as $bad) {
            [$status] = $this->moveTable($id, $bad);
            $this->assertSame(422, $status);
        }
        [$status] = $this->moveTable($id, null);
        $this->assertSame(400, $status);
        $this->assertSame($from->getId(), $this->reload($id)->getTable()->getId());
    }

    public function test_a_closed_or_unknown_order_is_refused(): void
    {
        $order = $this->openOrder($this->table('F'));
        $to = $this->table('G');
        [$status] = $this->moveTable(2000000000, ['tableId' => $to->getId()]);
        $this->assertSame(404, $status);

        $orderId = $order->getId();
        $this->reload($orderId)->setStatus('PAID');
        $this->em->flush();
        [$status, $body] = $this->moveTable($orderId, ['tableId' => $to->getId()]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }

    public function test_a_linked_bookings_tables_follow_the_order(): void
    {
        $from = $this->table('F');
        $to = $this->table('G');
        $keep = $this->table('K');
        $order = $this->openOrder($from);
        $booking = $this->booking('Party', '2037-05-05 20:00', [$keep->getName(), $from->getName()]);
        $order->setReservation($booking);
        $this->em->flush();
        $bookingId = $booking->getId();
        $toName = $to->getName();
        $keepName = $keep->getName();

        [$status, $body] = $this->moveTable($order->getId(), ['tableId' => $to->getId()]);

        $this->assertSame(200, $status);
        $this->assertSame($bookingId, $body['reservation']['id']);
        $this->em->clear();
        $this->assertSame([$keepName, $toName], $this->em->find(Reservation::class, $bookingId)->getTables());
    }

    public function test_a_booking_without_the_old_name_is_left_alone_and_an_empty_one_gets_the_new_table(): void
    {
        $other = $this->table('X');
        $to = $this->table('G');
        $toName = $to->getName();
        $otherName = $other->getName();

        $one = $this->openOrder($this->table('F'));
        $b1 = $this->booking('Elsewhere', '2037-05-05 20:00', [$otherName]);
        $one->setReservation($b1);
        $two = $this->openOrder($this->table('F2'));
        $b2 = $this->booking('Nowhere', '2037-05-05 21:00', []);
        $two->setReservation($b2);
        $this->em->flush();
        [$b1id, $b2id, $oneId, $twoId] = [$b1->getId(), $b2->getId(), $one->getId(), $two->getId()];
        $to2 = $this->table('H');
        $to2Name = $to2->getName();

        $this->moveTable($oneId, ['tableId' => $to->getId()]);
        $this->moveTable($twoId, ['tableId' => $to2->getId()]);

        $this->em->clear();
        $this->assertSame([$otherName], $this->em->find(Reservation::class, $b1id)->getTables());
        $this->assertSame([$to2Name], $this->em->find(Reservation::class, $b2id)->getTables());
        $this->assertNotSame($toName, $to2Name);
    }

    public function test_both_table_locks_are_taken_lower_id_first_inside_the_transaction_before_the_taken_check(): void
    {
        $a = $this->table('F');
        $b = $this->table('G');
        $order = $this->openOrder($b);   // current table has the HIGHER id
        $log = new QueryLog($this->em);
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../../app/settings.php')($builder);
        (require __DIR__ . '/../../../app/dependencies.php')($builder);
        $container = $builder->build();
        $logging = $log->em();
        $container->set(EntityManager::class, $logging);
        (new \ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody(['tableId' => $a->getId()]);
        $response = $container->get(MoveTable::class)($request, new Response(), ['id' => $order->getId()]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $locks = [];
        $read = null;
        foreach ($log->sql as $i => $sql) {
            if (str_contains($sql, 'pg_advisory_xact_lock')) {
                $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $sql);
                $this->assertSame(2, $log->levels[$i], 'inside the transaction');
                $locks[] = $i;
            }
            if ($read === null && str_contains($sql, 'FROM orders o0_') && str_contains($sql, "o0_.status = 'OPEN'") && str_contains($sql, 'table_id')) {
                $read = $i;
            }
        }
        $this->assertCount(2, $locks, "both table locks (the SQL log keeps no parameters, so lower-id-first is by the code's sort):\n" . $log->dump());
        $this->assertNotNull($read, $log->dump());
        $this->assertLessThan($read, $locks[1], 'both locks come before the "is it taken?" read');
    }
}
