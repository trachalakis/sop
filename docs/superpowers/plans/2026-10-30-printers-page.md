# Printers page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build `/admin/printers` — a printer list with honest health, a working test page and Try again, and a category→printer matrix that agrees with the Menus page.

**Architecture:** A Vue section on the existing `bo_skeleton.twig` over a new `/admin/api/printers` and `/admin/api/printer-routes`, reading health only through `Domain\Services\PrinterHealth`. Category routing is owned by one new service that writes both routing tables, and the Menus page's section writer is changed to call it so the two screens cannot disagree. A new `role` column is additive and never writes the two legacy booleans.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI 7, Doctrine ORM 3, PostgreSQL 17, PHPUnit 11; Vue 3.5 `<script setup>`, Vite 6, Vitest 3 + `@vue/test-utils`.

**Spec:** `docs/superpowers/specs/2026-10-30-printers-page-design.md`

## Global Constraints

- **`role` never writes `is_receipt_printer` or `is_utility_printer`** (spec §1.1). A test asserts a role change leaves both untouched.
- **The invariant `role = bill` iff `is_receipt_printer`** holds in both directions, and the drawer sets `bill` by editing `is_receipt_printer` itself.
- **Health comes only from `Domain\Services\PrinterHealth`** — `of()`, `lastContact()`, `isStranded()`. No second definition of `seen`, `stranded` or a severity ranking anywhere (spec §0.3).
- **Four health states everywhere**, including the page header. Never "online / offline" (spec §1.2).
- **Every printer and routing write calls `apcu_clear_cache()`**, as `MenuApiSupport::flush()` does. The waiter apps read `/admin/graph-ql?useCachedResults=true` with a 43,200 s TTL (spec §1.8).
- **A device-supplied or owner-supplied printer name is validated by `Domain\Services\PrinterName::isAddressable()`** as well as length 64 and uniqueness.
- Error bodies are `{"error":{"code","message","fields"?}}`; codes `validation` 422, `not_found` 404, `conflict` 409, `bad_request` 400. Writes require `X-Requested-With: XMLHttpRequest`.
- Greek user-visible strings, through `|_` with a **literal** operand only.
- **Never alter the database schema outside the two migration scripts in Tasks 1 and 4**; never run a migration without `--dry-run` first; never write to the database outside the rolled-back transaction `tests/Support/DatabaseTestCase.php` provides. The install's `printers` and `print_jobs` rows are live data — read them, never modify them. Seed printers under `label-<8 hex>` names, as `SdpQueueTest` does.
- Fixtures: a raw `now() - interval` carries microseconds and Doctrine's `datetimetz` cannot hydrate them — use `date_trunc('second', …)`.

## Review Focus

1. **A printer with a blank or `0.0.0.0` address.** `CreatePrinter` hard-codes `'0.0.0.0'` and the column is NOT NULL while the entity types it `?string`. The card must render a Connection line that does not read as an address, and validation must decide whether blank is allowed. → Task 5.
2. **A `cloud_prnt` printer, which has no address at all** (0 rows today, but `printer_type` permits it). Address validation must not be unconditional. → Task 5.
3. **A section whose every item is archived.** It has items, so it is not the "no items" state, but the write set is empty — the cell must not render as a control that does nothing when clicked. → Task 7.
4. **A device polling while a rename rewrites `print_jobs.printer`.** The rename's `UPDATE` and the queue's compare-and-set claim touch the same rows. → Task 5.
5. **`is_receipt_printer` changed from outside this page** (the legacy queue pages and the shopping-lists app still exist), leaving `role` and the boolean disagreeing. → Task 1.

---

## Task 1: `role`, as a label that writes nothing else

**Files:**
- Create: `src/Domain/Enums/PrinterRole.php`, `migrations/add_printer_role.php`
- Modify: `src/Domain/Entities/Printer.php`
- Test: `tests/Unit/PrinterRoleTest.php`, `tests/Functional/PrinterRoleColumnTest.php`, and `tests/Functional/PrinterRoleMigrationTest.php` *(added during execution: the mutation Step 6 requires — dropping the migration's `UPDATE` — has nothing to kill otherwise, because the script commits on its own connection and cannot run inside the harness's rolled-back transaction. It runs a comment-stripped copy against a session-local `TEMPORARY` table in a child process.)*

