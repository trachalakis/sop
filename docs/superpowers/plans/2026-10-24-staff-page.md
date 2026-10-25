# Staff page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One back-office page at `/admin/staff` that manages people, their PINs and their roles, and shows which role may open which part of the app — replacing `/admin/users`, `/admin/roles` and `/admin/permissions`.

**Architecture:** The established back-office shape: a JSON API under `/admin/api/{staff,roles,permissions}` over the existing `users`, `roles` and `user_permissions` tables, a Vue section in `frontend/src/admin/sections/staff/`, and a page action that embeds the list payload as props. Two migrations first, because the page would otherwise render seven serialized-PHP role columns and a role the code names but the table does not hold. Status comes from the time clock (`scans`), not from a session store.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL 17 / PHPUnit 11; Vue 3.5 `<script setup>` / Vite 6 / Vitest 3.

**Spec:** `docs/superpowers/specs/2026-10-24-staff-page-design.md`

## Global Constraints

- JSON API conventions (CLAUDE.md): actions in `src/Application/Actions/Admin/Api/<Section>/`, `Application\Http\JsonResponse::ok/error`, body `{"error":{"code","message","fields"?}}`, codes `validation` 422 / `not_found` 404 / `conflict` 409 / `bad_request` 400 / `forbidden` 403; writes carry `X-Requested-With: XMLHttpRequest`; every write ends with the support class's `flush()`; fixed sub-paths register before `{id:[0-9]+}`.
- **Every id — route placeholder and request body alike — goes through `Application\Http\RouteId`** (`of($args)` / `from($value)`). A value past `int4` must answer 404 or 422, never 500.
- **A body key that is PRESENT must validate or return 422** — never a silent fallback to a default. `null` is accepted only where it clears a value (`phone`, `notes`, `minimumManHours`).
- One secret: the PIN **is** the password. Setting it calls `User::setPassword()`; a PIN is never returned by any endpoint, never logged, never put in props.
- `webmaster` is never stored in `user_permissions.allowed_roles` — it bypasses `Middleware\Authorization`, so storing it would be a lie. The API refuses it with 422.
- Reserved role names, never renamed or deleted: `webmaster`, `employee`, `terminal`, `waiter` (compiled into `Application\Actions\Login`, `Middleware\Authorization`, `User::isEmployee()`, `User::isWaiter()`, `Application\Services\RoleAuthorizer::ORDERS_ROLES`).
- Email uniqueness is checked in the application, case-insensitively on the trimmed value, **only when the submitted value differs from the person's current one** (there is no unique index and 27 historical rows already collide).
- No Greek literal in any `.vue` or `.js` file under `sections/`: all copy lives in `frontend/src/admin/messages/el.js` and is read through `t()`; counts go through `plural()` with both `one` and `other`.
- No inline `style` attribute anywhere. A rule the design system lacks is added to `frontend/src/admin/styles/components.css` with the `bo-` prefix; colours and type come from `tokens.css`.
- **Never stage the owner's uncommitted files.** `src/templates/admin/user_scans.twig` is one of them and must not be touched by this branch — the legacy URLs stay alive as redirects instead. Commit named files only; never `git add -A`.
- Every commit ends with `Co-Authored-By: Claude Opus 5 <noreply@anthropic.com>`.
- Test commands: `cd frontend && npm test`; `npm run build` before PHPUnit; `ddev exec vendor/bin/phpunit`; migrations `ddev exec php migrations/<file>.php [--dry-run]`.

## Review Focus

1. **An id past `int4`** in `?person=`, in a route placeholder, or inside `roleIds` — must be 404/422, not the SQLSTATE 22003 500 this codebase has shipped four times. Pinned in Task 4 (page + list), Task 5 (`roleIds`) and Task 6 (delete).
2. **The signed-in webmaster locking themselves out** — deactivating, deleting, or dropping their own `webmaster` role, and the same against the *last* webmaster. Pinned in Tasks 5 and 6.
3. **A person with no roles and a role with no people** — both are legal states; the list, the matrix and the drawer must render them and the API must accept them. Pinned in Tasks 5, 7 and 12.
4. **An `allowed_roles` value naming a role that no longer exists**, or still carrying the pre-migration leading space — the matrix must render it and a toggle must not silently drop it. Pinned in Task 8.
5. **A person who has never clocked in**, and one whose only scan is open — `lastActive` is `null` for the first and "on shift" for the second; neither may produce "Invalid Date" or an empty cell. Pinned in Tasks 3 and 9.

## File structure

| File | Responsibility |
|---|---|
| `migrations/add_user_phone_and_normalise_permission_roles.php` | `users.phone`; trim `allowed_roles` |
| `migrations/lib/serialized_role_repair.php` + `migrations/repair_serialized_role_rows.php` | expand the 7 serialized role rows, create `terminal`, delete the rows — the logic is a tested function, the script a wrapper |
| `migrations/add_api_permissions_for_staff.php` | grant the three API paths to `/admin/users`' roles |
| `src/Application/Services/PermissionCatalog.php` | path → group, Greek label, description |
| `src/Domain/Repositories/ScansRepository.php` | `activityByUser()` — last check-in and on-shift, one query |
| `src/Application/Actions/Admin/Api/Staff/StaffApiSupport.php` | repositories, `flush()`, activity, role lookups, delete blockers, session user |
| `src/Application/Actions/Admin/Api/Staff/{ListStaff,CreatePerson,UpdatePerson,DeletePerson}.php` | the four staff endpoints |
| `src/Application/Actions/Admin/Api/Staff/Input/PersonInput.php` | body checks for a person |
| `src/Application/Actions/Admin/Api/Staff/StaffGuards.php` | the self-lockout and last-webmaster refusals |
| `src/Application/Actions/Admin/Api/Roles/{CreateRole,UpdateRole,DeleteRole}.php`, `Input/RoleInput.php` | the role endpoints |
| `src/Application/Actions/Admin/Api/Permissions/SetPermissionRoles.php` | one matrix cell |
| `src/Application/Serializers/{PersonSerializer,RoleRefSerializer,PermissionRowSerializer}.php` | JSON shapes |
| `src/Application/Actions/Admin/Staff.php` | the page |
| `frontend/src/admin/lib/errors.js` | `errorMessage(e)`, `quietly(p)` — shared, so this section adds no thirteenth copy |
| `frontend/src/admin/sections/staff/staff.js` | pure helpers: initials, tone, status, filtering, PIN generation |
| `frontend/src/admin/sections/staff/useStaff.js` | state, URL, API calls |
| `frontend/src/admin/sections/staff/{PeopleTable,PersonDrawer,RolesMatrix,RolesPanel,StaffApp}.vue`, `main.js` | the screen |

---

### Task 1: Migrations, `users.phone`, and the shared test fixtures

**Files:**
- Create: the three migration scripts above
- Modify: `src/Domain/Entities/User.php`
- Test: `tests/Functional/StaffEntitiesTest.php`

