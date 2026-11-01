<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\UpdateItem;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Actions\Admin\Api\Printers\UpdatePrinter;
use Application\Actions\Admin\Api\Sections\SectionWriter;
use Application\Actions\Admin\Api\Sections\UpdateSection;
use Application\Serializers\MenuSectionSerializer;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\PersistentCollection;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\ApcuCache;
use Domain\Services\MenuCopyService;
use Domain\Services\SectionRouting;
use ReflectionMethod;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

/**
 * `Domain\Services\SectionRouting`: which categories a printer serves, and what a category's items route to (spec
 * 2026-11-01-routing-moves-to-menu-admin-design 1.2).
 *
 * The rule under test is **an item with no printers of its own inherits its section's**. Every fixture that tells
 * the two halves apart uses *different* printers for the section's list and the item's own: where they coincide,
 * "the union" and "the item table alone" answer the same and the test proves nothing.
 *
 * Everything this test touches it seeds itself, under printer names no real printer has: the install's `printers`,
 * `menu_items_printers` and `menu_sections_printers` rows are the owner's live data, and the transaction
 * DatabaseTestCase opens around every test is rolled back. The assertions read the join tables in SQL where it is
 * the tables that have to agree.
 *
 * The tests after the divider are not about this class's queries: they were pinned in the file that tested the
 * service's write half, and they guard behaviour that outlived it (what the section payload reports and costs,
 * which printer ids an item may be saved with, the cache clear, copy-over).
 */
final class SectionRoutingTest extends ApiTestCase
{
    private function routing(): SectionRouting
    {
        return $this->container->get(SectionRouting::class);
    }

    /** A printer of this install's shape, under a name no real printer has. */
    private function printer(bool $active = true, bool $receipt = false, bool $utility = false, ?string $name = null): Printer
    {
        $printer = new Printer();
        $printer->setName($name ?? 'label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter($utility);
        $printer->setIsReceiptPrinter($receipt);
        $this->em->persist($printer);

        return $printer;
    }

    /** An item of this section, with the archived and active flags set independently: they are different columns. */
    private function item(MenuSection $section, string $name, bool $archived = false, bool $active = true, array $printers = []): MenuItem
    {
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name, 5.0, 1);
        $item->setIsArchived($archived);
        $item->setIsActive($active);
        if ($printers !== []) {
            $item->setPrinters(new ArrayCollection($printers));
        }

        return $item;
    }