**Interfaces:**
- Produces: `Domain\Enums\PrinterRole` with cases `kitchen`, `bar`, `bill` (string values the same); `PrinterRole::forPrinter(Printer): PrinterRole`; `Printer::getRole(): PrinterRole`, `Printer::setRole(PrinterRole): void`.

- [ ] **Step 1: Write the failing unit tests** in `tests/Unit/PrinterRoleTest.php`:

```php
public function test_a_receipt_printer_is_the_bill_role(): void          // is_receipt_printer true  -> bill
public function test_a_utility_printer_is_not_the_bill_role(): void      // (f,t) -> kitchen, NOT bill
public function test_a_plain_printer_is_the_kitchen_role(): void         // (f,f) -> kitchen
public function test_setting_a_role_leaves_both_legacy_booleans_untouched(): void   // all three roles, both booleans before == after
public function test_the_bill_role_and_the_receipt_boolean_agree_in_both_directions(): void
```
The fourth is the Global Constraint and the reason this column exists at all; the fifth is Review Focus 5 — `forPrinter()` reads the boolean, so a printer whose boolean was changed elsewhere reports `bill` regardless of the stored `role`.

- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit tests/Unit/PrinterRoleTest.php`

- [ ] **Step 3: Write `src/Domain/Enums/PrinterRole.php`** — a backed string enum with the three cases, plus `public static function forPrinter(Printer $printer): self`, which **delegates to `Printer::getRole()`**. *Amended during execution (Ruling 9): the getter itself enforces the invariant — `bill` when `getIsReceiptPrinter()`, and a stored `bill` demoted to `kitchen` otherwise. This draft said "otherwise the stored role", which would have returned `bill` for a non-receipt printer and broken the converse half of the constraint that Step 1's fifth test is named for. Putting it in the getter also makes the illegal state unreachable through the entity's API, rather than a rule the six later tasks have to remember.* The docblock states why it never writes the booleans, naming the shopping-lists app (`ShoppingListsApp\UpdateShoppingList.php:57-58`) as the reader that a write would break.

- [ ] **Step 4: Map the column on `Printer`** — `#[ORM\Column(name: 'role', type: 'string', length: 16, enumType: PrinterRole::class)]`, with `getRole()`/`setRole()`. **Do not** touch `setHasReceiptPrinter()` in this task; Task 5 removes its caller.

- [ ] **Step 5: Write `migrations/add_printer_role.php`** following `migrations/add_print_job_failed_at.php` exactly — `migrations/lib/migration_bootstrap.php`, `--dry-run`, idempotent via `ADD COLUMN IF NOT EXISTS`, printing the mapping it will apply as a count per resulting role. `role varchar(16) NOT NULL DEFAULT 'kitchen'`, then `UPDATE printers SET role = 'bill' WHERE is_receipt_printer`. Expected on this install: 2 `bill` (`Receipts`, `Test`), 2 `kitchen` (`Bar`, `Pass`).

- [ ] **Step 6: Rehearse, then apply.** `ddev exec php migrations/add_printer_role.php --dry-run`, read the counts, then run it for real, then run it **again** to confirm the second run reports adding nothing.

- [ ] **Step 7: Write `tests/Functional/PrinterRoleColumnTest.php`** — a seeded printer round-trips each role through the database, and the column is NOT NULL with the documented default.

- [ ] **Step 8: Run the whole suite, then commit.**

```bash
git add src/Domain/Enums/PrinterRole.php src/Domain/Entities/Printer.php migrations/add_printer_role.php tests/Unit/PrinterRoleTest.php tests/Functional/PrinterRoleColumnTest.php
git commit -m "feat(printers): a role label that never writes the legacy booleans"
```

---

## Task 2: `CategoryRouting`, the one owner of category→printer routing

This is the task a reviewer should be hardest on: it changes a merged sub-project's write path, and it is the reason the matrix can exist at all.

**Files:**
- Create: `src/Domain/Services/CategoryRouting.php`
- Modify: `src/Application/Actions/Admin/Api/Sections/SectionWriter.php:30-38`, `src/Application/Actions/Admin/Api/Menus/MenuApiSupport.php:58-72`
- Test: `tests/Functional/CategoryRoutingTest.php`

