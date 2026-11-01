<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Actions\Admin\Api\PrinterRoutes\ApplyToAllMenus;
use Application\Actions\Admin\Api\PrinterRoutes\ListRoutes;
use Application\Actions\Admin\Api\PrinterRoutes\RouteMatrix;
use Application\Actions\Admin\Api\PrinterRoutes\UpdateRoute;
use Application\Serializers\MenuSerializer;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\ApcuCache;
use Domain\Services\CategoryRouting;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

/**
 * The routing matrix API: `GET /admin/api/printer-routes`, `PUT /admin/api/printer-routes/{sectionId}` and
 * `POST /admin/api/printer-routes/apply-all` (spec 2026-10-30-printers-page-design 1.5).
 *
 * **This is the surface where a mistake costs the owner data.** `menu_items_printers` is the only table that routes
 * anything at print time, it holds 859 hand-made rows across 65 of 72 live categories, and it has no foreign key on
 * either column. So every write claim here is read back off that table in SQL -- `station_id`, which is what the
 * printer column is called -- and never off the response the action chose to send.
 *
 * Every printer, menu, section and item a test touches it seeds itself, printers under `route-<hex>` names and
 * categories under random ones: the install's rows are the owner's live data, the transaction DatabaseTestCase
 * opens around every test is rolled back, and a fixture category named after a live one would make apply-all write
 * to it.
 */
final class PrinterRoutesApiTest extends ApiTestCase
{
    // ---------------------------------------------------------------- fixtures

    /**
     * A printer of this install's shape. `isReceiptPrinter` is set before `setRole()`, which reads it (both
     * normalise toward `is_receipt_printer`; see Printer::getRole()).
     */
    private function printer(
        bool $active = true,
        bool $receipt = false,
        bool $utility = false,
        PrinterRole $role = PrinterRole::kitchen
    ): Printer {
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

    private function menu(): Menu
    {
        return MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
    }

    /** An item of this section. `archived` and `active` are different columns and are set independently. */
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
     * A category name no live category has. Apply-all matches by name across every menu in the install, so a
     * fixture named `Επιδόρπια` would write the owner's routing.
     */
    private function categoryName(string $label): string
    {
        return $label . '-' . bin2hex(random_bytes(4));
    }

    /**
     * The fixture the four states need at once, in one menu: every item routed, some, none, no items at all, and
     * one whose only items are archived. No two of these may coincide -- 9 of the 144 live cells are partial and 12
     * are item-less.
     *
     * @return array<string, mixed>
     */
    private function grid(): array
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $menu = $this->menu();

        $all = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('All'), 1);
        $this->item($all, 'A1', printers: [$kitchen]);
        $this->item($all, 'A2', printers: [$kitchen]);

        $some = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Some'), 2);
        $this->item($some, 'S1', printers: [$kitchen]);
        $this->item($some, 'S2');

