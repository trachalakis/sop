<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\UpdateItem;
use Application\Actions\Admin\Api\Sections\SectionWriter;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use Domain\Services\CategoryRouting;
use ReflectionMethod;
use ReflectionProperty;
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
     * A printer of this install's shape. `isReceiptPrinter` is set by reflection: setHasReceiptPrinter() assigns a
     * dynamic property (spec 1.6), so no setter can initialise the typed one.
     */
    private function printer(bool $active = true, bool $receipt = false, bool $utility = false, PrinterRole $role = PrinterRole::kitchen): Printer
    {
        $printer = new Printer();
        $printer->setName('route-' . bin2hex(random_bytes(5)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter($utility);
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, $receipt);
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

        $counts = $this->routing()->setForSection($section, [$kitchen, $bar], [$kitchen, $bar]);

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

        $counts = $this->routing()->setForSection($section, [$kitchen], [$kitchen]);

        $this->assertSame(1, $counts['archivedSkipped']);
        $this->assertSame([], $this->itemRoutes($gone), 'set-all must not mint rows for archived items');
    }

    public function test_setting_a_section_leaves_another_section_on_the_same_printer_untouched(): void
    {
        $f = $this->scenario();
        $kitchen = $f['kitchen'];
        $neighbour = $f['all'];
        $neighbourItems = $neighbour->getMenuItems()->toArray();

        $this->routing()->setForSection($f['some'], [], [$kitchen, $f['bar']]);

        $this->assertSame('all', $this->routing()->stateFor($neighbour, $kitchen));
        foreach ($neighbourItems as $item) {
            $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'a write is scoped to its own section');
        }
        foreach ($f['some']->getMenuItems() as $item) {
            $this->assertSame([], $this->itemRoutes($item), 'clearing a cell clears its own items');
        }
    }

    public function test_both_routing_tables_agree_after_a_write(): void
    {
        $f = $this->scenario();
        $expected = $this->ids([$f['kitchen'], $f['bar']]);

        $this->routing()->setForSection($f['none'], [$f['kitchen'], $f['bar']], [$f['kitchen'], $f['bar']]);

        $this->assertSame($expected, $this->sectionRoutes($f['none']), 'menu_sections_printers, which the Menus drawer shows');
        foreach ($f['none']->getMenuItems() as $item) {
            $this->assertSame($expected, $this->itemRoutes($item), 'menu_items_printers, the only table that routes');
        }
        $this->assertSame($expected, $this->ids($this->routing()->printersForSection($f['none'])));
    }

    public function test_the_section_writer_goes_through_the_service(): void
    {
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki');
        $this->em->flush();

        $errors = $this->container->get(SectionWriter::class)->apply($section, ['printerIds' => [$kitchen->getId()]]);
        $this->em->flush();

        $this->assertNull($errors);
        $this->assertSame([$kitchen->getId()], $this->sectionRoutes($section));
        $this->assertSame(
            [$kitchen->getId()],
            $this->itemRoutes($item),
            'the Menus drawer must route the items too, or the two screens give two answers'
        );
    }

    public function test_the_section_writer_still_refuses_an_unknown_printer(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $this->em->flush();
        $writer = $this->container->get(SectionWriter::class);

        $this->assertSame(['printerIds' => 'Άγνωστος εκτυπωτής'], $writer->validate(['printerIds' => [999999]]));
        $this->assertSame(['printerIds' => 'Άγνωστος εκτυπωτής'], $writer->apply($section, ['printerIds' => [999999]]));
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
        $this->routing()->setForSection($section, [$kitchen], [$kitchen]);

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

        $this->routing()->setForSection($section, [$kitchen], [$kitchen]);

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

        $this->routing()->setForSection($section, [$bar], [$kitchen, $bar]);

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

        $this->routing()->setForSection($section, [$kitchen], [$kitchen]);

        $this->assertSame($this->ids([$elsewhere, $kitchen]), $this->itemRoutes($item), 'a caller only decides for what it governs');

        $this->routing()->setForSection($section, [$kitchen], [$kitchen, $elsewhere]);

        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'and decides for it as soon as it does');
    }

    /**
     * The Menus drawer governs every printer it lists - MenuApiSupport::activePrinters(), which includes bill
     * printers - so unchecking `Receipts` there removes it. An editor that applied half of a click would be worse
     * than one that applied none, because the owner believes it took. A route to an inactive printer, which the
     * drawer cannot show, is still preserved.
     */
    public function test_the_section_writer_removes_a_bill_printer_the_owner_unchecked(): void
    {
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $retired = $this->printer(active: false);
        $kitchen = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = $this->item($section, 'Souvlaki', printers: [$bill, $retired]);
        $this->em->flush();

        $errors = $this->container->get(SectionWriter::class)->apply($section, ['printerIds' => [$kitchen->getId()]]);
        $this->em->flush();

        $this->assertNull($errors);
        $this->assertSame(
            $this->ids([$retired, $kitchen]),
            $this->itemRoutes($item),
            'the unchecked bill printer goes; the inactive one, which the drawer never showed, stays'
        );
        $this->assertSame([$kitchen->getId()], $this->sectionRoutes($section), 'the mirror holds what was sent');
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
        $this->assertSame(count($ids), count(array_unique($ids)), 'one row per section');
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
     * Every routing write clears APCu, or the change takes up to 12 hours to reach the floor: every waiter app
     * reads `/admin/graph-ql?useCachedResults=true`, cached with a 43,200-second TTL.
     *
     * This asserts the call site rather than its effect, because `apc.enable_cli` is 0 in this environment, so
     * nothing stored survives to be observed cleared. Comments are stripped from the method's source first, so a
     * docblock that merely names `apcu_clear_cache` cannot stand in for the call.
     */
    public function test_a_routing_write_clears_the_apcu_cache(): void
    {
        $method = new ReflectionMethod(CategoryRouting::class, 'setForSection');
        $lines = file((string) $method->getFileName());
        $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $code = '';
        foreach (token_get_all('<?php ' . $body) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringContainsString('apcu_clear_cache()', $code, 'setForSection() must clear APCu');
    }
}
