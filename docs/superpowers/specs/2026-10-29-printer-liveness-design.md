# Printer liveness and a queue that can fail — design

**Date:** 2026-10-29
**Status:** for approval
**Scope:** the server side only. The Printers page (`design/05-back-office/BOPrinters.dc.html`) is the **next**
sub-project and this one exists to give it something true to show.

---

## 0. Why this, and why first

The owner asked for the Printers page. Its headline feature is a status chip on every printer — Online, Offline,
a red "last seen" note, and a **Try again** button. An audit of the live data and the code found that **no
signal of printer reachability exists anywhere in this system**: not a heartbeat, not a last-seen column, not a
failure count, not an error field, not a polling agent.

The retired `/admin/` dashboard faked it. It printed `Online` when a printer's pending-job count was zero
(`git show e9de07b^:src/Application/Actions/Admin/Homepage.php:196-206`), which is queue depth, not
reachability — and on today's data it would have read "Σε αναμονή" permanently.

So the choice was to build a status chip over nothing, or to make the signal real first. The owner chose the
latter. **This document is that signal.**

The cheapest part of the answer is already in the repo and already throwing the data away.
`src/Application/Actions/PrinterStatus.php:22-40` receives Epson `SetStatus` payloads from the devices
themselves, walks `$xml->servicestatus`, and for every entry whose `severity != 'INFO'` executes this:

```php
if ((string)$status['severity'] != 'INFO') {
    //Do something with the error
    //sort it out in the future
    /*$this->logger->debug(...)*/
}
```

The request itself proves the device is alive. The payload carries paper-out, cover-open and offline. Three
columns and about ten lines turn the entire Online/Offline/Try-again story from fiction into fact.

---

## 0.1 What exists today

**`printers`** — 7 columns, 4 rows, no temporal or diagnostic column of any kind:

| id | name | address | type | active | receipt | utility |
|---|---|---|---|---|---|---|
| 1 | `Bar` | 192.168.1.15 | `server_direct_print` | t | f | f |
| 9 | `Pass` | 192.168.1.14 | `server_direct_print` | t | f | **t** |
| 11 | `Receipts` | 192.168.1.17 | `server_direct_print` | t | **t** | f |
| 12 | `Test` | 192.168.1.10 | `server_direct_print` | **f** | t | f |

`printer_type` is the **transport**, not the role; `cloud_prnt` exists in the enum
(`src/Domain/Enums/PrinterType.php:9-10`) and has **zero rows**.

**`print_jobs`** — 5 columns: `id, printer, xml, status, created_at`. No `attempts`, no `last_attempted_at`, no
`error`, no `updated_at`. `PrintJobStatus` has exactly two cases, `pending` and `completed`.

**`printer` is the printer's NAME, not its id** — written from `printer.name` by every client
(`orders_app/print_order_receipt.twig:411`, `orders_app/update_order.twig:1275`,
`GraphQl/Types/MutationType.php:318`, `ios/.../PrintReceiptService.swift:50`), stored by
`Admin/CreatePrintJob.php:26`, and matched by `Sdp.php:43` against the device's own configured `ID`.

**The two endpoints**, both registered at `app/routes.php:175-178` — **outside** the `/admin` group, so none of
the `Authentication`/`Authorization` middleware at `:333-335` applies to them:

- `POST /printers/status` → `PrinterStatus.php`. Receives device health. Discards it.
- `POST /printers/sdp` → `Sdp.php`. `GetRequest` hands out one pending job's XML; `SetResponse` with
  `success="true"` marks that job `completed`. **There is no `else`** — a `success="false"` is read and dropped.
  The hand-out query has **no `ORDER BY`** (`:42-45`), so PostgreSQL returns an arbitrary row.

**An APCu ring buffer** of raw printer HTTP traffic exists — `Application\Services\PrinterRequestLog`
(`WINDOW_SECONDS = 300`, `MAX_ENTRIES = 500`), fed by `Middleware\PrinterRequestLogger`, shown at
`/admin/printers/requests`. It is **not** a source of truth: APCu is per-worker-pool so a read can miss another
worker's writes, it evaporates on restart, and it keys on `siteName` rather than on a printer. Useful as a
debugging view, unusable as a status.

---

