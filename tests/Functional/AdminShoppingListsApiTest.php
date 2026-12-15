<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\ShoppingLists\ListData;
use Application\Actions\Admin\ShoppingLists;
use DateTimeImmutable;
use Domain\Entities\ShoppingList;
use Domain\Entities\ShoppingListEntry;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Repositories\ShoppingListsRepository;
use Slim\App;
use Slim\Factory\AppFactory;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;
use Twig\Loader\ArrayLoader;

/**
 * The back-office (read-only) Shopping Lists page: ONE day's list, today by default (2026-12-15; it was an index of
 * lists with a detail drawer before).
 *
 * The suite runs against the live DB, so every fixture is seeded here on days in March 2031 — dates no real list
 * can have, and later than any, so they are also the page's `maxDate`.
 * Everything is priced at the entry's RECORDED `unit_cost`, never the supply's current price.
 */
final class AdminShoppingListsApiTest extends DatabaseTestCase
{
    private function repo(): ShoppingListsRepository
    {
        return $this->container->get(ShoppingListsRepository::class);
    }

    private function group(): SupplyGroup
    {
        return SupplyEntitiesTest::makeGroup($this->em, 'Grp ' . bin2hex(random_bytes(3)));
    }

    private function supplier(string $name): Supplier
    {
        return SupplyEntitiesTest::makeSupplier($this->em, $name . ' ' . bin2hex(random_bytes(3)));
    }

    private function supply(SupplyGroup $group, string $name, ?Supplier $preferred = null): Supply
    {
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $name . ' ' . bin2hex(random_bytes(3)), 99.0);
        $supply->setSupplier($preferred);
        $this->em->flush();

