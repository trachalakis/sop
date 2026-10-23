# Menus Page (sub-project 2b) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the Menus screen of the design as a Vue section on the 2a API, make it fast on real data, and retire the legacy menu editing pages.

**Architecture:** Three backend tasks add the menu note, a grouped count query and fetch-join priming, and a page action that embeds the list plus the selected menu. The front end is one Vue section: a `useMenus` composable owns state and API calls (optimistic reorder with rollback, server-replaced records), pure helpers in `menus.js` do filtering and text composition, and small components (tabs, category pane, items table, bulk bar, two drawers, two dialogs, three editor widgets) compose `MenusApp`. The last task removes sixteen legacy actions and nine templates and repoints the pages that stay.

**Tech Stack:** PHP 8.4, Slim 4, Doctrine ORM 3 (DQL fetch-joins), PostgreSQL 17 via DDEV, PHPUnit 11; Vue 3.5 `<script setup>`, Vite 6, Vitest 3 + @vue/test-utils under jsdom; the `bo-*` design system and `Bo*` components from sub-project 1.

**Spec:** `docs/superpowers/specs/2026-10-22-menus-page-design.md`

## Global Constraints

- PHP commands run through DDEV (`ddev exec vendor/bin/phpunit`, `ddev exec php migrations/<file>.php [--dry-run]`); Node on the host from `frontend/` (`npm test`, `npm run build`). `cd frontend && npm run build` must run before PHPUnit (render tests read the Vite manifest).
- Functional tests extend `Tests\Support\DatabaseTestCase` / `ApiTestCase` and create their own rows with the helpers `MenuEntitiesTest::makeMenu/makeSection/makeItem` (they keep parent collections in sync).
- API conventions from 2a: `JsonResponse::ok/error`, error body `{"error":{"code","message","fields"?}}`, codes `validation` 422 / `not_found` 404 / `conflict` 409 / `bad_request` 400; every write ends with `MenuApiSupport::flush()`; writes carry `X-Requested-With` (middleware).
- Flag semantics: `isActive` = shown to waiters and guests; `inStock` = orderable; `isArchived` = retired, hidden from the page unless the "Αρχειοθετημένα" chip is on, skipped on copy. `itemCount` in menu summaries = non-archived items; `archivedCount` is separate.
- Serialized shapes from 2a are the contract: `MenuSummary {id,name,note,menuType,isActive,sectionCount,itemCount,archivedCount}`, `Menu {id,name,note,menuType,isActive,sections[],items[]}`, `Section {id,menuId,position,isActive,translations{code:{name}},printerIds,optionGroups,itemCount}`, `Item {id,sectionId,position,price,priceUnit,isActive,inStock,isArchived,barcode,fiscalDepartment,isDrink,trackAvailableQuantity,availableQuantity,translations{code:{name,description}},printerIds,optionGroups[{id,title,isRequired,maxChoices,position,choices[{id,name,price,position}]}]}`. Items arrive ordered by section position, item position, id.
- Endpoints: `GET/POST /admin/api/menus`, `GET/PUT /admin/api/menus/{id}`, `PUT /admin/api/menus/{id}/sections/order`, `POST /admin/api/menus/{id}/sections`, `PUT|DELETE /admin/api/sections/{id}`, `POST /admin/api/sections/{id}/copy`, `POST /admin/api/sections/{id}/apply-default-groups`, `PUT /admin/api/sections/{id}/items/order`, `POST /admin/api/sections/{id}/items`, `PUT|DELETE /admin/api/items/{id}`, `POST /admin/api/items/copy`, `PUT /admin/api/items/stock`, `PUT /admin/api/items/archive`.
- All UI strings are Greek, through `t()`/`plural()` from `frontend/src/admin/messages/el.js` (`menus.*`); no hard-coded Greek in `.vue` files. All new CSS classes are `bo-` prefixed and live in `frontend/src/admin/styles/components.css`.
- Advanced item fields (barcode, fiscal department, drink, quantity tracking) are not shown or sent; the drawer never includes those keys in `PUT`/`POST` bodies.
- Reorder is enabled only when a category is selected and the search is empty. Legacy editing pages are removed only in Task 11, after the page works.
- Commit after every task with the message shown; every commit message ends with `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`. Stage files by name; never stage the unrelated uncommitted working-tree changes (`ios/`, `.ddev/config.yaml`, `src/Application/Actions/Admin/Report.php`, `MenuItemStatistics.php`, `src/templates/admin/report.twig`, `user_scans.twig`, `design/`, the trailing `design/` paragraph in `CLAUDE.md`).

## Review Focus

1. Switching tabs while a request is in flight: the response of the old menu must not overwrite the new menu's state. (Task 5 test: `selectMenu` ignores a response whose id no longer matches.)
2. Search matches names in every language and the category name, and clears the category selection; reorder arrows are disabled while searching. (Task 4 helper test + Task 9 table test.)
3. Saving an item that was moved to another category must leave the list ordered by section, with the item last in its new category, without a full reload. (Task 4 `insertItemInOrder` test + Task 5 `saveItem` test.)
4. The "Αρχειοθετημένα" chip must also reveal archived items inside a category and inside search results, faded, and bulk stock must not touch archived items that are not visible. (Task 4 `visibleItems` test; Task 9 bulk test uses visible ids only.)
5. Deleting the category that is currently selected in the URL must clear `?cat=` and fall back to all items; opening `?item=` for an archived item must open the drawer even when the chip is off. (Task 5 tests.)

---

### Task 1: Menu note (migration, entity, serializer, API)

**Files:**
- Create: `migrations/add_menu_note.php`
- Modify: `src/Domain/Entities/Menu.php`, `src/Application/Serializers/MenuSerializer.php`, `src/Application/Actions/Admin/Api/Menus/CreateMenu.php`, `src/Application/Actions/Admin/Api/Menus/UpdateMenu.php`, `tests/Functional/MenusApiTest.php`, `CLAUDE.md` (migration list)

**Interfaces:**
- Produces: `Menu::getNote(): ?string`, `setNote(?string)`; `note` key in `MenuSerializer::summary` and `detail` right after `name`; `note` accepted by `POST /admin/api/menus` and `PUT /admin/api/menus/{id}` (trimmed, ≤ 255 → 422 `fields.note`, empty → null).

- [ ] **Step 1: Migration**

`migrations/add_menu_note.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/* Adds menus.note (free text shown under the menu's tab). Idempotent; --dry-run writes nothing. */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menus' AND column_name = 'note'")->fetchColumn();
if ($exists) {
    die("Column 'menus.note' already exists. Nothing to do.\n");
}
echo "Would add column 'menus.note' VARCHAR(255) NULL.\n";
if ($dryRun) {
    exit(0);
}
$pdo->beginTransaction();
try {
    $pdo->exec("ALTER TABLE menus ADD COLUMN note VARCHAR(255) NULL");
    $pdo->commit();
    echo "Added column 'menus.note'. Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
```
Run: `ddev exec php migrations/add_menu_note.php --dry-run && ddev exec php migrations/add_menu_note.php && ddev exec php migrations/add_menu_note.php`
Expected: "Would add…", then "Added column…", then "already exists".

- [ ] **Step 2: Write the failing tests**

Append to `tests/Functional/MenusApiTest.php`:
```php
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
```
Also update the existing `test_list_returns_summaries…` expectation of the summary array to include `'note' => null` after `'name'` (it uses `assertSame` on the whole array).

- [ ] **Step 3: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenusApiTest.php`
Expected: failures on the `note` key.

- [ ] **Step 4: Entity and serializer**

`src/Domain/Entities/Menu.php`: after `$name` add
```php
    #[ORM\Column(type: 'string', name: 'note', length: 255, nullable: true)]
    private ?string $note = null;
```
and methods `public function getNote(): ?string { return $this->note; }` / `public function setNote(?string $note): void { $this->note = $note; }`.

`MenuSerializer.php`: in both `summary` and `detail`, add `'note' => $menu->getNote(),` immediately after `'name' => $menu->getName(),`.

- [ ] **Step 5: Accept `note` in Create and Update**

In `CreateMenu.php`, after the `menuType` validation add:
```php
        $note = null;
        if (array_key_exists('note', $body) && $body['note'] !== null) {
            if (!is_scalar($body['note']) || mb_strlen(trim((string) $body['note'])) > 255) {
                $errors['note'] = 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες';
            } else {
                $note = trim((string) $body['note']) === '' ? null : trim((string) $body['note']);
            }
        }
```
and `$menu->setNote($note);` next to `setName`. In `UpdateMenu.php` add, next to the `menuType` block:
```php
        if (array_key_exists('note', $body)) {
            if ($body['note'] !== null && (!is_scalar($body['note']) || mb_strlen(trim((string) $body['note'])) > 255)) {
                $errors['note'] = 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες';
            } else {
                $trimmed = $body['note'] === null ? '' : trim((string) $body['note']);
                $menu->setNote($trimmed === '' ? null : $trimmed);
            }
        }
```
(Mutation before a possible later 422 is unflushed and harmless, matching the existing action; keep the existing flow.)

- [ ] **Step 6: Docs and tests**

`CLAUDE.md` "Running Migrations" → Menus block: append `ddev exec php migrations/add_menu_note.php` after the dedupe script.
Run: `ddev exec vendor/bin/phpunit`
Expected: green.

- [ ] **Step 7: Commit**

```bash
git add migrations/add_menu_note.php src/Domain/Entities/Menu.php src/Application/Serializers/MenuSerializer.php src/Application/Actions/Admin/Api/Menus/CreateMenu.php src/Application/Actions/Admin/Api/Menus/UpdateMenu.php tests/Functional/MenusApiTest.php CLAUDE.md
git commit -m "feat(menus): menu note column, serialized and editable through the API

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 2: Grouped counts and fetch-join priming

**Files:**
- Modify: `src/Domain/Repositories/MenusRepository.php`, `src/Domain/Repositories/MenuSectionsRepository.php`, `src/Application/Serializers/MenuSerializer.php`, `src/Application/Actions/Admin/Api/Menus/ListMenus.php`, `src/Application/Actions/Admin/Api/Menus/GetMenu.php`, `tests/Functional/MenusApiTest.php`
- Create: `tests/Functional/MenuPrimingTest.php`

**Interfaces:**
- Produces: `MenusRepository::countsByMenu(): array<int, array{sections:int, items:int, archived:int}>`; `MenuSerializer::summary(Menu $menu, ?array $counts = null)` adding `archivedCount` and making `itemCount` non-archived; `MenuSectionsRepository::primeForMenu(Menu $menu): void`.

- [ ] **Step 1: Write the failing tests**

`tests/Functional/MenuPrimingTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Serializers\MenuSerializer;
use Doctrine\ORM\PersistentCollection;
use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\PrintersRepository;
use Tests\Support\DatabaseTestCase;

final class MenuPrimingTest extends DatabaseTestCase
{
    public function test_prime_initialises_every_collection_and_keeps_output_identical(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        for ($s = 1; $s <= 2; $s++) {
            $section = MenuEntitiesTest::makeSection($this->em, $menu, 'S' . $s, $s);
            if ($printers !== []) {
                $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection([$printers[0]]));
            }
            $default = new OptionGroup();
            $default->setTitle('D' . $s);
            $default->addChoice(new Extra('dc', 0.0, null, null));
            $section->addOptionGroup($default);
            for ($i = 1; $i <= 3; $i++) {
                $item = MenuEntitiesTest::makeItem($this->em, $section, 'I' . $s . $i, 1.0, $i);
                $group = new OptionGroup();
                $group->setTitle('G');
                $choice = new Extra('c', 0.5, $item, null);
                $group->addChoice($choice);
                $item->addOptionGroup($group);
                $item->addExtra($choice);
                if ($i === 3) {
                    $item->setIsArchived(true);
                }
            }
        }
        $this->em->flush();
        $id = $menu->getId();
        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);

        $this->em->clear();
        $unprimed = MenuSerializer::detail($this->em->find(Menu::class, $id), $languages);

        $this->em->clear();
        $menu = $this->em->find(Menu::class, $id);
        $this->container->get(MenuSectionsRepository::class)->primeForMenu($menu);
        foreach ($menu->getMenuSections() as $section) {
            $this->assertInitialised($section->getTranslations());
            $this->assertInitialised($section->getPrinters());
            $this->assertInitialised($section->getOptionGroups());
            $this->assertInitialised($section->getMenuItems());
            foreach ($section->getMenuItems() as $item) {
                $this->assertInitialised($item->getTranslations());
                $this->assertInitialised($item->getPrinters());
                $this->assertInitialised($item->getOptionGroups());
                foreach ($item->getOptionGroups() as $group) {
                    $this->assertInitialised($group->getChoices());
                }
            }
        }
        $this->assertSame($unprimed, MenuSerializer::detail($menu, $languages));
    }

    public function test_counts_by_menu_and_summary_with_counts(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'C');
        MenuEntitiesTest::makeItem($this->em, $section, 'a');
        MenuEntitiesTest::makeItem($this->em, $section, 'b')->setIsArchived(true);
        MenuEntitiesTest::makeSection($this->em, $menu, 'Empty', 2);
        $this->em->flush();

        $counts = $this->container->get(MenusRepository::class)->countsByMenu();
        $this->assertSame(['sections' => 2, 'items' => 1, 'archived' => 1], $counts[$menu->getId()]);

        $summary = MenuSerializer::summary($menu, $counts[$menu->getId()]);
        $this->assertSame(2, $summary['sectionCount']);
        $this->assertSame(1, $summary['itemCount']);
        $this->assertSame(1, $summary['archivedCount']);
        $this->assertSame(MenuSerializer::summary($menu), $summary, 'the fallback computation agrees');
    }

    private function assertInitialised(mixed $collection): void
    {
        $this->assertInstanceOf(PersistentCollection::class, $collection);
        $this->assertTrue($collection->isInitialized());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuPrimingTest.php`
Expected: `primeForMenu`/`countsByMenu` undefined.

- [ ] **Step 3: Repository methods**

`MenusRepository.php`, add:
```php
	/** One grouped query: sections, non-archived items and archived items per menu id. @return array<int, array{sections:int, items:int, archived:int}> */
	public function countsByMenu(): array
	{
		$rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
			'SELECT m.id,
			        COUNT(DISTINCT s.id) AS sections,
			        COUNT(i.id) FILTER (WHERE i.is_archived = false) AS items,
			        COUNT(i.id) FILTER (WHERE i.is_archived = true) AS archived
			 FROM menus m
			 LEFT JOIN menu_sections s ON s.menu_id = m.id
			 LEFT JOIN menu_items i ON i.menu_section_id = s.id
			 GROUP BY m.id'
		);
		$out = [];
		foreach ($rows as $row) {
			$out[(int) $row['id']] = ['sections' => (int) $row['sections'], 'items' => (int) $row['items'], 'archived' => (int) $row['archived']];
		}
		return $out;
	}
```
`MenuSectionsRepository.php`, add:
```php
	/** Loads every collection MenuSerializer::detail reads, in four fetch-joined queries, so serializing triggers no lazy loads. */
	public function primeForMenu(Menu $menu): void
	{
		$em = $this->getEntityManager();
		$em->createQuery('SELECT s, t, p, g, c, i FROM Domain\Entities\MenuSection s LEFT JOIN s.translations t LEFT JOIN s.printers p LEFT JOIN s.optionGroups g LEFT JOIN g.choices c LEFT JOIN s.menuItems i WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, t FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.translations t WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, p FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.printers p WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, g, c FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.optionGroups g LEFT JOIN g.choices c WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
	}
```
with `use Domain\Entities\Menu;` added.

- [ ] **Step 4: Serializer and actions**

`MenuSerializer::summary`:
```php
    /** @param array{sections:int, items:int, archived:int}|null $counts precomputed by MenusRepository::countsByMenu() */
    public static function summary(Menu $menu, ?array $counts = null): array
    {
        if ($counts === null) {
            $items = 0;
            $archived = 0;
            foreach ($menu->getMenuSections() as $section) {
                foreach ($section->getMenuItems() as $item) {
                    $item->getIsArchived() ? $archived++ : $items++;
                }
            }
            $counts = ['sections' => $menu->getMenuSections()->count(), 'items' => $items, 'archived' => $archived];
        }
        return [
            'id' => $menu->getId(),
            'name' => $menu->getName(),
            'note' => $menu->getNote(),
            'menuType' => $menu->getMenuType(),
            'isActive' => $menu->getIsActive(),
            'sectionCount' => $counts['sections'],
            'itemCount' => $counts['items'],
            'archivedCount' => $counts['archived'],
        ];
    }
```
`ListMenus.php`: `$counts = $this->menus->countsByMenu();` and `array_map(fn(Menu $m) => MenuSerializer::summary($m, $counts[$m->getId()] ?? null), $menus)`.
`GetMenu.php`: inject `MenuSectionsRepository $sections` and call `$this->sections->primeForMenu($menu);` before serializing.
In `tests/Functional/MenusApiTest.php::test_list_returns_summaries…` extend the expected summary with `'archivedCount' => 0` (and the `note` key from Task 1).

- [ ] **Step 5: Run the tests**

Run: `ddev exec vendor/bin/phpunit`
Expected: green.

- [ ] **Step 6: Commit**

```bash
git add src/Domain/Repositories/MenusRepository.php src/Domain/Repositories/MenuSectionsRepository.php src/Application/Serializers/MenuSerializer.php src/Application/Actions/Admin/Api/Menus/ListMenus.php src/Application/Actions/Admin/Api/Menus/GetMenu.php tests/Functional/MenusApiTest.php tests/Functional/MenuPrimingTest.php
git commit -m "perf(menus): grouped counts for the menu list and fetch-join priming for the detail payload

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 3: Page action and section stub

**Files:**
- Modify: `src/Application/Actions/Admin/Menus.php` (rewrite)
- Create: `frontend/src/admin/sections/menus/main.js` (stub, replaced in Task 10), `tests/Functional/MenusPageTest.php`

**Interfaces:**
- Consumes: Task 2 `countsByMenu`, `primeForMenu`; `MenuApiSupport`; `bo_skeleton.twig` (`section`, `pageTitle`, `activeNavLink`, `props`).
- Produces: page props `{ list: {menus, languages, printers, defaultLanguage}, menu: Menu|null, printUrl: string }` consumed by Task 10's `main.js`.

- [ ] **Step 1: Stub the section so the Vite manifest has the entry**

`frontend/src/admin/sections/menus/main.js`:
```js
console.log('menus section placeholder')
```
Run: `cd frontend && npm run build` → manifest gains `src/admin/sections/menus/main.js`.

- [ ] **Step 2: Write the failing test**

`tests/Functional/MenusPageTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Menus;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class MenusPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function render(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/menus')->withQueryParams($query);
        $response = $this->container->get(Menus::class)($request, new Response());
        $html = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        preg_match('/data-props="([^"]*)"/', $html, $m);
        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    public function test_renders_list_and_selected_menu_with_fallbacks(): void
    {
        $a = MenuEntitiesTest::makeMenu($this->em, 'A ' . bin2hex(random_bytes(3)));
        $b = MenuEntitiesTest::makeMenu($this->em, 'B ' . bin2hex(random_bytes(3)));
        MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $b, 'S'), 'X');
        $this->em->flush();

        [$html, $props] = $this->render(['menu' => (string) $b->getId()]);
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Μενού | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/menus-[^"]+\.js#', $html);
        $this->assertSame(['list', 'menu', 'printUrl'], array_keys($props));
        $this->assertSame(['menus', 'languages', 'printers', 'defaultLanguage'], array_keys($props['list']));
        $this->assertSame($b->getId(), $props['menu']['id']);
        $this->assertCount(1, $props['menu']['items']);
        $this->assertSame('/admin/menu/print?menu={id}&template=menu&lang=el', $props['printUrl']);
        $mine = array_values(array_filter($props['list']['menus'], fn($m) => $m['id'] === $b->getId()))[0];
        $this->assertSame(1, $mine['itemCount']);

        [, $fallback] = $this->render(['menu' => '999999']);
        $this->assertNotNull($fallback['menu'], 'unknown id falls back to the first active menu');
        $this->assertTrue($fallback['menu']['isActive']);
    }
}
```

- [ ] **Step 3: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenusPageTest.php`
Expected: fails (legacy template rendered, no `bo-app`).

- [ ] **Step 4: Rewrite the action**

`src/Application/Actions/Admin/Menus.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Serializers\LanguageSerializer;
use Application\Serializers\MenuSerializer;
use Application\Serializers\PrinterRefSerializer;
use Domain\Entities\Menu;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/** The Menus page: the menu list plus the selected menu's detail, embedded as Vue props. */
final class Menus
{
    public const PRINT_URL = '/admin/menu/print?menu={id}&template=menu&lang=el';

    public function __construct(
        private Twig $twig,
        private MenusRepository $menus,
        private MenuSectionsRepository $sections,
        private MenuApiSupport $support
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $all = $this->menus->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        $counts = $this->menus->countsByMenu();
        $languages = $this->support->languages();

        $requested = (int) ($request->getQueryParams()['menu'] ?? 0);
        $selected = null;
        foreach ($all as $menu) {
            if ($menu->getId() === $requested) {
                $selected = $menu;
            }
        }
        $selected ??= $all[0] ?? null;

        $detail = null;
        if ($selected !== null) {
            $this->sections->primeForMenu($selected);
            $detail = MenuSerializer::detail($selected, $languages);
        }

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'menus',
            'pageTitle' => 'Μενού',
            'activeNavLink' => 'menus',
            'props' => [
                'list' => [
                    'menus' => array_map(fn(Menu $m) => MenuSerializer::summary($m, $counts[$m->getId()] ?? null), $all),
                    'languages' => LanguageSerializer::collection($languages),
                    'printers' => PrinterRefSerializer::collection($this->support->activePrinters()),
                    'defaultLanguage' => $this->support->defaultCode(),
                ],
                'menu' => $detail,
                'printUrl' => self::PRINT_URL,
            ],
        ]);
    }
}
```

- [ ] **Step 5: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenusPageTest.php && ddev exec vendor/bin/phpunit`
Expected: green. (`/admin/menus` now shows a blank Vue mount until Task 10; the legacy editor at `/admin/menu?id=` still works.)

- [ ] **Step 6: Commit**

```bash
git add src/Application/Actions/Admin/Menus.php frontend/src/admin/sections/menus/main.js tests/Functional/MenusPageTest.php
git commit -m "feat(menus): page action renders the Vue skeleton with the menu list and selected menu

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 4: Front-end foundations: messages, CSS, BoTabs note slot, icons, pure helpers