## 0.2 What the live queue says — and what it does not prove

```
 status  | count |  oldest    |  newest
---------+-------+------------+------------
 pending |    37 | 2026-05-14 | 2026-10-09
```

By printer: **`Receipts` 24, `Pass` 13, `Bar` 0.** Every `printer` value resolves to a real printer (0 orphans).
Ids run 154–197 with gaps while the sequence sits at **526**, so roughly 480 jobs have existed historically.

**Zero `completed` rows exist.** It is tempting to conclude the queue has never printed anything. **That
conclusion is not supported**, and the spec will not rest on it: completion merely sets a status
(`Sdp.php:32-34`) on a row that `/admin/print-jobs/delete` can remove by hand, and the gaps in the id range show
rows have been removed. "No completed rows today" is equally consistent with completion never happening and with
completed rows being pruned.

**What the data does establish**, and it is enough to act on:

1. **37 jobs are stranded.** Five months of them. Nothing retries, nothing expires them, and nothing reports
   them: `/admin/print-jobs` queries only the **last hour**
   (`GraphQl/Types/AdminQueryType.php:79`, `PrintJobsRepository::findSince`), so the page renders **empty while
   the queue is jammed**. The owner has had no way to see this.
2. **`pending` means two different things** — "queued a second ago" and "handed to a device five months ago that
   never answered" — and nothing in the row distinguishes them.
3. **The asymmetry is the most informative fact on this page.** `Bar` accumulates nothing while 572 menu items
   route to it; `Receipts` and `Pass` accumulate everything. Since there is **no direct-print path** — every
   client posts to `/admin/print-jobs/create`, confirmed across 8 call sites — Bar's jobs must be leaving the
   queue and the other two's must not. The likely reading is that Bar's device polls and the other two do not.
   **This spec does not assume that. It makes it observable**, and the first day of data will settle it.

---

## 0.3 Goals, non-goals, anti-goals

**Goals**

1. A printer's reachability becomes a recorded fact, from signals the devices already send.
2. A print job can **fail**, can say how many times it was tried, and can carry the device's own error.
3. The queue stops blocking on one bad row, and stops handing out jobs in arbitrary order.
4. The 37 stranded jobs are resolved deliberately rather than printed five months late.
5. Nothing that prints today stops printing.

**Non-goals** — each is a separate piece of work, named here so it is not smuggled in:

- The Printers page itself, its three tabs, the edit drawer, routing, bill and ticket settings, paper width,
  beep, the fiscal card. The next sub-project.
- A settings store. There is **no `settings` table**; `app/settings.php:14-39` is a hard-coded array with no
  setter. The Tickets tab needs one and it is not this.
- The category→printer routing story (`menu_sections_printers` holds **0 rows of 72 sections**; all 859 live
  routes are per-item in a table with **no foreign keys** and 5 existing orphans).
- `/admin/printers/create` crashing (`CreatePrinter.php:29` calls a setter that assigns a dynamic property, so
  `is_receipt_printer` is never set and the insert dies on a not-null violation — reproduced in a rolled-back
  transaction). It blocks the **page**, not this.
- The 286 menu items (239 active) that the Menus page cannot save because its picker excludes utility printers
  (`MenuApiSupport.php:61,70` → 422 `Άγνωστος εκτυπωτής`).
- **Making a rename safe.** `UpdatePrinter.php:29` already lets the name be edited freely, and both the queue
  (`print_jobs.printer`) and now the recorded health are addressed **by name**, so a rename strands every
  pending job for that printer and detaches its history — and the device's hardware `ID` stops matching. This
  sub-project adds the unique index, which stops two printers sharing a name, and **deliberately stops there**.
  Rename-safety — blocking a rename while jobs are pending, cascading `print_jobs.printer`, or moving the queue
  to `printer_id` across all eight client call sites — belongs with the edit drawer that makes renaming a
  first-class action. **It is the page sub-project's first requirement**, written here so that page does not
  ship an easy rename over an unsafe one.

**Anti-goals** — failures even if the code works:

- **A status that claims more than it knows.** "Offline" and "never seen" are different statements. A printer
  that has never polled must say the second.
