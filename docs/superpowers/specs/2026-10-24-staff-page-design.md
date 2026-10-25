# Staff page (back-office sub-project 5) — design

**Design file:** `design/05-back-office/BOStaff.dc.html` (B5 · Staff — people, PINs, roles & permissions, 1280×820).
**Replaces:** `/admin/users`, `/admin/users/create`, `/admin/users/update`, `/admin/roles*`, `/admin/permissions*`.
**Builds on:** the shell and conventions of sub-projects 1–4 (CLAUDE.md, `frontend/src/admin/`).

## 0. Intent

One page for everything about the people who work here: who they are, how they sign in, what they
are allowed to open. Today that is three legacy screens — a one-column list of names, a role list
with a free-text name field, and a list of raw URL patterns — and nothing on any of them tells the
owner who is at work or what a role actually permits.

Goal: the owner adds a person, gives them a PIN and the roles they work under, and can read off one
grid which role may open which part of the app. Non-goal: changing how anyone signs in, or how the
work schedule and the time clock work.

## 0.1 Where the design assumes something this app does not have

The design describes a product with two secrets, invitation emails, floor areas and a mini-app
permission vocabulary. This app has none of those. Each divergence below is a ruling, not an
oversight, and the reason is the code named with it.

| The design shows | This app | Ruling |
|---|---|---|
| Email + password sign-in, and a separate 4-digit PIN that only unlocks a device | One secret. `Application\Actions\UsersApp\UpdatePin` verifies `oldPin` against `users.password_hash` and calls `setPassword($newPin)` — the PIN **is** the password | One field, labelled PIN. Setting it calls `User::setPassword()`. No second secret is invented |
| The PIN rendered in the list (`••20`) and in full in the drawer | `password_hash` is bcrypt; the stored PIN cannot be read back | The list shows `••••`. The drawer shows `••••` plus "Νέο PIN", which generates a 4-digit code **in the browser**, shows it while the drawer is open, and saves it with the person. The hint says to tell them now, because it is not shown again |
| Invite / resend invite / send password reset | `Application\Services\SendEmailService` is dead code (it reads an undefined `$emailMessage` in its constructor) and no `MailerInterface` is bound in `app/dependencies.php` | No email actions. The sign-in box states the email as the username and offers "Νέο PIN". Invitations are a non-goal |
| One role per person, from Owner / Manager / Waiter / Bar | `user_roles` is many-to-many over 12 roles, and roles double as job functions: `daily_role_slots.role_id` + `work_shifts` drive `/admin/work-schedule`, and `roles.minimum_man_hours` is a staffing target | Roles stay many-per-person over the real role table. The drawer's role radiogroup becomes a multi-select grid |
| "Owner" column locked on in the matrix; the owner account cannot be deactivated or deleted | `webmaster` bypasses `Middleware\Authorization` entirely | The `webmaster` column renders on and disabled. The guards are: nobody may deactivate, delete or un-webmaster **themselves**, and the **last** webmaster cannot lose the role or be deactivated |
| "Areas they usually work" chips | `tables` has `id, is_active, name, position` — there is no area | Non-goal. Areas arrive with Floor & tables (`BOTables`), which defines them. The list column becomes the person's role chips |
| "Signed in · Now · tablet" / "last active 17:25" | No session store and no `last_seen_at`. `scans` is the time clock: `check_in`, `check_out` (NULL while on shift), `hourly_rate` | Status comes from scans: **Στη βάρδια** (an open scan), **Ενεργός**, **Ανενεργός**. "Last active" is the latest `check_in` |
| A permission matrix over mini apps, money and the floor (`app_orders`, `cancel`, `refund`, …) | Permissions are URL patterns: `user_permissions.path` × `allowed_roles`, 10 rows, matched by regex in `Middleware\Authorization`. Nothing in the app asks "may this person refund?" | The matrix keeps its shape — rows grouped, roles as columns, one toggle per cell — over the real rows. A catalog gives each known path a Greek label and a group; an unknown path shows as itself under "Άλλα" |
| "Manager PIN override" switch | Settings come from `app/settings.php` (env), there is no settings store, and no mini app honours such a flag | Left out. A switch that changes nothing is worse than no switch |
| "+ Add person" inserts an empty row, deleted again if left unnamed | `users.email_address` is the login identity and must be unique | The drawer opens empty and nothing is written until "Αποθήκευση" |

