<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\Table;
use Domain\Entities\TakeOutRequest;
use Domain\Enums\TakeOutRequestStatus;
use Domain\Repositories\OrdersRepository;
use Ramsey\Uuid\Uuid;
use Tests\Support\DatabaseTestCase;

/**
 * Task 1 of the back-office Orders screen: the range SQL behind the list and its KPIs. The crux is parity: the SQL
 * `total` and `paid` must equal what the hydrated entity says (`Order::getPrice()`, `Order::isPaid()`).
 */
final class OrdersRangeQueryTest extends DatabaseTestCase
{
    private const TZ = 'Europe/Athens';

    private OrdersRepository $repo;
    /** @var array<string, Order> */
    private array $orders = [];
    private int $menuA;
    private int $menuB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->container->get(OrdersRepository::class);

        $item = MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Grill'),
            'Gyros',
            6.5
        );
        // A second menu: only the take-away order is rung up from it.
        $other = MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Counter'),
            'Wrap',
            4.0
        );
        $this->em->flush();
        $this->menuA = $item->getMenuSection()->getMenu()->getId();
        $this->menuB = $other->getMenuSection()->getMenu()->getId();

        $table = new Table();
        $table->setName('T' . bin2hex(random_bytes(3)));
        $table->setPosition(1);
        $table->setIsActive(true);
        $this->em->persist($table);
        $waiter = StaffEntitiesTest::makeUser($this->em, 'Waiter Wendy', 'w-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->em->flush();

        // A table order, fully paid (2 x 6.5 + 1 x 3.3 with a discount -> fractional rounding exercised).
        $this->orders['paid'] = $this->seed('2031-03-10 12:00', $table, $waiter, [[6.5, 2, true, 0.0], [3.3, 1, true, 0.15]], 2, 1, $item);
        // An unpaid table order: one unpaid line, one free (price 0) unpaid line that still counts as paid.
        $this->orders['unpaid'] = $this->seed('2031-03-10 13:00', $table, $waiter, [[6.5, 1, false, 0.0], [0.0, 3, false, 0.0]], 1, 0, $item);
        // A paid take-away, with its accepted request.
        $this->orders['take'] = $this->seed('2031-03-10 14:00', null, null, [[4.0, 3, true, 0.0]], 0, 0, $other, 7);
        // A voided order (status deliberately not CANCELLED: voided is cancelled_at alone).
        $this->orders['void'] = $this->seed('2031-03-10 15:00', $table, $waiter, [[10.0, 1, false, 0.0]], 0, 0, $item);
        $this->orders['void']->cancel(new DateTimeImmutable('2031-03-10 15:30', new DateTimeZone(self::TZ)));
        // Only unpaid line is free (price 0): must still count as paid.
        $this->orders['free'] = $this->seed('2031-03-10 11:00', $table, $waiter, [[5.0, 1, true, 0.0], [0.0, 2, false, 0.0]], 0, 0, $item);
        // Weight branches (<1000, >=1000) and extras.
        $this->orders['weight'] = $this->seed('2031-03-10 10:00', $table, $waiter, [[7.3, 1, true, 0.0, 500], [9.9, 2, true, 0.0, 1500], [4.4, 3, true, 0.2, null, [0.5, 1.0]]], 0, 0, $item);
        // Every line cancelled down to quantity 0: empty.
        $this->orders['zeroqty'] = $this->seed('2031-03-10 16:30', $table, $waiter, [[6.5, 0, true, 0.0]], 0, 0, $item);
        // An empty order.
        $this->orders['empty'] = $this->seed('2031-03-10 16:00', $table, $waiter, [], 0, 0, $item);
        $this->em->flush();

        $request = new TakeOutRequest();
        $request->setCreatedAt(new DateTimeImmutable());
        $request->setToken(bin2hex(random_bytes(16)));
        $request->setCustomerName('Μαρία Παπά');
        $request->setCustomerPhone('6900000002');
        $request->setNotes('');
        $request->setStatus(TakeOutRequestStatus::Accepted);
        $request->setEtaMinutes(null);
        $request->setRespondedAt(new DateTimeImmutable());
        $request->setOrder($this->orders['take']);
        $request->setEntries([]);
        $this->em->persist($request);
        $this->em->flush();
    }

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone(self::TZ));
    }

    private function start(): DateTimeImmutable
    {
        return $this->at('2031-03-10 05:00');
    }

    private function end(): DateTimeImmutable
    {
        return $this->at('2031-03-11 05:00');
    }

    /** @param array<array{0: float, 1: int, 2: bool, 3: float, 4?: ?int, 5?: float[]}> $lines */
    private function seed(string $at, ?Table $table, $waiter, array $lines, int $adults, int $minors, $item, ?int $ticket = null): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($this->at($at));
        $order->setPaidAt($this->at($at));
        $order->setStatus('PAID');
        $order->setAdults($adults);
        $order->setMinors($minors);
        $order->setNotes('');
        $order->setTable($table);
        $order->setWaiter($waiter);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber($ticket);
        $entries = [];
        foreach ($lines as $l) {
            [$unit, $qty, $paid, $discount] = $l;
            $weight = $l[4] ?? null;
            $extraPrices = $l[5] ?? [];
            $e = new OrderEntry();
            $e->setOrder($order);
            $e->setMenuItem($item);
            $e->setMenuItemPrice($unit);
            $e->setQuantity($qty);
            $e->setWeight($weight);
            $e->setDiscount($discount);
            $e->setDiscountReason(null);
            $e->setNotes('');
            $e->setFamily(1);
            $e->setTiming(1);
            $e->setIsPaid($paid);
            $e->setOrderEntryGroup(null);
            $extras = [];
            foreach ($extraPrices as $i => $price) {
                $x = new \Domain\Entities\OrderEntryExtra();
                $x->setName('Extra ' . $i);
                $x->setPrice($price);
                $x->setOrderEntry($e);
                $extras[] = $x;
            }
            $e->setOrderEntryExtras($extras);
            $e->setOrderEntryCancellations([]);
            $entries[] = $e;
        }
        $order->setOrderEntries($entries);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        foreach ($entries as $e) {
            $this->em->persist($e);
            foreach ($e->getOrderEntryExtras() as $x) {
                $this->em->persist($x);
            }
        }
        $this->em->flush();

        return $order;
    }

    private function rows(?int $menuId = null, int $limit = 50, int $offset = 0): array
    {
        return $this->repo->summaryRows($this->start(), $this->end(), $menuId, $limit, $offset);
    }

    public function test_rows_exclude_empty_and_are_newest_first_with_parity(): void
    {
        $rows = $this->rows();
        $this->assertSame(
            [$this->orders['void']->getId(), $this->orders['take']->getId(), $this->orders['unpaid']->getId(), $this->orders['paid']->getId(), $this->orders['free']->getId(), $this->orders['weight']->getId()],
            array_column($rows, 'id')
        );

        foreach ($rows as $row) {
            $order = $this->em->find(Order::class, $row['id']);
            $this->assertEqualsWithDelta($order->getPrice(), $row['total'], 0.0001, 'total parity for ' . $row['id']);
            $this->assertSame($order->isPaid(), $row['paid'], 'paid parity for ' . $row['id']);
        }

        $byId = array_column($rows, null, 'id');
        $take = $byId[$this->orders['take']->getId()];
        $this->assertSame('takeaway', $take['kind']);
        $this->assertSame(7, $take['ticketNumber']);
        $this->assertSame('Μαρία Παπά', $take['customerName']);
        $this->assertNull($take['tableName']);
        $this->assertSame(3, $take['items']);

        $paid = $byId[$this->orders['paid']->getId()];
        $this->assertSame('table', $paid['kind']);
        $this->assertSame(3, $paid['items']);
        $this->assertSame(2, $paid['adults']);
        $this->assertSame(1, $paid['minors']);
        $this->assertSame('Waiter Wendy', $paid['waiter']);
        $this->assertNotNull($paid['tableName']);
        $this->assertFalse($paid['voided']);

        $unpaid = $byId[$this->orders['unpaid']->getId()];
        $this->assertFalse($unpaid['paid']);
        $this->assertSame(4, $unpaid['items']);

        $this->assertTrue($byId[$this->orders['void']->getId()]['voided']);

        $free = $byId[$this->orders['free']->getId()];
        $this->assertTrue($free['paid'], 'a free unpaid line never makes an order unpaid');
        $this->assertTrue($this->orders['free']->isPaid());

        $weight = $this->orders['weight'];
        $this->assertGreaterThan(0, $weight->getPrice());
        $this->assertEqualsWithDelta($weight->getPrice(), $byId[$weight->getId()]['total'], 0.0001);
        $this->assertNotContains($this->orders['zeroqty']->getId(), array_keys($byId));
    }

    public function test_menu_counts_are_window_wide(): void
    {
        $this->assertSame(
            ['all' => 6, 'menus' => [$this->menuA => 5, $this->menuB => 1]],
            $this->repo->menuCounts($this->start(), $this->end(), [$this->menuA, $this->menuB])
        );
        $this->assertSame(['all' => 6, 'menus' => []], $this->repo->menuCounts($this->start(), $this->end(), []));
    }

    public function test_an_order_with_lines_from_two_menus_is_on_both(): void
    {
        $mixed = $this->orders['paid'];
        $wrap = $this->orders['take']->getOrderEntries()[0]->getMenuItem();
        $this->em->getConnection()->executeStatement(
            'UPDATE order_entries SET menu_item_id = :item WHERE id = :id',
            ['item' => $wrap->getId(), 'id' => $mixed->getOrderEntries()[0]->getId()]
        );

        $this->assertSame(
            ['all' => 6, 'menus' => [$this->menuA => 5, $this->menuB => 2]],
            $this->repo->menuCounts($this->start(), $this->end(), [$this->menuA, $this->menuB])
        );
        $this->assertContains($mixed->getId(), array_column($this->rows($this->menuA), 'id'));
        $this->assertContains($mixed->getId(), array_column($this->rows($this->menuB), 'id'));
    }

    public function test_aggregate(): void
    {
        $agg = $this->repo->summaryAggregate($this->start(), $this->end(), null);
        $this->assertSame(6, $agg['orders']);
        $this->assertSame(1, $agg['voidedCount']);
        $this->assertSame(4, $agg['paidCount']);
        $this->assertSame(1, $agg['unpaidCount']);
        $this->assertSame(1, $agg['tradingDays']);
        $this->assertEqualsWithDelta($this->orders['paid']->getPrice() + $this->orders['take']->getPrice() + $this->orders['free']->getPrice() + $this->orders['weight']->getPrice(), $agg['sales'], 0.0001);
        $this->assertEqualsWithDelta($this->orders['unpaid']->getPrice(), $agg['notPaid'], 0.0001);

        $tables = $this->repo->summaryAggregate($this->start(), $this->end(), $this->menuA);
        $this->assertSame(5, $tables['orders']);
        $this->assertSame(3, $tables['paidCount']);
        $this->assertEqualsWithDelta($this->orders['paid']->getPrice() + $this->orders['free']->getPrice() + $this->orders['weight']->getPrice(), $tables['sales'], 0.0001);

        $take = $this->repo->summaryAggregate($this->start(), $this->end(), $this->menuB);
        $this->assertSame(1, $take['orders']);
        $this->assertSame(1, $take['paidCount']);
        $this->assertEqualsWithDelta($this->orders['take']->getPrice(), $take['sales'], 0.0001);
    }

    public function test_menu_filter_on_rows(): void
    {
        $rows = $this->rows($this->menuB);
        $this->assertSame([$this->orders['take']->getId()], array_column($rows, 'id'));
        $this->assertCount(5, $this->rows($this->menuA));
    }

    public function test_trading_days_split_at_five_am(): void
    {
        $item = $this->em->find(OrderEntry::class, $this->orders['paid']->getOrderEntries()[0]->getId())->getMenuItem();
        // 03:00 on the 11th still belongs to the 10th; 06:00 on the 11th is a new trading day.
        $this->seed('2031-03-11 03:00', null, null, [[1.0, 1, true, 0.0]], 0, 0, $item);
        $this->seed('2031-03-11 06:00', null, null, [[1.0, 1, true, 0.0]], 0, 0, $item);
        $agg = $this->repo->summaryAggregate($this->start(), $this->at('2031-03-12 05:00'), null);
        $this->assertSame(2, $agg['tradingDays']);
    }

    public function test_pagination(): void
    {
        $first = $this->rows(null, 1, 0);
        $second = $this->rows(null, 1, 1);
        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
        $this->assertSame($this->orders['void']->getId(), $first[0]['id']);
        $this->assertSame($this->orders['take']->getId(), $second[0]['id']);
    }
}