- **A badge derived from queue depth.** That is what the retired dashboard did.
- **Printing five-month-old bills.** Resolving the backlog must not spray paper.
- **Breaking printing to secure an endpoint.** See §1.6.
- **A threshold invented at a desk.** "Online means seen within N minutes" is a claim about the devices' poll
  interval, which is configured on the hardware and unknown to this codebase. See §1.1.

---

## 1. The design

### 1.1 What "online" can honestly mean

Three states, not two:

| State | Means | Source |
|---|---|---|
| **Seen** | the device contacted us within the freshness window | `last_poll_at` or `last_seen_at` is recent |
| **Not seen** | it contacted us before, but not recently | either timestamp is set but stale |
| **Never seen** | we have no information about this printer | both timestamps NULL |

**"Never seen" is not "offline".** A printer added five minutes ago, or one whose device has never been
configured to poll, is unknown — not broken. Presenting unknown as broken is the same overclaim this programme
declined on the Reports page, where the design asked for "Not on shift" and the data could not justify it.

**The freshness window is a measurement, not a decision.** SDP devices poll on an interval set on the device;
nothing in this repo knows it. So:

- `last_poll_at` is recorded from the first deployment, and the **primary thing the page later shows is "last
  seen 40 seconds ago"** — a fact, not a judgement.
- The derived badge uses `PrinterHealth::FRESHNESS_SECONDS`, a single named constant with a **documented default
  of 180**, chosen only because Epson's own default poll is commonly 30–60 s and three missed polls is a
  conventional threshold.
- **The constant carries a comment saying where the number came from and how to measure a better one.**

> **Settled, 2026-10-30.** This section shipped 180 marked PROVISIONAL, to be replaced by 3× a measured mean once
> there was a day of poll data. The owner cannot run the migrations — and therefore the measurement — on the
> production server, so **180 is now the accepted value**, and the test that pins it is a deliberate gate rather
> than the tripwire the final review flagged. The counters below still collect the data, and the query is still in
> the plan, if a measurement is ever wanted. What makes a default tolerable here is that the constant feeds
> **nothing but a display**: it is read only by `of()`, whose result is a badge shown beside the "last seen"
> timestamp, and no retry, routing, alert or write depends on it.

**How the interval is measured — corrected after the builder check.** An earlier draft said to take
`percentile(0.95, diff(last_poll_at))`. That is impossible: `last_poll_at` is overwritten on every poll, so it
holds no series to diff. Rather than ship a poll-event table or 9,000 log lines a day for a measurement used
once, two counters do it:

| column | meaning |
|---|---|
| `poll_count` | incremented on every `GetRequest` from this printer |
| `poll_counting_since` | set on the first poll and never touched again |

The mean interval is then `(now() - poll_counting_since) / poll_count`, readable with one query after a day and
needing no new table, no log and no sampling script. It is a **mean**, so it understates jitter — which is why
the multiplier is generous (3×) rather than tight, and the constant's comment says so.

A printer with `is_active = false` is reported as **inactive** and no badge is derived for it at all. `Test`
(id 12) is such a row today.

### 1.2 Schema

Two migrations, `migrations/add_printer_health_and_job_attempts.php` and `migrations/add_print_job_failed_at.php`,
both supporting `--dry-run` like every migration in this repo (`migrations/lib/migration_bootstrap.php`). The
second was added after the whole-branch review; §1.5 says why the column it adds turned out to be unavoidable.

**On `printers`** — all nullable, because "we have never heard from this device" is a real and common state:

| column | type | null | meaning |
|---|---|---|---|
| `last_poll_at` | `timestamptz` | yes | the last `GetRequest` from this printer's device |
| `last_seen_at` | `timestamptz` | yes | the last `SetStatus` from this printer's device |
| `last_status` | `varchar(32)` | yes | the worst severity in that payload, e.g. `INFO`, `WARNING`, `ERROR` |
| `last_error` | `varchar(255)` | yes | the device's own text for the worst non-INFO entry |
| `poll_count` | `integer` | no (`0`) | every `GetRequest`, for the interval measurement in §1.1 |
| `poll_counting_since` | `timestamptz` | yes | set on the first poll, never updated |

**On `print_jobs`**:

