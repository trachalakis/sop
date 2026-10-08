# iOS Order Printing — Design Spec

**Date:** 2026-10-08
**Status:** Approved design, pre-plan
**Slice:** native SwiftUI print-receipt screen for the Orders iOS app, replicating the web orders-app `print_order_receipt` page.

## Goal

Let a waiter, from the Orders iOS app, select which family/families of an open
order to print, pick a receipt printer and a language, and enqueue the receipt
exactly as the web orders-app does — producing the identical ePOS payload and
going through the identical server-side print pipeline. No device talks to a
printer directly; nothing in the backend changes.

## Standing Constraints (carried from prior slices)

- The web orders app, its routes, its Twig/Vue templates, and the
  backend/GraphQL schema **must not be modified**. Mobile and web run
  simultaneously on shared data through the token-guarded `/api/graph-ql`.
- iOS uses **only** the bearer-token `POST /api/graph-ql` endpoint.
- **No client-side (device → printer) printing.** iOS enqueues a print job
  through the server; the physical EPSON printer collects it via Server Direct
  Print. This is exactly how the web works.
- Native app stays Swift 6 / SwiftUI / iOS 17, XcodeGen, URLSession +
  `GraphQLClient`, `@Observable` view models, XCTest + `MockURLProtocol`.

## Backend — already in place, read-only

Nothing here is modified; it is documented so the plan can rely on it.

- **`createPrintJob(printer: String!, xml: String!): Boolean`** —
  `src/Application/GraphQl/Types/MutationType.php:308`. Guarded by
  `assertOrdersRole` (same guard `processPayment` uses, so the iOS token user
  qualifies). Creates a `PrintJob{printer, xml, status: pending, createdAt}`.
  Returns `true`.
- **`printers { id name printerAddress isReceiptPrinter isUtilityPrinter }`** —
  query on `AdminQueryType` (`AdminQueryType.php:66`), the type the API endpoint
  (`src/Application/Actions/Api/ApiGraphQl.php`) wires for `query`. Receipt
  printers are those with `isReceiptPrinter == true`.
- **Server Direct Print** — the physical printer polls `POST /printers/sdp`
  (`src/Application/Actions/Sdp.php`): on `GetRequest` the server returns the
  oldest `pending` job's XML and `printjobid`; on `SetResponse` it marks that
  job `completed`. Entirely server ↔ printer; the app is not involved after
  `createPrintJob`.

### The `xml` payload

The web builds `xml` by drawing the receipt onto an HTML `<canvas>` and
converting that canvas image to ePOS raster XML via the EPSON ePOS SDK
(`epson.ePOSBuilder().addImage(...)`). So the payload is a **rasterized image**
wrapped in ePOS-Print XML plus feed/cut commands — not structured text. iOS must
produce the same kind of payload.

The exact payload the current web code produces (default builder: `force`
false, `halftone` 0, `brightness` 1):

```
<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image width="576" height="H" color="color_1" mode="mono">BASE64</image><feed line="3"/><cut type="feed"/></epos-print>
```

**iOS reproduces this payload natively (no ePOS SDK).** The three SDK methods the
web uses (`addImage`, `addFeedLine(3)`, `addCut(CUT_FEED)`) and `toString()` are
thin and fully deterministic; the only real logic is the image raster encoding,
reverse-engineered verbatim from `epos-2.24.0.js`:

