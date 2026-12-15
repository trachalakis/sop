<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Orders;

use Application\Actions\Admin\Api\Orders\ListData;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\Table;
use Ramsey\Uuid\Uuid;
use Tests\Functional\MenuEntitiesTest;
use Tests\Functional\StaffEntitiesTest;
use Tests\Support\DatabaseTestCase;

/** The Orders read builder. Orders are seeded on trading days around an injected `now`. */
final class ListDataTest extends DatabaseTestCase
{
    private const TZ = 'Europe/Athens';

    private ListData $data;
    private $item;
    private $table;
    private $waiter;
    private int $menuId;
    private $otherItem;
    private int $otherMenuId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->data = $this->container->get(ListData::class);
        $this->item = MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Grill'),
            'Gyros',
            6.5
        );
        // A second active menu, and an inactive one: only active menus become tabs.
        $this->otherItem = MenuEntitiesTest::makeItem(
            $this->em,
            MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), 'Counter'),
            'Wrap',
            4.0
        );
        $this->table = new Table();
        $this->table->setName('T' . bin2hex(random_bytes(3)));
        $this->table->setPosition(1);
        $this->table->setIsActive(true);
        $this->em->persist($this->table);
        $this->waiter = StaffEntitiesTest::makeUser($this->em, 'Waiter Wendy', 'w-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->em->flush();
        $this->menuId = $this->item->getMenuSection()->getMenu()->getId();
        $this->otherMenuId = $this->otherItem->getMenuSection()->getMenu()->getId();
    }

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone(self::TZ));
    }

    /** Far-future so no live row interferes: 2040-06-15 is "today" in these tests. */
    private function now(string $time = '14:00'): DateTimeImmutable
    {
        return $this->at('2040-06-15 ' . $time);
    }

    /** The trading day of the earliest order in the database, as the builder computes its floor. */
    private function earliestOrderDay(): string
    {
        $min = $this->em->getConnection()->fetchOne('SELECT min(created_at) FROM orders');

        return \Application\Services\ReportPeriod::tradingDayOf((new DateTimeImmutable((string) $min))->setTimezone(new DateTimeZone(self::TZ)))->format('Y-m-d');
    }

    private function seed(string $at, bool $table, float $unit, int $qty, bool $paid, int $adults = 0, ?int $ticket = null, $item = null): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($this->at($at));
        $order->setPaidAt($this->at($at));
        $order->setStatus('PAID');
        $order->setAdults($adults);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable($table ? $this->table : null);
        $order->setWaiter($table ? $this->waiter : null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber($ticket);
        $e = new OrderEntry();
        $e->setOrder($order);
        $e->setMenuItem($item ?? $this->item);
        $e->setMenuItemPrice($unit);
        $e->setQuantity($qty);
        $e->setWeight(null);
        $e->setDiscount(0.0);
        $e->setDiscountReason(null);
        $e->setNotes('');
        $e->setFamily(1);
        $e->setTiming(1);
        $e->setIsPaid($paid);
        $e->setOrderEntryGroup(null);
        $e->setOrderEntryExtras([]);
        $e->setOrderEntryCancellations([]);
        $order->setOrderEntries([$e]);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        $this->em->persist($e);

        return $order;
    }

    public function test_a_day_is_one_trading_day_and_today_by_default(): void
    {
        $now = $this->now();
        $d = $this->data->payload(null, null, 0, $now);
        $this->assertSame(['2040-06-15', '2040-06-15', $this->earliestOrderDay()], [$d['date'], $d['today'], $d['minDate']]);
        $this->assertSame(
            ['serverNow', 'date', 'today', 'minDate', 'menu', 'menus', 'kpis', 'rows', 'total', 'limit', 'offset'],
            array_keys($d)
        );

        $p = $this->data->payload('2040-06-10', null, 0, $now);
        $this->assertSame(['2040-06-10', '2040-06-15'], [$p['date'], $p['today']]);
    }

    public function test_only_the_orders_of_the_day_are_listed(): void
    {
        $this->seed('2040-06-13 12:00', true, 10.0, 1, true);
        $this->seed('2040-06-14 12:00', true, 30.0, 1, true);
        $late = $this->seed('2040-06-15 01:30', true, 7.0, 1, true); // after midnight: still the 14th's trading day
        $gap = $this->seed('2040-06-15 03:30', true, 3.0, 1, true);  // 02:00-05:00 is nobody's day in Reports; here it is the 14th's
        $this->seed('2040-06-15 12:00', true, 99.0, 1, true);
        $this->em->flush();

        $d = $this->data->payload('2040-06-14', null, 0, $this->now());
        $this->assertSame(3, $d['kpis']['orders']);
        $this->assertSame(40.0, $d['kpis']['sales']);
        $this->assertCount(3, $d['rows']);
        $this->assertContains($late->getId(), array_column($d['rows'], 'id'));
        $this->assertContains($gap->getId(), array_column($d['rows'], 'id'));
        $this->assertSame(['2040-06-14'], array_values(array_unique(array_column($d['rows'], 'tradingDay'))));
    }

    public function test_today_is_the_trading_day_at_0230(): void
    {
        $d = $this->data->payload(null, null, 0, $this->now('02:30'));

        $this->assertSame('2040-06-14', $d['date']);
        $this->assertSame('2040-06-14', $d['today']);
    }

    public function test_garbled_future_and_too_early_dates(): void
    {
        $now = $this->now();
        foreach (['garbage', '2040-13-40', "2040-06-10\0", '', null] as $bad) {
            $this->assertSame('2040-06-15', $this->data->payload($bad, null, 0, $now)['date']);
        }
        // No order exists after today or before the earliest one: the day is clamped onto the nearest end.
        $this->assertSame('2040-06-15', $this->data->payload('2099-01-01', null, 0, $now)['date']);
        $this->assertSame($this->earliestOrderDay(), $this->data->payload('2000-01-01', null, 0, $now)['date']);
    }

    public function test_min_date_follows_the_earliest_order_in_the_database(): void
    {
        // 03:00 belongs to the previous trading day, so the floor is the 9th, not the 10th.
        $this->seed('2019-03-10 03:00', true, 8.0, 1, true, 2);
        $this->em->flush();

        $p = $this->data->payload('2000-01-01', null, 0, $this->now());
        $this->assertSame(['2019-03-09', '2019-03-09'], [$p['minDate'], $p['date']]);
        // Nothing before 2024 is special: the old order is listed and counted like any other.
        $this->assertSame(1, $p['kpis']['orders']);
        $this->assertEqualsWithDelta(8.0, $p['kpis']['sales'], 1e-9);
    }

    public function test_min_date_is_today_when_there_is_no_order(): void
    {
        $orders = $this->createStub(\Domain\Repositories\OrdersRepository::class);
        $orders->method('earliestCreatedAt')->willReturn(null);
        $orders->method('summaryAggregate')->willReturn(['orders' => 0, 'paidCount' => 0, 'unpaidCount' => 0, 'voidedCount' => 0, 'sales' => 0.0, 'notPaid' => 0.0, 'tradingDays' => 0]);
        $orders->method('menuCounts')->willReturn(['all' => 0, 'menus' => []]);
        $orders->method('summaryRows')->willReturn([]);

        $p = (new ListData($orders, $this->container->get(\Domain\Repositories\MenusRepository::class)))->payload('2040-01-01', null, 0, $this->now());

        $this->assertSame(['2040-06-15', '2040-06-15'], [$p['minDate'], $p['date']]);
    }

    public function test_kpis_kinds_and_rows(): void
    {
        $this->seed('2040-06-15 12:00', true, 10.0, 2, true, 3);          // paid table 20
        $this->seed('2040-06-15 12:30', true, 5.0, 1, false, 2);          // unpaid table 5
        $this->seed('2040-06-15 13:00', false, 6.0, 1, true, 0, 7, $this->otherItem); // paid take-away 6, rung up from the other menu
        $void = $this->seed('2040-06-15 13:30', true, 50.0, 1, true, 1);  // voided
        $void->cancel($this->at('2040-06-15 13:40'));
        $this->em->flush();

        $d = $this->data->payload(null, null, 0, $this->now());
        $this->assertSame(4, $d['kpis']['orders']);
        $this->assertSame(26.0, $d['kpis']['sales']);
        $this->assertSame(13.0, $d['kpis']['averageOrder']);
        $this->assertSame(5.0, $d['kpis']['notPaid']);
        $this->assertSame([2, 1, 1], [$d['kpis']['paidCount'], $d['kpis']['unpaidCount'], $d['kpis']['voidedCount']]);
        $this->assertArrayNotHasKey('salesPerDay', $d['kpis']);
        $this->assertArrayNotHasKey('tradingDays', $d['kpis']);
        $this->assertNull($d['menu']);
        $tabs = array_column($d['menus'], null, 'id');
        $this->assertSame(['id' => null, 'name' => null, 'count' => 4], $d['menus'][0], 'the first tab is "all"');
        $this->assertSame(3, $tabs[$this->menuId]['count']);
        $this->assertSame(1, $tabs[$this->otherMenuId]['count']);
        $this->assertStringStartsWith('Test menu ', $tabs[$this->menuId]['name']);
        // Only ACTIVE menus are tabs, in name order.
        $active = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM menus WHERE is_active ORDER BY name, id');
        $this->assertSame($active, array_slice(array_column($d['menus'], 'id'), 1));
        $this->assertSame(4, $d['total']);
        $this->assertCount(4, $d['rows']);

        $byStatus = array_column($d['rows'], null, 'status');
        $this->assertSame('voided', $d['rows'][0]['status']); // newest first
        $take = array_values(array_filter($d['rows'], fn($r) => $r['kind'] === 'takeaway'))[0];
        $this->assertSame('Παραλαβή #7', $take['where']);
        $this->assertSame('#' . $take['id'], $take['no']);
        $this->assertSame('2040-06-15', $take['tradingDay']);
        $this->assertMatchesRegularExpression('/^«T[0-9a-f]+» · 2 άτομα$/', $byStatus['unpaid']['where']);
        $this->assertSame('paid', $byStatus['paid']['status'] ?? 'paid');

        $t = $this->data->payload(null, (string) $this->otherMenuId, 0, $this->now());
        $this->assertSame($this->otherMenuId, $t['menu']);
        $this->assertSame(1, $t['kpis']['orders']);
        $this->assertSame(6.0, $t['kpis']['sales']);
        $this->assertCount(1, $t['rows']);
        $this->assertSame('takeaway', $t['rows'][0]['kind']);
        $this->assertSame(array_column($d['menus'], 'count'), array_column($t['menus'], 'count'), 'tab counts ignore the filter');
        $this->assertSame(1, $t['total']);

        // A menu that is not active (or not a menu at all) is the "all" tab.
        $this->em->getConnection()->executeStatement('UPDATE menus SET is_active = false WHERE id = :id', ['id' => $this->otherMenuId]);
        $this->em->clear();
        foreach ([(string) $this->otherMenuId, '0', 'table', '-1', '99999999999999999999'] as $bad) {
            $x = $this->data->payload(null, $bad, 0, $this->now());
            $this->assertNull($x['menu'], $bad);
            $this->assertSame(4, $x['kpis']['orders'], $bad);
            $this->assertNotContains($this->otherMenuId, array_column($x['menus'], 'id'));
        }
    }

    public function test_average_is_null_without_paid_orders(): void
    {
        $this->seed('2040-06-14 12:00', true, 10.0, 1, false);
        $this->em->flush();
        $this->assertNull($this->data->payload('2040-06-14', null, 0, $this->now())['kpis']['averageOrder']);
    }

    public function test_offset_returns_the_next_page(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->seed('2040-06-15 1' . $i . ':00', true, 1.0, 1, true);
        }
        $this->em->flush();

        $all = $this->data->payload(null, null, 0, $this->now());
        $rest = $this->data->payload(null, null, 2, $this->now());
        $this->assertSame(2, $rest['offset']);
        $this->assertSame(3, $rest['total']);
        $this->assertSame([$all['rows'][2]['id']], array_column($rest['rows'], 'id'));
        $this->assertSame(0, $this->data->payload(null, null, -5, $this->now())['offset']);
    }

    public function test_query_parser_survives_non_strings(): void
    {
        $d = $this->data->payloadFromQuery(['date' => ['x'], 'menu' => [1], 'offset' => 'abc'], $this->now());
        $this->assertSame('2040-06-15', $d['date']);
        $this->assertSame(0, $d['offset']);
    }

    // --- DELETE /admin/api/orders/{id} ---

    private function delete(int $id, array $query = []): \Psr\Http\Message\ResponseInterface
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('DELETE', '/admin/api/orders/' . $id)->withQueryParams($query);

        return $this->container->get(\Application\Actions\Admin\Api\Orders\DeleteOrder::class)($request, new \Slim\Psr7\Response(), ['id' => (string) $id]);
    }

    private function rowsIn(string $table, string $where, int $id): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT count(*) FROM {$table} WHERE {$where} = :id", ['id' => $id]);
    }

    public function test_delete_removes_the_order_and_everything_under_it(): void
    {
        $order = $this->seed('2040-06-14 12:00', true, 10.0, 2, true, 3);
        $keep = $this->seed('2040-06-14 13:00', false, 6.0, 1, true, 0, 7);
        $this->em->flush();
        $id = $order->getId();
        $line = $order->getOrderEntries()[0]->getId();
        $db = $this->em->getConnection();
        $db->executeStatement("INSERT INTO order_entry_groups (created_at, notes, order_id) VALUES (now(), '', :id)", ['id' => $id]);
        $db->executeStatement("INSERT INTO order_entry_extras (name, price, order_entry_id) VALUES ('Sauce', 0.5, :l)", ['l' => $line]);
        $db->executeStatement("INSERT INTO order_entry_cancellations (created_at, cancellation_reason, order_entry_id) VALUES (now(), 'x', :l)", ['l' => $line]);
        $db->executeStatement("INSERT INTO order_payments (order_id, amount, method, created_at) VALUES (:id, 20, 'cash', now())", ['id' => $id]);

        $response = $this->delete($id, ['date' => '2040-06-14', 'menu' => (string) $this->otherMenuId]);

        $this->assertSame(200, $response->getStatusCode());
        foreach ([['orders', 'id', $id], ['order_entries', 'order_id', $id], ['order_entry_groups', 'order_id', $id], ['order_payments', 'order_id', $id],
            ['order_entry_extras', 'order_entry_id', $line], ['order_entry_cancellations', 'order_entry_id', $line]] as [$table, $col, $key]) {
            $this->assertSame(0, $this->rowsIn($table, $col, $key), $table);
        }
        // The other order of the day is untouched.
        $this->assertSame(1, $this->rowsIn('orders', 'id', $keep->getId()));
        $this->assertSame(1, $this->rowsIn('order_entries', 'order_id', $keep->getId()));
        // The answer is the list payload, parsed from the query as GET parses it. (The endpoint reads the real clock,
        // where 2040 is the future and clamps to today, so only the shape can be pinned here.)
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(
            ['serverNow', 'date', 'today', 'minDate', 'menu', 'menus', 'kpis', 'rows', 'total', 'limit', 'offset'],
            array_keys($body)
        );
        $this->assertSame($body['today'], $body['date']);
        // And the day's figures no longer count it.
        $day = $this->data->payload('2040-06-14', null, 0, $this->now());
        $this->assertSame(1, $day['kpis']['orders']);
        $this->assertSame(6.0, $day['kpis']['sales']);
    }

    public function test_delete_takes_an_open_or_a_voided_order_too(): void
    {
        $open = $this->seed('2040-06-14 12:00', true, 10.0, 1, false);
        $open->setStatus('OPEN');
        $void = $this->seed('2040-06-14 12:30', true, 10.0, 1, true);
        $void->cancel($this->at('2040-06-14 12:40'));
        $this->em->flush();

        $this->assertSame(200, $this->delete($open->getId())->getStatusCode());
        $this->assertSame(200, $this->delete($void->getId())->getStatusCode());
        $this->assertSame(0, $this->data->payload('2040-06-14', null, 0, $this->now())['kpis']['orders']);
    }

    public function test_delete_of_a_missing_order_is_404(): void
    {
        $order = $this->seed('2040-06-14 12:00', true, 10.0, 1, true);
        $this->em->flush();
        $id = $order->getId();

        $this->assertSame(200, $this->delete($id)->getStatusCode());
        $again = $this->delete($id);
        $this->assertSame(404, $again->getStatusCode());
        $this->assertSame('not_found', json_decode((string) $again->getBody(), true)['error']['code']);
        $this->assertSame(404, $this->delete(0)->getStatusCode());
    }
}