**Interfaces:**
- Consumes: Task 1's `PrinterRole`.
- Produces: `CategoryRouting::setForSection(MenuSection $section, Printer[] $printers): array` returning `['items' => int, 'archivedSkipped' => int]`; `CategoryRouting::stateFor(MenuSection $section, Printer $printer): string` returning `all|some|none|empty`; `CategoryRouting::printersForSection(MenuSection $section): Printer[]`.

**A hole the plan's self-review found, and the rule that closes it.** `setForSection()` replaces an item's printer set, and the matrix shows only **active non-`bill`** printers — so a naive replace would silently drop the one live route to `Receipts` (a `bill` printer) the moment the owner touched that item's section, and every route to an inactive printer with it. The spec says those routes are "left alone"; replacing the whole set is not leaving them alone. **So `setForSection()` governs only the printers the matrix shows, and preserves every other printer already on the item.** The rule is: new set = `$printers` ∪ (item's existing printers that are `bill` or inactive).

- [ ] **Step 1: Write the failing tests.** Fixtures must not coincide — one section with *all* its items routed, one with *some*, one with *none*, one with **no items**, and one whose items are **all archived** (Review Focus 3), in the same fixture:

```php
public function test_the_four_cell_states_are_distinguished(): void          // all / some / none / empty
public function test_a_section_whose_items_are_all_archived_reports_empty(): void
public function test_setting_a_section_routes_every_non_archived_item(): void
public function test_setting_a_section_leaves_an_archived_item_unrouted(): void
public function test_setting_a_section_leaves_another_section_on_the_same_printer_untouched(): void
public function test_both_routing_tables_agree_after_a_write(): void          // menu_items_printers AND menu_sections_printers
public function test_the_section_writer_goes_through_the_service(): void      // writing via SectionWriter also routes the items
public function test_an_item_routed_to_a_utility_printer_can_be_saved(): void // spec 1.6, the 285
public function test_a_write_preserves_a_route_to_a_bill_printer(): void      // the hole above
public function test_a_write_preserves_a_route_to_an_inactive_printer(): void
```
The sixth and seventh are the two-editors fix; without the seventh, the Menus page silently keeps writing only the section table.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement `CategoryRouting`.** `setForSection()` sets the printer set on every non-archived item of the section **and** on the section itself, in one transaction, then flushes and clears APCu. **It governs only the matrix's printers:** the new set is `$printers` plus any printer already on that item that is `bill` or inactive, per the Interfaces block. `stateFor()` returns `empty` when the section has no non-archived items, else `all`/`some`/`none` by counting. Section item lookup goes through `MenuItemsRepository`, not a raw query.

- [ ] **Step 4: Route `SectionWriter::apply()` through it.** Replace the `$section->setPrinters(...)` call at `:37` with `CategoryRouting::setForSection()`. Keep the existing `printerIds` validation and its `Άγνωστος εκτυπωτής` message verbatim.

- [ ] **Step 5: Remove the utility-printer filter** from `MenuApiSupport::activePrinters()` (`:61`) and `printersFor()` (`:70`) — drop `'isUtilityPrinter' => false` from both `findBy` calls. This is what unblocks the 285 items routed to `Pass`; with `role` there is no basis left for the exclusion.

- [ ] **Step 6: Run to verify PASS**, then the whole suite — `SectionWriter` and `MenuApiSupport` are covered by the merged Menus tests and this step is where a regression there shows up.

- [ ] **Step 7: Commit.**

```bash
git add src/Domain/Services/CategoryRouting.php src/Application/Actions/Admin/Api/Sections/SectionWriter.php src/Application/Actions/Admin/Api/Menus/MenuApiSupport.php tests/Functional/CategoryRoutingTest.php
git commit -m "feat(printers): one service owns category routing, and both screens call it"
```

---

## Task 3: Requeue, and the rule for which failures can be retried

**Files:**
- Modify: `src/Domain/Entities/PrintJob.php`, `src/Application/Actions/Admin/UpdatePrintJob.php:30`
- Test: `tests/Unit/PrintJobRequeueTest.php`, `tests/Functional/UpdatePrintJobTest.php`

