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
            ['kpis', 'hours', 'categories', 'waiters', 'cancellations', 'openTables', 'vat'],
            array_keys($this->ok(self::RANGE)['overview'])
        );

        $waiters = $this->ok(self::RANGE + ['view' => 'waiters', 'waiter' => (string) $maria->getId()])['waiters'];
        $this->assertSame(['list', 'team', 'selected'], array_keys($waiters));
        $this->assertSame(
            ['id', 'name', 'kpis', 'hours', 'pace', 'categories', 'cancellations', 'openTables'],
            array_keys($waiters['selected'])
        );
    }

    // ---------------------------------------------------------------- VAT

    /** An item of the test's own section that names a VAT rate (or none). */
    private function itemAt(?\Domain\Entities\VatRate $rate, string $name): MenuItem
    {
        $this->food();
        $item = MenuEntitiesTest::makeItem($this->em, $this->section, $name . ' ' . bin2hex(random_bytes(3)));
        $item->setVatRate($rate);
        $this->em->flush();

        return $item;
    }

    private function rate(string $name, float $percent, int $position): \Domain\Entities\VatRate
    {
        $rate = new \Domain\Entities\VatRate($name . ' ' . bin2hex(random_bytes(3)), $percent, $position);
        $this->em->persist($rate);
        $this->em->flush();

        return $rate;
    }

    public function test_the_vat_section_splits_each_rates_sales_into_net_and_vat_and_reconciles_with_the_categories(): void
    {
        $maria = $this->waiter('Maria');
        // Positions are far past any real rate's, and reversed against creation, to pin the owner's order.
        $food = $this->rate('Food', 13, 9002);
        $drinks = $this->rate('Drinks', 24, 9001);
        $steak = $this->itemAt($food, 'Steak');
        $soup = $this->itemAt($food, 'Soup');
        $wine = $this->itemAt($drinks, 'Wine');
        $bread = $this->itemAt(null, 'Bread');
        $olives = $this->itemAt(null, 'Olives');

        $this->seed('2026-02-16 12:00', 100.0, $maria, true, 2, $steak);
        $this->seed('2026-02-16 13:00', 13.0, $maria, true, 2, $soup);
        $this->seed('2026-02-16 14:00', 62.0, $maria, true, 2, $wine);
        $this->seed('2026-02-17 01:00', 62.0, null, false, 0, $wine);
        $this->seed('2026-02-16 15:00', 30.0, $maria, true, 2, $bread);
        $this->seed('2026-02-16 16:00', 20.0, $maria, true, 2, $olives);
        $this->seed('2026-02-16 17:00', 20.0, $maria, true, 2, $olives);

        $overview = $this->ok(self::RANGE)['overview'];
        $vat = $overview['vat'];

        $this->assertSame(['rows', 'totals', 'unrated'], array_keys($vat));
        $this->assertSame([$drinks->getId(), $food->getId()], array_column($vat['rows'], 'id'), 'the owner\'s order, not the money\'s');
        $this->assertSame(['id', 'name', 'rate', 'gross', 'net', 'vat'], array_keys($vat['rows'][0]));
        $this->assertSame($drinks->getName(), $vat['rows'][0]['name']);
        $this->assertEquals(
            [[24.0, 124.0, 100.0, 24.0], [13.0, 113.0, 100.0, 13.0]],
            array_map(fn(array $r) => [$r['rate'], $r['gross'], $r['net'], $r['vat']], $vat['rows'])
        );
        $this->assertEquals(['gross' => 237.0, 'net' => 200.0, 'vat' => 37.0], $vat['totals']);
        $this->assertEquals(['gross' => 70.0, 'items' => 2], $vat['unrated'], 'sold with no rate: said apart, never as 0%');

        // Every line is under a rate or under none, so the two add up to what the categories panel totals.
        $this->assertEqualsWithDelta(
            array_sum(array_column($overview['categories'], 'sales')),
            $vat['totals']['gross'] + $vat['unrated']['gross'],
            0.0001
        );
    }

    public function test_vat_is_rounded_to_the_cent_per_rate_and_leaves_out_cancelled_orders_and_other_menus(): void
    {
        $maria = $this->waiter('Maria');
        $food = $this->rate('Food', 13, 9001);
        $steak = $this->itemAt($food, 'Steak');
        $elsewhere = $this->otherMenuItem();
        $elsewhere->setVatRate($this->rate('Elsewhere', 24, 9002));
        $this->em->flush();

        $this->seed('2026-02-16 12:00', 10.0, $maria, true, 2, $steak);
        $this->seed('2026-02-16 13:00', 12.4, $maria, true, 2, $elsewhere);
        $voided = $this->seed('2026-02-16 14:00', 500.0, $maria, true, 2, $steak);
        $voided->cancel(new DateTimeImmutable('2026-02-16 14:05', new DateTimeZone('Europe/Athens')));
        $this->em->flush();

        $all = $this->ok(self::RANGE)['overview']['vat'];
        // 10.00 at 13% is 8.8496 net: 8.85 and 1.15, which add back to the 10.00.
        $this->assertEquals([[10.0, 8.85, 1.15], [12.4, 10.0, 2.4]], array_map(fn(array $r) => [$r['gross'], $r['net'], $r['vat']], $all['rows']));
        $this->assertEquals(['gross' => 22.4, 'net' => 18.85, 'vat' => 3.55], $all['totals']);
        $this->assertEquals(['gross' => 0.0, 'items' => 0], $all['unrated']);

        $menu = (string) $this->section->getMenu()->getId();
        $one = $this->ok(self::RANGE + ['menu' => $menu])['overview']['vat'];
        $this->assertSame([$food->getId()], array_column($one['rows'], 'id'), 'the other menu\'s order is out');
        $this->assertEquals(['gross' => 10.0, 'net' => 8.85, 'vat' => 1.15], $one['totals']);
    }

    public function test_an_order_line_keeps_the_vat_it_was_sold_at(): void
    {
        $food = $this->rate('Food', 13, 9001);
        $steak = $this->itemAt($food, 'Steak');
        $bread = $this->itemAt(null, 'Bread');

        $sold = $this->seed('2026-02-16 12:00', 113.0, null, false, 0, $steak)->getOrderEntries()[0];
        $plain = $this->seed('2026-02-16 13:00', 5.0, null, false, 0, $bread)->getOrderEntries()[0];

        $this->assertSame(13.0, $sold->getVatPercent());
        $this->assertSame($food->getId(), $sold->getVatRate()?->getId());
        $this->assertNull($plain->getVatPercent());
        $this->assertNull($plain->getVatRate());
        $this->assertSame(
            ['13.00', $food->getId()],
            array_values($this->em->getConnection()->fetchAssociative('SELECT vat_percent, vat_rate_id FROM order_entries WHERE id = ?', [$sold->getId()]))
        );

        // A line split off another keeps THAT line's VAT, whatever the item says by then.
        $steak->setVatRate($this->rate('Drinks', 24, 9002));
        $split = new OrderEntry();
        $split->setMenuItem($steak);
        $this->assertSame(24.0, $split->getVatPercent(), 'a fresh line takes the item\'s rate of the moment');
        $split->copyVatFrom($sold);
        $this->assertSame(13.0, $split->getVatPercent());
        $this->assertSame($food->getId(), $split->getVatRate()?->getId());
        $split->copyVatFrom($plain);
        $this->assertNull($split->getVatPercent());
    }

    public function test_the_report_counts_a_sale_at_the_rate_it_was_sold_at_whatever_happened_to_the_rate_since(): void
    {
        $food = $this->rate('Food', 13, 9001);
        $drinks = $this->rate('Drinks', 24, 9002);
        $steak = $this->itemAt($food, 'Steak');

        $this->seed('2026-02-16 12:00', 113.0, null, false, 0, $steak);

        // Afterwards: the rate is re-priced, and the item is moved to another rate altogether.
        $food->setRate(17);
        $steak->setVatRate($drinks);
        $this->em->flush();
        $this->seed('2026-02-16 13:00', 124.0, null, false, 0, $steak);

        $vat = $this->ok(self::RANGE)['overview']['vat'];
        $this->assertEquals(
            [[$food->getId(), 13.0, 113.0, 100.0, 13.0], [$drinks->getId(), 24.0, 124.0, 100.0, 24.0]],
            array_map(fn(array $r) => [$r['id'], $r['rate'], $r['gross'], $r['net'], $r['vat']], $vat['rows']),
            'the first sale stays at 13% under Food; only the second is Drinks'
        );

        // A rate re-priced inside the period is two rows under the one name, each at its own percentage.
        $soup = $this->itemAt($food, 'Soup');
        $this->seed('2026-02-16 14:00', 117.0, null, false, 0, $soup);
        $rows = $this->ok(self::RANGE)['overview']['vat']['rows'];
        $this->assertEquals(
            [[$food->getId(), 13.0, 113.0], [$food->getId(), 17.0, 117.0], [$drinks->getId(), 24.0, 124.0]],
            array_map(fn(array $r) => [$r['id'], $r['rate'], $r['gross']], $rows)
        );
        $this->assertSame([$food->getName(), $food->getName()], [$rows[0]['name'], $rows[1]['name']]);
    }

    public function test_a_deleted_rate_leaves_its_percentage_on_the_lines_it_was_sold_at(): void
    {
        $food = $this->rate('Food', 13, 9001);
        $steak = $this->itemAt($food, 'Steak');
        $entry = $this->seed('2026-02-16 12:00', 113.0, null, false, 0, $steak)->getOrderEntries()[0];

        $steak->setVatRate(null);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('DELETE FROM vat_rates WHERE id = ?', [$food->getId()]);

        $this->assertSame(
            ['13.00', null],
            array_values($this->em->getConnection()->fetchAssociative('SELECT vat_percent, vat_rate_id FROM order_entries WHERE id = ?', [$entry->getId()])),
            'the rate is gone, the percentage is not'
        );
        $vat = $this->ok(self::RANGE)['overview']['vat'];
        $this->assertEquals([['id' => null, 'name' => '', 'rate' => 13.0, 'gross' => 113.0, 'net' => 100.0, 'vat' => 13.0]], $vat['rows']);
        $this->assertEquals(['gross' => 0.0, 'items' => 0], $vat['unrated']);
    }

    public function test_a_line_with_no_copy_stays_without_a_rate_whatever_its_item_is_given_later(): void
    {
        $bread = $this->itemAt(null, 'Bread');
        $olives = $this->itemAt(null, 'Olives');
        // Sold while neither item named a rate: the state of every line written before the rates existed.
        $this->seed('2026-02-16 12:00', 113.0, null, false, 0, $bread);
        $this->seed('2026-02-16 13:00', 20.0, null, false, 0, $olives);

        $before = $this->ok(self::RANGE)['overview']['vat'];
        $this->assertSame([], $before['rows']);
        $this->assertEquals(['gross' => 133.0, 'items' => 2], $before['unrated']);

        // The owner gives one of them its rate afterwards: what was already sold stays "no rate"...
        $food = $this->rate('Food', 13, 9001);
        $bread->setVatRate($food);
        $this->em->flush();

        $after = $this->ok(self::RANGE)['overview']['vat'];
        $this->assertSame([], $after['rows'], 'the item\'s rate of today is never read for a past sale');
        $this->assertEquals(['gross' => 133.0, 'items' => 2], $after['unrated']);

        // ...and only what is sold from then on counts under the rate.
        $this->seed('2026-02-16 14:00', 11.3, null, false, 0, $bread);
        $later = $this->ok(self::RANGE)['overview']['vat'];
        $this->assertEquals(
            [[$food->getId(), 13.0, 11.3, 10.0, 1.3]],
            array_map(fn(array $r) => [$r['id'], $r['rate'], $r['gross'], $r['net'], $r['vat']], $later['rows'])
        );
        $this->assertEquals(['gross' => 133.0, 'items' => 2], $later['unrated']);
    }

    public function test_a_period_with_no_sales_has_an_empty_vat_section_and_the_waiters_view_has_none(): void
    {
        $vat = $this->ok(['period' => 'custom', 'from' => '2019-01-07', 'to' => '2019-01-07'])['overview']['vat'];
        $this->assertSame([], $vat['rows']);
        $this->assertEquals(['gross' => 0.0, 'net' => 0.0, 'vat' => 0.0], $vat['totals']);
        $this->assertEquals(['gross' => 0.0, 'items' => 0], $vat['unrated']);

        $this->assertArrayNotHasKey('vat', $this->ok(self::RANGE + ['view' => 'waiters'])['waiters']);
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
     * range that holds orders, one that holds none, one far in the past, a relative period, and under a menu that
     * excludes everything else.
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
            'far in the past' => ['period' => 'custom', 'from' => '2019-08-01', 'to' => '2019-08-31'],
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
            'far in the past' => ['period' => 'custom', 'from' => '2019-08-01', 'to' => '2019-08-31'],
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
        $this->assertSame('16 – 17 Φεβ 2026', $custom['label']);

        $yesterday = $this->ok(['period' => 'yesterday'])['period'];
        $this->assertNotNull($yesterday['comparisonStart']);
        $this->assertNotSame('', $yesterday['comparisonLabel']);

        // The period block is its window and its copy: no cut-off flag or date travels with it any more.
        $this->assertSame(
            ['period', 'start', 'end', 'comparisonStart', 'comparisonEnd', 'label', 'comparisonLabel'],
            array_keys($custom)
        );
    }

    public function test_a_range_across_new_year_2024_is_its_whole_window(): void
    {
        $period = $this->ok(['period' => 'custom', 'from' => '2023-12-01', 'to' => '2024-01-31'])['period'];

        $this->assertSame('2023-12-01T05:00:00+02:00', $period['start']);
        $this->assertSame('2024-02-01T02:00:00+02:00', $period['end']);
    }

    public function test_an_order_before_2024_is_reported_and_an_empty_far_past_period_is_200_and_zero(): void
    {
        $this->seed('2019-08-15 12:00', 99.0, $this->waiter('Old'), true, 2);

        $overview = $this->ok(['period' => 'custom', 'from' => '2019-08-01', 'to' => '2019-08-31']);
        $this->assertEqualsWithDelta(99.0, (float) $overview['overview']['kpis']['sales']['value'], 1e-9);
        $this->assertCount(1, $overview['overview']['waiters']);

        // A month of 2019 nobody seeded: a 200 with a well-formed payload of zeroes and empty lists, not a 404/500.
        $range = ['period' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31'];
        $empty = $this->ok($range);
        $this->assertSame(0.0, (float) $empty['overview']['kpis']['sales']['value']);
        $this->assertSame([], $empty['overview']['categories']);
        $this->assertSame([], $empty['overview']['waiters']);
        $this->assertSame([], $empty['overview']['cancellations']['rows']);
        $this->assertSame(0, $empty['overview']['cancellations']['totalCount']);

        $waiters = $this->ok($range + ['view' => 'waiters']);
        $this->assertSame([], $waiters['waiters']['list']);
        $this->assertNull($waiters['waiters']['selected']);
    }

    public function test_a_period_with_no_orders_is_zeroes_and_empty_lists_and_not_a_404(): void
    {
        $this->seed('2026-02-16 12:00', 10.0, $this->waiter('Maria'), true, 2);
        // Four days after the seeded order: a window that holds nothing.
        $empty = ['period' => 'custom', 'from' => '2026-02-21', 'to' => '2026-02-22'];

        $overview = $this->ok($empty);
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
            // The overview is the service's 7 and the VAT section's one.
            'overview' => 8, 'waiters' => 6, 'asked' => 7,
            'overview+menu' => 9, 'overview+waiter' => 9, 'overview+both' => 9, 'waiters+both' => 7,
            'unknown menu' => 9,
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
