<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Reports\ListReport;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryCancellation;
use Domain\Entities\Table;
use Domain\Entities\User;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

/**
 * `GET /admin/api/reports`: the HTTP face of the services Tasks 1-6 built.
 *
 * The live install holds no order between 2025-11 and 2026-03, so every test here asks for a custom range inside
 * that gap (2026-02-16 .. 2026-02-17: 05:00 on the 16th to 02:00 after the 17th) and seeds its own orders into it.
 * `custom` is also the only period a test can pin without the clock, and it has no comparison window, which
 * keeps every literal below a single window's worth of money.
 *
 * Fixtures are built so the populations differ: there is always a sale that no waiter owns, an order in a second
 * menu, and a second waiter, so a switch or a filter that did nothing would answer different numbers.
 */
final class ReportsApiTest extends ApiTestCase
{
    private const RANGE = ['period' => 'custom', 'from' => '2026-02-16', 'to' => '2026-02-17'];

    private ?MenuSection $section = null;
    private ?MenuItem $food = null;
    private ?Table $table = null;

    // ---------------------------------------------------------------- the view switch

    public function test_view_overview_answers_overview_and_no_waiters_and_the_reverse(): void
    {
        [$maria, $nikos] = [$this->waiter('Maria'), $this->waiter('Nikos')];
        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);
        $this->seed('2026-02-16 13:00', 20.0, $nikos, true, 3);
        // The till holds money no waiter owns, so the two views answer different totals: a switch that returned
        // the same block twice would be caught by these numbers.
        $this->seed('2026-02-16 14:00', 5.0, null, false);

        $overview = $this->ok(self::RANGE + ['view' => 'overview']);
        $this->assertArrayHasKey('overview', $overview);
        $this->assertArrayNotHasKey('waiters', $overview);
        $this->assertEqualsWithDelta(35.0, $overview['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertSame('overview', $overview['filters']['view']);

        $waiters = $this->ok(self::RANGE + ['view' => 'waiters']);
        $this->assertArrayHasKey('waiters', $waiters);
        $this->assertArrayNotHasKey('overview', $waiters);
        $this->assertEqualsWithDelta(30.0, $waiters['waiters']['team']['sales'], 1e-9);
        $this->assertCount(2, $waiters['waiters']['list']);
        $this->assertSame('waiters', $waiters['filters']['view']);

        // No view at all is the overview.
        $this->assertArrayHasKey('overview', $this->ok(self::RANGE));
    }

    public function test_the_two_views_agree_on_the_team_they_both_publish(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);
        $this->seed('2026-02-16 13:00', 20.0, $maria, true, 3);

        $overview = $this->ok(self::RANGE)['overview'];
        $team = $this->ok(self::RANGE + ['view' => 'waiters'])['waiters']['team'];

        $this->assertEqualsWithDelta($overview['kpis']['sales']['value'], $team['sales'], 1e-9);
        $this->assertSame($overview['kpis']['tables']['value'], $team['tables']);
        $this->assertSame($overview['kpis']['guests']['value'], $team['guests']);
    }

    // ---------------------------------------------------------------- sanitised keys

    public function test_a_stale_bookmark_is_sanitised_and_answers_200_for_today(): void
    {
        $payload = $this->ok(['period' => 'rubbish', 'view' => 'rubbish', 'menu' => 'rubbish']);

        $this->assertSame('today', $payload['period']['period']);
        $this->assertSame('overview', $payload['filters']['view']);
        $this->assertNull($payload['filters']['menu']);
        $this->assertArrayHasKey('overview', $payload);
    }

    public function test_a_menu_that_cannot_be_an_id_is_no_menu_and_never_a_500(): void
    {
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Maria'), true, 2);

        foreach (['3000000000', '0', '-1', 'x', '99999999999999999999'] as $menu) {
            $payload = $this->ok(self::RANGE + ['menu' => $menu]);
            $this->assertNull($payload['filters']['menu'], $menu);
            $this->assertEqualsWithDelta(10.0, $payload['overview']['kpis']['sales']['value'], 1e-9, $menu);
        }
    }

