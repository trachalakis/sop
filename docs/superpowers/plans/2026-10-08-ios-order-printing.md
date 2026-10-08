# iOS Order Printing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a native SwiftUI print-receipt screen to the Orders iOS app that lets a waiter pick families of an open order, a printer and a language, and enqueue the receipt via the existing `createPrintJob` GraphQL mutation — producing the identical ePOS payload natively (no WebView, no JS).

**Architecture:** Fully native. A SwiftUI screen fetches the order + receipt printers over the token `/api/graph-ql`, renders the receipt to a CoreGraphics bitmap (`ReceiptImageRenderer`, a direct port of the web `buildReceiptCanvas`), encodes it to ePOS XML (`EposReceiptEncoder`, a verbatim port of the ePOS SDK's `addImage`/`addFeedLine`/`addCut`/`toString`, golden-tested byte-for-byte), and calls `createPrintJob` per selected family. The physical printer collects the job via server-side Server Direct Print.

**Tech Stack:** Swift 6, SwiftUI, iOS 17, XcodeGen, URLSession + `GraphQLClient`, `@Observable` view models, UIKit/CoreGraphics for rendering, XCTest + `MockURLProtocol`. Node (dev-only) to regenerate encoder golden vectors.

**Spec:** `docs/superpowers/specs/2026-10-08-ios-order-printing-design.md` (read it — the plan argues from it).

## Global Constraints

- The web app, its routes/templates, and the backend/GraphQL schema **must not be modified**. iOS uses only the bearer-token `POST /api/graph-ql`.
- No device→printer connection. iOS only calls `createPrintJob(printer, xml)`.
- Build/test: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro"`. If a post-`xcodegen` run fails with an "unsigned library"/test-bundle error, it is a DerivedData flake: `rm -rf ~/Library/Developer/Xcode/DerivedData/OrdersApp-*` and re-run. Not a code failure.
- Greek user-facing strings only, matching existing screens. Error fallbacks: load `"Σφάλμα φόρτωσης."`, payload build `"Σφάλμα δημιουργίας απόδειξης."`, print `"Σφάλμα εκτύπωσης."`, non-OPEN `"Η παραγγελία δεν είναι ανοιχτή."`.
- The receipt price formula is the shared `calculateOrderEntryPrice` (see Task 3). As with the payment slice's `computePrice`, a small verbatim copy of this formula local to its file is the accepted convention — do not refactor existing copies.
- `ePOSBuilder` default state is `force=false`, `halftone=0`, `brightness=1`; the port assumes exactly these. The receipt bitmap is fully opaque (white bg), so the SDK's alpha/brightness terms reduce to `v = floor(R*0.29891 + G*0.58661 + B*0.11448)`.
- `EntryCancellation` is `Equatable`, NOT `Identifiable` (its `id` is `String?`). Any `ForEach` over cancellations uses `ForEach(Array(entry.cancellations.enumerated()), id: \.offset)`.
- Branch: `ios-order-printing` (already created off `ios-order-payment`). `LoadedOrderEntry.isPaid` and `MenuItem.nameEl`/`nameEn` already exist.

## Review Focus

1. **Single-family order** → no family quick-select row; that one family auto-selected; print enabled. → pinned in Task 5 (`test_singleFamily_hides_row_and_selects`).
2. **`print()` with empty selection** → no payload build, no mutation, no-op. → pinned in Task 5 (`test_print_emptySelection_isNoop`).
3. **`.unauthorized` on load** → `onUnauthorized()` fires, no crash, state stays `.loading`→handled. → pinned in Task 5 (`test_load_unauthorized_callsCallback`).
4. **Payload build or createPrintJob throws on family _k_** → `print()` stops at _k_, `printError` set, `didPrint` false, earlier families' jobs already created. → pinned in Task 5 (`test_print_stopsOnFirstFailure`).
5. **Bitmap orientation** (receipt must not print upside-down) → row 0 of the encoded raster is the visual top. → pinned in Task 3 (`test_context_isTopRowFirst`).
6. **Raster row-stride for width not divisible by 8** and the **`0x10→0x20` byte quirk** → pinned in Task 2 golden fixtures (`+A==`, `IA==`).

---

## File Structure

- Create `ios/Sources/OrdersApp/Core/EposReceiptEncoder.swift` — `ReceiptBitmap` + the ePOS encoder.
- Create `ios/Sources/OrdersApp/Core/ReceiptImageRenderer.swift` — CoreGraphics receipt renderer + `ReceiptPayloadBuilding` protocol + `ReceiptPayloadBuilder`.
- Create `ios/Sources/OrdersApp/Features/Orders/PrintReceiptService.swift` — fetchOrder/fetchPrinters/createPrintJob.
- Create `ios/Sources/OrdersApp/Features/Orders/PrintReceiptViewModel.swift` — selection + print orchestration.
- Create `ios/Sources/OrdersApp/Features/Orders/PrintReceiptView.swift` — the screen.
- Modify `ios/Sources/OrdersApp/Domain/Models.swift` — add `ReceiptPrinter`.
- Modify `ios/Sources/OrdersApp/App/OrdersAppApp.swift`, `App/RootView.swift`, `Features/Orders/OrderListView.swift` — factory + swipe action.
- Add logo asset (`ios/Sources/OrdersApp/Resources/...` or asset catalog) and, if needed, a `project.yml` resources entry.
- Create tests under `ios/Tests/OrdersAppTests/`: `EposReceiptEncoderTests.swift`, `ReceiptImageRendererTests.swift`, `PrintReceiptServiceTests.swift`, `PrintReceiptViewModelTests.swift`; extend `ModelsTests.swift`.
- Create `ios/Tools/gen-receipt-golden.js` — dev-only golden-vector regenerator.

---

## Task 1: `ReceiptPrinter` model

**Files:**
- Modify: `ios/Sources/OrdersApp/Domain/Models.swift`
- Test: `ios/Tests/OrdersAppTests/ModelsTests.swift`

**Interfaces:**
- Produces: `struct ReceiptPrinter: Identifiable, Equatable { let id: String; let name: String; let isReceiptPrinter: Bool }` with `init(json: [String: Any])`.

- [ ] **Step 1: Write the failing test** — add to `ModelsTests.swift`:

```swift
func test_receiptPrinter_parses_json() {
    let p = ReceiptPrinter(json: ["id": "7", "name": "Ταμείο", "isReceiptPrinter": true])
    XCTAssertEqual(p.id, "7")
    XCTAssertEqual(p.name, "Ταμείο")
    XCTAssertTrue(p.isReceiptPrinter)
    let d = ReceiptPrinter(json: ["id": 9, "name": "X"])   // numeric id, missing flag
    XCTAssertEqual(d.id, "9")
    XCTAssertFalse(d.isReceiptPrinter)
}
```

- [ ] **Step 2: Run the test, verify it fails** (`ReceiptPrinter` undefined).

- [ ] **Step 3: Add the model** to `Models.swift` (match the existing id-coercion idiom used by `RestaurantTable`/`MenuItem` — ids may arrive as `String` or `Int`/`NSNumber`):

```swift
struct ReceiptPrinter: Identifiable, Equatable {
    let id: String
    let name: String
    let isReceiptPrinter: Bool

    init(id: String, name: String, isReceiptPrinter: Bool) {
        self.id = id; self.name = name; self.isReceiptPrinter = isReceiptPrinter
    }

    init(json: [String: Any]) {
        if let s = json["id"] as? String { id = s }
        else if let n = json["id"] as? NSNumber { id = n.stringValue }
        else { id = "" }
        name = (json["name"] as? String) ?? ""
        isReceiptPrinter = (json["isReceiptPrinter"] as? Bool) ?? false
    }
}
```

(If `Models.swift` already has a shared id-coercion helper, use it instead of the inline `NSNumber` branch, to match the file's convention.)

- [ ] **Step 4: Run tests, verify pass.**

- [ ] **Step 5: Commit** — `git add -A && git commit -m "feat(ios): add ReceiptPrinter model"` (+ attribution trailer).

---

## Task 2: `EposReceiptEncoder` (+ `ReceiptBitmap`) and golden tests

**Files:**
- Create: `ios/Sources/OrdersApp/Core/EposReceiptEncoder.swift`
- Create: `ios/Tests/OrdersAppTests/EposReceiptEncoderTests.swift`
- Create: `ios/Tools/gen-receipt-golden.js`

**Interfaces:**
- Produces:
  - `struct ReceiptBitmap { let pixels: [UInt8]; let width: Int; let height: Int }` — `pixels` is row-major RGBA8, **row 0 = visual top**, opaque.
  - `enum EposReceiptEncoder` with `static func encode(_ bitmap: ReceiptBitmap) -> String` and `static func monoRaster(pixels:width:height:) -> [UInt8]`.

**Context:** This is a verbatim port of `public/assets/js/epos-2.24.0.js` `toMonoImage` (halftone 0 ordered dither, brightness 1), `toBase64Binary`, `addImage`/`addFeedLine(3)`/`addCut(CUT_FEED)` and `ePOSBuilder.prototype.toString`. The exact output envelope is:
`<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image width="W" height="H" color="color_1" mode="mono">BASE64</image><feed line="3"/><cut type="feed"/></epos-print>`

- [ ] **Step 1: Write the failing golden tests** — `EposReceiptEncoderTests.swift`. The expected base64 values were generated from the SDK's own functions (see Step 5); treat them as fixed:

```swift
import XCTest
@testable import OrdersApp

final class EposReceiptEncoderTests: XCTestCase {
    /// Build an opaque RGBA8 buffer, row 0 = top.
    private func rgba(_ w: Int, _ h: Int, _ fn: (Int, Int) -> (UInt8, UInt8, UInt8)) -> [UInt8] {
        var px = [UInt8](repeating: 0, count: w * h * 4)
        for y in 0..<h { for x in 0..<w {
            let (r, g, b) = fn(x, y); let p = (y * w + x) * 4
            px[p] = r; px[p+1] = g; px[p+2] = b; px[p+3] = 255
        } }
        return px
    }

    func test_mono_blackWhite_rows() {
        let px = rgba(8, 2) { _, y in y == 0 ? (0,0,0) : (255,255,255) }
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 2), [0xFF, 0x00])
    }

    func test_mono_gradient_orderedDither() {
        let px = rgba(8, 1) { x, _ in let v = UInt8(x * 32); return (v, v, v) }
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 1), [0xD0])
    }

    func test_mono_widthNotMultipleOf8_rowStride() {
        let px = rgba(5, 1) { _, _ in (0,0,0) }                 // 5 black px -> 1 byte 0xF8
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 5, height: 1), [0xF8])
    }

    func test_mono_0x10_remapped_to_0x20() {
        let px = rgba(8, 1) { x, _ in x == 3 ? (0,0,0) : (255,255,255) } // only x3 black -> 0x10 -> 0x20
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 1), [0x20])
    }

    func test_encode_fullEnvelope() {
        let px = rgba(8, 2) { _, y in y == 0 ? (0,0,0) : (255,255,255) }
        let xml = EposReceiptEncoder.encode(ReceiptBitmap(pixels: px, width: 8, height: 2))
        XCTAssertEqual(xml, #"<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image width="8" height="2" color="color_1" mode="mono">/wA=</image><feed line="3"/><cut type="feed"/></epos-print>"#)
    }
}
```

- [ ] **Step 2: Run the tests, verify they fail** (`EposReceiptEncoder`/`ReceiptBitmap` undefined).

- [ ] **Step 3: Implement the encoder** — `EposReceiptEncoder.swift`:

```swift
import Foundation

struct ReceiptBitmap {
    let pixels: [UInt8]   // row-major RGBA8, row 0 = visual top, opaque
    let width: Int
    let height: Int
}

enum EposReceiptEncoder {
    /// Verbatim from epos-2.24.0.js `toMonoImage` m8 (8x8 Bayer ordered-dither matrix).
    private static let bayer8: [[Int]] = [
        [  2, 130,  34, 162,  10, 138,  42, 170],
        [194,  66, 226,  98, 202,  74, 234, 106],
        [ 50, 178,  18, 146,  58, 186,  26, 154],
        [242, 114, 210,  82, 250, 122, 218,  90],
        [ 14, 142,  46, 174,   6, 134,  38, 166],
        [206,  78, 238, 110, 198,  70, 230, 102],
        [ 62, 190,  30, 158,  54, 182,  22, 150],
        [254, 126, 222,  94, 246, 118, 214,  86],
    ]

    /// Port of toMonoImage(imgdata, halftone=0, brightness=1) for opaque pixels.
    static func monoRaster(pixels: [UInt8], width: Int, height: Int) -> [UInt8] {
        var out = [UInt8]()
        out.reserveCapacity(((width + 7) >> 3) * height)
        for y in 0..<height {
            var n = 0
            let row = bayer8[y & 7]
            for x in 0..<width {
                let p = (y * width + x) * 4
                let v = Int(Double(pixels[p]) * 0.29891
                          + Double(pixels[p + 1]) * 0.58661
                          + Double(pixels[p + 2]) * 0.11448)   // truncates toward 0, as JS |0
                let bit = x & 7
                if v < row[bit] { n |= 128 >> bit }
                if bit == 7 || x == width - 1 {
                    out.append(UInt8(n == 16 ? 32 : n))         // 0x10 -> 0x20 quirk, verbatim
                    n = 0
                }
            }
        }
        return out
    }

    static func encode(_ bitmap: ReceiptBitmap) -> String {
        let base64 = Data(monoRaster(pixels: bitmap.pixels, width: bitmap.width, height: bitmap.height))
            .base64EncodedString()
        let image = "<image width=\"\(bitmap.width)\" height=\"\(bitmap.height)\" color=\"color_1\" mode=\"mono\">\(base64)</image>"
        let message = image + "<feed line=\"3\"/>" + "<cut type=\"feed\"/>"
        return "<epos-print xmlns=\"http://www.epson-pos.com/schemas/2011/03/epos-print\">" + message + "</epos-print>"
    }
}
```

- [ ] **Step 4: Run tests, verify all five pass.** (The expected values are the SDK's own output.)

- [ ] **Step 5: Add the golden regenerator** — `ios/Tools/gen-receipt-golden.js` (documents how the constants were derived; not run at test time):

```js
// Regenerate encoder golden vectors from the real ePOS SDK's pure functions.
// Usage: node ios/Tools/gen-receipt-golden.js   (run from repo root)
const fs = require('fs');
const s = fs.readFileSync('public/assets/js/epos-2.24.0.js', 'utf8');
const src = (n) => { let i = s.indexOf('function ' + n + '('); let b = s.indexOf('{', i), d = 0, k = b;
  for (; k < s.length; k++) { if (s[k] === '{') d++; else if (s[k] === '}') { d--; if (d === 0) { k++; break; } } }
  return s.slice(i, k); };
eval(src('toMonoImage')); eval(src('toBase64Binary'));
const img = (w, h, fn) => { const data = new Uint8ClampedArray(w*h*4);
  for (let y=0;y<h;y++) for (let x=0;x<w;x++){ const c=fn(x,y); const p=(y*w+x)*4;
    data[p]=c[0]; data[p+1]=c[1]; data[p+2]=c[2]; data[p+3]=255; } return {data,width:w,height:h}; };
const bytes = (im) => Array.from(toMonoImage(im, 0, 1)).map(c => c.charCodeAt(0));
console.log('8x2 blackWhite:', bytes(img(8,2,(x,y)=>y===0?[0,0,0]:[255,255,255])));          // [255,0]
console.log('8x1 gradient:  ', bytes(img(8,1,x=>{const v=x*32;return [v,v,v];})));             // [208]
console.log('5x1 allBlack:  ', bytes(img(5,1,()=>[0,0,0])));                                   // [248]
console.log('8x1 x3only:    ', bytes(img(8,1,x=>x===3?[0,0,0]:[255,255,255])));                // [32]
```

- [ ] **Step 6: Commit** — `feat(ios): add EposReceiptEncoder with golden tests`.

---

## Task 3: `ReceiptImageRenderer`, logo asset, and `ReceiptPayloadBuilder`

**Files:**
- Create: `ios/Sources/OrdersApp/Core/ReceiptImageRenderer.swift`
- Add logo asset (see Step 1).
- Test: `ios/Tests/OrdersAppTests/ReceiptImageRendererTests.swift`

**Interfaces:**
- Consumes: `OrderDetail`, `LoadedOrderEntry`, `MenuItem` (Domain/Models), `ReceiptBitmap` + `EposReceiptEncoder` (Task 2).
- Produces:
  - `struct ReceiptImageRenderer { func render(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> ReceiptBitmap }`.
  - `protocol ReceiptPayloadBuilding { func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String }`.
  - `struct ReceiptPayloadBuilder: ReceiptPayloadBuilding` composing the renderer + `EposReceiptEncoder.encode`.

**Context:** Direct port of `receipt-builder.js` `buildReceiptCanvas` (W=576, PAD=3). Layout rules and sequence are in the spec §"Receipt layout". Use UIKit for drawing but produce a top-row-first RGBA buffer so `EposReceiptEncoder` prints the right way up.

- [ ] **Step 1: Add the logo asset.** Convert `public/assets/logo.webp` to PNG once and add it to the app target as `logo` (asset catalog `Assets.xcassets/logo.imageset` with `logo.png`, or `Sources/OrdersApp/Resources/logo.png`). Load via `UIImage(named: "logo")`. If XcodeGen doesn't bundle it automatically, add a `resources`/asset entry in `project.yml`. Verify it loads in a test (Step 4 covers a nil-tolerant path).

```bash
# one-off conversion (sips ships with macOS):
sips -s format png public/assets/logo.webp --out /tmp/logo.png
```

- [ ] **Step 2: Write the failing tests** — `ReceiptImageRendererTests.swift`:

```swift
import XCTest
import CoreGraphics
@testable import OrdersApp

final class ReceiptImageRendererTests: XCTestCase {
    private func order(_ entries: [LoadedOrderEntry]) -> OrderDetail {
        OrderDetail(id: "1", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0,
                    groups: [LoadedEntryGroup(id: "70", createdAt: "2026-10-08T14:05:00", notes: "", entries: entries)])
    }
    private func item(_ id: String, _ el: String, _ en: String, price: Double = 5) -> MenuItem {
        MenuItem(id: id, nameEl: el, nameEn: en, price: price, priceUnit: "piece", isDrink: false,
                 trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func entry(_ id: String, _ mi: MenuItem, price: Double, qty: Int, family: Int = 1) -> LoadedOrderEntry {
        LoadedOrderEntry(id: id, menuItem: mi, menuItemPrice: price, quantity: qty, discount: 0,
                         discountReason: nil, timing: 1, family: family, notes: "", weight: nil,
                         extras: [], cancellations: [])
    }

    func test_render_producesOpaque576Bitmap_withInkAndPaper() {
        let r = ReceiptImageRenderer()
        let bmp = r.render(order: order([entry("1", item("m1", "Σαλάτα", "Salad"), price: 4, qty: 2)]),
                           family: 1, isoCode: "el", hasManyFamilies: false)
        XCTAssertEqual(bmp.width, 576)
        XCTAssertGreaterThan(bmp.height, 200)                       // header + logo + line + total
        XCTAssertEqual(bmp.pixels.count, 576 * 4 * bmp.height)
        // opaque
        XCTAssertTrue(stride(from: 3, to: bmp.pixels.count, by: 4).allSatisfy { bmp.pixels[$0] == 255 })
        // has both ink (near-black) and paper (white)
        var hasInk = false, hasPaper = false
        for i in stride(from: 0, to: bmp.pixels.count, by: 4) {
            if bmp.pixels[i] < 40 { hasInk = true }; if bmp.pixels[i] > 250 { hasPaper = true }
            if hasInk && hasPaper { break }
        }
        XCTAssertTrue(hasInk && hasPaper)
    }

    // Orientation guard (Review Focus 5): a filled rect in the TOP 10 canvas rows
    // must land in the FIRST memory rows.
    func test_context_isTopRowFirst() {
        let bmp = ReceiptImageRenderer.debugTopBarBitmap(width: 16, height: 8, barRows: 2)
        // rows 0..1 black, rows 2..7 white
        func rowIsBlack(_ y: Int) -> Bool { bmp.pixels[(y * 16) * 4] < 40 }
        XCTAssertTrue(rowIsBlack(0)); XCTAssertTrue(rowIsBlack(1))
        XCTAssertFalse(rowIsBlack(7))
    }

    func test_entryPrice_matchesSharedFormula() {
        let r = ReceiptImageRenderer()
        // 10 * 2 - 1.5 discount = 18.5
        let e = LoadedOrderEntry(id: "1", menuItem: item("m", "A", "A", price: 10), menuItemPrice: 10,
                                 quantity: 2, discount: 1.5, discountReason: nil, timing: 1, family: 1,
                                 notes: "", weight: nil, extras: [], cancellations: [])
        XCTAssertEqual(r.entryPrice(e), 18.5, accuracy: 0.001)
    }
}
```

- [ ] **Step 3: Run the tests, verify they fail.**

- [ ] **Step 4: Implement the renderer** — `ReceiptImageRenderer.swift`. Key points: draw with `UIGraphicsImageRenderer` (correct text flip), then extract pixels top-row-first via a flipped bitmap context.

```swift
import UIKit
import CoreGraphics

struct ReceiptImageRenderer {
    private let W = 576
    private let PAD: CGFloat = 3

    func render(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> ReceiptBitmap {
        let ops = layout(order: order, family: family, isoCode: isoCode, hasManyFamilies: hasManyFamilies)
        let height = max(1, Int(ceil(ops.height)))

        let fmt = UIGraphicsImageRendererFormat.default()
        fmt.scale = 1; fmt.opaque = true
        let uiImage = UIGraphicsImageRenderer(size: CGSize(width: W, height: height), format: fmt).image { ctx in
            let cg = ctx.cgContext
            UIColor.white.setFill(); cg.fill(CGRect(x: 0, y: 0, width: W, height: height))
            ops.draw(cg)
        }
        return Self.topFirstBitmap(from: uiImage.cgImage!, width: W, height: height)
    }

    // MARK: shared price formula (verbatim copy — see Global Constraints)
    func entryPrice(_ e: LoadedOrderEntry) -> Double {
        guard e.quantity > 0 else { return 0 }
        var price = e.menuItemPrice
        if let w = e.weight, w > 0 {
            if w < 1000 { price -= price * (Double(1000 - w) / 1000) }
            else { price += price * (Double(w - 1000) / 1000) }
        }
        for extra in e.extras { price += extra.price }
        return ((price * Double(e.quantity) - e.discount) * 10).rounded() / 10
    }

    // MARK: - pixel extraction (top row first)
    static func topFirstBitmap(from image: CGImage, width: Int, height: Int) -> ReceiptBitmap {
        var px = [UInt8](repeating: 255, count: width * 4 * height)
        let cs = CGColorSpace(name: CGColorSpace.sRGB)!
        px.withUnsafeMutableBytes { buf in
            let ctx = CGContext(data: buf.baseAddress, width: width, height: height, bitsPerComponent: 8,
                                bytesPerRow: width * 4, space: cs,
                                bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)!
            ctx.translateBy(x: 0, y: CGFloat(height)); ctx.scaleBy(x: 1, y: -1) // row 0 = top
            ctx.draw(image, in: CGRect(x: 0, y: 0, width: width, height: height))
        }
        return ReceiptBitmap(pixels: px, width: width, height: height)
    }

    // Orientation test helper: a `barRows`-tall black bar at the TOP, rest white.
    static func debugTopBarBitmap(width: Int, height: Int, barRows: Int) -> ReceiptBitmap {
        let fmt = UIGraphicsImageRendererFormat.default(); fmt.scale = 1; fmt.opaque = true
        let img = UIGraphicsImageRenderer(size: CGSize(width: width, height: height), format: fmt).image { ctx in
            UIColor.white.setFill(); ctx.fill(CGRect(x: 0, y: 0, width: width, height: height))
            UIColor.black.setFill(); ctx.fill(CGRect(x: 0, y: 0, width: width, height: barRows))
        }
        return topFirstBitmap(from: img.cgImage!, width: width, height: height)
    }
}
```

Now the layout. Build a value that both measures total height and can draw into a `CGContext` (UIKit current context). Port `buildReceiptCanvas` exactly:

```swift
private extension ReceiptImageRenderer {
    struct DrawOps { let height: CGFloat; let draw: (CGContext) -> Void }

    func money(_ v: Double) -> String {
        let r = (v * 10).rounded() / 10
        return r == r.rounded() ? String(Int(r)) : String(format: "%.1f", r)
    }

    // JS String.prototype.substring(0, end): negative/overflow end clamps to [0, len].
    func jsSubstringPrefix(_ s: String, end: Int) -> String {
        let n = max(0, min(end, s.count))
        return String(s.prefix(n))
    }

    func name(_ mi: MenuItem, _ isoCode: String) -> String { isoCode == "el" ? mi.nameEl : mi.nameEn }

    func layout(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> DrawOps {
        // ---- gather grouped entries for the family (port of familyOrderEntries + groupedOrderEntries) ----
        let all = order.groups.flatMap { $0.entries }
        let fam = all.filter { $0.family == family }
        struct G { let mi: MenuItem; var quantity: Int; var price: Double }
        var grouped: [G] = []
        for e in fam where e.quantity > 0 && e.menuItemPrice > 0 {
            if let i = grouped.firstIndex(where: { $0.mi.id == e.menuItem.id }) {
                grouped[i].quantity += e.quantity; grouped[i].price += entryPrice(e)
            } else {
                grouped.append(G(mi: e.menuItem, quantity: e.quantity, price: entryPrice(e)))
            }
        }
        let familyTotal = (grouped.reduce(0) { $0 + $1.price } * 10).rounded() / 10

        // ---- header strings ----
        let now = Date(); let cal = Calendar.current
        let hh = cal.component(.hour, from: now); let mm = cal.component(.minute, from: now)
        let hm = "\(hh):\(mm < 10 ? "0\(mm)" : "\(mm)")"
        let familyBlock = hasManyFamilies ? "\(family)/" : ""
        let header = "\(order.table.name)/\(familyBlock)\(hm)"
        let totalLine: String = {
            let s = isoCode == "el" ? "Σύνολο %s€" : "Total %s€"
            return s.replacingOccurrences(of: "%s", with: money(familyTotal))
        }()
        let thankYou = isoCode == "el" ? "Ευχαριστούμε πολύ!" : "Thank you!"

        // ---- build a command list with a cursor; run once to measure, once to draw ----
        enum Cmd { case center(String, CGFloat, Bool), left(String, CGFloat, Bool),
                        right(String, CGFloat, Bool), separator, image(CGFloat, CGFloat), gap(CGFloat) }
        var cmds: [Cmd] = []
        cmds.append(.center(header, 18, false))
        cmds.append(.gap(16))
        cmds.append(.image(500, 148))
        cmds.append(.gap(16))
        cmds.append(.separator)
        for g in grouped {
            let qty = g.quantity
            var nm = name(g.mi, isoCode)
            var block = "\(qty) x \(nm)"
            if block.count >= 31 {                       // verbatim truncation rule
                // JS: name.indexOf('/') is the index, or -1 when absent.
                let slashIdx = nm.firstIndex(of: "/").map { nm.distance(from: nm.startIndex, to: $0) } ?? -1
                nm = jsSubstringPrefix(nm, end: slashIdx - (String(qty).count - 1))
                block = "\(qty) x \(nm)"
            }
            let priceBlock = "€\(money(g.price))"
            var dots = ""
            if block.count + priceBlock.count <= 31 {
                dots = String(repeating: ".", count: 31 - (block.count + priceBlock.count))
            }
            cmds.append(.left(block + dots + priceBlock, 30, true))
        }
        cmds.append(.separator)
        cmds.append(.right(totalLine, 32, false))
        cmds.append(.gap(48))
        cmds.append(.center(thankYou, 44, false))
        cmds.append(.gap(16))
        if isoCode == "en" { cmds.append(.center("Tips not required but greatly appreciated.", 20, false)) }

        // ---- cursor pass to measure, closure to draw (baseline-positioned text) ----
        func font(_ size: CGFloat, _ bold: Bool) -> UIFont {
            .monospacedSystemFont(ofSize: size, weight: bold ? .bold : .regular)
        }
        let logo = UIImage(named: "logo")
        func run(_ ctx: CGContext?) -> CGFloat {
            var y: CGFloat = 0
            for c in cmds {
                switch c {
                case let .center(t, fs, b), let .left(t, fs, b), let .right(t, fs, b):
                    let f = font(fs, b)
                    let attrs: [NSAttributedString.Key: Any] = [.font: f, .foregroundColor: UIColor.black]
                    let str = NSAttributedString(string: t, attributes: attrs)
                    y += fs
                    if let ctx { // draw
                        let tw = str.size().width
                        var x: CGFloat = PAD
                        if case .center = c { x = CGFloat(W) / 2 - tw / 2 }
                        if case .right = c { x = CGFloat(W) - PAD - tw }
                        UIGraphicsPushContext(ctx)
                        str.draw(at: CGPoint(x: x, y: y - f.ascender))   // baseline at y
                        UIGraphicsPopContext()
                    }
                    y += 8
                case .separator:
                    y += 8
                    if let ctx {
                        ctx.setStrokeColor(UIColor.black.cgColor); ctx.setLineWidth(2)
                        ctx.move(to: CGPoint(x: 0, y: y)); ctx.addLine(to: CGPoint(x: CGFloat(W), y: y)); ctx.strokePath()
                    }
                    y += 12
                case let .image(w, h):
                    let x = (CGFloat(W) - w) / 2
                    if let ctx, let logo { UIGraphicsPushContext(ctx); logo.draw(in: CGRect(x: x, y: y, width: w, height: h)); UIGraphicsPopContext() }
                    y += h + 8
                case let .gap(px):
                    y += px
                }
            }
            return y
        }
        let height = run(nil)
        return DrawOps(height: height) { ctx in _ = run(ctx) }
    }
}
```

> Implementer note: the two `if case` checks inside the combined text branch require matching on the command; if the Swift compiler rejects the combined `case let .center/.left/.right`, split into three explicit cases that share a helper `drawText(_ t:,_ fs:,_ bold:, align:)`. Keep the cursor math identical.

- [ ] **Step 5: Run the renderer tests, verify pass** (orientation, opacity, ink/paper, price math).

- [ ] **Step 6: Add the payload builder** to the same file:

```swift
protocol ReceiptPayloadBuilding {
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String
}

struct ReceiptPayloadBuilder: ReceiptPayloadBuilding {
    var renderer = ReceiptImageRenderer()
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String {
        EposReceiptEncoder.encode(renderer.render(order: order, family: family, isoCode: isoCode, hasManyFamilies: hasManyFamilies))
    }
}
```

- [ ] **Step 7: Commit** — `feat(ios): add native receipt renderer and payload builder`.

---

## Task 4: `PrintReceiptService`

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/PrintReceiptService.swift`
- Test: `ios/Tests/OrdersAppTests/PrintReceiptServiceTests.swift`

**Interfaces:**
- Consumes: `GraphQLClient`, `TokenStore` (init like `PaymentService`), `OrderDetail`, `ReceiptPrinter`.
- Produces:
  - `final class PrintReceiptService { init(client: GraphQLClient, tokenStore: TokenStore) }`
  - `func fetchOrder(id: String) async throws -> OrderDetail` — mirror `PaymentService.fetchOrder` verbatim (same query/fields incl. `isPaid`, menu-item `nameEl`/`nameEn`, extras; `$id: ID!`; throws `.malformed` if order null; throws `.message("Η παραγγελία δεν είναι ανοιχτή.")` if `status != "OPEN"`).
  - `func fetchPrinters() async throws -> [ReceiptPrinter]` — query `{ printers { id name isReceiptPrinter } }`, map, filter `isReceiptPrinter == true`.
  - `func createPrintJob(printer: String, xml: String) async throws` — `mutation($printer: String!, $xml: String!) { createPrintJob(printer: $printer, xml: $xml) }`; success is the mutation returning without a GraphQL error (boolean payload ignored).

**Context:** Open `PaymentService.swift` as the template for client usage, token header, variable passing, and error mapping. `extension PrintReceiptService: @unchecked Sendable {}` if the VM needs it (match PaymentService).

- [ ] **Step 1: Write failing tests** — `PrintReceiptServiceTests.swift` (MockURLProtocol). Cover: fetchOrder maps an OPEN order into `OrderDetail`; non-OPEN throws the Greek message; null order → `.malformed`; `fetchPrinters` returns only `isReceiptPrinter` ones; `createPrintJob` posts the `printer`/`xml` variables and succeeds on `{"data":{"createPrintJob":true}}`. Model the tests on `PaymentServiceTests.swift` (same MockURLProtocol handler shape, same assertions on request body for variables).

```swift
@MainActor
func test_fetchPrinters_filtersReceiptPrinters() async throws {
    MockURLProtocol.handler = { _ in (resp(200), Data(#"{"data":{"printers":[
        {"id":"1","name":"Κουζίνα","isReceiptPrinter":false},
        {"id":"2","name":"Ταμείο","isReceiptPrinter":true}]}}"#.utf8)) }
    let svc = PrintReceiptService(client: client(), tokenStore: InMemoryTokenStore())
    let printers = try await svc.fetchPrinters()
    XCTAssertEqual(printers.map(\.name), ["Ταμείο"])
}

@MainActor
func test_createPrintJob_sendsVariables() async throws {
    var body: Data?
    MockURLProtocol.handler = { req in body = req.bodyData; return (resp(200), Data(#"{"data":{"createPrintJob":true}}"#.utf8)) }
    let svc = PrintReceiptService(client: client(), tokenStore: InMemoryTokenStore())
    try await svc.createPrintJob(printer: "Ταμείο", xml: "<epos-print/>")
    let s = String(data: body ?? Data(), encoding: .utf8) ?? ""
    XCTAssertTrue(s.contains("createPrintJob"))
    XCTAssertTrue(s.contains("Ταμείο"))
    XCTAssertTrue(s.contains("<epos-print/>"))
}
```

(Reuse the `resp`/`client`/`InMemoryTokenStore` helpers exactly as `PaymentServiceTests` defines them; `req.bodyData` already exists in `MockURLProtocol`.)

- [ ] **Step 2: Run, verify fail.**
- [ ] **Step 3: Implement** `PrintReceiptService` following `PaymentService` conventions.
- [ ] **Step 4: Run, verify pass.**
- [ ] **Step 5: Commit** — `feat(ios): add PrintReceiptService fetch and createPrintJob`.

---

## Task 5: `PrintReceiptViewModel`

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/PrintReceiptViewModel.swift`
- Test: `ios/Tests/OrdersAppTests/PrintReceiptViewModelTests.swift`

**Interfaces:**
- Consumes: `PrintReceiptService`, `ReceiptPayloadBuilding`, `OrderDetail`, `ReceiptPrinter`.
- Produces:
  - `enum PrintLoadState: Equatable { case loading, loaded, failed(String) }`
  - `@Observable final class PrintReceiptViewModel`
    - `init(orderId: String, service: PrintReceiptService, payloadBuilder: ReceiptPayloadBuilding, onUnauthorized: @escaping () -> Void)`
    - vars: `loadState`, `order: OrderDetail`, `printers: [ReceiptPrinter]`, `selectedFamilies: [Int]`, `isoCode: String = "el"`, `isPrinting`, `printError: String?`, `didPrint`
    - `@MainActor func load() async`
    - `@MainActor func print(printer: ReceiptPrinter) async`
    - derived: `allEntries`, `orderFamilies: [Int]` (distinct, sorted), `orderHasManyFamilies: Bool`, `receiptPrinters` (already filtered by service — expose `printers`), `entryPrice`, `totalPrice`, grouped-by-timing accessors for the preview (reuse the same shape `PaymentViewModel` exposes)
    - selection: `isFamilySelected(_:)`, `toggleFamily(_:)`, `allFamiliesSelected`, `toggleAll()`.

**Context:** Model on `PaymentViewModel.swift` — same load/derived/selection patterns, same `@unchecked Sendable` service extension if needed, same `onUnauthorized` routing (`catch GraphQLError.unauthorized { onUnauthorized() }`). `load()` sets `selectedFamilies = orderFamilies` (all). `print()` iterates ascending selected families, builds XML, creates each job; stops on first throw.

- [ ] **Step 1: Write failing tests** — `PrintReceiptViewModelTests.swift` with a fake builder + a stubbed service via MockURLProtocol (model on `PaymentViewModelTests`). Pin all Review Focus items:

```swift
final class FakePayloadBuilder: ReceiptPayloadBuilding {
    var calls: [(family: Int, iso: String)] = []
    var throwOnFamily: Int? = nil
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String {
        calls.append((family, isoCode)); return "<epos-print>f\(family)</epos-print>"
    }
}
```

Tests:
- `test_load_selectsAllFamilies_initially` — two families → `selectedFamilies == orderFamilies`.
- `test_singleFamily_hides_row_and_selects` — one family → `orderHasManyFamilies == false`, that family selected. *(Review Focus 1)*
- `test_toggleAll_and_toggleFamily`.
- `test_print_emptySelection_isNoop` — clear selection, `print` → no builder calls, no mutation, `didPrint == false`. *(Review Focus 2)*
- `test_print_buildsPerFamily_andCreatesJobs` — two families selected, success JSON → builder called twice (ascending), `didPrint == true`, `printError == nil`.
- `test_print_stopsOnFirstFailure` — service mutation returns a GraphQL error on the 2nd call (or builder set to throw-equivalent via a failing service) → `print` stops, `printError == "Σφάλμα εκτύπωσης."`, `didPrint == false`. *(Review Focus 4)*
- `test_load_unauthorized_callsCallback` — 401 → `onUnauthorized` fired. *(Review Focus 3)*

Since `ReceiptPayloadBuilding.buildXml` is non-throwing, model the "payload build failure" path as the service `createPrintJob` throwing (the realistic failure). Keep the no-op/first-failure assertions on the mutation count (assert via the MockURLProtocol handler counting POSTs).

- [ ] **Step 2: Run, verify fail.**
- [ ] **Step 3: Implement** `PrintReceiptViewModel` per the interfaces, mirroring `PaymentViewModel`.

```swift
@MainActor
func print(printer: ReceiptPrinter) async {
    guard !isPrinting, !selectedFamilies.isEmpty else { return }
    isPrinting = true; printError = nil
    do {
        for family in selectedFamilies.sorted() {
            let xml = payloadBuilder.buildXml(order: order, family: family,
                                              isoCode: isoCode, hasManyFamilies: orderHasManyFamilies)
            try await service.createPrintJob(printer: printer.name, xml: xml)
        }
        didPrint = true
    } catch GraphQLError.unauthorized {
        isPrinting = false; onUnauthorized()
    } catch {
        printError = (error as? GraphQLError)?.errorDescription ?? "Σφάλμα εκτύπωσης."
    }
    isPrinting = false
}
```

- [ ] **Step 4: Run, verify pass.**
- [ ] **Step 5: Commit** — `feat(ios): add PrintReceiptViewModel selection and print`.

---

## Task 6: `PrintReceiptView`

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/PrintReceiptView.swift`

**Interfaces:**
- Consumes: `PrintReceiptViewModel`.
- Produces: `struct PrintReceiptView: View { init(model: PrintReceiptViewModel, onFinished: @escaping () -> Void) }`.

**Context:** Model closely on `PaymentView.swift`. Structure:
- `NavigationStack` with a `switch model.loadState` → loading spinner / failed message / loaded content.
- Loaded content: breadcrumb header (`table.name / adults / minors / €totalPrice`); a language control (segmented `Picker` el/en bound to `model.isoCode`); the family quick-select row ("Όλες" toggle-all + one button per family) shown only when `model.orderHasManyFamilies`; a read-only order preview reusing `PaymentView`'s grouped-by-timing row layout (no checkboxes/seal — just qty×name, weight/family/extras/notes, cancellations via the enumerated `ForEach`, per-entry price); and the printer control.
- Printer control: if `model.printers.count == 1`, a single button labelled `printer.name` that calls `await model.print(printer: printer)`; if `> 1`, a `Menu`/dropdown of the printers; disabled when `model.selectedFamilies.isEmpty || model.isPrinting`. If `model.printers.isEmpty`, show a disabled state with a short Greek note ("Δεν υπάρχει εκτυπωτής." — no receipt printer configured).
- Toolbar: "Άκυρο" dismisses (calls `onFinished` without printing — i.e. cancel).
- `.task { await model.load() }`; `.onChange(of: model.didPrint) { if $0 { onFinished() } }`; `.alert` bound to `model.printError`.
- Use `Color.accentColor` (not `.accentColor`) in any ternary `foregroundStyle`, per the payment-slice lesson.

No unit test for the SwiftUI view (consistent with the payment slice). Ensure it compiles and previews.

- [ ] **Step 1: Implement** `PrintReceiptView` mirroring `PaymentView` layout.
- [ ] **Step 2: Build** (`xcodebuild build` or the test command) — verify it compiles.
- [ ] **Step 3: Commit** — `feat(ios): add PrintReceiptView with family and printer selection`.

---

## Task 7: Entry point — swipe action + factory wiring

**Files:**
- Modify: `ios/Sources/OrdersApp/App/OrdersAppApp.swift`
- Modify: `ios/Sources/OrdersApp/App/RootView.swift`
- Modify: `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`
- Modify (if needed): `ios/project.yml` (logo resource)

**Interfaces:**
- Consumes: `PrintReceiptViewModel`, `PrintReceiptView`, `PrintReceiptService`, `ReceiptPayloadBuilder`.

**Context:** Mirror exactly how `makePaymentModel` is threaded App → Root → List for the payment slice.

- [ ] **Step 1:** In `OrdersAppApp.swift`, build a `makePrintReceiptModel: (String) -> PrintReceiptViewModel` factory next to `makePaymentModel` (construct `PrintReceiptService(client:tokenStore:)` + `ReceiptPayloadBuilder()`; pass `onUnauthorized` the same logout handler). Thread it through `RootView` to `OrderListView` the same way `makePaymentModel` is passed.

- [ ] **Step 2:** In `OrderListView.swift`, add a second `.swipeActions(edge: .trailing)` button **"Εκτύπωση"** with `.tint(.blue)` that sets `@State private var printingOrderId: String?` to the row's order id. Keep the existing green "Πληρωμή" swipe and the row-tap (update) behavior unchanged.

- [ ] **Step 3:** Add a second `.fullScreenCover(item: $printingOrderId)` presenting `PrintReceiptView(model: makePrintReceiptModel(id)) { printingOrderId = nil; Task { await model.load() } }` — mirror the payment cover's `onFinished` (clear id, reload the list). Do not redeclare `extension String: Identifiable` if the payment slice already added it.

- [ ] **Step 4:** Ensure the `logo` asset is bundled (Task 3 Step 1). If XcodeGen didn't pick it up, add the resource to `project.yml` under the `OrdersApp` target.

- [ ] **Step 5:** `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro"` — full suite green.

- [ ] **Step 6: Commit** — `feat(ios): open the print screen from the order list via swipe`.

---

## Notes for the executor

- Read `PaymentService.swift`, `PaymentViewModel.swift`, `PaymentView.swift`, and the `makePaymentModel` wiring before Tasks 4–7; the printing equivalents are deliberately parallel.
- The encoder (Task 2) is the correctness-critical piece and is fully pinned by golden vectors derived from the real SDK — do not "simplify" the Bayer matrix, the `0x10→0x20` remap, or the truncating luminance cast.
- The renderer (Task 3) is a faithful layout port; exact glyph pixels differ from the web (CoreText vs WebKit) by design — tests assert structure, not pixel equality.
