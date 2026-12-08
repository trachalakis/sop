<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/orders/{id}/bill-printed`. */
final class BillPrintedTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function stamp(int $id): array
    {
        return $this->call('POST', '/orders-app/api/orders/' . $id . '/bill-printed');
    }

    public function test_it_stamps_and_the_state_reads_attention(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);

        [$status, $body] = $this->stamp($order->getId());

        $this->assertSame(200, $status);
        $this->assertSame('attention', $body['state']);
        $this->assertNotNull($body['billPrintedAt']);
        [, $board] = $this->call('GET', '/orders-app/api/data');
        $tile = array_values(array_filter($board['orders'], fn($o) => $o['id'] === $order->getId()))[0];
        $this->assertSame('attention', $tile['state']);
    }

    public function test_a_later_round_clears_it(): void
    {
        $item = $this->item(null, 'G', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, []]]);
        $this->stamp($order->getId());

        [$status, $body] = $this->call('POST', '/orders-app/api/orders/' . $order->getId() . '/rounds', [
            'clientKey' => 'k-' . bin2hex(random_bytes(4)),
            'lines' => [['itemId' => $item->getId(), 'quantity' => 1, 'family' => 1]],
        ]);

        $this->assertSame(201, $status);
        $this->assertSame('ordered', $body['state']);
        $this->assertNull($body['billPrintedAt']);
    }

    public function test_fully_paid_is_not_attention(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);
        $this->stamp($order->getId());

        [, $body] = $this->call('POST', '/orders-app/api/orders/' . $order->getId() . '/payments', ['amount' => 500, 'method' => 'cash', 'expectedDue' => 500]);

        $this->assertNotSame('attention', $body['state']);
        $this->assertSame('ordered', $body['state']);
    }

    public function test_closed_order_is_409_and_unknown_is_404(): void
    {
        $order = $this->openOrder($this->table());
        $this->call('POST', '/orders-app/api/orders/' . $order->getId() . '/close');
        [$status, $body] = $this->stamp($order->getId());
        $this->assertSame([409, 'closed'], [$status, $body['error']['code']]);
        [$status] = $this->stamp(2147483000);
        $this->assertSame(404, $status);
    }
}
