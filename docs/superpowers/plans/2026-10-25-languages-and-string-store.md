# Languages and the translation store Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make `/admin/languages` a page that can add a language, mark one default, and translate every interface string into it — and make the store, the filter and the waiter's bill picker read what it sets.

**Architecture:** The established back-office shape: a JSON API under `/admin/api/{languages,strings}` over the existing `languages`, `po_strings` and `po_string_translations` tables, a Vue section in `frontend/src/admin/sections/languages/`, and a page action embedding the payload as props. Three things make this sub-project unusual: the `|_` Twig filter stops being a no-op and starts resolving through the store, falling back to its own label so no screen changes; a language's identity moves from its two-letter code to its row, which reaches into the shipped Menus section; and the first of four agreed sub-projects has to leave the store usable by the other three.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL 17 / PHPUnit 11; Vue 3.5 `<script setup>` / Vite 6 / Vitest 3.

**Spec:** `docs/superpowers/specs/2026-10-25-languages-and-string-store-design.md`

## Global Constraints

- JSON API conventions (CLAUDE.md): actions in `src/Application/Actions/Admin/Api/<Section>/`, `Application\Http\JsonResponse::ok/error`, body `{"error":{"code","message","fields"?}}`, codes `validation` 422 / `not_found` 404 / `conflict` 409 / `bad_request` 400; writes carry `X-Requested-With`; every write ends with the support class's `flush()`, **which clears APCu** — `/admin/graph-ql` caches for 12 hours and exposes `languages`.
- **Every id — route placeholder and request body alike — goes through `Application\Http\RouteId`.** Every id column is `int4`; a raw cast lets a value past 2147483647 reach it, PostgreSQL raises SQLSTATE 22003, and the endpoint answers 500 where it owed 404 or 422. This codebase shipped that bug four times.
- **A body key that is PRESENT must validate or return 422** — never a silent fallback. `translation` may be `''`, which deletes the row rather than storing an empty string.
- **A label is the source text as written in the template, and the source language is Greek.** The source language's interface progress is 100% by construction and the editor renders no column for it. Changing the default language translates nothing — it changes which translation the filter looks for and which menu-item name is mandatory.
- **`|_` takes a literal, never a variable.** The sync exits 1 if it finds `{{ var|_ }}`. There are zero such uses today.
- **`Translator` is lazy on first `translate()`, never on construction**, and reads a scalar projection of `label, translation` — it must never hydrate `PoStringTranslation`, whose non-nullable `Language` association has no foreign key behind it until Task 1 adds one. Every Twig-rendering request in the app passes through the filter's factory.
- **A language's identity is its row.** `Language::getIsoCode()` is never an identity after Task 4 — only an HTML `lang` attribute or similar. A duplicate locale is 422; a duplicate two-letter code is legal, because the owner asked for variants (`pt_PT` with `pt_BR`).
- **Exactly one default.** A partial unique index enforces it, and because PostgreSQL cannot defer a partial unique index, the switch clears the old default and then sets the new one, in that order, in one transaction — two statements, not two setters and one flush.
- `languages.name` is `varchar(32)`: the bound is 1–32, and a duplicate name is refused in the application, since the entity claims a uniqueness the database does not have.
- No Greek literal in any `.vue` or `.js` file under `sections/`; everything through `t()`/`plural()` from `lib/i18n.js`, counts with both plural forms. No inline `style` attribute — rules go in `frontend/src/admin/styles/components.css` with the `bo-` prefix.
- Every commit message ends with `Co-Authored-By: Claude Opus 5 <noreply@anthropic.com>`.
- **Stage files by name; never `git add -A`.** The owner has eight unrelated uncommitted files: `.ddev/config.yaml`, `CLAUDE.md`, `ios/Sources/OrdersApp/Features/Orders/{CreateOrderView,OrderListView}.swift`, `src/Application/Actions/Admin/{MenuItemStatistics,Report}.php`, `src/templates/admin/{report,user_scans}.twig`. `CLAUDE.md` is staged with `git add -p`, taking only this plan's hunks.
- Test commands: `ddev exec vendor/bin/phpunit`; `cd frontend && npm test`; `npm run build` before the page test.

## Review Focus

