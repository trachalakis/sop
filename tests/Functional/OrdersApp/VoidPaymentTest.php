<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Tests\Support\DatabaseTestCase;

/** `DELETE /orders-app/api/payments/{id}`. */
final class VoidPaymentTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function take(int $orderId, array $body): array
    {
        return $this->call('POST', '/orders-app/api/orders/' . $orderId . '/payments', $body);
    }

    public function test_void_restores_the_due_and_unticks(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]], [$item, 1, ['family' => 2]]]);
        $id = $order->getId();
        [, $paid] = $this->take($id, ['amount' => 500, 'method' => 'cash', 'family' => 1, 'expectedDue' => 1000]);
        $this->assertContains(true, $this->ticks($id));

        [$status, $body] = $this->call('DELETE', '/orders-app/api/payments/' . $paid['paymentId']);

        $this->assertSame(200, $status);
        $this->assertSame(1000, $body['due']);
        $this->assertSame([], $body['payments']);
        $this->assertSame([false, false], array_values($this->ticks($id)));
        $row = $this->em->getConnection()->fetchAssociative('SELECT voided_at, voided_by FROM order_payments WHERE id = ?', [$paid['paymentId']]);
        $this->assertNotNull($row['voided_at']);
        $this->assertNotNull($row['voided_by']);
    }

    public function test_double_void_is_a_no_op_200(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);
        [, $paid] = $this->take($order->getId(), ['amount' => 500, 'method' => 'cash', 'expectedDue' => 500]);
        $this->call('DELETE', '/orders-app/api/payments/' . $paid['paymentId']);
        $first = $this->em->getConnection()->fetchOne('SELECT voided_at FROM order_payments WHERE id = ?', [$paid['paymentId']]);

        [$status, $body] = $this->call('DELETE', '/orders-app/api/payments/' . $paid['paymentId']);

        $this->assertSame(200, $status);
        $this->assertSame(500, $body['due']);
        $this->assertSame($first, $this->em->getConnection()->fetchOne('SELECT voided_at FROM order_payments WHERE id = ?', [$paid['paymentId']]));
    }

    public function test_unknown_payment_is_404(): void
    {
        [$status, $body] = $this->call('DELETE', '/orders-app/api/payments/2147483000');
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $body['error']['code']);
    }

    public function test_void_on_a_closed_order_is_409_closed(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'G', 5.0), 1, []]]);
        $id = $order->getId();
        [, $paid] = $this->take($id, ['amount' => 500, 'method' => 'cash', 'expectedDue' => 500]);
        $this->call('POST', '/orders-app/api/orders/' . $id . '/close', []);

        [$status, $body] = $this->call('DELETE', '/orders-app/api/payments/' . $paid['paymentId']);

        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }

    public function test_voiding_share_payments_follows_order_money_split(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'Big', 10.0), 1, []]]);
        $id = $order->getId();
        [, $one] = $this->take($id, ['amount' => 500, 'method' => 'cash', 'share' => ['index' => 1, 'count' => 2], 'expectedDue' => 1000]);
        [, $two] = $this->take($id, ['amount' => 500, 'method' => 'card', 'family' => 1, 'expectedDue' => 500]);
        $this->assertNull($two['split']);   // the family payment is the latest and the split no longer adds up

        [, $body] = $this->call('DELETE', '/orders-app/api/payments/' . $two['paymentId']);
        $this->assertSame(['count' => 2, 'base' => 1000, 'shares' => [500, 500], 'paidIndexes' => [1]], $body['split']);

        [, $body] = $this->call('DELETE', '/orders-app/api/payments/' . $one['paymentId']);
        $this->assertNull($body['split']);
        $this->assertSame(1000, $body['due']);
    }
}
