<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Tests\Support\DatabaseTestCase;

/** `PUT /orders-app/api/lines/{id}/discount`. */
final class SetDiscountTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function disc(int $lineId, ?array $body): array
    {
        return $this->call('PUT', '/orders-app/api/lines/' . $lineId . '/discount', $body);
    }

    /** 2 x (5.00 + 0.50 extra) = 11.00 */
    private function line(array $opts = []): array
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 2, $opts + ['extras' => [['Cheese', 0.5]]]]]);

        return [$order, $order->getOrderEntries()->first()->getId()];
    }

    public function test_an_amount_inside_the_line_is_stored_in_euros_with_no_reason(): void
    {
        [$order, $id] = $this->line(['discountReason' => 'ON_THE_HOUSE', 'discount' => 11.0]);

        [$status, $body] = $this->disc($id, ['amount' => 250]);

        $this->assertSame(200, $status);
        $line = $this->lineIn($body, $id);
        $this->assertSame(250, $line['discount']);
        $this->assertFalse($line['onTheHouse']);
        $this->assertSame(850, $line['total']);
        $this->assertSame(850, $body['total']);
        $this->assertNull($this->reload($order->getId())->getOrderEntries()->first()->getDiscountReason());
    }

    public function test_the_bound_is_the_undiscounted_line_total_exactly(): void
    {
        [, $id] = $this->line(['discount' => 1.0]);

        [$status, $body] = $this->disc($id, ['amount' => 1101]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('amount', $body['error']['fields']);

        [$status, $body] = $this->disc($id, ['amount' => 1100]);
        $this->assertSame(200, $status);
        $this->assertSame(0, $this->lineIn($body, $id)['total']);
    }

    public function test_on_the_house_takes_the_whole_line_and_sets_the_reason_and_zero_clears_it(): void
    {
        [$order, $id] = $this->line(['discount' => 2.0]);

        [$status, $body] = $this->disc($id, ['onTheHouse' => true]);
        $this->assertSame(200, $status);
        $line = $this->lineIn($body, $id);
        $this->assertTrue($line['onTheHouse']);
        $this->assertSame(1100, $line['discount']);
        $this->assertSame(0, $line['total']);
        $this->assertSame('ON_THE_HOUSE', $this->reload($order->getId())->getOrderEntries()->first()->getDiscountReason());

        [$status, $body] = $this->disc($id, ['amount' => 0]);
        $this->assertSame(200, $status);
        $line = $this->lineIn($body, $id);
        $this->assertSame(0, $line['discount']);
        $this->assertFalse($line['onTheHouse']);
        $this->assertSame(1100, $line['total']);
        $this->assertNull($this->reload($order->getId())->getOrderEntries()->first()->getDiscountReason());
    }

    public function test_on_the_house_is_cleared_by_a_later_quantity_change(): void
    {
        [, $id] = $this->line();
        $this->disc($id, ['onTheHouse' => true]);

        [, $body] = $this->call('PUT', '/orders-app/api/lines/' . $id . '/quantity', ['quantity' => 3, 'expected' => 2]);

        $line = $this->lineIn($body, $id);
        $this->assertFalse($line['onTheHouse']);
        $this->assertSame(1650, $line['total']);
    }

    public function test_bad_bodies(): void
    {
        [, $id] = $this->line();

        foreach ([[], ['amount' => 100, 'onTheHouse' => true], ['amount' => -1], ['amount' => 1.5], ['amount' => '100'], ['onTheHouse' => false], ['amount' => null]] as $body) {
            [$status, $answer] = $this->disc($id, $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame('validation', $answer['error']['code']);
        }
        [$status] = $this->disc($id, null);
        $this->assertSame(400, $status);
    }

    public function test_a_cancelled_line_cannot_be_discounted_and_a_closed_or_unknown_line_is_refused(): void
    {
        [$order, $id] = $this->line();
        $this->call('PUT', '/orders-app/api/lines/' . $id . '/quantity', ['quantity' => 0, 'expected' => 2, 'reason' => 'x']);
        [$status] = $this->disc($id, ['onTheHouse' => true]);
        $this->assertSame(422, $status);

        [$status] = $this->disc(2000000000, ['amount' => 1]);
        $this->assertSame(404, $status);

        $o = $this->reload($order->getId());
        $o->setStatus('PAID');
        $this->em->flush();
        [$status, $body] = $this->disc($id, ['amount' => 0]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }
}
