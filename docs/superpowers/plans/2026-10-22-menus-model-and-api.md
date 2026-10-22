# Menus Data Model & JSON API (sub-project 2a) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the schema, entities, GraphQL and `/admin/api` everything the Menus design needs (option groups, descriptions per language, category printers, in-stock, copy between menus) without changing what today's consumers see.

**Architecture:** Option groups are a new entity layered over the existing `extras` rows (an extra becomes a choice through a nullable `option_group_id`), so ordering apps keep reading flat extras. Three idempotent migration scripts add the columns and wrap existing extras; entities, clone services and a `MenuCopyService` implement the rules; thin JSON actions per endpoint validate through pure input parsers and write through small writer services; serializers produce the shapes the 2b page will render.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI 7, Doctrine ORM 3 (attributes), PostgreSQL 17 via DDEV, PHPUnit 11 (`DatabaseTestCase` rolls back each test), webonyx/graphql-php.

**Spec:** `docs/superpowers/specs/2026-10-22-menus-model-and-api-design.md`

## Global Constraints

- PHP commands run through DDEV: `ddev exec vendor/bin/phpunit`, `ddev exec php migrations/<file>.php`. Functional tests extend `Tests\Support\DatabaseTestCase` and must create their own rows (unique names) inside the rolled-back transaction.
- Migrations are standalone idempotent scripts in `migrations/`, run manually in the order 1→4, each supporting `--dry-run`. They must be run on the DDEV database before the entity tests of Task 2 can pass.
- Flag semantics (binding): `is_active` = shown to waiters and guests; `in_stock` = orderable; `is_archived` = retired, hidden from admin lists unless asked, skipped on copy.
- Extras as choices: a choice of an **item** group has `menu_item_id` set to the item (so `getExtras()`/`getAllExtras()` and every consumer still see it); a choice of a **section** default group created by the API has `menu_item_id` and `menu_section_id` both NULL (defaults are templates, not order-time extras); migration-created section groups keep `menu_section_id` on their choices so today's behaviour is unchanged. Ungrouped extras (`option_group_id IS NULL`) are never touched by the API.
- API conventions: actions in `src/Application/Actions/Admin/Api/<Section>/`, `Application\Http\JsonResponse::ok/error`, error body `{"error":{"code","message","fields"?}}`, codes `validation` 422 / `not_found` 404 / `conflict` 409 / `bad_request` 400; `{id:[0-9]+}` patterns, fixed sub-paths registered before id patterns; every write ends with `apcu_clear_cache()` when the function exists; writes require `X-Requested-With: XMLHttpRequest` (enforced by the existing middleware).
- Greek user-facing messages. Default language code comes from `settings['defaultLanguage']` (`el`); "name required" is validated against it.
- Serialized `translations` are keyed by language code and contain every active language, with empty strings where no row exists. Items are ordered by section position, item position, id.
- No custom-field reads or writes anywhere in new code. No new entities beyond `OptionGroup`.
- Commit after every task with the message shown; every commit message ends with `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`. Stage files by name; never stage the unrelated uncommitted working-tree changes (`ios/`, `.ddev/config.yaml`, `src/Application/Actions/Admin/Report.php`, `MenuItemStatistics.php`, `src/templates/admin/report.twig`, `user_scans.twig`, `design/`).

## Review Focus

1. Replacing an item's option groups must not delete or duplicate its **ungrouped** extras, and must not leave stale extras in the in-memory `getExtras()` collection within the same request. (Task 6 tests.)
2. Copy with overwrite onto an item that other orders reference must update in place (same id), never delete-and-recreate, or order history breaks. (Task 7 test asserts the id is kept.)
3. A translation sent with empty name and description must delete the row, while omitting a language must leave it alone; the default language can never be emptied. (Task 6 tests.)
4. Running a migration twice, or after a partial failure, must neither duplicate groups nor error; `--dry-run` must write nothing. (Task 1 steps verify re-runs and dry-run.)
5. `maxChoices` larger than the number of choices, a required group with a single choice, and a price of `0` on a choice are all valid and must round-trip exactly. (Task 4 and Task 6 tests.)

---

### Task 1: Schema migrations

**Files:**
- Create: `migrations/add_option_groups.php`, `migrations/add_menu_item_description.php`, `migrations/add_menu_sections_printers_and_in_stock.php`, `migrations/lib/migration_bootstrap.php`

**Interfaces:**
- Produces: tables/columns from spec §1: `option_groups`, `extras.option_group_id`, `extras.position`, `menu_item_translations.description`, `menu_sections_printers`, `menu_items.in_stock`.
- Produces: `migrations/lib/migration_bootstrap.php` returning `[PDO $pdo, bool $dryRun]` for reuse by later migrations.

- [ ] **Step 1: Shared bootstrap**

`migrations/lib/migration_bootstrap.php`:
```php
<?php

declare(strict_types=1);

/*
 * Shared by the 2026-10 menu migrations: loads app/.env, opens PDO with exceptions,
 * and reports whether --dry-run was passed. Returns [PDO, bool $dryRun].
 */

$envFile = __DIR__ . '/../../app/.env';
if (!file_exists($envFile)) {
    die("Error: .env file not found at {$envFile}\n");
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $_ENV[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

$dsn = sprintf('pgsql:host=%s;dbname=%s', $_ENV['DB_HOST'] ?? '', $_ENV['DB_NAME'] ?? '');

try {
    $pdo = new PDO($dsn, $_ENV['DB_USERNAME'] ?? '', $_ENV['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
echo "Connected to database '{$_ENV['DB_NAME']}'" . ($dryRun ? ' (dry run, nothing will be written)' : '') . ".\n";

return [$pdo, $dryRun];
```

- [ ] **Step 2: Option groups migration**

`migrations/add_option_groups.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Creates option_groups, adds extras.option_group_id / extras.position, and wraps every
 * item's and section's existing extras in one optional group "Έξτρα".
 * Idempotent: skips entirely when option_groups already exists. --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'option_groups'")->fetchColumn();
if ($exists) {
    die("Table 'option_groups' already exists. Nothing to do.\n");
}

$itemsWithExtras = $pdo->query("SELECT menu_item_id, COUNT(*) AS n FROM extras WHERE menu_item_id IS NOT NULL GROUP BY menu_item_id ORDER BY menu_item_id")->fetchAll(PDO::FETCH_ASSOC);
$sectionsWithExtras = $pdo->query("SELECT menu_section_id, COUNT(*) AS n FROM extras WHERE menu_item_id IS NULL AND menu_section_id IS NOT NULL GROUP BY menu_section_id ORDER BY menu_section_id")->fetchAll(PDO::FETCH_ASSOC);

$itemExtras = array_sum(array_column($itemsWithExtras, 'n'));
$sectionExtras = array_sum(array_column($sectionsWithExtras, 'n'));
printf("Would create %d item groups (%d extras) and %d section groups (%d extras).\n", count($itemsWithExtras), $itemExtras, count($sectionsWithExtras), $sectionExtras);

if ($dryRun) {
    exit(0);
}

$pdo->beginTransaction();

try {
    $pdo->exec("
        CREATE TABLE option_groups (
            id              SERIAL PRIMARY KEY,
            title           VARCHAR(128) NOT NULL,
            is_required     BOOLEAN NOT NULL DEFAULT FALSE,
            max_choices     INTEGER NOT NULL DEFAULT 1,
            position        INTEGER NOT NULL DEFAULT 0,
            menu_item_id    INTEGER NULL REFERENCES menu_items(id) ON DELETE CASCADE,
            menu_section_id INTEGER NULL REFERENCES menu_sections(id) ON DELETE CASCADE,
            CONSTRAINT option_groups_one_owner CHECK ((menu_item_id IS NULL) <> (menu_section_id IS NULL))
        )
    ");
    $pdo->exec("CREATE INDEX option_groups_menu_item_idx ON option_groups (menu_item_id)");
    $pdo->exec("CREATE INDEX option_groups_menu_section_idx ON option_groups (menu_section_id)");
    $pdo->exec("ALTER TABLE extras ADD COLUMN option_group_id INTEGER NULL REFERENCES option_groups(id) ON DELETE CASCADE");
    $pdo->exec("ALTER TABLE extras ADD COLUMN position INTEGER NOT NULL DEFAULT 0");
    echo "Created option_groups and the two extras columns.\n";

    $insertGroup = $pdo->prepare("INSERT INTO option_groups (title, is_required, max_choices, position, menu_item_id, menu_section_id) VALUES ('Έξτρα', FALSE, :max, 0, :item, :section) RETURNING id");
    $selectExtras = $pdo->prepare("SELECT id FROM extras WHERE menu_item_id = :item ORDER BY id");
    $selectSectionExtras = $pdo->prepare("SELECT id FROM extras WHERE menu_item_id IS NULL AND menu_section_id = :section ORDER BY id");
    $attach = $pdo->prepare("UPDATE extras SET option_group_id = :group, position = :pos WHERE id = :id");

    $attached = 0;
    foreach ($itemsWithExtras as $row) {
        $insertGroup->execute(['max' => (int) $row['n'], 'item' => $row['menu_item_id'], 'section' => null]);
        $groupId = (int) $insertGroup->fetchColumn();
        $selectExtras->execute(['item' => $row['menu_item_id']]);
        $pos = 1;
        foreach ($selectExtras->fetchAll(PDO::FETCH_COLUMN) as $extraId) {
            $attach->execute(['group' => $groupId, 'pos' => $pos++, 'id' => $extraId]);
            $attached++;
        }
    }
    foreach ($sectionsWithExtras as $row) {
        $insertGroup->execute(['max' => (int) $row['n'], 'item' => null, 'section' => $row['menu_section_id']]);
        $groupId = (int) $insertGroup->fetchColumn();
        $selectSectionExtras->execute(['section' => $row['menu_section_id']]);
        $pos = 1;
        foreach ($selectSectionExtras->fetchAll(PDO::FETCH_COLUMN) as $extraId) {
            $attach->execute(['group' => $groupId, 'pos' => $pos++, 'id' => $extraId]);
            $attached++;
        }
    }

    $pdo->commit();
    printf("Created %d groups and attached %d extras. Migration completed successfully.\n", count($itemsWithExtras) + count($sectionsWithExtras), $attached);
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
```

- [ ] **Step 3: Description migration**

`migrations/add_menu_item_description.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Adds menu_item_translations.description and fills it from the item's custom_fields:
 * print_menu_description_<code>, else print_description_<code>, where <code> is the first two
 * letters of the language locale. custom_fields are left untouched.
 * Idempotent: skips when the column exists. --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menu_item_translations' AND column_name = 'description'")->fetchColumn();
if ($exists) {
    die("Column 'menu_item_translations.description' already exists. Nothing to do.\n");
}

$fillSql = "
    UPDATE menu_item_translations t
    SET description = NULLIF(TRIM(COALESCE(
        NULLIF(mi.custom_fields::jsonb ->> ('print_menu_description_' || LEFT(l.locale, 2)), ''),
        mi.custom_fields::jsonb ->> ('print_description_' || LEFT(l.locale, 2))
    )), '')
    FROM menu_items mi, languages l
    WHERE t.menu_item_id = mi.id AND t.language_id = l.id
      AND mi.custom_fields IS NOT NULL AND jsonb_typeof(mi.custom_fields::jsonb) = 'object'
";

$candidates = (int) $pdo->query("
    SELECT COUNT(*) FROM menu_item_translations t
    JOIN menu_items mi ON mi.id = t.menu_item_id JOIN languages l ON l.id = t.language_id
    WHERE mi.custom_fields IS NOT NULL AND jsonb_typeof(mi.custom_fields::jsonb) = 'object'
      AND COALESCE(NULLIF(mi.custom_fields::jsonb ->> ('print_menu_description_' || LEFT(l.locale, 2)), ''), mi.custom_fields::jsonb ->> ('print_description_' || LEFT(l.locale, 2))) IS NOT NULL
")->fetchColumn();
printf("Would add the column and fill %d translation rows.\n", $candidates);

if ($dryRun) {
    exit(0);
}

$pdo->beginTransaction();
try {
    $pdo->exec("ALTER TABLE menu_item_translations ADD COLUMN description TEXT NULL");
    $filled = $pdo->exec($fillSql);
    $pdo->commit();
    printf("Added the column; %d rows updated. Migration completed successfully.\n", $filled);
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
```

- [ ] **Step 4: Section printers and in-stock migration**

`migrations/add_menu_sections_printers_and_in_stock.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Creates menu_sections_printers and adds menu_items.in_stock (default true).
 * Idempotent: each part is skipped when it already exists. --dry-run prints what would run.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$tableExists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'menu_sections_printers'")->fetchColumn();
$columnExists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menu_items' AND column_name = 'in_stock'")->fetchColumn();

echo $tableExists ? "Table 'menu_sections_printers' already exists, skipping.\n" : "Would create table 'menu_sections_printers'.\n";
echo $columnExists ? "Column 'menu_items.in_stock' already exists, skipping.\n" : "Would add column 'menu_items.in_stock'.\n";

if ($dryRun || ($tableExists && $columnExists)) {
    exit(0);
}

$pdo->beginTransaction();
try {
    if (!$tableExists) {
        $pdo->exec("
            CREATE TABLE menu_sections_printers (
                menu_section_id INTEGER NOT NULL REFERENCES menu_sections(id) ON DELETE CASCADE,
                printer_id      INTEGER NOT NULL REFERENCES printers(id) ON DELETE CASCADE,
                PRIMARY KEY (menu_section_id, printer_id)
            )
        ");
        echo "Created table 'menu_sections_printers'.\n";
    }
    if (!$columnExists) {
        $pdo->exec("ALTER TABLE menu_items ADD COLUMN in_stock BOOLEAN NOT NULL DEFAULT TRUE");
        echo "Added column 'menu_items.in_stock'.\n";
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
```

- [ ] **Step 5: Dry-run, run, re-run (Review Focus 4)**

```bash
ddev exec php migrations/add_option_groups.php --dry-run
ddev exec php migrations/add_menu_item_description.php --dry-run
ddev exec php migrations/add_menu_sections_printers_and_in_stock.php --dry-run
ddev psql -c "select count(*) from information_schema.tables where table_name='option_groups';"   # still 0
ddev exec php migrations/add_option_groups.php
ddev exec php migrations/add_menu_item_description.php
ddev exec php migrations/add_menu_sections_printers_and_in_stock.php
ddev exec php migrations/add_option_groups.php                     # prints "already exists"
ddev exec php migrations/add_menu_item_description.php             # prints "already exists"
ddev exec php migrations/add_menu_sections_printers_and_in_stock.php  # prints both "skipping"
ddev psql -c "select (select count(*) from option_groups) groups, (select count(*) from extras where option_group_id is not null) attached, (select count(*) from extras where option_group_id is null) ungrouped, (select count(*) from menu_item_translations where description is not null) descriptions, (select count(*) from menu_items where in_stock) in_stock;"
```
Expected on the dev database: attached = 330 (314 item + 16 section extras), ungrouped = 0, descriptions ≈ 149, in_stock = 857. Record the exact numbers in the report.

- [ ] **Step 6: Commit**