**Files:**
- Modify: `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `frontend/src/admin/components/BoTabs.vue`, `frontend/src/admin/components/BoIcon.vue`, `frontend/src/admin/components/components.test.js`, `frontend/src/admin/sections/tables/tables.js`
- Create: `frontend/src/admin/lib/list.js`, `frontend/src/admin/sections/menus/menus.js`, `frontend/src/admin/sections/menus/menus.test.js`

**Interfaces:**
- Consumes: `t(key, params)`, `plural(key, n)` from `lib/i18n.js`.
- Produces (all later tasks import these from `./menus.js`): `langLabel(code)`, `nameOf(record, lang)`, `descriptionOf(item, lang)`, `normalize(text)`, `typeLabel(menuType)`, `tabNote(menu)`, `formatPrice(price)`, `printerNames(ids, printers)`, `visibleItems(items, {catId, q, showArchived, sectionNames})`, `optionChips(item)` → `[{tone, text}]`, `itemSubline(item, ctx)`, `languageSummary(translations, languages, defaultLanguage)`, `catalogueText({q, catName, menuName, n})`, `insertItemInOrder(items, saved, sections)`, `replaceSectionRun(items, sectionId, run)`, `sortMenus(menus)`, `summaryOf(detail)`, `moveInList(list, index, dir)` (re-exported from `lib/list.js`), `newGroup()`, `newChoice()`, `groupsFromApi(groups)`, `groupsToInput(groups)`, `groupProblem(groups)` → `null | 'title' | 'choice'`, `parsePrice(text)` → number|null, `itemDraft(item, {sectionId, languages, defaultLanguage})`, `itemDraftProblem(draft, defaultLanguage)` → `null | 'name' | 'price' | 'group'`, `itemInput(draft)`, `sectionDraft(section, languages)`, `sectionInput(draft)`, `itemsMissingGroups(groupTitles, items)`.
- `BoTabs` gains a scoped slot `note` (`{ tab }`) rendered under the label and the class `bo-tab--inactive` when `tab.inactive` is true; `BoIcon` gains `gear`, `copy`, `chevron-right`, `external`.

- [ ] **Step 1: Messages**

Append the `menus` block to `frontend/src/admin/messages/el.js` after the `tables` block (before the final `}`):
```js
  menus: {
    title: 'Μενού',
    summary: '{menus} μενού · {items} προϊόντα συνολικά',
    print: 'Εκτύπωση',
    newMenu: 'Νέο μενού',
    inactive: 'ανενεργό',
    settings: 'Ρυθμίσεις μενού',
    noMenu: 'Δεν υπάρχουν μενού ακόμη. Δημιουργήστε το πρώτο.',
    types: { a_la_carte: 'À la carte', take_out: 'Take-out', delivery: 'Delivery', stuff: 'Προσωπικό' },
    itemsCount: { one: '{n} προϊόν', other: '{n} προϊόντα' },
    cats: {
      title: 'Κατηγορίες · {n}',
      all: 'Όλα τα προϊόντα',
      settings: 'Ρυθμίσεις κατηγορίας',
      moveUp: 'Μετακίνηση πάνω',
      moveDown: 'Μετακίνηση κάτω',
      newPlaceholder: 'Νέα κατηγορία',
      add: 'Προσθήκη κατηγορίας',
      added: 'Προστέθηκε · {name}',
    },
    list: {
      searchTitle: 'Αποτελέσματα για «{q}» · {n}',
      catTitle: '{cat} · {n}',
      allTitle: '{menu} · όλα τα {n} προϊόντα',
      copyCat: 'Αντιγραφή κατηγορίας σε…',
      search: 'Αναζήτηση σε όλα τα προϊόντα',
      archived: 'Αρχειοθετημένα',
      addItem: 'Προσθήκη προϊόντος',
      columns: { order: 'Σειρά', item: 'Προϊόν', price: 'Τιμή', options: 'Επιλογές', active: 'Ενεργό', inStock: 'Διαθέσιμο' },
      reorderHint: 'Η αλλαγή σειράς γίνεται μέσα σε μια κατηγορία, χωρίς αναζήτηση',
      moveUp: 'Μετακίνηση πάνω',
      moveDown: 'Μετακίνηση κάτω',
      perKg: '/ κιλό',
      required: 'Υποχρεωτικές ×{n}',
      optional: 'Προαιρετικές ×{n}',
      none: 'Καμία',
      hidden: 'Κρυφό',
      archived: 'Αρχειοθετημένο',
      missingName: 'Χωρίς όνομα {lang}',
      prints: 'Εκτυπώνει: {names}',
      noDescription: '—',
      selectAll: 'Επιλογή όλων',
      select: 'Επιλογή · {name}',
      editItem: 'Επεξεργασία · {name}',
      activeLabel: 'Ενεργό · {name}',
      stockLabel: 'Διαθέσιμο · {name}',
      emptySearch: 'Δεν βρέθηκαν προϊόντα για «{q}» στο μενού {menu}.',
      emptyCat: 'Δεν υπάρχουν ακόμη προϊόντα σε αυτή την κατηγορία στο μενού {menu}. Προσθέστε ένα, ή αντιγράψτε μια κατηγορία από άλλο μενού.',
      emptyMenu: 'Το μενού {menu} δεν έχει ακόμη προϊόντα. Προσθέστε μια κατηγορία και το πρώτο προϊόν.',
    },
    bulk: {
      selected: { one: '{n} προϊόν επιλεγμένο', other: '{n} προϊόντα επιλεγμένα' },
      copy: 'Αντιγραφή σε άλλο μενού…',
      outOfStock: 'Εκτός διαθεσιμότητας',
      backInStock: 'Ξανά διαθέσιμα',
      clear: 'Καθαρισμός επιλογής',
      stockOff: { one: 'Εκτός διαθεσιμότητας · {n} προϊόν', other: 'Εκτός διαθεσιμότητας · {n} προϊόντα' },
      stockOn: { one: 'Ξανά διαθέσιμο · {n} προϊόν', other: 'Ξανά διαθέσιμα · {n} προϊόντα' },
    },
    item: {
      editKicker: 'Επεξεργασία προϊόντος · {menu} · {cat}',
      newKicker: 'Νέο προϊόν · {menu} · {cat}',
      newTitle: 'Νέο προϊόν',
      name: 'Όνομα ({lang})',
      description: 'Σύντομη περιγραφή ({lang})',
      category: 'Κατηγορία',
      price: 'Τιμή (€)',
      pricePerKg: 'Τιμή ανά κιλό (€)',
      units: { item: 'Τεμάχιο', kg: 'Κιλό', carton: 'Κιβώτιο', liters: 'Λίτρο' },
      perKgHint: 'Η τιμή είναι ανά κιλό· ο σερβιτόρος δίνει το βάρος στην παραγγελία.',
      active: 'Ενεργό',
      activeHint: 'Κλειστό = κρυφό από σερβιτόρους και πελάτες σε αυτό το μενού',
      inStock: 'Διαθέσιμο',
      inStockHint: 'Κλειστό = εμφανίζεται ως μη διαθέσιμο, δεν παραγγέλνεται',
      copy: 'Αντιγραφή σε άλλο μενού…',
      archive: 'Αρχειοθέτηση',
      restore: 'Επαναφορά',
      delete: 'Διαγραφή προϊόντος',
      confirmDelete: { title: 'Διαγραφή «{name}»;', hint: 'Δεν αναιρείται. Αν υπάρχει σε παραγγελίες, αρχειοθετήστε το αντί για διαγραφή.' },
      statistics: 'Στατιστικά',
      recipe: 'Συνταγή',
      hintName: 'Δώστε όνομα.',
      hintPrice: 'Δώστε τιμή.',
      hintGroup: 'Κάθε ομάδα επιλογών χρειάζεται όνομα και τουλάχιστον μία επιλογή.',
      hintRequired: 'Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.',
      hintOneTap: 'Χωρίς υποχρεωτικές επιλογές: προστίθεται με ένα πάτημα.',
      save: 'Αποθήκευση',
      create: 'Προσθήκη προϊόντος',
      toast: {
        saved: 'Αποθηκεύτηκε · {name}',
        added: 'Προστέθηκε · {name}',
        deleted: 'Διαγράφηκε · {name}',
        archived: 'Αρχειοθετήθηκε · {name}',
        restored: 'Επαναφέρθηκε · {name}',
        active: 'Ενεργό · {name}',
        hidden: 'Κρυφό · {name}',
        inStock: 'Διαθέσιμο · {name}',
        outOfStock: 'Μη διαθέσιμο · {name}',
      },
    },
    translations: {
      others: 'Άλλες γλώσσες',
      ok: '✓',
      missing: 'λείπει',
      hint: 'Αν αφήσετε μια γλώσσα κενή, οι πελάτες βλέπουν το {lang} κείμενο.',
    },
    printers: {
      sameAs: 'Ίδιοι με την κατηγορία · {names}',
      none: '—',
      itemHint: 'Αν το προϊόν ορίζει δικούς του εκτυπωτές, δεν εκτυπώνεται στους εκτυπωτές της κατηγορίας.',
      catHint: 'Τα προϊόντα της κατηγορίας εκτυπώνονται εδώ, εκτός αν ένα προϊόν ορίζει άλλους.',
      catNone: 'Επιλέξτε τουλάχιστον έναν εκτυπωτή, αλλιώς η κατηγορία δεν εκτυπώνεται πουθενά.',
    },
    groups: {
      title: 'Ομάδες επιλογών',
      defaultsTitle: 'Προεπιλεγμένες επιλογές',
      empty: 'Προσθέστε ομάδα για πράγματα όπως μέγεθος, ψήσιμο, συνοδευτικά ή έξτρα.',
      add: 'Νέα ομάδα επιλογών',
      addChoice: 'Επιλογή',
      titlePlaceholder: 'Όνομα ομάδας (π.χ. Μέγεθος)',
      required: 'Υποχρεωτικές',
      optional: 'Προαιρετικές',
      mustPick: 'πρέπει να επιλέξει',
      upTo: 'έως',
      choicePlaceholder: 'Όνομα επιλογής',
      pricePrefix: '+€',
      remove: 'Αφαίρεση ομάδας',
      removeChoice: 'Αφαίρεση επιλογής',
      fewer: 'Λιγότερες',
      more: 'Περισσότερες',
    },
    cat: {
      kicker: 'Κατηγορία · {menu}',
      items: { one: '{n} προϊόν στην κατηγορία', other: '{n} προϊόντα στην κατηγορία' },
      applyNone: 'Δεν υπάρχουν προϊόντα',
      applyNoGroups: '{n} προϊόντα · προσθέστε ομάδα για να εφαρμοστεί',
      applyNeeded: '{k} από {n} προϊόντα δεν έχουν κάποιες από αυτές τις ομάδες',
      applyDone: 'Όλα τα {n} προϊόντα τις έχουν ήδη',
      apply: 'Προσθήκη στα υπάρχοντα',
      applied: 'Προστέθηκαν σε {n} προϊόντα',
      delete: 'Διαγραφή κατηγορίας',
      deleteBlocked: 'Μετακινήστε ή διαγράψτε πρώτα τα {n} προϊόντα',
      confirmDelete: { title: 'Διαγραφή κατηγορίας «{name}»;', hint: 'Η κατηγορία είναι κενή και θα αφαιρεθεί από το μενού.' },
      statistics: 'Στατιστικά',
      save: 'Αποθήκευση κατηγορίας',
      toast: { saved: 'Αποθηκεύτηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
    copy: {
      title: 'Αντιγραφή {what}',
      catWhat: '{cat} ({n} προϊόντα)',
      itemsWhat: '{n} προϊόντα',
      sub: 'Τα προϊόντα αντιγράφονται με τις μεταφράσεις, τις τιμές και τις επιλογές τους. Τα αρχειοθετημένα παραλείπονται.',
      targets: 'Σε ποια μενού',
      overwrite: 'Αντικατάσταση προϊόντων με το ίδιο όνομα',
      overwriteHint: 'Κλειστό = τα ομώνυμα προϊόντα στο μενού προορισμού παραλείπονται',
      note: 'Τα αντίγραφα είναι ανεξάρτητα: αλλαγές σε ένα μενού δεν επηρεάζουν τα άλλα.',
      submit: 'Αντιγραφή σε {names}',
      pick: 'Επιλέξτε μενού',
      result: 'Αντιγράφηκαν {copied}, παραλείφθηκαν {skipped}',
    },
    menu: {
      newTitle: 'Νέο μενού',
      editTitle: 'Ρυθμίσεις μενού',
      name: 'Όνομα',
      note: 'Σημείωση (πού και πότε)',
      notePlaceholder: 'π.χ. Βεράντα · Σαβ–Κυρ',
      type: 'Τύπος',
      typeDesc: { a_la_carte: 'Το κύριο μενού της σάλας', take_out: 'Για παραγγελίες take-away', delivery: 'Για διανομή', stuff: 'Για το προσωπικό' },
      startWith: 'Ξεκίνημα με',
      empty: 'Κενό μενού',
      emptyDesc: 'Χωρίς κατηγορίες και προϊόντα',
      copyOf: 'Αντίγραφο του {menu}',
      copyOfDesc: '{sections} κατηγορίες, {items} προϊόντα',
      active: 'Ενεργό',
      activeHint: 'Κλειστό = δεν εμφανίζεται σε σερβιτόρους και πελάτες',
      create: 'Δημιουργία μενού',
      save: 'Αποθήκευση',
      toast: { created: 'Δημιουργήθηκε · {name}', saved: 'Αποθηκεύτηκε · {name}' },
    },
  },
```

- [ ] **Step 2: CSS**

Append to `frontend/src/admin/styles/components.css` (after the `.bo-table--tables` block at the end):
```css
/* ===== Menus ===== */
.bo-tab { flex-direction: column; align-items: flex-start; justify-content: center; gap: 2px; }
.bo-tab__label { display: flex; align-items: center; gap: 8px; }
.bo-tab__note { font-size: 12px; font-weight: 500; color: var(--bo-ink-3); white-space: nowrap; }
.bo-tab--inactive { opacity: 0.55; }
.bo-tabs-row { display: flex; align-items: flex-end; gap: 6px; min-width: 0; }
.bo-tabs-row .bo-tabs { flex: 1 1 auto; min-width: 0; }
.bo-tabs-row__actions { display: flex; align-items: center; gap: 6px; flex: none; padding-bottom: 6px; }
.bo-page--menus { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 16px; align-items: start; }
.bo-cats { display: flex; flex-direction: column; }
.bo-cats__head { padding: 12px 16px; font-size: 11px; font-weight: 700; color: var(--bo-ink-3); text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 1px solid var(--bo-divider); background: var(--bo-bg); }
.bo-cats__row { display: flex; align-items: center; gap: 8px; width: 100%; min-height: 40px; padding: 6px 10px 6px 16px; border: none; border-bottom: 1px solid var(--bo-divider); background: transparent; color: var(--bo-ink); font-size: 14px; text-align: left; cursor: pointer; }
.bo-cats__row.is-selected { background: var(--bo-selected-bg); box-shadow: inset 3px 0 0 var(--bo-accent); font-weight: 700; }
.bo-cats__row.is-empty .bo-cats__name { color: var(--bo-ink-3); }
.bo-cats__name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bo-cats__count { font-size: 12px; color: var(--bo-ink-3); }
.bo-cats__tools { display: flex; align-items: center; gap: 2px; }
.bo-cats__add { display: flex; gap: 6px; padding: 10px 12px; }
.bo-cats__add .bo-input { flex: 1; min-width: 0; }
.bo-cats--chips { display: none; gap: 6px; overflow-x: auto; padding: 4px 0; align-items: center; }
.bo-toolbar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--bo-divider); }
.bo-toolbar__title { flex: 1 1 200px; font-size: 16px; font-weight: 700; }
.bo-toolbar .bo-search { flex: 1 1 220px; }
.bo-table--items { --bo-cols: 36px 52px minmax(200px, 2fr) 110px minmax(150px, 1.4fr) 80px 90px 44px; }
.bo-table--items .bo-table__row.is-selected { background: #F3F8F5; }
.bo-table--items .bo-table__row.is-inactive { background: #F5F4F0; }
.bo-table--items .bo-table__row.is-out { background: #FAF7F5; }
.bo-table--items .bo-table__row.is-archived > :not(.bo-table__controls) { opacity: 0.5; }
.bo-table__pos { display: flex; align-items: center; gap: 4px; font-size: 12px; color: var(--bo-ink-3); }
.bo-table__sub--wrap { white-space: normal; }
.bo-check { width: 20px; height: 20px; margin: 0; accent-color: var(--bo-accent); cursor: pointer; }
.bo-check:disabled { cursor: default; opacity: 0.5; }
.bo-collapsible__btn { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; padding: 10px 0; border: none; border-top: 1px solid var(--bo-divider); background: transparent; color: var(--bo-ink); font-size: 14px; font-weight: 700; text-align: left; }
.bo-collapsible__summary { font-size: 12px; font-weight: 500; color: var(--bo-ink-3); }
.bo-collapsible__chevron { transition: transform 0.15s; }
.bo-collapsible.is-open .bo-collapsible__chevron { transform: rotate(90deg); }
.bo-collapsible__body { display: flex; flex-direction: column; gap: 14px; padding-bottom: 6px; }
.bo-group-card { display: flex; flex-direction: column; gap: 10px; padding: 12px; border: 1px solid var(--bo-border); border-radius: 12px; background: #FAFAF8; }
.bo-group-card__row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.bo-group-card__row .bo-input { flex: 1 1 160px; min-width: 0; }
.bo-group-card__choice { display: grid; grid-template-columns: minmax(0, 1fr) 110px 36px; gap: 6px; align-items: center; }
.bo-group-card__price { display: flex; align-items: center; gap: 4px; font-size: 13px; color: var(--bo-ink-3); }
.bo-group-card__price .bo-input { min-width: 0; }
.bo-stepper { display: inline-flex; align-items: center; border: 1px solid var(--bo-input-border); border-radius: 10px; overflow: hidden; background: var(--bo-surface); }
.bo-stepper__btn { width: 32px; height: 32px; border: none; background: transparent; color: var(--bo-ink); font-size: 16px; }
.bo-stepper__btn:disabled { opacity: 0.3; }
.bo-stepper__value { min-width: 28px; text-align: center; font-size: 13px; font-weight: 700; }
.bo-chip--toggle { cursor: pointer; }
.bo-links { display: flex; gap: 14px; font-size: 13px; }
.bo-links a { color: var(--bo-ink-2); text-decoration: underline; }
.bo-link-btn { border: none; background: transparent; padding: 0; text-align: left; color: inherit; font: inherit; cursor: pointer; }
.bo-link-btn:hover { text-decoration: underline; }
.bo-bulkbar .bo-btn--outline { border-color: rgba(255, 255, 255, 0.45); color: #FFFFFF; background: transparent; }
.bo-bulkbar .bo-btn--ghost { color: #FFFFFF; }
.bo-apply-box { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 10px 12px; border-radius: 10px; background: var(--bo-bg); font-size: 13px; color: var(--bo-ink-2); }
.bo-target { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--bo-border); border-radius: 10px; cursor: pointer; }
.bo-target.is-on { border-color: var(--bo-accent); background: var(--bo-selected-bg); }
.bo-target__meta { font-size: 12px; color: var(--bo-ink-3); }
@media (max-width: 899.98px) {
  .bo-page--menus { grid-template-columns: minmax(0, 1fr); }
  .bo-cats--list { display: none; }
  .bo-cats--chips { display: flex; }
}
@media (max-width: 599.98px) {
  .bo-table--items { --bo-cols: 36px 44px minmax(0, 1fr) 80px 44px; }
  .bo-table--items .bo-col-options, .bo-table--items .bo-col-active, .bo-table--items .bo-col-stock { display: none; }
}
```

- [ ] **Step 3: BoTabs note slot and BoIcon icons**

`frontend/src/admin/components/BoTabs.vue`:
```vue
<script setup>
defineProps({ tabs: { type: Array, required: true }, modelValue: { type: [String, Number], default: null } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="bo-tabs" role="tablist">
    <button
      v-for="tab in tabs"
      :key="tab.id"
      type="button"
      role="tab"
      class="bo-tab"
      :class="{ 'is-active': tab.id === modelValue, 'bo-tab--inactive': !!tab.inactive }"
      :aria-selected="tab.id === modelValue ? 'true' : 'false'"
      @click="emit('update:modelValue', tab.id)"
    >
      <span class="bo-tab__label">{{ tab.label }}<span v-if="tab.count !== undefined" class="bo-tab__count">{{ tab.count }}</span></span>
      <span v-if="$slots.note" class="bo-tab__note"><slot name="note" :tab="tab" /></span>
    </button>
  </div>
</template>
```
`BoIcon.vue`: add to `ICONS`:
```js
  gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
  copy: '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
  'chevron-right': '<path d="M9 5l7 7-7 7"/>',
  external: '<path d="M14 4h6v6M20 4l-9 9M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
```
Add to `components.test.js`:
```js
  it('BoTabs renders the note slot and the inactive class', () => {
    const w = mount(BoTabs, {
      props: { tabs: [{ id: 1, label: 'A', count: 3, inactive: true }, { id: 2, label: 'B' }], modelValue: 2 },
      slots: { note: '<template #note="{ tab }">note {{ tab.id }}</template>' },
    })
    const tabs = w.findAll('.bo-tab')
    expect(tabs[0].classes()).toContain('bo-tab--inactive')
    expect(tabs[0].find('.bo-tab__note').text()).toBe('note 1')
    expect(tabs[0].find('.bo-tab__count').text()).toBe('3')
    expect(tabs[1].classes()).toContain('is-active')
  })

  it('BoIcon knows the gear and copy icons', () => {
    expect(mount(BoIcon, { props: { name: 'gear' } }).find('path').exists()).toBe(true)
    expect(mount(BoIcon, { props: { name: 'copy' } }).find('rect').exists()).toBe(true)
  })
```

- [ ] **Step 4: Shared list helper**

`frontend/src/admin/lib/list.js`:
```js
/** Returns a copy with items at index and index+dir swapped; unchanged if out of range. */
export function moveInList(list, index, dir) {
  const target = index + dir
  if (target < 0 || target >= list.length || index < 0 || index >= list.length) return list
  const copy = list.slice()
  ;[copy[index], copy[target]] = [copy[target], copy[index]]
  return copy
}
```
`frontend/src/admin/sections/tables/tables.js`: delete its `moveInList` function and add at the top `export { moveInList } from '../../lib/list.js'` (Tables tests keep importing it from `./tables.js`).

- [ ] **Step 5: Write the failing helper tests**

`frontend/src/admin/sections/menus/menus.test.js`:
```js
import { describe, it, expect } from 'vitest'
import {
  langLabel, nameOf, normalize, tabNote, formatPrice, visibleItems, optionChips, itemSubline, languageSummary,
  catalogueText, insertItemInOrder, replaceSectionRun, sortMenus, summaryOf, groupProblem, parsePrice,
  itemDraft, itemDraftProblem, itemInput, sectionDraft, sectionInput, itemsMissingGroups, groupsFromApi,
} from './menus.js'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const sections = [
  { id: 10, position: 1, translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } } },
  { id: 20, position: 2, translations: { el: { name: 'Κυρίως' }, en: { name: '' } } },
]
const sectionNames = { 10: 'Σαλάτες', 20: 'Κυρίως' }
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false,
  printerIds: [], optionGroups: [], translations: { el: { name: 'Χωριάτικη', description: 'Με φέτα' }, en: { name: 'Greek salad', description: null } },
  ...over,
})

describe('text helpers', () => {
  it('langLabel, nameOf, normalize', () => {
    expect(langLabel('en')).toBe('EN')
    expect(nameOf(item(), 'el')).toBe('Χωριάτικη')
    expect(nameOf(item(), 'de')).toBe('')
    expect(normalize('  Σαλάτα ')).toBe('σαλατα')
  })

  it('tabNote prefers the note over the type label', () => {
    expect(tabNote({ note: 'Βεράντα', menuType: 'a_la_carte' })).toBe('Βεράντα')
    expect(tabNote({ note: null, menuType: 'take_out' })).toBe('Take-out')
  })

  it('formatPrice uses a comma and two decimals', () => {
    expect(formatPrice(12.5)).toBe('€12,50')
    expect(formatPrice(11)).toBe('€11,00')
  })

  it('catalogueText picks the search, category or menu title', () => {
    expect(catalogueText({ q: 'σαλ', catName: 'X', menuName: 'M', n: 2 })).toBe('Αποτελέσματα για «σαλ» · 2')
    expect(catalogueText({ q: '', catName: 'Σαλάτες', menuName: 'M', n: 4 })).toBe('Σαλάτες · 4')
    expect(catalogueText({ q: '', catName: null, menuName: 'À la carte', n: 40 })).toBe('À la carte · όλα τα 40 προϊόντα')
  })
})

describe('visibleItems', () => {
  const items = [
    item({ id: 1 }),
    item({ id: 2, sectionId: 20, translations: { el: { name: 'Μπριζόλα', description: 'Σχάρας' }, en: { name: 'Steak', description: null } } }),
    item({ id: 3, sectionId: 20, isArchived: true, translations: { el: { name: 'Παλιό πιάτο', description: null }, en: { name: '', description: null } } }),
  ]

  it('hides archived items unless asked and filters by category', () => {
    expect(visibleItems(items, { catId: null, q: '', showArchived: false, sectionNames }).map((x) => x.id)).toEqual([1, 2])
    expect(visibleItems(items, { catId: 20, q: '', showArchived: false, sectionNames }).map((x) => x.id)).toEqual([2])
    expect(visibleItems(items, { catId: 20, q: '', showArchived: true, sectionNames }).map((x) => x.id)).toEqual([2, 3])
  })

  it('search matches any language, the description and the category name, ignoring the category filter and accents', () => {
    expect(visibleItems(items, { catId: 10, q: 'steak', showArchived: false, sectionNames }).map((x) => x.id)).toEqual([2])
    expect(visibleItems(items, { catId: null, q: 'σχαρας', showArchived: false, sectionNames }).map((x) => x.id)).toEqual([2])
    expect(visibleItems(items, { catId: null, q: 'κυριως', showArchived: true, sectionNames }).map((x) => x.id)).toEqual([2, 3])
    expect(visibleItems(items, { catId: null, q: 'παλιό', showArchived: false, sectionNames })).toEqual([])
  })
})

describe('row composition', () => {
  it('optionChips counts required and optional groups', () => {
    const groups = [{ isRequired: true }, { isRequired: true }, { isRequired: false }]
    expect(optionChips(item({ optionGroups: groups }))).toEqual([{ tone: 'amber', text: 'Υποχρεωτικές ×2' }, { tone: 'default', text: 'Προαιρετικές ×1' }])
    expect(optionChips(item())).toEqual([{ tone: 'default', text: 'Καμία' }])
  })

  it('itemSubline joins the parts in order', () => {
    const ctx = { languages, defaultLanguage: 'el', printers, sectionNames, searching: true }
    const it1 = item({ isActive: false, isArchived: true, printerIds: [2], translations: { el: { name: 'Χ', description: 'Με φέτα' }, en: { name: '', description: null } } })
    expect(itemSubline(it1, ctx)).toBe('Κρυφό · Αρχειοθετημένο · Σαλάτες · Χωρίς όνομα EN · Εκτυπώνει: Μπαρ · Με φέτα')
    expect(itemSubline(item({ translations: { el: { name: 'Χ', description: null }, en: { name: 'X', description: null } } }), { ...ctx, searching: false })).toBe('—')
  })

  it('languageSummary lists the other languages', () => {
    expect(languageSummary(item().translations, languages, 'el')).toBe('EN ✓')
    expect(languageSummary({ el: { name: 'Χ' }, en: { name: '' } }, [...languages, { id: 3, code: 'de', name: 'Deutsch' }], 'el')).toBe('EN λείπει · DE λείπει')
  })
})

describe('list maintenance', () => {
  const items = [item({ id: 1, sectionId: 10, position: 1 }), item({ id: 2, sectionId: 10, position: 2 }), item({ id: 3, sectionId: 20, position: 1 })]

  it('insertItemInOrder replaces in place and moves an item to the end of its new category', () => {
    const same = insertItemInOrder(items, item({ id: 2, sectionId: 10, position: 2, price: 9 }), sections)
    expect(same.map((x) => x.id)).toEqual([1, 2, 3])
    expect(same[1].price).toBe(9)
    const moved = insertItemInOrder(items, item({ id: 1, sectionId: 20, position: 2 }), sections)
    expect(moved.map((x) => x.id)).toEqual([2, 3, 1])
    const added = insertItemInOrder(items, item({ id: 9, sectionId: 10, position: 3 }), sections)
    expect(added.map((x) => x.id)).toEqual([1, 2, 9, 3])
  })

  it('replaceSectionRun swaps the run of one category', () => {
    const run = [items[1], items[0]].map((x, i) => ({ ...x, position: i + 1 }))
    expect(replaceSectionRun(items, 10, run).map((x) => [x.id, x.position])).toEqual([[2, 1], [1, 2], [3, 1]])
  })

  it('sortMenus and summaryOf', () => {
    const sorted = sortMenus([{ id: 1, name: 'B', isActive: true }, { id: 2, name: 'A', isActive: false }, { id: 3, name: 'A', isActive: true }])
    expect(sorted.map((m) => m.id)).toEqual([3, 1, 2])
    expect(summaryOf({ id: 5, name: 'N', note: null, menuType: 'stuff', isActive: true, sections: [{ id: 1 }], items: [item(), item({ isArchived: true })] }))
      .toEqual({ id: 5, name: 'N', note: null, menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 1, archivedCount: 1 })
  })
})

describe('drafts', () => {
  it('parsePrice accepts comma or dot and rejects junk', () => {
    expect(parsePrice('12,5')).toBe(12.5)
    expect(parsePrice(' 8 ')).toBe(8)
    expect(parsePrice('0')).toBe(0)
    expect(parsePrice('')).toBeNull()
    expect(parsePrice('1,234')).toBeNull()
    expect(parsePrice('-1')).toBeNull()
  })

  it('groupProblem reports a missing title or a group without a valid choice', () => {
    expect(groupProblem([])).toBeNull()
    expect(groupProblem([{ title: ' ', choices: [{ name: 'a', price: '' }] }])).toBe('title')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: ' ', price: '' }] }])).toBe('choice')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: 'Μεγάλο', price: 'x' }] }])).toBe('choice')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: 'Μεγάλο', price: '1,5' }] }])).toBeNull()
  })

  it('itemDraft starts new items from the category and copies existing ones', () => {
    const fresh = itemDraft(null, { sectionId: 20, languages, defaultLanguage: 'el' })
    expect(fresh).toMatchObject({ id: null, sectionId: 20, price: '', priceUnit: 'item', isActive: true, inStock: true, sameAsCategory: true, printerIds: [], optionGroups: [] })
    expect(fresh.translations).toEqual({ el: { name: '', description: '' }, en: { name: '', description: '' } })
    const existing = itemDraft(item({ price: 11, printerIds: [2], optionGroups: [{ id: 7, title: 'Μέγεθος', isRequired: true, maxChoices: 1, position: 1, choices: [{ id: 70, name: 'Μεγάλο', price: 1.5, position: 1 }] }] }), { sectionId: 10, languages, defaultLanguage: 'el' })
    expect(existing).toMatchObject({ id: 1, price: '11,00', sameAsCategory: false, printerIds: [2] })
    expect(existing.translations.en).toEqual({ name: 'Greek salad', description: '' })
    expect(existing.optionGroups[0]).toMatchObject({ title: 'Μέγεθος', isRequired: true, maxChoices: 1 })
    expect(existing.optionGroups[0].choices[0]).toMatchObject({ name: 'Μεγάλο', price: '1,50' })
    expect(existing.optionGroups[0].key).toBeDefined()
  })

  it('itemDraftProblem and itemInput', () => {
    const draft = itemDraft(null, { sectionId: 20, languages, defaultLanguage: 'el' })
    expect(itemDraftProblem(draft, 'el')).toBe('name')
    draft.translations.el.name = 'Νέο'
    expect(itemDraftProblem(draft, 'el')).toBe('price')
    draft.price = '7,90'
    expect(itemDraftProblem(draft, 'el')).toBeNull()
    draft.optionGroups = groupsFromApi([{ title: 'Σως', isRequired: false, maxChoices: 2, choices: [{ name: 'Τζατζίκι', price: 0 }] }])
    draft.optionGroups[0].choices[0].name = ''
    expect(itemDraftProblem(draft, 'el')).toBe('group')
    draft.optionGroups[0].choices[0].name = 'Τζατζίκι'
    draft.sameAsCategory = false
    draft.printerIds = [1]
    expect(itemInput(draft)).toEqual({
      sectionId: 20,
      translations: { el: { name: 'Νέο', description: null }, en: { name: '', description: null } },
      price: 7.9,
      priceUnit: 'item',
      isActive: true,
      inStock: true,
      printerIds: [1],
      optionGroups: [{ title: 'Σως', isRequired: false, maxChoices: 2, choices: [{ name: 'Τζατζίκι', price: 0 }] }],
    })
    draft.sameAsCategory = true
    expect(itemInput(draft).printerIds).toEqual([])
    expect(Object.keys(itemInput(draft))).not.toContain('barcode')
  })

  it('sectionDraft / sectionInput and itemsMissingGroups', () => {
    const draft = sectionDraft({ ...sections[0], printerIds: [1], optionGroups: [{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }] }] }, languages)
    expect(draft.translations).toEqual({ el: { name: 'Σαλάτες' }, en: { name: 'Salads' } })
    expect(sectionInput(draft)).toEqual({
      translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } },
      printerIds: [1],
      optionGroups: [{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }] }],
    })
    const items = [item({ optionGroups: [{ title: 'μέγεθος' }] }), item({ id: 2, optionGroups: [] }), item({ id: 3, isArchived: true, optionGroups: [] })]
    expect(itemsMissingGroups(['Μέγεθος'], items)).toBe(1)
    expect(itemsMissingGroups([], items)).toBe(0)
  })
})
```

- [ ] **Step 6: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus`
Expected: fails to resolve `./menus.js`.

