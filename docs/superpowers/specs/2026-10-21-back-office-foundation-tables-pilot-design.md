# Back Office Redesign — Foundation & Tables Pilot — Design Spec

**Date:** 2026-10-21

## Context

A new design for the whole platform was delivered as `design_files/order-app-screens.zip`
(design canvas version 82; the folder is gitignored). The back-office part is
`05-back-office/` with eight laptop screens (1280×820): Menus, Recipes, Supplies,
Floor & tables, Staff, Printers, Reports, Languages, plus a `README.md` with the
file format, the design tokens and the role matrix.

The current admin (`/admin/*`) is Bootstrap 5 server-rendered Twig forms (POST and
redirect), with Vue 3 on nine pages, hardcoded Greek strings, and a 2026-06 re-skin
(`public/assets/admin/css/dashboard.css`). Its data model lacks several things the
designs assume (option groups, table areas and floor positions, staff PINs, printer
routing, preferred/back-up suppliers).

## Decisions taken in brainstorming

| Topic | Decision |
|---|---|
| Scope | UI first, driven by the current data model. Design features that need new entities are left out (no disabled placeholders); each becomes a later spec. |
| Front end | Design-system CSS of our own, Bootstrap dropped page by page. Each designed section is a Vue 3 app. |
| Tooling | Vite + single-file components, one bundle per section, built into `public/assets/admin/dist/`. |
| API | Plain JSON endpoints per section under `/admin/api/...`, not GraphQL. |
| Undesigned pages | Move into the new shell, lightly restyled, no feature changes. |
| Language | Greek. New pages use a JS message catalogue; Twig shell strings use the `\|_` filter. |
| Decomposition | 1. Foundation + Tables pilot (this spec). 2–8. One sub-project per designed section: Menus, Supplies & Suppliers, Recipes, Staff, Printers, Reports, Languages. Later: model extensions and designs for the undesigned pages. |

## Goals of this sub-project

1. The shell, tooling, CSS, Vue pattern and API conventions every later section reuses.
2. The Tables section rebuilt on them, end to end, as the reference implementation.
3. Every other admin page keeps working inside the new shell.

Non-goals: any new entity or column; the floor plan; the dashboard (`homepage.twig`)
and orders (`orders.twig`) pages, which are standalone and stay as they are.

---

## 1. Tooling

### Layout

```
frontend/
  package.json
  vite.config.js
  src/
    admin/
      styles/            design system (section 2)
      lib/               api.js, i18n.js, urlState.js, toast.js
      messages/el.js     Greek message catalogue
      components/        shared Bo* components (section 4)
      sections/
        tables/
          main.js        entry: mounts TablesApp
          TablesApp.vue
          ...
      shell.js           entry: sidebar burger toggle; imports styles/index.css
```

### Build

- `vite build` with `build.manifest = true`, `build.outDir = ../public/assets/admin/dist`,
  `build.emptyOutDir = true`, and `rollupOptions.input` listing `src/admin/shell.js` and
  every `src/admin/sections/*/main.js`. Hashed file names.
- `vite` is used as a watch build only (`npm run dev` = `vite build --watch`); there is
  no dev server and PHP never proxies to one.
- Scripts: `dev`, `build`, `test` (Vitest).
- Dependencies: `vue`. Dev: `vite`, `@vitejs/plugin-vue`, `vitest`,
  `@vue/test-utils`, `jsdom`.
- `public/assets/admin/dist/` is gitignored. Deploy step: `cd frontend && npm ci && npm run build`
  (host Node 24 or `ddev exec`). CLAUDE.md gets a "Front-end build" section and its
  "no build step" sentence is corrected.

### Twig integration

- `vite_asset(entry)` Twig function registered in `app/dependencies.php`. It reads
  `public/assets/admin/dist/.vite/manifest.json` once per request, and returns an object
  `{ js: '/assets/admin/dist/<file>.js', css: ['/assets/admin/dist/<file>.css', ...] }`
  for the given source entry key (e.g. `src/admin/sections/tables/main.js`).
