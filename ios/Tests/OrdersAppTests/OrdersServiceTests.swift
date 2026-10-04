import XCTest
@testable import OrdersApp

final class OrdersServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetch_sends_token_and_maps_orders() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            return (self.http(200), Data(#"{"data":{"activeOrders":[{"id":"1","status":"OPEN","price":12.0,"createdAt":"2026-10-04 12:00:00","table":{"id":"2","name":"B2"}},{"id":"2","status":"OPEN","price":7.5,"createdAt":"2026-10-04 12:05:00","table":null}]}}"#.utf8))
        }
        let store = InMemoryTokenStore(); store.write("T-active")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let orders = try await OrdersService(client: client, tokenStore: store).fetchActiveOrders()
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-active")
        XCTAssertEqual(orders.count, 2)
        XCTAssertEqual(orders.first?.table?.name, "B2")
        XCTAssertTrue(orders[1].isTakeAway)
    }

    func test_fetch_empty() async throws {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"activeOrders":[]}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let orders = try await OrdersService(client: client, tokenStore: store).fetchActiveOrders()
        XCTAssertTrue(orders.isEmpty)
    }
}
