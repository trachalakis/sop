import XCTest
@testable import OrdersApp

final class PaymentServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }
    private func service(_ store: TokenStore) -> PaymentService {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        return PaymentService(client: client, tokenStore: store)
    }

    func test_fetchOrder_parses_isPaid_and_sends_token() async throws {
        let payload = #"""
        {"data":{"order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":4,"minors":1,
          "orderEntryGroups":[{"id":"70","createdAt":"2026-10-08 11:00:00","notes":"",
            "orderEntries":[
              {"id":"100","menuItemPrice":5.0,"quantity":2,"discount":0,"discountReason":null,"timing":1,"family":1,"notes":"","weight":null,"isPaid":false,
                "menuItem":{"id":"9","price":5.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"}],"extras":[]},
                "orderEntryExtras":[],"orderEntryCancellations":[]},
              {"id":"101","menuItemPrice":3.0,"quantity":1,"discount":0,"discountReason":null,"timing":1,"family":1,"notes":"","weight":null,"isPaid":true,
                "menuItem":{"id":"8","price":3.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":2,"translations":[{"name":"Ψωμί","language":"el"}],"extras":[]},
                "orderEntryExtras":[],"orderEntryCancellations":[]}
            ]}]}}}
        """#
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-pay")
        let order = try await service(store).fetchOrder(id: "50")
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-pay")
        let entries = order.groups[0].entries
        XCTAssertEqual(entries.map(\.id), ["100", "101"])
        XCTAssertFalse(entries[0].isPaid)
        XCTAssertTrue(entries[1].isPaid)
        // the $id variable is sent, not interpolated
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        XCTAssertEqual((json["variables"] as? [String: Any])?["id"] as? String, "50")
    }

    func test_fetchOrder_rejects_non_open() async {
        let payload = #"{"data":{"order":{"id":"50","status":"PAID","orderEntryGroups":[]}}}"#
        MockURLProtocol.handler = { _ in (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        do {
            _ = try await service(store).fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .message = error {} else { XCTFail("expected .message") }
        } catch { XCTFail("wrong error type") }
    }

    func test_fetchOrder_malformed_when_no_order() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        do {
            _ = try await service(store).fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .malformed = error {} else { XCTFail("expected .malformed") }
        } catch { XCTFail("wrong error type") }
    }

    func test_processPayment_posts_orderId_and_entry_ids() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"processPayment":{"id":"50"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        try await service(store).processPayment(orderId: "50", entryIds: ["100", "103"])
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        XCTAssertEqual(input["orderId"] as? String, "50")
        let entries = try XCTUnwrap(input["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries.map { $0["id"] as? String }, ["100", "103"])
    }
}
