import XCTest
import CoreGraphics
import UIKit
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

    func test_logoAssetResolves() {
        XCTAssertNotNil(UIImage(named: "logo"))
    }

    func test_payloadBuilder_producesXml() {
        let xml = ReceiptPayloadBuilder().buildXml(order: order([entry("1", item("m1", "A", "A"), price: 4, qty: 1)]), family: 1, isoCode: "en", hasManyFamilies: true)
        XCTAssertTrue(xml.contains("<epos-print"))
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
