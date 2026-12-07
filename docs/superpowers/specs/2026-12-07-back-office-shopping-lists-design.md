# Back-office Shopping Lists (read-only) — design

**Date:** 2026-12-07
**Scope:** a new **read-only** back-office section that lists all past shopping lists and shows each one's
contents. First slice — **view only**, no create/update/delete. (The buying happens in the separate role-gated
`/shopping-lists-app`; this is the office's historical view over the same `ShoppingList`/`ShoppingListEntry`
data.)

## Intent & decisions

- A manager wants to **see all past shopping lists** from the back office. Read-only for now.
- **Section** at `/admin/shopping-lists` — a `bo_skeleton` Vue section, webmaster-only (new permission row),
  sidebar link under "Περισσότερα". **No writes anywhere** (no routes that mutate).
- **Index**: every list, **newest date first**, one row per list: date, item count, total cost. Server-paginated
  with a "show more" (offset), so a year of daily lists never ships at once.
- **Detail** (open one list): its entries **grouped by preferred supplier** (the buying app's layout), each line
  = item · quantity · the **cost recorded on the list**, with a per-supplier subtotal and an overall total.
  **Read-only**, and **no delivery hints** (those are a live buying aid; for a past list they are meaningless).
- **Prices are the historical snapshot, not current** (the key finding): price each line at the entry's own
  `unit_cost` (what was recorded when the list was made) × `quantity` — **not** the supply's current `price`. The
  existing app `ShoppingListSerializer::groups()` prices at the *current* supply price, so it is **not reused
  verbatim**; the back-office serializer uses `ShoppingListEntry::getUnitCost()`.
- **Null costs**: `unit_cost` is nullable. A line with a null cost shows its cost/line total as "—" and is
  **excluded** from the subtotals/total (the total is "Σ of the known lines"); if a group/list has any unknown
  line, that is visible (the money is a "≥" estimate) — keep it simple: show the known-sum and let unknown lines
  read "—".

## Backend

- **`ShoppingListsRepository`**: add
  - `summaryPage(int $limit, int $offset): array` — raw SQL over `shopping_lists` + `shopping_list_entries`:
    per list `id`, `date`, `itemCount = count(entries)`, `totalCost = Σ COALESCE(unit_cost,0)*quantity`, ordered
    by `date DESC`, `LIMIT/OFFSET`; plus a `count(*)` of all lists (for pagination). (Entries with quantity 0 or
    null supply shouldn't exist, but count rows as they are.)
  - `findWithEntriesById(int $id): ?ShoppingList` — the detail fetch, mirroring the existing
    `findWithEntries(date)` (fetch-join entries + supply + preferred supplier) but keyed on the list id.
- **`Admin\ShoppingLists`** (page action): renders `admin/bo_skeleton.twig` with `section: 'shopping-lists'`,
  `pageTitle`, `activeNavLink: 'shopping-lists'`, `props` = the index payload (first page), so first paint ==
  first fetch.
- **`Api\ShoppingLists\ListData`** (`GET /admin/api/shopping-lists?offset=`): the one index builder — the page
  props and every "show more" fetch. Payload `{rows:[{id, date, dateLabel, itemCount, totalCost, hasUnknown}],
  total, limit, offset}`. `limit` ~50. A garbled offset → 0.
- **`Api\ShoppingLists\ShowList`** (`GET /admin/api/shopping-lists/{id:[0-9]+}`): the detail builder →
  `{id, date, dateLabel, notes, groups:[{supplierId, supplierName, items:[{supplyId, name, note, unit, quantity,
  unitCost, lineTotal}], count, subtotal, hasUnknown}], total, hasUnknown}`. Grouped by **preferred supplier**
  (null-preferred → a "No supplier" group placed last, reusing the app's `NO_SUPPLIER_NAME`), priced at
  `entry.unitCost`. **404** when the id is unknown.
- **`ShoppingListAdminSerializer`** (new): owns the index-row shape and the detail grouping/pricing at the
  snapshot cost. It may reuse small pure helpers from the app `ShoppingListSerializer` (e.g. `money`,
  `dateLabel`, the supplier-grouping key) **without** adopting its current-price `lineEstimate`. Do not change
  the app serializer.
- **Permission**: `migrations/add_api_permissions_for_shopping_lists_admin.php` inserts `/admin/shopping-lists`
  and `admin/api/shopping-lists` (unanchored, covering `/{id}`), **roleless** on this install → webmaster-only
  until the Staff matrix grants both. `--dry-run`, idempotent. No schema change.

## Front end (`frontend/src/admin/sections/shopping-lists/`)

- `main.js` + `ShoppingListsApp.vue` on `bo_skeleton`. A **table of lists** (date · items · total cost),
  newest-first, with a "show more" that appends the next page (offset). `useShoppingLists.js` holds the payload,
  the pagination, and the detail fetch.
- A **detail view** (a drawer, like Orders' `OrderDrawer`, or an expanding panel) opened by row click / `?list=`
  URL state: fetches `GET /admin/api/shopping-lists/{id}`, renders the supplier groups (supplier name, each
  item's quantity + recorded cost + line total, a subtotal) and the overall total; an unknown cost reads "—".
  Read-only — no buttons that mutate.
- Money formatted like the rest of the admin (the supplies/`priceText` convention / `money`), dates `el-GR`.
  Greek copy in `messages/el.js` under a `shoppingLists` block. No client-clock concerns (dates come from the
  payload).
- Sidebar: a link in `bo_shell.twig` under "Περισσότερα", label «Λίστες αγορών», a fitting icon; `activeNavLink`
  `'shopping-lists'`.

## Tests

- Backend: `summaryPage` returns lists newest-first with correct `itemCount`/`totalCost` (snapshot cost,
  null-cost excluded from the sum, `hasUnknown` true when a line's cost is null) and paginates; `ShowList` groups
  by preferred supplier (null-preferred last), prices at `unit_cost`, subtotals/total exclude unknowns, 404 on an
  unknown id; `ListData` first page == props and a bad offset → 0. A permission-rule test for the new paths if
  the repo has that pattern.
- Front end: the index renders rows newest-first and "show more" appends; opening a row fetches and renders the
  grouped detail with recorded costs + total and "—" for unknowns; nothing offers a mutate action.
- Full `ddev exec vendor/bin/phpunit` + `cd frontend && npx vitest run` + `npm run build` green.

## Non-goals

- No create/update/delete/print from the back office (the app still owns buying). No delivery hints. No
  current-price estimate (historical snapshot only). No change to `/shopping-lists-app` or its serializer. No
  schema change. Filtering by date range / supplier is a possible later slice, not this one.
