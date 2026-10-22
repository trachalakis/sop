# Menus Page (sub-project 2b) — Design Spec

**Date:** 2026-10-22

## Context

Sub-project 1 built the back-office shell, the Vite/Vue tooling, the `bo-*` design system, the
`Bo*` component set, the `/admin/api` conventions and the Tables pilot
(`docs/superpowers/specs/2026-10-21-back-office-foundation-tables-pilot-design.md`).
Sub-project 2a built the Menus data model and JSON API
(`docs/superpowers/specs/2026-10-22-menus-model-and-api-design.md`): option groups over extras,
descriptions per language, section printers, in-stock, and seventeen endpoints under
`/admin/api/menus|sections|items`.

This sub-project builds the Menus page from `design/05-back-office/BOMenu.dc.html` (canvas
version 93) on that API, and retires the legacy menu editing pages.

Decisions taken with the user on 2026-10-22:

| Topic | Decision |
|---|---|
| Archived items | Hidden by default; an "Αρχειοθετημένα" chip shows them faded with a caption; the item drawer offers Αρχειοθέτηση / Επαναφορά next to Delete; the delete conflict points to it. |
| Advanced fields (barcode, fiscal department, drink, quantity tracking) | Not in the drawer. They keep stored values; a later spec may expose them. |
| Menu note | New nullable `menus.note`; the tab shows the note when present, else the type label. The menu dialog edits name, note, type (and Active on edit). |
| Legacy pages | All menu editing pages, routes, actions and templates are removed. Print, item statistics, section statistics and the recipe tab stay in the legacy skeleton and are linked from the new page. Menu deletion is not offered (set inactive instead); deferred. |

Carried from the 2a final review: the detail endpoint must prime the identity map with
fetch-joins; the list endpoint must count with one grouped query.

Live data: menus of 505, 38, 299 and 15 items (170 archived in the first); 2 active languages.

## Goals

1. The Menus screen of the design, driven entirely by the 2a API, in Greek, inside the new shell.
2. One editor for menus: the legacy pages are gone and the pages that stay link back correctly.
3. Fast enough on the real data: one page load issues a bounded number of queries and one JSON
   payload per menu.

Non-goals: advanced item fields, menu deletion, the orders apps adopting option groups, mobile
redesign beyond the responsive rules below, the floor of the remaining six sections.

---

## 1. Backend changes

### 1.1 Menu note

- Migration `migrations/add_menu_note.php` (idempotent, `--dry-run`): `ALTER TABLE menus ADD COLUMN
  note VARCHAR(255) NULL`.
- `Menu::getNote(): ?string` / `setNote(?string)`.
- `MenuSerializer::summary` and `detail` add `note` (string or null).
- `CreateMenu` and `UpdateMenu` accept optional `note`: trimmed, ≤ 255 (422 `fields.note`),
  empty string stored as null.

### 1.2 Counts

- `MenusRepository::countsByMenu(): array<int, array{sections:int, items:int, archived:int}>`:
  one query grouping sections and items per menu (`items` = non-archived).
- `MenuSerializer::summary(Menu $menu, ?array $counts = null)`: with `$counts` given it uses them
  and performs no collection loads. `itemCount` now means **non-archived** items; a new
  `archivedCount` is added. `ListMenus` passes the counts; `UpdateMenu` and `CreateMenu` may call
  `summary` without counts (they already hold the entity).

### 1.3 Priming the detail payload

- `MenuSectionsRepository::primeForMenu(Menu $menu): void` runs four DQL queries with fetch-joins
  so that `MenuSerializer::detail` triggers no lazy loads:
  1. sections of the menu with `translations`, `printers`, `optionGroups` and their `choices`;
  2. items of those sections with `translations`;
  3. the same items with `printers`;
  4. the same items with `optionGroups` and their `choices`.
- `GetMenu` and the page action call it before serializing. A test asserts that after priming
  every item's `translations`, `printers` and `optionGroups` `PersistentCollection` reports
  `isInitialized() === true`, and that `detail()` output equals the unprimed output.

### 1.4 Page action and routes

