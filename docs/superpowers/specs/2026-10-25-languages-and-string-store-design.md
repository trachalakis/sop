# Languages and the translation store (back-office sub-project 6) — design

**Design file:** `design/05-back-office/BOLanguages.dc.html` (B6 · Languages, 1280×820).
**Replaces:** `/admin/languages` (a two-row list with one switch) and `/admin/languages/toggle`.
**Builds on:** the shell and conventions of sub-projects 1–5 (CLAUDE.md, `frontend/src/admin/`).

## 0. Intent

The owner opens this screen to **add a language**, and expects two things of it afterwards: that every
translatable string in the app can be translated into it, and — more importantly — that customer
receipts can be printed in it.

Neither works today, and not because the plumbing is half-built: it is unwired. So this document
describes the first of **four agreed sub-projects**, in the order the owner chose:

1. **This one.** The language list with a real default, the store those strings live in, the filter that
   reads it, and an editor to type translations into.
2. **Everything a guest can see.** The receipt's fixed wording and the customer site, moved into the
   store. This is the one that makes a German receipt come out of the printer.
3. **The new back office.** The ~420 keys in `frontend/src/admin/messages/el.js` become one locale of
   several, plus a per-person language preference.
4. **The legacy staff screens.** ~210 Greek literals across 56 Twig files, wrapped and translated.

Each later one adds its own strings to the store this one builds. Nothing in this sub-project changes
what any screen renders.

## 0.1 What is actually there

Measured, not assumed:

| Thing | State |
|---|---|
| `languages` | 2 rows — `en_EN` "English", `el_GR` "Ελληνικά" — as `{id, is_active, locale, name}`. **No notion of a default.** |
| The default language | `$_ENV['DEFAULT_LANGUAGE'] ?? 'el'` → `app/settings.php:38` → `app/dependencies.php:139` → `Domain\Services\DefaultLanguage`. Two classes inject it — `MenuApiSupport` and `MenuCopyService` (twice) — and `ListMenus` and the Menus page reach it through `MenuApiSupport::defaultCode()`. A third reader is `tests/Functional/MenuEntitiesTest.php:174`, which asserts the code is `el` straight off the container and stops being a settings test once this lands. **No screen can change it.** |
| `po_strings`, `po_string_translations` | **0 rows each, and the entities are a non-functional stub** (found by the builder check): `PoString` has no `$translations` property and no `OneToMany`, so `PoString::getTranslation()` iterates a field that does not exist and calls `$translation->getLanguage()`, which is not a method either — the getter is `getLocale()`. `PoStringTranslation`'s `inversedBy: 'translations'` points at a missing field, which Doctrine does not complain about. There are also **no unique indexes** on `po_strings.label` or on `(po_string_id, language_id)`. `PoStringTranslation` does point at a `Language` **row** rather than a code, which is the right shape to keep. |
| Foreign keys to `languages` | **There are none at all.** `onDelete: 'CASCADE'` in the mapping is dead metadata, so deleting a language today orphans every translation row that referenced it, and Doctrine then throws `EntityNotFoundException` hydrating the non-nullable `Language` on those rows. |
| The `\|_` Twig filter | `app/dependencies.php:116` calls `gettext(trim(preg_replace('/\s+/', ' ', $string)))`. **Nothing calls `bindtextdomain()` or `setlocale()` anywhere**, so every one of its 84 call sites — 8 Twig files, all under `src/templates/admin/`, **69 distinct labels**, every one a quoted literal — returns its input unchanged. The filter is a no-op, which is why the table is empty. |
| Menu text | `menu_item_translations` 1722 rows, `menu_section_translations` 144, both keyed per language. **This part works.** |
| Receipt wording | `public/assets/js/receipt-builder.js` takes a language and reads item names per ISO code, but gets `"Table %s\n"`, `"Total %s€\n"` and `"Thank you!"` — the trailing newlines are part of the keys, which matters once the filter trims — from `public/assets/js/translations.js` — a hand-written `switch` with three strings, which returns `''` for an unknown string and falls off the end returning `undefined` for an unknown language. |
| Option groups | `option_groups` has a single `title` column. **No translations at all**, so the design's "Option groups & choices · 48" has nothing underneath it. |
| A person's own language | `users` has no locale column. Staff screens cannot be per-person translated yet. |

## 0.2 Where this screen departs from the design