| column | type | null | default | meaning |
|---|---|---|---|---|
| `attempts` | `integer` | no | `0` | incremented each time the job is handed to a device |
| `last_attempted_at` | `timestamptz` | yes | — | when it was last handed out |
| `error` | `varchar(255)` | yes | — | the device's own failure text |
| `failed_at` | `timestamptz` | yes | — | when the job became `failed` — **not** when it was created (§1.5) |

And `PrintJobStatus` gains a third case, **`failed`**.

`failed_at` is nullable and **nothing backfills it**: the rows failed before it existed have no recorded failure
time, and NULL is the honest value for them. `PrintJob::markFailed()` is the only transition into `failed`, so no
writer can set the status and forget the time; a unit test reads `src/` to keep it that way.

**The retry model is adapted from `Api/AckEcrJob.php:32-44`, not copied** — an earlier draft of this document
said "copied, not invented" and that was wrong. ECR increments `attempts` on the **ack**, because for ECR the
hand-out and the result are the same request. In SDP they are two separate requests, so the counter cannot sit
in the same place. What is taken over is the shape and the ceiling: `attempts`, `last_attempted_at`, the
device's `error`, and giving up at 5 — named once as `PrintJobRetry::MAX_ATTEMPTS = 5`.

**The 37 stranded jobs.** The migration marks every `pending` job older than **48 hours** as `failed`, with
`error = 'stranded: queued before printer health was recorded'`. Printing a five-month-old bill is worse than
failing it, and the owner needs to see what was lost rather than hear it come out of a printer. The migration
**reports the count by printer** before and after, and `--dry-run` prints those counts and rolls back. 48 hours
rather than 1 so that a genuinely recent job in flight during the deploy is not failed under the device's feet.

**Two schema defects found by the audit are fixed in the same migration**, because they are the identity story
this feature records against:

- **`printers.name` is declared `unique: true` in the entity (`Printer.php:28`) and has no unique index in the
  database.** Two printers can share a name today, and since the queue is addressed **by name**, two same-named
  printers make every job for them ambiguous — including the health we are about to record. A unique index is
  added. The migration reports any existing duplicates first and **refuses** rather than failing on the index
  (there are none today; this is the guard, not a prediction).
- **`printer_type` is nullable in the database and a non-nullable enum in the entity (`Printer.php:34`)**, so a
  NULL row would throw on hydration. The column becomes `NOT NULL DEFAULT 'server_direct_print'`. All 4 rows
  already hold that value.

`printer_address` is left alone: the entity types it `?string` against a `NOT NULL` column (`Printer.php:31-32`),
which is a mismatch in the harmless direction and belongs to the page's sub-project, where the field becomes
editable.

### 1.3 `PrinterStatus` persists what it already receives

`src/Application/Actions/PrinterStatus.php`. The payload identifies the device; the handler resolves it to a
printer **by name**, which is the only identifier the device sends, and:

- stamps `last_seen_at = now()`;
- records `last_status` as the **worst** severity in the payload, not the first — a payload with an `INFO` and
  an `ERROR` is an error;
- records `last_error` as that entry's text, truncated to the column;
- clears `last_error` and sets `last_status = 'INFO'` when every entry is `INFO`, so a printer that recovers
  stops reporting an old fault.

If the name resolves to no printer the request is still answered normally and the fact is logged — a device
reporting under an unknown name is information, not an error to throw at it.

The comment that says "sort it out in the future" is deleted along with the behaviour it describes.

**Nobody has ever seen a real `SetStatus` payload, and this handler is written for that.** The builder check
established there is no captured sample anywhere: the only use of `$requestParams['ID']` in `PrinterStatus.php`
is inside the commented-out block, `PrinterRequestLog` keeps a 300-second APCu window, and nothing in `logs/`
contains `SetStatus` or `servicestatus`. So three things in §1.3 are guesses, and the handler must behave well
when a guess is wrong rather than assume it is right:

- **It may not carry `ID` at all**, or may not carry the printer's *name*. The coupling between the device's
  `ID` and `printers.name` is **inferred**, not proven — the one piece of evidence is that `Bar` has no backlog
  while the other two do. So: resolve by `ID` if present; if it is absent or resolves to nothing, **log the
  whole body once** (capped, and rate-limited to one per printer per hour) and answer normally. That log *is*
  the capture — the sample arrives from production without a separate capture phase, and the owner is not asked
  to wait a day before any code ships.
