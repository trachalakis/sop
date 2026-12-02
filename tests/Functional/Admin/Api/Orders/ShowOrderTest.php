<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Orders;

use Application\Actions\Admin\Api\Orders\ShowOrder;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\Table;
use Ramsey\Uuid\Uuid;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Functional\MenuEntitiesTest;
use Tests\Functional\StaffEntitiesTest;
use Tests\Support\DatabaseTestCase;

final class ShowOrderTest extends DatabaseTestCase
{
    private ShowOrder $show;
    private $item;
    private $table;
    private $waiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->show = $this->container->get(ShowOrder::class);
        $this->item = MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Grill'),
            'Gyros',
            6.5
        );
        $this->table = new Table();
        $this->table->setName('T' . bin2hex(random_bytes(3)));
        $this->table->setPosition(1);
        $this->table->setIsActive(true);
        $this->em->persist($this->table);
        $this->waiter = StaffEntitiesTest::makeUser($this->em, 'Waiter Wendy', 'w-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->em->flush();
    }

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('Europe/Athens'));
    }

    /** @param int[] $quantities one entry per quantity */
    private function seed(bool $table, bool $paid, ?string $paidAt, array $quantities = [2, 0]): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($this->at('2040-06-15 13:00'));
        $order->setPaidAt($paidAt === null ? null : $this->at($paidAt));
        $order->setStatus($paid ? 'PAID' : 'OPEN');
        $order->setAdults($table ? 3 : 0);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable($table ? $this->table : null);
        $order->setWaiter($table ? $this->waiter : null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber($table ? null : 7);
        $entries = [];
        foreach ($quantities as $q) {
            $e = new OrderEntry();
            $e->setOrder($order);
            $e->setMenuItem($this->item);
            $e->setMenuItemPrice(6.5);
            $e->setQuantity($q);
            $e->setWeight(null);
            $e->setDiscount(0.0);
            $e->setDiscountReason(null);
            $e->setNotes('no onion');
            $e->setFamily(1);
            $e->setTiming(1);
            $e->setIsPaid($paid);
            $e->setOrderEntryGroup(null);
            $e->setOrderEntryExtras([]);
            $e->setOrderEntryCancellations([]);
            $this->em->persist($e);
            $entries[] = $e;
        }
        $order->setOrderEntries($entries);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    public function test_paid_table_order(): void
    {
        $o = $this->seed(true, true, '2040-06-15 13:45');
        $p = $this->show->payload($o->getId(), $this->at('2040-06-15 14:00'));

        $this->assertSame('#' . $o->getId(), $p['no']);
        $this->assertSame('paid', $p['status']);
        $this->assertCount(1, $p['lines']); // the quantity-0 entry is excluded
        $this->assertSame(2, $p['lines'][0]['qty']);
        $this->assertStringStartsWith('Gyros', $p['lines'][0]['name']);
        $this->assertSame('no onion', $p['lines'][0]['note']);
        $this->assertSame(round($o->getOrderEntries()[0]->getPrice(), 2), $p['lines'][0]['money']);
        $this->assertSame(round($o->getPrice(), 2), $p['total']);
        $this->assertSame('13:45 · 45 min', $p['closed']);
        $this->assertSame('Άτομα', $p['sizeLabel']);
        $this->assertSame('3 άτομα', $p['sizeValue']);
        $this->assertSame('Waiter Wendy', $p['waiter']);
        $this->assertCount(2, $p['history']);
        $this->assertSame('Άνοιξε από Waiter Wendy', $p['history'][0]['text']);
        $this->assertSame(['Πληρώθηκε', 'ok'], [$p['history'][1]['text'], $p['history'][1]['tone']]);
        $this->assertStringContainsString('«' . $this->table->getName() . '»', $p['where']);
    }

    public function test_unpaid_take_away_uses_injected_now(): void
    {
        $o = $this->seed(false, false, null, [3, 0, 2]);
        $p = $this->show->payload($o->getId(), $this->at('2040-06-15 14:10'));

        $this->assertSame('unpaid', $p['status']);
        $this->assertSame('ακόμη ανοιχτή · 70′', $p['closed']);
        $this->assertSame(['Είδη', '5 είδη'], [$p['sizeLabel'], $p['sizeValue']]);
        $this->assertSame('Παραλαβή #7', $p['where']);
        $this->assertSame('σε αναμονή παραλαβής', $p['history'][1]['text']);
        $this->assertCount(2, $p['history']);
    }

    public function test_voided_order(): void
    {
        $o = $this->seed(true, false, null);
        $o->cancel($this->at('2040-06-15 13:20'));
        $this->em->flush();
        $p = $this->show->payload($o->getId(), $this->at('2040-06-15 14:00'));

        $this->assertSame('voided', $p['status']);
        $this->assertSame('Ακυρώθηκε 13:20', $p['closed']);
        $this->assertSame(['Ακυρώθηκε', 'warn'], [$p['history'][1]['text'], $p['history'][1]['tone']]);
        $this->assertCount(2, $p['history']);
    }

    public function test_paid_with_null_paid_at_does_not_crash(): void
    {
        $o = $this->seed(true, true, null);
        $p = $this->show->payload($o->getId(), $this->at('2040-06-15 14:00'));

        $this->assertSame('paid', $p['status']);
        $this->assertSame('Πληρώθηκε', $p['closed']);
        $this->assertNull($p['history'][1]['at']);
    }

    public function test_unknown_id_is_404(): void
    {
        $this->assertNull($this->show->payload(2147483000, null));
        $res = ($this->show)(
            (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/orders/2147483000'),
            (new ResponseFactory())->createResponse(),
            ['id' => '2147483000']
        );
        $this->assertSame(404, $res->getStatusCode());
    }
}