```bash
git add migrations/lib/migration_bootstrap.php migrations/add_option_groups.php migrations/add_menu_item_description.php migrations/add_menu_sections_printers_and_in_stock.php
git commit -m "feat(menus): migrations for option groups, translation descriptions, section printers and in-stock

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 2: Entities and default language

**Files:**
- Create: `src/Domain/Entities/OptionGroup.php`, `src/Domain/Services/DefaultLanguage.php`, `tests/Functional/MenuEntitiesTest.php`
- Modify: `src/Domain/Entities/Extra.php`, `src/Domain/Entities/MenuItem.php`, `src/Domain/Entities/MenuSection.php`, `src/Domain/Entities/MenuItemTranslation.php`, `app/settings.php`, `app/dependencies.php`

**Interfaces:**
- Produces: `OptionGroup` with `getId/getTitle/setTitle/getIsRequired/setIsRequired/getMaxChoices/setMaxChoices/getPosition/setPosition/getMenuItem/setMenuItem/getMenuSection/setMenuSection/getChoices(): Collection<Extra>/addChoice(Extra)/getOwner()`.
- `Extra::getOptionGroup(): ?OptionGroup`, `setOptionGroup(?OptionGroup)`, `getPosition(): int`, `setPosition(int)`.
- `MenuItem::getInStock(): bool`, `setInStock(bool)`, `getOptionGroups(): Collection`, `setOptionGroups(Collection)`, `addOptionGroup(OptionGroup)`, `getUngroupedExtras(): array`, `getEffectivePrinters(): array`.
- `MenuSection::getPrinters(): Collection`, `setPrinters($printers)`, `getOptionGroups()`, `setOptionGroups()`, `addOptionGroup()`.
- `MenuItemTranslation::getDescription(): ?string`, `setDescription(?string)`.
- `Domain\Services\DefaultLanguage::code(): string` (DI-bound, reads `settings['defaultLanguage']`).

- [ ] **Step 1: Write the failing test**

`tests/Functional/MenuEntitiesTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuItemTranslation;
use Domain\Entities\MenuSection;
use Domain\Entities\MenuSectionTranslation;
use Domain\Entities\OptionGroup;
use Domain\Enums\MenuType;
use Domain\Enums\PriceUnit;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\DefaultLanguage;
use Tests\Support\DatabaseTestCase;

final class MenuEntitiesTest extends DatabaseTestCase
{
    public static function makeMenu(\Doctrine\ORM\EntityManager $em, string $suffix): Menu
    {
        $menu = new Menu();
        $menu->setName('Test menu ' . $suffix);
        $menu->setMenuType(MenuType::ALaCarte);
        $menu->setIsActive(true);
        $menu->setCreatedAt(new DateTimeImmutable());
        $em->persist($menu);
        return $menu;
    }

    public static function makeSection(\Doctrine\ORM\EntityManager $em, Menu $menu, string $name, int $position = 1): MenuSection
    {
        $section = new MenuSection();
        $section->setMenu($menu);
        $section->setIsActive(true);
        $section->setPosition($position);
        $section->setCustomFields(null);
        $languages = $em->getRepository(\Domain\Entities\Language::class)->findBy(['isActive' => true]);
        $translations = new ArrayCollection();
        foreach ($languages as $language) {
            $t = new MenuSectionTranslation();
            $t->setLanguage($language);
            $t->setMenuSection($section);
            $t->setName($name . ' ' . $language->getIsoCode());
            $translations[] = $t;
        }
        $section->setTranslations($translations);
        $em->persist($section);
        return $section;
    }

    public static function makeItem(\Doctrine\ORM\EntityManager $em, MenuSection $section, string $name, float $price = 5.0, int $position = 1): MenuItem
    {
        $item = new MenuItem();
        $item->setMenuSection($section);
        $item->setPosition($position);
        $item->setPrice($price);
        $item->setPriceUnit(PriceUnit::item);
        $item->setIsActive(true);
        $item->setIsArchived(false);
        $item->setIsDrink(false);
        $item->setTrackAvailableQuantity(false);
        $item->setAvailableQuantity(null);
        $item->setCustomFields(null);
        $languages = $em->getRepository(\Domain\Entities\Language::class)->findBy(['isActive' => true]);
        $translations = new ArrayCollection();
        foreach ($languages as $language) {
            $t = new MenuItemTranslation();
            $t->setLanguage($language);
            $t->setMenuItem($item);
            $t->setName($name . ' ' . $language->getIsoCode());
            $translations[] = $t;
        }
        $item->setTranslations($translations);
        $em->persist($item);
        return $item;
    }

    private function unique(): string
    {
        return bin2hex(random_bytes(3));
    }

    public function test_item_persists_option_groups_choices_description_and_in_stock(): void
    {
        $menu = self::makeMenu($this->em, $this->unique());
        $section = self::makeSection($this->em, $menu, 'Grill');
        $item = self::makeItem($this->em, $section, 'Burger');
        $item->getTranslation('el')->setDescription('Με πατάτες');
        $item->setInStock(false);

        $group = new OptionGroup();
        $group->setTitle('Side');
        $group->setIsRequired(true);
        $group->setMaxChoices(1);
        $group->setPosition(1);
        $group->setMenuItem($item);
        $fries = new Extra('Fries', 0.0, $item, null);
        $fries->setPosition(1);
        $salad = new Extra('Salad', 1.5, $item, null);
        $salad->setPosition(2);
        $group->addChoice($fries);
        $group->addChoice($salad);
        $item->addOptionGroup($group);
        $item->addExtra($fries);
        $item->addExtra($salad);
        $loose = new Extra('Loose extra', 0.5, $item, null);
        $item->addExtra($loose);

        $this->em->flush();
        $id = $item->getId();
        $this->em->clear();

        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertFalse($reloaded->getInStock());
        $this->assertSame('Με πατάτες', $reloaded->getTranslation('el')->getDescription());
        $this->assertCount(1, $reloaded->getOptionGroups());
        $g = $reloaded->getOptionGroups()->first();
        $this->assertSame('Side', $g->getTitle());
        $this->assertTrue($g->getIsRequired());
        $this->assertSame(['Fries', 'Salad'], array_map(fn(Extra $e) => $e->getName(), $g->getChoices()->toArray()));
        $this->assertSame($reloaded, $g->getOwner());
        $this->assertCount(3, $reloaded->getExtras(), 'grouped choices stay visible as extras');
        $this->assertSame(['Loose extra'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
    }

    public function test_section_persists_printers_and_default_groups_and_items_follow_printers(): void
    {
        $menu = self::makeMenu($this->em, $this->unique());
        $section = self::makeSection($this->em, $menu, 'Bar');
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        if ($printers === []) {
            $this->markTestSkipped('Need at least one active printer.');
        }
        $section->setPrinters(new ArrayCollection([$printers[0]]));

        $group = new OptionGroup();
        $group->setTitle('Ice');
        $group->setIsRequired(false);
        $group->setMaxChoices(1);
        $group->setPosition(1);
        $group->setMenuSection($section);
        $choice = new Extra('No ice', 0.0, null, null);
        $group->addChoice($choice);
        $section->addOptionGroup($group);

        $item = self::makeItem($this->em, $section, 'Cola');
        $this->em->flush();
        $sectionId = $section->getId();
        $itemId = $item->getId();
        $this->em->clear();

        $section = $this->em->find(MenuSection::class, $sectionId);
        $this->assertSame([$printers[0]->getId()], array_map(fn($p) => $p->getId(), $section->getPrinters()->toArray()));
        $this->assertSame('Ice', $section->getOptionGroups()->first()->getTitle());
        $this->assertNull($section->getOptionGroups()->first()->getChoices()->first()->getMenuSection());

        $item = $this->em->find(MenuItem::class, $itemId);
        $this->assertTrue($item->getInStock(), 'defaults to in stock');
        $this->assertSame([$printers[0]->getId()], array_map(fn($p) => $p->getId(), $item->getEffectivePrinters()), 'follows the section');
        $item->setPrinters(new ArrayCollection(array_slice($printers, 0, 1)));
        $this->assertCount(1, $item->getEffectivePrinters());
    }

    public function test_default_language_comes_from_settings(): void
    {
        $this->assertSame('el', $this->container->get(DefaultLanguage::class)->code());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuEntitiesTest.php`
Expected: errors (`OptionGroup` not found).

- [ ] **Step 3: Create `OptionGroup`**

`src/Domain/Entities/OptionGroup.php`:
```php
<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** A group of choices (extras) on a menu item, or a default group on a section. */
#[ORM\Entity]
#[ORM\Table(name: 'option_groups')]
class OptionGroup
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'string', name: 'title', length: 128)]
    private string $title;

    #[ORM\Column(type: 'boolean', name: 'is_required')]
    private bool $isRequired = false;

    #[ORM\Column(type: 'integer', name: 'max_choices')]
    private int $maxChoices = 1;

    #[ORM\Column(type: 'integer', name: 'position')]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: MenuItem::class, inversedBy: 'optionGroups')]
    #[ORM\JoinColumn(name: 'menu_item_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MenuItem $menuItem = null;

    #[ORM\ManyToOne(targetEntity: MenuSection::class, inversedBy: 'optionGroups')]
    #[ORM\JoinColumn(name: 'menu_section_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MenuSection $menuSection = null;

    #[ORM\OneToMany(targetEntity: Extra::class, mappedBy: 'optionGroup', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $choices;

    public function __construct()
    {
        $this->choices = new ArrayCollection();
    }

    public function getId(): int { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): void { $this->title = $title; }
    public function getIsRequired(): bool { return $this->isRequired; }
    public function setIsRequired(bool $isRequired): void { $this->isRequired = $isRequired; }
    public function getMaxChoices(): int { return $this->maxChoices; }
    public function setMaxChoices(int $maxChoices): void { $this->maxChoices = $maxChoices; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): void { $this->position = $position; }
    public function getMenuItem(): ?MenuItem { return $this->menuItem; }
    public function setMenuItem(?MenuItem $menuItem): void { $this->menuItem = $menuItem; }
    public function getMenuSection(): ?MenuSection { return $this->menuSection; }
    public function setMenuSection(?MenuSection $menuSection): void { $this->menuSection = $menuSection; }

    /** @return Collection<int, Extra> */
    public function getChoices(): Collection { return $this->choices; }

    public function addChoice(Extra $extra): void
    {
        $extra->setOptionGroup($this);
        $this->choices[] = $extra;
    }

    public function getOwner(): MenuItem|MenuSection
    {
        return $this->menuItem ?? $this->menuSection;
    }
}
```

- [ ] **Step 4: Extend `Extra`**

In `src/Domain/Entities/Extra.php` add after the `$menuSection` property:
```php
    #[ORM\ManyToOne(targetEntity: OptionGroup::class, inversedBy: 'choices')]
    #[ORM\JoinColumn(name: 'option_group_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?OptionGroup $optionGroup = null;

    #[ORM\Column(type: 'integer', name: 'position')]
    private int $position = 0;
```
and the methods:
```php
    public function getOptionGroup(): ?OptionGroup { return $this->optionGroup; }
    public function setOptionGroup(?OptionGroup $optionGroup): void { $this->optionGroup = $optionGroup; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): void { $this->position = $position; }
```

- [ ] **Step 5: Extend `MenuItem`**

In `src/Domain/Entities/MenuItem.php` add properties (next to `$isActive`):
```php
    #[ORM\Column(type: 'boolean', name: 'in_stock')]
    private bool $inStock = true;

    #[ORM\OneToMany(targetEntity: OptionGroup::class, mappedBy: 'menuItem', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $optionGroups;
```
In the constructor add `$this->optionGroups = new ArrayCollection;`. Add methods:
```php
    public function getInStock(): bool { return $this->inStock; }
    public function setInStock(bool $inStock): void { $this->inStock = $inStock; }

    /** @return Collection<int, OptionGroup> */
    public function getOptionGroups(): Collection { return $this->optionGroups; }
    public function setOptionGroups(Collection $optionGroups): void { $this->optionGroups = $optionGroups; }
    public function addOptionGroup(OptionGroup $group): void
    {
        $group->setMenuItem($this);
        $this->optionGroups[] = $group;
    }

    /** Extras that belong to no option group. @return Extra[] */
    public function getUngroupedExtras(): array
    {
        return array_values(array_filter($this->extras->toArray(), fn(Extra $e) => $e->getOptionGroup() === null));
    }

    /** The item's own printers, or the section's when the item has none. @return Printer[] */
    public function getEffectivePrinters(): array
    {
        $own = $this->printers instanceof Collection ? $this->printers->toArray() : (array) $this->printers;
        if ($own !== []) {
            return array_values($own);
        }
        return array_values($this->menuSection->getPrinters()->toArray());
    }
```
Add `use Domain\Entities\OptionGroup;` to the imports.

- [ ] **Step 6: Extend `MenuSection`**

In `src/Domain/Entities/MenuSection.php` add properties:
```php
    #[ORM\ManyToMany(targetEntity: Printer::class)]
    #[ORM\JoinTable(name: 'menu_sections_printers', joinColumns: [new ORM\JoinColumn(name: 'menu_section_id', referencedColumnName: 'id')], inverseJoinColumns: [new ORM\JoinColumn(name: 'printer_id', referencedColumnName: 'id')])]
    private Collection $printers;

    #[ORM\OneToMany(targetEntity: OptionGroup::class, mappedBy: 'menuSection', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $optionGroups;
```
In the constructor add `$this->printers = new ArrayCollection; $this->optionGroups = new ArrayCollection;`. Methods:
```php
    /** @return Collection<int, Printer> */
    public function getPrinters(): Collection { return $this->printers; }
    public function setPrinters(Collection $printers): void { $this->printers = $printers; }

    /** @return Collection<int, OptionGroup> */
    public function getOptionGroups(): Collection { return $this->optionGroups; }
    public function setOptionGroups(Collection $optionGroups): void { $this->optionGroups = $optionGroups; }
    public function addOptionGroup(OptionGroup $group): void
    {
        $group->setMenuSection($this);
        $this->optionGroups[] = $group;
    }
```
Add `use Domain\Entities\OptionGroup; use Domain\Entities\Printer;` to the imports.

- [ ] **Step 7: Extend `MenuItemTranslation`, add `DefaultLanguage`, settings and DI**

`MenuItemTranslation.php`: add
```php
    #[ORM\Column(type: 'text', name: 'description', nullable: true)]
    private ?string $description = null;

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): void { $this->description = $description; }
```

`src/Domain/Services/DefaultLanguage.php`:
```php
<?php

declare(strict_types=1);

namespace Domain\Services;

/** The language whose name is mandatory on items and sections (settings['defaultLanguage']). */
final class DefaultLanguage
{
    public function __construct(private string $code)
    {
    }

    public function code(): string
    {
        return $this->code;
    }
}
```

`app/settings.php`: after `'appMode' => $_ENV['APP_MODE']` add `, 'defaultLanguage' => $_ENV['DEFAULT_LANGUAGE'] ?? 'el'`.

`app/dependencies.php`: add `use Domain\Services\DefaultLanguage;` and the definition
```php
        DefaultLanguage::class => function (ContainerInterface $c) {
            return new DefaultLanguage((string) ($c->get('settings')['defaultLanguage'] ?? 'el'));
        },
```

- [ ] **Step 8: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuEntitiesTest.php && ddev exec vendor/bin/phpunit`
Expected: 3 new tests green (one may skip without printers); whole suite green.

- [ ] **Step 9: Commit**

```bash
git add src/Domain/Entities/OptionGroup.php src/Domain/Entities/Extra.php src/Domain/Entities/MenuItem.php src/Domain/Entities/MenuSection.php src/Domain/Entities/MenuItemTranslation.php src/Domain/Services/DefaultLanguage.php app/settings.php app/dependencies.php tests/Functional/MenuEntitiesTest.php
git commit -m "feat(menus): OptionGroup entity, extras as choices, descriptions, section printers, in-stock

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 3: GraphQL exposure

**Files:**
- Create: `src/Application/GraphQl/Types/OptionGroupType.php`, `tests/Functional/GraphQlMenuFieldsTest.php`
- Modify: `src/Application/GraphQl/Types/Types.php`, `MenuItemType.php`, `MenuSectionType.php`, `MenuItemTranslationType.php`

**Interfaces:**
- Consumes: entity getters from Task 2 (`FieldResolver` calls `get<FieldName>()`).
- Produces: GraphQL fields `MenuItem.inStock`, `MenuItem.optionGroups`, `MenuItem.effectivePrinters`, `MenuSection.printers`, `MenuSection.optionGroups`, `MenuItemTranslation.description`, type `OptionGroup {id,title,isRequired,maxChoices,position,choices:[Extra]}`.

- [ ] **Step 1: Write the failing test**

`tests/Functional/GraphQlMenuFieldsTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;
use Domain\Repositories\PrintersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class GraphQlMenuFieldsTest extends DatabaseTestCase
{
    public function test_menu_item_exposes_groups_in_stock_description_and_effective_printers(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'GQL');
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        if ($printers === []) {
            $this->markTestSkipped('Need an active printer.');
        }
        $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection([$printers[0]]));
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Souvlaki');
        $item->getTranslation('en')->setDescription('Pork, pita');
        $item->setInStock(false);
        $group = new OptionGroup();
        $group->setTitle('Sauce');
        $group->setMaxChoices(2);
        $group->setPosition(1);
        $choice = new Extra('Tzatziki', 0.5, $item, null);
        $group->addChoice($choice);
        $item->addOptionGroup($group);
        $item->addExtra($choice);
        $this->em->flush();

        $query = '{ menuSections(menu: "' . $menu->getName() . '") { id printers { id } optionGroups { title }
            activeMenuItems { id inStock translations { language description } effectivePrinters { id }
              optionGroups { title isRequired maxChoices position choices { name price } } } } }';
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $query, null, $this->container)->toArray();

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $sectionData = $result['data']['menuSections'][0];
        $this->assertSame([(string) $printers[0]->getId()], array_column($sectionData['printers'], 'id'));
        $itemData = $sectionData['activeMenuItems'][0];
        $this->assertFalse($itemData['inStock']);
        $this->assertSame([(string) $printers[0]->getId()], array_column($itemData['effectivePrinters'], 'id'));
        $en = array_values(array_filter($itemData['translations'], fn($t) => $t['language'] === 'en'))[0];
        $this->assertSame('Pork, pita', $en['description']);
        $this->assertSame([['title' => 'Sauce', 'isRequired' => false, 'maxChoices' => 2, 'position' => 1, 'choices' => [['name' => 'Tzatziki', 'price' => 0.5]]]], $itemData['optionGroups']);
    }
}
```
`menuSections(menu: String!)` looks the menu up by name and returns its active sections ordered by position (`src/Application/GraphQl/Types/AdminQueryType.php`); the test menu has one section.

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/GraphQlMenuFieldsTest.php`
Expected: GraphQL errors about unknown fields.