- [ ] **Step 7: Helpers**

`frontend/src/admin/sections/menus/menus.js`:
```js
import { t } from '../../lib/i18n.js'

export { moveInList } from '../../lib/list.js'

let keySeq = 0
/** Client-only key for v-for over draft groups/choices (the API has no ids for unsaved rows). */
export function nextKey() { return `k${++keySeq}` }

/** "en" → "EN". */
export function langLabel(code) { return String(code).slice(0, 2).toUpperCase() }

export function nameOf(record, lang) {
  const tr = record && record.translations ? record.translations[lang] : null
  return tr && tr.name ? tr.name : ''
}

export function descriptionOf(item, lang) {
  const tr = item && item.translations ? item.translations[lang] : null
  return tr && tr.description ? tr.description : ''
}

/** Lower-cases and strips accents so "σαλατα" matches "Σαλάτα". */
export function normalize(text) {
  return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()
}

export function typeLabel(menuType) { return t(`menus.types.${menuType}`) }

/** The tab's second line: the note when set, else the type label. */
export function tabNote(menu) { return menu.note || typeLabel(menu.menuType) }

export function formatPrice(price) {
  return '€' + (Number(price) || 0).toFixed(2).replace('.', ',')
}

/** "12,50" style text for inputs. */
export function priceText(price) { return (Number(price) || 0).toFixed(2).replace('.', ',') }

/** Number or null: digits with an optional comma/dot and up to two decimals. */
export function parsePrice(text) {
  const s = String(text ?? '').trim()
  if (!/^\d+([.,]\d{1,2})?$/.test(s)) return null
  return Number(s.replace(',', '.'))
}

export function printerNames(ids, printers) {
  return (ids || []).map((id) => (printers.find((p) => p.id === id) || {}).name).filter(Boolean).join(', ')
}

/** Rows for the current filters. A search ignores the category; archived rows only with showArchived. */
export function visibleItems(items, { catId = null, q = '', showArchived = false, sectionNames = {} }) {
  const needle = normalize(q)
  return items.filter((item) => {
    if (item.isArchived && !showArchived) return false
    if (needle === '') return catId === null || item.sectionId === catId
    const texts = [sectionNames[item.sectionId]]
    for (const tr of Object.values(item.translations || {})) texts.push(tr.name, tr.description)
    return texts.some((text) => normalize(text).includes(needle))
  })
}

export function optionChips(item) {
  const groups = item.optionGroups || []
  const required = groups.filter((g) => g.isRequired).length
  const optional = groups.length - required
  const chips = []
  if (required > 0) chips.push({ tone: 'amber', text: t('menus.list.required', { n: required }) })
  if (optional > 0) chips.push({ tone: 'default', text: t('menus.list.optional', { n: optional }) })
  return chips.length > 0 ? chips : [{ tone: 'default', text: t('menus.list.none') }]
}

/** ctx: { languages, defaultLanguage, printers, sectionNames, searching }. Parts in the spec's order, joined by " · ". */
export function itemSubline(item, ctx) {
  const parts = []
  if (!item.isActive) parts.push(t('menus.list.hidden'))
  if (item.isArchived) parts.push(t('menus.list.archived'))
  if (ctx.searching) parts.push(ctx.sectionNames[item.sectionId] || '')
  const missing = ctx.languages.filter((l) => l.code !== ctx.defaultLanguage && !nameOf(item, l.code)).map((l) => langLabel(l.code))
  if (missing.length > 0) parts.push(t('menus.list.missingName', { lang: missing.join('/') }))
  if (item.printerIds && item.printerIds.length > 0) parts.push(t('menus.list.prints', { names: printerNames(item.printerIds, ctx.printers) }))
  parts.push(descriptionOf(item, ctx.defaultLanguage) || t('menus.list.noDescription'))
  return parts.filter(Boolean).join(' · ')
}

/** "EN ✓ · DE λείπει" over the non-default languages. */
export function languageSummary(translations, languages, defaultLanguage) {
  return languages
    .filter((l) => l.code !== defaultLanguage)
    .map((l) => `${langLabel(l.code)} ${translations[l.code] && translations[l.code].name ? t('menus.translations.ok') : t('menus.translations.missing')}`)
    .join(' · ')
}

export function catalogueText({ q, catName, menuName, n }) {
  if (q) return t('menus.list.searchTitle', { q, n })
  if (catName) return t('menus.list.catTitle', { cat: catName, n })
  return t('menus.list.allTitle', { menu: menuName, n })
}

function orderKey(x, sectionOrder) {
  return [sectionOrder.get(x.sectionId) ?? Number.MAX_SAFE_INTEGER, x.position ?? Number.MAX_SAFE_INTEGER, x.id ?? Number.MAX_SAFE_INTEGER]
}

function keyAfter(a, b) {
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return a[i] > b[i]
  return false
}

/** Replaces or inserts `saved`, keeping the list ordered by section position, item position, id. */
export function insertItemInOrder(items, saved, sections) {
  const rest = items.filter((x) => x.id !== saved.id)
  const order = new Map(sections.map((s) => [s.id, s.position]))
  const mine = orderKey(saved, order)
  const index = rest.findIndex((x) => keyAfter(orderKey(x, order), mine))
  if (index === -1) return [...rest, saved]
  return [...rest.slice(0, index), saved, ...rest.slice(index)]
}

/** Replaces every item of `sectionId` with `run` (in run order) at the place the first of them held. */
export function replaceSectionRun(items, sectionId, run) {
  const out = []
  let done = false
  for (const x of items) {
    if (x.sectionId !== sectionId) { out.push(x); continue }
    if (!done) { out.push(...run); done = true }
  }
  if (!done) out.push(...run)
  return out
}

/** Server order: active first, then by name. */
export function sortMenus(menus) {
  return [...menus].sort((a, b) => (a.isActive === b.isActive ? a.name.localeCompare(b.name, 'el') : a.isActive ? -1 : 1))
}

/** A list summary computed from a detail payload. */
export function summaryOf(detail) {
  const live = detail.items.filter((i) => !i.isArchived).length
  return {
    id: detail.id, name: detail.name, note: detail.note, menuType: detail.menuType, isActive: detail.isActive,
    sectionCount: detail.sections.length, itemCount: live, archivedCount: detail.items.length - live,
  }
}

/* ---------- option groups ---------- */

export function newChoice() { return { key: nextKey(), name: '', price: '' } }

export function newGroup() { return { key: nextKey(), title: '', isRequired: false, maxChoices: 1, choices: [newChoice()] } }

export function groupsFromApi(groups) {
  return (groups || []).map((g) => ({
    key: nextKey(), title: g.title, isRequired: !!g.isRequired, maxChoices: g.maxChoices || 1,
    choices: (g.choices || []).map((c) => ({ key: nextKey(), name: c.name, price: priceText(c.price) })),
  }))
}

export function groupsToInput(groups) {
  return groups.map((g) => ({
    title: g.title.trim(), isRequired: !!g.isRequired, maxChoices: Number(g.maxChoices) || 1,
    choices: g.choices.filter((c) => c.name.trim() !== '').map((c) => ({ name: c.name.trim(), price: parsePrice(c.price === '' ? '0' : c.price) ?? 0 })),
  }))
}

/** null when every group has a title and at least one named choice with a valid (or empty) price. */
export function groupProblem(groups) {
  for (const g of groups) {
    if (!g.title || g.title.trim() === '') return 'title'
    const named = g.choices.filter((c) => c.name && c.name.trim() !== '')
    if (named.length === 0) return 'choice'
    if (named.some((c) => c.price !== '' && parsePrice(c.price) === null)) return 'choice'
  }
  return null
}

/* ---------- item drafts ---------- */

function translationsDraft(record, languages, withDescription) {
  const out = {}
  for (const l of languages) {
    const tr = record && record.translations ? record.translations[l.code] || {} : {}
    out[l.code] = withDescription ? { name: tr.name || '', description: tr.description || '' } : { name: tr.name || '' }
  }
  return out
}

export function itemDraft(item, { sectionId, languages }) {
  if (!item) {
    return {
      id: null, sectionId, translations: translationsDraft(null, languages, true), price: '', priceUnit: 'item',
      isActive: true, inStock: true, sameAsCategory: true, printerIds: [], optionGroups: [],
    }
  }
  return {
    id: item.id, sectionId: item.sectionId, translations: translationsDraft(item, languages, true), price: priceText(item.price),
    priceUnit: item.priceUnit || 'item', isActive: !!item.isActive, inStock: !!item.inStock,
    sameAsCategory: !item.printerIds || item.printerIds.length === 0, printerIds: [...(item.printerIds || [])],
    optionGroups: groupsFromApi(item.optionGroups),
  }
}

/** The first thing blocking a save: 'name' | 'price' | 'group' | null. */
export function itemDraftProblem(draft, defaultLanguage) {
  if (!draft.translations[defaultLanguage] || draft.translations[defaultLanguage].name.trim() === '') return 'name'
  if (parsePrice(draft.price) === null) return 'price'
  if (groupProblem(draft.optionGroups) !== null) return 'group'
  return null
}

/** The full ItemInput body. Never includes the advanced fields (barcode, fiscal, drink, quantity). */
export function itemInput(draft) {
  const translations = {}
  for (const [code, tr] of Object.entries(draft.translations)) {
    translations[code] = { name: tr.name.trim(), description: tr.description && tr.description.trim() !== '' ? tr.description.trim() : null }
  }
  return {
    sectionId: draft.sectionId,
    translations,
    price: parsePrice(draft.price),
    priceUnit: draft.priceUnit,
    isActive: !!draft.isActive,
    inStock: !!draft.inStock,
    printerIds: draft.sameAsCategory ? [] : [...draft.printerIds],
    optionGroups: groupsToInput(draft.optionGroups),
  }
}

/* ---------- section drafts ---------- */

export function sectionDraft(section, languages) {
  return {
    id: section.id, translations: translationsDraft(section, languages, false),
    printerIds: [...(section.printerIds || [])], optionGroups: groupsFromApi(section.optionGroups),
  }
}

export function sectionInput(draft) {
  const translations = {}
  for (const [code, tr] of Object.entries(draft.translations)) translations[code] = { name: tr.name.trim() }
  return { translations, printerIds: [...draft.printerIds], optionGroups: groupsToInput(draft.optionGroups) }
}

/** How many non-archived items lack at least one of the given group titles (case- and accent-insensitive). */
export function itemsMissingGroups(groupTitles, items) {
  const wanted = groupTitles.map(normalize).filter(Boolean)
  if (wanted.length === 0) return 0
  return items.filter((i) => !i.isArchived).filter((i) => {
    const have = new Set((i.optionGroups || []).map((g) => normalize(g.title)))
    return wanted.some((w) => !have.has(w))
  }).length
}
```

- [ ] **Step 8: Run all front-end tests**

Run: `cd frontend && npm test`
Expected: green (menus helpers, components, Tables unchanged).

- [ ] **Step 9: Commit**

```bash
git add frontend/src/admin/messages/el.js frontend/src/admin/styles/components.css frontend/src/admin/components/BoTabs.vue frontend/src/admin/components/BoIcon.vue frontend/src/admin/components/components.test.js frontend/src/admin/lib/list.js frontend/src/admin/sections/tables/tables.js frontend/src/admin/sections/menus/menus.js frontend/src/admin/sections/menus/menus.test.js
git commit -m "feat(menus): front-end foundations — messages, styles, tab notes, pure helpers

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 5: `useMenus` composable

**Files:**
- Create: `frontend/src/admin/sections/menus/useMenus.js`, `frontend/src/admin/sections/menus/useMenus.test.js`

**Interfaces:**
- Consumes: `api`, `useToast`, `useUrlState`, `t`/`plural`, helpers from Task 4 (`visibleItems`, `nameOf`, `insertItemInOrder`, `replaceSectionRun`, `sortMenus`, `summaryOf`).
- Produces: `useMenus(props)` where `props = { list: {menus, languages, printers, defaultLanguage}, menu: detail|null }` returning:
  - state: `menus` (ref, summaries), `languages`, `printers`, `defaultLanguage`, `menu` (ref, detail|null), `menuId`, `loading`, `busy`, `q`, `catId` (writable computed, number|null), `itemId` (writable computed), `showArchived` (writable computed), `selectedIds` (ref array)
  - derived: `sections` (sorted), `items`, `sectionNames` ({id: name}), `currentSection`, `visible`, `canReorder`, `openItem`, `countBySection`, `liveCount`, `totalItems`, `allVisibleSelected`
  - actions: `selectMenu(id)`, `setSearch(text)`, `selectCat(id|null)`, `toggleArchived()`, `toggleSelect(id)`, `toggleSelectAll()`, `clearSelection()`, `setActive(id, bool)`, `setInStock(id, bool)`, `saveItem(input, id|null)` (throws ApiError), `deleteItem(id)` (throws), `archiveItems(ids, bool)`, `setStock(ids, bool)`, `moveItem(id, dir)`, `createSection(name)`, `moveSection(id, dir)`, `saveSection(id, input)` (throws), `deleteSection(id)` (throws), `applyDefaultGroups(id)` (throws), `createMenu(input)` (throws), `updateMenu(id, input)` (throws), `copyItems(ids, targetMenuIds, overwrite)` (throws), `copySection(id, targetMenuIds, overwrite)` (throws), `refreshMenus()`.
  - "throws" = the caller (a drawer/dialog) renders the `ApiError.fields` or message; everything else toasts its own errors.

- [ ] **Step 1: Write the failing tests**

`frontend/src/admin/sections/menus/useMenus.test.js`:
```js
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useMenus } from './useMenus.js'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }]
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false,
  printerIds: [], optionGroups: [], translations: { el: { name: 'Χωριάτικη', description: null }, en: { name: '', description: null } }, ...over,
})
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { el: { name: 'Σαλάτες' }, en: { name: '' } }, printerIds: [1], optionGroups: [], itemCount: 2, ...over })

function detail() {
  return {
    id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true,
    sections: [section(), section({ id: 20, position: 2, translations: { el: { name: 'Κυρίως' }, en: { name: '' } }, itemCount: 1 })],
    items: [
      item({ id: 1, sectionId: 10, position: 1 }),
      item({ id: 2, sectionId: 10, position: 2, isArchived: true }),
      item({ id: 3, sectionId: 10, position: 3 }),
      item({ id: 4, sectionId: 20, position: 1, translations: { el: { name: 'Μπριζόλα', description: null }, en: { name: 'Steak', description: null } } }),
    ],
  }
}

function props(over = {}) {
  return {
    list: {
      menus: [
        { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 2, itemCount: 3, archivedCount: 1 },
        { id: 7, name: 'Stuff', note: null, menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 5, archivedCount: 0 },
      ],
      languages, printers, defaultLanguage: 'el',
    },
    menu: detail(),
    ...over,
  }
}