- If the manifest is missing, the function throws a `RuntimeException` naming the build
  command. A missing build must be loud, not a blank page.

---

## 2. Design-system CSS

Files under `frontend/src/admin/styles/`, concatenated by `index.css`. All classes are
prefixed `bo-`.

### `tokens.css` — custom properties on `:root`

From the design README:

| Token | Value |
|---|---|
| `--bo-accent` / `--bo-accent-dark` / `--bo-accent-bg` | `#1E6B4E` / `#14503A` / `#E8F0EC` |
| `--bo-bg` / `--bo-surface` | `#F5F4F0` / `#FFFFFF` |
| `--bo-sidebar` / `--bo-sidebar-active` | `#17191C` / `#2C2F33` |
| `--bo-ink` / `--bo-ink-2` / `--bo-ink-3` / `--bo-muted` | `#17191C` / `#3E4146` / `#5B5E63` / `#8A8C8F` |
| `--bo-border` / `--bo-input-border` / `--bo-divider` / `--bo-chip` | `#E3E1DA` / `#D9D7D0` / `#ECEAE4` / `#F0EEE8` |
| `--bo-amber` / `--bo-amber-text` / `--bo-amber-bg` | `#F2C46B` / `#6E4206` / `#FCEFD9` |
| `--bo-red` / `--bo-red-bg` / `--bo-red-text` | `#B4412C` / `#F6E3DF` / `#7E2A1B` |
| `--bo-blue-bg` / `--bo-blue-text` | `#E5ECF6` / `#1F3E66` |
| `--bo-purple-bg` / `--bo-purple-text` | `#F1EDF9` / `#4A3478` |
| `--bo-font-title` / `--bo-font-ui` / `--bo-font-mono` | Bricolage Grotesque / DM Sans / DM Mono |
| `--bo-radius-card` / `--bo-radius-btn` / `--bo-radius-input` | 16px / 12px / 12px |
| `--bo-tap` | 44px |

### `base.css`

Box-sizing reset, `body` background and font, headings in the title font, links in the
accent colour, `button`/`input`/`select`/`textarea` inherit font, focus-visible outline
in the accent colour, thin scrollbars.

### `components.css` — one block per component

| Class | Implements (from the designs) |
|---|---|
| `.bo-shell`, `.bo-sidebar`, `.bo-sidebar__brand`, `.bo-sidebar__nav`, `.bo-sidebar__link`, `.is-active`, `.is-sub`, `.bo-sidebar__group`, `.bo-sidebar__user` | Dark 200px sidebar, flex-wrap shell, main column `flex: 999 1 720px`. |
| `.bo-header`, `.bo-header__title`, `.bo-header__summary`, `.bo-header__actions`, `.bo-header__status` | White page header, 22/28 padding, bottom border, 28px title, grey summary, actions right. |
| `.bo-tabs`, `.bo-tab` | Underline tabs (3px bottom border, accent when selected). |
| `.bo-segmented`, `.bo-segmented__btn` | Grey `#E9E7E0` track, white raised selected button. |
| `.bo-chip`, `.bo-chip--on`, `.bo-chip--amber`, `--red`, `--blue`, `--purple`, `--success`, `--info` | Filter pills (black when on) and status/info chips. |
| `.bo-card`, `.bo-card--dashed` | White 16px-radius card, `#E3E1DA` border; dashed empty-state card. |
| `.bo-table`, `.bo-table__head`, `.bo-table__row`, `.is-selected`, `.is-faded` | Grid-based rows inside a card: 11px uppercase header on `--bo-bg`, rows divided by `--bo-divider`, selected row `#F3F7F5`. |
| `.bo-btn`, `.bo-btn--primary`, `--outline`, `--danger`, `--danger-outline`, `--dashed`, `--ghost`, `--icon`, `.bo-btn--sm` | 40–48px tall, 12px radius, 700 weight; disabled = `#E3E1DA` fill with `--bo-ink-3` text. |
| `.bo-field`, `.bo-field__label`, `.bo-input`, `.bo-select`, `.bo-textarea`, `.bo-field__hint`, `.is-error` | 44px inputs, 12px radius, `#C9C7C0` border, 13px bold labels above. |
| `.bo-switch` | 36×22 on/off switch, accent when on. |
| `.bo-radio-card`, `.is-on` | 18px dot, title + description, accent border and `#F3F8F5` when on. |
| `.bo-toggle-row` | Grey `--bo-bg` row with title, description and a control on the right. |
| `.bo-drawer`, `.bo-drawer__backdrop`, `.bo-drawer__header`, `__body`, `__footer`, `.bo-drawer--400/420/460/520` | Right slide-over with backdrop, sticky header/footer, scrolling body. |
| `.bo-modal`, `.bo-modal__backdrop`, `.bo-modal__dialog` | Centred 20px-radius dialog. |
| `.bo-confirm` | Inline two-step delete box: `--bo-red-bg`, red text, "Keep" outline + "Delete" red. |
| `.bo-bulkbar` | Sticky dark bulk-action toolbar (used by Menus later; defined now). |
| `.bo-toast` | Dark `#17191C` toast bar, bottom centre. |
| `.bo-empty` | Centred grey empty-state text. |
| `.bo-reorder` | ▲▼ 28×20 arrow buttons stacked. |
| `.bo-progress` | Thin progress bar (Languages, Reports later). |

