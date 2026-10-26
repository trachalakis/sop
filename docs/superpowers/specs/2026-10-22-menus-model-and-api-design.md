# Menus — Data Model & JSON API (sub-project 2a) — Design Spec

**Date:** 2026-10-22

## Context

Sub-project 1 (`docs/superpowers/specs/2026-10-21-back-office-foundation-tables-pilot-design.md`)
delivered the back-office shell, the Vite/Vue tooling, the `/admin/api` conventions and the
Tables pilot. The design canvas was then updated to version 93; the Menus screen
(`design/05-back-office/BOMenu.dc.html`, with `design/README.md`) now models menus, categories
and items with: name and description per language, price per item or per kg, separate
"Active" and "In stock" flags, printers that follow the category or override it, option groups
(required/optional, max picks, priced choices) on items and as category defaults, category
reorder, copy of items or a whole category to other menus (by category name, with overwrite),
and new menus created empty or as a copy.

Decisions taken with the user on 2026-10-22:

| Topic | Decision |
|---|---|
| Option groups | Build the model now, as groups **over the existing `extras` rows** (extras become the choices). Every current consumer of extras keeps working. |
| Custom fields | No key/value editor from now on. Description per language becomes a real column; wine fields and the section `print_menu_page` stay in the column read-only until the print features are redesigned. |
| Category printers | Real many-to-many `menu_sections_printers`. |
| In stock | New boolean `menu_items.in_stock` (visible but not orderable), distinct from `is_active` (hidden) and `is_archived` (retired, admin-only). |
| Split | **2a (this spec):** schema, migrations, entities, JSON API, GraphQL exposure. **2b:** the Menus page. |

Live data at the time of writing: 4 menus, 72 sections, 857 items, 314 item extras, 16 section
extras, 2 active languages (`el_GR`, `en_EN`), 3 active printers.

## Goals

1. Every concept the Menus design needs exists in the schema and the entities.
2. A JSON API under `/admin/api` that the 2b page can drive without further backend work.
3. GraphQL exposes the new fields so the ordering apps can adopt them later.
4. Nothing that reads extras, translations or printers today changes behaviour.

Non-goals: the Menus page (2b); changing the orders app, take-out, customer site, iOS or reports;
promoting wine fields or `print_menu_page`; dropping `custom_fields` columns; removing the legacy
menu forms and routes (2b does that).

---

## 1. Schema changes

All DDL runs through standalone migration scripts (section 6). Column and table names follow
the existing snake_case convention.

### `option_groups` (new)

| column | type | notes |
|---|---|---|
| `id` | serial PK | |
| `title` | varchar(128) not null | |
| `is_required` | boolean not null default false | |
| `max_choices` | integer not null default 1 | 1–10 enforced by the API |
| `position` | integer not null default 0 | order within the owner |
| `menu_item_id` | integer null, FK `menu_items(id)` ON DELETE CASCADE | |
| `menu_section_id` | integer null, FK `menu_sections(id)` ON DELETE CASCADE | category defaults |
| check | `(menu_item_id IS NULL) <> (menu_section_id IS NULL)` | exactly one owner |

### `extras` (changed)

| column | change |
|---|---|
| `option_group_id` | integer null, FK `option_groups(id)` ON DELETE CASCADE |
| `position` | integer not null default 0 |

An extra with `option_group_id IS NULL` is an ungrouped extra, exactly as today. The existing
`menu_item_id` / `menu_section_id` columns keep their meaning so `MenuItem::getAllExtras()` and
every consumer keep working.

### `menu_item_translations` (changed)

| column | change |
|---|---|
| `description` | text null |

### `menu_sections_printers` (new)

| column | type |
|---|---|
| `menu_section_id` | integer, FK `menu_sections(id)` ON DELETE CASCADE |
| `printer_id` | integer, FK `printers(id)` ON DELETE CASCADE |
| PK | `(menu_section_id, printer_id)` |