Two pieces of real data debt the page would otherwise display, fixed by migration (§1.1):

- `roles` rows 13–19 hold a **serialized PHP array** in both `name` and `label`
  (`a:3:{i:0;s:8:"employee";i:1;s:6:"waiter";i:2;s:3:"boh";}`). 48 users — every one of them
  inactive — are attached only to such a row, so `User::hasRole()` matches nothing for them. No
  `daily_role_slots` row references any of them (verified). One token names a role that does not
  exist at all: there is no `terminal` row in `roles`, although `Login`, `RoleAuthorizer` and three
  permission rows all name it.
- `user_permissions.allowed_roles` is a `simple_array`, and three rows were written with spaces
  (`employee, terminal`), so the value explodes to `' terminal'` and the `terminal` role is silently
  denied `/admin/graph-ql`, `/orders-app/*` and `/reservations-app/*`.

## 1. Backend

### 1.1 Migrations (each idempotent, `--dry-run`, exit 1 on failure, `migrations/lib/migration_bootstrap.php`)

1. `add_user_phone_and_normalise_permission_roles.php`
   - `users.phone varchar(32) NULL` — the design's optional phone field; nothing else reads it yet.
   - trim every value in `user_permissions.allowed_roles` and rewrite rows that change; print the
     paths touched.
2. `repair_serialized_role_rows.php` — for every `roles.name` matching `^a:\d+:\{`: unserialize it,
   attach each user of that role to every role whose `name` equals one of the tokens (skipping pairs
   that already exist), then delete the corrupt role row (`user_roles` cascades). A token with no role of that name is created as a
   role **only if** code or a `user_permissions.allowed_roles` value names it — which is exactly
   `terminal`, named by `Login`, `RoleAuthorizer::ORDERS_ROLES` and the `/orders-app/*`,
   `/reservations-app/*` and `/admin/graph-ql` rows, and missing from `roles` altogether (label
   `Terminal`). `foh` and `boh` are dropped: no permission, slot or line of code refers to them.
   Prints, per corrupt row, the token list, the users moved and the pairs created, and refuses to run
   (exit 1) if any `daily_role_slots` row points at a row it is about to delete. On this install that
   is 7 rows, 48 users, 60 pairs created, one role created, and no pair duplicated — no user on a
   corrupt row holds a clean role (verified).
3. `add_api_permissions_for_staff.php` — the usual: grant `/admin/api/staff`, `/admin/api/roles` and
   `/admin/api/permissions` to the roles already allowed on `/admin/users`.

`User` gains `phone` (`?string`, getter + setter). No other entity changes.

### 1.2 Services

- `Application\Services\PermissionCatalog` — `describe(string $path): array{group: string, label: string, description: string}`
  and `groups(): array<string>` fixing the group order: `Mini apps` (`Εφαρμογές`), `Back office`
  (`Διαχείριση`), `Άλλα`. Known paths and their Greek labels: `/orders-app/*`, `/reservations-app/*`,
  `/users-app/*`, `shopping-lists-app/save`, `shopping-lists-app/update`,
  `admin/shopping-lists/save`, `admin/shopping-lists/update`, `/print-jobs/create`, `/admin/graph-ql`.
  An unrecognised path returns group `Άλλα`, label = the path, description `''`.
