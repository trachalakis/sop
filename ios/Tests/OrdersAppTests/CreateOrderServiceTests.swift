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

    func test_createOrder_posts_expected_input_and_returns_id() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            return (self.http(200), Data(#"{"data":{"createOrder":{"id":"99"}}}"#.utf8))
        }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())

        let salad = MenuItem(id: "5", nameEl: "Σαλάτα", nameEn: "Salad", price: 3.0, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 1, extras: [])
        let cheese = MenuItem(id: "8", nameEl: "Τυρί", nameEn: "Cheese", price: 10.0, priceUnit: "kg", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 2, extras: [])
        let saladEntry = DraftOrderEntry(menuItem: salad, quantity: 2, family: 1, timing: 1, notes: "χωρίς", weight: nil, extras: [Extra(id: "1", name: "Λάδι", price: 0.5)])
        let cheeseEntry = DraftOrderEntry(menuItem: cheese, quantity: 1, family: 2, timing: 3, notes: "", weight: 500, extras: [])
        let draft = DraftOrder(table: RestaurantTable(id: "2", name: "B2"), adults: 4, minors: 1, notes: "Όλα μαζί", entries: [saladEntry, cheeseEntry])

        let id = try await CreateOrderService(client: client, tokenStore: store).createOrder(draft: draft)
        XCTAssertEqual(id, "99")

        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        XCTAssertEqual((input["table"] as? [String: Any])?["id"] as? String, "2")
        XCTAssertEqual(input["adults"] as? Int, 4)
        XCTAssertEqual(input["minors"] as? Int, 1)
        XCTAssertEqual(input["notes"] as? String, "Όλα μαζί")
        XCTAssertTrue(input["reservationId"] is NSNull)
        let entries = try XCTUnwrap(input["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries.count, 2)
        XCTAssertEqual((entries[0]["menuItem"] as? [String: Any])?["id"] as? String, "5")
        XCTAssertEqual(entries[0]["quantity"] as? Int, 2)
        XCTAssertEqual(entries[0]["timing"] as? Int, 1)
        XCTAssertEqual(entries[0]["notes"] as? String, "χωρίς")
        XCTAssertTrue(entries[0]["weight"] is NSNull)
        let extras = try XCTUnwrap(entries[0]["orderEntryExtras"] as? [[String: Any]])
        XCTAssertEqual(extras[0]["name"] as? String, "Λάδι")
        XCTAssertEqual((extras[0]["price"] as? NSNumber)?.doubleValue, 0.5)
        XCTAssertEqual(entries[1]["weight"] as? Int, 500)
    }

    func test_createOrder_kg_item_nil_weight_serializes_zero() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"createOrder":{"id":"1"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let kg = MenuItem(id: "8", nameEl: "Τυρί", nameEn: "Cheese", price: 10, priceUnit: "kg", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
        let entry = DraftOrderEntry(menuItem: kg, quantity: 1, family: 1, timing: 1, notes: "", weight: nil, extras: [])
        let draft = DraftOrder(table: RestaurantTable(id: "2", name: "B2"), adults: 1, minors: 0, notes: "", entries: [entry])
        _ = try await CreateOrderService(client: client, tokenStore: store).createOrder(draft: draft)
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        let entries = try XCTUnwrap(input["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries[0]["weight"] as? Int, 0)
    }

    func test_createOrder_maps_graphql_error() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"errors":[{"message":"boom"}]}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let draft = DraftOrder(table: RestaurantTable(id: "2", name: "B2"), adults: 1, minors: 0, notes: "", entries: [])
        do {
            _ = try await CreateOrderService(client: client, tokenStore: store).createOrder(draft: draft)
            XCTFail("expected error")
        } catch let error as GraphQLError {
            XCTAssertEqual(error, .message("boom"))
        } catch { XCTFail("wrong error type") }
    }
}