        $none = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('None'), 3);
        $this->item($none, 'N1');

        $empty = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Empty'), 4);

        // Its one item IS routed to $kitchen: were archived items counted, this cell would read `all`.
        $archived = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Archived'), 5);
        $this->item($archived, 'R1', archived: true, printers: [$kitchen]);

        $this->em->flush();

        return compact('menu', 'kitchen', 'bar', 'all', 'some', 'none', 'empty', 'archived');
    }

    // ---------------------------------------------------------------- the endpoints

    /** @return array{0: int, 1: array} */
    private function list(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/printer-routes')->withQueryParams($query);
        $response = $this->container->get(ListRoutes::class)($request, new Response());

        return [$response->getStatusCode(), $this->json($response)];
    }

    /**
     * A write. `columnIds` -- the set of columns the page drew, which the server requires and compares against its
     * own -- is filled in from the current grid unless the test is about it, so each test says only what it is
     * about. `test_a_write_refuses_a_grid_drawn_before_the_columns_changed` is the one that pins it.
     *
     * @return array{0: int, 1: array}
     */
    private function write(MenuSection $section, array $body): array
    {
        if (!array_key_exists('columnIds', $body)) {
            $body['columnIds'] = $this->currentColumnIds();
        }
        $id = (string) $section->getId();
        $response = $this->call(UpdateRoute::class, 'PUT', '/admin/api/printer-routes/' . $id, $body, ['sectionId' => $id]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    /** The columns the server would govern right now, read from the grid itself. @return int[] */
    private function currentColumnIds(): array
    {
        [, $payload] = $this->list();

        return $this->columnIds($payload);
    }

    /** @return array{0: int, 1: array} */
    private function applyAll(array $body): array
    {
        $response = $this->call(ApplyToAllMenus::class, 'POST', '/admin/api/printer-routes/apply-all', $body);

        return [$response->getStatusCode(), $this->json($response)];
    }

    // ---------------------------------------------------------------- reads

    /** The payload's row for this section. */
    private function rowFor(array $payload, MenuSection $section): array
    {
        foreach ($payload['rows'] as $row) {
            if ($row['sectionId'] === $section->getId()) {
                return $row;
            }
        }

        $this->fail('no row for section ' . $section->getId() . ' in ' . json_encode($payload['rows'], JSON_UNESCAPED_UNICODE));
    }

    /** The state of one cell of the payload. */
    private function cell(array $payload, MenuSection $section, Printer $printer): string
    {
        foreach ($this->rowFor($payload, $section)['cells'] as $cell) {
            if ($cell['printerId'] === $printer->getId()) {
                return $cell['state'];
            }
        }

        $this->fail('printer ' . $printer->getId() . ' is not a column');
    }

    /** @return int[] the ids of the payload's columns */
    private function columnIds(array $payload): array
    {
        return array_map(fn (array $p) => $p['id'], $payload['printers']);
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

    /** The name the default language holds for this category, as the matrix reads it. */
    private function rename(MenuSection $section, string $name): void
    {
        $translation = $section->getTranslationFor($this->defaultLanguage());
        $this->assertNotNull($translation, 'the fixture names every active language');
        $translation->setName($name);
        $this->em->flush();
    }

    // ---------------------------------------------------------------- the matrix

    /**
     * The four states, each of them distinct, and `empty` separately for a category whose only items are archived.
     *
     * `some` and `empty` are the two that cost data if they are collapsed: a checkbox showing `some` as on-or-off
     * rewrites 9 live cells on the first click, and a vacuous `all` on an item-less category -- 12 live cells --
     * invites a click that writes nothing.
     */
    public function test_the_matrix_publishes_the_four_cell_states(): void
    {
        $f = $this->grid();

        [$status, $payload] = $this->list(['menu' => (string) $f['menu']->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(CategoryRouting::STATE_ALL, $this->cell($payload, $f['all'], $f['kitchen']));
        $this->assertSame(CategoryRouting::STATE_SOME, $this->cell($payload, $f['some'], $f['kitchen']));
        $this->assertSame(CategoryRouting::STATE_NONE, $this->cell($payload, $f['none'], $f['kitchen']));
        $this->assertSame(CategoryRouting::STATE_EMPTY, $this->cell($payload, $f['empty'], $f['kitchen']));
        $this->assertSame(
            CategoryRouting::STATE_EMPTY,
            $this->cell($payload, $f['archived'], $f['kitchen']),
            'a category whose only items are archived has no state to show, even though that item is routed here'
        );

        // Past the constants: each state is reached by its own predicate, so a reader that answered one of them
        // for two different shapes would be caught here rather than by the four assertions above.
        $states = array_map(
            fn (MenuSection $s) => $this->cell($payload, $s, $f['kitchen']),
            [$f['all'], $f['some'], $f['none'], $f['empty']]
        );
        $this->assertSame($states, array_unique($states), 'four shapes, four answers: ' . implode(',', $states));

        // And the second column is read on its own: nothing routes to $bar at all.
        $this->assertSame(CategoryRouting::STATE_NONE, $this->cell($payload, $f['all'], $f['bar']));
        $this->assertSame(CategoryRouting::STATE_NONE, $this->cell($payload, $f['some'], $f['bar']));
    }

    /**
     * A cell counts the routes to ITS printer. With every column answering from the same count, a category routed
     * wholly to one printer and partly to another would publish one state for both.
     */
    public function test_a_cell_counts_only_its_own_printer(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Mixed'), 1);
        $this->item($section, 'M1', printers: [$kitchen, $bar]);
        $this->item($section, 'M2', printers: [$kitchen]);
        $this->em->flush();

        [, $payload] = $this->list(['menu' => (string) $menu->getId()]);

        $this->assertSame(CategoryRouting::STATE_ALL, $this->cell($payload, $section, $kitchen));
        $this->assertSame(CategoryRouting::STATE_SOME, $this->cell($payload, $section, $bar));
    }

    /**
     * Every row says how many items a write to it would touch, which is the only number that can tell the owner what
     * a destructive click COSTS before it happens.
     *
     * Clicking a cell that reads `all` removes that category's route from every one of these items -- up to 55 on
     * the largest live category -- and the grid holds cell states and nothing else, so a confirmation can name the
     * number only if the server publishes it. It is the WRITABLE count: the archived row's one item is routed to
     * `$kitchen` and still does not count, which is the same rule the cell states are read by.
     *
     * The four rows carry four different counts, so a reader that answered any one of them for another would be
     * caught here rather than by a single row's assertion.
     */
    public function test_every_row_says_how_many_items_a_write_would_touch(): void
    {
        $f = $this->grid();

        [, $payload] = $this->list(['menu' => (string) $f['menu']->getId()]);

        $counts = array_map(
            fn (MenuSection $s) => $this->rowFor($payload, $s)['itemCount'],
            ['all' => $f['all'], 'none' => $f['none'], 'empty' => $f['empty'], 'archived' => $f['archived']]
        );
        $this->assertSame(['all' => 2, 'none' => 1, 'empty' => 0, 'archived' => 0], $counts);
        $this->assertSame(
            0,
            $counts['archived'],
            'the archived row\'s only item is routed to the kitchen printer and still is not in the write set'
        );
    }

    /**
     * The columns: active, non-`bill`. A utility printer IS a column -- `is_utility_printer` says which device the
     * shopping list prints on, not whether a menu item may route there, and 285 live items route to the utility
     * printer `Pass` (spec 1.6).
     */
    public function test_the_columns_are_active_non_bill_printers(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $utility = $this->printer(utility: true);
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $parked = $this->printer(active: false);
        $this->em->flush();

        [, $payload] = $this->list();
        $columns = $this->columnIds($payload);

        $this->assertContains($kitchen->getId(), $columns);
        $this->assertContains($bar->getId(), $columns, 'kitchen versus bar is a label, not a column policy');
        $this->assertContains($utility->getId(), $columns, 'a utility printer is a routing target');
        $this->assertNotContains($bill->getId(), $columns, 'what a receipt printer prints is bills');
        $this->assertNotContains($parked->getId(), $columns, 'a parked printer is not shown and not governed');

        // Every column carries the health the design draws its red dot from, and never invents a fifth state.
        foreach ($payload['printers'] as $column) {
            $this->assertArrayHasKey('health', $column);
            $this->assertContains($column['health'], ['seen', 'notSeen', 'neverSeen', 'inactive'], $column['name']);
        }
    }

    /**
     * A column is decided by the role the ENTITY reports, never by the raw `role` column.
     *
     * Normalisation happens on write, so a row written before `Printer::setRole()` existed -- or by a legacy page
     * that flipped `is_receipt_printer` on its own -- can hold a raw value that disagrees with the boolean. Both
     * disagreeing pairs are seeded here with raw SQL, because the setter refuses to store either.
     */
    public function test_a_column_follows_the_role_the_entity_reports_not_the_stored_one(): void
    {
        $notReally = $this->printer();          // kitchen, with `bill` left in the column behind it
        $really = $this->printer(receipt: true, role: PrinterRole::bill);   // a receipt printer labelled kitchen
        $this->em->flush();

        $connection = $this->em->getConnection();
        $connection->executeStatement("UPDATE printers SET role = 'bill' WHERE id = ?", [$notReally->getId()]);
        $connection->executeStatement("UPDATE printers SET role = 'kitchen' WHERE id = ?", [$really->getId()]);
        $this->em->refresh($notReally);
        $this->em->refresh($really);

        // The premise, read off the table rather than through the accessor the rule under test uses: these two
        // rows really do hold a `role` that disagrees with `is_receipt_printer`.
        $this->assertSame(
            [['bill', false], ['kitchen', true]],
            array_map(
                fn (array $row) => [$row['role'], (bool) $row['is_receipt_printer']],
                $this->em->getConnection()->fetchAllAssociative(
                    'SELECT role, is_receipt_printer FROM printers WHERE id IN (?, ?) ORDER BY id',
                    [$notReally->getId(), $really->getId()]
                )
            )
        );

        [, $payload] = $this->list();
        $columns = $this->columnIds($payload);

        $this->assertContains($notReally->getId(), $columns, 'a stale `bill` in the column does not hide a kitchen printer');
        $this->assertNotContains($really->getId(), $columns, 'a receipt printer is `bill` whatever the column says');
    }

    /** Rows are named in the default language, trimmed. */
    public function test_section_names_come_from_the_default_language(): void
    {
        $this->printer();
        $menu = $this->menu();
        $named = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Named'), 1);
        $this->em->flush();

        $was = $this->defaultLanguage();
        $other = $this->otherLanguage();
        $defaultName = $named->getTranslationFor($was)->getName();
        $otherName = $named->getTranslationFor($other)->getName();
        $this->assertNotSame($defaultName, $otherName, 'the fixture names the two languages differently');

        [, $payload] = $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame($defaultName, $this->rowFor($payload, $named)['name']);

        // Past the name: it is the language the `languages` row flags default that decides, not the first
        // translation or the lowest language id. Moving the flag moves the label, which is also what makes the
        // claim "from the default language" different from "from whatever translation comes first".
        // Two flushes, and in this order. `languages_single_default_uniq` is a partial unique index on
        // `is_default`, so clearing the old flag and setting the new one in ONE unit of work raises 23505 whenever
        // Doctrine happens to order the new row's UPDATE first -- which is identity-map order, not anything a test
        // controls.
        $was->setIsDefault(false);
        $this->em->flush();
        $other->setIsDefault(true);
        $this->em->flush();

        [, $moved] = $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame($otherName, $this->rowFor($moved, $named)['name']);
    }

    /**
     * A blank default-language name falls back to the first non-empty translation, then to the id.
     *
     * Reachable without being a live shape: `menu_section_translations.name` is NOT NULL and every live category is
     * named, but a language added after a category was written has an EMPTY name for it until someone types one,
     * and the empty string is what the Menus page saves meanwhile.
     */
    public function test_a_blank_default_name_falls_back_to_another_language_then_to_the_id(): void
    {
        $this->printer();
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Blank'), 1);
        $this->em->flush();
        $other = $section->getTranslationFor($this->otherLanguage())->getName();
        $this->rename($section, '');

        [, $payload] = $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame($other, $this->rowFor($payload, $section)['name'], 'named in the wrong language beats not named at all');

        foreach ($section->getTranslations() as $translation) {
            $translation->setName('');
        }
        $this->em->flush();

        [, $payload] = $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame('#' . $section->getId(), $this->rowFor($payload, $section)['name'], 'never an empty chip');

        // And a name of nothing but spaces is as blank as an empty one. Judged untrimmed it would leave the row
        // labelled `''`, which apply-all -- matching on the trimmed name -- could then never match, so the
        // category would quietly drop out of "use this routing on all menus" with nothing on screen to say so.
        foreach ($section->getTranslations() as $translation) {
            $translation->setName("  \t ");
        }
        $this->em->flush();

        [, $blank] = $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame('#' . $section->getId(), $this->rowFor($blank, $section)['name'], 'whitespace is not a name');
    }

    /** A row's name is trimmed, which is also what apply-all matches on. */
    public function test_a_row_name_is_trimmed(): void
    {
        $this->printer();
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Padded'), 1);
        $this->em->flush();
        $padded = '  ' . $this->categoryName('Spaced') . "\t";
        $this->rename($section, $padded);

        [, $payload] = $this->list(['menu' => (string) $menu->getId()]);

        $this->assertSame(trim($padded), $this->rowFor($payload, $section)['name']);
    }

    /**
     * `?menu=` chooses the menu; absent, malformed or unknown opens on the first one rather than refusing.
     *
     * The menus list the client would need in order to correct its address is inside the payload a refusal would
     * withhold, so a stale `?menu=` bookmark would leave the matrix tab with nothing to show and no way back --
     * the argument the Reports page settled the same way.
     */
    public function test_an_unusable_menu_parameter_opens_on_the_first_menu(): void
    {
        $this->printer();
        // Two menus of my own, so that whichever of them is NOT the install's first menu can be the one asked
        // for. Without that the test cannot tell `?menu=` being honoured from the fallback happening to land on
        // the same menu, and a mutant that reorders the fallback AND ignores the parameter passes.
        $a = $this->menu();
        MenuEntitiesTest::makeSection($this->em, $a, $this->categoryName('A'), 1);
        $b = $this->menu();
        MenuEntitiesTest::makeSection($this->em, $b, $this->categoryName('B'), 1);
        $this->em->flush();

        // The expected first menu, from a query of this test's own rather than from the payload under test.
        $ordered = $this->em->getRepository(Menu::class)->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        $first = $ordered[0];
        $selected = $first->getId() === $a->getId() ? $b : $a;
        $this->assertNotSame($first->getId(), $selected->getId(), 'the menu asked for is not the one a fallback would pick');

        [, $chosen] = $this->list(['menu' => (string) $selected->getId()]);
        $this->assertSame($selected->getId(), $chosen['menuId']);
        // The rows really are the chosen menu's, not every menu's.
        $this->assertSame(
            $this->sectionIdsOf($selected),
            array_map(fn (array $row) => $row['sectionId'], $chosen['rows']),
            'the selected menu answers with its own categories only'
        );
        $this->assertContains($selected->getId(), array_map(fn (array $m) => $m['id'], $chosen['menus']), 'every menu is offered');
        $this->assertSame(
            $first->getId(),
            $chosen['menus'][0]['id'],
            'and the offered order is active first, then by name, independently of this payload'
        );

        [$status, $fallback] = $this->list();
        $this->assertSame(200, $status);
        $this->assertSame($first->getId(), $fallback['menuId'], 'no parameter opens on the first menu');
        $this->assertSame($this->sectionIdsOf($first), array_map(fn (array $row) => $row['sectionId'], $fallback['rows']));

        foreach ([['menu' => 'not-a-number'], ['menu' => '0'], ['menu' => '99999999999999'], ['menu' => '']] as $query) {
            [$status, $payload] = $this->list($query);
            $this->assertSame(200, $status, json_encode($query));
            $this->assertSame($first->getId(), $payload['menuId'], json_encode($query));
            $this->assertSame($fallback['rows'], $payload['rows'], json_encode($query));
        }
    }

    /** @return int[] in the order the matrix draws them: position, then id */
    private function sectionIdsOf(Menu $menu): array
    {
        $sections = $menu->getMenuSections()->toArray();
        usort($sections, fn (MenuSection $a, MenuSection $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

        return array_values(array_map(fn (MenuSection $s) => $s->getId(), $sections));
    }

    /**
     * The matrix is read in one batched pass: 144 live cells must not be 144 re-filterings of a category's items.
     *
     * Both arms are measured, because the first alone would be satisfied by a reader that costs nothing because it
     * answers nothing: the same categories with three times the columns cost the same statements, and the states
     * published are the ones the per-cell reader gives.
     */
    /**
     * The matrix must not cost a query per item: `CategoryRouting` reads routing off the item table, the only one
     * that routes, and `MenuItem::$printers` is lazy, so unprimed the live `Pass` category alone would run 265
     * SELECTs for one column.
     *
     * Both arms are measured, because the first alone would be satisfied by a reader that costs nothing because it
     * answers nothing: primed, six times the items cost the same statements; unprimed, they do not -- and the rows
     * published are identical, so priming changes the cost and nothing else.
     */
    public function test_the_matrix_costs_the_same_whatever_the_categories_hold(): void
    {
        $printers = [$this->printer(), $this->printer(role: PrinterRole::bar)];
        $this->em->flush();
        $ids = array_map(fn (Printer $p) => $p->getId(), $printers);

        $build = function (int $items) use ($printers): array {
            $menu = $this->menu();
            $sections = [];
            foreach (range(1, 2) as $i) {
                $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Cost' . $i), $i);
                foreach (range(1, $items) as $j) {
                    // Routed differently on purpose: every state is in the grid, so a reader that answered once
                    // for a whole category would be caught by the equivalence assertion below.
                    // The first category is routed whole and the second partly, so `all`, `none` and `some` are
                    // all in the grid whatever the item count.
                    $this->item($section, 'C' . $i . $j, printers: $i === 1 ? [$printers[0]] : match ($j % 3) {
                        0 => [$printers[0], $printers[1]],
                        1 => [$printers[0]],
                        default => [],
                    });
                }
                $sections[] = $section;
            }

            return [$menu, $sections];
        };

        [$smallMenu] = $build(2);
        [$largeMenu, $largeSections] = $build(12);
        $this->em->flush();

        // A fresh EntityManager per measurement, so nothing is already in an identity map. It reads only: it
        // shares the test transaction's PDO handle and no write runs on it.
        $cost = function (Menu $menu, bool $prime) use ($ids): array {
            $log = new QueryLog($this->em);
            $em = $log->em();
            $fresh = $em->getRepository(Menu::class)->find($menu->getId());
            $columns = array_values($em->getRepository(Printer::class)->findBy(['id' => $ids], ['name' => 'asc']));
            $sections = $prime
                ? $em->getRepository(MenuSection::class)->routingRowsFor($fresh)
                : MenuSerializer::sortedSections($fresh);
            $rows = RouteMatrix::rows($sections, $columns, null);

            return [count($log->selects()), $log->dump(), $rows];
        };

        [$smallCount, $smallDump, $smallRows] = $cost($smallMenu, true);
        [$largeCount, $largeDump, $largeRows] = $cost($largeMenu, true);
        [, , $unprimedSmall] = $cost($smallMenu, false);
        [$unprimedLarge, $unprimedDump] = $cost($largeMenu, false);

        $this->assertSame(
            $smallCount,
            $largeCount,
            sprintf("2 items cost %d selects, 12 cost %d\n--- 2 ---\n%s\n--- 12 ---\n%s", $smallCount, $largeCount, $smallDump, $largeDump)
        );
        $this->assertGreaterThan($largeCount, $unprimedLarge, 'unprimed, the same rows cost a query per item: ' . $unprimedDump);
        $this->assertSame($smallRows, $unprimedSmall, 'priming changes the cost and nothing else');

        // And the batched grid equals the per-cell reader, cell for cell -- which is what the cost arms could
        // otherwise have satisfied by answering nothing at all.
        $states = [];
        foreach ($largeRows as $row) {
            foreach ($row['cells'] as $cell) {
                $states[$row['sectionId'] . ':' . $cell['printerId']] = $cell['state'];
            }
        }
        $expected = [];
        $routing = $this->container->get(CategoryRouting::class);
        foreach ($largeSections as $section) {
            foreach ($printers as $printer) {
                $expected[$section->getId() . ':' . $printer->getId()] = $routing->stateFor($section, $printer);
            }
        }
        ksort($states);
        ksort($expected);
        $this->assertSame($expected, $states, 'the batched reader and stateFor() agree');
        $this->assertContains(CategoryRouting::STATE_SOME, $states, 'the grid really does hold a partial cell');
        $this->assertContains(CategoryRouting::STATE_ALL, $states);
        $this->assertContains(CategoryRouting::STATE_NONE, $states);
    }

    // ---------------------------------------------------------------- writing a cell

    /**
     * A write answers with the new counts and the recomputed row, so the page cannot drift from the database -- and
     * the counts are read back off `menu_items_printers`, not believed.
     */
    public function test_writing_a_cell_returns_the_new_counts(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Write'), 1);
        $live = $this->item($section, 'W1');
        // Inactive is NOT archived: an inactive item can be reactivated and keeps its routing, so it is written.
        // 46 of the live `Pass` category's 285 items are in exactly this state.
        $inactive = $this->item($section, 'W2', active: false);
        $gone = $this->item($section, 'W3', archived: true);
        $this->em->flush();

        [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId()]]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame($section->getId(), $payload['sectionId']);
        $this->assertSame(2, $payload['items'], 'two items were written: the archived one is not one of them');
        $this->assertSame(1, $payload['archivedSkipped']);
        // The row's own count, carried by the answer as well as by the list. That is what lets the REDRAWN row say
        // what the next click on it would cost -- but only the server half is this test's business: whether the
        // client keeps the number through `replace()` is pinned in Vitest ("still knows the row's item count after
        // a write to that row"), because it was dropped there once and nothing here could see it.
        //
        // `RouteMatrix::row(...) + $counts` is an array union and `+` keeps the left operand's value for a shared
        // key, which is why this one is not also called `items`.
        $this->assertSame(2, $payload['itemCount'], 'the answer carries the row\'s write set');
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($live));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($inactive), 'an inactive item is routed: it is not archived');
        $this->assertSame([], $this->itemRoutes($gone));
        $this->assertSame([$kitchen->getId()], $this->sectionRoutes($section), 'the mirror agrees, so the Menus drawer does too');

        // The row that comes back is the one the matrix will now draw, and it is computed, not echoed.
        $this->assertSame(CategoryRouting::STATE_ALL, $this->cellOf($payload, $kitchen));
        $this->assertSame(CategoryRouting::STATE_NONE, $this->cellOf($payload, $bar));

        [, $second] = $this->write($section, ['printerIds' => []]);
        $this->assertSame(CategoryRouting::STATE_NONE, $this->cellOf($second, $kitchen), 'and switching a column off reads none');
        $this->assertSame([], $this->itemRoutes($live));
    }

    /** The state of one cell of a single row's answer. */
    private function cellOf(array $payload, Printer $printer): string
    {
        foreach ($payload['cells'] as $cell) {
            if ($cell['printerId'] === $printer->getId()) {
                return $cell['state'];
            }
        }

        $this->fail('printer ' . $printer->getId() . ' is not in the answer');
    }

    /**
     * **The rule that keeps a matrix write from destroying routing it never showed.** Writing a cell sets the
     * item's printers to the matrix's selection PLUS every route the matrix does not govern: the one live route to
     * `Receipts` and every route to a parked printer. Without it the owner would lose both the first time they
     * touched that category.
     *
     * The other half matters as much: a column the matrix DOES show must come off when it is unchecked, or the
     * editor applies half of a click.
     */
    public function test_a_write_preserves_bill_and_parked_routes_and_still_clears_a_column(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $parked = $this->printer(active: false);
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Keep'), 1);
        $item = $this->item($section, 'K1', printers: [$kitchen, $bar, $bill, $parked]);
        $this->em->flush();

        [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId()]]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(
            $this->ids([$kitchen, $bill, $parked]),
            $this->itemRoutes($item),
            'the bill and the parked route survive; the bar column, which the matrix shows, comes off'
        );
        $this->assertSame(
            $this->ids([$kitchen]),
            $this->sectionRoutes($section),
            'the mirror takes the selection exactly: a new item in this category inherits the answer this write gave'
        );
    }

    /** The matrix may not set a printer it does not show, and says which value it refused. */
    public function test_a_write_refuses_a_printer_the_matrix_does_not_show(): void
    {
        $kitchen = $this->printer();
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $parked = $this->printer(active: false);
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Refuse'), 1);
        $item = $this->item($section, 'R1', printers: [$kitchen]);
        $this->em->flush();

        foreach (['bill' => $bill, 'parked' => $parked] as $label => $printer) {
            [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId(), $printer->getId()]]);
            $this->assertSame(422, $status, $label . ': ' . json_encode($payload, JSON_UNESCAPED_UNICODE));
            $this->assertSame('validation', $payload['error']['code'], $label);
            $this->assertArrayHasKey('printerIds', $payload['error']['fields'], $label);
        }

        [$status] = $this->write($section, ['printerIds' => [$kitchen->getId(), 2147483647]]);
        $this->assertSame(422, $status, 'and an id that is no printer at all');
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'a refused write writes nothing');
    }

    /** The bodies and addresses the two write paths refuse, each with the code the API's one error shape names. */
    public function test_the_write_paths_refuse_what_they_cannot_use(): void
    {
        $kitchen = $this->printer();
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Bad'), 1);
        $this->item($section, 'B1');
        $this->em->flush();
        $id = (string) $section->getId();

        $missing = $this->call(UpdateRoute::class, 'PUT', '/admin/api/printer-routes/' . $id, null, ['sectionId' => $id]);
        $this->assertSame(400, $missing->getStatusCode());
        $this->assertSame('bad_request', $this->json($missing)['error']['code']);

        [$status, $payload] = $this->write($section, []);
        $this->assertSame(422, $status, 'printerIds is the body, not an option');
        $this->assertSame('validation', $payload['error']['code']);

        [$status, $payload] = $this->write($section, ['printerIds' => 'all']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('printerIds', $payload['error']['fields']);

        $gone = $this->call(UpdateRoute::class, 'PUT', '/admin/api/printer-routes/999999999', ['printerIds' => []], ['sectionId' => '999999999']);
        $this->assertSame(404, $gone->getStatusCode());
        $this->assertSame('not_found', $this->json($gone)['error']['code']);

        [$status, $payload] = $this->applyAll([]);
        $this->assertSame(422, $status, 'apply-all has to be told which menu to copy from');
        $this->assertArrayHasKey('menuId', $payload['error']['fields']);

        [$status, $payload] = $this->applyAll(['menuId' => 999999999]);
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $payload['error']['code']);
    }

    /**
     * Every routing write clears the APCu store, after the flush.
     *
     * Without the clear a routing change takes up to 12 hours to reach the floor, because every waiter app reads
     * `/admin/graph-ql?useCachedResults=true` with a 43,200-second TTL -- the single most likely silent omission in
     * this sub-project (spec 1.8). `CategoryRouting` deliberately does not flush, so the clear can only arrive here.
     */
    public function test_every_routing_write_clears_the_cache(): void
    {
        $cache = $this->container->get(ApcuCache::class);
        $kitchen = $this->printer();
        $name = $this->categoryName('Cache');
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name, 1);
        $this->item($section, 'C1');
        $elsewhere = $this->menu();
        $target = MenuEntitiesTest::makeSection($this->em, $elsewhere, $name, 1);
        $copied = $this->item($target, 'C2');
        $this->em->flush();

        $before = $cache->clears;
        [$status] = $this->write($section, ['printerIds' => [$kitchen->getId()]]);
        $this->assertSame(200, $status);
        $this->assertSame($before + 1, $cache->clears, 'writing a cell');

        $before = $cache->clears;
        [$status, $payload] = $this->applyAll(['menuId' => $menu->getId()]);
        $this->assertSame(200, $status);
        $this->assertSame(1, $payload['sections'], 'apply-all really did write');
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($copied));
        $this->assertSame($before + 1, $cache->clears, 'apply-all');

        // An apply-all that matched nothing wrote nothing, and leaves the cache alone: emptying a store every
        // waiter app reads is not free, and for a no-op it buys nothing.
        $lonely = $this->menu();
        $only = MenuEntitiesTest::makeSection($this->em, $lonely, $this->categoryName('Lonely'), 1);
        $this->item($only, 'L1', printers: [$kitchen]);
        $this->em->flush();

        $before = $cache->clears;
        [$status, $payload] = $this->applyAll(['menuId' => $lonely->getId()]);
        $this->assertSame(200, $status);
        $this->assertSame(0, $payload['sections'], 'no other menu holds a category of that name');
        $this->assertSame($before, $cache->clears, 'apply-all that wrote nothing');

        // And a read clears nothing: the store is not free to empty, since every waiter app then goes back to the
        // database for an answer that did not change.
        $before = $cache->clears;
        $this->list(['menu' => (string) $menu->getId()]);
        $this->assertSame($before, $cache->clears, 'a read');
    }

    // ---------------------------------------------------------------- apply to all menus

    /**
     * Apply-all copies the unambiguous cells -- `all` in, `none` out -- onto same-named categories in the other
     * menus, and reports how many categories and items it wrote.
     */
    public function test_apply_all_copies_unambiguous_cells_to_same_named_sections(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $name = $this->categoryName('Grill');
        $elsewhere = $this->categoryName('Soups');

        $source = $this->menu();
        $from = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($from, 'F1', printers: [$kitchen]);
        $this->item($from, 'F2', printers: [$kitchen]);

        // A category that routes NOWHERE is unambiguous too, and copying it means clearing its namesakes: `none`
        // is an answer, not an absence of one.
        $nowhereName = $this->categoryName('Nowhere');
        $nowhere = MenuEntitiesTest::makeSection($this->em, $source, $nowhereName, 2);
        $this->item($nowhere, 'N1');

        $target = $this->menu();
        $to = MenuEntitiesTest::makeSection($this->em, $target, $name, 1);
        // Routed the other way round, so the copy is observable in both directions: the `all` column has to arrive
        // and the `none` column has to leave.
        $moved = $this->item($to, 'T1', printers: [$bar]);
        $cleared = MenuEntitiesTest::makeSection($this->em, $target, $nowhereName, 3);
        $clearedItem = $this->item($cleared, 'T2', printers: [$kitchen, $bar]);
        $untouched = MenuEntitiesTest::makeSection($this->em, $target, $elsewhere, 2);
        $other = $this->item($untouched, 'U1', printers: [$bar]);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($moved), 'the `all` column arrived and the `none` column left');
        $this->assertSame([$kitchen->getId()], $this->sectionRoutes($to));
        $this->assertSame([], $this->itemRoutes($clearedItem), 'a source that routes nowhere clears its namesakes');
        $this->assertSame([], $this->sectionRoutes($cleared));
        $this->assertSame([$bar->getId()], $this->itemRoutes($other), 'a category of another name is not touched');
        $this->assertSame(2, $payload['sections'], 'two categories matched by name');
        $this->assertSame(2, $payload['items'], 'and they hold one item each');
        $this->assertSame([], $payload['skipped']);
    }

    /**
     * Name matching is on the trimmed name and is case-sensitive.
     *
     * Case-sensitive because a category's name is the owner's text, not an identifier: `Μπύρες` and `ΜΠΥΡΕΣ` in two
     * menus are as likely to be two different lists as one, and flattening them is the irreversible reading.
     */
    public function test_apply_all_matches_a_trimmed_name_case_sensitively(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $name = $this->categoryName('Beers');

        $source = $this->menu();
        $from = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($from, 'F1', printers: [$kitchen]);

        $target = $this->menu();
        $padded = MenuEntitiesTest::makeSection($this->em, $target, 'x', 1);
        $padExpected = $this->item($padded, 'P1', printers: [$bar]);
        $cased = MenuEntitiesTest::makeSection($this->em, $target, 'y', 2);
        $casedItem = $this->item($cased, 'C1', printers: [$bar]);
        $this->em->flush();

        $sourceName = $from->getTranslationFor($this->defaultLanguage())->getName();
        $this->rename($padded, "  \t" . $sourceName . ' ');
        $this->rename($cased, mb_strtoupper($sourceName));
        $this->assertNotSame($sourceName, mb_strtoupper($sourceName), 'the fixture name really does have a case');

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($padExpected), 'padding is not part of a name');
        $this->assertSame([$bar->getId()], $this->itemRoutes($casedItem), 'another case is another name');
        $this->assertSame(1, $payload['sections']);
    }

    /**
     * A partial cell is not copied, and the category it belongs to is named in the answer.
     *
     * The live witness this is built from: `Επιδόρπια` is `some` on `Bar` in one menu and `none` in another, and
     * `some` on `Pass` in that menu and `all` in the other. A `some` cell is a per-item pattern, not a set, so
     * there is no set to copy -- and because a write applies one set to the whole category, a category with any
     * partial cell is skipped whole rather than half-copied.
     */
    public function test_apply_all_skips_a_partial_cell_and_names_it(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $partialName = $this->categoryName('Epidorpia');
        $cleanName = $this->categoryName('Clean');

        $source = $this->menu();
        $partial = MenuEntitiesTest::makeSection($this->em, $source, $partialName, 1);
        $this->item($partial, 'P1', printers: [$kitchen, $bar]);
        $this->item($partial, 'P2', printers: [$kitchen]);   // `all` on kitchen, `some` on bar
        $clean = MenuEntitiesTest::makeSection($this->em, $source, $cleanName, 2);
        $this->item($clean, 'C1', printers: [$kitchen]);
        // Partial too, and no other menu has a category of this name: `skipped` is a list of writes withheld, so
        // padding it with categories that have no counterpart anywhere would read as a list of failures.
        $orphan = MenuEntitiesTest::makeSection($this->em, $source, $this->categoryName('Orphan'), 3);
        $this->item($orphan, 'O1', printers: [$kitchen, $bar]);
        $this->item($orphan, 'O2', printers: [$kitchen]);

        $target = $this->menu();
        $partialTarget = MenuEntitiesTest::makeSection($this->em, $target, $partialName, 1);
        $keeps = $this->item($partialTarget, 'PT1', printers: [$bar]);
        $cleanTarget = MenuEntitiesTest::makeSection($this->em, $target, $cleanName, 2);
        $takes = $this->item($cleanTarget, 'CT1', printers: [$bar]);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(
            [['name' => $partial->getTranslationFor($this->defaultLanguage())->getName(), 'reason' => 'partial_source']],
            $payload['skipped'],
            'the owner is told which category was left alone, by name, and what to do about it'
        );
        $this->assertSame([$bar->getId()], $this->itemRoutes($keeps), 'the partial category is left exactly as it was');
        $this->assertSame([], $this->sectionRoutes($partialTarget));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($takes), 'the unambiguous one is still copied');
        $this->assertSame(1, $payload['sections'], 'one category written, not two');
        $this->assertSame(1, $payload['items']);
    }

    /** The menu the routing is copied FROM is never written, however many of its categories match their own names. */
    public function test_apply_all_does_not_touch_the_source_menu(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $name = $this->categoryName('Self');

        $source = $this->menu();
        $first = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $firstItem = $this->item($first, 'S1', printers: [$kitchen, $bar]);
        $secondItem = $this->item($first, 'S2', printers: [$kitchen, $bar]);
        // A second category of the SAME name in the same menu: were the source not excluded, this pair would copy
        // onto each other and `sections` would count them.
        $twin = MenuEntitiesTest::makeSection($this->em, $source, $name, 2);
        $twinItem = $this->item($twin, 'S3', printers: []);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->ids([$kitchen, $bar]), $this->itemRoutes($firstItem), 'the source is read, never written');
        $this->assertSame($this->ids([$kitchen, $bar]), $this->itemRoutes($secondItem));
        $this->assertSame([], $this->itemRoutes($twinItem), 'and its twin keeps its own routing');
        $this->assertSame(0, $payload['sections'], 'nothing outside this menu matched');
        $this->assertSame(0, $payload['items']);
    }

    /**
     * A source category with no non-archived items has no routing to copy, so it is neither written nor reported as
     * skipped: `skipped` names the categories that were partial, which is a thing the owner can act on.
     */
    public function test_apply_all_copies_nothing_from_a_category_with_no_items(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);
        $name = $this->categoryName('Hollow');

        $source = $this->menu();
        $hollow = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($hollow, 'H1', archived: true, printers: [$kitchen]);

        $target = $this->menu();
        $to = MenuEntitiesTest::makeSection($this->em, $target, $name, 1);
        $item = $this->item($to, 'T1', printers: [$bar]);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$bar->getId()], $this->itemRoutes($item), 'an item-less category decides nothing for anyone');
        $this->assertSame(0, $payload['sections']);
        $this->assertSame([], $payload['skipped']);
    }

    /**
     * A route write to a category with no items is refused, not silently mirrored.
     *
     * The only consumer of the `menu_sections_printers` row such a write would set is
     * `MenuItemType::effectivePrinters`, a GraphQL field no client reads, so a 200 would tell the owner a category
     * was routed when nothing will ever print from it. 409 rather than 422: the body is well formed and it is the
     * category's state that refuses, as `DeletePrinter` answers a printer that still has a queue.
     */
    public function test_a_write_refuses_a_category_with_no_items(): void
    {
        $kitchen = $this->printer();
        $menu = $this->menu();
        $empty = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Hollow'), 1);
        $archived = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Shelved'), 2);
        $shelved = $this->item($archived, 'S1', archived: true);
        $this->em->flush();

        foreach (['no items at all' => $empty, 'only archived items' => $archived] as $label => $section) {
            [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId()]]);

            $this->assertSame(409, $status, $label . ': ' . json_encode($payload, JSON_UNESCAPED_UNICODE));
            $this->assertSame('conflict', $payload['error']['code'], $label);
            $this->assertSame([], $this->sectionRoutes($section), $label . ': the mirror is not written either');
        }
        $this->assertSame([], $this->itemRoutes($shelved), 'and the archived item is still unrouted');

        // The refusal is about the items and not about the body: the same body on a category that has one is fine.
        $live = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Live'), 3);
        $this->item($live, 'L1');
        $this->em->flush();
        [$status] = $this->write($live, ['printerIds' => [$kitchen->getId()]]);
        $this->assertSame(200, $status);
    }

    /**
     * **A grid drawn before the columns changed may not write.** The governed set is computed at write time, so it
     * can be wider than the columns the client drew: reactivating a parked printer -- which the same page can do --
     * makes it governed, and the next click on an older grid would delete that category's routes to it without the
     * client ever naming it. So the body carries the column set it drew, the server compares it with its own, and a
     * mismatch is 409 "reload" rather than a best-effort write.
     *
     * It is required with no default, for the reason Task 2 settled: an implicit governed set is silently either
     * additive (no column can be switched off) or destructive (this bug).
     */
    public function test_a_write_refuses_a_grid_drawn_before_the_columns_changed(): void
    {
        $kitchen = $this->printer();
        $parked = $this->printer(active: false);
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Stale'), 1);
        $item = $this->item($section, 'S1', printers: [$kitchen, $parked]);
        $this->em->flush();

        // The grid as the page drew it, while that printer was still parked.
        $drawn = $this->currentColumnIds();
        $this->assertNotContains($parked->getId(), $drawn);

        // Someone reactivates it on the printers tab. It is a column now, and so governed.
        $parked->setIsActive(true);
        $this->em->flush();

        [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId()], 'columnIds' => $drawn]);
        $this->assertSame(409, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame('conflict', $payload['error']['code']);
        $this->assertSame(
            $this->ids([$kitchen, $parked]),
            $this->itemRoutes($item),
            'the route to the printer the client never named is still there'
        );

        // Missing altogether is a malformed body, not a stale grid. This one goes round the helper, which fills
        // `columnIds` in for every other test.
        $bodies = [
            ['printerIds' => []],
            ['printerIds' => [], 'columnIds' => null],
            ['printerIds' => [], 'columnIds' => 'all'],
            ['printerIds' => [], 'columnIds' => ['x']],
        ];
        foreach ($bodies as $body) {
            $response = $this->call(UpdateRoute::class, 'PUT', '/admin/api/printer-routes/' . $section->getId(), $body, ['sectionId' => (string) $section->getId()]);
            $payload = $this->json($response);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body));
            $this->assertArrayHasKey('columnIds', $payload['error']['fields'], json_encode($body));
        }
        $this->assertSame($this->ids([$kitchen, $parked]), $this->itemRoutes($item), 'and none of those wrote anything');

        // Redrawn, it writes -- and in any order, because what is compared is a set.
        $redrawn = $this->currentColumnIds();
        $this->assertContains($parked->getId(), $redrawn);
        [$status, $payload] = $this->write($section, ['printerIds' => [$kitchen->getId()], 'columnIds' => array_reverse($redrawn)]);
        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'and now the newly governed column really does come off');
    }

    /**
     * The write path primes the category's item routes.
     *
     * `CategoryRouting` reads every item's printers to decide what to preserve and `MenuItem::$printers` is lazy,
     * so without the prime a `PUT` to the live `Pass` category -- 285 items, 265 of them non-archived -- runs a
     * query per item. The prime cannot be measured here the way a read is: `QueryLog`'s EntityManager shares the
     * test transaction's PDO handle and so cannot flush. A spy repository pins the call itself instead.
     */
    public function test_the_write_path_primes_the_item_routes(): void
    {
        $kitchen = $this->printer();
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Primed'), 1);
        $item = $this->item($section, 'P1');
        $this->em->flush();

        $spy = new class ($this->em, $this->em->getClassMetadata(MenuSection::class)) extends MenuSectionsRepository {
            public int $primed = 0;

            public function primePrintersForSection(MenuSection $section): void
            {
                $this->primed++;
                parent::primePrintersForSection($section);
            }
        };
        $action = new UpdateRoute($this->container->get(PrinterApiSupport::class), $spy);

        $id = (string) $section->getId();
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/printer-routes/' . $id)
            ->withParsedBody(['printerIds' => [$kitchen->getId()], 'columnIds' => $this->currentColumnIds()]);
        $response = $action($request, new Response(), ['sectionId' => $id]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'the spy delegates, so the write really happened');
        $this->assertSame(1, $spy->primed, 'the category was primed once');
    }

    /**
     * Each item is read ONCE however many columns the grid has -- which is what makes the reader batched rather
     * than a `stateFor()` call per cell, and is the one thing the query-cost test cannot see, because a primed
     * per-cell reader costs the same SQL.
     *
     * No database is involved: the items are spies added to a persisted category's collection and never flushed.
     */
    public function test_each_item_is_read_once_however_many_columns_there_are(): void
    {
        $printers = [$this->printer(), $this->printer(role: PrinterRole::bar), $this->printer()];
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $this->categoryName('Counted'), 1);
        $this->em->flush();
        $section->getMenuItems()->toArray();   // initialised before the spies go in, so no lazy load merges them

        $spies = [];
        foreach (range(1, 4) as $i) {
            $spy = new class extends MenuItem {
                public int $reads = 0;

                public function getPrinters()
                {
                    $this->reads++;

                    return parent::getPrinters();
                }
            };
            $spy->setIsArchived(false);
            $spy->setPrinters(new ArrayCollection([$printers[0]]));
            $section->getMenuItems()->add($spy);
            $spies[] = $spy;
        }

        $grid = CategoryRouting::statesOf([$section], $printers);

        $this->assertSame(
            CategoryRouting::STATE_ALL,
            $grid[$section->getId()][$printers[0]->getId()],
            'the spies were really read: all four route to the first printer'
        );
        $this->assertSame(CategoryRouting::STATE_NONE, $grid[$section->getId()][$printers[1]->getId()]);
        foreach ($spies as $i => $spy) {
            $this->assertSame(1, $spy->reads, sprintf('item %d was read %d times for 3 columns', $i, $spy->reads));
        }
    }

    /**
     * **A partial TARGET is skipped and named, exactly as a partial source is.** This is the destructive direction
     * and §1.5 does not cover it: `skipped` is specified for ambiguous sources, but copying ONTO a partial target
     * destroys the per-item pattern the owner built there.
     *
     * Built from the live case read backwards: apply-all from menu 10, whose `Επιδόρπια` is `none` on `Bar` and
     * `all` on `Pass`, would overwrite menu 1's, which is `some` on both (Bar 1 of 11, Pass 10 of 11) -- deleting
     * the one Bar route and minting the 11th Pass route, and answering `sections: 1, skipped: []`.
     */
    public function test_apply_all_skips_a_partial_target_and_names_it(): void
    {
        $bar = $this->printer(role: PrinterRole::bar);
        $pass = $this->printer();
        $name = $this->categoryName('Epidorpia');
        $cleanName = $this->categoryName('Clean');

        $partialSourceName = $this->categoryName('Partly');

        // The source is unambiguous: `none` on bar, `all` on pass.
        $source = $this->menu();
        $from = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($from, 'F1', printers: [$pass]);
        $clean = MenuEntitiesTest::makeSection($this->em, $source, $cleanName, 2);
        $this->item($clean, 'C1', printers: [$pass]);
        // And one that is partial on the source side, so this one answer carries both reasons and their order can
        // be pinned: the names are met in the order the source menu arranges its categories.
        $partlySource = MenuEntitiesTest::makeSection($this->em, $source, $partialSourceName, 3);
        $this->item($partlySource, 'P1', printers: [$pass, $bar]);
        $this->item($partlySource, 'P2', printers: [$pass]);

        // The target is partial on both columns, and was built by hand.
        $target = $this->menu();
        $to = MenuEntitiesTest::makeSection($this->em, $target, $name, 1);
        $one = $this->item($to, 'T1', printers: [$bar, $pass]);
        $two = $this->item($to, 'T2', printers: [$pass]);
        $three = $this->item($to, 'T3');
        $cleanTarget = MenuEntitiesTest::makeSection($this->em, $target, $cleanName, 2);
        $takes = $this->item($cleanTarget, 'CT1');
        $partlyTarget = MenuEntitiesTest::makeSection($this->em, $target, $partialSourceName, 3);
        $untouched = $this->item($partlyTarget, 'PT1', printers: [$bar]);

        // A SECOND partial target of the same name, in a third menu: that is one thing to tell the owner, not two.
        $third = $this->menu();
        $alsoPartial = MenuEntitiesTest::makeSection($this->em, $third, $name, 1);
        $four = $this->item($alsoPartial, 'X1', printers: [$pass]);
        $this->item($alsoPartial, 'X2');
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        // Deliberately the literal keys and not the constants: this is the wire contract the Vue section maps to
        // Greek, so a rename has to break a test rather than travel silently.
        $this->assertSame(
            [
                ['name' => $from->getTranslationFor($this->defaultLanguage())->getName(), 'reason' => 'partial_target'],
                ['name' => $partlySource->getTranslationFor($this->defaultLanguage())->getName(), 'reason' => 'partial_source'],
            ],
            $payload['skipped'],
            'both reasons, each named once, in the order the source menu arranges them'
        );
        $this->assertSame($this->ids([$bar, $pass]), $this->itemRoutes($one), 'the hand-made pattern survives, item by item');
        $this->assertSame([$pass->getId()], $this->itemRoutes($two));
        $this->assertSame([], $this->itemRoutes($three));
        $this->assertSame([$pass->getId()], $this->itemRoutes($four), 'and so does the second menu\'s');
        $this->assertSame([$bar->getId()], $this->itemRoutes($untouched), 'a partial source writes no target at all');
        $this->assertSame([$pass->getId()], $this->itemRoutes($takes), 'while the unambiguous one is still copied');
        $this->assertSame(1, $payload['sections'], 'one category written of the four that matched');
    }

    /**
     * A target with no non-archived items is not written and not counted: that is `UpdateRoute`'s 409 as a bulk
     * operation has to put it. A `sections` count that included it would tell the owner a category was routed when
     * nothing will ever print from it.
     */
    public function test_apply_all_does_not_route_a_target_with_no_items(): void
    {
        $kitchen = $this->printer();
        $hollowName = $this->categoryName('Hollow');
        $shelvedName = $this->categoryName('Shelved');

        $source = $this->menu();
        $one = MenuEntitiesTest::makeSection($this->em, $source, $hollowName, 1);
        $this->item($one, 'F1', printers: [$kitchen]);
        $two = MenuEntitiesTest::makeSection($this->em, $source, $shelvedName, 2);
        $this->item($two, 'F2', printers: [$kitchen]);

        $target = $this->menu();
        $hollow = MenuEntitiesTest::makeSection($this->em, $target, $hollowName, 1);
        $shelved = MenuEntitiesTest::makeSection($this->em, $target, $shelvedName, 2);
        $archived = $this->item($shelved, 'T1', archived: true);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $payload['sections'], 'neither target had anything to route');
        $this->assertSame(0, $payload['items']);
        $this->assertSame([], $payload['skipped'], 'and neither is a category the owner can act on');
        $this->assertSame([], $this->sectionRoutes($hollow), 'the mirror is not written either');
        $this->assertSame([], $this->sectionRoutes($shelved));
        $this->assertSame([], $this->itemRoutes($archived), 'and an archived item is still unrouted');
    }

    /**
     * Two categories of ONE name in the source menu that disagree about a column make that name ambiguous, and it
     * is skipped and named rather than resolved as "whichever the loop reached last".
     *
     * Nothing in the schema forbids the shape -- `menu_sections` has no unique index on a name -- and before this
     * the target was written twice and counted twice, with the second write silently deciding.
     */
    public function test_apply_all_skips_a_name_the_source_menu_disagrees_about(): void
    {
        $kitchen = $this->printer();
        $name = $this->categoryName('Twin');

        $source = $this->menu();
        $yes = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($yes, 'Y1', printers: [$kitchen]);          // `all` on kitchen
        $no = MenuEntitiesTest::makeSection($this->em, $source, $name, 2);
        $this->item($no, 'N1');                                  // `none` on kitchen
        // And one of the same name with nothing in it, which decides nothing and so must not itself make the name
        // ambiguous.
        MenuEntitiesTest::makeSection($this->em, $source, $name, 3);

        $target = $this->menu();
        $to = MenuEntitiesTest::makeSection($this->em, $target, $name, 1);
        $item = $this->item($to, 'T1', printers: [$kitchen]);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(
            [['name' => $yes->getTranslationFor($this->defaultLanguage())->getName(), 'reason' => 'disagreeing_namesakes']],
            $payload['skipped'],
            'and the remedy for this one is to rename one of the two, which is not the remedy for a partial cell'
        );
        $this->assertSame(0, $payload['sections'], 'the target is written neither once nor twice');
        $this->assertSame(0, $payload['items']);
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($item), 'and its routing is untouched');

        // With the disagreement removed, the same shape copies once and is counted once -- so the skip above is
        // the ambiguity and not the duplicate name.
        $no->getMenuItems()->first()->setPrinters(new ArrayCollection([$kitchen]));
        $this->em->flush();

        [, $agreed] = $this->applyAll(['menuId' => $source->getId()]);
        $this->assertSame([], $agreed['skipped']);
        $this->assertSame(1, $agreed['sections'], 'one target, written once');
        $this->assertSame(1, $agreed['items']);
    }

    /**
     * Names are matched in the DEFAULT language on both sides.
     *
     * The decoy is the point: a category whose default-language name is the source's name in ANOTHER language must
     * not match, and one whose name matches only in the default language must. Without the decoys, "the default
     * language's name" and "whichever translation comes first" are the same claim on this install's two languages.
     */
    public function test_apply_all_matches_the_name_in_the_default_language(): void
    {
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);

        $source = $this->menu();
        $from = MenuEntitiesTest::makeSection($this->em, $source, $this->categoryName('Source'), 1);
        $this->item($from, 'F1', printers: [$kitchen]);
        $this->em->flush();
        $inDefault = $from->getTranslationFor($this->defaultLanguage())->getName();
        $inOther = $from->getTranslationFor($this->otherLanguage())->getName();
        $this->assertNotSame($inDefault, $inOther, 'the fixture names the two languages differently');

        $target = $this->menu();
        // Matches in the default language only: its OTHER-language name is its own and differs.
        $match = MenuEntitiesTest::makeSection($this->em, $target, $this->categoryName('Match'), 1);
        $matched = $this->item($match, 'M1', printers: [$bar]);
        // And a decoy whose DEFAULT-language name is the source's name in the other language.
        $decoy = MenuEntitiesTest::makeSection($this->em, $target, $this->categoryName('Decoy'), 2);
        $decoyItem = $this->item($decoy, 'D1', printers: [$bar]);
        $this->em->flush();
        $this->rename($match, $inDefault);
        $this->rename($decoy, $inOther);

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($matched), 'matched on the default-language name');
        $this->assertSame([$bar->getId()], $this->itemRoutes($decoyItem), 'a name in another language is another name');
        $this->assertSame(1, $payload['sections']);

        // And the claim is about the language the `languages` row FLAGS default, not about whichever translation
        // happens to come first: this arm holds whatever order the fixture creates them in, because it moves the
        // flag. A category that matches only in the other language is ignored while that language is not the
        // default, and matched once it is.
        $follows = MenuEntitiesTest::makeSection($this->em, $target, $this->categoryName('Follows'), 3);
        $followsItem = $this->item($follows, 'O1', printers: [$bar]);
        $this->em->flush();
        $follows->getTranslationFor($this->otherLanguage())->setName($inOther);
        $this->em->flush();

        [, $before] = $this->applyAll(['menuId' => $source->getId()]);
        $this->assertSame([$bar->getId()], $this->itemRoutes($followsItem), 'not yet: that language is not the default');

        $was = $this->defaultLanguage();
        $becomes = $this->otherLanguage();
        $was->setIsDefault(false);
        $this->em->flush();
        $becomes->setIsDefault(true);
        $this->em->flush();

        [, $after] = $this->applyAll(['menuId' => $source->getId()]);
        $this->assertSame([$kitchen->getId()], $this->itemRoutes($followsItem), 'and now it is matched');
        $this->assertSame(1, $after['sections'], 'exactly the one category the moved flag now names');
        $this->assertSame([$bar->getId()], $this->itemRoutes($decoyItem), 'while the decoy is still not a match');
    }

    /** Apply-all preserves the ungoverned routes of every category it writes, exactly as a single write does. */
    public function test_apply_all_preserves_bill_and_parked_routes_on_the_targets(): void
    {
        $kitchen = $this->printer();
        $bill = $this->printer(receipt: true, role: PrinterRole::bill);
        $parked = $this->printer(active: false);
        $name = $this->categoryName('Preserve');

        $source = $this->menu();
        $from = MenuEntitiesTest::makeSection($this->em, $source, $name, 1);
        $this->item($from, 'F1', printers: [$kitchen]);

        $target = $this->menu();
        $to = MenuEntitiesTest::makeSection($this->em, $target, $name, 1);
        $item = $this->item($to, 'T1', printers: [$bill, $parked]);
        $this->em->flush();

        [$status, $payload] = $this->applyAll(['menuId' => $source->getId()]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->ids([$kitchen, $bill, $parked]), $this->itemRoutes($item));
    }
}