- `Domain\Repositories\ScansRepository::activityByUser(): array<int, array{at: DateTimeImmutable, onShift: bool}>`
  — one query (`MAX(check_in)` per user plus whether that scan's `check_out` is NULL), so the list
  costs one query for 57 people, not 57.
- Deletion blockers are counted in the API support class, over the four things that reference a user:
  `scans` (no cascade), `work_shifts`, `api_tokens`, and `orders` through **both** of its references
  (`Order::$waiter` = `user_id` and `Order::$employee` = `employee_id`; neither has a DB constraint,
  so the rows would be orphaned silently).

### 1.3 JSON API (`src/Application/Actions/Admin/Api/{Staff,Roles,Permissions}/`, conventions from CLAUDE.md)

Shapes. `Person`:
`{id, name, email, phone, hourlyRate, notes, isActive, roleIds: int[], lastActive: {at: string|null, onShift: bool}, blockers: {scans, shifts, orders, tokens}}`.
`RoleRef`: `{id, name, label, minimumManHours, peopleCount, reserved: bool}`.
`PermissionRow`: `{id, path, group, label, description, roleNames: string[]}`.
`Summary`: `{active, onShift, inactive}`.

| Method & path | Body | Answer |
|---|---|---|
| `GET /admin/api/staff` | — | `{people, roles, permissions, summary}` — the whole page; there is no per-person detail call |
| `POST /admin/api/staff` | `name, email, pin, roleIds, phone?, hourlyRate?, notes?, isActive?` | `{person, summary}` |
| `PUT /admin/api/staff/{id}` | any of the above, `pin` optional | `{person, summary}` |
| `DELETE /admin/api/staff/{id}` | — | `{summary}` |
| `POST /admin/api/roles` | `name, label, minimumManHours?` | `{role, roles}` |
| `PUT /admin/api/roles/{id}` | `name?, label?, minimumManHours?` | `{role, roles}` |
| `DELETE /admin/api/roles/{id}` | — | `{roles, permissions}` |
| `PUT /admin/api/permissions/{id}` | `roleNames: string[]` | `{permission}` |

Validation (a key that is **present** must validate — never a silent fallback; `null` only where it
clears a value):

- `name` 1–160 characters after trimming; `email` required and must parse as an address — on create always, and on update only when the submitted value differs from the stored one (see the next bullet).
- Email **validity and uniqueness** are both enforced **in the application**, case-insensitively on the
  trimmed value, and **only when the submitted value differs from the person's current one** (13 live rows
  hold an empty email and 4 more hold a value with no `@`; an ungated check would refuse every edit to
  those 17 people, so reactivating a seasonal worker would be impossible). There is no unique index
  on `users.email_address` and the existing data already breaks uniqueness — 14 rows share
  `john@doe.com` and 13 are empty, all of them inactive — so a blanket check would refuse to save any
  edit to those rows. A collision is **422 with `fields.email`**, not 409, because it is a typo in a
  form field, while 409 is reserved for "something else blocks this action". No index is added: that
  would mean deleting or rewriting 27 historical rows, which is the owner's call, not this branch's.
- `pin` `^\d{4,8}$`; required on create, optional on update, never echoed back.
- `roleIds` a list of existing role ids (unknown id → 422). The empty list is accepted: the page warns
  that the person cannot sign in anywhere.
