# Reports: print to a thermal printer — design

**Date:** 2026-12-04
**Scope:** a small feature on the existing Reports page (`/admin/reports`). The owner answered the open questions;
the decisions below are binding.

## Intent

Make the Reports **Print** button send the report to a **thermal printer of the owner's choice**, via the print
queue, instead of the browser's print dialog. The owner picks which active printer prints it.

## Decisions (owner-answered + my stated calls)

- **Replaces browser print.** The Print button no longer calls `window.print()`; it opens a **printer picker**,
  then composes a thermal ticket and queues it. (The `@media print` CSS and the "printed menu" line become dead
  for this path — leave the CSS, it harms nothing; the on-screen "which menu" line stays as a label.)
- **The picker offers ALL active printers** (owner's choice), not just utility — the till/kitchen printers included.
- **The ticket prints exactly the view + filters on screen** (overview vs per-waiter; the selected menu and period),
  like the removed CSV did. It composes from the `data` already loaded — no re-fetch of figures.
- **Ticket content = "Headlines + table"** (the preview the owner approved):
  - Header: `ΑΝΑΦΟΡΑ` + the period label (`periodLabel`), and the menu-filter name when a menu is selected.
  - **Headline figures**: exactly the KPI figures the current view's cards show, read from the same source the
    cards use (overview → `data.overview.kpis`: sales, tables, guests, per-guest, cancelled; the per-waiter view →
    `data.waiters.team`). Label + right-aligned value, one per line.
  - **A divider, then the breakdown table = the per-waiter rows** (name · tables/orders · sales): the overview uses
    `data.overview.waiters`, the per-waiter view uses `data.waiters.list` (the whole team, regardless of a selected
    waiter). This matches the approved preview.
  - No chart, no cancellations list. Money/counts formatted with the section's existing `reports.js` helpers
    (`money`, `count`) so the ticket agrees with the screen.
- **Queue path**: compose in the browser (canvas → ePOS XML) and `POST /admin/print-jobs/create` `{printer, xml,
  title:'Αναφορά · <period>'}` to the **one chosen printer** — the same `PrintJobCreator` door the Orders bill
  reprint and the shopping-list ticket use. Reports **queued**, never throws; a failure shows a status/toast.

## How it's built (the builder's calls)

- **Compose** mirrors the shopping-list `frontend/src/users/sections/shopping/ticket.js`: draw the report text on a
  **576px** canvas (header, KPI lines right-aligned, a rule, the per-waiter rows), then
  `ReceiptBuilder.canvasToEposXml(...)`. The composer scripts load on demand exactly as the Orders
  `frontend/src/admin/lib/billPrinter.js` loads them (`lodash.min.js` → `epos-2.24.0.js` → `translations.js` →
  `receipt-builder.js`, with a readiness check). **Extract that loader** from `billPrinter.js` into a shared
  `frontend/src/admin/lib/composerScripts.js` (`loadComposer()` / `composerReady()`) and have both `billPrinter.js`
  and the new report composer use it — one copy of the script list + readiness rule.
- **Active printers** are fetched on demand when the picker opens, via the GraphQL `printers` query (as
  `billPrinter.js` already does), filtered to `isActive`. No change to the Reports read payload.
- **Files**:
  - `frontend/src/admin/lib/composerScripts.js` (new, shared loader) + `billPrinter.js` (use it).
  - `frontend/src/admin/sections/reports/reportTicket.js` (new): `composeReportXml(data, period, filters, t)` →
    canvas → ePOS XML (pure of the network); `printReport(printer, …)` → compose + POST; failure → `{ok:false,reason}`.
  - `frontend/src/admin/sections/reports/PrinterPicker.vue` (new): a dialog listing active printers (one choice
    each), a Print action, a Cancel; reuses the admin drawer/overlay/dialog pattern. Shows a "no active printers"
    empty state.
  - `ReportsApp.vue`: `onPrint()` opens the picker (fetches printers); choosing a printer composes+queues via
    `reportTicket` and sets a transient status line ("Η αναφορά στάλθηκε στην ουρά" / a failure notice). Remove the
    `window.print()` call.
  - `messages/el.js`: the picker + status copy.
- **No server change** — read-only over existing data + the existing `/admin/print-jobs/create` endpoint, already
  permitted for the Reports page's roles (webmaster). No migration.
- **No client clock** (the structural `noClientClock.test.js` globs the section; the new files must stay clean — the
  ticket's period/label come from the payload, not `Date`).

## Tests

- `reportTicket.test.js`: with the composer + `api` mocked — `composeReportXml` is called with the right view/rows
  for overview vs waiters; `printReport` POSTs once to the chosen printer with title `Αναφορά · <period>`; a POST
  error → `{ok:false}` (no throw); it does NOT re-test the canvas bytes.
- `PrinterPicker.test.js`: renders one row per active printer; empty state with none; emits the chosen printer;
  Cancel closes.
- `ReportsApp.test.js`: Print opens the picker (not `window.print`); choosing a printer calls the composer/queue and
  shows the queued status; update/remove the old "calls window.print" assertion.
- `composerScripts.test.js`: the extracted loader lists the four scripts in order and `composerReady` checks the
  four globals (moved from `billPrinter.test.js`); `billPrinter` still green.

## Non-goals

- No paper-size / copies / per-section choice. No PDF. No sent/received status (reports "queued"). No change to the
  figures or to Reports' math — the ticket shows what the screen shows.
