<?php

declare(strict_types=1);

namespace Tests\Functional\StaffOrders;

use Application\Actions\UsersApp\Api\CreateStaffOrder;
use Doctrine\ORM\EntityManager;
use DI\ContainerBuilder;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Enums\PriceUnit;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

final class CreateStaffOrderTest extends DatabaseTestCase
{
    use StaffFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
    }

    private function stored(int $orderId): Order
    {
        $this->em->clear();

        return $this->em->find(Order::class, $orderId);
    }

    private function orderCount(int $userId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM orders WHERE employee_id = ?', [$userId]);
    }

    public function test_the_stored_order_is_what_the_legacy_action_stored(): void
    {
        $me = $this->waiter('Stan Staff');
        $printer = $this->printer();
        $drink = $this->stuffItem(null, 'Cola', 1.5);
        $drink->setIsDrink(true);
        $food = $this->stuffItem(null, 'Pita', 2.5);
        $this->em->flush();

        [$status, $body] = $this->post([$this->line($food, ['quantity' => 2, 'note' => 'no onion']), $this->line($drink)], null, '  table 4 ');

        $this->assertSame(201, $status);
        $order = $this->stored($body['order']['id']);
        $this->assertNull($order->getTable());
        $this->assertSame(0, $order->getAdults());
        $this->assertSame(0, $order->getMinors());
        $this->assertSame('', $order->getNotes());
        $this->assertNull($order->getWaiter());
        $this->assertNull($order->getReservation());
        $this->assertSame($me->getId(), $order->getEmployee()->getId());
        $this->assertSame('CLOSED', $order->getStatus());
        $this->assertNotNull($order->getPaidAt());
        $this->assertNull($order->getCancelledAt());
        $this->assertSame($order->getCreatedAt()->getTimestamp(), $order->getPaidAt()->getTimestamp());
        $this->assertSame($body['order']['ticketNumber'], $order->getTicketNumber());
        $this->assertGreaterThanOrEqual(1, $order->getTicketNumber());

        $this->assertCount(1, $order->getOrderEntryGroups());
        $group = $order->getOrderEntryGroups()->first();
        $this->assertSame('table 4', $group->getNotes());
        $this->assertSame($me->getId(), $group->getUser()->getId());
        $this->assertNotNull($group->getClientKey());

        $entries = $order->getOrderEntries()->toArray();
        usort($entries, fn($a, $b) => $a->getId() <=> $b->getId());
        $this->assertCount(2, $entries);
        [$e1, $e2] = $entries;
        $this->assertSame([$food->getId(), 2, 1, 1, false, 'no onion', 2.5], [$e1->getMenuItem()->getId(), $e1->getQuantity(), $e1->getFamily(), $e1->getTiming(), $e1->getIsPaid(), $e1->getNotes(), $e1->getMenuItemPrice()]);
        $this->assertSame([$drink->getId(), 6, false, false], [$e2->getMenuItem()->getId(), $e2->getTiming(), $e2->getIsPaid(), $e2->isHeld()]);
        $this->assertSame($group->getId(), $e1->getOrderEntryGroup()->getId());
        $this->assertSame(0.0, $e1->getDiscount());

        $this->assertSame(650, $body['order']['total']);
        $this->assertSame(['id', 'ticketNumber', 'total', 'note', 'lines'], array_keys($body['order']));
        $this->assertSame('table 4', $body['order']['note']);
        $this->assertSame(
            ['id', 'name', 'quantity', 'total', 'unit', 'note', 'options', 'weight', 'isDrink', 'menuPosition', 'printerIds'],
            array_keys($body['order']['lines'][0]),
        );
        $this->assertSame([500, 250, 2], [$body['order']['lines'][0]['total'], $body['order']['lines'][0]['unit'], $body['order']['lines'][0]['quantity']]);
        $this->assertTrue($body['order']['lines'][1]['isDrink']);
        // the answer also carries the refreshed history
        $this->assertSame(1, $body['thisMonth']['orders']);
        $this->assertSame(650, $body['thisMonth']['total']);
        $this->assertSame(['serverNow', 'user', 'menu', 'printers', 'thisMonth', 'months', 'allTime', 'order'], array_keys($body));
        unset($printer);
    }

    public function test_choices_are_priced_by_the_server_and_a_required_group_is_enforced(): void
    {
        $this->waiter('Choice Maker');
        $item = $this->stuffItem(null, 'Burger', 4.0);
        [$small, $large] = $this->optionGroup($item, 'Size', true, 1, [['Small', 0.0], ['Large', 1.5]]);

        [$status, $body] = $this->post([$this->line($item, ['choiceIds' => [$large->getId()], 'price' => 0.01])]);
        $this->assertSame(201, $status);
        $this->assertSame(['Large'], $body['order']['lines'][0]['options']);
        $this->assertSame(550, $body['order']['total']);

        [$status, $body] = $this->post([$this->line($item)]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('lines.0', $body['error']['fields']);
        unset($small);
    }

    /** @return array<string, array{0: callable(self): array}> */
    public static function refusals(): array
    {
        return [
            'unknown item' => [fn(self $t) => [['itemId' => 2147483000, 'quantity' => 1, 'choiceIds' => []]]],
            'inactive item' => [function (self $t) {
                $i = $t->stuffItem();
                $i->setIsActive(false);
                $t->em->flush();

                return [$t->line($i)];
            }],
            'out of stock flag' => [function (self $t) {
                $i = $t->stuffItem();
                $i->setInStock(false);
                $t->em->flush();

                return [$t->line($i)];
            }],
            'a Default-menu item' => [fn(self $t) => [$t->line($t->item())]],
            'quantity 0' => [fn(self $t) => [$t->line($t->stuffItem(), ['quantity' => 0])]],
            'quantity 100' => [fn(self $t) => [$t->line($t->stuffItem(), ['quantity' => 100])]],
            'kg without weight' => [function (self $t) {
                $i = $t->stuffItem();
                $i->setPriceUnit(PriceUnit::kg);
                $t->em->flush();

                return [$t->line($i)];
            }],
            'hold present' => [fn(self $t) => [$t->line($t->stuffItem(), ['hold' => false])]],
            'hold true' => [fn(self $t) => [$t->line($t->stuffItem(), ['hold' => true])]],
            'empty lines' => [fn(self $t) => []],
        ];
    }

    /** @dataProvider refusals */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_each_refusal_is_a_422_that_writes_nothing(callable $lines): void
    {
        $me = $this->waiter('Refused Rita');
        $good = $this->stuffItem();
        $stockItem = $this->stuffItem();
        $stockItem->setTrackAvailableQuantity(true);
        $stockItem->setAvailableQuantity(4);
        $this->em->flush();
        $built = $lines($this);
        // a good line first: nothing of it may be kept or decremented when a later line fails
        $payload = array_merge([$this->line($stockItem, ['quantity' => 2])], $built === [] ? [] : [$built[0]]);
        if ($built === []) {
            $payload = [];
        }
        $before = $this->orderCount($me->getId());

        [$status, $body] = $this->post($payload);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame('validation', $body['error']['code']);
        $this->assertSame($before, $this->orderCount($me->getId()));
        $this->em->clear();
        $this->assertSame(4, $this->em->find(MenuItem::class, $stockItem->getId())->getAvailableQuantity());
        unset($good);
    }

    public function test_hold_is_refused_on_the_line_that_carries_it(): void
    {
        $this->waiter('Holder');
        $item = $this->stuffItem();

        [$status, $body] = $this->post([$this->line($item), $this->line($item, ['hold' => true])]);

        $this->assertSame(422, $status);
        $this->assertSame(['lines.1'], array_keys($body['error']['fields']));
    }

    public function test_shape_errors(): void
    {
        $this->waiter('Shapely');
        $item = $this->stuffItem();

        [$status, $body] = $this->call('POST', '/users-app/api/orders', ['note' => '', 'lines' => [$this->line($item)]]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('clientKey', $body['error']['fields']);

        [$status, $body] = $this->call('POST', '/users-app/api/orders', ['clientKey' => str_repeat('k', 37), 'lines' => [$this->line($item)]]);
        $this->assertSame(422, $status);

        [$status, $body] = $this->call('POST', '/users-app/api/orders', ['clientKey' => 'k', 'note' => str_repeat('n', 256), 'lines' => [$this->line($item)]]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('note', $body['error']['fields']);

        [$status] = $this->call('POST', '/users-app/api/orders');
        $this->assertSame(400, $status);
    }

    public function test_kg_item_with_weight_is_priced_by_weight(): void
    {
        $this->waiter('Fisher');
        $fish = $this->stuffItem(null, 'Fish', 20.0);
        $fish->setPriceUnit(PriceUnit::kg);
        $this->em->flush();

        [$status, $body] = $this->post([$this->line($fish, ['weight' => 500])]);

        $this->assertSame(201, $status);
        $this->assertSame(1000, $body['order']['total']);
        $this->assertSame(500, $body['order']['lines'][0]['weight']);
    }

    public function test_a_replay_creates_nothing_new_and_decrements_stock_once(): void
    {
        $me = $this->waiter('Replay Rex');
        $item = $this->stuffItem(null, 'Wrap', 3.0);
        $item->setTrackAvailableQuantity(true);
        $item->setAvailableQuantity(10);
        $this->em->flush();
        $lines = [$this->line($item, ['quantity' => 3])];

        [$s1, $first] = $this->post($lines, 'key-replay-1');
        [$s2, $second] = $this->post($lines, 'key-replay-1');

        $this->assertSame([201, 200], [$s1, $s2]);
        $this->assertSame($first['order']['id'], $second['order']['id']);
        $this->assertSame($first['order']['ticketNumber'], $second['order']['ticketNumber']);
        $this->assertSame($first['order']['lines'][0]['id'], $second['order']['lines'][0]['id']);
        $this->assertSame(900, $second['order']['total']);
        $this->assertSame(1, $this->orderCount($me->getId()));
        $this->em->clear();
        $this->assertSame(7, $this->em->find(MenuItem::class, $item->getId())->getAvailableQuantity());
    }

    public function test_another_employees_client_key_is_a_409(): void
    {
        $other = $this->waiter('First Employee');
        $item = $this->stuffItem();
        [$status] = $this->post([$this->line($item)], 'shared-key-xyz');
        $this->assertSame(201, $status);

        $me = $this->waiter('Second Employee');
        [$status, $body] = $this->post([$this->line($item)], 'shared-key-xyz');

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame(0, $this->orderCount($me->getId()));
        $this->assertSame(1, $this->orderCount($other->getId()));
    }

    public function test_two_orders_get_distinct_ticket_numbers(): void
    {
        $this->waiter('Ticket Tim');
        $item = $this->stuffItem();

        [, $a] = $this->post([$this->line($item)]);
        [, $b] = $this->post([$this->line($item)]);

        $this->assertSame($a['order']['ticketNumber'] + 1, $b['order']['ticketNumber']);
    }

    public function test_the_waiter_route_still_refuses_a_stuff_item(): void
    {
        $this->waiter('Wendy');
        $stuff = $this->stuffItem();
        $order = $this->openOrder($this->table(), [[$this->item(), 1, []]]);

        [$status, $body] = $this->call('POST', '/orders-app/api/orders/' . $order->getId() . '/rounds', [
            'clientKey' => bin2hex(random_bytes(8)), 'note' => '',
            'lines' => [['itemId' => $stuff->getId(), 'family' => 1, 'quantity' => 1, 'hold' => false, 'note' => '', 'choiceIds' => []]],
        ]);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('lines.0', $body['error']['fields']);
    }

    public function test_a_write_without_x_requested_with_is_refused(): void
    {
        $me = $this->waiter('Header Hal');
        $item = $this->stuffItem();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/orders')
            ->withParsedBody(['clientKey' => 'nohdr', 'note' => '', 'lines' => [$this->line($item)]]);
        $this->em->clear();

        $response = $this->app->handle($request);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, $this->orderCount($me->getId()));
    }

    public function test_the_advisory_lock_is_taken_inside_the_transaction_before_the_ticket_number_is_read(): void
    {
        $me = $this->waiter('Lock Larry');
        $item = $this->stuffItem();
        $log = new QueryLog($this->em);
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../../app/settings.php')($builder);
        (require __DIR__ . '/../../../app/dependencies.php')($builder);
        $container = $builder->build();
        $logging = $log->em();
        $container->set(EntityManager::class, $logging);
        (new \ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['clientKey' => 'lock-test-key', 'note' => '', 'lines' => [$this->line($item)]]);
        $response = $container->get(CreateStaffOrder::class)($request, new Response());

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $lock = $ticket = null;
        foreach ($log->sql as $i => $sql) {
            if ($lock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                $lock = $i;
            }
            if ($ticket === null && str_contains($sql, 'MAX(') && str_contains($sql, 'ticket_number')) {
                $ticket = $i;
            }
        }
        $this->assertNotNull($lock, "takes the lock:\n" . $log->dump());
        $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $log->sql[$lock]);
        $this->assertSame(2, $log->levels[$lock], 'inside the action\'s own transaction');
        $this->assertNotNull($ticket, "and reads the ticket number:\n" . $log->dump());
        $this->assertLessThan($ticket, $lock);
        unset($me);
    }
}