**Interfaces:**
- Produces: `PrintJob::requeue(): void`; `PrintJob::isRetryable(DateTimeImmutable $now): bool`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_requeue_resets_attempts_last_attempted_at_error_and_failed_at(): void
public function test_a_failure_within_the_stranding_bound_is_retryable(): void      // 47h
public function test_a_failure_older_than_the_stranding_bound_is_not(): void        // 49h — the live 37
public function test_a_pending_job_is_not_retryable(): void
```
Then, in `tests/Functional/UpdatePrintJobTest.php`, the assertion that would have caught the existing bug — **"still pending after a poll"**, not "pending":

```php
public function test_a_requeued_job_survives_the_next_poll(): void
```
It must seed a job younger than 48 hours, or `nextFor()`'s age bound fails it and the test passes for the wrong reason (spec §1.7).

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement `requeue()` and `isRetryable()` on `PrintJob`**, beside `markFailed()`, so the status and all four fields move together. `isRetryable()` is `status === failed && createdAt >= $now - PrinterHealth::STRANDED_AFTER_SECONDS`.

- [ ] **Step 4: Fix `UpdatePrintJob`** to call `requeue()` when the submitted status is `pending`, instead of setting the status alone.

- [ ] **Step 5: Run to verify PASS, then the whole suite. Commit.**

```bash
git add src/Domain/Entities/PrintJob.php src/Application/Actions/Admin/UpdatePrintJob.php tests/Unit/PrintJobRequeueTest.php tests/Functional/UpdatePrintJobTest.php
git commit -m "fix(printers): requeue resets what the retry ceiling rests on"
```

---

## Task 4: The read path, end to end

**Files:**
- Create: `src/Application/Serializers/PrinterSerializer.php`, `src/Application/Actions/Admin/Api/Printers/PrinterApiSupport.php`, `src/Application/Actions/Admin/Api/Printers/ListPrinters.php`, `src/Application/Actions/Admin/Printers.php`, `src/templates/admin/printers.twig`, `migrations/add_api_permissions_for_printers.php`
- Modify: `app/routes.php`, `app/dependencies.php`, `src/templates/admin/partials/bo_shell.twig`
- Test: `tests/Functional/PrintersApiTest.php`

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces: `GET /admin/api/printers` → `{"printers":[…]}`, each printer `{id, name, role, health, lastSeenAt, lastStatus, lastError, isActive, printerType, printerAddress, routeNames, queued:{pending,failed,retryable}}`. `PrinterApiSupport::flush()` (flush + `apcu_clear_cache()`), `::printerOr404(string $id)`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_four_health_states_are_published(): void          // seen / notSeen / neverSeen / inactive, four seeded printers
public function test_never_seen_is_distinct_from_not_seen(): void          // the distinction the design file lacks
public function test_a_bill_printer_publishes_its_role_as_bill(): void
public function test_the_queue_counts_separate_retryable_from_stranded_failures(): void
public function test_the_list_is_ordered_by_name(): void
```
The second is the point of the whole status column — a fixture with one unhealthy printer cannot tell the two apart.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Write `PrinterSerializer`.** `health` is `PrinterHealth::of($printer, $now)`; `lastSeenAt` is `PrinterHealth::lastContact($printer)` formatted `Y-m-d H:i:s`; `routeNames` are the section names routed to this printer via `CategoryRouting`, or the fixed Greek "Λογαριασμοί, αποδείξεις, παραστατικά" for a `bill` printer; `queued` counts come from `PrintJobsRepository`. `PrinterRefSerializer` already exists for the id+name shape and is left alone.

- [ ] **Step 4: Write `ListPrinters`, `PrinterApiSupport`, the `Admin\Printers` page action and `printers.twig`**, following the Reports section: the twig renders `admin/bo_skeleton.twig` with `section: 'printers'`, `pageTitle`, `activeNavLink: 'printers'` and `props` carrying the `GET /admin/api/printers` payload so the page has data on first paint.

- [ ] **Step 5: Register the routes and the DI binding.** `GET /admin/printers` **replaces** the legacy list action in place — nothing redirects (spec §1.8). Leave `/admin/printers/create|update|delete` registered for now; Task 5 retires them.

