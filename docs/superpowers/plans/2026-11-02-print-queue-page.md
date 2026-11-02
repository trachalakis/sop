# Print Queue Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `/admin/print-jobs` becomes a live, pausable Vue queue page that answers "why did this not print", with titles and a real `cancelled` status on jobs, prune-on-write retention, and a pixel-true ticket preview.

**Architecture:** One new JSON API under `/admin/api/print-jobs` over the existing queue machinery (`PrintJobRetry`, `PrinterHealth`, `claim()`); nothing touches the device endpoints. The entity gains four nullable columns written by the three existing creation paths; the Vue section polls the chip-scoped list every 5 s and reads one job (with its `xml`) on demand.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL, Vue 3.5 + Vite 6 + Vitest, PHPUnit 11 under DDEV.

**Spec:** `docs/superpowers/specs/2026-11-02-print-queue-page-design.md` (second draft, post builder-check)

## Global Constraints

- Never alter the schema outside `migrations/add_print_job_title_cancel_and_retention.php`; `--dry-run` first; no DB writes outside the rolled-back test transaction. The live rows (37 failed + 1 pending `#35249`) are the owner's data.
- **`Sdp.php` and `PrinterStatus.php` are not edited** (spec §1.6: the late-success rule costs zero code there; §1.7: prune never runs there).
- `PrintJob::cancel()` must be the only setter of `cancelled` (+`cancelled_at`/`cancelled_by` together), as `markFailed()` is for `failed`.
- Retry/Move bring their own already-pending / in-flight guards — `requeue()` deliberately has no precondition (`RetryJobs` is the precedent).
- In-flight = `pending && attempts > 0 && lastAttemptedAt > now − PrintJobRetry::IN_FLIGHT_SECONDS` (60). One derivation, in the entity.
- Greek UI strings: `|_` with literal operand (Twig), `frontend/src/admin/messages/el.js` (Vue). Job **titles are data**, not UI literals — Greek strings composed in the callers, stored in the row.
- Error bodies per `JsonResponse::error` conventions: `validation` 422, `not_found` 404, `conflict` 409.
- Stage by name; never the owner's eight WIP files; CLAUDE.md is the controller's.

## Review Focus