### `menu_items` (changed)

| column | change |
|---|---|
| `in_stock` | boolean not null default true |

### Flag semantics (binding for 2b and the apps)

| Flag | Meaning | Design label |
|---|---|---|
| `is_active` | shown to waiters and guests on this menu | Active |
| `in_stock` | orderable; off = shown as out of stock | In stock |
| `is_archived` | retired; hidden from the admin list unless "archived" is shown; skipped on copy | (admin filter in 2b) |

---

## 2. Entities

### `Domain\Entities\OptionGroup` (new)

Fields: `id`, `title` (string), `isRequired` (bool), `maxChoices` (int), `position` (int),
`menuItem` (`?MenuItem`, `ManyToOne`, inversedBy `optionGroups`, join column
`menu_item_id`, onDelete CASCADE), `menuSection` (`?MenuSection`, same with `menu_section_id`),
`choices` (`OneToMany Extra`, mappedBy `optionGroup`, cascade persist, orphanRemoval,
`OrderBy position ASC`). Getters and setters for all; `addChoice(Extra)` sets the back-reference.
`getOwner(): MenuItem|MenuSection`.

### Changed entities

- `Extra`: `optionGroup` (`?OptionGroup`, `ManyToOne`, inversedBy `choices`, join column
  `option_group_id`, onDelete CASCADE) and `position` (int, default 0), with getters/setters.
  Constructor unchanged.
- `MenuItem`: `inStock` (bool, column `in_stock`, default true); `optionGroups`
  (`OneToMany OptionGroup`, mappedBy `menuItem`, cascade persist, orphanRemoval,
  `OrderBy position ASC`); `getOptionGroups()`, `setOptionGroups(Collection)`,
  `addOptionGroup(OptionGroup)`, `getInStock()`, `setInStock()`. `getUngroupedExtras()` returns
  the extras whose `optionGroup` is null.
- `MenuSection`: `optionGroups` (same mapping, mappedBy `menuSection`); `printers`
  (`ManyToMany Printer`, join table `menu_sections_printers`, join column `menu_section_id`,
  inverse `printer_id`); `getPrinters()`, `setPrinters()`, `getOptionGroups()`,
  `setOptionGroups()`, `addOptionGroup()`.
- `MenuItemTranslation`: `description` (`?string`, column `description`, type text, nullable)
  with getter/setter.
- `MenuItem::getEffectivePrinters()`: the item's printers if it has any, else its section's.

### Services

- `Domain\Services\CloneMenuItem`: also sets `inStock`, copies each translation's description,
  clones option groups (new `OptionGroup` per group, new `Extra` per choice, attached to the clone
  and the cloned group) and clones only the **ungrouped** extras in the flat loop, so no extra is
  duplicated.
- `Domain\Services\CloneMenuSection`: also copies printers and default option groups (same
  cloning rule), and keeps skipping archived items.
- `Domain\Services\MenuCopyService` (new): the copy semantics of the design, used by three
  endpoints.
  - `copyItems(MenuItem[] $items, Menu[] $targets, bool $overwrite): array{copied:int, skipped:int}`.
    For each target menu: find the section whose default-language name equals the source
    section's (case-insensitive, trimmed) or create one by cloning the source section without
    items; for each item, find an existing item in that section with the same default-language
    name; if found and `$overwrite`, replace its price, price unit, flags (except archived),
    translations, printers and option groups in place (id kept) and count as copied; if found and
    not `$overwrite`, count as skipped; else clone, append at the end, count as copied.
  - `copySection(MenuSection $section, Menu[] $targets, bool $overwrite)`: `copyItems` over the
    section's non-archived items, creating the section on the target if missing even when empty.
  - `copyMenu(Menu $source, Menu $target)`: clones every section of the source (active or not),
    each with its non-archived items, into the new menu (used by create-with-copy).
