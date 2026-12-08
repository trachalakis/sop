<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\Admin\Api\Orders\ListData;
use Application\Actions\Admin\Api\Orders\ShowOrder;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\DatabaseTestCase;

/** What the floor app writes reads the same in the back-office Orders page and in Reports. */
final class OrdersAppReportsParityTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    private const DAY = '2037-05-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::DAY . ' 23:00', new DateTimeZone('Europe/Athens'));
    }

    private function overview(): array
    {
        $this->em->clear();
        $period = ReportPeriod::for('custom', self::DAY, self::DAY, $this->now());

        return (new ReportService($this->em->getConnection()))->overview($period);
    }

    private function seed(): array
    {
        $item = $this->item(null, 'Parity', 5.0);
        $table = $this->table();
        $order = $this->openOrder($table, [[$item, 2, ['family' => 1]], [$item, 2, ['family' => 2]]]);

        return [$order->getId(), $item];
    }

    public function test_a_closed_order_reads_paid_and_sales_never_moved(): void
    {
        [$id] = $this->seed();
        $before = $this->overview();
        $this->assertEqualsWithDelta(20.0, $before['kpis']['sales']['value'], 0.001);

        [$status] = $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 1000, 'method' => 'cash', 'family' => 1, 'tendered' => 2000, 'expectedDue' => 2000]);
        $this->assertSame(201, $status);
        $this->assertEqualsWithDelta($before['kpis']['sales']['value'], $this->overview()['kpis']['sales']['value'], 0.0);
        [$status] = $this->call('POST', '/orders-app/api/orders/' . $id . '/payments', ['amount' => 1000, 'method' => 'card', 'expectedDue' => 1000]);
        $this->assertSame(201, $status);
        [$status, $body] = $this->call('POST', '/orders-app/api/orders/' . $id . '/close');
        $this->assertSame(200, $status);
        $this->assertTrue($body['closed']);

        $after = $this->overview();
        $this->assertEqualsWithDelta($before['kpis']['sales']['value'], $after['kpis']['sales']['value'], 0.0);
        $this->assertSame($before['kpis']['tables']['value'], $after['kpis']['tables']['value']);

        $this->em->clear();
        $list = $this->container->get(ListData::class)->payload('custom', self::DAY, self::DAY, null, 0, $this->now());
        $row = array_values(array_filter($list['rows'], fn($r) => $r['id'] === $id))[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame('paid', $row['status']);
        $this->assertEqualsWithDelta(20.0, $row['total'], 0.001);

        $shown = $this->container->get(ShowOrder::class)->payload($id, $this->now());
        $this->assertSame('paid', $shown['status']);
    }

    public function test_a_seated_then_closed_empty_order_adds_no_table_to_the_day(): void
    {
        $before = $this->overview();
        $order = $this->openOrder($this->table());
        $withOpenEmpty = $this->overview();
        $this->call('POST', '/orders-app/api/orders/' . $order->getId() . '/close');
        $after = $this->overview();

        $this->assertSame('CANCELLED', $this->reload($order->getId())->getStatus());
        $this->assertSame($before['kpis']['tables']['value'], $after['kpis']['tables']['value']);
        $this->assertEqualsWithDelta($before['kpis']['sales']['value'], $after['kpis']['sales']['value'], 0.0);
        $this->assertGreaterThanOrEqual($before['kpis']['tables']['value'], $withOpenEmpty['kpis']['tables']['value']);
    }
}
