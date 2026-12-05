# Supplier is_active — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** Add `is_active` to Supplier, offer active suppliers only in every picker/list, and give the Suppliers page the Staff hide-inactive toggle — preserving existing references to now-inactive suppliers.

**Spec:** `docs/superpowers/specs/2026-12-05-supplier-is-active-design.md` (read it — exact file list and rules).

## Global Constraints

- Everywhere a supplier is *offered as a choice*, active only; an **existing** supply→supplier reference
  (preferred or backup) to an inactive supplier is preserved and still shown.
- `is_active` defaults **true**; existing rows all active.
- Migration runs **before** the code (entity maps a non-nullable column); additive, idempotent, `--dry-run`.
- Do not touch GraphQL `SupplierType` or the Shopping Lists app (display of stored references, not pickers).
- Greek copy via `el.js`, wording mirroring `staff.showInactive`/`hideInactive`.

## Review Focus

- An **inactive** supplier is not offered in `SupplierPicker`, but a supply whose current preferred/backup is
  inactive still shows (and can remove) it. (Task 2 tests.)
- The Suppliers tab hides inactive by default and the toggle reveals them with the right count. (Task 2 tests.)
- `findActive()` returns only active, name-sorted; the legacy invoice `<select>` offers active only. (Task 1.)
- Create defaults active; update writes the flag; serializer emits it. (Task 1.)
- Migration idempotent + `--dry-run`-safe. (Task 3.)

---

### Task 1: Backend — the field, API round-trip, active-only backend lists

**Files:** `src/Domain/Entities/Supplier.php`, `Api/Supplies/Input/SupplierInput.php`, `CreateSupplier.php`,
`UpdateSupplier.php`, `Serializers/SupplierSerializer.php`, `Repositories/SuppliersRepository.php`,
`Actions/Admin/ReviewInvoice.php`; tests in `tests/`.

**Produces:** supplier payloads carry `isActive`; `SuppliersRepository::findActive()` exists. (Task 2 consumes
`isActive` in the payload.)

**Steps (TDD):** add the entity mapping (`is_active`, default true) + getter/setter; parse/default `isActive` in
`SupplierInput` (default true); set it in Create (default true) and Update; add `isActive` to the serializer; add
`findActive()` (`findBy(['isActive' => true], ['name' => 'ASC'])`); switch `ReviewInvoice`'s supplier list to
`findActive()`. **Do NOT change `ListSupplies`** (it keeps returning all suppliers; the serializer now carries
`isActive`). Update/extend tests. Full `phpunit` green; commit.

### Task 2: Front-end — Suppliers tab toggle, active-only picker, drawer toggle

**Files:** `frontend/src/admin/sections/supplies/` — `SuppliersTable.vue`, `SupplierPicker.vue`,
`SupplierDrawer.vue`, `useSupplies.js`, `supplies.js`; `frontend/src/admin/messages/el.js`; matching `*.test.js`.

**Consumes:** Task 1's `isActive` on each supplier.

**Steps (TDD):**
- `SuppliersTable.vue`: port the Staff toggle (`PeopleTable.vue:17,42,79-80`) — `showInactive` ref, `visibleRows`
  hiding `isActive === false`, inactive count, a `data-test="toggle-inactive"` button at the bottom of the table.
- `SupplierPicker.vue`: render active suppliers only, **plus** always include the current `preferredId` and any
  `backupIds` even if inactive (so an existing inactive selection stays shown/removable).
- `SupplierDrawer.vue`: add a `BoToggleRow` for `is_active` bound to the draft; new supplier defaults active.
- `useSupplies.js`/`supplies.js`: carry `isActive` in the supplier draft + save payload; supply the picker the
  active-plus-current list (or let the picker filter).
- `el.js`: suppliers `showInactive`/`hideInactive` + the supplier-form active toggle label/hint.
- Drop/adjust tests accordingly. Full `vitest` green + `npm run build`; commit.

### Task 3: Migration

**Files:** Create `migrations/add_supplier_is_active.php` (uses `migrations/lib/migration_bootstrap.php`,
`--dry-run`, idempotent `ADD COLUMN IF NOT EXISTS is_active boolean NOT NULL DEFAULT true`, prints the supplier
count). Header comment: run **before** the code; rollback = `DROP COLUMN is_active`. The controller runs it
`--dry-run` for approval before any real run. Commit.