- [ ] **Step 6: Add the sidebar link** to `bo_shell.twig`, label `'Εκτυπωτές'|_`, between Staff and Reports as the design file orders them.

- [ ] **Step 7: Write `migrations/add_api_permissions_for_printers.php`**, copying `migrations/add_api_permissions_for_reports.php`. It grants `/admin/api/printers`, `/admin/api/printer-routes` and `/admin/printers` to the roles allowed on `/admin/printers` — **which on this install is nobody, because no such row exists.** It must insert the rows with no roles and **say so in its output**, exactly as the Reports migration does, so a fresh run does not look broken.

- [ ] **Step 8: Rehearse with `--dry-run`, apply, run again to confirm idempotence.**

- [ ] **Step 9: Run the whole suite. Commit.**

---

## Task 5: Create, update, delete — and the rename guard

**Files:**
- Create: `src/Application/Actions/Admin/Api/Printers/{CreatePrinter,UpdatePrinter,DeletePrinter,PrinterInput}.php`
- Modify: `app/routes.php`, `src/Domain/Entities/Printer.php` (delete `setHasReceiptPrinter()`), `src/Domain/Repositories/PrintJobsRepository.php`
- Test: `tests/Functional/PrintersWriteApiTest.php`

**Interfaces:**
- Consumes: Task 4's `PrinterApiSupport`, `Domain\Services\PrinterName::isAddressable()`.
- Produces: `POST /admin/api/printers`, `PUT|DELETE /admin/api/printers/{id:[0-9]+}`; `PrintJobsRepository::renamePrinter(string $old, string $new): int`, `::countFor(string $printer): array`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_a_printer_can_be_created_without_the_dynamic_property_crash(): void
public function test_a_duplicate_name_is_409_not_a_500(): void
public function test_a_name_failing_is_addressable_is_422(): void              // NUL, bad encoding, empty
public function test_a_name_longer_than_64_is_422(): void
public function test_a_rename_moves_the_printers_queued_jobs(): void
public function test_a_rename_leaves_another_printers_identically_staged_jobs_alone(): void
public function test_a_delete_is_refused_while_jobs_exist(): void              // 409, with the count
public function test_a_delete_clears_menu_items_printers(): void               // count the table, not the printer's absence
public function test_a_blank_address_is_accepted_for_cloud_prnt_and_refused_for_sdp(): void   // Review Focus 1 and 2
public function test_a_role_change_leaves_both_legacy_booleans_untouched(): void
public function test_every_write_clears_the_apcu_cache(): void
public function test_a_rename_matches_the_old_name_exactly(): void            // Review Focus 4
```
The last one is the concurrency guard made testable: `renamePrinter()` must match the old name **exactly**, so a
prefix, a trailing space or a NUL-truncated variant cannot sweep another printer's jobs into the rename. Seed
jobs for `label-x`, `label-x2` and `label-x\0junk` and assert only the first moves. The interleaving itself is
argued in the docblock (the queue claims by `id`, not by name), because a race is not a thing a test can pin.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Write `PrinterInput`** — validation in one place: name (required, ≤64, `isAddressable`, unique → 409), `role` (one of the enum's cases), `isActive`, `printerType` (one of `server_direct_print`, `cloud_prnt`), `printerAddress` (**required for `server_direct_print`, optional for `cloud_prnt`** — Review Focus 2; never `'0.0.0.0'` as a silent default). Setting `role = bill` sets `is_receipt_printer` and nothing else; leaving it sets neither boolean.

- [ ] **Step 4: Write the three actions.** `UpdatePrinter` performs the rename inside one transaction with `renamePrinter()`, and the response carries `movedJobs` so the drawer can report it. `DeletePrinter` returns 409 with `{pending, failed}` while either is non-zero, and otherwise clears `menu_items_printers` for that printer in the same transaction before removing it.

- [ ] **Step 5: Implement `renamePrinter()`** as a single `UPDATE print_jobs SET printer = :new WHERE printer = :old` through the DBAL connection, returning the row count. Review Focus 4: the queue's claim is a conditional `UPDATE` on `id`, so the two cannot interleave destructively — assert in the docblock *why*, since a reviewer will ask.

- [ ] **Step 6: Retire the legacy write routes and delete `setHasReceiptPrinter()`.** `/admin/printers/create|update|delete` must not resolve for **any** verb, so a bookmarked form cannot reach an action. Add the route assertions to `tests/Functional/AdminRoutesTest.php` in the style of the staff and languages entries already there.

- [ ] **Step 7: Run the whole suite. Commit.**

---

## Task 6: Test page, Try again, Discard

**Files:**
- Create: `src/Application/Actions/Admin/Api/Printers/{TestPrinter,RetryJobs,DiscardJobs}.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/PrinterTestPageTest.php`

**Interfaces:**
- Consumes: Task 3's `PrintJob::requeue()`/`isRetryable()`, Task 4's `PrinterApiSupport`.
- Produces: `POST /admin/api/printers/{id}/test` (body `{xml}`), `POST /admin/api/printers/{id}/retry`, `POST /admin/api/printers/{id}/discard`; each returns the printer's refreshed `queued` counts.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_a_test_page_is_queued_for_the_printer_by_id(): void
public function test_a_test_page_for_a_never_polling_printer_stays_pending(): void   // and the response says queued, not sent
public function test_a_test_page_names_the_printer_from_the_id_not_the_body(): void  // a body-supplied printer name is ignored
public function test_retry_requeues_only_retryable_failures(): void                  // one 47h and one 49h job: exactly one moves
public function test_retry_reports_how_many_it_requeued(): void
public function test_discard_deletes_only_the_stranded_failures(): void
```
The fourth is the whole of spec §1.7 — a fixture with only recent failures cannot tell the rule from "retry everything".

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement the three actions.** The printer is always resolved by **id**; `TestPrinter` takes the ePOS XML the browser composed with the production composer (spec §1.3) and enqueues one `PrintJob` for that printer's name. The XML is length-capped and stored as-is; the action never parses it.