- [ ] **Step 3: Implement**

`src/Application/GraphQl/Types/OptionGroupType.php`:
```php
<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class OptionGroupType extends ObjectType
{
    public function __construct()
    {
        parent::__construct([
            'name' => 'OptionGroup',
            'fields' => function () {
                return [
                    'id' => Type::id(),
                    'title' => Type::string(),
                    'isRequired' => Type::boolean(),
                    'maxChoices' => Type::int(),
                    'position' => Type::int(),
                    'choices' => Type::listOf(Types::extra()),
                ];
            },
            'resolveField' => function ($object, $args, $context, $info) {
                return (new FieldResolver)($object, $args, $context, $info);
            },
        ]);
    }
}
```
`Types.php`: add
```php
    public static function optionGroup()
    {
        return static::get(OptionGroupType::class);
    }
```
`MenuItemType.php` fields: add `'inStock' => Type::boolean()`, `'optionGroups' => Type::listOf(Types::optionGroup())`, `'effectivePrinters' => Type::listOf(Types::printer())`.
`MenuSectionType.php` fields: add `'printers' => Type::listOf(Types::printer())`, `'optionGroups' => Type::listOf(Types::optionGroup())`.
`MenuItemTranslationType.php` fields: add `'description' => Type::string()`.

`FieldResolver` returns Doctrine collections for `optionGroups`, `choices`, `printers`; graphql-php iterates `Traversable`, so no conversion is needed (existing `extras` works the same way).

- [ ] **Step 4: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/GraphQlMenuFieldsTest.php && ddev exec vendor/bin/phpunit --testsuite functional`
Expected: green.

- [ ] **Step 5: Commit**

```bash
git add src/Application/GraphQl/Types/OptionGroupType.php src/Application/GraphQl/Types/Types.php src/Application/GraphQl/Types/MenuItemType.php src/Application/GraphQl/Types/MenuSectionType.php src/Application/GraphQl/Types/MenuItemTranslationType.php tests/Functional/GraphQlMenuFieldsTest.php
git commit -m "feat(graphql): expose option groups, in-stock, descriptions, section and effective printers

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 4: Input parsers (pure, unit-tested)

**Files:**
- Create: `src/Application/Actions/Admin/Api/Menus/Input/OptionGroupsInput.php`, `TranslationsInput.php`, `SectionInput.php`, `ItemInput.php` (same folder), `tests/Unit/MenuInputsTest.php`

**Interfaces:**
- Produces (all static, pure, no DB):
  - `OptionGroupsInput::parse(mixed $raw): array{groups: list<array{title:string,isRequired:bool,maxChoices:int,choices:list<array{name:string,price:float}>}>, error: ?string}`
  - `TranslationsInput::parse(mixed $raw, array $activeCodes, string $defaultCode, bool $requireDefault, bool $withDescription): array{translations: array<string, array{name:string, description:?string}>, errors: array<string,string>}` — keys are only the codes present in `$raw`.
  - `SectionInput::parse(array $body, array $activeCodes, string $defaultCode, bool $create): array{data: array, errors: array<string,string>}` with data keys among `translations`, `printerIds` (list<int>), `optionGroups`, `isActive`.
  - `ItemInput::parse(array $body, array $activeCodes, string $defaultCode, bool $create): array{data: array, errors: array<string,string>}` with data keys among `translations`, `price` (float), `priceUnit` (`Domain\Enums\PriceUnit`), `isActive`, `inStock`, `isDrink`, `trackAvailableQuantity`, `availableQuantity` (?int), `barcode` (?string), `fiscalDepartment` (?int), `printerIds`, `optionGroups`, `sectionId` (int).
- Messages (Greek) are the exact strings in the code below; tests assert on keys, not texts.

- [ ] **Step 1: Write the failing tests**

`tests/Unit/MenuInputsTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\Input\OptionGroupsInput;
use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\Input\TranslationsInput;
use Domain\Enums\PriceUnit;
use PHPUnit\Framework\TestCase;

final class MenuInputsTest extends TestCase
{
    private const CODES = ['el', 'en'];

    public function test_option_groups_normalise_and_cap_max_choices(): void
    {
        $r = OptionGroupsInput::parse([
            ['title' => ' Side ', 'isRequired' => true, 'maxChoices' => 5, 'choices' => [['name' => ' Fries ', 'price' => 0], ['name' => 'Salad', 'price' => '1.5'], ['name' => '   ', 'price' => 9]]],
        ]);
        $this->assertNull($r['error']);
        $this->assertSame([['title' => 'Side', 'isRequired' => true, 'maxChoices' => 2, 'choices' => [['name' => 'Fries', 'price' => 0.0], ['name' => 'Salad', 'price' => 1.5]]]], $r['groups']);
    }

    public function test_option_groups_reject_bad_shapes(): void
    {
        $this->assertNotNull(OptionGroupsInput::parse('nope')['error']);
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => []]])['error'], 'group without choices');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => '', 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'empty title');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 0, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices < 1');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 11, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices > 10');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => -1]]]])['error'], 'negative price');
        $this->assertSame([], OptionGroupsInput::parse([])['groups']);
    }

    public function test_translations_require_default_name_and_allow_clearing_others(): void
    {
        $r = TranslationsInput::parse(['el' => ['name' => ' Σουβλάκι ', 'description' => ' Χοιρινό '], 'en' => ['name' => '', 'description' => '']], self::CODES, 'el', true, true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['el' => ['name' => 'Σουβλάκι', 'description' => 'Χοιρινό'], 'en' => ['name' => '', 'description' => null]], $r['translations']);

        $missing = TranslationsInput::parse(['en' => ['name' => 'Souvlaki']], self::CODES, 'el', true, false);
        $this->assertArrayHasKey('name', $missing['errors']);

        $partial = TranslationsInput::parse(['en' => ['name' => 'Souvlaki']], self::CODES, 'el', false, false);
        $this->assertSame([], $partial['errors']);
        $this->assertSame(['en' => ['name' => 'Souvlaki', 'description' => null]], $partial['translations']);

        $emptyDefault = TranslationsInput::parse(['el' => ['name' => '  ']], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('name', $emptyDefault['errors'], 'default language can never be emptied');

        $unknown = TranslationsInput::parse(['de' => ['name' => 'x']], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('translations', $unknown['errors']);

        $long = TranslationsInput::parse(['el' => ['name' => str_repeat('α', 129)]], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('name', $long['errors']);
    }

    public function test_item_input_create_requires_price_and_default_name(): void
    {
        $r = ItemInput::parse(['translations' => ['el' => ['name' => 'Μπύρα']], 'price' => '4.50', 'priceUnit' => 'item', 'printerIds' => ['3', 4]], self::CODES, 'el', true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(4.5, $r['data']['price']);
        $this->assertSame(PriceUnit::item, $r['data']['priceUnit']);
        $this->assertSame([3, 4], $r['data']['printerIds']);
        $this->assertTrue($r['data']['isActive']);
        $this->assertTrue($r['data']['inStock']);
        $this->assertFalse($r['data']['isDrink']);
        $this->assertArrayNotHasKey('optionGroups', $r['data'], 'absent groups mean "use the section defaults"');

        $bad = ItemInput::parse(['translations' => ['en' => ['name' => 'Beer']], 'price' => -1, 'priceUnit' => 'ton', 'availableQuantity' => -3, 'fiscalDepartment' => 'x', 'barcode' => str_repeat('1', 65)], self::CODES, 'el', true);
        foreach (['name', 'price', 'priceUnit', 'availableQuantity', 'fiscalDepartment', 'barcode'] as $field) {
            $this->assertArrayHasKey($field, $bad['errors'], $field);
        }
    }

    public function test_item_input_update_is_partial(): void
    {
        $r = ItemInput::parse(['inStock' => false, 'optionGroups' => [], 'sectionId' => '12'], self::CODES, 'el', false);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['inStock' => false, 'optionGroups' => [], 'sectionId' => 12], $r['data']);
    }

    public function test_section_input(): void
    {
        $r = SectionInput::parse(['translations' => ['el' => ['name' => 'Ψητά']], 'printerIds' => [1], 'optionGroups' => [['title' => 'Sauce', 'choices' => [['name' => 'BBQ', 'price' => 0]]]]], self::CODES, 'el', true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['el' => ['name' => 'Ψητά', 'description' => null]], $r['data']['translations']);
        $this->assertSame([1], $r['data']['printerIds']);
        $this->assertSame('Sauce', $r['data']['optionGroups'][0]['title']);
        $this->assertSame(1, $r['data']['optionGroups'][0]['maxChoices']);
        $this->assertFalse($r['data']['optionGroups'][0]['isRequired']);

        $bad = SectionInput::parse(['printerIds' => 'x'], self::CODES, 'el', true);
        $this->assertArrayHasKey('name', $bad['errors']);
        $this->assertArrayHasKey('printerIds', $bad['errors']);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Unit/MenuInputsTest.php`
Expected: classes not found.

- [ ] **Step 3: Implement the parsers**

`src/Application/Actions/Admin/Api/Menus/Input/OptionGroupsInput.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class OptionGroupsInput
{
    public const MAX_CHOICES = 10;

    /** @return array{groups: list<array>, error: ?string} */
    public static function parse(mixed $raw): array
    {
        if (!is_array($raw)) {
            return ['groups' => [], 'error' => 'Αναμενόταν λίστα ομάδων επιλογών'];
        }
        $groups = [];
        foreach (array_values($raw) as $i => $g) {
            if (!is_array($g)) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα %d δεν είναι έγκυρη', $i + 1)];
            }
            $title = trim((string) ($g['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 128) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα %d χρειάζεται όνομα (έως 128 χαρακτήρες)', $i + 1)];
            }
            $choices = [];
            foreach (is_array($g['choices'] ?? null) ? $g['choices'] : [] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $name = trim((string) ($c['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                if (mb_strlen($name) > 128) {
                    return ['groups' => [], 'error' => sprintf('Η επιλογή «%s» είναι πολύ μεγάλη', mb_substr($name, 0, 20))];
                }
                $price = $c['price'] ?? 0;
                if (!is_numeric($price) || (float) $price < 0) {
                    return ['groups' => [], 'error' => sprintf('Η επιλογή «%s» έχει μη έγκυρη τιμή', $name)];
                }
                $choices[] = ['name' => $name, 'price' => round((float) $price, 2)];
            }
            if ($choices === []) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα «%s» χρειάζεται τουλάχιστον μία επιλογή', $title)];
            }
            $max = $g['maxChoices'] ?? 1;
            if (!is_numeric($max) || (int) $max < 1 || (int) $max > self::MAX_CHOICES) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα «%s»: οι μέγιστες επιλογές πρέπει να είναι 1–%d', $title, self::MAX_CHOICES)];
            }
            $groups[] = [
                'title' => $title,
                'isRequired' => filter_var($g['isRequired'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'maxChoices' => min((int) $max, count($choices)),
                'choices' => $choices,
            ];
        }
        return ['groups' => $groups, 'error' => null];
    }
}
```

`TranslationsInput.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class TranslationsInput
{
    public const NAME_MAX = 128;
    public const DESCRIPTION_MAX = 500;

    /** @return array{translations: array<string, array{name:string, description:?string}>, errors: array<string,string>} */
    public static function parse(mixed $raw, array $activeCodes, string $defaultCode, bool $requireDefault, bool $withDescription): array
    {
        $errors = [];
        $out = [];
        if ($raw === null && !$requireDefault) {
            return ['translations' => [], 'errors' => []];
        }
        if (!is_array($raw)) {
            return ['translations' => [], 'errors' => ['translations' => 'Αναμενόταν μεταφράσεις ανά γλώσσα']];
        }
        foreach ($raw as $code => $t) {
            if (!in_array($code, $activeCodes, true)) {
                $errors['translations'] = sprintf('Άγνωστη γλώσσα «%s»', (string) $code);
                continue;
            }
            $t = is_array($t) ? $t : [];
            $name = trim((string) ($t['name'] ?? ''));
            $description = $withDescription ? trim((string) ($t['description'] ?? '')) : '';
            if (mb_strlen($name) > self::NAME_MAX) {
                $errors[$code === $defaultCode ? 'name' : 'translations'] = sprintf('Το όνομα (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $code, self::NAME_MAX);
            }
            if (mb_strlen($description) > self::DESCRIPTION_MAX) {
                $errors['translations'] = sprintf('Η περιγραφή (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $code, self::DESCRIPTION_MAX);
            }
            if ($code === $defaultCode && $name === '') {
                $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
            }
            $out[$code] = ['name' => $name, 'description' => $withDescription && $description !== '' ? $description : null];
        }
        if ($requireDefault && !isset($out[$defaultCode])) {
            $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
        }
        return ['translations' => $out, 'errors' => $errors];
    }
}
```

`SectionInput.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class SectionInput
{
    /** @return array{data: array, errors: array<string,string>} */
    public static function parse(array $body, array $activeCodes, string $defaultCode, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('translations', $body)) {
            $t = TranslationsInput::parse($body['translations'] ?? null, $activeCodes, $defaultCode, $create, false);
            $errors += $t['errors'];
            $data['translations'] = $t['translations'];
        }
        if (array_key_exists('printerIds', $body)) {
            $ids = IdList::parse($body['printerIds']);
            if ($ids === null) {
                $errors['printerIds'] = 'Αναμενόταν λίστα εκτυπωτών';
            } else {
                $data['printerIds'] = $ids;
            }
        }
        if (array_key_exists('optionGroups', $body)) {
            $g = OptionGroupsInput::parse($body['optionGroups']);
            if ($g['error'] !== null) {
                $errors['optionGroups'] = $g['error'];
            } else {
                $data['optionGroups'] = $g['groups'];
            }
        }
        if (array_key_exists('isActive', $body)) {
            $data['isActive'] = filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN);
        }
        return ['data' => $data, 'errors' => $errors];
    }
}
```

`IdList.php` (same folder, used by both inputs and the bulk endpoints):
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class IdList
{
    /** Distinct positive ints from a JSON list of ints or digit strings; null when the shape is wrong. @return ?list<int> */
    public static function parse(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_int($v) && $v > 0) {
                $out[] = $v;
            } elseif (is_string($v) && ctype_digit($v) && (int) $v > 0) {
                $out[] = (int) $v;
            } else {
                return null;
            }
        }
        return array_values(array_unique($out));
    }
}
```

`ItemInput.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

use Domain\Enums\PriceUnit;

