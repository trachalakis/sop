import XCTest
@testable import OrdersApp

final class UpdateOrderViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func vm(order: OrderDetail = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [])) -> UpdateOrderViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let service = UpdateOrderService(client: client, tokenStore: InMemoryTokenStore())
        let m = UpdateOrderViewModel(orderId: "50", service: service, onUnauthorized: {})
        m.order = order
        return m
    }
    private func item(_ id: String, _ nameEn: String, price: Double = 5, unit: String = "piece", drink: Bool = false) -> MenuItem {
        MenuItem(id: id, nameEl: nameEn, nameEn: nameEn, price: price, priceUnit: unit, isDrink: drink, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func loaded(_ id: String, _ nameEn: String, price: Double, qty: Int, discount: Double = 0, weight: Int? = nil, family: Int = 1) -> LoadedOrderEntry {
        LoadedOrderEntry(id: id, menuItem: item("m\(id)", nameEn, price: price), menuItemPrice: price, quantity: qty, discount: discount, discountReason: nil, timing: 1, family: family, notes: "", weight: weight, extras: [], cancellations: [])
    }

    func test_entryPrice_loaded_with_discount() {
        let m = vm()
        let e = loaded("1", "Food", price: 10, qty: 2, discount: 1.5)
        XCTAssertEqual(m.entryPrice(e), 18.5, accuracy: 0.001)      // 10*2 - 1.5
        XCTAssertEqual(m.priceNoDiscount(e), 20.0, accuracy: 0.001)
    }

    func test_entryPrice_kg_and_zero_quantity() {
        let m = vm()
        let kg = LoadedOrderEntry(id: "2", menuItem: item("k", "Cheese", price: 10, unit: "kg"), menuItemPrice: 10, quantity: 1, discount: 0, discountReason: nil, timing: 1, family: 1, notes: "", weight: 500, extras: [], cancellations: [])
        XCTAssertEqual(m.entryPrice(kg), 5.0, accuracy: 0.001)
        let zero = loaded("3", "Food", price: 10, qty: 0)
        XCTAssertEqual(m.entryPrice(zero), 0, accuracy: 0.001)
    }

    func test_totalPrice_and_manyFamilies_over_existing_and_new() {
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [loaded("1", "Food", price: 4, qty: 1, family: 3)])
        let m = vm(order: OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [group]))
        m.addNewEntry(menuItem: item("9", "Cola", price: 2, drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.totalPrice, 6.0, accuracy: 0.001)
        XCTAssertTrue(m.orderHasManyFamilies)
    }

    func test_addNewEntry_dedup_and_ordering() {
        let m = vm()
        m.addNewEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addNewEntry(menuItem: item("d", "Cola", drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addNewEntry(menuItem: item("b", "Bread"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.newEntries.map(\.menuItem.id), ["b", "f", "d"])
        m.addNewEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.newEntries.first(where: { $0.menuItem.id == "f" })?.quantity, 2)
    }

    @MainActor
    func test_load_populates_and_sets_loaded() async {
        let payload = #"""
        {"data":{"order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":3,"minors":0,"orderEntryGroups":[]},
          "menuSections":[],"tables":[{"id":"2","name":"B2"}],"activeOrders":[{"id":"50","table":{"id":"2","name":"B2"}}],"activeUser":{"id":"1","fullName":"W"}}}
        """#
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(payload.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = UpdateOrderViewModel(orderId: "50", service: UpdateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.load()
        XCTAssertEqual(m.loadState, .loaded)
        XCTAssertEqual(m.order.adults, 3)
        XCTAssertEqual(m.tables.map(\.name), ["B2"])
    }
}
