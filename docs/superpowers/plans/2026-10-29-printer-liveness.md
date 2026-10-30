# Printer liveness and a queue that can fail — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make a printer's reachability a recorded fact and give a print job the ability to fail, so the Printers page that follows has something true to show.

**Architecture:** Two endpoints the devices already call start writing what they already send — `PrinterStatus` persists device health, `Sdp` stamps each poll — and `print_jobs` gains `attempts`, `last_attempted_at`, `error` and a `failed` status, with retry adapted from the ECR queue. One service, `PrinterHealth`, is the single place that decides what "seen" and "stranded" mean. A guard on both endpoints is inert until an env key is set, so nothing that prints today stops printing.

**Tech Stack:** PHP 8.4, Slim 4, Doctrine ORM 3, PostgreSQL 17, PHPUnit 11, DDEV. No front end.

**Spec:** `docs/superpowers/specs/2026-10-29-printer-liveness-design.md`

## Global Constraints

- **Never alter the schema outside the one migration**, and never write to the database outside a rolled-back transaction in a test. Run no migration without `--dry-run` first.
- Every migration supports `--dry-run` via `migrations/lib/migration_bootstrap.php` and prints the row counts it would change.
- `PrinterHealth::FRESHNESS_SECONDS = 180` is **provisional** and its comment says how to measure the real value: `(now() - poll_counting_since) / poll_count`, then 3×.
- `PrintJobRetry::MAX_ATTEMPTS = 5`, `PrintJobRetry::IN_FLIGHT_SECONDS = 60`, `PrinterHealth::STRANDED_AFTER_SECONDS = 172800` (48 h).
- `attempts` counts **hand-outs only**. A `SetResponse success="false"` records the error and does not increment.
- Three states, never two: `seen | notSeen | neverSeen`, plus `inactive` for `is_active = false`. **"Never seen" is not "offline".**
- An unrecognised severity sorts **worse** than `ERROR`, and the raw value is stored verbatim.
- `PRINTER_ENDPOINT_KEY` unset ⇒ both endpoints behave exactly as today. Never a regression.
- The guard lives **in the actions**, not middleware — `tests/Support/ApiTestCase.php` bypasses middleware.
- Build every `DateTimeImmutable` for a comparison with an **explicit** `Europe/Athens` zone. Nothing in this application sets PHP's default timezone.
- Stage files by name, never `git add -A`. The owner's eight modified files stay untouched and unstaged. Commit trailer: `Co-Authored-By: Claude Opus 5 <noreply@anthropic.com>`. Do not push.

## Review Focus

1. **A `SetStatus` whose `Status` is not parseable XML.** `simplexml_load_string` returns `false` and the current `foreach` would warn; a device sending a truncated body must get a normal answer, not a 500 — Task 4.
2. **A missing or array-valued `ID`** on either endpoint (`?ID[]=x` makes it an array). A string cast on an array is a fatal; both endpoints must treat it as unidentified — Tasks 4 and 5.
3. **An error text longer than `varchar(255)`.** A long device message must truncate rather than throw a DBAL length violation — Task 4.
4. **A job handed to two devices at once.** The in-flight window narrows the race but does not remove it; two polls inside the same second can still select the same row. Expected behaviour: at most one duplicate, never a wedged queue — pinned as a known bound in Task 5.
5. **Timezone drift in the in-flight comparison.** `last_attempted_at` is `timestamptz`; a PHP `new DateTimeImmutable()` built with the ambient default would shift the window on a host whose `date.timezone` differs. The Reports sub-project shipped this bug once — Task 5 pins it under a UTC default.

---

### Task 1: Schema and entity columns

**Files:**
- Create: `migrations/add_printer_health_and_job_attempts.php`
- Modify: `src/Domain/Entities/Printer.php`, `src/Domain/Entities/PrintJob.php`, `src/Domain/Enums/PrintJobStatus.php`
- Test: `tests/Functional/PrinterHealthColumnsTest.php`

**Interfaces:**
- Produces: on `Printer` — `getLastPollAt(): ?DateTimeImmutable`, `setLastPollAt`, `getLastSeenAt`, `setLastSeenAt`, `getLastStatus(): ?string`, `setLastStatus`, `getLastError(): ?string`, `setLastError`, `getPollCount(): int`, `setPollCount`, `getPollCountingSince(): ?DateTimeImmutable`, `setPollCountingSince`. On `PrintJob` — `getAttempts(): int`, `setAttempts`, `getLastAttemptedAt(): ?DateTimeImmutable`, `setLastAttemptedAt`, `getError(): ?string`, `setError`. `PrintJobStatus::failed`.