final class ItemInput
{
    /** @return array{data: array, errors: array<string,string>} */
    public static function parse(array $body, array $activeCodes, string $defaultCode, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('translations', $body)) {
            $t = TranslationsInput::parse($body['translations'] ?? null, $activeCodes, $defaultCode, $create, true);
            $errors += $t['errors'];
            $data['translations'] = $t['translations'];
        }
        if ($create || array_key_exists('price', $body)) {
            $price = $body['price'] ?? null;
            if (!is_numeric($price) || (float) $price < 0) {
                $errors['price'] = 'Δώστε μια τιμή (0 ή μεγαλύτερη)';
            } else {
                $data['price'] = round((float) $price, 2);
            }
        }
        if ($create || array_key_exists('priceUnit', $body)) {
            $unit = PriceUnit::tryFrom((string) ($body['priceUnit'] ?? 'item'));
            if ($unit === null) {
                $errors['priceUnit'] = 'Μη έγκυρη μονάδα τιμής';
            } else {
                $data['priceUnit'] = $unit;
            }
        }
        foreach (['isActive' => true, 'inStock' => true, 'isDrink' => false, 'trackAvailableQuantity' => false] as $flag => $default) {
            if (array_key_exists($flag, $body)) {
                $data[$flag] = filter_var($body[$flag], FILTER_VALIDATE_BOOLEAN);
            } elseif ($create) {
                $data[$flag] = $default;
            }
        }
        if (array_key_exists('availableQuantity', $body)) {
            $q = $body['availableQuantity'];
            if ($q === null || $q === '') {
                $data['availableQuantity'] = null;
            } elseif (!is_numeric($q) || (int) $q < 0) {
                $errors['availableQuantity'] = 'Η ποσότητα πρέπει να είναι 0 ή μεγαλύτερη';
            } else {
                $data['availableQuantity'] = (int) $q;
            }
        }
        if (array_key_exists('barcode', $body)) {
            $b = $body['barcode'] === null ? null : trim((string) $body['barcode']);
            if ($b !== null && mb_strlen($b) > 64) {
                $errors['barcode'] = 'Το barcode δεν μπορεί να ξεπερνά τους 64 χαρακτήρες';
            } else {
                $data['barcode'] = $b === '' ? null : $b;
            }
        }
        if (array_key_exists('fiscalDepartment', $body)) {
            $f = $body['fiscalDepartment'];
            if ($f === null || $f === '') {
                $data['fiscalDepartment'] = null;
            } elseif (!is_numeric($f)) {
                $errors['fiscalDepartment'] = 'Το τμήμα ΦΤΜ πρέπει να είναι αριθμός';
            } else {
                $data['fiscalDepartment'] = (int) $f;
            }
        }
        if (array_key_exists('printerIds', $body)) {
            $ids = IdList::parse($body['printerIds']);
            if ($ids === null) {
                $errors['printerIds'] = 'Αναμενόταν λίστα εκτυπωτών';
            } else {
                $data['printerIds'] = $ids;
            }
        }
        if (array_key_exists('optionGroups', $body)) {
            $g = OptionGroupsInput::parse($body['optionGroups']);
            if ($g['error'] !== null) {
                $errors['optionGroups'] = $g['error'];
            } else {
                $data['optionGroups'] = $g['groups'];
            }
        }
        if (array_key_exists('sectionId', $body)) {
            $s = $body['sectionId'];
            if (is_int($s) && $s > 0) {
                $data['sectionId'] = $s;
            } elseif (is_string($s) && ctype_digit($s)) {
                $data['sectionId'] = (int) $s;
            } else {
                $errors['sectionId'] = 'Μη έγκυρη κατηγορία';
            }
        }
        return ['data' => $data, 'errors' => $errors];
    }
}
```

- [ ] **Step 4: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Unit/MenuInputsTest.php`
Expected: 6 tests green.

- [ ] **Step 5: Commit**

```bash
git add src/Application/Actions/Admin/Api/Menus/Input tests/Unit/MenuInputsTest.php
git commit -m "feat(menus): pure input parsers for sections, items, translations and option groups

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 5: Serializers

**Files:**
- Create: `src/Application/Serializers/LanguageSerializer.php`, `PrinterRefSerializer.php`, `OptionGroupSerializer.php`, `MenuSectionSerializer.php`, `MenuItemSerializer.php`, `MenuSerializer.php` (all in `src/Application/Serializers/`), `tests/Functional/MenuSerializersTest.php`

**Interfaces:**
- Produces:
  - `LanguageSerializer::toArray(Language): array{id,code,name}`, `::collection(array)`.
  - `PrinterRefSerializer::toArray(Printer): array{id,name}`, `::collection(iterable)`.
  - `OptionGroupSerializer::toArray(OptionGroup): array{id,title,isRequired,maxChoices,position,choices:list<array{id,name,price,position}>}`, `::collection(iterable)`.
  - `MenuSectionSerializer::toArray(MenuSection, Language[] $languages): array` (spec `Section`).
  - `MenuItemSerializer::toArray(MenuItem, Language[] $languages): array` (spec `Item`).
  - `MenuSerializer::summary(Menu): array` (spec `MenuSummary`), `MenuSerializer::detail(Menu, Language[] $languages): array` (spec `Menu`, sections by position then id, items by section position, item position, id).

- [ ] **Step 1: Write the failing test**

`tests/Functional/MenuSerializersTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSectionSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Tests\Support\DatabaseTestCase;

