# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Development Environment

This project runs via **DDEV** (Docker-based). All PHP/Composer commands must be prefixed with `ddev`.

```bash
ddev start                    # Start the environment
ddev stop                     # Stop the environment
ddev composer install         # Install PHP dependencies
ddev composer require <pkg>   # Add a package
ddev exec php <script>        # Run a PHP script
```

The app is served at the DDEV-assigned URL (e.g., `https://sop.ddev.site`). The document root is `public/`.

## Tests

PHPUnit lives in `tests/` (`unit` and `functional` suites; functional tests use `tests/Support/DatabaseTestCase.php`, which wraps every test in a rolled-back transaction against the DDEV database):

```bash
ddev exec vendor/bin/phpunit                    # all suites
ddev exec vendor/bin/phpunit --testsuite unit   # one suite
```

Front-end tests use Vitest: `cd frontend && npm test`.

## Front-end build (back office)

The new back-office UI (`src/templates/admin/bo_skeleton.twig` and Vue sections) is built with Vite from `frontend/`:

```bash
cd frontend && npm ci && npm run build   # required before phpunit and on every deploy
cd frontend && npm run dev               # watch build while developing
```

Deploy order:

1. `cd frontend && npm ci && npm run build` — the legacy admin skeleton also calls `vite_asset()`, so a missing build breaks every admin page.
2. `ddev composer install` / `composer install`.
3. Run any new migrations, e.g. `ddev exec php migrations/add_api_permissions_for_tables.php` (grants `/admin/api/tables` to the roles allowed on `/admin/tables`; without it non-owner roles get 403 from every action on the page).

Output goes to `public/assets/admin/dist/` (gitignored). Twig reads the manifest through the `vite_asset('src/admin/<entry>.js')` function; a missing build throws a RuntimeException naming the command. One entry per section lives in `frontend/src/admin/sections/<name>/main.js`.

### Back-office JSON API and Vue sections

