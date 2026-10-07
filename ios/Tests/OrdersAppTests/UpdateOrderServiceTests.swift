import XCTest
@testable import OrdersApp

final class UpdateOrderServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetchOrder_parses_roots_and_sends_token() async throws {
        let payload = #"""
        {"data":{
          "order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":4,"minors":1,
            "orderEntryGroups":[{"id":"70","createdAt":"2026-10-07 11:00:00","notes":"",
              "orderEntries":[{"id":"100","menuItemPrice":5.0,"quantity":2,"discount":0,"discountReason":null,"timing":1,"family":1,"notes":"","weight":null,
                "menuItem":{"id":"9","price":5.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"},{"name":"Salad","language":"en"}],"extras":[]},
                "orderEntryExtras":[],"orderEntryCancellations":[]}]}]},
          "menuSections":[{"id":"1","translations":[{"name":"Ορεκτικά","language":"el"}],"menuItems":[]}],
          "tables":[{"id":"2","name":"B2"},{"id":"3","name":"B3"}],
          "activeOrders":[{"id":"50","table":{"id":"2","name":"B2"}},{"id":"51","table":{"id":"3","name":"B3"}}],
          "activeUser":{"id":"77","fullName":"W"}
        }}
        """#
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-upd")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let data = try await UpdateOrderService(client: client, tokenStore: store).fetchOrder(id: "50")
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-upd")
        XCTAssertEqual(data.order.id, "50")
        XCTAssertEqual(data.order.groups[0].entries[0].menuItem.nameEl, "Σαλάτα")
        XCTAssertEqual(data.menuSections.count, 1)
        XCTAssertEqual(data.tables.map(\.name), ["B2", "B3"])
        XCTAssertEqual(data.occupiedTableIds, ["2", "3"])
        XCTAssertEqual(data.activeOrders.count, 2)
        XCTAssertEqual(data.waiter?.fullName, "W")
    }

    func test_fetchOrder_rejects_non_open() async {
        let payload = #"{"data":{"order":{"id":"50","status":"PAID","orderEntryGroups":[]},"menuSections":[],"tables":[],"activeOrders":[],"activeUser":null}}"#
        MockURLProtocol.handler = { _ in (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        do {
            _ = try await UpdateOrderService(client: client, tokenStore: store).fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .message = error {} else { XCTFail("expected .message") }
        } catch { XCTFail("wrong error type") }
    }

    func test_fetchOrder_malformed_when_no_order() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"menuSections":[],"tables":[],"activeOrders":[],"activeUser":null}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        do {
            _ = try await UpdateOrderService(client: client, tokenStore: store).fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .malformed = error {} else { XCTFail("expected .malformed") }
        } catch { XCTFail("wrong error type") }
    }
}
