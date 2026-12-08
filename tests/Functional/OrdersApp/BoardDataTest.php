<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\BoardData;
use Domain\Entities\Order;
use Domain\Entities\OrderPayment;
use Tests\Support\DatabaseTestCase;

/** The board: one tile per OPEN table order, free tables, summary counts, printers, nav. */
final class BoardDataTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private function payload(): array
    {
        $this->em->clear();

        return $this->container->get(BoardData::class)->payload($this->athens('2037-05-05 20:00'));
    }

    /** @return array<int, array> the board's tiles keyed by order id */
    private function tiles(array $payload): array
    {
        $byId = [];
        foreach ($payload['orders'] as $tile) {
            $byId[$tile['id']] = $tile;
        }

        return $byId;
    }

    private function pay(Order $order, int $cents): void
    {
        $p = new OrderPayment();
        $p->setOrder($order);
        $p->setAmountCents($cents);
        $p->setMethod('cash');
        $p->setCreatedAt($this->athens('2037-05-05 21:00'));
        $order->addPayment($p);
        $this->em->persist($p);
        $this->em->flush();
    }

    public function test_the_payload_has_the_documented_top_level_shape(): void
    {
        $this->waiter('Wendy Waiter');
        $payload = $this->payload();

        $this->assertSame(['serverNow', 'user', 'nav', 'summary', 'orders', 'freeTables', 'printers'], array_keys($payload));
        $this->assertSame('2037-05-05T20:00:00+03:00', $payload['serverNow']);
        $this->assertSame(['name' => 'Wendy Waiter'], $payload['user']);
        $this->assertSame(['open', 'attention', 'free'], array_keys($payload['summary']));
    }

    public function test_it_lists_open_table_orders_only(): void
    {
        $this->waiter();
        $item = $this->item();
        $open = $this->openOrder($this->table(), [[$item, 1, []]]);
        $closed = $this->openOrder($this->table(), [[$item, 1, []]]);
        $closed->setStatus('PAID');
        $cancelled = $this->openOrder($this->table(), [[$item, 1, []]]);
        $cancelled->cancel($this->athens('2037-05-05 20:30'));
        $takeAway = $this->openOrder($this->table(), [[$item, 1, []]]);
        $takeAway->setTable(null);
        $this->em->flush();
        $ids = [$open->getId(), $closed->getId(), $cancelled->getId(), $takeAway->getId()];

        $tiles = $this->tiles($this->payload());

        $this->assertArrayHasKey($ids[0], $tiles);
        foreach (array_slice($ids, 1) as $id) {
            $this->assertArrayNotHasKey($id, $tiles);
        }
    }

    public function test_a_tile_carries_its_figures_in_cents(): void
    {
        $this->waiter();
        $table = $this->table();
        $item = $this->item(null, 'Gyros', 6.5);
        $order = $this->openOrder($table, [[$item, 3, ['extras' => [['Cheese', 0.5]], 'discount' => 1.0]]], '2037-05-05 19:15');
        $this->pay($order, 500);

        $tile = $this->tiles($this->payload())[$order->getId()];

        $this->assertSame(['id', 'table', 'state', 'held', 'partPaid', 'paidUp', 'adults', 'children', 'seatedAt', 'total', 'paid'], array_keys($tile));
        $this->assertSame(['id' => $table->getId(), 'name' => $table->getName()], $tile['table']);
        $this->assertSame(2000, $tile['total'], '3 x (6.50 + 0.50) - 1.00');
        $this->assertSame(500, $tile['paid']);
        $this->assertSame(2, $tile['adults']);
        $this->assertSame(1, $tile['children']);
        $this->assertSame('2037-05-05T19:15:00+03:00', $tile['seatedAt']);
    }

    public function test_orders_sort_by_table_position_then_id(): void
    {
        $this->waiter();
        $item = $this->item();
        $late = $this->table('B', true, 9002);
        $early = $this->table('A', true, 9001);
        $first = $this->openOrder($late, [[$item, 1, []]]);
        $second = $this->openOrder($early, [[$item, 1, []]]);
        $third = $this->openOrder($early, [[$item, 1, []]]);   // two open orders on one table are two tiles

        $mine = array_values(array_filter(
            array_column($this->payload()['orders'], 'id'),
            static fn(int $id): bool => in_array($id, [$first->getId(), $second->getId(), $third->getId()], true),
        ));

        $this->assertSame([$second->getId(), $third->getId(), $first->getId()], $mine);
    }

    public function test_each_state_and_overlay(): void
    {
        $this->waiter();
        $item = $this->item(null, 'Gyros', 10.0);

        $seated = $this->openOrder($this->table());
        $ordered = $this->openOrder($this->table(), [[$item, 1, []]]);
        $zeroLine = $this->openOrder($this->table(), [[$item, 0, []]]);
        $attention = $this->openOrder($this->table(), [[$item, 1, []]]);
        $attention->setBillPrintedAt($this->athens('2037-05-05 20:30'));
        $paidAfterBill = $this->openOrder($this->table(), [[$item, 1, []]]);
        $paidAfterBill->setBillPrintedAt($this->athens('2037-05-05 20:30'));
        $held = $this->openOrder($this->table(), [[$item, 2, ['held' => true]], [$item, 1, []], [$item, 0, ['held' => true]]]);
        $part = $this->openOrder($this->table(), [[$item, 2, []]]);
        $this->em->flush();
        $this->pay($paidAfterBill, 1000);
        $this->pay($part, 500);

        $tiles = $this->tiles($this->payload());

        $this->assertSame('seated', $tiles[$seated->getId()]['state']);
        $this->assertFalse($tiles[$seated->getId()]['paidUp'], 'nothing on it is not "paid"');
        $this->assertSame('ordered', $tiles[$ordered->getId()]['state']);
        $this->assertSame('seated', $tiles[$zeroLine->getId()]['state'], 'a line cancelled to 0 is not a live line');
        $this->assertSame('attention', $tiles[$attention->getId()]['state']);
        $this->assertSame('ordered', $tiles[$paidAfterBill->getId()]['state'], 'bill printed but nothing due is not attention');
        $this->assertTrue($tiles[$paidAfterBill->getId()]['paidUp']);
        $this->assertSame(2, $tiles[$held->getId()]['held'], 'held quantity of live held lines only');
        $this->assertTrue($tiles[$part->getId()]['partPaid']);
        $this->assertFalse($tiles[$part->getId()]['paidUp']);
        $this->assertSame(0, $tiles[$ordered->getId()]['held']);
    }

    public function test_free_tables_are_active_tables_without_an_open_order(): void
    {
        $this->waiter();
        $item = $this->item();
        $free = $this->table('F');
        $busy = $this->table('B');
        $parked = $this->table('P', false);
        $closedOnly = $this->table('C');
        $this->openOrder($busy, [[$item, 1, []]]);
        $closed = $this->openOrder($closedOnly, [[$item, 1, []]]);
        $closed->setStatus('PAID');
        $this->em->flush();

        $names = array_column($this->payload()['freeTables'], 'name');

        $this->assertContains($free->getName(), $names);
        $this->assertContains($closedOnly->getName(), $names, 'a closed order does not occupy');
        $this->assertNotContains($busy->getName(), $names);
        $this->assertNotContains($parked->getName(), $names);
    }

    public function test_summary_counts_what_is_listed(): void
    {
        $this->waiter();
        $item = $this->item();
        $this->openOrder($this->table(), [[$item, 1, []]])->setBillPrintedAt($this->athens('2037-05-05 20:30'));
        $this->openOrder($this->table(), [[$item, 1, []]]);
        $this->em->flush();

        $payload = $this->payload();

        $this->assertSame(count($payload['orders']), $payload['summary']['open']);
        $this->assertSame(count($payload['freeTables']), $payload['summary']['free']);
        $this->assertSame(
            count(array_filter($payload['orders'], static fn(array $o): bool => $o['state'] === 'attention')),
            $payload['summary']['attention'],
        );
        $this->assertGreaterThanOrEqual(1, $payload['summary']['attention']);
    }

    public function test_printers_are_the_active_ones_every_kind_in_name_order(): void
    {
        $this->waiter();
        $kitchen = $this->printer(true, false);
        $till = $this->printer(true, true);
        $parked = $this->printer(false, false);

        $printers = $this->payload()['printers'];
        $byId = [];
        foreach ($printers as $p) {
            $byId[$p['id']] = $p;
        }

        $this->assertSame(['id', 'name', 'isReceiptPrinter'], array_keys($printers[0]));
        $this->assertFalse($byId[$kitchen->getId()]['isReceiptPrinter']);
        $this->assertTrue($byId[$till->getId()]['isReceiptPrinter']);
        $this->assertArrayNotHasKey($parked->getId(), $byId);
        $names = array_column($printers, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $names, 'name order');
    }

    public function test_nav_is_filtered_by_permission(): void
    {
        $this->waiter('Webby', ['webmaster']);
        $this->assertSame(['takeaway', 'home', 'reservations'], array_column($this->payload()['nav'], 'key'));
        $this->assertSame(['/take-out/', '/users-app/', '/reservations-app/'], array_column($this->payload()['nav'], 'href'));

        // An employee-and-waiter holds no grant for take-out (terminal only on this install): that link is hidden,
        // while the employee home and reservations (employee rows) stay.
        $this->waiter('Plain', ['employee', 'waiter']);
        $keys = array_column($this->payload()['nav'], 'key');
        $this->assertNotContains('takeaway', $keys);
        $this->assertContains('home', $keys);
        $this->assertContains('reservations', $keys);

        // No session user: no links and an empty name, never an error.
        unset($_SESSION['user']);
        $payload = $this->payload();
        $this->assertSame([], $payload['nav']);
        $this->assertSame('', $payload['user']['name']);
    }
}