- [ ] **Step 4: Run to verify PASS, then the whole suite. Commit.**

---

## Task 7: The routing matrix API

**Files:**
- Create: `src/Application/Actions/Admin/Api/PrinterRoutes/{ListRoutes,UpdateRoute,ApplyToAllMenus}.php`
- Modify: `app/routes.php`
- Test: `tests/Functional/PrinterRoutesApiTest.php`

**Interfaces:**
- Consumes: Task 2's `CategoryRouting`.
- Produces: `GET /admin/api/printer-routes?menu=` → `{menus:[{id,name}], printers:[{id,name,health}], rows:[{sectionId,name,cells:[{printerId,state}]}]}`; `PUT /admin/api/printer-routes/{sectionId}` body `{printerIds}`; `POST /admin/api/printer-routes/apply-all` body `{menuId}` → `{sections:int, items:int, skipped:[string]}`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_matrix_publishes_the_four_cell_states(): void
public function test_the_columns_are_active_non_bill_printers(): void          // a bill printer and an inactive one are absent
public function test_section_names_come_from_the_default_language(): void
public function test_writing_a_cell_returns_the_new_counts(): void
public function test_apply_all_copies_unambiguous_cells_to_same_named_sections(): void
public function test_apply_all_skips_a_partial_cell_and_names_it(): void       // the live Επιδόρπια case
public function test_apply_all_does_not_touch_the_source_menu(): void
```

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement the three actions.** Rows are the menu's sections with names from `Domain\Services\DefaultLanguage`, trimmed; columns are active non-`bill` printers with `health` for the design's red dot. `ApplyToAllMenus` copies only `all` and `none` cells to same-named sections in other menus (trimmed, case-sensitive) and returns the skipped section names — a `some` cell is a per-item pattern, not a set.

- [ ] **Step 4: Run to verify PASS, then the whole suite. Commit.**

---

## Task 8: The Vue section — printer cards and the drawer

**Files:**
- Create: `frontend/src/admin/sections/printers/{main.js,printers.js,usePrinters.js,PrintersApp.vue,PrinterCard.vue,PrinterDrawer.vue}` and a `.test.js` beside each of the last four
- Modify: `frontend/src/admin/messages/el.js`

**Interfaces:**
- Consumes: Tasks 4–6's endpoints.
- Produces: the `printers` Vite entry.

- [ ] **Step 1: Write the failing component tests:**

```js
it('shows four status states, never online/offline')
it('counts the four states in the page header')          // not "N online · M offline"
it('enables Print test page for a never-seen printer')   // the design disables it; spec 1.2 overrides
it('shows the device error when there is one, and "never contacted" when there is not')
it('mentions the endpoint key when it is set and the printer has never polled')
it('offers Try again only when there are retryable failures')
it('offers Discard when there are stranded failures')
it('reports a test page as queued, not as sent')
it('says kitchen versus bar changes grouping, not what prints')
it('warns that the device must be reconfigured when the name changes')
it('says how many jobs a rename will move')
it('refuses to delete and shows the queue counts on a 409')
```
The third, eighth and ninth are the three places the design file is wrong and the spec overrides it; a test that does not pin them will let the design's version come back.

- [ ] **Step 2: Run to verify failure.** `cd frontend && npm test`

- [ ] **Step 3: Build the components**, following `frontend/src/admin/sections/languages/` for shape: `printers.js` is the fetch layer, `usePrinters.js` the composable holding state and the request token, `PrintersApp.vue` the shell, `PrinterCard.vue` the card, `PrinterDrawer.vue` the edit dialog. Colours and fonts from the design file's tokens table. The drawer has Name, role, active, connection type, address, and Remove with its confirmation — **no paper width, no beep, no model** (spec §0.2).

- [ ] **Step 4: Compose the test page with the production composer.** Reuse `receipt-canvas.js` / `ReceiptBuilder.canvasToEposXml()` as `print_order_receipt.twig:408-412` does, and post the result to `POST /admin/api/printers/{id}/test`, so the test page travels exactly the path a real ticket travels.

- [ ] **Step 5: Run `npm test` to PASS, then `npm run build`. Commit.**

---

## Task 9: The Vue section — the routing matrix

**Files:**
- Create: `frontend/src/admin/sections/printers/{RoutingMatrix.vue,RoutingMatrix.test.js}`
- Modify: `frontend/src/admin/sections/printers/PrintersApp.vue`, `frontend/src/admin/messages/el.js`

- [ ] **Step 1: Write the failing component tests:**

```js
it('renders a partial cell as visibly partial, not as checked or unchecked')
it('sets all when a partial cell is clicked')
it('renders "no items" as text, not as a control')
it('renders a section whose items are all archived as "no items" too')   // Review Focus 3
it('marks an unhealthy printer column with the design dot')
it('reports the counts from a write in the status line')
it('names the sections apply-all skipped')
it('keeps the selected menu and section in the URL')                      // ?menu=&printer=
```
The first is the data-loss guard: 859 hand-made routes guarantee partial cells exist, and a checkbox would rewrite them on the first click.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Build `RoutingMatrix.vue`** and wire it as the second tab. Three interactive states plus the inert `empty`; the design's `role="status"` toast is where every count is reported.

- [ ] **Step 4: Run `npm test` to PASS, then `npm run build`, then the whole PHP suite. Commit.**

---

## Deploy order

```bash
cd frontend && npm ci && npm run build
ddev exec php migrations/add_printer_role.php --dry-run && ddev exec php migrations/add_printer_role.php
ddev exec php migrations/add_api_permissions_for_printers.php --dry-run && ddev exec php migrations/add_api_permissions_for_printers.php
```

**The two liveness migrations must already have run** (`add_printer_health_and_job_attempts.php`, `add_print_job_failed_at.php`). The entities map their columns, so on a server without them every page that loads a printer or a print job fails — this one included. The owner has not yet been able to run them on production, so **this page cannot be deployed there first**.

## Manual checklist (owner)

- [ ] `/admin/printers` lists four printers, all **Καμία επικοινωνία** — which is the truth today, not a bug.
- [ ] Send a test page to `Bar`. It should report *queued, waiting for the printer to collect it* and stay that way until a device polls.
- [ ] Open the routing tab. `Επιδόρπια` should show a partial cell on `Bar`; *apply to all menus* should name it as skipped rather than flattening it.
- [ ] Change a printer's role from Kitchen to Bar and confirm nothing about what prints changes — the card should say as much.
- [ ] Try to delete `Receipts`. It should refuse and tell you 24 jobs are queued.
- [ ] Open a menu item routed to `Pass` on the Menus page and save it. Before this work it returned *Άγνωστος εκτυπωτής*.
