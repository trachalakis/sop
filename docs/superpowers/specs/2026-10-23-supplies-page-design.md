# Supplies & Suppliers page (back-office sub-project 3) — design

**Date:** 2026-10-23
**Design source:** `design/05-back-office/BOSupplies.dc.html` (B7 · Supplies — categories, supplies, preferred & back-up suppliers, 1280×820) and `design/README.md` (tokens, domain rules).
**Builds on:** sub-project 1 (shell, design-system CSS, `Bo*` components, `lib/{api,i18n,toast,urlState,overlays}.js`, JSON-API conventions) and the Menus page (sub-project 2b) patterns: `useX` composable, pure helpers module, drawers keyed per record, topmost-only Escape, `?param=` URL state.

## 0. Intent

Give the manager one screen to keep the supply catalogue in order: which supplies exist, in which category and unit, who is the preferred supplier for each and who the back-ups are, plus the suppliers' contact details and delivery days. The Shopping mini app (separate sub-project) reads this data to group shopping lists by preferred supplier and check delivery days, so the fields the design adds (back-up suppliers, delivery days, contact person, email, notes) are the point of this sub-project, not decoration.

The user chose to build straight from the design screen without a requirements conversation; every product decision below that the design does not settle is marked **(my call)** for review.

**Goals:** the B7 screen in Greek on the new shell; the data it needs in the model and the JSON API; retire the legacy supplies/suppliers editors.
**Non-goals:** shopping lists (the design's "lists" tab is the Shopping app; this page only links to it), invoices and supply aliases (their legacy pages stay and are relinked), recipes, price-history charts, custom fields.
**Anti-goals:** losing data the legacy pages hold (price, VAT, active flag, price history, custom-field values stay in the database even where the new page no longer edits them); making the Shopping app's existing endpoint (`/shopping-lists-app/*`) or the GraphQL `Supply`/`Supplier` types change shape.

## 1. Backend

### 1.1 Model changes (one migration: `migrations/add_supplier_contacts_and_backup_suppliers.php`, idempotent, `--dry-run`, exit 1 on failure)

- `suppliers`: add `contact_person VARCHAR(128) NULL`, `delivery_days JSONB NULL` (array of ints 1–7, Monday = 1; `NULL`/`[]` = no delivery, "we collect"), `note VARCHAR(255) NULL`. Map the `email_address` column into the entity (`Supplier::getEmail/setEmail`): it exists in the dev table (verified; 1 of 95 suppliers has a value) but no migration in the repo created it, so the migration also does `ADD COLUMN IF NOT EXISTS email_address VARCHAR(128) NULL` to be safe on production; no backfill (the `details` JSON holds no email keys on dev). Entity gains getters/setters `getContactPerson`, `getDeliveryDays(): array`, `getNote`. The legacy `afm`, `details`, `address`, `occupation`, `tax_office`, `tax_registration_number` columns stay untouched and are not shown (the invoices pages use them). Fix the existing entity defect while there: `getTelephoneNumber()`/`setTelephone()` read and write an undeclared `$telephoneNumber` property while the mapped property is `$telephone` (every supplier currently appears without a phone); the API and serializer use the mapped property.
- `supplies`: add `note VARCHAR(255) NULL`. Entity `Supply::getNote/setNote`.
- New table `supply_backup_suppliers (supply_id INT NOT NULL REFERENCES supplies ON DELETE CASCADE, supplier_id INT NOT NULL REFERENCES suppliers ON DELETE CASCADE, PRIMARY KEY (supply_id, supplier_id))`; entity `Supply::$backupSuppliers` ManyToMany (`getBackupSuppliers(): Collection`, `setBackupSuppliers(Collection)`), ordered by supplier name when serialized.
- Unit: new enum `Domain\Enums\SupplyUnit` with cases `kg='kg'`, `liters='liters'`, `item='item'`, `carton='carton'`, `crate='crate'`, `bottle='bottle'`, `pack='pack'` (the first four are the existing `PriceUnit` values, so no data changes); `Supply::$priceUnit` switches to `enumType: SupplyUnit::class`. `getPriceUnit(): string` keeps returning the value (GraphQL and the Shopping app read it). **(my call)** a separate enum rather than widening `PriceUnit`, which the menu drawer also validates against.
- Prerequisite on the dev database: `migrations/expand_invoice_schema_for_mydata.php` has not been run there (the entity maps `suppliers.afm`, the dev table lacks it); run it before this sub-project's migration. CLAUDE.md lists both.

### 1.2 JSON API (`src/Application/Actions/Admin/Api/Supplies/`, conventions from CLAUDE.md)

Everything the page needs fits one payload (311 supplies, 95 suppliers, 23 groups), so there is no per-record GET.

- `GET /admin/api/supplies` → `{ groups: [Group], supplies: [Supply], suppliers: [Supplier], units: [{id, label}] }`.
  - `Group { id, name, position, count }` (count = supplies in the group, active or not), ordered by position, name.
  - `Supply { id, name, note, groupId, unit, price (number, 0 = unknown), vatRate (number|null), isActive, supplierId (int|null), backupSupplierIds: [int], previousPrice: {price, validFrom (ISO date)}|null }`, ordered by name (Greek collation, `localeCompare` on the client). `previousPrice` is `{price, validFrom}` where `price` comes from the second-newest `supply_price_history` row and `validFrom` is the date of the newest row (when the current price took effect), or null when the supply has fewer than two rows. A history row means "this price is valid from `valid_from`".
  - `Supplier { id, name, contactPerson, telephone, email, deliveryDays: [int], note, preferredCount, backupCount, invoiceCount }`, ordered by name.
- Supplies: `POST /admin/api/supplies` (201 `{supply}`), `PUT /admin/api/supplies/{id}` (`{supply}`), `DELETE /admin/api/supplies/{id}` (204; 409 `conflict` "Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται" when any row in `ingredients`, `menu_item_ingredients` or `shopping_list_entries` references it — checked with explicit counts before deleting, because the first and last of those foreign keys cascade and would silently erase recipe lines and shopping-list entries; aliases, price history and backup rows do cascade). Body fields: `name` (required, ≤128, unique → 409 `fields.name`), `note` (≤255, empty → null), `groupId` (required, must exist → 422 `fields.groupId`), `unit` (SupplyUnit value, default `kg`), `price` (number ≥ 0, default 0), `vatRate` (null | number 0–100), `isActive` (bool, default true), `supplierId` (int|null, must exist → 422), `backupSupplierIds` (int[], must exist, never contains `supplierId`, server drops it silently). On `PUT`, when `price` is present and differs from the stored value, a `SupplyPriceHistory` row is recorded holding the NEW price with `validFrom = now` (same rule as the legacy `UpdateSupply`, and what `Supply::getPriceAt()` reads), including a change from 0.
- Groups: `POST /admin/api/supply-groups` (`{name}` → 201 `{group}`, position = max+1, unique → 409), `PUT /admin/api/supply-groups/{id}` (`{name}`), `DELETE /admin/api/supply-groups/{id}` (204; 409 while it has supplies: "Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες"), `PUT /admin/api/supply-groups/order` (`{ids}`, 204; fixed path registered before `{id}`).
- Suppliers: `POST /admin/api/suppliers` (201 `{supplier}`), `PUT /admin/api/suppliers/{id}` (`{supplier}`), `DELETE /admin/api/suppliers/{id}` (204; 409 when `invoiceCount > 0`: "Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται"; otherwise allowed: supplies' preferred becomes null (DB `ON DELETE SET NULL`), backup rows cascade). Body: `name` (required, ≤128, unique → 409 `fields.name`), `contactPerson` (≤128), `telephone` (≤64), `email` (≤128, must contain `@` when non-empty → 422), `deliveryDays` (int[] subset of 1–7, de-duplicated, sorted), `note` (≤255). Empty strings become null.
- All writes flush and clear APCu as the Menus API does (`apcu_clear_cache`), because the GraphQL supply query is cached.
- Permissions: migration `add_api_permissions_for_supplies.php` copies the roles of `/admin/supplies` to `admin/api/supplies`, `admin/api/supply-groups`, `admin/api/suppliers` (same pattern as `add_api_permissions_for_menus.php`).

### 1.3 Page action

`Application\Actions\Admin\Supplies` renders `admin/bo_skeleton.twig` with `section: 'supplies'`, `pageTitle: 'Προμήθειες'`, `activeNavLink: 'supplies'`, `props: { data: <the GET payload>, shoppingUrl: '/shopping-lists-app/update' }`. `Application\Actions\Admin\Suppliers` is removed; the route `/admin/suppliers` redirects (302) to `/admin/supplies?tab=suppliers` so old bookmarks keep working **(my call)**.

### 1.4 Removed and relinked

- Removed routes and actions: `/admin/supplies/create|update|delete` (`CreateSupply`, `UpdateSupply`, `DeleteSupply`), `/admin/supply-groups/sort` (`SortSupplyGroups`), `/admin/suppliers/create|update|delete` (`CreateSupplier`, `UpdateSupplier`, `DeleteSupplier`); `Suppliers` action replaced by the redirect. Templates removed: `supplies.twig`, `suppliers.twig`, `create_supply.twig`, `update_supply.twig`, `create_supplier.twig`, `update_supplier.twig`.
- Kept legacy pages: `/admin/invoices*`, `/admin/supply-aliases*` (sidebar links stay). Their templates link `/admin/supplies/update?id=X` → `/admin/supplies?supply=X`; any link to `/admin/suppliers/update?id=Y` → `/admin/supplies?tab=suppliers&supplier=Y`.
- Sidebar: "Προμήθειες" → `/admin/supplies`; sub-link "Προμηθευτές" → `/admin/supplies?tab=suppliers`.
- A route test asserts the removed routes are gone and the kept ones (page, redirect, invoices, aliases, API) remain.

## 2. Front end

### 2.1 Files

```
frontend/src/admin/sections/supplies/
  main.js             mounts SuppliesApp with the embedded props
  SuppliesApp.vue     header, tabs, layout, overlays
  useSupplies.js      state + API calls
  supplies.js         pure helpers: search, summary, daysText, priceText, groupCounts, supplierStats
  CategoryPane.vue    groups list (+ add field, rename/delete for the selected one, ▲▼)
  SuppliesTable.vue   supplies rows
  SuppliersTable.vue  suppliers rows
  SupplyDrawer.vue    supply editor
  SupplierDrawer.vue  supplier editor
  SupplierPicker.vue  preferred/back-up chooser used by SupplyDrawer
  DayChips.vue        Mon–Sun toggles used by SupplierDrawer
  *.test.js
frontend/src/admin/messages/el.js        adds supplies.*
frontend/src/admin/styles/components.css adds the classes in §2.6
```

Reused as they are: `BoHeader`, `BoTabs`, `BoChip`, `BoField`, `BoToggleRow`, `BoSegmented`, `BoDrawer` (420px), `BoConfirmInline`, `BoToast`, `BoEmpty`, `BoReorder`, `BoIcon`, `lib/overlays.js`, `useUrlState`, `useToast`, `lib/list.js`.

### 2.2 State and URL

`useSupplies(props)` holds `groups`, `supplies`, `suppliers`, `units`, `tab` (`supplies|suppliers`), `catId` (null = all), `q`, `supplyId` / `supplierId` (open drawer), `newKind` (`supply|supplier|null`), `busy`. URL mirrors `tab`, `cat`, `supply`, `supplier`. Every write replaces the record from the response; group reorder is optimistic with rollback (positions restored onto current records, as in Menus). Deleting a supplier patches every supply that referenced it (preferred → null, removed from backups) without a reload. Search is client-side over name, note, group name and preferred-supplier name, accent- and final-sigma-insensitive (reuse `normalize` from the menus helpers by moving it to `lib/text.js` **(my call)**).

### 2.3 Screen (Greek; design mapping)

**Header.** "Προμήθειες"; summary "{n} προμήθειες σε {g} κατηγορίες · {s} προμηθευτές" plus " · {k} χωρίς προμηθευτή" when k > 0; a muted link "Οι λίστες αγορών ζουν στο Shopping →" to `shoppingUrl`; actions "+ Προσθήκη προμήθειας" and "+ Προσθήκη προμηθευτή". Tabs (`BoTabs`): "Προμήθειες" / "Προμηθευτές"; switching tabs closes any drawer.

**Supplies tab.** Left pane "Κατηγορίες" (`260px minmax(0,1fr)` grid, like Menus): one row per group with its count (selected row shows ▲▼ and "Μετονομασία" / "Διαγραφή" affordances: rename is an inline input with Αποθήκευση/Ακύρωση; delete is disabled with the tooltip "Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες" while count > 0, otherwise an inline confirm); footer "Νέα κατηγορία" input + add. Right card: toolbar with the title ("{cat} · n" / search: "Αποτελέσματα για «q» · n"), search field "Αναζήτηση προμήθειας, κατηγορίας ή προμηθευτή" (search clears the category like Menus), and the table with columns `minmax(180px,1.6fr) 1fr 80px minmax(140px,1.3fr) minmax(120px,1fr) 44px`: Προμήθεια (name bold; sub-line = note, or the group name when searching; "Ανενεργή" first when `!isActive`, faded row) · Κατηγορία · Μονάδα · Προτιμώμενος προμηθευτής (name, or "Χωρίς προμηθευτή" in red `--bo-red-text`; second line "€{price} / {unit}" when price > 0) · Επίσης από (back-up supplier chips, or "—") · edit. Empty states: "Δεν βρέθηκε τίποτα για «q»." / "Τίποτα στην κατηγορία {cat} ακόμη. Προσθέστε μια προμήθεια." Clicking the name or the edit button opens `SupplyDrawer`.

**Suppliers tab.** One card with the table `minmax(160px,1.4fr) minmax(160px,1.3fr) minmax(140px,1.2fr) 1fr 120px 44px`: Προμηθευτής (name; sub-line note) · Επικοινωνία (contact person; sub-line telephone · email) · Προμήθειες (chips of the groups this supplier is preferred for) · Παραδίδει (`daysText`: "κάθε μέρα" / "Δευ–Σάβ" / "Δευ–Παρ" / "Δευ, Τετ, Παρ" / "Χωρίς παράδοση · παραλαβή") · Προτιμώμενος για ("{n} προμήθειες") · edit. Search field "Αναζήτηση προμηθευτή" over name, contact, telephone, email. Empty state "Δεν υπάρχουν προμηθευτές ακόμη."

### 2.4 Supply drawer (420px)

Kicker: existing → "{group} · {preferred supplier|χωρίς προμηθευτή}", new → "Στην κατηγορία {group}"; title = name or "Νέα προμήθεια". Fields: Όνομα; Κατηγορία (select); Μονάδα (select over `units`); "Προτιμώμενος προμηθευτής — από ποιον παραγγέλνετε συνήθως" (`SupplierPicker`: a radio-card per supplier with the sub-line "{contact} · {telephone} · παραδίδει {daysText}", a first card "Χωρίς προμηθευτή", and on every non-preferred card an "Επίσης" toggle chip that marks it as back-up; the preferred card's "Επίσης" is disabled; picking a preferred that was a back-up removes it from the back-ups; a search field above the list filters the cards once there are more than 8 suppliers **(my call)**); hint "«Επίσης» σημαίνει εφεδρικός προμηθευτής για όταν ο προτιμώμενος δεν μπορεί να παραδώσει."; "Τελευταία τιμή (€ ανά {unit})" number input, optional, with the previous price under it when known ("Προηγούμενη €{p} · έως {date}"); "ΦΠΑ %" select (—, 0, 6, 13, 24) **(my call: kept because 262 supplies carry a rate and invoices use it)**; `BoToggleRow` "Ενεργή" ("Οι ανενεργές δεν εμφανίζονται στις λίστες αγορών") **(my call: the flag exists and the Shopping app filters on it)**; "Σημείωση (προαιρετική)". Existing supplies: "Διαγραφή προμήθειας" → inline confirm; a 409 replaces it with the server message and "Εντάξει". Footer: hint ("Δώστε όνομα." while empty), Κλείσιμο/Απόρριψη, "Αποθήκευση" / "Προσθήκη προμήθειας" (disabled without a name). **(my call)** the preferred supplier is not required to save, unlike the design, because 244 of 311 existing supplies have none and editing them must not force a choice; the summary count and the red "Χωρίς προμηθευτή" keep the gap visible.

### 2.5 Supplier drawer (420px)

Kicker: existing → "Προτιμώμενος για {n} προμήθειες · εφεδρικός για {m}"; title = name or "Νέος προμηθευτής". Fields: Εταιρεία; Υπεύθυνος επικοινωνίας; Τηλέφωνο; Email ("για αποστολή παραγγελιών"); Ημέρες παράδοσης (`DayChips` Δευ…Κυρ, none = "παραλαβή από εμάς"); Σημείωση ("ώρα παραγγελίας, ελάχιστη παραγγελία, όροι πληρωμής…"). Info line: new → "Μόλις αποθηκευτεί, επιλέξτε τον σε κάθε προμήθεια που παραδίδει."; existing → "Προτιμώμενος προμηθευτής για {n} προμήθειες. Αν διαγραφεί, μένουν χωρίς προμηθευτή." or "Δεν είναι ακόμη προτιμώμενος για καμία προμήθεια."; with invoices: "Έχει {k} τιμολόγια — δεν διαγράφεται" and the delete button disabled. Delete → inline confirm "Διαγραφή «{name}»;" + " {n} προμήθειες θα μείνουν χωρίς προτιμώμενο προμηθευτή." when n > 0. Footer: Κλείσιμο/Απόρριψη, "Αποθήκευση" / "Προσθήκη προμηθευτή" (disabled without a name); server `fields.name` (duplicate) and `fields.email` render under their fields.

### 2.6 CSS additions (`components.css`, all `bo-`)

`.bo-table--supplies` and `.bo-table--suppliers` (the column templates above; under 600px `minmax(0,1fr) 80px 44px` for supplies and `minmax(0,1fr) 44px` for suppliers, hiding the other columns), `.bo-supplier-card` (radio-card variant with the "Επίσης" chip at the right), `.bo-day-chips`, `.bo-link-muted` (the Shopping link in the header). Reuse `.bo-page--menus` as a generic `.bo-page--pane` **(my call: rename in place, update the Menus app)**, `.bo-cats*`, `.bo-toolbar`, `.bo-chip--toggle`, `.bo-collapsible` where useful. Under 900px the category pane becomes the chip row, as in Menus.

### 2.7 Messages

All strings under `supplies.*` in `messages/el.js`; unit labels under `supplies.units` (kg Κιλό, liters Λίτρο, item Τεμάχιο, carton Κιβώτιο, crate Τελάρο, bottle Μπουκάλι, pack Πακέτο); day names under `supplies.days`.

## 3. Testing

- PHP: migration run/re-run (`--dry-run`, real, idempotent re-run) with the dev counts; `SuppliesApiTest` (list payload shape and ordering; create/update/delete a supply with backups, price-history row on price change, 409 on duplicate name and on FK conflict, backup list never contains the preferred); `SupplyGroupsApiTest` (create, rename, order, delete-with-supplies 409); `SuppliersApiTest` (create/update with delivery days validation, email check, delete cascades backups and nulls preferred, 409 with invoices); `SuppliesPageTest` (bo_skeleton, props keys, `?tab=`); `AdminRoutesTest` extended for the removed/kept/redirect routes; GraphQL `Supply.unit` still returns the raw value.
- Vitest: `supplies.test.js` (search across fields with accents and final sigma, `daysText` cases, summary with and without the no-supplier part, supplier stats); component tests for `SupplierPicker` (pick preferred clears its back-up; "Επίσης" disabled on the preferred; filter), `DayChips`, `CategoryPane` (rename, delete gate), both drawers (save disabled states, server field errors, 409 on delete, previous-price line); `SuppliesApp.test.js` with `api` mocked: render from props, tab switch via URL, category select, search, open from `?supply=` / `?supplier=`, save replaces the row, delete supplier nulls preferred rows, group reorder with rollback, new supply lands in the selected category, Escape closes only the topmost overlay.
- Manual (user): the checklist in the plan, at 1280px and 390px, on the live 311 supplies / 95 suppliers.

## 4. Files (summary)

New: `frontend/src/admin/sections/supplies/`, `migrations/add_supplier_contacts_and_backup_suppliers.php`, `migrations/add_api_permissions_for_supplies.php`, `src/Domain/Enums/SupplyUnit.php`, `src/Application/Actions/Admin/Api/Supplies/*`, `src/Application/Serializers/{SupplySerializer,SupplierSerializer,SupplyGroupSerializer}.php`, `frontend/src/admin/lib/text.js`, the tests above.
Changed: `src/Domain/Entities/{Supply,Supplier}.php`, repositories as needed, `src/Application/Actions/Admin/Supplies.php` (rewritten), `app/routes.php`, `src/templates/admin/partials/bo_shell.twig`, the invoice and alias templates' links, `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `frontend/src/admin/sections/menus/menus.js` (import `normalize` from `lib/text.js`), `CLAUDE.md` (migrations list, page bullet).
Removed: the eight legacy actions and six templates listed in §1.4.
