<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\UpdateItem;
use Application\Actions\Admin\Api\Printers\UpdatePrinter;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Actions\Admin\Api\Sections\SectionWriter;
use Application\Actions\Admin\Api\Sections\UpdateSection;
use Application\Serializers\MenuSectionSerializer;
use Doctrine\ORM\PersistentCollection;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\ApcuCache;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\QueryLog;
use Domain\Services\MenuCopyService;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use Domain\Services\CategoryRouting;
use ReflectionMethod;
use Tests\Support\ApiTestCase;

/**
 * `Domain\Services\CategoryRouting`, the one owner of category -> printer routing (spec
 * 2026-10-30-printers-page-design 1.5/1.6).
 *
 * Everything this test touches it seeds itself, under printer names no real printer has: the install's `printers`,
 * `menu_items_printers` and `menu_sections_printers` rows are the owner's live data, and the transaction
 * DatabaseTestCase opens around every test is rolled back. The assertions read the two join tables in SQL rather
 * than the object graph, because what has to agree is the tables.
 */
final class CategoryRoutingTest extends ApiTestCase
{
    private function routing(): CategoryRouting
    {
        return $this->container->get(CategoryRouting::class);
    }

    /**
     * A routing write as a caller performs it: the service mutates, the caller commits. setForSection() does not
     * flush, so a later failure in the same request cannot leave routing committed and the rest lost, and the cache
     * clear stays with the commit (MenuApiSupport::flush()).
     *
     * @param Printer[] $printers @param Printer[] $governed @return array{items:int, archivedSkipped:int}
     */
    private function write(MenuSection $section, array $printers, array $governed): array
    {
        $counts = $this->routing()->setForSection($section, $printers, $governed);
        $this->em->flush();

        return $counts;
    }

