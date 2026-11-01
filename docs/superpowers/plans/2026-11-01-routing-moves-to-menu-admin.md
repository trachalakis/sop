# Routing moves to menu administration — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Take routing off the Printers page and give it to menu administration — a section may name default printers, an item may override them — while nothing about what prints changes on the day it ships.

**Architecture:** Delete the routing matrix and the `role` column; keep one read-only service for "what prints on this printer"; make `menu_sections_printers` a real inherited default by aliasing seven per-item GraphQL/PHP reads to `effectivePrinters`; then give the category drawer an editable section list beside its existing derived line, and the item drawer an honest inheritance display.

**Tech Stack:** PHP 8.4, Slim 4, Doctrine ORM 3, PostgreSQL 17, PHPUnit 11; Vue 3.5 `<script setup>`, Vite 6, Vitest 3.

**Spec:** `docs/superpowers/specs/2026-11-01-routing-moves-to-menu-admin-design.md`

## Global Constraints

- **Alias, never rename.** Every per-item query becomes `printers: effectivePrinters { … }`. `receipt-canvas.js` and the two hand-written filters read `menuItem.printers` **by name**; a rename breaks all three copies of the routing rule, only one of which is named anywhere.
- **Nothing about what prints changes on day one.** `menu_sections_printers` stays empty, every item keeps its own list, and **no routing data is migrated** (the owner's decision; a roll-up was available and declined).
- **An empty item list means inherit** (the owner's decision). The 4 items with no printers today will print once their category has a default.
- **The code ships before the column drop.** `Printer::$role` is a non-nullable mapped column.
- **Never filter or select on `printers.role`** — it is being removed. `is_receipt_printer` is the real flag and drives the composer's three branches (`receipt-canvas.js:106,119,165`).
- **Never alter the database schema** except through the two migration scripts in Tasks 1 and 2; **never run a migration without `--dry-run` first**.
- **Never write to the database outside the rolled-back transaction** `tests/Support/DatabaseTestCase.php` provides. The install's 4 printers, 37 print jobs, **859 `menu_items_printers` rows (853 live items, 5 orphans, no FK on either column)** and 0 `menu_sections_printers` rows are the owner's **live data** — read them, never modify them.
- Error bodies `{"error":{"code","message","fields"?}}`; codes `validation` 422, `not_found` 404, `conflict` 409, `bad_request` 400. Writes need `X-Requested-With: XMLHttpRequest`.
- Greek user-visible strings via `|_` (PHP/Twig) or `messages/el.js` (Vue), with a **literal** operand only.
- Every printer or routing write goes through a `flush()` that clears APCu **after** the commit; the waiter apps read a 43,200-second cache.

## Review Focus

1. **A section default naming a parked printer.** `printersFor()` accepts any stored id, so a section may name an inactive printer — but the waiter apps' top-level `printers` query filters `isActive`, so its items would inherit a printer the composer then filters out and **print nowhere, silently**. → Task 5.
2. **A `sectionId` change and a `printerIds` change in one save.** `ItemDrawer` can send both; for an inheriting item the category change re-routes it. Which wins, and does the warning fire on the *draft* section? → Task 7.
3. **The 5 orphan `menu_items_printers` rows.** Task 3's union DQL joins items; an orphan row references an item that does not exist. It must neither appear in `sectionsForPrinter()` nor crash it. → Task 3.
4. **An archived item in a section with a default.** It inherits for the serializer's counts but can never reach a ticket. The counts must say which population they mean. → Task 4.
5. **A section default removed after items were cleared to inherit it.** Those items silently print nowhere, with no screen reporting a change. → Task 6 (the drawer must say how many items inherit before the list is emptied).

---

## Task 1: Clear the ground — delete the matrix, starting with the two tests that throw

Two tests **throw rather than fail** once files are gone, which makes every later run noise, so they are handled in this task's first step.

**Files:**
- Delete: `frontend/src/admin/sections/printers/RoutingMatrix.vue` + `.test.js`, `src/Application/Actions/Admin/Api/PrinterRoutes/{ListRoutes,UpdateRoute,ApplyToAllMenus}.php`, `src/Application/Actions/Admin/Api/PrinterRoutes/RouteMatrix.php`, `tests/Functional/PrinterRoutesApiTest.php`
- Modify: `frontend/tests/styles.test.js:201-206,239`, `frontend/src/admin/sections/printers/PrintersApp.vue`, `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `frontend/src/admin/styles/tokens.css`, `app/routes.php`, `tests/Functional/AdminRoutesTest.php:234-246`
- Create: `migrations/remove_printer_routes_permission.php`

**Interfaces:**
- Produces: `PrintersApp.vue` with no tab bar, reading only `?printer=` — the shape Task 8 of the previous sub-project left before Task 9 wrapped it.

- [ ] **Step 1: Remove the two styles-test assertions first.** `styles.test.js:239` `readFileSync(… 'RoutingMatrix.vue')` and `:201-206`'s `.bo-routes` rules. Run `cd frontend && npm test` and confirm it still passes **before** deleting anything else, so a later red run means your change rather than a missing file.

- [ ] **Step 2: Delete the Vue matrix, the tab bar, its copy and its CSS.** `RoutingMatrix.vue` and its test; `PrintersApp.vue` back to the card grid and `?printer=` only; the `printers.routing.*` keys in `el.js`; the `.bo-routes*` rules and the `--bo-unrouted-bg` token.

- [ ] **Step 3: Run `npm test` and `npm run build`.** Expected: PASS, and no `printers.routing.*` key referenced anywhere (`grep -r "printers.routing" frontend/src` returns nothing).

- [ ] **Step 4: Delete the three API actions, `RouteMatrix`, their routes and `PrinterRoutesApiTest`**, and update `AdminRoutesTest.php:234-246` to assert the three `printer-routes` patterns resolve for **no** verb, in the style of the staff and languages entries already there.

- [ ] **Step 5: Write `migrations/remove_printer_routes_permission.php`** following `migrations/add_api_permissions_for_printers.php`'s shape — `migrations/lib/migration_bootstrap.php`, `--dry-run`, idempotent, printing what it will remove. It deletes the `admin/api/printer-routes` row only; `/admin/printers` and `admin/api/printers` stay.

- [ ] **Step 6: Rehearse with `--dry-run`, read the output, apply, then run it again** to confirm the second run reports nothing to remove.

- [ ] **Step 7: Run the whole PHP suite, then commit.**

---

## Task 2: Drop `printers.role`

**Files:**
- Delete: `src/Domain/Enums/PrinterRole.php`, `tests/Functional/PrinterRoleColumnTest.php`, `tests/Functional/PrinterRoleMigrationTest.php`, `tests/Unit/PrinterRoleTest.php`
- Modify: `src/Domain/Entities/Printer.php`, `src/Application/Serializers/PrinterSerializer.php:105`, `src/Application/Actions/Admin/Api/Printers/PrinterInput.php`, `frontend/src/admin/sections/printers/PrinterDrawer.vue` + `.test.js`, `frontend/src/admin/messages/el.js`, `tests/Functional/PrintersApiTest.php`, `tests/Functional/PrintersWriteApiTest.php`
- Create: `migrations/drop_printer_role.php`

**Interfaces:**
- Produces: a `Printer` with no `role`; `PrinterInput` taking `isReceiptPrinter` and `isUtilityPrinter` as plain booleans.

- [ ] **Step 1: Write the failing tests** in `tests/Functional/PrintersWriteApiTest.php`:

```php
public function test_a_printer_is_created_with_the_receipt_flag_and_no_role(): void
public function test_the_receipt_flag_is_editable_on_its_own(): void      // PUT {isReceiptPrinter:true} alone
public function test_the_utility_flag_is_editable_on_its_own(): void      // the shopping-lists app's flag
public function test_no_payload_field_is_named_role(): void               // assert the exact key list
```

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Remove the column's mapping and accessors** from `Printer` (`getRole`, `setRole`, the `#[ORM\Column]`), delete `PrinterRole`, drop `role` from `PrinterSerializer`'s payload, and change `routeNames()`'s bill branch at `:105` from `getRole() === PrinterRole::bill` to `getIsReceiptPrinter()`.

- [ ] **Step 4: Replace the drawer's role radio with a receipt toggle.** Label it for what it does — bills and receipts — not as a role name, beside the existing utility toggle. Delete the role note that Ruling 17's sibling added, since there is no longer a label to explain.

- [ ] **Step 5: Delete the three role test files** and the role assertions in `PrintersApiTest.php` (25 hits, including the shell test at `:615`) and `PrintersWriteApiTest.php` (55 hits).

- [ ] **Step 6: Write `migrations/drop_printer_role.php`** — `--dry-run`, idempotent via `DROP COLUMN IF EXISTS`, and it **prints the per-role counts before dropping** so the data is recorded in the output. Its docblock states that the values are reconstructible from `is_receipt_printer` (bill iff receipt, else kitchen — no `bar` row exists), so re-adding the column is lossless.

- [ ] **Step 7: Run the whole suite and `npm test` to PASS, THEN rehearse and apply the migration** — in that order, because `role` stops being mapped in step 3 and the column must not go first. Run it twice.

- [ ] **Step 8: Commit.**

---

## Task 3: `SectionRouting` — one read-only service, with the widened rule

**Files:**
- Rename: `src/Domain/Services/CategoryRouting.php` → `src/Domain/Services/SectionRouting.php`
- Delete: `tests/Functional/CategoryRoutingTest.php`
- Create: `tests/Functional/SectionRoutingTest.php`
- Modify: `src/Application/Serializers/PrinterSerializer.php`, `src/Application/Actions/Admin/Api/Sections/SectionWriter.php`, `src/Application/Serializers/MenuSectionSerializer.php`

**Interfaces:**
- Produces: `SectionRouting::sectionsForPrinter(Printer): MenuSection[]`, `::routesOf(MenuSection): Printer[]` (static), `::stateOf(MenuSection, Printer): string` (static), `::STATE_*`. **No write methods** — `setForSection()`, the governed set, the preservation rule, the mirror write and `statesOf()` all go.
- **Overlap to expect:** Task 2 already edited `PrinterSerializer::routeNames()` (its bill branch, from `getRole()` to `getIsReceiptPrinter()`); this task edits the *same method* again for the widened rule. Neither undoes the other — one changes which printers get the fixed bill label, the other which sections are reported for a non-bill printer.

- [ ] **Step 1: Write the failing tests** in `tests/Functional/SectionRoutingTest.php`:

```php
public function test_a_printer_named_only_by_a_section_reports_that_section(): void   // the widened half
public function test_an_item_with_its_own_printers_does_not_inherit(): void           // so its section is NOT reported for the section's printer
public function test_an_archived_item_is_excluded_from_both_halves(): void
public function test_an_orphan_routing_row_neither_appears_nor_crashes(): void         // Review Focus 3
public function test_the_four_cell_states_are_still_distinguished(): void              // routesOf/stateOf keep the derived line honest
```
The second is the one that matters: a fixture where the section's printer and the item's own printer are **the same** cannot tell the union from the item half.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Rename the service and delete its write half.** Keep `sectionsForPrinter()`, `routesOf()`, `stateOf()` and the state constants; remove everything the matrix needed.

- [ ] **Step 4: Widen `sectionsForPrinter()`'s DQL** to the existing predicate `OR`'d with `:printer MEMBER OF ms.printers AND SIZE(mi.printers) = 0`, so a printer named only by a section is reported. Orphan rows must not reach it — the query joins `menu_items`, so an orphan's missing item excludes it; assert that rather than assume it.

- [ ] **Step 5: Remove `SectionWriter`'s `printerIds` refusal** — both the `validate()` error and the `apply()` guard, and the `ROUTING_MOVED` constant. Task 4 gives it a real field to write. **Delete the test that pins the refusal** (`tests/Functional/SectionsApiTest.php:24-25`, which asserts the exact `ROUTING_MOVED` message) — it is the one test on this branch written to prove a behaviour this sub-project reverses, so leaving it would red the suite for the right reason at the wrong moment.

- [ ] **Step 6: Run to PASS, then the whole suite. Commit.**

---

## Task 4: The section's own list — serializer field and writer

**Files:**
- Modify: `src/Application/Serializers/MenuSectionSerializer.php`, `src/Application/Actions/Admin/Api/Sections/{SectionWriter,SectionInput}.php`
- Test: `tests/Functional/SectionsApiTest.php`, `tests/Functional/MenuSerializersTest.php`

**Interfaces:**
- Consumes: Task 3's `SectionRouting`.
- Produces: `GET`/`PUT /admin/api/sections` carrying **`ownPrinterIds`** — the section's own list — alongside the existing derived `printerIds` and `partialPrinterIds`, whose meaning is unchanged.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_payload_carries_the_sections_own_list_and_its_items_derived_list_separately(): void
public function test_setting_the_sections_own_list_leaves_menu_items_printers_untouched(): void   // the difference from everything the matrix did
public function test_an_unknown_printer_id_is_422(): void
public function test_a_parked_printer_can_be_named_by_a_section(): void          // printersFor() accepts any stored id
public function test_the_derived_line_still_reports_a_partial_section(): void
```
The second must count rows in `menu_items_printers` before and after, not just read the payload back.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Add `ownPrinterIds` to `MenuSectionSerializer`** from `$section->getPrinters()`. **Do not change `printerIds`' meaning** — it stays the items' derived union, with `partialPrinterIds` beside it, because a shipped consumer reads it and §1.2 requires the drawer to show both.

- [ ] **Step 4: Accept `ownPrinterIds` in `SectionInput` and apply it in `SectionWriter`** via `$section->setPrinters(new ArrayCollection(...))`, validating ids through `MenuApiSupport::printersFor()` exactly as `ItemWriter:24` does, with the same `Άγνωστος εκτυπωτής` message. `MenuSection` has only `setPrinters(Collection)`, so replace wholesale.

- [ ] **Step 5: Document which population each count means** in the serializer: `itemCount` is every item, the derived lists are non-archived only (Review Focus 4).

- [ ] **Step 6: Run to PASS, then the whole suite. Commit.**

---

## Task 5: Make inheritance real — seven reads, the alias, and the floor

**This is the riskiest task in the sub-project.** Everything above is reversible from the UI; this is what puts paper in the kitchen. The previous draft of the spec got the inventory wrong in both directions, so the table below is verified twice.

**Files:**
- Modify: `src/templates/orders_app/create_order.twig:657`, `src/templates/orders_app/update_order.twig:904,944`, `src/templates/users_app/create_order.twig:436`, `src/templates/take_out_app/create_order.twig:403`, `src/templates/take_out_app/update_order.twig:250`, `src/Application/Actions/TakeOutApp/AcceptRequest.php:115`, `src/templates/orders_app/catch_of_the_day.twig:53`, and the three dead reads (`orders_app/print_order_receipt.twig:270`, `orders_app/order_payment.twig:179`, `admin/view_order.twig:215`)
- Modify: `src/Domain/Repositories/MenuSectionsRepository.php` (fetch-join)
- Test: `tests/Functional/EffectivePrintersTest.php` (create), `tests/Functional/GraphQlQueryValidationTest.php` (create)

**Interfaces:**
- Consumes: `MenuItem::getEffectivePrinters()`, which already returns the item's own list when non-empty and the section's otherwise. **No new logic.**

- [ ] **Step 1: Write the failing tests** in `tests/Functional/EffectivePrintersTest.php`. Every one needs **three items in one section** — one inheriting, one overriding with a **different** printer, one with an empty list — because a fixture whose section printer and item printer are the same cannot tell inheritance from override:

```php
public function test_day_one_is_byte_identical_with_no_section_printers(): void   // the claim the floor rests on
public function test_an_item_with_no_printers_inherits_its_sections(): void
public function test_an_item_with_its_own_printers_overrides(): void
public function test_an_item_and_a_section_both_empty_prints_nowhere(): void
public function test_a_section_naming_a_parked_printer_is_reported_but_the_floor_filters_it(): void  // Review Focus 1
public function test_accept_request_builds_its_printers_key_from_the_effective_list(): void
```
The parked-printer case is the sharpest: the waiter apps' top-level `printers` query filters `isActive`, so an inherited parked printer yields a ticket that prints nowhere. Assert what the payload says **and** that the composer's filter would drop it, so the gap is recorded rather than discovered.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Alias all six live queries** to `printers: effectivePrinters { … }`, keeping each query's existing field selection. **Alias, never rename** — `receipt-canvas.js:109,155`, `orders_app/update_order.twig:1214` and `take_out_app/update_order.twig:404,444` read `menuItem.printers` by name and must need no change.

- [ ] **Step 4: Change `AcceptRequest.php:115`** to `$menuItem->getEffectivePrinters()`; its `'printers'` key is built by hand, so only the value source moves.

- [ ] **Step 5: Alias the three dead reads too**, each with a one-line comment that the path does not route (`receipt-builder.js` has no printer logic; `order_payment.twig` never prints) so nobody later reads their presence as evidence the path works.

- [ ] **Step 6: Fix `catch_of_the_day.twig:53`** — `hasReceiptPrinter` → `isReceiptPrinter`. The whole document is currently rejected, so `menuItems` is lost too and that screen prints a blank sheet.

- [ ] **Step 7: Write `tests/Functional/GraphQlQueryValidationTest.php`** holding the query strings this task edits and running `GraphQL\Validator\DocumentValidator` over each against `new Schema(['query' => new AdminQueryType])`. Scoped to these queries: a general extractor for template literals with `${…}` interpolation is not in this sub-project. This is the test that would have caught step 6's bug.

- [ ] **Step 8: Add the fetch-join and a cost budget.** `getEffectivePrinters()` dereferences the lazy `$menuSection` and then its lazy `printers`, so an uncached `order(id:)` can cost two extra queries per entry; `MenuSectionsRepository.php:47` already carries a fetch-join added for this reason. Pin the cost with `tests/Support/QueryLog.php` — note it shares the test transaction's PDO handle, so a `QueryLog` test can only **read**.

- [ ] **Step 9: Run the whole suite and `npm test` to PASS, then `npm run build`. Commit.**

---

## Task 6: The category drawer — two lines, one of them editable

**Files:**
- Modify: `frontend/src/admin/sections/menus/CategoryDrawer.vue` + `.test.js`, `frontend/src/admin/sections/menus/menus.js`, `frontend/src/admin/messages/el.js`

- [ ] **Step 1: Write the failing component tests:**

```js
it('edits the category default and sends ownPrinterIds')
it('shows what its items route to, read-only, beside the editable default')
it('marks a partial route in the read-only line')
it('says how many items inherit before the default is emptied')   // Review Focus 5
it('renders no checkbox for the derived line')
```
The second and fifth are the point: on day one the editable default is empty on all 72 categories while the derived line names real printers on 65 — a drawer showing only the first reads as broken.

- [ ] **Step 2: Run to verify failure.** `cd frontend && npm test`

- [ ] **Step 3: Build the two lines** — the editable section default from `ownPrinterIds`, and the existing read-only derived line from `printerIds`/`partialPrinterIds` with its partial marker — labelled so the difference is legible without the spec.

- [ ] **Step 4: Warn before emptying a default that items inherit.** Name the count, because those items then print nowhere and no other screen reports it.

- [ ] **Step 5: Run `npm test` to PASS, then `npm run build`. Commit.**

---

## Task 7: The item drawer — inheritance, and the warning on a category change

**Files:**
- Modify: `frontend/src/admin/sections/menus/{ItemDrawer,PrinterChips}.vue` + tests, `frontend/src/admin/sections/menus/menus.js:89`, `frontend/src/admin/messages/el.js`

- [ ] **Step 1: Write the failing component tests:**

```js
it('shows the category default as inherited, naming the category, when the item has none')
it('shows the items own printers when it has them')
it('says that clearing the list opts into the category default')
it('warns when a category change would re-route an inheriting item, naming the new printers')  // Review Focus 2
it('follows the draft section, not the saved one')
it('shows inherited names in the item list prints line')   // menus.js:89
```
The fourth and fifth go together: the drawer can change `sectionId` and `printerIds` in one save, so the chips must follow `draft.sectionId`.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Restore the inheritance display**, which Ruling 17 removed with the note that it must come back "together with the composer change that would make it true" — Task 5 is that change. An item with no list of its own shows its section's, labelled as inherited; an item with its own shows those.

- [ ] **Step 4: Warn on a category change for an inheriting item**, naming the printers it would move to.

- [ ] **Step 5: Fix `menus.js:89`'s "prints: …" line** to show inherited names, or it lies for exactly the items this task is about.

- [ ] **Step 6: Run `npm test` to PASS, then `npm run build`, then the whole PHP suite. Commit.**

---

## Deploy order

```bash
# 1. code first -- `role` must already have stopped being mapped
cd frontend && npm ci && npm run build
composer install                                            # or ddev composer install
# 2. then the two migrations, each rehearsed
ddev exec php migrations/drop_printer_role.php --dry-run && ddev exec php migrations/drop_printer_role.php
ddev exec php migrations/remove_printer_routes_permission.php --dry-run && ddev exec php migrations/remove_printer_routes_permission.php
```

`Printer::$role` is a non-nullable mapped column, so dropping it before the PHP ships 500s every page that loads a printer. **No routing data is migrated.**

## Manual checklist (owner)

- [ ] `/admin/printers` has **one** tab, no roles, and a plain "prints bills and receipts" toggle.
- [ ] A category's drawer shows an **empty** default and, beside it, the printers its items actually use — which is the truth on day one.
- [ ] Set a category's default, then clear one of its items' printers: that item's drawer should say it inherits, naming the category.
- [ ] Send a round from the waiter app for that item and confirm the ticket comes out of the inherited printer. **This is the only check that proves Task 5.**
- [ ] Open the catch-of-the-day screen: it should list items and printers rather than printing a blank sheet.
