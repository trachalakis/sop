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

/** The Orders read builder. Orders are seeded on a trading day inside the 30-day window of an injected `now`. */
final class ListDataTest extends DatabaseTestCase
{
    private const TZ = 'Europe/Athens';

    private ListData $data;
    private $item;
    private $table;
    private $waiter;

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

    private function seed(string $at, bool $table, float $unit, int $qty, bool $paid, int $adults = 0, ?int $ticket = null): Order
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
        $e->setMenuItem($this->item);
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

    public function test_period_tokens_map_from_the_trading_day(): void
    {
        $now = $this->now();
        $p = fn(string $t, ?string $f = null, ?string $to = null) => $this->data->payload($t, $f, $to, null, 0, $now)['period'];

        $this->assertSame(['today', '2040-06-15', '2040-06-15'], [$p('today')['preset'], $p('today')['from'], $p('today')['to']]);
        $this->assertSame('2040-06-14', $p('yesterday')['from']);
        $this->assertSame('2040-06-14', $p('yesterday')['to']);
        $this->assertSame(['2040-06-09', '2040-06-15'], [$p('last7')['from'], $p('last7')['to']]);
        $this->assertSame(['2040-05-17', '2040-06-15'], [$p('last30')['from'], $p('last30')['to']]);
        $c = $p('custom', '2040-06-10', '2040-06-12');
        $this->assertSame(['custom', '2040-06-10', '2040-06-12', 3, false, false], [$c['preset'], $c['from'], $c['to'], $c['days'], $c['singleDay'], $c['toToday']]);
        $this->assertSame($this->earliestOrderDay(), $c['minDate']); // the earliest order's day, so dates well over a month ago are pickable
        $this->assertSame('2040-06-15', $c['maxDate']);
        $this->assertTrue($p('today')['singleDay']);
        $this->assertTrue($p('today')['toToday']);
        $this->assertNotSame('', $p('today')['rangeLine']);
    }

    public function test_today_is_the_trading_day_at_0230(): void
    {
        $p = $this->data->payload('today', null, null, null, 0, $this->now('02:30'))['period'];

        $this->assertSame('2040-06-14', $p['from']);
        $this->assertSame('2040-06-14', $p['maxDate']);
    }

    public function test_bad_reversed_and_out_of_cap_input(): void
    {
        $now = $this->now();
        foreach ([['garbage', null, null], ['custom', '2040-06-12', '2040-06-10'], ['custom', 'x', 'y'], ['custom', null, null], [null, null, null]] as [$t, $f, $to]) {
            $p = $this->data->payload($t, $f, $to, null, 0, $now)['period'];
            $this->assertSame(['today', '2040-06-15', '2040-06-15'], [$p['preset'], $p['from'], $p['to']]);
        }
        // A custom start before the earliest order clamps to that order's day (not to the 30-day preset start).
        $p = $this->data->payload('custom', '2000-01-01', '2040-06-12', null, 0, $now)['period'];
        $this->assertSame(['custom', $this->earliestOrderDay(), '2040-06-12'], [$p['preset'], $p['from'], $p['to']]);
        $p = $this->data->payload('custom', '2040-06-10', '2099-01-01', null, 0, $now)['period'];
        $this->assertSame('2040-06-15', $p['to']);
        // A custom range more than a month ago is honoured as-is (within [floor, today]).
        $p = $this->data->payload('custom', '2040-03-01', '2040-03-31', null, 0, $now)['period'];
        $this->assertSame(['custom', '2040-03-01', '2040-03-31'], [$p['preset'], $p['from'], $p['to']]);
    }

    public function test_min_date_follows_the_earliest_order_in_the_database(): void
    {
        // 03:00 belongs to the previous trading day, so the floor is the 9th, not the 10th.
        $this->seed('2019-03-10 03:00', true, 8.0, 1, true, 2);
        $this->em->flush();
        $now = $this->now();

        $p = $this->data->payload('custom', '2000-01-01', '2019-03-31', null, 0, $now);
        $this->assertSame('2019-03-09', $p['period']['minDate']);
        $this->assertSame(['2019-03-09', '2019-03-31'], [$p['period']['from'], $p['period']['to']]);
        // Nothing before 2024 is special: the old order is listed and counted like any other.
        $this->assertSame(1, $p['kpis']['orders']);
        $this->assertEqualsWithDelta(8.0, $p['kpis']['sales'], 1e-9);
    }