    /**
     * A printer of this install's shape. `isReceiptPrinter` goes through `setIsReceiptPrinter()`, which replaced
     * `setHasReceiptPrinter()` (spec 1.6: that one assigned a dynamic property), and is set before setRole(),
     * which reads it.
     */
    private function printer(bool $active = true, bool $receipt = false, bool $utility = false, PrinterRole $role = PrinterRole::kitchen): Printer
    {
        $printer = new Printer();
        $printer->setName('route-' . bin2hex(random_bytes(5)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter($utility);
        $printer->setIsReceiptPrinter($receipt);
        $printer->setRole($role);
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

    /**
     * The fixture the four states need at once: one section with every item routed, one with some, one with none,
     * one with no items at all, and one whose items are all archived. `some` is not hypothetical - 9 of the 144
     * live cells are partial - so no two of these may coincide.
     *
     * @return array<string, mixed>
     */
    private function scenario(): array
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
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

    /** The printers the section mirror holds. @return int[] */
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

    public function test_the_four_cell_states_are_distinguished(): void
    {
        $f = $this->scenario();
        $routing = $this->routing();

        $this->assertSame('all', $routing->stateFor($f['all'], $f['kitchen']));
        $this->assertSame('some', $routing->stateFor($f['some'], $f['kitchen']), 'a partial section is not a checkbox');
        $this->assertSame('none', $routing->stateFor($f['none'], $f['kitchen']));
        $this->assertSame('empty', $routing->stateFor($f['empty'], $f['kitchen']), 'a section with no items has no state to show');
        $this->assertSame('none', $routing->stateFor($f['all'], $f['bar']), 'a second column is read on its own');
    }

    public function test_a_section_whose_items_are_all_archived_reports_empty(): void
    {
        $f = $this->scenario();

        // One of its two items IS routed to this printer: were archived items counted, this cell would read `some`.
        $this->assertSame('empty', $this->routing()->stateFor($f['archived'], $f['kitchen']));
    }

    public function test_setting_a_section_routes_every_non_archived_item(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $live = $this->item($section, 'Active');
        // Inactive is NOT archived: an inactive item can be reactivated and must keep its routing, so it is in
        // the write set. 46 of the live `Pass` section's 285 items are in exactly this state.
        $inactive = $this->item($section, 'Inactive', active: false);
        $gone = $this->item($section, 'Archived', archived: true);
        $this->em->flush();

        $counts = $this->write($section, [$kitchen, $bar], [$kitchen, $bar]);

        $this->assertSame(['items' => 2, 'archivedSkipped' => 1], $counts, 'the write reports what it did');
        $expected = $this->ids([$kitchen, $bar]);
        $this->assertSame($expected, $this->itemRoutes($live));
        $this->assertSame($expected, $this->itemRoutes($inactive), 'an inactive item is routed: it is not archived');
        $this->assertSame([], $this->itemRoutes($gone));
    }

    public function test_setting_a_section_leaves_an_archived_item_unrouted(): void
    {
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $gone = $this->item($section, 'Archived', archived: true);
        $this->item($section, 'Active');
        $this->em->flush();

        $counts = $this->write($section, [$kitchen], [$kitchen]);

        $this->assertSame(1, $counts['archivedSkipped']);
        $this->assertSame([], $this->itemRoutes($gone), 'set-all must not mint rows for archived items');
    }

    public function test_setting_a_section_leaves_another_section_on_the_same_printer_untouched(): void
    {
        $f = $this->scenario();
        $kitchen = $f['kitchen'];
        $neighbour = $f['all'];
        $neighbourItems = $neighbour->getMenuItems()->toArray();

        $this->write($f['some'], [], [$kitchen, $f['bar']]);

        $this->assertSame('all', $this->routing()->stateFor($neighbour, $kitchen));
        foreach ($neighbourItems as $item) {
            $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'a write is scoped to its own section');
        }
        foreach ($f['some']->getMenuItems() as $item) {
            $this->assertSame([], $this->itemRoutes($item), 'clearing a cell clears its own items');
        }
    }

    /**
     * What the two tables hold after a write, in the only fixture that can tell the strong reading from the weak
     * one: the governed set is wider than the printer list, and the items already hold a route outside it. So the
     * mirror holds **exactly what was sent** while the items hold that **plus their ungoverned routes** - the two
     * tables agree about the write, not about the union, and a test that passed the same list as both $printers and
     * $governed over items holding nothing else could not have seen the difference.
     */
    public function test_the_mirror_holds_what_was_sent_and_the_items_hold_that_plus_their_ungoverned_routes(): void
    {
        $f = $this->scenario();
        $retired = $this->printer(active: false);
        $section = $f['none'];
        foreach ($section->getMenuItems() as $item) {
            $item->setPrinters(new ArrayCollection([$retired]));
        }
        $this->em->flush();

        $this->write($section, [$f['kitchen']], [$f['kitchen'], $f['bar']]);

        $this->assertSame([$f['kitchen']->getId()], $this->sectionRoutes($section), 'the mirror: exactly what was sent');
        foreach ($section->getMenuItems() as $item) {
            $this->assertSame($this->ids([$retired, $f['kitchen']]), $this->itemRoutes($item), 'the items: that plus what this caller does not govern');
        }
        $this->assertSame($this->ids([$retired, $f['kitchen']]), $this->ids($this->routing()->printersForSection($section)));
    }

    /**
     * The fixture the first round was missing, and the state of 65 of the 72 live sections: a section whose
     * **mirror disagrees with its items** - 0 rows in menu_sections_printers, real routes in menu_items_printers.
     *
     * The drawer prefilled `printerIds` from the mirror (MenuSectionSerializer read $section->getPrinters()) and
     * menus.js resent it on every save, so once SectionWriter routed items, fixing a typo in a category name would
     * have cleared every route in that section - 684 of them across 65 sections - and the cache clear would have
     * pushed the emptiness to the floor within seconds. The body here is the one the page sends for a typo fix.
     */
    public function test_a_category_save_shaped_like_the_page_leaves_every_route_intact(): void
    {
        $f = $this->scenario();
        $section = $f['all'];
        $id = $section->getId();
        $items = $section->getMenuItems()->toArray();
        $this->assertSame([], $this->sectionRoutes($section), 'premise: the mirror holds nothing');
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
            'and the payload reports the real routes, not the empty mirror'
        );
    }

    /**
     * Ruling 14: the drawer's printer control is read-only, so `printerIds` is refused rather than applied. A
     * silent drop would be the same class of lie as the control it replaces - the owner would be shown a save that
     * took and a routing change that never happened - so the message names where routing is edited.
     */
    public function test_the_section_writer_refuses_printer_ids_and_says_where_routing_moved(): void
    {
        $f = $this->scenario();
        $section = $f['all'];
        $id = $section->getId();
        $items = $section->getMenuItems()->toArray();
        $writer = $this->container->get(SectionWriter::class);

        $this->assertSame(['printerIds' => SectionWriter::ROUTING_MOVED], $writer->validate(['printerIds' => []]));
        $this->assertSame(['printerIds' => SectionWriter::ROUTING_MOVED], $writer->apply($section, ['printerIds' => []]));
        $this->assertStringContainsString('Εκτυπωτές', SectionWriter::ROUTING_MOVED);

        // The old client body: menus.js sent printerIds on every category save.
        $response = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $id, [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Σαλάτες']],
            'printerIds' => [$f['bar']->getId()],
        ], ['id' => (string) $id]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(SectionWriter::ROUTING_MOVED, $this->json($response)['error']['fields']['printerIds']);
        foreach ($items as $item) {
            $this->assertSame([$f['kitchen']->getId()], $this->itemRoutes($item), 'nothing was written');
        }

        // A malformed value too: the parser used to answer "Αναμενόταν λίστα εκτυπωτών" and UpdateSection merges
        // the parser's errors first, so the client was told to fix the shape of a field that no longer exists.
        $malformed = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $id, [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Σαλάτες']],
            'printerIds' => 'x',
        ], ['id' => (string) $id]);

        $this->assertSame(422, $malformed->getStatusCode());
        $this->assertSame(SectionWriter::ROUTING_MOVED, $this->json($malformed)['error']['fields']['printerIds'], 'the refusal wins over the shape complaint');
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
     * Spec 1.6: 285 live items are routed to the utility printer `Pass` and every save of them returned 422. A
     * printers page that can set routing the Menus page then refuses to save is incoherent, so a printer of each
     * role - and a utility printer - is now savable.
     */
    public function test_an_item_routed_to_a_utility_printer_can_be_saved(): void
    {
        $utility = $this->printer(utility: true);
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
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
     * 286 for `Pass` -- naming an id the drawer no longer shows a chip for and the matrix no longer draws a column
     * for. The owner could neither see nor clear what was refusing the save.
     *
     * The park goes through the printers API rather than through the entity, because the seam is between the two
     * pages and not inside either: the drawer the owner clicks is what has to leave the item saveable.
     *
     * `CategoryRouting::setForSection()` already assumes an item may hold a route to a printer outside the governed
     * set and preserves it rather than refusing it; the assertion below is that the two now agree.
     */
    public function test_an_item_stays_saveable_after_its_printer_is_parked(): void
    {
        $parked = $this->printer();
        $active = $this->printer(role: PrinterRole::bar);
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
     * The matrix shows only active non-`bill` printers, so a plain replace would silently drop the one live route
     * to `Receipts` the first time the owner touched that item's section. "Left alone" has to mean preserved on
     * write, not merely absent from the columns.
     */
    public function test_a_write_preserves_a_route_to_a_bill_printer(): void
    {
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$bill]);
        $this->em->flush();
        $this->assertSame(PrinterRole::bill, $bill->getRole(), 'premise: a receipt printer reports the bill role');

        // The matrix governs its columns: the active non-`bill` printers. The bill printer is not one of them.
        $this->write($section, [$kitchen], [$kitchen]);

        $this->assertSame($this->ids([$bill, $kitchen]), $this->itemRoutes($item), 'the bill route survives the write');
    }

    public function test_a_write_preserves_a_route_to_an_inactive_printer(): void
    {
        $retired = $this->printer(active: false);
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$retired]);
        $this->em->flush();

