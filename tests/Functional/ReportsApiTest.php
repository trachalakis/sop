<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Reports\ExportReport;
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

    /**
     * Fix 5 (ruling 24). Two real menus with an order each, so a filter that was applied is told apart from one
     * that was sanitised: an unknown menu answers the sum of both (50), never the zero of a filter that matches
     * nothing and never either menu's own figure.
     */
    public function test_a_menu_that_no_menu_has_is_no_menu_and_the_report_is_for_all_of_them(): void
    {
        $maria = $this->waiter('Maria');
        $mine = $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);
        $other = $this->otherMenuItem();
        $this->seed('2026-02-16 13:00', 40.0, $maria, true, 2, $other);
        $mineId = $mine->getOrderEntries()[0]->getMenuItem()->getMenuSection()->getMenu()->getId();
        $otherId = $other->getMenuSection()->getMenu()->getId();
        $this->assertNotSame($mineId, $otherId, 'precondition: two menus');

        $nobodys = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000 FROM menus');
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM menus WHERE id = :id', ['id' => $nobodys]));

        $unknown = $this->ok(self::RANGE + ['menu' => (string) $nobodys]);
        $this->assertNull($unknown['filters']['menu'], 'the filter publishes what was applied: nothing');
        $this->assertEqualsWithDelta(50.0, $unknown['overview']['kpis']['sales']['value'], 1e-9);

        // The same two menus, each asked for by a real id, are still filters.
        $this->assertEqualsWithDelta(10.0, $this->ok(self::RANGE + ['menu' => (string) $mineId])['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertEqualsWithDelta(40.0, $this->ok(self::RANGE + ['menu' => (string) $otherId])['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertSame($otherId, $this->ok(self::RANGE + ['menu' => (string) $otherId])['filters']['menu']);

        // The waiters view, with a real waiter beside it: the waiter is kept, the menu is not.
        $view = $this->ok(self::RANGE + ['view' => 'waiters', 'menu' => (string) $nobodys, 'waiter' => (string) $maria->getId()]);
        $this->assertNull($view['filters']['menu']);
        $this->assertSame($maria->getId(), $view['filters']['waiter']);
        $this->assertEqualsWithDelta(50.0, $view['waiters']['team']['sales'], 1e-9);
        $this->assertEqualsWithDelta(50.0, $view['waiters']['selected']['kpis']['sales']['value'], 1e-9);

        // It is a 422 for the waiter and only for the waiter: an unknown menu beside it is not an error.
        $response = $this->get(self::RANGE + ['menu' => (string) $nobodys, 'waiter' => '999999']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['waiter'], array_keys($this->json($response)['error']['fields']));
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

    /**
     * `waiter` is validated before the custom range is, so it is found first, and the page lists it last. The
     * order of the keys is part of the contract, which `assertSame` on `array_keys` (and not a key lookup) pins.
     */
    public function test_errors_come_back_in_page_order_whatever_order_they_were_found_in(): void
    {
        $body = $this->json($this->get(['period' => 'custom', 'waiter' => 'abc']));
        $this->assertSame(['from', 'to', 'waiter'], array_keys($body['error']['fields']));

        $body = $this->json($this->get(['period' => 'custom', 'from' => '2026-02-17', 'to' => '2026-02-16', 'waiter' => 'abc']));
        $this->assertSame(['to', 'waiter'], array_keys($body['error']['fields']));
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

        // The overview takes no waiter: the key is checked and then not used, and the payload does not claim the
        // figures are about her (`filters.waiter` is what the figures are about, and they are everybody's).
        $overview = $this->ok(self::RANGE + ['waiter' => (string) $maria->getId()]);
        $this->assertArrayNotHasKey('waiters', $overview);
        $this->assertEqualsWithDelta(100.0, $overview['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertNull($overview['filters']['waiter']);
        $this->assertSame($maria->getId(), $asked['selected']['id'], 'and on the per-waiter view it is the waiter');
        $this->assertSame($maria->getId(), $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $maria->getId()])['filters']['waiter']);
    }

    // ---------------------------------------------------------------- cancellations: who keyed the order

    /**
     * Two different things `json_encode` is well placed to conflate: `''` is an order whose waiter was deleted
     * from `users`, `null` is an order nobody keyed. Both halves in one fixture, with a third row that has a
     * name, so every row is told apart by what it carries.
     */
    public function test_a_cancellation_row_says_null_for_nobody_and_the_empty_string_for_a_deleted_waiter(): void
    {
        $gone = $this->waiter('Gone');
        $maria = $this->waiter('Maria');
        $this->seed('2026-02-16 12:00', 12.0, $gone, true, 2, null, ['cancellations' => 1, 'reason' => 'deleted waiter']);
        $this->seed('2026-02-16 13:00', 30.0, $maria, true, 2, null, ['cancellations' => 1, 'reason' => 'named waiter']);
        $this->seed('2026-02-16 14:00', 5.0, null, false, 0, null, ['cancellations' => 1, 'reason' => 'nobody keyed it']);
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE id = :id', ['id' => $gone->getId()]);
        $this->em->clear();

        $rows = $this->ok(self::RANGE)['overview']['cancellations']['rows'];
        $waiterOf = array_column($rows, 'waiter', 'reason');

        $this->assertCount(3, $rows);
        $this->assertSame('', $waiterOf['deleted waiter']);
        $this->assertNull($waiterOf['nobody keyed it']);
        $this->assertSame($maria->getFullName(), $waiterOf['named waiter']);
        // Raw JSON as well: `null` and `""` are different tokens on the wire.
        $raw = (string) $this->get(self::RANGE)->getBody();
        $this->assertStringContainsString('"waiter":null', $raw);
        $this->assertStringContainsString('"waiter":""', $raw);
    }

    // ---------------------------------------------------------------- the shape of each view

    public function test_each_view_publishes_exactly_these_blocks(): void
    {
        $maria = $this->waiter('Maria');
        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);

        $this->assertSame(
            ['kpis', 'hours', 'categories', 'waiters', 'cancellations', 'openTables'],
            array_keys($this->ok(self::RANGE)['overview'])
        );

        $waiters = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $maria->getId()])['waiters'];
        $this->assertSame(['list', 'team', 'selected'], array_keys($waiters));
        $this->assertSame(
            ['id', 'name', 'kpis', 'hours', 'pace', 'categories', 'cancellations', 'openTables'],
            array_keys($waiters['selected'])
        );
    }

    // ---------------------------------------------------------------- the open tables (live)

    /**
     * Four open tables, built so no two populations coincide: two of Maria's (so her filter keeps more than one),
     * one of Nikos's and one nobody keyed (so it excludes something, and `null` has a row to be on), each a
     * different age so the order is the longest-waiting first. The install has real open orders of its own, so
     * every assertion about the unfiltered block is about *these* rows, found by id.
     *
     * @return array{maria: User, nikos: User, ids: array<string, int>}
     */
    private function openFixture(): array
    {
        $maria = $this->waiter('Maria');
        $nikos = $this->waiter('Nikos');
        $ids = [
            'maria60' => $this->seedOpen($maria, 25.0, 2, 60)->getId(),
            'maria30' => $this->seedOpen($maria, 15.0, 1, 30)->getId(),
            'nikos45' => $this->seedOpen($nikos, 8.0, 3, 45)->getId(),
            'nobody10' => $this->seedOpen(null, 4.0, 1, 10)->getId(),
        ];

        return ['maria' => $maria, 'nikos' => $nikos, 'ids' => $ids];
    }

    /** @return array<int, array<string, mixed>> the block's rows keyed by order id, for the ids given */
    private function rowsById(array $block, array $ids): array
    {
        return array_intersect_key(array_column($block['rows'], null, 'id'), array_flip($ids));
    }

    public function test_the_overviews_open_tables_block_has_this_exact_shape(): void
    {
        $f = $this->openFixture();

        $block = $this->ok(self::RANGE)['overview']['openTables'];

        $this->assertSame(['count', 'total', 'guests', 'rows'], array_keys($block));
        $mine = $this->rowsById($block, $f['ids']);
        $this->assertCount(4, $mine, 'the four seeded open orders are in the block');
        foreach ($mine as $row) {
            $this->assertSame(['id', 'table', 'waiter', 'guests', 'minutes', 'total'], array_keys($row));
        }

        $row = $mine[$f['ids']['maria60']];
        $this->assertSame(2, $row['guests']);
        $this->assertEqualsWithDelta(25.0, $row['total'], 1e-9);
        $this->assertSame($f['maria']->getFullName(), $row['waiter']);
        $this->assertIsString($row['table']);
        $this->assertGreaterThanOrEqual(60, $row['minutes']);
        $this->assertLessThanOrEqual(61, $row['minutes']);

        // The headline is the sum of the rows beneath it, so the two cannot disagree on the screen.
        $this->assertSame(count($block['rows']), $block['count']);
        $this->assertSame(array_sum(array_column($block['rows'], 'guests')), $block['guests']);
        $this->assertEqualsWithDelta(array_sum(array_column($block['rows'], 'total')), $block['total'], 1e-6);
        $this->assertGreaterThanOrEqual(4, $block['count']);
    }

    public function test_an_open_order_nobody_keyed_has_a_null_waiter_and_a_deleted_waiters_has_an_empty_one(): void
    {
        $f = $this->openFixture();
        $gone = $this->waiter('Gone');
        $goneOrder = $this->seedOpen($gone, 6.0, 1, 20)->getId();
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE id = :id', ['id' => $gone->getId()]);
        $this->em->clear();

        $mine = $this->rowsById($this->ok(self::RANGE)['overview']['openTables'], [...$f['ids'], $goneOrder]);

        $this->assertNull($mine[$f['ids']['nobody10']]['waiter']);
        $this->assertSame('', $mine[$goneOrder]['waiter']);
        $this->assertSame($f['nikos']->getFullName(), $mine[$f['ids']['nikos45']]['waiter']);
    }

    /**
     * Live: nothing about the period or the menu filter reaches it. The same four rows, with the same figures, in a
     * range that holds orders, one that holds none, one before the pricing cutoff (which the service answers
     * without asking anything of its own), a relative period, and under a menu that excludes everything else.
     */
    public function test_the_open_tables_do_not_move_with_the_period_or_the_menu(): void
    {
        $f = $this->openFixture();
        // Period orders in a second menu, so the menu filter below has something to exclude and is not a no-op.
        $this->seed('2026-02-16 12:00', 10.0, $f['maria'], true, 2);
        $other = $this->otherMenuItem();
        $this->seed('2026-02-16 13:00', 40.0, $f['maria'], true, 2, $other);
        $otherMenu = (string) $other->getMenuSection()->getMenu()->getId();

        $without = static function (array $rows): array {
            return array_map(static function (array $row): array {
                unset($row['minutes']);

                return $row;
            }, $rows);
        };
        $expected = $without($this->rowsById($this->ok(self::RANGE)['overview']['openTables'], $f['ids']));
        $this->assertCount(4, $expected);

        foreach ([
            'empty range' => ['period' => 'custom', 'from' => '2026-02-21', 'to' => '2026-02-22'],
            'before the cutoff' => ['period' => 'custom', 'from' => '2023-08-01', 'to' => '2023-08-31'],
            'yesterday' => ['period' => 'yesterday'],
            'a menu that excludes the rest' => self::RANGE + ['menu' => $otherMenu],
        ] as $label => $query) {
            $block = $this->ok($query)['overview']['openTables'];
            $this->assertSame($expected, $without($this->rowsById($block, $f['ids'])), $label);
        }

        // And the filter really did exclude something, so the line above is not vacuous.
        $this->assertEqualsWithDelta(40.0, $this->ok(self::RANGE + ['menu' => $otherMenu])['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertEqualsWithDelta(50.0, $this->ok(self::RANGE)['overview']['kpis']['sales']['value'], 1e-9);
    }

    public function test_the_selected_waiters_open_tables_are_theirs_alone_and_live_too(): void
    {
        $f = $this->openFixture();
        $this->seed('2026-02-16 12:00', 10.0, $f['maria'], true, 2);
        $other = $this->otherMenuItem();
        $this->seed('2026-02-16 13:00', 40.0, $f['maria'], true, 2, $other);
        $otherMenu = (string) $other->getMenuSection()->getMenu()->getId();

        $block = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $f['maria']->getId()])['waiters']['selected']['openTables'];

        $this->assertSame(['count', 'total', 'guests', 'rows'], array_keys($block));
        $this->assertSame(2, $block['count'], 'her two tables, not the four');
        $this->assertEqualsWithDelta(40.0, $block['total'], 1e-9);
        $this->assertSame(3, $block['guests']);
        // Longest-waiting first, and nobody else's table among them.
        $this->assertSame([$f['ids']['maria60'], $f['ids']['maria30']], array_column($block['rows'], 'id'));
        $this->assertSame([$f['maria']->getFullName()], array_unique(array_column($block['rows'], 'waiter')));
        foreach ($block['rows'] as $row) {
            $this->assertSame(['id', 'table', 'waiter', 'guests', 'minutes', 'total'], array_keys($row));
        }

        // The other waiter's and the unkeyed one's are each their own, not hers.
        $nikos = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $f['nikos']->getId()])['waiters']['selected']['openTables'];
        $this->assertSame([$f['ids']['nikos45']], array_column($nikos['rows'], 'id'));
        $this->assertSame(1, $nikos['count']);

        // Live: the period and the menu do not move her block.
        $ids = static fn(array $b): array => array_column($b['rows'], 'id');
        foreach ([
            'empty range' => ['period' => 'custom', 'from' => '2026-02-21', 'to' => '2026-02-22'],
            'before the cutoff' => ['period' => 'custom', 'from' => '2023-08-01', 'to' => '2023-08-31'],
            'a menu that excludes the rest' => self::RANGE + ['menu' => $otherMenu],
        ] as $label => $query) {
            $again = $this->ok($query + ['view' => 'waiters', 'waiter' => (string) $f['maria']->getId()])['waiters']['selected']['openTables'];
            $this->assertSame($ids($block), $ids($again), $label);
            $this->assertSame(2, $again['count'], $label);
        }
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
            ['period', 'start', 'end', 'comparisonStart', 'comparisonEnd', 'label', 'comparisonLabel', 'truncatedAt',
                'reportable', 'formatChangedAt'],
            array_keys($custom)
        );

        // The era boundary travels with every answer, including the unreportable one, because that is the answer
        // whose copy has to name the year. `truncatedAt` is null there, so it could not have served.
        $this->assertSame('2024-01-01', $custom['formatChangedAt']);
        $before = $this->ok(['period' => 'custom', 'from' => '2023-05-05', 'to' => '2023-06-05'])['period'];
        $this->assertFalse($before['reportable']);
        $this->assertNull($before['truncatedAt']);
        $this->assertSame('2024-01-01', $before['formatChangedAt']);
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
     * Seven statements for the overview, six for the per-waiter view, and one more where a waiter and/or a menu was
     * asked for -- a single statement however many of the two, because the existence check is two `EXISTS` columns
     * in one SELECT -- whatever the period holds. `QueryLog::selects()` would answer 0: the aggregates start with
     * `WITH`, so the statements are counted, not the SELECTs.
     */
    public function test_the_payload_costs_a_fixed_number_of_queries_whatever_the_period_holds(): void
    {
        $waiters = [$this->waiter('Maria'), $this->waiter('Nikos'), $this->waiter('Eleni')];
        $second = $this->otherMenuItem();
        $menu = (string) $second->getMenuSection()->getMenu()->getId();
        $this->seed('2026-02-16 12:00', 10.0, $waiters[0], true, 2, null, ['cancellations' => 1]);

        $queries = function () use ($waiters, $menu): array {
            $asked = ['waiter' => (string) $waiters[0]->getId()];

            return [
                'overview' => $this->countedStatements(self::RANGE),
                'waiters' => $this->countedStatements(self::RANGE + ['view' => 'waiters']),
                'asked' => $this->countedStatements(self::RANGE + ['view' => 'waiters'] + $asked),
                'overview+menu' => $this->countedStatements(self::RANGE + ['menu' => $menu]),
                'overview+waiter' => $this->countedStatements(self::RANGE + $asked),
                'overview+both' => $this->countedStatements(self::RANGE + ['menu' => $menu] + $asked),
                'waiters+both' => $this->countedStatements(self::RANGE + ['view' => 'waiters', 'menu' => $menu] + $asked),
                'unknown menu' => $this->countedStatements(self::RANGE + ['menu' => '999999999']),
            ];
        };
        $expected = [
            'overview' => 7, 'waiters' => 6, 'asked' => 7,
            'overview+menu' => 8, 'overview+waiter' => 8, 'overview+both' => 8, 'waiters+both' => 7,
            'unknown menu' => 8,
        ];

        $small = $queries();

        for ($i = 0; $i < 49; $i++) {
            $this->seed('2026-02-17 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00', 3.5, $waiters[$i % 3], true, 2,
                $i % 2 === 0 ? $second : null, ['cancellations' => 1, 'reason' => 'reason ' . $i]);
        }

        $large = $queries();

        $count = static fn(QueryLog $log): int => count($log->sql);
        $this->assertSame($expected, array_map($count, $small), 'five orders: ' . $this->dumpAll($small));
        $this->assertSame($expected, array_map($count, $large), 'fifty orders: ' . $this->dumpAll($large));
    }

    // ---------------------------------------------------------------- the CSV export

    /** The header row, which is Greek: a literal in the action, as every user-visible string is. */
    private const EXPORT_DELIMITER = ';';

    private const EXPORT_HEADER = ['Αρ. παραγγελίας', 'Ώρα', 'Τραπέζι', 'Σερβιτόρος', 'Ενήλικες', 'Ανήλικοι', 'Είδη', 'Σύνολο'];

    /**
     * Every population the export has to tell apart, seeded out of chronological order so the sort is a thing the
     * statement did and not a thing the insert order happened to give:
     *
     *  - a named waiter whose name needs quoting (a comma and a double quote), a deleted one (`#id`), one nobody
     *    keyed (empty), and a second named waiter, so a waiter filter has somebody to exclude;
     *  - two menus, with the second menu's order owned by the second waiter, so a menu filter excludes orders
     *    that a waiter filter would keep and the reverse;
     *  - two take-away orders, one nobody keyed and one with a waiter: "no table" and "no waiter" are different
     *    populations (the real data holds thousands of the second and one of the first), and a fixture with
     *    only the first cannot tell a table cell keyed off the table from one keyed off the waiter;
     *  - an order of several lines and quantities (items is a sum of quantities, not a row
     *    count), an order on the far side of midnight (the time column carries the date), and one outside the
     *    window altogether.
     *
     * @return array{maria: User, nikos: User, sofia: User, gone: int, menuA: int, menuB: int, ids: array<string, int>}
     */
    private function exportFixture(): array
    {
        $maria = $this->waiter('Maria, "Mimi"');
        $nikos = $this->waiter('Nikos');
        $gone = $this->waiter('Gone');
        $sofia = $this->waiter('Sofia');
        $other = $this->otherMenuItem();

        // Seeded newest first.
        $late = $this->seed('2026-02-18 01:30', 7.0, $nikos, true, 1, $other);
        $takeOutWaiter = $this->seed('2026-02-17 10:00', 6.0, $sofia, false, 1);
        $takeOutNobody = $this->seed('2026-02-16 15:00', 4.5, null, false, 3);
        $deleted = $this->seed('2026-02-16 13:00', 12.0, $gone, true, 2);
        $many = $this->seed('2026-02-16 12:00', 5.0, $maria, true, 2);
        $many->getOrderEntries()[0]->setQuantity(2);
        $many->setMinors(1);
        $this->addLine($many, 2.0, 3);
        // Outside the window: before 05:00 on the 16th, and after 02:00 on the 18th.
        $this->seed('2026-02-16 04:00', 99.0, $maria, true, 2);
        $this->seed('2026-02-18 03:00', 98.0, $maria, true, 2);
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE id = :id', ['id' => $gone->getId()]);
        $this->em->clear();

        return [
            'maria' => $maria,
            'nikos' => $nikos,
            'gone' => $gone->getId(),
            'menuA' => $many->getOrderEntries()[0]->getMenuItem()->getMenuSection()->getMenu()->getId(),
            'menuB' => $late->getOrderEntries()[0]->getMenuItem()->getMenuSection()->getMenu()->getId(),
            'sofia' => $sofia,
            'ids' => [
                'many' => $many->getId(),
                'deleted' => $deleted->getId(),
                'takeOutNobody' => $takeOutNobody->getId(),
                'takeOutWaiter' => $takeOutWaiter->getId(),
                'late' => $late->getId(),
            ],
        ];
    }

    /**
     * The table the body encodes, header row included.
     *
     * The number of orders is a required argument and is asserted FIRST, on its own, before a single row's
     * contents can be compared by anything: a window predicate lost in a refactor would otherwise hand PHPUnit's
     * differ 47,757 rows to compare against 4, which hangs the suite instead of naming the defect. Counted here,
     * the same leak reds in under a second with "expected 4 rows, got 47757".
     *
     * @return list<list<string>>
     */
    private function csvRows(ResponseInterface $response, int $orders): array
    {
        $body = (string) $response->getBody();
        $this->assertSame("\xEF\xBB\xBF", substr($body, 0, 3), 'a UTF-8 BOM, or Greek is mojibake in Excel');
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, substr($body, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, self::EXPORT_DELIMITER, '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        $this->assertSame($orders, count($rows) - 1, 'expected ' . $orders . ' rows, got ' . (count($rows) - 1));

        return $rows;
    }

    public function test_the_export_is_one_row_per_order_with_every_column_and_every_kind_of_waiter(): void
    {
        $f = $this->exportFixture();
        $response = $this->export(self::RANGE);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $mariaName = $f['maria']->getFullName();
        $ids = array_map('strval', $f['ids']);
        $this->assertSame([
            self::EXPORT_HEADER,
            // Two lines, quantities 2 and 3: items is 5, not 2; the total is 2 * 5.00 + 3 * 2.00.
            [$ids['many'], '2026-02-16 12:00', $this->tableName(), $mariaName, '2', '1', '5', '16,00'],
            // The deleted waiter is written #id, so it is not the blank of an order nobody keyed.
            [$ids['deleted'], '2026-02-16 13:00', $this->tableName(), '#' . $f['gone'], '2', '0', '1', '12,00'],
            // Nobody keyed it and there is no table: an empty waiter, and the legacy page's word for take-away.
            [$ids['takeOutNobody'], '2026-02-16 15:00', 'Take Out', '', '3', '0', '1', '4,50'],
            // Take-away with a waiter: the table cell is "no table", whoever took the order.
            [$ids['takeOutWaiter'], '2026-02-17 10:00', 'Take Out', $f['sofia']->getFullName(), '1', '0', '1', '6,00'],
            // Past midnight: the date is the calendar date in Athens, not the trading day's.
            [$ids['late'], '2026-02-18 01:30', $this->tableName(), $f['nikos']->getFullName(), '1', '0', '1', '7,00'],
        ], $this->csvRows($response, 5));
        $this->assertStringContainsString('"' . str_replace('"', '""', $mariaName) . '"', (string) $response->getBody(), 'the comma and quote are escaped, not split');
    }

    /**
     * The delimiter is `;` and the decimal separator `,`, as a Greek-locale Excel has them (see the action's
     * docblock): pinned on the raw bytes, because a parser told to expect `;` would also read a comma file back
     * as one column per row and call that a pass.
     */
    public function test_the_delimiter_is_a_semicolon_and_money_has_a_decimal_comma(): void
    {
        $this->seed('2026-02-16 12:00', 8.0, $this->waiter('Maria'), true, 2);
        $this->seed('2026-02-16 13:00', 16.0, null, true, 2);
        $lines = explode("\r\n", substr((string) $this->export(self::RANGE)->getBody(), 3));

        $this->assertSame(implode(';', self::EXPORT_HEADER), $lines[0], 'the header row is split by semicolons');
        $this->assertSame('', $lines[3], 'two orders, each line CRLF-terminated');
        foreach ([1 => '8,00', 2 => '16,00'] as $line => $money) {
            $this->assertStringEndsWith(';' . $money, $lines[$line]);
            $this->assertCount(8, explode(';', $lines[$line]), 'eight columns, and the decimal comma splits nothing');
            $this->assertStringNotContainsString('.', explode(';', $lines[$line], 3)[2], 'no decimal point after the time');
        }
    }

    /** A semicolon in a name is the delimiter, so it is quoted; a bare comma is not the delimiter, so it is not. */
    public function test_a_field_holding_the_delimiter_is_quoted_and_one_holding_only_a_comma_is_not(): void
    {
        $this->seed('2026-02-16 12:00', 5.0, $this->waiter('Maria; Mimi'), true, 2);
        $this->seed('2026-02-16 13:00', 5.0, $this->waiter('Nikos, Jr'), true, 2);
        $body = (string) $this->export(self::RANGE)->getBody();

        $this->assertMatchesRegularExpression('/;"Maria; Mimi [0-9a-f]{6}";/', $body);
        $this->assertMatchesRegularExpression('/;Nikos, Jr [0-9a-f]{6};/', $body);
        $rows = $this->csvRows($this->export(self::RANGE), 2);
        $this->assertSame(8, count($rows[1]));
        $this->assertSame(8, count($rows[2]));
    }

    /**
     * A value beginning `=`, `+`, `-` or `@` is a formula to Excel, so in the two staff-entered columns it is
     * written with a leading `'`, and in nothing else: a value that merely contains the character is untouched.
     *
     * @return array<string, array{string}>
     */
    public static function formulaLeaders(): array
    {
        return ['equals' => ['='], 'plus' => ['+'], 'minus' => ['-'], 'at' => ['@']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formulaLeaders')]
    public function test_a_table_or_waiter_name_that_starts_like_a_formula_is_written_as_text(string $leader): void
    {
        $waiter = $this->waiter($leader . 'SUM(A1)');
        $this->table()->setName($leader . 'T1');
        $this->seed('2026-02-16 12:00', 5.0, $waiter, true, 2);
        $this->em->flush();
        $this->em->clear();

        $row = $this->csvRows($this->export(self::RANGE), 1)[1];
        $this->assertSame("'" . $leader . 'T1', $row[2], 'the table');
        $this->assertSame("'" . $leader . 'SUM(A1) ' . substr($waiter->getFullName(), -6), $row[3], 'the waiter');
    }

    public function test_a_name_that_only_contains_a_formula_character_is_left_alone(): void
    {
        $this->table()->setName('T=1+2-@');
        $this->seed('2026-02-16 12:00', 5.0, $this->waiter('Ann-Marie @home'), true, 2);
        $this->em->flush();
        $this->em->clear();

        $row = $this->csvRows($this->export(self::RANGE), 1)[1];
        $this->assertSame('T=1+2-@', $row[2]);
        $this->assertStringStartsWith('Ann-Marie @home ', $row[3]);
        $this->assertSame('5,00', $row[7], 'a number is never quoted as text');
    }

    /**
     * `created_at` comes back in whatever zone the connection's session is in, and nothing in the export may depend
     * on which: the time is Athens's wall clock, always. The session is set to UTC for this one transaction, where
     * a column read raw would say 10:00 for the noon order.
     */
    public function test_the_time_column_is_athens_whatever_zone_the_session_is_in(): void
    {
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Maria'), true, 2);
        $this->em->getConnection()->executeStatement("SET LOCAL TIME ZONE 'UTC'");

        $this->assertSame('2026-02-16 12:00', $this->csvRows($this->export(self::RANGE), 1)[1][1]);
    }

    /**
     * Athens is the application's decision (`ReportPeriod::TIMEZONE`) and not whatever `date.timezone` the host has:
     * nothing in the application sets PHP's default, so on a host that says UTC, an action that built its "now"
     * from the default would open every trading day at 05:00 UTC and write every time cell two or three hours
     * early. The orders are seeded with an explicit zone, so only the code under test reads the default; the
     * 06:00 order is inside the Athens window and outside the UTC one.
     */
    public function test_the_export_is_athens_when_phps_default_zone_is_utc(): void
    {
        $this->seed('2026-02-16 06:00', 3.0, $this->waiter('Maria'), true, 2);
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Nikos'), true, 2);

        $before = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $response = $this->export(self::RANGE);
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame(['2026-02-16 06:00', '2026-02-16 12:00'], array_column(array_slice($this->csvRows($response, 2), 1), 1));
    }

    /** The same decision for the report itself, which shares the line: the window opens at 05:00 Athens. */
    public function test_the_report_window_is_athens_when_phps_default_zone_is_utc(): void
    {
        $this->seed('2026-02-16 06:00', 3.0, $this->waiter('Maria'), true, 2);

        $before = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $payload = $this->ok(self::RANGE);
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame('2026-02-16T05:00:00+02:00', $payload['period']['start']);
        $this->assertEqualsWithDelta(3.0, $payload['overview']['kpis']['sales']['value'], 1e-9);
    }

    public function test_a_deleted_waiter_is_a_hash_id_and_an_unkeyed_order_is_an_empty_cell_in_one_export(): void
    {
        $f = $this->exportFixture();
        $waiters = array_column(array_slice($this->csvRows($this->export(self::RANGE), 5), 1), 3);

        $this->assertContains('#' . $f['gone'], $waiters);
        $this->assertContains('', $waiters);
        $this->assertNotContains('#', $waiters);
        $this->assertCount(1, array_keys($waiters, ''), 'exactly the unkeyed order is empty');
    }

    public function test_the_export_answers_csv_with_a_bom_and_a_filename_carrying_the_period(): void
    {
        $this->exportFixture();
        $response = $this->export(self::RANGE);

        $this->assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="orders-2026-02-16_2026-02-17.csv"', $response->getHeaderLine('Content-Disposition'));
        $this->assertSame("\xEF\xBB\xBF", substr((string) $response->getBody(), 0, 3));

        $oneDay = $this->export(['period' => 'custom', 'from' => '2026-02-16', 'to' => '2026-02-16']);
        $this->assertSame('attachment; filename="orders-2026-02-16.csv"', $oneDay->getHeaderLine('Content-Disposition'));
    }

    /**
     * A range that starts before the format change is clipped to 2024-01-01 00:00, which is the tail of
     * 2023-12-31's trading day. The name was built from the clipped start's calendar date and read
     * `orders-2024-01-01_2023-12-31.csv`, backwards, beside a label that reads "20 - 31 Dec 2023". The first day is
     * the clipped start's trading day, so a name can never read backwards.
     */
    public function test_a_clipped_range_is_named_forwards(): void
    {
        $clippedToOneDay = $this->export(['period' => 'custom', 'from' => '2023-12-20', 'to' => '2023-12-31']);
        $this->assertSame('attachment; filename="orders-2023-12-31.csv"', $clippedToOneDay->getHeaderLine('Content-Disposition'));

        $straddling = $this->export(['period' => 'custom', 'from' => '2023-12-20', 'to' => '2024-01-03']);
        $this->assertSame('attachment; filename="orders-2023-12-31_2024-01-03.csv"', $straddling->getHeaderLine('Content-Disposition'));

        // An unclipped start is its own trading day, as it always was.
        $inside = $this->export(['period' => 'custom', 'from' => '2024-01-02', 'to' => '2024-01-03']);
        $this->assertSame('attachment; filename="orders-2024-01-02_2024-01-03.csv"', $inside->getHeaderLine('Content-Disposition'));
    }

    public function test_the_menu_filter_keeps_only_orders_with_a_line_in_that_menu(): void
    {
        $f = $this->exportFixture();
        $times = static fn(array $rows): array => array_column(array_slice($rows, 1), 1);

        $this->assertSame(['2026-02-18 01:30'], $times($this->csvRows($this->export(self::RANGE + ['menu' => (string) $f['menuB']]), 1)));
        $this->assertSame(
            ['2026-02-16 12:00', '2026-02-16 13:00', '2026-02-16 15:00', '2026-02-17 10:00'],
            $times($this->csvRows($this->export(self::RANGE + ['menu' => (string) $f['menuA']]), 4))
        );
    }

    public function test_the_waiter_filter_keeps_only_that_waiters_orders_and_a_deleted_one_still_filters(): void
    {
        $f = $this->exportFixture();
        $times = static fn(array $rows): array => array_column(array_slice($rows, 1), 1);

        $waiters = self::RANGE + ['view' => 'waiters'];

        $this->assertSame(['2026-02-16 12:00'], $times($this->csvRows($this->export($waiters + ['waiter' => (string) $f['maria']->getId()]), 1)));
        $this->assertSame(['2026-02-18 01:30'], $times($this->csvRows($this->export($waiters + ['waiter' => (string) $f['nikos']->getId()]), 1)));
        $gone = $this->csvRows($this->export($waiters + ['waiter' => (string) $f['gone']]), 1);
        $this->assertSame(['2026-02-16 13:00'], $times($gone));
        $this->assertSame('#' . $f['gone'], $gone[1][3]);
        // Both filters together intersect: Nikos has no order in menu A.
        $this->assertSame(
            [self::EXPORT_HEADER],
            $this->csvRows($this->export($waiters + ['waiter' => (string) $f['nikos']->getId(), 'menu' => (string) $f['menuA']]), 0)
        );
    }

    /**
     * The export and the overview beside it must be the same orders (spec 1.3). `waiter` means something on the
     * per-waiter view only, and the overview ignores it, so the export must too: a hand-typed
     * `?view=overview&waiter=N` exported one waiter's orders under an overview that reported everybody's.
     * The default view is the overview, so a bare `?waiter=N` is the same question.
     */
    public function test_a_waiter_on_the_overview_exports_everybody_as_the_overview_reports_everybody(): void
    {
        $f = $this->exportFixture();
        $maria = (string) $f['maria']->getId();

        foreach ([['view' => 'overview'], []] as $view) {
            $rows = $this->csvRows($this->export(self::RANGE + $view + ['waiter' => $maria]), 5);
            $this->assertCount(6, $rows, 'header and all five orders');
        }
        // The same question, answered by the overview, is everybody's: the two agree on the money, to the cent.
        $overview = $this->ok(self::RANGE + ['view' => 'overview', 'waiter' => $maria])['overview']['kpis']['sales']['value'];
        $exported = array_sum(array_map(
            static fn(array $row): float => (float) str_replace(',', '.', $row[7]),
            array_slice($this->csvRows($this->export(self::RANGE + ['view' => 'overview', 'waiter' => $maria]), 5), 1)
        ));
        $this->assertEqualsWithDelta($overview, $exported, 1e-9);
        // The waiter is still checked on the overview, as the endpoint does: a typo is a 422 whatever the view.
        $this->assertSame(422, $this->export(self::RANGE + ['view' => 'overview', 'waiter' => '999999'])->getStatusCode());
        // And on the per-waiter view it is the one person's orders, which is what that screen shows.
        $this->csvRows($this->export(self::RANGE + ['view' => 'waiters', 'waiter' => $maria]), 1);
    }

    public function test_an_unknown_menu_is_every_menu_and_an_unknown_waiter_is_a_422(): void
    {
        $f = $this->exportFixture();
        $nobodys = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000 FROM menus');

        $this->assertCount(6, $this->csvRows($this->export(self::RANGE + ['menu' => (string) $nobodys]), 5), 'header and all five orders');

        $refused = $this->export(self::RANGE + ['waiter' => '999999', 'menu' => (string) $f['menuA']]);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('application/json', $refused->getHeaderLine('Content-Type'));
        $this->assertSame(['waiter'], array_keys($this->json($refused)['error']['fields']));
        $this->assertStringNotContainsString("\xEF\xBB\xBF", (string) $refused->getBody());

        $badDate = $this->export(['period' => 'custom', 'from' => 'soon', 'to' => '2026-02-17']);
        $this->assertSame(422, $badDate->getStatusCode());
        $this->assertSame(['from'], array_keys($this->json($badDate)['error']['fields']));
    }

    public function test_a_period_before_the_cutoff_exports_the_header_row_and_nothing_else(): void
    {
        $this->seed('2023-08-15 12:00', 99.0, $this->waiter('Old'), true, 2);
        $response = $this->export(['period' => 'custom', 'from' => '2023-08-01', 'to' => '2023-08-31']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([self::EXPORT_HEADER], $this->csvRows($response, 0));
        $this->assertSame('attachment; filename="orders-2023-08-01_2023-08-31.csv"', $response->getHeaderLine('Content-Disposition'));
    }

    public function test_a_period_with_no_orders_exports_the_header_row_and_nothing_else(): void
    {
        $this->assertSame([self::EXPORT_HEADER], $this->csvRows($this->export(self::RANGE), 0));
    }

    /** The export's money is the one expression: a row's total is what the entity prices the order at. */
    public function test_an_exported_total_is_what_the_order_entity_prices_it_at(): void
    {
        $maria = $this->waiter('Maria');
        $order = $this->seed('2026-02-16 12:00', 8.3, $maria, true, 2);
        $entry = $order->getOrderEntries()[0];
        $entry->setQuantity(3);
        $entry->setWeight(750);
        $entry->setDiscount(0.35);
        $this->em->flush();
        $expected = number_format($order->getPrice(), 2, ',', '');
        $this->assertNotSame('24,90', $expected, 'precondition: weight and discount move the money');
        $this->em->clear();

        $rows = $this->csvRows($this->export(self::RANGE), 1);
        $this->assertSame($expected, $rows[1][7]);
    }

    /**
     * One statement for the rows, plus the one existence check when a waiter and/or a menu was asked for -- however
     * many orders the period holds. A pre-cutoff period asks no question of the rows at all.
     */
    public function test_the_export_costs_a_fixed_number_of_statements_whatever_the_period_holds(): void
    {
        $maria = $this->waiter('Maria');
        $menu = (string) $this->otherMenuItem()->getMenuSection()->getMenu()->getId();
        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2);

        $counted = function () use ($maria, $menu): array {
            $counts = [];
            foreach ([
                'plain' => self::RANGE,
                'waiter' => self::RANGE + ['waiter' => (string) $maria->getId()],
                'menu' => self::RANGE + ['menu' => $menu],
                'both' => self::RANGE + ['waiter' => (string) $maria->getId(), 'menu' => $menu],
                'unknown menu' => self::RANGE + ['menu' => '999999999'],
                'pre-cutoff' => ['period' => 'custom', 'from' => '2023-08-01', 'to' => '2023-08-31'],
            ] as $name => $query) {
                $log = new QueryLog($this->em);
                $connection = $log->em()->getConnection();
                $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/reports/export')->withQueryParams($query);
                $response = (new ExportReport(new ReportService($connection), $connection))($request, new Response());
                $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
                $counts[$name] = count($log->sql);
            }

            return $counts;
        };
        $expected = ['plain' => 1, 'waiter' => 2, 'menu' => 2, 'both' => 2, 'unknown menu' => 2, 'pre-cutoff' => 0];

        $small = $counted();
        for ($i = 0; $i < 49; $i++) {
            $this->seed('2026-02-17 ' . (10 + intdiv($i, 4)) . ':' . (10 + $i % 4) . ':00', 3.5, $maria, true, 2);
        }
        $large = $counted();

        $this->assertSame($expected, $small, 'one order');
        $this->assertSame($expected, $large, 'fifty orders');
        $this->assertCount(51, $this->csvRows($this->export(self::RANGE), 50));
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

    /** The fixed sub-path comes before any `{id}` route in the group, so a later `/api/reports/{id}` cannot shadow it. */
    public function test_the_export_route_is_registered_in_the_admin_group_before_any_parameterised_report_route(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $position = null;
        $firstParameterised = null;
        foreach (array_values($app->getRouteCollector()->getRoutes()) as $i => $route) {
            $pattern = $route->getPattern();
            if ($pattern === '/admin/api/reports/export' && in_array('GET', $route->getMethods(), true)) {
                $this->assertSame(ExportReport::class, $route->getCallable());
                $position = $i;
            }
            if (str_starts_with($pattern, '/admin/api/reports/{') && $firstParameterised === null) {
                $firstParameterised = $i;
            }
        }
        $this->assertNotNull($position, 'GET /admin/api/reports/export is registered');
        $this->assertTrue($firstParameterised === null || $position < $firstParameterised);
    }

    public function test_the_container_builds_the_action(): void
    {
        $this->assertInstanceOf(ListReport::class, $this->container->get(ListReport::class));
        $this->assertInstanceOf(ExportReport::class, $this->container->get(ExportReport::class));
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, string> $query */
    private function get(array $query, ?ListReport $action = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/reports')->withQueryParams($query);

        return ($action ?? $this->container->get(ListReport::class))($request, new Response());
    }

    /** @param array<string, string> $query */
    private function export(array $query, ?ExportReport $action = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/reports/export')->withQueryParams($query);

        return ($action ?? $this->container->get(ExportReport::class))($request, new Response());
    }

    /** One more line on a seeded order. */
    private function addLine(Order $order, float $unit, int $quantity): OrderEntry
    {
        $entry = new OrderEntry();
        $entry->setOrder($order);
        $entry->setMenuItem($this->food());
        $entry->setMenuItemPrice($unit);
        $entry->setQuantity($quantity);
        $entry->setWeight(null);
        $entry->setDiscount(0.0);
        $entry->setDiscountReason(null);
        $entry->setNotes('');
        $entry->setFamily(1);
        $entry->setTiming(1);
        $entry->setIsPaid(true);
        $entry->setOrderEntryGroup(null);
        $entry->setOrderEntryExtras([]);
        $entry->setOrderEntryCancellations([]);
        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }

    /** The one table every seeded order that has a table sits at. */
    private function tableName(): string
    {
        return $this->table()->getName();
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
        $action = new ListReport(new ReportService($log->em()->getConnection()), $log->em()->getConnection());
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

    /**
     * An order that is open right now: created `$minutesAgo` minutes before the real clock, because the open
     * tables are live and the service measures their age to the database's.
     */
    private function seedOpen(?User $waiter, float $unit, int $adults, int $minutesAgo): Order
    {
        $at = (new DateTimeImmutable("-{$minutesAgo} minutes", new DateTimeZone('Europe/Athens')))->format('Y-m-d H:i:s');
        $order = $this->seed($at, $unit, $waiter, true, $adults);
        $order->setStatus('OPEN');
        $order->setPaidAt(null);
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
