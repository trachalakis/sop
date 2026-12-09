<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\TakeOutApp\AcceptRequest;
use Application\GraphQl\Types\AdminQueryType;
use Application\Services\TakeOutOrderFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Entities\TakeOutRequest;
use Domain\Entities\TakeOutRequestEntry;
use Domain\Enums\PrinterType;
use Domain\Enums\TakeOutRequestStatus;
use Domain\Repositories\UsersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\FloorQueries;
use Tests\Support\QueryLog;
use Tests\Support\RepositoryContext;

/**
 * Inheritance reaches the floor (spec 2026-11-01-routing-moves-to-menu-admin-design 1.3 and 2).
 *
 * `MenuItem::getEffectivePrinters()` has always said "the item's own list, or its section's when that is empty".
 * What this file pins is that the *floor reads it*: the six GraphQL documents the waiter, take-out and users apps send,
 * and the one list `AcceptRequest` builds by hand, ask for the effective list under the key the composer already reads
 * (`menuItem.printers`). Each assertion is made on the payload the composer would receive, run through the document
 * the template actually sends (FloorQueries reads it out of the template), never on the entity.
 *
 * COINCIDING POPULATIONS. A section whose printer is also the item's own printer cannot tell "inherits" from
 * "overrides", and "the section's list" from "the item's". So every fixture here puts, in one section, an item that
 * inherits, an item that overrides with a printer the section does not have, and an item with an empty list of its
 * own - and the section's list, the overriders' lists and the empty section's are three different printers. A
 * second, empty-listed section sits beside the first so "both empty" is a population of its own.
 *
 * Everything is seeded here, under `label-<hex>` printers: the install's printers and routing rows are the owner's.
 */
final class EffectivePrintersTest extends DatabaseTestCase
{
    // ------------------------------------------------------------------------------------------------ fixtures

    private function printer(bool $active = true, bool $receipt = false): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter($receipt);
        $this->em->persist($printer);

