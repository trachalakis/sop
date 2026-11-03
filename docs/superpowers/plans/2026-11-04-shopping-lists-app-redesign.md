# Shopping Lists app redesign — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the legacy `/shopping-lists-app` UI with the new phone+tablet Vue app over the existing shopping-list data: build the clock-active day's list, grouped by supplier, and print it through the queue.

**Architecture:** One read `payload()` the page props and refetch share; a whole-list write guarded to the Athens active date; a Vue app (two responsive layouts) on the users-app skeleton; printing reuses the browser-composed `POST /admin/print-jobs/create` path. No schema change — the `ShoppingList`/`ShoppingListEntry` entities already fit.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 + Vite 6 + Vitest 3; DDEV.

**Spec:** `docs/superpowers/specs/2026-11-04-shopping-lists-app-redesign-design.md` (read its **Builder-check resolutions** — they are binding).

## Global Constraints

- **Reuse, don't recreate:** the `ShoppingList`/`ShoppingListEntry` entities, the `/shopping-lists-app` route group
  (already `Authentication`+`Authorization`), the `shopping_lists_manager` role, and `/admin/print-jobs/create`
  (already granted to that role) are all existing. **No schema change.**
- **Active date is server-authoritative, Athens:** before 12:00 → today, from 12:00 → tomorrow; nothing uses the
  client clock for it. Only the active list is editable; every write re-derives it and **409s** a mismatch.
