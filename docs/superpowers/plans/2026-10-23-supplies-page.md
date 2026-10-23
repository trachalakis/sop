# Supplies & Suppliers Page (sub-project 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the B7 Supplies screen (supplies, categories, suppliers with preferred/back-up links, contact details and delivery days) as a Vue section on a new JSON API, and retire the legacy supplies/suppliers editors.

**Architecture:** One migration extends `suppliers` (contact person, delivery days, note, email) and `supplies` (note, back-up suppliers join table, wider unit enum). A small API under `/admin/api/supplies|supply-groups|suppliers` serves one list payload and per-record writes. The page action embeds that payload; a `useSupplies` composable owns state and writes, pure helpers do search/text, and small components (category pane, two tables, two drawers, a supplier picker, day chips) compose `SuppliesApp`. The last task removes eight legacy actions and six templates and relinks the kept invoices/aliases pages.

**Tech Stack:** PHP 8.4, Slim 4, Doctrine ORM 3, PostgreSQL 17 via DDEV, PHPUnit 11; Vue 3.5 `<script setup>`, Vite 6, Vitest 3 + @vue/test-utils (jsdom); the `bo-*` design system, `Bo*` components and `lib/*` from sub-projects 1 and 2b.

**Spec:** `docs/superpowers/specs/2026-10-23-supplies-page-design.md`

## Global Constraints