- `hourlyRate` 0–200 (**corrected after the final review:** the spec said "two decimals" and nothing rounds — the
  column is `double precision` and rounding someone's pay rate is the owner's decision, not the API's); `phone` ≤ 32
  characters or `null`; `notes` ≤ 2000 or `null`.
- `roles.name` `^[a-z][a-z0-9_]{1,40}$`, unique (422 on `fields.name`); `label` 1–80;
  `minimumManHours` 0–1000 or `null`.
- `roleNames` must all name existing roles (422), and `webmaster` is refused with
  "Ο webmaster έχει πρόσβαση πάντα" — it bypasses `Authorization`, so storing it would be a lie.

409 `conflict`, each naming what blocks it:

- deleting a person who has scans, shifts, orders or API tokens → the counts, and "απενεργοποιήστε
  τον/την αντί να διαγραφεί";
- deactivating, deleting, or removing `webmaster` from **yourself** (the `'SessionUser'` id);
- taking `webmaster` off the last person who has it, or deactivating that person;
- renaming or deleting a **reserved** role. The reserved names are `webmaster`, `employee`,
  `terminal`, `waiter` and `shopping_lists_manager`: each is compared as a literal somewhere in the
  code — the first four in `Application\Actions\Login`, `Middleware\Authorization`,
  `User::isEmployee()`, `User::isWaiter()` and `Application\Services\RoleAuthorizer::ORDERS_ROLES`,
  and the fifth in `src/templates/users_app/homepage.twig`, which gates the Ψώνια link on
  `hasRole('shopping_lists_manager')`. Their `label` and `minimumManHours` stay editable;
  (**corrected after the final review:** the fifth name was missing. It met this list's own criterion
  all along, and this branch is what made it reachable — before the matrix existed, clearing that role
  out of every permission row took a database edit, and the in-use guard alone protected it. Unlike the
  other four, its reference degrades silently: `hasRole()` simply returns false and the link vanishes
  with no error.)
- deleting any role that still has people, `daily_role_slots`, or a mention in `allowed_roles`.

**Corrected after the final review:** an earlier draft of the table above also said a role delete strips the role
from every `allowed_roles`, which contradicts the 409 directly below it — a role any permission row names cannot be
deleted at all. The 409 is the shipped and safer reading, so the strip never happens and the `permissions` key in
that answer only ever returns the matrix unchanged. The owner's path is: clear the role from the matrix first, then
delete it.

Every write ends with the support class's `flush()`. Fixed sub-paths register before `{id:[0-9]+}`.
Ids come from `Application\Http\RouteId`, and body ids through it too.

### 1.4 Page action and removals

`Application\Actions\Admin\Staff` renders `admin/bo_skeleton.twig` with `section: 'staff'`,
`pageTitle: 'Προσωπικό'`, `activeNavLink: 'staff'`, and
`props: {data: <the GET payload>, selected: <person id|null>, currentUserId: <int>, reservedRoles: string[]}`.
`/admin/staff?tab=people|roles&person=&role=&q=`; a `person` id that resolves to nobody is dropped.

The four legacy actions become redirects, the way `Admin\Suppliers` already does:
`Users` → `/admin/staff`, `UpdateUser` → `/admin/staff?person=<id>` (keeping the query id),
`Roles` → `/admin/staff?tab=roles`, `Permissions` → `/admin/staff?tab=roles`. Their routes stay so
old bookmarks and `src/templates/admin/{orders,user_scans}.twig` keep working — **`user_scans.twig`
carries the owner's uncommitted edits and must not be touched by this branch.**

Deleted: `Admin\{CreateUser,DeleteUser,CreateRole,UpdateRole,DeleteRole,CreatePermission,UpdatePermission,DeletePermission}`
and `src/templates/admin/{users,create_user,update_user,roles,create_role,update_role,permissions,create_permission,update_permission,user_qr_code}.twig`
(`user_qr_code.twig` is already unreachable — nothing routes or links to it). The routes
`/admin/users/create`, `/admin/roles/{create,update,delete}` and
`/admin/permissions/{create,update,delete}` go with them. `/admin/users/orders` (`UserOrders`) and
`/admin/scans/user` (`UserScans`) stay legacy; `user_orders.twig` relinks to `/admin/staff?person=`.

## 2. Front end

### 2.1 Files (`frontend/src/admin/sections/staff/`, one test file each)

`staff.js` (pure helpers), `useStaff.js` (the composable), `PeopleTable.vue`, `PersonDrawer.vue`,
`RolesMatrix.vue`, `RolesPanel.vue`, `StaffApp.vue`, `main.js`.

Shared code: `BoHeader, BoTabs, BoChip, BoSwitch, BoField, BoDrawer, BoConfirmInline, BoToast, BoEmpty, BoRadioCard`
already exist and cover this screen; `lib/{api,i18n,toast,urlState,list,text}.js` as usual.
`errorMessage(e)` and `quietly(p)` move to a new `lib/errors.js` and are imported from there — this
section does not add a thirteenth copy. Migrating the existing twelve stays a follow-up.

### 2.2 State and URL

`?tab` (`people` default), `?person`, `?role`, `?q` through `lib/urlState.js`, as on Supplies. The
composable holds `people`, `roles`, `permissions` and `summary`, and **never refetches**: every write
returns the records it changed, so there is no second GET for a slow answer to land over, and none of
the sequence-token machinery the Recipes composable needs.

### 2.3 The screen (Greek; mapping to the design)

Header: title Προσωπικό, summary `N ενεργοί · N στη βάρδια · N ανενεργοί`, primary button
"+ Νέο άτομο", then the two tabs Άτομα / Ρόλοι & άδειες.

**Άτομα.** Filter chips Όλοι ενεργοί · Στη βάρδια · Ανενεργοί, a role `<select>`, and a search box
(the design has no search; 57 people earn one — my call). The table's columns, at 1280px:
avatar with initials + name + email · role chips · PIN `••••` · €/ώρα · τελευταία βάρδια ·
κατάσταση (dot + label) · Επεξεργασία. The avatar tone comes from the person's first role, from the
design's four avatar colours. A row click and the button both open the drawer. Empty filter →
"Κανένας δεν ταιριάζει με αυτό το φίλτρο". Inactive rows render at 0.6 opacity, as designed.

**Ρόλοι & άδειες.** The matrix card: rows grouped by `PermissionCatalog` group, each row a label and
description; one column per role, ordered `webmaster` first then by label, each cell a `BoSwitch`;
the `webmaster` column is on and disabled with the aria label the design uses ("<άδεια> — <ρόλος>").
The card scrolls horizontally inside itself (`bo-table__scroll`) because twelve roles do not fit.
The aside keeps the design's two cards: "Πώς δουλεύουν οι ρόλοι", rewritten for this app (one PIN,
roles may be many, `webmaster` sees everything, an unlisted path is denied to everyone but
`webmaster`, changes apply on the next sign-in), and in place of the override switch, the roles list:
each role with its person count, inline rename of the label, `minimumManHours`, delete, and
"+ Νέος ρόλος". A reserved role shows its name as read-only with the reason.