- **The severity vocabulary needs a total order and a rule for the unknown.** The order is
  `INFO < WARNING < ERROR`, and **an unrecognised severity sorts as worse than `ERROR`** — an unknown fault is
  not a mild one — with the raw value stored in `last_status` so the vocabulary can be learned from real data.
- **§0's "paper-out, cover-open, offline" may be structured rather than free text.** If those arrive as their
  own attributes or a sibling element, `last_error varchar(255)` is the wrong shape for a later "paper out"
  chip. The column therefore holds the device's own text **verbatim** rather than anything parsed, and the page
  sub-project decides whether to promote a structured field once a real payload has been seen.

**And the outcome this phase may produce is "nothing has ever contacted us".** If no device polls — which the
37 stranded jobs are consistent with — then every printer reports `neverSeen` and the feature's first finding
is that the whole SDP path is dead. That is a discovery, not a failure of this work, and the page must be able
to say it without looking broken.

### 1.4 `Sdp` stamps the poll, records the failure, and orders the queue

`src/Application/Actions/Sdp.php`:

1. **`GetRequest` stamps `last_poll_at`** on the printer whose name matches `ID`, before any job is selected.
   This is the liveness signal with the best coverage, because it arrives whether or not there is work.
2. **The job selection gains `ORDER BY created_at ASC, id ASC`** and excludes `failed`. Oldest first, so the
   queue is a queue.
3. **Handing a job out increments `attempts` and stamps `last_attempted_at`.** This is what makes a
   non-answering device visible: today such a job stays `pending` forever and blocks the head of the line;
   after this it is retried up to the ceiling and then fails.
4. **A job in flight is withheld.** The selection also skips any job whose `last_attempted_at` is within
   `PrintJobRetry::IN_FLIGHT_SECONDS` (60). Without this, the hand-out and the device's `SetResponse` being two
   separate requests means the **next poll seconds later matches the same row** — and a device whose response
   never arrives would print the same bill up to five times. Duplicate bills coming out of a printer is the
   worse failure, and §0.3's anti-goals say so; a job holding the head of the queue for 60 s is the lesser
   evil. This also makes the head-of-line test honest, because without the withholding "one failing job does
   not block the one behind it" would only be true minutes later.
5. **`attempts` counts hand-outs, and nothing else.** `SetResponse success="false"` records the error but does
   **not** increment, so one real attempt costs exactly one. Had both paths incremented, `MAX_ATTEMPTS = 5`
   would have meant two or three real tries — a ceiling that does not mean what it says.
6. **A job at or past `MAX_ATTEMPTS` is marked `failed`** and skipped, so one bad job cannot wedge the queue.
6b. **A job too old to be real is never handed out, and is `failed` on the first poll that arrives instead.** The
   selection carries `created_at >= now - PrinterHealth::STRANDED_AFTER_SECONDS`, the exact complement of
   `isStranded()`, and a sibling query (`strandedFor`) hands the rows past it to the same failure path with a
   reason of their own. Without this, §0.3's anti-goal — "**Printing five-month-old bills.** Resolving the backlog
   must not spray paper" — was answered for *reporting* and not for *printing*: a printer dead for three weeks,
   once repaired, was answered with the **oldest** job and drained three weeks of bills and kitchen tickets
   chronologically at one every sixty seconds. The branch had built and named the predicate that prevents this and
   used it only to colour a badge. **This is the one deploy-day surprise in this sub-project**: reconnecting a
   long-dead printer now prints nothing and marks the backlog failed, which is the intended behaviour.
   The write happens on a **device poll**, which already writes, so it is not the write-on-read §1.5 refuses; and a
   printer no device ever contacts keeps its jobs `pending`, which is correct, because the pending clause is
   unbounded and they stay visible as stranded until a device actually appears.
7. **`SetResponse` with `success="false"` is recorded** — `error` from the device's own text, and `failed` once
   the ceiling is reached. This branch does not exist today at all.
8. **`SetResponse` guards its lookup.** `Sdp.php:29-34` calls `find()` on a `printjobid` from the request and
   uses the result without a null check, so an unknown or malformed id is a 500. It becomes a logged no-op.