- `Application\Actions\Admin\Menus` (rewritten) renders `admin/bo_skeleton.twig` with
  `section: 'menus'`, `pageTitle: 'Μενού'`, `activeNavLink: 'menus'`, `props`:

  ```
  {
    list: <ListMenus payload: menus, languages, printers, defaultLanguage>,
    menu: <Menu detail of the selected menu, or null when there are no menus>,
    printUrl: '/admin/menu/print?menu={id}&template=menu&lang=el'   // template string with {id}
  }
  ```
  Selected menu = `?menu=<id>` when it exists, else the first active menu by name, else the first
  menu.
- Removed routes and their actions/templates (all in the `/admin` group):
  `/menus/create`, `/menus/update`, `/menus/delete`, `/menu`, `/menu-sections/create`,
  `/menu-sections/update`, `/menu-sections/sort`, `/menu-sections/copy`, `/menu-sections/delete`,
  `/menu-items/create`, `/menu-items/copy`, `/menu-items/update`, `/menu-items/toggle-archive`,
  `/menu-items/toggle`, `/menu-items/sort`, `/menu-items/delete`. Actions `CreateMenu`,
  `UpdateMenu`, `DeleteMenu`, `Menu`, `CreateMenuSection`, `UpdateMenuSection`,
  `SortMenuSections`, `CopyMenuSection`, `DeleteMenuSection`, `CreateMenuItem`, `CopyMenuItem`,
  `UpdateMenuItem`, `ToggleArchive`, `ToggleMenuItem`, `SortMenuItems`, `DeleteMenuItem` (the
  legacy `Admin\` ones, not the `Api\` ones). Templates `menus.twig`, `menu.twig`,
  `create_menu.twig`, `update_menu.twig`, `create_menu_section.twig`, `update_menu_section.twig`,
  `create_menu_item.twig`, `update_menu_item.twig`, `copy_menu_item.twig`. `handlebars.twig`
  stays because update_supply.twig still include it.
- Kept: `/menus` (new action), `/menu/print`, `/menu-sections/statistics`,
  `/menu-items/statistics`, `/menu-items/recipe`, the `Menus` middleware (sidebar).
- Sidebar (`partials/bo_shell.twig`): per-menu sub-links become `/admin/menus?menu=<id>`.
- Back-links in `menu_item_statistics.twig`, `menu_section_statistics.twig`,
  `menu_item_recipe.twig`, `update_recipe.twig`: the menu crumb → `/admin/menus?menu=<id>`; the
  item link → `/admin/menus?menu=<id>&item=<id>`; the section link →
  `/admin/menus?menu=<id>&cat=<id>`.
- `ToggleMenuItem`'s former `fetch` from `menu.twig` disappears with the template; nothing else
  calls the removed endpoints (verified by grep in the plan).

---

## 2. Front end

### 2.1 Files

```
frontend/src/admin/sections/menus/
  main.js                    mounts MenusApp with the embedded props
  MenusApp.vue               layout, URL state, overlays
  useMenus.js                state + API calls (menus, current menu, selection, filters)
  menus.js                   pure helpers (tested): visibleItems, itemSubline, optionChips,
                             languageSummary, tabNote, nextPositionTitle, catalogueText
  MenuTabs.vue               tabs row + "+ Νέο μενού" + settings button on the active tab
  CategoryPane.vue           categories list, arrows, settings, add field (chip row < 900px)
  ItemsTable.vue             header, rows, checkboxes, reorder, empty state
  BulkBar.vue                sticky dark toolbar
  ItemDrawer.vue             item editor
  CategoryDrawer.vue         category editor
  OptionGroupsEditor.vue     groups/choices editor shared by both drawers
  TranslationsFields.vue     default-language fields + collapsible other languages
  PrinterChips.vue           "same as category" + printer chips
  CopyDialog.vue             copy items / section to menus
  MenuDialog.vue             new / edit menu
  *.test.js                  Vitest
frontend/src/admin/messages/el.js   adds menus.*
frontend/src/admin/styles/components.css   adds the classes in §2.6
```

Shared pieces reused as they are: `BoHeader`, `BoTabs` (extended with a `note` slot per tab),
`BoSegmented`, `BoChip`, `BoSwitch`, `BoToggleRow`, `BoField`, `BoRadioCard`, `BoDrawer`,
`BoModal`, `BoConfirmInline`, `BoToast`, `BoEmpty`, `BoReorder`, `BoIcon` (gains `gear`,
`copy`, `trash`, `search` if missing), `api`, `t`/`plural`, `useUrlState`, `useToast`.

### 2.2 State and URL

`useMenus(props)` holds: `menus` (summaries), `languages`, `printers`, `defaultLanguage`,
`menu` (detail: sections, items), `menuId`, `catId` (null = all), `itemId` (open drawer),
`q`, `showArchived`, `selected` (set of item ids), `busy` (in-flight counter), plus overlay
state (`catDraft`, `copy`, `menuDialog`). URL mirrors `menu`, `cat`, `item`, `archived`
through `useUrlState`. Switching menu fetches `GET /admin/api/menus/{id}` and resets `cat`,
`q`, `selected`. Every write replaces the affected records from the server response; reorder is
optimistic with rollback (same pattern as Tables).

### 2.3 Screen (Greek labels; design mapping)

**Header.** "Μενού"; summary "{menus} μενού · {items} προϊόντα συνολικά" (non-archived);
actions: "Εκτύπωση" (link to `printUrl` with the current menu id, opens in a new tab).

**Tabs.** One per menu (inactive menus faded with "ανενεργό"): name; second line = note if set,
else the type label (À la carte / Take-out / Delivery / Προσωπικό), then "· {itemCount} προϊόντα".
Active tab shows a gear button → `MenuDialog` in edit mode. "+ Νέο μενού" → `MenuDialog` in
create mode.

**Categories pane.** "Κατηγορίες · n"; "Όλα τα προϊόντα" with the count; one row per section
(position order) with its non-archived count (grey name when 0); the selected row shows ▲▼
(`PUT /menus/{id}/sections/order`) and a gear → `CategoryDrawer`. Footer: "Νέα κατηγορία" input +
add button (`POST /menus/{id}/sections` with the default-language name; selects it; toast).
Below 900px the pane renders as a horizontal chip row (`BoChip filter`) with the add field after
it.

**Items toolbar.** Title: search active → "Αποτελέσματα για «q» · n"; category → "{cat} · n";
else "{menu} · όλα τα n προϊόντα". "Αντιγραφή κατηγορίας σε…" (category selected, no search) →
`CopyDialog(kind: section)`. Search field ("Αναζήτηση σε όλα τα προϊόντα"; matches name in any
language, description, category name; clears the category). "Αρχειοθετημένα" filter chip toggles
`showArchived`. "+ Προσθήκη προϊόντος" → `ItemDrawer` new (category = selected or first).

**Table.** Columns `36px 52px minmax(200px,2fr) 110px minmax(150px,1.4fr) 80px 90px 44px`:
select-all · Σειρά (position number + ▲▼, enabled only with a category and no search; hint
tooltip otherwise) · Προϊόν (name in default language, bold; sub-line) · Τιμή ("€12,50", "+ / κιλό"
for `kg`) · Επιλογές (chips "Υποχρεωτικές ×n" amber, "Προαιρετικές ×n" grey, or "Καμία") ·
Ενεργό (checkbox → `PUT /items/{id} {isActive}`) · Διαθέσιμο (checkbox → `{inStock}`) · edit
button. Sub-line parts joined by " · ": "Κρυφό" when inactive, "Αρχειοθετημένο" when archived,
category name when searching, "Χωρίς όνομα {EN/DE}" for active languages missing a name,
"Εκτυπώνει: {names}" when the item overrides printers, then description or "—". Row background:
selected `#F3F8F5`, inactive `#F5F4F0`, out of stock `#FAF7F5`; archived rows faded. Clicking the
name or the edit button opens the drawer. Empty state texts as in the design, translated.

**Bulk bar.** "{n} προϊόντα επιλεγμένα"; "Αντιγραφή σε άλλο μενού…" → `CopyDialog(kind: items)`;
"Εκτός διαθεσιμότητας" / "Ξανά διαθέσιμα" (`PUT /items/stock`); clear. Selection is cleared on
menu switch.

### 2.4 Item drawer (520px)

Kicker "Επεξεργασία προϊόντος · {menu} · {cat}" or "Νέο προϊόν · …"; title = name or "Νέο προϊόν".
Body:
- `TranslationsFields`: "Όνομα ({default})", "Σύντομη περιγραφή ({default})"; collapsible
  "Άλλες γλώσσες" with summary "EN ✓ · DE λείπει" and, per other language, name + description
  inputs with placeholders from the default-language values; hint "Αν αφήσετε μια γλώσσα κενή,
  οι πελάτες βλέπουν το {default} κείμενο."
- Category select; "Τιμή (€)" / "Τιμή ανά κιλό (€)" with `BoSegmented` over the four units
  (Τεμάχιο, Κιλό, Κιβώτιο, Λίτρο); per-kg hint.
- `BoToggleRow` Ενεργό ("Κλειστό = κρυφό από σερβιτόρους και πελάτες σε αυτό το μενού") and
  Διαθέσιμο ("Κλειστό = εμφανίζεται ως μη διαθέσιμο, δεν παραγγέλνεται").
- `PrinterChips`: "Ίδιοι με την κατηγορία · {names|—}" (on = `printerIds: []`), then one chip per
  printer; hint text as in the design.
- `OptionGroupsEditor`: list of groups (title input, Υποχρεωτικές/Προαιρετικές segmented,
  "πρέπει να επιλέξει"/"έως" + stepper 1–10, choices with name and "+€" price, remove), "+ Επιλογή",
  "+ Νέα ομάδα επιλογών"; empty-state text.
- Existing items: "Αντιγραφή σε άλλο μενού…", "Αρχειοθέτηση"/"Επαναφορά" (`PUT /items/archive`),
  "Διαγραφή προϊόντος" → `BoConfirmInline`; a 409 replaces the confirm with the server message and
  "Εντάξει". Links: "Στατιστικά" (`/admin/menu-items/statistics?id=`), "Συνταγή"
  (`/admin/menu-items/recipe?id=`).
Footer: hint ("Δώστε όνομα.", "Δώστε τιμή.", "Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να
διαλέξει.", "Χωρίς υποχρεωτικές επιλογές: προστίθεται με ένα πάτημα."), Ακύρωση, "Αποθήκευση" /
"Προσθήκη προϊόντος" (disabled while name or price invalid or a group has no valid choice).
Save sends the full `ItemInput` (`POST /sections/{cat}/items` or `PUT /items/{id}`); the server
field errors render under the fields; a saved item replaces its row; the toast says
"Αποθηκεύτηκε · {name}" / "Προστέθηκε · {name}".

### 2.5 Category drawer, dialogs

**CategoryDrawer** (520px): kicker "Κατηγορία · {menu}"; `TranslationsFields` (names only);
`PrinterChips` without the "same as" chip, hint "Τα προϊόντα της κατηγορίας εκτυπώνονται εδώ, εκτός
αν ένα προϊόν ορίζει άλλους"; `OptionGroupsEditor` titled "Προεπιλεγμένες επιλογές"; the
apply box: "Δεν υπάρχουν προϊόντα" / "{n} προϊόντα · προσθέστε ομάδα για να εφαρμοστεί" / "{k} από
{n} προϊόντα δεν έχουν κάποιες από αυτές τις ομάδες" + "Προσθήκη στα υπάρχοντα" (`POST
/sections/{id}/apply-default-groups`, enabled when the saved groups have titles missing on some
item) / "Όλα τα {n} προϊόντα τις έχουν ήδη"; "Διαγραφή κατηγορίας" disabled with "Μετακινήστε ή
διαγράψτε πρώτα τα {n} προϊόντα" while items exist, inline confirm otherwise (`DELETE
/sections/{id}`); link "Στατιστικά" (`/admin/menu-sections/statistics?id=`). Footer "{n} προϊόντα
στην κατηγορία", Ακύρωση, "Αποθήκευση κατηγορίας" (disabled without a default-language name).
Save sends `PUT /sections/{id}`. Categories are created only from the pane's add field, so the
drawer never creates.

**CopyDialog**: title "Αντιγραφή {what}" (`{cat} ({n} προϊόντα)` / item name / "{n} προϊόντα");
sub-text as in the design; target checkboxes (other menus: name, note-or-type · count); toggle
"Αντικατάσταση προϊόντων με το ίδιο όνομα"; note "Τα αντίγραφα είναι ανεξάρτητα…"; Ακύρωση,
"Αντιγραφή σε {names}" / "Επιλέξτε μενού". Calls `POST /sections/{id}/copy` or `POST /items/copy`;
toast "Αντιγράφηκαν {copied}, παραλείφθηκαν {skipped}"; refreshes the menus list counts.

**MenuDialog**: create: "Νέο μενού", name, "Σημείωση (πού και πότε)", type radio cards,
"Ξεκίνημα με" radio cards (empty / "Αντίγραφο του {menu} ({sections} κατηγορίες, {items}
προϊόντα)"); `POST /menus`; switches to the new tab. Edit: same fields plus Ενεργό toggle, no
"start with"; `PUT /menus/{id}`. Duplicate name → `fields.name` under the field.

### 2.6 CSS additions (`components.css`, all `bo-`)

`.bo-tab__note` (second line in a tab), `.bo-tab--inactive`, `.bo-cats` / `.bo-cats__row` /
`.is-selected` / `.bo-cats__count` / `.bo-cats__tools` (pane), `.bo-table--items` (the column
template above; under 600px `36px 44px minmax(0,1fr) 80px 44px` hiding options and the two
checkbox columns behind the drawer), `.bo-collapsible` (header button + chevron),
`.bo-group-card` (group editor card `#FAFAF8`), `.bo-stepper`, `.bo-chip--toggle` (printer chips
on = `#17191C`), `.bo-drawer--520` exists already. Under 900px `.bo-cats` becomes a horizontal
scroll row.

### 2.7 Messages

All new strings under `menus.*` in `messages/el.js`; type labels under `menus.types`.

---

## 3. Testing

- PHP: migration run/re-run with counts; `MenusApiTest` extended for `note` (create, update,
  422 > 255) and `archivedCount`/non-archived `itemCount`; `MenuPrimingTest` (collections
  initialised, output identical); `MenusPageTest` (renders `bo_skeleton` with `section: 'menus'`,
  props contain `list` and `menu`, `?menu=` selects, unknown id falls back); a test that the
  removed routes are no longer registered (Slim `RouteCollector` lookup) or return 404 via curl in
  the manual pass.
- Vitest: `menus.test.js` for every pure helper (search matches any language and description,
  archived filtering, sub-line composition order, chips, language summary, tab note fallback);
  component tests for `OptionGroupsEditor` (add/remove/cap), `TranslationsFields` (summary,
  placeholders), `ItemDrawer` (save disabled states, server field error), `CategoryDrawer` (apply
  box states, delete disabled); `MenusApp.test.js` with `api` mocked: initial render from props,
  tab switch fetches and resets, category select, search clears category and disables reorder,
  checkbox toggles, reorder with rollback, select-all and bulk stock, open item from `?item=`,
  save replaces the row, copy dialog result toast, new menu switches tab, archived chip.
- Manual (user): the checklist in the plan, at 1280px and 390px, on the 505-item menu.

---

## 4. Files (summary)

New: the `frontend/src/admin/sections/menus/` folder, `migrations/add_menu_note.php`,
`tests/Functional/MenuPrimingTest.php`, `tests/Functional/MenusPageTest.php`.

Changed: `src/Domain/Entities/Menu.php`, `src/Domain/Repositories/MenusRepository.php`,
`src/Domain/Repositories/MenuSectionsRepository.php`, `src/Application/Serializers/MenuSerializer.php`,
`src/Application/Actions/Admin/Api/Menus/{ListMenus,GetMenu,CreateMenu,UpdateMenu}.php`,
`src/Application/Actions/Admin/Menus.php`, `app/routes.php`, `src/templates/admin/partials/bo_shell.twig`,
the four kept templates, `frontend/src/admin/components/{BoTabs,BoIcon}.vue`,
`frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `CLAUDE.md`
(migration list).

Removed: the sixteen legacy actions and nine templates listed in §1.4.
