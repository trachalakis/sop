import XCTest
@testable import OrdersApp

final class PaymentViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }

    private func vm(_ order: OrderDetail) -> PaymentViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let service = PaymentService(client: client, tokenStore: InMemoryTokenStore())
        let m = PaymentViewModel(orderId: "50", service: service, onUnauthorized: {})
        m.order = order
        m.selectInitialUnpaid()
        return m
    }
    private func item(_ id: String, price: Double = 5, unit: String = "piece") -> MenuItem {
        MenuItem(id: id, nameEl: "Φαγητό", nameEn: "Food", price: price, priceUnit: unit, isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func entry(_ id: String, price: Double = 5, qty: Int = 1, discount: Double = 0, weight: Int? = nil, family: Int = 1, extras: [Extra] = [], paid: Bool = false) -> LoadedOrderEntry {
        LoadedOrderEntry(id: id, menuItem: item("m\(id)", price: price, unit: weight == nil ? "piece" : "kg"), menuItemPrice: price, quantity: qty, discount: discount, discountReason: nil, timing: 1, family: family, notes: "", weight: weight, extras: extras, cancellations: [], isPaid: paid)
    }
    private func order(_ entries: [LoadedOrderEntry]) -> OrderDetail {
        OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [LoadedEntryGroup(id: "70", createdAt: "2026-10-08 11:00:00", notes: "", entries: entries)])
    }

    func test_initial_selection_is_all_unpaid() {
        let m = vm(order([entry("1"), entry("2", paid: true), entry("3")]))
        XCTAssertEqual(m.selectedEntryIds, ["1", "3"])
    }

    func test_load_fully_paid_leaves_selection_empty() {
        let m = vm(order([entry("1", paid: true), entry("2", paid: true)]))
        XCTAssertTrue(m.selectedEntryIds.isEmpty)
        XCTAssertTrue(m.unpaidEntries.isEmpty)
    }

    func test_toggle_adds_and_removes() {
        let m = vm(order([entry("1"), entry("2")]))
        m.toggle(m.allEntries[0])
        XCTAssertFalse(m.isSelected(m.allEntries[0]))
        m.toggle(m.allEntries[0])
        XCTAssertTrue(m.isSelected(m.allEntries[0]))
    }

    func test_toggle_paid_entry_is_noop() {
        let m = vm(order([entry("1"), entry("2", paid: true)]))
        m.toggle(m.allEntries[1])
        XCTAssertFalse(m.isSelected(m.allEntries[1]), "paid entry can never be selected")
    }

    func test_toggleAll_clears_then_selects_all_unpaid() {
        let m = vm(order([entry("1"), entry("2", paid: true), entry("3")]))
        m.toggleAll()                      // non-empty -> clear
        XCTAssertTrue(m.selectedEntryIds.isEmpty)
        m.toggleAll()                      // empty -> all unpaid
        XCTAssertEqual(m.selectedEntryIds, ["1", "3"])
    }

    func test_selectFamily_and_entriesBelongTo() {
        let m = vm(order([entry("1", family: 1), entry("2", family: 2), entry("3", family: 2)]))
        m.selectFamily(2)
        XCTAssertEqual(m.selectedEntryIds, ["2", "3"])
        XCTAssertTrue(m.entriesBelongTo(2))
        XCTAssertFalse(m.entriesBelongTo(1))
    }

    func test_selectFamily_excludes_paid() {
        let m = vm(order([entry("1", family: 2, paid: true), entry("2", family: 2)]))
        m.selectFamily(2)
        XCTAssertEqual(m.selectedEntryIds, ["2"], "paid entry of that family must not be selected")
    }

    func test_orderFamilies_sorted_distinct_unpaid() {
        let m = vm(order([entry("1", family: 3), entry("2", family: 1), entry("3", family: 3), entry("4", family: 5, paid: true)]))
        XCTAssertEqual(m.orderFamilies, [1, 3])   // distinct unpaid families, sorted; paid family 5 excluded
    }

    func test_orderFamilies_single_family() {
        let m = vm(order([entry("1", family: 1), entry("2", family: 1)]))
        XCTAssertEqual(m.orderFamilies, [1])
    }

    func test_totalPrice_sums_selected_only() {
        let kg = entry("1", price: 10, qty: 1, weight: 500)                 // 10 * 0.5 = 5.0
        let withExtra = entry("2", price: 4, qty: 2, discount: 1, extras: [Extra(id: "e", name: "Λάδι", price: 0.5)]) // (4+0.5)*2 - 1 = 8.0
        let m = vm(order([kg, withExtra]))
        XCTAssertEqual(m.totalPrice, 13.0, accuracy: 0.001)
        m.toggle(m.allEntries[1])                                          // deselect withExtra
        XCTAssertEqual(m.totalPrice, 5.0, accuracy: 0.001)
    }

    @MainActor
    func test_pay_sends_only_selected_and_sets_didSave() async {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(#"{"data":{"processPayment":{"id":"50"}}}"#.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = PaymentViewModel(orderId: "50", service: PaymentService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.order = order([entry("1"), entry("2"), entry("3")])
        m.selectInitialUnpaid()
        m.toggle(m.allEntries[1])          // deselect "2" -> selection {1,3}
        await m.pay()
        XCTAssertTrue(m.didSave)
        XCTAssertFalse(m.isSaving)
        XCTAssertNil(m.saveError)
        let body = try! XCTUnwrap(captured?.bodyData)
        let json = try! XCTUnwrap(try! JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try! XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        let ids = Set((input["orderEntries"] as? [[String: Any]] ?? []).compactMap { $0["id"] as? String })
        XCTAssertEqual(ids, ["1", "3"])
    }

    @MainActor
    func test_pay_empty_selection_is_noop() async {
        var called = false
        MockURLProtocol.handler = { req in called = true; return (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(#"{"data":{"processPayment":{"id":"50"}}}"#.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = PaymentViewModel(orderId: "50", service: PaymentService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.order = order([entry("1", paid: true)])
        m.selectInitialUnpaid()
        await m.pay()
        XCTAssertFalse(called, "no request when nothing selected")
        XCTAssertFalse(m.didSave)
    }

    @MainActor
    func test_pay_failure_sets_error_and_keeps_selection() async {
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 500, httpVersion: nil, headerFields: nil)!, Data("boom".utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = PaymentViewModel(orderId: "50", service: PaymentService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.order = order([entry("1")])
        m.selectInitialUnpaid()
        await m.pay()
        XCTAssertFalse(m.didSave)
        XCTAssertNotNil(m.saveError)
        XCTAssertEqual(m.selectedEntryIds, ["1"], "selection preserved after failure")
    }

    @MainActor
    func test_load_unauthorized_calls_onUnauthorized() async {
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 401, httpVersion: nil, headerFields: nil)!, Data("no".utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        var unauth = false
        let m = PaymentViewModel(orderId: "50", service: PaymentService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: { unauth = true })
        await m.load()
        XCTAssertTrue(unauth)
        if case .failed = m.loadState {} else { XCTFail("expected .failed") }
    }
}