- `Domain\Services\DefaultLanguage` (new): `code(): string` reading `settings['defaultLanguage']`
  (added to `app/settings.php` as `'defaultLanguage' => 'el'`). **Superseded 2026-10-26:** sub-project 6
  moved the default onto `languages.is_default` and removed the setting; the service now exposes
  `language(): ?Language` and the API resolves the default by row. The API validates "name
  required" against this language; 2b labels the first field with it.

---

## 3. GraphQL (query only, both `/admin/graph-ql` and `/api/graph-ql`)

- New `OptionGroupType` (`OptionGroup`): `id`, `title`, `isRequired`, `maxChoices`, `position`,
  `choices: [Extra]`. Registered as `Types::optionGroup()`.
- `MenuItemType` adds `inStock: Boolean`, `optionGroups: [OptionGroup]`,
  `effectivePrinters: [Printer]`.
- `MenuSectionType` adds `printers: [Printer]`, `optionGroups: [OptionGroup]`.
- `MenuItemTranslationType` adds `description: String`.
- Existing fields, including `extras` and `allExtras`, are unchanged.

Every API write clears APCu (the admin GraphQL cache), as the Tables API does.

---

## 4. JSON API

Conventions as in sub-project 1: actions in `src/Application/Actions/Admin/Api/<Section>/`,
`JsonResponse::ok/error`, error codes `validation` 422 / `not_found` 404 / `conflict` 409 /
`bad_request` 400, `{id:[0-9]+}` patterns with fixed sub-paths registered first, writes need
`X-Requested-With: XMLHttpRequest`, `apcu_clear_cache()` after every write. Serializers in
`src/Application/Serializers/`.

### Serialized shapes

```
Language     {id, code: "el_GR", name}   // `code` is the full locale since 2026-10-25 sub-project 6 §1.7
PrinterRef   {id, name}
MenuSummary  {id, name, menuType, isActive, sectionCount, itemCount}
Menu         {id, name, menuType, isActive, sections: [Section], items: [Item]}
Section      {id, menuId, position, isActive, translations: {"2": {name}, "1": {name}},
              printerIds: [int], optionGroups: [OptionGroup], itemCount}
Item         {id, sectionId, position, price, priceUnit, isActive, inStock, isArchived,
              barcode, fiscalDepartment, isDrink, trackAvailableQuantity, availableQuantity,
              translations: {"2": {name, description}, "1": {...}},
              printerIds: [int],            // [] = follows the category
              optionGroups: [OptionGroup]}
OptionGroup  {id, title, isRequired, maxChoices, position,
              choices: [{id, name, price, position}]}
```

`translations` is keyed by **language id** (as of 2026-10-25 sub-project 6 §1.7 — two locales can share a
two-letter code) and contains every **active** language, with empty
strings where no translation row exists. Items are ordered by section position, then item
position, then id. Only groups are serialized; ungrouped extras are not part of `optionGroups`
(the legacy forms that create them are retired in 2b).

### Endpoints