Responsive rule: below 900px the sidebar becomes a top bar with a burger that toggles
the nav (`.bo-sidebar.is-open`), and two-column bodies wrap. No horizontal scroll.

---

## 3. Shell and navigation

### Templates

- `src/templates/admin/partials/bo_shell.twig` renders the sidebar (brand, nav, user
  footer) and the mobile header. Both skeletons include it.
- `src/templates/admin/skeleton.twig` (**legacy**, kept): loads the design-system CSS
  bundle from `vite_asset('src/admin/shell.js')`, then Bootstrap 5 CSS/JS, Bootstrap
  Icons, jQuery, bootbox and `dashboard.css`, exactly as today, so every undesigned page
  keeps working. Its old sidebar markup is replaced by the partial. The bootbox
  `a.confirm` script stays.
- `src/templates/admin/bo_skeleton.twig` (**new**): loads only the Google Fonts link,
  the design-system bundle and the section bundle passed as `{% set section = 'tables' %}`.
  Body:

  ```twig
  <div class="bo-shell">
    {% include 'admin/partials/bo_shell.twig' %}
    <main class="bo-main" id="bo-app" data-props="{{ props|json_encode|e('html_attr') }}"></main>
  </div>
  ```

### `dashboard.css` retarget

Only its token block and fonts change: `--bg #F5F4F0`, `--accent #1E6B4E`,
`--accent-ink #FFFFFF`, `--accent-deep #14503A`, `--ink #17191C`, `--muted #5B5E63`,
`--border #E3E1DA`, `--sans` DM Sans, `--serif` Bricolage Grotesque, `--mono` DM Mono.
Its shell classes (`.admin-shell`, `.admin-sidebar`, …) are deleted because the shell now
comes from the partial. The Bootstrap component overrides stay. This is the "light
restyle" of the undesigned pages.

### Navigation (Greek labels, design order)