**Interfaces:**
- Produces: `User::getPhone(): ?string`, `User::setPhone(?string): void`; and the fixture factories every later back-end task uses (pattern: `tests/Functional/SupplyEntitiesTest.php`):
  `StaffEntitiesTest::makeRole(EntityManager $em, string $name, string $label, ?float $minimumManHours = null): Role`,
  `makeUser(EntityManager $em, string $name, string $email, array $roles = [], bool $active = true, string $pin = '1234'): User`,
  `makeScan(EntityManager $em, User $user, string $checkIn, ?string $checkOut): Scan`.

- [ ] **Step 1: Write the failing test** `test_a_user_keeps_its_phone_number` in `StaffEntitiesTest` — `makeUser(...)`, `setPhone('6940000001')`, flush, clear, re-find, `assertSame('6940000001', $user->getPhone())`; and `test_a_phone_number_can_be_cleared` asserting `null` round-trips.
- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit tests/Functional/StaffEntitiesTest.php` → fails on the unknown field.
- [ ] **Step 3: Implement** `phone` on `User` (`#[ORM\Column(type: 'string', name: 'phone', nullable: true)] private ?string $phone = null;` plus getter and setter) and `migrations/add_user_phone_and_normalise_permission_roles.php`: `ALTER TABLE users ADD COLUMN IF NOT EXISTS phone varchar(32) NULL`, then rewrite every `user_permissions.allowed_roles` whose value changes under a trim of each comma-separated part, printing the paths touched. `--dry-run` runs every step and rolls back; exit 1 on failure.
- [ ] **Step 4: Run** the migration `--dry-run`, then for real, then the test → PASS. The dry run must report three paths normalised (`/admin/graph-ql`, `/orders-app/*`, `/reservations-app/*`).
- [ ] **Step 5: Write and run** `migrations/add_api_permissions_for_staff.php` — copy `migrations/add_api_permissions_for_recipes.php`, granting `admin/api/staff`, `admin/api/roles` and `admin/api/permissions` to the roles already allowed on `/admin/users`, idempotent, `--dry-run`. On this install it inserts nothing and exits 0, because the admin section is webmaster-only; say so in its output.
- [ ] **Step 6: Run the whole PHP suite.** `ddev exec vendor/bin/phpunit` → green.
- [ ] **Step 7: Commit** — `git add src/Domain/Entities/User.php tests/Functional/StaffEntitiesTest.php migrations/add_user_phone_and_normalise_permission_roles.php migrations/add_api_permissions_for_staff.php`, message `feat(staff): users.phone, trimmed permission roles and the API permissions`.

---

### Task 2: Repair the serialized role rows

**Files:**
- Create: `migrations/lib/serialized_role_repair.php`, `migrations/repair_serialized_role_rows.php`
- Test: `tests/Functional/SerializedRoleRepairTest.php`