1. **An id past `int4`** in `?language=`, in a route placeholder, or in a body's `languageId` — must be 404/422, never the SQLSTATE 22003 500 this codebase has shipped four times. Pinned in Tasks 7, 8 and 13.
2. **Making a language default while it lacks menu-item names.** The Menus API treats the default language's name as mandatory, so the switch can make items unsaveable. `en_EN` is missing a name on **30 non-archived items today**, so this fires on the owner's first click. Pinned in Task 7 (the count in the payload) and Task 8 (the 409).
3. **Deleting a language that holds translations.** There is no foreign key today, so a delete orphans rows and Doctrine throws hydrating them. Pinned in Task 1 (the `RESTRICT` constraints) and Task 8 (the 409 and the `deletable` flag).
4. **An untranslated label and an uncatalogued label both render the label**, and the catalogue costs one query per request however many call sites a page has. Pinned in Task 2.
5. **Two languages sharing a two-letter code** (`pt_PT`, `pt_BR`) keep separate menu names, separate section names and separate receipt item names. This is the whole point of the identity change, and nothing today would catch its absence. Pinned in Task 4.

---

### Task 1: Schema, entity, `DefaultLanguage`, and the fixtures

**Files:**
- Create: `migrations/add_language_default_position_and_translation_keys.php`
- Modify: `src/Domain/Entities/Language.php`, `src/Domain/Entities/PoString.php`, `src/Domain/Services/DefaultLanguage.php`, `app/settings.php`, `app/dependencies.php`, `app/.env.example`
- Test: `tests/Functional/LanguageEntitiesTest.php`, `tests/Functional/DefaultLanguageTest.php`

**Interfaces:**
- Produces: `Language::getIsDefault()/setIsDefault(bool)`, `getPosition()/setPosition(int)`; `PoString::getTranslations(): Collection` (the `OneToMany` its `inversedBy` already names) with `getTranslation()` **deleted**; `DefaultLanguage::code(): string` unchanged in signature, now reading the row; and the fixture factories every later task uses: `LanguageEntitiesTest::makeLanguage(EntityManager $em, string $locale, string $name, bool $active = true, int $position = 0): Language`, `makeString(EntityManager $em, string $label, bool $active = true): PoString`, `makeTranslation(EntityManager $em, PoString $s, Language $l, string $text): PoStringTranslation`.