| Group | Label | Href | `activeNavLink` |
|---|---|---|---|
| — | Μενού | `/admin/menus` | `menus` |
| | ↳ one sub-link per active menu | `/admin/menu?id=` | menu name |
| — | Συνταγές | `/admin/recipes` | `recipes` |
| — | Προμήθειες | `/admin/supplies` | `supplies` |
| | ↳ Προμηθευτές | `/admin/suppliers` | `suppliers` |
| — | Χώρος & τραπέζια | `/admin/tables` | `tables` |
| — | Προσωπικό | `/admin/users` | `users` |
| | ↳ Ρόλοι | `/admin/roles` | `roles` |
| | ↳ Άδειες | `/admin/permissions` | `permissions` |
| — | Εκτυπωτές | `/admin/printers` | `printers` |
| | ↳ Εκτυπώσεις | `/admin/print-jobs` | `printJobs` |
| — | Αναφορές | `/admin/report` | `report` |
| — | Γλώσσες | `/admin/languages` | `languages` |
| Περισσότερα | Επισκόπηση | `/admin/` | `dashboard` |
| | Παραγγελίες | `/admin/orders` | `orders` |
| | Τιμολόγια | `/admin/invoices` | `invoices` |
| | Ψευδώνυμα προμηθειών | `/admin/supply-aliases` | `supply-aliases` |
| | Ωράρια | `/admin/scans` | `scans` |
| | Πρόγραμμα εργασίας | `/admin/work-schedule` | `work-schedule` |
| | Πρόβλεψη | `/admin/predict` | `predict` |

Sub-links collapse into their parent as sections migrate (Suppliers into Supplies, Roles
and Permissions into Staff). Footer: current user's full name, role label (first role's
`label`, "Διαχειριστής" fallback), logout link. Brand: `siteName` and "Back office".
The sidebar's svg icons are copied from the design files into the partial.

---

## 4. Vue pattern

### Mounting

`sections/<name>/main.js`:

```js
import { createApp } from 'vue'
import App from './TablesApp.vue'
const el = document.getElementById('bo-app')
createApp(App, JSON.parse(el.dataset.props)).mount(el)
```

The action renders `bo_skeleton.twig` with `props` holding everything the first paint
needs (for Tables: the serialized table list). No fetch on load.

### Shared lib (`frontend/src/admin/lib/`)

- `api.js`: `api.get(url)`, `api.post(url, body)`, `api.put`, `api.delete`. Sends
  `Accept: application/json`, `X-Requested-With: XMLHttpRequest`, same-origin
  credentials. Non-2xx → throws `ApiError {status, code, message, fields}` built from
  the error body; a 401 redirects to `/login`.
- `i18n.js`: `t(key, params)` over `messages/el.js` (dotted keys, `{name}` interpolation,
  `plural(key, n)` with `.one`/`.other`). Missing key → returns the key and warns once.
- `urlState.js`: `useUrlState(keys)` composable mirroring named refs to
  `history.replaceState` query params (used for the selected table id).
- `toast.js`: `useToast()` returning `show(message)`; one `BoToast` host per app,
  auto-hide after 4 s, last message wins.

### Shared components (`frontend/src/admin/components/`)

`BoIcon` (name → inline svg from the design set), `BoHeader`, `BoTabs`, `BoSegmented`,
`BoChip`, `BoSwitch`, `BoField` (label + slot + hint/error), `BoRadioCard`,
`BoToggleRow`, `BoDrawer`, `BoModal`, `BoConfirmInline`, `BoToast`, `BoEmpty`,
`BoReorder`. Each is a thin wrapper over the CSS classes in section 2, with no business
logic, so later sections compose them.

Only the components the Tables pilot needs are fully exercised; the others are built
against the CSS and covered by a Vitest render test each.

---

## 5. JSON API conventions

- Routes live inside the `/admin` group under `/api/<section>/...`, so the existing
  `Authentication`, `Authorization` and `Menus` middlewares apply unchanged.
- Actions in `src/Application/Actions/Admin/Api/<Section>/` with the single `__invoke`
  convention. They use `Application\Http\JsonResponse` (new), a small final class with
  `ok(Response, array $data, int $status = 200)` and
  `error(Response, int $status, string $code, string $message, array $fields = [])`.
- Error body: `{ "error": { "code": "validation", "message": "…", "fields": { "name": "…" } } }`.
  Codes and statuses: `validation` 422, `not_found` 404, `conflict` 409 (unique or FK
  violation), `bad_request` 400.
- Request bodies are JSON, read with `$request->getParsedBody()`. Slim's
  `addBodyParsingMiddleware()` is not enabled today; `public/index.php` adds it before
  the routing middleware. Existing form POSTs are unaffected (it parses by content type).