describe('useMenus', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/menus')
    useToast().message.value = ''
  })

  it('mirrors the selected menu to the url and derives the lists', async () => {
    const m = useMenus(props())
    await nextTick()
    expect(window.location.search).toBe('?menu=1')
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20])
    expect(m.sectionNames.value).toEqual({ 10: 'Σαλάτες', 20: 'Κυρίως' })
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 3, 4])
    expect(m.countBySection.value).toEqual({ 10: 2, 20: 1 })
    expect(m.liveCount.value).toBe(3)
    expect(m.totalItems.value).toBe(8)
    expect(m.canReorder.value).toBe(false)
  })

  it('selectMenu fetches, resets filters and ignores a stale response', async () => {
    const m = useMenus(props())
    m.selectCat(10)
    m.toggleSelect(1)
    let resolveSeven
    api.get.mockImplementationOnce(() => new Promise((r) => { resolveSeven = r }))
    api.get.mockResolvedValueOnce({ menu: { ...detail(), id: 9, name: 'Nine', items: [], sections: [] } })
    const first = m.selectMenu(7)
    expect(m.loading.value).toBe(true)
    expect(m.catId.value).toBeNull()
    expect(m.selectedIds.value).toEqual([])
    const second = m.selectMenu(9)
    await second
    expect(m.menu.value.id).toBe(9)
    resolveSeven({ menu: { ...detail(), id: 7, name: 'Stuff' } })
    await first
    expect(m.menu.value.id).toBe(9)
    expect(m.loading.value).toBe(false)
    expect(window.location.search).toBe('?menu=9')
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/7')
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/9')
  })

  it('search clears the category and disables reorder; selecting a category clears the search', () => {
    const m = useMenus(props())
    m.selectCat(10)
    expect(m.canReorder.value).toBe(true)
    m.setSearch('steak')
    expect(m.catId.value).toBeNull()
    expect(m.visible.value.map((x) => x.id)).toEqual([4])
    expect(m.canReorder.value).toBe(false)
    m.selectCat(20)
    expect(m.q.value).toBe('')
    expect(m.visible.value.map((x) => x.id)).toEqual([4])
  })

  it('the archived chip reveals archived rows and openItem finds an archived item from the url', async () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=2')
    const m = useMenus(props())
    expect(m.openItem.value.id).toBe(2)
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 3, 4])
    m.toggleArchived()
    await nextTick()
    expect(window.location.search).toContain('archived=1')
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 2, 3, 4])
  })

  it('moveItem swaps across a hidden archived row, sends the full category order and rolls back on failure', async () => {
    const m = useMenus(props())
    m.selectCat(10)
    api.put.mockResolvedValueOnce(null)
    await m.moveItem(1, 1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10/items/order', { ids: [3, 2, 1] })
    expect(m.items.value.map((x) => [x.id, x.position])).toEqual([[3, 1], [2, 2], [1, 3], [4, 1]])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await m.moveItem(1, -1)
    await flushPromises()
    expect(m.items.value.map((x) => x.id)).toEqual([3, 2, 1, 4])
    expect(useToast().message.value).toBe('Σφάλμα')
  })

  it('saveItem replaces the row, re-sorts a moved item and refreshes the counts', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ item: item({ id: 1, sectionId: 20, position: 2, price: 9 }) })
    const saved = await m.saveItem({ price: 9, sectionId: 20 }, 1)
    expect(saved.sectionId).toBe(20)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { price: 9, sectionId: 20 })
    expect(m.items.value.map((x) => x.id)).toEqual([2, 3, 4, 1])
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Χωριάτικη')
    api.post.mockResolvedValueOnce({ item: item({ id: 5, sectionId: 10, position: 4, translations: { el: { name: 'Νέο' }, en: { name: '' } } }) })
    await m.saveItem({ sectionId: 10 }, null)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/items', { sectionId: 10 })
    expect(m.items.value.map((x) => x.id)).toEqual([2, 3, 5, 4, 1])
    expect(m.menus.value[0].itemCount).toBe(4)
    expect(useToast().message.value).toBe('Προστέθηκε · Νέο')
  })

  it('saveItem rethrows so the drawer can show field errors', async () => {
    const m = useMenus(props())
    api.put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { name: 'Δώστε όνομα' }))
    await expect(m.saveItem({}, 1)).rejects.toMatchObject({ fields: { name: 'Δώστε όνομα' } })
  })

  it('checkbox toggles patch one item and toast', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ item: item({ id: 1, isActive: false }) })
    await m.setActive(1, false)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { isActive: false })
    expect(m.items.value[0].isActive).toBe(false)
    expect(useToast().message.value).toBe('Κρυφό · Χωριάτικη')
    api.put.mockResolvedValueOnce({ item: item({ id: 1, inStock: false }) })
    await m.setInStock(1, false)
    expect(useToast().message.value).toBe('Μη διαθέσιμο · Χωριάτικη')
  })

  it('bulk stock patches locally after a 204 and archiving drops the rows from the selection', async () => {
    const m = useMenus(props())
    m.toggleSelectAll()
    expect(m.selectedIds.value).toEqual([1, 3, 4])
    expect(m.allVisibleSelected.value).toBe(true)
    api.put.mockResolvedValueOnce(null)
    await m.setStock([1, 3], false)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/stock', { ids: [1, 3], inStock: false })
    expect(m.items.value.filter((x) => !x.inStock).map((x) => x.id)).toEqual([1, 3])
    expect(useToast().message.value).toBe('Εκτός διαθεσιμότητας · 2 προϊόντα')
    api.put.mockResolvedValueOnce(null)
    await m.archiveItems([1], true)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/archive', { ids: [1], isArchived: true })
    expect(m.items.value[0].isArchived).toBe(true)
    expect(m.selectedIds.value).toEqual([3, 4])
    expect(m.menus.value[0]).toMatchObject({ itemCount: 2, archivedCount: 2 })
    m.toggleSelectAll()
    expect(m.selectedIds.value).toEqual([])
  })

  it('deleteItem removes the row and closes the drawer; a 409 is rethrown', async () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=3')
    const m = useMenus(props())
    api.delete.mockResolvedValueOnce(null)
    await m.deleteItem(3)
    expect(m.items.value.map((x) => x.id)).toEqual([1, 2, 4])
    expect(m.itemId.value).toBeNull()
    expect(useToast().message.value).toBe('Διαγράφηκε · Χωριάτικη')
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το'))
    await expect(m.deleteItem(1)).rejects.toMatchObject({ status: 409 })
    expect(m.items.value).toHaveLength(3)
  })

  it('createSection appends and selects; moveSection is optimistic with rollback; deleteSection clears the url', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ section: section({ id: 30, position: 3, translations: { el: { name: 'Γλυκά' }, en: { name: '' } }, itemCount: 0 }) })
    await m.createSection('Γλυκά')
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus/1/sections', { translations: { el: { name: 'Γλυκά' } } })
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20, 30])
    expect(m.catId.value).toBe(30)
    expect(m.menus.value[0].sectionCount).toBe(3)
    api.put.mockResolvedValueOnce(null)
    await m.moveSection(30, -1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/menus/1/sections/order', { ids: [10, 30, 20] })
    expect(m.sections.value.map((s) => [s.id, s.position])).toEqual([[10, 1], [30, 2], [20, 3]])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await m.moveSection(30, -1)
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 30, 20])
    api.delete.mockResolvedValueOnce(null)
    await m.deleteSection(30)
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20])
    expect(m.catId.value).toBeNull()
    expect(window.location.search).not.toContain('cat=')
  })

  it('saveSection replaces the section; applyDefaultGroups reloads the menu', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ section: section({ printerIds: [] }) })
    await m.saveSection(10, { printerIds: [] })
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10', { printerIds: [] })
    expect(m.sections.value[0].printerIds).toEqual([])
    api.post.mockResolvedValueOnce({ updated: 2 })
    api.get.mockResolvedValueOnce({ menu: { ...detail(), items: detail().items.map((x) => ({ ...x, optionGroups: [{ title: 'Σως' }] })) } })
    const updated = await m.applyDefaultGroups(10)
    expect(updated).toBe(2)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/apply-default-groups', {})
    expect(m.items.value[0].optionGroups).toHaveLength(1)
    expect(useToast().message.value).toBe('Προστέθηκαν σε 2 προϊόντα')
  })

  it('createMenu switches to the new tab; updateMenu patches the summary and the open detail', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ menu: { ...detail(), id: 12, name: 'Brunch', sections: [], items: [] } })
    await m.createMenu({ name: 'Brunch', menuType: 'a_la_carte' })
    expect(m.menu.value.id).toBe(12)
    expect(window.location.search).toBe('?menu=12')
    expect(m.menus.value.map((x) => x.name)).toEqual(['À la carte', 'Brunch', 'Stuff'])
    api.put.mockResolvedValueOnce({ menu: { id: 12, name: 'Brunch 2', note: 'Κυριακές', menuType: 'a_la_carte', isActive: false, sectionCount: 0, itemCount: 0, archivedCount: 0 } })
    await m.updateMenu(12, { name: 'Brunch 2', note: 'Κυριακές', isActive: false })
    expect(m.menu.value).toMatchObject({ name: 'Brunch 2', note: 'Κυριακές', isActive: false })
    expect(m.menus.value.map((x) => x.name)).toEqual(['À la carte', 'Stuff', 'Brunch 2'])
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Brunch 2')
  })

  it('copy toasts the result and refreshes the list counts', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 1 })
    api.get.mockResolvedValueOnce({ menus: [{ ...props().list.menus[0] }, { ...props().list.menus[1], itemCount: 7 }], languages, printers, defaultLanguage: 'el' })
    await m.copyItems([1, 3], [7], false)
    expect(api.post).toHaveBeenCalledWith('/admin/api/items/copy', { ids: [1, 3], targetMenuIds: [7], overwrite: false })
    expect(useToast().message.value).toBe('Αντιγράφηκαν 2, παραλείφθηκαν 1')
    expect(m.menus.value[1].itemCount).toBe(7)
    api.post.mockResolvedValueOnce({ copied: 3, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus, languages, printers, defaultLanguage: 'el' })
    await m.copySection(10, [7], true)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/copy', { targetMenuIds: [7], overwrite: true })
  })

  it('starts without a menu when the list is empty', () => {
    const m = useMenus(props({ list: { menus: [], languages, printers, defaultLanguage: 'el' }, menu: null }))
    expect(m.menu.value).toBeNull()
    expect(m.visible.value).toEqual([])
    expect(m.sections.value).toEqual([])
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus/useMenus.test.js`
Expected: cannot resolve `./useMenus.js`.

- [ ] **Step 3: Composable**

`frontend/src/admin/sections/menus/useMenus.js`:
```js
import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t, plural } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { visibleItems, nameOf, insertItemInOrder, replaceSectionRun, sortMenus, summaryOf } from './menus.js'

const BASE = '/admin/api'

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

function clone(value) { return JSON.parse(JSON.stringify(value)) }

/** State and API calls for the Menus page. props = { list: {menus, languages, printers, defaultLanguage}, menu: detail|null } */
export function useMenus(props) {
  const menus = ref(sortMenus(props.list.menus))
  const languages = props.list.languages
  const printers = props.list.printers
  const defaultLanguage = props.list.defaultLanguage
  const menu = ref(props.menu ? clone(props.menu) : null)
  const url = useUrlState(['menu', 'cat', 'item', 'archived'])
  if (menu.value) url.menu.value = String(menu.value.id)
  const { show } = useToast()

  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)
  const loading = ref(false)
  const q = ref('')
  const selectedIds = ref([])

  const menuId = computed(() => (menu.value ? menu.value.id : null))
  const catId = computed({ get: () => toId(url.cat.value), set: (v) => { url.cat.value = v === null ? null : String(v) } })
  const itemId = computed({ get: () => toId(url.item.value), set: (v) => { url.item.value = v === null ? null : String(v) } })
  const showArchived = computed({ get: () => url.archived.value === '1', set: (v) => { url.archived.value = v ? '1' : null } })

  const sections = computed(() => (menu.value ? [...menu.value.sections].sort((a, b) => a.position - b.position || a.id - b.id) : []))
  const items = computed(() => (menu.value ? menu.value.items : []))
  const sectionNames = computed(() => Object.fromEntries(sections.value.map((s) => [s.id, nameOf(s, defaultLanguage)])))
  const currentSection = computed(() => sections.value.find((s) => s.id === catId.value) || null)
  const visible = computed(() => visibleItems(items.value, {
    catId: currentSection.value ? currentSection.value.id : null, q: q.value, showArchived: showArchived.value, sectionNames: sectionNames.value,
  }))
  const canReorder = computed(() => currentSection.value !== null && q.value.trim() === '')
  const openItem = computed(() => (itemId.value === null ? null : items.value.find((x) => x.id === itemId.value) || null))
  const countBySection = computed(() => {
    const counts = {}
    for (const i of items.value) if (!i.isArchived) counts[i.sectionId] = (counts[i.sectionId] || 0) + 1
    return counts
  })
  const liveCount = computed(() => items.value.filter((i) => !i.isArchived).length)
  const totalItems = computed(() => menus.value.reduce((n, m) => n + (m.itemCount || 0), 0))
  const allVisibleSelected = computed(() => visible.value.length > 0 && visible.value.every((x) => selectedIds.value.includes(x.id)))

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  function itemName(item) { return nameOf(item, defaultLanguage) }

  function syncCounts() {
    if (!menu.value) return
    const summary = summaryOf(menu.value)
    menus.value = menus.value.map((m) => (m.id === summary.id ? { ...m, ...summary } : m))
  }

  function replaceItem(saved) { menu.value.items = insertItemInOrder(menu.value.items, saved, sections.value) }
  function patchItems(ids, patch) { menu.value.items = menu.value.items.map((x) => (ids.includes(x.id) ? { ...x, ...patch } : x)) }

  /* ---- navigation & filters ---- */

  function resetView() {
    catId.value = null
    itemId.value = null
    q.value = ''
    selectedIds.value = []
  }

  async function selectMenu(id) {
    if (id === menuId.value && !loading.value) return
    url.menu.value = String(id)
    resetView()
    loading.value = true
    try {
      const { menu: data } = await run(() => api.get(`${BASE}/menus/${id}`))
      if (url.menu.value !== String(id)) return
      menu.value = data
    } catch (e) {
      if (url.menu.value === String(id)) show(e.message)
    } finally {
      if (url.menu.value === String(id)) loading.value = false
    }
  }

  function setSearch(text) {
    q.value = text
    if (text.trim() !== '') catId.value = null
  }

  function selectCat(id) {
    catId.value = id
    q.value = ''
  }

  function toggleArchived() { showArchived.value = !showArchived.value }

  /* ---- selection ---- */

  function toggleSelect(id) {
    selectedIds.value = selectedIds.value.includes(id) ? selectedIds.value.filter((x) => x !== id) : [...selectedIds.value, id]
  }

  function toggleSelectAll() {
    selectedIds.value = allVisibleSelected.value ? [] : visible.value.map((x) => x.id)
  }

  function clearSelection() { selectedIds.value = [] }

  /* ---- items ---- */

  async function patchItem(id, patch, toastKey) {
    try {
      const { item } = await run(() => api.put(`${BASE}/items/${id}`, patch))
      replaceItem(item)
      show(t(toastKey, { name: itemName(item) }))
      return item
    } catch (e) {
      show(e.message)
      return null
    }
  }

  const setActive = (id, isActive) => patchItem(id, { isActive }, isActive ? 'menus.item.toast.active' : 'menus.item.toast.hidden')
  const setInStock = (id, inStock) => patchItem(id, { inStock }, inStock ? 'menus.item.toast.inStock' : 'menus.item.toast.outOfStock')

  /** Throws ApiError (422 fields, 404…) for the drawer to render. */
  async function saveItem(input, id = null) {
    const { item } = await run(() => (id === null ? api.post(`${BASE}/sections/${input.sectionId}/items`, input) : api.put(`${BASE}/items/${id}`, input)))
    replaceItem(item)
    syncCounts()
    show(t(id === null ? 'menus.item.toast.added' : 'menus.item.toast.saved', { name: itemName(item) }))
    return item
  }

  /** Throws (409 when the item is in orders). */
  async function deleteItem(id) {
    const victim = items.value.find((x) => x.id === id)
    await run(() => api.delete(`${BASE}/items/${id}`))
    menu.value.items = menu.value.items.filter((x) => x.id !== id)
    selectedIds.value = selectedIds.value.filter((x) => x !== id)
    if (itemId.value === id) itemId.value = null
    syncCounts()
    show(t('menus.item.toast.deleted', { name: victim ? itemName(victim) : '' }))
  }

  async function archiveItems(ids, isArchived) {
    try {
      await run(() => api.put(`${BASE}/items/archive`, { ids, isArchived }))
      patchItems(ids, { isArchived })
      if (isArchived) selectedIds.value = selectedIds.value.filter((x) => !ids.includes(x))
      syncCounts()
      const first = items.value.find((x) => x.id === ids[0])
      show(t(isArchived ? 'menus.item.toast.archived' : 'menus.item.toast.restored', { name: first ? itemName(first) : '' }))
    } catch (e) {
      show(e.message)
    }
  }

  async function setStock(ids, inStock) {
    try {
      await run(() => api.put(`${BASE}/items/stock`, { ids, inStock }))
      patchItems(ids, { inStock })
      show(plural(inStock ? 'menus.bulk.stockOn' : 'menus.bulk.stockOff', ids.length))
    } catch (e) {
      show(e.message)
    }
  }

  async function moveItem(id, dir) {
    if (busy.value || !canReorder.value) return
    const index = visible.value.findIndex((x) => x.id === id)
    const target = visible.value[index + dir]
    if (index === -1 || !target) return
    const section = currentSection.value
    const before = menu.value.items
    const run0 = before.filter((x) => x.sectionId === section.id)
    const a = run0.findIndex((x) => x.id === id)
    const b = run0.findIndex((x) => x.id === target.id)
    const swapped = run0.slice()
    ;[swapped[a], swapped[b]] = [swapped[b], swapped[a]]
    const renumbered = swapped.map((x, i) => ({ ...x, position: i + 1 }))
    menu.value.items = replaceSectionRun(before, section.id, renumbered)
    try {
      await run(() => api.put(`${BASE}/sections/${section.id}/items/order`, { ids: renumbered.map((x) => x.id) }))
    } catch (e) {
      menu.value.items = before
      show(e.message)
    }
  }

  /* ---- sections ---- */

  async function createSection(name) {
    try {
      const { section } = await run(() => api.post(`${BASE}/menus/${menuId.value}/sections`, { translations: { [defaultLanguage]: { name } } }))
      menu.value.sections = [...menu.value.sections, section]
      selectCat(section.id)
      syncCounts()
      show(t('menus.cats.added', { name: nameOf(section, defaultLanguage) }))
      return section
    } catch (e) {
      show(e.message)
      return null
    }
  }

  async function moveSection(id, dir) {
    if (busy.value) return
    const ordered = sections.value
    const index = ordered.findIndex((s) => s.id === id)
    const target = index + dir
    if (index === -1 || target < 0 || target >= ordered.length) return
    const before = menu.value.sections
    const swapped = ordered.slice()
    ;[swapped[index], swapped[target]] = [swapped[target], swapped[index]]
    menu.value.sections = swapped.map((s, i) => ({ ...s, position: i + 1 }))
    try {
      await run(() => api.put(`${BASE}/menus/${menuId.value}/sections/order`, { ids: swapped.map((s) => s.id) }))
    } catch (e) {
      menu.value.sections = before
      show(e.message)
    }
  }

  /** Throws for the drawer. */
  async function saveSection(id, input) {
    const { section } = await run(() => api.put(`${BASE}/sections/${id}`, input))
    menu.value.sections = menu.value.sections.map((s) => (s.id === section.id ? section : s))
    show(t('menus.cat.toast.saved', { name: nameOf(section, defaultLanguage) }))
    return section
  }

  /** Throws (409 while items exist). */
  async function deleteSection(id) {
    const victim = sections.value.find((s) => s.id === id)
    await run(() => api.delete(`${BASE}/sections/${id}`))
    menu.value.sections = menu.value.sections.filter((s) => s.id !== id)
    if (catId.value === id) catId.value = null
    syncCounts()
    show(t('menus.cat.toast.deleted', { name: victim ? nameOf(victim, defaultLanguage) : '' }))
  }

  /** Throws. Reloads the menu because many items change. */
  async function applyDefaultGroups(id) {
    const { updated } = await run(() => api.post(`${BASE}/sections/${id}/apply-default-groups`, {}))
    const { menu: data } = await run(() => api.get(`${BASE}/menus/${menuId.value}`))
    menu.value = data
    show(t('menus.cat.applied', { n: updated }))
    return updated
  }

  /* ---- menus ---- */

  /** Throws (422/409 fields.name). */
  async function createMenu(input) {
    const { menu: created } = await run(() => api.post(`${BASE}/menus`, input))
    menus.value = sortMenus([...menus.value, summaryOf(created)])
    url.menu.value = String(created.id)
    resetView()
    menu.value = created
    show(t('menus.menu.toast.created', { name: created.name }))
    return created
  }

  /** Throws (422/409 fields.name). */
  async function updateMenu(id, input) {
    const { menu: summary } = await run(() => api.put(`${BASE}/menus/${id}`, input))
    menus.value = sortMenus(menus.value.map((m) => (m.id === id ? { ...m, ...summary } : m)))
    if (menu.value && menu.value.id === id) {
      menu.value = { ...menu.value, name: summary.name, note: summary.note, menuType: summary.menuType, isActive: summary.isActive }
    }
    show(t('menus.menu.toast.saved', { name: summary.name }))
    return summary
  }

  async function refreshMenus() {
    try {
      const data = await api.get(`${BASE}/menus`)
      menus.value = sortMenus(data.menus)
    } catch (e) {
      show(e.message)
    }
  }

  /** Throws (422 fields.targetMenuIds). */
  async function copyItems(ids, targetMenuIds, overwrite) {
    const result = await run(() => api.post(`${BASE}/items/copy`, { ids, targetMenuIds, overwrite }))
    show(t('menus.copy.result', result))
    await refreshMenus()
    return result
  }

  /** Throws. */
  async function copySection(id, targetMenuIds, overwrite) {
    const result = await run(() => api.post(`${BASE}/sections/${id}/copy`, { targetMenuIds, overwrite }))
    show(t('menus.copy.result', result))
    await refreshMenus()
    return result
  }

  return {
    menus, languages, printers, defaultLanguage, menu, menuId, loading, busy, q, catId, itemId, showArchived, selectedIds,
    sections, items, sectionNames, currentSection, visible, canReorder, openItem, countBySection, liveCount, totalItems, allVisibleSelected,
    selectMenu, setSearch, selectCat, toggleArchived, toggleSelect, toggleSelectAll, clearSelection,
    setActive, setInStock, saveItem, deleteItem, archiveItems, setStock, moveItem,
    createSection, moveSection, saveSection, deleteSection, applyDefaultGroups,
    createMenu, updateMenu, refreshMenus, copyItems, copySection,
  }
}
```

- [ ] **Step 4: Run the tests**

Run: `cd frontend && npm test`
Expected: green.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/admin/sections/menus/useMenus.js frontend/src/admin/sections/menus/useMenus.test.js
git commit -m "feat(menus): useMenus composable — state, filters, optimistic reorder, API calls

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 6: Editor widgets: `TranslationsFields`, `PrinterChips`, `OptionGroupsEditor`

**Files:**
- Create: `frontend/src/admin/sections/menus/TranslationsFields.vue`, `TranslationsFields.test.js`, `PrinterChips.vue`, `PrinterChips.test.js`, `OptionGroupsEditor.vue`, `OptionGroupsEditor.test.js` (all under `frontend/src/admin/sections/menus/`)

**Interfaces:**
- Consumes: `BoField`, `BoChip`, `BoSegmented`, `BoEmpty`, `BoIcon`; `langLabel`, `languageSummary`, `printerNames`, `newGroup`, `newChoice` from `./menus.js`.
- Produces:
  - `TranslationsFields` props `modelValue` ({code: {name, description?}}), `languages`, `defaultLanguage`, `withDescription` (Boolean), `errors` (Object: `name`, `translations`), `idPrefix` (String); emits `update:modelValue` with a new object. Exposes `focusName()`.
  - `PrinterChips` props `modelValue` (Array of ids), `printers`, `sameAs` (Boolean: show the "same as category" chip; on = empty list), `categoryPrinterIds` (Array), `hint` (String); emits `update:modelValue`.
  - `OptionGroupsEditor` props `modelValue` (Array of draft groups with `key`), `title` (String); emits `update:modelValue`. Max choices clamp 1–10.
  - Test hooks: `data-test` attributes named in the code below.

- [ ] **Step 1: Write the failing tests**

`TranslationsFields.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TranslationsFields from './TranslationsFields.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }, { id: 3, code: 'de', name: 'Deutsch' }]
const value = { el: { name: 'Χωριάτικη', description: 'Με φέτα' }, en: { name: 'Greek salad', description: '' }, de: { name: '', description: '' } }

describe('TranslationsFields', () => {
  it('shows the default-language fields, the summary and placeholders from the default values', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguage: 'el', withDescription: true, errors: {} } })
    expect(w.find('[data-test="name-default"]').element.value).toBe('Χωριάτικη')
    expect(w.find('.bo-field__label').text()).toBe('Όνομα (EL)')
    expect(w.find('[data-test="description-default"]').element.value).toBe('Με φέτα')
    expect(w.find('[data-test="others-summary"]').text()).toBe('EN ✓ · DE λείπει')
    expect(w.find('[data-test="name-en"]').exists()).toBe(false)
    await w.find('[data-test="others-toggle"]').trigger('click')
    expect(w.find('[data-test="name-de"]').attributes('placeholder')).toBe('Χωριάτικη')
    expect(w.find('[data-test="description-de"]').attributes('placeholder')).toBe('Με φέτα')
    expect(w.text()).toContain('οι πελάτες βλέπουν το EL κείμενο')
  })

  it('emits a new object on input and renders the name error', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguage: 'el', withDescription: false, errors: { name: 'Δώστε όνομα' } } })
    expect(w.find('[data-test="description-default"]').exists()).toBe(false)
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Δώστε όνομα')
    await w.find('[data-test="name-default"]').setValue('Νέο')
    const emitted = w.emitted('update:modelValue')[0][0]
    expect(emitted.el.name).toBe('Νέο')
    expect(emitted).not.toBe(value)
    expect(value.el.name).toBe('Χωριάτικη')
  })

  it('hides the collapsible when only the default language is active', () => {
    const w = mount(TranslationsFields, { props: { modelValue: { el: { name: 'A' } }, languages: [languages[0]], defaultLanguage: 'el', withDescription: false, errors: {} } })
    expect(w.find('[data-test="others-toggle"]').exists()).toBe(false)
  })
})
```

`PrinterChips.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PrinterChips from './PrinterChips.vue'

const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]

describe('PrinterChips', () => {
  it('shows "same as category" on when the list is empty and toggles printers', async () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, sameAs: true, categoryPrinterIds: [1], hint: 'h' } })
    const same = w.find('[data-test="same-as"]')
    expect(same.text()).toBe('Ίδιοι με την κατηγορία · Κουζίνα')
    expect(same.attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([[2]])
    await w.setProps({ modelValue: [2] })
    expect(same.attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[1]).toEqual([[]])
    await w.find('[data-test="same-as"]').trigger('click')
    expect(w.emitted('update:modelValue')[2]).toEqual([[]])
    expect(w.find('.bo-field__hint').text()).toBe('h')
  })

  it('without sameAs shows no chip and "—" is never needed', () => {
    const w = mount(PrinterChips, { props: { modelValue: [1], printers, sameAs: false, categoryPrinterIds: [], hint: '' } })
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.findAll('.bo-chip')).toHaveLength(2)
  })

  it('names "—" when the category has no printers', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, sameAs: true, categoryPrinterIds: [], hint: '' } })
    expect(w.find('[data-test="same-as"]').text()).toBe('Ίδιοι με την κατηγορία · —')
  })
})
```

`OptionGroupsEditor.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OptionGroupsEditor from './OptionGroupsEditor.vue'
import { groupsFromApi } from './menus.js'

function mountWith(groups) {
  const w = mount(OptionGroupsEditor, { props: { modelValue: groups, title: 'Ομάδες επιλογών', 'onUpdate:modelValue': (v) => w.setProps({ modelValue: v }) } })
  return w
}