- **`toMonoImage(pixels, halftone=0, brightness=1)`** — 8×8 Bayer ordered dither.
  For each pixel: luminance `v = R*0.29891 + G*0.58661 + B*0.11448` (receipt is
  fully opaque, so the SDK's alpha term and the `pow(…, 1/brightness)` are
  no-ops at brightness 1); threshold `t = BAYER8[y & 7][x & 7]`; the pixel is
  black when `v < t`. Pack 8 px/byte MSB-first (`bit = 128 >> (x & 7)` set for
  black), one row at a time with stride `(width + 7) >> 3` bytes (trailing bits
  of a row are 0 = white). **Quirk to preserve exactly:** a completed byte whose
  value is `0x10` is stored as `0x20`.

  `BAYER8` (verbatim from the SDK's `m8`):
  ```
  [  2,130, 34,162, 10,138, 42,170]
  [194, 66,226, 98,202, 74,234,106]
  [ 50,178, 18,146, 58,186, 26,154]
  [242,114,210, 82,250,122,218, 90]
  [ 14,142, 46,174,  6,134, 38,166]
  [206, 78,238,110,198, 70,230,102]
  [ 62,190, 30,158, 54,182, 22,150]
  [254,126,222, 94,246,118,214, 86]
  ```
- **base64** — plain base64 (standard alphabet, `=` padding) of those bytes.
- **envelope** — assemble `<image width="576" height="H" color="color_1"
  mode="mono">BASE64</image>`, then `<feed line="3"/>`, then `<cut type="feed"/>`,
  wrapped by `<epos-print xmlns="…2011/03/epos-print">…</epos-print>`.

This encoder is pure Swift and byte-verifiable against the SDK (see Testing).

## Web behavior being replicated

Source: `src/templates/orders_app/print_order_receipt.twig` +
`public/assets/js/receipt-builder.js`.

1. Fetches the order (GraphQL, web shape — see below), plus `languages
   {id,name,isoCode}` and `printers`. Default language = `languages[0]`.
   `receiptPrinters` = printers with `isReceiptPrinter`.
2. **Family selection:** all families selected initially
   (`selectedFamilies = [...orderFamilies]`). When the order has >1 family, an
   "Όλες" toggle-all button plus one button per family are shown; with a single
   family, no family row. `orderFamilies` = distinct `family` values across all
   entries.
3. **Printer control:** one receipt printer → a single print button labelled
   with the printer name; multiple → a dropdown of printers. The print control
   is disabled while `selectedFamilies` is empty.
4. **Print:** for each selected family, build its receipt XML
   (`buildReceiptCanvas` → `canvasToEposXml`) then POST all jobs in parallel to
   create-print-job (web uses `/admin/print-jobs/create`; iOS uses the
   `createPrintJob` mutation). On success, navigate back to the order list.
5. The page also renders an on-screen preview of the order grouped by entry
   group and timing bucket.

### `receipt-builder.js` dependencies (the renderer inputs)

`buildReceiptCanvas(ctx, {order, family, language, hasManyFamilies, img})` and
`canvasToEposXml(ctx, height)` depend on these globals/inputs:

- `_` — lodash
- `epson` — the ePOS SDK (`ePOSBuilder`)
- `i18n._(key, isoCode)` — from `translations.js`; supplies `"Total %s€\n"` →
  `"Σύνολο %s€\n"` and `"Thank you!"` → `"Ευχαριστούμε πολύ!"` for `el`,
  pass-through for `en`.
- `img` — the logo image, `public/assets/logo.webp`, drawn at 500×148.
- `order` — **web GraphQL shape** (fields below), `language.isoCode`,
  `hasManyFamilies` (bool).

Web order query shape (fields the JS reads):

```
order(id) {
  id, uuid, table { id, name }, adults, minors
  orderEntryGroups {
    createdAt, notes
    orderEntries {
      id, discount, timing, family, quantity, notes, menuItemPrice, weight, isPaid
      menuItem { id, price, translations { name, language }, printers { id, name, printerAddress } }
      orderEntryExtras { name, price }
      orderEntryCancellations { id, createdAt, cancellationReason }
    }
  }
}
```

The JS only actually reads `table.name`, and per entry `family`, `quantity`,
`menuItemPrice`, `weight`, `discount`, `orderEntryExtras[].price`,
`menuItem.id`, `menuItem.translations[].{name,language}`. The screen fetches the
full shape so the native preview and the renderer share one fetch.

## iOS architecture

**Shape:** a native SwiftUI screen does all UI, data fetching, selection and the
`createPrintJob` calls. A **headless `WKWebView`** renders the receipt *layout*
only — it runs the unmodified `receipt-builder.js` `buildReceiptCanvas` against
order data and returns the rendered canvas as a PNG plus its used height. A
**pure Swift `EposReceiptEncoder`** then turns that bitmap into the ePOS XML
(replacing the ePOS SDK). The WebView performs **no network and no auth**; it
loads only bundled local files.

Why this split (decided with the user): it reuses the single-source-of-truth
canvas *layout* verbatim, so the receipt layout can never drift from the web,
while the correctness-critical ePOS raster encoding becomes native, deterministic
Swift that is unit-tested byte-for-byte against the SDK. The layout is
rasterized by WebKit on-device (same engine as Safari), so content and layout
match the web; exact glyph pixels come from the on-device WebKit font
rasterizer. The 243 KB ePOS SDK is dropped entirely.

### Bundled assets (verbatim copies, read-only)

Copied into `ios/Sources/OrdersApp/Resources/Receipt/` so XcodeGen bundles them:

- `lodash.min.js` (from `public/assets/js/`)
- `receipt-builder.js`
- `logo.webp` (from `public/assets/`)
- `receipt-harness.html` — **new**, iOS-only; see below.

Not bundled:

- `epos-2.24.0.js` — `buildReceiptCanvas` never touches the `epson` global (only
  the unused `canvasToEposXml` does); the ePOS encoding is native Swift.
- `translations.js` — the receipt reads only two keys (`"Total %s€\n"`,
  `"Thank you!"`); the harness defines a tiny `i18n` shim inline (see below)
  instead of bundling the file. (The table header is built from
  `order.table.name` directly, not via `i18n`.)

The bundled files are copies, not references — the web assets are untouched. If
the web renderer changes later, these copies (and the inline `i18n` strings) are
re-synced manually (noted in the plan).

### `receipt-harness.html` (new, iOS-only)

A minimal page that loads the three assets, holds one `<canvas width="576">`,
preloads the logo, defines the `i18n` shim, and exposes one async entry point
returning the rendered bitmap (not XML):

```js
// i18n shim — faithful subset of translations.js, only the keys the receipt uses.
// en passes through; el maps the two keys; other codes return '' (as the web does).
window.i18n = { _: function (s, lang) {
  if (lang === 'en') return s;
  if (lang === 'el') return { "Total %s€\n": "Σύνολο %s€\n", "Thank you!": "Ευχαριστούμε πολύ!" }[s] || '';
  return '';
}};

window.renderReceiptPng = async function (orderJSON, family, isoCode, hasManyFamilies) {
  await logoReady;                         // img decoded once, before first draw
  const canvas = document.querySelector('canvas');
  const ctx = canvas.getContext('2d');
  const order = JSON.parse(orderJSON);
  const language = { isoCode };
  const height = ReceiptBuilder.buildReceiptCanvas(ctx, { order, family, language, hasManyFamilies, img });
  canvas.height = height;                  // crop to used height before export
  // re-draw at the cropped height, then export
  ReceiptBuilder.buildReceiptCanvas(ctx, { order, family, language, hasManyFamilies, img });
  return JSON.stringify({ height, png: canvas.toDataURL('image/png') });
};
```

(The exact canvas-sizing sequence is finalised in the plan; the contract is:
return the used `height` and a PNG data URL of a 576×height opaque canvas.)

### New Swift files

- **`Core/EposReceiptEncoder.swift`** — pure, no WebKit/UIKit dependency beyond
  CoreGraphics for pixel access; `Sendable`.
  - `struct EposReceiptEncoder { static func encode(pngData: Data) throws -> String }`:
    decodes the PNG to a 576-wide RGBA8 pixel buffer (drawn into an sRGB
    `CGBitmapContext` with no colour conversion), runs the `toMonoImage` Bayer
    algorithm and base64 from the Backend §"The `xml` payload", and assembles the
    `<epos-print>…<image …/><feed line="3"/><cut type="feed"/></epos-print>`
    string. Throws `GraphQLError.message("Σφάλμα δημιουργίας απόδειξης.")` if the
    PNG cannot be decoded.
  - The `BAYER8` matrix, luminance coefficients, bit-packing, `0x10→0x20` quirk,
    row stride and envelope are copied verbatim from the spec's payload section.
- **`Core/ReceiptXmlRenderer.swift`**
  - Protocol `ReceiptXmlRendering { func renderXml(orderJSON:String, family:Int, isoCode:String, hasManyFamilies:Bool) async throws -> String }` so the view model is testable with a fake.
  - `@MainActor final class ReceiptXmlRenderer: NSObject, ReceiptXmlRendering` wrapping an offscreen `WKWebView`. Loads `receipt-harness.html` via `loadFileURL(_:allowingReadAccessTo:)` scoped to the Resources/Receipt directory; awaits a one-time "ready" signal; each `renderXml` calls `evaluateJavaScript("window.renderReceiptPng(...)")` with JSON-encoded, JS-escaped arguments, parses `{height, png}`, strips the `data:image/png;base64,` prefix, and passes the decoded PNG `Data` to `EposReceiptEncoder.encode`. Throws `GraphQLError.message("Σφάλμα δημιουργίας απόδειξης.")` on JS failure or empty result.
- **`Features/Orders/PrintReceiptService.swift`**
  - `final class PrintReceiptService { init(client:tokenStore:) }`.
  - `fetchOrder(id:) async throws -> (detail: OrderDetail, rawJSON: String)` — one query returning the web-shaped order; decodes `OrderDetail` for the preview AND returns the raw `order` JSON string for the renderer. Throws `.malformed` if `order` is null and `.message("Η παραγγελία δεν είναι ανοιχτή.")` if `status != "OPEN"`.
  - `fetchPrinters() async throws -> [ReceiptPrinter]` — `printers { id name isReceiptPrinter }`, filtered to `isReceiptPrinter`.
  - `createPrintJob(printer:xml:) async throws` — `mutation($printer:String!,$xml:String!){ createPrintJob(printer:$printer, xml:$xml) }`.
- **`Features/Orders/PrintReceiptViewModel.swift`**
  - `enum PrintLoadState { loading, loaded, failed(String) }`.
  - `@Observable final class PrintReceiptViewModel { init(orderId:service:renderer:onUnauthorized:) }`.
  - State: `loadState`, `order: OrderDetail`, `orderRawJSON`, `printers`, `selectedFamilies: [Int]`, `isoCode: String` (default "el"), `isPrinting`, `printError`, `didPrint`.
  - `@MainActor load()` — fetch order + printers; set `selectedFamilies = orderFamilies` (all). `.unauthorized` → `onUnauthorized()`.
  - Derived: `allEntries`, `orderFamilies` (distinct, sorted), `orderHasManyFamilies` (count > 1), `receiptPrinters`, `entryPrice`/`totalPrice` (reuse the shared price formula), grouped-by-timing accessors for the preview.
  - Selection: `isFamilySelected`, `toggleFamily`, `allFamiliesSelected`, `toggleAll`.
  - `@MainActor print(printer:)` — guard `!isPrinting && !selectedFamilies.isEmpty`; for each selected family (ascending) call `renderer.renderXml(orderRawJSON, family, isoCode, orderHasManyFamilies)` then `service.createPrintJob`; on full success set `didPrint = true`; Greek fallback `"Σφάλμα εκτύπωσης."` on error.
- **`Features/Orders/PrintReceiptView.swift`**
  - `struct PrintReceiptView(model:onFinished:)`: NavigationStack; loading/failed/loaded switch; breadcrumb (table / adults / minors / €total); language control (el/en); family quick-select row ("Όλες" + per family) shown when `orderHasManyFamilies`; printer control (single button vs. dropdown over `receiptPrinters`), disabled when `selectedFamilies.isEmpty || isPrinting`; native order preview reusing `PaymentView`'s grouped-by-timing row layout (read-only, no checkboxes); toolbar "Άκυρο"; `.task { load() }`; `.onChange(didPrint) → onFinished()`; `printError` alert.

### Edited files

- **`Domain/Models.swift`** — add a `ReceiptPrinter` model (`id`, `name`,
  `isReceiptPrinter`) with a JSON init. `LoadedOrderEntry.isPaid` already exists
  (added by the payment slice). No change to the price formula (reused).
- **`App/OrdersAppApp.swift`, `App/RootView.swift`,
  `Features/Orders/OrderListView.swift`** — thread a
  `makePrintReceiptModel: (String) -> PrintReceiptViewModel` factory
  App → Root → List (built like `makePaymentModel`); add a second
  `.swipeActions(edge:.trailing)` button **"Εκτύπωση"** (`.tint(.blue)`) setting
  a `@State private var printingOrderId: String?`, and a `.fullScreenCover(item:)`
  presenting `PrintReceiptView` whose `onFinished` clears the id and reloads the
  list. Row tap still opens update; payment swipe (green) is unchanged.
- **`project.yml`** — if XcodeGen does not auto-bundle the Resources/Receipt
  files as resources, add an explicit resources entry for that folder.

## Data flow

```
PrintReceiptView.task
  → VM.load()
      → service.fetchOrder(id)   → (OrderDetail for preview, raw order JSON)
      → service.fetchPrinters()  → [ReceiptPrinter]
      → selectedFamilies = orderFamilies
waiter selects families + language, taps a printer
  → VM.print(printer)
      for family in selectedFamilies (asc):
        xml = renderer.renderXml(rawJSON, family, isoCode, hasManyFamilies)   // headless WKWebView
        service.createPrintJob(printer: printer.name, xml: xml)                // /api/graph-ql
      didPrint = true → onFinished() → dismiss + list reload
(physical printer polls /printers/sdp and prints — outside the app)
```

## Fidelity notes / deliberate deviations

- **Rasterization engine:** the receipt *layout* is produced by the unmodified
  web `buildReceiptCanvas`, so content and layout match the web exactly. The
  bitmap is rasterized by on-device WebKit; glyph pixels therefore come from
  WebKit (same engine as Safari) rather than a desktop browser. The ePOS raster
  **encoding** is a native Swift port verified byte-for-byte against the SDK.
- **PNG round-trip:** the canvas is handed to Swift as a PNG and decoded back to
  pixels (lossless). At most ±1 luminance on antialiased edge pixels can flip a
  single sparse dither dot — sub-pixel on thermal paper, within the accepted
  WebKit-rasterization variance.
- **Raw-JSON passthrough:** the order is handed to the renderer as the raw web
  GraphQL JSON (not re-serialized from native models), so the JS sees exactly
  the fields and types it expects.
- **Native preview** replaces the web's HTML preview; it is for the waiter's
  confirmation only and plays no part in the printed output.
- The web sends jobs in parallel; iOS renders sequentially (one shared canvas in
  the single WebView) then creates the jobs — same set of jobs, same payloads.

## Error handling

- Load failure → `loadState = .failed(msg)` with Greek message; `.unauthorized`
  routes through `onUnauthorized()` (re-login), as elsewhere.
- Non-OPEN order → `"Η παραγγελία δεν είναι ανοιχτή."` (matches the web guard
  that redirects non-OPEN orders away from the print page).
- Renderer failure (JS threw / empty XML) → `"Σφάλμα δημιουργίας απόδειξης."`.
- `createPrintJob` failure → `"Σφάλμα εκτύπωσης."`; `print()` stops on the first
  failed family and surfaces the alert (no partial silent success).

## Testing strategy

- **`PrintReceiptServiceTests`** (`MockURLProtocol`): order fetch maps fields +
  returns raw JSON; non-OPEN throws the Greek message; null order → `.malformed`;
  `fetchPrinters` filters `isReceiptPrinter`; `createPrintJob` sends the right
  variables and tolerates the boolean result.
- **`PrintReceiptViewModelTests`** with a **fake `ReceiptXmlRendering`**: initial
  all-families selection; single-family hides the family row (derived flag);
  `toggleAll`/`toggleFamily`; `print` with empty selection is a no-op;
  `print` renders once per selected family and calls `createPrintJob` per family
  with the fake's XML; renderer error and service error set the Greek messages
  and leave `didPrint == false`; `.unauthorized` on load triggers the callback.
- **`ModelsTests`**: `ReceiptPrinter` JSON parse.
- **`EposReceiptEncoderTests`** — golden tests. A Node script extracts the SDK's
  own `toMonoImage`/`toBase64Binary` and runs them on a handful of fixture
  bitmaps (solid black, solid white, a diagonal, a small gradient, a width not
  divisible by 8) to freeze expected `<image>` base64; the Swift encoder must
  reproduce each byte-for-byte, plus assert the full `<epos-print>…</epos-print>`
  envelope with `<feed line="3"/>` and `<cut type="feed"/>` and the `0x10→0x20`
  quirk (a fixture engineered to produce a `0x10` byte). No printer involved.
- **Renderer** (`ReceiptXmlRenderer`): one on-simulator smoke test asserting the
  returned string is a non-empty `<epos-print>` payload containing an `<image>`
  for a minimal order. No cross-platform pixel-equality assertion (WebKit
  rasterization is not byte-reproducible against a desktop browser).

## Review Focus (edge cases to pin in the plan)

1. Single-family order → no family row, that one family auto-selected, print
   enabled.
2. `print()` with empty selection → no render, no mutation, no-op.
3. `.unauthorized` on load → `onUnauthorized()` fired, no crash.
4. Renderer throws on family *k* → `print()` stops, `printError` set, `didPrint`
   stays false, earlier families' jobs already created (documented, matches
   "stop on first failure").
5. Logo not yet decoded when `renderReceiptPng` runs → harness awaits
   `logoReady`, so the first print never races the image load.

## Out of scope

- Utility/kitchen-printer routing, reprint-from-admin, PDF export.
- Any device-to-printer (ePOS direct) connection.
- Printer discovery/configuration (printers come from the server list).
- Backend, web, or GraphQL schema changes of any kind.
