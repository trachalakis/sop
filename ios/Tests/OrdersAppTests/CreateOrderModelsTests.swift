import XCTest
@testable import OrdersApp

final class CreateOrderModelsTests: XCTestCase {
    func test_menuSection_parses_el_name_and_items() throws {
        let json: [String: Any] = [
            "id": 7,
            "translations": [["name": "Ορεκτικά", "language": "el"], ["name": "Starters", "language": "en"]],
            "menuItems": [[
                "id": "5",
                "trackAvailableQuantity": true,
                "availableQuantity": 3,
                "isDrink": false,
                "price": 4.5,
                "priceUnit": "piece",
                "menuPosition": 2,
                "translations": [["name": "Ψωμί", "language": "el"], ["name": "Bread", "language": "en"]],
                "extras": [["id": "1", "name": "Λάδι", "price": 0.5]],
            ]],
        ]
        let section = MenuSection(json: json)
        XCTAssertEqual(section.id, "7")
        XCTAssertEqual(section.name, "Ορεκτικά")
        XCTAssertEqual(section.menuItems.count, 1)
        let item = section.menuItems[0]
        XCTAssertEqual(item.id, "5")
        XCTAssertEqual(item.nameEl, "Ψωμί")
        XCTAssertEqual(item.nameEn, "Bread")
        XCTAssertTrue(item.isBread)
        XCTAssertFalse(item.isDrink)
        XCTAssertEqual(item.price, 4.5, accuracy: 0.001)
        XCTAssertTrue(item.trackAvailableQuantity)
        XCTAssertEqual(item.availableQuantity, 3)
        XCTAssertEqual(item.menuPosition, 2)
        XCTAssertEqual(item.extras, [Extra(id: "1", name: "Λάδι", price: 0.5)])
    }

    func test_draft_order_defaults_equatable() {
        let a = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
        let b = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
        XCTAssertEqual(a, b)
        let entry = DraftOrderEntry(menuItem: MenuItem(id: "1", nameEl: "x", nameEn: "x", price: 1, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: []), quantity: 1, family: 1, timing: 1, notes: "", weight: nil, extras: [])
        XCTAssertEqual(entry.quantity, 1)
        XCTAssertNotEqual(entry.id, UUID(uuid: (0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0)))
    }
}