| The design shows | Ruling |
|---|---|
| Separate **Staff** and **Guest** switches per language, with "built in" for the six languages whose staff UI ships with the app | There is one store for every string and one switch: `is_active`. Nothing is "built in" — the staff UI is Greek literals today, and sub-projects 3 and 4 put it in the same store as everything else. The two columns collapse into one |
| A **default** radio, settable on the screen | Built, and it is the owner's explicit requirement. `languages.is_default` (§1.1), **not** a settings table — the default is a property of a language, not a loose setting |
| **Progress bars** over menu, options and categories, as `160/48/32` | Progress is real but over what exists: interface strings in the store, menu item names, and section names. The options column is dropped — `option_groups` has no translations to count |
| **"Auto-fill draft translations"**, marking everything "needs review" | Non-goal here. It needs an external provider, a key and a cost decision, none of which this sub-project should settle. The editor is manual; an auto-fill pass can be added once the owner has seen how much typing it is |
| **Fallback rule** (show the default / hide the item), **bill language** (guest's / always default / both), **kitchen tickets in the default language** | Non-goals here. All three are guest-facing behaviour that belongs with sub-project 2, and the owner has ruled out a settings table, so each needs a home — a language-row column, a printer field, or a per-order choice. That decision belongs to sub-project 2, with the receipt in front of us |
| **Reorder** (up/down arrows per language) | Built. The order is what the receipt's and the guest menu's language pickers will list, so it is worth controlling. `languages.position`, as `NOT NULL DEFAULT 0` (`menu_sections.position` is nullable with no default; this is the better shape, not the analogous one) |
| **No string editor, and no tabs** — the design is one page: a language table, a "what gets translated" panel, a rules panel and an add dialog | The **Κείμενα** tab and `StringEditor.vue` are an addition, not a departure the design anticipated, and they are the larger half of this build. The owner asked for an editor explicitly once it was clear that nothing in the app can edit an interface string; without it, adding a language produces an accurate list of what is missing and no way to fill it |
| An **×** on every non-default row, with "its menu translations are kept, hidden, in case you add it back" | Delete is refused (409) for a language that holds **any** translation, so it only ever succeeds on a language added by mistake. The design's promise would mean orphan rows, and there is no foreign key to make "hidden" safe. `LanguageRow` therefore carries a `deletable` flag and the row shows the × only when it is true — deactivating is the real "stop using this language" action |
| A language reading **"Complete"** once its percentage rounds to 100 | Complete means **nothing missing**, not 100%. Rounding makes 996/1000 read "Complete" in green with four texts the guest still sees in Greek, and the owner stops looking. An incomplete language therefore shows at most 99%, however close it is (added in Task 9, where the helper had to pick one) |
| A **catalogue of 22 languages** to add from | Built, as a PHP constant — code, native name, English name. A language the catalogue does not list can still be added by typing a code (§4) |

## 1. Backend

### 1.1 Model changes (one migration: `migrations/add_language_default_position_and_translation_keys.php`, idempotent, `--dry-run`, exit 1 on failure)

- `languages.is_default boolean NOT NULL DEFAULT false`, plus a **partial unique index** so the database
  itself cannot hold two: `CREATE UNIQUE INDEX ... ON languages (is_default) WHERE is_default`.
- `languages.position integer NOT NULL DEFAULT 0`, seeded by current `name` order.
- Set `is_default = true` on the row whose ISO code is today's env value (`el` → `el_GR`). The migration
  **refuses to run** (exit 1, nothing written) if no row matches, rather than guessing.
- `Language` gains `isDefault`/`setIsDefault`, `position`/`setPosition`.

The same migration closes the gaps the builder check found, because the features below assume them:

- `UNIQUE (label)` on `po_strings` and `UNIQUE (po_string_id, language_id)` on `po_string_translations`
  — the sync inserts by label and the editor treats `''` as "delete that row", and both need one row per pair.
  Deduplicate labels with a byte comparison, never a locale-aware one: on this machine `sort -u` collapses
  the 69 Greek labels to 34, while `LC_ALL=C sort -u` gives the true 69. PostgreSQL's collation here is
  deterministic, so the index is safe.
- Foreign keys from `po_string_translations`, `menu_item_translations` and `menu_section_translations` to
  `languages`, **`ON DELETE RESTRICT`**. None exists today, so the 409 on delete is currently the only thing
  standing between a removed language and a table of orphans that makes Doctrine throw on hydration.
- `PoString` gains the `OneToMany $translations` its `inversedBy` already names, and its broken
  `getTranslation()` is **deleted** rather than fixed: it matched by ISO code, while the API keys
  translations by language id.

Removed in the same change: `'defaultLanguage'` from `app/settings.php:38`, its wiring at
`app/dependencies.php:139`, and `DEFAULT_LANGUAGE` from `app/.env.example`.

`Domain\Services\DefaultLanguage` keeps its `code(): string` signature — its four callers are untouched
— but reads the row where `is_default` is true and returns `Language::getIsoCode()`. When no row is
default (an install that skipped the migration) it falls back to the first active language by
`position`, so it can never return null and no page can 500 on it.

### 1.2 The filter

`|_` stops calling `gettext()` and resolves through a new `Application\Services\Translator`:

`translate(string $label): string` — normalises whitespace exactly as the filter does today, looks the
label up in the catalogue, returns the translation for the **current language**, and otherwise returns
**the label itself**.

Two properties this gets for free, both load-bearing:

- A label with no translation renders the Greek that is in the template today, so rewiring the filter
  cannot change a single screen. Sub-projects 3 and 4 can wrap literals one at a time with no visual risk.
- A label absent from the catalogue renders as itself too. The catalogue is read-only at runtime —
  nothing is inserted by rendering a page — so a missed sync degrades to today's behaviour.

`Translator` loads the whole catalogue for the current language in **one query per request** and keeps it
in a map; 84 call sites must not be 84 queries. Two details the builder check insisted on, both load-bearing:
it must be **lazy on the first `translate()` call, not on construction**, because the filter is registered in
the `Twig` factory and every Twig-rendering request in the app — the customer site, the waiter app, login,
print-job rendering — would otherwise gain a query whether or not the page contains a `|_`; and it must read
a **scalar projection of `label, translation`**, never hydrate `PoStringTranslation` entities, whose
non-nullable `Language` association has no foreign key behind it. The current language is `DefaultLanguage::code()` until
sub-project 3 introduces a per-person preference, and `Translator` is the single place that will change.

### 1.3 The catalogue sync (`migrations/sync_po_strings.php`, idempotent, `--dry-run`)

Extracts every literal wrapped in `|_` from `src/templates/**/*.twig`, normalises it the way the filter
does, and:

**The extraction anchors on the quoted string immediately preceding `|_`** — never "quoted strings on a line
that contains `|_`". Three live forms would defeat the looser rule: `bo_shell.twig:33` passes three literals
to a macro of which only the third is a label, `:61` has `currentUser ? currentUser.getFullName : 'Διαχειριστής'|_`,
and the filter also appears inside macro arguments. And the rule the catalogue depends on: **`|_` takes a
literal, never a variable.** `{{ someVar|_ }}` cannot be extracted, so its label would be silently
untranslatable forever — sub-projects 3 and 4 will be tempted by it, so the sync fails with exit 1 when it
finds one, turning a silent gap into a build error. There are zero such uses today.

- inserts a `po_strings` row for each label it does not already hold, `is_active = true`;
- marks rows whose label no longer appears anywhere `is_active = false` — **never deletes them**, so a
  translation typed for a string that comes back later survives;
- prints inserted / reactivated / deactivated / unchanged counts and writes nothing under `--dry-run`.

Each later sub-project wraps its own literals and re-runs this. In this one the catalogue is whatever the
84 existing call sites yield — enough to prove the editor end to end without swallowing sub-projects 2–4.

### 1.4 JSON API (`src/Application/Actions/Admin/Api/{Languages,Strings}/`, conventions from CLAUDE.md)

`LanguageRow`: `{id, code, locale, nativeName, englishName, isActive, isDefault, position, deletable, missingDefaultNames, progress: {interface: {done, total}, items: {done, total}, sections: {done, total}}}`.
`deletable` is false as soon as the language holds any translation, so the row can hide its × rather than
offering a button that always 409s. `missingDefaultNames` is the count behind the make-default refusal, so the
screen can warn before the click rather than after it. `nativeName` is the stored `languages.name`;
`englishName` comes from the catalogue constant by code and falls back to the native name for a language the
catalogue does not list.
`StringRow`: `{id, label, isActive, translations: {<languageId>: string}}`.

| Method & path | Body | Answer |
|---|---|---|
| `GET /admin/api/languages` | — | `{languages, catalog, summary}` |
| `POST /admin/api/languages` | `code` (from the catalogue, or a free `locale` + `name`) | **201** `{languages, catalog, summary}` |
| `PUT /admin/api/languages/{id}` | any of `isActive`, `name`, `position` | `{languages, catalog, summary}` |
| `PUT /admin/api/languages/{id}/default` | — | `{languages, catalog, summary}` |
| `DELETE /admin/api/languages/{id}` | — | `{languages, catalog, summary}` |
| `GET /admin/api/strings` | query `q`, `only=untranslated`, `page` | `{strings, total, page}` |
| `PUT /admin/api/strings/{id}` | `{languageId, translation}` | `{string}` |

409 `conflict`, each naming what blocks it:

- deactivating, deleting or demoting **the default language**;
- **making an inactive language the default** (added after Task 5's review). Both bill-printing screens
  preselect the language whose `isDefault` is true *from the active list*, so an inactive default means no row
  matches and every bill silently opens in the first active language instead — a wrong-language receipt with no
  symptom anywhere. `DefaultLanguage::language()` can also fall back to an inactive row, which is why the
  refusal belongs on the mutation rather than on the read;
- making a language default while it is **missing a name on any menu item or section still in use** — the
  Menus API treats the default language's name as mandatory, so the switch would make those items
  unsaveable. The message carries the count, and `GET /admin/api/languages` carries it per language so
  the screen can warn before the click;
- deleting a language that holds any translation — interface, item or section. The owner deactivates
  instead, exactly as a person with history is deactivated rather than deleted on the Staff page.

422 `validation`: an unknown or malformed `code`/`locale` (`^[a-z]{2}(_[A-Z]{2})?$`), a duplicate locale, a
`name` outside 1–32 characters, a `translation` over 2000 characters, a `languageId` that is not an active
language, a `position` outside 0–999. A present key that does not validate is always 422 — never a
silent fallback. `translation` may be `''`, which clears it (deleting the row rather than storing empty).

Every id — route placeholder and body alike — goes through `Application\Http\RouteId`.

Three mechanics the builder check pinned down:

- **`PUT /{id}/default` must clear the old default and then set the new one, in that order, in one
  transaction** — two statements, not two setters and one flush. A partial unique index cannot be deferred in
  PostgreSQL, and Doctrine does not guarantee the order of the two UPDATEs, so the obvious implementation
  fails with a 23505 whenever the new row happens to be written first. `LanguagesRepository::persist()`
  flushing on every call makes that ordering accidental rather than chosen.
- **`name` is `varchar(32)`**, so the 422 bound is 1–32, not 1–64, and a duplicate name is also rejected in
  the application. (Written when the entity declared `unique: true` on it and no such index existed; Task 1's
  migration added `languages_name_uniq`, so the database refuses a duplicate too. The application check stays:
  only it can answer 422 naming the `name` field, where the constraint can only abort the transaction.)
- **Every write ends with a `LanguageApiSupport::flush()` that clears APCu**, as all five shipped sections do.
  `/admin/graph-ql` caches for 12 hours and `AdminQueryType` exposes `languages`; today's `ToggleLanguage`
  clears the cache for exactly that reason, and this sub-project deletes it.

`migrations/add_api_permissions_for_languages.php` grants the two new API paths to the roles allowed on
`/admin/languages`, per CLAUDE.md. As on every other section, that is nobody on this install — `user_permissions`
holds nine rows and no `/admin/*` page row — so it inserts nothing and exits 0.

### 1.5 Page action

`Application\Actions\Admin\Languages` is rewritten to render `admin/bo_skeleton.twig` with
`section: 'languages'`, `pageTitle: 'Γλώσσες'`, `activeNavLink: 'languages'`, and
`props: {data: <the languages payload>, strings: <the first page of strings>, sourceCode}`. The tab is URL state, not a prop.
`/admin/languages?tab=languages|texts&q=&only=`. `Admin\ToggleLanguage` and its route are deleted.

### 1.6 What a label is, and what the progress bars count

Settled here because the builder check showed both were underspecified, and they shape every query:

**A label is the source text as written in the template, and the source language is Greek.** That is a
fixed property of the catalogue, not the same thing as the default language. So:

- The source language's interface progress is **100% by construction** — the Κείμενα tab renders no column
  for it, and nobody is asked to type Greek translations of Greek strings. Every other active language is
  counted against the catalogue's active rows.
- **Changing the default language translates nothing.** It changes which translation the filter looks for
  (falling back to the Greek label) and which name the Menus API treats as mandatory. Making English the
  default while its interface progress is 0% leaves the back office rendering Greek — correct, and worth
  the screen saying so beside the radio.
- Sub-project 3 inherits a tension worth naming now: the ~420 keys in `messages/el.js` are dotted keys
  (`languages.title`), not source text, so "an untranslated label renders as itself" would put a raw key on
  screen there. Either that sub-project seeds the catalogue with the Greek values rather than the key names,
  or it keeps its own convention. This sub-project does not decide it, but it must not be surprised by it.

**"In use" means not archived.** The denominators, measured: 857 `menu_items` of which 170 are archived, and
72 `menu_sections` of which 71 are active. `items.total` and `sections.total` count the non-archived; the
make-default refusal counts non-archived **items and sections** missing a name in that language — corrected
after Task 6's review, which found this line contradicting §1.4's "any menu item or section still in use"; §1.4
is operative, because `TranslationsInput` makes a nameless section exactly as unsaveable as a nameless item —
which is **30** for `en_EN` today, all of them items — so the English radio is already blocked, and the screen must say why rather than just refusing.
`done` is a join against those same rows, not a count of translation rows: `menu_item_translations` already
holds 861 rows per language against 857 items, so counting rows would report more than 100%.

### 1.7 Language identity: the row, not the two-letter code

**The owner has asked for language variants** — `pt_PT` alongside `pt_BR` — so a language's identity is its
row, and this sub-project makes the application agree with the database about that.

The storage is already right: `menu_item_translations` and `menu_section_translations` both key on
`language_id`, a foreign key to the row. What collapses a language to `substr(locale, 0, 2)` is nine
application call sites, and until they change, adding `pt_BR` would overwrite `pt_PT`'s menu names in the
Menus editor and print the wrong one on a receipt:

| Call site | What it does today | Change |
|---|---|---|
| `MenuItemSerializer:17-18`, `MenuSectionSerializer:17-18` | key the Menus payload `{el: …, en: …}` | key by language id |
| `MenuApiSupport:36` (`codes()`), `:29` (ordering) | resolve and sort by code | resolve by id; order by the new `position` |
| `Api/Menus/Input/TranslationsInput` | parses a body keyed by code | parse by language id |
| `MenuItemTranslationType:27`, `MenuSectionTranslationType:26` | GraphQL exposes `language` as the ISO code | add `languageId` and `locale` **and keep `language`** |
| `AcceptRequest:106` (take-out) | sends the ISO code | add `languageId` beside it; **`language` stays** |
| `LanguageSerializer:13` | exposes `code` as the ISO code | expose the full `locale` as `code` |
| `MenuCopyService:118` | keys a copy map by code | key by id |

**This is a real expansion of this sub-project, and it is worth being explicit about the cost:** the Menus
payload's translation keys change shape, so `frontend/src/admin/sections/menus/` — a shipped section with
its own test suite — changes with it, and so does the receipt builder's
`_.find(object.translations, t => t.language == isoCode)`. The alternative was to refuse a second language
sharing a two-letter code, which the owner declined, and refusing it would have been the cheaper lie:
the Menus editor would have silently shown one column for two languages.

**Corrected during execution, after Task 5's review.** An earlier draft of this spec was read as requiring
`language` to *become* the id on those three payloads. It must not, and §4's non-goal is why: roughly 35 call
sites compare `translation.language` to a hard-coded `'el'`/`'en'` — eight ordering and take-out Twig screens,
`public/assets/js/receipt-canvas.js:115-116`, and **the native iOS app** (`ios/Sources/OrdersApp/Domain/Models.swift:115,140`
and four of its order services). Renaming the field would change what nine screens render and would blank item
names in every already-installed iOS build until its users updated — a server-side rename cannot be coordinated
with an app release. So the three payloads carry **both** identifiers: the receipt builder matches on
`languageId` and falls back to `language` only when `languageId` is absent, so within one payload the two can
never disagree. Retiring `language` belongs to a later sub-project, as **additive, then a release, then remove** —
never a rename.

`Language::getIsoCode()` survives only where a bare two-letter code is genuinely what is wanted — an HTML
`lang` attribute, say — and never as an identity. Adding a catalogue language writes the catalogue's own
locale (`de_DE` for German, matching the shape of the two existing rows), and the free-text escape accepts
`^[a-z]{2}(_[A-Z]{2})?$`; a duplicate **locale** is still 422, a duplicate two-letter code is now fine.

### 1.8 The waiter's receipt picker honours this screen

Also at the owner's request, and the reason this sub-project ships something a waiter can see:

- `LanguageType` exposes `isActive`, `isDefault` and `position` alongside what it has now, and
  `AdminQueryType`'s `languages` resolver returns **active languages ordered by `position`** instead of an
  unordered `findAll()`.
- `print_order_receipt.twig:301` preselects the **default** language rather than `this.languages[0]`, which
  is today English purely because its row has id 1.

So after this sub-project: deactivating a language removes it from the bill picker, reordering changes the
picker's order, and a bill opens in the default language. The receipt's *fixed wording* is still the three
hard-coded strings until sub-project 2 — the picker is honest, the labels around the item names are not yet.

## 2. Front end

### 2.1 Files (`frontend/src/admin/sections/languages/`, one test each)

`languages.js` (pure helpers: progress maths, catalogue filtering, the summary line), `useLanguages.js`
(state and API calls), `LanguageList.vue`, `AddLanguage.vue` (the catalogue picker), `ScopeTable.vue`
(the design's "where it applies" grid), `StringEditor.vue`, `LanguagesApp.vue`, `main.js`.

Shared: `BoHeader, BoTabs, BoChip, BoSwitch, BoField, BoConfirmInline, BoToast, BoEmpty, BoReorder` all
exist and cover this screen. `lib/errors.js` (from sub-project 5), `lib/{api,i18n,toast,urlState}.js`.

### 2.2 The screen (Greek; mapping to the design)

Header: Γλώσσες, the summary line (`N γλώσσες · X είναι η προεπιλογή · N ενεργές`), "+ Προσθήκη γλώσσας",
and two tabs — **Γλώσσες** and **Κείμενα**.

**Γλώσσες.** One row per language: native and English name, the code, a default radio, an active switch,
reorder arrows, a progress bar with its text ("Ολοκληρωμένη · N κείμενα" or "N από N κείμενα λείπουν"),
and remove. Below it the design's scope table — one row per translatable surface (interface strings, item
names, section names, receipt wording) and one chip per active language, with receipt wording showing as "not yet translatable" until sub-project 2 creates those strings — which is the screen's answer to
"what does adding a language actually cover". The add picker is a searchable list of the catalogue minus
what is already there, plus a "type a code" escape.

**Κείμενα.** One row per catalogue string: the label on the left, one input per active language. Filters:
all / untranslated, a search box over label and translation, and paging. Each input saves on blur, the
way the Recipes ingredient quantities do, with the row showing its own error; nothing is saved by
switching tabs. An inactive string (no longer in any template) renders muted with its translations intact
and a note saying nothing uses it now.

### 2.3 Copy and CSS

All strings under `languages.*` in `messages/el.js`; no Greek literal in any `.vue` or `.js` file under
`sections/`. Counts through `plural()` with both forms. No inline `style` — new rules go in
`components.css` with the `bo-` prefix, reusing `bo-table--*`, `bo-switch`, `bo-chip` and `bo-progress`.

## 3. Testing

- PHPUnit functional: `LanguagesApiTest`, `StringsApiTest`, `LanguagesPageTest`, a `TranslatorTest`
  proving a missing translation and a missing catalogue row both render the label, and a
  `DefaultLanguageTest` proving the row drives it and the fallback never returns null. Route assertions
  for the removed `/admin/languages/toggle`.
- Each 409 and each 422 above gets a test, including the mandatory-name refusal and the out-of-range id.
- Migration tests for the sync's insert / reactivate / deactivate / unchanged paths.
- Vitest: one file per front-end file, `api` mocked only.

## 4. Non-goals

Machine translation; the Vue sections' 420 keys and a per-person language preference (sub-project 3); the
legacy Twig literals (sub-project 4); the receipt's fixed wording and the customer site strings
(sub-project 2); option-group translations; and the design's fallback rule, bill language and
kitchen-ticket switches, which need the guest-facing work and a decided home.

**No change to what any screen renders in Greek** — an untranslated label renders exactly what it renders
today. Two deliberate exceptions, both asked for by the owner: the Menus editor's translation columns are
keyed and ordered differently (§1.7), and the waiter's bill picker starts honouring active, order and
default (§1.8).