    public function test_min_date_is_today_when_there_is_no_order(): void
    {
        $orders = $this->createStub(\Domain\Repositories\OrdersRepository::class);
        $orders->method('earliestCreatedAt')->willReturn(null);
        $orders->method('summaryAggregate')->willReturn(['orders' => 0, 'paidCount' => 0, 'unpaidCount' => 0, 'voidedCount' => 0, 'sales' => 0.0, 'notPaid' => 0.0, 'tradingDays' => 0]);
        $orders->method('kindCounts')->willReturn(['all' => 0, 'table' => 0, 'takeaway' => 0]);
        $orders->method('summaryRows')->willReturn([]);

        $p = (new ListData($orders))->payload('custom', '2040-01-01', '2040-06-12', null, 0, $this->now())['period'];

        $this->assertSame('2040-06-15', $p['minDate']);
        // A custom range is clamped into [minDate, today] as designed, so with no order it collapses onto today.
        $this->assertSame(['custom', '2040-06-15', '2040-06-15'], [$p['preset'], $p['from'], $p['to']]);
    }

    public function test_kpis_kinds_and_rows(): void
    {
        $this->seed('2040-06-15 12:00', true, 10.0, 2, true, 3);          // paid table 20
        $this->seed('2040-06-15 12:30', true, 5.0, 1, false, 2);          // unpaid table 5
        $this->seed('2040-06-15 13:00', false, 6.0, 1, true, 0, 7);       // paid take-away 6
        $void = $this->seed('2040-06-15 13:30', true, 50.0, 1, true, 1);  // voided
        $void->cancel($this->at('2040-06-15 13:40'));
        $this->em->flush();

        $d = $this->data->payload('today', null, null, null, 0, $this->now());
        $this->assertSame(4, $d['kpis']['orders']);
        $this->assertSame(26.0, $d['kpis']['sales']);
        $this->assertSame(13.0, $d['kpis']['averageOrder']);
        $this->assertSame(5.0, $d['kpis']['notPaid']);
        $this->assertSame([2, 1, 1], [$d['kpis']['paidCount'], $d['kpis']['unpaidCount'], $d['kpis']['voidedCount']]);
        $this->assertNull($d['kpis']['salesPerDay']);
        $this->assertSame([4, 3, 1], array_column($d['kinds'], 'count'));
        $this->assertSame(['all', 'table', 'takeaway'], array_column($d['kinds'], 'key'));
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

        $t = $this->data->payload('today', null, null, 'takeaway', 0, $this->now());
        $this->assertSame(1, $t['kpis']['orders']);
        $this->assertCount(1, $t['rows']);
        $this->assertSame([4, 3, 1], array_column($t['kinds'], 'count'), 'kind counts ignore the filter');
        $this->assertSame(1, $t['total']);
    }

    public function test_averages_are_null_without_paid_orders_and_range_has_per_day_note(): void
    {
        $this->seed('2040-06-14 12:00', true, 10.0, 1, false);
        $this->em->flush();
        $this->assertNull($this->data->payload('yesterday', null, null, null, 0, $this->now())['kpis']['averageOrder']);

        $this->seed('2040-06-13 12:00', true, 10.0, 1, true);
        $this->seed('2040-06-14 12:00', true, 30.0, 1, true);
        $this->em->flush();
        $k = $this->data->payload('custom', '2040-06-13', '2040-06-14', null, 0, $this->now())['kpis'];
        $this->assertSame(40.0, $k['sales']);
        $this->assertSame(2, $k['tradingDays']);
        $this->assertSame(20.0, $k['salesPerDay']);
        $this->assertSame(20.0, $k['averageOrder']);
    }

    public function test_offset_returns_the_next_page(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->seed('2040-06-15 1' . $i . ':00', true, 1.0, 1, true);
        }
        $this->em->flush();

        $all = $this->data->payload('today', null, null, null, 0, $this->now());
        $rest = $this->data->payload('today', null, null, null, 2, $this->now());
        $this->assertSame(2, $rest['offset']);
        $this->assertSame(3, $rest['total']);
        $this->assertSame([$all['rows'][2]['id']], array_column($rest['rows'], 'id'));
        $this->assertSame(0, $this->data->payload('today', null, null, null, -5, $this->now())['offset']);
    }

    public function test_query_parser_survives_non_strings(): void
    {
        $d = $this->data->payloadFromQuery(['period' => ['x'], 'kind' => [1], 'offset' => 'abc'], $this->now());
        $this->assertSame('today', $d['period']['preset']);
        $this->assertSame(0, $d['offset']);
    }
}