final class MenuSerializersTest extends DatabaseTestCase
{
    public function test_item_section_and_menu_shapes(): void
    {
        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
        $codes = array_map(fn($l) => $l->getIsoCode(), $languages);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $second = MenuEntitiesTest::makeSection($this->em, $menu, 'Second', 2);
        $first = MenuEntitiesTest::makeSection($this->em, $menu, 'First', 1);
        $b = MenuEntitiesTest::makeItem($this->em, $first, 'B', 2.0, 2);
        $a = MenuEntitiesTest::makeItem($this->em, $first, 'A', 1.0, 1);
        $a->getTranslation('el')->setDescription('Περιγραφή');
        $a->setInStock(false);
        $group = new OptionGroup();
        $group->setTitle('G');
        $group->setPosition(1);
        $choice = new Extra('C', 0.0, $a, null);
        $choice->setPosition(1);
        $group->addChoice($choice);
        $a->addOptionGroup($group);
        $a->addExtra($choice);
        $a->addExtra(new Extra('Ungrouped', 1.0, $a, null));
        $this->em->flush();

        $item = MenuItemSerializer::toArray($a, $languages);
        $this->assertSame(['id', 'sectionId', 'position', 'price', 'priceUnit', 'isActive', 'inStock', 'isArchived', 'barcode', 'fiscalDepartment', 'isDrink', 'trackAvailableQuantity', 'availableQuantity', 'translations', 'printerIds', 'optionGroups'], array_keys($item));
        $this->assertSame($first->getId(), $item['sectionId']);
        $this->assertSame(1.0, $item['price']);
        $this->assertSame('item', $item['priceUnit']);
        $this->assertFalse($item['inStock']);
        $this->assertSame($codes, array_keys($item['translations']));
        $this->assertSame(['name' => 'A el', 'description' => 'Περιγραφή'], $item['translations']['el']);
        $this->assertSame(['name' => 'A en', 'description' => ''], $item['translations']['en']);
        $this->assertSame([], $item['printerIds']);
        $this->assertSame([['id' => $group->getId(), 'title' => 'G', 'isRequired' => false, 'maxChoices' => 1, 'position' => 1, 'choices' => [['id' => $choice->getId(), 'name' => 'C', 'price' => 0.0, 'position' => 1]]]], $item['optionGroups'], 'ungrouped extras are not serialized');

        $section = MenuSectionSerializer::toArray($first, $languages);
        $this->assertSame(['id', 'menuId', 'position', 'isActive', 'translations', 'printerIds', 'optionGroups', 'itemCount'], array_keys($section));
        $this->assertSame(['name' => 'First el'], $section['translations']['el']);
        $this->assertSame(2, $section['itemCount']);

        $summary = MenuSerializer::summary($menu);
        $this->assertSame(['id' => $menu->getId(), 'name' => $menu->getName(), 'menuType' => 'a_la_carte', 'isActive' => true, 'sectionCount' => 2, 'itemCount' => 2], $summary);

        $detail = MenuSerializer::detail($menu, $languages);
        $this->assertSame([$first->getId(), $second->getId()], array_column($detail['sections'], 'id'), 'sections by position');
        $this->assertSame([$a->getId(), $b->getId()], array_column($detail['items'], 'id'), 'items by section then position');
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuSerializersTest.php`
Expected: classes not found.

- [ ] **Step 3: Implement**

`LanguageSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;

final class LanguageSerializer
{
    public static function toArray(Language $language): array
    {
        return ['id' => $language->getId(), 'code' => $language->getIsoCode(), 'name' => $language->getName()];
    }

    /** @param Language[] $languages */
    public static function collection(array $languages): array
    {
        return array_map([self::class, 'toArray'], array_values($languages));
    }
}
```

`PrinterRefSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Printer;

final class PrinterRefSerializer
{
    public static function toArray(Printer $printer): array
    {
        return ['id' => $printer->getId(), 'name' => $printer->getName()];
    }

    public static function collection(iterable $printers): array
    {
        $out = [];
        foreach ($printers as $printer) {
            $out[] = self::toArray($printer);
        }
        return $out;
    }
}
```

`OptionGroupSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;

final class OptionGroupSerializer
{
    public static function toArray(OptionGroup $group): array
    {
        $choices = [];
        foreach ($group->getChoices() as $choice) {
            /** @var Extra $choice */
            $choices[] = ['id' => $choice->getId(), 'name' => $choice->getName(), 'price' => (float) $choice->getPrice(), 'position' => $choice->getPosition()];
        }
        return [
            'id' => $group->getId(),
            'title' => $group->getTitle(),
            'isRequired' => $group->getIsRequired(),
            'maxChoices' => $group->getMaxChoices(),
            'position' => $group->getPosition(),
            'choices' => $choices,
        ];
    }

    public static function collection(iterable $groups): array
    {
        $out = [];
        foreach ($groups as $group) {
            $out[] = self::toArray($group);
        }
        return $out;
    }
}
```

`MenuSectionSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuSection;

final class MenuSectionSerializer
{
    /** @param Language[] $languages active languages, in display order */
    public static function toArray(MenuSection $section, array $languages): array
    {
        $translations = [];
        foreach ($languages as $language) {
            $t = $section->getTranslation($language->getIsoCode());
            $translations[$language->getIsoCode()] = ['name' => $t ? $t->getName() : ''];
        }
        $printerIds = [];
        foreach ($section->getPrinters() as $printer) {
            $printerIds[] = $printer->getId();
        }
        return [
            'id' => $section->getId(),
            'menuId' => $section->getMenu()->getId(),
            'position' => $section->getPosition(),
            'isActive' => $section->getIsActive(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'optionGroups' => OptionGroupSerializer::collection($section->getOptionGroups()),
            'itemCount' => $section->getMenuItems()->count(),
        ];
    }
}
```

`MenuItemSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuItem;

final class MenuItemSerializer
{
    /** @param Language[] $languages active languages, in display order */
    public static function toArray(MenuItem $item, array $languages): array
    {
        $translations = [];
        foreach ($languages as $language) {
            $t = $item->getTranslation($language->getIsoCode());
            $translations[$language->getIsoCode()] = ['name' => $t ? $t->getName() : '', 'description' => $t ? ($t->getDescription() ?? '') : ''];
        }
        $printerIds = [];
        foreach ($item->getPrinters() as $printer) {
            $printerIds[] = $printer->getId();
        }
        return [
            'id' => $item->getId(),
            'sectionId' => $item->getMenuSection()->getId(),
            'position' => (int) $item->getPosition(),
            'price' => (float) $item->getPrice(),
            'priceUnit' => $item->getPriceUnit(),
            'isActive' => $item->getIsActive(),
            'inStock' => $item->getInStock(),
            'isArchived' => $item->getIsArchived(),
            'barcode' => $item->getBarcode(),
            'fiscalDepartment' => $item->getFiscalDepartment(),
            'isDrink' => $item->getIsDrink(),
            'trackAvailableQuantity' => $item->getTrackAvailableQuantity(),
            'availableQuantity' => $item->getAvailableQuantity(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'optionGroups' => OptionGroupSerializer::collection($item->getOptionGroups()),
        ];
    }
}
```
(`MenuItem::getPriceUnit()` already returns the enum's string value.)

`MenuSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;

final class MenuSerializer
{
    public static function summary(Menu $menu): array
    {
        $items = 0;
        foreach ($menu->getMenuSections() as $section) {
            $items += $section->getMenuItems()->count();
        }
        return [
            'id' => $menu->getId(),
            'name' => $menu->getName(),
            'menuType' => $menu->getMenuType(),
            'isActive' => $menu->getIsActive(),
            'sectionCount' => $menu->getMenuSections()->count(),
            'itemCount' => $items,
        ];
    }

    /** @param Language[] $languages */
    public static function detail(Menu $menu, array $languages): array
    {
        $sections = self::sortedSections($menu);
        $items = [];
        foreach ($sections as $section) {
            foreach (self::sortedItems($section) as $item) {
                $items[] = MenuItemSerializer::toArray($item, $languages);
            }
        }
        return [
            'id' => $menu->getId(),
            'name' => $menu->getName(),
            'menuType' => $menu->getMenuType(),
            'isActive' => $menu->getIsActive(),
            'sections' => array_map(fn(MenuSection $s) => MenuSectionSerializer::toArray($s, $languages), $sections),
            'items' => $items,
        ];
    }

    /** @return MenuSection[] */
    public static function sortedSections(Menu $menu): array
    {
        $sections = $menu->getMenuSections()->toArray();
        usort($sections, fn(MenuSection $a, MenuSection $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        return array_values($sections);
    }

    /** @return MenuItem[] */
    public static function sortedItems(MenuSection $section): array
    {
        $items = $section->getMenuItems()->toArray();
        usort($items, fn(MenuItem $a, MenuItem $b) => [(int) $a->getPosition(), $a->getId()] <=> [(int) $b->getPosition(), $b->getId()]);
        return array_values($items);
    }
}
```

- [ ] **Step 4: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuSerializersTest.php`
Expected: green. If `getMenuType()` returns the enum rather than its value, use `$menu->getMenuType()->value` in both places and note it in the report.

- [ ] **Step 5: Commit**

```bash
git add src/Application/Serializers/LanguageSerializer.php src/Application/Serializers/PrinterRefSerializer.php src/Application/Serializers/OptionGroupSerializer.php src/Application/Serializers/MenuSectionSerializer.php src/Application/Serializers/MenuItemSerializer.php src/Application/Serializers/MenuSerializer.php tests/Functional/MenuSerializersTest.php
git commit -m "feat(menus): serializers for menus, sections, items, option groups, languages and printers

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 6: Translation and option-group writers; clone services copy everything

**Files:**
- Create: `src/Domain/Services/TranslationWriter.php`, `src/Domain/Services/OptionGroupWriter.php`, `tests/Functional/MenuWritersTest.php`
- Modify: `src/Domain/Services/CloneMenuItem.php`, `src/Domain/Services/CloneMenuSection.php`

**Interfaces:**
- Produces:
  - `TranslationWriter::applyToItem(MenuItem $item, array $translations, array $languages): void` and `applyToSection(MenuSection $section, array $translations, array $languages): void` — `$translations` is `array<code, array{name:string, description:?string}>` as parsed by Task 4 (only the codes present are touched; empty name + null description deletes the row); `$languages` is the active `Language[]`.
  - `OptionGroupWriter::replaceOnItem(MenuItem $item, array $groups): void`, `replaceOnSection(MenuSection $section, array $groups): void` — `$groups` as parsed by `OptionGroupsInput`; `cloneGroupsTo(iterable $sourceGroups, MenuItem|MenuSection $target): void`.
  - `CloneMenuSection::__invoke(MenuSection $section, Menu $targetMenu, bool $withItems = true): MenuSection`.
- Choice ownership rule (Global Constraints): item-group choices get `menuItem = $item` and are added to `$item->getExtras()`; section default-group choices get no owner, except when cloning a migrated section group whose choice has `menuSection` set, in which case the clone keeps `menuSection = $target` and is added to `$target->getExtras()`.

- [ ] **Step 1: Write the failing tests**

`tests/Functional/MenuWritersTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Domain\Services\CloneMenuItem;
use Domain\Services\CloneMenuSection;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;
use Tests\Support\DatabaseTestCase;

final class MenuWritersTest extends DatabaseTestCase
{
    private function languages(): array
    {
        return $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
    }

    private function itemWithGroupAndLoose(): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'W');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Item');
        $group = new OptionGroup();
        $group->setTitle('Old');
        $group->setPosition(1);
        $c = new Extra('Old choice', 0.0, $item, null);
        $group->addChoice($c);
        $item->addOptionGroup($group);
        $item->addExtra($c);
        $item->addExtra(new Extra('Loose', 1.0, $item, null));
        $this->em->flush();
        return $item;
    }

    public function test_replace_on_item_keeps_ungrouped_extras_and_in_memory_collection(): void
    {
        $item = $this->itemWithGroupAndLoose();
        (new OptionGroupWriter())->replaceOnItem($item, [
            ['title' => 'Size', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'S', 'price' => 0.0], ['name' => 'L', 'price' => 1.0]]],
        ]);
        $this->em->flush();

        $names = array_map(fn(Extra $e) => $e->getName(), $item->getExtras()->toArray());
        sort($names);
        $this->assertSame(['L', 'Loose', 'S'], $names, 'in-memory extras updated within the request');

        $id = $item->getId();
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertCount(1, $reloaded->getOptionGroups());
        $this->assertSame('Size', $reloaded->getOptionGroups()->first()->getTitle());
        $this->assertSame(['S', 'L'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getOptionGroups()->first()->getChoices()->toArray()));
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
        $this->assertCount(3, $reloaded->getExtras());
        $this->assertSame($reloaded, $reloaded->getOptionGroups()->first()->getChoices()->first()->getMenuItem());
    }

    public function test_translation_writer_omits_untouched_and_deletes_emptied(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $languages = $this->languages();
        (new TranslationWriter())->applyToItem($item, ['el' => ['name' => 'Νέο', 'description' => 'Περ.']], $languages);
        $this->em->flush();
        $this->assertSame('Νέο', $item->getTranslation('el')->getName());
        $this->assertSame('Περ.', $item->getTranslation('el')->getDescription());
        $this->assertSame('Item en', $item->getTranslation('en')->getName(), 'omitted language untouched');

        (new TranslationWriter())->applyToItem($item, ['en' => ['name' => '', 'description' => null]], $languages);
        $this->em->flush();
        $id = $item->getId();
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertNull($reloaded->getTranslation('en'), 'emptied language row deleted');
        $this->assertSame('Νέο', $reloaded->getTranslation('el')->getName());
    }

    public function test_clone_item_copies_groups_description_stock_without_duplicating_extras(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $item->getTranslation('el')->setDescription('Δ');
        $item->setInStock(false);
        $this->em->flush();

        $clone = (new CloneMenuItem())($item);
        $clone->setMenuSection($item->getMenuSection());
        $this->em->persist($clone);
        $this->em->flush();
        $cloneId = $clone->getId();
        $this->em->clear();

        $reloaded = $this->em->find(MenuItem::class, $cloneId);
        $this->assertFalse($reloaded->getInStock());
        $this->assertSame('Δ', $reloaded->getTranslation('el')->getDescription());
        $this->assertCount(2, $reloaded->getExtras(), 'one grouped + one loose, nothing duplicated');
        $this->assertCount(1, $reloaded->getOptionGroups());
        $this->assertSame(['Old choice'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getOptionGroups()->first()->getChoices()->toArray()));
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
    }

    public function test_clone_section_copies_printers_and_defaults_and_can_skip_items(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $section = $item->getMenuSection();
        $printers = $this->container->get(\Domain\Repositories\PrintersRepository::class)->findBy(['isActive' => true]);
        $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection(array_slice($printers, 0, 1)));
        $default = new OptionGroup();
        $default->setTitle('Default');
        $default->setPosition(1);
        $default->addChoice(new Extra('D', 0.0, null, null));
        $section->addOptionGroup($default);
        $this->em->flush();

        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $clone = (new CloneMenuSection(new CloneMenuItem()))($section, $target, false);
        $this->em->persist($clone);
        $this->em->flush();

        $this->assertCount(0, $clone->getMenuItems());
        $this->assertCount(count(array_slice($printers, 0, 1)), $clone->getPrinters());
        $this->assertSame('Default', $clone->getOptionGroups()->first()->getTitle());
        $this->assertNull($clone->getOptionGroups()->first()->getChoices()->first()->getMenuSection(), 'template choices stay unowned');

        $withItems = (new CloneMenuSection(new CloneMenuItem()))($section, $target, true);
        $this->assertCount(1, $withItems->getMenuItems());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuWritersTest.php`
Expected: classes not found / argument count errors.

- [ ] **Step 3: Implement `TranslationWriter`**

```php
<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Domain\Entities\Language;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuItemTranslation;
use Domain\Entities\MenuSection;
use Domain\Entities\MenuSectionTranslation;

/** Applies parsed translations (code => {name, description}) to an item or a section. */
final class TranslationWriter
{
    /** @param array<string, array{name:string, description:?string}> $translations @param Language[] $languages */
    public function applyToItem(MenuItem $item, array $translations, array $languages): void
    {
        $collection = self::asCollection($item->getTranslations());
        $item->setTranslations($collection);
        foreach ($translations as $code => $t) {
            $language = self::language($languages, (string) $code);
            if ($language === null) {
                continue;
            }
            $existing = $item->getTranslation($language->getIsoCode());
            if ($t['name'] === '' && ($t['description'] ?? null) === null) {
                if ($existing !== null) {
                    $collection->removeElement($existing);
                }
                continue;
            }
            if ($existing === null) {
                $existing = new MenuItemTranslation();
                $existing->setLanguage($language);
                $existing->setMenuItem($item);
                $collection->add($existing);
            }
            $existing->setName($t['name']);
            $existing->setDescription($t['description'] ?? null);
        }
    }

    /** @param array<string, array{name:string, description:?string}> $translations @param Language[] $languages */
    public function applyToSection(MenuSection $section, array $translations, array $languages): void
    {
        $collection = self::asCollection($section->getTranslations());
        $section->setTranslations($collection);
        foreach ($translations as $code => $t) {
            $language = self::language($languages, (string) $code);
            if ($language === null) {
                continue;
            }
            $existing = $section->getTranslation($language->getIsoCode());
            if ($t['name'] === '') {
                if ($existing !== null) {
                    $collection->removeElement($existing);
                }
                continue;
            }
            if ($existing === null) {
                $existing = new MenuSectionTranslation();
                $existing->setLanguage($language);
                $existing->setMenuSection($section);
                $collection->add($existing);
            }
            $existing->setName($t['name']);
        }
    }

    /** @param Language[] $languages */
    private static function language(array $languages, string $code): ?Language
    {
        foreach ($languages as $language) {
            if ($language->getIsoCode() === $code) {
                return $language;
            }
        }
        return null;
    }

    private static function asCollection(mixed $translations): Collection
    {
        if ($translations instanceof Collection) {
            return $translations;
        }
        return new ArrayCollection(is_iterable($translations) ? (is_array($translations) ? $translations : iterator_to_array($translations)) : []);
    }
}
```

- [ ] **Step 4: Implement `OptionGroupWriter`**

```php
<?php

declare(strict_types=1);

namespace Domain\Services;

use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;

/** Replaces or clones option groups. Choices of item groups are also item extras (see spec). */
final class OptionGroupWriter
{
    /** @param list<array{title:string,isRequired:bool,maxChoices:int,choices:list<array{name:string,price:float}>}> $groups */
    public function replaceOnItem(MenuItem $item, array $groups): void
    {
        foreach ($item->getOptionGroups() as $old) {
            foreach ($old->getChoices() as $choice) {
                $item->getExtras()->removeElement($choice);
            }
        }
        $item->getOptionGroups()->clear();

        foreach ($groups as $index => $g) {
            $group = self::newGroup($g, $index + 1);
            $item->addOptionGroup($group);
            foreach ($g['choices'] as $ci => $c) {
                $extra = new Extra($c['name'], $c['price'], $item, null);
                $extra->setPosition($ci + 1);
                $group->addChoice($extra);
                $item->addExtra($extra);
            }
        }
    }

    /** @param list<array> $groups */
    public function replaceOnSection(MenuSection $section, array $groups): void
    {
        foreach ($section->getOptionGroups() as $old) {
            foreach ($old->getChoices() as $choice) {
                $section->getExtras()->removeElement($choice);
            }
        }
        $section->getOptionGroups()->clear();

        foreach ($groups as $index => $g) {
            $group = self::newGroup($g, $index + 1);
            $section->addOptionGroup($group);
            foreach ($g['choices'] as $ci => $c) {
                $extra = new Extra($c['name'], $c['price'], null, null);
                $extra->setPosition($ci + 1);
                $group->addChoice($extra);
            }
        }
    }

    /** @param iterable<OptionGroup> $sourceGroups */
    public function cloneGroupsTo(iterable $sourceGroups, MenuItem|MenuSection $target): void
    {
        $position = $target->getOptionGroups()->count();
        foreach ($sourceGroups as $source) {
            $group = new OptionGroup();
            $group->setTitle($source->getTitle());
            $group->setIsRequired($source->getIsRequired());
            $group->setMaxChoices($source->getMaxChoices());
            $group->setPosition(++$position);
            $target->addOptionGroup($group);
            foreach ($source->getChoices() as $choice) {
                $keepsSectionOwner = $target instanceof MenuSection && $choice->getMenuSection() !== null;
                $extra = new Extra(
                    $choice->getName(),
                    $choice->getPrice(),
                    $target instanceof MenuItem ? $target : null,
                    $keepsSectionOwner ? $target : null
                );
                $extra->setPosition($choice->getPosition());
                $group->addChoice($extra);
                if ($target instanceof MenuItem || $keepsSectionOwner) {
                    $target->addExtra($extra);
                }
            }
        }
    }

    private static function newGroup(array $g, int $position): OptionGroup
    {
        $group = new OptionGroup();
        $group->setTitle($g['title']);
        $group->setIsRequired((bool) $g['isRequired']);
        $group->setMaxChoices((int) $g['maxChoices']);
        $group->setPosition($position);
        return $group;
    }
}
```

- [ ] **Step 5: Update the clone services**

`CloneMenuItem.php`: add `$clone->setInStock($menuItem->getInStock());` after `setIsActive`; in the translations loop add `$clonedTranslation->setDescription($translation->getDescription());`; replace the extras loop so it iterates `$menuItem->getUngroupedExtras()` instead of `getExtras()`; after `$clone->setExtras($extras);` add `(new OptionGroupWriter())->cloneGroupsTo($menuItem->getOptionGroups(), $clone);`.

`CloneMenuSection.php`: change the signature to `public function __invoke(MenuSection $menuSection, Menu $targetMenu, bool $withItems = true): MenuSection`; after `setPosition` add `$clone->setPrinters(new ArrayCollection($menuSection->getPrinters()->toArray()));`; make the extras loop iterate only ungrouped section extras (`$extra->getOptionGroup() === null`); after `$clone->setExtras($extras);` add `(new OptionGroupWriter())->cloneGroupsTo($menuSection->getOptionGroups(), $clone);`; wrap the menu-items loop in `if ($withItems) { … }` (when false, `setMenuItems(new ArrayCollection)`).

- [ ] **Step 6: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuWritersTest.php && ddev exec vendor/bin/phpunit`
Expected: 4 new tests green; whole suite green (the legacy `CopyMenuSection` action passes two arguments, which still works).

- [ ] **Step 7: Commit**

```bash
git add src/Domain/Services/TranslationWriter.php src/Domain/Services/OptionGroupWriter.php src/Domain/Services/CloneMenuItem.php src/Domain/Services/CloneMenuSection.php tests/Functional/MenuWritersTest.php
git commit -m "feat(menus): translation and option-group writers; clones copy groups, descriptions, printers, stock

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 7: MenuCopyService

**Files:**
- Create: `src/Domain/Services/MenuCopyService.php`, `tests/Functional/MenuCopyServiceTest.php`
- Modify: `app/dependencies.php` (bind `CloneMenuItem`, `CloneMenuSection`, `OptionGroupWriter`, `TranslationWriter`, `MenuCopyService` — PHP-DI autowires classes with typed constructors, so only `CloneMenuSection` needs nothing special; add explicit definitions only if autowiring fails)

**Interfaces:**
- Consumes: Task 6 writers and clone services, `DefaultLanguage`, `LanguagesRepository`.
- Produces: `MenuCopyService` with
  - `copyItems(array $items, array $targets, bool $overwrite): array{copied:int, skipped:int}` (`MenuItem[]`, `Menu[]`)
  - `copySection(MenuSection $section, array $targets, bool $overwrite): array{copied:int, skipped:int}`
  - `copyMenu(Menu $source, Menu $target): void`
  - Nothing is flushed; callers flush.

- [ ] **Step 1: Write the failing test**

`tests/Functional/MenuCopyServiceTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Services\MenuCopyService;
use Tests\Support\DatabaseTestCase;

final class MenuCopyServiceTest extends DatabaseTestCase
{
    private MenuCopyService $copy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->copy = $this->container->get(MenuCopyService::class);
    }

    private function sourceMenu(): array
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, 'src ' . bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');   // names "Grill el" / "Grill en"
        $burger = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 10.0, 1);
        $group = new OptionGroup();
        $group->setTitle('Side');
        $group->setPosition(1);
        $c = new Extra('Fries', 0.0, $burger, null);
        $group->addChoice($c);
        $burger->addOptionGroup($group);
        $burger->addExtra($c);
        $steak = MenuEntitiesTest::makeItem($this->em, $section, 'Steak', 20.0, 2);
        $archived = MenuEntitiesTest::makeItem($this->em, $section, 'Old', 1.0, 3);
        $archived->setIsArchived(true);
        $this->em->flush();
        return [$menu, $section, $burger, $steak];
    }

    public function test_copy_items_matches_section_by_name_and_respects_overwrite(): void
    {
        [$menu, $section, $burger, $steak] = $this->sourceMenu();
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $targetSection = MenuEntitiesTest::makeSection($this->em, $target, 'Grill');
        $targetSection->getTranslation('el')->setName('  grill EL ');   // case/whitespace-insensitive match
        $existing = MenuEntitiesTest::makeItem($this->em, $targetSection, 'Burger', 99.0, 1);
        $this->em->flush();
        $existingId = $existing->getId();

        $r = $this->copy->copyItems([$burger, $steak], [$target], false);
        $this->em->flush();
        $this->assertSame(['copied' => 1, 'skipped' => 1], $r);
        $this->assertCount(2, $targetSection->getMenuItems());
        $this->assertSame(99.0, $this->em->find(MenuItem::class, $existingId)->getPrice(), 'skipped item untouched');

        $r = $this->copy->copyItems([$burger], [$target], true);
        $this->em->flush();
        $this->em->clear();
        $this->assertSame(['copied' => 1, 'skipped' => 0], $r);
        $overwritten = $this->em->find(MenuItem::class, $existingId);
        $this->assertSame(10.0, $overwritten->getPrice(), 'overwritten in place');
        $this->assertSame('Side', $overwritten->getOptionGroups()->first()->getTitle());
        $this->assertCount(2, $this->em->find(Menu::class, $target->getId())->getMenuSections()->first()->getMenuItems(), 'no duplicate created');
    }

    public function test_copy_section_creates_missing_section_and_skips_archived(): void
    {
        [$menu, $section] = $this->sourceMenu();
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $this->em->flush();

        $r = $this->copy->copySection($section, [$target], false);
        $this->em->flush();
        $this->em->clear();

        $this->assertSame(['copied' => 2, 'skipped' => 0], $r);
        $target = $this->em->find(Menu::class, $target->getId());
        $this->assertCount(1, $target->getMenuSections());
        $created = $target->getMenuSections()->first();
        $this->assertSame('Grill el', $created->getTranslation('el')->getName());
        $this->assertCount(2, $created->getMenuItems(), 'archived item not copied');
    }