- Route patterns with an id use `{id:[0-9]+}`, and fixed sub-paths such as
  `/api/tables/order` are registered before the id pattern, so the two never collide.
- Serializers in `src/Application/Serializers/`, one static `toArray(Entity): array`
  per entity. Dates ISO-8601, booleans as booleans, ids as integers.
- Every write clears APCu (`apcu_clear_cache()` when available), matching the existing
  actions, because the orders app caches GraphQL results.
- Authorization: a migration `migrations/add_api_permissions_for_tables.php` inserts a
  `user_permissions` row with path `admin/api/tables` whose `allowed_roles` copies the
  roles of the existing `admin/tables` row (or the most specific row matching
  `/admin/tables`). The pattern is reused by each later section.

---

## 6. Middleware fix

`Middleware\Authentication` and `Middleware\Authorization` currently call
`$handler->handle($request)` before responding with the 302 to `/login`, so denied
requests still execute the action. Both change to:

- Never call the handler on the deny path.
- If the request path starts with `/admin/api/`, respond
  `401 {"error":{"code":"unauthenticated"}}` or `403 {"error":{"code":"forbidden"}}`
  instead of redirecting. The path prefix is the only rule; headers are not consulted.

Covered by functional tests (section 8).

---

## 7. Tables pilot

### Routes

| Method | Path | Action | Notes |
|---|---|---|---|
| GET | `/admin/tables` | `Admin\Tables` | Renders `bo_skeleton.twig`, section `tables`, props `{tables: [...]}` |
| GET | `/admin/api/tables` | `Api\Tables\ListTables` | `{tables: [...]}` ordered by position |
| POST | `/admin/api/tables` | `Api\Tables\CreateTable` | body `{name, isActive}` → 201 `{table}` |
| PUT | `/admin/api/tables/{id}` | `Api\Tables\UpdateTable` | body `{name?, isActive?}` → `{table}` |
| DELETE | `/admin/api/tables/{id}` | `Api\Tables\DeleteTable` | 204, or 409 `conflict` with message "Το τραπέζι χρησιμοποιείται σε παραγγελίες" on FK violation |
| PUT | `/admin/api/tables/order` | `Api\Tables\SortTables` | body `{ids: [..]}` → 204; positions rewritten 1..n |

Removed: `GET/POST /admin/tables/create`, `/admin/tables/update`, `GET /admin/tables/delete`,
`POST /admin/tables/sort`, their actions (`CreateTable`, `UpdateTable`, `DeleteTable`,
`SortTables`) and templates (`create_table.twig`, `update_table.twig`, `tables.twig`).
`Admin\Tables` is rewritten. The list order becomes `position asc` only: hidden tables
keep their place and are faded, as in the design.

Serialized table: `{id, name, isActive, position}`.

Validation (server, mirrored client-side): `name` trimmed, 1–64 chars, required;
duplicate → 409 `conflict` with `fields.name` = "Υπάρχει ήδη τραπέζι με αυτό το όνομα".

### Screen (`TablesApp.vue`), mapped from `BOTables.dc.html`

Layout: `BoHeader` → body grid `1fr | 300px` (wraps under 900px).

**Header.** Title "Τραπέζια". Summary "{n} τραπέζια · {m} κρυφά" (hidden = not active).
One primary button "+ Προσθήκη τραπεζιού".

**List card** (left). Columns: reorder (`BoReorder` ▲▼), name, "Ορατό στους σερβιτόρους"
`BoSwitch`, edit icon button. Header row labels: Σειρά · Τραπέζι · Ορατό · (blank).
Rows: click selects (accent left border + `#F3F7F5`); inactive rows faded with a
"κρυφό" caption under the name. ▲ disabled on the first row, ▼ on the last. Moving
swaps with the neighbour, updates the local order at once and calls the order endpoint
with the full id list; on failure the order is restored and a toast shows the error.
The switch calls update at once; toast "Ορατό · {name}" / "Κρυφό · {name}". Empty
state: "Δεν υπάρχουν τραπέζια ακόμη. Προσθέστε το πρώτο."