**Drawer (400px).** Avatar + name + "<ρόλοι> · τελευταία βάρδια …" / "δεν έχει χτυπήσει κάρτα".
Fields: Όνομα; Ρόλοι (a multi-select grid of `BoRadioCard`-shaped buttons with `aria-pressed`, the
label and the person count as the subline); PIN (the `••••` box, "Νέο PIN", and the hint "Πείτε το
στον/στην <όνομα> — δεν εμφανίζεται ξανά"); Email, with the note that it is the username; Τηλέφωνο
(optional); €/ώρα; Σημειώσεις; and the Ενεργός/Ανενεργός switch with the design's explanation that
inactive people keep their history in reports. Footer: Διαγραφή (inline confirm, the design's wording
about reports) on the left, Αποθήκευση on the right. A guard refusal renders in the footer, next to
the button that caused it.

### 2.4 Editing model

The drawer is a form: edits are local until Αποθήκευση, which POSTs or PUTs once and patches the list
from the answer. Nothing is written on open or on close. Validation errors render under their field
from `fields`; a 409 renders in the footer. This differs from the Recipes editor, which saves per
field, because a person is created from four mandatory values at once.

### 2.5 CSS additions (`components.css`, all `bo-`)

`bo-people` (the row grid and its narrow variant), `bo-avatar` (+ four tone modifiers),
`bo-pin`, `bo-matrix` (+ `__group`, `__row`, `__cell`), `bo-role-line`. Colours and type come from
`tokens.css`; where a rule is missing it is added here, never as an inline `style`.

### 2.6 Messages

All copy in `messages/el.js`; no Greek literal in any `.vue` file. Plural forms through `plural()`
for "N ενεργοί", "N άτομα", "N βάρδιες".

## 3. Testing

- PHPUnit functional: `StaffApiTest`, `RolesApiTest`, `PermissionsApiTest`, `StaffPageTest`, plus the
  route assertions in `AdminRoutesTest` (the legacy routes gone, the redirects kept).
  Each guard above gets a test, including the self-lockout and last-webmaster cases, the
  duplicate-email 422, the reserved-role 409 and the out-of-range id 404.
- Migration tests: the repair migration over a fixture holding one corrupt row, asserting the users
  keep exactly the roles the tokens named and that `foh`/`boh` vanish.
- Vitest: one file per front-end file, `api` mocked only.

## 4. Non-goals

Floor areas; invitation and password-reset email; a second secret; the manager PIN override;
granting non-`webmaster` roles access to back-office pages (which is why
`add_api_permissions_for_*.php` inserts nothing on this install); creating or deleting permission
paths from the UI (they arrive with the feature that needs them, by migration); the work schedule,
the time clock and the staff-orders screens, which stay legacy and link back here.