describe('OptionGroupsEditor', () => {
  it('shows the empty state and adds a group with one empty choice', async () => {
    const w = mountWith([])
    expect(w.find('.bo-empty').text()).toContain('μέγεθος, ψήσιμο')
    await w.find('[data-test="add-group"]').trigger('click')
    expect(w.findAll('[data-test="group"]')).toHaveLength(1)
    expect(w.findAll('[data-test="choice"]')).toHaveLength(1)
    expect(w.find('[data-test="max"]').text()).toBe('1')
    expect(w.find('[data-test="choice-remove"]').attributes('disabled')).toBeDefined()
  })

  it('edits title, kind, max and choices through v-model and removes', async () => {
    const w = mountWith(groupsFromApi([{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }, { name: 'Μεγάλο', price: 1.5 }] }]))
    expect(w.find('[data-test="group-title"]').element.value).toBe('Μέγεθος')
    expect(w.text()).toContain('πρέπει να επιλέξει')
    expect(w.findAll('[data-test="choice-price"]')[1].element.value).toBe('1,50')
    await w.findAll('.bo-segmented__btn')[1].trigger('click')
    expect(w.props('modelValue')[0].isRequired).toBe(false)
    expect(w.text()).toContain('έως')
    await w.find('[data-test="step-up"]').trigger('click')
    expect(w.props('modelValue')[0].maxChoices).toBe(2)
    await w.find('[data-test="group-title"]').setValue('Μέγεθος μερίδας')
    expect(w.props('modelValue')[0].title).toBe('Μέγεθος μερίδας')
    await w.find('[data-test="add-choice"]').trigger('click')
    expect(w.findAll('[data-test="choice"]')).toHaveLength(3)
    await w.findAll('[data-test="choice-name"]')[2].setValue('Τεράστιο')
    expect(w.props('modelValue')[0].choices[2].name).toBe('Τεράστιο')
    await w.findAll('[data-test="choice-remove"]')[0].trigger('click')
    expect(w.props('modelValue')[0].choices.map((c) => c.name)).toEqual(['Μεγάλο', 'Τεράστιο'])
    await w.find('[data-test="group-remove"]').trigger('click')
    expect(w.props('modelValue')).toEqual([])
  })

  it('caps the stepper at 1 and 10', async () => {
    const w = mountWith(groupsFromApi([{ title: 'Σως', isRequired: false, maxChoices: 10, choices: [{ name: 'A', price: 0 }] }]))
    expect(w.find('[data-test="step-up"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="step-down"]').attributes('disabled')).toBeUndefined()
    for (let i = 0; i < 12; i++) await w.find('[data-test="step-down"]').trigger('click')
    expect(w.props('modelValue')[0].maxChoices).toBe(1)
    expect(w.find('[data-test="step-down"]').attributes('disabled')).toBeDefined()
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus`
Expected: the three component files cannot be resolved.

- [ ] **Step 3: `TranslationsFields.vue`**

```vue
<script setup>
import { ref, computed } from 'vue'
import { BoField, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { langLabel, languageSummary } from './menus.js'

const props = defineProps({
  modelValue: { type: Object, required: true },
  languages: { type: Array, required: true },
  defaultLanguage: { type: String, required: true },
  withDescription: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  idPrefix: { type: String, default: 'tr' },
})
const emit = defineEmits(['update:modelValue'])

const open = ref(false)
const nameInput = ref(null)
const others = computed(() => props.languages.filter((l) => l.code !== props.defaultLanguage))
const summary = computed(() => languageSummary(props.modelValue, props.languages, props.defaultLanguage))
const defaultName = computed(() => (props.modelValue[props.defaultLanguage] || {}).name || '')
const defaultDescription = computed(() => (props.modelValue[props.defaultLanguage] || {}).description || '')

function valueOf(code, field) { return (props.modelValue[code] || {})[field] || '' }

function set(code, field, value) {
  emit('update:modelValue', { ...props.modelValue, [code]: { ...(props.modelValue[code] || {}), [field]: value } })
}

function focusName() { if (nameInput.value) nameInput.value.focus() }
defineExpose({ focusName })
</script>

<template>
  <div class="bo-stack">
    <BoField :label="t('menus.item.name', { lang: langLabel(defaultLanguage) })" :error="errors.name || ''" :for="`${idPrefix}-name-${defaultLanguage}`">
      <input :id="`${idPrefix}-name-${defaultLanguage}`" ref="nameInput" class="bo-input bo-input--strong" data-test="name-default" :value="valueOf(defaultLanguage, 'name')" maxlength="128" @input="set(defaultLanguage, 'name', $event.target.value)" />
    </BoField>
    <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(defaultLanguage) })" :error="errors.translations || ''" :for="`${idPrefix}-desc-${defaultLanguage}`">
      <textarea :id="`${idPrefix}-desc-${defaultLanguage}`" class="bo-textarea" rows="2" data-test="description-default" :value="valueOf(defaultLanguage, 'description')" maxlength="500" @input="set(defaultLanguage, 'description', $event.target.value)" />
    </BoField>

    <div v-if="others.length > 0" class="bo-collapsible" :class="{ 'is-open': open }">
      <button type="button" class="bo-collapsible__btn" data-test="others-toggle" :aria-expanded="open ? 'true' : 'false'" @click="open = !open">
        <span>{{ t('menus.translations.others') }}</span>
        <span class="bo-row" style="gap: 6px; flex-wrap: nowrap">
          <span class="bo-collapsible__summary" data-test="others-summary">{{ summary }}</span>
          <BoIcon name="chevron-right" :size="16" class="bo-collapsible__chevron" />
        </span>
      </button>
      <div v-if="open" class="bo-collapsible__body">
        <template v-for="l in others" :key="l.code">
          <BoField :label="t('menus.item.name', { lang: langLabel(l.code) })" :for="`${idPrefix}-name-${l.code}`">
            <input :id="`${idPrefix}-name-${l.code}`" class="bo-input" :data-test="`name-${l.code}`" :placeholder="defaultName" :value="valueOf(l.code, 'name')" maxlength="128" @input="set(l.code, 'name', $event.target.value)" />
          </BoField>
          <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(l.code) })" :for="`${idPrefix}-desc-${l.code}`">
            <textarea :id="`${idPrefix}-desc-${l.code}`" class="bo-textarea" rows="2" :data-test="`description-${l.code}`" :placeholder="defaultDescription" :value="valueOf(l.code, 'description')" maxlength="500" @input="set(l.code, 'description', $event.target.value)" />
          </BoField>
        </template>
        <span class="bo-field__hint">{{ t('menus.translations.hint', { lang: langLabel(defaultLanguage) }) }}</span>
      </div>
    </div>
  </div>
</template>
```

- [ ] **Step 4: `PrinterChips.vue`**

```vue
<script setup>
import { computed } from 'vue'
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { printerNames } from './menus.js'

const props = defineProps({
  modelValue: { type: Array, required: true },
  printers: { type: Array, required: true },
  sameAs: { type: Boolean, default: false },
  categoryPrinterIds: { type: Array, default: () => [] },
  hint: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])

const isSame = computed(() => props.sameAs && props.modelValue.length === 0)
const sameNames = computed(() => printerNames(props.categoryPrinterIds, props.printers) || t('menus.printers.none'))

function toggle(id) {
  emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
}
</script>

<template>
  <div class="bo-stack" style="gap: 8px">
    <div class="bo-row">
      <BoChip v-if="sameAs" filter :tone="isSame ? 'on' : 'default'" class="bo-chip--toggle" data-test="same-as" @click="emit('update:modelValue', [])">{{ t('menus.printers.sameAs', { names: sameNames }) }}</BoChip>
      <BoChip v-for="p in printers" :key="p.id" filter :tone="modelValue.includes(p.id) ? 'on' : 'default'" class="bo-chip--toggle" :data-test="`printer-${p.id}`" @click="toggle(p.id)">{{ p.name }}</BoChip>
    </div>
    <span v-if="hint" class="bo-field__hint">{{ hint }}</span>
  </div>
</template>
```

- [ ] **Step 5: `OptionGroupsEditor.vue`**

```vue
<script setup>
import { BoSegmented, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { newGroup, newChoice } from './menus.js'

const MAX = 10

const props = defineProps({ modelValue: { type: Array, required: true }, title: { type: String, required: true } })
const emit = defineEmits(['update:modelValue'])

const kindOptions = [{ id: 'required', label: t('menus.groups.required') }, { id: 'optional', label: t('menus.groups.optional') }]

function update(groups) { emit('update:modelValue', groups) }
function addGroup() { update([...props.modelValue, newGroup()]) }
function removeGroup(key) { update(props.modelValue.filter((g) => g.key !== key)) }
function patchGroup(key, patch) { update(props.modelValue.map((g) => (g.key === key ? { ...g, ...patch } : g))) }
function step(key, delta) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { maxChoices: Math.min(MAX, Math.max(1, (Number(group.maxChoices) || 1) + delta)) })
}
function addChoice(key) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { choices: [...group.choices, newChoice()] })
}
function removeChoice(key, choiceKey) {
  const group = props.modelValue.find((g) => g.key === key)
  if (group.choices.length <= 1) return
  patchGroup(key, { choices: group.choices.filter((c) => c.key !== choiceKey) })
}
function patchChoice(key, choiceKey, patch) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { choices: group.choices.map((c) => (c.key === choiceKey ? { ...c, ...patch } : c)) })
}
</script>

<template>
  <section class="bo-stack" style="gap: 10px" data-test="groups">
    <div class="bo-card__title"><span>{{ title }}</span></div>
    <BoEmpty v-if="modelValue.length === 0" dashed>{{ t('menus.groups.empty') }}</BoEmpty>
    <div v-for="g in modelValue" :key="g.key" class="bo-group-card" data-test="group">
      <div class="bo-group-card__row">
        <input class="bo-input" data-test="group-title" :placeholder="t('menus.groups.titlePlaceholder')" :value="g.title" maxlength="128" @input="patchGroup(g.key, { title: $event.target.value })" />
        <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="group-remove" :aria-label="t('menus.groups.remove')" @click="removeGroup(g.key)"><BoIcon name="trash" /></button>
      </div>
      <div class="bo-group-card__row">
        <BoSegmented :options="kindOptions" :model-value="g.isRequired ? 'required' : 'optional'" @update:model-value="patchGroup(g.key, { isRequired: $event === 'required' })" />
        <span class="bo-muted" style="font-size: 13px">{{ g.isRequired ? t('menus.groups.mustPick') : t('menus.groups.upTo') }}</span>
        <span class="bo-stepper">
          <button type="button" class="bo-stepper__btn" data-test="step-down" :disabled="g.maxChoices <= 1" :aria-label="t('menus.groups.fewer')" @click="step(g.key, -1)">−</button>
          <span class="bo-stepper__value" data-test="max">{{ g.maxChoices }}</span>
          <button type="button" class="bo-stepper__btn" data-test="step-up" :disabled="g.maxChoices >= MAX" :aria-label="t('menus.groups.more')" @click="step(g.key, 1)">+</button>
        </span>
      </div>
      <div v-for="c in g.choices" :key="c.key" class="bo-group-card__choice" data-test="choice">
        <input class="bo-input" data-test="choice-name" :placeholder="t('menus.groups.choicePlaceholder')" :value="c.name" maxlength="128" @input="patchChoice(g.key, c.key, { name: $event.target.value })" />
        <span class="bo-group-card__price">{{ t('menus.groups.pricePrefix') }}<input class="bo-input" data-test="choice-price" inputmode="decimal" placeholder="0,00" :value="c.price" @input="patchChoice(g.key, c.key, { price: $event.target.value })" /></span>
        <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="choice-remove" :disabled="g.choices.length <= 1" :aria-label="t('menus.groups.removeChoice')" @click="removeChoice(g.key, c.key)"><BoIcon name="close" :size="16" /></button>
      </div>
      <button type="button" class="bo-btn bo-btn--ghost bo-btn--sm" data-test="add-choice" @click="addChoice(g.key)"><BoIcon name="plus" :size="14" />{{ t('menus.groups.addChoice') }}</button>
    </div>
    <button type="button" class="bo-btn bo-btn--dashed" data-test="add-group" @click="addGroup"><BoIcon name="plus" :size="16" />{{ t('menus.groups.add') }}</button>
  </section>