- [ ] **Step 1: Write the failing tests.** `LanguageEntitiesTest`: `is_default` and `position` round-trip; the partial unique index refuses a second default (expect a `UniqueConstraintViolationException`); `po_strings.label` is unique; `(po_string_id, language_id)` is unique; and deleting a language that has a `po_string_translation` raises a foreign-key violation rather than orphaning it. `DefaultLanguageTest`: `code()` returns the ISO code of the row marked default; with no default marked it returns the first active language by `position`; it never returns null.
- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit tests/Functional/LanguageEntitiesTest.php tests/Functional/DefaultLanguageTest.php`
- [ ] **Step 3: Write the migration.** `languages.is_default boolean NOT NULL DEFAULT false` + `CREATE UNIQUE INDEX ... ON languages (is_default) WHERE is_default`; `languages.position integer NOT NULL DEFAULT 0` seeded by current `name` order; `is_default = true` on the row whose ISO code is the current env value (`el` → `el_GR`), **exiting 1 without writing if no row matches**; `UNIQUE (label)` on `po_strings` and `UNIQUE (po_string_id, language_id)` on `po_string_translations`, each after reporting any duplicate rows it would have to refuse; and foreign keys from `po_string_translations`, `menu_item_translations` and `menu_section_translations` to `languages` **`ON DELETE RESTRICT`**. Idempotent, `--dry-run`, exit 1 on failure, via `migrations/lib/migration_bootstrap.php`.
- [ ] **Step 4: Run `--dry-run`, read the counts, then run it for real**, and verify with `ddev exec psql -tAc`: exactly one default, both unique indexes present, three new foreign keys present.
- [ ] **Step 5: Implement** the entity changes, delete `PoString::getTranslation()`, and rewrite `DefaultLanguage` to read the row. Remove `'defaultLanguage'` from `app/settings.php`, its binding from `app/dependencies.php`, and `DEFAULT_LANGUAGE` from `app/.env.example`. Note `tests/Functional/MenuEntitiesTest.php:174` asserts `code() === 'el'` off the container — it must still pass.
- [ ] **Step 6: Run the whole PHP suite** → green. **Step 7: Commit.**

---

### Task 2: `Translator` and the `|_` filter

**Files:**
- Create: `src/Application/Services/Translator.php`
- Modify: `app/dependencies.php` (the `Twig` factory's `_` filter, line ~116)
- Test: `tests/Functional/TranslatorTest.php`

**Interfaces:**
- Consumes: Task 1's `DefaultLanguage` and fixtures.
- Produces: `Translator::translate(string $label): string` — normalises whitespace exactly as the filter does today (`trim(preg_replace('/\s+/', ' ', $label))`), returns the translation for the current language, else the label unchanged. The current language is `DefaultLanguage::code()`; this class is the only place that changes when sub-project 3 adds a per-person preference.

- [ ] **Step 1: Write the failing tests.** A catalogued label with a translation in the default language returns it; the same label with a translation only in another language returns **the label**; a label absent from the catalogue returns **the label**; an inactive `po_strings` row still resolves (deactivation is bookkeeping, not a kill switch); whitespace is normalised the way the filter does, so a label written across two lines in a template resolves; and **the whole catalogue costs one query** — assert it with `Tests\Support\QueryLog` (from sub-project 5) over three `translate()` calls.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** `Translator`: lazy on the first `translate()`, loading `label, translation` as a **scalar** result keyed by label — never hydrating entities.
- [ ] **Step 4: Rewire the filter** to call `$c->get(Translator::class)->translate($string)`, resolved lazily inside the existing closure so no request pays for it unless a `|_` renders.
- [ ] **Step 5: Run the whole PHP suite.** Every existing admin page test must still pass unchanged — that is the property this task exists to prove. **Step 6: Commit.**

---

### Task 3: The catalogue sync

**Files:**
- Create: `migrations/lib/po_string_sync.php`, `migrations/sync_po_strings.php`
- Test: `tests/Functional/PoStringSyncTest.php`

**Interfaces:**
- Produces: `sync_po_strings(PDO $pdo, array $templateRoots, bool $apply): array` returning `{labels: string[], inserted: string[], reactivated: string[], deactivated: string[], unchanged: int, nonLiteral: array<string>}`. **It must not open, commit or roll back a transaction** — the caller owns it, as `migrations/lib/serialized_role_repair.php` does. The script is a thin wrapper that exits 1 when `nonLiteral` is non-empty, naming each file and line.

- [ ] **Step 1: Write the failing tests** (extends `DatabaseTestCase`, driving the function over a fixture directory of `.twig` files, with the PDO from `$this->em->getConnection()->getNativeConnection()`): a new label is inserted active; a label already present is `unchanged`; a label no longer in any template is **deactivated, not deleted, and its translations survive**; a deactivated label that reappears is reactivated; `{{ var|_ }}` lands in `nonLiteral` and **nothing at all is written**; the three real shapes extract correctly — a macro call with three literals of which only the third carries `|_`, a ternary whose else-branch carries it, and the filter inside a macro argument; whitespace is normalised the same way `Translator` does; and `$apply = false` writes nothing while returning the same report.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** The extraction **anchors on the quoted string immediately preceding `|_`**, never "quoted strings on a line containing `|_`". Deduplicate labels with a byte comparison — `sort -u` collapses these 69 Greek labels to 34 under a locale-aware collation.
- [ ] **Step 4: Run the tests → PASS.** **Step 5: Run `--dry-run` against the real templates** and check the report: **69 distinct labels across 8 files, all under `src/templates/admin/`, zero non-literal**. A different count means the templates moved; report it rather than running for real.
- [ ] **Step 6: Run it for real**, verify `select count(*) from po_strings` is 69, then **Step 7: Commit.**

---

### Task 4: A language is its row, end to end

**Files:**
- Modify: `src/Application/Serializers/{MenuItemSerializer,MenuSectionSerializer,LanguageSerializer}.php`, `src/Application/Actions/Admin/Api/Menus/MenuApiSupport.php`, `src/Application/Actions/Admin/Api/Menus/Input/TranslationsInput.php`, `src/Domain/Services/MenuCopyService.php`, `frontend/src/admin/sections/menus/` (wherever translations are read or written)
- Test: `tests/Functional/{MenusApiTest,MenuSerializersTest,MenuCopyServiceTest}.php`, the Menus section's Vitest files

**Interfaces:**
- Consumes: Task 1's entity.
- Produces: the Menus payload's `translations` keyed by **language id** instead of ISO code; `MenuApiSupport::languages()` ordered by the new `position`; `LanguageSerializer` exposing the full `locale` as `code`.

- [ ] **Step 1: Write the failing test that is the point of this task** — `test_two_locales_sharing_an_iso_code_keep_separate_names`: create `pt_PT` and `pt_BR`, give one item a different name in each, and assert the payload carries both and that saving one does not touch the other. It fails today by collapsing them onto one key.
- [ ] **Step 2: Extend the existing Menus tests** to the new key shape: the payload's `translations` keys, `TranslationsInput` parsing a body keyed by language id (an unknown id → 422 on `fields.translations`), the default language's name still mandatory, and `MenuCopyService` copying by id.
- [ ] **Step 3: Run to verify failure.** **Step 4: Implement** across the six PHP files, then the Menus Vue section and its tests. **The branch must not be left with a working payload and a broken page** — this task is one unit for exactly that reason.
- [ ] **Step 5: Run `ddev exec vendor/bin/phpunit` and `cd frontend && npm test && npm run build`** → all green. **Step 6: Commit.**

---

### Task 5: GraphQL, the bill picker, and take-out

**Files:**
- Modify: `src/Application/GraphQl/Types/{LanguageType,MenuItemTranslationType,MenuSectionTranslationType}.php`, `src/Application/GraphQl/Types/AdminQueryType.php`, `src/Application/Actions/TakeOutApp/AcceptRequest.php`, `src/templates/orders_app/print_order_receipt.twig`, `public/assets/js/receipt-builder.js`
- Test: `tests/Functional/GraphQlMenuFieldsTest.php`

**Interfaces:**
- Consumes: Task 1's `position`/`isDefault`, Task 4's identity change.
- Produces: `LanguageType` exposing `{id, name, locale, isoCode, isActive, isDefault, position}`; `AdminQueryType`'s `languages` returning **active languages ordered by `position`**; the translation types exposing the language **id** and locale.

- [ ] **Step 1: Write the failing test** — the GraphQL `languages` field returns only active languages, in `position` order, and carries `isDefault`; and a translation's `language` resolves to the id rather than a two-letter code.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** the four PHP files, then `receipt-builder.js:49` matching on the language id and `print_order_receipt.twig:301` preselecting the default rather than `this.languages[0]`.
- [ ] **Step 4: Verify the receipt by hand** — `ddev exec curl` the GraphQL query the template sends and check the order and the flags; a jsdom test cannot reach this file. Record the response in the report.
- [ ] **Step 5: Run the whole PHP suite** → green. **Step 6: Commit.**

---

### Task 6: `LanguageApiSupport`, the serializers, and `GET /admin/api/languages`

**Files:**
- Create: `src/Application/Actions/Admin/Api/Languages/{LanguageApiSupport,ListLanguages}.php`, `src/Application/Serializers/LanguageRowSerializer.php`, `src/Application/Services/LanguageCatalog.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/LanguagesApiTest.php`

**Interfaces:**
- Produces: `LanguageCatalog::all(): array<array{code, locale, native, english}>` (the design's 22 entries) and `::find(string $code): ?array`; `LanguageApiSupport` with `languages()`, `strings()`, `em()`, `flush()` (clearing APCu), `progress(): array<int, array>` keyed by language id, `missingDefaultNames(Language $l): int`, `deletable(Language $l): bool`; `LanguageRowSerializer::toArray(Language $l, array $progress, int $missing, bool $deletable): array` → `{id, code, locale, nativeName, englishName, isActive, isDefault, position, deletable, missingDefaultNames, progress: {interface: {done, total}, items: {done, total}, sections: {done, total}}}`; `ListLanguages::payload(): array` → `{languages, catalog, summary: {total, active, defaultCode}}`.

- [ ] **Step 1: Write the failing tests.** The payload's key sets at every level; `progress.interface.total` is the count of **active** `po_strings` and `done` the translations that language holds; `items.total` counts **non-archived** menu items and `done` is a **join** against them, never a count of translation rows — `menu_item_translations` holds 861 rows against 857 items, so a count would exceed the total; the source language's interface progress is 100% with no column of its own; `missingDefaultNames` is the number of non-archived items with no name in that language; `deletable` is false as soon as any translation exists; the catalogue excludes languages already added; and **the whole payload costs a fixed number of queries** regardless of how many languages exist (`Tests\Support\QueryLog`).
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement**, following `src/Application/Actions/Admin/Api/Staff/StaffApiSupport.php` for shape. **Step 4: Register** `$group->get('/api/languages', ApiListLanguages::class);` with the `as Api…` alias convention. **Step 5: Run → PASS. Step 6: Commit.**

---

### Task 7: `POST`, `PUT`, `DELETE /admin/api/languages` and the default switch

**Files:**
- Create: `src/Application/Actions/Admin/Api/Languages/{CreateLanguage,UpdateLanguage,DeleteLanguage,SetDefaultLanguage,LanguageGuards}.php`, `.../Languages/Input/LanguageInput.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/LanguagesApiTest.php`

**Interfaces:**
- Consumes: Task 6's support and serializer.
- Produces: `LanguageInput::parse(array $body, bool $create): array{data, errors}`; `LanguageGuards::refuseOnSave(Language $l, array $data, LanguageApiSupport $s): ?string` and `refuseOnDelete(Language $l, LanguageApiSupport $s): ?string`. `POST` answers **201** `{languages}`; `PUT`, `DELETE` and the default switch answer 200 `{languages}`.

- [ ] **Step 1: Write the failing tests.** Create from a catalogue code writes that catalogue's locale (`de` → `de_DE`); create with a free `locale` accepts `^[a-z]{2}(_[A-Z]{2})?$` and 422s anything else; **`pt_BR` is accepted while `pt_PT` exists** (the owner asked for variants) but a duplicate **locale** is 422, as is a duplicate **name**; `name` outside 1–32 is 422 (the column is `varchar(32)`); `position` outside 0–999 is 422; present-but-wrong keys are 422 individually and write nothing.
- [ ] **Step 2: Write the failing guard tests.** 409 for deactivating, deleting or demoting the default; 409 for making a language default while `missingDefaultNames > 0`, the message carrying the count (**`en_EN` is at 30 today**); 409 for deleting a language holding any translation, naming which kind; and `999999` and `3000000000` both 404 on every endpoint.
- [ ] **Step 3: Write the failing switch test** — making B default leaves exactly one default, and **the two UPDATEs run as clear-then-set in one transaction**: assert it survives a partial unique index that cannot be deferred. A naive two-setters-one-flush implementation fails this with a 23505 depending on Doctrine's write order.
- [ ] **Step 4: Run to verify failure.** **Step 5: Implement**, modelling the guards on `Api/Staff/StaffGuards.php`. **Step 6: Register** the four routes, fixed sub-paths before `{id:[0-9]+}`. **Step 7: Run → PASS. Step 8: Commit.**

---

### Task 8: `GET` and `PUT /admin/api/strings`

**Files:**
- Create: `src/Application/Actions/Admin/Api/Strings/{ListStrings,SetTranslation}.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/StringsApiTest.php`

**Interfaces:**
- Consumes: Task 6's `LanguageApiSupport`.
- Produces: `ListStrings::payload(string $q, ?string $only, int $page): array` → `{strings, total, page, pages}` with `StringRow` as `{id, label, isActive, translations: {<languageId>: string}}`, 50 rows a page, inactive rows last; `SetTranslation` answers 200 `{string}`.

- [ ] **Step 1: Write the failing tests.** The default page returns the first 50 active rows with their translations keyed by language id; `only=untranslated` returns only rows missing a translation in **at least one active language**; `q` matches label and translation, case- and accent-insensitively; the source language never appears as a key; `PUT` with a translation stores it and returns the row; `PUT` with `''` **deletes the row** rather than storing an empty string; a `languageId` that is not an active language is 422; a translation over 2000 characters is 422; an out-of-range string id is 404; and listing costs a fixed number of queries whatever the page size.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement. Step 4: Register** both routes. **Step 5: Run → PASS. Step 6: Commit.**

---

### Task 9: The pure helpers and the Greek copy

**Files:**
- Create: `frontend/src/admin/sections/languages/languages.js`
- Modify: `frontend/src/admin/messages/el.js`
- Test: `frontend/src/admin/sections/languages/languages.test.js`

**Interfaces:**
- Produces: `progressText(progress)`, `progressTone(progress)` (`'good' | 'warn' | 'bad'` over the design's 100 / ≥70 / below thresholds), `summaryText(summary)`, `filterCatalog(catalog, q)`, `scopeRows(languages)` (the design's "what gets translated" grid, built from each row's own `progress`, with receipt wording marked not-yet-translatable), `sortLanguages(languages)` (by `position`, then id), `isSourceLanguage(language, sourceCode)`.

- [ ] **Step 1: Write the failing tests** — each helper with its real shapes, including a language at 0%, one at 100%, the source language, and a catalogue search that matches native name, English name and code.
- [ ] **Step 2: Run to verify failure.** `cd frontend && npm test`
- [ ] **Step 3: Implement** and add the `languages:` block to `messages/el.js`, including `toast: {added, saved, removed, defaultSet, translated}` matching the convention at `el.js` lines 193–275, and the copy for both tabs, the add dialog, the progress strings, the scope grid and every refusal the API can return.
- [ ] **Step 4: Run → PASS. Step 5: Commit.**

---

### Task 10: `useLanguages.js`

**Files:**
- Create: `frontend/src/admin/sections/languages/useLanguages.js`
- Test: `frontend/src/admin/sections/languages/useLanguages.test.js`

**Interfaces:**
- Consumes: `lib/{api,i18n,toast,urlState}.js`, `lib/errors.js`, `languages.js`.
- Produces: `useLanguages(props)` returning `{tab, q, only, page, languages, catalog, summary, strings, total, pages, busy, addLanguage(code|locale+name), saveLanguage(form), setDefault(id), removeLanguage(id), setTranslation(stringId, languageId, text), moveLanguage(id, direction), loadStrings(), pending}`. `pending` is a reactive list of `"<stringId>:<languageId>"` keys, added before each `setTranslation` and removed in a `finally` — the shape sub-project 5's permission matrix settled on, kept in the composable here because it owns the call. Every write resolves `{ok: true}` or `{ok: false, fields, message}` and never throws; only unexpected failures toast. `loadStrings()` is the **one** place that refetches, because paging and filtering cannot be patched locally — it carries a sequence token so a slow page cannot land over a newer one.

- [ ] **Step 1: Write the failing tests** (only `api` mocked): adding a language appends it and patches the catalogue from the answer; `setDefault` replaces the whole list from the answer, so exactly one row is default; a 409 resolves `{ok: false, message}` without toasting; `removeLanguage` drops the row; `setTranslation` patches that one cell and leaves its neighbours alone; `''` clears the cell; changing the filter or the page refetches once and an older response that arrives late is **discarded**; and the URL carries `tab`, `q`, `only` and `page`.
- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** on the `useSupplies` pattern. **Step 4: Run → PASS. Step 5: Commit.**

---

### Task 11: `LanguageList.vue`, `AddLanguage.vue`, `ScopeTable.vue`

**Files:**
- Create: those three under `frontend/src/admin/sections/languages/`
- Modify: `frontend/src/admin/styles/components.css`
- Test: one Vitest file each

**Interfaces:**
- Produces: `LanguageList` props `{languages, sourceCode, busy}`, emits `save(form)`, `default(id)`, `remove(id)`, `move({id, direction})` — the page turns the last into `moveLanguage(id, direction)`. `AddLanguage` props `{catalog, busy, open}`, emits `add(payload)`, `close`. `ScopeTable` props `{languages}` — each row carries its own `progress`.

- [ ] **Step 1: Read `design/05-back-office/BOLanguages.dc.html`** before writing markup — it is the binding layout for the row, the progress bar, the scope grid and the add dialog.
- [ ] **Step 2: Write the failing `LanguageList` tests** — a row shows native and English names, the code, the progress bar with its text and tone, the default radio, the active switch and the reorder arrows; the **default row's** radio is checked and its switch and × are absent; a row whose `deletable` is false shows no ×; a row with `missingDefaultNames > 0` shows the warning **before** the radio is clicked, with the count; the source language shows 100% interface progress; clicking the radio emits `default` once with the id.
- [ ] **Step 3: Write the failing `AddLanguage` and `ScopeTable` tests** — the picker lists the catalogue minus what is added, searches over all three fields, offers the free-code escape, and emits `add` once; the scope grid renders one row per surface and one chip per active language, with receipt wording marked not-yet-translatable.
- [ ] **Step 4: Run to verify failure. Step 5: Implement**, reusing `BoSwitch`, `BoChip`, `BoField`, `BoConfirmInline`, `BoReorder`, `BoEmpty` and the existing `bo-progress`, `bo-table--*` rules; new rules go in `components.css` with the `bo-` prefix. **Step 6: Run → PASS. Step 7: Commit.**

---

### Task 12: `StringEditor.vue`

**Files:**
- Create: `frontend/src/admin/sections/languages/StringEditor.vue`
- Modify: `frontend/src/admin/styles/components.css`
- Test: `frontend/src/admin/sections/languages/StringEditor.test.js`

**Interfaces:**
- Produces: props `{strings, languages, sourceCode, total, page, pages, q, only, busy, pending}`, emits `translate({stringId, languageId, text})`, `update:q`, `update:only`, `update:page`. `pending` is a list of `"<stringId>:<languageId>"` keys, the shape sub-project 5's matrix settled on.

- [ ] **Step 1: Write the failing tests** — one row per string with the label on the left and one input per **non-source** active language; typing and blurring emits `translate` once with the trimmed text; blurring an unchanged value emits nothing; a pending cell shows as working, is `aria-disabled` but not `disabled`, and ignores input; a field error renders against that cell alone; an inactive string renders muted with its translations intact and a note that nothing uses it; the filter and search emit their updates; an empty result renders the empty state; and the paging controls emit `update:page` with the right page.
- [ ] **Step 2: Run to verify failure. Step 3: Implement. Step 4: Run → PASS. Step 5: Commit.**

---

### Task 13: `LanguagesApp.vue`, the entry point, the page action

**Files:**
- Create: `frontend/src/admin/sections/languages/{LanguagesApp.vue,main.js}`, `migrations/add_api_permissions_for_languages.php`
- Modify: `src/Application/Actions/Admin/Languages.php`, `app/routes.php`
- Test: `frontend/src/admin/sections/languages/LanguagesApp.test.js`, `tests/Functional/LanguagesPageTest.php`

**Interfaces:**
- Consumes: Tasks 6–12.
- Produces: `/admin/languages?tab=languages|texts&q=&only=&page=` rendering `admin/bo_skeleton.twig` with `section: 'languages'`, `pageTitle: 'Γλώσσες'`, `activeNavLink: 'languages'`, `props: {data, strings, sourceCode}`.

- [ ] **Step 1: Stub `main.js` and build**, so the Vite manifest resolves the entry before the page test asserts its filename. **Step 2: Write and run the permissions migration** (copy `add_api_permissions_for_staff.php`); it inserts nothing on this install, where no `/admin/*` page row exists, and must say so.
- [ ] **Step 3: Write the failing page test** — renders `bo-app`, the Greek title, the `assets/sections/languages-*.js` script, `data-props` keys `['data','strings','sourceCode']`, `data` keys `['languages','catalog','summary']`; `?tab=texts` is reflected; `?page=` out of range clamps to the last page; a junk `page` falls back to 1 **without reaching a query**.
- [ ] **Step 4: Run to verify failure. Step 5: Implement** the page action and register `$group->get('/languages', Languages::class);`.
- [ ] **Step 6: Write the failing mount tests** (`api` mocked only) — the header renders the summary and the add button; both tabs mount only while on screen; adding a language appends a row; clicking a default radio with `missingDefaultNames > 0` shows the 409 in place; switching to Κείμενα loads the first page; typing a translation patches that cell; a 422 renders against its cell. Pass a **new `fieldErrors` object on every failure** and clear any refusal between two identical ones — the drawer contract sub-project 5 established the hard way.
- [ ] **Step 7: Run to verify failure. Step 8: Implement** `LanguagesApp.vue` and the real `main.js`, overwriting the stub rather than adding a second entry.
- [ ] **Step 9: Run `npm test && npm run build`, then the page test. Step 10: Commit.**

---

### Task 14: Retire the legacy screen

**Files:**
- Modify: `app/routes.php`, `tests/Functional/AdminRoutesTest.php`, `CLAUDE.md`
- Delete: `src/Application/Actions/Admin/ToggleLanguage.php`, `src/templates/admin/languages.twig`

- [ ] **Step 1: Extend the failing route test** — `GET /admin/languages/toggle` is gone; `GET /admin/languages` and the six `/admin/api/{languages,strings}` routes are present with their exact verbs. Prove the absence assertion can fail by checking it against the route still being registered.
- [ ] **Step 2: Run to verify failure. Step 3:** remove the route and its `use` line, `git rm` the action and the template, then grep `src app tests frontend/src` for `ToggleLanguage` and `languages/toggle` — expect only the test's own list. **Keep every `use` line for `Api\{Languages,Strings}\*` and `Admin\Languages`.**
- [ ] **Step 4: CLAUDE.md**, staged with `git add -p`: a Languages bullet after the Staff one ("Languages page: `/admin/languages?tab=&q=&only=&page=` is the Vue section `frontend/src/admin/sections/languages/`; a language's identity is its row, not its two-letter code, so variants like `pt_PT`/`pt_BR` are separate languages; interface strings live in `po_strings` and resolve through `Application\Services\Translator`, falling back to the label, which is the Greek source text; `|_` takes a literal only."), and the three new migrations in run order.
- [ ] **Step 5: Run** `cd frontend && npm test && npm run build && cd .. && ddev exec vendor/bin/phpunit`, then `ddev exec curl -s -o /dev/null -w '%{http_code}\n' http://localhost/admin/languages/toggle` → 404. **Step 6: Commit.**

---

## Deploy order (after merge)

0. **Note added after Task 2's review:** once the sync populates the store, the `po_strings` and
   `po_string_translations` tables become a hard dependency of all eight admin templates — including
   `bo_shell.twig`, which every back-office page includes. A `|_` render now lets a DBAL failure escape
   into template rendering, which is deliberate: catching it and returning an empty catalogue would turn a
   misconfigured deploy into silently untranslated pages. Every one of those sites already sits behind
   database-dependent admin auth, and `print_order_receipt.twig` contains no `|_`, so the practical
   exposure is nil — but a deploy that migrates the app before the database is reachable now fails louder
   than it used to.
1. Pull, then run the three migrations in order: `add_language_default_position_and_translation_keys.php` (the `Language` entity maps the new columns, so every page that loads a language fails until it has run), `sync_po_strings.php`, `add_api_permissions_for_languages.php`.
2. `cd frontend && npm ci && npm run build`; `composer install`.
3. Check the waiter's bill picker: it should now list only active languages, in the back office's order, opening on the default.

## Manual checklist (owner, at 1280px and 390px)

- [ ] `/admin/languages` lists Ελληνικά and English with real progress figures, and Κείμενα shows no Greek column. Ελληνικά's **interface** figure reads 69/69 — look at the row's parts text or its scope chip, not the bar: the bar is the combined figure over interface + items + sections, so Greek reads under 100% if any in-use item lacks a Greek name, which is §1.6 working correctly.
- [ ] Click the default radio on English: it refuses, and says 30 menu items have no English name.
- [ ] Add German from the catalogue; it appears with 0% progress and 69 interface strings to translate.
- [ ] Translate three strings in Κείμενα, reload, and confirm they stuck; clear one and confirm it empties.
- [ ] Open an admin page whose text came from one of those three strings and confirm it still renders Greek — the default is still Ελληνικά, so the translation is stored but not shown.
- [ ] Add `pt_PT` and `pt_BR` — the second goes through the add dialog's free-code form — give one menu item a different name in each in Menus, and confirm both survive a save. Give them **different** native names: `languages.name` is unique, so reusing one refuses under Όνομα, which looks like a refusal of the variant and is not.
- [ ] Reorder the languages, then open the waiter's receipt screen and confirm the picker's order and that it opens on Ελληνικά.
- [ ] Deactivate German and confirm it disappears from that picker.
- [ ] A language that holds translations shows **no ×** at all — an em dash, with a hover note saying why (§0.2: delete is refused for anything holding a translation, so the screen never offers the button). There is no refusal to read here, which is the point. Then delete a freshly added one: allowed.
- [ ] 390px: every language row shows its name, code, default radio, switch and progress without clipping, and the Κείμενα editor **wraps** each row — the label on its own line above the inputs — rather than hiding a language column. (Neither table stacks into cards; the Γλώσσες row stays a row.)

---

## Follow-ups left out of this branch

Each of these was found during execution or in the final reviews, judged against the branch's scope, and
deliberately not taken. None blocks the merge.

1. **Two successful language writes can still leave the screen on the newest *sent* payload rather than the one
   the server took last.** The write token drops an answer only once a newer one has landed, which fixes the case
   where the newer write is refused. Where both succeed, the screen is right only because `public/index.php` calls
   `session_start()` and never closes it, so PHP's file-based session lock serialises same-browser writes — and the
   lock guarantees serialisation, not that the server acquires it in the browser's send order. Closing it properly
   means re-reading once nothing is in flight, which costs a GET on every arrow-key walk of the default column and
   makes the two mechanisms mutually untestable through the end state. Reachable only by two concurrent writes over
   one connection being picked up by two FPM workers out of order.
2. **`summary.defaultCode` is named for a code and holds a locale.** It had to become the locale, because `pt_PT`
   and `pt_BR` share a two-letter code and §1.7 makes the row the identity. Renaming it to `defaultLocale` is three
   call sites plus tests; left alone rather than taking a cross-cutting rename at the end of a branch.
3. **The entity translation accessors key on the two-letter code while request bodies key on the row id.**
   `getTranslation('el')`-style calls alias two rows that share an ISO code, so `pt_PT` beside `pt_BR` would read
   one another's names through that path. Every call site in the app passes a literal today, and the API, the
   serializers, `TranslationsInput`, `MenuCopyService` and the receipt builder all key on the id — so this is a
   pre-existing limitation of those accessors rather than something this branch introduced, and it is wider than
   this branch.
4. **A newly added language is active immediately and therefore pickable at the till before it has any item
   names.** Ruled deliberately (§Κείμενα only renders inputs for active languages, so a language added inactive
   could not be translated at all). `receipt-builder.js` alerts rather than crashing, and the manual checklist
   covers deactivating — but nothing on the screen warns that a half-translated language can be picked for a bill.
   Belongs with the guest-facing sub-project, which owns the fallback rule.
5. **`nextPosition()` saturates at 999**, so once any row sits there every later create lands on 999 too. Harmless:
   `sortLanguages` tie-breaks on id and the reorder swap opens a gap on a collision. Needs 1000 languages or a
   hand-edited row.
6. **`migrations/add_api_permissions_for_languages.php`'s insert branch has no automated test**, consistent with
   all five shipped sections. Exercised by hand against a temporary `/admin/languages` row, inserts and rollback
   confirmed.
7. **`Menus.php`'s `PRINT_URL` carries a dead `lang=el`.** `PrintMenu` passes a `lang` template variable that no
   `print_*.twig` reads — the only `lang` in them is a hard-coded `<html lang="en">` — so it selects nothing. Worth
   deleting whenever that legacy print page is next touched, so it stops looking load-bearing.
8. **`useStaff.js` keeps 403 in its silent set.** This branch took 403 out of the Languages composable's, because a
   forbidden action is not a field error and its likeliest cause is an unrun permissions migration. Staff has the
   same silent 403; not widened into this branch.
9. **A refusal that arrives for a cell whose row survived but whose text did not** is rendered beside the cell
   rather than toasted, which is correct — but `StringEditor`'s draft reconcile is what decides whether the text
   survived, and the page asks it indirectly through `stringRows` and `columns`. If that reconcile ever changes,
   the page's `cellOnScreen` check has to change with it.