    public function test_the_menu_filter_keeps_only_that_menus_orders_in_both_views(): void
    {
        $maria = $this->waiter('Maria');
        $mine = $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);
        $this->seed('2026-02-16 13:00', 40.0, $maria, true, 2, $this->otherMenuItem());
        $menuId = $mine->getOrderEntries()[0]->getMenuItem()->getMenuSection()->getMenu()->getId();

        $all = $this->ok(self::RANGE);
        $filtered = $this->ok(self::RANGE + ['menu' => (string) $menuId]);
        $waiters = $this->ok(self::RANGE + ['menu' => (string) $menuId, 'view' => 'waiters']);

        $this->assertEqualsWithDelta(50.0, $all['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertEqualsWithDelta(10.0, $filtered['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertSame($menuId, $filtered['filters']['menu']);
        $this->assertEqualsWithDelta(10.0, $waiters['waiters']['team']['sales'], 1e-9);
    }

    // ---------------------------------------------------------------- refused keys

    public function test_dates_that_are_not_dates_are_422_naming_their_own_field(): void
    {
        foreach ([
            ['from' => 'soon', 'to' => '2026-02-17', 'field' => 'from'],
            ['from' => '2026-02-16', 'to' => '17/02/2026', 'field' => 'to'],
            ['from' => '2026-02-30', 'to' => '2026-03-02', 'field' => 'from'],
            ['from' => '2026-02-17', 'to' => '2026-02-16', 'field' => 'to'],
        ] as $case) {
            $field = $case['field'];
            unset($case['field']);
            $response = $this->get(['period' => 'custom'] + $case);

            $this->assertSame(422, $response->getStatusCode(), json_encode($case));
            $body = $this->json($response);
            $this->assertSame('validation', $body['error']['code']);
            $this->assertSame([$field], array_keys($body['error']['fields']), json_encode($case));
        }
    }

    public function test_a_waiter_that_is_not_a_usable_or_a_known_id_is_422_and_never_a_500(): void
    {
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Maria'), true, 2);
        $unused = 999999;
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT (SELECT COUNT(*) FROM users WHERE id = :id) + (SELECT COUNT(*) FROM orders WHERE user_id = :id)',
            ['id' => $unused]
        ), 'precondition: nobody has ever been waiter 999999');