</template>
```

- [ ] **Step 6: Run the tests**

Run: `cd frontend && npm test`
Expected: green.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/admin/sections/menus/TranslationsFields.vue frontend/src/admin/sections/menus/TranslationsFields.test.js frontend/src/admin/sections/menus/PrinterChips.vue frontend/src/admin/sections/menus/PrinterChips.test.js frontend/src/admin/sections/menus/OptionGroupsEditor.vue frontend/src/admin/sections/menus/OptionGroupsEditor.test.js
git commit -m "feat(menus): translations, printer chips and option-group editor widgets

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 7: `ItemDrawer`

**Files:**
- Create: `frontend/src/admin/sections/menus/ItemDrawer.vue`, `frontend/src/admin/sections/menus/ItemDrawer.test.js`

**Interfaces:**
- Consumes: `BoDrawer`, `BoField`, `BoSegmented`, `BoToggleRow`, `BoConfirmInline`, `BoIcon`; Task 6 widgets; `itemDraft`, `itemDraftProblem`, `itemInput`, `nameOf` from `./menus.js`.
- Produces: `ItemDrawer` props `open` (Boolean), `item` (Object|null → new), `sectionId` (Number|null, the category a new item starts in), `menuName` (String), `sections` (Array, sorted), `languages`, `defaultLanguage`, `printers`, `busy`, `onSave` (`async (input, id|null) => item`, throws ApiError), `onDelete` (`async (id)`, throws), `onArchive` (`async (id, isArchived)`); emits `close`, `copy` (id). The parent re-mounts it with `:key` per item id; it also re-initialises its draft whenever `open` turns true.

- [ ] **Step 1: Write the failing tests**

`ItemDrawer.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import ItemDrawer from './ItemDrawer.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const sections = [
  { id: 10, position: 1, printerIds: [1], translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } } },
  { id: 20, position: 2, printerIds: [], translations: { el: { name: 'Κυρίως' }, en: { name: '' } } },
]
const existing = {
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: false, isArchived: false, printerIds: [2],
  optionGroups: [{ id: 7, title: 'Μέγεθος', isRequired: true, maxChoices: 1, position: 1, choices: [{ id: 70, name: 'Μεγάλο', price: 1.5, position: 1 }] }],
  translations: { el: { name: 'Χωριάτικη', description: 'Με φέτα' }, en: { name: 'Greek salad', description: null } },
}

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined), onArchive: vi.fn().mockResolvedValue(undefined) }
  const w = mount(ItemDrawer, {
    props: { open: true, item: null, sectionId: 20, menuName: 'À la carte', sections, languages, defaultLanguage: 'el', printers, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers, ...over }
}

describe('ItemDrawer', () => {
  it('guides a new item through name, price and groups, then saves', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('.bo-drawer__title').text()).toBe('Νέο προϊόν')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Νέο προϊόν · À la carte · Κυρίως')
    expect(w.find('[data-test="section"]').element.value).toBe('20')
    const save = w.find('[data-test="save"]')
    expect(save.text()).toBe('Προσθήκη προϊόντος')
    expect(save.attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε όνομα.')
    await w.find('[data-test="name-default"]').setValue('Μπριζόλα')
    expect(w.find('.bo-drawer__title').text()).toBe('Μπριζόλα')
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε τιμή.')
    await w.find('.bo-drawer [data-test="price"]').setValue('14,90')
    expect(w.find('[data-test="hint"]').text()).toBe('Χωρίς υποχρεωτικές επιλογές: προστίθεται με ένα πάτημα.')
    expect(save.attributes('disabled')).toBeUndefined()
    await w.find('[data-test="add-group"]').trigger('click')
    expect(w.find('[data-test="hint"]').text()).toBe('Κάθε ομάδα επιλογών χρειάζεται όνομα και τουλάχιστον μία επιλογή.')
    expect(save.attributes('disabled')).toBeDefined()
    await w.find('[data-test="group-title"]').setValue('Ψήσιμο')
    await w.find('[data-test="choice-name"]').setValue('Medium')
    await w.findAll('.bo-segmented__btn')[4].trigger('click') // the group's "Υποχρεωτικές" (the four unit buttons come first)
    expect(w.find('[data-test="hint"]').text()).toBe('Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.')
    await w.findAll('.bo-segmented__btn')[1].trigger('click') // Κιλό
    expect(w.text()).toContain('Τιμή ανά κιλό (€)')
    await w.find('[data-test="printer-1"]').trigger('click')
    await save.trigger('click')
    await flushPromises()
    expect(onSave).toHaveBeenCalledTimes(1)
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBeNull()
    expect(body).toEqual({
      sectionId: 20,
      translations: { el: { name: 'Μπριζόλα', description: null }, en: { name: '', description: null } },
      price: 14.9,
      priceUnit: 'kg',
      isActive: true,
      inStock: true,
      printerIds: [1],
      optionGroups: [{ title: 'Ψήσιμο', isRequired: true, maxChoices: 1, choices: [{ name: 'Medium', price: 0 }] }],
    })
    expect(Object.keys(body)).not.toContain('barcode')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('edits an existing item, shows server field errors and keeps the drawer open', async () => {
    const { w, onSave } = mountDrawer({ item: existing, sectionId: 10 })
    expect(w.find('.bo-drawer__title').text()).toBe('Χωριάτικη')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Επεξεργασία προϊόντος · À la carte · Σαλάτες')
    expect(w.find('[data-test="price"]').element.value).toBe('8,50')
    expect(w.find('[data-test="in-stock"]').attributes('aria-checked')).toBe('false')
    expect(w.find('[data-test="same-as"]').attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="save"]').text()).toBe('Αποθήκευση')
    expect(w.find('[data-test="hint"]').text()).toBe('Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.')
    expect(w.find('a[href="/admin/menu-items/statistics?id=1"]').text()).toBe('Στατιστικά')
    expect(w.find('a[href="/admin/menu-items/recipe?id=1"]').text()).toBe('Συνταγή')
    await w.find('[data-test="section"]').setValue('20')
    onSave.mockRejectedValueOnce({ status: 422, fields: { name: 'Δώστε όνομα στην προεπιλεγμένη γλώσσα', price: 'Δώστε μια τιμή' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][1]).toBe(1)
    expect(onSave.mock.calls[0][0].sectionId).toBe(20)
    expect(w.findAll('.bo-field.is-error')).toHaveLength(2)
    expect(w.emitted('close')).toBeUndefined()
    onSave.mockRejectedValueOnce({ status: 500, fields: {}, message: 'Κάτι πήγε στραβά' })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Κάτι πήγε στραβά')
    expect(w.findAll('.bo-field.is-error')).toHaveLength(0)
  })

  it('copy, archive and the delete flow with a 409', async () => {
    const { w, onDelete, onArchive } = mountDrawer({ item: existing, sectionId: 10 })
    await w.find('[data-test="copy"]').trigger('click')
    expect(w.emitted('copy')[0]).toEqual([1])
    expect(w.find('[data-test="archive"]').text()).toBe('Αρχειοθέτηση')
    await w.find('[data-test="archive"]').trigger('click')
    await flushPromises()
    expect(onArchive).toHaveBeenCalledWith(1, true)
    expect(w.emitted('close')).toHaveLength(1)

    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Χωριάτικη»;')
    onDelete.mockRejectedValueOnce({ status: 409, message: 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το' })
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-error"]').text()).toContain('υπάρχει σε παραγγελίες')
    expect(w.find('.bo-confirm__actions .bo-btn--danger').exists()).toBe(false)
    await w.find('[data-test="delete-error"] button').trigger('click')
    expect(w.find('[data-test="delete-error"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledTimes(2)
    expect(w.emitted('close')).toHaveLength(2)
  })

  it('shows "Επαναφορά" for an archived item', () => {
    const { w } = mountDrawer({ item: { ...existing, isArchived: true }, sectionId: 10 })
    expect(w.find('[data-test="archive"]').text()).toBe('Επαναφορά')
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus/ItemDrawer.test.js`
Expected: cannot resolve `./ItemDrawer.vue`.

- [ ] **Step 3: `ItemDrawer.vue`**

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoSegmented, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { itemDraft, itemDraftProblem, itemInput, nameOf } from './menus.js'
import TranslationsFields from './TranslationsFields.vue'
import PrinterChips from './PrinterChips.vue'
import OptionGroupsEditor from './OptionGroupsEditor.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  item: { type: Object, default: null },
  sectionId: { type: Number, default: null },
  menuName: { type: String, required: true },
  sections: { type: Array, required: true },
  languages: { type: Array, required: true },
  defaultLanguage: { type: String, required: true },
  printers: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
  onArchive: { type: Function, required: true },
})
const emit = defineEmits(['close', 'copy'])

const UNITS = ['item', 'kg', 'carton', 'liters']
const unitOptions = UNITS.map((id) => ({ id, label: t(`menus.item.units.${id}`) }))

const draft = ref(makeDraft())
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const confirming = ref(false)
const deleteError = ref('')

function makeDraft() {
  const sectionId = props.item ? props.item.sectionId : (props.sectionId ?? (props.sections[0] ? props.sections[0].id : null))
  return itemDraft(props.item, { sectionId, languages: props.languages })
}

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = makeDraft()
  fieldErrors.value = {}
  errorText.value = ''
  confirming.value = false
  deleteError.value = ''
})

const isNew = computed(() => draft.value.id === null)
const section = computed(() => props.sections.find((s) => s.id === draft.value.sectionId) || null)
const catName = computed(() => (section.value ? nameOf(section.value, props.defaultLanguage) : ''))
const savedName = computed(() => (props.item ? nameOf(props.item, props.defaultLanguage) : ''))
const draftName = computed(() => ((draft.value.translations[props.defaultLanguage] || {}).name || '').trim())
const title = computed(() => draftName.value || savedName.value || t('menus.item.newTitle'))
const kicker = computed(() => t(isNew.value ? 'menus.item.newKicker' : 'menus.item.editKicker', { menu: props.menuName, cat: catName.value }))
const problem = computed(() => itemDraftProblem(draft.value, props.defaultLanguage))
const hint = computed(() => {
  if (problem.value === 'name') return t('menus.item.hintName')
  if (problem.value === 'price') return t('menus.item.hintPrice')
  if (problem.value === 'group') return t('menus.item.hintGroup')
  return t(draft.value.optionGroups.some((g) => g.isRequired) ? 'menus.item.hintRequired' : 'menus.item.hintOneTap')
})
const canSave = computed(() => problem.value === null && !props.busy && !saving.value)
const priceLabel = computed(() => t(draft.value.priceUnit === 'kg' ? 'menus.item.pricePerKg' : 'menus.item.price'))
const translationErrors = computed(() => ({ name: fieldErrors.value.name || '', translations: fieldErrors.value.translations || '' }))

function onPrinters(ids) {
  draft.value.printerIds = ids
  draft.value.sameAsCategory = ids.length === 0
}

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(itemInput(draft.value), draft.value.id)
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    saving.value = false
  }
}

async function archive() {
  await props.onArchive(props.item.id, !props.item.isArchived)
  emit('close')
}

async function remove() {
  try {
    await props.onDelete(props.item.id)
    emit('close')
  } catch (e) {
    deleteError.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="kicker" :width="520" @close="emit('close')">
    <div class="bo-stack">
      <TranslationsFields v-model="draft.translations" :languages="languages" :default-language="defaultLanguage" with-description :errors="translationErrors" id-prefix="item" />

      <BoField :label="t('menus.item.category')" :error="fieldErrors.sectionId || ''" for="item-section">
        <select id="item-section" v-model.number="draft.sectionId" class="bo-input" data-test="section">
          <option v-for="s in sections" :key="s.id" :value="s.id">{{ nameOf(s, defaultLanguage) }}</option>
        </select>
      </BoField>

      <BoField :label="priceLabel" :error="fieldErrors.price || fieldErrors.priceUnit || ''" :hint="draft.priceUnit === 'kg' ? t('menus.item.perKgHint') : ''" for="item-price">
        <div class="bo-row">
          <input id="item-price" v-model="draft.price" class="bo-input" style="width: 120px" inputmode="decimal" placeholder="0,00" data-test="price" />
          <BoSegmented v-model="draft.priceUnit" :options="unitOptions" />
        </div>
      </BoField>

      <BoToggleRow v-model="draft.isActive" :title="t('menus.item.active')" :description="t('menus.item.activeHint')" data-test="active" />
      <BoToggleRow v-model="draft.inStock" :title="t('menus.item.inStock')" :description="t('menus.item.inStockHint')" data-test="in-stock" />

      <PrinterChips :model-value="draft.printerIds" :printers="printers" same-as :category-printer-ids="section ? section.printerIds : []" :hint="fieldErrors.printerIds || t('menus.printers.itemHint')" @update:model-value="onPrinters" />

      <OptionGroupsEditor v-model="draft.optionGroups" :title="t('menus.groups.title')" />
      <span v-if="fieldErrors.optionGroups" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="groups-error">{{ fieldErrors.optionGroups }}</span>

      <template v-if="!isNew">
        <div class="bo-row">
          <button type="button" class="bo-btn bo-btn--outline" data-test="copy" :disabled="busy" @click="emit('copy', draft.id)"><BoIcon name="copy" :size="16" />{{ t('menus.item.copy') }}</button>
          <button type="button" class="bo-btn bo-btn--outline" data-test="archive" :disabled="busy" @click="archive">{{ item.isArchived ? t('menus.item.restore') : t('menus.item.archive') }}</button>
          <button v-if="!confirming && !deleteError" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('menus.item.delete') }}</button>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('menus.item.confirmDelete.title', { name: savedName })" :hint="t('menus.item.confirmDelete.hint')" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
        <div v-if="deleteError" class="bo-confirm" role="alert" data-test="delete-error">
          <span class="bo-confirm__title">{{ deleteError }}</span>
          <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="deleteError = ''">{{ t('common.ok') }}</button></div>
        </div>
        <div class="bo-links">
          <a :href="`/admin/menu-items/statistics?id=${draft.id}`">{{ t('menus.item.statistics') }}</a>
          <a :href="`/admin/menu-items/recipe?id=${draft.id}`">{{ t('menus.item.recipe') }}</a>
        </div>
      </template>

      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="hint">{{ hint }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ isNew ? t('menus.item.create') : t('menus.item.save') }}</button>
    </template>
  </BoDrawer>
</template>
```

- [ ] **Step 4: Run the tests**

Run: `cd frontend && npm test`
Expected: green.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/admin/sections/menus/ItemDrawer.vue frontend/src/admin/sections/menus/ItemDrawer.test.js
git commit -m "feat(menus): item drawer — translations, price/unit, flags, printers, groups, archive and delete

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 8: `CategoryDrawer`, `CopyDialog`, `MenuDialog`

**Files:**
- Create under `frontend/src/admin/sections/menus/`: `CategoryDrawer.vue`, `CategoryDrawer.test.js`, `CopyDialog.vue`, `CopyDialog.test.js`, `MenuDialog.vue`, `MenuDialog.test.js`

**Interfaces:**
- Consumes: `BoDrawer`, `BoModal`, `BoField`, `BoToggleRow`, `BoRadioCard`, `BoConfirmInline`, `BoIcon`; Task 6 widgets; `sectionDraft`, `sectionInput`, `itemsMissingGroups`, `nameOf`, `tabNote`, `typeLabel` from `./menus.js`.
- Produces:
  - `CategoryDrawer` props `open`, `section` (Object), `menu` (detail: `name`, `items`), `languages`, `defaultLanguage`, `printers`, `busy`, `onSave(id, input)` (throws), `onDelete(id)` (throws), `onApply(id)` (throws); emits `close`.
  - `CopyDialog` props `open`, `what` (String already composed by the parent), `menus` (summaries), `currentMenuId`, `busy`, `onCopy(targetMenuIds, overwrite)` (throws); emits `close`.
  - `MenuDialog` props `open`, `mode` (`'create' | 'edit'`), `menu` (summary|null), `menus` (summaries), `busy`, `onSubmit(input)` (throws); emits `close`. Create input `{name, note, menuType, copyFromMenuId?}`; edit input `{name, note, menuType, isActive}`.

- [ ] **Step 1: Write the failing tests**

`CategoryDrawer.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import CategoryDrawer from './CategoryDrawer.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const group = (title) => ({ id: 1, title, isRequired: false, maxChoices: 1, position: 1, choices: [{ id: 1, name: 'A', price: 0, position: 1 }] })
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } }, printerIds: [1], optionGroups: [], itemCount: 2, ...over })
const item = (over) => ({ id: 1, sectionId: 10, isArchived: false, optionGroups: [], translations: { el: { name: 'X' } }, ...over })

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined), onApply: vi.fn().mockResolvedValue(2) }
  const w = mount(CategoryDrawer, {
    props: { open: true, section: section(), menu: { id: 1, name: 'À la carte', items: [item(), item({ id: 2 })] }, languages, defaultLanguage: 'el', printers, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers }
}

describe('CategoryDrawer', () => {
  it('renders the kicker, fields and the apply box for items without saved groups', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('.bo-drawer__kicker').text()).toBe('Κατηγορία · À la carte')
    expect(w.find('.bo-drawer__title').text()).toBe('Σαλάτες')
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.find('[data-test="printer-1"]').attributes('aria-pressed')).toBe('true')
    expect(w.text()).toContain('Προεπιλεγμένες επιλογές')
    expect(w.find('[data-test="apply-text"]').text()).toBe('2 προϊόντα · προσθέστε ομάδα για να εφαρμοστεί')
    expect(w.find('[data-test="apply"]').exists()).toBe(false)
    expect(w.find('[data-test="footer-count"]').text()).toBe('2 προϊόντα στην κατηγορία')
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="delete-blocked"]').text()).toBe('Μετακινήστε ή διαγράψτε πρώτα τα 2 προϊόντα')
    expect(w.find('a[href="/admin/menu-sections/statistics?id=10"]').exists()).toBe(true)
    await w.find('[data-test="name-default"]').setValue('Σαλάτες & ορεκτικά')
    await w.find('[data-test="printer-2"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave).toHaveBeenCalledWith(10, { translations: { el: { name: 'Σαλάτες & ορεκτικά' }, en: { name: 'Salads' } }, printerIds: [1, 2], optionGroups: [] })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('apply box: missing on some items enables the button, all present disables it, no items says so', async () => {
    const { w, onApply } = mountDrawer({ section: section({ optionGroups: [group('Σως')] }), menu: { id: 1, name: 'M', items: [item({ optionGroups: [{ title: 'σως' }] }), item({ id: 2 }), item({ id: 3, isArchived: true })] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('1 από 2 προϊόντα δεν έχουν κάποιες από αυτές τις ομάδες')
    expect(w.find('[data-test="apply"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="apply"]').trigger('click')
    await flushPromises()
    expect(onApply).toHaveBeenCalledWith(10)
    await w.setProps({ menu: { id: 1, name: 'M', items: [item({ optionGroups: [{ title: 'Σως' }] }), item({ id: 2, optionGroups: [{ title: 'Σως' }] })] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('Όλα τα 2 προϊόντα τις έχουν ήδη')
    expect(w.find('[data-test="apply"]').attributes('disabled')).toBeDefined()
    await w.setProps({ menu: { id: 1, name: 'M', items: [] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('Δεν υπάρχουν προϊόντα')
  })

  it('save is disabled without a default name and shows server errors', async () => {
    const { w, onSave } = mountDrawer()
    await w.find('[data-test="name-default"]').setValue('  ')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="name-default"]').setValue('Σ')
    onSave.mockRejectedValueOnce({ status: 422, fields: { printerIds: 'Άγνωστος εκτυπωτής' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Άγνωστος εκτυπωτής')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('deletes an empty category after confirming and shows a 409 message', async () => {
    const { w, onDelete } = mountDrawer({ menu: { id: 1, name: 'M', items: [] } })
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeUndefined()
    expect(w.find('[data-test="delete-blocked"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή κατηγορίας «Σαλάτες»;')
    onDelete.mockRejectedValueOnce({ status: 409, message: 'Η κατηγορία έχει προϊόντα' })
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Η κατηγορία έχει προϊόντα')
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledTimes(2)
    expect(w.emitted('close')).toHaveLength(1)
  })
})
```

`CopyDialog.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import CopyDialog from './CopyDialog.vue'

const menus = [
  { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, itemCount: 40 },
  { id: 7, name: 'Stuff', note: 'Κουζίνα', menuType: 'stuff', isActive: true, itemCount: 5 },
  { id: 11, name: 'Take Out', note: null, menuType: 'take_out', isActive: false, itemCount: 15 },
]

describe('CopyDialog', () => {
  it('lists the other menus, composes the submit label and copies', async () => {
    const onCopy = vi.fn().mockResolvedValue({ copied: 2, skipped: 0 })
    const w = mount(CopyDialog, { props: { open: true, what: 'Σαλάτες (12 προϊόντα)', menus, currentMenuId: 1, busy: false, onCopy }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή Σαλάτες (12 προϊόντα)')
    expect(w.findAll('.bo-target')).toHaveLength(2)
    expect(w.findAll('.bo-target')[0].text()).toContain('Κουζίνα · 5 προϊόντα')
    expect(w.findAll('.bo-target')[1].text()).toContain('Take-out · 15 προϊόντα')
    const submit = w.find('[data-test="submit"]')
    expect(submit.text()).toBe('Επιλέξτε μενού')
    expect(submit.attributes('disabled')).toBeDefined()
    await w.find('[data-test="target-7"]').setValue(true)
    await w.find('[data-test="target-11"]').setValue(true)
    expect(submit.text()).toBe('Αντιγραφή σε Stuff, Take Out')
    await w.find('[data-test="overwrite"]').trigger('click')
    await submit.trigger('click')
    await flushPromises()
    expect(onCopy).toHaveBeenCalledWith([7, 11], true)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('shows the server error and stays open', async () => {
    const onCopy = vi.fn().mockRejectedValue({ status: 422, fields: { targetMenuIds: 'Άγνωστο μενού προορισμού' }, message: 'Μη έγκυρα στοιχεία' })
    const w = mount(CopyDialog, { props: { open: true, what: '3 προϊόντα', menus, currentMenuId: 1, busy: false, onCopy }, attachTo: document.body })
    await w.find('[data-test="target-7"]').setValue(true)
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Άγνωστο μενού προορισμού')
    expect(w.emitted('close')).toBeUndefined()
  })
})
```

`MenuDialog.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MenuDialog from './MenuDialog.vue'

const menus = [
  { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 12, itemCount: 335, archivedCount: 170 },
  { id: 7, name: 'Stuff', note: null, menuType: 'stuff', isActive: true, sectionCount: 3, itemCount: 38, archivedCount: 0 },
]

describe('MenuDialog', () => {
  it('creates a menu, optionally as a copy of another', async () => {
    const onSubmit = vi.fn().mockResolvedValue({})
    const w = mount(MenuDialog, { props: { open: true, mode: 'create', menu: null, menus, busy: false, onSubmit }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Νέο μενού')
    expect(w.find('[data-test="menu-submit"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="menu-active"]').exists()).toBe(false)
    const cards = w.findAll('.bo-radio-card')
    expect(cards.map((c) => c.find('.bo-radio-card__title').text())).toEqual(['À la carte', 'Take-out', 'Delivery', 'Προσωπικό', 'Κενό μενού', 'Αντίγραφο του À la carte', 'Αντίγραφο του Stuff'])
    expect(cards[5].find('.bo-radio-card__desc').text()).toBe('12 κατηγορίες, 335 προϊόντα')
    await w.find('[data-test="menu-name"]').setValue(' Brunch ')
    await w.find('[data-test="menu-note"]').setValue('Κυριακές 11–15')
    await cards[1].trigger('click')
    await cards[6].trigger('click')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(onSubmit).toHaveBeenCalledWith({ name: 'Brunch', note: 'Κυριακές 11–15', menuType: 'take_out', copyFromMenuId: 7 })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('edits a menu with the active toggle and shows a duplicate-name error', async () => {
    const onSubmit = vi.fn().mockRejectedValueOnce({ status: 409, fields: { name: 'Υπάρχει ήδη μενού με αυτό το όνομα' } }).mockResolvedValueOnce({})
    const w = mount(MenuDialog, { props: { open: true, mode: 'edit', menu: menus[1], menus, busy: false, onSubmit }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Ρυθμίσεις μενού')
    expect(w.find('[data-test="menu-name"]').element.value).toBe('Stuff')
    expect(w.findAll('.bo-radio-card')).toHaveLength(4)
    expect(w.findAll('.bo-radio-card')[3].classes()).toContain('is-on')
    await w.find('[data-test="menu-name"]').setValue('À la carte')
    await w.find('[data-test="menu-active"]').trigger('click')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(onSubmit).toHaveBeenCalledWith({ name: 'À la carte', note: null, menuType: 'stuff', isActive: false })
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη μενού με αυτό το όνομα')
    expect(w.emitted('close')).toBeUndefined()
    await w.find('[data-test="menu-name"]').setValue('Stuff 2')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(w.emitted('close')).toHaveLength(1)
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus`
Expected: the three components cannot be resolved.

- [ ] **Step 3: `CategoryDrawer.vue`**

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { sectionDraft, sectionInput, itemsMissingGroups, nameOf } from './menus.js'
import TranslationsFields from './TranslationsFields.vue'
import PrinterChips from './PrinterChips.vue'
import OptionGroupsEditor from './OptionGroupsEditor.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  section: { type: Object, required: true },
  menu: { type: Object, required: true },
  languages: { type: Array, required: true },
  defaultLanguage: { type: String, required: true },
  printers: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
  onApply: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const draft = ref(sectionDraft(props.section, props.languages))
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const applying = ref(false)
const confirming = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = sectionDraft(props.section, props.languages)
  fieldErrors.value = {}
  errorText.value = ''
  confirming.value = false
})

const savedName = computed(() => nameOf(props.section, props.defaultLanguage))
const draftName = computed(() => ((draft.value.translations[props.defaultLanguage] || {}).name || '').trim())
const title = computed(() => draftName.value || savedName.value)
const allItems = computed(() => props.menu.items.filter((i) => i.sectionId === props.section.id))
const liveItems = computed(() => allItems.value.filter((i) => !i.isArchived))
const n = computed(() => liveItems.value.length)
const savedTitles = computed(() => (props.section.optionGroups || []).map((g) => g.title))
const missing = computed(() => itemsMissingGroups(savedTitles.value, liveItems.value))
const applyText = computed(() => {
  if (n.value === 0) return t('menus.cat.applyNone')
  if (savedTitles.value.length === 0) return t('menus.cat.applyNoGroups', { n: n.value })
  if (missing.value > 0) return t('menus.cat.applyNeeded', { k: missing.value, n: n.value })
  return t('menus.cat.applyDone', { n: n.value })
})
const showApply = computed(() => n.value > 0 && savedTitles.value.length > 0)
const applyEnabled = computed(() => missing.value > 0 && !props.busy && !applying.value)
const canDelete = computed(() => allItems.value.length === 0 && !props.busy)
const canSave = computed(() => draftName.value !== '' && !props.busy && !saving.value)
const printerHint = computed(() => fieldErrors.value.printerIds || t(draft.value.printerIds.length > 0 ? 'menus.printers.catHint' : 'menus.printers.catNone'))
const translationErrors = computed(() => ({ name: fieldErrors.value.name || '', translations: fieldErrors.value.translations || '' }))

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(props.section.id, sectionInput(draft.value))
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    saving.value = false
  }
}

async function apply() {
  errorText.value = ''
  applying.value = true
  try {
    await props.onApply(props.section.id)
  } catch (e) {
    errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    applying.value = false
  }
}

async function remove() {
  try {
    await props.onDelete(props.section.id)
    emit('close')
  } catch (e) {
    errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="t('menus.cat.kicker', { menu: menu.name })" :width="520" @close="emit('close')">
    <div class="bo-stack">
      <TranslationsFields v-model="draft.translations" :languages="languages" :default-language="defaultLanguage" :errors="translationErrors" id-prefix="cat" />
      <PrinterChips v-model="draft.printerIds" :printers="printers" :hint="printerHint" />
      <OptionGroupsEditor v-model="draft.optionGroups" :title="t('menus.groups.defaultsTitle')" />
      <span v-if="fieldErrors.optionGroups" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="groups-error">{{ fieldErrors.optionGroups }}</span>

      <div class="bo-apply-box" data-test="apply-box">
        <span data-test="apply-text">{{ applyText }}</span>
        <button v-if="showApply" type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="apply" :disabled="!applyEnabled" @click="apply">{{ t('menus.cat.apply') }}</button>
      </div>

      <div class="bo-stack" style="gap: 6px">
        <div class="bo-row">
          <button v-if="!confirming" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="!canDelete" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('menus.cat.delete') }}</button>
          <span v-if="allItems.length > 0" class="bo-field__hint" data-test="delete-blocked">{{ t('menus.cat.deleteBlocked', { n: allItems.length }) }}</span>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('menus.cat.confirmDelete.title', { name: savedName })" :hint="t('menus.cat.confirmDelete.hint')" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
      </div>

      <div class="bo-links"><a :href="`/admin/menu-sections/statistics?id=${section.id}`">{{ t('menus.cat.statistics') }}</a></div>
      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="footer-count">{{ plural('menus.cat.items', n) }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ t('menus.cat.save') }}</button>
    </template>
  </BoDrawer>
</template>
```

- [ ] **Step 4: `CopyDialog.vue`**

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { BoModal, BoToggleRow } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { tabNote } from './menus.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  what: { type: String, required: true },
  menus: { type: Array, required: true },
  currentMenuId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
  onCopy: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const targets = ref([])
const overwrite = ref(false)
const errorText = ref('')
const working = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  targets.value = []
  overwrite.value = false
  errorText.value = ''
})

const others = computed(() => props.menus.filter((m) => m.id !== props.currentMenuId))
const names = computed(() => others.value.filter((m) => targets.value.includes(m.id)).map((m) => m.name).join(', '))
const canSubmit = computed(() => targets.value.length > 0 && !props.busy && !working.value)

function toggle(id, on) {
  targets.value = on ? [...targets.value, id] : targets.value.filter((x) => x !== id)
}

async function submit() {
  errorText.value = ''
  working.value = true
  try {
    await props.onCopy([...targets.value], overwrite.value)
    emit('close')
  } catch (e) {
    errorText.value = (e && e.fields && e.fields.targetMenuIds) || (e && e.message) || t('common.error.generic')
  } finally {
    working.value = false
  }
}
</script>

<template>
  <BoModal :open="open" :title="t('menus.copy.title', { what })" @close="emit('close')">
    <div class="bo-stack">
      <p class="bo-muted" style="margin: 0; font-size: 13px">{{ t('menus.copy.sub') }}</p>
      <div class="bo-stack" style="gap: 6px">
        <span class="bo-field__label">{{ t('menus.copy.targets') }}</span>
        <label v-for="m in others" :key="m.id" class="bo-target" :class="{ 'is-on': targets.includes(m.id) }">
          <input type="checkbox" class="bo-check" :data-test="`target-${m.id}`" :checked="targets.includes(m.id)" @change="toggle(m.id, $event.target.checked)" />
          <span class="bo-stack" style="gap: 2px">
            <span>{{ m.name }}</span>
            <span class="bo-target__meta">{{ tabNote(m) }} · {{ plural('menus.itemsCount', m.itemCount) }}</span>
          </span>
        </label>
      </div>
      <BoToggleRow v-model="overwrite" :title="t('menus.copy.overwrite')" :description="t('menus.copy.overwriteHint')" data-test="overwrite" />
      <p class="bo-muted" style="margin: 0; font-size: 12px">{{ t('menus.copy.note') }}</p>
      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="submit" :disabled="!canSubmit" @click="submit">{{ targets.length > 0 ? t('menus.copy.submit', { names }) : t('menus.copy.pick') }}</button>
    </template>
  </BoModal>
</template>
```

- [ ] **Step 5: `MenuDialog.vue`**

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { BoModal, BoField, BoRadioCard, BoToggleRow } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { typeLabel } from './menus.js'

const TYPES = ['a_la_carte', 'take_out', 'delivery', 'stuff']

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, required: true },
  menu: { type: Object, default: null },
  menus: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSubmit: { type: Function, required: true },
})
const emit = defineEmits(['close'])

function makeDraft() {
  const m = props.mode === 'edit' && props.menu ? props.menu : null
  return { name: m ? m.name : '', note: m && m.note ? m.note : '', menuType: m ? m.menuType : 'a_la_carte', isActive: m ? !!m.isActive : true, startWith: 'empty' }
}

const draft = ref(makeDraft())
const fieldErrors = ref({})
const errorText = ref('')
const working = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = makeDraft()
  fieldErrors.value = {}
  errorText.value = ''
})

const isEdit = computed(() => props.mode === 'edit')
const typeOptions = TYPES.map((id) => ({ id, title: typeLabel(id), description: t(`menus.menu.typeDesc.${id}`) }))
const startOptions = computed(() => [
  { id: 'empty', title: t('menus.menu.empty'), description: t('menus.menu.emptyDesc') },
  ...props.menus.map((m) => ({ id: m.id, title: t('menus.menu.copyOf', { menu: m.name }), description: t('menus.menu.copyOfDesc', { sections: m.sectionCount, items: m.itemCount }) })),
])
const canSubmit = computed(() => draft.value.name.trim() !== '' && !props.busy && !working.value)

function input() {
  const base = { name: draft.value.name.trim(), note: draft.value.note.trim() === '' ? null : draft.value.note.trim(), menuType: draft.value.menuType }
  if (isEdit.value) return { ...base, isActive: draft.value.isActive }
  return draft.value.startWith === 'empty' ? base : { ...base, copyFromMenuId: draft.value.startWith }
}

async function submit() {
  fieldErrors.value = {}
  errorText.value = ''
  working.value = true
  try {
    await props.onSubmit(input())
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    working.value = false
  }
}
</script>

<template>
  <BoModal :open="open" :title="t(isEdit ? 'menus.menu.editTitle' : 'menus.menu.newTitle')" @close="emit('close')">
    <div class="bo-stack">
      <BoField :label="t('menus.menu.name')" :error="fieldErrors.name || ''" for="menu-name">
        <input id="menu-name" v-model="draft.name" class="bo-input bo-input--strong" maxlength="64" data-test="menu-name" />
      </BoField>
      <BoField :label="t('menus.menu.note')" :error="fieldErrors.note || ''" for="menu-note">
        <input id="menu-note" v-model="draft.note" class="bo-input" maxlength="255" :placeholder="t('menus.menu.notePlaceholder')" data-test="menu-note" />
      </BoField>
      <BoField :label="t('menus.menu.type')" :error="fieldErrors.menuType || ''">
        <BoRadioCard v-model="draft.menuType" :options="typeOptions" name="menu-type" />
      </BoField>
      <BoField v-if="!isEdit" :label="t('menus.menu.startWith')" :error="fieldErrors.copyFromMenuId || ''">
        <BoRadioCard v-model="draft.startWith" :options="startOptions" name="start-with" />
      </BoField>
      <BoToggleRow v-if="isEdit" v-model="draft.isActive" :title="t('menus.menu.active')" :description="t('menus.menu.activeHint')" data-test="menu-active" />
      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="menu-submit" :disabled="!canSubmit" @click="submit">{{ t(isEdit ? 'menus.menu.save' : 'menus.menu.create') }}</button>
    </template>
  </BoModal>
</template>
```

- [ ] **Step 6: Run the tests**

Run: `cd frontend && npm test`
Expected: green.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/admin/sections/menus/CategoryDrawer.vue frontend/src/admin/sections/menus/CategoryDrawer.test.js frontend/src/admin/sections/menus/CopyDialog.vue frontend/src/admin/sections/menus/CopyDialog.test.js frontend/src/admin/sections/menus/MenuDialog.vue frontend/src/admin/sections/menus/MenuDialog.test.js
git commit -m "feat(menus): category drawer, copy dialog and menu dialog

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 9: List components: `MenuTabs`, `CategoryPane`, `ItemsTable`, `BulkBar`

**Files:**
- Create under `frontend/src/admin/sections/menus/`: `MenuTabs.vue`, `MenuTabs.test.js`, `CategoryPane.vue`, `CategoryPane.test.js`, `ItemsTable.vue`, `ItemsTable.test.js`, `BulkBar.vue`, `BulkBar.test.js`

**Interfaces:**
- Consumes: `BoTabs` (note slot, Task 4), `BoChip`, `BoReorder`, `BoEmpty`, `BoIcon`; `tabNote`, `nameOf`, `itemSubline`, `optionChips`, `formatPrice` from `./menus.js`.
- Produces:
  - `MenuTabs` props `menus`, `modelValue` (Number|null), `busy`; emits `update:modelValue(id)`, `settings`, `create`.
  - `CategoryPane` props `sections` (sorted), `counts` ({sectionId: liveCount}), `total`, `selectedId` (Number|null), `busy`, `defaultLanguage`; emits `select(id|null)`, `move(id, dir)`, `settings(id)`, `add(name)`.
  - `ItemsTable` props `items` (visible rows), `selectedIds`, `allSelected`, `canReorder`, `busy`, `ctx` (`{languages, defaultLanguage, printers, sectionNames, searching}`), `emptyText`; emits `toggle-select(id)`, `toggle-all`, `move(id, dir)`, `active(id, bool)`, `stock(id, bool)`, `open(id)`.
  - `BulkBar` props `count`, `busy`; emits `copy`, `stock(bool)`, `clear`.

- [ ] **Step 1: Write the failing tests**

`MenuTabs.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import MenuTabs from './MenuTabs.vue'

const menus = [
  { id: 1, name: 'À la carte', note: 'Σάλα', menuType: 'a_la_carte', isActive: true, itemCount: 335 },
  { id: 11, name: 'Take Out', note: null, menuType: 'take_out', isActive: false, itemCount: 15 },
]

describe('MenuTabs', () => {
  it('renders one tab per menu with note-or-type and count, fades inactive menus and emits', async () => {
    const w = mount(MenuTabs, { props: { menus, modelValue: 1, busy: false } })
    const tabs = w.findAll('.bo-tab')
    expect(tabs).toHaveLength(2)
    expect(tabs[0].find('.bo-tab__label').text()).toBe('À la carte')
    expect(tabs[0].find('.bo-tab__note').text()).toBe('Σάλα · 335 προϊόντα')
    expect(tabs[0].classes()).toContain('is-active')
    expect(tabs[1].classes()).toContain('bo-tab--inactive')
    expect(tabs[1].find('.bo-tab__note').text()).toBe('ανενεργό · Take-out · 15 προϊόντα')
    await tabs[1].trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([11])
    await w.find('[data-test="menu-settings"]').trigger('click')
    expect(w.emitted('settings')).toHaveLength(1)
    await w.find('[data-test="menu-create"]').trigger('click')
    expect(w.emitted('create')).toHaveLength(1)
  })

  it('hides the settings button without a selected menu', () => {
    const w = mount(MenuTabs, { props: { menus: [], modelValue: null, busy: false } })
    expect(w.find('[data-test="menu-settings"]').exists()).toBe(false)
    expect(w.find('[data-test="menu-create"]').exists()).toBe(true)
  })
})
```

`CategoryPane.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CategoryPane from './CategoryPane.vue'

const sections = [
  { id: 10, position: 1, translations: { el: { name: 'Σαλάτες' } } },
  { id: 20, position: 2, translations: { el: { name: 'Κυρίως' } } },
  { id: 30, position: 3, translations: { el: { name: 'Γλυκά' } } },
]

describe('CategoryPane', () => {
  it('lists categories with counts, marks the selection and shows tools only on the selected row', async () => {
    const w = mount(CategoryPane, { props: { sections, counts: { 10: 4, 20: 1 }, total: 5, selectedId: 20, busy: false, defaultLanguage: 'el' } })
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 3')
    expect(w.find('[data-test="cat-all"]').text()).toContain('Όλα τα προϊόντα')
    expect(w.find('[data-test="cat-all"]').text()).toContain('5')
    expect(w.find('[data-test="cat-all"]').classes()).not.toContain('is-selected')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="cat-30"]').classes()).toContain('is-empty')
    expect(w.find('[data-test="cat-10"]').find('.bo-reorder').exists()).toBe(false)
    expect(w.find('[data-test="cat-20"]').find('.bo-reorder').exists()).toBe(true)
    await w.find('[data-test="cat-20"] .bo-reorder__btn:first-child').trigger('click')
    expect(w.emitted('move')[0]).toEqual([20, -1])
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.emitted('settings')[0]).toEqual([20])
    expect(w.emitted('select')).toBeUndefined()
    await w.find('[data-test="cat-10"]').trigger('click')
    expect(w.emitted('select')[0]).toEqual([10])
    await w.find('[data-test="cat-all"]').trigger('click')
    expect(w.emitted('select')[1]).toEqual([null])
  })

  it('adds a category from the field and clears it', async () => {
    const w = mount(CategoryPane, { props: { sections, counts: {}, total: 0, selectedId: null, busy: false, defaultLanguage: 'el' } })
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="new-cat"]').setValue('  Ποτά ')
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeUndefined()
    await w.find('form').trigger('submit')
    expect(w.emitted('add')[0]).toEqual(['Ποτά'])
    expect(w.find('[data-test="new-cat"]').element.value).toBe('')
    expect(w.findAll('.bo-cats--chips .bo-chip')).toHaveLength(4)
  })
})
```

`ItemsTable.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ItemsTable from './ItemsTable.vue'