    public function test_copy_menu_clones_all_sections_with_non_archived_items(): void
    {
        [$menu] = $this->sourceMenu();
        $second = MenuEntitiesTest::makeSection($this->em, $menu, 'Drinks', 2);
        $second->setIsActive(false);
        MenuEntitiesTest::makeItem($this->em, $second, 'Cola', 2.0, 1);
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $this->em->flush();

        $this->copy->copyMenu($menu, $target);
        $this->em->flush();
        $this->em->clear();

        $target = $this->em->find(Menu::class, $target->getId());
        $this->assertCount(2, $target->getMenuSections(), 'inactive sections are copied too');
        $counts = array_map(fn($s) => $s->getMenuItems()->count(), $target->getMenuSections()->toArray());
        sort($counts);
        $this->assertSame([1, 2], $counts);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuCopyServiceTest.php`
Expected: `MenuCopyService` not found.

- [ ] **Step 3: Implement**

`src/Domain/Services/MenuCopyService.php`:
```php
<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Language;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Enums\PriceUnit;
use Domain\Repositories\LanguagesRepository;

/** Copy items, a section or a whole menu to other menus, matching sections and items by default-language name. */
final class MenuCopyService
{
    public function __construct(
        private CloneMenuItem $cloneItem,
        private CloneMenuSection $cloneSection,
        private OptionGroupWriter $groups,
        private TranslationWriter $translations,
        private DefaultLanguage $defaultLanguage,
        private LanguagesRepository $languagesRepository
    ) {
    }

    /** @param MenuItem[] $items @param Menu[] $targets @return array{copied:int, skipped:int} */
    public function copyItems(array $items, array $targets, bool $overwrite): array
    {
        $copied = 0;
        $skipped = 0;
        foreach ($targets as $target) {
            foreach ($items as $item) {
                $section = $this->findOrCreateSection($target, $item->getMenuSection());
                $existing = $this->findItemByName($section, $this->nameOf($item));
                if ($existing !== null && !$overwrite) {
                    $skipped++;
                    continue;
                }
                if ($existing !== null) {
                    $this->overwrite($existing, $item);
                } else {
                    $clone = ($this->cloneItem)($item);
                    $clone->setMenuSection($section);
                    $clone->setPosition($this->nextPosition($section));
                    $section->getMenuItems()->add($clone);
                }
                $copied++;
            }
        }
        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /** @param Menu[] $targets @return array{copied:int, skipped:int} */
    public function copySection(MenuSection $section, array $targets, bool $overwrite): array
    {
        foreach ($targets as $target) {
            $this->findOrCreateSection($target, $section);
        }
        $items = array_values(array_filter($section->getMenuItems()->toArray(), fn(MenuItem $i) => !$i->getIsArchived()));
        return $this->copyItems($items, $targets, $overwrite);
    }

    public function copyMenu(Menu $source, Menu $target): void
    {
        foreach ($source->getMenuSections() as $section) {
            $clone = ($this->cloneSection)($section, $target, true);
            $target->getMenuSections()->add($clone);
        }
    }

    private function findOrCreateSection(Menu $target, MenuSection $like): MenuSection
    {
        $wanted = $this->normalise($this->sectionNameOf($like));
        foreach ($target->getMenuSections() as $candidate) {
            if ($this->normalise($this->sectionNameOf($candidate)) === $wanted) {
                return $candidate;
            }
        }
        $created = ($this->cloneSection)($like, $target, false);
        $max = 0;
        foreach ($target->getMenuSections() as $s) {
            $max = max($max, (int) $s->getPosition());
        }
        $created->setPosition($max + 1);
        $target->getMenuSections()->add($created);
        return $created;
    }

    private function findItemByName(MenuSection $section, string $name): ?MenuItem
    {
        $wanted = $this->normalise($name);
        foreach ($section->getMenuItems() as $item) {
            if (!$item->getIsArchived() && $this->normalise($this->nameOf($item)) === $wanted) {
                return $item;
            }
        }
        return null;
    }

    private function overwrite(MenuItem $existing, MenuItem $source): void
    {
        $existing->setPrice($source->getPrice());
        $existing->setPriceUnit(PriceUnit::from($source->getPriceUnit()));
        $existing->setIsActive($source->getIsActive());
        $existing->setInStock($source->getInStock());
        $existing->setIsDrink($source->getIsDrink());
        $existing->setTrackAvailableQuantity($source->getTrackAvailableQuantity());
        $existing->setAvailableQuantity($source->getAvailableQuantity());
        $existing->setBarcode($source->getBarcode());
        $existing->setFiscalDepartment($source->getFiscalDepartment());
        $existing->setPrinters(new ArrayCollection($source->getPrinters()->toArray()));

        $translations = [];
        foreach ($source->getTranslations() as $t) {
            $translations[$t->getLanguage()->getIsoCode()] = ['name' => $t->getName(), 'description' => $t->getDescription()];
        }
        $this->translations->applyToItem($existing, $translations, $this->languagesRepository->findBy(['isActive' => true]));

        $this->groups->replaceOnItem($existing, []);
        $this->groups->cloneGroupsTo($source->getOptionGroups(), $existing);
    }

    private function nextPosition(MenuSection $section): int
    {
        $max = 0;
        foreach ($section->getMenuItems() as $item) {
            $max = max($max, (int) $item->getPosition());
        }
        return $max + 1;
    }

    private function nameOf(MenuItem $item): string
    {
        $t = $item->getTranslation($this->defaultLanguage->code());
        return $t ? $t->getName() : '';
    }

    private function sectionNameOf(MenuSection $section): string
    {
        $t = $section->getTranslation($this->defaultLanguage->code());
        return $t ? $t->getName() : '';
    }

    private function normalise(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
```

- [ ] **Step 4: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenuCopyServiceTest.php`
Expected: 3 green. If PHP-DI cannot autowire `MenuCopyService` (it should: every constructor parameter is a class the container knows), add explicit `create()` definitions in `app/dependencies.php` and say so in the report.

- [ ] **Step 5: Commit**

```bash
git add src/Domain/Services/MenuCopyService.php tests/Functional/MenuCopyServiceTest.php app/dependencies.php
git commit -m "feat(menus): MenuCopyService — copy items, sections and menus by name with overwrite

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 8: Menus API (list, create with copy, get, update, section order)

**Files:**
- Create: `src/Application/Actions/Admin/Api/Menus/MenuApiSupport.php`, `ListMenus.php`, `CreateMenu.php`, `GetMenu.php`, `UpdateMenu.php`, `SortSections.php` (same folder), `tests/Support/ApiTestCase.php`, `tests/Functional/MenusApiTest.php`
- Modify: `app/routes.php`

**Interfaces:**
- Consumes: serializers (Task 5), `MenuCopyService` (Task 7), `JsonResponse`, `MenusRepository`, `MenuSectionsRepository`, `LanguagesRepository`, `PrintersRepository`, `DefaultLanguage`, `EntityManager`.
- Produces: `MenuApiSupport` (DI-autowired) with `languages(): Language[]`, `codes(): string[]`, `defaultCode(): string`, `printersFor(array $ids): ?array` (null when any id is unknown or inactive), `activePrinters(): Printer[]`, `flush(): void` (flush + APCu clear), `em(): EntityManager`; `tests/Support/ApiTestCase` with `call(string $actionClass, string $method, string $path, ?array $body = null, array $args = []): ResponseInterface` and `json(ResponseInterface): array`.
- Routes: `GET/POST /admin/api/menus`, `GET/PUT /admin/api/menus/{id}`, `PUT /admin/api/menus/{id}/sections/order`.

- [ ] **Step 1: Test support and failing tests**

`tests/Support/ApiTestCase.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

abstract class ApiTestCase extends DatabaseTestCase
{
    protected function call(string $actionClass, string $method, string $path, ?array $body = null, array $args = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $this->container->get($actionClass)($request, new Response(), $args);
    }

    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    protected function unique(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(3));
    }
}
```

`tests/Functional/MenusApiTest.php`:
```php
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
        $this->assertSame(['menus', 'languages', 'printers', 'defaultLanguage'], array_keys($data));
        $this->assertSame('el', $data['defaultLanguage']);
        $this->assertContains('el', array_column($data['languages'], 'code'));
        $mine = array_values(array_filter($data['menus'], fn($m) => $m['id'] === $menu->getId()))[0];
        $this->assertSame(['id' => $menu->getId(), 'name' => $menu->getName(), 'menuType' => 'a_la_carte', 'isActive' => true, 'sectionCount' => 1, 'itemCount' => 1], $mine);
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
        $this->assertSame('Burger el', $menu['items'][0]['translations']['el']['name']);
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
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenusApiTest.php`
Expected: classes not found.

- [ ] **Step 3: Implement `MenuApiSupport`**

```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Entities\Printer;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\DefaultLanguage;

/** Lookups and the flush+cache-clear step shared by the menu API actions. */
final class MenuApiSupport
{
    public function __construct(
        private LanguagesRepository $languages,
        private PrintersRepository $printers,
        private DefaultLanguage $defaultLanguage,
        private EntityManager $em
    ) {
    }

    /** @return Language[] active languages, default first then by id */
    public function languages(): array
    {
        $all = $this->languages->findBy(['isActive' => true], ['id' => 'asc']);
        usort($all, fn(Language $a, Language $b) => [$a->getIsoCode() === $this->defaultCode() ? 0 : 1, $a->getId()] <=> [$b->getIsoCode() === $this->defaultCode() ? 0 : 1, $b->getId()]);
        return $all;
    }

    /** @return string[] */
    public function codes(): array
    {
        return array_map(fn(Language $l) => $l->getIsoCode(), $this->languages());
    }

    public function defaultCode(): string
    {
        return $this->defaultLanguage->code();
    }

    /** @return Printer[] active, non-utility, by name */
    public function activePrinters(): array
    {
        return $this->printers->findBy(['isActive' => true, 'isUtilityPrinter' => false], ['name' => 'asc']);
    }

    /** @param int[] $ids @return Printer[]|null null when any id is not an active printer */
    public function printersFor(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        $found = $this->printers->findBy(['id' => $ids, 'isActive' => true]);
        return count($found) === count($ids) ? array_values($found) : null;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    public function flush(): void
    {
        $this->em->flush();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
```

- [ ] **Step 4: Implement the five actions**

`ListMenus.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\LanguageSerializer;
use Application\Serializers\MenuSerializer;
use Application\Serializers\PrinterRefSerializer;
use Domain\Entities\Menu;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListMenus
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $menus = $this->menus->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        return JsonResponse::ok($response, [
            'menus' => array_map(fn(Menu $m) => MenuSerializer::summary($m), $menus),
            'languages' => LanguageSerializer::collection($this->support->languages()),
            'printers' => PrinterRefSerializer::collection($this->support->activePrinters()),
            'defaultLanguage' => $this->support->defaultCode(),
        ]);
    }
}
```

`CreateMenu.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Menu;
use Domain\Enums\MenuType;
use Domain\Repositories\MenusRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateMenu
{
    public function __construct(private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $errors = [];
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Δώστε ένα όνομα (έως 64 χαρακτήρες)';
        }
        $type = MenuType::tryFrom((string) ($body['menuType'] ?? ''));
        if ($type === null) {
            $errors['menuType'] = 'Μη έγκυρος τύπος μενού';
        }
        $source = null;
        if (isset($body['copyFromMenuId']) && $body['copyFromMenuId'] !== '') {
            $source = is_numeric($body['copyFromMenuId']) ? $this->menus->find((int) $body['copyFromMenuId']) : null;
            if ($source === null) {
                $errors['copyFromMenuId'] = 'Το μενού προς αντιγραφή δεν βρέθηκε';
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if ($this->menus->findOneBy(['name' => $name]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }

        $menu = new Menu();
        $menu->setName($name);
        $menu->setMenuType($type);
        $menu->setIsActive(true);
        $menu->setCreatedAt(new DateTimeImmutable());
        $this->support->em()->persist($menu);
        if ($source !== null) {
            $this->copy->copyMenu($source, $menu);
        }
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }
        return JsonResponse::ok($response, ['menu' => MenuSerializer::detail($menu, $this->support->languages())], 201);
    }
}
```

`GetMenu.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class GetMenu
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        return JsonResponse::ok($response, ['menu' => MenuSerializer::detail($menu, $this->support->languages())]);
    }
}
```

`UpdateMenu.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Enums\MenuType;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateMenu
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $errors = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '' || mb_strlen($name) > 64) {
                $errors['name'] = 'Δώστε ένα όνομα (έως 64 χαρακτήρες)';
            } else {
                $other = $this->menus->findOneBy(['name' => $name]);
                if ($other !== null && $other->getId() !== $menu->getId()) {
                    return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
                }
                $menu->setName($name);
            }
        }
        if (array_key_exists('menuType', $body)) {
            $type = MenuType::tryFrom((string) $body['menuType']);
            if ($type === null) {
                $errors['menuType'] = 'Μη έγκυρος τύπος μενού';
            } else {
                $menu->setMenuType($type);
            }
        }
        if (array_key_exists('isActive', $body)) {
            $menu->setIsActive(filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN));
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }
        return JsonResponse::ok($response, ['menu' => MenuSerializer::summary($menu)]);
    }
}
```

`SortSections.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortSections
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
        }
        $byId = [];
        foreach (MenuSerializer::sortedSections($menu) as $section) {
            $byId[$section->getId()] = $section;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $section) {
            $ordered[] = $section;
        }
        $position = 1;
        foreach ($ordered as $section) {
            $section->setPosition($position++);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
```

- [ ] **Step 5: Routes**

In `app/routes.php` add the imports
```php
use Application\Actions\Admin\Api\Menus\ListMenus as ApiListMenus;
use Application\Actions\Admin\Api\Menus\CreateMenu as ApiCreateMenu;
use Application\Actions\Admin\Api\Menus\GetMenu as ApiGetMenu;
use Application\Actions\Admin\Api\Menus\UpdateMenu as ApiUpdateMenu;
use Application\Actions\Admin\Api\Menus\SortSections as ApiSortSections;
```
and, inside the `/admin` group right after the tables API block:
```php
        // JSON API — Menus
        $group->get('/api/menus', ApiListMenus::class);
        $group->post('/api/menus', ApiCreateMenu::class);
        $group->get('/api/menus/{id:[0-9]+}', ApiGetMenu::class);
        $group->put('/api/menus/{id:[0-9]+}', ApiUpdateMenu::class);
        $group->put('/api/menus/{id:[0-9]+}/sections/order', ApiSortSections::class);
```

- [ ] **Step 6: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/MenusApiTest.php && ddev exec vendor/bin/phpunit`
Expected: 4 new tests green; suite green.

- [ ] **Step 7: Commit**

```bash
git add src/Application/Actions/Admin/Api/Menus/MenuApiSupport.php src/Application/Actions/Admin/Api/Menus/ListMenus.php src/Application/Actions/Admin/Api/Menus/CreateMenu.php src/Application/Actions/Admin/Api/Menus/GetMenu.php src/Application/Actions/Admin/Api/Menus/UpdateMenu.php src/Application/Actions/Admin/Api/Menus/SortSections.php tests/Support/ApiTestCase.php tests/Functional/MenusApiTest.php app/routes.php
git commit -m "feat(menus): JSON API — list, create (with copy), get, update menus, reorder sections

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 9: Sections API

**Files:**
- Create: `src/Application/Actions/Admin/Api/Sections/CreateSection.php`, `UpdateSection.php`, `DeleteSection.php`, `CopySection.php`, `ApplyDefaultGroups.php`, `SortItems.php`, `SectionWriter.php` (same folder), `tests/Functional/SectionsApiTest.php`
- Modify: `app/routes.php`

**Interfaces:**
- Consumes: `SectionInput`, `IdList` (Task 4), `MenuSectionSerializer` (Task 5), `TranslationWriter`, `OptionGroupWriter` (Task 6), `MenuCopyService` (Task 7), `MenuApiSupport`, `MenusRepository`, `MenuSectionsRepository`.
- Produces: `SectionWriter::apply(MenuSection $section, array $data): ?array` (returns `fields` errors for unknown printers, else null) used by create and update; routes `POST /admin/api/menus/{id}/sections`, `PUT|DELETE /admin/api/sections/{id}`, `POST /admin/api/sections/{id}/copy`, `POST /admin/api/sections/{id}/apply-default-groups`, `PUT /admin/api/sections/{id}/items/order`.

- [ ] **Step 1: Write the failing tests**

`tests/Functional/SectionsApiTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Sections\ApplyDefaultGroups;
use Application\Actions\Admin\Api\Sections\CopySection;
use Application\Actions\Admin\Api\Sections\CreateSection;
use Application\Actions\Admin\Api\Sections\DeleteSection;
use Application\Actions\Admin\Api\Sections\SortItems;
use Application\Actions\Admin\Api\Sections\UpdateSection;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;
use Domain\Repositories\PrintersRepository;
use Tests\Support\ApiTestCase;

final class SectionsApiTest extends ApiTestCase
{
    private function printerId(): ?int
    {
        $p = $this->container->get(PrintersRepository::class)->findOneBy(['isActive' => true, 'isUtilityPrinter' => false]);
        return $p ? $p->getId() : null;
    }

    public function test_create_update_with_translations_printers_and_groups(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        MenuEntitiesTest::makeSection($this->em, $menu, 'First', 1);
        $this->em->flush();
        $printerId = $this->printerId();

        $create = $this->call(CreateSection::class, 'POST', '/admin/api/menus/' . $menu->getId() . '/sections', [
            'translations' => ['el' => ['name' => 'Ψητά'], 'en' => ['name' => 'Grill']],
            'printerIds' => $printerId ? [$printerId] : [],
            'optionGroups' => [['title' => 'Sauce', 'isRequired' => false, 'maxChoices' => 1, 'choices' => [['name' => 'BBQ', 'price' => 0]]]],
        ], ['id' => (string) $menu->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $section = $this->json($create)['section'];
        $this->assertSame(2, $section['position']);
        $this->assertSame('Ψητά', $section['translations']['el']['name']);
        $this->assertSame('Grill', $section['translations']['en']['name']);
        $this->assertSame($printerId ? [$printerId] : [], $section['printerIds']);
        $this->assertSame('Sauce', $section['optionGroups'][0]['title']);

        $update = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $section['id'], [
            'translations' => ['en' => ['name' => '']],
            'optionGroups' => [['title' => 'Side', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'Fries', 'price' => 0], ['name' => 'Salad', 'price' => 1]]]],
        ], ['id' => (string) $section['id']]);
        $this->assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        $updated = $this->json($update)['section'];
        $this->assertSame('', $updated['translations']['en']['name'], 'empty name clears the translation');
        $this->assertSame('Ψητά', $updated['translations']['el']['name'], 'omitted language untouched');
        $this->assertSame(['Side'], array_column($updated['optionGroups'], 'title'), 'groups replaced');

        $bad = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $section['id'], ['translations' => ['el' => ['name' => '']], 'printerIds' => [999999]], ['id' => (string) $section['id']]);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($bad)['error']['fields']);
        $this->assertArrayHasKey('printerIds', $this->json($bad)['error']['fields']);
    }

    public function test_delete_conflicts_while_items_exist(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Del');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'X');
        $this->em->flush();
        $id = $section->getId();

        $this->assertSame(409, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->remove($item);
        $this->em->flush();
        $this->assertSame(204, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->find(MenuSection::class, $id));
        $this->assertSame(404, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
    }

    public function test_copy_section_to_two_menus_and_apply_default_groups(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 2.0, 2);
        $default = new OptionGroup();
        $default->setTitle('Side');
        $default->setPosition(1);
        $default->addChoice(new Extra('Fries', 0.0, null, null));
        $section->addOptionGroup($default);
        $own = new OptionGroup();
        $own->setTitle('Side');
        $own->setPosition(1);
        $c = new Extra('Rice', 0.0, $a, null);
        $own->addChoice($c);
        $a->addOptionGroup($own);
        $a->addExtra($c);
        $t1 = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $t2 = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        $apply = $this->call(ApplyDefaultGroups::class, 'POST', '/admin/api/sections/' . $section->getId() . '/apply-default-groups', null, ['id' => (string) $section->getId()]);
        $this->assertSame(200, $apply->getStatusCode());
        $this->assertSame(['updated' => 1], $this->json($apply), 'only B was missing "Side"');
        $this->assertCount(1, $a->getOptionGroups());
        $this->assertCount(1, $b->getOptionGroups());

        $copy = $this->call(CopySection::class, 'POST', '/admin/api/sections/' . $section->getId() . '/copy', ['targetMenuIds' => [$t1->getId(), $t2->getId()], 'overwrite' => false], ['id' => (string) $section->getId()]);
        $this->assertSame(200, $copy->getStatusCode(), (string) $copy->getBody());
        $this->assertSame(['copied' => 4, 'skipped' => 0], $this->json($copy));
        $this->em->clear();
        $this->assertCount(1, $this->em->find(\Domain\Entities\Menu::class, $t1->getId())->getMenuSections());

        $self = $this->call(CopySection::class, 'POST', '/admin/api/sections/' . $section->getId() . '/copy', ['targetMenuIds' => [$menu->getId()]], ['id' => (string) $section->getId()]);
        $this->assertSame(422, $self->getStatusCode(), 'cannot copy to its own menu');
    }

    public function test_sort_items_within_section(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'S');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 1.0, 2);
        $other = MenuEntitiesTest::makeSection($this->em, $menu, 'O', 2);
        $o = MenuEntitiesTest::makeItem($this->em, $other, 'O', 1.0, 1);
        $this->em->flush();

        $sort = $this->call(SortItems::class, 'PUT', '/admin/api/sections/' . $section->getId() . '/items/order', ['ids' => [$b->getId(), $o->getId(), $a->getId()]], ['id' => (string) $section->getId()]);
        $this->assertSame(204, $sort->getStatusCode());
        $this->em->clear();
        $items = $this->em->getRepository(MenuItem::class)->findBy(['menuSection' => $section->getId()], ['position' => 'asc']);
        $this->assertSame([$b->getId(), $a->getId()], array_map(fn($i) => $i->getId(), $items));
        $this->assertSame(1, $this->em->find(MenuItem::class, $o->getId())->getPosition(), 'foreign item ignored');
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/SectionsApiTest.php`
Expected: classes not found.

- [ ] **Step 3: Implement `SectionWriter` and the actions**

`SectionWriter.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\MenuSection;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;

