import XCTest
@testable import OrdersApp

final class CreateOrderViewModelTests: XCTestCase {
    private func vm() -> CreateOrderViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let service = CreateOrderService(client: client, tokenStore: InMemoryTokenStore())
        return CreateOrderViewModel(service: service, onUnauthorized: {})
    }
    private func item(_ id: String, _ nameEn: String, price: Double = 5, unit: String = "piece", drink: Bool = false) -> MenuItem {
        MenuItem(id: id, nameEl: nameEn, nameEn: nameEn, price: price, priceUnit: unit, isDrink: drink, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }

    func test_addEntry_dedups_identical() {
        let m = vm()
        let salad = item("1", "Salad")
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.count, 1)
        XCTAssertEqual(m.draft.entries[0].quantity, 2)
    }

    func test_addEntry_distinct_family_creates_separate() {
        let m = vm()
        let salad = item("1", "Salad")
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: salad, timing: 1, family: 2, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.count, 2)
    }

    func test_addEntry_orders_bread_food_drink() {
        let m = vm()
        m.addEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("d", "Cola", drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("b", "Bread"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.map(\.menuItem.id), ["b", "f", "d"])
        XCTAssertEqual(m.draft.entries[0].timing, 0) // bread forced
        XCTAssertEqual(m.draft.entries[2].timing, 6) // drink forced
    }

    func test_entryPrice_plain_and_extras_and_quantity() {
        let m = vm()
        let e = DraftOrderEntry(menuItem: item("1", "x", price: 4), quantity: 3, family: 1, timing: 1, notes: "", weight: nil, extras: [Extra(id: "1", name: "e", price: 0.5)])
        XCTAssertEqual(m.entryPrice(e), 13.5, accuracy: 0.001) // (4 + 0.5) * 3
    }

    func test_entryPrice_kg_under_and_over_1000() {
        let m = vm()
        let kg = item("1", "Cheese", price: 10, unit: "kg")
        let under = DraftOrderEntry(menuItem: kg, quantity: 1, family: 1, timing: 1, notes: "", weight: 500, extras: [])
        XCTAssertEqual(m.entryPrice(under), 5.0, accuracy: 0.001)
        let over = DraftOrderEntry(menuItem: kg, quantity: 1, family: 1, timing: 1, notes: "", weight: 1500, extras: [])
        XCTAssertEqual(m.entryPrice(over), 15.0, accuracy: 0.001)
    }

    func test_totalPrice_and_manyFamilies_and_filtering() {
        let m = vm()
        m.addEntry(menuItem: item("1", "Food", price: 4), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("2", "Cola", price: 2, drink: true), timing: 1, family: 3, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.totalPrice, 6.0, accuracy: 0.001)
        XCTAssertTrue(m.orderHasManyFamilies)
        XCTAssertEqual(m.entries(forTiming: 2).map(\.menuItem.id), ["1"])
        XCTAssertEqual(m.entries(forTiming: 6).map(\.menuItem.id), ["2"])
    }

    func test_increment_decrement_delete() {
        let m = vm()
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        let e = m.draft.entries[0]
        m.incrementQuantity(e)
        XCTAssertEqual(m.draft.entries[0].quantity, 2)
        m.decrementQuantity(e)
        XCTAssertEqual(m.draft.entries[0].quantity, 1)
        m.decrementQuantity(e) // qty 1 -> removes
        XCTAssertTrue(m.draft.entries.isEmpty)
    }

    func test_isTableOccupied() {
        let m = vm()
        m.occupiedTableIds = ["3"]
        XCTAssertTrue(m.isTableOccupied(RestaurantTable(id: "3", name: "B3")))
        XCTAssertFalse(m.isTableOccupied(RestaurantTable(id: "2", name: "B2")))
    }

    @MainActor
    func test_load_success_populates_and_sets_loaded() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"data":{"menuSections":[],"tables":[{"id":"2","name":"B2"}],"activeOrders":[],"activeUser":{"id":"1","fullName":"W"}}}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.load()
        XCTAssertEqual(m.loadState, .loaded)
        XCTAssertEqual(m.tables.map(\.name), ["B2"])
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_load_unauthorized_triggers_callback_and_failed() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 401, httpVersion: nil, headerFields: nil)!, Data("{}".utf8))
        }
        var loggedOut = false
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: { loggedOut = true })
        await m.load()
        XCTAssertTrue(loggedOut)
        if case .failed = m.loadState {} else { XCTFail("expected failed") }
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_success_sets_didSave() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"data":{"createOrder":{"id":"42"}}}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.draft.table = RestaurantTable(id: "2", name: "B2"); m.draft.adults = 2; m.draft.minors = 0
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        await m.save()
        XCTAssertTrue(m.didSave)
        XCTAssertNil(m.saveError)
        XCTAssertFalse(m.isSaving)
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_error_sets_saveError_and_preserves_draft() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"errors":[{"message":"nope"}]}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        await m.save()
        XCTAssertFalse(m.didSave)
        XCTAssertEqual(m.saveError, "nope")
        XCTAssertEqual(m.draft.entries.count, 1)
        XCTAssertFalse(m.isSaving)
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_noop_when_no_entries() async {
        MockURLProtocol.handler = { _ in
            XCTFail("save() with no entries must not make a network call")
            return (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data("{}".utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.save()
        XCTAssertFalse(m.didSave)
        XCTAssertFalse(m.isSaving)
        MockURLProtocol.handler = nil
    }
}
