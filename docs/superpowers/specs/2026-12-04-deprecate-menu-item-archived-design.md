# Deprecate the menu-item "archived" state — design

**Date:** 2026-12-04
**Scope:** the back-office Menus page and the menu-item model. Collapse the two hidden-state axes of a
menu item (`is_active` + `is_archived`) into one (`is_active`), and present the item list like the Staff
people table: inactive items hidden by default, revealed by a toggle.

## Intent & why

A menu item today carries **two** orthogonal "not fully on the menu" flags:
- `is_active` (boolean) — the lighter "temporarily off".
- `is_archived` (boolean) — the stronger "removed from the menu but kept", which is **also** excluded from
  printer routing and from the floor.

The floor requires **both** (`MenuItemsRepository`: `isActive = true AND isArchived = false`); the live `Pass`
section has 285 items — 20 archived, 46 merely inactive, 219 live. Two axes for "hidden" is one too many. The
owner wants **one** axis: active vs inactive. Archived goes away; inactive becomes the single hidden state,
hidden by default in the list with a "show inactive" toggle (exactly the Staff pattern).

## Decisions (owner-answered + my stated calls)

- **Archived items become inactive.** A migration sets `is_active = false` for every `is_archived = true` item,
  so they stay off the floor and are hidden-by-default (revealable by the toggle). Nothing is deleted; order
  history links intact. (Owner choice.)
- **The `is_archived` column is dropped** — a one-way migration, after the code deploy. (Owner choice.)
- **One rule for the collapse (my call):** everywhere the code meant "non-archived", it now means **active**.
  Inactive is the single hidden state. So the floor, `SectionRouting::liveItems()`, recipe-link counts, the
  translation-progress "in-use items" count, item copy/clone, the printer-delete orphan guard, and
  default-group application all key on `is_active` instead of `!is_archived`. (`MenuItemsRepository` and
  `RecipesRepository` already required `is_active` alongside `!is_archived`, so for them this is just dropping
  the archived half.)
- **The list mirrors Staff (my call):** a local `showInactive` ref (default `false`), `visibleRows` filters out
  inactive items unless shown, and a toggle button under the table reading `menus.showInactive ({n})` /
  `menus.hideInactive` — the same shape as `PeopleTable.vue` and the same `el.js` copy pattern
  (`staff.showInactive`/`hideInactive`). The item drawer keeps its existing `is_active` toggle
  (`menus.item.active`); the **Archive/Restore** button and **Bulk-archive** bar are removed, and the
  **`?archived=1`** view/filter/URL-state is removed.
