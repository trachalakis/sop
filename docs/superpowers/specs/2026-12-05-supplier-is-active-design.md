# Supplier `is_active` — design

**Date:** 2026-12-05
**Scope:** add an `is_active` flag to the Supplier entity, use **active suppliers only** wherever a supplier is
offered as a choice across the app, and give the Suppliers page the Staff "hide inactive + toggle" pattern.

## Intent & decisions (owner-directed)

- A supplier gains `is_active` (boolean). Existing suppliers are all **active** (`DEFAULT true`).
- **Throughout the app, only active suppliers are offered as choices.** Pickers and selection lists show active
  suppliers only.
- **Existing references are preserved** (the menu-item/printer lesson): a supply already pointing at a
  now-inactive supplier (its preferred `supplies.supplier_id` or a `supply_backup_suppliers` row) keeps it and
  still shows it; an inactive supplier is simply not offered as a *new* choice. Display of a stored reference is
  never silently dropped.
- The **Suppliers page** hides inactive suppliers by default and reveals them with a **"show inactive" toggle at
  the bottom of the table — exactly like the Staff people table** (`PeopleTable`'s `showInactive`/`bo-people__more`).
  (Not the menu-items "outside the card" variant; the owner asked for the users/Staff pattern.)
- The **supplier edit form** gains an `is_active` toggle.

## Backend footprint

- **Migration** `migrations/add_supplier_is_active.php`: `ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS
  is_active boolean NOT NULL DEFAULT true`. Run **before** the code (the entity maps it non-nullably). Idempotent,
  `--dry-run` prints the supplier count. Rollback: `DROP COLUMN is_active`.
- `src/Domain/Entities/Supplier.php`: add `#[ORM\Column(type: 'boolean', name: 'is_active')] private bool
  $isActive = true;` with `getIsActive()`/`setIsActive()` (mirror `Supply::$isActive`).
- `src/Application/Actions/Admin/Api/Supplies/Input/SupplierInput.php`: parse `isActive` as a boolean (the way
  the codebase parses other booleans), defaulting **true** when absent (so a create with no flag is active).
- `CreateSupplier.php` / `UpdateSupplier.php`: set `isActive` from the input (create defaults true; update writes
  the parsed value).
- `src/Application/Serializers/SupplierSerializer.php`: add `'isActive' => $supplier->getIsActive()`.
- `src/Domain/Repositories/SuppliersRepository.php`: add `findActive(): array` = `findBy(['isActive' => true],
  ['name' => 'ASC'])` — the one "offer these" list for backend callers.
- `src/Application/Actions/Admin/ReviewInvoice.php` (legacy invoice page, has a supplier `<select>`): change its
  `findBy([], ['name' => 'ASC'])` to `findActive()`, so the dropdown offers active suppliers only. The invoice's
  already-assigned supplier is rendered as text + a hidden input (the `<select>` only appears when unmatched), so
  nothing existing is dropped.
- `ListSupplies.php`: **keep returning all suppliers** (the frontend needs the full list — the tab reveals
  inactive via the toggle, and the picker needs to show a current inactive selection). The serializer now carries
  `isActive`, so the frontend filters per use.
- **Leave GraphQL `SupplierType` unchanged** — no supplier picker consumes it (floor/ios don't choose suppliers).
- **Leave the Shopping Lists app unchanged** — it *groups* supplies by their stored preferred supplier (display
  of an existing reference), it does not pick suppliers.

## Front-end footprint (`frontend/src/admin/sections/supplies/`)

- `SuppliersTable.vue`: add the Staff-style **hide-inactive + toggle** — a local `showInactive` ref (default
  false), `visibleRows` hiding `isActive === false` unless shown, an inactive count, and a toggle button at the
  **bottom of the table** (`data-test="toggle-inactive"`, `bo-people__more`, `:aria-pressed`) with copy mirroring
  `staff.showInactive {n}` / `staff.hideInactive`. A direct port of `PeopleTable` — keep the toggle **in/under the
  table as Staff does** (the owner said "like users").
- `SupplierPicker.vue`: the options it renders (`props.suppliers`) must be **active only**, **except** it always
  includes the currently-selected `preferredId` and any `backupIds` even if that supplier is inactive — so an
  existing inactive assignment stays visible and removable, and the current preferred isn't silently cleared.
  (Filter in the picker, or pass it a pre-filtered list that still contains the current selections — the picker
  is the natural owner of "active + current selections".)
- `SupplierDrawer.vue`: add an `is_active` toggle (a `BoToggleRow` like the menu item drawer's active toggle),
  bound to the supplier draft; a newly created supplier defaults active.
- `useSupplies.js` / `supplies.js`: carry `isActive` in the supplier draft and the save payload; provide whatever
  active-filtering helper the picker needs. The suppliers list in state stays the full list (tab + picker both
  read it, filtering per their rule).
- `frontend/src/admin/messages/el.js`: add the suppliers `showInactive`/`hideInactive` strings (wording like
  `staff.*`) and the supplier-form active toggle label/hint. Keep other copy.

## Tests

- Backend: `SupplierInput` parses/defaults `isActive`; `SupplierSerializer` emits it; `findActive()` returns only
  active, name-sorted; `ReviewInvoice` offers active only; create defaults active, update writes the flag.
- Front-end: `SuppliersTable` hides inactive by default and the toggle reveals them with the right count;
  `SupplierPicker` offers active only **but** still shows a currently-selected inactive preferred/backup;
  `SupplierDrawer` toggles active and saves it.
- Full `ddev exec vendor/bin/phpunit` + `cd frontend && npx vitest run` + `npm run build` green.

## Non-goals / notes

- No change to `in_stock`-style flags elsewhere, to the shopping app's grouping, or to GraphQL.
- Deleting vs deactivating a supplier stays as-is (delete still guarded by its existing blockers); `is_active` is a
  separate axis, like menu-item active vs delete.
- Deploy: run `add_supplier_is_active.php` **before** the code; it is additive and reversible (drop column).
