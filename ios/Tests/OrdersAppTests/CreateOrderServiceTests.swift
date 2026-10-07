import XCTest
@testable import OrdersApp

final class CreateOrderServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetch_parses_all_roots_and_sends_token() async throws {
        var captured: URLRequest?
        let payload = #"""
        {"data":{
          "menuSections":[{"id":"1","translations":[{"name":"Ορεκτικά","language":"el"}],
            "menuItems":[{"id":"9","trackAvailableQuantity":false,"availableQuantity":0,"isDrink":false,"price":3.0,"priceUnit":"piece","menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"},{"name":"Salad","language":"en"}],"extras":[]}]}],
          "tables":[{"id":"2","name":"B2"},{"id":"3","name":"B3"}],
          "activeOrders":[{"id":"50","table":{"id":"3","name":"B3"}},{"id":"51","table":null}],
          "activeUser":{"id":"77","fullName":"Waiter One"}
        }}
        """#
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-ref")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let data = try await CreateOrderService(client: client, tokenStore: store).fetchCreateOrderData()
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-ref")
        XCTAssertEqual(data.menuSections.count, 1)
        XCTAssertEqual(data.menuSections[0].menuItems[0].nameEl, "Σαλάτα")
        XCTAssertEqual(data.tables.map(\.name), ["B2", "B3"])
        XCTAssertEqual(data.occupiedTableIds, ["3"])
        XCTAssertEqual(data.waiter?.fullName, "Waiter One")
    }
}