### 1.5 What the API publishes

No new page in this sub-project, but the facts must be reachable, and the existing GraphQL printer type is what
every app already reads (`GraphQl/Types/PrinterType.php:20-26`). It gains `lastPollAt`, `lastSeenAt`,
`lastStatus`, `lastError` and a derived `health` enum of `seen | notSeen | neverSeen | inactive`.

The derivation lives in **one** place — `Domain\Services\PrinterHealth` — so the page, GraphQL and any later
API cannot disagree about what "seen" means. This programme has paid twice for a rule that existed in two
copies with different guards.

**GraphQL only. `/admin/api/printers` belongs to the page sub-project**, with the serializer, the
`user_permissions` row and the migration that CLAUDE.md's conventions require for a `/admin/api/<section>`.
Shipping that endpoint here would mean a second migration and a permissions row for a page that does not exist
yet, and this sub-project is server-only by §0's own scope.

**The legacy `/admin/print-jobs` template gets the minimum that makes the widened query legible**, and no more:
`src/templates/admin/print_jobs.twig` renders badges for `pending` and `completed` only, so on day one every one
of the 37 `failed` rows would show a **blank status cell**; and its subtitle still reads "της τελευταίας ώρας",
which the change makes untrue. A `failed` badge and a corrected subtitle. Everything else about that page —
including that it re-queries every 1.5 s and that `UpdatePrintJob` exposes `PrintJobStatus::cases()` and will
therefore offer `failed` as a hand-settable value — is left for the page sub-project, recorded here so it is a
decision rather than an oversight.

`/admin/print-jobs` is widened from the last hour to **the last 24 hours, plus every `pending` job regardless of
age, plus `failed` jobs from the last 7 days**, so a jam is visible. That is a small change to
`PrintJobsRepository::findSince` and the single most useful thing the owner gets on day one. Pending is
unbounded because an unbounded pending row *is* the jam; failed is bounded because otherwise the view opens
with old strandings forever, which is the kind of permanent noise that hid the jam in the first place.

**The failed window counts from the failure, which is why `print_jobs.failed_at` exists after all.** An earlier
ruling declined the column and keyed the 7-day window on `created_at`, on the premise that every failure this
system can produce happens minutes after the job is created. That premise is false for the one case that matters
most. A job that sat `pending` through a three-week outage and is then failed — by the retry ceiling once the
device comes back, or by §1.4's stranded-on-contact sweep — was created three weeks ago, so it matched none of the
three clauses and **disappeared from the page at the exact moment it stopped being recoverable**, with no record
anywhere else of what was lost and no window in which the owner could have seen the transition. Keying the window
on `last_attempted_at` instead would have fixed only half of it: a job failed for being stranded was never handed
out, so that column is NULL on it too, and it would have been invisible again by the same bug through a different
door. So: a nullable `failed_at timestamptz`, written by **every** transition into `failed` — the entity names that
transition `markFailed()` and nothing else may perform it — and the third clause becomes `status = failed AND
failed_at >= now - 7 days`. The rule now says what this section always meant: **a failure is visible for seven
days after it failed**, whatever it was about the job that failed.

**The 37 keep NULL, and that is not a gap.** The 37 migration-failed jobs were created between 2026-05-14 and
2026-10-09; nothing recorded when they were failed, so `migrations/add_print_job_failed_at.php` backfills nothing
and NULL fails the `>=` comparison naturally. Writing `created_at` into a column meaning "when this failed" to
reach a display outcome would be a fiction the page then shows as a fact. They stay off `/admin/print-jobs`, which
is the outcome this section argues for: nobody is waiting for them, the owner has their content from the migration
output and the audit, and listing them would be the permanent noise that hid the jam in the first place. On the day
the owner opens the page it can legitimately be empty, so the template says so in a line instead of rendering a
bare table.

**A `pending` job that is never handed out is reported as stranded, and nothing writes to make that true.**
`attempts` only moves when a device polls, so the exact condition that produced the 37 rows — a printer that
does not poll at all — would still produce `pending` rows that nothing ages out, and the migration's 48-hour
rule runs **once**. The next jam would be invisible again.

