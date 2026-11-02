# The Print Queue page — design

**Date:** 2026-11-02 · **Design file:** `design/08-back-office/BOPrintQueue.dc.html` (B9) · **Owner's intent:**
the moment this screen exists for is *diagnosis* — "a waiter says a ticket never printed: why?" — and *live
troubleshooting at a printer* — retry a job and watch the device pick it up or fail again. It is not a service
dashboard; nobody stares at it while things work.

## 0. What exists, verified on this install (2026-11-02)

### 0.1 The table and its one write path

`print_jobs` columns: `id`, `printer` (**the printer's NAME**, varchar 64, no FK), `xml`, `status` (varchar 64),
`created_at`, `attempts` (int, NOT NULL), `last_attempted_at`, `error` (varchar 255), `failed_at`. Rows today:
**37 `failed`** (the pre-liveness backlog, `failed_at` NULL by design) and **1 `pending`** (`#35249`, `Bar`,
created 2026-11-01 20:38 — the Printers-page test print). `PrintJobStatus`: `pending` / `completed` / `failed`.

The stored `xml` is an ePOS-Print document whose body is a **576-px-wide mono raster image** (base64 bitmap),
composed client-side by `receipt-canvas.js`. There are no text lines to show; there is an exact picture.

Jobs are created through **three** paths (the first draft said two; the builder check found the third):
`POST /print-jobs/create` (`Admin\CreatePrintJob`, body `{printer, xml}`), called from ~12 templates
(orders/users/take-out floor apps, receipts, recipes print, predict, shopping lists, view_order);
`Api\Printers\TestPrinter`; and the GraphQL **`createPrintJob` mutation** (`MutationType`), which the iOS app's
`PrintReceiptService.swift` uses. Permission row `/print-jobs/create`: `waiter, employee, shopping_lists_manager`.

### 0.2 The queue machinery (sub-project 8, do not rebuild)

`PrintJobsRepository::claim()` (raw-SQL compare-and-set), `PrintJobRetry` (5-attempt cap, 60 s withhold),
stranding (`PrinterHealth::STRANDED_AFTER_SECONDS`, 48 h — a stranded pending job is never handed out and is
failed on the next poll), `PrintJob::markFailed()` (the only setter of `failed`+`failed_at`),
`PrintJob::requeue()` (resets attempts/error/failed_at together — it deliberately has **no precondition of
its own**; the already-pending guard lives at each call site, `RetryJobs` today, and every new caller must bring
one),
`PrintJob::isRetryable()` (whether retrying can work), `PrinterHealth` (the one owner of
`seen|notSeen|neverSeen|inactive`). The Printers page already has per-printer Retry/Discard with
`queued.failed` vs `queued.retryable`.

### 0.3 The legacy pages this replaces

`GET /admin/print-jobs` (`Admin\PrintJobs`, last-24h + all pending + failed-within-7-days-of-`failed_at`),
`GET|POST /print-jobs/update` (`UpdatePrintJob`, can requeue), `GET|POST /print-jobs/delete`. All three retire.
`POST /print-jobs/create` **stays** — it is the floor's write path, and it gains a column.

## 0.4 Goals, non-goals, anti-goals

**Goals:** answer "why did this not print" with the error, the attempts, the printer's health and the exact
ticket image; make retry/cancel/move safe and legible; stay current without a manual refresh, pausable.
**Non-goals:** a per-attempt event log (the columns tell the story; no event table); live badges on other pages
(the sidebar count is as-of page load); CloudPRNT-specific handling; any change to what the composers draw.
**Anti-goals:** printing history by accident (retry must stay gated on `isRetryable()`); a delete where evidence
was wanted (hence `cancelled` as a status); load on the device poll path (pruning never runs there).

## 1. Decisions

### 1.1 The page

`/admin/print-jobs` becomes the Vue section `frontend/src/admin/sections/print-queue/` on `bo_skeleton.twig`
(action `Admin\PrintQueue` rendering props = the `GET /admin/api/print-jobs` payload, so first paint and first
poll cannot disagree — the Printers page's pattern). The legacy list/update/delete actions, routes and templates
are deleted. URL state: `?chip=&job=`. Sidebar: the existing "Εκτυπώσεις" link in `bo_shell.twig` (it already points at `/admin/print-jobs`,
`activeNavLink` `printJobs`) is **renamed** "Ουρά εκτύπωσης" and gains the design's badge (pending+failed count,
red when any failed), rendered **server-side at page load on every back-office page** — current at load, never
polled outside this page. The badge renders wherever the link renders, under whatever visibility rule the shell
already applies to its links; one indexed count query per admin page load is the whole cost.

### 1.2 Statuses and chips

Five chips: **Pending / Failed / Printed / Cancelled / All**, counts from the payload. "Printing" is not a
stored status: a `pending` job with `attempts > 0` whose last hand-out is within the queue's 60 s withhold
displays as *Τυπώνεται* (in flight); confirmation is the device's `SetResponse`, which marks `completed`.
A new enum case **`cancelled`** joins `pending|completed|failed` (varchar column — no DDL for the value itself).

### 1.3 New columns, and who writes them (migration, §3)

- `title` varchar(255) NULL — the human line ("Κουζίνα · Τραπέζι 7 · γύρος 2"). Written by the **client** with
  the XML in `POST /print-jobs/create` (each calling template adds one `title` field to a POST it already
  makes; the composers already hold the table/round/order context), by `TestPrinter` ("Δοκιμαστική σελίδα"),
  and accepted as a new **optional** argument of the GraphQL `createPrintJob` mutation. Retitling the ~12
  templates is **in scope** (the decision is worthless if nothing writes titles); the title wording for the
  non-table callers (shopping list, recipe, predict, bill) follows the design's examples and is the builder's.
  **The iOS app is out of scope**: its jobs stay untitled until it passes the argument — acceptable, the
  fallback line exists for exactly this.
  A row without one — all 38 existing, and any stale-client job — shows printer + id + time.
- `created_by` varchar(64) NULL — **server-side** from the session user in all three creation paths;
  no client change, no trust in the body.
- `cancelled_at` timestamptz NULL, `cancelled_by` varchar(64) NULL — written only by the cancel action.
- An index on `(status)` — the badge counts on every admin page load and the prune's selection both want it.

### 1.4 Live

The page polls `GET /admin/api/print-jobs?chip=` every **5 seconds** (the design's figure). The list payload
carries the **selected chip's rows only**, plus all five counts — and never `xml` (25–48 KB per job on live
rows; forty of those every 5 s is not a poll). The drawer reads `GET /admin/api/print-jobs/{id}`, which carries
the full row including `xml`, is re-fetched on each tick while open, and serves **any** id — so a pasted
`?job=` link opens a job that has left every window. **Pause freezes the list,
not the polling**: while paused the page keeps fetching, applies nothing, and the banner counts what arrived
("3 νέες εργασίες από τις 21:47 — δεν εμφανίζονται. Η εκτύπωση συνεχίζεται κανονικά"); *Refresh once* applies
one fetch and stays paused; *Resume* applies and resumes. Opening the drawer does not pause; the drawer's job
updates in place (the troubleshooting moment is exactly this). The poll is one indexed read; no SSE/websocket —
nothing in this stack justifies them over a 5 s poll.

### 1.5 The list

Columns per the design: title (or the fallback line) + id; printer with an offline dot from `PrinterHealth`
(the worst two states only — `neverSeen`/`notSeen`; `inactive` shows as parked text, not a red dot); status
chip; created + relative time; actions. Default chip: **Pending**. The windows, per chip — retention (§1.7)
is what keeps them honest, and the legacy page's 24-h blanket dies with it:

| Chip | Lists | Day one |
|---|---|---|
| Pending | every `pending` row, any age | 1 |
| Failed | every `failed` row still in the table — including the 37 NULL-`failed_at` backlog rows, until cancelled | 37 |
| Printed | `completed` within 24 h **by `COALESCE(last_attempted_at, created_at)`** — the clock retention already uses; `created_at` alone would make a retried old job vanish at the printer (amended at Task 3's fix round) | 0 |
| Cancelled | every `cancelled` row still in the table (≤ 7 days by retention) | 0 |
| All | the union of the four | 38 |

The GraphQL `printJobs` query and `findSince()` keep serving their existing consumers unchanged.

### 1.6 Actions, and the one ownership change to the Printers page

- **Retry** (failed, `isRetryable()` only): `requeue()`. **Retry all failed** retries the retryable ones and
  reports "X στάλθηκαν ξανά · Y δεν μπορούν (παλιές — ακυρώστε τις)".
- **Cancel** (pending or failed): sets `cancelled` + `cancelled_at`/`cancelled_by`. Never deletes.
- **Nothing moves or cancels a job in flight.** While a row shows *Τυπώνεται* (handed out within the 60 s
  withhold), Cancel and Move answer **409** and the buttons are disabled with the reason — the device may be
  mid-print, and a Move that resets `last_attempted_at` would let the second printer claim what the first is
  printing: a duplicate kitchen ticket gets a dish cooked twice. The window is a minute; waiting is the feature.
- **Send to another printer** (failed, or pending-not-in-flight): sets `printer` to the other name **and**
  requeues, in one transaction; offered only for **active** printers (any raster prints anywhere — roles are
  gone and `is_receipt_printer` shapes composition, which already happened), never the job's own printer (422),
  and **refused for a stranded job** exactly as Retry is — moving history onto a healthy printer is how a
  five-month-old bill gets printed (claim 2).
- **A late device success wins, and `Sdp` is not edited.** `Sdp` already marks a job `completed` on
  `SetResponse success=true` whatever its status — deliberate, the paper exists. A job cancelled in the race
  window therefore flips to `completed` while **keeping** `cancelled_at`/`cancelled_by`, and the drawer's
  history shows both ("cancelled 21:47 · the device printed it 21:47"): that hybrid is the diagnosis, not a
  bug. This costs zero code in the hot path.
- **Print again** (completed/cancelled): a **new row**, same xml/title, `created_by` = the session user —
  history is not rewritten.
- **Clear printed** deletes every `completed` row in the **table** (not the 24-h view), behind a confirmation
  naming that table-wide count.
- **The Printers drawer's *Discard* becomes a cancel under the hood** (same button, dialog copy retouched):
  with `cancelled` in the schema, a hard DELETE of a failure the owner may be asked about next week is the
  wrong default everywhere. After this, **no individual job is ever DELETEd except by retention and Clear
  printed**, and `DeletePrinter`'s 409 guard counts pending+failed exactly as before (cancelled rows do not
  block a printer delete — adjust its counts to exclude them).

### 1.7 Retention: prune on write, never on the poll path

`completed`/`cancelled` rows older than **7 days** are deleted inside the same transaction as: a job creation
(all three paths — `CreatePrintJob`, `TestPrinter`, the GraphQL mutation — through one shared helper), or any
queue-page write action. Age is `cancelled_at` for cancelled rows and `COALESCE(last_attempted_at, created_at)`
for completed ones — there is no `completed_at`, and a job that waited days before printing should get its seven
days from the print, not the order. **Never** in the SDP/status device endpoints
— those are the hot path and unauthenticated. The footer states the rule. `failed` rows are never pruned
(evidence; they leave by Cancel → 7 days later by prune).

### 1.8 The drawer

Status/printer (with health + timestamp)/created/sent-by/attempts/error, the **ticket preview rendered from the
stored raster** (decode the ePOS `<image>` base64 mono bitmap onto a canvas — pixel-true; a job whose xml holds
no image shows the raw size and a "no preview" line), a **derived** history (created → attempt N at
`last_attempted_at` → failed/cancelled, from the columns; no event table), Send-elsewhere, and the row's
actions. The drawer is keyed by `?job=` so a link to a specific failure can be pasted into a chat.

### 1.9 API and permissions

`GET /admin/api/print-jobs?chip=` (the chip's rows + all counts + printers' health + `serverNow`);
`GET /admin/api/print-jobs/{id}` (one row, with `xml`);
`POST /admin/api/print-jobs/{id}/retry|cancel|move|print-again`; `POST /admin/api/print-jobs/retry-all`;
`POST /admin/api/print-jobs/clear-printed`. JsonResponse conventions; writes carry `X-Requested-With`.
A migration inserts **both** cells — `/admin/print-jobs` and `admin/api/print-jobs` (the unanchored-regex rule
covers the subpaths, per the Printers precedent) — copying roles from the legacy `/admin/print-jobs` row; **no
such row exists on this install**, so both arrive with no roles, the page is webmaster-only until the Staff
matrix grants it, and the script says so. It also removes any rows for the retired `/print-jobs/update` and
`/print-jobs/delete` paths if present. `/print-jobs/create` keeps its row unchanged.

## 2. Testable claims (write the tests from these, before the fixtures)

1. A `pending` job with attempts>0 within the withhold displays *Τυπώνεται*; past it, *Σε αναμονή* again.
2. Retry is offered iff `isRetryable()`; a stranded job's only actions are Cancel (and Send-elsewhere, which
   must **refuse** a stranded job rather than launder it onto a healthy printer — new rule, pin it).
