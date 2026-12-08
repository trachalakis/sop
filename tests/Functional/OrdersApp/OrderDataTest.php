<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\OrderData;
use Domain\Entities\OrderEntryCancellation;
use Domain\Entities\OrderPayment;
use Tests\Support\DatabaseTestCase;

/** One table's order: figures equal `Order::getPrice()` in cents, rounds, lines, cancellations, families, payments. */
final class OrderDataTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private function payload(int $id): ?array
    {
        $this->em->clear();

        return $this->container->get(OrderData::class)->payload($id, $this->athens('2037-05-05 21:00'));
    }

    public function test_an_unknown_or_take_away_order_is_null(): void
    {
        $this->waiter();
        $takeAway = $this->openOrder($this->table(), [[$this->item(), 1, []]]);
        $takeAway->setTable(null);
        $this->em->flush();

        $this->assertNull($this->payload(2147483000));
        $this->assertNull($this->payload($takeAway->getId()));
    }

    public function test_the_top_level_shape_and_header_fields(): void
    {
        $waiter = $this->waiter('Wendy Waiter');
        $table = $this->table();
        $order = $this->openOrder($table, [[$this->item(), 1, []]], '2037-05-05 19:15', $waiter);

        $p = $this->payload($order->getId());

        $this->assertSame([
            'serverNow', 'id', 'table', 'adults', 'children', 'seatedAt', 'state', 'status', 'waiter', 'reservation', 'total', 'paid', 'due',
            'heldCount', 'itemCount', 'nextRound', 'billPrintedAt', 'families', 'split', 'rounds', 'payments',
        ], array_keys($p));
        $this->assertSame($order->getId(), $p['id']);
        $this->assertSame(['id' => $table->getId(), 'name' => $table->getName()], $p['table']);
        $this->assertSame(2, $p['adults']);
        $this->assertSame(1, $p['children']);
        $this->assertSame('2037-05-05T19:15:00+03:00', $p['seatedAt']);
        $this->assertSame('Wendy Waiter', $p['waiter']);
        $this->assertNull($p['reservation']);
        $this->assertNull($p['billPrintedAt']);
        $this->assertSame('ordered', $p['state']);
        $this->assertSame('open', $p['status']);
    }

    public function test_figures_equal_get_price_in_cents(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 6.5);
        $order = $this->openOrder($this->table(), [
            [$item, 3, ['extras' => [['Cheese', 0.5], ['Bacon', 1.2]], 'discount' => 1.0, 'note' => 'well done']],
            [$item, 2, ['family' => 2, 'weight' => 500]],
            [$item, 1, ['family' => 2, 'price' => 4.3]],
        ]);
        $this->payment($order, 700);

        $p = $this->payload($order->getId());
        $entity = $this->em->find($order::class, $order->getId());
        $expectedLines = [];
        foreach ($entity->getOrderEntries() as $e) {
            $expectedLines[$e->getId()] = (int) round($e->getPrice() * 100);
        }

        $lines = [];
        foreach ($p['rounds'] as $round) {
            foreach ($round['lines'] as $line) {
                $lines[$line['id']] = $line;
            }
        }
        $this->assertSame($expectedLines, array_map(static fn(array $l): int => $l['total'], $lines));
        $this->assertSame((int) round($entity->getPrice() * 100), $p['total']);
        $this->assertSame(array_sum($expectedLines), $p['total']);
        $this->assertSame(700, $p['paid']);
        $this->assertSame($p['total'] - 700, $p['due']);
        $this->assertSame(6, $p['itemCount']);
        $this->assertSame(['Cheese', 'Bacon'], $lines[array_key_first($lines)]['options']);
        $this->assertSame('well done', $lines[array_key_first($lines)]['note']);
    }

    public function test_a_line_row_carries_every_documented_key(): void
    {
        $this->waiter();
        $printer = $this->printer();
        $item = $this->item(null, 'Gyros', 6.5);
        $item->setIsDrink(true);
        $item->setPrinters(new \Doctrine\Common\Collections\ArrayCollection([$printer]));
        $this->em->flush();
        $order = $this->openOrder($this->table(), [[$item, 2, ['held' => true, 'family' => 3, 'extras' => [['Cheese', 0.5]], 'weight' => 1500, 'discount' => 2.0, 'discountReason' => 'ON_THE_HOUSE']]]);

        $line = $this->payload($order->getId())['rounds'][0]['lines'][0];

        $this->assertSame(
            ['id', 'itemId', 'name', 'quantity', 'total', 'unit', 'held', 'family', 'note', 'options', 'weight', 'discount', 'onTheHouse', 'isDrink', 'menuPosition', 'printerIds', 'cancelled'],
            array_keys($line),
        );
        $this->assertSame($item->getId(), $line['itemId']);
        $this->assertStringStartsWith('Gyros', $line['name']);
        $this->assertSame(2, $line['quantity']);
        $this->assertTrue($line['held']);
        $this->assertSame(3, $line['family']);
        $this->assertSame(['Cheese'], $line['options']);
        $this->assertSame(1500, $line['weight']);
        $this->assertSame(200, $line['discount']);
        $this->assertTrue($line['onTheHouse']);
        $this->assertTrue($line['isDrink']);
        $this->assertSame($item->getMenuPosition(), $line['menuPosition']);
        $this->assertSame([$printer->getId()], $line['printerIds']);
        $this->assertSame([], $line['cancelled']);
        // unit = one unit before discount: 6.50 scaled to 1500 g (x1.5) = 9.75, + 0.50 extra = 10.25
        $this->assertSame(1025, $line['unit']);
    }

    public function test_unit_price_survives_a_line_cancelled_to_zero(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 6.5);
        $order = $this->openOrder($this->table(), [[$item, 0, ['extras' => [['Cheese', 0.5]]]]]);

        $line = $this->payload($order->getId())['rounds'][0]['lines'][0];

        $this->assertSame(0, $line['total']);
        $this->assertSame(700, $line['unit']);
    }

    public function test_cancellations_group_by_reason_person_and_minute(): void
    {
        $waiter = $this->waiter('Wendy Waiter');
        $other = $this->waiter('Otto Other');
        $_SESSION['user'] = $waiter;
        $item = $this->item();
        $order = $this->openOrder($this->table(), [[$item, 1, []]]);
        $entry = $this->em->find($order::class, $order->getId())->getOrderEntries()[0];
        $rows = [
            ['Too slow', $waiter, '2037-05-05 20:30:05'],
            ['Too slow', $waiter, '2037-05-05 20:30:40'],
            ['Too slow', $other, '2037-05-05 20:30:50'],
            ['Wrong item', $waiter, '2037-05-05 20:30:50'],
            ['Too slow', $waiter, '2037-05-05 20:31:01'],
        ];
        $collection = [];
        foreach ($rows as [$reason, $user, $at]) {
            $c = new OrderEntryCancellation();
            $c->setCancellationReason($reason);
            $c->setCreatedAt($this->athens($at));
            $c->setOrderEntry($entry);
            $c->setUser($user);
            $this->em->persist($c);
            $collection[] = $c;
        }
        $entry->setOrderEntryCancellations($collection);
        $this->em->flush();

        $cancelled = $this->payload($order->getId())['rounds'][0]['lines'][0]['cancelled'];

        $this->assertSame([
            ['count' => 2, 'reason' => 'Too slow', 'by' => 'Wendy Waiter', 'at' => '2037-05-05T20:30:05+03:00'],
            ['count' => 1, 'reason' => 'Too slow', 'by' => 'Otto Other', 'at' => '2037-05-05T20:30:50+03:00'],
            ['count' => 1, 'reason' => 'Wrong item', 'by' => 'Wendy Waiter', 'at' => '2037-05-05T20:30:50+03:00'],
            ['count' => 1, 'reason' => 'Too slow', 'by' => 'Wendy Waiter', 'at' => '2037-05-05T20:31:01+03:00'],
        ], $cancelled);
    }

    public function test_rounds_are_oldest_first_numbered_with_who_sent_them_and_next_round(): void
    {
        $waiter = $this->waiter('Wendy Waiter');
        $other = $this->waiter('Otto Other');
        $item = $this->item();
        $order = $this->openOrder($this->table(), [
            [$item, 1, ['group' => 'b', 'by' => $other, 'groupNote' => 'no onions']],
            [$item, 2, ['group' => 'a', 'by' => $waiter]],
            [$item, 3, ['group' => 'a', 'by' => $waiter]],
        ]);
        // Group "a" is created second by the fixture, so it is the later round; make "b" later to prove sorting.
        $groups = $this->em->find($order::class, $order->getId())->getOrderEntryGroups();
        $byNote = [];
        foreach ($groups as $g) {
            $byNote[$g->getNotes()] = $g;
        }
        $byNote['no onions']->setCreatedAt($this->athens('2037-05-05 20:50'));
        $this->em->flush();

        $p = $this->payload($order->getId());

        $this->assertSame([1, 2], array_column($p['rounds'], 'number'));
        $this->assertSame(['Wendy Waiter', 'Otto Other'], array_column($p['rounds'], 'by'));
        $this->assertSame(['', 'no onions'], array_column($p['rounds'], 'note'));
        $this->assertSame([2, 1], array_map(static fn(array $r): int => count($r['lines']), $p['rounds']));
        $this->assertSame(3, $p['nextRound']);
        $this->assertSame('2037-05-05T20:50:00+03:00', $p['rounds'][1]['sentAt']);
    }

    public function test_an_order_with_no_line_still_reports_family_one(): void
    {
        $this->waiter();
        $order = $this->openOrder($this->table());

        $p = $this->payload($order->getId());

        $this->assertSame([['n' => 1, 'label' => 'A', 'total' => 0, 'paid' => 0, 'due' => 0, 'itemCount' => 0]], $p['families']);
        $this->assertSame([], $p['rounds']);
        $this->assertSame(1, $p['nextRound']);
        $this->assertSame('seated', $p['state']);
    }

    public function test_families_come_from_order_money_with_labels(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 10.0);
        $order = $this->openOrder($this->table(), [
            [$item, 1, ['family' => 1]],
            [$item, 2, ['family' => 2]],
            [$item, 1, ['family' => 27]],
        ]);
        $this->payment($order, 1000, 2);

        $families = $this->payload($order->getId())['families'];

        $this->assertSame([1, 2, 27], array_column($families, 'n'));
        $this->assertSame(['A', 'B', '27'], array_column($families, 'label'));
        $this->assertSame([1000, 2000, 1000], array_column($families, 'total'));
        $this->assertSame([0, 1000, 0], array_column($families, 'paid'));
        $this->assertSame([1000, 1000, 1000], array_column($families, 'due'));
        $this->assertSame([1, 2, 1], array_column($families, 'itemCount'));
    }

    public function test_payments_list_non_voided_oldest_first_with_who_and_when(): void
    {
        $waiter = $this->waiter('Wendy Waiter');
        $item = $this->item(null, 'Gyros', 10.0);
        $order = $this->openOrder($this->table(), [[$item, 3, []]]);
        $first = $this->payment($order, 500, null, 'cash', '2037-05-05 20:40');
        $voided = $this->payment($order, 700, null, 'card', '2037-05-05 20:45');
        $voided->void($this->athens('2037-05-05 20:46'), $waiter);
        $third = $this->payment($order, 300, 1, 'other', '2037-05-05 20:50');
        $this->em->flush();

        $p = $this->payload($order->getId());

        $this->assertSame([$first->getId(), $third->getId()], array_column($p['payments'], 'id'));
        $this->assertSame(['id', 'amount', 'method', 'family', 'shareIndex', 'shareCount', 'by', 'at'], array_keys($p['payments'][0]));
        $this->assertSame([500, 300], array_column($p['payments'], 'amount'));
        $this->assertSame(['cash', 'other'], array_column($p['payments'], 'method'));
        $this->assertSame('Wendy Waiter', $p['payments'][0]['by']);
        $this->assertSame('2037-05-05T20:40:00+03:00', $p['payments'][0]['at']);
        $this->assertSame(800, $p['paid'], 'a voided payment stops counting');
        $this->assertSame(2200, $p['due']);
        $this->assertNull($p['split']);
    }

    public function test_held_count_state_and_the_reservation_link(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 10.0);
        $table = $this->table();
        $order = $this->openOrder($table, [[$item, 2, ['held' => true]], [$item, 1, []]]);
        $booking = $this->booking('Smith', '2037-05-05 20:30', [$table->getName()]);
        $order->setReservation($booking);
        $order->setBillPrintedAt($this->athens('2037-05-05 20:55'));
        $this->em->flush();

        $p = $this->payload($order->getId());

        $this->assertSame(2, $p['heldCount']);
        $this->assertSame('attention', $p['state']);
        $this->assertSame('2037-05-05T20:55:00+03:00', $p['billPrintedAt']);
        $this->assertSame(['id' => $booking->getId(), 'name' => 'Smith', 'time' => '20:30'], $p['reservation']);
    }

    public function test_the_board_tile_and_the_detail_agree_on_state_and_held(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 10.0);
        $order = $this->openOrder($this->table(), [[$item, 2, ['held' => true]]]);
        $this->payment($order, 500);
        $this->em->clear();

        $board = $this->container->get(\Application\Actions\OrdersApp\Api\BoardData::class)->payload($this->athens('2037-05-05 21:00'));
        $tile = array_values(array_filter($board['orders'], static fn(array $o): bool => $o['id'] === $order->getId()))[0];
        $detail = $this->payload($order->getId());

        $this->assertSame($detail['state'], $tile['state']);
        $this->assertSame($detail['heldCount'], $tile['held']);
        $this->assertSame($detail['total'], $tile['total']);
        $this->assertSame($detail['paid'], $tile['paid']);
    }

    private function payment($order, int $cents, ?int $family = null, string $method = 'cash', string $at = '2037-05-05 20:30'): OrderPayment
    {
        $p = new OrderPayment();
        $p->setOrder($order);
        $p->setAmountCents($cents);
        $p->setMethod($method);
        $p->setFamily($family);
        $p->setCreatedAt($this->athens($at));
        $p->setUser($_SESSION['user'] ?? null);
        $order->addPayment($p);
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }
}