The fix is to **derive it, not store it**: `PrinterHealth` (and the serializers over it) classify a `pending`
job older than `STRANDED_AFTER_SECONDS` as **stranded**. No scheduler, no write-on-read, no cron — and there is
no server-side scheduler in this repo to use anyway, the only cron being the external `ecr-agent`. A read that
mutates rows is a trap in a 1.5-second polling page, and a derived state cannot drift from the data it is
derived from. The same reasoning as the `health` enum in this section: one place decides what a word means.

### 1.6 Authentication, without breaking printing

The two endpoints take no authentication at all, and this sub-project **gives them write access to the
database** — recording health and failing jobs. That turns "anyone who can reach the host can drain your queue"
into "anyone who can reach the host can forge your printers' health and fail your jobs". It has to be addressed
in the same change that creates the exposure.

It cannot be addressed by simply requiring a secret, because **the devices are configured on the hardware**. A
guard that rejects unconfigured devices stops all printing until someone walks to each printer. That is worse
than the exposure it fixes.

So: **a shared secret in the URL, read from the environment, and inert until it is set.**

- `PRINTER_ENDPOINT_KEY` unset (the deployed state) → both endpoints behave exactly as today, and each request
  logs once per hour that they are unauthenticated. **No regression, ever.**
- Set → requests must carry `?k=<key>`; others are refused with 403 and logged.
- The key goes in the URL rather than a header because Epson SDP lets you configure the server **URL** and not
  much else.
- `app/.env.example` documents it, and the deploy notes say in so many words: **set the key only after
  reconfiguring every device's server URL**, and that the devices' `ID` must equal the printer's name — an
  invisible coupling that already exists and that this spec does not change.

An IP allowlist was considered and rejected as the primary guard: the devices sit on a LAN whose addressing the
owner may change, and a wrong allowlist fails in the same way a wrong key does, with no way to notice except
paper not coming out.

**The check lives in the two actions, not in middleware.** Middleware would be the tidier place, but
`tests/Support/ApiTestCase.php` invokes actions directly and bypasses middleware entirely — the only precedent
for testing at that layer is `tests/Functional/TokenAuthenticationTest.php`. Putting the guard in the actions
makes it testable with the harness the repo already has, and it cannot be bypassed by a future route being
registered outside whatever group the middleware is attached to, which is exactly how these two endpoints came
to be unauthenticated in the first place (`app/routes.php:175-178`, outside the `/admin` group whose middleware
sits at `:333-335`).

---

## 2. Testing

The repo's conventions apply: PHPUnit with `tests/Support/DatabaseTestCase.php` wrapping each functional test in
a rolled-back transaction, and `Tests\Support\QueryLog` for statement counts.

What must be pinned, and why each one is a population that can coincide if the fixture is careless:

1. **A `GetRequest` stamps `last_poll_at` even when there is no job to hand out.** The no-work path is the
   common one, and a fixture with a job waiting cannot tell the two apart.
2. **The worst severity wins.** A payload with `INFO` then `ERROR`, and the same payload reversed, must both
   record `ERROR` — a fixture with one entry cannot distinguish "worst" from "first" or "last".
3. **Recovery clears the error.** An `ERROR` payload followed by an all-`INFO` one leaves `last_error` NULL.
4. **A job is handed out oldest-first.** Three jobs with distinct `created_at` and ids deliberately **not** in
   creation order, so a fixture cannot pass by accident of insertion order.
5. **Attempts accumulate and the ceiling fails the job**, and a `failed` job is never handed out again.
6. **One failing job does not block the one behind it** — the head-of-line test, with two jobs where the first
   exhausts its attempts.
7. **`SetResponse success="false"` records the device's text**; an unknown `printjobid` is a no-op, not a 500.
8. **A printer that has never polled reports `neverSeen`, not `notSeen`.** Both timestamps NULL versus a stale
   timestamp — the distinction §1.1 exists for.
9. **An inactive printer derives no badge**, using `Test` (id 12) as the real shape.
10. **The endpoints are unguarded with the key unset and refuse with it set**, in both cases for both endpoints.
11. **The migration's stranding rule**: a job 47 hours old survives, one 49 hours old fails, and the boundary is
    asserted from both sides.
