<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/orders/{id}/payments`. */
final class TakePaymentTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function pay1(int $orderId, array $body): array
    {
        return $this->call('POST', '/orders-app/api/orders/' . $orderId . '/payments', $body);
    }

    private function dues(array $body): array
    {
        $out = [];
        foreach ($body['families'] as $f) {
            $out[$f['n']] = $f['due'];
        }

        return $out;
    }

    /** Family A 6,00 (id a), family B 4,00 (id b). */
    private function twoFamilies(): array
    {
        $item = $this->item(null, 'Gyros', 2.0);
        $order = $this->openOrder($this->table(), [[$item, 3, ['family' => 1]], [$item, 2, ['family' => 2]]]);
        [$a, $b] = array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());

        return [$order->getId(), $a, $b];
    }

    public function test_a_family_paid_in_full_ticks_only_its_lines(): void
    {
        [$id, $a, $b] = $this->twoFamilies();

        [$status, $body] = $this->pay1($id, ['amount' => 600, 'method' => 'card', 'family' => 1, 'expectedDue' => 1000]);

        $this->assertSame(201, $status);
        $this->assertSame([1 => 0, 2 => 400], $this->dues($body));
        $this->assertSame(400, $body['due']);
        $this->assertSame([$a => true, $b => false], $this->ticks($id));
        $this->assertNull($body['change']);
        $this->assertIsInt($body['paymentId']);
        $this->assertSame($body['paymentId'], $body['payments'][0]['id']);
    }

    public function test_a_part_payment_ticks_nothing(): void
    {
        [$id, $a, $b] = $this->twoFamilies();

        [$status, $body] = $this->pay1($id, ['amount' => 599, 'method' => 'cash', 'family' => 1, 'expectedDue' => 1000]);

        $this->assertSame(201, $status);
        $this->assertSame(1, $this->dues($body)[1]);
        $this->assertSame([$a => false, $b => false], $this->ticks($id));
    }

    public function test_a_table_payment_of_the_full_due_ticks_everything(): void
    {
        [$id, $a, $b] = $this->twoFamilies();

        [, $body] = $this->pay1($id, ['amount' => 1000, 'method' => 'cash', 'expectedDue' => 1000]);

        $this->assertSame(0, $body['due']);
        $this->assertSame([$a => true, $b => true], $this->ticks($id));
    }

    public function test_the_pool_is_applied_in_family_order(): void
    {
        [$id] = $this->twoFamilies();

        [, $body] = $this->pay1($id, ['amount' => 500, 'method' => 'cash', 'expectedDue' => 1000]);

        $this->assertSame([1 => 100, 2 => 400], $this->dues($body));
    }

    public function test_tendered_gives_change_and_is_stored(): void
    {
        [$id] = $this->twoFamilies();

        [$status, $body] = $this->pay1($id, ['amount' => 600, 'method' => 'cash', 'family' => 1, 'tendered' => 1000, 'expectedDue' => 1000]);

        $this->assertSame(201, $status);
        $this->assertSame(400, $body['change']);
        $stored = (int) $this->em->getConnection()->fetchOne('SELECT (tendered * 100)::int FROM order_payments WHERE id = ?', [$body['paymentId']]);
        $this->assertSame(1000, $stored);
    }

    /** @dataProvider bad */
    public function test_each_422(array $override, string $field): void
    {
        [$id] = $this->twoFamilies();
        $good = ['amount' => 300, 'method' => 'cash', 'expectedDue' => 1000];

        [$status, $body] = $this->pay1($id, $override + $good);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey($field, $body['error']['fields']);
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM order_payments WHERE order_id = ?', [$id]));
    }

    public static function bad(): array
    {
        return [
            'zero' => [['amount' => 0], 'amount'],
            'negative' => [['amount' => -5], 'amount'],
            'above family due' => [['amount' => 601, 'family' => 1], 'amount'],
            'above table due' => [['amount' => 1001], 'amount'],
            'float' => [['amount' => 3.5], 'amount'],
            'string' => [['amount' => '300'], 'amount'],
            'bad method' => [['method' => 'bitcoin'], 'method'],
            'tendered below' => [['tendered' => 299], 'tendered'],
            'tendered card' => [['method' => 'card', 'tendered' => 500], 'tendered'],
            'tendered float' => [['tendered' => 500.5], 'tendered'],
            'family and share' => [['family' => 1, 'share' => ['index' => 1, 'count' => 2]], 'family'],
            'unknown family' => [['family' => 7], 'family'],
            'family zero' => [['family' => 0], 'family'],
            'share count 1' => [['share' => ['index' => 1, 'count' => 1]], 'share'],
            'share count 9' => [['share' => ['index' => 1, 'count' => 9]], 'share'],
            'share index 0' => [['share' => ['index' => 0, 'count' => 2]], 'share'],
            'share index above' => [['share' => ['index' => 3, 'count' => 2]], 'share'],
            'no expectedDue' => [['expectedDue' => null], 'expectedDue'],
        ];
    }

    public function test_an_empty_body_is_a_validation_error(): void
    {
        [$id] = $this->twoFamilies();
        [$status, $body] = $this->pay1($id, []);   // an empty array is still an array: validation, not 400
        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
    }

    public function test_a_stale_expected_due_is_409_and_writes_nothing(): void
    {
        [$id] = $this->twoFamilies();

        [$status, $body] = $this->pay1($id, ['amount' => 300, 'method' => 'cash', 'expectedDue' => 900]);

        $this->assertSame(409, $status);
        $this->assertSame('changed', $body['error']['code']);
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM order_payments WHERE order_id = ?', [$id]));
    }

    public function test_unknown_order_404_and_closed_order_409(): void
    {
        [$status] = $this->pay1(2147483000, ['amount' => 1, 'method' => 'cash', 'expectedDue' => 0]);
        $this->assertSame(404, $status);

        [$id] = $this->twoFamilies();
        $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 1000, 'method' => 'cash', 'expectedDue' => 1000]);
        $this->call('POST', '/orders-app/api/orders/' . $id . '/close', []);
        [$status, $body] = $this->pay1($id, ['amount' => 1, 'method' => 'cash', 'expectedDue' => 0]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }

    public function test_a_split_fixes_its_base_and_the_last_share_takes_the_remainder(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(null, 'Big', 10.0), 1, []]]);
        $id = $order->getId();
        $share = fn(int $i, int $amount, int $due) => $this->pay1($id, ['amount' => $amount, 'method' => 'cash', 'share' => ['index' => $i, 'count' => 3], 'expectedDue' => $due]);

        [$status, $body] = $share(1, 333, 1000);
        $this->assertSame(201, $status);
        $this->assertSame(['count' => 3, 'base' => 1000, 'shares' => [333, 333, 334], 'paidIndexes' => [1]], $body['split']);
        $this->assertNull($body['payments'][0]['family']);

        [$status, $body] = $share(2, 333, 667);
        $this->assertSame(201, $status);
        $this->assertSame([1, 2], $body['split']['paidIndexes']);

        // An already paid index, and a different count, while the split is active.
        [$status, $b] = $share(2, 333, 334);
        $this->assertSame([409, 'changed'], [$status, $b['error']['code']]);
        [$status, $b] = $this->pay1($id, ['amount' => 167, 'method' => 'cash', 'share' => ['index' => 1, 'count' => 2], 'expectedDue' => 334]);
        $this->assertSame([409, 'changed'], [$status, $b['error']['code']]);
        // A wrong amount for the right index.
        [$status, $b] = $share(3, 333, 334);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('amount', $b['error']['fields']);

        [$status, $body] = $share(3, 334, 334);
        $this->assertSame(201, $status);
        $this->assertNull($body['split']);
        $this->assertSame(0, $body['due']);
    }

    public function test_a_stale_split_after_the_total_moved_is_refused_by_amount_and_a_new_one_works(): void
    {
        $item = $this->item(null, 'Big', 10.0);
        $order = $this->openOrder($this->table(), [[$item, 1, []]]);
        $id = $order->getId();
        $this->pay1($id, ['amount' => 500, 'method' => 'cash', 'share' => ['index' => 1, 'count' => 2], 'expectedDue' => 1000]);

        // The total moves: another round through the real route.
        [$status, $body] = $this->call('POST', '/orders-app/api/orders/' . $id . '/rounds', [
            'clientKey' => 'k-' . bin2hex(random_bytes(4)),
            'lines' => [['itemId' => $item->getId(), 'quantity' => 1, 'family' => 1]],
        ]);
        $this->assertSame(201, $status);
        $this->assertNull($body['split']);
        $this->assertSame(1500, $body['due']);

        // The old share (500) is not the freshly computed share of a NEW split on 1500 (750): 422.
        [$status, $b] = $this->pay1($id, ['amount' => 500, 'method' => 'cash', 'share' => ['index' => 2, 'count' => 2], 'expectedDue' => 1500]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('amount', $b['error']['fields']);

        [$status, $b] = $this->pay1($id, ['amount' => 500, 'method' => 'cash', 'share' => ['index' => 1, 'count' => 3], 'expectedDue' => 1500]);
        $this->assertSame(201, $status);
        $this->assertSame(['count' => 3, 'base' => 1500, 'shares' => [500, 500, 500], 'paidIndexes' => [1]], $b['split']);
    }

    public function test_a_share_with_nothing_due_is_422(): void
    {
        $order = $this->openOrder($this->table());
        [$status] = $this->pay1($order->getId(), ['amount' => 1, 'method' => 'cash', 'share' => ['index' => 1, 'count' => 2], 'expectedDue' => 0]);
        $this->assertSame(422, $status);
    }
}