**Interfaces:**
- Consumes: Task 1's fixtures.
- Produces: `repair_serialized_roles(PDO $pdo, bool $apply): array` in `migrations/lib/serialized_role_repair.php` — the whole repair as one function over one connection, returning
  `{rows: [{roleId, tokens, droppedTokens, userIds, pairsCreated}], rolesCreated: string[], blockedBySlots: int[], blockedByRoleLoss: int[]}`
  (**corrected during execution:** `blockedByRoleLoss` was added after the task review — a row whose every token is
  dropped and which has users would otherwise be deleted, cascading away its users' only role attachment silently).
  It writes only when `$apply` is true, and when either blocked list is non-empty it writes nothing at all. The migration script is a thin wrapper: bootstrap, call it, print the report, exit 1 on a block.

Why a library function and a test: this is the one irreversible step of the branch — it deletes role rows and inserts 60 `user_roles` pairs over historical data — and `--dry-run` alone cannot prove the pairs are the right ones.

- [ ] **Step 1: Write the failing test** `SerializedRoleRepairTest` (extends `Tests\Support\DatabaseTestCase`, so every case runs in a rolled-back transaction; get the PDO from `$this->em->getConnection()->getNativeConnection()`):
  `test_a_corrupt_row_is_expanded_into_the_roles_it_names` — fixtures: roles `employee` and `waiter`, plus a role whose name and label are `serialize(['employee', 'waiter', 'boh'])`, with two users attached to it only. After `repair_serialized_roles($pdo, true)`: both users hold exactly `employee` and `waiter`, the corrupt row is gone, no `boh` role exists, and the report says `pairsCreated: 4`, `droppedTokens: ['boh']`.
  `test_a_token_named_by_a_permission_becomes_a_role` — a corrupt row naming `terminal`, no `terminal` role, and a `user_permissions` row whose `allowed_roles` holds `terminal`: the role is created with label `Terminal`, the user holds it, and `rolesCreated === ['terminal']`.
  `test_a_pair_that_already_exists_is_not_duplicated` — a user attached to both the corrupt row and the real `employee` role: `pairsCreated: 0` for that token and one `user_roles` row afterwards.
  `test_nothing_is_written_without_apply` — `repair_serialized_roles($pdo, false)` returns the same report and leaves every row untouched.
  `test_a_daily_slot_blocks_the_whole_repair` — a `daily_role_slots` row pointing at the corrupt role: `blockedBySlots` names it and **no** other corrupt row was touched either.
  `test_a_clean_table_is_a_no_op` — no corrupt rows: empty report, nothing written.
- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit tests/Functional/SerializedRoleRepairTest.php`
- [ ] **Step 3: Implement** `repair_serialized_roles()`. A row is corrupt when its `name` matches `^a:\d+:\{`; tokens come from `unserialize()`; a token with no role of that name is created **only** when `Role::RESERVED_NAMES` or some `allowed_roles` value names it; everything else is dropped. Then the script wrapper on the `migrations/lib/migration_bootstrap.php` pattern, with `--dry-run` calling it with `$apply = false`.
- [ ] **Step 4: Run the tests → PASS.**
- [ ] **Step 5: Run `--dry-run` against the live database and check the numbers** — 7 corrupt rows, 48 users, 60 pairs created, 1 role created (`terminal`), 0 pairs skipped as existing, `foh` and `boh` dropped, nothing blocked. Numbers that differ mean the data moved since the spec was written: stop and report rather than running for real.
- [ ] **Step 6: Run for real**, then verify with `ddev exec psql -tAc`: `roles` holds 13 rows and none matches `a:%`; the Terminal user (`full_name = 'Terminal'`) has the `terminal` role; a user from the old row 15 has exactly `employee` and `waiter`.
- [ ] **Step 7: Commit** — `feat(staff): repair the serialized role rows and the missing terminal role`.

---

### Task 3: The two read services

**Files:**
- Create: `src/Application/Services/PermissionCatalog.php`
- Modify: `src/Domain/Repositories/ScansRepository.php`
- Test: `tests/Unit/PermissionCatalogTest.php`, `tests/Functional/ScansActivityTest.php`

**Interfaces:**
- Produces: `PermissionCatalog::describe(string $path): array{group: string, label: string, description: string}`, `PermissionCatalog::groups(): array<int, string>` returning `['Εφαρμογές', 'Διαχείριση', 'Άλλα']` in that order; `ScansRepository::activityByUser(): array<int, array{at: DateTimeImmutable, onShift: bool}>` keyed by user id, holding only users with at least one scan.

- [ ] **Step 1: Write the failing unit test.** `test_known_paths_are_described` asserts, for the nine rows that exist, the group and label pairs: `/orders-app/*` → `['Εφαρμογές', 'Παραγγελίες']`, `/reservations-app/*` → `['Εφαρμογές', 'Κρατήσεις']`, `/users-app/*` → `['Εφαρμογές', 'Προσωπικό (αυτοεξυπηρέτηση)']`, `/print-jobs/create` → `['Εφαρμογές', 'Εκτυπώσεις']`, `shopping-lists-app/save` → `['Εφαρμογές', 'Ψώνια — αποθήκευση λίστας']`, `shopping-lists-app/update` → `['Εφαρμογές', 'Ψώνια — αλλαγή λίστας']`, `admin/shopping-lists/save` → `['Διαχείριση', 'Λίστες ψωνιών — αποθήκευση']`, `admin/shopping-lists/update` → `['Διαχείριση', 'Λίστες ψωνιών — αλλαγή']`, `/admin/graph-ql` → `['Διαχείριση', 'GraphQL API']`. `test_an_unknown_path_describes_itself` asserts `describe('/admin/api/whatever')` returns group `Άλλα`, label `/admin/api/whatever`, description `''`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** `PermissionCatalog` as a `final class` with a private `const PATHS` map and the two static methods. Descriptions: Παραγγελίες `'Τραπέζια, παραγγελίες, πληρωμές, λογαριασμοί'`, Κρατήσεις `'Κρατήσεις και κατανομή τραπεζιών'`, Προσωπικό `'Ωράριο, κάρτα, αυτοπαραδόσεις'`, Εκτυπώσεις `'Αποστολή εκτύπωσης σε εκτυπωτή'`, GraphQL API `'Η εφαρμογή κινητού διαβάζει από εδώ'`, the four shopping rows `''`.
- [ ] **Step 4: Write the failing functional test** `ScansActivityTest::test_activity_reports_the_latest_scan_and_whether_it_is_open` — three users via the Task 1 fixtures: one with two closed scans (the later one wins), one with a closed scan **and** a later open one (`onShift === true`), one with no scan at all (absent from the array). Assert the returned `at` equals the later `check_in` and that the no-scan user's key is missing.
- [ ] **Step 5: Run to verify failure.** **Step 6: Implement** `activityByUser()` as one DQL or native query — the per-user `MAX(check_in)` row and whether that row's `check_out` is `NULL` — so the list costs one query for 57 people.
- [ ] **Step 7: Run both tests → PASS.** **Step 8: Commit** — `feat(staff): the permission catalog and one-query scan activity`.

---

### Task 4: The support class, the serializers and `GET /admin/api/staff`

**Files:**
- Create: `src/Application/Actions/Admin/Api/Staff/{StaffApiSupport,ListStaff}.php`, `src/Application/Serializers/{PersonSerializer,RoleRefSerializer,PermissionRowSerializer}.php`
- Modify: `src/Domain/Entities/Role.php`, `app/routes.php`
- Test: `tests/Functional/StaffApiTest.php`

**Interfaces:**
- Consumes: Task 1's fixtures; Task 3's `PermissionCatalog` and `ScansRepository::activityByUser()`.
- Produces:
  - `Role::RESERVED_NAMES` (`['webmaster', 'employee', 'terminal', 'waiter']`) and `Role::isReserved(): bool`.
  - `StaffApiSupport`: `users(): UsersRepository`, `roles(): RolesRepository`, `permissions(): UserPermissionsRepository`, `em(): EntityManager`, `flush(): void`, `activity(): array`, `rolesById(int[] $ids): ?array` (null when any id is not a role), `peopleCounts(): array<int, int>` (role id → active-and-inactive people), `blockers(User $user): array{scans: int, shifts: int, orders: int, tokens: int}` (orders counts **both** `Order::$waiter` and `Order::$employee`), `sessionUserId(): ?int` (from the `'SessionUser'` container key), `webmasterIds(): int[]`.
  - `PersonSerializer::toArray(User $user, ?array $activity, array $blockers): array` → `{id, name, email, phone, hourlyRate, notes, isActive, roleIds, lastActive: {at: string|null, onShift: bool}, blockers}`; `at` is ISO-8601 or `null`.
  - `RoleRefSerializer::toArray(Role $role, int $peopleCount): array` → `{id, name, label, minimumManHours, peopleCount, reserved}`.
  - `PermissionRowSerializer::toArray(UserPermission $permission): array` → `{id, path, group, label, description, roleNames}`.
  - `ListStaff::payload(): array` → `{people, roles, permissions, summary: {active, onShift, inactive}}`; `people` sorted active-first then by name, `roles` by label, `permissions` by catalog group order then label.

- [ ] **Step 1: Write the failing tests** in `StaffApiTest` (extends `Tests\Support\ApiTestCase`):
  `test_list_returns_people_roles_permissions_and_summary` — two roles, three people (one inactive, one with no role at all, one on shift via an open scan), asserting the exact key sets of the payload and of one person, that the inactive person's `lastActive.at` is `null` when they have no scan, that the on-shift person's `onShift` is `true`, that `roleIds` holds the ids, and that `summary` counts match.
  `test_no_endpoint_returns_a_pin` — asserts the serialized person has no `pin`/`password`/`passwordHash` key.
  `test_a_reserved_role_is_flagged` — a role named `waiter` comes back `reserved: true`, a role named `prep` `false`.
  `test_permission_rows_carry_their_catalog_label` — a `user_permissions` row for `/orders-app/*` comes back with group `Εφαρμογές` and label `Παραγγελίες`, and an unknown path comes back under `Άλλα`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** `Role::RESERVED_NAMES` + `isReserved()`, the three serializers, `StaffApiSupport` and `ListStaff` (`payload()` plus `__invoke`, the way `ListSupplies` does it), and register `$group->get('/api/staff', ApiListStaff::class);` in `app/routes.php` with the `as Api…` alias convention.
- [ ] **Step 4: Run to verify they pass.** **Step 5: Commit** — `feat(staff): the staff list endpoint, its serializers and support`.

---

### Task 5: `POST` and `PUT /admin/api/staff`

**Files:**
- Create: `src/Application/Actions/Admin/Api/Staff/{CreatePerson,UpdatePerson,StaffGuards}.php`, `src/Application/Actions/Admin/Api/Staff/Input/PersonInput.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/StaffApiTest.php`

**Interfaces:**
- Consumes: Task 4's support and serializers.
- Produces: `PersonInput::parse(array $body, bool $create): array{data: array, errors: array<string,string>}` and `PersonInput::apply(User $user, array $data, array $rolesById): void`; `StaffGuards::refuseOnSave(User $user, array $data, StaffApiSupport $support): ?string` returning the Greek refusal or null. Both actions answer `{person, summary}`.

- [ ] **Step 1: Write the failing tests** in `StaffApiTest`:
  `test_create_requires_name_email_and_pin` — `{}` → 422 with all three field keys.
  `test_create_saves_a_person_and_their_roles` — valid body → **201** (the section convention; corrected during execution), the person comes back with `roleIds`, and `password_verify('4420', hash)` is true on the stored user.
  `test_create_accepts_an_empty_role_list` — `roleIds: []` → 201 with `roleIds: []`.
  `test_pin_must_be_four_to_eight_digits` — `'12a4'`, `'123'`, `'123456789'` each → 422 on `pin`.
  `test_a_duplicate_email_is_a_field_error` — second create with the same address in different case and with surrounding spaces → 422 `fields.email`, and no row is written.
  `test_update_validates_present_keys_and_leaves_the_rest` — `{"hourlyRate": 9.5}` keeps name and email; `{"hourlyRate": 9999}` → 422; `{"name": ""}` → 422; `{"phone": null}` clears it; `{"email": "<the person's own address>"}` → 200 (the uniqueness check only runs on a change).
  `test_update_can_change_the_pin` — `{"pin": "7777"}` → 200 and `password_verify('7777', …)`.
  `test_unknown_or_out_of_range_role_ids_are_rejected` — `roleIds: [999999]` → 422, `roleIds: [3000000000]` → 422 (not a 500 from the `int4` column).
  `test_out_of_range_person_id_is_not_found` — `PUT /admin/api/staff/3000000000` → 404.
  `test_you_cannot_lock_yourself_out` — with the session user set to a webmaster: deactivating themselves → 409, and dropping `webmaster` from their own `roleIds` → 409.
  `test_the_last_webmaster_keeps_the_role` — the only webmaster is someone else: removing their `webmaster` role → 409, deactivating them → 409; with a second webmaster present, both succeed.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** `PersonInput` on the `SupplierInput::parse/apply` pattern with the spec's bounds (`name` 1–160, `email` required on create and must parse — **corrected during execution:** the format check is
  gated on change exactly as uniqueness is, because 13 live rows hold an empty email and 4 more hold a value with
  no `@`, so an ungated check refuses every edit to those 17 people — `pin` `^\d{4,8}$`, `roleIds` through `RouteId::from()` then `StaffApiSupport::rolesById()`, `hourlyRate` 0–200, `phone` ≤32 or null, `notes` ≤2000 or null, `isActive` a real bool), `StaffGuards::refuseOnSave()`, and the two actions.
- [ ] **Step 4: Register** `$group->post('/api/staff', …)` and `$group->put('/api/staff/{id:[0-9]+}', …)`.
- [ ] **Step 5: Run the tests → PASS.** **Step 6: Commit** — `feat(staff): create and update a person, with the lock-out guards`.

---

### Task 6: `DELETE /admin/api/staff/{id}`

**Files:**
- Create: `src/Application/Actions/Admin/Api/Staff/DeletePerson.php`
- Modify: `app/routes.php`, `src/Application/Actions/Admin/Api/Staff/StaffGuards.php`
- Test: `tests/Functional/StaffApiTest.php`

**Interfaces:**
- Consumes: `StaffApiSupport::blockers()`, `sessionUserId()`, `webmasterIds()`.
- Produces: `StaffGuards::refuseOnDelete(User $user, array $blockers, StaffApiSupport $support): ?string`; the action answers `{summary}`.

- [ ] **Step 1: Write the failing tests:** `test_a_person_with_no_history_is_deleted` (200, the row is gone, `summary` updated); `test_a_person_with_scans_cannot_be_deleted` → 409 whose message names the counts and offers deactivation instead, and the row survives; the same for a work shift, for an order through `user_id`, and for an order through `employee_id`; `test_you_cannot_delete_yourself` → 409; `test_the_last_webmaster_cannot_be_deleted` → 409; `test_deleting_an_unknown_person_is_not_found` → 404 for `999999` and for `3000000000`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the action and `refuseOnDelete()`. The 409 message is built from the non-zero counts, e.g. `'Έχει 12 βάρδιες και 3 παραγγελίες — απενεργοποιήστε τον/την αντί να διαγραφεί'`.
- [ ] **Step 4: Run → PASS.** **Step 5: Commit** — `feat(staff): delete a person only when nothing references them`.

---

### Task 7: The roles endpoints

**Files:**
- Create: `src/Application/Actions/Admin/Api/Roles/{CreateRole,UpdateRole,DeleteRole}.php`, `src/Application/Actions/Admin/Api/Roles/Input/RoleInput.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/RolesApiTest.php`

**Interfaces:**
- Consumes: `StaffApiSupport`, `RoleRefSerializer`, `Role::isReserved()`.
- Produces: `RoleInput::parse(array $body, bool $create): array{data: array, errors: array}`; `CreateRole`/`UpdateRole` answer `{role, roles}`, `DeleteRole` answers `{roles, permissions}`.

- [ ] **Step 1: Write the failing tests:** `test_create_requires_a_name_and_a_label` (422 on both); `test_the_name_must_be_a_slug` (`'Bar Manager'`, `'1bar'`, `'bar-manager'` → 422 on `name`; `'bar_manager'` → 200); `test_a_duplicate_name_is_a_field_error` (422 on `name`, nothing written); `test_minimum_man_hours_accepts_null_and_a_number_in_range` (`null` clears, `1001` → 422); `test_a_reserved_role_cannot_be_renamed_or_deleted` (PUT `{"name": "x"}` on `waiter` → 409; DELETE → 409; PUT `{"label": "Σερβιτόρος"}` on the same role → 200, and `minimumManHours` likewise); `test_a_role_with_people_cannot_be_deleted` → 409 naming the count; `test_a_role_with_a_daily_slot_cannot_be_deleted` → 409; `test_a_role_named_in_a_permission_cannot_be_deleted` → 409; `test_an_unused_role_is_deleted_and_the_payload_comes_back` (200, the role gone from `roles`); `test_an_out_of_range_role_id_is_not_found` → 404.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the three actions and `RoleInput` (`name` `^[a-z][a-z0-9_]{1,40}$`, `label` 1–80, `minimumManHours` 0–1000 or null).
- [ ] **Step 4: Register** `/api/roles` POST, and PUT/DELETE on `/api/roles/{id:[0-9]+}`, importing the new classes with `as ApiCreateRole`-style aliases because the legacy `Admin\CreateRole` still exists until Task 14.
- [ ] **Step 5: Run → PASS.** **Step 6: Commit** — `feat(staff): the roles endpoints, with the reserved-name and in-use guards`.

---

### Task 8: `PUT /admin/api/permissions/{id}` — one matrix cell

**Files:**
- Create: `src/Application/Actions/Admin/Api/Permissions/SetPermissionRoles.php`, `migrations/allow_empty_permission_roles.php`
- Modify: `app/routes.php`, `src/Domain/Entities/UserPermission.php`
- Test: `tests/Functional/PermissionsApiTest.php`

**Added during execution (Task 4's implementer found it, controller ruled):** `user_permissions.allowed_roles` is
`text NOT NULL`, and Doctrine's `simple_array` converts an empty array to NULL — so `setAllowedRoles([])` raises
SQLSTATE 23502 and the spec'd "turn every role off" cell is unsavable. The migration drops the NOT NULL constraint
(idempotent, `--dry-run`) and the column attribute gains `nullable: true`; DBAL already converts NULL back to `[]`
on hydration, so `getAllowedRoles()` keeps its `array` return and `Middleware\Authorization` denies everyone but
`webmaster`, which is exactly what an empty row means. Deleting the row instead would be functionally identical —
an unlisted path is denied too — but it would take the row off the page, and the page is the only place these
paths are visible.

**Interfaces:**
- Consumes: `StaffApiSupport`, `PermissionRowSerializer`.
- Produces: the action answers `{permission}`.

- [ ] **Step 1: Write the failing tests:** `test_setting_the_roles_of_a_path_replaces_them` (200, `roleNames` comes back in the body and the stored `allowed_roles` matches, with no leading spaces); `test_an_empty_list_denies_everyone_but_webmaster` (`roleNames: []` → 200, and `Middleware\Authorization` then refuses a user holding the removed role — assert through the middleware, not by reading the row); `test_webmaster_is_refused` (`roleNames: ['webmaster']` → 422 whose message is `'Ο webmaster έχει πρόσβαση πάντα'`); `test_an_unknown_role_name_is_refused` → 422; `test_a_stored_name_that_no_longer_exists_still_renders_and_is_not_silently_dropped` — a row whose `allowed_roles` holds `ghost_role`: `GET /admin/api/staff` lists it in `roleNames`, and a PUT that sends the submitted list without `ghost_role` removes it only because it was submitted that way; `test_the_body_must_carry_roleNames` (missing key → 422, `roleNames: 'employee'` as a string → 422); `test_an_out_of_range_permission_id_is_not_found` → 404.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the action; it writes through `UserPermission::setAllowedRoles()` on trimmed values.
- [ ] **Step 4: Register** `$group->put('/api/permissions/{id:[0-9]+}', …)`. **Step 5: Run → PASS.** **Step 6: Commit** — `feat(staff): set the roles allowed on one permission path`.

---

### Task 9: Shared error helpers, the pure helpers and the Greek copy

**Files:**
- Create: `frontend/src/admin/lib/errors.js`, `frontend/src/admin/sections/staff/staff.js`
- Modify: `frontend/src/admin/messages/el.js`
- Test: `frontend/src/admin/lib/errors.test.js`, `frontend/src/admin/sections/staff/staff.test.js`

**Interfaces:**
- Produces:
  - `errorMessage(e): string` — the first value of `e.fields` when present, else `e.message`, else `t('common.error.generic')`; a thrown network error gives `t('common.error.network')`. (The Recipes copy stays where it is; migrating the other twelve is a follow-up.)
  - `quietly(promise): Promise<void>` — awaits and swallows a rejection.
  - From `staff.js`: `initials(name): string` (up to two uppercase initials, `'?'` when blank), `avatarTone(roleNames): 'owner'|'manager'|'floor'|'kitchen'` (`webmaster` → owner, a name containing `manager` → manager, `waiter` → floor, anything else → kitchen), `statusOf(person): 'onShift'|'active'|'inactive'`, `lastActiveText(at, onShift, now): string`, `filterPeople(people, {status, roleId, q}): array`, `sortPeople(people): array` (active first, then `localeCompare` in `el`), `generatePin(random = Math.random): string`, `summaryText(summary): string`.

- [ ] **Step 1: Write the failing tests for `errors.js`** — a 422 with `fields` returns the first field message; a 409 with only `message` returns it; `{}` returns the generic string; a rejected fetch returns the network string; `quietly` resolves when the promise rejects **and** the rejection is observable through a spy that proves the promise was awaited (not a no-op function).
- [ ] **Step 2: Write the failing tests for `staff.js`** — `initials('Μαρία Κ.')` → `'ΜΚ'`, `initials('  ')` → `'?'`; the four tone branches; `statusOf` over the three states; `lastActiveText(null, false, now)` → `'Ποτέ'`, `lastActiveText(<today 17:25>, false, now)` → `'Σήμερα 17:25'`, `lastActiveText(<28 Sep>, false, now)` → `'28 Σεπ'`, `onShift: true` → `'Στη βάρδια'` whatever the date; `filterPeople` over status, role and a case- and accent-insensitive search on name and email; `sortPeople` putting an inactive person last; `generatePin(() => 0)` → `'1000'` and `generatePin(() => 0.9999)` → `'9999'`; `summaryText` through `plural()`.
- [ ] **Step 3: Run to verify failure.** `cd frontend && npm test`
- [ ] **Step 4: Implement** both files and add the `staff:` block to `messages/el.js`:

```js
staff: {
  title: 'Προσωπικό', summary: '{a} ενεργοί · {s} στη βάρδια · {i} ανενεργοί',
  add: '+ Νέο άτομο',
  tabs: { people: 'Άτομα', roles: 'Ρόλοι & άδειες' },
  filters: { all: 'Όλοι ενεργοί', onShift: 'Στη βάρδια', inactive: 'Ανενεργοί', allRoles: 'Όλοι οι ρόλοι' },
  search: 'Αναζήτηση ονόματος ή email',
  columns: { name: 'Όνομα', roles: 'Ρόλοι', pin: 'PIN', rate: '€/ώρα', last: 'Τελευταία βάρδια', status: 'Κατάσταση' },
  status: { onShift: 'Στη βάρδια', active: 'Ενεργός', inactive: 'Ανενεργός' },
  last: { never: 'Ποτέ', today: 'Σήμερα {time}', onShift: 'Στη βάρδια' },
  empty: 'Κανένας δεν ταιριάζει με αυτό το φίλτρο',
  noRoles: 'Χωρίς ρόλο δεν μπορεί να συνδεθεί πουθενά',
  pinMask: '••••',
  drawer: {
    newTitle: 'Νέο άτομο', neverSignedIn: 'δεν έχει χτυπήσει κάρτα', lastSeen: 'τελευταία βάρδια {when}',
    name: 'Όνομα', namePlaceholder: 'Όνομα και αρχικό επωνύμου',
    roles: 'Ρόλοι', rolesHint: '— ο ρόλος ορίζει τι μπορεί να ανοίξει και σε ποια βάρδια μπαίνει',
    pin: 'PIN', pinHint: '— με αυτό συνδέεται στην εφαρμογή· δεν φαίνεται ξανά',
    newPin: 'Νέο PIN', pinTold: 'Πείτε το στον/στην {name} — δεν εμφανίζεται ξανά',
    email: 'Email', emailHint: 'Αυτό είναι το όνομα χρήστη για τη σύνδεση',
    phone: 'Τηλέφωνο', optional: '(προαιρετικό)', rate: '€ ανά ώρα', notes: 'Σημειώσεις',
    activeOn: 'Ενεργός — μπορεί να συνδεθεί', activeOff: 'Ανενεργός — δεν μπορεί να συνδεθεί',
    activeHint: 'Οι ανενεργοί δεν συνδέονται αλλά κρατούν το ιστορικό τους στις αναφορές',
    deleteAsk: 'Διαγραφή {name}; Οι πωλήσεις του/της μένουν στις αναφορές.',
  },
  roles: {
    matrixTitle: 'Τι μπορούν να κάνουν', always: 'Πάντα', people: { one: '{n} άτομο', other: '{n} άτομα' },
    howTitle: 'Πώς δουλεύουν οι ρόλοι',
    how1: 'Κάθε άτομο μπορεί να έχει πολλούς ρόλους: ο ρόλος ορίζει τι ανοίγει στην εφαρμογή και σε ποια βάρδια μπαίνει στο πρόγραμμα.',
    how2: 'Ο webmaster βλέπει τα πάντα και δεν περιορίζεται.',
    how3: 'Ό,τι δεν εμφανίζεται εδώ είναι κλειστό για όλους εκτός από τον webmaster.',
    how4: 'Η σύνδεση γίνεται με email και PIN. Οι αλλαγές ισχύουν στην επόμενη σύνδεση.',
    listTitle: 'Ρόλοι', addRole: '+ Νέος ρόλος', roleName: 'Κωδικό όνομα', roleLabel: 'Όνομα', minHours: 'Ελάχιστες ώρες',
    reserved: 'Το όνομα χρησιμοποιείται από τον κώδικα και δεν αλλάζει',
    deleteAsk: 'Διαγραφή του ρόλου {name};',
  },
},
```

- [ ] **Step 5: Run `npm test` → PASS.** **Step 6: Commit** — `feat(staff): shared error helpers, the staff helpers and the Greek copy`.

---

### Task 10: `useStaff.js`

**Files:**
- Create: `frontend/src/admin/sections/staff/useStaff.js`
- Test: `frontend/src/admin/sections/staff/useStaff.test.js`

**Interfaces:**
- Consumes: `lib/{api,i18n,toast,urlState}.js`, `lib/errors.js`, `staff.js`, and the endpoints of Tasks 4–8.
- Produces: `useStaff(props)` where `props = {data: {people, roles, permissions, summary}, selected, currentUserId, reservedRoles}`, returning
  `{ tab, personId, roleId, q, status, people, roles, permissions, summary, busy, visiblePeople, currentPerson, openPerson(id), closePerson(), newPerson(), savePerson(form), deletePerson(id), togglePermission(permissionId, roleName, on), saveRole(form), deleteRole(id) }`.
  `savePerson` POSTs when `form.id == null`, otherwise PUTs, and resolves `{ok: true}` or `{ok: false, fields, message}` — it never throws and never toasts a field error. `deletePerson`, `saveRole` and `deleteRole` resolve the same shape. Every answer patches `people`/`roles`/`permissions`/`summary` from the response body; **nothing refetches**, because every write returns what it changed.

- [ ] **Step 1: Write the failing tests** (only `api` mocked): a create POSTs once to `/admin/api/staff` and appends the person in sort order with the new summary; an update PUTs to `/admin/api/staff/{id}` and replaces that row only; a 422 resolves `{ok: false, fields}` with no toast raised; a 409 resolves `{ok: false, message}`; a delete removes the row and closes the drawer; `togglePermission` PUTs the full new `roleNames` list and writes the row from the answer, and on a rejection leaves the row exactly as it was and shows a toast; `deleteRole` replaces both `roles` and `permissions` from the answer; `?person=` from the URL selects that person on load and `closePerson()` clears the parameter; a `?person=` id that matches nobody leaves `currentPerson` null without an error.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** on the `useSupplies` pattern — `useUrlState(['tab', 'person', 'role', 'q'])`, an `inFlight` counter behind `busy`, `useToast()` for successes and unexpected failures only.
- [ ] **Step 4: Run → PASS.** **Step 5: Commit** — `feat(staff): the staff composable`.

---

### Task 11: `PeopleTable.vue` and `PersonDrawer.vue`

**Files:**
- Create: `frontend/src/admin/sections/staff/{PeopleTable,PersonDrawer}.vue`
- Modify: `frontend/src/admin/styles/components.css`
- Test: `frontend/src/admin/sections/staff/{PeopleTable,PersonDrawer}.test.js`

**Interfaces:**
- Consumes: `staff.js`, `components/{BoChip,BoSwitch,BoField,BoDrawer,BoConfirmInline,BoEmpty}`.
- Produces: `PeopleTable` props `{people, roles, status, roleId, q, busy}`, emits `open(id)`, `update:status`, `update:roleId`, `update:q`. `PersonDrawer` props `{person, roles, isSelf, busy, fieldErrors, refusal}` (`person` is `null` for a new one), emits `save(form)`, `delete(id)`, `close`, where `form = {id, name, email, phone, hourlyRate, notes, isActive, roleIds, pin?}` and `pin` is present only when a new one was generated this time.

- [ ] **Step 1: Write the failing `PeopleTable` tests** — the columns render in the spec's order; a row shows the initials, name, email, one chip per role, the masked PIN `••••` (and never any digit of a PIN, since none is in the data), the rate, the last-shift text and the status dot; an inactive row carries the muted class; clicking the row and clicking Επεξεργασία both emit `open` with the id once; the filter chips and the role select emit their updates; an empty result renders `staff.empty` and no rows; a person with no roles renders `staff.noRoles` instead of an empty cell.
- [ ] **Step 2: Write the failing `PersonDrawer` tests** — opening on an existing person fills every field; the role grid is multi-select, with `aria-pressed` tracking and a count per role; "Νέο PIN" fills the PIN box with four digits and shows `staff.drawer.pinTold` with the person's name; Αποθήκευση emits `save` once with exactly the edited fields and with `pin` present only after a generation; a `fields` error passed back renders under the right field with `aria-describedby`; Διαγραφή asks inline with the spec's wording and only then emits `delete`; `isSelf` hides the Διαγραφή button and disables the active switch; for a new person the title is `staff.drawer.newTitle` and Αποθήκευση is disabled until name, email and PIN are all filled.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement** both components and the CSS they need — `bo-people` (the row grid, plus a narrow variant that drops the rate and last-shift columns), `bo-avatar` with the four tone modifiers (`#17191C` owner, `#1F4E8C` manager, `#1E6B4E` floor, `#C2641B` kitchen), `bo-pin` (the `DM Mono` + letterspacing treatment), `bo-role-grid`. No inline `style`.
- [ ] **Step 5: Run `npm test` → PASS.** **Step 6: Commit** — `feat(staff): the people table and the person drawer`.

---

### Task 12: `RolesMatrix.vue` and `RolesPanel.vue`

**Files:**
- Create: `frontend/src/admin/sections/staff/{RolesMatrix,RolesPanel}.vue`
- Modify: `frontend/src/admin/styles/components.css`
- Test: `frontend/src/admin/sections/staff/{RolesMatrix,RolesPanel}.test.js`

**Interfaces:**
- Consumes: `components/{BoSwitch,BoField,BoConfirmInline,BoChip}`.
- Produces: `RolesMatrix` props `{permissions, roles, busy}`, emits `toggle({permissionId, roleName, on})`. `RolesPanel` props `{roles, busy}`, emits `save(form)` with `form = {id, name, label, minimumManHours}` (`id` null for a new role) and `delete(id)`.

- [ ] **Step 1: Write the failing `RolesMatrix` tests** — rows are grouped under their catalog group in `PermissionCatalog::groups()` order; one column per role with `webmaster` first; every cell is a switch whose `aria-label` is `'<label> — <role label>'`; the `webmaster` column is checked and `disabled` in every row and emits nothing when clicked; a normal cell emits `toggle` once with the right payload; a row whose `roleNames` holds a name with no matching role still renders and its other cells still work; an unknown path renders under `Άλλα` with the path as the label.
- [ ] **Step 2: Write the failing `RolesPanel` tests** — each role shows its label, its code name and its person count through `plural()`; a reserved role shows the name as read-only with `staff.roles.reserved` and no delete button; editing a label and saving emits `save` with only that role's form; "+ Νέος ρόλος" reveals the name/label/hours fields and emits `save` with `id: null`; delete asks inline first; a role with people shows its count and still offers delete (the server owns that refusal), and a refusal message passed back renders in the panel.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement** both, plus the aside's static "Πώς δουλεύουν οι ρόλοι" card from `staff.roles.how1`–`how4` (four string keys, because `t()` returns the key and warns for anything that is not a string), and the CSS: `bo-matrix` with `__group`, `__row`, `__cell`, horizontally scrollable inside the card (reuse `bo-table__scroll`), and `bo-role-line`.
- [ ] **Step 5: Run `npm test` → PASS.** **Step 6: Commit** — `feat(staff): the permission matrix and the roles panel`.

---

### Task 13: `StaffApp.vue`, the entry point and the page action

**Files:**
- Create: `frontend/src/admin/sections/staff/{StaffApp.vue,main.js}`, `src/Application/Actions/Admin/Staff.php`
- Modify: `app/routes.php`
- Test: `frontend/src/admin/sections/staff/StaffApp.test.js`, `tests/Functional/StaffPageTest.php`

**Interfaces:**
- Consumes: Tasks 9–12 and `ListStaff::payload()`.
- Produces: the page at `/admin/staff?tab=&person=&role=&q=` rendering `admin/bo_skeleton.twig` with `section: 'staff'`, `pageTitle: 'Προσωπικό'`, `activeNavLink: 'staff'`, `props: {data, selected, currentUserId, reservedRoles}`.

- [ ] **Step 1: Stub and build** — `main.js` mounting `StaffApp`, then `cd frontend && npm run build` so the manifest resolves the entry.
- [ ] **Step 2: Write the failing page test** `StaffPageTest` (pattern: `SuppliesPageTest`): renders `id="bo-app"`, `<title>Προσωπικό | Test Site</title>`, a script matching `assets/sections/staff-[^"]+\.js`, `data-props` keys `['data', 'selected', 'currentUserId', 'reservedRoles']` and `data` keys `['people', 'roles', 'permissions', 'summary']`; `?person=<id>` puts that id in `selected`; `?person=3000000000` and `?person=abc` leave it `null`; `reservedRoles` equals `Role::RESERVED_NAMES`.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement** `Admin\Staff` and register `$group->get('/staff', Staff::class);`.
- [ ] **Step 5: Write the failing mount tests** `StaffApp.test.js` (only `api` mocked): the header renders the summary and "+ Νέο άτομο" from props; switching tabs shows the matrix; clicking a row opens the drawer and saving closes it and updates the row; "+ Νέο άτομο" opens an empty drawer and a successful create selects the new person; a 409 from a delete renders in the drawer footer and the person stays; toggling a matrix cell writes it; `?tab=roles` in the URL starts on the second tab.
- [ ] **Step 6: Run to verify failure.** **Step 7: Implement** `StaffApp.vue` and the real `main.js`.
- [ ] **Step 8: Run** `npm test && npm run build`, then `ddev exec vendor/bin/phpunit tests/Functional/StaffPageTest.php`.
- [ ] **Step 9: Commit** — `feat(staff): StaffApp wired to the API, the page action and the entry point`.

---

### Task 14: Retire the legacy staff screens

**Files:**
- Modify: `app/routes.php`, `src/Application/Actions/Admin/{Users,UpdateUser,Roles,Permissions}.php`, `src/templates/admin/{partials/bo_shell.twig,user_orders.twig}`, `tests/Functional/AdminRoutesTest.php`, `CLAUDE.md`
- Delete: `src/Application/Actions/Admin/{CreateUser,DeleteUser,CreateRole,UpdateRole,DeleteRole,CreatePermission,UpdatePermission,DeletePermission}.php`, `src/templates/admin/{users,create_user,update_user,roles,create_role,update_role,permissions,create_permission,update_permission,user_qr_code}.twig`

- [ ] **Step 1: Extend the failing route test** — add `test_legacy_staff_routes_are_not_registered` to `AdminRoutesTest`: gone are `/admin/users/create`, `/admin/roles/create|update|delete` and `/admin/permissions/create|update|delete` (both methods); kept are `GET /admin/staff`, `GET /admin/users`, `GET /admin/users/update`, `GET /admin/roles`, `GET /admin/permissions`, `GET /admin/users/orders`, `GET /admin/scans/user`, and the seven `/admin/api/{staff,roles,permissions}` routes with their exact verbs. Add `test_the_legacy_staff_urls_redirect` asserting `Admin\Users` → 302 `/admin/staff`, `Admin\UpdateUser` with `?id=7` → 302 `/admin/staff?person=7` (and with a junk id → `/admin/staff`), `Admin\Roles` and `Admin\Permissions` → 302 `/admin/staff?tab=roles`.
- [ ] **Step 2: Run to verify failure.** **Step 3:** rewrite the four kept actions as redirects on the `Admin\Suppliers` pattern (constructor-free, one `__invoke`), `git rm` the eight actions and ten templates, remove their routes and `use` lines, then grep `src app tests frontend/src` for the removed class names and for `users/create`, `roles/create`, `roles/update`, `roles/delete`, `permissions/create`, `permissions/update`, `permissions/delete` — expect only the test's own removal list. **Do not touch `src/templates/admin/user_scans.twig`**: its `/admin/users` and `/admin/users/update?id=` links keep working through the redirects, and the file carries the owner's uncommitted edits.
- [ ] **Step 4: Relink** `src/templates/admin/user_orders.twig` to `/admin/staff?person={{user.getId}}`, and in `partials/bo_shell.twig` replace the `users` entry with `{{ nav.link(activeNavLink, 'staff', '/admin/staff', 'Προσωπικό'|_, false, icons.staff) }}`, dropping the `roles` and `permissions` sub-links.
- [ ] **Step 5: CLAUDE.md** — one bullet after the Recipes line: "Staff page: `/admin/staff?tab=&person=&role=&q=` is the Vue section `frontend/src/admin/sections/staff/`; roles are many per person and double as work-schedule slots, the PIN is the password (`User::setPassword()`), and the permission matrix edits `user_permissions.allowed_roles` (`webmaster` bypasses it entirely). `/admin/users`, `/admin/roles` and `/admin/permissions` redirect here." Add the two migrations under a Staff (2026-10-24) heading. **Stage this file with `git add -p`** — it carries an uncommitted paragraph of the owner's.
- [ ] **Step 6: Run** `cd frontend && npm test && npm run build && cd .. && ddev exec vendor/bin/phpunit`; then `curl -s -o /dev/null -w '%{http_code}\n' https://sop.ddev.site/admin/roles/create` → 404 or 302.
- [ ] **Step 7: Commit** — `chore(staff): retire the legacy staff, role and permission editors`.

---

## Deploy order (after merge)

1. Pull, then `php migrations/add_user_phone_and_normalise_permission_roles.php` — the `User` entity maps `phone`, so every page that loads a user fails until it has run.
2. `php migrations/repair_serialized_role_rows.php --dry-run`, read the counts, then run it for real.
3. `php migrations/add_api_permissions_for_staff.php`.
4. `cd frontend && npm ci && npm run build`; `composer install`.

## Manual checklist (owner, at 1280px and 390px)

- [ ] `/admin/staff` lists the nine active people with their roles, rate and last shift; the filters, the role select and the search work; the inactive filter shows the 48 former staff.
- [ ] Add a person with a generated PIN, then sign in as them in a private window with that PIN — the one check this plan's tests cannot make.
- [ ] Change someone's roles and confirm the work schedule at `/admin/work-schedule` still offers them for the right slots.
- [ ] Try to deactivate yourself and to delete someone who has shifts — both refuse, naming what blocks them.
- [ ] On Ρόλοι & άδειες, turn `/orders-app/*` off for a role, sign in as someone holding only that role, and confirm the app refuses; turn it back on.
- [ ] Confirm the Terminal account can reach `/orders-app/` again (the repair migration created its missing role).
- [ ] Rename a role's label and confirm the work schedule and the staff list both show the new one; try to rename `waiter` and see the refusal.
- [ ] Open `/admin/users/update?id=1` from an old bookmark and land on the drawer for that person.
- [ ] 390px: the table drops to name, role and status; the drawer fills the screen; the matrix scrolls sideways.

## Follow-ups left out of this branch

Recorded here so they outlive the SDD workspace. Nothing below blocks the merge — the fix wave's
re-review returned "Ready to merge" — and the first two are the ones worth doing first.

- **`migrations/repair_serialized_role_rows.php:22-32`** still prints "… N pair(s) created" per role
  *before* the block check, so a blocked run announces per-row writes it then rolls back. The fix wave
  moved only the two summary lines. Collect the loop's lines into an array and echo them after the
  check. This is the one screen an operator reads before the branch's only irreversible step.
- **`frontend/vite.config.js`** pins no timezone for the test run, so the `+03:00` assertion in
  `staff.test.js` only discriminates on a machine that is not at +03:00 — and this machine is
  Europe/Athens. `env: { TZ: 'UTC' }` in the `test` block makes it bite everywhere; the whole suite
  already passes under `TZ=UTC`.
- **`frontend/src/admin/sections/staff/StaffApp.test.js:40`** passes a stale four-name `reservedRoles`
  fixture. Inert, because the prop is declared and never read, but a reader will trust it.
- **`frontend/src/admin/styles/components.css:421`** defines `.bo-drawer__footer .bo-drawer__refusal`
  under the Staff heading rather than with the drawer rules at `:159-170`.
- **`tests/Functional/RolesApiTest.php:244,265`** now loop all five `RESERVED_NAMES` through a helper
  that asserts the live database holds each one, so an install without `shopping_lists_manager` fails
  two tests rather than one.
- **`src/templates/admin/user_scans.twig:26,31`** still link `/admin/users` and
  `/admin/users/update`. They work through the redirects; the file was left untouched throughout
  because it carries uncommitted work. Relink when it is next edited.
- **`StaffEntitiesTest::test_a_permission_row_may_hold_no_roles_at_all`** never creates an all-off
  permission row; its name promises more than its metadata assertions deliver.
- **The guard-bug class elsewhere:** the Tables, Sections, Items, Menus and Supplies API actions still
  hold ~18 `(int) ($args['id'] ?? 0)` casts — main's code, each a 500 on an id past `int4`. One sweep
  against `Application\Http\RouteId`, which this branch and the Recipes branch both tested.
- **`errorMessage`/`quietly`** now live in `frontend/src/admin/lib/errors.js` and are used by the staff
  section only; the twelve copies across tables, supplies, menus and recipes still await the migration
  this was extracted for. Note `quietly`'s semantics differ from the copy it replaces (async, returns a
  promise), which matters for `@click="quietly(...)"` templates.
- **No avatar in the drawer header**, where the design has a 44px tinted circle: `BoDrawer` has no slot
  for one. `avatarTone` and `initials` already exist; a `#avatar` slot is the small version.
- **No focus management on any back-office drawer:** `BoDrawer` sets `role="dialog" aria-modal="true"`
  but never moves focus in, traps it, or returns it on close. Pre-existing and shared by every section;
  it is the largest accessibility gap on the page.
- **Data, not code:** one `users` row has a mixed-case email, 14 share `john@doe.com` and 13 are empty,
  all inactive. Nothing breaks — the email gate exists precisely so those rows stay editable — but the
  owner may want to tidy them.