/** Applies parsed SectionInput data to a section. Returns field errors (unknown printers) or null. */
final class SectionWriter
{
    public function __construct(private TranslationWriter $translations, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function apply(MenuSection $section, array $data): ?array
    {
        if (array_key_exists('printerIds', $data)) {
            $printers = $this->support->printersFor($data['printerIds']);
            if ($printers === null) {
                return ['printerIds' => 'Άγνωστος εκτυπωτής'];
            }
            $section->setPrinters(new ArrayCollection($printers));
        }
        if (array_key_exists('translations', $data)) {
            $this->translations->applyToSection($section, $data['translations'], $this->support->languages());
        }
        if (array_key_exists('optionGroups', $data)) {
            $this->groups->replaceOnSection($section, $data['optionGroups']);
        }
        if (array_key_exists('isActive', $data)) {
            $section->setIsActive($data['isActive']);
        }
        return null;
    }
}
```

`CreateSection.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSectionSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\MenuSection;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateSection
{
    public function __construct(private MenusRepository $menus, private SectionWriter $writer, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = SectionInput::parse($body, $this->support->codes(), $this->support->defaultCode(), true);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }

        $section = new MenuSection();
        $section->setMenu($menu);
        $section->setIsActive(true);
        $section->setCustomFields(null);
        $sections = MenuSerializer::sortedSections($menu);
        $last = $sections === [] ? 0 : (int) end($sections)->getPosition();
        $section->setPosition($last + 1);
        $errors = $this->writer->apply($section, $parsed['data']);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $menu->getMenuSections()->add($section);
        $this->support->em()->persist($section);
        $this->support->flush();
        return JsonResponse::ok($response, ['section' => MenuSectionSerializer::toArray($section, $this->support->languages())], 201);
    }
}
```

`UpdateSection.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSectionSerializer;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateSection
{
    public function __construct(private MenuSectionsRepository $sections, private SectionWriter $writer, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = SectionInput::parse($body, $this->support->codes(), $this->support->defaultCode(), false);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $errors = $this->writer->apply($section, $parsed['data']);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $this->support->flush();
        return JsonResponse::ok($response, ['section' => MenuSectionSerializer::toArray($section, $this->support->languages())]);
    }
}
```

`DeleteSection.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteSection
{
    public function __construct(private MenuSectionsRepository $sections, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        if ($section->getMenuItems()->count() > 0) {
            return JsonResponse::error($response, 409, 'conflict', 'Η κατηγορία έχει ακόμη προϊόντα');
        }
        $section->getMenu()->getMenuSections()->removeElement($section);
        $this->support->em()->remove($section);
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
```

`CopySection.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CopySection
{
    public function __construct(private MenuSectionsRepository $sections, private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['targetMenuIds'] ?? null) : null;
        if ($ids === null || $ids === []) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα μενού προορισμού');
        }
        $targets = $this->menus->findBy(['id' => $ids]);
        if (count($targets) !== count($ids)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Άγνωστο μενού προορισμού']);
        }
        foreach ($targets as $target) {
            if ($target->getId() === $section->getMenu()->getId()) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Δεν γίνεται αντιγραφή στο ίδιο μενού']);
            }
        }
        $result = $this->copy->copySection($section, $targets, filter_var($body['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $this->support->flush();
        return JsonResponse::ok($response, $result);
    }
}
```

`ApplyDefaultGroups.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Entities\OptionGroup;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\OptionGroupWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ApplyDefaultGroups
{
    public function __construct(private MenuSectionsRepository $sections, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $updated = 0;
        foreach ($section->getMenuItems() as $item) {
            if ($item->getIsArchived()) {
                continue;
            }
            $have = array_map(fn(OptionGroup $g) => mb_strtolower(trim($g->getTitle())), $item->getOptionGroups()->toArray());
            $missing = array_filter($section->getOptionGroups()->toArray(), fn(OptionGroup $g) => !in_array(mb_strtolower(trim($g->getTitle())), $have, true));
            if ($missing === []) {
                continue;
            }
            $this->groups->cloneGroupsTo($missing, $item);
            $updated++;
        }
        $this->support->flush();
        return JsonResponse::ok($response, ['updated' => $updated]);
    }
}
```

`SortItems.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortItems
{
    public function __construct(private MenuSectionsRepository $sections, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
        }
        $byId = [];
        foreach (MenuSerializer::sortedItems($section) as $item) {
            $byId[$item->getId()] = $item;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $item) {
            $ordered[] = $item;
        }
        $position = 1;
        foreach ($ordered as $item) {
            $item->setPosition($position++);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
```

- [ ] **Step 4: Routes**

Imports:
```php
use Application\Actions\Admin\Api\Sections\CreateSection as ApiCreateSection;
use Application\Actions\Admin\Api\Sections\UpdateSection as ApiUpdateSection;
use Application\Actions\Admin\Api\Sections\DeleteSection as ApiDeleteSection;
use Application\Actions\Admin\Api\Sections\CopySection as ApiCopySection;
use Application\Actions\Admin\Api\Sections\ApplyDefaultGroups as ApiApplyDefaultGroups;
use Application\Actions\Admin\Api\Sections\SortItems as ApiSortItems;
```
After the menus API block:
```php
        // JSON API — Sections
        $group->post('/api/menus/{id:[0-9]+}/sections', ApiCreateSection::class);
        $group->put('/api/sections/{id:[0-9]+}', ApiUpdateSection::class);
        $group->delete('/api/sections/{id:[0-9]+}', ApiDeleteSection::class);
        $group->post('/api/sections/{id:[0-9]+}/copy', ApiCopySection::class);
        $group->post('/api/sections/{id:[0-9]+}/apply-default-groups', ApiApplyDefaultGroups::class);
        $group->put('/api/sections/{id:[0-9]+}/items/order', ApiSortItems::class);
```

- [ ] **Step 5: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/SectionsApiTest.php && ddev exec vendor/bin/phpunit`
Expected: 4 new tests green; suite green.

- [ ] **Step 6: Commit**

```bash
git add src/Application/Actions/Admin/Api/Sections tests/Functional/SectionsApiTest.php app/routes.php
git commit -m "feat(menus): JSON API — sections create/update/delete, copy, apply default groups, item order

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 10: Items API

**Files:**
- Create: `src/Application/Actions/Admin/Api/Items/ItemWriter.php`, `CreateItem.php`, `UpdateItem.php`, `DeleteItem.php`, `CopyItems.php`, `BulkStock.php`, `BulkArchive.php` (same folder), `tests/Functional/ItemsApiTest.php`
- Modify: `app/routes.php`

**Interfaces:**
- Consumes: `ItemInput`, `IdList`, `MenuItemSerializer`, `TranslationWriter`, `OptionGroupWriter`, `MenuCopyService`, `MenuApiSupport`, `MenuItemsRepository`, `MenuSectionsRepository`, `MenusRepository`, `OrderEntriesRepository`.
- Produces: `ItemWriter::apply(MenuItem $item, array $data): ?array` (field errors or null; handles every `ItemInput` key except `sectionId` and `optionGroups`-absent-on-create, which the actions handle); routes `POST /admin/api/sections/{id}/items`, `PUT|DELETE /admin/api/items/{id}`, `POST /admin/api/items/copy`, `PUT /admin/api/items/stock`, `PUT /admin/api/items/archive`.

- [ ] **Step 1: Write the failing tests**

`tests/Functional/ItemsApiTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\BulkArchive;
use Application\Actions\Admin\Api\Items\BulkStock;
use Application\Actions\Admin\Api\Items\CopyItems;
use Application\Actions\Admin\Api\Items\CreateItem;
use Application\Actions\Admin\Api\Items\DeleteItem;
use Application\Actions\Admin\Api\Items\UpdateItem;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Repositories\OrderEntriesRepository;
use Domain\Repositories\PrintersRepository;
use Tests\Support\ApiTestCase;

final class ItemsApiTest extends ApiTestCase
{
    private function sectionWithDefault(): array
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $default = new OptionGroup();
        $default->setTitle('Side');
        $default->setIsRequired(true);
        $default->setPosition(1);
        $default->addChoice(new Extra('Fries', 0.0, null, null));
        $section->addOptionGroup($default);
        $this->em->flush();
        return [$menu, $section];
    }

    public function test_create_inherits_section_defaults_unless_groups_given(): void
    {
        [, $section] = $this->sectionWithDefault();
        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => ['el' => ['name' => 'Μπριζόλα', 'description' => 'Χοιρινή']],
            'price' => 12.5, 'priceUnit' => 'item',
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $item = $this->json($create)['item'];
        $this->assertSame(1, $item['position']);
        $this->assertTrue($item['isActive']);
        $this->assertTrue($item['inStock']);
        $this->assertSame('Χοιρινή', $item['translations']['el']['description']);
        $this->assertSame(['Side'], array_column($item['optionGroups'], 'title'), 'section defaults copied');
        $this->assertTrue($item['optionGroups'][0]['isRequired']);
        $this->assertSame([], $item['printerIds']);

        $explicit = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => ['el' => ['name' => 'Ψάρι']], 'price' => 52, 'priceUnit' => 'kg', 'optionGroups' => [],
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $explicit->getStatusCode());
        $this->assertSame([], $this->json($explicit)['item']['optionGroups']);
        $this->assertSame('kg', $this->json($explicit)['item']['priceUnit']);
        $this->assertSame(2, $this->json($explicit)['item']['position']);

        $bad = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', ['translations' => ['en' => ['name' => 'x']], 'price' => -1], ['id' => (string) $section->getId()]);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($bad)['error']['fields']);
        $this->assertArrayHasKey('price', $this->json($bad)['error']['fields']);
    }

    public function test_update_partial_groups_replacement_printers_and_move(): void
    {
        [$menu, $section] = $this->sectionWithDefault();
        $other = MenuEntitiesTest::makeSection($this->em, $menu, 'Bar', 2);
        $foreignMenu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $foreign = MenuEntitiesTest::makeSection($this->em, $foreignMenu, 'F');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 10.0, 1);
        $loose = new Extra('Loose', 1.0, $item, null);
        $item->addExtra($loose);
        $this->em->flush();
        $id = $item->getId();
        $printer = $this->container->get(PrintersRepository::class)->findOneBy(['isActive' => true]);

        $upd = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, [
            'inStock' => false, 'price' => '11.00',
            'translations' => ['en' => ['name' => 'Burger EN', 'description' => 'Beef']],
            'optionGroups' => [['title' => 'Cooked', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'Medium', 'price' => 0], ['name' => 'Well', 'price' => 0]]]],
            'printerIds' => $printer ? [$printer->getId()] : [],
        ], ['id' => (string) $id]);
        $this->assertSame(200, $upd->getStatusCode(), (string) $upd->getBody());
        $data = $this->json($upd)['item'];
        $this->assertFalse($data['inStock']);
        $this->assertSame(11.0, $data['price']);
        $this->assertSame('Burger el', $data['translations']['el']['name'], 'omitted language untouched');
        $this->assertSame('Beef', $data['translations']['en']['description']);
        $this->assertSame(['Cooked'], array_column($data['optionGroups'], 'title'));
        $this->assertSame($printer ? [$printer->getId()] : [], $data['printerIds']);
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()), 'ungrouped extra survives group replacement');
        $this->assertCount(3, $reloaded->getExtras());

        $move = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['sectionId' => $other->getId()], ['id' => (string) $id]);
        $this->assertSame(200, $move->getStatusCode());
        $this->assertSame($other->getId(), $this->json($move)['item']['sectionId']);
        $this->assertSame(1, $this->json($move)['item']['position']);

        $cross = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['sectionId' => $foreign->getId()], ['id' => (string) $id]);
        $this->assertSame(422, $cross->getStatusCode(), 'cannot move to another menu');
        $this->assertSame(404, $this->call(UpdateItem::class, 'PUT', '/admin/api/items/999999', ['price' => 1], ['id' => '999999'])->getStatusCode());
    }

    public function test_delete_and_delete_conflict_when_ordered(): void
    {
        [, $section] = $this->sectionWithDefault();
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Gone');
        $this->em->flush();
        $id = $item->getId();
        $this->assertSame(204, $this->call(DeleteItem::class, 'DELETE', '/admin/api/items/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->find(MenuItem::class, $id));

        $entry = $this->container->get(OrderEntriesRepository::class)->findOneBy([]);
        if ($entry === null) {
            $this->markTestSkipped('Need an order entry.');
        }
        $orderedId = $entry->getMenuItem()->getId();
        $conflict = $this->call(DeleteItem::class, 'DELETE', '/admin/api/items/' . $orderedId, null, ['id' => (string) $orderedId]);
        $this->assertSame(409, $conflict->getStatusCode());
        $this->assertStringContainsString('αρχειοθετήστε', $this->json($conflict)['error']['message']);
    }

    public function test_copy_bulk_stock_and_archive(): void
    {
        [$menu, $section] = $this->sectionWithDefault();
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 2.0, 2);
        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        $copy = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$a->getId(), $b->getId()], 'targetMenuIds' => [$target->getId()], 'overwrite' => true]);
        $this->assertSame(200, $copy->getStatusCode(), (string) $copy->getBody());
        $this->assertSame(['copied' => 2, 'skipped' => 0], $this->json($copy));

        $stock = $this->call(BulkStock::class, 'PUT', '/admin/api/items/stock', ['ids' => [$a->getId(), $b->getId()], 'inStock' => false]);
        $this->assertSame(204, $stock->getStatusCode());
        $archive = $this->call(BulkArchive::class, 'PUT', '/admin/api/items/archive', ['ids' => [$b->getId()], 'isArchived' => true]);
        $this->assertSame(204, $archive->getStatusCode());
        $this->em->clear();
        $this->assertFalse($this->em->find(MenuItem::class, $a->getId())->getInStock());
        $this->assertTrue($this->em->find(MenuItem::class, $b->getId())->getIsArchived());
        $this->assertFalse($this->em->find(MenuItem::class, $a->getId())->getIsArchived());

        $this->assertSame(400, $this->call(BulkStock::class, 'PUT', '/admin/api/items/stock', ['ids' => 'x', 'inStock' => true])->getStatusCode());
        $this->assertSame(422, $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$a->getId()], 'targetMenuIds' => [$menu->getId()]])->getStatusCode(), 'same menu rejected');
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/ItemsApiTest.php`
Expected: classes not found.

- [ ] **Step 3: Implement `ItemWriter` and the actions**

`ItemWriter.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\MenuItem;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;

