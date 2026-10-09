import XCTest
@testable import OrdersApp

@MainActor
final class OrderListViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }
    private func makeVM(onUnauthorized: @escaping () -> Void = {}) -> OrderListViewModel {
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        return OrderListViewModel(service: OrdersService(client: client, tokenStore: store), onUnauthorized: onUnauthorized)
    }

    func test_load_success_sets_loaded() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"activeOrders":[{"id":"1","status":"OPEN","price":12.0,"createdAt":"2026-10-04 12:00:00","table":{"id":"2","name":"B2"}}]}}"#.utf8)) }
        let vm = makeVM()
        await vm.load()
        guard case .loaded(let orders) = vm.state else { return XCTFail("expected loaded") }
        XCTAssertEqual(orders.count, 1)
    }

    func test_load_401_sets_error_and_signals_unauthorized() async {
        MockURLProtocol.handler = { _ in (self.http(401), Data("{}".utf8)) }
        var signaled = false
        let vm = makeVM(onUnauthorized: { signaled = true })
        await vm.load()
        if case .error = vm.state {} else { XCTFail("expected error state") }
        XCTAssertTrue(signaled)
    }

    private func summary(_ id: String) -> OrderSummary {
        OrderSummary(id: id, status: "OPEN", price: 1, createdAt: nil, table: RestaurantTable(id: id, name: "T\(id)"))
    }

    // Each refresh test seeds `state` directly to stand in for an existing list,
    // then exercises refresh() with a single request. (Chaining a live load() +
    // refresh() issues two identical requests, which the MockURLProtocol harness
    // mishandles — the second escapes the mock and crashes the runner.)

    func test_refresh_success_updates_list_without_loading() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"activeOrders":[{"id":"7","status":"OPEN","price":12.0,"createdAt":"2026-10-04 12:00:00","table":{"id":"2","name":"B2"}}]}}"#.utf8)) }
        let vm = makeVM()
        vm.state = .loaded([summary("9")])
        await vm.refresh()
        guard case .loaded(let after) = vm.state else { return XCTFail("expected loaded") }
        XCTAssertEqual(after.map(\.id), ["7"])
    }

    func test_refresh_failure_keeps_last_good_list() async {
        MockURLProtocol.handler = { _ in (self.http(500), Data("{}".utf8)) }
        let vm = makeVM()
        vm.state = .loaded([summary("1")])
        await vm.refresh()
        guard case .loaded(let orders) = vm.state else { return XCTFail("expected last-good loaded, not error") }
        XCTAssertEqual(orders.map(\.id), ["1"])
    }

    func test_refresh_401_signals_unauthorized_and_keeps_list() async {
        MockURLProtocol.handler = { _ in (self.http(401), Data("{}".utf8)) }
        var signaled = false
        let vm = makeVM(onUnauthorized: { signaled = true })
        vm.state = .loaded([summary("1")])
        await vm.refresh()
        XCTAssertTrue(signaled)
        guard case .loaded = vm.state else { return XCTFail("expected list preserved on 401 refresh") }
    }
}
