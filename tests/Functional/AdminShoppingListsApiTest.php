<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\ShoppingLists\ListData;
use Application\Actions\Admin\Api\ShoppingLists\ShowList;
use Application\Actions\Admin\ShoppingLists;
use Application\Serializers\ShoppingListAdminSerializer;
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
 * The back-office (read-only) Shopping Lists index + detail (spec 2026-12-07).
 *
 * The suite runs against the live DB, so every fixture is seeded here and the index assertions are scoped to lists
 * dated in March 2031 — dates no real list can have, so they sort to the very top of the newest-first page.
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

    /** @return array<int, array<string, mixed>> seeded summary rows by list id */
    private function rowsById(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = $row;
        }

        return $out;
    }

    // ---------------------------------------------------------------- summaryPage

    public function test_summary_page_is_newest_first_with_item_count_snapshot_total_and_has_unknown(): void
    {
        $group = $this->group();
        $x = $this->supply($group, 'X');
        $y = $this->supply($group, 'Y');
        $z = $this->supply($group, 'Z');

        // 07: two known lines (3.00 + 6.00) and one null-cost line -> unknown, excluded from the sum.
        $seven = $this->makeList('2031-03-07', [[$x, 2.0, 1.50], [$y, 3.0, 2.00], [$z, 5.0, null]]);
        $six = $this->makeList('2031-03-06', [[$x, 1.0, 4.00]]);
        $five = $this->makeList('2031-03-05', []); // empty list

        $page = $this->repo()->summaryPage(50, 0);
        $ids = array_column($page['rows'], 'id');

        // The three 2031 lists are the newest in the whole DB and come first, newest date first.
        $this->assertSame([$seven->getId(), $six->getId(), $five->getId()], array_slice($ids, 0, 3));
        $this->assertSame((int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM shopping_lists'), $page['total']);

        $by = $this->rowsById($page['rows']);
        $this->assertSame(3, $by[$seven->getId()]['itemCount']);
        $this->assertEqualsWithDelta(9.00, $by[$seven->getId()]['totalCost'], 0.0001, 'null-cost line excluded from the sum');
        $this->assertTrue($by[$seven->getId()]['hasUnknown']);

        $this->assertSame(1, $by[$six->getId()]['itemCount']);
        $this->assertEqualsWithDelta(4.00, $by[$six->getId()]['totalCost'], 0.0001);
        $this->assertFalse($by[$six->getId()]['hasUnknown']);

        $this->assertSame(0, $by[$five->getId()]['itemCount']);
        $this->assertEqualsWithDelta(0.0, $by[$five->getId()]['totalCost'], 0.0001);
        $this->assertFalse($by[$five->getId()]['hasUnknown'], 'an empty list is not "unknown"');
    }

    public function test_summary_page_paginates_by_limit_and_offset(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $seven = $this->makeList('2031-03-07', [[$s, 1.0, 1.0]]);
        $six = $this->makeList('2031-03-06', [[$s, 1.0, 1.0]]);
        $five = $this->makeList('2031-03-05', [[$s, 1.0, 1.0]]);

        $first = $this->repo()->summaryPage(2, 0);
        $this->assertCount(2, $first['rows'], 'the limit caps the page');
        $this->assertSame([$seven->getId(), $six->getId()], array_column($first['rows'], 'id'));

        $second = $this->repo()->summaryPage(2, 2);
        $this->assertSame($five->getId(), $second['rows'][0]['id'], 'offset skips the first page');

        $this->assertSame($first['total'], $second['total'], 'total is the whole count, independent of the page');
    }

    // ---------------------------------------------------------------- ShowList / serializer

    public function test_show_list_groups_by_preferred_supplier_prices_at_unit_cost_and_excludes_unknowns(): void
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

        $detail = $this->container->get(ShowList::class)->payload($list->getId());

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

    public function test_show_list_is_null_and_404_for_an_unknown_id(): void
    {
        $unknownId = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000000 FROM shopping_lists');

        $this->assertNull($this->container->get(ShowList::class)->payload($unknownId));

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/shopping-lists/' . $unknownId);
        $response = $this->container->get(ShowList::class)($request, new Response(), ['id' => (string) $unknownId]);
        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('not_found', $body['error']['code']);
    }

    public function test_an_empty_list_detail_has_no_groups_and_a_zero_total(): void
    {
        $list = $this->makeList('2031-03-05', []);
        $detail = $this->container->get(ShowList::class)->payload($list->getId());

        $this->assertSame([], $detail['groups']);
        $this->assertEqualsWithDelta(0.0, $detail['total'], 0.0001);
        $this->assertFalse($detail['hasUnknown']);
    }

    // ---------------------------------------------------------------- ListData

    public function test_list_data_first_page_shape_and_bad_offset_becomes_zero(): void
    {
        $data = $this->container->get(ListData::class);

        $payload = $data->payloadFromQuery([]);
        $this->assertSame(['rows', 'total', 'limit', 'offset'], array_keys($payload));
        $this->assertSame(ListData::LIMIT, $payload['limit']);
        $this->assertSame(0, $payload['offset']);
        if ($payload['rows'] !== []) {
            $this->assertSame(['id', 'date', 'dateLabel', 'itemCount', 'totalCost', 'hasUnknown'], array_keys($payload['rows'][0]));
        }

        $this->assertSame(0, $data->payloadFromQuery(['offset' => 'abc'])['offset'], 'a garbled offset opens the first page');
        $this->assertSame(0, $data->payloadFromQuery(['offset' => '-4'])['offset']);
        $this->assertSame(5, $data->payloadFromQuery(['offset' => '5'])['offset']);
    }

    public function test_list_data_index_rows_price_at_the_snapshot_cost(): void
    {
        $group = $this->group();
        $s = $this->supply($group, 'S');
        $this->em->getConnection()->executeStatement('UPDATE supplies SET price = 1000 WHERE id = ?', [$s->getId()]);
        $list = $this->makeList('2031-03-07', [[$s, 2.0, 3.00]]); // recorded 3.00/unit, current price 1000

        $rows = $this->rowsById($this->container->get(ListData::class)->payload(0)['rows']);
        $this->assertEqualsWithDelta(6.00, $rows[$list->getId()]['totalCost'], 0.0001, 'recorded cost, not current price');
        $this->assertSame('Παρασκευή 7 Μαρτίου', $rows[$list->getId()]['dateLabel']);
    }

    // ---------------------------------------------------------------- the page action

    public function test_page_action_passes_the_first_page_as_props(): void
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
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/shopping-lists');
        $action($request, new Response());

        $this->assertSame('admin/bo_skeleton.twig', $twig->captured['template']);
        $data = $twig->captured['data'];
        $this->assertSame('shopping-lists', $data['section']);
        $this->assertSame('shopping-lists', $data['activeNavLink']);
        $this->assertSame('Λίστες αγορών', $data['pageTitle']);
        $this->assertEquals($this->container->get(ListData::class)->payload(0), $data['props'], 'props == the index first page');
    }

    // ---------------------------------------------------------------- routes

    public function test_the_three_read_routes_resolve(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        $resolver = $app->getRouteResolver();

        foreach (['/admin/shopping-lists', '/admin/api/shopping-lists', '/admin/api/shopping-lists/42'] as $path) {
            $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(), $path);
        }
    }
}
