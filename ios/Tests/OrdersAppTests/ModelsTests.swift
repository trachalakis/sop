import XCTest
@testable import OrdersApp

final class ModelsTests: XCTestCase {
    func test_appuser_fromJson_coerces_numeric_id() {
        let u = AppUser(json: ["id": 7, "fullName": "Maria"])
        XCTAssertEqual(u.id, "7")
        XCTAssertEqual(u.fullName, "Maria")
    }

    func test_ordersummary_with_table_and_date() {
        let o = OrderSummary(json: [
            "id": "12", "status": "OPEN", "price": 23.5,
            "createdAt": "2026-10-04 14:30:00",
            "table": ["id": "3", "name": "A3"],
        ])
        XCTAssertEqual(o.id, "12")
        XCTAssertEqual(o.price, 23.5, accuracy: 0.0001)
        XCTAssertEqual(o.table?.name, "A3")
        XCTAssertFalse(o.isTakeAway)
        XCTAssertNotNil(o.createdAt)
    }

    func test_ordersummary_null_table_and_int_price() {
        let o = OrderSummary(json: [
            "id": "9", "status": "OPEN", "price": 10,
            "createdAt": "2026-10-04 09:05:00", "table": NSNull(),
        ])
        XCTAssertNil(o.table)
        XCTAssertTrue(o.isTakeAway)
        XCTAssertEqual(o.price, 10.0, accuracy: 0.0001)
    }

    func test_loadedOrderEntry_parses_isPaid() {
        let paid = LoadedOrderEntry(json: ["id": "1", "isPaid": true, "menuItem": ["id": "9"], "orderEntryExtras": [], "orderEntryCancellations": []])
        let unpaid = LoadedOrderEntry(json: ["id": "2", "isPaid": false, "menuItem": ["id": "9"], "orderEntryExtras": [], "orderEntryCancellations": []])
        let missing = LoadedOrderEntry(json: ["id": "3", "menuItem": ["id": "9"], "orderEntryExtras": [], "orderEntryCancellations": []])
        XCTAssertTrue(paid.isPaid)
        XCTAssertFalse(unpaid.isPaid)
        XCTAssertFalse(missing.isPaid, "missing isPaid defaults to false")
    }

    func test_receiptPrinter_parses_json() {
        let p = ReceiptPrinter(json: ["id": "7", "name": "Ταμείο", "isReceiptPrinter": true])
        XCTAssertEqual(p.id, "7")
        XCTAssertEqual(p.name, "Ταμείο")
        XCTAssertTrue(p.isReceiptPrinter)
        let d = ReceiptPrinter(json: ["id": 9, "name": "X"])   // numeric id, missing flag
        XCTAssertEqual(d.id, "9")
        XCTAssertFalse(d.isReceiptPrinter)
    }
}
