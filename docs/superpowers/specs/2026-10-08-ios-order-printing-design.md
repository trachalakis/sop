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

### What the receipt layout reads (the port's inputs)

`buildReceiptCanvas` is the authoritative layout we port to Swift. The data it
reads per receipt: `table.name`; and per entry `family`, `quantity`,
`menuItemPrice`, `weight`, `discount`, `orderEntryExtras[].price`,
`menuItem.id`, and the menu item's name for the chosen language
(`translations[].{name,language}` on the web → `nameEl`/`nameEn` on the native
`MenuItem`). Plus `language.isoCode`, `hasManyFamilies`, and the logo image. The
two translated strings (`"Total %s€\n"`, `"Thank you!"`) become Swift constants.

The native `OrderDetail`/`LoadedOrderEntry`/`MenuItem` models (as already fetched
by `PaymentService`/`UpdateOrderService`, including `isPaid` and `nameEl`/
`nameEn`) carry everything the port needs, so the screen renders from the native
model — no separate web-shaped fetch.

## iOS architecture

**Shape:** fully native. A SwiftUI screen does all UI, data fetching, selection
and the `createPrintJob` calls. The receipt payload is produced by two pure Swift
pieces: **`ReceiptImageRenderer`** draws the receipt into a CoreGraphics bitmap
(a direct port of the web `buildReceiptCanvas` layout), and
**`EposReceiptEncoder`** turns that bitmap into the ePOS XML. No WebView, no
JavaScript, no bundled JS.

Why fully native (decided with the user, superseding the earlier headless-WebView
choice): once the ePOS encoding is native and golden-tested, the WebView's only
remaining job is drawing a simple character-grid receipt layout, which ports to
CoreGraphics in ~60 lines. Dropping the WebView removes all bundled JS (lodash,
`receipt-builder.js`, the harness), the offscreen-WebView lifecycle and async
bridging, and the PNG round-trip — leaving a pure, synchronous, fully
unit-testable Swift pipeline. The layout is anchored to the canvas grid (fixed
576 px width, character-count dot leaders, edge-anchored center/right text), so it
stays faithful across font engines; only glyph **shapes** come from CoreText
instead of WebKit (WebKit-on-iOS already differs from a desktop browser, so this
is within the variance already accepted).

### Bundled assets

Only the logo: `logo.png` (converted once from `public/assets/logo.webp`), added
to the asset catalog / Resources and drawn at 500×148. No JS or HTML is bundled.
The two receipt strings (`"Σύνολο %s€\n"`, `"Ευχαριστούμε πολύ!"`) live as Swift
constants. These, and the layout constants, are a manual copy of the web
renderer, re-synced if the web receipt changes (noted in the plan).

### Receipt layout — ported verbatim from `buildReceiptCanvas`

`ReceiptImageRenderer` reproduces `receipt-builder.js`'s `buildReceiptCanvas` on a
`W = 576`, `PAD = 3` canvas with a top-down cursor `y` (start 0), monospace font,
black on white. Text is **baseline-positioned** (canvas `textBaseline` is
`alphabetic`): each primitive advances `y += fontSize`, draws at that baseline,
then `y += 8`.

- `center(text, fs, bold)` — draw centered at `x = W/2`.
- `left(text, fs, bold, indent=0)` — draw at `x = PAD + indent`.
- `right(text, fs, bold, indent=0)` — draw right-aligned at `x = W - PAD - indent`.
- `separator()` — `y += 8`; 2-px rule from `x=0` to `x=W`; `y += 12`.
- `image(img, w, h, centered)` — draw at `x = centered ? (W-w)/2 : PAD`, size `w×h`; `y += h + 8`.
- `gap(px)` — `y += px`.

Sequence (verbatim): `center(table.name + "/" + (hasManyFamilies ? family+"/" : "") + "H:MM\n", 18)`;
`gap(16)`; `image(logo, 500, 148, true)`; `gap(16)`; `separator()`; then per grouped
entry `left("{qty} x {name}{dots}{price}", 30, bold)` where `name` = the entry's
`nameEl`/`nameEn` per `isoCode`, `price` = the shared price formula, `dots` =
`"." * (31 - (menuItemBlock.len + priceBlock.len))` when that is ≥ 0 (and the same
`len ≥ 31` name-truncation rule as the web); then `separator()`;
`right("Σύνολο {familyTotal}€", 32)`; `gap(48)`; `center("Ευχαριστούμε πολύ!"/"Thank
you!", 44)`; `gap(16)`; if `isoCode == "en"` `center("Tips not required but
greatly appreciated.", 20)`. The final `y` is the bitmap height; render into a
`576 × y` context.