        return $printer;
    }

    /**
     * One section holding the three items every distinction needs: `inherits` (nothing of its own), `overrides` (its own
     * list, none of it the section's) and `blank` (also nothing of its own - so under an empty section it is the
     * empty-and-empty case, and under a listed one a second inheritor).
     *
     * @param Printer[] $sectionPrinters
     * @param Printer[] $overridePrinters
     * @return array{section: MenuSection, inherits: MenuItem, overrides: MenuItem, blank: MenuItem}
     */
    private function section(Menu $menu, string $name, int $position, array $sectionPrinters, array $overridePrinters): array
    {
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name, $position);
        $section->setPrinters(new ArrayCollection($sectionPrinters));
        $base = $position * 10;
        $inherits = MenuEntitiesTest::makeItem($this->em, $section, $name . ' inherits', 5.0, $base + 1);
        $overrides = MenuEntitiesTest::makeItem($this->em, $section, $name . ' overrides', 5.0, $base + 2);
        $overrides->setPrinters(new ArrayCollection($overridePrinters));
        $blank = MenuEntitiesTest::makeItem($this->em, $section, $name . ' blank', 5.0, $base + 3);

        return compact('section', 'inherits', 'overrides', 'blank');
    }

    /**
     * Two sections in one menu: `Listed`, whose default is [A] and whose overrider is routed to [B]; and `Bare`, whose
     * default is empty and whose overrider is routed to [C]. Three printers, one distinct role each.
     *
     * @return array{menu: Menu, name: string, A: Printer, B: Printer, C: Printer, listed: array, bare: array, expected: array<int, string[]>}
     */
    private function world(): array
    {
        $a = $this->printer();
        $b = $this->printer();
        $c = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $listed = $this->section($menu, 'Listed', 1, [$a], [$b]);
        $bare = $this->section($menu, 'Bare', 2, [], [$c]);
        $this->em->flush();

        $ids = fn(Printer ...$p): array => array_map(fn(Printer $x) => (string) $x->getId(), $p);
        $expected = [
            $listed['inherits']->getId() => $ids($a),
            $listed['overrides']->getId() => $ids($b),
            $listed['blank']->getId() => $ids($a),
            $bare['inherits']->getId() => [],
            $bare['overrides']->getId() => $ids($c),
            $bare['blank']->getId() => [],
        ];

        return ['menu' => $menu, 'name' => $menu->getName(), 'A' => $a, 'B' => $b, 'C' => $c, 'listed' => $listed, 'bare' => $bare, 'expected' => $expected];
    }

    /** An order with one entry per item given, through the factory the take-out flow uses. */
    private function order(array $items): int
    {
        $waiter = $this->container->get(UsersRepository::class)->findOneBy(['isActive' => true]);
        if ($waiter === null) {
            $this->markTestSkipped('Need an active user to be the waiter.');
        }
        $specs = [];
        foreach ($items as $item) {
            $specs[] = ['menuItem' => $item, 'menuItemPrice' => 5.0, 'quantity' => 1, 'timing' => 1, 'notes' => '', 'weight' => null, 'extras' => []];
        }
        $order = $this->container->get(TakeOutOrderFactory::class)->create($specs, '', $waiter, false);
        $this->em->flush();

        return $order->getId();
    }

    // ------------------------------------------------------------------------------------------------ execution

    /** The way a request does it: a cold identity map, then the document, through the real schema. */
    private function gql(string $document): array
    {
        // update_order asks for `activeUser`, which is the session's user. Any active one will do: no assertion reads it.
        $_SESSION['user'] ??= $this->container->get(UsersRepository::class)->findOneBy(['isActive' => true]);
        $this->em->clear();
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $document, null, $this->container)->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));

        return $result['data'];
    }

    /**
     * What a floor app that prints from a menu reads, for menu `$menu`: the live take-away menu query (a per-item
     * `printers: effectivePrinters` read, `FloorQueries::TAKE_OUT_MENU`) plus the floor's own top-level device list,
     * `PRINTERS_QUERY` from the same app's useTakeoutPrint.js (the `is_active`-filtered `printers` the composer is fed).
     * Both documents are read out of the shipped source. (These tests ran the staff-meal form's query until that form
     * was retired on 2026-12-09; its one document held both reads.)
     *
     * @return array{menuSections: array, printers: array}
     */
    private function floorMenu(string $menu): array
    {
        $data = $this->gql(FloorQueries::document(FloorQueries::LIVE[FloorQueries::TAKE_OUT_MENU], $menu));
        $source = FloorQueries::source(FloorQueries::LIVE[FloorQueries::TAKE_OUT_ORDER]['file']);
        $this->assertSame(1, preg_match("/const PRINTERS_QUERY = '([^']+)'/", $source, $m), 'useTakeoutPrint.js names its PRINTERS_QUERY');
        $data['printers'] = $this->gql($m[1])['printers'];

        return $data;
    }

    /**
     * The `printers` ids of every item in a payload, by item id, in whatever shape the document returns them (a
     * section's `menuItems`, or an order entry's `menuItem`): any object that has both an `id` and a `printers` list.
     * Each list is sorted, since a many-to-many has no order worth asserting. A top-level list of printers has `id` but
     * no `printers`, so it is not mistaken for an item.
     *
     * @return array<int, string[]>
     */
    private function itemPrinters(array $payload, array $known): array
    {
        $found = [];
        $walk = function ($node) use (&$walk, &$found, $known): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['id'], $node['printers']) && is_array($node['printers']) && array_is_list($node['printers']) && in_array((int) $node['id'], $known, true)) {
                $ids = array_map(fn(array $p) => (string) $p['id'], $node['printers']);
                sort($ids);
                $found[(int) $node['id']] = $ids;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($payload);
        ksort($found);

        return $found;
    }

    /**
     * What the kitchen and bar printers would print, where. This copies the routing half of `receipt-canvas.js:106-114`
     * and deliberately NOT the receipt branch: the composer gives a receipt printer every priced entry whatever the
     * item's list says (on the real floor the live Receipts printer draws an item even when its effective list is
     * empty), so this skips receipt printers. "Prints nowhere" in this file therefore means "is on no kitchen or bar
     * ticket", which is the subject here (routing), not bill composition. Every other printer prints the entries whose
     * `menuItem.printers` names it, and only ACTIVE printers get a ticket at all, because the floor loops over the
     * top-level `printers` query, which filters `is_active`.
     *
     * @param array<int, array<string, mixed>> $floorPrinters the top-level `printers` the app received
     * @param array<int, string[]> $itemPrinters item id => the `printers` ids the app received for it
     * @return array<string, int[]> printer id => the item ids on its ticket
     */
    private function tickets(array $floorPrinters, array $itemPrinters): array
    {
        $tickets = [];
        foreach ($floorPrinters as $printer) {
            if (!empty($printer['isReceiptPrinter'])) {
                continue;
            }
            $tickets[(string) $printer['id']] = array_keys(array_filter($itemPrinters, fn(array $ids) => in_array((string) $printer['id'], $ids, true)));
        }

        return $tickets;
    }

    /** @return string[] item ids on the ticket of at least one printer */
    private function printedAnywhere(array $tickets): array
    {
        return array_values(array_unique(array_merge(...array_values($tickets) ?: [[]])));
    }

    // ------------------------------------------------------------------------------------------------ the claims

    /**
     * The claim the floor rests on. `menu_sections_printers` has 0 rows on this install, so on the day this deploys
     * every item's effective list must be its own list - byte for byte - or the change re-routes the kitchen.
     * Two populations: a seeded section with no printers (where an overrider keeps a NON-empty list, so "both empty"
     * cannot pass it), and every live item whose section has no section printers, which is all of them today and is
     * still the right subset the day the owner gives one category a default.
     */
    public function test_day_one_is_byte_identical_with_no_section_printers(): void
    {
        $mine = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $group = $this->section($menu, 'Day one', 1, [], [$mine]);
        $this->em->flush();

        // `printers` and `printers: effectivePrinters` in one selection would collide on the key, so the two lists are
        // read in two documents, each with the key the floor uses.
        $own = $this->gql('{ menuSections(menu: "' . $menu->getName() . '") { menuItems: activeMenuItems { id, printers { id, name, printerAddress } } } }');
        $effective = $this->gql('{ menuSections(menu: "' . $menu->getName() . '") { menuItems: activeMenuItems { id, printers: effectivePrinters { id, name, printerAddress } } } }');

        $ownItems = $own['menuSections'][0]['menuItems'];
        $this->assertCount(3, $ownItems);
        $this->assertSame(json_encode($ownItems), json_encode($effective['menuSections'][0]['menuItems']), 'the seeded section: effective is own, byte for byte');
        $overrider = array_values(array_filter($ownItems, fn(array $i) => (int) $i['id'] === $group['overrides']->getId()))[0];
        $this->assertSame([(string) $mine->getId()], array_column($overrider['printers'], 'id'), 'and the comparison is not of empty against empty');

        // The live population. Selected in SQL, not by asking an entity, so the subset is not defined by the rule under test.
        // This GraphQL half is ACTIVE items only because the top-level `menuItems` resolver is; the PHP half after it covers the rest.
        $conn = $this->em->getConnection();
        $ids = array_map('intval', $conn->fetchFirstColumn(
            'SELECT i.id FROM menu_items i WHERE i.is_active AND NOT EXISTS (SELECT 1 FROM menu_sections_printers sp WHERE sp.menu_section_id = i.menu_section_id) ORDER BY i.id'
        ));
        if (count($ids) < 3) {
            $this->markTestSkipped('This install has too few live items without section printers to compare.');
        }
        $ownLive = $this->gql('{ menuItems { id, printers { id, name, printerAddress } } }')['menuItems'];
        $effectiveLive = $this->gql('{ menuItems { id, printers: effectivePrinters { id, name, printerAddress } } }')['menuItems'];
        $pick = fn(array $rows) => array_values(array_filter($rows, fn(array $r) => in_array((int) $r['id'], $ids, true)));
        $this->assertSame(json_encode($pick($ownLive)), json_encode($pick($effectiveLive)), sprintf('%d live items with no section printers', count($ids)));
        $this->assertGreaterThanOrEqual(count($ids), count($pick($ownLive)), 'every selected item was in the payload');
        $routed = array_filter($pick($ownLive), fn(array $r) => $r['printers'] !== []);
        $this->assertNotEmpty($routed, 'and at least one of them routes somewhere, so equal is not the same as both empty');

        // Every live item, INACTIVE ones included, read through the entity: no resolver on this path filters
        // `is_active`, and `order(id:)` still reaches an item that was deactivated after it was ordered. Read-only.
        $all = array_map('intval', $conn->fetchFirstColumn(
            'SELECT i.id FROM menu_items i WHERE NOT EXISTS (SELECT 1 FROM menu_sections_printers sp WHERE sp.menu_section_id = i.menu_section_id) ORDER BY i.id'
        ));
        $inactive = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM menu_items i WHERE NOT i.is_active AND NOT EXISTS (SELECT 1 FROM menu_sections_printers sp WHERE sp.menu_section_id = i.menu_section_id)'
        );
        $this->em->clear();
        $ownById = [];
        $effectiveById = [];
        $routedAll = 0;
        foreach ($this->em->createQuery('SELECT i FROM Domain\Entities\MenuItem i WHERE i.id IN (:ids) ORDER BY i.id')->setParameter('ids', $all)->getResult() as $item) {
            $own = array_map(fn(Printer $p) => $p->getId(), $item->getPrinters()->toArray());
            $effective = array_map(fn(Printer $p) => $p->getId(), $item->getEffectivePrinters());
            $ownById[$item->getId()] = json_encode($own);
            $effectiveById[$item->getId()] = json_encode($effective);
            $routedAll += $own === [] ? 0 : 1;
        }
        $this->assertCount(count($all), $ownById, 'every selected item was loaded');
        $this->assertSame($ownById, $effectiveById, sprintf('%d live items (%d of them inactive) with no section printers', count($all), $inactive));
        $this->assertGreaterThan(0, $routedAll, 'and some of them route, so equal is not both empty');
    }

    public function test_an_item_with_no_printers_inherits_its_sections(): void
    {
        $w = $this->world();
        $data = $this->gql('{ menuSections(menu: "' . $w['name'] . '") { menuItems: activeMenuItems { id, printers: effectivePrinters { id } } } }');
        $got = $this->itemPrinters($data, array_keys($w['expected']));

        $this->assertSame([(string) $w['A']->getId()], $got[$w['listed']['inherits']->getId()], 'inherits the section\'s [A]');
        $this->assertSame([(string) $w['A']->getId()], $got[$w['listed']['blank']->getId()], 'a second inheritor');
        // The section's list is not written down on its items: inheritance is read, not copied.
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM menu_items_printers WHERE menu_item_id IN (?, ?)',
            [$w['listed']['inherits']->getId(), $w['listed']['blank']->getId()]
        ));
    }

    public function test_an_item_with_its_own_printers_overrides(): void
    {
        $w = $this->world();
        $data = $this->gql('{ menuSections(menu: "' . $w['name'] . '") { menuItems: activeMenuItems { id, printers: effectivePrinters { id } } } }');
        $got = $this->itemPrinters($data, array_keys($w['expected']));

        // [B] and nothing else: not [A, B], and not the section's [A].
        $this->assertSame([(string) $w['B']->getId()], $got[$w['listed']['overrides']->getId()], 'overrides a listed section');
        $this->assertSame([(string) $w['C']->getId()], $got[$w['bare']['overrides']->getId()], 'and an empty one');
    }

    public function test_an_item_and_a_section_both_empty_prints_nowhere(): void
    {
        $w = $this->world();
        $data = $this->floorMenu($w['name']);
        $got = $this->itemPrinters($data, array_keys($w['expected']));

        $this->assertSame([], $got[$w['bare']['inherits']->getId()]);
        $this->assertSame([], $got[$w['bare']['blank']->getId()]);

        // What that means on paper: through the composer's own filter, neither item is on any printer's ticket.
        $tickets = $this->tickets($data['printers'], $got);
        $printed = $this->printedAnywhere($tickets);
        $this->assertNotContains($w['bare']['inherits']->getId(), $printed);
        $this->assertNotContains($w['bare']['blank']->getId(), $printed);
        // ...while the control items of the same menu do print, so an empty `tickets` would not pass this.
        $this->assertContains($w['listed']['inherits']->getId(), $printed);
        $this->assertContains($w['bare']['overrides']->getId(), $printed);
        $this->assertSame([$w['bare']['overrides']->getId()], $tickets[(string) $w['C']->getId()]);
    }

    /**
     * The gap, recorded and not fixed. The waiter apps print for the top-level `printers` query, which filters
     * `is_active`; an inherited printer that is parked is reported in the item's list (the payload says what it says)
     * but never gets a ticket, so the item silently prints nowhere. Own routes to a parked printer behave the same way
     * today (they were preserved by every write), so this is not new - it is newly reachable from a category.
     */
    public function test_a_section_naming_a_parked_printer_is_reported_but_the_floor_filters_it(): void
    {
        $live = $this->printer();
        $parked = $this->printer(active: false);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $onParked = $this->section($menu, 'Parked default', 1, [$parked], [$live]);
        $this->em->flush();
        $known = [$onParked['inherits']->getId(), $onParked['overrides']->getId(), $onParked['blank']->getId()];

        $data = $this->floorMenu($menu->getName());
        $got = $this->itemPrinters($data, $known);

        // The payload says: the inheriting items carry the parked printer.
        $this->assertSame([(string) $parked->getId()], $got[$onParked['inherits']->getId()], 'reported');
        $this->assertSame([(string) $parked->getId()], $got[$onParked['blank']->getId()]);
        // The floor's printer list does not contain it...
        $floorIds = array_column($data['printers'], 'id');
        $this->assertContains((string) $live->getId(), $floorIds, 'the active printer is on the floor');
        $this->assertNotContains((string) $parked->getId(), $floorIds, 'the parked one is not');
        // ...so the composer's filter drops it: no ticket anywhere carries the inheriting items, the overrider prints.
        $printed = $this->printedAnywhere($this->tickets($data['printers'], $got));
        $this->assertNotContains($onParked['inherits']->getId(), $printed, 'filtered: a ticket that prints nowhere');
        $this->assertNotContains($onParked['blank']->getId(), $printed);
        $this->assertContains($onParked['overrides']->getId(), $printed, 'and the control prints');
    }

    /** `AcceptRequest` builds its `printers` key by hand; only the value source moved, and the key and shape did not. */
    public function test_accept_request_builds_its_printers_key_from_the_effective_list(): void
    {
        $w = $this->world();
        $waiter = $this->container->get(UsersRepository::class)->findOneBy(['isActive' => true]);
        if ($waiter === null) {
            $this->markTestSkipped('Need an active user.');
        }
        $request = new TakeOutRequest();
        $request->setCreatedAt(new \DateTimeImmutable());
        $request->setToken(bin2hex(random_bytes(16)));
        $request->setCustomerName('label-' . bin2hex(random_bytes(3)));
        $request->setCustomerPhone('0');
        $request->setNotes('');
        $request->setStatus(TakeOutRequestStatus::Pending);
        $entries = new ArrayCollection();
        $byPosition = [];
        foreach ([$w['listed'], $w['bare']] as $group) {
            foreach (['inherits', 'overrides', 'blank'] as $kind) {
                $entry = new TakeOutRequestEntry();
                $entry->setRequest($request);
                $entry->setMenuItem($group[$kind]);
                $entry->setMenuItemPrice(5.0);
                $entry->setQuantity(1);
                $entry->setExtras(new ArrayCollection());
                $entries->add($entry);
                $byPosition[$group[$kind]->getMenuPosition()] = $group[$kind]->getId();
            }
        }
        $request->setEntries($entries);
        $this->em->persist($request);
        $this->em->flush();

        $_SESSION['user'] = $waiter;
        $http = (new ServerRequestFactory())->createServerRequest('POST', '/take-out/requests/' . $request->getId() . '/accept')
            ->withBody((new StreamFactory())->createStream('{"etaMinutes":15}'));
        $response = $this->container->get(AcceptRequest::class)($http, new Response(), ['id' => $request->getId()]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertCount(6, $payload['entries']);
        $got = [];
        foreach ($payload['entries'] as $entry) {
            // The shape the composer's strict `p.id === printer.id` needs: a list of {id: <string>} and nothing else.
            foreach ($entry['menuItem']['printers'] as $p) {
                $this->assertSame(['id'], array_keys($p));
                $this->assertIsString($p['id']);
            }
            $ids = array_column($entry['menuItem']['printers'], 'id');
            sort($ids);
            $got[$byPosition[$entry['menuItem']['menuPosition']]] = $ids;
        }
        ksort($got);
        $expected = $w['expected'];
        ksort($expected);
        $this->assertSame($expected, $got);
    }

    /**
     * The floor's menu query used to be `findBy(['isActive' => true, 'menu' => $menu], ['position' => 'asc'])` and is now
     * a fetch-join, so its filter and its order are re-pinned against a population that tells each predicate apart:
     * an inactive section of the menu, an active section of ANOTHER menu, and positions that are not in id order.
     */
    public function test_the_menu_query_keeps_its_filter_and_its_order(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $other = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $third = MenuEntitiesTest::makeSection($this->em, $menu, 'Third', 3);
        $first = MenuEntitiesTest::makeSection($this->em, $menu, 'First', 1);
        $tieA = MenuEntitiesTest::makeSection($this->em, $menu, 'Tie A', 2);
        $tieB = MenuEntitiesTest::makeSection($this->em, $menu, 'Tie B', 2);
        $inactive = MenuEntitiesTest::makeSection($this->em, $menu, 'Inactive', 0);
        $inactive->setIsActive(false);
        $elsewhere = MenuEntitiesTest::makeSection($this->em, $other, 'Elsewhere', 1);
        $printer = $this->printer();
        $second = $this->printer();
        $first->setPrinters(new ArrayCollection([$printer, $second]));
        $this->em->flush();
        // Two sections at one position come back in id order only if the query says so. A fresh table hands equal rows
        // back in insertion order, which IS id order, so the tie would pass whatever the ORDER BY said. Rewriting the
        // lower id's row (a no-op value change still writes a new tuple version) moves it behind the other in the heap.
        $this->em->getConnection()->executeStatement('UPDATE menu_sections SET position = position WHERE id = ?', [$tieA->getId()]);

        $data = $this->gql('{ menuSections(menu: "' . $menu->getName() . '") { id, printers { id } } }');

        $ids = array_map(fn(array $s) => (int) $s['id'], $data['menuSections']);
        $this->assertSame([$first->getId(), $tieA->getId(), $tieB->getId(), $third->getId()], $ids, 'active, this menu, by position then id');
        $this->assertNotContains($inactive->getId(), $ids);
        $this->assertNotContains($elsewhere->getId(), $ids);
        // One row per section even though the join fans out over a section's two printers.
        $listed = array_column($data['menuSections'][0]['printers'], 'id');
        sort($listed, SORT_NUMERIC);
        $this->assertSame([(string) $printer->getId(), (string) $second->getId()], $listed);
        $this->assertSame([], $data['menuSections'][1]['printers']);
    }

    /** The order query now primes after it finds; finding nothing must stay what it was - a null, not an error. */
    public function test_an_order_that_does_not_exist_is_still_null(): void
    {
        $missing = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000000 FROM orders');
        $data = $this->gql('{ order(id: ' . $missing . ') { id } }');

        $this->assertNull($data['order']);
    }

    // ------------------------------------------------------------------------------------------------ every query

    /** @return array<string, array{0: string}> */
    public static function liveSites(): array
    {
        $cases = [];
        foreach (array_keys(FloorQueries::LIVE) as $name) {
            $cases[$name] = [$name];
        }

        return $cases;
    }

    /**
     * Spec 2.2: inheritance reaches each of the six queries, asserted at its own payload. Each runs the document its
     * template sends, against a menu and an order seeded with all six items, and must answer the same six lists.
     */
    #[DataProvider('liveSites')]
    public function test_inheritance_reaches_every_floor_query(string $name): void
    {
        $w = $this->world();
        $site = FloorQueries::LIVE[$name];
        $items = [
            $w['listed']['inherits'], $w['listed']['overrides'], $w['listed']['blank'],
            $w['bare']['inherits'], $w['bare']['overrides'], $w['bare']['blank'],
        ];
        $orderId = $site['kind'] === 'order' ? $this->order($items) : 0;

        $data = $this->gql(FloorQueries::document($site, $w['name'], $orderId));
        $got = $this->itemPrinters($data, array_keys($w['expected']));

        $expected = $w['expected'];
        ksort($expected);
        $this->assertSame($expected, $got, $name);
    }

    // ------------------------------------------------------------------------------------------------ cost

    /**
     * What a document costs on a cold identity map, in SELECTs, through the schema and a context that serves the
     * recording EntityManager. Reads only: QueryLog shares the test transaction's PDO handle.
     */
    private function selects(string $document): int
    {
        $log = new QueryLog($this->em);
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $document, null, new RepositoryContext($log->em()))->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));

        return count($log->selects());
    }

    /**
     * What asking for the effective list adds to a document, by the number of categories it spans.
     *
     * The comparison is the document against ITSELF with the item's own list in place of the effective one, so the
     * figure is the cost of inheritance and not of everything else those documents do (about seven SELECTs an item
     * today, none of it this change's). Every category here has an inheriting item, which is the worst case: each one
     * has to read its own default list. Measured before the fetch-join: one more SELECT per category on every query.
     *
     * @return int SELECTs the effective alias added
     */
    private function inheritanceCost(array $site, int $categories): int
    {
        $printers = [$this->printer(), $this->printer()];
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $items = [];
        for ($c = 1; $c <= $categories; $c++) {
            $group = $this->section($menu, 'Cat ' . $c, $c, [$printers[0]], [$printers[1]]);
            array_push($items, $group['inherits'], $group['overrides'], $group['blank']);
        }
        $this->em->flush();
        $orderId = $site['kind'] === 'order' ? $this->order($items) : 0;
        $_SESSION['user'] ??= $this->container->get(UsersRepository::class)->findOneBy(['isActive' => true]);
        $this->em->clear();

        $effective = FloorQueries::document($site, $menu->getName(), $orderId);
        $own = str_replace('printers: effectivePrinters', 'printers', $effective);
        $this->assertNotSame($own, $effective, 'the own-list twin differs, or this measures nothing');

        return $this->selects($effective) - $this->selects($own);
    }

    /**
     * Step 8's budget: inheritance costs at most ONE more SELECT on any of the six queries, however many categories
     * the menu or the order spans - not one per category. Two sizes, so a cost that grows is not mistaken for a
     * constant: 2 categories and 6.
     */
    #[DataProvider('liveSites')]
    public function test_asking_for_the_effective_list_does_not_cost_a_query_per_category(string $name): void
    {
        $site = FloorQueries::LIVE[$name];

        $small = $this->inheritanceCost($site, 2);
        $large = $this->inheritanceCost($site, 6);

        $this->assertLessThanOrEqual(1, $large, sprintf('%s: 6 categories cost %d more SELECTs (2 cost %d)', $name, $large, $small));
        $this->assertLessThanOrEqual($small, $large, $name . ': the added cost must not grow with the number of categories');
    }
}