- PHP through DDEV: `ddev exec vendor/bin/phpunit [file]`, `ddev exec php migrations/<file>.php [--dry-run]`; front end on the host from `frontend/`: `npm test`, `npm run build` (required before PHPUnit page tests). Never `git add -A`; stage by name; the working tree holds the user's unrelated uncommitted edits (`ios/`, `.ddev/config.yaml`, `Report.php`, `MenuItemStatistics.php`, `report.twig`, `user_scans.twig`, `design/`, a trailing paragraph in `CLAUDE.md`). Every commit message ends with `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`.
- API conventions (CLAUDE.md): actions in `src/Application/Actions/Admin/Api/Supplies/`, `JsonResponse::ok(Response, ?array, status)` / `::error(Response, status, code, message, fields)`, codes `validation` 422 / `not_found` 404 / `conflict` 409 / `bad_request` 400; every write ends with `SupplyApiSupport::flush()` (flush + `apcu_clear_cache`); fixed sub-paths register before `{id:[0-9]+}`.
- Payload shapes (the contract between PHP and Vue): `Group {id, name, position, count}`; `Supply {id, name, note, groupId, unit, price, vatRate, isActive, supplierId, backupSupplierIds, previousPrice: {price, validFrom}|null}`; `Supplier {id, name, contactPerson, telephone, email, deliveryDays, note, preferredCount, backupCount, invoiceCount}`; `units: [{id, label}]`. Lists: groups by position then name; supplies and suppliers by name. Page props `{ data: <GET payload>, shoppingUrl: '/shopping-lists-app/update' }`.
- Units (`SupplyUnit` values → Greek labels): `kg` Κιλό, `liters` Λίτρο, `item` Τεμάχιο, `carton` Κιβώτιο, `crate` Τελάρο, `bottle` Μπουκάλι, `pack` Πακέτο. Delivery days are ints 1–7, Monday = 1; empty = "παραλαβή από εμάς".
- Validation limits: supply/supplier/group `name` ≤128 and unique (409 `fields.name`); `note` ≤255 (empty → null); `contactPerson` ≤128; `telephone` ≤64; `email` ≤128 and must contain `@` when non-empty (422 `fields.email`); `price` ≥ 0 number; `vatRate` null or 0–100; `backupSupplierIds` never contains `supplierId` (server drops it); `groupId`/`supplierId`/backup ids must exist (422).
- Delete rules: supply → 409 "Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται" when referenced by `ingredients`, `menu_item_ingredients` or `shopping_list_entries` (explicit counts); group → 409 "Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες" while it has supplies; supplier → 409 "Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται" when it has invoices, otherwise allowed (supplies' preferred becomes null via `ON DELETE SET NULL`, backups cascade).
- Price history: a row means "this price is valid FROM `validFrom`" (what `Supply::getPriceAt()` reads). On `PUT` with `price` present and different from the stored value (including 0 to positive), record a `SupplyPriceHistory` row holding the NEW price with `validFrom = now` (the legacy `UpdateSupply` rule). `previousPrices()` returns, per supply with at least two rows, the price of the second-newest row with the date of the newest row; supplies with one row have no previous price.
- UI: all strings through `t()`/`plural()` under `supplies.*` in `frontend/src/admin/messages/el.js`; no hard-coded Greek in `.vue`; CSS classes `bo-` prefixed in `components.css`; drawers 420px; search accent- and final-sigma-insensitive via `lib/text.js` `normalize`; URL state `tab`, `cat`, `supply`, `supplier`; preferred supplier NOT required to save.
- Legacy removal only in the last task; the invoices and supply-aliases pages stay and are relinked (`/admin/supplies?supply=X`); `/admin/suppliers` becomes a 302 to `/admin/supplies?tab=suppliers`.

## Review Focus

1. A supplier that is preferred for supplies is deleted: every affected row must show "Χωρίς προμηθευτή" immediately and the header's "χωρίς προμηθευτή" count must rise, without a reload (Task 8 test `deleteSupplier patches dependants`).
2. Picking as preferred a supplier that was a back-up must remove it from the back-ups, and the save body must never list the preferred among `backupSupplierIds` (Task 9 picker test; Task 3 server test drops it anyway).
3. Renaming a category to an existing name, or a supply to an existing name, returns 409 and the inline editor shows the message instead of closing (Task 4 test; Task 10 drawer test).
4. Searching while a category is selected ignores the category and matches note, group and supplier names with accents stripped (Task 7 helper test; Task 11 app test).
5. Group reorder failing on the server restores the order without discarding a rename that completed meanwhile (Task 8 rollback test).

---

### Task 1: Model, enum and migration

**Files:**
- Create: `migrations/add_supplier_contacts_and_backup_suppliers.php`, `src/Domain/Enums/SupplyUnit.php`, `tests/Functional/SupplyEntitiesTest.php`
- Modify: `src/Domain/Entities/Supply.php`, `src/Domain/Entities/Supplier.php`, `CLAUDE.md` (migration list)

**Interfaces:**
- Produces: `enum SupplyUnit: string { kg='kg', liters='liters', item='item', carton='carton', crate='crate', bottle='bottle', pack='pack' }` with `public static function labels(): array` (value → Greek label from Global Constraints); `Supply::getNote(): ?string / setNote(?string)`, `getBackupSuppliers(): Collection<Supplier> / setBackupSuppliers(Collection)`, `getPriceUnit(): string` (unchanged return), `setPriceUnit(SupplyUnit)`; `Supplier::getEmail(): ?string / setEmail(?string)`, `getContactPerson / setContactPerson`, `getDeliveryDays(): array / setDeliveryDays(array)`, `getNote / setNote`, `getTelephoneNumber()` fixed to read `$telephone`; test helpers `SupplyEntitiesTest::makeGroup(EntityManager, string $name, int $position = 1): SupplyGroup`, `makeSupplier(EntityManager, string $name): Supplier`, `makeSupply(EntityManager, SupplyGroup, string $name, float $price = 1.0): Supply` (persisted, not flushed, unique names via the given string).

- [ ] **Step 1: Dev prerequisite** — run `ddev exec php migrations/expand_invoice_schema_for_mydata.php` once (adds `suppliers.afm`; no `--dry-run` support, it is idempotent per column). Expected: the script reports the added columns; `ddev exec psql -tAc "select column_name from information_schema.columns where table_name='suppliers' and column_name='afm'"` prints `afm`.

- [ ] **Step 2: Migration** `migrations/add_supplier_contacts_and_backup_suppliers.php` using `migrations/lib/migration_bootstrap.php` (`[$pdo, $dryRun]`): in one transaction add `suppliers.contact_person VARCHAR(128) NULL`, `suppliers.delivery_days JSONB NULL`, `suppliers.note VARCHAR(255) NULL`, `suppliers.email_address VARCHAR(128) NULL` (all `IF NOT EXISTS`), `supplies.note VARCHAR(255) NULL`, and `CREATE TABLE IF NOT EXISTS supply_backup_suppliers (supply_id INT NOT NULL REFERENCES supplies(id) ON DELETE CASCADE, supplier_id INT NOT NULL REFERENCES suppliers(id) ON DELETE CASCADE, PRIMARY KEY (supply_id, supplier_id))`. Print what it would do under `--dry-run`, exit 1 and roll back on failure, "Nothing to do" when everything exists. Run: dry-run, real, re-run. Expected: three outputs in that order; `\d supply_backup_suppliers` shows the two FKs.

- [ ] **Step 3: Write the failing entity test** `tests/Functional/SupplyEntitiesTest.php` (extends `Tests\Support\DatabaseTestCase`) with the three `make*` helpers and `test_supply_round_trips_note_unit_and_backups`: make a group, two suppliers A and B, a supply with `setNote('5 L')`, `setPriceUnit(SupplyUnit::crate)`, `setSupplier(A)`, `setBackupSuppliers(new ArrayCollection([B]))`; flush, clear, reload; assert `getNote() === '5 L'`, `getPriceUnit() === 'crate'`, `getSupplier()->getId() === A->getId()`, backup ids `=== [B->getId()]`. Plus `test_supplier_contact_fields_round_trip`: `setContactPerson('Μανώλης')`, `setTelephone('2821000000')`, `setEmail('a@b.gr')`, `setDeliveryDays([1,3,5])`, `setNote('Ελάχιστη €80')`; reload; assert each getter, including `getTelephoneNumber() === '2821000000'`. Plus `test_graphql_supply_unit_is_the_raw_value`: execute the `AdminQueryType` supplies query (the field around line 60 of `AdminQueryType.php`; pattern `tests/Functional/GraphQlMenuFieldsTest.php`) and assert the created supply's `unit` is `'crate'`, so the Shopping app keeps reading the stored value.

- [ ] **Step 4: Run to verify failure** — `ddev exec vendor/bin/phpunit tests/Functional/SupplyEntitiesTest.php`. Expected: undefined method / enum errors.

- [ ] **Step 5: Implement** the enum, the entity mappings (`#[ORM\Column(type:'string', name:'note', length:255, nullable:true)]`, `#[ORM\ManyToMany(targetEntity: Supplier::class)] #[ORM\JoinTable(name:'supply_backup_suppliers', joinColumns:[new ORM\JoinColumn(name:'supply_id', referencedColumnName:'id', onDelete:'CASCADE')], inverseJoinColumns:[new ORM\JoinColumn(name:'supplier_id', referencedColumnName:'id', onDelete:'CASCADE')])]`, `enumType: SupplyUnit::class` on `priceUnit`; on `Supplier`: `contact_person`, `delivery_days` (`type:'json'`, getter returns `[]` for null), `note`, `email_address` → `$email`), and fix the telephone getter/setter to use `$telephone`.

- [ ] **Step 6: Run the whole suite** — `ddev exec vendor/bin/phpunit`. Expected: green (the GraphQL and shopping-list code only read `getPriceUnit()` strings).

- [ ] **Step 7: CLAUDE.md** — in "Running Migrations" add a "Supplies (2026-10-23)" block: `ddev exec php migrations/expand_invoice_schema_for_mydata.php   # if not yet run (adds suppliers.afm)` then `ddev exec php migrations/add_supplier_contacts_and_backup_suppliers.php`.

- [ ] **Step 8: Commit** — `git add migrations/add_supplier_contacts_and_backup_suppliers.php src/Domain/Enums/SupplyUnit.php src/Domain/Entities/Supply.php src/Domain/Entities/Supplier.php tests/Functional/SupplyEntitiesTest.php CLAUDE.md` · `feat(supplies): supplier contacts, delivery days, notes and back-up suppliers in the model`

---

### Task 2: Serializers, API support and the list endpoint

**Files:**
- Create: `src/Application/Serializers/SupplySerializer.php`, `SupplierSerializer.php`, `SupplyGroupSerializer.php`, `src/Application/Actions/Admin/Api/Supplies/SupplyApiSupport.php`, `src/Application/Actions/Admin/Api/Supplies/ListSupplies.php`, `tests/Functional/SuppliesApiTest.php`
- Modify: `src/Domain/Repositories/SuppliesRepository.php`, `SuppliersRepository.php`, `SupplyGroupsRepository.php`, `app/routes.php`

**Interfaces:**
- Produces: `SuppliesRepository::previousPrices(): array<int, array{price: float, validFrom: string}>` (per supply with two or more history rows, the second-newest row's price with the newest row's date, keyed by supply id, one SQL query using `ROW_NUMBER()`), `SuppliesRepository::referenceCounts(int $supplyId): array{ingredients:int, menuItemIngredients:int, shoppingListEntries:int}`; `SuppliersRepository::statsByPreferred(): array<int, array{preferred:int, backup:int, invoices:int}>` (one SQL query over `supplies`, `supply_backup_suppliers`, `invoices`); `SupplyGroupsRepository::countsByGroup(): array<int,int>`; `SupplyGroupSerializer::toArray(SupplyGroup, int $count)`, `SupplySerializer::toArray(Supply, ?array $previousPrice)`, `SupplierSerializer::toArray(Supplier, array $stats)` producing the Global Constraints shapes; `SupplyApiSupport` with `em()`, `flush()`, `units(): array<{id,label}>`, `groupsById()`, `suppliersById(array $ids): array|null` (null when any id unknown); `ListSupplies::payload(): array` (reused by the page action in Task 6) and `GET /admin/api/supplies`.

- [ ] **Step 1: Write the failing test** `SuppliesApiTest` (extends `ApiTestCase`), `test_list_returns_groups_supplies_suppliers_and_units`: create group G (position 99), suppliers A, B, a supply S in G with price 2.5, unit `kg`, preferred A, backup B, and two history rows (2.0 valid from 2026-01-01, 2.5 valid from 2026-02-15); call `ListSupplies` `GET /admin/api/supplies`; assert keys `['groups','supplies','suppliers','units']`; the group entry `{id, name, position: 99, count: 1}`; the supply entry equals `['id'=>…, 'name'=>…, 'note'=>null, 'groupId'=>G, 'unit'=>'kg', 'price'=>2.5, 'vatRate'=>null, 'isActive'=>true, 'supplierId'=>A, 'backupSupplierIds'=>[B], 'previousPrice'=>['price'=>2.0, 'validFrom'=>'2026-02-15']]`; supplier A has `preferredCount 1, backupCount 0, invoiceCount 0`, B has `backupCount 1`; `units` has 7 entries with `['id'=>'kg','label'=>'Κιλό']` first; suppliers are sorted by name.

- [ ] **Step 2: Run to verify failure** — `ddev exec vendor/bin/phpunit tests/Functional/SuppliesApiTest.php`.

- [ ] **Step 3: Implement** the repository queries, serializers, `SupplyApiSupport` (constructor-injected repositories + EntityManager, autowired), `ListSupplies` (`__construct(SupplyApiSupport)`, `payload()` does groups/supplies/suppliers in four queries total: entities with `findBy`, plus the three grouped helpers; supplies' `backupSupplierIds` come from a fetch-join query `SELECT s, b FROM Supply s LEFT JOIN s.backupSuppliers b`), and register `$group->get('/api/supplies', ApiListSupplies::class)` in the admin group next to the menus API routes.

- [ ] **Step 4: Run** the file then the suite. Expected: green.

- [ ] **Step 5: Commit** — `feat(supplies): serializers, API support and the supplies list endpoint`

---

### Task 3: Supplies write endpoints

**Files:**
- Create: `src/Application/Actions/Admin/Api/Supplies/Input/SupplyInput.php`, `CreateSupply.php`, `UpdateSupply.php`, `DeleteSupply.php` (all under `Api/Supplies/`)
- Modify: `app/routes.php`, `tests/Functional/SuppliesApiTest.php`

**Interfaces:**
- Produces: `SupplyInput::parse(array $body, bool $create): array{data: array, errors: array<string,string>}` (keys as Global Constraints; `backupSupplierIds` de-duplicated, preferred removed; absent keys untouched on update); `SupplyInput::apply(Supply, array $data, SupplyApiSupport): ?array` (resolves group/supplier ids, returns field errors or null); routes `POST /admin/api/supplies`, `PUT|DELETE /admin/api/supplies/{id:[0-9]+}`; responses `{supply}` from `SupplySerializer` (201 on create).

- [ ] **Step 1: Write the failing tests** in `SuppliesApiTest`:
  - `test_create_validates_then_persists`: POST without name → 422 with `fields.name` and `fields.groupId` both present; POST `{name, groupId: G, unit:'crate', price: 3.5, vatRate: 13, supplierId: A, backupSupplierIds: [A, B, B]}` → 201 (numbers arrive as JSON numbers; the client converts "3,5" before sending), `backupSupplierIds === [B]`, `unit === 'crate'`, `isActive === true`.
  - `test_update_records_history_and_moves_group`: PUT `{price: 4}` on a supply priced 2.5 with one seeded history row (2.5) → `price 4`, a second row holding 4 is recorded, `previousPrice.price === 2.5`; a second PUT `{price: 4}` adds no history row (count the rows via the entity); PUT `{groupId: G2, supplierId: null}` → `groupId G2`, `supplierId null`; PUT `{unit:'gallon'}` → 422 `fields.unit`; PUT `{supplierId: 999999}` → 422 `fields.supplierId`.
  - `test_duplicate_name_conflicts`: create two supplies, rename one to the other's name → 409 with `fields.name`.
  - `test_delete_refuses_referenced_supplies`: a supply referenced by a `ShoppingListEntry` (create a `ShoppingList` + entry) → 409 with the exact Greek message; an unreferenced supply with one backup and one history row → 204 and the supply is gone.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement** parser, three actions (`UpdateSupply` captures the old price before `apply`, records `SupplyPriceHistory(oldPrice, now)` when `price` changed and new price > 0; `DeleteSupply` calls `referenceCounts` first) and routes (`/api/supplies` POST, `/api/supplies/{id}` PUT/DELETE).

- [ ] **Step 4: Run** file + suite. **Step 5: Commit** — `feat(supplies): create, update and delete supplies through the API`

---

### Task 4: Supply-group endpoints

**Files:**
- Create: `Api/Supplies/CreateGroup.php`, `UpdateGroup.php`, `DeleteGroup.php`, `SortGroups.php`, `tests/Functional/SupplyGroupsApiTest.php`
- Modify: `app/routes.php`

**Interfaces:**
- Produces: `POST /admin/api/supply-groups {name}` → 201 `{group}` (position = max + 1); `PUT /admin/api/supply-groups/{id} {name}` → `{group}`; `DELETE /admin/api/supply-groups/{id}` → 204 / 409; `PUT /admin/api/supply-groups/order {ids}` → 204 (renumbers 1..n, unknown ids ignored, missing ids appended in current order — the `SortItems` pattern). Register `order` before `{id}`.

- [ ] **Step 1: Write the failing tests** `SupplyGroupsApiTest`: `test_create_rename_and_conflict` (create "Α", create "Β", rename "Β" → "Α" → 409 `fields.name`; blank name → 422); `test_delete_gate` (group with a supply → 409 exact message; empty group → 204); `test_order` (three groups, PUT ids reversed → positions 1,2,3 in the new order).

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the four actions + routes. **Step 4: Run** file + suite. **Step 5: Commit** — `feat(supplies): supply-group create, rename, delete and order endpoints`

---

### Task 5: Supplier endpoints and permissions

**Files:**
- Create: `Api/Supplies/Input/SupplierInput.php`, `CreateSupplier.php`, `UpdateSupplier.php`, `DeleteSupplier.php`, `migrations/add_api_permissions_for_supplies.php`, `tests/Functional/SuppliersApiTest.php`
- Modify: `app/routes.php`, `CLAUDE.md` (migration list)

**Interfaces:**
- Produces: `SupplierInput::parse(array $body, bool $create)` (Global Constraints rules; `deliveryDays` → sorted unique ints 1–7 else 422 `fields.deliveryDays`); routes `POST /admin/api/suppliers`, `PUT|DELETE /admin/api/suppliers/{id:[0-9]+}`; responses `{supplier}` with stats.

- [ ] **Step 1: Write the failing tests** `SuppliersApiTest`: `test_create_and_update_contact_fields` (POST full body with `deliveryDays [5,1,1]` → 201 and `deliveryDays === [1,5]`; `email 'nope'` → 422 `fields.email`; PUT `{telephone: ''}` → `telephone null`); `test_duplicate_name_409`; `test_delete_nulls_preferred_and_cascades_backups` (supplier preferred for S1 and backup for S2 → 204; reload S1 `getSupplier() === null`, S2 backups empty); `test_delete_with_invoices_409` (create an `Invoice` for the supplier → 409 exact message).

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** parser, actions, routes. **Step 4:** permissions migration copied from `add_api_permissions_for_menus.php` with `$pagePath = '/admin/supplies'` and `$apiPaths = ['admin/api/supplies', 'admin/api/supply-groups', 'admin/api/suppliers']`; run it (dev has no page rows → prints that nothing was granted; that is fine); add it to the CLAUDE.md block. **Step 5: Run** file + suite. **Step 6: Commit** — `feat(supplies): supplier endpoints and API permission rows`

---

### Task 6: Page action, redirect and section stub

**Files:**
- Modify: `src/Application/Actions/Admin/Supplies.php` (rewrite), `src/Application/Actions/Admin/Suppliers.php` (rewrite as a redirect), `app/routes.php`
- Create: `frontend/src/admin/sections/supplies/main.js` (stub `console.log('supplies placeholder')`, replaced in Task 11), `tests/Functional/SuppliesPageTest.php`

**Interfaces:**
- Consumes: `ListSupplies::payload()`.
- Produces: `GET /admin/supplies` renders `admin/bo_skeleton.twig` with `section 'supplies'`, `pageTitle 'Προμήθειες'`, `activeNavLink 'supplies'`, `props {data, shoppingUrl: '/shopping-lists-app/update'}`; `GET /admin/suppliers` → 302 `Location: /admin/supplies?tab=suppliers`.

- [ ] **Step 1:** `cd frontend && npm run build` after creating the stub (manifest gains `sections/supplies`).
- [ ] **Step 2: Write the failing test** `SuppliesPageTest` (pattern: `tests/Functional/MenusPageTest.php` setUp): render, assert 200, `id="bo-app"`, `<title>Προμήθειες | Test Site</title>`, the `assets/sections/supplies-*.js` script, decoded `data-props` keys `['data','shoppingUrl']` and `data` keys `['groups','supplies','suppliers','units']`; `Suppliers` action returns 302 with the exact Location.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement** both actions (constructor `(Twig, ListSupplies)` / `()`). **Step 5: Run** file + suite. **Step 6: Commit** — `feat(supplies): page action renders the Vue skeleton; /admin/suppliers redirects`

---

### Task 7: Front-end foundations — messages, CSS, shared text helper, pure helpers

**Files:**
- Create: `frontend/src/admin/lib/text.js`, `frontend/src/admin/lib/text.test.js`, `frontend/src/admin/sections/supplies/supplies.js`, `supplies.test.js`
- Modify: `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `frontend/src/admin/sections/menus/menus.js` (+ its test), `frontend/src/admin/sections/menus/MenusApp.vue` (class rename)

**Interfaces:**
- Produces: `lib/text.js` `normalize(text)` (moved verbatim from `menus.js`, which now re-exports it: `export { normalize } from '../../lib/text.js'`); CSS: `.bo-page--pane` (rename of `.bo-page--menus`, both the rule and the 899.98px override; `MenusApp.vue` updated), `.bo-table--supplies { --bo-cols: minmax(180px,1.6fr) 1fr 80px minmax(140px,1.3fr) minmax(120px,1fr) 44px }`, `.bo-table--suppliers { --bo-cols: minmax(160px,1.4fr) minmax(160px,1.3fr) minmax(140px,1.2fr) 1fr 120px 44px }`, under 599.98px `minmax(0,1fr) 80px 44px` / `minmax(0,1fr) 44px` with `.bo-col-hide-narrow { display:none }`, `.bo-supplier-card` (a `.bo-radio-card` row with the "Επίσης" chip at the right: `display:grid; grid-template-columns: 1fr auto`), `.bo-supplier-card__meta`, `.bo-day-chips { display:flex; gap:6px; flex-wrap:wrap }`, `.bo-link-muted { color: var(--bo-ink-3); font-size: 13px; text-decoration: underline }`, `.bo-cats__rename { display:flex; gap:6px; padding: 6px 12px }`; helpers in `supplies.js`: `unitLabel(units, id)`, `groupName(groups, id)`, `supplierName(suppliers, id)`, `daysText(days)` → "κάθε μέρα" | "Δευ–Σάβ" | "Δευ–Παρ" | comma list of `supplies.days.*` short names | "" for none, `deliveryText(days)` → `daysText` or "Χωρίς παράδοση · παραλαβή", `priceText(supply, units)` → "€12,50 / Κιλό" or "", `summaryText({supplies, groups, suppliers})` → the header summary with the optional "· {k} χωρίς προμηθευτή", `searchSupplies(supplies, q, {groups, suppliers})` (name, note, group name, preferred-supplier name; uses `normalize`), `searchSuppliers(suppliers, q)` (name, contact, telephone, email), `supplierGroups(supplierId, supplies, groups)` → distinct group names it is preferred for, `sortByName(list)` (`localeCompare('el')`), `supplyDraft(supply|null, {groupId})`, `supplyInput(draft)` (body per Global Constraints; price string "3,5" → 3.5, empty → 0; vatRate '' → null), `supplierDraft(supplier|null)`, `supplierInput(draft)`.

- [ ] **Step 1: Messages** — append the `supplies` block to `el.js` (exact copy; keys are what the components use):
```js
  supplies: {
    title: 'Προμήθειες',
    summary: '{n} προμήθειες σε {g} κατηγορίες · {s} προμηθευτές',
    summaryNoSupplier: ' · {k} χωρίς προμηθευτή',
    shoppingLink: 'Οι λίστες αγορών ζουν στο Shopping →',
    addSupply: 'Προσθήκη προμήθειας',
    addSupplier: 'Προσθήκη προμηθευτή',
    tabs: { supplies: 'Προμήθειες', suppliers: 'Προμηθευτές' },
    units: { kg: 'Κιλό', liters: 'Λίτρο', item: 'Τεμάχιο', carton: 'Κιβώτιο', crate: 'Τελάρο', bottle: 'Μπουκάλι', pack: 'Πακέτο' },
    days: { short: ['Δευ', 'Τρί', 'Τετ', 'Πέμ', 'Παρ', 'Σάβ', 'Κυρ'], everyDay: 'κάθε μέρα', monSat: 'Δευ–Σάβ', monFri: 'Δευ–Παρ', none: 'Χωρίς παράδοση · παραλαβή', collect: 'παραλαβή από εμάς' },
    cats: {
      title: 'Κατηγορίες', all: 'Όλες οι προμήθειες', newPlaceholder: 'Νέα κατηγορία', add: 'Προσθήκη κατηγορίας', rename: 'Μετονομασία', delete: 'Διαγραφή',
      deleteBlocked: 'Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες', confirmDelete: 'Διαγραφή της κενής κατηγορίας «{name}»;',
      moveUp: 'Μετακίνηση πάνω', moveDown: 'Μετακίνηση κάτω', added: 'Προστέθηκε · {name}', renamed: 'Μετονομάστηκε · {name}', deleted: 'Διαγράφηκε · {name}',
    },
    list: {
      catTitle: '{cat} · {n}', allTitle: 'Όλες οι προμήθειες · {n}', searchTitle: 'Αποτελέσματα για «{q}» · {n}',
      search: 'Αναζήτηση προμήθειας, κατηγορίας ή προμηθευτή', searchSuppliers: 'Αναζήτηση προμηθευτή',
      columns: { supply: 'Προμήθεια', category: 'Κατηγορία', unit: 'Μονάδα', preferred: 'Προτιμώμενος προμηθευτής', also: 'Επίσης από', supplier: 'Προμηθευτής', contact: 'Επικοινωνία', supplies: 'Προμήθειες', delivers: 'Παραδίδει', preferredFor: 'Προτιμώμενος για' },
      noSupplier: 'Χωρίς προμηθευτή', inactive: 'Ανενεργή', none: '—', perUnit: '€{price} / {unit}',
      preferredFor: { one: '{n} προμήθεια', other: '{n} προμήθειες' },
      emptySearch: 'Δεν βρέθηκε τίποτα για «{q}».', emptyCat: 'Τίποτα στην κατηγορία {cat} ακόμη. Προσθέστε μια προμήθεια.', emptyAll: 'Δεν υπάρχουν προμήθειες ακόμη.', emptySuppliers: 'Δεν υπάρχουν προμηθευτές ακόμη.',
      edit: 'Επεξεργασία · {name}',
    },
    supply: {
      newTitle: 'Νέα προμήθεια', newKicker: 'Στην κατηγορία {cat}', kicker: '{cat} · {supplier}',
      name: 'Όνομα', category: 'Κατηγορία', unit: 'Μονάδα',
      preferred: 'Προτιμώμενος προμηθευτής', preferredHint: 'από ποιον παραγγέλνετε συνήθως', noSupplier: 'Χωρίς προμηθευτή', also: 'Επίσης', alsoOn: 'Επίσης ✓',
      alsoHint: '«Επίσης» σημαίνει εφεδρικός προμηθευτής για όταν ο προτιμώμενος δεν μπορεί να παραδώσει.', filterSuppliers: 'Φίλτρο προμηθευτών', delivers: 'παραδίδει {days}',
      price: 'Τελευταία τιμή (€ ανά {unit})', priceHint: 'προαιρετική', previousPrice: 'Προηγούμενη €{price} · έως {date}',
      vat: 'ΦΠΑ %', vatNone: '—', active: 'Ενεργή', activeHint: 'Οι ανενεργές δεν εμφανίζονται στις λίστες αγορών', note: 'Σημείωση', noteHint: 'προαιρετική',
      delete: 'Διαγραφή προμήθειας', confirmDelete: 'Διαγραφή «{name}»;', hintName: 'Δώστε όνομα.', close: 'Κλείσιμο', discard: 'Απόρριψη', save: 'Αποθήκευση', create: 'Προσθήκη προμήθειας',
      toast: { saved: 'Αποθηκεύτηκε · {name}', added: 'Προστέθηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
    supplier: {
      newTitle: 'Νέος προμηθευτής', kicker: 'Προτιμώμενος για {n} προμήθειες · εφεδρικός για {m}',
      company: 'Εταιρεία', contact: 'Υπεύθυνος επικοινωνίας', telephone: 'Τηλέφωνο', email: 'Email', emailHint: 'για αποστολή παραγγελιών', days: 'Ημέρες παράδοσης', daysNone: 'Καμία = παραλαβή από εμάς',
      note: 'Σημείωση', noteHint: 'ώρα παραγγελίας, ελάχιστη παραγγελία, όροι πληρωμής…',
      infoNew: 'Μόλις αποθηκευτεί, επιλέξτε τον σε κάθε προμήθεια που παραδίδει.', infoPreferred: 'Προτιμώμενος προμηθευτής για {n} προμήθειες. Αν διαγραφεί, μένουν χωρίς προμηθευτή.', infoNone: 'Δεν είναι ακόμη προτιμώμενος για καμία προμήθεια.', infoInvoices: 'Έχει {k} τιμολόγια — δεν διαγράφεται',
      delete: 'Διαγραφή προμηθευτή', confirmDelete: 'Διαγραφή «{name}»;', confirmDeleteHint: '{n} προμήθειες θα μείνουν χωρίς προτιμώμενο προμηθευτή.',
      hintName: 'Δώστε όνομα.', close: 'Κλείσιμο', discard: 'Απόρριψη', save: 'Αποθήκευση', create: 'Προσθήκη προμηθευτή',
      toast: { saved: 'Αποθηκεύτηκε · {name}', added: 'Προστέθηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
  },
```
- [ ] **Step 2: CSS and the rename** — append the classes above; rename `.bo-page--menus` → `.bo-page--pane` in `components.css` and `MenusApp.vue`.
- [ ] **Step 3: Write the failing tests** — `lib/text.test.js` (`normalize('Σαλάτες') === 'σαλατεσ'`, `normalize(null) === ''`); move the `normalize` cases out of `menus.test.js` or keep them importing from `./menus.js` (re-export keeps them valid); `supplies.test.js` with one `it` per helper: `daysText([1,2,3,4,5,6,7]) === 'κάθε μέρα'`, `[1..6] → 'Δευ–Σάβ'`, `[1..5] → 'Δευ–Παρ'`, `[1,3,5] → 'Δευ, Τετ, Παρ'`, `[] → ''`, `deliveryText([]) === 'Χωρίς παράδοση · παραλαβή'`; `priceText({price: 12.5, unit:'kg'}, units) === '€12,50 / Κιλό'` and `''` for price 0; `summaryText` with and without the no-supplier part; `searchSupplies` matches a note, a group name and a supplier name with accents and final sigma stripped, and returns everything for `''`; `searchSuppliers` matches telephone; `supplierGroups` distinct names; `supplyDraft(null, {groupId: 3})` → `{id: null, name:'', note:'', groupId: 3, unit:'kg', price:'', vatRate:'', isActive: true, supplierId: null, backupSupplierIds: []}`; `supplyInput` converts `'3,5'` → 3.5, `''` → 0, `vatRate ''` → null, trims name/note (note '' → null), drops the preferred from backups; `supplierDraft/supplierInput` round trip with `deliveryDays` sorted unique.
- [ ] **Step 4: Run to verify failure.** **Step 5: Implement** `text.js`, `supplies.js`. **Step 6: Run** `npm test` (Menus tests must stay green after the rename and the re-export). **Step 7: Commit** — `feat(supplies): messages, styles, shared text helper and pure helpers`

---

### Task 8: `useSupplies` composable

**Files:**
- Create: `frontend/src/admin/sections/supplies/useSupplies.js`, `useSupplies.test.js`

**Interfaces:**
- Consumes: `api`, `useToast`, `useUrlState(['tab','cat','supply','supplier'])`, `lib/list.js` `moveInList`, helpers from Task 7.
- Produces: `useSupplies(props)` returning state `groups`, `supplies`, `suppliers`, `units`, `tab` (writable computed, `'supplies'|'suppliers'`, default supplies), `catId` (number|null), `q`, `supplyId`, `supplierId` (writable computeds from the URL), `newKind` (ref `null|'supply'|'supplier'`), `busy`; derived `sortedGroups`, `visibleSupplies` (search ignores `catId`), `visibleSuppliers`, `currentGroup`, `openSupply`, `openSupplier`, `countsByGroup`, `noSupplierCount`, `summary`; actions `setTab(tab)` (closes drawers), `selectCat(id|null)` (clears `q`), `setSearch(text)` (clears `catId` when non-empty), `openNew(kind)`, `closeDrawers()`, `saveSupply(input, id|null)` (throws ApiError; replaces/inserts sorted; toast), `deleteSupply(id)` (throws), `createGroup(name)`, `renameGroup(id, name)` (throws), `deleteGroup(id)` (throws; clears `catId` if selected), `moveGroup(id, dir)` (optimistic; rollback restores positions onto current records), `saveSupplier(input, id|null)` (throws; also refreshes `preferredCount/backupCount` of every supplier from the response), `deleteSupplier(id)` (throws; afterwards patches local supplies: `supplierId === id → null`, removes id from every `backupSupplierIds`, and recomputes supplier stats locally).

- [ ] **Step 1: Write the failing tests** (mock `../../lib/api.js` as in `useMenus.test.js`; fixture: 2 groups, 3 suppliers, 4 supplies): `mirrors tab, cat and drawers to the url`; `search ignores the category and clears it`; `saveSupply inserts a new supply in name order and toasts`; `deleteSupplier patches dependants` (preferred → null on two supplies, removed from a backup list, `noSupplierCount` rises by 2, supplier removed; `api.delete` called with `/admin/api/suppliers/2`); `moveGroup is optimistic and restores positions onto current records` (rename completes while the order request is pending, the order request then rejects → name kept, positions restored; `api.put` called with `/admin/api/supply-groups/order` and the full id list); `deleteGroup clears a selected cat`; `renameGroup rethrows a 409` (`fields.name` surfaces to the caller); `setTab closes an open drawer`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (pattern: `sections/menus/useMenus.js`, including the per-mutation `target` capture is NOT needed here — there is one dataset and no tab-level fetch; keep it simple). **Step 4: Run** file + `npm test`. **Step 5: Commit** — `feat(supplies): useSupplies composable`

---

### Task 9: `DayChips`, `SupplierPicker`, `CategoryPane`

**Files:**
- Create under `sections/supplies/`: `DayChips.vue`, `DayChips.test.js`, `SupplierPicker.vue`, `SupplierPicker.test.js`, `CategoryPane.vue`, `CategoryPane.test.js`

**Interfaces:**
- Produces: `DayChips` props `modelValue: number[]`; emits `update:modelValue` (sorted); renders 7 `BoChip filter` with `data-test="day-N"`, `aria-pressed`. `SupplierPicker` props `suppliers`, `preferredId: number|null`, `backupIds: number[]`, `units` not needed; emits `update:preferredId`, `update:backupIds`; renders a first card `data-test="pick-none"` then one `.bo-supplier-card` per supplier (`data-test="pick-<id>"`, `role="radio"`, `aria-checked`) with the sub-line `{contactPerson} · {telephone} · παραδίδει {daysText}` (parts skipped when empty) and an "Επίσης"/"Επίσης ✓" `BoChip filter` (`data-test="also-<id>"`, `disabled` on the preferred); picking a preferred that is a back-up emits `update:backupIds` without it; a filter input `data-test="pick-filter"` appears when `suppliers.length > 8`. `CategoryPane` props `groups` (sorted), `counts`, `total`, `selectedId`, `busy`; emits `select(id|null)`, `move(id, dir)`, `add(name)`, `rename(id, name)` (returns a promise; the pane shows `error.fields.name` or `error.message` inline when it rejects and stays in rename mode), `delete(id)`; the selected row shows ▲▼, "Μετονομασία" (`data-test="cat-rename"` → inline input `data-test="rename-input"` with Αποθήκευση/Ακύρωση) and "Διαγραφή" (`data-test="cat-delete"`, disabled with `title` while count > 0, otherwise `BoConfirmInline`); footer add field `data-test="new-cat"` / `data-test="add-cat"`; chip-row rendering under 900px like the Menus pane (`.bo-cats--list` / `.bo-cats--chips`). Rows are a wrapper div with an inner real button (the Task 9 ruling from the Menus plan).

- [ ] **Step 1: Write the failing tests**: `DayChips` (toggle emits sorted array; pressed state); `SupplierPicker` (`pick-none` selected when `preferredId` null; clicking `pick-2` emits `update:preferredId [2]`; when 2 was a back-up it also emits `update:backupIds` without 2; `also-2` disabled while 2 is preferred; `also-3` toggles; filter hidden with 3 suppliers and shown with 9, filtering by name); `CategoryPane` (counts and `is-selected`; tools only on the selected row; rename flow emits `rename(10, 'Νέο')` and closes on resolve; a rejected rename with `fields.name` shows the text and keeps the input; delete disabled with `title` when count > 0; confirm emits `delete`; add trims and clears).
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: Run** `npm test`. **Step 5: Commit** — `feat(supplies): day chips, supplier picker and category pane`

---

### Task 10: `SupplyDrawer` and `SupplierDrawer`

**Files:**
- Create: `SupplyDrawer.vue`, `SupplyDrawer.test.js`, `SupplierDrawer.vue`, `SupplierDrawer.test.js`

**Interfaces:**
- Produces: `SupplyDrawer` props `open`, `supply` (null = new), `groupId` (initial for new), `groups`, `suppliers`, `units`, `busy`, `onSave(input, id|null)` (throws), `onDelete(id)` (throws); emits `close`. Layout per spec §2.4 with `data-test` hooks `name`, `group`, `unit`, `price`, `previous-price`, `vat`, `active`, `note`, `delete`, `delete-error`, `save`, `hint`; `BoDrawer` width 420; field errors from `e.fields` under `name`, `groupId`, `unit`, `price`, `vatRate`, `supplierId`/`backupSupplierIds` (shown under the picker), otherwise `errorText`. `SupplierDrawer` props `open`, `supplier`, `supplies` (for the kicker counts and the delete warning), `busy`, `onSave`, `onDelete`; emits `close`; hooks `company`, `contact`, `telephone`, `email`, `note`, `info`, `delete`, `save`; delete disabled with the invoices text when `supplier.invoiceCount > 0`.

- [ ] **Step 1: Write the failing tests**: `SupplyDrawer` — new: title "Νέα προμήθεια", kicker "Στην κατηγορία {group}", save disabled + hint "Δώστε όνομα.", type name → enabled, pick preferred 2 and also 3, price "3,5", vat 13 → `onSave` body `{name, note: null, groupId, unit:'kg', price: 3.5, vatRate: 13, isActive: true, supplierId: 2, backupSupplierIds: [3]}` and `close` emitted; existing: kicker "{group} · {supplier}", `previous-price` line "Προηγούμενη €2,00 · έως 01/01/2026", `onSave` rejects `{fields: {name: 'Υπάρχει ήδη'}}` → error under name, no close; delete → confirm → `onDelete` rejects 409 → `delete-error` shows the message. `SupplierDrawer` — new: title/info text; existing with `preferredCount 3, backupCount 1`: kicker; days chips toggle into the body; `onSave` body `{name, contactPerson, telephone, email, deliveryDays: [1,5], note}`; email error from `fields.email`; delete confirm hint "3 προμήθειες θα μείνουν χωρίς προτιμώμενο προμηθευτή."; `invoiceCount 2` → delete disabled and info "Έχει 2 τιμολόγια — δεν διαγράφεται".
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (pattern: `sections/menus/ItemDrawer.vue`; drafts via `supplyDraft`/`supplierDraft`, re-init on `open` false→true). **Step 4: Run** `npm test`. **Step 5: Commit** — `feat(supplies): supply and supplier drawers`

---

### Task 11: Tables, `SuppliesApp`, entry point and mount tests

**Files:**
- Create: `SuppliesTable.vue`, `SuppliersTable.vue`, `SuppliesApp.vue`, `SuppliesApp.test.js`
- Modify: `frontend/src/admin/sections/supplies/main.js` (replace the stub)

**Interfaces:**
- Produces: `SuppliesTable` props `supplies`, `groups`, `suppliers`, `units`, `searching`, `emptyText`; emits `open(id)`; rows `data-test="row-<id>"` with hooks `name`, `sub`, `cat`, `unit`, `preferred`, `price`, `also`, `edit`; `is-faded` when inactive. `SuppliersTable` props `suppliers`, `supplies`, `groups`, `emptyText`; emits `open(id)`; hooks `name`, `contact`, `groups`, `delivers`, `preferred-for`, `edit`. `SuppliesApp` props `data`, `shoppingUrl`; header per spec §2.3 (`data-test` `shopping-link`, `add-supply`, `add-supplier`, `search`, `list-title`); `main.js` mounts it with `JSON.parse(el.dataset.props)`.

- [ ] **Step 1: Write the failing tests** `SuppliesApp.test.js` (api mocked; fixture from Task 8): renders header summary "4 προμήθειες σε 2 κατηγορίες · 3 προμηθευτές · 1 χωρίς προμηθευτή", the shopping link href, tabs; selecting a category filters rows and sets the title; searching "τυρ" (accentless) finds "Τυρί φέτα", clears the category and shows the group in the sub-line; `?tab=suppliers` renders the suppliers table with "Δευ, Τετ, Παρ" and "2 προμήθειες"; `?supply=1` opens the drawer with the name; save replaces the row and toasts; add-supply in a selected category pre-selects it; deleting a supplier from its drawer turns its rows to "Χωρίς προμηθευτή" and updates the summary; group rename 409 shows inline; Escape with a drawer open closes only the drawer (overlay stack); `add-cat` creates and selects; group reorder rollback restores order.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the two tables, the app (pattern: `MenusApp.vue`; drawers keyed per record) and `main.js`. **Step 4: Run** `npm test && npm run build`, then `ddev exec vendor/bin/phpunit tests/Functional/SuppliesPageTest.php`. **Step 5: Commit** — `feat(supplies): SuppliesApp — tabs, categories, tables and drawers wired to the API`

---

### Task 12: Retire the legacy pages, relink, route test, docs

**Files:**
- Modify: `app/routes.php`, `src/templates/admin/partials/bo_shell.twig` (lines 40–41), `src/templates/admin/supply_aliases.twig:23`, `src/templates/admin/view_invoice.twig:83`, `tests/Functional/AdminRoutesTest.php`, `CLAUDE.md`
- Delete: `src/Application/Actions/Admin/{CreateSupply,UpdateSupply,DeleteSupply,SortSupplyGroups,CreateSupplier,UpdateSupplier,DeleteSupplier}.php`, `src/templates/admin/{supplies,suppliers,create_supply,update_supply,create_supplier,update_supplier}.twig`

- [ ] **Step 1: Extend the failing route test** — add to `AdminRoutesTest` a method `test_legacy_supplies_routes_are_not_registered`: removed `/admin/supplies/create|update|delete`, `/admin/supply-groups/sort`, `/admin/suppliers/create|update|delete`; kept `GET /admin/supplies`, `GET /admin/suppliers`, `GET /admin/invoices`, `GET /admin/supply-aliases`, `GET /admin/api/supplies`, `PUT /admin/api/supply-groups/order`, `DELETE /admin/api/suppliers/{id:[0-9]+}`.
- [ ] **Step 2: Run to verify failure.** **Step 3:** remove the seven routes and `use` lines, `git rm` the actions and templates, grep `src app tests` for the class names and the path fragments (expect nothing left except the test's removal list), relink the two template hrefs to `/admin/supplies?supply={{…}}`, sidebar "Προμηθευτές" → `/admin/supplies?tab=suppliers`. **Step 4: CLAUDE.md** — add a bullet after the Menus page bullet: "Supplies page: `/admin/supplies?tab=&cat=&supply=&supplier=` is the Vue section `frontend/src/admin/sections/supplies/` (action `Application\Actions\Admin\Supplies`); `/admin/suppliers` redirects to its suppliers tab; invoices and supply-aliases pages stay legacy and link to `?supply=`." **Step 5: Run** `cd frontend && npm test && npm run build && cd .. && ddev exec vendor/bin/phpunit`; `curl -s -o /dev/null -w '%{http_code}\n' https://sop.ddev.site/admin/supplies/create` → 404 (or 302 to login). **Step 6: Commit** — `chore(supplies): retire the legacy supplies and suppliers editors, relink invoices and aliases`

---

## Deploy order (after merge)

1. Pull the code, then immediately `php migrations/expand_invoice_schema_for_mydata.php` (if never run on that database) and `php migrations/add_supplier_contacts_and_backup_suppliers.php`, then `php migrations/add_api_permissions_for_supplies.php` — the entity maps the new columns, so admin pages fail until they exist.
2. `cd frontend && npm ci && npm run build`; `composer install`.

## Manual checklist (user, at 1280px and 390px, on the live 311 supplies / 95 suppliers)

- [ ] `/admin/supplies` opens on the first category; the summary counts match; the Shopping link opens the Shopping app; `/admin/suppliers` lands on the Προμηθευτές tab.
- [ ] Categories: select, ▲▼, add, rename (and a duplicate name shows the error inline), delete only when empty.
- [ ] Supplies: search by accentless Greek, by supplier and by note; open, edit unit/price/VAT/active/note, pick preferred and back-ups (the preferred cannot also be "Επίσης"), save; previous price line after a price change; delete a supply used in a recipe → the 409 message.
- [ ] Suppliers: contact fields, delivery days, note; the table's "Παραδίδει" and "Προτιμώμενος για"; delete a supplier used as preferred → its supplies show "Χωρίς προμηθευτή"; a supplier with invoices cannot be deleted.
- [ ] 390px: category chip row, reduced columns, full-width drawers; Escape closes only the top drawer.
- [ ] `/admin/invoices` and `/admin/supply-aliases` still work and their supply links open the drawer via `?supply=`.