### New Swift files

- **`Core/ReceiptImageRenderer.swift`** — pure CoreGraphics, no WebKit/UIKit view
  dependency; `Sendable`.
  - `struct ReceiptImageRenderer { func render(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> CGImage }`.
  - Computes grouped entries + family total with the shared price/grouping logic
    (same rules as `groupedOrderEntries`/`calculateOrderEntryPrice`), measures the
    total height by running the cursor once, then draws into a 576-wide RGBA8 sRGB
    `CGContext` using the layout above (a monospaced font, e.g. `Menlo`/
    `.monospaced`). Returns the `CGImage`.
- **`Core/EposReceiptEncoder.swift`** — pure, CoreGraphics only for pixel access;
  `Sendable`.
  - `struct EposReceiptEncoder { static func encode(_ image: CGImage) throws -> String }`:
    reads the image's pixels into a 576-wide RGBA8 buffer (drawn into an sRGB
    `CGBitmapContext`, opaque), runs the `toMonoImage` Bayer algorithm and base64
    from the Backend §"The `xml` payload", and assembles the
    `<epos-print>…<image …>…</image><feed line="3"/><cut type="feed"/></epos-print>`
    string. Throws `GraphQLError.message("Σφάλμα δημιουργίας απόδειξης.")` if pixels
    cannot be read.
  - The `BAYER8` matrix, luminance coefficients, bit-packing, `0x10→0x20` quirk,
    row stride and envelope are copied verbatim from the spec's payload section.
- **`Core/ReceiptPayloadBuilder.swift`**
  - Protocol `ReceiptPayloadBuilding { func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) throws -> String }` so the view model is testable with a fake.
  - `struct ReceiptPayloadBuilder: ReceiptPayloadBuilding` composing
    `ReceiptImageRenderer` then `EposReceiptEncoder.encode`. Synchronous and pure.
- **`Features/Orders/PrintReceiptService.swift`**
  - `final class PrintReceiptService { init(client:tokenStore:) }`.
  - `fetchOrder(id:) async throws -> OrderDetail` — mirrors `PaymentService.fetchOrder`: the order query (incl. `isPaid`, menu-item names, extras) decoded into `OrderDetail`, used for both the preview and the renderer. Throws `.malformed` if `order` is null and `.message("Η παραγγελία δεν είναι ανοιχτή.")` if `status != "OPEN"`.
  - `fetchPrinters() async throws -> [ReceiptPrinter]` — `printers { id name isReceiptPrinter }`, filtered to `isReceiptPrinter`.
  - `createPrintJob(printer:xml:) async throws` — `mutation($printer:String!,$xml:String!){ createPrintJob(printer:$printer, xml:$xml) }`.
- **`Features/Orders/PrintReceiptViewModel.swift`**
  - `enum PrintLoadState { loading, loaded, failed(String) }`.
  - `@Observable final class PrintReceiptViewModel { init(orderId:service:payloadBuilder:onUnauthorized:) }`.
  - State: `loadState`, `order: OrderDetail`, `printers`, `selectedFamilies: [Int]`, `isoCode: String` (default "el"), `isPrinting`, `printError`, `didPrint`.
  - `@MainActor load()` — fetch order + printers; set `selectedFamilies = orderFamilies` (all). `.unauthorized` → `onUnauthorized()`.
  - Derived: `allEntries`, `orderFamilies` (distinct, sorted), `orderHasManyFamilies` (count > 1), `receiptPrinters`, `entryPrice`/`totalPrice` (reuse the shared price formula), grouped-by-timing accessors for the preview.
  - Selection: `isFamilySelected`, `toggleFamily`, `allFamiliesSelected`, `toggleAll`.
  - `@MainActor print(printer:)` — guard `!isPrinting && !selectedFamilies.isEmpty`; for each selected family (ascending) call `payloadBuilder.buildXml(order, family, isoCode, orderHasManyFamilies)` then `service.createPrintJob`; on full success set `didPrint = true`; Greek fallback `"Σφάλμα εκτύπωσης."` on error.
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
- **`project.yml`** — ensure the logo asset (asset catalog or a Resources
  folder) is bundled; add an explicit resources entry only if XcodeGen does not
  pick it up automatically. No JS/HTML resources.

## Data flow