        foreach (['nobody', '0', '-3', '2.5', '3000000000', '99999999999999999999', (string) $unused] as $waiter) {
            foreach (['overview', 'waiters'] as $view) {
                $response = $this->get(self::RANGE + ['waiter' => $waiter, 'view' => $view]);

                $this->assertSame(422, $response->getStatusCode(), "$view waiter=$waiter");
                $body = $this->json($response);
                $this->assertSame('validation', $body['error']['code']);
                $this->assertSame(['waiter'], array_keys($body['error']['fields']), "$view waiter=$waiter");
            }
        }
    }

    public function test_a_refused_waiter_does_not_hide_a_refused_date(): void
    {
        $body = $this->json($this->get(['period' => 'custom', 'from' => 'x', 'to' => '2026-02-17', 'waiter' => 'x']));

        $this->assertSame(['from', 'waiter'], array_keys($body['error']['fields']));
    }

    public function test_a_waiter_whose_user_row_is_gone_is_still_a_waiter_and_keeps_their_orders(): void
    {
        $gone = $this->waiter('Gone');
        $maria = $this->waiter('Maria');
        $this->seed('2026-02-16 12:00', 12.0, $gone, true, 2);
        $this->seed('2026-02-16 13:00', 30.0, $maria, true, 2);
        $goneId = $gone->getId();
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE id = :id', ['id' => $goneId]);
        $this->em->clear();

        $overview = $this->ok(self::RANGE);
        $byId = array_column($overview['overview']['waiters'], null, 'id');
        $this->assertSame('', $byId[$goneId]['name'], 'the API does not invent "Unknown"');

        $view = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $goneId]);
        $this->assertSame($goneId, $view['waiters']['selected']['id']);
        $this->assertSame('', $view['waiters']['selected']['name']);
        $this->assertEqualsWithDelta(12.0, $view['waiters']['selected']['kpis']['sales']['value'], 1e-9);
        $this->assertCount(2, $view['waiters']['list']);
    }

    public function test_a_real_waiter_who_sold_nothing_in_the_period_is_zeroes_and_not_a_422(): void
    {
        $idle = $this->waiter('Idle');
        $this->seed('2026-02-16 12:00', 30.0, $this->waiter('Maria'), true, 2);

        $view = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $idle->getId()]);

        $this->assertSame($idle->getId(), $view['waiters']['selected']['id']);
        $this->assertSame(0.0, (float) $view['waiters']['selected']['kpis']['sales']['value']);
        $this->assertEqualsWithDelta(30.0, $view['waiters']['team']['sales'], 1e-9);
    }

    // ---------------------------------------------------------------- the selected waiter

    public function test_the_selected_waiter_is_the_one_asked_for_and_the_list_is_still_everybody(): void
    {
        [$maria, $nikos] = [$this->waiter('Maria'), $this->waiter('Nikos')];
        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);
        $this->seed('2026-02-16 13:00', 90.0, $nikos, true, 2);

        $asked = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $maria->getId()])['waiters'];
        $this->assertSame($maria->getId(), $asked['selected']['id']);
        $this->assertEqualsWithDelta(10.0, $asked['selected']['kpis']['sales']['value'], 1e-9);
        $this->assertEqualsWithDelta(100.0, $asked['team']['sales'], 1e-9);
        $this->assertCount(2, $asked['list']);

        // Without one, the top waiter by sales, so the screen opens on something.
        $top = $this->ok(self::RANGE + ['view' => 'waiters'])['waiters'];
        $this->assertSame($nikos->getId(), $top['selected']['id']);

        // The overview takes no waiter: the key is checked and then not used.
        $overview = $this->ok(self::RANGE + ['waiter' => (string) $maria->getId()]);
        $this->assertArrayNotHasKey('waiters', $overview);
        $this->assertEqualsWithDelta(100.0, $overview['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertSame($maria->getId(), $overview['filters']['waiter']);
    }

    // ---------------------------------------------------------------- the period block

    public function test_the_period_block_says_what_was_measured(): void
    {
        $custom = $this->ok(self::RANGE)['period'];

        $this->assertSame('custom', $custom['period']);
        $this->assertSame('2026-02-16T05:00:00+02:00', $custom['start']);
        $this->assertSame('2026-02-18T02:00:00+02:00', $custom['end']);
        $this->assertNull($custom['comparisonStart'], 'a custom range has no comparison, and says so');
        $this->assertNull($custom['comparisonEnd']);
        $this->assertNull($custom['truncatedAt']);
        $this->assertTrue($custom['reportable']);
        $this->assertSame('16 – 17 Φεβ 2026', $custom['label']);

        $yesterday = $this->ok(['period' => 'yesterday'])['period'];
        $this->assertNotNull($yesterday['comparisonStart']);
        $this->assertNotSame('', $yesterday['comparisonLabel']);

        $this->assertSame(
            ['period', 'start', 'end', 'comparisonStart', 'comparisonEnd', 'label', 'comparisonLabel', 'truncatedAt', 'reportable'],
            array_keys($custom)
        );
    }

    public function test_a_range_reaching_before_the_cutoff_says_where_it_was_cut(): void
    {
        $period = $this->ok(['period' => 'custom', 'from' => '2023-12-01', 'to' => '2024-01-31'])['period'];

        $this->assertTrue($period['reportable']);
        $this->assertSame('2024-01-01T00:00:00+02:00', $period['truncatedAt']);
        $this->assertSame('2024-01-01T00:00:00+02:00', $period['start']);
    }

    public function test_a_period_before_the_cutoff_is_200_and_empty_rather_than_a_404(): void
    {
        $this->seed('2023-08-15 12:00', 99.0, $this->waiter('Old'), true, 2);
        $range = ['period' => 'custom', 'from' => '2023-08-01', 'to' => '2023-08-31'];

        $overview = $this->ok($range);
        $this->assertFalse($overview['period']['reportable']);
        $this->assertNull($overview['period']['truncatedAt']);
        $this->assertSame(0.0, (float) $overview['overview']['kpis']['sales']['value']);
        $this->assertSame([], $overview['overview']['hours']);
        $this->assertSame([], $overview['overview']['categories']);
        $this->assertSame([], $overview['overview']['waiters']);
        $this->assertSame([], $overview['overview']['cancellations']['rows']);
        $this->assertSame(0, $overview['overview']['cancellations']['totalCount']);

        $waiters = $this->ok($range + ['view' => 'waiters']);
        $this->assertFalse($waiters['period']['reportable']);
        $this->assertSame([], $waiters['waiters']['list']);
        $this->assertNull($waiters['waiters']['selected']);
    }

    public function test_a_period_with_no_orders_is_zeroes_and_empty_lists_and_not_a_404(): void
    {
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Maria'), true, 2);
        // Four days after the seeded order: a reportable window that holds nothing.
        $empty = ['period' => 'custom', 'from' => '2026-02-21', 'to' => '2026-02-22'];

        $overview = $this->ok($empty);
        $this->assertTrue($overview['period']['reportable']);
        foreach (['sales', 'tableSales', 'tables', 'guestSales', 'guests', 'cancelledAmount'] as $kpi) {
            $this->assertSame(0.0, (float) $overview['overview']['kpis'][$kpi]['value'], $kpi);
        }
        $this->assertSame([], $overview['overview']['categories']);
        $this->assertSame([], $overview['overview']['waiters']);
        $this->assertSame([], $overview['overview']['cancellations']['rows']);
        $this->assertSame(0, $overview['overview']['cancellations']['totalCount']);

        $waiters = $this->ok($empty + ['view' => 'waiters']);
        $this->assertSame([], $waiters['waiters']['list']);
        $this->assertNull($waiters['waiters']['selected']);
        $this->assertSame(0.0, (float) $waiters['waiters']['team']['sales']);
    }

    // ---------------------------------------------------------------- cancellations: the cap

    /**
     * 240 cancellation rows, 40 of them older than the rest. The API publishes the 200 most recent and says how
     * many there are; the breakdown and the headline do not move because of the cap.
     */
    public function test_the_cancellation_list_is_capped_to_the_two_hundred_most_recent_and_nothing_else_moves(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed('2026-02-16 12:00', 2.0, $maria, true, 2, null, [
            'reasons' => array_fill(0, 40, 'old reason'), 'cancelledAt' => '2026-02-16 12:01',
        ]);
        $this->seed('2026-02-17 12:00', 2.0, $maria, true, 2, null, [
            'reasons' => array_merge(array_fill(0, 120, 'new reason'), array_fill(0, 80, 'newer reason')),
            'cancelledAt' => '2026-02-17 12:01',
        ]);
        $this->assertSame(240, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM order_entry_cancellations c JOIN order_entries e ON e.id = c.order_entry_id
             JOIN orders o ON o.id = e.order_id WHERE o.created_at >= :a AND o.created_at < :b',
            ['a' => '2026-02-16 00:00:00+02', 'b' => '2026-02-19 00:00:00+02']
        ), 'precondition: the fixture is really more than 200 rows');

        $service = $this->container->get(ReportService::class);
        $uncapped = $service->overview($this->period(), null);
        $this->assertCount(240, $uncapped['cancellations']['rows'], 'precondition: the service answers every row');

        $payload = $this->ok(self::RANGE)['overview'];
        $cancellations = $payload['cancellations'];

        $this->assertCount(200, $cancellations['rows']);
        $this->assertSame(240, $cancellations['totalCount']);
        // The most recent 200, in the service's order: every one of the 40 'old reason' rows is out.
        // assertEquals: 2.0 crosses JSON as 2, which is the same amount.
        $this->assertEquals(array_slice($uncapped['cancellations']['rows'], 0, 200), $cancellations['rows']);
        $this->assertNotContains('old reason', array_column($cancellations['rows'], 'reason'));
        // The breakdown and the headline are the uncapped ones.
        $this->assertSame($uncapped['cancellations']['reasons'], $cancellations['reasons']);
        $this->assertSame($uncapped['cancellations']['otherCount'], $cancellations['otherCount']);
        $this->assertSame(240, array_sum(array_column($cancellations['reasons'], 'count')) + $cancellations['otherCount']);
        $this->assertContains('old reason', array_column($cancellations['reasons'], 'reason'));
        $this->assertEquals($uncapped['kpis'], $payload['kpis']);
        $this->assertEqualsWithDelta(480.0, $payload['kpis']['cancelledAmount']['value'], 1e-9);

        // The same cap on the selected waiter's own list.
        $selected = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $maria->getId()])['waiters']['selected'];
        $this->assertCount(200, $selected['cancellations']['rows']);
        $this->assertSame(240, $selected['cancellations']['totalCount']);
        $this->assertSame(
            $service->waiters($this->period(), null, $maria->getId())['selected']['cancellations']['reasons'],
            $selected['cancellations']['reasons']
        );
    }

    public function test_a_short_cancellation_list_is_whole_and_counts_itself(): void
    {
        $this->seed('2026-02-16 12:00', 2.0, $this->waiter('Maria'), true, 2, null, ['cancellations' => 3]);

        $cancellations = $this->ok(self::RANGE)['overview']['cancellations'];

        $this->assertCount(3, $cancellations['rows']);
        $this->assertSame(3, $cancellations['totalCount']);
    }

    // ---------------------------------------------------------------- cost

    /**
     * Seven statements for the overview, six for the per-waiter view, and one more where a waiter was asked for
     * (the check that the id is somebody's) -- whatever the period holds. `QueryLog::selects()` would answer 0:
     * the aggregates start with `WITH`, so the statements are counted, not the SELECTs.
     */
    public function test_the_payload_costs_a_fixed_number_of_queries_whatever_the_period_holds(): void
    {
        $waiters = [$this->waiter('Maria'), $this->waiter('Nikos'), $this->waiter('Eleni')];
        $second = $this->otherMenuItem();
        $this->seed('2026-02-16 12:00', 10.0, $waiters[0], true, 2, null, ['cancellations' => 1]);

        $small = [
            'overview' => $this->countedStatements(self::RANGE),
            'waiters' => $this->countedStatements(self::RANGE + ['view' => 'waiters']),
            'asked' => $this->countedStatements(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $waiters[0]->getId()]),
        ];

        for ($i = 0; $i < 49; $i++) {
            $this->seed('2026-02-17 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00', 3.5, $waiters[$i % 3], true, 2,
                $i % 2 === 0 ? $second : null, ['cancellations' => 1, 'reason' => 'reason ' . $i]);
        }

        $large = [
            'overview' => $this->countedStatements(self::RANGE),
            'waiters' => $this->countedStatements(self::RANGE + ['view' => 'waiters']),
            'asked' => $this->countedStatements(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $waiters[0]->getId()]),
        ];

        $count = static fn(QueryLog $log): int => count($log->sql);
        $this->assertSame(['overview' => 7, 'waiters' => 6, 'asked' => 7], array_map($count, $small), 'five orders: ' . $this->dumpAll($small));
        $this->assertSame(['overview' => 7, 'waiters' => 6, 'asked' => 7], array_map($count, $large), 'fifty orders: ' . $this->dumpAll($large));
    }

    // ---------------------------------------------------------------- wiring

    public function test_the_route_is_registered_in_the_admin_group(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $callable = null;
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            if ($route->getPattern() === '/admin/api/reports' && in_array('GET', $route->getMethods(), true)) {
                $callable = $route->getCallable();
            }
        }
        $this->assertSame(ListReport::class, $callable, 'GET /admin/api/reports maps to ListReport');
    }

    public function test_the_container_builds_the_action(): void
    {
        $this->assertInstanceOf(ListReport::class, $this->container->get(ListReport::class));
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, string> $query */
    private function get(array $query, ?ListReport $action = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/reports')->withQueryParams($query);

        return ($action ?? $this->container->get(ListReport::class))($request, new Response());
    }

    /** @return array<string, mixed> a 200's body */
    private function ok(array $query): array
    {
        $response = $this->get($query);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response);
    }

    /** The request once, through an action wired to a logging connection. */
    private function countedStatements(array $query): QueryLog
    {
        $log = new QueryLog($this->em);
        $action = new ListReport(new ReportService($log->em()->getConnection()), $log->em());
        $response = $this->get($query, $action);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $log;
    }

    /** @param array<string, QueryLog> $logs */
    private function dumpAll(array $logs): string
    {
        $out = '';
        foreach ($logs as $name => $log) {
            $out .= "\n[$name] " . count($log->sql) . "\n" . $log->dump();
        }

        return $out;
    }

    private function period(): ReportPeriod
    {
        return ReportPeriod::for('custom', '2026-02-16', '2026-02-17', new DateTimeImmutable('2026-02-17 14:30', new DateTimeZone('Europe/Athens')));
    }

    /**
     * One seeded order with one line, flushed inside the test's transaction.
     *
     * @param array{cancellations?: int, reason?: string, reasons?: string[], cancelledAt?: string} $cancel
     */
    private function seed(string $at, float $unit, ?User $waiter, bool $table, int $adults = 0, ?MenuItem $item = null, array $cancel = []): Order
    {
        $zone = new DateTimeZone('Europe/Athens');
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt(new DateTimeImmutable($at, $zone));
        $order->setPaidAt(new DateTimeImmutable($at, $zone));
        $order->setStatus('PAID');
        $order->setAdults($adults);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable($table ? $this->table() : null);
        $order->setWaiter($waiter);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber(null);

        $entry = new OrderEntry();
        $entry->setOrder($order);
        $entry->setMenuItem($item ?? $this->food());
        $entry->setMenuItemPrice($unit);
        $entry->setQuantity(1);
        $entry->setWeight(null);
        $entry->setDiscount(0.0);
        $entry->setDiscountReason(null);
        $entry->setNotes('');
        $entry->setFamily(1);
        $entry->setTiming(1);
        $entry->setIsPaid(true);
        $entry->setOrderEntryGroup(null);
        $entry->setOrderEntryExtras([]);

        $reasons = $cancel['reasons'] ?? array_fill(0, $cancel['cancellations'] ?? 0, $cancel['reason'] ?? 'λαθος');
        $cancellations = [];
        foreach ($reasons as $reason) {
            $cancellation = new OrderEntryCancellation();
            $cancellation->setOrderEntry($entry);
            $cancellation->setCancellationReason($reason);
            $cancellation->setCreatedAt(new DateTimeImmutable($cancel['cancelledAt'] ?? $at, $zone));
            $cancellations[] = $cancellation;
        }
        $entry->setOrderEntryCancellations($cancellations);

        $order->setOrderEntries([$entry]);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        $this->em->persist($entry);
        foreach ($cancellations as $cancellation) {
            $this->em->persist($cancellation);
        }
        $this->em->flush();

        return $order;
    }

    private function food(): MenuItem
    {
        if ($this->food === null) {
            $suffix = bin2hex(random_bytes(3));
            $menu = MenuEntitiesTest::makeMenu($this->em, $suffix);
            $this->section = MenuEntitiesTest::makeSection($this->em, $menu, 'Api section ' . $suffix);
            $this->food = MenuEntitiesTest::makeItem($this->em, $this->section, 'Api food ' . $suffix);
            $this->em->flush();
        }

        return $this->food;
    }

    /** An item in a menu of its own, so the menu filter has something to exclude. */
    private function otherMenuItem(): MenuItem
    {
        $suffix = bin2hex(random_bytes(3));
        $menu = MenuEntitiesTest::makeMenu($this->em, 'other ' . $suffix);
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Api other ' . $suffix);
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Api other item ' . $suffix);
        $this->em->flush();

        return $item;
    }

    private function waiter(string $name): User
    {
        $suffix = bin2hex(random_bytes(3));

        return StaffEntitiesTest::makeUser($this->em, $name . ' ' . $suffix, 'api-' . $suffix . '@example.test');
    }

    private function table(): Table
    {
        if ($this->table === null) {
            $table = new Table();
            $table->setName('A' . bin2hex(random_bytes(3)));
            $table->setPosition(1);
            $table->setIsActive(true);
            $this->em->persist($table);
            $this->em->flush();
            $this->table = $table;
        }

        return $this->table;
    }
}
