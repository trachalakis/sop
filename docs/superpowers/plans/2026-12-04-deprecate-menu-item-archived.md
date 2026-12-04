# Deprecate the menu-item archived state — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task.

**Goal:** Collapse a menu item's two hidden-state flags (`is_active` + `is_archived`) into one (`is_active`), hide inactive items by default in the list with a Staff-style toggle, and drop the `is_archived` column.

**Architecture:** "non-archived" becomes "active" everywhere; inactive is the single hidden state. Code deploy stops mapping/using `is_archived`; two bracketed migrations (deactivate-before, drop-after) move the data and remove the column.

**Tech Stack:** PHP 8.4 / Slim / Doctrine ORM 3 / PostgreSQL; Vue 3.5 / Vite / Vitest.

**Spec:** `docs/superpowers/specs/2026-12-04-deprecate-menu-item-archived-design.md` (read it — it carries the exact file list and rules)

## Global Constraints

- Every place that filtered `!is_archived` / `getIsArchived()` now keys on `is_active` / `getIsActive()`. `MenuItemsRepository` and `RecipesRepository` already required `is_active`, so there it is just dropping the archived half.
- Do NOT touch `in_stock`, menu/section-level activity, or `Reports.php`'s menu-level "archived" comment.
- `in_stock` and `is_active` remain; only `is_archived` is removed.
- After Task 1, `grep -rn "isArchived\|is_archived\|getIsArchived" src/` returns nothing outside `migrations/`.
- Greek copy via `el.js` / `|_` literals as the surrounding code already does; mirror `staff.showInactive`/`hideInactive` verbatim in wording.

## Review Focus

- An **inactive** (formerly archived) item must not appear on the floor: `MenuItemsRepository` floor query and `SectionRouting::liveItems()` both exclude `is_active = false`. (Task 1 tests.)
- Section `printerIds`/derived routing now reflect **active** items; a section with only inactive items derives empty. (Task 1 tests.)
- The list hides inactive items until the toggle is pressed, and the toggle shows the correct inactive count. (Task 2 tests.)
- `CopyItems`/clone skip inactive items and keep their response shape. (Task 1 tests.)
- Migration 1 is idempotent and `--dry-run`-safe; migration 2 drops only if the column exists. (Task 3.)

---

### Task 1: Backend collapse

**Files:** per the spec's "Backend footprint" — `MenuItem.php`, `MenuItemsRepository.php`, `SectionRouting.php`, `MenuSerializer.php`, `MenusRepository.php` (`countsByMenu`), `MenuSectionSerializer.php`, `MenuItemSerializer.php`, `RecipeSerializer.php`, `RecipesRepository.php`, `CreateItem.php`, `CopyItems.php`, `MenuCopyService.php`, `CloneMenuItem.php`, `CloneMenuSection.php`, `ApplyDefaultGroups.php`, `DeletePrinter.php`, `LanguageApiSupport.php`; **delete** `BulkArchive.php`; edit `app/routes.php` (drop the `use` + the `PUT /api/items/archive` route). Tests: the matching `tests/` files.

**Interfaces:**
- Produces: item API payloads no longer carry `isArchived`; `MenuSerializer` output drops `archivedCount`; `countsByMenu()` returns `{sections, items}` (items = all items). Task 2 consumes these.

**Steps:** TDD each change. Keep `MenuItem` mapping removal in this task (column still exists until Task 3; Doctrine ignores it unmapped). Update/trim tests to the active-only rule; remove `BulkArchive` tests + its route-registration assertion. End with the `grep` audit (Global Constraints) returning clean, full `phpunit` green, and a commit.

**Settle (my calls, from the spec):** `CopyItems` copies active items only (skip inactive), same `{copied, skipped}` shape; `countsByMenu` "items" = all items.

### Task 2: Front-end collapse + Staff-style inactive toggle

**Files:** `frontend/src/admin/sections/menus/` — `ItemsTable.vue` (add toggle), `ItemDrawer.vue` (remove Archive/Restore + `onArchive`), `MenusApp.vue`, `useMenus.js`, `menus.js` (remove `?archived` state/view/bulk-archive), `CategoryDrawer.vue` (remove archived chips/counts); `frontend/src/admin/messages/el.js`. Tests: the matching `*.test.js`.

**Interfaces:**
- Consumes: Task 1's payloads (no `isArchived`, no `archivedCount`).

**Steps:** Port the Staff toggle from `PeopleTable.vue:17,42,79-80` into `ItemsTable.vue` (`showInactive` ref, `visibleRows` filtering `isActive === false`, `data-test="toggle-inactive"` button with the inactive count). Remove every archived surface and the `?archived=1` URL-state. In `el.js` remove the menus archived strings and add `menus.showInactive`/`hideInactive` (wording identical to `staff.*`). Keep the drawer's `is_active` toggle. TDD; drop all archived test cases; `npx vitest run` green and `npm run build` succeeds; commit.

### Task 3: The two migrations

**Files:** Create `migrations/deactivate_archived_menu_items.php` and `migrations/drop_menu_item_is_archived.php` (both use `migrations/lib/migration_bootstrap.php`, support `--dry-run`, idempotent).

**Steps:**
- `deactivate_archived_menu_items.php`: `UPDATE menu_items SET is_active = false WHERE is_archived = true`; `--dry-run` prints the affected count and rolls back; idempotent (a second run affects 0). Header comment: run **before** the code deploy.
- `drop_menu_item_is_archived.php`: `ALTER TABLE menu_items DROP COLUMN IF EXISTS is_archived`; `--dry-run` prints the live active/archived counts then rolls back; idempotent (no column → prints that and exits 0). Header comment: run **after** the code deploy; irreversible; rollback = re-add nullable `is_archived default false` (data gone).
- No automated test; the controller runs each with `--dry-run` and inspects output before any real run. Commit.

## Self-review notes

- Spec coverage: Task 1 = backend map; Task 2 = frontend map; Task 3 = both migrations. Deploy order (step1 before code, step3 after) is enforced by the migration header comments + the controller running them in order.
- The only cross-task interface is the item payload losing `isArchived`/`archivedCount` — Task 2 must not read them.