        return $supply;
    }

    /**
     * @param list<array{0: Supply, 1: float, 2: ?float}> $entries [supply, quantity, unitCost]
     */
    private function makeList(string $date, array $entries, ?string $notes = null): ShoppingList
    {
        $list = new ShoppingList();
        $list->setDate(new DateTimeImmutable($date));
        $list->setCreatedAt(new DateTimeImmutable($date . ' 08:00:00'));
        $list->setUpdatedAt(new DateTimeImmutable($date . ' 08:00:00'));
        $list->setNotes($notes);
        foreach ($entries as [$supply, $quantity, $unitCost]) {
            $entry = new ShoppingListEntry();
            $entry->setShoppingList($list);
            $entry->setSupply($supply);
            $entry->setQuantity($quantity);
            $entry->setUnitCost($unitCost);
            $list->addEntry($entry);
        }
        $this->em->persist($list);
        $this->em->flush();

        return $list;
    }

    /** The day payload as the page and the API build it, "now" pinned so today is 2031-03-10 (Athens). */
    private function day(?string $date, string $now = '2031-03-10 12:00:00'): array
    {
        return $this->container->get(ListData::class)->payload($date, new DateTimeImmutable($now, new \DateTimeZone('Europe/Athens')));
    }

    // ---------------------------------------------------------------- the day

    public function test_the_payload_is_one_day_today_by_default_with_the_days_that_can_be_opened(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $list = $this->makeList('2031-03-10', [[$s, 2.0, 3.00]]);
        $earliest = (string) $this->em->getConnection()->fetchOne('SELECT MIN(date)::text FROM shopping_lists');

        $payload = $this->day(null);

        $this->assertSame(['serverNow', 'date', 'dateLabel', 'today', 'minDate', 'maxDate', 'list'], array_keys($payload));
        $this->assertSame('2031-03-10', $payload['date']);
        $this->assertSame('2031-03-10', $payload['today']);
        $this->assertSame('Δευτέρα 10 Μαρτίου', $payload['dateLabel']);
        $this->assertSame('2031-03-10T12:00:00+02:00', $payload['serverNow']);
        $this->assertSame($earliest, $payload['minDate'], 'the earliest list on record');
        $this->assertSame('2031-03-10', $payload['maxDate'], 'today, since no list is later');
        $this->assertSame($list->getId(), $payload['list']['id']);
        $this->assertEqualsWithDelta(6.00, $payload['list']['total'], 0.0001);
    }

    public function test_a_day_with_no_list_answers_null_and_another_day_answers_its_own_list(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $seventh = $this->makeList('2031-03-07', [[$s, 1.0, 2.00]]);

        $this->assertNull($this->day(null)['list'], 'nothing was listed for today');
        $this->assertNull($this->day('2031-03-08')['list']);
        $this->assertSame('2031-03-08', $this->day('2031-03-08')['date']);

        $payload = $this->day('2031-03-07');
        $this->assertSame('2031-03-07', $payload['date']);
        $this->assertSame('Παρασκευή 7 Μαρτίου', $payload['dateLabel']);
        $this->assertSame($seventh->getId(), $payload['list']['id']);
        $this->assertSame('2031-03-10', $payload['today'], 'today does not move with the day on screen');
    }

    public function test_tomorrows_list_started_after_noon_can_be_opened_and_nothing_later(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $tomorrow = $this->makeList('2031-03-11', [[$s, 1.0, 2.00]]);

        $payload = $this->day('2031-03-11');
        $this->assertSame('2031-03-11', $payload['maxDate'], 'the latest list is later than today');
        $this->assertSame('2031-03-11', $payload['date']);
        $this->assertSame($tomorrow->getId(), $payload['list']['id']);

        $this->assertSame('2031-03-11', $this->day('2031-06-01')['date'], 'a later day is clamped to the last one');
    }

    public function test_a_garbled_or_out_of_range_date_never_fails(): void
    {
        $min = $this->day(null)['minDate'];

        foreach (['', 'abc', '2031-02-30', '2031-3-7', "2031-03-07\n", '07/03/2031'] as $bad) {
            $this->assertSame('2031-03-10', $this->day($bad)['date'], json_encode($bad) . ' opens today');
        }
        $this->assertSame($min, $this->day('1990-01-01')['date'], 'an earlier day is clamped to the first one');
        $data = $this->container->get(ListData::class);
        $this->assertSame($data->payload(null)['today'], $data->payloadFromQuery(['date' => ['x']])['date'], 'a non-string date opens today');
    }

    public function test_the_list_is_priced_at_the_snapshot_cost_not_the_current_price(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $this->em->getConnection()->executeStatement('UPDATE supplies SET price = 1000 WHERE id = ?', [$s->getId()]);
        $this->makeList('2031-03-07', [[$s, 2.0, 3.00]]); // recorded 3.00/unit, current price 1000

        $this->assertEqualsWithDelta(6.00, $this->day('2031-03-07')['list']['total'], 0.0001, 'recorded cost, not current price');
    }

    public function test_the_date_bounds_are_the_first_and_last_listed_days(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $this->makeList('2031-03-07', [[$s, 1.0, 1.0]]);
        $this->makeList('2031-03-09', [[$s, 1.0, 1.0]]);

        $bounds = $this->repo()->dateBounds();
        $this->assertSame('2031-03-09', $bounds['max']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $bounds['min']);
        $this->assertLessThanOrEqual('2031-03-07', $bounds['min']);
    }

    // ---------------------------------------------------------------- the list's detail

    public function test_the_list_groups_by_preferred_supplier_prices_at_unit_cost_and_excludes_unknowns(): void
    {
        $group = $this->group();
        $alpha = $this->supplier('Alpha');
        $beta = $this->supplier('Beta');
        $a1 = $this->supply($group, 'A-one', $alpha);
        $a2 = $this->supply($group, 'A-two', $alpha);
        $b1 = $this->supply($group, 'B-one', $beta);
        $n1 = $this->supply($group, 'N-one', null);
        $n2 = $this->supply($group, 'N-two', null);

        $list = $this->makeList('2031-03-07', [
            [$a1, 2.0, 1.50],  // 3.00
            [$a2, 1.0, 2.00],  // 2.00  -> alpha subtotal 5.00
            [$b1, 3.0, null],  // unknown -> beta subtotal 0.00, hasUnknown
            [$n1, 4.0, 0.50],  // 2.00
            [$n2, 1.0, null],  // unknown -> no-supplier subtotal 2.00, hasUnknown
        ], 'σημείωση');

        $detail = $this->day('2031-03-07')['list'];

        $this->assertSame($list->getId(), $detail['id']);
        $this->assertSame('2031-03-07', $detail['date']);
        $this->assertSame('Παρασκευή 7 Μαρτίου', $detail['dateLabel']);
        $this->assertSame('σημείωση', $detail['notes']);

        $this->assertCount(3, $detail['groups']);
        $this->assertSame([$alpha->getId(), $beta->getId(), null], array_column($detail['groups'], 'supplierId'));
        $this->assertNull($detail['groups'][2]['supplierId'], 'No supplier is last');
        $this->assertSame('Χωρίς προμηθευτή', $detail['groups'][2]['supplierName']);

        $alphaGroup = $detail['groups'][0];
        $this->assertSame([$a1->getName(), $a2->getName()], array_column($alphaGroup['items'], 'name'), 'items sorted by name');
        $this->assertSame(2, $alphaGroup['count']);
        $this->assertEqualsWithDelta(5.00, $alphaGroup['subtotal'], 0.0001);
        $this->assertFalse($alphaGroup['hasUnknown']);
        $this->assertSame([
            'supplyId' => $a1->getId(),
            'name' => $a1->getName(),
            'note' => null,
            'unit' => 'kg',
            'quantity' => 2.0,
            'unitCost' => 1.50,
            'lineTotal' => 3.00,
        ], $alphaGroup['items'][0]);

        $betaGroup = $detail['groups'][1];
        $this->assertTrue($betaGroup['hasUnknown']);
        $this->assertEqualsWithDelta(0.00, $betaGroup['subtotal'], 0.0001, 'unknown line excluded from the subtotal');
        $this->assertNull($betaGroup['items'][0]['unitCost']);
        $this->assertNull($betaGroup['items'][0]['lineTotal']);

        $noneGroup = $detail['groups'][2];
        $this->assertEqualsWithDelta(2.00, $noneGroup['subtotal'], 0.0001);
        $this->assertTrue($noneGroup['hasUnknown']);

        $this->assertEqualsWithDelta(7.00, $detail['total'], 0.0001, 'total = Σ known lines (3 + 2 + 2)');
        $this->assertTrue($detail['hasUnknown']);
    }

    public function test_an_empty_list_detail_has_no_groups_and_a_zero_total(): void
    {
        $this->makeList('2031-03-05', []);
        $detail = $this->day('2031-03-05')['list'];

        $this->assertSame([], $detail['groups']);
        $this->assertEqualsWithDelta(0.0, $detail['total'], 0.0001);
        $this->assertFalse($detail['hasUnknown']);
    }

    // ---------------------------------------------------------------- the page action

    public function test_page_action_passes_the_days_payload_as_props(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $this->makeList('2031-03-07', [[$s, 1.0, 2.0]]);

        $twig = new class (new ArrayLoader([])) extends Twig {
            public array $captured = [];

            public function render(ResponseInterface $response, string $template, array $data = []): ResponseInterface
            {
                $this->captured = ['template' => $template, 'data' => $data];

                return $response;
            }
        };

        $action = new ShoppingLists($twig, $this->container->get(ListData::class));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/shopping-lists')
            ->withQueryParams(['date' => '2031-03-07']);
        $action($request, new Response());

        $this->assertSame('admin/bo_skeleton.twig', $twig->captured['template']);
        $data = $twig->captured['data'];
        $this->assertSame('shopping-lists', $data['section']);
        $this->assertSame('shopping-lists', $data['activeNavLink']);
        $this->assertSame('Λίστες αγορών', $data['pageTitle']);
        $props = $data['props'];
        $expected = $this->container->get(ListData::class)->payload('2031-03-07');
        unset($props['serverNow'], $expected['serverNow']);
        $this->assertEquals($expected, $props, 'props == the API payload for the asked day');
        $this->assertSame('2031-03-07', $props['date']);
        $this->assertNotNull($props['list']);
    }

    // ---------------------------------------------------------------- routes

    public function test_the_read_routes_resolve_and_the_old_detail_route_is_gone(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        $resolver = $app->getRouteResolver();

        foreach (['/admin/shopping-lists', '/admin/api/shopping-lists'] as $path) {
            $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(), $path);
        }
        $this->assertSame(
            RoutingResults::NOT_FOUND,
            $resolver->computeRoutingResults('/admin/api/shopping-lists/42', 'GET')->getRouteStatus()
        );
    }
}
