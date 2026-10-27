<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Menus\CreateMenu;
use Application\Actions\Admin\Api\Menus\GetMenu;
use Application\Actions\Admin\Api\Menus\ListMenus;
use Application\Actions\Admin\Api\Menus\SortSections;
use Application\Actions\Admin\Api\Menus\UpdateMenu;
use Domain\Entities\Menu;
use Domain\Entities\MenuSection;
use Tests\Support\ApiTestCase;

final class MenusApiTest extends ApiTestCase
{
    public function test_list_returns_summaries_languages_printers_and_default_language(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'S');
        MenuEntitiesTest::makeItem($this->em, $section, 'I');
        $this->em->flush();

        $data = $this->json($this->call(ListMenus::class, 'GET', '/admin/api/menus'));
        $this->assertSame(['menus', 'languages', 'printers', 'defaultLanguageId'], array_keys($data));
        $this->assertSame($this->defaultLanguageId(), $data['defaultLanguageId'], 'the default is a row, named by its id');
        $codes = array_column($data['languages'], 'code');
        $this->assertContains($this->defaultLanguage()->getLocale(), $codes, 'code is the full locale');
        $this->assertNotContains($this->defaultLanguageIso(), $codes, 'never the two-letter code two locales can share');
        $mine = array_values(array_filter($data['menus'], fn($m) => $m['id'] === $menu->getId()))[0];
        $this->assertSame(['id' => $menu->getId(), 'name' => $menu->getName(), 'note' => null, 'menuType' => 'a_la_carte', 'isActive' => true, 'sectionCount' => 1, 'itemCount' => 1, 'archivedCount' => 0], $mine);
        foreach ($data['printers'] as $p) {
            $this->assertSame(['id', 'name'], array_keys($p));
        }
    }

    public function test_create_empty_and_create_as_copy(): void
    {
        $source = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $source, 'Grill');
        MenuEntitiesTest::makeItem($this->em, $section, 'Burger');
        $this->em->flush();

        $empty = $this->call(CreateMenu::class, 'POST', '/admin/api/menus', ['name' => $this->unique('Brunch'), 'menuType' => 'a_la_carte']);
        $this->assertSame(201, $empty->getStatusCode());
        $this->assertSame([], $this->json($empty)['menu']['sections']);

        $copy = $this->call(CreateMenu::class, 'POST', '/admin/api/menus', ['name' => $this->unique('Copy'), 'menuType' => 'take_out', 'copyFromMenuId' => $source->getId()]);
        $this->assertSame(201, $copy->getStatusCode());
        $menu = $this->json($copy)['menu'];
        $this->assertSame('take_out', $menu['menuType']);
        $this->assertCount(1, $menu['sections']);
        $this->assertCount(1, $menu['items']);
        $this->assertSame('Burger el', $menu['items'][0]['translations'][$this->languageId('el_GR')]['name']);
        $this->assertNotSame($source->getId(), $menu['id']);
    }

    public function test_create_validation_and_duplicate(): void
    {
        $existing = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        $dup = $this->call(CreateMenu::class, 'POST', '/admin/api/menus', ['name' => $existing->getName(), 'menuType' => 'a_la_carte']);
        $this->assertSame(409, $dup->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($dup)['error']['fields']);

        $bad = $this->call(CreateMenu::class, 'POST', '/admin/api/menus', ['name' => '', 'menuType' => 'nope', 'copyFromMenuId' => 999999]);
        $this->assertSame(422, $bad->getStatusCode());
        $fields = $this->json($bad)['error']['fields'];
        $this->assertArrayHasKey('name', $fields);
        $this->assertArrayHasKey('menuType', $fields);
        $this->assertArrayHasKey('copyFromMenuId', $fields);

        $this->assertSame(400, $this->call(CreateMenu::class, 'POST', '/admin/api/menus', null)->getStatusCode());
    }

    public function test_get_update_and_sort_sections(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $a = MenuEntitiesTest::makeSection($this->em, $menu, 'A', 1);
        $b = MenuEntitiesTest::makeSection($this->em, $menu, 'B', 2);
        $c = MenuEntitiesTest::makeSection($this->em, $menu, 'C', 3);
        $this->em->flush();

        $get = $this->call(GetMenu::class, 'GET', '/admin/api/menus/' . $menu->getId(), null, ['id' => (string) $menu->getId()]);
        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame([$a->getId(), $b->getId(), $c->getId()], array_column($this->json($get)['menu']['sections'], 'id'));
        $this->assertSame(404, $this->call(GetMenu::class, 'GET', '/admin/api/menus/999999', null, ['id' => '999999'])->getStatusCode());

        $upd = $this->call(UpdateMenu::class, 'PUT', '/admin/api/menus/' . $menu->getId(), ['isActive' => false, 'menuType' => 'delivery'], ['id' => (string) $menu->getId()]);
        $this->assertSame(200, $upd->getStatusCode());
        $this->assertFalse($this->json($upd)['menu']['isActive']);
        $this->assertSame('delivery', $this->json($upd)['menu']['menuType']);

        $sort = $this->call(SortSections::class, 'PUT', '/admin/api/menus/' . $menu->getId() . '/sections/order', ['ids' => [$c->getId(), 999999, $a->getId()]], ['id' => (string) $menu->getId()]);
        $this->assertSame(204, $sort->getStatusCode());
        $this->em->clear();
        $sections = $this->em->getRepository(MenuSection::class)->findBy(['menu' => $menu->getId()], ['position' => 'asc']);
        $this->assertSame([$c->getId(), $a->getId(), $b->getId()], array_map(fn($s) => $s->getId(), $sections));
        $this->assertSame([1, 2, 3], array_map(fn($s) => $s->getPosition(), $sections));
    }

    public function test_note_round_trips_and_is_validated(): void
    {
        $create = $this->call(CreateMenu::class, 'POST', '/admin/api/menus', ['name' => $this->unique('Noted'), 'menuType' => 'a_la_carte', 'note' => '  Βεράντα · Σαβ–Κυρ  ']);
        $this->assertSame(201, $create->getStatusCode());
        $menu = $this->json($create)['menu'];
        $this->assertSame('Βεράντα · Σαβ–Κυρ', $menu['note']);
        $this->assertSame(['id', 'name', 'note', 'menuType', 'isActive', 'sections', 'items'], array_keys($menu));

        $cleared = $this->call(UpdateMenu::class, 'PUT', '/admin/api/menus/' . $menu['id'], ['note' => '   '], ['id' => (string) $menu['id']]);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertNull($this->json($cleared)['menu']['note']);

        $long = $this->call(UpdateMenu::class, 'PUT', '/admin/api/menus/' . $menu['id'], ['note' => str_repeat('α', 256)], ['id' => (string) $menu['id']]);
        $this->assertSame(422, $long->getStatusCode());
        $this->assertArrayHasKey('note', $this->json($long)['error']['fields']);

        $list = $this->json($this->call(ListMenus::class, 'GET', '/admin/api/menus'));
        $mine = array_values(array_filter($list['menus'], fn($m) => $m['id'] === $menu['id']))[0];
        $this->assertArrayHasKey('note', $mine);
    }

    /** The payload's language order is the default first, then languages.position — the order Task 6's screen sets. */
    public function test_languages_are_ordered_by_the_default_then_position(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $late = LanguageEntitiesTest::makeLanguage($this->em, 'zz_ZA', 'Zz late ' . $suffix, true, 50);
        $early = LanguageEntitiesTest::makeLanguage($this->em, 'zz_ZB', 'Zz early ' . $suffix, true, 20);
        $hidden = LanguageEntitiesTest::makeLanguage($this->em, 'zz_ZC', 'Zz hidden ' . $suffix, false, 10);
        $this->em->flush();

        $data = $this->json($this->call(ListMenus::class, 'GET', '/admin/api/menus'));
        $ids = array_column($data['languages'], 'id');

        // RELATIVE order over the rows this test made, not the whole list: the owner adds languages through the
        // Languages page, and a test that spelled today's rows out would go red the first time they did.
        $this->assertSame(0, array_search($this->defaultLanguageId(), $ids, true), 'the default comes first');
        $this->assertSame(
            [$early->getId(), $late->getId()],
            array_values(array_intersect($ids, [$early->getId(), $late->getId()])),
            'position 20 before position 50'
        );
        $this->assertGreaterThan(
            array_search($this->defaultLanguageId(), $ids, true),
            array_search($early->getId(), $ids, true),
            'both of them after the default, whatever its position'
        );
        $this->assertNotContains($hidden->getId(), $ids, 'inactive languages stay out');
    }

}