**Selected-table card** (right, sticky). When nothing is selected: dashed card
"Επιλέξτε ένα τραπέζι για επεξεργασία". When selected:
- Name field (`BoField` + `.bo-input`), with the server's `fields.name` error shown
  under it.
- `BoToggleRow` "Ορατό στους σερβιτόρους" with the switch (live, same call as the list).
- Footer: "Αποθήκευση" primary button, disabled while the name is empty or unchanged;
  "Διαγραφή" danger-outline button.
- Delete opens `BoConfirmInline` in place: "Διαγραφή «{name}»;" + hint "Αφαιρείται και
  από το ιστορικό αναφορών" + buttons "Διατήρηση" / "Διαγραφή". A 409 replaces the
  confirm box with the server message and a "Εντάξει" button.
- Save → toast "Αποθηκεύτηκε · {name}". Delete → toast "Διαγράφηκε · {name}", selection
  cleared.

**Add table.** Name = "Τραπέζι {N}", N = highest trailing integer across existing names
+ 1 (1 if none). Created through the API at once with `isActive: true`, appended,
selected, and the name input focused and fully selected so the user can overtype.

**URL.** `?table=<id>` mirrors the selection; on load a matching id is selected.

**Left out (model does not exist).** Area tabs, "+ Προσθήκη περιοχής", the List/Floor
plan segmented control, the floor plan canvas and toolbar, shape, waiter note, the area
settings card. Nothing disabled is shown for them.

### Messages

All strings above live in `messages/el.js` under `tables.*` and `common.*`
(`common.save`, `common.cancel`, `common.delete`, `common.keep`, `common.ok`,
`common.error.network`, …).

---

## 8. Testing

- **PHPUnit** (`tests/Functional`, using the existing `DatabaseTestCase`):
  - Tables API: list order, create (201 + serialized), create duplicate → 409 with
    `fields.name`, update name/isActive, delete → 204, delete with orders → 409 (uses an
    existing table that has orders, skipped if none), order endpoint rewrites positions.
    Each test creates its own rows and removes them.
  - Middleware: unauthenticated `/admin/api/tables` → 401 JSON and the handler is not
    invoked; unauthorized → 403 JSON; unauthenticated `/admin/tables` → 302 and handler
    not invoked.
  - `vite_asset`: throws when the manifest is missing; resolves js and css for a fixture
    manifest.
- **Vitest** (`frontend/`): `nextTableName()`, `useUrlState`, `t()`/`plural()`, and a
  mount test of `TablesApp` with a mocked `api` covering select → edit → save, switch
  toggle, reorder arrows, add, and delete confirm.
- **Manual**: at the DDEV URL, the Tables screen at 1280 and at 390 wide; three legacy
  pages (menu editor, update supply, work schedule) render correctly under the new shell.

---

## 9. Files touched (summary)

New: `frontend/**`, `src/templates/admin/bo_skeleton.twig`,
`src/templates/admin/partials/bo_shell.twig`, `src/Application/Http/JsonResponse.php`,
`src/Application/Serializers/TableSerializer.php`,
`src/Application/Actions/Admin/Api/Tables/*.php`, `migrations/add_api_permissions_for_tables.php`,
tests listed above.

Changed: `app/routes.php`, `app/dependencies.php` (`vite_asset`), `public/index.php`
(body parsing if absent), `src/Middleware/Authentication.php`,
`src/Middleware/Authorization.php`, `src/templates/admin/skeleton.twig`,
`public/assets/admin/css/dashboard.css`, `src/Application/Actions/Admin/Tables.php`,
`.gitignore`, `CLAUDE.md`.

Removed: `CreateTable.php`, `UpdateTable.php`, `DeleteTable.php`, `SortTables.php`,
`create_table.twig`, `update_table.twig`, `tables.twig`.
