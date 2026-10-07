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
        XCTAssertFalse(data.occupiedTableIds.contains("2"), "edited order 50 own table must not be occupied")
        XCTAssertTrue(data.occupiedTableIds.contains("3"))
        XCTAssertEqual(data.occupiedTableIds, ["3"])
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

    private func kgItem() -> MenuItem {
        MenuItem(id: "8", nameEl: "Τυρί", nameEn: "Cheese", price: 10, priceUnit: "kg", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func pieceItem() -> MenuItem {
        MenuItem(id: "5", nameEl: "Σαλάτα", nameEn: "Salad", price: 3, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }

    func test_updateOrder_serializes_expected_input_and_returns_id() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"updateOrder":{"id":"50"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())

        let existing = LoadedOrderEntry(id: "100", menuItem: pieceItem(), menuItemPrice: 3, quantity: 1, discount: 2.0, discountReason: "ON_THE_HOUSE", timing: 1, family: 1, notes: "", weight: nil, extras: [], cancellations: [EntryCancellation(id: "9", createdAt: "x", cancellationReason: "old"), EntryCancellation(cancellationReason: "νεα")])
        let plainExisting = LoadedOrderEntry(id: "101", menuItem: pieceItem(), menuItemPrice: 3, quantity: 2, discount: 0, discountReason: nil, timing: 1, family: 1, notes: "", weight: nil, extras: [], cancellations: [])
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [existing, plainExisting])
        let order = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 4, minors: 1, groups: [group])
        let newEntry = DraftOrderEntry(menuItem: kgItem(), quantity: 1, family: 2, timing: 3, notes: "νέο", weight: 500, extras: [Extra(id: "1", name: "Λάδι", price: 0.5)], discount: 1)

        let id = try await UpdateOrderService(client: client, tokenStore: store).updateOrder(order: order, newGroupNotes: "Όλα μαζί", newEntries: [newEntry])
        XCTAssertEqual(id, "50")

        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        let orderInput = try XCTUnwrap(input["order"] as? [String: Any])
        XCTAssertEqual((orderInput["table"] as? [String: Any])?["id"] as? String, "2")
        XCTAssertEqual(orderInput["adults"] as? Int, 4)
        XCTAssertNil(orderInput["notes"])  // order.notes must NOT be sent
        let groups = try XCTUnwrap(orderInput["orderEntryGroups"] as? [[String: Any]])
        let entries = try XCTUnwrap(groups[0]["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries[0]["id"] as? String, "100")
        XCTAssertEqual((entries[0]["discount"] as? NSNumber)?.doubleValue, 2.0)
        XCTAssertEqual(entries[0]["discountReason"] as? String, "ON_THE_HOUSE")
        // only the id==nil cancellation is sent
        let cancels = try XCTUnwrap(entries[0]["orderEntryCancellations"] as? [[String: Any]])
        XCTAssertEqual(cancels.count, 1)
        XCTAssertEqual(cancels[0]["cancellationReason"] as? String, "νεα")
        XCTAssertTrue(entries[1]["discountReason"] is NSNull)
        let newGroup = try XCTUnwrap(input["newOrderEntryGroup"] as? [String: Any])
        XCTAssertEqual(newGroup["notes"] as? String, "Όλα μαζί")
        let newEntries = try XCTUnwrap(newGroup["orderEntries"] as? [[String: Any]])
        XCTAssertEqual((newEntries[0]["menuItem"] as? [String: Any])?["id"] as? String, "8")
        XCTAssertEqual(newEntries[0]["weight"] as? Int, 500)
        XCTAssertEqual(newEntries[0]["discount"] as? Int, 1)
        XCTAssertEqual((newEntries[0]["orderEntryExtras"] as? [[String: Any]])?.first?["name"] as? String, "Λάδι")
    }

    func test_transferOrderEntry_posts_ids() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"transferOrderEntry":{"id":"51"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        try await UpdateOrderService(client: client, tokenStore: store).transferOrderEntry(entryId: "100", targetOrderId: "51")
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        XCTAssertEqual(input["orderEntryId"] as? String, "100")
        XCTAssertEqual(input["targetOrderId"] as? String, "51")
    }
}
