<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Domain\Entities\Table;
use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/lines/{id}/move`. */
final class MoveLineTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function move(int $lineId, ?array $body): array
    {
        return $this->call('POST', '/orders-app/api/lines/' . $lineId . '/move', $body);
    }

    private function ids(\Domain\Entities\Order $order): array
    {
        return array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());
    }

    public function test_a_whole_line_moves_into_a_transfer_round_in_family_one_keeping_its_discount_and_history(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $sourceTable = $this->table('S');
        $source = $this->openOrder($sourceTable, [[$item, 2, ['family' => 3, 'discount' => 1.0, 'note' => 'no onion', 'held' => true]], [$item, 1, []]]);
        $target = $this->openOrder($this->table('D'), [[$item, 1, []]]);
        [$moving, $staying] = $this->ids($source);
        $this->em->getConnection()->executeStatement(
            "INSERT INTO order_entry_cancellations (order_entry_id, cancellation_reason, created_at) VALUES (?, 'old', date_trunc('second', now()))",
            [$moving],
        );
        $sourceId = $source->getId();
        $targetId = $target->getId();
        $sourceName = $sourceTable->getName();

        [$status, $body] = $this->move($moving, ['quantity' => 2, 'targetOrderId' => $targetId]);

        $this->assertSame(200, $status);
        $this->assertSame($targetId, $body['targetOrderId']);
        $this->assertSame(500, $body['total'], 'the source keeps only the other line');
        $this->assertNull($this->lineIn($body, $moving));
        $this->assertNotNull($this->lineIn($body, $staying));

        [, $t] = $this->call('GET', '/orders-app/api/orders/' . $targetId);
        $this->assertSame(500 + 900, $t['total'], 'two units at 5.00 less the 1.00 discount, plus the target own line');
        $line = $this->lineIn($t, $moving);
        $this->assertSame(1, $line['family']);
        $this->assertSame(100, $line['discount']);
        $this->assertTrue($line['held']);
        $this->assertSame('no onion', $line['note']);
        $this->assertCount(1, $line['cancelled']);
        foreach ($t['rounds'] as $round) {
            if ($this->lineIn(['rounds' => [$round]], $moving) !== null) {
                $this->assertSame('Μεταφορά από τραπέζι ' . $sourceName, $round['note']);
                $this->assertCount(1, $round['lines']);
            }
        }
        $this->assertCount(2, $this->reload($targetId)->getOrderEntryGroups());
        $this->assertSame([$staying], $this->ids($this->reload($sourceId)));
    }

    public function test_is_paid_is_recomputed_on_both_orders(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $source = $this->openOrder($this->table('S'), [[$item, 1, []], [$item, 1, []]]);
        $target = $this->openOrder($this->table('D'), [[$item, 1, []]]);
        [$keep, $go] = $this->ids($source);
        [$other] = $this->ids($target);
        $this->pay($source, 500, null);   // a table payment: due 5.00 on a 10.00 table, nothing ticked
        $this->assertSame([$keep => false, $go => false], $this->ticks($source->getId()));
        $this->em->getConnection()->executeStatement('UPDATE order_entries SET is_paid = true WHERE id = ?', [$go]);

        [$status] = $this->move($go, ['quantity' => 1, 'targetOrderId' => $target->getId()]);

        $this->assertSame(200, $status);
        $this->assertSame([$keep => true], $this->ticks($source->getId()), 'the source is settled now (total 5.00, paid 5.00)');
        $expected = [$other => false, $go => false];
        ksort($expected);   // ticks() answers in id order
        $this->assertSame($expected, $this->ticks($target->getId()), 'the tick that was earned on the source does not follow the line');
    }

    public function test_a_partial_move_splits_the_line_copies_extras_and_writes_no_cancellations(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $source = $this->openOrder($this->table('S'), [[$item, 4, ['family' => 2, 'held' => true, 'note' => 'well done', 'weight' => 1500, 'extras' => [['Cheese', 0.5], ['Egg', 1.0]]]]]);
        $target = $this->openOrder($this->table('D'));
        [$id] = $this->ids($source);
        $before = (int) round($source->getOrderEntries()->first()->getPrice() * 100);

        [$status, $body] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $target->getId()]);

        $this->assertSame(200, $status);
        $this->assertSame(3, $this->lineIn($body, $id)['quantity']);
        $this->assertSame(0, $this->cancellationRows($id));
        $this->assertSame($before * 3 / 4, $body['total']);

        $t = $this->reload($target->getId());
        $this->assertCount(1, $t->getOrderEntries());
        $copy = $t->getOrderEntries()->first();
        $this->assertNotSame($id, $copy->getId());
        $this->assertSame(1, $copy->getQuantity());
        $this->assertSame(1, $copy->getFamily());
        $this->assertTrue($copy->isHeld());
        $this->assertSame('well done', $copy->getNotes());
        $this->assertSame(1500, $copy->getWeight());
        $this->assertSame($item->getId(), $copy->getMenuItem()->getId());
        $this->assertSame(0.0, $copy->getDiscount());
        $this->assertSame(0, $this->cancellationRows($copy->getId()));
        $extras = array_map(fn($e) => [$e->getName(), $e->getPrice()], $copy->getOrderEntryExtras()->toArray());
        sort($extras);
        $this->assertSame([['Cheese', 0.5], ['Egg', 1.0]], $extras);
        $this->assertSame($before / 4, (int) round($copy->getPrice() * 100));
        $this->assertStringStartsWith('Μεταφορά από τραπέζι ', $copy->getOrderEntryGroup()->getNotes());
        $source = $this->reload($source->getId());
        $this->assertCount(1, $source->getOrderEntries());
        $this->assertSame($id, $source->getOrderEntries()->first()->getId());
    }

    public function test_a_partial_move_of_a_discounted_line_is_422_and_changes_nothing(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $source = $this->openOrder($this->table('S'), [[$item, 3, ['discount' => 0.5]]]);
        $target = $this->openOrder($this->table('D'));
        [$id] = $this->ids($source);

        [$status, $body] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $target->getId()]);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('quantity', $body['error']['fields']);
        $this->assertCount(0, $this->reload($target->getId())->getOrderEntries());
        $this->assertSame(3, $this->reload($source->getId())->getOrderEntries()->first()->getQuantity());

        [$status] = $this->move($id, ['quantity' => 3, 'targetOrderId' => $target->getId()]);
        $this->assertSame(200, $status, 'the whole discounted line may move');
    }

    public function test_refusals_leave_both_orders_untouched(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $source = $this->openOrder($this->table('S'), [[$item, 2, []], [$item, 0, []]]);
        $target = $this->openOrder($this->table('D'));
        $closed = $this->openOrder($this->table('C'));
        $closed->setStatus('PAID');
        $this->em->flush();
        [$id, $zero] = $this->ids($source);
        $sid = $source->getId();
        $tid = $target->getId();

        [$status] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $sid]);
        $this->assertSame(422, $status, 'to itself');
        [$status, $body] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $closed->getId()]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
        [$status] = $this->move($id, ['quantity' => 1, 'targetOrderId' => 2000000000]);
        $this->assertSame(404, $status);
        [$status] = $this->move($id, ['quantity' => 3, 'targetOrderId' => $tid]);
        $this->assertSame(422, $status, 'more than the line holds');
        [$status] = $this->move($id, ['quantity' => 0, 'targetOrderId' => $tid]);
        $this->assertSame(422, $status);
        [$status] = $this->move($zero, ['quantity' => 1, 'targetOrderId' => $tid]);
        $this->assertSame(422, $status, 'a cancelled line has nothing to move');
        [$status] = $this->move($id, ['quantity' => 1]);
        $this->assertSame(422, $status);
        [$status] = $this->move($id, null);
        $this->assertSame(400, $status);
        [$status] = $this->move(2000000000, ['quantity' => 1, 'targetOrderId' => $tid]);
        $this->assertSame(404, $status);

        $this->assertCount(2, $this->reload($sid)->getOrderEntries());
        $this->assertCount(0, $this->reload($tid)->getOrderEntries());
        $this->assertCount(0, $this->reload($tid)->getOrderEntryGroups(), 'no stray transfer round');
    }

    public function test_a_closed_source_is_409_and_a_target_that_is_not_a_table_order_is_404(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $source = $this->openOrder($this->table('S'), [[$item, 1, []]]);
        $takeAway = $this->openOrder($this->table('T'));
        $takeAway->setTable(null);
        $this->em->flush();
        [$id] = $this->ids($source);
        $tid = $takeAway->getId();

        [$status] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $tid]);
        $this->assertSame(404, $status);

        $this->reload($source->getId())->setStatus('PAID');
        $this->em->flush();
        $other = $this->openOrder($this->table('D'));
        [$status, $body] = $this->move($id, ['quantity' => 1, 'targetOrderId' => $other->getId()]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }
}