/** Applies parsed ItemInput data (except sectionId) to an item. Returns field errors or null. */
final class ItemWriter
{
    public function __construct(private TranslationWriter $translations, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function apply(MenuItem $item, array $data): ?array
    {
        if (array_key_exists('printerIds', $data)) {
            $printers = $this->support->printersFor($data['printerIds']);
            if ($printers === null) {
                return ['printerIds' => 'Άγνωστος εκτυπωτής'];
            }
            $item->setPrinters(new ArrayCollection($printers));
        }
        if (array_key_exists('translations', $data)) {
            $this->translations->applyToItem($item, $data['translations'], $this->support->languages());
        }
        if (array_key_exists('price', $data)) {
            $item->setPrice($data['price']);
        }
        if (array_key_exists('priceUnit', $data)) {
            $item->setPriceUnit($data['priceUnit']);
        }
        foreach (['isActive' => 'setIsActive', 'inStock' => 'setInStock', 'isDrink' => 'setIsDrink', 'trackAvailableQuantity' => 'setTrackAvailableQuantity', 'availableQuantity' => 'setAvailableQuantity', 'barcode' => 'setBarcode', 'fiscalDepartment' => 'setFiscalDepartment'] as $key => $setter) {
            if (array_key_exists($key, $data)) {
                $item->$setter($data[$key]);
            }
        }
        if (array_key_exists('optionGroups', $data)) {
            $this->groups->replaceOnItem($item, $data['optionGroups']);
        }
        return null;
    }
}
```

`CreateItem.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\MenuItem;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\OptionGroupWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateItem
{
    public function __construct(private MenuSectionsRepository $sections, private ItemWriter $writer, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = ItemInput::parse($body, $this->support->codes(), $this->support->defaultCode(), true);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $data = $parsed['data'];
        unset($data['sectionId']);

        $item = new MenuItem();
        $item->setMenuSection($section);
        $item->setIsArchived(false);
        $item->setAvailableQuantity(null);
        $item->setCustomFields(null);
        $items = MenuSerializer::sortedItems($section);
        $item->setPosition($items === [] ? 1 : (int) end($items)->getPosition() + 1);
        $errors = $this->writer->apply($item, $data);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if (!array_key_exists('optionGroups', $data)) {
            $this->groups->cloneGroupsTo($section->getOptionGroups(), $item);
        }
        $section->getMenuItems()->add($item);
        $this->support->em()->persist($item);
        $this->support->flush();
        return JsonResponse::ok($response, ['item' => MenuItemSerializer::toArray($item, $this->support->languages())], 201);
    }
}
```

`UpdateItem.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateItem
{
    public function __construct(private MenuItemsRepository $items, private MenuSectionsRepository $sections, private ItemWriter $writer, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $item = $this->items->find((int) ($args['id'] ?? 0));
        if ($item === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το προϊόν δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = ItemInput::parse($body, $this->support->codes(), $this->support->defaultCode(), false);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $data = $parsed['data'];
        if (array_key_exists('sectionId', $data)) {
            $target = $this->sections->find($data['sectionId']);
            if ($target === null || $target->getMenu()->getId() !== $item->getMenuSection()->getMenu()->getId()) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['sectionId' => 'Η κατηγορία πρέπει να ανήκει στο ίδιο μενού']);
            }
            if ($target->getId() !== $item->getMenuSection()->getId()) {
                $item->getMenuSection()->getMenuItems()->removeElement($item);
                $item->setMenuSection($target);
                $existing = MenuSerializer::sortedItems($target);
                $item->setPosition($existing === [] ? 1 : (int) end($existing)->getPosition() + 1);
                $target->getMenuItems()->add($item);
            }
            unset($data['sectionId']);
        }
        $errors = $this->writer->apply($item, $data);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $this->support->flush();
        return JsonResponse::ok($response, ['item' => MenuItemSerializer::toArray($item, $this->support->languages())]);
    }
}
```

`DeleteItem.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\OrderEntriesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteItem
{
    private const IN_USE = 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το';

    public function __construct(private MenuItemsRepository $items, private OrderEntriesRepository $orderEntries, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $item = $this->items->find((int) ($args['id'] ?? 0));
        if ($item === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το προϊόν δεν βρέθηκε');
        }
        if ($this->orderEntries->count(['menuItem' => $item]) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        try {
            $item->getMenuSection()->getMenuItems()->removeElement($item);
            $this->support->em()->remove($item);
            $this->support->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        return JsonResponse::ok($response, null, 204);
    }
}
```

`CopyItems.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Entities\MenuItem;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CopyItems
{
    public function __construct(private MenuItemsRepository $items, private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        $targetIds = is_array($body) ? IdList::parse($body['targetMenuIds'] ?? null) : null;
        if ($ids === null || $ids === [] || $targetIds === null || $targetIds === []) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστες ids και targetMenuIds');
        }
        $items = $this->items->findBy(['id' => $ids]);
        if (count($items) !== count($ids)) {
            return JsonResponse::error($response, 404, 'not_found', 'Κάποιο προϊόν δεν βρέθηκε');
        }
        $menuIds = array_unique(array_map(fn(MenuItem $i) => $i->getMenuSection()->getMenu()->getId(), $items));
        if (count($menuIds) !== 1) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['ids' => 'Τα προϊόντα πρέπει να ανήκουν στο ίδιο μενού']);
        }
        $targets = $this->menus->findBy(['id' => $targetIds]);
        if (count($targets) !== count($targetIds)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Άγνωστο μενού προορισμού']);
        }
        foreach ($targets as $target) {
            if ($target->getId() === reset($menuIds)) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Δεν γίνεται αντιγραφή στο ίδιο μενού']);
            }
        }
        $result = $this->copy->copyItems($items, $targets, filter_var($body['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $this->support->flush();
        return JsonResponse::ok($response, $result);
    }
}
```

`BulkStock.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenuItemsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class BulkStock
{
    public function __construct(private MenuItemsRepository $items, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null || !is_array($body) || !array_key_exists('inStock', $body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ids και inStock');
        }
        $inStock = filter_var($body['inStock'], FILTER_VALIDATE_BOOLEAN);
        foreach ($this->items->findBy(['id' => $ids]) as $item) {
            $item->setInStock($inStock);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
```

`BulkArchive.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenuItemsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class BulkArchive
{
    public function __construct(private MenuItemsRepository $items, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null || !is_array($body) || !array_key_exists('isArchived', $body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ids και isArchived');
        }
        $isArchived = filter_var($body['isArchived'], FILTER_VALIDATE_BOOLEAN);
        foreach ($this->items->findBy(['id' => $ids]) as $item) {
            $item->setIsArchived($isArchived);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
```

- [ ] **Step 4: Routes**

Imports:
```php
use Application\Actions\Admin\Api\Items\CreateItem as ApiCreateItem;
use Application\Actions\Admin\Api\Items\UpdateItem as ApiUpdateItem;
use Application\Actions\Admin\Api\Items\DeleteItem as ApiDeleteItem;
use Application\Actions\Admin\Api\Items\CopyItems as ApiCopyItems;
use Application\Actions\Admin\Api\Items\BulkStock as ApiBulkStock;
use Application\Actions\Admin\Api\Items\BulkArchive as ApiBulkArchive;
```
After the sections API block:
```php
        // JSON API — Items (fixed sub-paths before {id})
        $group->post('/api/sections/{id:[0-9]+}/items', ApiCreateItem::class);
        $group->post('/api/items/copy', ApiCopyItems::class);
        $group->put('/api/items/stock', ApiBulkStock::class);
        $group->put('/api/items/archive', ApiBulkArchive::class);
        $group->put('/api/items/{id:[0-9]+}', ApiUpdateItem::class);
        $group->delete('/api/items/{id:[0-9]+}', ApiDeleteItem::class);
```

- [ ] **Step 5: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/ItemsApiTest.php && ddev exec vendor/bin/phpunit`
Expected: 4 new tests green (the ordered-delete half may skip); suite green.

- [ ] **Step 6: Commit**

```bash
git add src/Application/Actions/Admin/Api/Items tests/Functional/ItemsApiTest.php app/routes.php
git commit -m "feat(menus): JSON API — items create/update/delete, copy, bulk stock and archive

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 11: Permissions migration and documentation

**Files:**
- Create: `migrations/add_api_permissions_for_menus.php`
- Modify: `CLAUDE.md`

- [ ] **Step 1: Write the migration**

`migrations/add_api_permissions_for_menus.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/menus, /admin/api/sections and /admin/api/items to the roles that may open
 * /admin/menus. Idempotent: re-running only merges roles. --dry-run prints what would change.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePath = '/admin/menus';
$apiPaths = ['admin/api/menus', 'admin/api/sections', 'admin/api/items'];

$roles = [];
foreach ($pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
    if (@preg_match($regex, $pagePath) === 1) {
        $roles = array_merge($roles, array_filter(array_map('trim', explode(',', (string) $row['allowed_roles']))));
    }
}
$roles = array_values(array_unique($roles));

if ($roles === []) {
    echo "No permission row matches {$pagePath}; nothing granted (webmaster always has access).\n";
    exit(0);
}
printf("Roles from %s: %s\n", $pagePath, implode(', ', $roles));
if ($dryRun) {
    exit(0);
}

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');
    foreach ($apiPaths as $apiPath) {
        $select->execute(['path' => $apiPath]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $merged = array_values(array_unique(array_merge(array_filter(array_map('trim', explode(',', (string) $row['allowed_roles']))), $roles)));
            $update->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
            echo "Updated '{$apiPath}' with roles: " . implode(', ', $merged) . "\n";
        } else {
            $insert->execute(['path' => $apiPath, 'roles' => implode(',', $roles)]);
            echo "Inserted '{$apiPath}' with roles: " . implode(', ', $roles) . "\n";
        }
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
```

- [ ] **Step 2: Run it (dry run, then real, then again)**

Run: `ddev exec php migrations/add_api_permissions_for_menus.php --dry-run && ddev exec php migrations/add_api_permissions_for_menus.php && ddev exec php migrations/add_api_permissions_for_menus.php`
Expected: on the dev database (no `admin/menus` row) each run prints the "No permission row" notice. To exercise both branches, insert a temporary row `('admin/menus', 'tmp_role')`, run twice (expect Inserted ×3 then Updated ×3), then delete the four temporary rows (`delete from user_permissions where allowed_roles like 'tmp_role%'`) and confirm the table is back to its previous row count.

- [ ] **Step 3: Document**

In `CLAUDE.md`, under "Running Migrations", add:
```markdown
Menus (2026-10-22) — run in this order, each supports `--dry-run`:

```bash
ddev exec php migrations/add_option_groups.php
ddev exec php migrations/add_menu_item_description.php
ddev exec php migrations/add_menu_sections_printers_and_in_stock.php
ddev exec php migrations/add_api_permissions_for_menus.php
```

Shared helper: `migrations/lib/migration_bootstrap.php` (env, PDO, `--dry-run`).
```
Under "Back-office JSON API and Vue sections" add one line: `Menus API: /admin/api/menus, /admin/api/sections, /admin/api/items (see docs/superpowers/specs/2026-10-22-menus-model-and-api-design.md §4). Item/section option groups are stored as OptionGroup rows over extras; "in stock" is menu_items.in_stock; the default language (settings.defaultLanguage, el) is mandatory for names.`

- [ ] **Step 4: Full suite and commit**

Run: `ddev exec vendor/bin/phpunit && cd frontend && npm test`
Expected: all green.

```bash
git add migrations/add_api_permissions_for_menus.php CLAUDE.md
git commit -m "chore(menus): API permission rows and migration/API docs

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

## Done when

- The three schema migrations and the permissions migration have run on the DDEV database (counts recorded) and re-run as no-ops.
- `ddev exec vendor/bin/phpunit` is green with the new unit and functional tests; `cd frontend && npm test` unchanged and green.
- GraphQL returns `optionGroups`, `inStock`, `effectivePrinters`, section `printers`, translation `description`.
- Every endpoint in spec §4 is routed and covered by a functional test; legacy menu pages still work.