- **`in_stock` is untouched** — it is a third, unrelated flag (temporary 86'ing) and stays.

## Deploy order (bracketed migrations — avoids any window where archived items read as active)

1. **Before the code:** `migrations/deactivate_archived_menu_items.php` — `UPDATE menu_items SET is_active =
   false WHERE is_archived = true`. Safe under the old code (an archived item set inactive is still hidden by
   `isActive AND !isArchived`); idempotent; `--dry-run` prints the affected count (≈20 in Pass + others).
2. **Deploy the code** (entity no longer maps `isArchived`; all read/write paths updated; new toggle;
   `frontend` rebuilt).
3. **After the code:** `migrations/drop_menu_item_is_archived.php` — `ALTER TABLE menu_items DROP COLUMN
   is_archived` (IF EXISTS; idempotent; `--dry-run` prints the live archived/active counts before dropping).
   This is the one-way, irreversible step; it runs **after** the entity stops mapping the column (the
   `drop_printer_role` precedent). Rollback note in the file: re-add nullable `is_archived default false`
   (data is gone; every former value is recoverable only from step-1's dry-run output, which the owner keeps).

Both use `migrations/lib/migration_bootstrap.php`, support `--dry-run`, and are idempotent.

## Backend footprint (the builder's map)

- `src/Domain/Entities/MenuItem.php` — remove the `is_archived` column mapping, `$isArchived`,
  `getIsArchived()`/`setIsArchived()`. (Done in the code deploy; the column still exists until step 3, which
  Doctrine simply ignores once unmapped.)
- `src/Domain/Repositories/MenuItemsRepository.php:35` — `WHERE mi.isActive = true AND mi.isArchived = false`
  → `WHERE mi.isActive = true`.
- `src/Domain/Services/SectionRouting.php` — `liveItems()` filters `isArchived = false` → `isActive = true`;
  the DQL `AND mi.isArchived = false` (≈:128) → `AND mi.isActive = true`; update the prose comments
  (non-archived → active; the "20 archived / 46 inactive" note becomes "inactive items are out").
- `src/Application/Serializers/MenuSerializer.php` — drop `archivedCount` and the archived/items split; `items`
  count becomes all items of the menu (there is no archived split any more). Check `countsByMenu()` consumers.
- `src/Domain/Repositories/MenusRepository.php:24-39` — `countsByMenu()` drops the
  `FILTER (WHERE is_archived …)` columns; return `{sections, items}` (items = all items, or active — **items =
  all**, matching the old "items" which was non-archived; with archived gone, all items is the natural total).
- `src/Application/Serializers/MenuSectionSerializer.php` — `itemCount` stays "every item" (now there is no
  archived subset); update the comments that explain archived vs the printer derivations (derivations already
  come from `liveItems()`, which now = active).
- `src/Application/Serializers/MenuItemSerializer.php` — drop the `isArchived` field from the item payload.
- `src/Application/Serializers/RecipeSerializer.php:45` — `getIsActive() && !getIsArchived()` → `getIsActive()`.
- `src/Domain/Repositories/RecipesRepository.php:56` — `is_active AND NOT is_archived` → `is_active`.
- `src/Application/Actions/Admin/Api/Items/BulkArchive.php` — **delete** the action; remove its route
  (`app/routes.php:231` `PUT /api/items/archive`) and the `use …BulkArchive` import (`:91`). `BulkStock`
  stays.
- `src/Application/Actions/Admin/Api/Items/CreateItem.php:44` — remove `setIsArchived(false)`.
- `src/Application/Actions/Admin/Api/Items/CopyItems.php` — drop the archived skip; copy **active** items
  (skip inactive), reporting skipped inactive the way it reported skipped archived (or simply copy all — see
  "builder's calls"); keep the response shape.
- `src/Domain/Services/MenuCopyService.php` — the `!getIsArchived()` filters (≈:68, :102) → `getIsActive()`.
- `src/Domain/Services/CloneMenuItem.php:24` / `CloneMenuSection.php` — remove the `setIsArchived(false)` line.
- `src/Application/Actions/Admin/Api/Sections/ApplyDefaultGroups.php:29` — `getIsArchived()` skip →
  `!getIsActive()` skip (apply to active items).
- `src/Application/Actions/Admin/Api/Printers/DeletePrinter.php:143` — the orphan-count `getIsArchived()` skip
  → `!getIsActive()` skip (count active items).
- `src/Application/Actions/Admin/Api/Languages/LanguageApiSupport.php:151` — `NOT COALESCE(is_archived,false)`
  → `is_active` (translation progress counts the active items). (Behavior note: the ≈46 inactive items leave
  the translation-progress denominator — intended under the one-axis model.)
- **Leave `src/Application/Actions/Admin/Reports.php:102`** — its "an archived menu" is a MENU-level comment
  (menus have no `is_archived`), out of scope. The builder confirms it reads no item `is_archived` and leaves
  it.
- **Audit**: grep `isArchived`/`is_archived`/`getIsArchived` across `src/` after the change — zero item
  references should remain (migrations excepted).

## Front-end footprint (`frontend/src/admin/sections/menus/`)

- **Remove archived everywhere**: the `?archived=1` URL-state and view (`useMenus.js`, `MenusApp.vue`,
  `menus.js`), the bulk-archive bar/action, the item-drawer **Archive/Restore** button
  (`ItemDrawer.vue:107-108,153` + the `onArchive` prop), the archived chips/counts on menu cards and the
  category drawer, and the `isArchived` field anywhere it is read.
- **Add the Staff toggle** to the item list (`ItemsTable.vue`): a local `showInactive` ref, `visibleRows`
  hiding `isActive === false` rows unless shown, and a toggle button (`data-test="toggle-inactive"`) under the
  table with the inactive count — a straight port of `PeopleTable.vue:17,42,79-80`.
- `el.js`: remove the menus archived strings (`menus.*.archived`, `menus.item.archive`, `menus.item.restore`,
  the archived/restored toasts); add `menus.showInactive ({n})` / `menus.hideInactive` (copy identical to
  `staff.*`). Leave `menus.item.active`/`activeHint`.
- The item drawer's `is_active` toggle is unchanged.
- Rebuild: `cd frontend && npm run build`.

## Tests

- Backend: update every test asserting `isArchived`/archived behavior to the active-only rule; a floor/routing
  test proving an **inactive** item is out of the floor query and out of `liveItems()`; `CopyItems`/clone tests
  for the active-only copy; remove `BulkArchive`'s tests and its route-registration assertion. A migration
  smoke test is not required (standalone scripts), but `deactivate_archived_menu_items.php` must be idempotent
  and `--dry-run`-safe.
- Front-end: `ItemsTable.test.js` gains the show/hide-inactive toggle tests (mirror `PeopleTable`'s);
  `ItemDrawer.test.js`/`MenusApp.test.js`/`useMenus.test.js`/`menus.test.js` drop all archived cases; nothing
  should reference `isArchived` after.
- Full `ddev exec vendor/bin/phpunit` + `cd frontend && npx vitest run` + `npm run build` green.

## Non-goals / anti-goals

- No change to `in_stock` (the 86'ing flag) or to menu/section-level activity.
- Do not delete archived items; do not make them active (they become inactive).
- Do not touch the Reports menu-filter comment or any non-menu-item use of the word "archived".
- Anti-goal: an archived item silently reappearing on the floor — prevented by running step-1 before the code.

## Builder's open calls (minor, settle and note)

- `CopyItems`: whether to copy active items only (skip inactive, reporting the skip like the old archived skip)
  or copy all. **Decision: copy active only, skip inactive** — the old behavior skipped the removed items, and
  inactive is now that set; keep the `{copied, skipped}` shape.
- `MenusRepository::countsByMenu()` "items": **all items** (there is no archived subset to exclude any more).
