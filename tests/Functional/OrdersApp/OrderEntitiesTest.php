<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Services\Orders\OrderMoney;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryCancellation;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\OrderPayment;
use Domain\Repositories\OrderPaymentsRepository;
use Ramsey\Uuid\Uuid;
use Tests\Functional\MenuEntitiesTest;
use Tests\Functional\StaffEntitiesTest;
use Tests\Support\DatabaseTestCase;

final class OrderEntitiesTest extends DatabaseTestCase
{
    private $item = null;

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('Europe/Athens'));
    }

    private function order(): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($this->at('2040-06-15 13:00'));
        $order->setPaidAt(null);
        $order->setStatus('OPEN');
        $order->setAdults(2);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable(null);
        $order->setWaiter(null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setOrderEntries([]);
        $order->setOrderEntryGroups([]);

        return $order;
    }

    private function entry(Order $order, float $price, int $quantity, int $family, ?OrderEntryGroup $group = null): OrderEntry
    {
        $item = $this->item ??= MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Grill'),
            'Gyros',
            6.5
        );
        $e = new OrderEntry();
        $e->setOrder($order);
        $e->setMenuItem($item);
        $e->setMenuItemPrice($price);
        $e->setQuantity($quantity);
        $e->setWeight(null);
        $e->setDiscount(0.0);
        $e->setDiscountReason(null);
        $e->setNotes('');
        $e->setFamily($family);
        $e->setTiming(1);
        $e->setIsPaid(false);
        $e->setOrderEntryGroup($group);
        $e->setOrderEntryExtras([]);
        $e->setOrderEntryCancellations([]);
        $this->em->persist($e);

        return $e;
    }

    private function payment(Order $order, int $cents, ?int $family = null): OrderPayment
    {
        $p = new OrderPayment();
        $p->setOrder($order);
        $p->setAmountCents($cents);
        $p->setMethod('cash');
        $p->setFamily($family);
        $p->setCreatedAt($this->at('2040-06-15 14:00'));
        $order->addPayment($p);
        $this->em->persist($p);

        return $p;
    }

    public function test_new_columns_default_safely_on_a_fresh_order(): void
    {
        $order = $this->order();
        $this->assertCount(0, $order->getPayments());
        $this->assertNull($order->getBillPrintedAt());
        $this->assertSame(0, OrderMoney::of($order)['total']);
    }

    public function test_every_new_column_round_trips(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Wendy', 'w-' . bin2hex(random_bytes(4)) . '@example.test');
        $order = $this->order();
        $order->setBillPrintedAt($this->at('2040-06-15 15:00'));
        $group = new OrderEntryGroup();
        $group->setCreatedAt($this->at('2040-06-15 13:05'));
        $group->setNotes('');
        $group->setOrder($order);
        $group->setOrderEntries([]);
        $group->setUser($user);
        $key = bin2hex(random_bytes(16));
        $group->setClientKey($key);
        $order->setOrderEntryGroups([$group]);
        $entry = $this->entry($order, 6.5, 2, 1, $group);
        $entry->setHeld(true);
        $order->setOrderEntries([$entry]);
        $cancel = new OrderEntryCancellation();
        $cancel->setCancellationReason('x');
        $cancel->setCreatedAt($this->at('2040-06-15 13:30'));
        $cancel->setOrderEntry($entry);
        $cancel->setUser($user);
        $entry->setOrderEntryCancellations([$cancel]);
        $this->em->persist($cancel);
        $p = $this->payment($order, 1234, 2);
        $p->setShareIndex(1);
        $p->setShareCount(3);
        $p->setShareBaseCents(3705);
        $p->setTenderedCents(2000);
        $p->setUser($user);
        $this->em->persist($order);
        $this->em->flush();
        $ids = [$order->getId(), $entry->getId(), $group->getId(), $cancel->getId(), $p->getId(), $user->getId()];
        $this->em->clear();

        $order = $this->em->find(Order::class, $ids[0]);
        $this->assertSame($this->at('2040-06-15 15:00')->getTimestamp(), $order->getBillPrintedAt()->getTimestamp());
        $this->assertTrue($this->em->find(OrderEntry::class, $ids[1])->isHeld());
        $group = $this->em->find(OrderEntryGroup::class, $ids[2]);
        $this->assertSame($ids[5], $group->getUser()->getId());
        $this->assertSame($key, $group->getClientKey());
        $this->assertSame($ids[5], $this->em->find(OrderEntryCancellation::class, $ids[3])->getUser()->getId());
        $this->assertCount(1, $order->getPayments());
        $p = $order->getPayments()->first();
        $this->assertSame($ids[4], $p->getId());
        $this->assertSame(1234, $p->getAmountCents());
        $this->assertSame('cash', $p->getMethod());
        $this->assertSame(2, $p->getFamily());
        $this->assertSame(1, $p->getShareIndex());
        $this->assertSame(3, $p->getShareCount());
        $this->assertSame(3705, $p->getShareBaseCents());
        $this->assertSame(2000, $p->getTenderedCents());
        $this->assertSame($ids[5], $p->getUser()->getId());
        $this->assertFalse($p->isVoided());
        $this->assertSame(
            $p,
            $this->em->getRepository(OrderPayment::class)->find($ids[4])
        );
        $this->assertInstanceOf(OrderPaymentsRepository::class, $this->container->get(OrderPaymentsRepository::class));
    }

    public function test_cents_conversion_has_no_float_drift(): void
    {
        $this->assertSame('0.29', OrderPayment::fromCents(29));
        $this->assertSame(1005, OrderPayment::toCents('10.05'));
        $this->assertSame(29, OrderPayment::toCents('0.29'));
    }

    public function test_voiding_a_payment_removes_it_from_the_money(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Wendy', 'w-' . bin2hex(random_bytes(4)) . '@example.test');
        $order = $this->order();
        $order->setOrderEntries([$this->entry($order, 6.5, 2, 1)]);
        $first = $this->payment($order, 500);
        $this->payment($order, 300);
        $this->em->persist($order);
        $this->em->flush();

        $this->assertSame(800, OrderMoney::of($order)['paid']);
        $this->assertSame(500, OrderMoney::of($order)['due']);

        $first->void($this->at('2040-06-15 14:10'), $user);
        $this->em->flush();
        $this->em->clear();

        $order = $this->em->find(Order::class, $order->getId());
        $figures = OrderMoney::of($order);
        $this->assertSame(300, $figures['paid']);
        $this->assertSame(1000, $figures['due']);
        $this->assertSame(1300, $figures['total']);
        $this->assertTrue($order->getPayments()->first()->isVoided());
    }
}