const ctx = {
  languages: [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }],
  defaultLanguage: 'el', printers: [{ id: 1, name: 'Κουζίνα' }], sectionNames: { 10: 'Σαλάτες' }, searching: false,
}
const item = (over) => ({
  id: 1, sectionId: 10, position: 3, price: 12.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false, printerIds: [],
  optionGroups: [{ isRequired: true }], translations: { el: { name: 'Χωριάτικη', description: 'Με φέτα' }, en: { name: 'Greek salad', description: null } }, ...over,
})

function mountTable(over = {}) {
  return mount(ItemsTable, { props: { items: [item(), item({ id: 2, position: 4, priceUnit: 'kg', isActive: false, inStock: false, isArchived: true, optionGroups: [] })], selectedIds: [2], allSelected: false, canReorder: true, busy: false, ctx, emptyText: 'κενό', ...over } })
}

describe('ItemsTable', () => {
  it('renders the columns, rows, prices, chips, states and emits', async () => {
    const w = mountTable()
    expect(w.find('.bo-table__head').text()).toContain('Σειρά')
    const rows = w.findAll('.bo-table__row')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('[data-test="pos"]').text()).toBe('3')
    expect(rows[0].find('[data-test="name"]').text()).toBe('Χωριάτικη')
    expect(rows[0].find('[data-test="sub"]').text()).toBe('Με φέτα')
    expect(rows[0].find('[data-test="price"]').text()).toBe('€12,50')
    expect(rows[0].find('.bo-chip--amber').text()).toBe('Υποχρεωτικές ×1')
    expect(rows[1].find('[data-test="price"]').text()).toBe('€12,50 / κιλό')
    expect(rows[1].find('.bo-chip').text()).toBe('Καμία')
    expect(rows[1].classes()).toEqual(expect.arrayContaining(['is-selected', 'is-inactive', 'is-out', 'is-archived']))
    expect(rows[1].find('[data-test="sub"]').text()).toBe('Κρυφό · Αρχειοθετημένο · Με φέτα')
    expect(rows[1].find('[data-test="select"]').element.checked).toBe(true)
    await rows[0].find('[data-test="select"]').trigger('change')
    expect(w.emitted('toggle-select')[0]).toEqual([1])
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.emitted('toggle-all')).toHaveLength(1)
    await rows[0].find('[data-test="active"]').setValue(false)
    expect(w.emitted('active')[0]).toEqual([1, false])
    await rows[1].find('[data-test="stock"]').setValue(true)
    expect(w.emitted('stock')[0]).toEqual([2, true])
    await rows[0].find('[data-test="name"]').trigger('click')
    expect(w.emitted('open')[0]).toEqual([1])
    await rows[1].find('[data-test="edit"]').trigger('click')
    expect(w.emitted('open')[1]).toEqual([2])
    await rows[0].find('.bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')[0]).toEqual([1, 1])
    expect(rows[0].find('.bo-reorder__btn:first-child').attributes('disabled')).toBeDefined()
  })

  it('disables the arrows when reorder is not allowed and shows the category while searching', () => {
    const w = mountTable({ canReorder: false, ctx: { ...ctx, searching: true } })
    const rows = w.findAll('.bo-table__row')
    expect(rows[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeDefined()
    expect(rows[0].find('.bo-table__pos').attributes('title')).toBe('Η αλλαγή σειράς γίνεται μέσα σε μια κατηγορία, χωρίς αναζήτηση')
    expect(rows[0].find('[data-test="sub"]').text()).toBe('Σαλάτες · Με φέτα')
  })

  it('shows the empty text', () => {
    const w = mountTable({ items: [] })
    expect(w.find('.bo-empty').text()).toBe('κενό')
    expect(w.find('[data-test="select-all"]').attributes('disabled')).toBeDefined()
  })
})
```

`BulkBar.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import BulkBar from './BulkBar.vue'

