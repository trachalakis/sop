# Past Order: Thermal Print & PDF Export — Design

**Date:** 2026-06-30
**Status:** Approved (pending spec review)

## Goal

From the admin order-view page (`/admin/orders/view?id=`), let staff:

1. **Reprint a past order's receipt** to a thermal (receipt) printer.
2. **Export a past order's receipt to PDF**.

Both produce a receipt **identical** to the live customer receipt the waiter app already prints, and work for an order of **any status** (the typical case being closed/paid "past" orders).

## Constraints & Context

- Thermal printing is already **queue-based and client-rendered**. `orders_app/print_order_receipt.twig` draws the receipt onto a `<canvas>`, converts it to ePOS XML via `epson.ePOSBuilder`, and POSTs `{printer, xml}` to `/admin/print-jobs/create`. That creates a `pending` `PrintJob`; the physical printer polls `/printers/sdp` (`Sdp` action) and pulls the XML.
- That receipt logic is currently **inline** in `print_order_receipt.twig` and gated to `OPEN` orders only (`PrintOrderReceipt`).
- There is **no PHP PDF library** in `composer.json`. PDF will be generated **client-side from the same canvas**.
- Front-end libraries (vue, axios, lodash, epos) are **vendored locally** under `public/assets/js/`. jsPDF will follow the same pattern.
- The admin order-view (`view_order.twig`) currently renders a single order server-side via the `order` GraphQL query already used by the orders-app print page.

## Non-Goals

- No changes to the admin Orders **list** page (still a sample-data shell). Entry point is the order **view** page only.
- No server-side PDF rendering, no new PHP dependency.
- No new routes, no DB migration. The existing `/admin/print-jobs/create` endpoint, `PrintJob` queue, and `/printers/sdp` polling are reused unchanged.

## Architecture

### Component 1 — Shared receipt-builder module

**New file:** `public/assets/js/receipt-builder.js`

Extract the canvas/ePOS logic currently inline in `print_order_receipt.twig` into one reusable module so the live receipt and the past-order receipt cannot drift. It exposes (names indicative):

- Drawing helpers: `centerText`, `leftText`, `rightText`, `separator`, `addImage` (moved verbatim, parameterized on a `ctx` and a `y`-cursor held in a small state object rather than a module-global).
- `buildReceiptCanvas(ctx, order, family, options)` — clears the canvas, draws the full receipt for one family (header `table/family/HH:MM`, logo, grouped item lines with dotted price alignment, total, "Thank you!" footer, EN tips line), and returns the used pixel height. `options` carries `{ language, hasManyFamilies, logo, i18n }`.
- `canvasToEposXml(ctx, height)` — wraps the canvas image in `epson.ePOSBuilder` (addImage → addFeedLine(3) → addCut) and returns the XML string. Equivalent to the current `buildReceiptXml` tail.

The price/grouping helpers (`groupedOrderEntries`, `calculateOrderEntryPrice`, `familyOrderEntries`, `getTranslation`) move into the module as well, since both call sites need them.

**Refactor:** `orders_app/print_order_receipt.twig` is rewired to call this module. **No behavioral or visual change** — this is pure deduplication and is verified by comparing a live receipt before/after.

### Component 2 — Admin order-view enhancements

**Edited:** `src/templates/admin/view_order.twig`
**New:** an inline Vue controller on that page (mirroring the orders-app pattern).

- Add a toolbar to the page header with:
  - **Language switch** dropdown (same languages list).
  - **Family selection** buttons — shown only when the order has more than one family; defaults to all families selected.
  - **Print** control — a single button when there is one receipt printer, a dropdown when there are several (reusing the orders-app split-button markup).
  - **Export PDF** button.
- A Vue app (`#order-actions` or similar) `mounted()` fetches:
  - the order via the existing `order(id: …)` GraphQL query (id, table, adults/minors, orderEntryGroups → entries → menuItem/translations/printers, extras, cancellations), and
  - `languages` + `printers` via the existing cached query.
- The static server-rendered order breakdown below the toolbar stays as-is for reference (and the stray leftover `v-for` markup in the current `view_order.twig` is removed as part of this edit).

### Data flow

**Print** (per selected family):
1. `buildReceiptCanvas(ctx, order, family, opts)` → height.
2. `canvasToEposXml(ctx, height)` → XML.
3. `POST /admin/print-jobs/create` with `{ printer: printer.name, xml }` (existing `CreatePrintJob`).
4. Jobs for multiple families are fired in parallel (as the orders-app already does). On success, show an inline success toast/message; **do not** redirect.

**Export PDF**:
1. For each selected family: `buildReceiptCanvas(ctx, order, family, opts)` → height, then `canvas.toDataURL('image/png')`.
2. Add each as a **separate page** in a single jsPDF document (page sized to the receipt width/height), preserving the one-receipt-per-family convention.
3. Trigger download as `order-{id}.pdf`.

### Component 3 — jsPDF dependency

**New file:** `public/assets/js/jspdf.umd.min.js` (vendored, UMD build), loaded via `<script>` on the order-view page like the other local libs.

## Status handling

Print/export are available for an order of **any** status when opened in the admin view (the feature targets closed/paid past orders). The orders-app `OPEN`-only gate in `PrintOrderReceipt` is unchanged; this is a separate entry point.

## Backend impact

None beyond reuse:
- `CreatePrintJob` (`POST /admin/print-jobs/create`) — unchanged.
- `Sdp` (`/printers/sdp`) polling/queue — unchanged.
- `ViewOrder` / `order` GraphQL query — unchanged.

No new routes, no entity/schema changes, no migration.

## Testing / Verification

No automated test suite exists; verification is manual via DDEV:

1. **Refactor parity:** print a live order from the orders-app before and after the extraction; receipts must be byte-for-byte equivalent in layout.
2. **Past-order print:** open a closed order at `/admin/orders/view?id=…`, print to a receipt printer; confirm a `pending` `print_jobs` row is created with XML and that the receipt matches the live format. Confirm multi-family orders queue one job per selected family.
3. **PDF export:** export the same order; confirm a `order-{id}.pdf` downloads, one page per selected family, layout identical to the printed receipt.
4. **Language/family controls:** switching language and toggling families changes both the printed and exported output accordingly.

## Risks

- **Canvas state sharing:** the current code uses a module-global `y` cursor and a shared canvas. The extracted module must keep per-call state isolated so sequential family renders don't bleed. Mitigated by holding `y` in a per-render object.
- **jsPDF image sizing:** receipt canvas is 576px wide and variable height; the PDF page must be sized from the actual used height to avoid large blank areas. Page dimensions derived per family from the returned height.