- **Supplies/suppliers/categories/prices are read-only** here (`/admin/supplies` owns them, untouched).
- **Print:** utility printers only (`is_utility_printer`, active); ticket composed in the **browser at 576 px →
  ePOS** (reuse the legacy page's composer); **POST `/admin/print-jobs/create`** (no new print endpoint); the
  ticket has **no prices**; reports **queued**.
- **Front end:** a shopping section under the **users namespace** (`frontend/src/users/sections/shopping/`, entry
  `users/shopping`, built by the existing glob — no vite.config change), rendered by `users_app/app_skeleton.twig`
  (`section: 'shopping'`, props). Greek copy via `el.js`; `el-GR`/`Europe/Athens` formatting.
- `JsonResponse::API_PREFIXES` gains `/shopping-lists-app/api/`; `Authentication`/`Authorization` follow it.
- Never stage the owner's uncommitted WIP files; commit by name; CLAUDE.md is the controller's.

## Review Focus

- **Noon rollover mid-session:** the active date flips at 12:00 while the page is open → the next save is **409**’d
  and the client reloads onto the new day, discarding the stale draft (Task 1 guard test; Task 3 behaviour).
- **Delivery hint:** `Supplier.deliveryDays` null **and** empty both mean "we collect"; a weekday-in-days date
  reads "delivers", otherwise "doesn't deliver that day" (Task 1).
- **No preferred supplier:** a chosen supply whose `supplier` is null falls under a "No supplier" group, not
  dropped (Task 1).
- **Estimate & snapshot:** `unit_cost` is re-snapshotted from the supply's current price on each save, and the
  on-screen estimate sums last prices × qty (Task 1).
- **Print safety:** the picker lists only utility printers (never the till/kitchen), composes from the **saved**
  list, reports queued, and handles the zero-utility-printer state (Task 4).

---

## Task 1: Backend — payload, whole-list write, active-date rule

**Files:**
- Modify: `src/Domain/Repositories/ShoppingListsRepository.php` (active-date get/find with entries; reuse
  `findByDate`), and read helpers on `SuppliesRepository`/`SupplyGroupsRepository`/`SuppliersRepository`/
  `PrintersRepository` as needed.
- Create: `src/Application/Actions/ShoppingListsApp/Api/ListData.php` (GET), `.../SaveList.php` (POST), a
  serializer `src/Application/Serializers/ShoppingListSerializer.php`, and a small Athens active-date helper (reuse
  `HoursSupport::athens()`/`TIMEZONE` or a local equivalent — do not add a second timezone spelling).
- Modify: `app/routes.php` (add `GET /shopping-lists-app/api/data`, `POST /shopping-lists-app/api/list` in the
  existing group), `src/Application/Http/JsonResponse.php` (`API_PREFIXES += '/shopping-lists-app/api/'`).
- Test: `tests/Functional/ShoppingListApiTest.php`.

**Interfaces:**
- Produces `ListData::payload(?DateTimeInterface $now = null): array` — the one builder the page and refetch use:
  `{ activeDate:'YYYY-MM-DD', dateLabel, relative:'today'|'tomorrow', serverNow,
     list:{ note, entries:[{supplyId, quantity}] },
     groups:[{ supplierId|null, supplierName, delivery:{kind, text}, items:[{supplyId, name, note, unit, quantity, lastPrice, lineEstimate}], count, estimate }],
     estimateTotal,
     catalogue:[{ groupId, groupName, supplies:[{id, name, unit, lastPrice, preferredSupplierId, preferredSupplierName, alternates:[name], note}] }],  // active supplies only
     suppliers:[{ id, name, contact, phone, email, deliveryDays, note, preferredCount }],
     printers:[{ id, name }] }`  // active utility printers
- `SaveList` body `{ entries:[{supplyId, quantity}], notes, date }`.

- [ ] **Step 1: Write the failing tests** (live DB; seed rows, inject a fixed `$now`):
  - active date = today before noon, tomorrow from noon (inject `$now` at 11:59 and 12:00 Athens);
  - `payload` groups entries by **preferred supplier**, a null-supplier supply under a "No supplier" group;
  - delivery hint: supplier with `deliveryDays` null → "we collect", `[]` → "we collect", containing the active
    weekday → delivers, not containing it → doesn't-deliver;
  - estimate = Σ lastPrice×qty; a group estimate and total;
  - catalogue lists only **active** supplies, grouped by category; suppliers carry `preferredCount`; printers are
    only active **utility** printers;
  - `SaveList` get-or-creates the active list, writes entries + note, **re-snapshots `unit_cost`** from each
    supply's price, ignores an unknown/inactive supply id, and answers the refreshed payload;
  - `SaveList` with `date` ≠ the server's active date → **409** (and nothing written);
  - a second save replaces (not appends) the entries.
- [ ] **Step 2: Run to verify failure.**
- [ ] **Step 3: Implement.** Reuse `findByDate`; add get-or-create for the active date. The serializer owns the
  grouping/delivery/estimate. `SaveList` clears and rewrites entries (whole-list), re-snapshotting `unit_cost`.
- [ ] **Step 4: tests + whole PHP suite. Commit.**

**Review:** full independent review (writes payroll-adjacent data + the active-date guard + money estimates).

## Task 2: Page, permissions, legacy retirement

**Files:**
- Create: `src/Application/Actions/ShoppingListsApp/ShoppingApp.php` (renders the skeleton), placeholder
  `frontend/src/users/sections/shopping/main.js`, `migrations/add_api_permissions_for_shopping_lists_app.php`.
- Modify: `app/routes.php` (`GET /shopping-lists-app` → `ShoppingApp`; `GET /shopping-lists-app/update` → 302 to
  `/shopping-lists-app`; remove the `POST /save` route and the `UpdateShoppingList`/`SaveShoppingList` imports).
- Delete: `src/Application/Actions/ShoppingListsApp/{UpdateShoppingList,SaveShoppingList}.php`,
  `src/templates/shopping_lists_app/update_shopping_list.twig`.
- Test: `tests/Functional/ShoppingAppPageTest.php` (+ any routes test).

**Interfaces:** `ShoppingApp` renders `users_app/app_skeleton.twig` with `section: 'shopping'`,
`pageTitle` (Greek), props = `ListData::payload()`.

- [ ] **Step 1: Failing tests:** `GET /shopping-lists-app` renders the skeleton with the payload; `/update` 302s to
  it; `/save` route is gone; the migration adds a `shopping-lists-app` permission row → `shopping_lists_manager`
  (idempotent; `--dry-run`).
- [ ] **Step 2: Verify failure. Step 3: Implement** (placeholder `main.js` parses props, mounts nothing). The
  migration mirrors an existing grant migration and is idempotent.
- [ ] **Step 4: migration `--dry-run` → apply → re-run; PASS + whole suite + `npm run build`. Commit.**

**Review:** self-verified (controller spot-review).

## Task 3: Vue — the shopping-list tab

**Files:**
- Create: `frontend/src/users/sections/shopping/{ShoppingApp.vue, ListTab.vue, PickPanel.vue, SupplierGroup.vue, useShopping.js}` + Vitest beside each, real `main.js`, `fixtures.js`.
- Modify: `frontend/src/admin/messages/el.js` (or the users copy file) and the shared styles.

**Interfaces:** Consumes Task 1's payload. `useShopping()` holds the payload + the editable draft (entries + note),
a **debounced whole-list save** (`POST /api/list` with the active `date`), re-applies each answer, and on a **409**
re-reads (rolling onto the new active day) with a notice. Tab state (list/supplies/suppliers) via the shared
url/tab idiom.

- [ ] **Step 1: Failing component tests:** `PickPanel` browses active supplies by category/search and **+/−** sets
  quantity (step 1; qty 0 removes); `SupplierGroup` shows the delivery hint, per-supplier estimate, qty edit +
  remove, and a "No supplier" group; a list note; the save debounces and re-applies the answer; a 409 triggers a
  reload + rollover notice; `el-GR` date formatting (the `en-GB` jsdom default is the trap); the two layouts (phone
  single-column with pick/list; tablet two-pane) switch at the breakpoint.
- [ ] **Step 2: Verify failure. Step 3: Implement** replicating the design files' values. Real `main.js` mounts on
  `#users-app`.
- [ ] **Step 4: `npm test` + `npm run build`. Commit.**

**Review:** self-verified (controller spot-review).

## Task 4: Vue — Supplies & Suppliers browse tabs + Print

**Files:**
- Create: `frontend/src/users/sections/shopping/{SuppliesTab.vue, SuppliersTab.vue, PrintDialog.vue, ticket.js}` + Vitest beside each.
- Modify: `ShoppingApp.vue` (mount the tabs + the print action), `el.js`, styles.

**Interfaces:** Read-only tabs from the payload's `catalogue`/`suppliers`. `PrintDialog` lists the payload's
utility `printers`; printing **flushes the pending save**, composes the ticket in the browser (reuse the legacy
`update_shopping_list.twig` composer: a 576 px canvas → `canvasToEposXml` via the Epson SDK), and **POSTs
`/admin/print-jobs/create`** with `{printer, xml, title}` (`title` = `Λίστα αγορών · <date>`), reporting **queued**.

- [ ] **Step 1: Failing tests:** `SuppliesTab` renders categories + supplies read-only (no add/edit); `SuppliersTab`
  renders suppliers read-only with `preferredCount`; `PrintDialog` lists only the payload's printers and shows a
  message when there are none; the ticket builder (`ticket.js`) groups lines by supplier with qty + unit + name
  (+ supply note) and **no prices**; print disables the button while in flight and reports queued; a failed/queued
  POST surfaces via toast/notice.
- [ ] **Step 2: Verify failure. Step 3: Implement**, lifting the legacy canvas→ePOS composition (do not reinvent the
  Epson SDK calls). Keep the Greek copy and the design's values.
- [ ] **Step 4: `npm test` + `npm run build`, then the whole PHP suite once (last task). Commit.**

**Review:** self-verified (controller spot-review); the final whole-branch review covers the integration.

---

## Deploy order

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_api_permissions_for_shopping_lists_app.php` (idempotent; grants
   `shopping_lists_manager` the new app + API paths).
3. The legacy `/shopping-lists-app/update` now redirects; existing bookmarks keep working.