12. **`findSince` shows a stranded job.** A `pending` job older than 24 hours must appear; this is the
    behaviour whose absence hid the jam. And a `failed` job older than 7 days must **not** appear, so the
    bounded half is pinned too — a fixture with only recent failures cannot tell the two rules apart.
13. **A job in flight is withheld and then retried.** Handed out, then a second `GetRequest` within
    `IN_FLIGHT_SECONDS` gets **nothing**; after the window it is handed out again with `attempts` at 2. The
    duplicate-bill case from §1.4.4, and a fixture whose second poll is outside the window cannot see it.
14. **`attempts` counts hand-outs only.** A `SetResponse success="false"` leaves `attempts` where the hand-out
    put it, so five hand-outs mean five tries and not two.
15. **A `SetStatus` with no `ID`, and one whose `ID` matches nothing, are both answered normally and logged
    once.** The unknown-shape path from §1.3 — and since that log is the only capture mechanism, a test that
    does not assert the log asserts nothing about it.
16. **An unrecognised severity sorts worse than `ERROR`** and is stored verbatim.
17. **`poll_counting_since` is set once and never moved**, while `poll_count` climbs — two polls apart must
    leave the first timestamp untouched, or the interval measurement in §1.1 silently reads zero.

Every assertion is against values the test seeded itself. The install's own 37 stranded jobs and 4 printers are
live data a test must not depend on — the Reports sub-project established that pattern and it holds here.

---

## 3. Migrations and deploy order

```
# 1. rehearse — prints the stranding counts by printer and rolls back
ddev exec php migrations/add_printer_health_and_job_attempts.php --dry-run

# 2. apply
ddev exec php migrations/add_printer_health_and_job_attempts.php

# 3. rehearse — prints the failed counts and confirms nothing is backfilled
ddev exec php migrations/add_print_job_failed_at.php --dry-run

# 4. apply
ddev exec php migrations/add_print_job_failed_at.php

# 5. composer, if dependencies moved
composer install
```

Step 4 is not optional and not deferrable: the `PrintJob` entity maps `failed_at`, so until the column exists
**every page and every query that touches a print job fails** (486 of the suite's tests error out on a database
without it). No front-end build: this sub-project ships no Vue.

**After deploying, before setting any key:** watch `last_poll_at` for a day. It answers the question §0.2 could
not — whether `Bar` polls and the other two do not — and it supplies the real poll interval for
`FRESHNESS_SECONDS`. **That measurement is part of the work, not an afterthought**, and the constant's comment
says so.

**The measurement has to run on the host the devices actually point at.** A day of `poll_count = 0` proves
"no device has ever contacted us" only there; on any other host it proves nothing whatsoever. This is a live
ambiguity and not a hypothetical: the DDEV install holds the owner's real `printers` and `print_jobs` rows, so
which host the hardware is configured against cannot be read off the data. Confirm it before reading the zeroes —
and if the answer is genuinely zero, `/printers/sdp` now logs a throttled line under `sdp:unexpected-connection-type`
or `sdp:no-connection-type` the first time anything reaches it with a shape we did not guess, which is how the two
causes of that zero are told apart.

**One sentence on the guard, because it changes the severity of leaving it inert.** `UpdatePrintJob` re-pends a job
without resetting `attempts` or `last_attempted_at`, so a device-failed job put back to pending is re-failed on the
next poll: the owner's "try this again" does nothing. The fix belongs to the Printers page sub-project (§4), but
until it lands, an unauthenticated caller on the LAN who fails the queue has not delayed the printing, they have
destroyed it. That is a reason to set `PRINTER_ENDPOINT_KEY` sooner rather than later, once every device's URL
carries it.

---

## 4. What this leaves for the page

The Printers page gets, from this:

- a real `health` per printer, with "last seen" as a fact and a badge as a derivation;
- a real reason for the red offline note — the device's own `last_error`;
- a **Try again** button with something to do: re-enqueue a `failed` job, which only exists because `failed`
  does;
- a queue view that shows a jam instead of an empty table.

It still needs, and this spec deliberately does not provide: the create path repaired, a role that distinguishes
kitchen from bar, a routing story that matches where routing actually lives, a settings store for the bill and
ticket options, paper width, beep, and a decision about the fiscal card, which can render nothing truthful
today.