- Routes live under `/admin/api/<section>` in `app/routes.php`, inside the admin group.
- Actions live in `src/Application/Actions/Admin/Api/<Section>/` and return `Application\Http\JsonResponse::ok/error`. Error body is `{"error":{"code","message","fields"?}}`; codes: `validation` 422, `not_found` 404, `conflict` 409, `bad_request` 400. Write requests must carry `X-Requested-With: XMLHttpRequest` (enforced by the `Authentication` middleware).
- Serializers live in `src/Application/Serializers/`.
- Each section needs a `user_permissions` row for `admin/api/<section>` (copy `migrations/add_api_permissions_for_tables.php`).
- Pages render `admin/bo_skeleton.twig` with `section`, `pageTitle`, `activeNavLink`, `props`.
- The Vue entry is `frontend/src/admin/sections/<name>/main.js`; shared code is in `frontend/src/admin/lib/`, `components/` and `messages/el.js`.
- The sidebar is `src/templates/admin/partials/bo_shell.twig`.
- Menus API: `/admin/api/menus`, `/admin/api/sections`, `/admin/api/items` (see docs/superpowers/specs/2026-10-22-menus-model-and-api-design.md §4). Item/section option groups are stored as OptionGroup rows over extras; "in stock" is menu_items.in_stock; a name in the default language is mandatory, and the default is the `languages` row flagged `is_default`, read through `Domain\Services\DefaultLanguage` (the `settings.defaultLanguage` setting was deleted with the Languages page); `translations` bodies are keyed by language **id**, never by code. **A choice's price may be negative (2026-12-16)** — a choice can take money off the item («μισή μερίδα» −3,50, «Take away» −0,50; 15 live extras on 15 items): `OptionGroupsInput` refuses only `|price| > 100000`, and the form reads choice prices with `parseChoicePrice()` (the item's own price, `parsePrice()`, is still never negative). Before, both refused a negative, and since every save resends the whole list of choices an item carrying one (live item 1195) could not be saved at all until the extra was deleted. **Category→printer routing belongs here**, and nowhere else — it moved off the Printers page on 2026-11-01 (spec `2026-11-01-routing-moves-to-menu-admin-design`), because what prints where belongs to the menu and not to the device. The rule is **empty means inherit**: routing is per **item** (`menu_items_printers`, whose join column is `station_id`), `menu_sections_printers` is the **category's own default** rather than a mirror, and `MenuItem::getEffectivePrinters()` gives an item its own printers if it has any, else its category's. `Domain\Services\SectionRouting` is **read-only** — the one owner of the *read*, with no write half at all since the routing matrix went; its `sectionsForPrinter()` is the inverse and reports a category that serves a printer through either half. The derived `printerIds`/`partialPrinterIds` on a section payload stay the **items'** union, which is why a category whose items disagree still cannot be described by one checkbox; the category's own list is a separate field beside them, **`ownPrinterIds`** — writable on `PUT /admin/api/sections/{id}` and `POST /admin/api/menus/{id}/sections`, replaced wholesale (so `[]` clears it), and validated through `MenuApiSupport::printersFor()`, which accepts **any stored id** — parked or utility included, because those ids are the owner's own rows — with an unknown one answering **422** `Άγνωστος εκτυπωτής`. `printerIds` and `partialPrinterIds` are **output-only**: a client echoing a `GET` payload back is ignored like any unknown key, not refused, and a test pins that it writes nothing. `ownPrinterIds` is published in printer-name order, which the drawer renders chips from. The category drawer shows **both lines** — the editable default (*Προεπιλογή κατηγορίας*) and, read-only with no control, the printers its items name **themselves** (inheriting items print on the default above and are deliberately not listed there) — and warns inline, naming the count, before a save that empties a default some live items inherit (the warning is live and withdraws itself; it does not block the save). The **item drawer** shows an inheriting item its category's default as *Κληρονομεί από την κατηγορία «…»*, follows the **draft** section rather than the saved one, says that clearing the item's own list opts back into the default, and warns when a category change would re-route an inheriting item — naming the **new** default, and staying quiet when the move changes nothing. The item list's "Εκτυπώνει:" line is inheritance-aware through `ctx.sections`; `menus.js`'s `sectionDefaultIds()` is how the item side resolves a category's default (`sectionDraft()` and the category drawer read `ownPrinterIds` directly for editing), and it never falls back to the derived union — on day one the union is full while every default is empty, so the wrong source would display "inherited" names nothing would print. Printer **names** everywhere come from the page's active-printer list, so a default id pointing at a *parked* printer is not named and an all-parked default displays as printing nowhere — which matches the floor, whose composer drops parked printers (the recorded Task 5 gap), not a display bug; the same applies in the category drawer's own default line, not only the item drawer's. **Inheritance reaches the floor through the alias `printers: effectivePrinters`** in the nine per-item queries (the waiter/take-out/users templates plus `admin/view_order.twig`, three of them dead reads aliased so their presence stops lying) **and through `TakeOutApp\AcceptRequest`, the one PHP consumer**, which builds its `printers` key from `getEffectivePrinters()` — an alias, never a rename, because `receipt-canvas.js` and two hand-written filter copies read `menuItem.printers` by name. `tests/Support/FloorQueries.php` reads those nine documents out of the templates for validation and cost tests, and a sweep in `GraphQlQueryValidationTest` pins exactly 9 aliased reads plus the named top-level `printers {` device lists — a tenth per-item query must be aliased and added to `FloorQueries::LIVE` or the suite says so. The floor's `menuSections` query loads through `MenuSectionsRepository::findActiveWithPrinters()` and `order(id:)` primes section lists in `OrderType::resolveType`, so the alias costs no extra queries; the GraphQL cache keys on the sha1 of the request body, so the new query text bypasses stale cached results at deploy with no flush. `/orders-app/catch-of-the-day` is **dead** — its action 500s on `findBy(['isPricePerKg' => true])`, a field `MenuItem` does not have, since before this work; `GraphQlQueryValidationTest` pins its three defects for whoever revives it.
- Menus page: `/admin/menus?menu=&cat=&item=` is the Vue section `frontend/src/admin/sections/menus/` (action `Application\Actions\Admin\Menus`). The legacy menu/section/item editors were removed in sub-project 2b; statistics and print pages remain on the legacy skeleton and link back with `?menu=…&item=…` / `&cat=…`. The menu-item **"archived" state was deprecated 2026-12-05** (spec `2026-12-04-deprecate-menu-item-archived-design`): a menu item now has one hidden axis, `is_active` (inactive is the single hidden state; `in_stock` — the 86'ing flag — is unchanged). `menu_items.is_archived`, the `BulkArchive` action + its `PUT /admin/api/items/archive` route, the item drawer's Archive/Restore button, and the `?archived=1` view are **gone**; the item list instead **hides inactive items by default** and reveals them with a *Εμφάνιση ανενεργών* toggle (`ItemsTable.vue`, a port of Staff's `PeopleTable` — `showInactive`/`visibleRows`; inactive items also sink below active ones via `sortItems`). The collapse rule is **"non-archived" → `is_active`** everywhere: the floor query (`MenuItemsRepository`, now `isActive = true` alone), `SectionRouting::liveItems()` (so a section's derived `printerIds`/`partialPrinterIds` now reflect its **active** items — a category of only inactive items derives empty), `RecipesRepository`/`RecipeSerializer` item counts, `CopyItems`/`MenuCopyService`/`CloneMenuSection` (copy **active** items, skip inactive), `DeletePrinter`'s orphan guard, and `LanguageApiSupport`'s translation-progress "in-use" count all key on `is_active`. `MenuSerializer` dropped `archivedCount` and `MenusRepository::countsByMenu()` returns `{sections, items}` with items = **all** items. **Migrations** (one-way, bracketed): `migrations/deactivate_archived_menu_items.php` sets `is_active=false` on archived items — run **before** the code (idempotent, `--dry-run`); `migrations/drop_menu_item_is_archived.php` drops the column (`IF EXISTS`, and refuses while any archived item is still active) — run **after** the code, like `drop_printer_role`. On this install all **170** archived items were already inactive, so the first migration flips 0 rows.
- Supplies page: `/admin/supplies?tab=&cat=&supply=&supplier=` is the Vue section `frontend/src/admin/sections/supplies/` (action `Application\Actions\Admin\Supplies`); `/admin/suppliers` redirects to its suppliers tab; invoices and supply-aliases pages stay legacy and link to `?supply=`. **The category (supply group) pane is the Menus page's pane (2026-12-15)**: `supplies/CategoryPane.vue` mirrors `menus/CategoryPane.vue` — heading with the count, the selected row carries its own tools (move up / down and a pencil), and the pencil (also beside the chip row on narrow screens) opens `GroupDrawer.vue`, where the category is **renamed** (a 409 duplicate shows under the name) and **deleted** (only when empty, behind an inline confirmation). The old strip under the list (Rename / Delete buttons, inline rename form) is gone; the API and `useSupplies` are unchanged. Choosing **another** category from the pane scrolls the page back to the top (`SuppliesApp.pickCat`, 2026-12-16); re-choosing the same one, moving it or opening its pencil does not. **The back office's one edit icon is the pencil (2026-12-16)**: the cog that opened a menu's settings (`MenuTabs`), a menu category's drawer and a supply category's drawer was replaced by `BoIcon name="pencil"`; the `gear` glyph stays in `BoIcon` but no screen uses it — do not reach for it for an edit button. A supplier has an **`is_active`** flag (added 2026-12-05, spec `2026-12-05-supplier-is-active-design`): `migrations/add_supplier_is_active.php` adds `suppliers.is_active` (`DEFAULT true`, run **before** the code), `Supplier` maps it, and it round-trips through `SupplierInput`/`SupplierSerializer`. **Only active suppliers are offered as choices** — the supply form's preferred/backup picker (`SupplierPicker` via `supplies.js` `offeredSuppliers()` = active ∪ the supply's current selections, so an existing inactive assignment stays shown and removable, tagged *(ανενεργός)*) and the legacy invoice dropdown (`ReviewInvoice` → `SuppliersRepository::findActive()`). The **Suppliers tab hides inactive** suppliers behind a *Εμφάνιση ανενεργών* toggle at the bottom of the table (the Staff `PeopleTable` pattern); the supplier drawer has an active toggle (new suppliers default active); `ListSupplies` still returns **all** suppliers, each carrying `isActive`, so the tab and picker filter per use. The Shopping Lists app's grouping by a supply's stored preferred supplier and GraphQL `SupplierType` are unchanged (display of existing references, not pickers).
- Shopping Lists (back office) page: `/admin/shopping-lists?date=YYYY-MM-DD` is the Vue section `frontend/src/admin/sections/shopping-lists/` (action `Admin\ShoppingLists`, props = `Api\ShoppingLists\ListData::payloadFromQuery()`), added 2026-12-07 (spec `2026-12-07-back-office-shopping-lists-design`) and **turned into a one-day page on 2026-12-15** (owner: "the same as orders or reservations — by default you get today's list, and the header has the controls") — a **read-only** view of the buying app's lists over the existing `ShoppingList`/`ShoppingListEntry` (buying still happens in `/shopping-lists-app`; **no create/update/delete/print**). **One day's list, today by default**: `GET /admin/api/shopping-lists?date=` → `ListData::payload(?date, ?now)` = `{serverNow, date, dateLabel, today, minDate, maxDate, list}` — `list` is the day's list (`ShoppingListAdminSerializer::detail()`) or **null** when none was made; a list belongs to its `date` (a calendar day, the buying app's "active day", which after 12:00 is already tomorrow), so the days that can be opened run from the **earliest list's day** to **today or the latest list's day, whichever is later** (`ShoppingListsRepository::dateBounds()`), the asked day is clamped into them, and a garbled date opens today (never 422). The list is drawn **on the page itself** — its entries grouped by **preferred supplier** (a null-preferred supply → a "Χωρίς προμηθευτή" group **last**), priced at each entry's **recorded `unit_cost` snapshot — NOT the supply's current price** (the serializer reuses the app `ShoppingListSerializer`'s pure `money`/`dateLabel`/`NO_SUPPLIER_NAME` only, never its current-price estimate; the app serializer is unchanged). A null `unit_cost` renders **"—"**, is excluded from the group subtotal / list total, and sets `hasUnknown` (the header total then reads "≥"). The header's `DayBar.vue` is the Orders/Reservations day bar (previous / next arrows, the day's name opens the native picker, no today button) stopped at `minDate`/`maxDate`; arrows step **one calendar day**, so a day with no list shows an empty state; `?date=` is `useUrlState` with today as the empty key (asked with no `date`), day arithmetic is on the day key. **Gone**: the newest-first index (`?offset=`, `summaryPage`, `indexRow`), the detail endpoint `GET /admin/api/shopping-lists/{id}` (`ShowList`, now 404), `findWithEntriesById`, `ListDrawer.vue` and `?list=`. The front end is entirely GETs. `migrations/add_api_permissions_for_shopping_lists_admin.php` inserts **roleless** `/admin/shopping-lists` + `admin/api/shopping-lists` (owner/manager-only until the Staff matrix grants both); sidebar link «Λίστες αγορών» under "Περισσότερα".
- Forecast page: `/admin/predict?date=` is the Vue section `frontend/src/admin/sections/predict/` (action `Admin\Predict`, props = `Api\Predict\ListData::payload(?date)`), **rebuilt 2026-12-07** (spec `2026-12-07-forecast-page-design`) over the legacy `predict.twig` page (deleted, with `OrdersRepository::findByDate`). It forecasts a trading day's covers, sales and per-item counts from **raw SQL aggregates** (`Application\Services\Forecast\ForecastReads` — 05:00 trading day, `cancelled_at IS NULL`, `ReportSql` money; never hydrated orders). **The model** is the pure `Forecast\ForecastModel` (no DB/clock): a **usable day** has `orders ≥ MIN_ORDERS (10)` and is not excluded; `asOf = min(target, today)` and only usable days **strictly before asOf** are history (no peeking — pinned by a test); **Base** = linear-weighted last 8 same-weekday usable days (≤104 weeks back); **Trend** = Σ actual ÷ Σ own-Base over the 7 days before asOf, clamped `[0.7, 1.3]` (this is the part that learns from recent forecast-vs-actual); **Reservations** = `+0.5 × (booked − usual)` for today/tomorrow/past targets only, compared **like for like by lead time** (`booked(day, cutoff)` on `reservations.created_at`: `serverNow` shifted onto each day's own clock for live targets, a fixed **12:00** for past replays — 74% of bookings are same-day, so a morning count against a full-day usual would push the forecast down). Sales, take-away and every item = their own Base × the covers **factor**; the **range** is the p80 relative miss of the model's own replays over 56 days (fallback 0.35; items `± max(e·count, √count)`). **Self-tuning exists but is OFF** (`selfTuning = false`, `DEFAULT_SETTINGS` 8/7/0.5): measured with noon bookings it scored 16.1% vs the fixed settings' 15.1% on 2025 (12.9–13.6% vs 13.8% on 2024; the legacy model: 24.1% / 21.1%) — re-test with more seasons before enabling. Median/trimmed means were measured **worse** than recency weighting and rejected. **Payload** (`GET /admin/api/predict?date=`, a garbled date opens today, future dates honoured): the Mon–Sun `week` strip, the selected `day` (forecast/actual/reservations/`basedOn`/trend/settings/sections — active items only, rounds-to-zero hidden), `accuracy` (28 days, `missPct` = Σ|miss| ÷ Σ actual, vs `baselineMissPct` = the legacy model), `excluded`, `staleDays` (the page warns above 14 — the winter closure). **Exclude a day**: `PUT`/`DELETE /admin/api/predict/excluded/{day}` over `forecast_excluded_days` (`ForecastExcludedDay`; past days only — today/future → 422); an excluded day keeps showing its actuals but stops being history. **Print** = the shared `components/PrinterPicker.vue` (moved from Reports) over **active utility printers**, ticket `forecastTicket.js` → `/admin/print-jobs/create`, reports queued. No client clock (structural test). **Dropped from the legacy page**: total weight, food cost, plates, drinks. **Parked**: ingredient needs (forecast × recipes — no menu item is linked to a recipe yet), a stored forecast log, a seasonal-shape candidate. Migrations: `add_forecast_excluded_days.php` (before the code), `add_api_permissions_for_predict.php` (roleless `/admin/predict` + `admin/api/predict` → owner-only until granted).
- Settings page: `/admin/settings` is the Vue section `frontend/src/admin/sections/settings/` (action `Admin\Settings`, props = `Api\Settings\ListSettings::payload()`), design `design/settings-screen-design/`. **Only the Reservations tab and the VAT rates card save** (2026-12-13 / 2026-12-16); everything else is still **layout only** — sample values held in the browser, marked with a preview chip — because the owner has not decided which settings are needed. **The store is generic**: one row per section in the `settings` table (`Setting`: `section` PK, `data` JSON, `updated_at`), with the rules in code, not the database — `Application\Services\Settings\SettingsSchema::SECTIONS` lists each section's fields with type (`int` min/max, `choice`, `time` HH:MM, `bool`, `string`) and default, and `SettingsStore` is the one door (`get(section)` always answers a complete valid section — a missing or no-longer-valid stored value falls back to its default; `save()` validates every field, replaces the whole section or writes nothing, and returns the refusals by field: `required|invalid|too_small|too_large|too_long`; unknown keys are ignored). API: `GET /admin/api/settings` → `{sections:{<name>:{…}}}`; `PUT /admin/api/settings/{section}` (404 unknown section, 400 non-object body, 422 `fields`, answers the list payload). **To store another section**: add it to `SettingsSchema::SECTIONS`, name its cards' group after it in `settings.js` `CARDS`, delete it from `sample()` and add `settings.f.<section>.*` copy — no migration, route or store change (list-shaped groups such as hours/VAT/zones/own fields need a new field type first). The page PUTs each changed stored section, shows 422 refusals under the field, and keeps unsaved preview edits in the browser. **VAT rates (2026-12-16)** are the one **list-shaped** section, `sections.vat = [{id, name, rate}]`, and — unlike every other section — rows of their own (`vat_rates`: `VatRate` entity, `name` ≤ 64, `rate` NUMERIC(5,2) percent 0–100, `position`), because a menu item points at one by id. `Application\Services\Settings\VatRates` is the one door: `all()` (what `ListSettings` and the Menus page publish) and `replace(list)` — `PUT /admin/api/settings/vat` with the **whole list** as the body (`SaveSection` branches on the name before the schema check): rows with an `id` are updated, rows without are added, stored rows left out are removed, the order is the list's; **422** `fields` keyed `"<row>.<field>"` (`required | invalid | too_long | too_small | too_large | duplicate` — names are unique ignoring case — and `list` = `invalid | too_many`, max 30), **409** `conflict` naming the rate when a removed one is still used by menu items (the FK has no ON DELETE action as the backstop); nothing is written unless everything passes. Renaming or re-pricing a used rate is allowed — items follow it. On the page the VAT card (Money tab) is saved through the same save bar; the tab's other cards are still previews, so the header keeps its preview chip and a stored card on a mixed tab carries an «Αποθηκεύεται» tag (`cardStored()` in `settings.js`). **A menu item names a rate**: `menu_items.vat_rate_id` (nullable — every item starts with none), `vatRateId` on the item payload and on `POST`/`PUT` items (`null`/`''` clears; an unknown or garbled id is **422** `Άγνωστος συντελεστής ΦΠΑ`; a body without the key leaves it alone), a «ΦΠΑ» select in the item drawer fed by `list.vatRates` (the Menus page props and `GET /admin/api/menus`), and item copies (`CloneMenuItem`, `MenuCopyService::overwrite`) carry it. **The Reports page reads the rate** (its VAT section, below); no bill, receipt or GraphQL type does yet, and there is no category default and no bulk set. `migrations/add_vat_rates.php` (before the code). `reservations` holds `length` (90/120/150/180), `first`/`last` (earliest/latest bookable time), `slot` (15/30/60), `ahead` (1–365 days), `hold` (0–240 min) — **nothing reads them yet**: the Reservations app still uses its own constants. Migrations: `add_settings.php` and `add_vat_rates.php` (both before the code), `add_api_permissions_for_settings.php` (roleless `/admin/settings` + `admin/api/settings` → owner-only until granted).
- Reservations page (back office): `/admin/reservations?date=YYYY-MM-DD` is the Vue section `frontend/src/admin/sections/reservations/` (action `Admin\Reservations`, props = `Api\Reservations\ListData::payload()`), added 2026-12-13 — **one day's reservations as a plain list (today by default); a booking can be edited or deleted** (the owner first asked for delete only, then on 2026-12-14 for editing too — so "read-only" / "its only control" further down this bullet describe the drawer's VIEW mode; creating a booking still happens only in `/reservations-app/`). **Edit**: the drawer's «Επεξεργασία» swaps the details for `EditForm.vue` (name, phone, date + time, duration, adults, children, status, table chips over the payload's new `tables` list of active names, requests, comments — **not** the email, which the app's writer has never edited) and `PUT /admin/api/reservations/{id}?date=` (`EditReservation`) carries **only the changed keys**, the date-time as typed Athens wall time; it goes through the Reservations app's own door, the new `ReservationWriter::editAll()` — one write, everything validated first, the duration snapped/capped by `clampDuration`, tables must be active names, and a `cancelled`/`no_show` status frees the tables — so the two screens cannot write a booking differently. 422 `fields` show under the field, 404 re-reads, the answer is the day on screen (a booking moved to another day leaves the list and the drawer closes; a search is re-run). Not audited. A day is the Reservations app's own trading day (`[05:00, next 05:00)` Athens): the builder reads `ReservationsApp\Api\ListData::payload($date)` and reshapes its rows (`{date, today, serverNow, reservations[{id,time,nextDay,name,telephone,adults,minors,tables,status,notes}]}`, earliest first, **every status listed**, `notes` = customer requests + comments; each row also carries the details-only fields `day,endTime,durationMinutes,customerRequests,comments,email,createdAt`), so the two screens cannot disagree on the day. **Day navigation** (previous / next arrows, and the day's name between them is a button that opens the native date picker via `showPicker()`; there is deliberately no back-to-today button — owner, 2026-12-13) is unbounded, past and future; `?date=` is `useUrlState` with today as the empty key, a garbled date opens today (never 422), day arithmetic is on the day key (no client clock), and the delete carries `?date=` so its answer is the day on screen. **Clicking a row (or its name) opens a read-only details drawer** drawn from the row already in the list — no detail endpoint, no request — which closes by itself when its booking leaves the list; its only control is the same confirmed delete. **Search over the whole history** (2026-12-14): a box above the list asks `GET /admin/api/reservations/search?q=` (`SearchReservations`, `ReservationsRepository::search()`) — every booking of **any day and status** whose **name** contains the query (case and Greek accents folded in SQL with `translate(lower(…))`, since the database has no `unaccent`; LIKE wildcards escaped) or, when the query is only digits and number punctuation with ≥3 digits, whose **telephone number** contains those digits (compared digits to digits); under 2 characters answers nothing, latest booking first, 50 rows with `total` for the rest. Results are `ListData::row()` — the day list's own row, now built from the entity for both — and **replace the day list** (date + time in the first column) until the box is cleared or a day is navigated to; they open the same drawer and delete the same way (the search is re-run after a delete). `?q=` is `useUrlState`; typing is debounced 250 ms, Enter asks at once. No poll. `DELETE /admin/api/reservations/{id}` (`DeleteReservation`) is a **hard delete of any booking by id** — unlike the app, which only cancels — behind a confirmation dialog; it first NULLs `orders.reservation_id` for an order opened from the booking (the column has no foreign key), answers the list payload, and is 404 when the row is already gone (the page then re-reads). Not audited. Copy lives under `bookings` in `el.js`. `migrations/add_api_permissions_for_reservations_admin.php` inserts roleless `/admin/reservations` + `admin/api/reservations` (owner-only until granted); sidebar link «Κρατήσεις» after Orders (needs `sync_po_strings`).
- Recipes page: `/admin/recipes?recipe=&item=` is the Vue section `frontend/src/admin/sections/recipes/`; costs come from `Domain\Services\RecipeCostService` (quantities are base units — g/ml/pc — converted through `supplies.base_quantity`); the print view stays legacy.
- Staff page: `/admin/staff?tab=&person=` is the Vue section `frontend/src/admin/sections/staff/` (the people-table filters — status / role / search — and the masked **PIN column** were **removed 2026-11-12**, so `?role=`/`?q=` are gone; inactive people are **hidden by default** behind a *Εμφάνιση ανενεργών* button under the table — a local `PeopleTable` toggle, not deep-linked — and the pure `filterPeople` helper is kept unused for an easy re-add; the page now has **three tabs — Άτομα / Ρόλοι / Άδειες** (people / role editing / the permissions matrix), `?tab=roles|permissions`, split from the old two tabs on 2026-11-12 so role editing is a full-width tab (`RolesPanel`) instead of a side panel beside the matrix (`RolesMatrix`)); roles are many per person, **the PIN and the password are separate secrets since 2026-11-04** (`users.pin_hash`, added by `migrations/add_user_pin_hash.php` run BEFORE the code and seeded by copying `password_hash` — hashes cannot be un-hashed, so on day one the old shared secret works as both until either changes): `/login` verifies the password only (`setPassword()`, min 8 chars in `PersonInput`), the users-app PIN paths verify `pin_hash` only (`setPin()`), the drawer edits both with empty-means-unchanged, and a person created PIN-only gets the PIN as their password too (the copy-to-both rule at creation), and the permission matrix edits `user_permissions.allowed_roles` (`owner` bypasses it entirely). **The owner is not staff (2026-12-15)**: the `owner` role is hard-wired — held by the account the install was set up with, never granted or taken away from a screen — so the Staff API does not know the role or anyone holding it. `StaffApiSupport::people()` / `findPerson()` / `findRole()` / `rolesById()` are the four places that say so: owner accounts are absent from `people` and from the header counts, the owner role is absent from `roles` (so it has no row on the Roles tab, no column in the permissions matrix and no chip in the person drawer), `PUT`/`DELETE /admin/api/staff/{id}` on an owner account and `PUT`/`DELETE /admin/api/roles/{id}` on the owner role are **404**, and a person's `roleIds` naming the role is **422** `Κάποιος από τους ρόλους δεν υπάρχει`. The old "last active owner" / "cannot take owner off yourself" guards and `ownerIds()` are **gone** (nothing can reach them); `StaffGuards` keeps only "nobody deactivates or deletes themselves" and the history rule. Consequences to know: **no screen edits the owner's own name, email, password or PIN any more**, and there is **no installer** — the role is granted in the database (`user_roles`) when an install is set up. Other pages are unchanged: the owner still appears wherever active users are listed (Rota's people, Timesheets' roster). **The `manager` role (2026-12-15)** is what `webmaster` used to be for everybody else: an ordinary, grantable, reserved role that **no permission row limits** — `Role::ALL_ACCESS = [owner, manager]` is the one list `PermissionRule` (the bypass), `User::hasRole()`, the `/login` redirect (→ `/admin/`), `RoleAuthorizer::ORDERS_ROLES` and `SetPermissionRoles` read (the matrix refuses to store either name: 422 `Ο διαχειριστής έχει πρόσβαση πάντα`). Unlike the owner it is **staff** — listed on the Staff page, not schedulable on the Rota — but **managers are the owner's to appoint (2026-12-15)**: only the owner creates, changes or deletes a person holding `manager`, and only the owner gives the role or takes it away. `StaffGuards::refuseManagerWrite()` (create + update) and `refuseOnDelete()` answer **409** to anybody else (`StaffApiSupport::sessionIsOwner()`, read from the database) — «Μόνο ο ιδιοκτήτης μπορεί να αλλάξει ή να διαγράψει έναν διαχειριστή» for a write on another manager, «…να δώσει ή να αφαιρέσει τον ρόλο του διαχειριστή» for any change of the role's membership; a manager may still edit their **own** account as long as the role stays. The page gets `canManageManagers` in its props and `PersonDrawer` mirrors the rule (another manager is read-only with a notice, the manager chip is disabled for non-owners). So a manager does everything the owner does **except** touch the owner (404, hidden) or the managers (409). In the permissions matrix its column is shown first, locked on («Πάντα»); `useStaff` never sends either name. No guard protects the last manager — the owner always exists. The rule covers people only: the `manager` **role row** is reserved (no rename/delete by anyone) but its label is editable by whoever can open the Roles tab. `migrations/add_manager_role.php` inserts the `roles` row («Διαχειριστής»; an existing `manager` role is left as is and its holders listed, since they now open everything). `/admin/users`, `/admin/roles` and `/admin/permissions` redirect here. The deprecated **work-schedule / shift-planner was dropped 2026-11-04** (`/admin/work-schedule`, its four write routes, the `Πρόγραμμα εργασίας` sidebar link, the `WorkShift`/`DailyRoleSlot` entities + repositories, and the tables via `migrations/drop_work_schedule.php` — **irreversible**, run after the code deploy); as a result the **role-delete** guard (`RoleGuards::refuseOnDelete` over `StaffApiSupport::roleBlockers`) is now `{people, permissions}` and the **person-delete** guard is `{scans, orders, tokens}` — neither counts work-schedule slots/shifts any more, and `repair_serialized_role_rows` no longer reports `blockedBySlots`.
- Timesheets page: `/admin/timesheets?person=&month=` is the Vue section `frontend/src/admin/sections/timesheets/`
  (action `Admin\Timesheets`, props = the read payload, so first paint and first fetch cannot disagree) — the
  back-office per-employee monthly timesheet that reads and **corrects** `scans`: add, edit, delete a recorded
  shift. **Read** `GET /admin/api/timesheets?person=&month=` is built by
  `Api\Timesheets\ListTimesheet::payload(?person, ?month, ?now)` — the one builder the page **and every write**
  answer; pay is Σ snapshotted `Scan::getSalary($now)`, `rateNow` is context only. `TimesheetSerializer` is the
  single owner of the flag rules — `flagOf()` decision order open → `wrong` (unaccountable) → `no_rate` (closed,
  minutes>0, rate 0/null) → `over12`/`under1`, **null when clean or on-shift now**; the five flag strings are
  exactly `no_checkout | over12 | under1 | wrong | no_rate` and every one has `el.js` copy (a chip switching on a
  sixth, or a flag with no copy, renders blank). **`kpis.needsLook === count(issues) === ` roster flagCount**
  (every non-null, non-on-shift flag). Roster = whoever has a scan in the month, active or not (leavers keep a
  payslip), plus active people for the current month; the month range runs from the earliest scan; a garbled
  `person`/`month` opens the defaults, never 422. Three read queries live on `ScansRepository`
  (`scansForUserInMonth`, `rosterForMonth`, `earliestScanMonth`); its tests read the live DB, so exact-roster
  assertions use empty-2019 months and seeded ids.

  **Write**: `POST /admin/api/timesheets/{personId}/entries` (add), `PUT` and `DELETE
  /admin/api/timesheets/entries/{scanId}` (edit/delete), bodies `{checkIn, checkOut|null}` as full datetimes. All
  three go through `Api\Timesheets\TimesheetEntryAction` → **`HoursSupport::write`**, taking the **same**
  `pg_advisory_xact_lock(HoursSupport::LOCK_NAMESPACE /*20261103*/, personId)` the employee clock-toggle takes —
  keyed on the **edited** person (edit/delete resolve the owner from `scans.user_id` as a bare column **before**
  any hydration), so a manager edit and the employee's live clock-out serialise rather than corrupt each other.
  `TimesheetWriter` is **validation only**: a check-out `≤` check-in rolls to the next day (once); a resulting
  span **> 16 h** is a hard **422**; 12 h / 1 h stay soft flags (not rejected). Overlap is the subject's `[in,out)`
  against the person's **other CLOSED** shifts as instants — open rows never participate, and **only the subject
  is checked**, so a pre-existing overlap between two *other* rows never blocks a save → **409** `conflict` with
  `fields.overlap`. An already out-of-bounds row (the live 26,312 h typo, inverted, future) is editable toward a
  valid value and deletable; the 16 h stop applies to the **new** value only. **Delete is a hard delete**
  (`ScansRepository::delete` — the row is gone, not hidden); add snapshots the person's **current** rate + roles;
  edit **never** rewrites the rate. Editing is **not** audited — so there is no scans migration, only the
  `admin/api/timesheets` permission row. The legacy `CreateScan/UpdateScan/DeleteScan` (`/admin/scans` CRUD) are
  the one scan-writer pair that still bypasses the lock; pre-existing and left untouched.

  **The page** renders `bo_skeleton.twig`; `main.js` mounts `TimesheetsApp.vue` (roster, KPI tiles, day table,
  presentational `DayBar`, needs-a-look banner). `useTimesheets` holds the 7-key payload (it strips the writes'
  `result`/`entryId`), `?person=&month=` via `useUrlState` (**current month = the empty key**, read back from each
  answer), and the writes — which **re-apply the whole refreshed month** on success and return `{ok:false,
  status, fields, message}` on refusal; **409/422 are shown inline, not toasted**, so `EditDialog.vue` places them
  under the field; a 404 closes the dialog and re-reads; `refusalMessage` prefers the server sentence over
  `fields` (else a 409 would show the bare clashing id). **`EditDialog.vue`** composes the posted datetime as the
  typed **Athens wall time** — `YYYY-MM-DDTHH:MM:SS` with **no offset**, never a `Date`/`toISOString` — so the
  manager's browser timezone cannot leak into a payroll timestamp; "today" / "on shift" / running-hours all derive
  from the payload's `serverNow`, with formatting pinned to `el-GR` / `Europe/Athens` (the jsdom `en-GB` default is
  the test trap). A > 16 h preview **disables Save** (client mirror of the server's 422); the preview prices an
  **add at `rateNow`**, an **edit at the entry's own rate** (`pay`/`minutes`, else `rateNow`). `/admin/scans/user?id=&date=`
  now **302s** to the page via `Admin\TimesheetsRedirect` (`?id=7&date=2026-10-01` → `?person=7&month=2026-10`,
  only vouched-for digits carried); `Admin\UserScans` is deleted but its template `admin/user_scans.twig` is left
  **orphaned on disk** (the owner had uncommitted WIP in it). The raw `/admin/scans` list and its create/update/
  delete were **dropped 2026-11-04** (editing scans is on Timesheets now) — routes, the `Scans`/`CreateScan`/
  `UpdateScan`/`DeleteScan` actions, the three templates and the sidebar link are gone; the `/admin/scans/user`
  redirect, `ScanInvoice`/`ScanInvoiceQr` and `ScansRepository` stay (no `user_permissions` rows existed for the
  dropped paths, and `report.twig` keeps a now-dead "Scans" link, in the owner's WIP). Sidebar link is «Ώρες
  εργασίας» under Staff. **Permissions**:
  `migrations/add_api_permissions_for_timesheets.php` inserts `/admin/timesheets` and `admin/api/timesheets`,
  roleless on this install, so the page is **owner-only until the Staff matrix grants both**.
- Who's working (Attendance) page: `/admin/attendance?day=YYYY-MM-DD` is the Vue section
  `frontend/src/admin/sections/attendance/` (action `Admin\Attendance`, props = the read payload) — the
  inverse of Timesheets: **one day × everyone** over `scans`. It is mostly read, but a shift can be **edited or
  deleted inline** (2026-12-05, spec `2026-12-05-attendance-edit-delete-design`): `PUT`/`DELETE
  /admin/api/attendance/entries/{scanId}` (`Api\Attendance\EditEntry`/`DeleteEntry`) reuse the Timesheets write
  core — the same `HoursSupport::write` advisory lock (keyed on the shift's **person**, so a manager's edit and
  the employee's live clock serialise) and `TimesheetWriter` rules (>16h → 422, overlap → 409, roll-forward),
  **hard delete, not audited** — but answer `ListAttendance::payload($viewedDay)` for the day on screen; the
  generic lock/plumbing is the shared `Api\Shared\EntryWriteHelpers` trait (Timesheets behaviour unchanged).
  There is **no add** here (adding stays on Timesheets, which it still links to) and **no migration / permission
  row** (the unanchored `admin/api/attendance` grant covers `/entries/{id}`; a write now needs
  `X-Requested-With`, which the admin `api` lib sends — so the old "read only, no X-Requested-With" no longer
  holds). The front end gains row-level edit/delete (`DayTable` emits to `AttendanceApp`), an `EditDialog.vue`
  modelled on the Timesheets one (Athens wall time, **no client clock**, >16h disables Save, 409/422 inline; rows
  carry `checkInAt`/`checkOutAt` for prefill), and `useAttendance` writes that carry the viewed day, apply the
  refreshed payload, bump the poll `seq`, and re-read on a 404. **Read** `GET /admin/api/attendance?day=` is built by
  `Api\Attendance\ListAttendance::payload(?day, ?now)` — the one builder the page props and every poll answer; a
  bad/future/pre-history `day` opens **today**, never 422. `AttendanceSerializer` owns the row/status/running math
  and reuses the `Scan` **snapshot** pay (`HoursSerializer`), so a shift prices **identically to Timesheets** (a
  test cross-checks the same scan). Each row also carries **unusual-shift `flags`** (2026-12-06, spec
  `2026-12-06-attendance-unusual-flags-design`): `AttendanceSerializer::flagsOf()` reuses
  `TimesheetSerializer::flagOf` for the per-shift cases (`over12`/`under1`/`wrong`/`no_rate`; `no_checkout`/null
  dropped — `no_checkout` is the status/banner) and adds **`multiple`** for every row of a person with ≥2 shifts
  that day (a row can carry both, e.g. `['over12','multiple']`); the payload's top-level `flaggedCount` counts the
  non-empty-`flags` rows, and `DayTable` shows an amber chip per flag (reusing the `timesheets.flag.*` copy +
  `attendance.flag.multiple`) with a "needs a look" note when `>0`. Three statuses (reusing
  `TimesheetSerializer::isOnShift`): closed → `finished`;
  open & today → `on_shift` (minutes accrue to `serverNow`); open & a **past** day → `no_checkout` (€0, excluded
  from the totals and `dayPay`, named in the banner). A shift's **day is its check-in** Athens day
  (`ScansRepository::scansCheckedInOnDay`, `[midnight,+1d)` `DATETIMETZ` binds; a past-midnight checkout shows "+1"
  and stays on its check-in day); `ScansRepository::earliestScanDay` bounds navigation. **The page**
  (`AttendanceApp.vue`): `useAttendance` polls **every 15 s only while `day.today`** — it asks with **no `?day=`**
  (today as the server sees it, so a page left open rolls past midnight and corrects the URL), a `seq` token drops
  a slow poll's answer after a navigation, and a failed poll shows a quiet stale notice (no toast); `?day=` is
  `useUrlState` (today = the empty key, read back from the answer). **No client clock** — every figure comes from
  the payload's `serverNow`/`minutes`, enforced by `clock.test.js`, which greps the section's sources for
  `Date.now(`/`new Date()`/`performance.now(`. `DayBar` is **the Orders/Reservations day bar since 2026-12-15** — it sits in the header beside the title
  (`BoHeader`'s `actions` slot, no row under the title), previous / next arrows with the day's name between them as a
  button that opens the native date picker; the back-to-today button, the visible date field and the «Κλειστή ημέρα»
  note are gone, and the live "Τώρα 21:40…" note moved to a line above the table, today only. Prev/next clamp to
  `[day.min, today]` with the picker clamped the same; `DayTable` reflows to one card per shift under 599.98px. **Sidebar** link «Ποιος δουλεύει»
  (between Staff and Timesheets) carries a badge of people on shift now: `Globals` sets `attendanceBadge` via
  `ScansRepository::countOnShiftNow()` under the **same** sidebar-page guard as the print-queue badge (never on
  `/admin/api/*`, `/admin/graph-ql` or the device paths). **Permissions**:
  `migrations/add_api_permissions_for_attendance.php` inserts `/admin/attendance` and `admin/api/attendance`,
  roleless → **owner-only until the Staff matrix grants both**. The banner's Timesheets link carries
  `?month=YYYY-MM` only — the payload has no user id, so a `?person=` deep-link is a possible follow-up.
- Rota page: `/admin/rota?date=YYYY-MM-DD` is the Vue section `frontend/src/admin/sections/rota/` (action `Admin\Rota`, props = the read payload) — the back-office **daily shift planner**: assign employees (or leave **open/«Προς συμπλήρωση»**) to roles on a role×hour grid, drag-resize, and see the wage it implies. A **fresh** `rota_shifts` table + `RotaShift` entity (migration `add_rota_shifts.php` BEFORE the code); it is **plan-only** — it never reads, writes or reconciles against `scans` (the "Hours actually worked →" link to Timesheets is the only tie), replacing nothing (the old work-schedule/`DailyRoleSlot` tables were dropped 2026-11-04). **Read** `GET /admin/api/rota?date=` → `Api\Rota\ListData::payload(?date, ?now)` is the one builder the props **and** every write answer use: `{date, serverNow, window{startMinute,endMinute}, roles[{id,label}], people[{id,name,initials,roleIds,rate,isActive}], shifts[{id,userId|null,roleId,startAt,endAt}], totals{scheduledMinutes,wage,openCount,doubledMinutes}}` (timestamps ISO-8601 **with offset**, Athens). Unlike the Attendance page it is a **planning** tool, so a well-formed **future** date is honoured and **navigation is unbounded** (`date.hasPrev`/`hasNext` always true); only a garbled date opens today, never 422. `RotaSerializer` owns the figures: **grid rows = schedulable roles only** (`RolesRepository::schedulable()` excludes the auth names `owner`/`employee`/`terminal`/`shopping_lists_manager` — keeps `waiter` and every job role, id ASC), `people` = active users **∪ every user a shift references** (so an inactive/role-changed assignee still renders and prices, `isActive:false`), `wage` is **paid once** (Σ per-person **union** minutes ÷ 60 × `rate ?? 0`, so a null rate adds 0 and overlapping shifts aren't double-paid), `doubledMinutes` = Σ(shift minutes − union), and `window` clamps the 12:00–01:00 day (minutes 720–1500) out to the day's earliest start / latest end. **Writes** (`POST /api/rota/shifts`, `PUT`/`DELETE /api/rota/shifts/{id}`, `POST /api/rota/copy-week`) go through one door `Api\Rota\RotaWriter` (validate → persist → return `payload(date)`): instants are composed as Athens wall time `YYYY-MM-DDTHH:MM` **snapped to whole minutes, no offset** (a browser zone can't leak into a stored shift); `endAt ≤ startAt` **rolls +1 day once** (cross-midnight), then a hard **60 ≤ minutes ≤ 840** (1–14 h) bound — so no inverted/zero shift can ever reach the serializer's sums; `startAt` must fall within `[date 00:00, date+2 days)` (a 00:30 post-midnight start stays valid; a far-off start can't blow up `window`); an unknown role/user → **422** (`Άγνωστος ρόλος`/`Άγνωστος χρήστης`) and a non-schedulable role is refused; **create** validates a user's existence only (inactive users aren't offered by the drawer picker) while **update** keeps an inactive assignee editable but **refuses a cross-day move** (422 `fields.date` — moving days is a drag, not an edit). **copy-week** copies the same-weekday-last-week shifts **preserving each shift's exact duration + wall-clock time-of-day** (DST-safe, cross-midnight kept, new ids), advisory-locked on the target `Ymd`, **409** on a non-empty target, a no-op on an empty source. **Delete is a hard delete; nothing is audited** (no scans touched → no scans migration). **The front end**: pure `rota.js` holds the grid geometry, lane-stacking, 15-min snap-resize (min 1 h), `seedShift`, and `unionMinutes`/`shiftCost`/`warningsFor` that **mirror the serializer's paid-once math** so the editor's cost preview can't contradict the day-totals bar; `useRota` holds the payload, `?date=` via `useUrlState`, and the four writes (each applies the refreshed answer) — **no poll, no client clock** (a structural `noClientClock.test.js` bans `new Date(`/`Date.now(`/`performance.now(` across the section; day/label math derives from `serverNow`). The editor drawer warns (unusual-role = assigned role ∉ the person's roles **and** they have ≥1 role; under-1h; over-14h; double-booked) but **warnings never block a save** — only the two hard server bounds (<1 h / >14 h) disable Save, mirroring the 422. The design's per-hour **"gaps in cover" bars were deliberately not built** (spec non-goal: with `minimumManHours` dropped there is no expected-hours field, so "uncovered" has nothing to measure against) — only «Κανείς» for a zero-shift role stays; an empty day offers «Αντιγραφή προηγούμενης <ημέρας>». **The day controls are the Orders/Reservations ones since 2026-12-15**: in the header beside the title (`BoHeader`'s `actions` slot; «Προσθήκη βάρδιας» sits at the right of the row above the grid, with the range tabs and the legend), previous / next arrows with the day's name between them as a button that opens the native date picker; the «Σήμερα» button and the visible date field are gone (`useRota.goToday` is left unused). **Permissions**: `migrations/add_api_permissions_for_rota.php` inserts roleless `/admin/rota` + `admin/api/rota` (owner-only until the Staff matrix grants both; the unanchored `admin/api/rota` row covers `/shifts` and `/copy-week`). Sidebar link «Πρόγραμμα» (needs `sync_po_strings`), under Staff.
- Languages page: `/admin/languages?tab=&q=&only=&page=` is the Vue section `frontend/src/admin/sections/languages/`; a language's identity is its row, not its two-letter code, so variants like `pt_PT`/`pt_BR` are separate languages; interface strings live in `po_strings` and resolve through `Application\Services\Translator`, falling back to the label, which is the Greek source text; `|_` takes a literal only.
- Dashboard page: `/admin/` is the Vue section `frontend/src/admin/sections/dashboard/` (action `Admin\Homepage`, **repurposed from the old Reports redirect on 2026-11-07** to render `bo_skeleton.twig` with props = the read payload) — the **owner**’s home that **took over `/admin/`**; owner-only because no `user_permissions` row matches the bare `/admin/` path. **Read** `GET /admin/api/dashboard` → `Application\Actions\Admin\Api\Dashboard\ListData::payload(?now)` is the one builder for the props **and** the ~15–30 s poll: `{serverNow, dateLine, kpis{sales,guests,perGuest,orders(+atTable,takeAway)}, chart{bars,total}, topItems, rightNow{openTables,reservations,takeAway,printersOffline}, staff{onNow,names,hoursToday,wageToday,wageShareOfSales}}`. **Every figure is an existing service over the current trading day** (`ReportPeriod::for('today')`, 05:00→02:00 Athens — build `$now` in that zone) and **cannot disagree with Reports**: KPIs/chart from `ReportService::overview()`; top sellers from the new **additive** `ReportService::topItems()` — a per-menu-item ranking that reuses `categories()`'s exact population/pricing and is **test-reconciled** (Σ topItems money == Σ categories sales); the Orders count/split from the new `ReportService::orderCounts()` (`orders == atTable + takeAway`, `atTable == kpis.tables`); **`perGuest` is derived** sales÷guests (its delta from those two comparisons), never a new figure; open tables from `openTables()`. A KPI's delta is **absent when the comparison has nothing to compare with** — the tile shows no chip, never a wrong one. **Right now**: reservations still to come (`ReservationsRepository::reservationsForTradingDay`, `occupies()` + start after now, earliest named), take-away owed (`OrdersRepository::findActiveTakeOutOrders`), printers `neverSeen`/`notSeen` (`PrinterHealth` over all printers — all four live printers read offline, which is the truth). **Staff today shares the trading-day window** so `wageShareOfSales = wage ÷ sales` is like-for-like: hours/wage via the new `ScansRepository::scansForTradingDay()` + `ScansReportService`; `onNow === count(names)` from **one** population (`scansCheckedInOnDay` + `TimesheetSerializer::isOnShift`, the Attendance/badge calendar-day rule — a shift opened before the day's 05:00 start that is still open shows on neither, matching the sidebar badge; this is the only divergence from the trading-day hours figure). **No "Needs attention" section** (deferred) and **no delivery row** (no delivery system). **No client clock** (structural test globs the section; the poll re-reads with no client date, so a dashboard left open past 02:00/05:00 rolls the trading day server-side); the poll mirrors the attendance section (seq-token stale drop, quiet stale notice). Responsive to ≤820px (single column + 2-up KPI grid). `migrations/add_api_permissions_for_dashboard.php` adds the **roleless** `admin/api/dashboard` row (owner-only until the Staff matrix grants it); the sidebar `'Dashboard'` literal needs `sync_po_strings` to translate.
- Reports page: `/admin/reports?view=&period=&from=&to=&menu=&waiter=` is the Vue section `frontend/src/admin/sections/reports/` (action `Application\Actions\Admin\Reports`, props `{data, menus}`; `data` is the `GET /admin/api/reports` payload, built by `Api\Reports\ListReport::payload()`, and a query the endpoint would 422 opens on today instead); figures come from `Application\Services\ReportService` over `ReportPeriod`, whose trading day runs 05:00 to 02:00 in `Europe/Athens` (build every "now" with that zone, since nothing sets PHP's default) (there is **no reporting cut-off** since 2026-12-09: any period is computed, and one with no orders says so). **VAT section (2026-12-16)**: the overview payload carries `overview.vat = {rows[{id,name,rate,gross,net,vat}], totals{gross,net,vat}, unrated{gross,items}}` from the public `ReportService::vat()` — the same population and pricing as `categories()` (in-window lines through `ReportSql::lineTotal()`, the menu chip honoured), regrouped by the rate each **line was sold at**, so `totals.gross + unrated.gross` reconciles with the categories' total (test-pinned). **An order line keeps its VAT (2026-12-16)**, the way it keeps its price: `order_entries.vat_percent` (the record — it does not move when the rate is re-priced, renamed or deleted, or the item is given another rate) and `order_entries.vat_rate_id` (which rate, for the name; ON DELETE SET NULL), both copied inside `OrderEntry::setMenuItem()` so no creation path (waiter app `RoundBuilder`, `TakeOutOrderFactory`, staff meals, the two GraphQL mutations) can forget it; a line split off another (`MoveLine`) takes that line's copy via `copyVatFrom()`. The report reads **only the line's copy** (owner, 2026-12-16: older sales are "no rate", not the current rate — a first version fell back to the item's rate of today and was withdrawn): a line with **none** — every line before 2026-12-16, and any sold while its item named no rate — is `unrated`, whatever rate its item is given later, so nothing in the section ever restates. A row is a rate **at a percentage** (a rate re-priced inside the period is two rows under one name; a deleted rate keeps a row with `id` null and an empty name, last). **Menu prices include VAT**: `net = gross / (1 + rate/100)`, `vat = gross − net`, rounded to the cent **per rate**, totals = the sums of the rounded rows; rows come in the Settings page's order and a rate nothing sold under is absent. Sales of items with **no rate** are published apart as `unrated` (never as a 0% row) and the panel says so with a link to the Menus page. It is a summary, **not a fiscal document**: VAT is split out of each row's total, not computed line by line. `ListReport` adds it (not `overview()`, which the Dashboard polls), making the overview **8 statements** (9 with a menu or waiter); the per-waiter view, the printed ticket and the CSV export carry no VAT. The panel is `VatTable.vue`, classes `bo-vat__*` — deliberately outside the `.bo-rep-*` prefix that `frontend/tests/styles.test.js` pins rule by rule. **Print** composes a thermal ticket in the browser (the production `ReceiptBuilder`, loaded on demand through the shared `frontend/src/admin/lib/composerScripts.js` that was extracted from the Orders `billPrinter.js`) and queues it to a printer the user picks from a `PrinterPicker` dialog listing **all active** printers (GraphQL `PRINTERS_QUERY`, filtered `isActive`), POSTing `{printer, xml, title}` to `/admin/print-jobs/create` — the same `PrintJobCreator` door the Orders bill reprint uses; it reports **queued** on a status line and **never throws** (spec `2026-12-04-reports-thermal-print-design`). The ticket (`frontend/src/admin/sections/reports/reportTicket.js`) **mirrors the view on screen** (`data.filters.view`): header `ΑΝΑΦΟΡΑ` + period/menu label, then the view's KPI figures — overview reads `overview.kpis.<name>.value` (sales, tables, avg per table, per guest, cancelled, the five on-screen cards), the per-waiter view reads `waiters.team` — a rule, then the per-waiter rows (overview `overview.waiters`, waiters view `waiters.list`), composed on a 576px canvas via `ReceiptBuilder.canvasToEposXml(ctx, height)` like every other receipt. The old `window.print()` / `@media print` path was retired on 2026-12-04 (the CSS is left in `components.css`, harmless). `/admin/report` (the legacy single-day page, `Admin\Report` + `report.twig`) was **dropped 2026-11-09**, replaced by this Reports page — its route, action, template and the "Αναφορά ημέρας" sidebar link are gone, but `OrdersReportService`/`ScansReportService` stay (`Predict` and the Dashboard still use them). **`/admin/` is the back office's front door and renders the Dashboard** (`Application\Actions\Admin\Homepage` — see the Dashboard page below; it took over the old `/admin/`→Reports redirect on 2026-11-07). Reports keeps its own screen at `/admin/reports`.
- Orders page: `/admin/orders?date=YYYY-MM-DD&menu=&order=` is the Vue section `frontend/src/admin/sections/orders/` (action `Admin\Orders`, props = the read payload) — the owner's **one day's orders** view (tables + take-away), **replacing the legacy `/admin/orders` stub** (took its path) on 2026-12-02. **Single day since 2026-12-13** (owner: "we don't need ranges of dates" — it follows the back-office Reservations page): the period presets, the From/To inputs, `period{…}`, `salesPerDay` and `tradingDays` are **gone**, so every mention of periods, presets, ranges or a 30-day span further down this bullet is historical. `payload(?date, ?kind, ?offset, ?now)` answers `{serverNow, date, today, minDate, kinds, kpis{orders,sales,averageOrder,notPaid,paidCount,unpaidCount,voidedCount}, rows, total, limit, offset}`; a day is clamped into `[minDate, today]` (no order exists outside it; garbled → today, never 422) and its window is the **full `[05:00, next 05:00)`** — not Reports' 05:00→02:00 — so an order rung up between 02:00 and 05:00 (15 live rows) is listed on its day instead of on none; Sales here can therefore exceed Reports' by exactly those orders. The header's `DayBar.vue` is the Reservations day navigation (previous / next arrows, the day's name opens the native picker, no today button, and — since 2026-12-15, on both pages — no «Σήμερα» label beside the day's name either) with the arrows and picker **stopped at `minDate` and today**; `?date=` is `useUrlState` with today as the empty key (asked with no `date`, so a page left open follows the server's today), day arithmetic is on the day key (`shiftDay`), and a row shows its time with **+1** when rung up after midnight. **The tabs are the active menus (2026-12-15)**, replacing All / Tables / Take-away (`?kind=`, `kinds` and `kindCounts` are gone, so mentions of kinds further down are historical): the payload carries `menu` (the selected id or null) and `menus[{id,name,count}]` — "all" (`id` null) then every **active** menu by name with its count for the day — and `?menu=<id>` keeps the orders with **at least one line from that menu** (`OrdersRepository::onMenuPredicate`, Reports' own rule), so a mixed order shows under both menus and the tab counts can add up to more than "all"; an order whose lines are all from an inactive menu shows under "all" only; an unknown, inactive or garbled `menu` is "all" and the URL follows the answer. Rows keep their `kind` (table / take-away) for the where-label. `MenuTabs.vue` replaced `KindTabs.vue`. **Delete (2026-12-13)**: `DELETE /admin/api/orders/{id}` (`Api\Orders\DeleteOrder`) is a **hard delete of any order** — open, paid or voided — behind a confirmation dialog (a trash button on each row and in the drawer); the floor apps only cancel. Only `order_payments` (cascade) and `take_out_requests` (set null) have a foreign key to `orders`, so the action deletes extras, cancellation rows, lines and rounds itself, children first, in one transaction behind `FOR UPDATE`. The order then stops counting everywhere (Reports, Dashboard, Forecast). **Deliberately untouched**: stock (not given back), a linked booking (stays `arrived`), a take-away request (stays accepted, orderless). Not audited; 404 when already gone (the page re-reads); answers the list payload for the `?date=&menu=` on screen; covered by the existing unanchored `admin/api/orders` permission row (no migration). So this page is no longer read-only. **Read** `GET /admin/api/orders` → `Api\Orders\ListData::payload(?period,?from,?to,?kind,?offset,?now)` is the one builder the props and every re-read use: `{serverNow, period{preset,from,to,minDate,maxDate,days,rangeLine,singleDay,toToday}, kinds[{key,count}], kpis{orders,sales,averageOrder,salesPerDay,notPaid,paidCount,unpaidCount,voidedCount,tradingDays}, rows[{id,no,kind,where,waiter,items,total,status,createdAt,tradingDay}], total,limit,offset}`. Period tokens are B13's own `today|yesterday|last7|last30|custom` mapped onto `ReportPeriod` (today/yesterday direct, the rest → `for('custom',…)`, **not** via `sanitise`); **"today" and all offsets are `ReportPeriod::tradingDayOf($serverNow)`** (the trading day, not the calendar date), the Last-30-days preset spans 30 days but a **custom range reaches back to the day of the earliest order** (`OrdersRepository::earliestCreatedAt()`) so dates well over a month ago are pickable — `minDate` = that day, custom clamped to `[minDate, today]`; the payload stays bounded by server-side pagination, not a date cap, and a bad/reversed/garbled period opens today, never 422. **Figures align with Reports on what they share** — voided (`cancelled_at IS NOT NULL`, ignoring `status`) is excluded from Sales but **counted in Orders**; same 05:00→02:00 window; same `ReportSql` money — but this page **splits** Reports' single Sales into **Sales = money collected (paid, not voided)** and **Not paid = owed (unpaid, not voided)** (so Reports' Sales ≈ this page's Sales + Not paid; the copy says so). **The list is raw SQL, not hydration**: `OrdersRepository::summaryAggregate/kindCounts/summaryRows` reuse `ReportSql::lineTotal/orderTotal`; the per-order **paid** flag is `NOT EXISTS(entry WHERE NOT is_paid AND lineTotal<>0)`, matching `Order::isPaid()` — **pinned by a parity test**; **0-item orders are excluded**; the take-away customer name comes from a `LEFT JOIN take_out_requests … status='ACCEPTED'`. KPIs/kind-counts are SQL aggregates; `rows` is one page (`limit` 100 + `offset`, client "show more"), so a 30-day range never ships whole. **Drawer** `GET /admin/api/orders/{id}` → `Api\Orders\ShowOrder::payload(id,?now)` hydrates one order → lines (qty·name·note·money, **excluding quantity-0**), Total, a **history derived from the columns** (opened/paid/voided — no stored event log, so the mock's "tickets printed"/"voided by" lines are dropped), and **"Print the bill again"**: `frontend/src/admin/lib/billPrinter.js` composes the bill **in the browser** with the production `ReceiptBuilder` (loads `/assets/js/{lodash.min,epos-2.24.0,translations,receipt-builder}.js` in that order — the deps `view_order.twig` loads — then `buildReceiptCanvas`→`canvasToEposXml`) and POSTs `{printer,xml,title}` to `POST /admin/print-jobs/create` for **each active receipt printer**; it reports **queued**, never throws (reasons `no-printer`/`empty`/`error`). **Dropped from the mock by decision**: Delivery (no such data — kinds are All/Tables/Take-away), card/cash (`Order::getPaymentMethod()` is stubbed `'BOTH'` — the pill is Paid/Not paid/Voided), and the "Mondays closed"/"open since 12:00" copy. **Retired with this page**: the `admin/orders.twig` stub and the **unlinked GET-mutation routes `/admin/orders/open` + `/delete`** (`OpenOrder`/`DeleteOrder` — a delete-via-URL the page's permission grant would otherwise expose); `/admin/orders/view` (`ViewOrder` + `view_order.twig`) is **kept as an orphan** (unused — the drawer does the reprint). **No client clock** (structural `noClientClock.test.js` globs the section **and** `lib/billPrinter.js`). Sidebar link **Παραγγελίες** moved from "Περισσότερα" to the **main** group (after Dashboard) with an `orders` icon. `migrations/add_api_permissions_for_orders.php` adds **roleless** `/admin/orders` + `admin/api/orders` (owner-only until the Staff matrix grants both). **Known quirk**: the list total (`ReportSql`) can differ 1c from the drawer total (`Order::getPrice()`) on an exact 5-cent tie with ≥2 extras — a pre-existing `ReportSql` sum-vs-fold rounding difference that Reports already lives with; the `where`-label is built in both `ListData` and `ShowOrder` (kept in step).
- Printers page: `/admin/printers?printer=` is the Vue section `frontend/src/admin/sections/printers/` (action `Application\Actions\Admin\Printers`, props are the `GET /admin/api/printers` payload built by `Api\Printers\ListPrinters::payload()`, so first paint and first poll cannot disagree). The new page **took the legacy path**, so nothing redirects and the legacy create/update/delete forms are retired. Status comes only from `Domain\Services\PrinterHealth` and has **four** states, not two — all four live printers are `neverSeen` (*Καμία επικοινωνία*), which is the truth rather than "offline", and a timestamp sits beside the badge because a badge is a judgement. `routeNames` comes only from `SectionRouting::sectionsForPrinter()` — the **item** table, plus each category's own list for the items that name no printer of their own — or a fixed label for a receipt printer. `printers.role` was **dropped** (`migrations/drop_printer_role.php`): it was a label, nothing that prints ever read it — `receipt-canvas.js` branches on `is_receipt_printer` and on nothing else, so kitchen and bar were never distinguishable — and `bill` was `is_receipt_printer` spelled twice. The card now shows one toggle, *Λογαριασμοί και αποδείξεις*, for the one attribute that changes what comes out of the device. `queued.failed` and `queued.retryable` are deliberately different numbers: the queue refuses anything older than `PrinterHealth::STRANDED_AFTER_SECONDS`, so *Try again* is offered only where it can work and *Discard* covers the rest. `endpointKeyed` publishes `PrinterEndpointKey::isConfigured()`, so a card can say a printer has never polled **and** the endpoint is keyed — two very different problems that look identical otherwise. Every printer write goes through `PrinterApiSupport::flush()`, which flushes and **then** clears APCu, in that order: a clear before the commit would let a waiter app refill the 12-hour cache from uncommitted state. The write path is `PrinterInput` (one place: name ≤ 64 **characters**, `PrinterName::isAddressable()`, duplicate → **409** not a 500 from the unique index, address required for `server_direct_print` and optional for `cloud_prnt` and never `'0.0.0.0'`). `is_receipt_printer` and `is_utility_printer` are two **independent** booleans with no invariant between them, each parsed exactly as `isActive` is, and a `PUT` writes only the flags its body actually carries — a partial body must not demote the live `Receipts` printer or clear the flag the shopping-lists app reads. A **rename** moves the queue in the same transaction (`print_jobs.printer` holds the NAME, no FK) and answers `movedJobs`; the device's own `ID` must be reconfigured to match, and two concurrent renames are serialised by `printers_name_unique`, not by statement order. A **delete** is refused **409** while `pending` or `failed` jobs exist, and otherwise clears `menu_items_printers` itself — there is no FK to do it. `POST /admin/api/printers/{id}/test|retry|discard`: the test document is composed **in the browser** by the production composer (loaded on demand, not from the skeleton) and stored unparsed, so a test page travels exactly the path a real ticket travels, and it reports **queued** — never "sent", which is the one thing we cannot know; *Try again* is gated on `PrintJob::isRetryable()` at the call site because `requeue()` deliberately has no precondition; *Discard* deletes the failures Retry cannot take.

  Two things the page does **not** do, by decision rather than oversight. It does **not** poll the test job to *printed*: the payload carries no per-job status, and a printer that never polls would make a forever-timer out of a figure that never moves — there is a Refresh instead, and the remedy if the precise version is ever wanted is one read endpoint keyed on the `jobId` the test response already returns. And a route to a **parked** printer is preserved by every write but not editable from the item drawer — nor is a parked printer offered by the category drawer's default chips, which read the same active list — reactivate the printer, edit, park it again. (**Not** true of a receipt printer, which an earlier note here claimed: `activePrinters()` includes receipt printers, so the Menus *item* drawer still shows a `Receipts` chip and `ItemWriter` still removes that route.)

## Environment Configuration

Copy `app/.env.example` to `app/.env`. DDEV sets the DB credentials automatically (`db/db/db`). The key variable is `APP_MODE=development|production` — Twig template caching is only enabled in production. `PRINTER_ENDPOINT_KEY` guards the two printer endpoints and is inert while empty — see **Printers and the print queue** before setting it.

## Running Migrations

Migrations are standalone PHP scripts in `migrations/`. Run them individually:

```bash
ddev exec php migrations/<migration_file>.php
```

There is no migration runner — new migrations are added and executed manually.

Menus (2026-10-22) — run in this order, each supports `--dry-run`:

```bash
ddev exec php migrations/add_option_groups.php
ddev exec php migrations/add_menu_item_description.php
ddev exec php migrations/add_menu_sections_printers_and_in_stock.php
ddev exec php migrations/add_api_permissions_for_menus.php
ddev exec php migrations/convert_section_extras_to_item_groups.php
ddev exec php migrations/dedupe_menu_item_translations.php   # pass --force if duplicate pairs differ in content
ddev exec php migrations/add_menu_note.php
```

Supplies (2026-10-23):

```bash
ddev exec php migrations/expand_invoice_schema_for_mydata.php   # if not yet run (adds suppliers.afm)
ddev exec php migrations/add_supplier_contacts_and_backup_suppliers.php
ddev exec php migrations/add_api_permissions_for_supplies.php   # grants the three supplies API paths to the roles allowed on /admin/supplies
```

Recipes (2026-10-24) — supports `--dry-run` (runs every step, prints the row counts, rolls back):

```bash
ddev exec php migrations/add_recipe_kind_menu_item_link_and_base_units.php
ddev exec php migrations/add_api_permissions_for_recipes.php   # grants /admin/recipes' roles the recipes, ingredients and menu-items API paths
```

Staff (2026-10-24) — each supports `--dry-run` (runs every step, prints the counts, rolls back); run in this order:

```bash
ddev exec php migrations/add_user_phone_and_normalise_permission_roles.php   # first: the User entity maps users.phone, so every page that loads a user fails without it
ddev exec php migrations/repair_serialized_role_rows.php                     # read the --dry-run counts first
ddev exec php migrations/add_api_permissions_for_staff.php                   # grants the staff, roles and permissions API paths, and /admin/staff, to the roles allowed on /admin/users
ddev exec php migrations/allow_empty_permission_roles.php                    # lets a permission row hold no roles
```

Languages (2026-10-25) — run in this order:

```bash
ddev exec php migrations/add_language_default_position_and_translation_keys.php   # first: the Language entity maps the new columns, so every page that loads a language fails without it
ddev exec php migrations/sync_po_strings.php                                      # fills the string store from the catalogue; the |_ filter reads it
ddev exec php migrations/add_api_permissions_for_languages.php                    # grants the languages and strings API paths to the roles allowed on /admin/languages
```

Reports (2026-10-28):

```bash
ddev exec php migrations/add_api_permissions_for_reports.php   # grants /admin/api/reports and /admin/reports to the roles allowed on /admin/report; on a fresh install that is nobody, so it adds the two rows with no roles and says so, and the page is owner-only until the Staff page's permission matrix grants it
ddev exec php migrations/sync_po_strings.php                              # again: the sidebar's new `'Αναφορά ημέρας'` literal is not in `po_strings` until it runs, so it cannot be translated before (Greek installs read the fallback meanwhile)
```

Printers (2026-10-29) — supports `--dry-run` (prints the stranding counts by printer and rolls back); it is idempotent, so a second run changes nothing:

```bash
ddev exec php migrations/add_printer_health_and_job_attempts.php
ddev exec php migrations/add_print_job_failed_at.php          # not optional: the entity maps failed_at, so every page that loads a print job fails without it
```

The first adds the health columns to `printers` and the attempt columns to `print_jobs`, makes `printer_type` NOT NULL, puts a unique index on `printers.name` (the entity declared `unique: true` and the database had no index), and marks every `pending` job older than 48 hours as `failed` with a reason. On this install that was **37 jobs** spanning five months — the whole queue, because nothing had ever retried, expired or reported a failure.

The second adds a nullable `failed_at` and **backfills nothing**, so those 37 rows keep it NULL. (They stayed off the LEGACY page's failed window; the new queue page's Failed chip lists every failed row, so they show — and count in the badge — until cancelled.) Rollback is `ALTER TABLE print_jobs DROP COLUMN failed_at`.

Printers page (2026-10-30, amended 2026-11-01) — each supports `--dry-run` and is idempotent:

```bash
ddev exec php migrations/add_api_permissions_for_printers.php      # see the warning below
ddev exec php migrations/remove_printer_routes_permission.php      # drops the orphan admin/api/printer-routes row
ddev exec php migrations/drop_printer_role.php                     # LAST, and only AFTER the code deploy
```

The permissions script copies the roles allowed on `/admin/printers` — which on this install is **nobody**, since no such row existed. So it inserts `/admin/printers` and `admin/api/printers` with **no roles** and says so, and the page stays **owner-only** until the Staff page's permission matrix grants it. Both cells are needed: the page path and the API path are checked separately. It no longer lists `admin/api/printer-routes`, whose routes were deleted with the routing matrix — the script is idempotent and in this deploy order, so leaving the path there would have made it re-create the row the removal script had just dropped, every deploy.

**`migrations/add_printer_role.php` is superseded and must not be run.** It is kept only as the record of what the column held. An install that never ran it has nothing to drop, and `drop_printer_role.php` says so and exits 0; running the pair in order would add an unmapped column and then remove it again.

`drop_printer_role.php` is the **one migration on this repo that runs after its code, not before**: `Printer` no longer maps `role`, so the column is inert the moment the new code is live, whereas dropping it first would be harmless only by luck. It prints the per-role counts before dropping, so the data survives in its own output, and every value is derivable from `is_receipt_printer` (bill iff receipt, else kitchen — no `bar` row has ever existed here), which makes re-adding the column lossless. On this install the rehearsal counted **2 bill, 2 kitchen, 0 bar, and 0 rows whose role disagreed with the boolean**.

Print-queue page (2026-11-02) — run in this order:

```bash
ddev exec php migrations/add_print_job_title_cancel_and_retention.php   # BEFORE the code (nullable columns); idempotent; backfills nothing — run it immediately after the pull, outside service hours: until it runs, every floor POST to /admin/print-jobs/create fails and tickets are lost
ddev exec php migrations/add_api_permissions_for_print_queue.php        # inserts /admin/print-jobs and admin/api/print-jobs; roleless on this install, so the page is owner-only until the Staff matrix grants both
ddev exec php migrations/sync_po_strings.php                            # the renamed sidebar literal ('Ουρά εκτύπωσης')
```

It adds `print_jobs.title`, `created_by`, `cancelled_at`, `cancelled_by` and the `print_jobs_status_idx` index.
The entity rules that came with it: `PrintJob::cancel()` is the **only** setter of cancelled/`cancelled_at`/`cancelled_by` (a tripwire test greps `src/` for `setStatus(PrintJobStatus::cancelled)`); `isInFlight()` reads `PrintJobRetry::IN_FLIGHT_SECONDS` and nothing holds a second copy of the 60; `Domain\Services\PrintJobRetention::prune()` deletes `completed` rows older than 7 days by `COALESCE(last_attempted_at, created_at)` and `cancelled` rows by `cancelled_at`, never touches `pending`/`failed`, and runs only inside write transactions — never from `Sdp`/`PrinterStatus`. Jobs are created **only through `Domain\Services\PrintJobCreator`** (all three paths: `POST /print-jobs/create`, the test page, and GraphQL `createPrintJob`, which gained an optional `title` argument): it cleans the title (non-string → NULL, trimmed, scrubbed, cut to 255), sets `created_by` to the session user's full name (≤ 64 chars, NULL when there is none — never from the body), and prunes in the same transaction. The read API is `GET /admin/api/print-jobs?chip=` (+ `/{id}`), built by `Api\PrintQueue\ListJobs::payload($chip)` — the one builder the page and every write action answer. Chip windows: `pending` and `failed` list every such row (the failed chip **includes** the 37 NULL-`failed_at` backlog rows), `printed` is 24 h by `COALESCE(last_attempted_at, created_at)` (there is no completed-at column, and `created_at` alone would hide a retried old job at the printer), `cancelled` is whatever retention has kept, `all` the union. Counts are independent of the selected chip; `displayStatus: "printing"` derives from `isInFlight()`; list rows **never** carry `xml` (25–48 KB each) — `GET /{id}` does, for any id and age; an unknown `?chip=` opens `pending`, never a 422; every timestamp including `serverNow` is **ISO 8601 with offset** (unlike the Printers page), so clients parse with `new Date(str)` and subtract across zones. The write API (`POST /admin/api/print-jobs/{id}/retry|cancel|move|print-again`, `/retry-all`, `/clear-printed`) goes through **`Api\PrintQueue\QueueSupport::write()`** — one door: begin, locked read (`SELECT … FOR UPDATE` + refresh, so the device's `claim()` cannot land between read and flush), work, flush, prune, commit; a refusal is a returned `QueueRefusal` **value**, not an exception (an exception out of `wrapInTransaction` closes the EntityManager in ORM 3), rolls back and prunes nothing. **Nothing moves or cancels a job in flight** (409, the state named in `fields.status` machine keys); Move re-reads its target by id under `FOR SHARE` (exists → active → not the job's own, by name), refuses stranded jobs exactly as Retry does, and requeues in the same transaction; print-again goes through `PrintJobCreator` and answers 409 for a parked or vanished printer (`Sdp` ignores `is_active`, so a parked printer that still polls would print the reprint); clear-printed requires `before` (the dialog's own `serverNow`) and deletes completed rows `≤` it by the COALESCE clock, with `counts.completedInTable` as the number the dialog shows. **No job is ever DELETEd except by retention and clear-printed**: the Printers drawer's Discard now **cancels** (rows survive with their xml/error/attempts; it does not prune, being a Printers-page write), `PrintJob::isYoungEnoughToQueue()` is the single age bound, and `DeletePrinter` locks the printer row before its 409 guard counts so a concurrent Move cannot orphan a job onto a deleted name. **The page**: `/admin/print-jobs?chip=&job=` is the Vue section `frontend/src/admin/sections/print-queue/` (action `Admin\PrintQueue`, props = `ListJobs::payload('pending')`); the legacy list/update/delete forms are deleted and their routes 404, while **`POST /admin/print-jobs/create` stays** — it is the floor's write path (the route lives in the admin group, so its real path carries the `/admin` prefix). `useQueue` owns the 5 s poll: **pause freezes application, not fetching** (arrivals are counted for the banner), a write carries `?chip=`, applies its answer even while paused, and bumps a request token so an in-flight poll cannot put old figures back; times are measured against the payload's `serverNow`, never the client clock; the clear dialog snapshots `{count, before}` from ONE payload when it opens. **The drawer** (`JobDrawer.vue`) reads `GET /admin/api/print-jobs/{id}` — the one answer that carries `xml` — re-reads it on every poll tick (even while the list is paused — the drawer takes `printers`/`serverNow` from the newest FETCHED answer, the list from the applied one), after every write and after every refusal; a 404 clears `?job=`. **The raster preview decodes the stored ePOS image literally**: 1 bit/px MSB-first, rows padded to ⌈W/8⌉ bytes, set bit = black — the encoder is `toMonoImage()` in the Epson SDK (`epos-2.24.0.js`, called at `receipt-builder.js:206`; `receipt-canvas.js` contains NO encoder), which substitutes 0x10 (DLE) bytes with 0x20 irreversibly, so the paper shows the substitution and the preview rightly shows it too; `MAX_PIXELS` caps the decode because each payload byte becomes 32 bytes of RGBA. The drawer's history is **derived from the columns** (only the LAST attempt time exists; a cancelled-then-printed job shows both lines with `—` for the print time — nothing stamps one); actions key on `displayStatus`; offline move targets are **marked, never disabled** (health feeds display only); print-again takes no target and stays on the original row. The sidebar link is **Ουρά εκτύπωσης** with a badge counting pending+failed (failed at ANY age — the 37-row backlog counts until cancelled; red when any failed), computed by `Middleware\Globals` **only on `/admin` non-API page paths** (never `/admin/api/*`, `/admin/graph-ql`, or the device endpoints) via `PrintJobsRepository::badgeCounts()`. **Permissions**: `migrations/add_api_permissions_for_print_queue.php` inserts `/admin/print-jobs` and `admin/api/print-jobs` (no roles on this install — the page is owner-only until the Staff matrix grants both). Mind the unanchored-regex overlap: a grant on `/admin/print-jobs` also covers `/admin/print-jobs/create`, the floor's write path — widening only, but know it when granting. **Titles**: every template that POSTs `/admin/print-jobs/create` sends a data `title` built in the page's JS (never a `|_` literal); `PrintJobTitleSweepTest` enumerates the callers by file with POST counts and fails on a caller without a title or an unlisted new one (`orders_app/order_payment.twig` is mention-only, not a caller); the server still accepts untitled jobs — stale bundles, and iOS until it adopts the GraphQL `title` argument — and the page falls back to printer + id + time.

Timesheets page (2026-11-03) — editing is **not** audited and delete is a hard delete, so there is **no scans
migration**; only permissions and the sidebar literal:

```bash
ddev exec php migrations/add_api_permissions_for_timesheets.php   # inserts /admin/timesheets and admin/api/timesheets; roleless on this install, so the page is owner-only until the Staff matrix grants both (--dry-run, idempotent)
ddev exec php migrations/sync_po_strings.php                      # the new sidebar literal «Ώρες εργασίας»
```

Who's working / Attendance (2026-11-03) — read-only over `scans`, so **no schema change**; only permissions and
the sidebar literal:

```bash
ddev exec php migrations/add_api_permissions_for_attendance.php   # inserts /admin/attendance and admin/api/attendance; roleless on this install → owner-only until the Staff matrix grants both (--dry-run, idempotent)
ddev exec php migrations/sync_po_strings.php                      # the new sidebar literal «Ποιος δουλεύει»
```

Rota (2026-11-09) — the daily shift planner; run in this order (`add_rota_shifts.php` BEFORE the code — the
`RotaShift` entity maps the table):

```bash
ddev exec php migrations/add_rota_shifts.php                  # creates rota_shifts (id, date, user_id→users ON DELETE SET NULL, role_id→roles, start_at/end_at timestamptz, index on date); additive, idempotent (IF NOT EXISTS), --dry-run; backfills nothing
ddev exec php migrations/add_api_permissions_for_rota.php     # inserts /admin/rota and admin/api/rota; roleless on this install → owner-only until the Staff matrix grants both (--dry-run, idempotent)
ddev exec php migrations/sync_po_strings.php                  # the new sidebar literal «Πρόγραμμα»
```

Orders page (B13) (2026-12-02) — **no schema change** (reads the existing `Order`); only the permission rows:

```bash
ddev exec php migrations/add_api_permissions_for_orders.php   # inserts /admin/orders and admin/api/orders; roleless on this install → owner-only until the Staff matrix grants both (--dry-run, idempotent)
```

(No `sync_po_strings`: the `'Παραγγελίες'` sidebar literal already exists in `po_strings`.)

Forecast page (2026-12-07) — each supports `--dry-run` and is idempotent:

```bash
ddev exec php migrations/add_forecast_excluded_days.php          # BEFORE the code: the ForecastExcludedDay entity maps the table (empty, nothing backfilled)
ddev exec php migrations/add_api_permissions_for_predict.php     # inserts /admin/predict and admin/api/predict; roleless on this install → owner-only until the Staff matrix grants both
```

Waiter Orders app (2026-12-08) — each supports `--dry-run` and is idempotent. **Close every open table before
deploying** (a table left open from the legacy page would read its ticked lines as owed again; the first script
prints the count):

```bash
ddev exec php migrations/add_orders_app_schema.php              # BEFORE the code: the entities map the new columns and order_payments (additive, nothing backfilled)
ddev exec php migrations/restrict_orders_app_to_waiters.php     # AFTER the code: sets the /orders-app/* row to `waiter` alone (was employee,terminal) and warns if nobody active holds the role
```

2023 orders and the reporting cut-off (2026-12-09) — **there is no reporting cut-off any more**. The 2023 season
(2023-05-05 → 2023-11-05) stored line money in `order_entries.price` with `menu_item_price = 0` and had no rounds;
`migrations/convert_2023_orders_to_current_format.php` converts both in one transaction (prices via
`migrations/lib/convert_old_prices.php`, one round per order dated at the order's `created_at` carrying the order's
note, and the discount zeroed on two cancelled lines), verifies every line reproduces its stored total, is idempotent
and supports `--dry-run`. With it run, **`ReportPeriod::FORMAT_CHANGED_AT`, `period.reportable`, `truncatedAt` and
`formatChangedAt` were deleted** (owner: "there should not be any cutoffs") — every mention of them elsewhere in this
file is historical. A period is simply its window: Reports compute any range (an empty one shows the ordinary
"no orders" states), the back-office Orders page's `minDate` is the trading day of the earliest order
(`OrdersRepository::earliestCreatedAt()`), the Forecast reads take their window as given (so viewing a 2024 date now
uses 2023 history; today's forecast is unchanged), and `ExcludeDay` accepts any past day. The migrations keep their
own `FORMAT_CHANGED_AT = '2024-01-01'`, which only selects the rows to convert.

```bash
ddev exec php migrations/convert_2023_orders_to_current_format.php --dry-run   # rehearse
ddev exec php migrations/convert_2023_orders_to_current_format.php             # BEFORE deploying the code without the cut-off, or 2023 reads as roughly zero sales
```

Settings (2026-12-13) — each supports `--dry-run` and is idempotent:

```bash
ddev exec php migrations/add_settings.php                        # BEFORE the code: the Setting entity maps the table (empty, nothing backfilled)
ddev exec php migrations/add_api_permissions_for_settings.php    # inserts /admin/settings and admin/api/settings; roleless on this install → owner-only until the Staff matrix grants both
```

VAT rates (2026-12-16) — `--dry-run`, idempotent, nothing backfilled; run in this order:

```bash
ddev exec php migrations/add_vat_rates.php         # BEFORE the code: creates vat_rates and adds the nullable menu_items.vat_rate_id; MenuItem maps the column, so every page that loads a menu item fails without it
ddev exec php migrations/add_order_entry_vat.php   # BEFORE the code: adds order_entries.vat_percent + vat_rate_id (both nullable, no rewrite of the 369k rows); OrderEntry maps them, so every page that loads an order fails without them
```

Owner role (2026-12-15) — supports `--dry-run`, idempotent, refuses when an `owner` role already exists beside `webmaster`:

```bash
ddev exec php migrations/rename_webmaster_role_to_owner.php   # RIGHT AFTER the code: renames the `webmaster` role row to `owner`; then sign out and in again
```

Manager role (2026-12-15) — `--dry-run`, idempotent; with the code deploy, in either order:

```bash
ddev exec php migrations/add_manager_role.php   # adds the `manager` role row (all access, grantable on the Staff page); nobody is given it
```

Shared helpers: `migrations/lib/migration_bootstrap.php` (env, PDO, `--dry-run`) and `migrations/lib/permission_roles.php` (the roles-allowed-on-a-path rule, which mirrors `Middleware\Authorization`'s unanchored regex and is unit-tested against it).

## Printers and the print queue

Two endpoints serve the Epson devices and live **outside** the `/admin` group, so no middleware runs on them (`app/routes.php:175-178` against the admin middleware at `:333-335` — that is how they came to be unauthenticated in the first place):

- `POST /printers/sdp` — Server Direct Print. Devices poll it with `ConnectionType=GetRequest&ID=<printer name>`; the **`ID` must equal the printer's `name`**, and nothing enforces that, so printing breaks silently if a name drifts. The action stamps the poll, hands out the oldest job that is not in flight and has tries left, and records the device's `SetResponse`.
- `POST /printers/status` — devices post `ConnectionType=SetStatus` with a `Status` XML of `servicestatus` entries; the action records the health it already received.

`Domain\Services\PrinterHealth` is the **one place** that says what `seen | notSeen | neverSeen | inactive` means, whether a job is stranded, and which severity is worst — use it rather than writing a second copy of any of those rules. Two more single-source rules: `Domain\Services\PrinterName::isAddressable()` decides whether a device-supplied name may reach a query at all (a bound `"Bar\0junk"` matches printer `Bar`, because libpq truncates at the NUL — so this guard is what stops queue drainage and health forgery), and `PrintJob::markFailed()` is the only way to set `failed`, because the status and the `failed_at` stamp must move together. `FRESHNESS_SECONDS` is **180, and settled** — it shipped marked provisional pending a measurement the owner cannot run on production, so it is now the accepted value and the test pinning it is deliberate. The data for a measurement is still collected (`poll_count`/`poll_counting_since`) and the query is in `docs/superpowers/plans/2026-10-29-printer-liveness.md` if it is ever wanted; being wrong costs only a badge, since nothing but the display reads it. `migrations/add_printer_health_and_job_attempts.php` carries its own copy of the 48-hour stranding constant because migrations get a bare PDO with no autoloader; both comments name the other.

The queue retries, and it also **refuses to print history**: a `pending` job older than `STRANDED_AFTER_SECONDS` is never handed out, and the next poll from that printer marks it `failed` instead. So reconnecting a printer that has been dead for weeks does **not** drain its backlog to paper — the spec's anti-goal is "printing five-month-old bills" — and the owner reprints deliberately if they want it. `PrintJobRetry` caps hand-outs at 5 and withholds a job for 60 seconds after each one. `PrintJobsRepository::claim()` is a raw-SQL compare-and-set that increments `attempts` in the same `UPDATE` and serves the job only if it changed exactly one row — a read-modify-write through the ORM loses the count the cap rests on, and a duplicate kitchen ticket gets a dish cooked twice. `PrintersRepository::recordPoll()` has the same shape.

`PRINTER_ENDPOINT_KEY` guards both endpoints and is **inert while unset** — they behave exactly as before and say once per process that they are unauthenticated (once per process, not per request: the throttle takes an exclusive file lock, and that must not sit on the happy path of every poll). Set it **only after both of every device's URLs carry `?k=<key>`**; the SDP and status URLs are configured separately on the hardware, and a set key stops all printing or makes a working printer report as dead. See `app/.env.example`.

`/admin/print-jobs` lists per chip: every `pending` and every `failed` row whatever its age (the 37 NULL-`failed_at` backlog rows included), `completed` within 24 h by `COALESCE(last_attempted_at, created_at)`, `cancelled` while retention keeps it. The legacy page's 24-hour/7-day windows died with it.

**Fixed, and worth knowing because the shape recurs:** `MenuApiSupport::printersFor()` once filtered its ids by `is_utility_printer` and then by `is_active`, so an item routed to a printer in either state could not be saved from the Menus page at all — a 422 `Άγνωστος εκτυπωτής` naming an id that, by then, appeared on no screen. It now accepts **any** id that exists, because those ids are the owner's own stored rows; `activePrinters()` stays active-only, because that is the list a drawer *offers as a new choice* and the waiter apps' GraphQL query filters `is_active`, so a fresh route to a parked printer would carry no ticket. Re-pending a job goes through `PrintJob::requeue()`, which resets `attempts`, `last_attempted_at`, `error` and `failed_at` together — a status change alone left the attempt count spent, so the next poll failed the job again and the owner's "back to pending" did nothing. It deliberately does **not** fire when the job is already pending: zeroing `last_attempted_at` on a job in flight would let the next poll hand the same bill out twice. The legacy requeue form is deleted; *Try again* on either page is the gated path. GraphQL still publishes `lastPollAt`, `lastSeenAt`, `lastStatus`, `lastError` and a derived `health` on `Printer`, and `attempts`, `error` and `isStranded` on `PrintJob` (the `printJobs` query itself currently has no consumer).

## Scans and pay (the employee Hours app's foundation, 2026-11-03)

`scans` is the payroll record. `Scan::getMinutes(?$now)` is the one source of worked time — from raw timestamps
(`intdiv(out−in, 60)`), so a clock change counts real minutes; null while open; **0 when `isUnaccountable($now)`**
= `isInverted()` (ends before it starts) `|| endsInFuture($now)` (strict `>`; exactly-now counts in full).
`getSalary(?$now)` = minutes/60 × the snapshotted `hourly_rate`. **Never read `DateInterval::$invert`** —
`getInterval()` diffs in-from-out, so PHP flags every NORMAL row inverted (a test pins the trap). Screens flag on
`isUnaccountable()`, not `isInverted()`, or a future-dated row shows €0 unexplained. `ScansReportService` and the
legacy actions (`Admin\Scans`, `Admin\UserScans`, `UsersApp\Homepage` — which has an injectable clock) sum
`getMinutes()`; every consumer sums it (the legacy `UsersApp\Scans` that still dropped days is deleted). Writes beware: `Scan::$checkIn`/`$checkOut`
are mapped **`datetimetz`** (the columns ARE `timestamptz`), so **scans timestamps travel WITH offsets, both
directions** — the toggle and the admin scan editors are correct under ANY php/pg zone pair, proven by
`SessionZoneTest`'s zone matrix, and the whole PHP suite passes under `-d date.timezone=UTC`. Hydrated values
carry a FIXED OFFSET, not a named zone: `format()` shows session-zone wall time, so Athens display goes through
`HoursSupport::athens()`. `findUserScans` binds `Types::DATETIMETZ_MUTABLE`; `LenientDateTimeTzType` overrides
DBAL's strict `datetimetz` parser so a fractional-second read falls back instead of throwing (insurance — 0 such
rows live; it also makes `Invoice::$scannedAt` reads tolerant). **The rest of the app still writes offset-less
wall digits read in the database session zone** — correct because production's PHP default and PG session zones
agree, as they always have; that consistent-host assumption is pre-existing and documented here, not this
branch's doing. A toggle creates ONE `$now` for the check-out and the figures, or a just-ended shift answers €0.
Test-fixture rule: build scan fixtures from Athens instants (`StaffEntitiesTest::makeScan` takes default-zone
strings and the identity-mapped entity keeps the object you gave it — the stored digits can be right while
in-memory durations run 2 h off). **The Hours API**: `GET /users-app/api/hours?month=` through
`Application\Actions\UsersApp\Api\ListHours::payload(User, ?month, ?now)` — the session user's rows only, **no user parameter
exists anywhere**; staleness is owned by `HoursSupport::STALE_AFTER_SECONDS` (86400, strict `>`) and a structural
test bans any second spelling; `earnedSoFar` is **absent** when stale, never zero; rows flag with `reason`
`inverted` | `future` | `no_rate`; months are the trailing 12, day detail the current month and two before, an
out-of-window `month` opens the current one (which also keeps the 2021 NULL-rate rows unfetched). **The JSON API namespaces**: `JsonResponse::API_PREFIXES` is now
`['/admin/api/', '/users-app/api/']`, `Authentication` (JSON 401, `X-Requested-With` on writes) and
`Authorization` (JSON 403) both follow it, a new API namespace joins that list, and `isApiRequest()`
**`rawurldecode()`s the path once, exactly as Slim's router does** — tested against `%61pi`, double-encoded and
prefix-adjacent spellings, because a raw-path check let an encoded POST skip the header guard. **The toggle**
(`POST /users-app/api/hours/toggle`): `HoursSupport::write()` is the one door — transaction, then
`pg_advisory_xact_lock(20261103, userId)` (exclusivity and lock-inside-transaction both pinned via `QueryLog`'s
nesting levels), then ONE Athens `$now` for the check-out and every figure. `DOUBLE_TAP_SECONDS` (60) and
`STALE_AFTER_SECONDS` (86400) are spelled nowhere else — structural tests ban respellings. The app's only DELETE
is `ScansRepository::deleteOpenScanYoungerThan()`, one statement scoped by id, user, open-only and a
`date_trunc('second')`-aligned age window (PHP floors seconds; SQL must too, or a sub-second double-tap answers
«changed» instead of discarding). A future-dated check-in is a typo, not a double-tap: closed, never deleted.
Refusals: 409 `stale` / `two_open` / `changed` (race-only, deliberately untested). **The page**:
`/users-app/hours?month=` is the Vue section `frontend/src/users/sections/hours/` (action `UsersApp\Hours`, props
= `ListHours::payload()`), rendered by `users_app/app_skeleton.twig` (`section`, `props`, optional `pageTitle`) —
Vite also builds `frontend/src/users/sections/<name>/main.js` now (rollup entry `users/<name>`; **the manifest is
keyed by SOURCE path**, which is what `vite_asset()` looks up), same output dir serving both. `/users-app/scans`
302s to the page; `/users-app/clock` is deleted (404) — it was the last `scans` writer outside the toggle's lock;
the users-app homepage no longer reads the open-shift state at all, so a user with two open scans loads it
normally and only the toggle refuses them. No permissions migration — the `/users-app/*` wildcard row covers the
new paths. **The month view** (`MonthView.vue`): `useHours` re-reads whenever `?month=` is set or the page opens
on one, and the view draws only when `detail.month === month` (until then `detail` is the CURRENT month's — the
loading trap); a toggle answer carries the current month's detail, so it applies with `settle: false` followed by
a re-read while a month is open; `homeDetail` keeps the home card's last shift across a month visit; the
totals-only note keys on `days: []` with nonzero totals, **never on the month's age**; span reasons (`inverted` /
`future` / `no_rate`) render Greek from `el.js`; the page never says "payslip"; day labels format at UTC noon so
the payload's day key cannot shift with the phone's zone.

## Shopping Lists app (redesign, 2026-11-04)

`/shopping-lists-app` is the role-gated buying app (role `shopping_lists_manager`; `owner` bypasses),
redesigned to a phone+tablet Vue section `frontend/src/users/sections/shopping/` on `users_app/app_skeleton.twig`.
`ShoppingListsApp\ShoppingApp` renders it; `Api\ShoppingListsApp\ListData::payload(?now)` is the **one builder**
(`GET /shopping-lists-app/api/data`, props + refetch); `Api\ShoppingListsApp\SaveList` (`POST
/shopping-lists-app/api/list`) is the whole-list write; `ShoppingListSerializer` owns grouping/delivery/estimate/
catalogue. It **reuses the existing `ShoppingList`/`ShoppingListEntry` entities — no schema change.**

**One list per day, the active one only.** `ShoppingListSupport::activeDate()` (Athens): before 12:00 → today,
from 12:00 → tomorrow; nothing uses the client clock for the day (a structural test bans `new Date()`/`Date.now(`
in the section; dates format `el-GR`). The app opens on the active list (get-or-create on first write); **only it
is editable** — `SaveList` re-derives the active date and **409s** (`fields.activeDate`, writes nothing) a body
whose `date` differs, so a page open across noon rolls over: `useShopping` sends `date: activeDate`, and on a 409
discards the draft, re-reads and shows a rollover notice. `SaveList` re-snapshots each entry's `unit_cost` from the
supply's current price, ignores unknown/inactive/out-of-int4-range supply ids (not a 500), and caps quantity at
9999. A save behind `pg_advisory_xact_lock(20261104, 0)` (the unique `shopping_lists.date` can race).

**Read-only over supplies.** `/admin/supplies` owns supplies/suppliers (untouched); the read-only Supplies/
Suppliers **browse tabs were dropped 2026-11-04** (owner: not needed), so the app is just the active list — no tab
strip, no `?tab=` state (`SuppliesTab`/`SuppliersTab` removed). The catalogue (the Pick panel's source) is
**active** supplies by `SupplyGroup.position`; the list view groups chosen items by
**preferred** supplier (a null-preferred supply → a "No supplier" group placed last), each group with a delivery
hint (`Supplier.deliveryDays` vs the active weekday: null/`[]` → collect, in → delivers, out → closed naming the
days) and a last-price estimate (round-per-line, group = Σ rounded lines, total = Σ groups).

**Print = one ticket, grouped by supplier, via the queue.** `ticket.js` composes in the browser at **576 px**
(`COMPOSER_SCRIPTS` loads `/assets/js/epos-2.24.0.js` + `receipt-builder.js` on demand → `ReceiptBuilder.
canvasToEposXml`) and POSTs **`/admin/print-jobs/create`** `{printer, xml, title: 'Λίστα αγορών · <date>'}` — the
same `PrintJobCreator` door, already granted to `shopping_lists_manager`. The picker offers **utility printers
only** (`PrintersRepository::findActiveUtility`, never the till/kitchen); `useShopping.saveNow()` gates print
(compose/POST only when the server holds what's on screen — false on error/409); it reports **queued**, never
printed; the ticket carries **no prices**. There is no paper-size/copies/per-supplier choice (the mockup's are
dropped) and no sent/received status. (This JS caller is outside `PrintJobTitleSweepTest`, which scans
`src/templates` only; it still sends a `title`.)

**Permissions/retirement.** `migrations/add_api_permissions_for_shopping_lists_app.php` adds one **unanchored**
`shopping-lists-app` permission row → `shopping_lists_manager` (covers the page + `/api/data` + `/api/list`; the
legacy `shopping-lists-app/update|save` rows don't match the bare page or `/api/`, so without it the page is
owner-only). `/shopping-lists-app/api/` is in `JsonResponse::API_PREFIXES`. `GET /shopping-lists-app/update`
**302s** to `/shopping-lists-app` (old bookmarks); `POST /save` and the legacy `UpdateShoppingList`/
`SaveShoppingList` actions + `update_shopping_list.twig` are removed (stale comments in `PrinterSerializer`/
`PrinterInput`/`Printer` still name the deleted class as the utility-flag reader — the flag is now read by
`ListData`/`SaveList`).

## Reservations app (redesign, 2026-11-05)

`/reservations-app/` is the floor's reservations app (roles `employee`/`terminal`), redesigned to **R1 tablet
timeline** (main view) + **R2/R3 phone** over the existing `Reservation`/`Table` data — two columns added, status
normalised, no new role/route. Vue section `frontend/src/users/sections/reservations/` on
`users_app/app_skeleton.twig` (action `ReservationsApp\ReservationsApp`, props =
`Api\ReservationsApp\ListData::payload(null)`).

**Day = the trading day 05:00→02:00 Athens**, but the payload **partition is the full `[05:00, next 05:00)`** (24 h,
no gap — a 02:00–05:00 booking isn't lost; a 01:00 booking belongs to the previous date), via
`ReservationsRepository::reservationsForTradingDay` (DATETIMETZ bounds), reusing `ReportPeriod`'s 05:00 rule.
`ListData::payload(?date, ?now)` is the one builder (page props **and** every write answer); a bad/missing/garbled
date opens today, never 422 (`parseDay` rejects a NUL byte / invalid calendar date). Payload:
`{date, serverNow, window{start, end=next 05:00}, tables[{id,name,position}], reservations[{…, overlap:bool}]}`.

**Statuses**: `Domain\Enums\ReservationStatus` `pending|arrived|cancelled|no_show` (`occupies()` = pending/arrived;
`fromLegacy()`). A new booking is always `pending`; **cancel-only, no hard delete**. Setting a booking to
`cancelled` or `no_show` **clears its tables** (`ReservationWriter`, keyed on `!occupies()`) — the table is freed —
and the **R1 grid shows only the occupying statuses** (`pending`/`arrived`), so a closed booking leaves the
timeline (both the table rows and the "No table yet" row); R2's list still shows it.
`migrations/normalise_reservation_status.php` mapped the live `CONFIRMED`(4692)/`PENDING`/`CANCELLED` → the lower-
case four. `tables` is a list of table **names**, decoded **defensively** — `Reservation::getTables()` returns `[]`
for a historic serialized / `N;` / NULL value (an entry containing `{ } ; "` voids the whole list; ~3,000 such rows).

**Overlap** = `Domain\Services\ReservationOverlap` (the ONE server predicate) mirrored by the client `overlap.js`
(live drag/form preview): shared table **name**, both `occupies()`, half-open on `duration_minutes`, a **joined**
booking (two names) clashes on **either** name, flags **both** sides; **warning only, never blocks a save**. The two
predicates are test-pinned to agree.

**Resize / duration**: `reservations.duration_minutes` (added, NOT NULL default 120) is the length; R1 drag →
`PUT …/{id}/duration` → **`ReservationWriter::clampDuration`** (the authority): snap to 15 min (half rounds up),
**≥ 30**, end ≤ `ReservationWriter::SERVICE_ENDS_AT = '02:00'` of the booking's own Athens trading date, the 30-floor
applied last (beats the cap). `time.js clampDuration` mirrors it for the drag preview (test-pinned to agree). R1's
**All-day axis extends to 02:00 (minute 26:00)** so after-midnight bookings show.

**Write API** — `Api\ReservationsApp\ReservationWriter` (one door; each write **flushes** then answers
`ListData::payload()` for the booking's trading day + the overlap flags): `POST /reservations-app/api/reservations`
(create — pending, 120, name required, telephone optional → `''`, text trimmed never uppercased, no past-date
block), `PUT …/{id}` (edit text/number/date), `…/{id}/status`, `…/{id}/tables` (active names only; `[]` clears; two
= joined; unknown → 422), `…/{id}/duration`. `customer_requests` added alongside `comments`.

**Front end**: `useReservations` holds the payload, `?date=` state, a ~30 s poll (+ `visibilitychange` re-read, a
request-token guard) refreshing the **now line** and arrivals, and the writes (each applies the refreshed answer).
**No client clock** — now/today/"due"/default times all from `serverNow`; a structural `noClientClock.test.js`
**globs** every non-test source in the section. Wide = R1 timeline (`Timeline`/`BookingBlock`/`BookingDrawer`/
`ListView`); phone = R2 `DayList` (filters Pending / Arrived / No table + All; "No table" excludes cancelled/
no_show) + `ActionSheet`, and R3 `BookingForm` (create **and** edit) at the phone's create/edit sites — the tablet
keeps `BookingDrawer`. `el-GR`; the users `api.js` gained `put`.

**Retired**: the legacy `/reservations-app/` twig UI and the `/data`/`/create`/`/update`/`/assign-tables` routes +
actions (and the unrouted `ToggleTableLock`); `is_table_locked` stays as a column but the lock is dropped from the
UI. `/reservations-app/api/` is in `JsonResponse::API_PREFIXES`. The GraphQL `ReservationType.status` now emits the
lower-case value (no live consumer). **Deploy**: run `migrations/add_reservation_duration_and_requests.php` BEFORE
the code (the entity maps both columns) then `normalise_reservation_status.php`; the `/reservations-app/*`
permission row already admits `employee`/`terminal` (no new grant).

## Employee home (0b, 2026-11-05)

`/users-app/` is the phone home an employee lands on after sign-in, redesigned to **two jobs only** — start/end the
shift and open the apps their role can use (the design's KPIs / sales chart / "needs attention" / reservations list
are deliberately **out of scope**, owner's call). Vue section `frontend/src/users/sections/home/` on
`users_app/app_skeleton.twig` (`section:'home'`); action `UsersApp\Home` re-reads `$_SESSION['user']` (302 `/logout`
if gone) and renders props = the read payload.

**Read** `GET /users-app/api/home` → `Api\UsersApp\HomeData::payload(User, ?now)` — the one builder the page props
**and** every refresh answer: `{serverNow, user:{name}, shift: HoursSerializer::openShift|null, minutesToday:int,
apps:[{key,label,href}]}`, the **session user only** (no user parameter, mirroring `ListHours`). `minutesToday` =
Σ `getMinutes($now)` of the user's **closed** scans whose check-in is today (Athens, the Hours `findUserScans`/
`ListHours` **check-in-day** rule, so it can't disagree with the month view — NOT the legacy 05:00 cutoff) **plus**
the running shift's `elapsedMinutes` (added unless the shift is stale; a cross-midnight open shift counts in full —
the one accepted divergence from the month view). Figures come from `serverNow`, never a client clock.

**The app launcher** = seven fixed entry points (`HomeData::APPS`: orders `/orders-app/`, takeaway `/take-out/`,
reservations `/reservations-app/`, hours `/users-app/hours`, staff→"Οι παραγγελίες μου" `/users-app/orders`,
shopping `/shopping-lists-app`, office `/admin/`), each shown **iff the user may open it**, via one
`PermissionRule::openable()` (one `findAll`). **`Application\Services\PermissionRule`** was extracted from
`Middleware\Authorization` — **behaviour-preserving**: the middleware now calls `userMayOpen()`, and
`tests/Unit/AuthorizationParityTest.php` pins it with a 513-cell oracle (`inlineRule()` = the
pre-extraction loop, plus the 2026-12-15 `manager` bypass). Tiles are **hidden, not dimmed**, and **no permission rows are added**: on this install an
**employee** sees Orders / Reservations / My hours / My orders; **Take-out and Office are owner-only** (no row →
hidden); Shopping needs `shopping_lists_manager`; `/users-app/hours` and `/users-app/orders` always pass (inside
`/users-app/*`); a single `owner` sees every tile. `AppLauncher.vue` renders **exactly** `payload.apps` as
links (an unknown key still renders, with a fallback icon).

**The shift toggle reuses the ONE guarded writer** — `POST /users-app/api/hours/toggle` (advisory-locked
`ToggleShift`); **no second writer**. `useHome` applies the answer's `openShift`/`serverNow`, then **re-reads**
`GET /users-app/api/home` (the toggle answer carries no `minutesToday`), a request token dropping a stale read; a
409 `stale`/`two_open` or a network error shows an **error toast, applies nothing, and re-reads**; the page also
re-reads on `visibilitychange`. The toast **sentences are shared with Hours** via the exported `shiftToast` in
`sections/hours/useHours.js` (a pure move of its former private `toastFor`, Hours behaviour unchanged).
**`HomeShiftCard.vue`** is a thin sibling of Hours' `ShiftCard.vue` — not a direct reuse, because the Hours card's
big figure ticks on a monotonic clock while the home shows the **day total**, which only a payload moves — reusing
the `hours.*` copy and the toggle/toast code. **Sign-out** is a plain `/logout` link in the header (the skeleton has
none); the greeting is morning/evening from the Athens `serverNow` hour. **No client clock**: a structural
`noClientClock.test.js` globs every non-test source in the section (bans `Date.now(`/`new Date()`/`performance.now(`,
and `payslip`/`μισθοδοσ`).

**Retirement / wiring**: the legacy `UsersApp\Homepage` + `users_app/homepage.twig` are **deleted** (`GET
/users-app/` now renders `Home`); `ScanTotalsActionsTest` was ported into `tests/Functional/EmployeeHomeApiTest.php`
(no real assertion dropped). **No permission migration** (the `/users-app/*` wildcard row covers `/api/home`) and
**no `sync_po_strings`** (the Vue section uses `messages/el.js`, not `|_`); front end builds the `users/home` entry.
Deleting `homepage.twig` removed the last `hasRole('shopping_lists_manager')` template literal, so that role's
`Role::RESERVED_NAMES` rationale now cites `UserRole::shoppingListsManager` and the Shopping Lists app's role gate
instead (comment-only).

## Take-away (take-out) app (redesign, 2026-11-06)

`/take-out/` is the counter staff's take-away app, redesigned to T1 phone + T2 tablet as one responsive Vue section
`frontend/src/users/sections/take-out/` on `users_app/app_skeleton.twig` (action `TakeOutApp\Homepage`, repurposed
to render the skeleton; props = `Api\TakeOutApp\ListData::payload()`). **The old naming is kept** — `/take-out/` +
`TakeOutApp` in code, "Take-away" in the UI. **Access is `terminal` only** (a counter-till app, not every employee):
`migrations/add_api_permissions_for_take_out.php` adds one unanchored `/take-out/*` → `terminal` row (none existed, so
the app was owner-only until it runs); the employee-home "Take away" tile therefore shows only for terminal.

**Reuse, not rebuild.** A take-out order is the shared `Order` with `table === null`; the per-day number is
`Order::ticketNumber` (05:00 business-day, via `OrdersRepository::getNextTicketNumber()`). The redesign is **UI + a
take-out JSON API**; it reuses `TakeOutOrderFactory` (creation, stock — the `EcrJob` fiscal queue it once created was **dropped 2026-11-09**), `ticketNumber`,
`POST /take-out/payment` (mark-paid), `POST /take-out/update?id=` (edit), the request accept/reject endpoints, and the
**client-side ePOS receipt printing** (`drawReceiptOnCanvas` → `POST /admin/print-jobs/create`). The legacy
`homepage/create_order/update_order` twigs are **deleted** and `/take-out/{create,update}` are **POST-only** (the Vue app
owns those UIs); `GET /take-out/` renders the new section.

**Read API.** `GET /take-out/api/data` → `Api\TakeOutApp\ListData::payload(?now)` — the one builder the page props and
every poll/write answer. `{ serverNow:ISO+offset, dayLabel (el-GR trading day), summary{owedTotal (cents),owedCount},
orders:[{id,number,itemsText,total,createdAt:ISO+offset,note,fromRequest,customerName}], requests:[...] }`. The **"To pay"
list = OPEN unpaid take-out orders** (`findActiveTakeOutOrders()`, status `OPEN` + `table IS NULL`) — walk-in
pay-at-pickup **and** accepted online orders both sit here (accepted orders are born `OPEN`). `/take-out/api/` is in
`JsonResponse::API_PREFIXES`; `requests` reuse the `PendingRequests` JSON via `TakeOutRequestSerializer::row()` (the legacy
endpoint keeps its `Y-m-d H:i:s` `createdAt`). The **menu** for new-order/edit is read via GraphQL
`menuSections(menu:"Take Out")` (with `optionGroups` + `effectivePrinters`), **not** JSON.

**Whole-order cancel** (`POST /take-out/api/orders/{id}/cancel` → `CancelOrder`) is the one genuinely new backend
capability, built "properly" because it cannot be UI-only: `Order::cancel()` is the **sole writer** of
`orders.cancelled_at` (added by `migrations/add_order_cancelled_at.php`, additive nullable, **before the code**) + status
`'CANCELLED'`, and **nothing clears `cancelled_at`** — so a cancelled order's money is excluded **forever** regardless of
any later status flip. Exclusion is on `cancelled_at IS NULL` in **all** order-selecting paths: `ReportService`'s
`inWindow()`/`inComparison()` predicates (every sales/hourly/waiter query routes through them; the lone `status='OPEN'`
open-tables panel excludes a cancelled order anyway), legacy `OrdersReportService::buildReport`, `Admin\Report`'s criteria,
and `OrdersRepository::findByDate` (Predict). (The **ECR fiscal queue was dropped 2026-11-09** — cancel no longer voids a
fiscal job or returns `fiscalAlreadyIssued`; the cancel response is just the list payload, and the UI's fiscal-warning
toast is gone.) Stock is **restored** for
`trackAvailableQuantity` items; an accepted `TakeOutRequest` stays `ACCEPTED`. One guarded transaction (`FOR UPDATE`;
refusal is a returned value, not an exception, per ORM 3). Known **display** edge (not corruption): `findActiveTakeOutOrders`
filters on status alone, so an admin `OpenOrder` on a cancelled order would flip it back to `OPEN` and it reappears on the
list — but stays out of all reports; an optional one-line `cancelledAt IS NULL` guard on
`findActiveTakeOutOrders` is the follow-up.

**Online requests fold into the screen** with a visible waiting count: accept (`AcceptDialog` ETA presets 15/25/40/60,
default 25, range 5–180) → `POST …/accept` → prints the returned entries via `printEntries` → re-reads; reject → re-reads; a
**new-request beep** (`requestAlert.js`: id-diff on each payload apply, not count; one lazily-created `AudioContext`
`resume()`d on the first user gesture; all in try/catch so a blocked context never breaks the poll; silent on first paint
and on a shrink). **Structured options**: `menu.js` `optionGroupsOf` renders the item's real `optionGroups`
(required/optional/`max`), falling back to **one optional group built from `allExtras`** when there are none; it resolves a
selection to the existing flat `OrderEntryExtra` (name+price) storage — **no schema change**. **Printing**:
`useTakeoutPrint.printEntries` is shared by new-order + accept; `reprint(orderId, which)` fetches `order(id:)` and prints
customer=receipt printers / kitchen=non-receipt printers (label `REPRINT` as a notes prefix, since `receipt-canvas.js` has
no REPRINT header — `public/assets` was out of scope; reprint keeps lines with `quantity > 0`, so a partially-cancelled line
prints its remaining units). **Edit** (`EditOrder.vue`) is qty / discount(+reason) / cancel-line only (one
`OrderEntryCancellation` row per cancelled unit, legacy parity) — **no adding new lines**. **No client clock** everywhere
(structural `noClientClock.test.js` globs the section); Greek via `messages/el.js`.

**GraphQL floor-query sweep moved, not lost.** Deleting the two twigs moved their aliased `printers: effectivePrinters`
per-item reads into `frontend/src/users/sections/take-out/menu.js` (`FloorQueries::TAKE_OUT_MENU`) and `useTakeoutPrint.js`
(`FloorQueries::TAKE_OUT_ORDER`); both stay in `FloorQueries::LIVE` and are pinned by two dedicated tests, so the
**template** sweep in `GraphQlQueryValidationTest` is now **7** in-template aliased reads **plus the two JS sites** (the
Menus section's "9 aliased reads" note predates this move). `PrintJobTitleSweepTest` dropped the three deleted twigs; the
take-out Vue code still sends a `title` through `printEntries`.

**Deferred (not blocking), worth knowing**: barcode-scan entry was **dropped** from the new-order page (the legacy used
`Date.now()`, which the no-client-clock rule bans; the spec left barcode optional) — reinstate deliberately if scanners are
used on the tablet. `markPaid` swallows a failed re-read, so a just-paid order can linger ~15 s and be re-tapped
(`Payment`/`UpdateOrder` have no already-paid/status guard — pre-existing; re-pay is idempotent).

## Waiter Orders app (redesign, 2026-12-08)

`/orders-app/` is the waiters' table-service app, rebuilt as one responsive Vue section
`frontend/src/users/sections/orders/` (phone + tablet, breakpoint 900px) on `users_app/app_skeleton.twig` (which loads
the design's Google fonts **for this section only**), over a JSON API in `Application\Actions\OrdersApp\Api\`. Spec
`docs/superpowers/specs/2026-12-08-waiter-orders-app-design.md`; design `design/orders-app-design/`. **Access is the
`waiter` role only** (`migrations/restrict_orders_app_to_waiters.php` REPLACES the `/orders-app/*` row's
`employee,terminal`; owner bypasses) — each waiter signs in as themselves; `Login` lands a `terminal` user on
`/take-out/` and a waiter-without-`employee` on `/orders-app/`. **The iOS app is out of scope and must not be used on
the same table** (owner decision): its GraphQL mutations (`createOrder`/`updateOrder`/`processPayment`) are untouched,
pay by ticking lines, take no table lock and know nothing of payments by amount.

**The legacy pages are gone** (2026-12-08): `src/templates/orders_app/*`, `OrdersApp\{CreateOrder,UpdateOrder,
OrderPayment,PrintOrderReceipt,TransferOrderEntry,CatchOfTheDay}` and their routes. That supersedes older notes in
this file: the per-item floor-query sweep is now **2 templates** (`users_app/create_order.twig`,
`admin/view_order.twig`) plus the two take-out JS sites (`FloorQueries::LIVE` = 3, `DEAD` = 1);
`PrintJobTitleSweepTest` lists no `orders_app` caller and its mention-only list is empty; the dead
catch-of-the-day page and its pinning tests are deleted. The new app reads **no GraphQL** — its menu is
`GET /orders-app/api/menu`.

**Schema** (`migrations/add_orders_app_schema.php`, additive, BEFORE the code): `order_entries.is_held`,
`order_entry_groups.user_id` + `client_key` (unique), `order_entry_cancellations.user_id`, `orders.bill_printed_at`,
and **`order_payments`** (`OrderPayment`: amount/method `cash|card|other`/family/share index+count+base/tendered/user/
`voided_at`; NUMERIC columns exposed as integer cents). Note the install's schema is named `db`, not `public`.

**Course numbers are replaced by hold and fire** (owner decision). Nobody picks a course: a line this app writes
stores `timing` **6 for a drink, 1 otherwise** (so tickets still separate drinks and `view_order.twig`, which hides 0,
shows everything). `is_held` lines are on the bill but on no kitchen ticket until fired.

**Read**: `GET api/data` → `BoardData::payload(?now)` (page props + ~15 s poll): one tile per **open order**
(`status='OPEN'`, table not null, not cancelled; state `seated|ordered|attention`, overlays `held` (units),
`partPaid`, `paidUp`), `freeTables` with reservation `candidates` + `nextBooking`, permission-filtered `nav`, active
`printers`. `GET api/orders/{id}` → `OrderData::payload()` (rounds oldest first — legacy lines without a round sit in
a pseudo-round `number` 0 — lines, `families`, `payments`, `split`, `total/paid/due` in **integer cents**, `status`
`open|closed|cancelled`). `GET api/menu` → `MenuData` (the menu named **"Default"**; an item's real option groups,
then one optional loose-extras group `id:"extras"` with choice ids `"x<extraId>"`).

**Money has one owner: the pure `Application\Services\Orders\OrderMoney`** (integer cents; line total =
`OrderEntry::getPrice()`, never a second formula). `due = total − paid` (may be negative — no refunds; an over-paid
table still closes). Family dues: payments naming a family count for it; table/share payments and any family
over-payment form a pool applied to families in number order, so **Σ familyDue = max(0, due)**. `paidLineIds` (a line
is ticked iff its family's due is 0, all lines at due ≤ 0) and the active even `split` come from it and nowhere else.

**Write — one door, `OrderWriter::write(orderId, $work, ?otherOrderId)`**: transaction, `FOR UPDATE` on the order(s)
lower id first, 404 / **409 `closed`** unless OPEN, one Athens `$now`, `$work` returns a refusal **value before
mutating** (the EM is cleared on a refusal), then **`is_paid` is recomputed for every line from `OrderMoney` on every
write** (so Reports' and the back-office Orders page's "paid" — which read `is_paid` — stay right with no code change
there), and `respond()` answers `OrderData` + extra keys. Routes (`/orders-app/api/…`):
- `POST orders` (`OpenTable`; `pg_advisory_xact_lock(20261208, tableId)`, **409 `taken`**; optional `reservationId`).
- `PUT orders/{id}/guests`.
- `POST orders/{id}/rounds` (`SendRound` + `Services\Orders\RoundBuilder`): **idempotent on `clientKey`** (a replay
  creates nothing and answers the same `roundId`/`printLineIds`); item must be active, in stock and on the Default
  menu; **choice ids are resolved and priced on the server**; `kg` items need `weight` 50–20000 g; tracked stock
  decremented (not refused); clears `bill_printed_at`.
- `POST orders/{id}/fire` (`{lineIds}`|`{all:true}`; answers every requested id now not held, so a replay still prints).
- `PUT lines/{id}/quantity` (`{quantity, expected, reason?}`; `expected` mismatch → 409 `changed`; down = **one
  `OrderEntryCancellation` row per unit** with reason + user, stock restored; up answers `printLineId/printQuantity`
  when not held; **any quantity change resets the discount**; a line at 0 stays, un-held).
- `PUT lines/{id}/discount` (cents ≤ the undiscounted line, or `onTheHouse`), `PUT lines/{id}/family`.
- `POST lines/{id}/move` (target = another **open order** only; whole line re-parents into a transfer round, family 1;
  a partial move splits and is refused for a discounted line; cancellation rows travel with a whole line).
- `POST orders/{id}/move` (free table only, both table locks; a linked booking's `tables` is rewritten).
- `POST orders/{id}/payments` (`{amount, method, family? | share?{index,count}, tendered?, expectedDue}`; a share is
  paid whole and the **server fixes the split base** = due at the first share; a share against a moved total is 422),
  `DELETE payments/{id}` (void, open orders only), `POST orders/{id}/close` (409 `due` / `held`; → `PAID` + `paid_at`
  + all ticked; **an order with no line at all is `Order::cancel()`led** so it never counts as a €0 table),
  `POST orders/{id}/bill-printed` (the `attention` state = bill printed and due > 0).

**Reservation link** (`ReservationLink`): a booking is a candidate for table T when it `occupies()`, no order holds
it, its start is within ±60 min of now, and it names T **or names no table**. Opening with it links
`order.reservation`, marks it `arrived`, gives a table-less booking the table. Nothing in the Reservations app shows
the link yet.

**Front end**: `useOrders` (board + open order, poll with request token, `write()` never throws), `?order=&view=`
(`menu|pay|bill`); the draft round is pure `draft.js`, persisted per order in `sessionStorage` with its `clientKey`
(`draftStore.js`); a send that gets no answer locks the draft until a retry (same key → replay). Sheets:
`ChangeItem` (quantity/cancel reason, discount, family chips, move), `MoveTable`, `PaymentView`/`PaySheet` (by
family / whole table / even split, cash tender presets, receipt or none, void a payment, close), `PrintBill`.
**No client clock** (structural test); copy in `messages/el.js` `orders`. **Printing** is browser-composed and queued
through `/admin/print-jobs/create` (never "printed", never throws; failures list with retry):
`users/lib/ticketPrint.js` (loader/canvas/ePOS/POST, shared with take-away) + `useOrdersPrint` — kitchen tickets via
the unchanged `receipt-canvas.js` per active printer (labels `''`/`EXTRA`/`FIRE`/`REPRINT`; a receipt printer also
gets a copy, the composer's rule), and the bill via the section's own `billTicket.js` (one ticket or per family,
payments shown, «Δεν αποτελεί απόδειξη», no logo) on a receipt printer remembered in `localStorage`.
**Dropped from the drawings**: Undo, "Served", rooms/seats, Invoice receipts, free tables as item-move targets.
**Added beyond them**: change a sent line's family, void a payment, reprint a round, a grams field for `kg` items,
discounts in the change sheet.

## My orders — staff meals (redesign, 2026-12-09)

`/users-app/orders?tab=history&month=YYYY-MM` is the employee's own-meal page («Αυτοπαράδοση»), the Vue section
`frontend/src/users/sections/staff-orders/` (action `UsersApp\Orders`, props = `Api\StaffOrdersData::payload()`;
spec `docs/superpowers/specs/2026-12-09-staff-orders-design.md`, design `design/07-employee-apps/StaffOrders.dc.html`).
Two tabs: **Order** (the menu named **"Stuff"**, tap to add, stepper, a kitchen note, Send) and **My orders** (this
month and all-time tiles, then every month opening to its orders). **Left out by owner decision**: the regular price
beside the staff price and any "saved" figure (no link exists between a staff item and a regular one), and any
wording about pay deduction. **No schema or permission change** (`/users-app/*` covers it).

**It reuses the waiter Orders app rather than copying it.** `MenuData::payload($menuName)` and
`RoundBuilder::build(…, $menuName)` take the menu name (default `"Default"`, so the waiter app is unchanged; each
refuses the other menu's items). Shared front-end pieces now live outside the sections:
`users/components/OptionsSheet.vue` (props `kicker`, `timing` — `false` hides "Kitchen timing") and
`PrintFailures.vue`, `users/lib/orderLines.js` (unit price, the 10-cent line rounding, `missingFor`), `labels.js`,
`clientKey.js`, `kitchenTicket.js` (the `receipt-canvas.js` entry shape).

**API** (session user only — no user parameter exists): `GET /users-app/api/orders` → `{serverNow, user, menu,
printers, thisMonth{key,label,orders,total}, months[{key,label,orders,total,list[{id,day,time,items,total}]}],
allTime{total,since}}` (cents; month = the order's **Athens calendar month**; cancelled orders excluded; via
`OrdersRepository::findStaffOrdersWithEntries`). `POST /users-app/api/orders` `{clientKey, note, lines[{itemId,
quantity, note, weight?, choiceIds}]}` → 201 (200 on a replay) with the payload + `order{id, ticketNumber, total,
note, lines}`; a `hold` key is a 422; a `clientKey` used by someone else's order is 409 `conflict`. It takes
`pg_advisory_xact_lock(20261209, 0)` so two simultaneous orders cannot share a ticket number, builds the order
unpersisted and persists only after every line is accepted. **The stored order is the legacy one field for field**:
`table = null`, `employee` = the user, `waiter = null`, `status = 'CLOSED'`, `paid_at = now`, a `ticket_number`,
one round, family 1, lines `is_paid = false` (the legacy form never sent `markAsPaid`).

**Front end**: `cart.js` (pure) + `cartStore.js` (sessionStorage with the `clientKey`); a send with no answer locks
the cart until a retry replays the same key; the ticket is `receipt-canvas.js` with `label: 'ΑΥΤΟΠΑΡΑΔΟΣΗ'`,
`employeeName`, the note and the total, one queued job per printer with lines, title `Αυτοπαράδοση · <name>`
(one known difference from the legacy form: a 0-priced item still reaches the receipt printer). No client clock.
`users_app/app_skeleton.twig` loads the design fonts for the `orders` and `staff-orders` sections only.

**Retired**: `users_app/{orders,create_order,view_order}.twig`, `UsersApp\CreateOrder`, `UsersApp\ViewOrder`,
`POST /users-app/create-order`, `/users-app/view-order`; `GET /users-app/create-order` 302s to the page. With
`create_order.twig` gone the per-item floor-query sweep is **1 template** (`admin/view_order.twig`, dead) plus the two
take-out JS sites, and `PrintJobTitleSweepTest`'s callers are `print_recipe.twig` and `admin/view_order.twig`.

## Architecture

**Request lifecycle**: `public/index.php` → Slim Router → Middleware → Action `__invoke()` → Repository/Service → Doctrine ORM → PostgreSQL.

**Key directories**:
- `app/` — Bootstrap files: `settings.php` (config), `dependencies.php` (DI bindings), `routes.php` (all routes)
- `src/Application/Actions/` — One class per route, each with a single `__invoke(Request, Response): Response` method
- `src/Domain/Entities/` — Doctrine ORM entities using PHP 8 attribute mapping
- `src/Domain/Repositories/` — Doctrine `EntityRepository` subclasses with custom query methods
- `src/Middleware/` — PSR-15 middleware: `Authentication`, `Authorization`, `Globals`, `Menus`
- `src/templates/` — Twig templates, organized by app section

**The six sub-applications** and their route prefixes:
- `/admin/*` — Back-office management (menus, orders, users, supplies, reports)
- `/orders-app/*` — Waiter interface for table orders
- `/take-out/*` — Take-away order management
- `/reservations-app/*` — Reservations and table assignment
- `/users-app/*` — Employee self-service (timekeeping, card scanning)
- `/shopping-lists-app/*` — Shopping lists (buying), gated to the `shopping_lists_manager` role (see its section above)

## Adding a New Route

1. Create an Action class in the appropriate `src/Application/Actions/<App>/` directory
2. Add the route in `app/routes.php` inside the relevant `$app->group()` block
3. If the action needs a repository or service, inject it via constructor; bind it in `app/dependencies.php` if not already autowired
4. Create the Twig template in `src/templates/<app_section>/`

## Authorization

The `Authorization` middleware checks `UserPermissionsRepository` for path-based permissions stored in the database. The `owner` role bypasses all checks. **The role was named `webmaster` until 2026-12-15** (owner: a restaurant has no webmaster): the name the code reads is `owner` everywhere (`PermissionRule::OWNER`, `UserRole::owner`, `Role::RESERVED_NAMES`, the Staff guards' "last active owner" rules, the `/login` redirect, `User::hasRole()`), the Greek copy says «ιδιοκτήτης», and `migrations/rename_webmaster_role_to_owner.php` renames the one `roles` row (same id, so nobody's roles change; label → «Ιδιοκτήτης» if it was still the seeded one) — run it **right after the code deploy**, since between the two nobody bypasses the permission rows; anyone signed in holds the old name in their session and must sign out and in again. Older specs and plans under `docs/` still say webmaster and are left as written. New routes that need restricted access require a corresponding DB entry in the permissions table.

## DI Container

PHP-DI 7. All repositories are bound in `app/dependencies.php` as:
```php
SomeRepository::class => fn($c) => $c->get(EntityManager::class)->getRepository(SomeEntity::class),
```
The current logged-in user is available via the `'SessionUser'` container key (`$_SESSION['user']`).

## Doctrine ORM

- Entities live in `src/Domain/Entities/` and use PHP 8 attributes (`#[ORM\Entity]`, `#[ORM\Column]`, etc.)
- Repositories call `$this->getEntityManager()->persist($entity)` and `->flush()` to save
- Native lazy objects are enabled; dev mode is always on (no proxy generation needed)
- A custom `DATE()` SQL function is registered for PostgreSQL date queries

## GraphQL

A single GraphQL endpoint lives at `POST /admin/graph-ql`. Schema types are in `src/Application/GraphQl/Types/` and resolvers in `src/Application/GraphQl/Resolvers/`. Query results are APCu-cached with a 12-hour TTL.

## Templates & i18n

Twig templates use a custom `|_` filter for translations; all user-visible strings should use it. It no longer calls `gettext()` — it resolves the literal through `Application\Services\Translator`, which looks the label up in `po_strings`/`po_string_translations` for the current language and falls back to the label itself, so an untranslated string renders the Greek source text written in the template. The filter takes a **literal** only: `migrations/sync_po_strings.php` harvests the labels by reading the token before each `|_`, and a non-literal operand makes it exit 1.