- [ ] **Step 1: Write the failing test** — `tests/Functional/PrinterHealthColumnsTest.php`, inside the rolled-back transaction `DatabaseTestCase` gives you:

```php
public function test_a_printer_round_trips_its_health_columns(): void   // all six, incl. nulls
public function test_a_print_job_round_trips_attempts_error_and_the_failed_status(): void
public function test_poll_counting_since_survives_a_second_poll_untouched(): void
```
The third asserts that setting `pollCount` twice leaves the first `pollCountingSince` value — the measurement in spec §1.1 reads zero if it moves.

- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit --filter PrinterHealthColumnsTest` — expect errors about unknown fields.

- [ ] **Step 3: Add the columns to the entities.** `Printer`: `last_poll_at`, `last_seen_at` as `datetimetz_immutable` nullable; `last_status` `string(32)` nullable; `last_error` `string(255)` nullable; `poll_count` `integer` not null default 0; `poll_counting_since` `datetimetz_immutable` nullable. `PrintJob`: `attempts` `integer` not null default 0; `last_attempted_at` `datetimetz_immutable` nullable; `error` `string(255)` nullable. Add `case failed = 'failed';` to `PrintJobStatus`.
  Also fix the two mapping defects the spec names: `printer_type` becomes a non-nullable column in the mapping to match the enum (`Printer.php:34`), and `name` keeps `unique: true` now that the index will exist.

- [ ] **Step 4: Write the migration.** `migrations/add_printer_health_and_job_attempts.php`, following `migrations/add_api_permissions_for_reports.php` for shape. In order:
  1. **refuse** if `printers` holds duplicate names, printing them — the unique index cannot be added over duplicates, and refusing is better than a failed index;
  2. add the nine columns (`IF NOT EXISTS`);
  3. `ALTER COLUMN printer_type SET DEFAULT 'server_direct_print'` then `SET NOT NULL` (all 4 rows already hold it);
  4. `CREATE UNIQUE INDEX ... ON printers (name)`;
  5. mark `pending` jobs older than **48 hours** as `failed` with `error = 'stranded: queued before printer health was recorded'`, printing **the count by printer** before and after.
  `--dry-run` runs every step, prints the counts and rolls back.
  **The 48 hours is a deliberate second copy** of `PrinterHealth::STRANDED_AFTER_SECONDS` (Task 2): migrations here are standalone scripts whose bootstrap hands over a bare PDO with no autoloader, so the constant is not reachable. Put a comment in **both** places naming the other as its twin — the same resolution this repo already uses for `FORMAT_CHANGED_AT`, which exists in `ReportPeriod` and in a migration.

- [ ] **Step 5: Run → PASS**, then `ddev exec php migrations/add_printer_health_and_job_attempts.php --dry-run` and paste its real output into the task report. Expect 37 jobs stranded, 24 `Receipts` + 13 `Pass`, and no duplicate names.

- [ ] **Step 6: Apply the migration** for real, then re-run the suite.

- [ ] **Step 7: Commit.**

---

### Task 2: `PrinterHealth` — the one place meaning lives

**Files:**
- Create: `src/Domain/Services/PrinterHealth.php`
- Test: `tests/Unit/PrinterHealthTest.php`

**Interfaces:**
- Consumes: Task 1's `Printer` getters.
- Produces: `PrinterHealth::FRESHNESS_SECONDS`, `::STRANDED_AFTER_SECONDS`, `PrinterHealth::of(Printer $printer, DateTimeImmutable $now): string` returning `'seen'|'notSeen'|'neverSeen'|'inactive'`, `PrinterHealth::isStranded(PrintJob $job, DateTimeImmutable $now): bool`, and `PrinterHealth::worstSeverity(array $severities): ?string`.

- [ ] **Step 1: Write the failing test** — a pure unit test, no database:

```php
public function test_a_printer_that_has_never_been_heard_from_is_never_seen(): void   // both timestamps null
public function test_a_stale_timestamp_is_not_seen_and_a_fresh_one_is_seen(): void    // 181s vs 179s
public function test_either_timestamp_alone_counts_as_contact(): void                 // poll only; status only
public function test_an_inactive_printer_is_inactive_whatever_its_timestamps(): void  // fresh poll, is_active false
public function test_the_worst_severity_wins_in_either_order(): void                  // [INFO, ERROR] and reversed
public function test_an_unrecognised_severity_is_worse_than_error(): void             // ['ERROR','KABOOM'] => 'KABOOM'
public function test_a_pending_job_older_than_48_hours_is_stranded(): void            // 47h no, 49h yes
public function test_a_completed_or_failed_job_is_never_stranded(): void
```
`test_an_inactive_printer_is_inactive_whatever_its_timestamps` must use a **fresh** poll, or it cannot tell `inactive` from `notSeen`.

- [ ] **Step 2: Run to verify failure.** `ddev exec vendor/bin/phpunit --filter PrinterHealthTest`.

- [ ] **Step 3: Implement the three methods.** `of()` checks `inactive` first, then both-null, then the newer of the two timestamps against `FRESHNESS_SECONDS`. `worstSeverity()` ranks `INFO < WARNING < ERROR < anything else`. The `FRESHNESS_SECONDS` comment states it is provisional and gives the measurement formula verbatim from spec §1.1.

- [ ] **Step 4: Run → PASS. Step 5: Commit.**

---

### Task 3: The endpoint guard, inert by default

**Files:**
- Create: `src/Application/Services/PrinterEndpointKey.php`
- Modify: `app/.env.example`
- Test: `tests/Unit/PrinterEndpointKeyTest.php`

**Interfaces:**
- Produces: `PrinterEndpointKey::isAllowed(ServerRequestInterface $request): bool` — true when `PRINTER_ENDPOINT_KEY` is unset or empty, otherwise true only when the request's `k` query parameter equals it, compared with `hash_equals`.

- [ ] **Step 1: Write the failing test:**

```php
public function test_an_unset_key_allows_everything(): void          // and an empty-string key
public function test_a_set_key_requires_a_matching_k(): void         // right, wrong, missing, empty
public function test_an_array_valued_k_is_refused_not_fatal(): void  // ?k[]=x
```

- [ ] **Step 2: Run to verify failure. Step 3: Implement** reading `$_ENV['PRINTER_ENDPOINT_KEY'] ?? ''`, using `hash_equals` so the comparison is not short-circuiting, and rejecting a non-string `k` before the comparison.

- [ ] **Step 4: Run → PASS.**

- [ ] **Step 5: Document it in `app/.env.example`** — one commented line, stating that it must be set **only after** every device's server URL carries `?k=<key>`, and that a device's `ID` must equal the printer's name.

- [ ] **Step 6: Commit.**

---

### Task 4: `PrinterStatus` persists what it already receives

**Files:**
- Modify: `src/Application/Actions/PrinterStatus.php`
- Test: `tests/Functional/PrinterStatusTest.php`

**Interfaces:**
- Consumes: Task 1's setters, Task 2's `worstSeverity()`, Task 3's `isAllowed()`.

- [ ] **Step 1: Write the failing test**, seeding printers in the rolled-back transaction:

```php
public function test_a_status_report_stamps_last_seen_and_the_worst_severity(): void
public function test_an_all_info_report_clears_a_previous_error(): void
public function test_a_long_error_text_is_truncated_not_rejected(): void      // 400 chars in, 255 stored
public function test_an_unknown_or_missing_id_is_answered_normally_and_logged_once(): void
public function test_an_unparseable_status_body_is_answered_normally(): void  // 'not xml at all'
public function test_an_array_valued_id_is_answered_normally(): void          // ID => ['x']
public function test_the_guard_refuses_with_a_key_set_and_allows_without(): void
```
The payload shape follows the commented-out code already in the file (`$requestParams['ID']`, `$status['severity']`, `$status['servicename']`, `$status['message']`).

- [ ] **Step 2: Run to verify failure. Step 3: Implement.** Resolve the printer by name from `ID`; stamp `lastSeenAt`; set `lastStatus` to `worstSeverity()` and `lastError` to that entry's `message` truncated to 255, or clear both when every entry is `INFO`. When the printer cannot be resolved — absent `ID`, non-string `ID`, or no such name — log the **whole body once per printer per hour** (rate-limited; this log is the only capture of a shape nobody has seen) and answer normally. Delete the "sort it out in the future" comment with the behaviour it described.

- [ ] **Step 4: Run → PASS. Step 5: Commit.**

---

### Task 5: `Sdp` — the poll stamp, the order, the in-flight window and the failure branch

**Files:**
- Modify: `src/Application/Actions/Sdp.php`, `src/Domain/Repositories/PrintJobsRepository.php`
- Create: `src/Domain/Services/PrintJobRetry.php`
- Test: `tests/Functional/SdpQueueTest.php`

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces: `PrintJobRetry::MAX_ATTEMPTS = 5`, `::IN_FLIGHT_SECONDS = 60`; `PrintJobsRepository::nextFor(string $printer, DateTimeImmutable $now): ?PrintJob`.

- [ ] **Step 1: Write the failing test:**

```php
public function test_a_poll_stamps_the_printer_even_with_no_job_waiting(): void
public function test_the_first_poll_sets_poll_counting_since_and_later_polls_only_count(): void
public function test_jobs_are_handed_out_oldest_first(): void              // ids deliberately not in created_at order
public function test_a_job_in_flight_is_withheld_then_handed_out_again(): void   // attempts 1 -> withheld -> 2
public function test_attempts_count_hand_outs_only(): void                 // a false SetResponse does not increment
public function test_a_job_at_the_ceiling_is_failed_and_skipped(): void
public function test_one_failing_job_does_not_block_the_one_behind_it(): void
public function test_a_false_set_response_records_the_devices_error(): void
public function test_an_unknown_printjobid_is_a_logged_no_op_not_a_500(): void
public function test_the_in_flight_window_holds_under_a_utc_php_default(): void  // see below
public function test_the_guard_refuses_with_a_key_set_and_allows_without(): void
```
`test_the_in_flight_window_holds_under_a_utc_php_default` sets PHP's default timezone to UTC inside the test with a `finally` that restores it, and asserts the withholding still happens — Review Focus 5, and the exact bug the Reports sub-project shipped once.
`test_jobs_are_handed_out_oldest_first` must insert so that **id order and `created_at` order disagree**, or it cannot distinguish "oldest" from "whatever Postgres returned".

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Implement `PrintJobsRepository::nextFor()`** — `status = pending`, `printer = :printer`, `attempts < MAX_ATTEMPTS`, and `(last_attempted_at IS NULL OR last_attempted_at < :now - IN_FLIGHT_SECONDS)`, ordered `createdAt ASC, id ASC`, limit 1. Build `$now` with an explicit `Europe/Athens` zone.

- [ ] **Step 4: Implement the action.** On `GetRequest`: resolve the printer by `ID`, stamp `lastPollAt`, increment `pollCount`, set `pollCountingSince` only when it is null; then `nextFor()`, and on a hit increment `attempts` and stamp `lastAttemptedAt` before writing the XML. Mark any job found at or past the ceiling `failed` and take the next. On `SetResponse`: guard the `find()` against null; `success="true"` completes as today; `success="false"` records `error` (truncated) and sets `failed` once `attempts >= MAX_ATTEMPTS`, without incrementing.

- [ ] **Step 5: Run → PASS.**

- [ ] **Step 6: Note the known bound in the docblock** — two polls inside the same instant can still select the same row, so at most one duplicate is possible and the queue cannot wedge; a lock is deliberately not taken (Review Focus 4).

- [ ] **Step 7: Commit.**

---

### Task 6: Make the facts visible

**Files:**
- Modify: `src/Domain/Repositories/PrintJobsRepository.php:25-33`, `src/Application/GraphQl/Types/PrinterType.php`, `src/Application/GraphQl/Types/PrintJobType.php`, `src/templates/admin/print_jobs.twig`
- Test: `tests/Functional/PrintJobsViewTest.php`

**Interfaces:**
- Consumes: Tasks 1, 2, 5.
- Produces: `findSince()` widened; GraphQL `Printer` fields `lastPollAt`, `lastSeenAt`, `lastStatus`, `lastError`, `health`; GraphQL `PrintJob` fields `attempts`, `error`, `isStranded`.

- [ ] **Step 1: Write the failing test:**

```php
public function test_a_pending_job_of_any_age_is_visible(): void          // five months old
public function test_a_failed_job_within_seven_days_is_visible(): void
public function test_a_failed_job_older_than_seven_days_is_not(): void    // the bounded half
public function test_a_completed_job_older_than_a_day_is_not(): void
public function test_the_graphql_printer_type_publishes_health(): void    // neverSeen on a fresh printer
public function test_a_pending_job_past_the_threshold_is_published_as_stranded(): void  // 47h false, 49h true
```
The two `failed` cases are the ones that matter: a fixture with only recent failures cannot tell the rules apart.
The stranded case is what stops `PrinterHealth::isStranded()` being dead code — spec §1.5 derives that state rather than writing it, so if nothing publishes it, nothing has been built.

- [ ] **Step 2: Run to verify failure.**

- [ ] **Step 3: Widen `findSince()`** to: `createdAt >= :since` **OR** `status = pending` **OR** (`status = failed` AND `createdAt >= :failedSince`), with `:failedSince` 7 days back. The caller keeps passing 24 hours (`AdminQueryType.php:79`).

- [ ] **Step 4: Add the four fields and `health` to the GraphQL printer type**, `health` resolved through `PrinterHealth::of()` so no second definition exists. Add `attempts`, `error` and `isStranded` to `PrintJobType`, `isStranded` resolved through `PrinterHealth::isStranded()` for the same reason.

- [ ] **Step 5: Add the `failed` badge and correct the subtitle** in `print_jobs.twig` — it renders badges for `pending` and `completed` only, so every stranded row would otherwise show a blank status cell, and its subtitle still says "της τελευταίας ώρας". Show the attempt count and the error where there is one, and mark a `pending` row whose `isStranded` is true, since that is the row the owner most needs to notice.

- [ ] **Step 6: Run → PASS**, then the whole suite. **Step 7: Commit.**

---

## Deploy order

1. `ddev exec php migrations/add_printer_health_and_job_attempts.php --dry-run` — read the stranding counts.
2. `ddev exec php migrations/add_printer_health_and_job_attempts.php`.
3. `ddev exec php migrations/add_print_job_failed_at.php --dry-run` — adds one nullable column and backfills
   nothing; the rehearsal prints how many `failed` rows carry a failure time (0 of 37 today) and says so.
4. `ddev exec php migrations/add_print_job_failed_at.php`. **Not deferrable**: the `PrintJob` entity maps
   `failed_at`, so until the column exists every page and every query that touches a print job fails — 486 of the
   suite's tests error out on a database without it.
5. `composer install` if dependencies moved. **No front-end build** — this ships no Vue.
6. **Leave `PRINTER_ENDPOINT_KEY` unset.** Set it only after every device's server URL carries `?k=<key>`. Set it
   **sooner rather than later**, though, and here is the reason that was missed first time round: `UpdatePrintJob`
   re-pends a job without resetting `attempts` or `last_attempted_at`, so a device-failed job put back to pending
   is re-failed on the next poll and the owner's "try this again" does nothing. The fix belongs to the Printers
   page sub-project. Until it lands, an unauthenticated caller on the LAN who fails your queue has not delayed
   your printing, they have destroyed it. Note also that once the key IS set it travels in the query string and
   the web server writes it in cleartext to its access log on every poll — see `app/.env.example`, which now says
   that, and which also warns that the guard reads `$_ENV` only, so the key must be set in `app/.env` and not
   exported in the process environment.

## After deploying — the measurement that is part of the work

Watch for a day, then:

```sql
select name, poll_count, poll_counting_since,
       extract(epoch from (now() - poll_counting_since)) / nullif(poll_count, 0) as mean_interval_s