| Method | Path | Body → Response |
|---|---|---|
| GET | `/admin/api/menus` | → `{menus: [MenuSummary], languages: [Language], printers: [PrinterRef], defaultLanguageId: 2}` (active languages and active non-utility printers) |
| POST | `/admin/api/menus` | `{name, menuType, copyFromMenuId?}` → 201 `{menu: Menu}`; 409 on duplicate name; copies via `MenuCopyService::copyMenu` |
| GET | `/admin/api/menus/{id}` | → `{menu: Menu}` (archived items included with `isArchived: true`) |
| PUT | `/admin/api/menus/{id}` | `{name?, menuType?, isActive?}` → `{menu: MenuSummary}` |
| PUT | `/admin/api/menus/{id}/sections/order` | `{ids}` → 204 (same rules as tables order) |
| POST | `/admin/api/menus/{id}/sections` | `SectionInput` → 201 `{section: Section}` appended last |
| PUT | `/admin/api/sections/{id}` | partial `SectionInput` → `{section: Section}` |
| DELETE | `/admin/api/sections/{id}` | → 204; 409 `conflict` "Η κατηγορία έχει ακόμη προϊόντα" while it has any item (archived included) |
| POST | `/admin/api/sections/{id}/copy` | `{targetMenuIds, overwrite}` → `{copied, skipped}` |
| POST | `/admin/api/sections/{id}/apply-default-groups` | → `{updated}`; adds to each non-archived item of the section a clone of every default group whose title the item does not already have |
| PUT | `/admin/api/sections/{id}/items/order` | `{ids}` → 204 (within that section) |
| POST | `/admin/api/sections/{id}/items` | `ItemInput` → 201 `{item: Item}` appended last; when `optionGroups` is absent the section's default groups are cloned onto the new item (design: "copied to every new item") |
| PUT | `/admin/api/items/{id}` | partial `ItemInput` → `{item: Item}`; `sectionId` moves the item to the end of the other section (same menu only) |
| DELETE | `/admin/api/items/{id}` | → 204; 409 `conflict` "Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το" when order entries reference it (pre-check via `OrderEntriesRepository::count(['menuItem' => …])`, FK catch as fallback) |
| POST | `/admin/api/items/copy` | `{ids, targetMenuIds, overwrite}` → `{copied, skipped}` (all ids must belong to one menu) |
| PUT | `/admin/api/items/stock` | `{ids, inStock}` → 204 |
| PUT | `/admin/api/items/archive` | `{ids, isArchived}` → 204 |

### Inputs and validation

`SectionInput`:
- `translations`: object keyed by **language id** (corrected 2026-10-26: sub-project 6 made a language's
  identity its row, so variants like `pt_PT`/`pt_BR` are distinct); an unknown or inactive id → 422; the
  default-language `name` is required (trimmed, 1–128) → 422 `fields.name`; other languages
  optional, empty string deletes the row.
- `printerIds`: array of ints; unknown or inactive printer → 422 `fields.printerIds`.
- `optionGroups`: array of `OptionGroupInput`; replaces all default groups.
- `isActive`: bool.

`ItemInput`:
- `translations`: as above, plus optional `description` per language (trimmed, ≤ 500).
  On update, languages omitted from the object are left untouched; a language present with an
  empty `name` and empty `description` deletes its row.
- `price`: number ≥ 0 → 422 `fields.price`; `priceUnit`: one of the `PriceUnit` values
  (2b offers `item` and `kg`).
- `isActive`, `inStock`, `isDrink`, `trackAvailableQuantity`: bool; `availableQuantity`:
  int ≥ 0 or null; `barcode`: string ≤ 64 or null; `fiscalDepartment`: int or null.
- `printerIds`: array of ints, `[]` = follow the category.
- `optionGroups`: array of `OptionGroupInput`; replaces all of the item's groups (their extras
  are deleted by cascade and recreated); ungrouped extras are untouched.
- `sectionId`: int, must belong to the item's menu → 422 otherwise.

`OptionGroupInput`: `{title (1–128), isRequired: bool, maxChoices: 1–10, choices: [{name (1–128), price ≥ 0}]}`;
a group with no choices → 422 `fields.optionGroups`; `maxChoices` is capped to the number of
choices on save when larger. Ids are not accepted; groups are always rewritten.

Non-array bodies → 400; unknown ids → 404; names are compared case-insensitively after
trimming for copy matching only (duplicates inside one section are allowed, as today).

### Removed or kept legacy routes

Nothing is removed in 2a. The legacy menu pages and their POST/GET routes keep working on the
new schema (they neither read nor write the new columns, except that `CreateMenuItem` sets
`inStock` to true through the entity default).

---

## 5. Permissions

`migrations/add_api_permissions_for_menus.php` inserts (or merges) rows for
`admin/api/menus`, `admin/api/sections` and `admin/api/items`, each carrying the roles of the
rows matching `/admin/menus`, following `add_api_permissions_for_tables.php`.

---

