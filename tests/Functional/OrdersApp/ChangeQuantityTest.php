<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Tests\Support\DatabaseTestCase;

/** `PUT /orders-app/api/lines/{id}/quantity`. */
final class ChangeQuantityTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function qty(int $lineId, array $body): array
    {
        return $this->call('PUT', '/orders-app/api/lines/' . $lineId . '/quantity', $body);
    }

    /** @return array{0: Order, 1: int, 2: MenuItem} */
    private function one(int $quantity = 4, array $opts = [], float $price = 5.0): array
    {
        $item = $this->item(null, 'Gyros', $price);
        $order = $this->openOrder($this->table(), [[$item, $quantity, $opts]]);

        return [$order, $order->getOrderEntries()->first()->getId(), $item];
    }

    public function test_down_by_two_writes_two_cancellation_rows_with_user_reason_and_time_restores_stock_and_resets_discount(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $item->setTrackAvailableQuantity(true);
        $item->setAvailableQuantity(10);
        $order = $this->openOrder($this->table(), [[$item, 4, ['discount' => 3.0, 'discountReason' => 'ON_THE_HOUSE']]]);
        $id = $order->getOrderEntries()->first()->getId();

        [$status, $body] = $this->qty($id, ['quantity' => 2, 'expected' => 4, 'reason' => '  Δεν το ήθελαν  ']);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('printLineId', $body);
        $line = $this->lineIn($body, $id);
        $this->assertSame(2, $line['quantity']);
        $this->assertSame(1000, $line['total']);
        $this->assertSame(0, $line['discount']);
        $this->assertFalse($line['onTheHouse']);
        $this->assertSame(2, $line['cancelled'][0]['count']);
        $this->assertSame('Δεν το ήθελαν', $line['cancelled'][0]['reason']);
        $this->assertSame('Wendy Waiter', $line['cancelled'][0]['by']);

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM order_entry_cancellations WHERE order_entry_id = ?', [$id]);
        $this->assertCount(2, $rows, 'one row per cancelled unit');
        foreach ($rows as $row) {
            $this->assertNotNull($row['user_id']);
            $this->assertSame('Δεν το ήθελαν', $row['cancellation_reason']);
            $this->assertNotNull($row['created_at']);
        }
        $this->assertSame(12, $this->em->find(MenuItem::class, $item->getId())->getAvailableQuantity());
    }

    public function test_a_second_cancellation_adds_rows_to_the_first(): void
    {
        [, $id] = $this->one(5);
        $this->qty($id, ['quantity' => 4, 'expected' => 5, 'reason' => 'A']);
        $this->qty($id, ['quantity' => 1, 'expected' => 4, 'reason' => 'B']);

        $this->assertSame(4, $this->cancellationRows($id));
    }

    public function test_down_without_a_reason_or_with_a_blank_or_oversized_one_is_422_and_changes_nothing(): void
    {
        [$order, $id] = $this->one(3);

        foreach ([[], ['reason' => ''], ['reason' => '   '], ['reason' => str_repeat('x', 256)], ['reason' => 5]] as $extra) {
            [$status, $body] = $this->qty($id, ['quantity' => 1, 'expected' => 3] + $extra);
            $this->assertSame(422, $status);
            $this->assertArrayHasKey('reason', $body['error']['fields']);
        }
        $this->assertSame(0, $this->cancellationRows($id));
        $this->assertSame(3, $this->reload($order->getId())->getOrderEntries()->first()->getQuantity());
    }

    public function test_an_expected_mismatch_is_409_changed_and_the_same_quantity_is_422(): void
    {
        [, $id] = $this->one(3);

        [$status, $body] = $this->qty($id, ['quantity' => 1, 'expected' => 2, 'reason' => 'x']);
        $this->assertSame(409, $status);
        $this->assertSame('changed', $body['error']['code']);

        [$status] = $this->qty($id, ['quantity' => 3, 'expected' => 3, 'reason' => 'x']);
        $this->assertSame(422, $status);
        $this->assertSame(0, $this->cancellationRows($id));
    }

    public function test_bad_numbers_are_422_and_a_bad_body_is_400(): void
    {
        [, $id] = $this->one(3);

        foreach ([['quantity' => 100, 'expected' => 3], ['quantity' => -1, 'expected' => 3], ['quantity' => 'x', 'expected' => 3], ['quantity' => 1], ['quantity' => 1, 'expected' => 'y']] as $body) {
            [$status, $answer] = $this->qty($id, $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame('validation', $answer['error']['code']);
        }
        [$status, $answer] = $this->call('PUT', '/orders-app/api/lines/' . $id . '/quantity');
        $this->assertSame(400, $status);
        $this->assertSame('bad_request', $answer['error']['code']);
    }

    public function test_to_zero_keeps_the_line_clears_held_and_shows_the_cancellation(): void
    {
        [$order, $id] = $this->one(2, ['held' => true]);

        [$status, $body] = $this->qty($id, ['quantity' => 0, 'expected' => 2, 'reason' => 'Λάθος']);

        $this->assertSame(200, $status);
        $line = $this->lineIn($body, $id);
        $this->assertSame(0, $line['quantity']);
        $this->assertFalse($line['held']);
        $this->assertSame(2, $line['cancelled'][0]['count']);
        $this->assertSame(0, $body['heldCount']);
        $this->assertSame(0, $body['total']);
        $this->assertCount(1, $this->reload($order->getId())->getOrderEntries());
    }

    public function test_up_on_a_sent_line_decrements_stock_resets_discount_and_answers_the_print_hint(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $item->setTrackAvailableQuantity(true);
        $item->setAvailableQuantity(10);
        $order = $this->openOrder($this->table(), [[$item, 1, ['discount' => 5.0, 'discountReason' => 'ON_THE_HOUSE']]]);
        $id = $order->getOrderEntries()->first()->getId();

        [$status, $body] = $this->qty($id, ['quantity' => 4, 'expected' => 1]);

        $this->assertSame(200, $status);
        $this->assertSame($id, $body['printLineId']);
        $this->assertSame(3, $body['printQuantity']);
        $line = $this->lineIn($body, $id);
        $this->assertSame(4, $line['quantity']);
        $this->assertSame(2000, $line['total'], 'the on-the-house discount is gone');
        $this->assertFalse($line['onTheHouse']);
        $this->assertSame(7, $this->em->find(MenuItem::class, $item->getId())->getAvailableQuantity());
        $this->assertSame(0, $this->cancellationRows($id));
    }

    public function test_up_on_a_held_line_keeps_it_held_and_gives_no_print_keys(): void
    {
        [, $id] = $this->one(1, ['held' => true]);

        [$status, $body] = $this->qty($id, ['quantity' => 2, 'expected' => 1]);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('printLineId', $body);
        $this->assertArrayNotHasKey('printQuantity', $body);
        $this->assertTrue($this->lineIn($body, $id)['held']);
    }

    public function test_up_is_refused_for_an_inactive_or_out_of_stock_item_but_down_is_not(): void
    {
        [, $id, $item] = $this->one(2);
        $item->setInStock(false);
        $this->em->flush();

        [$status] = $this->qty($id, ['quantity' => 3, 'expected' => 2]);
        $this->assertSame(422, $status);

        $item->setInStock(true);
        $item->setIsActive(false);
        $this->em->flush();
        [$status] = $this->qty($id, ['quantity' => 3, 'expected' => 2]);
        $this->assertSame(422, $status);
        [$status] = $this->qty($id, ['quantity' => 1, 'expected' => 2, 'reason' => 'x']);
        $this->assertSame(200, $status);
    }

    public function test_cancelling_the_unpaid_line_ticks_the_settled_remainder(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]], [$item, 1, ['family' => 2]]]);
        $this->pay($order, 500, 1);
        [$a, $b] = array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());

        $this->qty($b, ['quantity' => 0, 'expected' => 1, 'reason' => 'x']);

        $this->assertSame([$a => true, $b => true], $this->ticks($order->getId()), 'due is 0 so every line is ticked');
    }

    public function test_unknown_line_404_and_closed_order_409(): void
    {
        [$status] = $this->qty(2000000000, ['quantity' => 1, 'expected' => 2, 'reason' => 'x']);
        $this->assertSame(404, $status);

        [$order, $id] = $this->one(2);
        $order->setStatus('PAID');
        $this->em->flush();
        [$status, $body] = $this->qty($id, ['quantity' => 1, 'expected' => 2, 'reason' => 'x']);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }
}