    /** A section of its own menu, with its own default list set to $printers. @param Printer[] $printers */
    private function section(string $name, array $printers = []): MenuSection
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name, 1);
        if ($printers !== []) {
            $section->setPrinters(new ArrayCollection($printers));
        }

        return $section;
    }

    /** @return int[] the ids of the sections this printer serves, in the order the service gave them */
    private function servedBy(Printer $printer): array
    {
        return array_map(fn (MenuSection $s) => $s->getId(), $this->routing()->sectionsForPrinter($printer));
    }

    /**
     * The fixture the four states need at once: one section with every item routed, one with some, one with none,
     * one with no items at all, and one whose items are all archived. `some` is not hypothetical - 9 of the 144
     * live cells were partial - so no two of these may coincide.
     *
     * @return array<string, mixed>
     */
    private function scenario(): array
    {
        $kitchen = $this->printer();
        $bar = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));

        $all = MenuEntitiesTest::makeSection($this->em, $menu, 'All', 1);
        $this->item($all, 'A1', printers: [$kitchen]);
        $this->item($all, 'A2', printers: [$kitchen]);

        $some = MenuEntitiesTest::makeSection($this->em, $menu, 'Some', 2);
        $this->item($some, 'S1', printers: [$kitchen]);
        $this->item($some, 'S2');

        $none = MenuEntitiesTest::makeSection($this->em, $menu, 'None', 3);
        $this->item($none, 'N1');
        $this->item($none, 'N2');

        $empty = MenuEntitiesTest::makeSection($this->em, $menu, 'Empty', 4);

        $archived = MenuEntitiesTest::makeSection($this->em, $menu, 'Archived', 5);
        $this->item($archived, 'R1', archived: true, printers: [$kitchen]);
        $this->item($archived, 'R2', archived: true);

        $this->em->flush();

        return compact('menu', 'kitchen', 'bar', 'all', 'some', 'none', 'empty', 'archived');
    }

    /** The printers this item routes to, read from the table that routes at print time. @return int[] */
    private function itemRoutes(MenuItem $item): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT station_id FROM menu_items_printers WHERE menu_item_id = ? ORDER BY station_id',
            [$item->getId()]
        ));
    }

    /** The printers the section's own list holds. @return int[] */
    private function sectionRoutes(MenuSection $section): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT printer_id FROM menu_sections_printers WHERE menu_section_id = ? ORDER BY printer_id',
            [$section->getId()]
        ));
    }

    /** @param Printer[] $printers @return int[] */
    private function ids(array $printers): array
    {
        $ids = array_map(fn (Printer $p) => $p->getId(), $printers);
        sort($ids);

        return $ids;
    }

    // ---------------------------------------------------------------- sectionsForPrinter: the widened rule

    /**
     * The widened half. A printer a section names, over an item that names nothing, genuinely prints that section
     * - `getEffectivePrinters()` says so - and read from the item table alone it would be reported as serving
     * nothing. The section's printer `$p` and the printer on the unrelated section's item `$q` differ, and a third
     * section names nothing at all, so a query that matched on "has any printer" or "has any section" would also
     * be caught here.
     */
    public function test_a_printer_named_only_by_a_section_reports_that_section(): void
    {
        $p = $this->printer();
        $q = $this->printer();
        $nothing = $this->printer();
        $named = $this->section('Named', [$p]);
        $this->item($named, 'inherits');
        $unnamed = $this->section('Unnamed');
        $this->item($unnamed, 'inherits nothing');
        $elsewhere = $this->section('Elsewhere');
        $this->item($elsewhere, 'own', printers: [$q]);
        $this->em->flush();

        $this->assertSame([$named->getId()], $this->servedBy($p), 'the section names it and its item inherits');
        $this->assertSame([$elsewhere->getId()], $this->servedBy($q), 'an item that names it still reports, as before');
        $this->assertSame([], $this->servedBy($nothing), 'a printer nothing names serves nothing');
    }

    /**
     * An item with printers of its own does not inherit, so its section's printer is not credited for it.
     *
     * The section's printer `$p` and the item's own `$q` are **different printers**. Were they the same, "the union
     * of both lists" and "the item's list, else the section's" would report the same sections and this could not
     * tell them apart. `$mixed` is the case in between: two items, one overriding and one inheriting, so the
     * section is served by both printers and each for a different item.
     */
    public function test_an_item_with_its_own_printers_does_not_inherit(): void
    {
        $p = $this->printer();
        $q = $this->printer();

        $overridden = $this->section('Overridden', [$p]);
        $this->item($overridden, 'own list', printers: [$q]);

        $mixed = $this->section('Mixed', [$p]);
        $this->item($mixed, 'own list', printers: [$q]);
        $this->item($mixed, 'inherits');
        $this->em->flush();

        $this->assertSame([$mixed->getId()], $this->servedBy($p), 'only the inheriting item credits the section\'s printer');
        $this->assertSame(
            [$overridden->getId(), $mixed->getId()],
            $this->servedBy($q),
            'and the printer an item names itself serves both'
        );
    }

    /**
     * Archived items are out of both halves, and the filter is outside both. Two sections, because one section
     * cannot show both: in `$inheritsArchived` the only item that would inherit `$p` is archived (and the live item
     * names `$q`), in `$namesArchived` the only item that names `$p` is archived (and the live item names nothing,
     * in a section that names nothing).
     */
    public function test_an_archived_item_is_excluded_from_both_halves(): void
    {
        $p = $this->printer();
        $q = $this->printer();

        $inheritsArchived = $this->section('Inherits archived', [$p]);
        $this->item($inheritsArchived, 'live, own list', printers: [$q]);
        $this->item($inheritsArchived, 'archived, inherits', archived: true);

        $namesArchived = $this->section('Names archived');
        $this->item($namesArchived, 'live, nothing');
        $this->item($namesArchived, 'archived, own list', archived: true, printers: [$p]);

        $this->em->flush();

        $this->assertSame([], $this->servedBy($p), 'neither an archived inheritor nor an archived namer puts a section on a printer');
        $this->assertSame([$inheritsArchived->getId()], $this->servedBy($q), 'the live item still does');
    }

    /**
     * A section that names a printer and holds no live item is not reported: the inner join to its items is
     * deliberate, because there is nothing in it to print and the delete dialog must not count it. Held-nothing and
     * held-only-archived are both here, since they reach "no live item" by different routes.
     */
    public function test_a_section_with_nothing_to_print_is_not_reported(): void
    {
        $p = $this->printer();
        $empty = $this->section('Empty', [$p]);
        $onlyArchived = $this->section('Only archived', [$p]);
        $this->item($onlyArchived, 'archived', archived: true);
        $live = $this->section('Live', [$p]);
        $this->item($live, 'inherits');
        $this->em->flush();

        $this->assertNotNull($empty->getId());
        $this->assertSame([$live->getId()], $this->servedBy($p));
    }

    /**
     * An inactive item is still a live one: `isArchived` and `isActive` are different columns, and an inactive item
     * can be reactivated and keeps its routing. Both halves.
     */
    public function test_an_inactive_item_still_counts_in_both_halves(): void
    {
        $p = $this->printer();
        $q = $this->printer();
        $inherits = $this->section('Inactive inheritor', [$p]);
        $this->item($inherits, 'inactive', active: false);
        $names = $this->section('Inactive namer');
        $this->item($names, 'inactive', active: false, printers: [$q]);
        $this->em->flush();

        $this->assertSame([$inherits->getId()], $this->servedBy($p));
        $this->assertSame([$names->getId()], $this->servedBy($q));
    }

    /**
     * Sections come back by position and then id: the order the owner arranged the menu in, which the printer card
     * lists them in. The positions are the reverse of the creation order, so id order and position order differ.
     */
    public function test_sections_come_back_in_menu_order(): void
    {
        $p = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $late = MenuEntitiesTest::makeSection($this->em, $menu, 'Late', 9);
        $early = MenuEntitiesTest::makeSection($this->em, $menu, 'Early', 1);
        foreach ([$late, $early] as $section) {
            $section->setPrinters(new ArrayCollection([$p]));
            $this->item($section, 'inherits');
        }
        $this->em->flush();

        $this->assertSame([$early->getId(), $late->getId()], $this->servedBy($p));
    }

    /**
     * `menu_items_printers` has no foreign key on either column, and 5 live rows point at items that do not exist.
     * The query starts from `menu_items`, so an orphan has nothing to join and cannot reach it - asserted here, not
     * assumed: the row is inserted with an item id no item has, and the printer it names must neither gain a
     * section nor make the call fail. `$q` is the control: a real section routed to the same printer must still
     * be the whole answer.
     */
    public function test_an_orphan_routing_row_neither_appears_nor_crashes(): void
    {
        $p = $this->printer();
        $real = $this->section('Real');
        $this->item($real, 'real', printers: [$p]);
        $onlyOrphan = $this->printer();
        $this->em->flush();

        $connection = $this->em->getConnection();
        $missing = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000000 FROM menu_items');
        $connection->executeStatement('INSERT INTO menu_items_printers (menu_item_id, station_id) VALUES (?, ?)', [$missing, $p->getId()]);

        $this->assertSame(
            2,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM menu_items_printers WHERE station_id = ?', [$p->getId()]),
            'premise: the printer has its real row and the orphan'
        );
        $this->assertSame(
            0,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM menu_items WHERE id = ?', [$missing]),
            'premise: the orphan\'s item really does not exist'
        );
        $this->assertSame([$real->getId()], $this->servedBy($p), 'the orphan adds nothing and breaks nothing');

        $connection->executeStatement('INSERT INTO menu_items_printers (menu_item_id, station_id) VALUES (?, ?)', [$missing, $onlyOrphan->getId()]);
        $this->assertSame([], $this->servedBy($onlyOrphan), 'a printer only an orphan names serves nothing');
    }

    /**
     * `sectionsForPrinter()` must agree with `MenuItem::getEffectivePrinters()`, the rule the floor prints by: for
     * every live item of every section it returns, asked of a printer, the two answer alike. The scenario mixes
     * inheriting, overriding and empty items over two printers, so a disagreement in either direction fails.
     */
    public function test_it_agrees_with_the_effective_printers_of_every_item(): void
    {
        $p = $this->printer();
        $q = $this->printer();
        $sections = [];
        $one = $this->section('One', [$p]);
        $this->item($one, 'a');
        $this->item($one, 'b', printers: [$q]);
        $sections[] = $one;
        $two = $this->section('Two', [$p, $q]);
        $this->item($two, 'a', printers: [$p]);
        $sections[] = $two;
        $three = $this->section('Three', [$q]);
        $this->item($three, 'a');
        $this->item($three, 'b', archived: true, printers: [$p]);
        $sections[] = $three;
        $four = $this->section('Four');
        $this->item($four, 'a', printers: [$q]);
        $sections[] = $four;
        $this->em->flush();

        foreach ([$p, $q] as $printer) {
            $expected = [];
            foreach ($sections as $section) {
                foreach ($section->getMenuItems() as $item) {
                    if (!$item->getIsArchived() && in_array($printer->getId(), $this->ids($item->getEffectivePrinters()), true)) {
                        $expected[$section->getId()] = $section->getId();
                    }
                }
            }
            $this->assertSame(array_values($expected), $this->servedBy($printer));
        }
    }

    /**
     * `menu_items_printers` has no foreign key on `station_id` either, so a row can name a printer that is gone (none
     * live today; a save committing after DeletePrinter's cleanup would make one). `getEffectivePrinters()` never
     * sees it - hydrating the collection joins `printers` - so the item inherits, and the query must say the same:
     * `SIZE(mi.printers)` counts join-table rows and would call it "has its own". Both are read from a cleared
     * EntityManager, so the item's collection is hydrated from the database and not the fixture's ArrayCollection.
     * The second item has a dangling row **and** a real printer of its own, so it does not inherit.
     */
    public function test_a_dangling_station_row_is_not_an_items_own_printer(): void
    {
        $q = $this->printer();
        $r = $this->printer();
        $inherits = $this->section('Dangling inheritor', [$q]);
        $item = $this->item($inherits, 'inherits');
        $overrides = $this->section('Dangling overrider', [$q]);
        $own = $this->item($overrides, 'own', printers: [$r]);
        $this->em->flush();

        $connection = $this->em->getConnection();
        $missing = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000000 FROM printers');
        foreach ([$item, $own] as $row) {
            $connection->executeStatement('INSERT INTO menu_items_printers (menu_item_id, station_id) VALUES (?, ?)', [$row->getId(), $missing]);
        }
        [$qId, $rId, $itemId, $ownId, $inheritsId, $overridesId] = [$q->getId(), $r->getId(), $item->getId(), $own->getId(), $inherits->getId(), $overrides->getId()];
        $this->em->clear();

        $effective = fn (int $id) => array_map(fn (Printer $p) => $p->getId(), $this->em->find(MenuItem::class, $id)->getEffectivePrinters());
        $this->assertSame([$qId], $effective($itemId), 'premise: the dangling row is invisible, so the item inherits the section\'s list');
        $this->assertSame([$rId], $effective($ownId), 'premise: and a real own printer still overrides');

        $this->assertSame([$inheritsId], $this->servedBy($this->em->find(Printer::class, $qId)), 'the query agrees: the inheritor is served by the section\'s printer');
        $this->assertSame([$overridesId], $this->servedBy($this->em->find(Printer::class, $rId)));
    }

    // ---------------------------------------------------------------- stateOf / routesOf: the derived line

    public function test_the_four_cell_states_are_still_distinguished(): void
    {
        $f = $this->scenario();

        $this->assertSame('all', SectionRouting::stateOf($f['all'], $f['kitchen']));
        $this->assertSame('some', SectionRouting::stateOf($f['some'], $f['kitchen']), 'a partial section is not a boolean');
        $this->assertSame('none', SectionRouting::stateOf($f['none'], $f['kitchen']));
        $this->assertSame('empty', SectionRouting::stateOf($f['empty'], $f['kitchen']), 'a section with no items has no state to show');
        $this->assertSame('none', SectionRouting::stateOf($f['all'], $f['bar']), 'a second printer is read on its own');
        // One of the archived section's two items IS routed to this printer: were archived items counted, this
        // would read `some`.
        $this->assertSame('empty', SectionRouting::stateOf($f['archived'], $f['kitchen']));
    }

    public function test_routes_of_reports_the_printers_the_items_name_themselves(): void
    {
        $f = $this->scenario();

        $this->assertSame($this->ids([$f['kitchen']]), $this->ids(SectionRouting::routesOf($f['some'])));
        $this->assertSame([], SectionRouting::routesOf($f['none']));
        $this->assertSame([], SectionRouting::routesOf($f['empty']));
        $this->assertSame([], SectionRouting::routesOf($f['archived']), 'archived items are not routes');
    }

    /**
     * By printer name, then id - the order the drawer lists them in. The names are the reverse of the creation
     * order, so name order and id order differ, and the second item repeats a printer so a duplicate is one route.
     */
    public function test_routes_of_are_ordered_by_printer_name(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $zulu = $this->printer(name: 'label-z' . $suffix);
        $alpha = $this->printer(name: 'label-a' . $suffix);
        $section = $this->section('Ordered');
        $this->item($section, 'first', printers: [$zulu, $alpha]);
        $this->item($section, 'second', printers: [$zulu]);
        $this->em->flush();

        $this->assertSame(
            [$alpha->getId(), $zulu->getId()],
            array_map(fn (Printer $p) => $p->getId(), SectionRouting::routesOf($section))
        );
    }

    /**
     * The derived line is the items' **own** lists and does not apply inheritance: the category drawer shows it
     * beside the section's own list, as two different facts (spec 1.2), so a section that names a printer over
     * items that name nothing reports no route and no state here, whatever sectionsForPrinter() says of it.
     */
    public function test_the_derived_line_does_not_apply_inheritance(): void
    {
        $p = $this->printer();
        $section = $this->section('Inherits', [$p]);
        $this->item($section, 'a');
        $this->em->flush();

        $this->assertSame([], SectionRouting::routesOf($section));
        $this->assertSame('none', SectionRouting::stateOf($section, $p));
        $this->assertSame([$section->getId()], $this->servedBy($p), 'while the inverse lookup does credit it');
    }

    /**
     * The wire, not the service: `printerIds` and `partialPrinterIds` keep their derived meaning - what the items
     * name themselves - while the section carries a non-empty list of its own. Every other payload fixture has an
     * empty section list, where "own" and "effective" coincide; here the section names `$default`, one item
     * inherits it, and the other names `$own`, so a serializer that reported effective printers would add `$default`.
     */
    public function test_the_section_payload_reports_what_items_name_not_the_sections_default(): void
    {
        $default = $this->printer();
        $own = $this->printer();
        $section = $this->section('Payload', [$default]);
        $this->item($section, 'inherits');
        $this->item($section, 'names its own', printers: [$own]);
        $this->em->flush();
        $id = $section->getId();

        $response = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $id, ['isActive' => true], ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = $this->json($response)['section'];
        $this->assertSame([$own->getId()], $payload['printerIds'], 'the items\' own printers, and not the default the section names');
        $this->assertSame([$own->getId()], $payload['partialPrinterIds'], 'on one of two items, so partial');
    }

    // ---------------------------------------------------------------- not about the queries above

    /**
     * The state of 65 of the 72 live sections: a section whose **own list is empty while its items route** - 0 rows
     * in menu_sections_printers, real routes in menu_items_printers. A category save must leave the items' routes
     * alone, and its payload's `printerIds` must report what the items route to rather than the section's empty
     * list, or the drawer would read as routing nothing while every item prints. The body here is the one the page
     * sends for a typo fix.
     */
    public function test_a_category_save_shaped_like_the_page_leaves_every_route_intact(): void
    {
        $f = $this->scenario();
        $section = $f['all'];
        $id = $section->getId();
        $items = $section->getMenuItems()->toArray();
        $this->assertSame([], $this->sectionRoutes($section), 'premise: the section\'s own list holds nothing');
        foreach ($items as $item) {
            $this->assertSame([$f['kitchen']->getId()], $this->itemRoutes($item), 'premise: the items hold the routes');
        }

        $response = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $id, [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Σαλάτες'], $this->otherLanguageId() => ['name' => 'Salads']],
            'optionGroups' => [],
        ], ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        foreach ($items as $item) {
            $this->assertSame([$f['kitchen']->getId()], $this->itemRoutes($item), 'a rename must not touch routing');
        }
        $this->assertSame(
            [$f['kitchen']->getId()],
            $this->json($response)['section']['printerIds'],
            'and the payload reports what the items route to, not the empty own list'
        );
    }

    /** The payload a read-only control needs: the real routes, and which of them only some items hold. */
    public function test_the_section_payload_reports_real_routes_and_marks_the_partial_ones(): void
    {
        $f = $this->scenario();
        $languages = $this->container->get(MenuApiSupport::class)->languages();
        $kitchen = $f['kitchen']->getId();

        $all = MenuSectionSerializer::toArray($f['all'], $languages);
        $some = MenuSectionSerializer::toArray($f['some'], $languages);
        $none = MenuSectionSerializer::toArray($f['none'], $languages);

        $this->assertSame([$kitchen], $all['printerIds']);
        $this->assertSame([], $all['partialPrinterIds']);
        $this->assertSame([$kitchen], $some['printerIds'], 'a partial route is still a route');
        $this->assertSame([$kitchen], $some['partialPrinterIds'], 'and it is marked, so no control can show it as on');
        $this->assertSame([], $none['printerIds']);
        $this->assertSame([], $none['partialPrinterIds']);
    }

    /**
     * Spec 1.6: 285 live items are routed to the utility printer `Pass` and every save of them returned 422. An
     * item the Menus page cannot save because of the printer it is routed to is incoherent, so a printer of each
     * kind - and a utility printer - is savable.
     */
    public function test_an_item_routed_to_a_utility_printer_can_be_saved(): void
    {
        $utility = $this->printer(utility: true);
        $kitchen = $this->printer();
        $bar = $this->printer();
        $bill = $this->printer(receipt: true);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki');
        $this->em->flush();

        $response = $this->call(
            UpdateItem::class,
            'PUT',
            '/admin/api/items/' . $item->getId(),
            ['printerIds' => $this->ids([$utility, $kitchen, $bar, $bill])],
            ['id' => (string) $item->getId()]
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($this->ids([$utility, $kitchen, $bar, $bill]), $this->itemRoutes($item));
    }

    /**
     * **Parking a printer must not make the items routed to it unsaveable.**
     *
     * This is spec 1.6's defect in the other dimension, created by the Active toggle spec 1.2 adds. The Printers
     * drawer can park a printer in one click; `MenuApiSupport::printersFor()` used to accept only ACTIVE printers,
     * and the Menus item drawer resends `printerIds` verbatim on every save (`menus.js` `itemDraft()` /
     * `itemInput()`) from the item's own `menu_items_printers` rows. So routing an item and then parking that
     * printer turned every later save of the item into 422 `Άγνωστος εκτυπωτής` -- 572 items for the live `Bar`,
     * 286 for `Pass` -- naming an id the drawer no longer shows a chip for and nothing else on screen
     * draws it. The owner could neither see nor clear what was refusing the save.
     *
     * The park goes through the printers API rather than through the entity, because the seam is between the two
     * pages and not inside either: the drawer the owner clicks is what has to leave the item saveable.
     */
    public function test_an_item_stays_saveable_after_its_printer_is_parked(): void
    {
        $parked = $this->printer();
        $active = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$parked, $active]);
        $this->em->flush();
        $id = $item->getId();
        $printerId = $parked->getId();

        $park = $this->call(
            UpdatePrinter::class,
            'PUT',
            '/admin/api/printers/' . $printerId,
            ['isActive' => false],
            ['id' => (string) $printerId]
        );
        $this->assertSame(200, $park->getStatusCode(), (string) $park->getBody());
        $this->assertFalse(
            (bool) $this->em->getConnection()->fetchOne('SELECT is_active FROM printers WHERE id = ?', [$printerId]),
            'premise: the printer really is parked'
        );

        // What the Menus item drawer sends: the ids the payload gave it, parked printer included, on a save of a
        // field that has nothing to do with routing.
        $save = $this->call(
            UpdateItem::class,
            'PUT',
            '/admin/api/items/' . $id,
            ['price' => '7.50', 'printerIds' => $this->ids([$parked, $active])],
            ['id' => (string) $id]
        );

        $this->assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->assertSame($this->ids([$parked, $active]), $this->itemRoutes($item), 'and the route to it survived');

        // The chip list is a different question, and it is still answered the other way: a parked printer is not
        // offered as a NEW choice, because the GraphQL `printers` query the waiter apps read filters `isActive`.
        $support = $this->container->get(MenuApiSupport::class);
        $this->assertNotContains($printerId, $this->ids($support->activePrinters()), 'not offered as a new choice');
        $this->assertNotNull($support->printersFor([$printerId]), 'but accepted when it is already stored');
    }

    /** An id that is no printer at all is still refused: the relaxation is about parked printers, not about ids. */
    public function test_an_unknown_printer_id_is_still_refused(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki');
        $this->em->flush();
        $id = $item->getId();

        $response = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['printerIds' => [999999999]], ['id' => (string) $id]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('printerIds', $this->json($response)['error']['fields']);
        $this->assertNull($this->container->get(MenuApiSupport::class)->printersFor([999999999]));
    }

    /**
     * A category's payload must not cost a query per item (N2).
     *
     * The serializer reads the section's real routes from its items and MenuItem::$printers is lazy, so without
     * priming, serializing the largest live section - 55 non-archived items, not the 285 that figure is sometimes
     * quoted as - ran about 56 SELECTs where the old code ran 2. Both arms are measured here: primed, six times
     * the items cost the same statements; unprimed, they do not. The second arm is what shows the first is not
     * measuring nothing.
     */
    public function test_the_section_payload_costs_the_same_whatever_the_category_holds(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $small = MenuEntitiesTest::makeSection($this->em, $menu, 'Small', 1);
        $large = MenuEntitiesTest::makeSection($this->em, $menu, 'Large', 2);
        foreach (range(1, 2) as $i) {
            $this->item($small, 'S' . $i, printers: [$kitchen]);
        }
        foreach (range(1, 12) as $i) {
            // Routed differently on purpose: the printers differ, so a reader that answered once for the whole
            // section would be caught by the payload assertions below.
            $this->item($large, 'L' . $i, printers: $i % 2 === 0 ? [$kitchen] : [$kitchen, $bar]);
        }
        // And three that route NOWHERE, which is what a new item is: with every collection non-empty, a prime
        // whose LEFT JOIN became a JOIN would load nothing for them and the per-item lazy load would come back
        // unseen. Live, 4 of 857 items are in this state - a trap for tomorrow rather than a bug today.
        foreach (range(13, 15) as $i) {
            $this->item($large, 'L' . $i);
        }
        $this->em->flush();
        $languages = $this->container->get(MenuApiSupport::class)->languages();

        // A fresh EntityManager per measurement, so nothing is already in an identity map. It reads only: an
        // action's flush cannot run on it, since it shares the test transaction's PDO handle.
        $cost = function (int $id, bool $prime) use ($languages): array {
            $log = new QueryLog($this->em);
            $sections = $log->em()->getRepository(MenuSection::class);
            $section = $sections->find($id);
            if ($prime) {
                $sections->primePrintersForSection($section);
            }
            $payload = MenuSectionSerializer::toArray($section, $languages);

            return [count($log->selects()), $log->dump(), $payload];
        };

        [$smallCount, $smallDump, $smallPayload] = $cost($small->getId(), true);
        [$largeCount, $largeDump, $largePayload] = $cost($large->getId(), true);
        [, , $unprimedSmallPayload] = $cost($small->getId(), false);
        [$unprimedLarge, $unprimedDump] = $cost($large->getId(), false);

        $this->assertSame([$kitchen->getId()], $smallPayload['printerIds']);
        $sorted = $largePayload['printerIds'];
        sort($sorted);   // the payload is ordered by printer name, and these two have random ones
        $this->assertSame($this->ids([$kitchen, $bar]), $sorted, 'the 12 items really do route to two printers');
        $partial = $largePayload['partialPrinterIds'];
        sort($partial);
        $this->assertSame(
            $this->ids([$kitchen, $bar]),
            $partial,
            'both are partial now: half the routed items skip the second printer, and three items route nowhere at all'
        );
        $this->assertSame($smallPayload, $unprimedSmallPayload, 'priming changes the cost and nothing else');

        $this->assertSame(
            $smallCount,
            $largeCount,
            sprintf("primed: 2 items cost %d selects, 12 cost %d\n--- 2 ---\n%s\n--- 12 ---\n%s", $smallCount, $largeCount, $smallDump, $largeDump)
        );
        $this->assertGreaterThan($largeCount, $unprimedLarge, 'unprimed, the same payload costs a query per item: ' . $unprimedDump);
    }

    /**
     * And that the endpoint primes **before** it serializes, which the measurement above cannot say: its
     * EntityManager shares the test transaction's PDO handle, so an action's flush cannot run on it.
     *
     * Ordering is the whole point. A prime that ran after the payload was built would be a wasted query and the
     * N+1 would be back, so this records whether anything had already read an item's printers at the moment the
     * prime was called - which is what "before" means here.
     */
    public function test_the_section_endpoint_primes_before_serializing(): void
    {
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $this->item($section, 'Souvlaki', printers: [$kitchen]);
        $this->em->flush();
        $id = $section->getId();
        // Cleared, so the action's own find() hydrates the section and its items are lazy: the fixture's own
        // objects carry plain ArrayCollections, which are initialised from birth and could answer nothing here.
        $this->em->clear();

        $counting = new class ($this->em, $this->em->getClassMetadata(MenuSection::class)) extends MenuSectionsRepository {
            public int $primed = 0;
            public ?bool $printersAlreadyRead = null;

            public function primePrintersForSection(MenuSection $section): void
            {
                $this->primed++;
                $first = $section->getMenuItems()->first();
                $printers = $first === false ? null : $first->getPrinters();
                $this->printersAlreadyRead = $printers instanceof PersistentCollection ? $printers->isInitialized() : null;
                parent::primePrintersForSection($section);
            }
        };
        $support = $this->container->get(MenuApiSupport::class);
        $action = new UpdateSection($counting, $this->container->get(SectionWriter::class), $support);

        $response = $action(
            (new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/sections/' . $id)
                ->withParsedBody(['translations' => [$this->defaultLanguageId() => ['name' => 'Μετονομασία']]]),
            new Response(),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $counting->primed, 'a rename serializes the section, and that reads every item\'s printers');
        $this->assertFalse(
            $counting->printersAlreadyRead,
            'nothing had read an item\'s printers yet: a prime after the payload is built would be a wasted query'
        );
        $this->assertSame([$kitchen->getId()], json_decode((string) $response->getBody(), true)['section']['printerIds']);
    }

    /**
     * The cache clear: it belongs with the commit, after it and never before, or a reader in the window between
     * them refills the cache from uncommitted state. MenuApiSupport::flush() is that commit, and every menu write -
     * routing included - ends with it.
     *
     * This is the reachability half - that the flush reaches ApcuCache - which a search of the source for
     * `apcu_clear_cache` cannot give: `if (false && function_exists(...))` would satisfy such a search. The
     * container shares one ApcuCache with every support class, so counting on it needs no double and no rebinding,
     * and it is the one mechanism for this assertion across menus, languages and strings.
     */
    public function test_the_flush_every_menu_write_ends_with_clears_the_cache(): void
    {
        $cache = $this->container->get(ApcuCache::class);
        $before = $cache->clears;

        $this->container->get(MenuApiSupport::class)->flush();

        $this->assertSame($before + 1, $cache->clears, 'every menu and routing write clears APCu, or the floor keeps the old routing for 12 hours');
    }

    /**
     * And the execution half: clear() reports whether it actually called apcu_clear_cache(), which returns true
     * even here, where `apc.enable_cli` is 0 and the clear has no observable effect. A guard that short-circuited
     * the call would return false.
     */
    public function test_the_cache_clear_reaches_apcu(): void
    {
        $this->assertTrue(
            $this->container->get(ApcuCache::class)->clear(),
            'the extension is loaded in this environment, so false means the call was skipped, not that it failed'
        );
    }

    /** The call itself, with comments stripped, so a docblock naming apcu_clear_cache cannot stand in for it. */
    public function test_the_cache_clear_is_a_call_and_not_a_comment(): void
    {
        $method = new ReflectionMethod(ApcuCache::class, 'clear');
        $lines = file((string) $method->getFileName());
        $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $code = '';
        foreach (token_get_all('<?php ' . $body) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringContainsString('apcu_clear_cache()', $code);
    }

    /**
     * Copying content over an item that already exists leaves that item's routing alone (I2). It used to replace
     * the whole set from the source, so copying a section into a menu that already had it dropped every route the
     * target held and the source did not - `Pass` and `Receipts` among them - from CopySection, CopyItems and
     * CreateMenu, and left the target section's own list describing routing that no longer existed. Routing is not
     * menu content; it says which station cooks the thing, and it is edited on the item and its section.
     */
    public function test_copying_over_an_existing_item_leaves_its_routes_alone(): void
    {
        $bar = $this->printer();
        $bill = $this->printer(receipt: true);
        $sourceMenu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $sourceSection = MenuEntitiesTest::makeSection($this->em, $sourceMenu, 'Grill');
        $source = $this->item($sourceSection, 'Souvlaki', printers: [$bar]);
        $source->setPrice(9.0);
        $targetMenu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $targetSection = MenuEntitiesTest::makeSection($this->em, $targetMenu, 'Grill');
        $target = $this->item($targetSection, 'Souvlaki', printers: [$bill]);
        $target->setPrice(5.0);
        $this->em->flush();

        $result = $this->container->get(MenuCopyService::class)->copyItems([$source], [$targetMenu], true);
        $this->em->flush();

        $this->assertSame(['copied' => 1, 'skipped' => 0], $result, 'premise: it overwrote the existing item');
        $this->assertSame(9.0, $target->getPrice(), 'the content was copied');
        $this->assertSame([$bill->getId()], $this->itemRoutes($target), 'the routing was not');
        $this->assertSame([$bar->getId()], $this->itemRoutes($source), 'and the source is untouched');
    }
}
