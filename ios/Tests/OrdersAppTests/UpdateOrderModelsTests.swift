import XCTest
@testable import OrdersApp

final class UpdateOrderModelsTests: XCTestCase {
    private let entryJson: [String: Any] = [
        "id": "100",
        "menuItemPrice": 10.0,
        "quantity": 2,
        "discount": 1.5,
        "discountReason": "ON_THE_HOUSE",
        "timing": 3,
        "family": 2,
        "notes": "χωρίς",
        "weight": 500,
        "menuItem": [
            "id": "8", "price": 10.0, "priceUnit": "kg", "isDrink": false,
            "trackAvailableQuantity": false, "availableQuantity": 0, "menuPosition": 1,
            "translations": [["name": "Τυρί", "language": "el"], ["name": "Cheese", "language": "en"]],
            "extras": [],
        ],
        "orderEntryExtras": [["name": "Λάδι", "price": 0.5]],
        "orderEntryCancellations": [["id": "9", "createdAt": "2026-10-07 12:00:00", "cancellationReason": "λάθος"]],
    ]

    func test_loadedOrderEntry_parses() {
        let e = LoadedOrderEntry(json: entryJson)
        XCTAssertEqual(e.id, "100")
        XCTAssertEqual(e.menuItem.nameEl, "Τυρί")
        XCTAssertEqual(e.menuItemPrice, 10.0, accuracy: 0.001)
        XCTAssertEqual(e.quantity, 2)
        XCTAssertEqual(e.discount, 1.5, accuracy: 0.001)
        XCTAssertEqual(e.discountReason, "ON_THE_HOUSE")
        XCTAssertEqual(e.timing, 3)
        XCTAssertEqual(e.family, 2)
        XCTAssertEqual(e.weight, 500)
        XCTAssertEqual(e.extras, [Extra(id: "", name: "Λάδι", price: 0.5)])
        XCTAssertEqual(e.cancellations.count, 1)
        XCTAssertEqual(e.cancellations[0].id, "9")
        XCTAssertEqual(e.cancellations[0].cancellationReason, "λάθος")
    }

    func test_orderDetail_parses_groups_and_header() {
        let json: [String: Any] = [
            "id": "50",
            "table": ["id": "2", "name": "B2"],
            "adults": 4, "minors": 1, "status": "OPEN",
            "orderEntryGroups": [[
                "id": "70", "createdAt": "2026-10-07 11:00:00", "notes": "Όλα μαζί",
                "orderEntries": [entryJson],
            ]],
        ]
        let o = OrderDetail(json: json)
        XCTAssertEqual(o.id, "50")
        XCTAssertEqual(o.table?.name, "B2")
        XCTAssertEqual(o.adults, 4)
        XCTAssertEqual(o.minors, 1)
        XCTAssertEqual(o.groups.count, 1)
        XCTAssertEqual(o.groups[0].notes, "Όλα μαζί")
        XCTAssertEqual(o.groups[0].entries.count, 1)
    }

    func test_newCancellation_has_nil_id() {
        let c = EntryCancellation(cancellationReason: "test")
        XCTAssertNil(c.id)
        XCTAssertEqual(c.cancellationReason, "test")
    }

    func test_draftOrderEntry_discount_defaults_zero() {
        let item = MenuItem(id: "1", nameEl: "x", nameEn: "x", price: 1, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
        let e = DraftOrderEntry(menuItem: item, quantity: 1, family: 1, timing: 1, notes: "", weight: nil, extras: [])
        XCTAssertEqual(e.discount, 0, accuracy: 0.001)
    }
}