## 6. Migrations (`migrations/`, run manually, each idempotent, each with `--dry-run`)

1. `add_option_groups.php`: creates `option_groups`, adds `extras.option_group_id` and
   `extras.position`; then, inside the same transaction, for every item that has extras creates
   one group `Έξτρα` (optional, `max_choices` = number of extras, position 0) and attaches those
   extras with positions 1..n by id; the same for every section with extras. Skips entirely if
   the table exists. Prints counts of groups created and extras attached (`--dry-run` prints
   them without writing).
2. `add_menu_item_description.php`: adds `menu_item_translations.description`; for each
   translation row whose item's `custom_fields` is a JSON object, sets `description` to
   `print_menu_description_<code>` if present and non-empty, else `print_description_<code>`,
   where `<code>` is the first two letters of the language locale. Leaves `custom_fields`
   untouched. Skips if the column exists. Prints how many rows were filled.
3. `add_menu_sections_printers_and_in_stock.php`: creates `menu_sections_printers`; adds
   `menu_items.in_stock` default true. Skips each part that exists.
4. `add_api_permissions_for_menus.php` (section 5).

Deploy order: build → composer → run 1, 2, 3, 4 in this order (documented in CLAUDE.md).

---

## 7. Testing

Functional tests (`tests/Functional`, `DatabaseTestCase`, own rows, unique names):

- `MenusApiTest`: list shape (menus with counts, languages, printers, `defaultLanguageId`);
  create empty; create with copy (sections, items, groups, descriptions and printers copied;
  archived items skipped); duplicate name 409; update.
- `SectionsApiTest`: create with translations, printers and default groups; update replaces
  groups and clears a translation with an empty string; delete 409 with an item, 204 when empty;
  order; copy to two menus with and without overwrite; apply-default-groups adds only missing
  titles.
- `ItemsApiTest`: create (defaults from section groups when `optionGroups` absent); update
  partial (description, price per kg, printers empty = follow category, group replacement keeps
  ungrouped extras); move to another section; delete 204 and 409 when an order entry exists
  (skipped if none); order; copy with overwrite in place (id kept); bulk stock; bulk archive;
  validation 422 cases (missing default name, bad price, unknown printer, group without choices,
  maxChoices out of range).
- `GraphQlMenuFieldsTest`: `optionGroups`, `inStock`, `effectivePrinters`, translation
  `description`, section `printers` resolve on a prepared item (executing the schema directly as
  `OrderMutationsTest` does).

Unit tests: `OptionGroupInput` / `ItemInput` / `SectionInput` parsing and error maps;
`CloneMenuItem` clones groups without duplicating extras; `MenuCopyService` name matching
(case, whitespace).

Migrations: run on the DDEV database with `--dry-run` first, then for real; record the printed
counts before and after (expected: 314 item extras and 16 section extras attached, groups
created = number of distinct items and sections with extras; description rows filled ≈ 149).

---

## 8. Files (summary)

New: `src/Domain/Entities/OptionGroup.php`, `src/Domain/Services/MenuCopyService.php`,
`src/Domain/Services/DefaultLanguage.php`, `src/Application/GraphQl/Types/OptionGroupType.php`,
`src/Application/Serializers/{Menu,Section,Item,OptionGroup,Language,Printer}Serializer.php`,
`src/Application/Actions/Admin/Api/Menus/*.php`, `Api/Sections/*.php`, `Api/Items/*.php`,
four migrations, the tests above.

Changed: `src/Domain/Entities/{Extra,MenuItem,MenuSection,MenuItemTranslation}.php`,
`src/Domain/Services/{CloneMenuItem,CloneMenuSection}.php`,
`src/Application/GraphQl/Types/{Types,MenuItemType,MenuSectionType,MenuItemTranslationType}.php`,
`app/routes.php`, `app/dependencies.php` (new services), `app/settings.php` (`defaultLanguage`),
`CLAUDE.md` (migration order).