1. **Malformed or image-less `xml`** → the drawer says "no preview" with the byte size, never a crash. Test in Task 7.
2. **The 37 NULL-`failed_at` backlog rows** render (no date to format), count in the badge, and cancel cleanly (one by one, or via the Printers cards' Discard — the page has no bulk cancel). Tests in Tasks 4, 5 and 6.
3. **An action on a stale row** (Cancel after the device completed it between polls) → 409 naming the current state, and the UI refetches. Test in Task 4.
4. **A job whose printer row no longer exists** (`printer` is a name, no FK) → the list shows the name with no health, Move away still works. Tests in Tasks 3 and 4.
5. **Relative times from `serverNow`**, never the client clock (`Europe/Athens` discipline, the Reports precedent). Test in Task 6.

---

### Task 1: The entity learns `cancelled`, titles, and retention — and the migration

**Files:**
- Create: `migrations/add_print_job_title_cancel_and_retention.php`, `src/Domain/Services/PrintJobRetention.php`
- Modify: `src/Domain/Enums/PrintJobStatus.php`, `src/Domain/Entities/PrintJob.php`, `src/Domain/Repositories/PrintJobsRepository.php`
- Test: `tests/Functional/PrintJobLifecycleTest.php` (create)

**Interfaces:**
- Produces: `PrintJobStatus::cancelled`; `PrintJob::{getTitle,setTitle,getCreatedBy,setCreatedBy,getCancelledAt,getCancelledBy}`; `PrintJob::cancel(string $by, DateTimeImmutable $at): void` (sets status+at+by together; throws `DomainException` if already `completed` or `cancelled`); `PrintJob::isInFlight(DateTimeImmutable $now): bool`; `PrintJobRetention::prune(DateTimeImmutable $now): int` (deletes `completed` older than 7 days by `COALESCE(last_attempted_at, created_at)` and `cancelled` older than 7 days by `cancelled_at`; returns rows deleted; one raw-SQL DELETE, no entity loads).

- [ ] **Step 1: Write the failing tests** (seed printers as `label-<8 hex>`; all inside the rolled-back transaction):

```php
public function test_cancel_sets_status_at_and_by_together_and_only_once(): void   // second cancel throws; completed throws
public function test_cancel_keeps_xml_error_and_attempts(): void                   // spec claim 3
public function test_in_flight_is_pending_with_a_recent_handout(): void            // both sides of the 60 s line, and failed/completed never in flight
public function test_prune_deletes_only_old_completed_and_cancelled(): void        // pending/failed of any age survive; 6-day rows survive; 8-day rows go
public function test_prune_ages_completed_from_last_attempt_not_creation(): void   // created 10 d ago, attempted 2 d ago → survives
```

- [ ] **Step 2: Run to verify failure.**
- [ ] **Step 3: Add the enum case, the four nullable mapped columns, `cancel()`, `isInFlight()` (reading `PrintJobRetry::IN_FLIGHT_SECONDS`), and `PrintJobRetention`.** Mirror `markFailed()`'s shape and docblock argument for `cancel()`.
- [ ] **Step 4: Write the migration** — adds `title` varchar(255) NULL, `created_by` varchar(64) NULL, `cancelled_at` timestamptz NULL, `cancelled_by` varchar(64) NULL, and `CREATE INDEX IF NOT EXISTS print_jobs_status_idx ON print_jobs (status)`. Idempotent (`ADD COLUMN IF NOT EXISTS`), `--dry-run` prints the row count per status. **Rehearse (`--dry-run`), apply, run twice** — this one runs BEFORE its code in production (the repo's normal order; the columns are nullable and the entity maps them).
- [ ] **Step 5: Run to PASS, then the whole suite. Commit.**

### Task 2: The three creation paths write the new columns, and prune

**Files:**
- Modify: `src/Application/Actions/Admin/CreatePrintJob.php`, `src/Application/Actions/Admin/Api/Printers/TestPrinter.php`, `src/Application/GraphQl/Types/MutationType.php` (~`:308`)
- Test: `tests/Functional/PrintJobCreationTest.php` (create)

**Interfaces:**
- Consumes: Task 1's columns, `PrintJobRetention::prune()`.
- Produces: `POST /print-jobs/create` accepts optional `title` (≤255 chars, truncated not refused); GraphQL `createPrintJob(printer!, xml!, title)` — the new arg optional; all three paths set `created_by` from the `'SessionUser'` container key server-side and call `prune()` in the same transaction.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_create_without_title_still_creates(): void                    // spec claim 7: the stale client and today's iOS
public function test_create_stores_title_and_the_session_user(): void              // created_by never from the body
public function test_the_graphql_mutation_takes_title_optionally(): void           // schema-validated: with and without the arg
public function test_every_creation_path_prunes(): void                            // an 8-day completed row disappears on each path's create
public function test_prune_never_runs_in_the_device_endpoints(): void              // seed an 8-day completed row, poll Sdp, row survives
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (`TestPrinter`'s title is the literal `'Δοκιμαστική σελίδα'` + the printer name). **Step 4: PASS + whole suite. Commit.**

### Task 3: The read API — windows, counts, and the single-job read

**Files:**
- Create: `src/Application/Actions/Admin/Api/PrintQueue/{ListJobs,GetJob}.php`, `src/Application/Serializers/PrintJobSerializer.php`
- Modify: `app/routes.php` (admin group)
- Test: `tests/Functional/PrintQueueApiTest.php` (create)

**Interfaces:**
- Consumes: Tasks 1–2.
- Produces: `GET /admin/api/print-jobs?chip=pending|failed|printed|cancelled|all` → `{jobs: [...], counts: {pending, failed, printed, cancelled, all}, printers: [{id, name, isActive, health, lastSeenAt}], serverNow}` — **no `xml` in a list row**; rows carry `id, title, printer, status, displayStatus (printing|…), attempts, error, createdAt, createdBy, failedAt, cancelledAt, cancelledBy, isRetryable, isInFlight`. `GET /admin/api/print-jobs/{id}` → one row **with `xml`**, any id, any age. `ListJobs::payload(string $chip): array` is public — the page action and every write action answer it. Windows per the spec §1.5 table.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_chip_windows_are_the_specs_table(): void      // incl. the 37 backlog under failed; printed is 24 h
public function test_a_pending_job_inside_the_withhold_displays_printing(): void   // claim 1, both sides of the line
public function test_the_list_never_carries_xml_and_the_single_read_does(): void
public function test_a_deep_link_outside_every_window_still_loads(): void          // GET /{id} on an 8-day cancelled row
public function test_a_job_whose_printer_is_gone_lists_with_no_health(): void      // Review Focus 4
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** **Step 4: PASS + whole suite. Commit.**

### Task 4: The write API — retry, cancel, move, print-again, retry-all, clear-printed

**Files:**
- Create: `src/Application/Actions/Admin/Api/PrintQueue/{QueueSupport,RetryJob,CancelJob,MoveJob,PrintAgain,RetryAllFailed,ClearPrinted}.php`
- Modify: `app/routes.php` (admin group), the action behind `POST /admin/api/printers/{id}/discard` (registered as `ApiDiscardPrinterJobs` in `app/routes.php:248`), `src/Application/Actions/Admin/Api/Printers/DeletePrinter.php` (the 409 guard's counts)
- Test: `tests/Functional/PrintQueueWriteApiTest.php` (create)

**Interfaces:**
- Consumes: `cancel()`, `isInFlight()`, `isRetryable()`, `requeue()`, `PrintJobRetention`, Task 3's `ListJobs::payload()`.
- Produces: `POST /admin/api/print-jobs/{id}/retry|cancel|move|print-again`, `POST /admin/api/print-jobs/retry-all`, `POST /admin/api/print-jobs/clear-printed`. `move` body `{printer: <id>}` — the target re-read by id inside the transaction, must be active and ≠ the job's printer. `retry-all` answers `{retried, skippedStranded}`. `clear-printed` answers `{deleted}`. Every write action calls `prune()` and answers the refreshed list payload (Task 3's `payload()`), the Printers-page pattern.

- [ ] **Step 1: Write the failing tests** — the spec's claims, verbatim where numbered:

```php
public function test_retry_is_offered_only_where_it_can_work(): void               // claim 2: stranded → 409; retryable → pending with attempts reset
public function test_nothing_moves_or_cancels_a_job_in_flight(): void              // claim 4b: 409 inside the withhold, works past it
public function test_cancel_never_deletes_and_records_who(): void                  // claim 3; session user in cancelled_by
public function test_move_requeues_onto_the_target_in_one_transaction(): void      // claim 4: target active, ≠ own (422), stranded refused (claim 2)
public function test_a_late_device_success_beats_a_cancel(): void                  // claim 4c: cancel, then Sdp SetResponse success → completed, cancelled_at kept; assert git-diff-level that Sdp is unedited by asserting its behaviour on a cancelled row TODAY matches
public function test_print_again_is_a_new_row(): void                              // same xml+title, fresh attempts, created_by = session user; original untouched
public function test_clear_printed_deletes_all_completed_and_names_the_count(): void  // claim 10: answers {deleted: n} counting the whole table
public function test_an_action_on_a_stale_row_answers_conflict(): void             // Review Focus 3: cancel a completed job → 409 naming the state
public function test_the_backlog_rows_cancel_cleanly(): void                       // Review Focus 2: a NULL-failed_at failed row cancels
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.** One support class holds the shared load-or-404 + in-flight guard; actions stay one-verb-one-class per the house pattern.
- [ ] **Step 4: Repoint the Printers drawer's Discard to `cancel()`** (spec §1.6): same route and button, the action marks cancelled instead of deleting; `DeletePrinter`'s 409 guard and `countFor()` exclude `cancelled`. Update the existing `PrintersWriteApiTest` discard tests to assert the rows survive as cancelled.
- [ ] **Step 5: PASS + whole suite. Commit.**

### Task 5: The page takes the path — action, shell badge, permissions, legacy deletion

**Files:**
- Create: `src/Application/Actions/Admin/PrintQueue.php`, `migrations/add_api_permissions_for_print_queue.php`
- Delete: `src/Application/Actions/Admin/{PrintJobs,UpdatePrintJob,DeletePrintJob}.php`, `src/templates/admin/{print_jobs,update_print_job}.twig`
- Modify: `app/routes.php`, `src/templates/admin/partials/bo_shell.twig:45`, `src/Middleware/Globals.php`, `src/Domain/Repositories/PrintJobsRepository.php` (`badgeCounts()`)
- Test: `tests/Functional/PrintQueuePageTest.php` (create), `tests/Functional/AdminRoutesTest.php`

**Interfaces:**
- Consumes: Task 3's `ListJobs::payload('pending')`.
- Produces: `Admin\PrintQueue` renders `bo_skeleton.twig` with `section: 'print-queue'`, props = the payload; `PrintJobsRepository::badgeCounts(): array{pending: int, failed: int}` via the status index; `Globals` injects `printQueueBadge` as a Twig global on admin requests; `bo_shell.twig:45` renames the link to `'Ουρά εκτύπωσης'|_` with the badge rendered wherever the link renders.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_page_renders_the_skeleton_with_the_pending_payload(): void
public function test_the_legacy_routes_are_gone(): void                            // update/delete 404 for all verbs
public function test_the_badge_counts_pending_plus_failed(): void                  // claim 6: 38 on this install's shape
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement.**
- [ ] **Step 4: The permissions migration** — inserts `/admin/print-jobs` and `admin/api/print-jobs` with roles copied from the legacy `/admin/print-jobs` row (none exists → empty, and the script says the page stays webmaster-only); removes `/print-jobs/update` and `/print-jobs/delete` rows if present; leaves `/print-jobs/create` alone. `--dry-run`, idempotent, rehearse-apply-rerun.
- [ ] **Step 5: Run `migrations/sync_po_strings.php`** (the new `|_` literal). **Step 6: PASS + whole suite. Commit.**

### Task 6: The Vue section — list, chips, live poll, pause

**Files:**
- Create: `frontend/src/admin/sections/print-queue/{main.js,PrintQueueApp.vue,QueueRow.vue,useQueue.js}` + tests
- Modify: `frontend/vite.config.*` only if entries are listed there (check how other sections register), `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`
- Test: Vitest beside each file

**Interfaces:**
- Consumes: Task 3's payloads. URL state `?chip=&job=`.
- Produces: `useQueue()` — the poll loop: `tick()` every 5 000 ms; `paused` freezes application, **not** fetching; `arrivals` = ids fetched-but-not-applied while paused; `refreshOnce()` applies one fetch and stays paused; `resume()` applies and resumes.

- [ ] **Step 1: Write the failing component tests:**

```js
it('polls every 5 seconds and applies the payload')                      // fake timers
it('paused: keeps fetching, applies nothing, counts arrivals')           // the design's banner, with the literal copy
it('refresh once applies and stays paused; resume applies and resumes')
it('renders the five chips with counts and filters by chip')
it('a failed row shows the error and the offline dot from health')
it('relative times come from serverNow, not the client clock')           // Review Focus 5: skew the client clock in the fixture
it('the backlog row with no failed_at renders without a date')           // Review Focus 2
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** per the design file's layout/colours (chips, live pill, paused and failed banners, footer). Greek copy in `el.js` under `printQueue.*`; the design's English strings are placeholders, write Greek.
- [ ] **Step 4: PASS (`cd frontend && npm test`), `npm run build`. Commit.**

### Task 7: The drawer — raster preview, history, actions

**Files:**
- Create: `frontend/src/admin/sections/print-queue/{JobDrawer.vue,rasterPreview.js}` + tests
- Modify: `PrintQueueApp.vue`, `el.js`
- Test: Vitest; `rasterPreview.test.js` with a tiny known bitmap

**Interfaces:**
- Consumes: `GET /admin/api/print-jobs/{id}`; Task 4's write routes.
- Produces: `decodeEposImage(xml: string): {width, height, pixels: Uint8ClampedArray} | null` — parses the ePOS `<image>` element (base64, 1 bit/px, rows padded to ⌈width/8⌉ bytes; `receipt-canvas.js`'s encoder is the inverse); null for anything else.

- [ ] **Step 1: Write the failing tests:**

```js
it('decodes a known 16×2 bitmap to the exact pixels')                    // claim 9: assert pixels, not size
it('shows "no preview" with the byte size for xml without an image')     // Review Focus 1
it('derives the history line from the columns')                          // created → attempt N at lastAttemptedAt → failed/cancelled; the cancelled-then-printed hybrid shows both
it('disables cancel and move while in flight, with the reason')          // claim 4b's UI half
it('send-elsewhere offers active printers except the jobs own, stranded jobs get none')
it('refetches the open job on each poll tick')
```

- [ ] **Step 2: Run to verify failure.** **Step 3: Implement** (canvas render from the decoded pixels; drawer keyed on `?job=`). **Step 4: PASS + build. Commit.**

### Task 8: Titles at the twelve call sites

**Files:**
- Modify (each adds one `title` field to the `POST /print-jobs/create` body it already builds): `src/templates/orders_app/{create_order,update_order,print_order_receipt,order_payment}.twig`, `src/templates/users_app/create_order.twig`, `src/templates/take_out_app/{create_order,update_order,homepage}.twig`, `src/templates/admin/{view_order,predict,print_recipe}.twig`, `src/templates/shopping_lists_app/update_shopping_list.twig`
- Test: `tests/Functional/PrintJobTitleSweepTest.php` (create)

**Interfaces:** Consumes Task 2's optional `title`.

- [ ] **Step 1: Write the failing sweep test** — every template that POSTs to `/print-jobs/create` sends a `title` key (grep-level over the template sources, the `FloorQueries`-sweep idiom), so a thirteenth caller without one fails the suite with a message saying what to add.
- [ ] **Step 2: Run to verify failure.** **Step 3: Add the titles**, Greek, following the design's shapes: kitchen/bar rounds "Κουζίνα/Μπαρ · Τραπέζι {n} · γύρος {r}" (the composer knows the printer's name — use it), bills "Λογαριασμός · Τραπέζι {n}", take-away "Take-away · #{n}", receipt reprints "Απόδειξη · Παραγγελία #{n}", recipe "Συνταγή · {name}", predict/shopping "Λίστα αγορών · {date}". Titles are **data built in JS**, not `|_` literals.
- [ ] **Step 4: PASS + whole suite + build. Commit.**

---

## Deploy order (spec §3)

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_print_job_title_cancel_and_retention.php` — **before the code**, the repo's normal order.
3. `ddev exec php migrations/add_api_permissions_for_print_queue.php`.
4. `ddev exec php migrations/sync_po_strings.php` (the renamed sidebar literal).
5. Deploy. Stale floor bundles keep POSTing `{printer, xml}` — legal forever.

## Manual checklist (owner)

*(Corrected at the final review: the badge reads **38** — 37 failed + 1 pending — and the page has no bulk
cancel; the two-click path for the backlog is the Printers page's Discard on each card.)*

- Open `/admin/print-jobs`: the badge reads **38** and the Failed chip **37**. Clear the backlog with Discard on
  the Pass card (13 jobs) and the Receipts card (24) on the Printers page, then cancel `#35249` (Bar) once from
  the queue drawer — Bar never polls, so nothing else will ever strand it. The badge drops on the next page load.
- Print a test page from the Printers drawer and watch it appear here Pending within 5 s; pause, print another, see the banner count it.
- With a device online: retry a failed job standing at the printer and watch Τυπώνεται → Εκτυπώθηκε.
- Paste a `?job=` link into another tab: the drawer opens on it.