```
PrintReceiptView.task
  → VM.load()
      → service.fetchOrder(id)   → OrderDetail (preview + renderer)
      → service.fetchPrinters()  → [ReceiptPrinter]
      → selectedFamilies = orderFamilies
waiter selects families + language, taps a printer
  → VM.print(printer)
      for family in selectedFamilies (asc):
        xml = payloadBuilder.buildXml(order, family, isoCode, hasManyFamilies)  // native: render → encode
        service.createPrintJob(printer: printer.name, xml: xml)                 // /api/graph-ql
      didPrint = true → onFinished() → dismiss + list reload
(physical printer polls /printers/sdp and prints — outside the app)
```

## Fidelity notes / deliberate deviations

- **Rasterization engine:** the receipt layout is a direct port of the web
  `buildReceiptCanvas`, drawn with CoreGraphics. Layout is grid/edge-anchored
  (576 px width, character-count dot leaders, centered/right text at the canvas
  edges), so column structure and content match the web; only glyph **shapes**
  differ (CoreText monospace vs WebKit). WebKit-on-iOS already differs from a
  desktop browser, so this is within the accepted variance.
- **ePOS encoding** is a native Swift port verified byte-for-byte against the SDK
  (golden tests), so the raster-packing and envelope are exact.
- **Native preview** replaces the web's HTML preview; it is for the waiter's
  confirmation only and plays no part in the printed output.
- The web sends jobs in parallel; iOS renders + creates them sequentially per
  family — same set of jobs, same payloads.

## Error handling

- Load failure → `loadState = .failed(msg)` with Greek message; `.unauthorized`
  routes through `onUnauthorized()` (re-login), as elsewhere.
- Non-OPEN order → `"Η παραγγελία δεν είναι ανοιχτή."` (matches the web guard
  that redirects non-OPEN orders away from the print page).
- Payload-build failure (pixels unreadable) → `"Σφάλμα δημιουργίας απόδειξης."`.
- `createPrintJob` failure → `"Σφάλμα εκτύπωσης."`; `print()` stops on the first
  failed family and surfaces the alert (no partial silent success).

## Testing strategy

- **`PrintReceiptServiceTests`** (`MockURLProtocol`): order fetch maps fields into
  `OrderDetail`; non-OPEN throws the Greek message; null order → `.malformed`;
  `fetchPrinters` filters `isReceiptPrinter`; `createPrintJob` sends the right
  variables and tolerates the boolean result.
- **`PrintReceiptViewModelTests`** with a **fake `ReceiptPayloadBuilding`**:
  initial all-families selection; single-family hides the family row (derived
  flag); `toggleAll`/`toggleFamily`; `print` with empty selection is a no-op;
  `print` builds once per selected family and calls `createPrintJob` per family
  with the fake's XML; build error and service error set the Greek messages and
  leave `didPrint == false`; `.unauthorized` on load triggers the callback.
- **`ModelsTests`**: `ReceiptPrinter` JSON parse.
- **`EposReceiptEncoderTests`** — golden tests. A Node script extracts the SDK's
  own `toMonoImage`/`toBase64Binary` and runs them on a handful of fixture
  bitmaps (solid black, solid white, a diagonal, a small gradient, a width not
  divisible by 8) to freeze expected `<image>` base64; the Swift encoder,
  fed the same pixels, must reproduce each byte-for-byte, plus assert the full
  `<epos-print>…</epos-print>` envelope with `<feed line="3"/>` and
  `<cut type="feed"/>` and the `0x10→0x20` quirk (a fixture engineered to produce
  a `0x10` byte). No printer involved.
- **`ReceiptImageRendererTests`**: for a small fixed order, assert the rendered
  `CGImage` is 576 px wide with the expected height from the cursor math, is
  opaque, and contains both black and white pixels (not blank); assert the
  grouped-entry/total math matches the shared price logic. No pixel-equality
  against the web (CoreText vs WebKit glyphs).

## Review Focus (edge cases to pin in the plan)

1. Single-family order → no family row, that one family auto-selected, print
   enabled.
2. `print()` with empty selection → no render, no mutation, no-op.
3. `.unauthorized` on load → `onUnauthorized()` fired, no crash.
4. Payload build or `createPrintJob` throws on family *k* → `print()` stops,
   `printError` set, `didPrint` stays false, earlier families' jobs already
   created (documented, matches "stop on first failure").
5. Entry whose grouped item line exceeds 31 chars → the web truncation rule is
   ported exactly, so the dot-leader/price column never overflows the width.
6. Receipt width not divisible by 8 is moot (fixed 576, divisible), but the
   encoder's row-stride padding is still golden-tested with a non-multiple-of-8
   fixture.

## Out of scope

- Utility/kitchen-printer routing, reprint-from-admin, PDF export.
- Any device-to-printer (ePOS direct) connection.
- Printer discovery/configuration (printers come from the server list).
- Backend, web, or GraphQL schema changes of any kind.
