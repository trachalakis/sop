# Back-office Shopping Lists (read-only) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** a read-only `/admin/shopping-lists` section — index of all past lists (newest first, paginated) + a per-list detail grouped by supplier with the recorded costs.

**Spec:** `docs/superpowers/specs/2026-12-07-back-office-shopping-lists-design.md` (read it — full shapes + rules).

## Global Constraints

- **Read-only**: no routes/actions/UI that create, update, delete or print. Over the existing
  `ShoppingList`/`ShoppingListEntry` — no schema change.
- **Historical pricing**: price each line at the entry's own `unit_cost` (snapshot), never the supply's current
  `price`. Null `unit_cost` → line shows "—", excluded from subtotals/total, `hasUnknown` true.
- Do NOT change `/shopping-lists-app` or its `ShoppingListSerializer` (may reuse its small pure helpers only).
- Webmaster-only via a new roleless permission row; sidebar link under "Περισσότερα".

## Review Focus

- `summaryPage` orders newest-first, counts items, sums snapshot cost excluding null-cost lines, and paginates. (Task 1.)
- `ShowList` groups by **preferred** supplier (null-preferred last), prices at `unit_cost`, subtotals/total exclude unknowns, 404 on unknown id. (Task 1.)
- Index first page == page props; bad offset → 0. (Task 1.)
- The detail view shows recorded costs + "—" for unknowns, and nothing anywhere mutates. (Task 2.)

---

### Task 1: Backend — repo queries, index + detail APIs, serializer, page action, permission migration

**Files:** `src/Domain/Repositories/ShoppingListsRepository.php` (+`summaryPage`, `findWithEntriesById`); new `src/Application/Serializers/ShoppingListAdminSerializer.php`; new `src/Application/Actions/Admin/ShoppingLists.php` (page), `src/Application/Actions/Admin/Api/ShoppingLists/ListData.php` (`GET /admin/api/shopping-lists`), `.../ShowList.php` (`GET /admin/api/shopping-lists/{id}`); `app/routes.php` (3 GET routes in the admin group, `use` imports); `migrations/add_api_permissions_for_shopping_lists_admin.php`. Tests in `tests/`.

**Produces:** index payload `{rows:[{id,date,dateLabel,itemCount,totalCost,hasUnknown}],total,limit,offset}`; detail payload `{id,date,dateLabel,notes,groups:[{supplierId,supplierName,items:[{supplyId,name,note,unit,quantity,unitCost,lineTotal}],count,subtotal,hasUnknown}],total,hasUnknown}`. (Task 2 consumes these.)

**Steps (TDD):** add the repo queries (raw SQL for `summaryPage`; a fetch-join `findWithEntriesById` mirroring `findWithEntries`); build `ShoppingListAdminSerializer` (index rows + detail grouping by preferred supplier, null-preferred group last, priced at `unit_cost`, nulls → "—"/excluded/`hasUnknown`); wire the page action (renders `bo_skeleton` with `section:'shopping-lists'`, props = `ListData::payload(offset 0)`) and the two API actions; register the 3 routes; write the permission migration (roleless, `--dry-run`, idempotent — copy an existing `add_api_permissions_for_*` script). Full `phpunit` green; commit. (Do NOT run the migration — the controller runs `--dry-run` for approval.)

### Task 2: Front end — the section (index table + detail)

**Files:** `frontend/src/admin/sections/shopping-lists/` — `main.js`, `ShoppingListsApp.vue`, a lists table component, a detail drawer/panel, `useShoppingLists.js`; `frontend/src/admin/messages/el.js` (`shoppingLists` block); `src/templates/admin/partials/bo_shell.twig` (sidebar link + icon). Matching `*.test.js`.

**Consumes:** Task 1's index + detail payloads.

**Steps (TDD):** mirror a recent read-only section (Orders: `OrdersApp`/`OrderDrawer`/`useOrders` — list + drawer-by-id + "show more"). The index table shows date · items · total cost, newest-first, with "show more" appending the next offset page; a row opens the detail (drawer or panel, `?list=` URL state) which fetches `GET /admin/api/shopping-lists/{id}` and renders supplier groups (name, items' quantity + recorded cost + line total, subtotal) + overall total, "—" for unknown costs; everything read-only (no mutate controls). Greek via `el.js`; money/date formatting as the admin does. Sidebar link «Λίστες αγορών» under "Περισσότερα". Full `vitest` green + `npm run build`; commit.