        $this->write($section, [$kitchen], [$kitchen]);

        $this->assertSame($this->ids([$retired, $kitchen]), $this->itemRoutes($item), 'an inactive printer is not a column, so it is not governed');
    }

    /** A printer the matrix does govern is removed by a write that omits it - preservation is not a free pass. */
    public function test_a_write_removes_a_printer_the_matrix_governs(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$kitchen, $bar]);
        $this->em->flush();

        $this->write($section, [$bar], [$kitchen, $bar]);

        $this->assertSame([$bar->getId()], $this->itemRoutes($item));
    }

    /**
     * The governed set is a parameter, not the hard-coded "preserve bill and inactive" the first draft shipped.
     *
     * A printer outside it survives a write even when it is an ordinary active kitchen printer the matrix does
     * show - the service holds no opinion about columns - and the same printer becomes removable the moment a
     * caller governs it. A fixture whose governed set equalled the printer list cannot tell those two apart, which
     * is why this test names a third printer that is neither.
     */
    public function test_a_printer_outside_the_governed_set_is_preserved_until_a_caller_governs_it(): void
    {
        $kitchen = $this->printer();
        $elsewhere = $this->printer(role: PrinterRole::bar);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$elsewhere]);
        $this->em->flush();
        $this->assertTrue($elsewhere->getIsActive(), 'premise: nothing about this printer makes it special');
        $this->assertNotSame(PrinterRole::bill, $elsewhere->getRole());

        $this->write($section, [$kitchen], [$kitchen]);

        $this->assertSame($this->ids([$elsewhere, $kitchen]), $this->itemRoutes($item), 'a caller only decides for what it governs');

        $this->write($section, [$kitchen], [$kitchen, $elsewhere]);

        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'and decides for it as soon as it does');
    }

    /**
     * The inverse lookup Task 4's serializer needs for `routeNames`: deriving it outside this service would put a
     * second routing query outside the single owner. It answers from the item table, the one that routes, so a
     * partially routed section counts and an all-archived one does not.
     */
    public function test_sections_for_printer_lists_every_section_with_a_routed_item(): void
    {
        $f = $this->scenario();

        $sections = $this->routing()->sectionsForPrinter($f['kitchen']);
        $ids = array_map(fn (MenuSection $s) => $s->getId(), $sections);

        $this->assertContains($f['all']->getId(), $ids);
        $this->assertContains($f['some']->getId(), $ids, 'a partial section still routes here');
        $this->assertNotContains($f['none']->getId(), $ids);
        $this->assertNotContains($f['empty']->getId(), $ids);
        $this->assertNotContains($f['archived']->getId(), $ids, 'an archived item does not put its section on a printer');
        // Not "one row per section": Doctrine's object hydrator dedupes root entities whatever the SQL says, so
        // that claim cannot fail. This one can - the list is compared with the same question asked in SQL.
        $expected = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT mi.menu_section_id FROM menu_items_printers mip
               JOIN menu_items mi ON mi.id = mip.menu_item_id
              WHERE mip.station_id = ? AND mi.is_archived = false
              ORDER BY mi.menu_section_id',
            [$f['kitchen']->getId()]
        ));
        sort($ids);
        $this->assertSame($expected, $ids, 'the same question asked in SQL');
        $this->assertSame([], $this->routing()->sectionsForPrinter($f['bar']), 'nothing routes to the second printer yet');
    }

    public function test_printers_for_section_reports_the_routes_its_items_hold(): void
    {
        $f = $this->scenario();
        $routing = $this->routing();

        $this->assertSame($this->ids([$f['kitchen']]), $this->ids($routing->printersForSection($f['some'])));
        $this->assertSame([], $routing->printersForSection($f['none']));
        $this->assertSame([], $routing->printersForSection($f['empty']));
        $this->assertSame([], $routing->printersForSection($f['archived']), 'archived items are not routes');
    }

    /**
     * The service does not commit. Flushing inside it wrote routing while the caller's translations and option
     * groups were still pending, so a later failure in the same request - duplicate translation pairs are a live
     * shape, see migrations/dedupe_menu_item_translations.php - left routing written and APCu cleared with
     * everything else lost. The caller flushes, and the cache clear goes with that flush.
     */
    public function test_the_write_does_not_commit_until_the_caller_flushes(): void
    {
        $f = $this->scenario();
        $section = $f['none'];

        $counts = $this->routing()->setForSection($section, [$f['kitchen']], [$f['kitchen'], $f['bar']]);

        $this->assertSame(2, $counts['items'], 'the write did happen, in memory');
        foreach ($section->getMenuItems() as $item) {
            $this->assertSame([], $this->itemRoutes($item), 'and nothing is in the table until the caller flushes');
        }
        $this->assertSame([], $this->sectionRoutes($section));

        $this->em->flush();

        foreach ($section->getMenuItems() as $item) {
            $this->assertSame([$f['kitchen']->getId()], $this->itemRoutes($item));
        }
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
        $bar = $this->printer(role: PrinterRole::bar);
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
     * The cache clear, where it now lives. setForSection() does not flush and does not clear: the clear belongs
     * with the commit, after it and never before, or a reader in the window between them refills the cache from
     * uncommitted state. MenuApiSupport::flush() is that commit, and every menu write already ends with it.
     *
     * This is the reachability half - that the flush reaches ApcuCache - which a search of the source for
     * `apcu_clear_cache` cannot give: `if (false && function_exists(...))` would satisfy such a search. The
     * container shares one ApcuCache with every support class, so counting on it needs no double and no rebinding,
     * and it is the one mechanism for this assertion across menus, languages and strings.
     */
    public function test_the_flush_a_routing_write_must_use_clears_the_cache(): void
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
     * CreateMenu, and left the target section's mirror describing routing that no longer existed. Routing is not
     * menu content; it says which station cooks the thing, and the Printers page owns it.
     */
    public function test_copying_over_an_existing_item_leaves_its_routes_alone(): void
    {
        $bar = $this->printer(role: PrinterRole::bar);
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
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