3. Cancel never deletes; the row keeps xml, error and attempts, and gains cancelled_at/by.
4. Move changes `printer` and requeues in one transaction; the target must exist, be active, and differ from
   the job's own printer; the job's attempts reset (it calls `requeue()`, **bringing its own guards** — the
   entity has no precondition); the move re-reads the target name inside the transaction.
4b. A job in flight (pending, handed out within the withhold) answers **409** to Cancel and Move; past the
   withhold both work. The fixture must set `last_attempted_at` on both sides of the line.
4c. A cancelled job that the device then confirms flips to `completed` and keeps `cancelled_at`/`cancelled_by`;
   `Sdp`'s diff for this sub-project is empty.
5. Prune deletes only `completed`/`cancelled` older than 7 days, never `pending`/`failed`, and never runs in
   `Sdp`/`PrinterStatus`.
6. The badge counts pending+failed only, and the 37 backlog rows count in it until cancelled. *(Amended at the
   final review: the owner sees **38** on day one — 37 failed + 1 pending — and the page has no bulk cancel; the
   backlog clears through the Printers cards' Discard, which cancels.)*
7. `POST /print-jobs/create` without `title` (stale client) still creates the job — title is never required —
   and the GraphQL `createPrintJob` mutation without its new optional argument behaves identically (the iOS
   app's calls are exactly that).
8. Day-one: with no code change to composers deployed yet, the page lists and retries exactly what the legacy
   page could; the title column being NULL everywhere changes no behaviour.
9. The raster preview renders the exact stored bitmap (fixture: a tiny known bitmap; assert pixels, not size).
10. `Clear printed` touches only `completed`; the confirmation names the count it will delete.

## 3. Deploy order

1. `cd frontend && npm ci && npm run build`; `composer install`.
2. `ddev exec php migrations/add_print_job_title_cancel_and_retention.php` — **before** the code, the repo's
   normal order (the entity maps the new nullable columns). `--dry-run` prints the counts.
3. `ddev exec php migrations/add_api_permissions_for_print_queue.php`.
4. Deploy. Old cached floor bundles keep POSTing `{printer, xml}` — legal forever (claim 7).

## 4. Left to the builder

Greek copy beyond the strings quoted here (follow `el.js` conventions, `|_` literals in Twig); the exact raster
decoding (read `receipt-canvas.js`'s encoder — it is the inverse); chip/badge colours from the design's tokens;
how the paused-arrivals count is computed (payload ids vs shown ids is enough); pagination if the 24 h window
ever exceeds a screen (the design shows none — a count line and the chips are the instrument).