describe('BulkBar', () => {
  it('shows the count and emits the actions', async () => {
    const w = mount(BulkBar, { props: { count: 3, busy: false } })
    expect(w.find('.bo-bulkbar__text').text()).toBe('3 προϊόντα επιλεγμένα')
    await w.find('[data-test="bulk-copy"]').trigger('click')
    await w.find('[data-test="bulk-out"]').trigger('click')
    await w.find('[data-test="bulk-in"]').trigger('click')
    await w.find('[data-test="bulk-clear"]').trigger('click')
    expect(w.emitted('copy')).toHaveLength(1)
    expect(w.emitted('stock')).toEqual([[false], [true]])
    expect(w.emitted('clear')).toHaveLength(1)
    await w.setProps({ count: 1, busy: true })
    expect(w.find('.bo-bulkbar__text').text()).toBe('1 προϊόν επιλεγμένο')
    expect(w.find('[data-test="bulk-out"]').attributes('disabled')).toBeDefined()
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus`
Expected: the four components cannot be resolved.

- [ ] **Step 3: `MenuTabs.vue`**

```vue
<script setup>
import { computed } from 'vue'
import { BoTabs, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { tabNote } from './menus.js'

const props = defineProps({ menus: { type: Array, required: true }, modelValue: { type: Number, default: null }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue', 'settings', 'create'])

const tabs = computed(() => props.menus.map((m) => ({
  id: m.id,
  label: m.name,
  inactive: !m.isActive,
  note: `${m.isActive ? '' : `${t('menus.inactive')} · `}${tabNote(m)} · ${plural('menus.itemsCount', m.itemCount || 0)}`,
})))
</script>

<template>
  <div class="bo-tabs-row">
    <BoTabs :tabs="tabs" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
      <template #note="{ tab }">{{ tab.note }}</template>
    </BoTabs>
    <div class="bo-tabs-row__actions">
      <button v-if="modelValue !== null" type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="menu-settings" :aria-label="t('menus.settings')" :disabled="busy" @click="emit('settings')"><BoIcon name="gear" /></button>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="menu-create" @click="emit('create')"><BoIcon name="plus" :size="14" />{{ t('menus.newMenu') }}</button>
    </div>
  </div>
</template>
```

- [ ] **Step 4: `CategoryPane.vue`**

```vue
<script setup>
import { ref } from 'vue'
import { BoReorder, BoChip, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { nameOf } from './menus.js'

const props = defineProps({
  sections: { type: Array, required: true },
  counts: { type: Object, required: true },
  total: { type: Number, required: true },
  selectedId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
  defaultLanguage: { type: String, required: true },
})
const emit = defineEmits(['select', 'move', 'settings', 'add'])

const newName = ref('')

function add() {
  const name = newName.value.trim()
  if (name === '') return
  emit('add', name)
  newName.value = ''
}
</script>

<template>
  <section class="bo-card bo-cats" :aria-label="t('menus.cats.title', { n: sections.length })">
    <div class="bo-cats--list">
      <div class="bo-cats__head">{{ t('menus.cats.title', { n: sections.length }) }}</div>
      <button type="button" class="bo-cats__row" :class="{ 'is-selected': selectedId === null }" data-test="cat-all" @click="emit('select', null)">
        <span class="bo-cats__name">{{ t('menus.cats.all') }}</span>
        <span class="bo-cats__count">{{ total }}</span>
      </button>
      <div
        v-for="(s, index) in sections"
        :key="s.id"
        class="bo-cats__row"
        :class="{ 'is-selected': s.id === selectedId, 'is-empty': !(counts[s.id] > 0) }"
        role="button"
        tabindex="0"
        :data-test="`cat-${s.id}`"
        @click="emit('select', s.id)"
        @keydown.enter="emit('select', s.id)"
      >
        <span class="bo-cats__name">{{ nameOf(s, defaultLanguage) }}</span>
        <span class="bo-cats__count">{{ counts[s.id] || 0 }}</span>
        <span v-if="s.id === selectedId" class="bo-cats__tools">
          <BoReorder :up-disabled="busy || index === 0" :down-disabled="busy || index === sections.length - 1" :up-label="t('menus.cats.moveUp')" :down-label="t('menus.cats.moveDown')" @up="emit('move', s.id, -1)" @down="emit('move', s.id, 1)" />
          <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings" :aria-label="t('menus.cats.settings')" :disabled="busy" @click.stop="emit('settings', s.id)"><BoIcon name="gear" :size="16" /></button>
        </span>
      </div>
    </div>

    <div class="bo-cats--chips">
      <BoChip filter :tone="selectedId === null ? 'on' : 'default'" @click="emit('select', null)">{{ t('menus.cats.all') }} · {{ total }}</BoChip>
      <BoChip v-for="s in sections" :key="s.id" filter :tone="s.id === selectedId ? 'on' : 'default'" @click="emit('select', s.id)">{{ nameOf(s, defaultLanguage) }} · {{ counts[s.id] || 0 }}</BoChip>
      <button v-if="selectedId !== null" type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings-narrow" :aria-label="t('menus.cats.settings')" :disabled="busy" @click="emit('settings', selectedId)"><BoIcon name="gear" :size="16" /></button>
    </div>

    <form class="bo-cats__add" @submit.prevent="add">
      <input v-model="newName" class="bo-input" data-test="new-cat" :placeholder="t('menus.cats.newPlaceholder')" maxlength="128" />
      <button type="submit" class="bo-btn bo-btn--outline bo-btn--icon" data-test="add-cat" :disabled="busy || newName.trim() === ''" :aria-label="t('menus.cats.add')"><BoIcon name="plus" /></button>
    </form>
  </section>
</template>
```

- [ ] **Step 5: `ItemsTable.vue`**

```vue
<script setup>
import { BoReorder, BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { nameOf, itemSubline, optionChips, formatPrice } from './menus.js'

defineProps({
  items: { type: Array, required: true },
  selectedIds: { type: Array, required: true },
  allSelected: { type: Boolean, default: false },
  canReorder: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  ctx: { type: Object, required: true },
  emptyText: { type: String, required: true },
})
const emit = defineEmits(['toggle-select', 'toggle-all', 'move', 'active', 'stock', 'open'])
</script>

<template>
  <div class="bo-table__scroll">
    <section class="bo-table bo-table--items" :aria-label="t('menus.list.columns.item')">
      <div class="bo-table__head">
        <span><input type="checkbox" class="bo-check" data-test="select-all" :checked="allSelected" :disabled="items.length === 0" :aria-label="t('menus.list.selectAll')" @change="emit('toggle-all')" /></span>
        <span>{{ t('menus.list.columns.order') }}</span>
        <span>{{ t('menus.list.columns.item') }}</span>
        <span>{{ t('menus.list.columns.price') }}</span>
        <span class="bo-col-options">{{ t('menus.list.columns.options') }}</span>
        <span class="bo-col-active">{{ t('menus.list.columns.active') }}</span>
        <span class="bo-col-stock">{{ t('menus.list.columns.inStock') }}</span>
        <span></span>
      </div>
      <BoEmpty v-if="items.length === 0">{{ emptyText }}</BoEmpty>
      <div
        v-for="(item, index) in items"
        :key="item.id"
        class="bo-table__row"
        :class="{ 'is-selected': selectedIds.includes(item.id), 'is-inactive': !item.isActive, 'is-out': !item.inStock, 'is-archived': item.isArchived }"
        :data-test="`row-${item.id}`"
      >
        <span class="bo-table__controls"><input type="checkbox" class="bo-check" data-test="select" :checked="selectedIds.includes(item.id)" :aria-label="t('menus.list.select', { name: nameOf(item, ctx.defaultLanguage) })" @change="emit('toggle-select', item.id)" /></span>
        <span class="bo-table__pos bo-table__controls" :title="canReorder ? undefined : t('menus.list.reorderHint')">
          <span data-test="pos">{{ item.position }}</span>
          <BoReorder :up-disabled="!canReorder || busy || index === 0" :down-disabled="!canReorder || busy || index === items.length - 1" :up-label="t('menus.list.moveUp')" :down-label="t('menus.list.moveDown')" @up="emit('move', item.id, -1)" @down="emit('move', item.id, 1)" />
        </span>
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click="emit('open', item.id)">{{ nameOf(item, ctx.defaultLanguage) }}</button>
          <span class="bo-table__sub bo-table__sub--wrap" data-test="sub">{{ itemSubline(item, ctx) }}</span>
        </span>
        <span data-test="price">{{ formatPrice(item.price) }}{{ item.priceUnit === 'kg' ? ' ' + t('menus.list.perKg') : '' }}</span>
        <span class="bo-row bo-col-options" style="gap: 4px"><BoChip v-for="(chip, i) in optionChips(item)" :key="i" :tone="chip.tone">{{ chip.text }}</BoChip></span>
        <span class="bo-table__controls bo-col-active"><input type="checkbox" class="bo-check" data-test="active" :checked="item.isActive" :disabled="busy" :aria-label="t('menus.list.activeLabel', { name: nameOf(item, ctx.defaultLanguage) })" @change="emit('active', item.id, $event.target.checked)" /></span>
        <span class="bo-table__controls bo-col-stock"><input type="checkbox" class="bo-check" data-test="stock" :checked="item.inStock" :disabled="busy" :aria-label="t('menus.list.stockLabel', { name: nameOf(item, ctx.defaultLanguage) })" @change="emit('stock', item.id, $event.target.checked)" /></span>
        <span class="bo-table__right bo-table__controls"><button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="edit" :aria-label="t('menus.list.editItem', { name: nameOf(item, ctx.defaultLanguage) })" @click="emit('open', item.id)"><BoIcon name="pencil" /></button></span>
      </div>
    </section>
  </div>
</template>
```

- [ ] **Step 6: `BulkBar.vue`**

```vue
<script setup>
import { BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'

defineProps({ count: { type: Number, required: true }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['copy', 'stock', 'clear'])
</script>

<template>
  <div class="bo-bulkbar" role="region" data-test="bulk" :aria-label="plural('menus.bulk.selected', count)">
    <span class="bo-bulkbar__text">{{ plural('menus.bulk.selected', count) }}</span>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-copy" :disabled="busy" @click="emit('copy')"><BoIcon name="copy" :size="14" />{{ t('menus.bulk.copy') }}</button>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-out" :disabled="busy" @click="emit('stock', false)">{{ t('menus.bulk.outOfStock') }}</button>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-in" :disabled="busy" @click="emit('stock', true)">{{ t('menus.bulk.backInStock') }}</button>
    <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="bulk-clear" :aria-label="t('menus.bulk.clear')" @click="emit('clear')"><BoIcon name="close" /></button>
  </div>
</template>
```

- [ ] **Step 7: Run the tests**

Run: `cd frontend && npm test`
Expected: green.

- [ ] **Step 8: Commit**

```bash
git add frontend/src/admin/sections/menus/MenuTabs.vue frontend/src/admin/sections/menus/MenuTabs.test.js frontend/src/admin/sections/menus/CategoryPane.vue frontend/src/admin/sections/menus/CategoryPane.test.js frontend/src/admin/sections/menus/ItemsTable.vue frontend/src/admin/sections/menus/ItemsTable.test.js frontend/src/admin/sections/menus/BulkBar.vue frontend/src/admin/sections/menus/BulkBar.test.js
git commit -m "feat(menus): menu tabs, category pane, items table and bulk bar

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 10: `MenusApp` root, entry point and mount tests

**Files:**
- Create: `frontend/src/admin/sections/menus/MenusApp.vue`, `frontend/src/admin/sections/menus/MenusApp.test.js`
- Modify: `frontend/src/admin/sections/menus/main.js` (replace the Task 3 stub)

**Interfaces:**
- Consumes: everything from Tasks 4–9; page props `{ list, menu, printUrl }` from Task 3.
- Produces: the mounted page at `/admin/menus`.

- [ ] **Step 1: Write the failing tests**

`MenusApp.test.js`:
```js
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import MenusApp from './MenusApp.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }]
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false, printerIds: [], optionGroups: [],
  translations: { el: { name: 'Χωριάτικη', description: null }, en: { name: 'Greek salad', description: null } }, ...over,
})
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } }, printerIds: [1], optionGroups: [], itemCount: 3, ...over })

function detail() {
  return {
    id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true,
    sections: [section(), section({ id: 20, position: 2, translations: { el: { name: 'Κυρίως' }, en: { name: '' } }, itemCount: 1 })],
    items: [
      item({ id: 1 }),
      item({ id: 2, position: 2, isArchived: true, translations: { el: { name: 'Παλιό', description: null }, en: { name: '', description: null } } }),
      item({ id: 3, position: 3, translations: { el: { name: 'Ντάκος', description: 'Με ντομάτα' }, en: { name: '', description: null } } }),
      item({ id: 4, sectionId: 20, translations: { el: { name: 'Μπριζόλα', description: null }, en: { name: 'Steak', description: null } } }),
    ],
  }
}

function props(over = {}) {
  return {
    list: {
      menus: [
        { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 2, itemCount: 3, archivedCount: 1 },
        { id: 7, name: 'Stuff', note: 'Κουζίνα', menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 5, archivedCount: 0 },
      ],
      languages, printers, defaultLanguage: 'el',
    },
    menu: detail(),
    printUrl: '/admin/menu/print?menu={id}&template=menu&lang=el',
    ...over,
  }
}

function mountApp(p = props()) { return mount(MenusApp, { props: p, attachTo: document.body }) }
const rows = (w) => w.findAll('.bo-table__row')
const names = (w) => rows(w).map((r) => r.find('[data-test="name"]').text())

describe('MenusApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/menus')
    useToast().message.value = ''
  })

  it('renders header, tabs, categories and rows from the props', () => {
    const w = mountApp()
    expect(w.find('.bo-header__summary').text()).toBe('2 μενού · 8 προϊόντα συνολικά')
    expect(w.find('[data-test="print"]').attributes('href')).toBe('/admin/menu/print?menu=1&template=menu&lang=el')
    expect(w.findAll('.bo-tab')).toHaveLength(2)
    expect(w.findAll('.bo-tab')[0].classes()).toContain('is-active')
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 2')
    expect(w.find('[data-test="cat-10"] .bo-cats__count').text()).toBe('2')
    expect(w.find('[data-test="list-title"]').text()).toBe('À la carte · όλα τα 3 προϊόντα')
    expect(names(w)).toEqual(['Χωριάτικη', 'Ντάκος', 'Μπριζόλα'])
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(false)
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
  })

  it('switches tab: fetches the menu, resets the category and shows the new rows', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    api.get.mockResolvedValueOnce({ menu: { ...detail(), id: 7, name: 'Stuff', sections: [section({ id: 70, menuId: 7 })], items: [item({ id: 70, sectionId: 70, translations: { el: { name: 'Φαγητό προσωπικού' }, en: { name: '' } } })] } })
    await w.findAll('.bo-tab')[1].trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/7')
    expect(window.location.search).toBe('?menu=7')
    expect(names(w)).toEqual(['Φαγητό προσωπικού'])
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="list-title"]').text()).toBe('Stuff · όλα τα 1 προϊόντα')
  })

  it('selects a category, then search clears it and disables reorder', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    expect(names(w)).toEqual(['Χωριάτικη', 'Ντάκος'])
    expect(w.find('[data-test="list-title"]').text()).toBe('Σαλάτες · 2')
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(true)
    expect(rows(w)[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="search"]').setValue('steak')
    expect(w.find('[data-test="list-title"]').text()).toBe('Αποτελέσματα για «steak» · 1')
    expect(names(w)).toEqual(['Μπριζόλα'])
    expect(rows(w)[0].find('[data-test="sub"]').text()).toBe('Κυρίως · —')
    expect(rows(w)[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(false)
    await w.find('[data-test="search"]').setValue('zzz')
    expect(w.find('.bo-empty').text()).toBe('Δεν βρέθηκαν προϊόντα για «zzz» στο μενού À la carte.')
  })

  it('toggles the active and stock checkboxes through the API', async () => {
    const w = mountApp()
    api.put.mockResolvedValueOnce({ item: item({ id: 1, isActive: false }) })
    await rows(w)[0].find('[data-test="active"]').setValue(false)
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { isActive: false })
    expect(rows(w)[0].classes()).toContain('is-inactive')
    expect(w.find('.bo-toast').text()).toBe('Κρυφό · Χωριάτικη')
    api.put.mockResolvedValueOnce({ item: item({ id: 3, inStock: false, translations: { el: { name: 'Ντάκος' }, en: { name: '' } } }) })
    await rows(w)[1].find('[data-test="stock"]').setValue(false)
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/3', { inStock: false })
    expect(rows(w)[1].classes()).toContain('is-out')
  })

  it('reorders inside a category and restores the order when the server fails', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    api.put.mockResolvedValueOnce(null)
    await rows(w)[0].find('.bo-reorder__btn:last-child').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10/items/order', { ids: [3, 2, 1] })
    expect(names(w)).toEqual(['Ντάκος', 'Χωριάτικη'])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await rows(w)[1].find('.bo-reorder__btn:first-child').trigger('click')
    await flushPromises()
    expect(names(w)).toEqual(['Ντάκος', 'Χωριάτικη'])
    expect(w.find('.bo-toast').text()).toBe('Σφάλμα')
  })

  it('select-all shows the bulk bar and bulk stock patches the visible rows', async () => {
    const w = mountApp()
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.find('[data-test="bulk"] .bo-bulkbar__text').text()).toBe('3 προϊόντα επιλεγμένα')
    api.put.mockResolvedValueOnce(null)
    await w.find('[data-test="bulk-out"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/stock', { ids: [1, 3, 4], inStock: false })
    expect(rows(w).every((r) => r.classes().includes('is-out'))).toBe(true)
    expect(w.find('.bo-toast').text()).toBe('Εκτός διαθεσιμότητας · 3 προϊόντα')
    await w.find('[data-test="bulk-clear"]').trigger('click')
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
  })

  it('opens the drawer from ?item= even for an archived item', () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=2')
    const w = mountApp()
    expect(w.find('.bo-drawer__title').text()).toBe('Παλιό')
    expect(w.find('[data-test="archive"]').text()).toBe('Επαναφορά')
  })

  it('saving from the drawer replaces the row and closes', async () => {
    const w = mountApp()
    await rows(w)[0].find('[data-test="name"]').trigger('click')
    expect(window.location.search).toContain('item=1')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Επεξεργασία προϊόντος · À la carte · Σαλάτες')
    await w.find('.bo-drawer [data-test="price"]').setValue('9,90')
    api.put.mockResolvedValueOnce({ item: item({ id: 1, price: 9.9 }) })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.put.mock.calls[0][0]).toBe('/admin/api/items/1')
    expect(api.put.mock.calls[0][1]).toMatchObject({ price: 9.9, sectionId: 10 })
    expect(Object.keys(api.put.mock.calls[0][1])).not.toContain('barcode')
    expect(rows(w)[0].find('[data-test="price"]').text()).toBe('€9,90')
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Χωριάτικη')
  })

  it('adds a new item into the selected category', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-20"]').trigger('click')
    await w.find('[data-test="add-item"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Νέο προϊόν · À la carte · Κυρίως')
    await w.find('[data-test="name-default"]').setValue('Σουβλάκι')
    await w.find('.bo-drawer [data-test="price"]').setValue('4')
    api.post.mockResolvedValueOnce({ item: item({ id: 9, sectionId: 20, position: 2, price: 4, translations: { el: { name: 'Σουβλάκι' }, en: { name: '' } } }) })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/admin/api/sections/20/items')
    expect(names(w)).toEqual(['Μπριζόλα', 'Σουβλάκι'])
    expect(w.find('.bo-toast').text()).toBe('Προστέθηκε · Σουβλάκι')
  })

  it('copies the selection to another menu and toasts the result', async () => {
    const w = mountApp()
    await rows(w)[0].find('[data-test="select"]').trigger('change')
    await rows(w)[1].find('[data-test="select"]').trigger('change')
    await w.find('[data-test="bulk-copy"]').trigger('click')
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή 2 προϊόντα')
    await w.find('[data-test="target-7"]').setValue(true)
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus.map((m) => (m.id === 7 ? { ...m, itemCount: 7 } : m)), languages, printers, defaultLanguage: 'el' })
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/items/copy', { ids: [1, 3], targetMenuIds: [7], overwrite: false })
    expect(w.find('.bo-toast').text()).toBe('Αντιγράφηκαν 2, παραλείφθηκαν 0')
    expect(w.find('.bo-modal').exists()).toBe(false)
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
    expect(w.findAll('.bo-tab')[1].find('.bo-tab__note').text()).toBe('Κουζίνα · 7 προϊόντα')
  })

  it('copies the selected category from the toolbar', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    await w.find('[data-test="copy-cat"]').trigger('click')
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή Σαλάτες (2 προϊόντα)')
    await w.find('[data-test="target-7"]').setValue(true)
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus, languages, printers, defaultLanguage: 'el' })
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/copy', { targetMenuIds: [7], overwrite: false })
  })

  it('creates a menu and switches to its tab; the gear edits the current menu', async () => {
    const w = mountApp()
    await w.find('[data-test="menu-create"]').trigger('click')
    await w.find('[data-test="menu-name"]').setValue('Brunch')
    api.post.mockResolvedValueOnce({ menu: { ...detail(), id: 12, name: 'Brunch', sections: [], items: [] } })
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus', { name: 'Brunch', note: null, menuType: 'a_la_carte' })
    expect(w.findAll('.bo-tab').map((tab) => tab.find('.bo-tab__label').text())).toEqual(['À la carte', 'Brunch', 'Stuff'])
    expect(w.findAll('.bo-tab')[1].classes()).toContain('is-active')
    expect(window.location.search).toBe('?menu=12')
    expect(w.find('.bo-empty').text()).toContain('δεν έχει ακόμη προϊόντα')
    await w.find('[data-test="menu-settings"]').trigger('click')
    expect(w.find('[data-test="menu-name"]').element.value).toBe('Brunch')
    api.put.mockResolvedValueOnce({ menu: { id: 12, name: 'Brunch', note: 'Κυριακές', menuType: 'a_la_carte', isActive: true, sectionCount: 0, itemCount: 0, archivedCount: 0 } })
    await w.find('[data-test="menu-note"]').setValue('Κυριακές')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/menus/12', { name: 'Brunch', note: 'Κυριακές', menuType: 'a_la_carte', isActive: true })
    expect(w.findAll('.bo-tab')[1].find('.bo-tab__note').text()).toBe('Κυριακές · 0 προϊόντα')
  })

  it('the archived chip reveals faded archived rows', async () => {
    const w = mountApp()
    await w.find('[data-test="archived-chip"]').trigger('click')
    await flushPromises()
    expect(window.location.search).toContain('archived=1')
    expect(names(w)).toEqual(['Χωριάτικη', 'Παλιό', 'Ντάκος', 'Μπριζόλα'])
    expect(rows(w)[1].classes()).toContain('is-archived')
    expect(w.find('[data-test="archived-chip"]').attributes('aria-pressed')).toBe('true')
  })

  it('opens the category drawer from the pane and adds a category from the field', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Κατηγορία · À la carte')
    expect(w.find('[data-test="footer-count"]').text()).toBe('2 προϊόντα στην κατηγορία')
    await w.find('.bo-drawer__header .bo-btn--round').trigger('click')
    expect(w.find('.bo-drawer').exists()).toBe(false)
    api.post.mockResolvedValueOnce({ section: section({ id: 30, position: 3, translations: { el: { name: 'Γλυκά' }, en: { name: '' } }, itemCount: 0 }) })
    await w.find('[data-test="new-cat"]').setValue('Γλυκά')
    await w.find('.bo-cats__add').trigger('submit')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus/1/sections', { translations: { el: { name: 'Γλυκά' } } })
    expect(w.find('[data-test="cat-30"]').classes()).toContain('is-selected')
    expect(w.find('.bo-empty').text()).toContain('Δεν υπάρχουν ακόμη προϊόντα σε αυτή την κατηγορία')
  })

  it('shows the empty prompt when there are no menus', () => {
    const w = mountApp(props({ list: { menus: [], languages, printers, defaultLanguage: 'el' }, menu: null }))
    expect(w.find('.bo-card--dashed').text()).toContain('Δημιουργήστε το πρώτο')
    expect(w.find('[data-test="print"]').exists()).toBe(false)
    expect(w.find('[data-test="menu-create"]').exists()).toBe(true)
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npx vitest run src/admin/sections/menus/MenusApp.test.js`
Expected: cannot resolve `./MenusApp.vue`.

- [ ] **Step 3: `MenusApp.vue`**

```vue
<script setup>
import { ref, computed } from 'vue'
import { BoHeader, BoToast, BoEmpty, BoIcon, BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useMenus } from './useMenus.js'
import { nameOf, catalogueText } from './menus.js'
import MenuTabs from './MenuTabs.vue'
import CategoryPane from './CategoryPane.vue'
import ItemsTable from './ItemsTable.vue'
import BulkBar from './BulkBar.vue'
import ItemDrawer from './ItemDrawer.vue'
import CategoryDrawer from './CategoryDrawer.vue'
import CopyDialog from './CopyDialog.vue'
import MenuDialog from './MenuDialog.vue'

const props = defineProps({
  list: { type: Object, required: true },
  menu: { type: Object, default: null },
  printUrl: { type: String, required: true },
})

const {
  menus, languages, printers, defaultLanguage, menu, menuId, loading, busy, q, catId, itemId, showArchived, selectedIds,
  sections, items, sectionNames, currentSection, visible, canReorder, openItem, countBySection, liveCount, totalItems, allVisibleSelected,
  selectMenu, setSearch, selectCat, toggleArchived, toggleSelect, toggleSelectAll, clearSelection,
  setActive, setInStock, saveItem, deleteItem, archiveItems, setStock, moveItem,
  createSection, moveSection, saveSection, deleteSection, applyDefaultGroups,
  createMenu, updateMenu, copyItems, copySection,
} = useMenus(props)

const newItem = ref(false)
const catDrawerId = ref(null)
const copy = ref(null)
const menuDialog = ref(null)

const searching = computed(() => q.value.trim() !== '')
const summary = computed(() => t('menus.summary', { menus: menus.value.length, items: totalItems.value }))
const printHref = computed(() => (menuId.value === null ? null : props.printUrl.replace('{id}', String(menuId.value))))
const menuName = computed(() => (menu.value ? menu.value.name : ''))
const catName = computed(() => (currentSection.value ? nameOf(currentSection.value, defaultLanguage) : null))
const listTitle = computed(() => catalogueText({ q: q.value.trim(), catName: catName.value, menuName: menuName.value, n: visible.value.length }))
const emptyText = computed(() => {
  if (searching.value) return t('menus.list.emptySearch', { q: q.value.trim(), menu: menuName.value })
  if (currentSection.value) return t('menus.list.emptyCat', { menu: menuName.value })
  return t('menus.list.emptyMenu', { menu: menuName.value })
})
const ctx = computed(() => ({ languages, defaultLanguage, printers, sectionNames: sectionNames.value, searching: searching.value }))
const itemDrawerOpen = computed(() => newItem.value || openItem.value !== null)
const drawerItem = computed(() => (newItem.value ? null : openItem.value))
const drawerKey = computed(() => (newItem.value ? 'new' : openItem.value ? openItem.value.id : 'none'))
const catDrawerSection = computed(() => sections.value.find((s) => s.id === catDrawerId.value) || null)
const editingMenu = computed(() => menus.value.find((x) => x.id === menuId.value) || null)

function openItemDrawer(id) { newItem.value = false; itemId.value = id }
function addItem() { itemId.value = null; newItem.value = true }
function closeItem() { newItem.value = false; itemId.value = null }
function archiveOne(id, isArchived) { return archiveItems([id], isArchived) }

function openCopyForItems(ids) {
  const only = ids.length === 1 ? items.value.find((x) => x.id === ids[0]) : null
  copy.value = { kind: 'items', ids: [...ids], what: only ? nameOf(only, defaultLanguage) : t('menus.copy.itemsWhat', { n: ids.length }) }
}
function openCopyForSection() {
  const s = currentSection.value
  copy.value = { kind: 'section', sectionId: s.id, what: t('menus.copy.catWhat', { cat: nameOf(s, defaultLanguage), n: countBySection.value[s.id] || 0 }) }
}
async function onCopy(targetIds, overwrite) {
  if (copy.value.kind === 'section') {
    await copySection(copy.value.sectionId, targetIds, overwrite)
  } else {
    await copyItems(copy.value.ids, targetIds, overwrite)
    clearSelection()
  }
}
function onMenuSubmit(input) {
  return menuDialog.value.mode === 'create' ? createMenu(input) : updateMenu(menuId.value, input)
}
</script>

<template>
  <BoHeader :title="t('menus.title')" :summary="summary">
    <template #actions>
      <a v-if="printHref" class="bo-btn bo-btn--outline" :href="printHref" target="_blank" rel="noopener" data-test="print"><BoIcon name="external" :size="16" />{{ t('menus.print') }}</a>
    </template>
    <template #below>
      <MenuTabs :menus="menus" :model-value="menuId" :busy="busy" @update:model-value="selectMenu" @settings="menuDialog = { mode: 'edit' }" @create="menuDialog = { mode: 'create' }" />
    </template>
  </BoHeader>

  <div class="bo-page">
    <BoEmpty v-if="!menu && !loading" dashed>{{ t('menus.noMenu') }}</BoEmpty>
    <div v-else class="bo-page--menus" :aria-busy="loading ? 'true' : 'false'">
      <CategoryPane :sections="sections" :counts="countBySection" :total="liveCount" :selected-id="catId" :busy="busy" :default-language="defaultLanguage" @select="selectCat" @move="moveSection" @settings="catDrawerId = $event" @add="createSection" />

      <section class="bo-card">
        <div class="bo-toolbar">
          <span class="bo-toolbar__title" data-test="list-title">{{ listTitle }}</span>
          <button v-if="currentSection && !searching" type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="copy-cat" :disabled="busy" @click="openCopyForSection"><BoIcon name="copy" :size="14" />{{ t('menus.list.copyCat') }}</button>
          <label class="bo-search">
            <BoIcon name="search" :size="16" />
            <input type="search" data-test="search" :value="q" :placeholder="t('menus.list.search')" :aria-label="t('menus.list.search')" @input="setSearch($event.target.value)" />
          </label>
          <BoChip filter :tone="showArchived ? 'on' : 'default'" data-test="archived-chip" @click="toggleArchived">{{ t('menus.list.archived') }}</BoChip>
          <button type="button" class="bo-btn bo-btn--primary" data-test="add-item" :disabled="sections.length === 0 || busy" @click="addItem"><BoIcon name="plus" :size="16" />{{ t('menus.list.addItem') }}</button>
        </div>
        <ItemsTable :items="visible" :selected-ids="selectedIds" :all-selected="allVisibleSelected" :can-reorder="canReorder" :busy="busy" :ctx="ctx" :empty-text="emptyText" @toggle-select="toggleSelect" @toggle-all="toggleSelectAll" @move="moveItem" @active="setActive" @stock="setInStock" @open="openItemDrawer" />
      </section>
    </div>

    <BulkBar v-if="selectedIds.length > 0" :count="selectedIds.length" :busy="busy" @copy="openCopyForItems(selectedIds)" @stock="setStock(selectedIds, $event)" @clear="clearSelection" />
  </div>

  <ItemDrawer
    v-if="menu"
    :key="drawerKey"
    :open="itemDrawerOpen"
    :item="drawerItem"
    :section-id="catId"
    :menu-name="menuName"
    :sections="sections"
    :languages="languages"
    :default-language="defaultLanguage"
    :printers="printers"
    :busy="busy"
    :on-save="saveItem"
    :on-delete="deleteItem"
    :on-archive="archiveOne"
    @close="closeItem"
    @copy="openCopyForItems([$event])"
  />

  <CategoryDrawer
    v-if="catDrawerSection && menu"
    :key="catDrawerSection.id"
    open
    :section="catDrawerSection"
    :menu="menu"
    :languages="languages"
    :default-language="defaultLanguage"
    :printers="printers"
    :busy="busy"
    :on-save="saveSection"
    :on-delete="deleteSection"
    :on-apply="applyDefaultGroups"
    @close="catDrawerId = null"
  />

  <CopyDialog :open="copy !== null" :what="copy ? copy.what : ''" :menus="menus" :current-menu-id="menuId" :busy="busy" :on-copy="onCopy" @close="copy = null" />
  <MenuDialog :open="menuDialog !== null" :mode="menuDialog ? menuDialog.mode : 'create'" :menu="editingMenu" :menus="menus" :busy="busy" :on-submit="onMenuSubmit" @close="menuDialog = null" />

  <BoToast />
</template>
```

- [ ] **Step 4: `main.js`**

Replace the stub:
```js
import { createApp } from 'vue'
import MenusApp from './MenusApp.vue'

const el = document.getElementById('bo-app')
createApp(MenusApp, JSON.parse(el.dataset.props)).mount(el)
```

- [ ] **Step 5: Run the tests and build**

Run: `cd frontend && npm test && npm run build && cd .. && ddev exec vendor/bin/phpunit tests/Functional/MenusPageTest.php`
Expected: all green; the build lists `sections/menus-*.js`. Open `https://sop.ddev.site/admin/menus` and confirm the page renders the live data (the implementer notes anything odd in the report; the legacy pages are still available for comparison until Task 11).

- [ ] **Step 6: Commit**

```bash
git add frontend/src/admin/sections/menus/MenusApp.vue frontend/src/admin/sections/menus/MenusApp.test.js frontend/src/admin/sections/menus/main.js
git commit -m "feat(menus): MenusApp — tabs, categories, items table, drawers and dialogs wired to the API

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 11: Retire the legacy menu pages, repoint links, route test, docs

**Files:**
- Modify: `app/routes.php`, `src/templates/admin/partials/bo_shell.twig`, `src/templates/admin/menu_item_statistics.twig`, `src/templates/admin/menu_section_statistics.twig`, `src/templates/admin/menu_item_recipe.twig`, `src/templates/admin/update_recipe.twig`, `CLAUDE.md`
- Delete: `src/Application/Actions/Admin/{CreateMenu,UpdateMenu,DeleteMenu,Menu,CreateMenuSection,UpdateMenuSection,SortMenuSections,CopyMenuSection,DeleteMenuSection,CreateMenuItem,CopyMenuItem,UpdateMenuItem,ToggleArchive,ToggleMenuItem,SortMenuItems,DeleteMenuItem}.php` (16 files), `src/templates/admin/{menus,menu,create_menu,update_menu,create_menu_section,update_menu_section,create_menu_item,update_menu_item,copy_menu_item}.twig` (9 files)
- Create: `tests/Functional/AdminRoutesTest.php`

**Interfaces:**
- Consumes: the page from Task 10 at `/admin/menus?menu=&cat=&item=`.
- Produces: no new interfaces. Kept routes: `GET /admin/menus`, `GET /admin/menu/print`, `GET /admin/menu-sections/statistics`, `GET /admin/menu-items/statistics`, `GET|POST /admin/menu-items/recipe`, the recipes routes, the whole `/admin/api/*` group.

- [ ] **Step 1: Write the failing route test**

`tests/Functional/AdminRoutesTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;

/** The legacy menu editing routes are gone; the page, print, statistics and recipe routes stay. */
final class AdminRoutesTest extends TestCase
{
    /** @return string[] "METHOD pattern" for every registered route */
    private function routes(): array
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        $out = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            foreach ($route->getMethods() as $method) {
                $out[] = $method . ' ' . $route->getPattern();
            }
        }
        return $out;
    }

    public function test_legacy_menu_editing_routes_are_not_registered(): void
    {
        $routes = $this->routes();
        $removed = [
            '/admin/menus/create', '/admin/menus/update', '/admin/menus/delete', '/admin/menu',
            '/admin/menu-sections/create', '/admin/menu-sections/update', '/admin/menu-sections/sort', '/admin/menu-sections/copy', '/admin/menu-sections/delete',
            '/admin/menu-items/create', '/admin/menu-items/copy', '/admin/menu-items/update', '/admin/menu-items/toggle-archive', '/admin/menu-items/toggle', '/admin/menu-items/sort', '/admin/menu-items/delete',
        ];
        foreach ($removed as $pattern) {
            foreach ($routes as $route) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone");
            }
        }
        foreach (['GET /admin/menus', 'GET /admin/menu/print', 'GET /admin/menu-sections/statistics', 'GET /admin/menu-items/statistics', 'GET /admin/menu-items/recipe', 'POST /admin/menu-items/recipe', 'GET /admin/api/menus', 'PUT /admin/api/items/{id:[0-9]+}'] as $kept) {
            $this->assertContains($kept, $routes);
        }
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/AdminRoutesTest.php`
Expected: fails on `/admin/menus/create`.

- [ ] **Step 3: Remove the routes and imports**

In `app/routes.php` delete these route lines inside the admin group:
```php
        $group->map(['GET', 'POST'], '/menus/create', CreateMenu::class);
        $group->map(['GET', 'POST'], '/menus/update', UpdateMenu::class);
        $group->get('/menus/delete', DeleteMenu::class);
        $group->get('/menu', AdminMenu::class);
        $group->map(['GET', 'POST'], '/menu-sections/create', CreateMenuSection::class);
        $group->map(['GET', 'POST'], '/menu-sections/update', UpdateMenuSection::class);
        $group->post('/menu-sections/sort', SortMenuSections::class);
        $group->get('/menu-sections/copy', CopyMenuSection::class);
        $group->get('/menu-sections/delete', DeleteMenuSection::class);
        $group->map(['GET', 'POST'], '/menu-items/create', CreateMenuItem::class);
        $group->map(['GET', 'POST'], '/menu-items/copy', CopyMenuItem::class);
        $group->map(['GET', 'POST'], '/menu-items/update', UpdateMenuItem::class);
        $group->get('/menu-items/toggle-archive', ToggleArchive::class);
        $group->get('/menu-items/toggle', ToggleMenuItem::class);
        $group->post('/menu-items/sort', SortMenuItems::class);
        $group->get('/menu-items/delete', DeleteMenuItem::class);
```
and the matching `use` lines at the top (`CreateMenu`, `DeleteMenu`, `CopyMenuSection`, `CreateMenuItem`, `CopyMenuItem`, `CreateMenuSection`, `DeleteMenuItem`, `DeleteMenuSection`, `Menu as AdminMenu`, `SortMenuItems`, `SortMenuSections`, `ToggleArchive`, `ToggleMenuItem`, `UpdateMenu`, `UpdateMenuItem`, `UpdateMenuSection` — all in the `Application\Actions\Admin\` namespace; keep the `Api\Menus\…` aliases and `Menus as AdminMenus`, `PrintMenu`, `MenuSectionStatistics`, `MenuItemStatistics`, `MenuItemRecipe`).

Keep this block exactly:
```php
        $group->get('/menus', AdminMenus::class);
        $group->get('/menu/print', PrintMenu::class);
        $group->get('/menu-sections/statistics', MenuSectionStatistics::class);
        $group->map(['GET', 'POST'], '/menu-items/recipe', MenuItemRecipe::class);
        $group->get('/menu-items/statistics', MenuItemStatistics::class);
```

- [ ] **Step 4: Delete the actions and templates**

```bash
git rm src/Application/Actions/Admin/CreateMenu.php src/Application/Actions/Admin/UpdateMenu.php src/Application/Actions/Admin/DeleteMenu.php src/Application/Actions/Admin/Menu.php src/Application/Actions/Admin/CreateMenuSection.php src/Application/Actions/Admin/UpdateMenuSection.php src/Application/Actions/Admin/SortMenuSections.php src/Application/Actions/Admin/CopyMenuSection.php src/Application/Actions/Admin/DeleteMenuSection.php src/Application/Actions/Admin/CreateMenuItem.php src/Application/Actions/Admin/CopyMenuItem.php src/Application/Actions/Admin/UpdateMenuItem.php src/Application/Actions/Admin/ToggleArchive.php src/Application/Actions/Admin/ToggleMenuItem.php src/Application/Actions/Admin/SortMenuItems.php src/Application/Actions/Admin/DeleteMenuItem.php
git rm src/templates/admin/menus.twig src/templates/admin/menu.twig src/templates/admin/create_menu.twig src/templates/admin/update_menu.twig src/templates/admin/create_menu_section.twig src/templates/admin/update_menu_section.twig src/templates/admin/create_menu_item.twig src/templates/admin/update_menu_item.twig src/templates/admin/copy_menu_item.twig
```
Then verify nothing else references them:
```bash
grep -rn "CreateMenuSection\|UpdateMenuSection\|SortMenuSections\|CopyMenuSection\|DeleteMenuSection\|CreateMenuItem\|CopyMenuItem\|UpdateMenuItem\|ToggleArchive\|ToggleMenuItem\|SortMenuItems\|DeleteMenuItem\|Admin\\\\Menu;\|Admin\\\\CreateMenu;\|Admin\\\\UpdateMenu;\|Admin\\\\DeleteMenu;" src app tests --include='*.php'
grep -rn "admin/menu?id\|menus/create\|menus/update\|menus/delete\|menu-sections/create\|menu-sections/update\|menu-sections/sort\|menu-sections/copy\|menu-sections/delete\|menu-items/create\|menu-items/copy\|menu-items/update\|menu-items/toggle\|menu-items/sort\|menu-items/delete" src app --include='*.php' --include='*.twig' --include='*.js'
```
Expected: the first prints nothing; the second prints only the four kept templates and `bo_shell.twig` (fixed in the next step).

- [ ] **Step 5: Sidebar and back-links**

`src/templates/admin/partials/bo_shell.twig` line 36:
```twig
                {{ nav.link(activeNavLink, menu.getName, '/admin/menus?menu=' ~ menu.getId, menu.getName, true) }}
```
`menu_item_statistics.twig` lines 14, 17, 22:
```twig
        <a href="/admin/menus" class="text-decoration-none">Μενού</a>
        <a href="/admin/menus?menu={{menu.getId}}" class="text-decoration-none">{{menu.getName}}</a>
    	<a class="nav-link fs-5" href="/admin/menus?menu={{menu.getId}}&item={{menuItem.getId}}">{{menuItem.getTranslation('el').getName}}</a>
```
`menu_item_recipe.twig` lines 14, 17, 22: the same three replacements.
`menu_section_statistics.twig` lines 13, 16, 21:
```twig
        <a href="/admin/menus" class="text-decoration-none">Μενού</a>
        <a href="/admin/menus?menu={{menuSection.getMenu.getId}}" class="text-decoration-none">{{menuSection.getMenu.getName}}</a>
    	<a class="nav-link fs-5" href="/admin/menus?menu={{menuSection.getMenu.getId}}&cat={{menuSection.getId}}">{{menuSection.getTranslation('el').getName}}</a>
```
`update_recipe.twig` lines 13, 16, 19:
```twig
            <a href="/admin/menus" class="text-decoration-none">Μενού</a>
            <a href="/admin/menus?menu={{menu.getId}}" class="text-decoration-none">{{menu.getName}}</a>
            <a href="/admin/menus?menu={{menu.getId}}&item={{recipe.getMenuItem.getId}}" class="text-decoration-none">
```
(Keep each line's surrounding markup; only the `href` values change.)

- [ ] **Step 6: CLAUDE.md**

In the "JSON API / Vue" bullet list add after the "Menus API" bullet:
```
- Menus page: `/admin/menus?menu=&cat=&item=&archived=1` is the Vue section `frontend/src/admin/sections/menus/` (action `Application\Actions\Admin\Menus`). The legacy menu/section/item editors were removed in sub-project 2b; statistics, recipe and print pages remain on the legacy skeleton and link back with `?menu=…&item=…` / `&cat=…`.
```

- [ ] **Step 7: Run everything**

Run: `cd frontend && npm test && npm run build && cd .. && ddev exec vendor/bin/phpunit`
Expected: green, including `AdminRoutesTest`, `MenusPageTest`, `AdminShellRenderTest`.
Then: `curl -s -o /dev/null -w '%{http_code}\n' https://sop.ddev.site/admin/menu?id=1` → `404` (or the login redirect `302` when unauthenticated; both prove the route is gone, a `200` fails).

- [ ] **Step 8: Commit**

```bash
git add app/routes.php src/templates/admin/partials/bo_shell.twig src/templates/admin/menu_item_statistics.twig src/templates/admin/menu_section_statistics.twig src/templates/admin/menu_item_recipe.twig src/templates/admin/update_recipe.twig CLAUDE.md tests/Functional/AdminRoutesTest.php
git commit -m "chore(menus): retire the legacy menu editors, repoint sidebar and back-links to the new page

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```
(The `git rm` in Step 4 already staged the deletions.)

---

## Deploy order (after merge)

Once `Menu` maps `note`, every admin page fails until the migration has run, so run `add_menu_note.php` immediately after pulling the code and before traffic reaches it.

1. Pull the code and run `ddev exec php migrations/add_menu_note.php` straight away (idempotent; `--dry-run` first on production)
2. `cd frontend && npm ci && npm run build`
3. Finish the rollout; the `user_permissions` rows for the removed legacy paths can stay (they match nothing) and the `admin/api/menus|sections|items` rows from 2a already grant the page's API to the roles allowed on `/admin/menus`.

## Manual checklist (user, at 1280px and 390px, on the 505-item menu)

- [ ] `/admin/menus` opens on the first active menu; the sidebar sub-links open `/admin/menus?menu=<id>`; the gear on the active tab edits name, note, type, Active; the note shows under the tab.
- [ ] Switching tabs quickly (click two tabs in a row) ends on the last one clicked with its items.
- [ ] Categories: select, ▲▼ reorder, add from the field, gear → drawer: rename, printers (none → warning hint), default option groups, "Προσθήκη στα υπάρχοντα" count and effect, delete disabled while items exist, statistics link.
- [ ] Items: search by Greek without accents, by English name, by category name; "Αρχειοθετημένα" chip shows faded archived rows; Ενεργό / Διαθέσιμο checkboxes toast; ▲▼ only inside a category with no search; select-all + "Εκτός διαθεσιμότητας"; bulk copy to another menu with and without overwrite; toast counts.
- [ ] Item drawer: edit all fields including the four units and per-kg hint, other languages collapsible with placeholders, printers "same as category" vs explicit, option groups (required with stepper, optional), save disabled states and footer hints, move to another category (row re-sorts), archive/restore, delete (409 message for an item in orders), statistics and recipe links return to the drawer via `?item=`.
- [ ] `+ Νέο μενού` with "Αντίγραφο του …" creates a copy and switches to it; Εκτύπωση opens the print page in a new tab.
- [ ] 390px: categories render as a chip row with the add field; the table hides options/active/available columns; drawers are full width.
- [ ] `/admin/menu?id=1`, `/admin/menu-items/update?id=1`, `/admin/menus/create` return 404.
