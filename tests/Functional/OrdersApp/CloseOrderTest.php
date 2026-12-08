<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\BoardData;
use Domain\Entities\Order;
use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/orders/{id}/close`. */
final class CloseOrderTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function close(int $id): array
    {
        return $this->call('POST', '/orders-app/api/orders/' . $id . '/close');
    }

    private function board(): array
    {
        $this->em->clear();

        return $this->container->get(BoardData::class)->payload();
    }

    public function test_due_blocks_the_close(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);

        [$status, $body] = $this->close($order->getId());

        $this->assertSame(409, $status);
        $this->assertSame('due', $body['error']['code']);
        $this->assertSame(500, $body['error']['fields']['due']);
        $this->assertSame('OPEN', $this->reload($order->getId())->getStatus());
    }

    public function test_held_units_block_the_close_but_a_held_line_at_zero_does_not(): void
    {
        $item = $this->item(null, 'G', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 2, ['held' => true, 'discount' => 10.0]], [$item, 3, ['held' => true, 'discount' => 15.0]]]);
        $id = $order->getId();

        [$status, $body] = $this->close($id);
        $this->assertSame(409, $status);
        $this->assertSame('held', $body['error']['code']);
        $this->assertSame(5, $body['error']['fields']['held']);

        $order = $this->reload($id);
        foreach ($order->getOrderEntries() as $e) {
            $e->setQuantity(0);
            $e->setDiscount(0.0);
        }
        $this->em->flush();

        [$status, $body] = $this->close($id);
        $this->assertSame(200, $status);
        $this->assertTrue($body['closed']);
    }

    public function test_happy_path(): void
    {
        $table = $this->table();
        $order = $this->openOrder($table, [[$this->item(null, 'G', 5.0), 1, []]]);
        $id = $order->getId();
        $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 500, 'method' => 'cash', 'expectedDue' => 500]);

        [$status, $body] = $this->close($id);

        $this->assertSame(200, $status);
        $this->assertTrue($body['closed']);
        $this->assertSame('closed', $body['status']);
        $reloaded = $this->reload($id);
        $this->assertSame('PAID', $reloaded->getStatus());
        $this->assertNotNull($reloaded->getPaidAt());
        $this->assertNull($reloaded->getCancelledAt());
        $this->assertSame([true], array_values($this->ticks($id)));

        $board = $this->board();
        $this->assertNotContains($id, array_column($board['orders'], 'id'));
        $this->assertContains($table->getId(), array_column($board['freeTables'], 'id'));
    }

    public function test_an_order_with_no_lines_is_cancelled_not_paid(): void
    {
        $table = $this->table();
        $order = $this->openOrder($table);
        $id = $order->getId();

        [$status, $body] = $this->close($id);

        $this->assertSame(200, $status);
        $this->assertTrue($body['closed']);
        $this->assertSame('cancelled', $body['status']);
        $reloaded = $this->reload($id);
        $this->assertSame('CANCELLED', $reloaded->getStatus());
        $this->assertNotNull($reloaded->getCancelledAt());
        $this->assertNull($reloaded->getPaidAt());
        $this->assertNotContains($id, array_column($this->board()['orders'], 'id'));
        $this->assertContains($table->getId(), array_column($this->board()['freeTables'], 'id'));
    }

    public function test_an_all_cancelled_order_closes_paid_with_every_line_ticked(): void
    {
        $item = $this->item(null, 'G', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, []], [$item, 1, []]]);
        $id = $order->getId();
        foreach ($order->getOrderEntries() as $e) {
            $e->setQuantity(0);
        }
        $this->em->flush();

        [$status, $body] = $this->close($id);

        $this->assertSame(200, $status);
        $this->assertSame('closed', $body['status']);
        $this->assertSame('PAID', $this->reload($id)->getStatus());
        $this->assertSame([true, true], array_values($this->ticks($id)));
    }

    public function test_closing_twice_is_409_closed(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);
        $id = $order->getId();
        $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 500, 'method' => 'cash', 'expectedDue' => 500]);
        $this->close($id);

        [$status, $body] = $this->close($id);

        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }

    public function test_an_overpaid_order_closes(): void
    {
        $item = $this->item(null, 'G', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 2, []]]);
        $id = $order->getId();
        $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 1000, 'method' => 'cash', 'expectedDue' => 1000]);
        $line = $this->reload($id)->getOrderEntries()->first();
        $line->setQuantity(1);
        $this->em->flush();

        [$status, $body] = $this->close($id);

        $this->assertSame(200, $status);
        $this->assertSame(-500, $body['due']);
        $this->assertSame('closed', $body['status']);
    }

    public function test_unknown_order_is_404(): void
    {
        [$status] = $this->close(2147483000);
        $this->assertSame(404, $status);
    }
}