from printers where poll_count > 0;
```

This answers what the audit could not: whether `Bar` polls and `Receipts`/`Pass` do not, and what the real poll interval is. Set `FRESHNESS_SECONDS` to **3× the slowest mean** and say so in its comment. **If every row has `poll_count = 0`, the finding is that no device has ever contacted the server** — which is the single most valuable thing this sub-project can tell the owner, and the page must be able to say it without looking broken.

Two things to settle before trusting that reading:

- **Run it on the host the devices actually point at.** A day of zeroes proves "no device has ever contacted us" only there; anywhere else it proves nothing at all. This is not hypothetical — the DDEV install holds the owner's live `printers` and `print_jobs` rows, so which host the hardware is configured against cannot be read off the data. Confirm it first.
- **A zero now has a second instrument.** `/printers/sdp` logs one throttled line under `sdp:unexpected-connection-type` or `sdp:no-connection-type` the first time anything reaches it with a shape we did not guess, and four more for an `ID` that cannot be a printer's name. So "nothing reaches the endpoint" and "something reaches it and `ConnectionType` or `ID` is not what we guessed" are now distinguishable — check the application log alongside the query. `pollCount` and `pollCountingSince` are also published on the GraphQL `Printer` type, so the measurement no longer needs `psql`.

The same two numbers are on GraphQL now, so this query is a convenience rather than the only route.

## Manual checklist (owner)

- [ ] `/admin/print-jobs` lists what is pending, what happened in the last day, and anything that failed in the last week. The 37 rows the first migration failed are **not** there, deliberately: nothing recorded when they were failed, nothing was backfilled, and their content is in that migration's output. An empty table on day one is a legitimate answer and the page says so in a line.
- [ ] **If you reconnect a printer that has been dead for days, expect no paper.** Jobs older than 48 hours are never handed out; the first poll from the repaired device marks them `failed` with a reason saying they were never printed, and they stay listed for seven days from that moment so you can see what was lost. This is deliberate — spec §0.3 forbids spraying five months of bills — but it is the opposite of what reconnecting a printer used to do, so it is the one thing on this list likely to surprise you.
- [ ] Print something from the orders app. A new job appears, and within a poll interval it either completes or accumulates attempts.
- [ ] Run the measurement query above after a day and tell me the numbers.
