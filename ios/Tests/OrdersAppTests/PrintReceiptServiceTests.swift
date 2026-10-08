import XCTest
@testable import OrdersApp

final class PrintReceiptServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func resp(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }
    private func service(_ store: TokenStore = InMemoryTokenStore()) -> PrintReceiptService {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        return PrintReceiptService(client: client, tokenStore: store)
    }

    func test_fetchOrder_maps_open_order_and_sends_variable() async throws {
        let payload = #"""
        {"data":{"order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":4,"minors":1,
          "orderEntryGroups":[{"id":"70","createdAt":"2026-10-08 11:00:00","notes":"",
            "orderEntries":[
              {"id":"100","menuItemPrice":5.0,"quantity":2,"discount":0,"discountReason":null,"timing":1,"family":1,"notes":"","weight":null,"isPaid":false,
                "menuItem":{"id":"9","price":5.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"}],"extras":[]},
                "orderEntryExtras":[],"orderEntryCancellations":[]}
            ]}]}}}
        """#
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.resp(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-print")
        let order = try await service(store).fetchOrder(id: "50")
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-print")
        XCTAssertEqual(order.groups[0].entries.map(\.id), ["100"])
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        XCTAssertEqual((json["variables"] as? [String: Any])?["id"] as? String, "50")
    }

    func test_fetchOrder_rejects_non_open() async {
        MockURLProtocol.handler = { _ in (self.resp(200), Data(#"{"data":{"order":{"id":"50","status":"PAID","orderEntryGroups":[]}}}"#.utf8)) }
        do {
            _ = try await service().fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            guard case .message(let m) = error else { return XCTFail("expected .message") }
            XCTAssertEqual(m, "Η παραγγελία δεν είναι ανοιχτή.")
        } catch { XCTFail("wrong error type") }
    }

    func test_fetchOrder_malformed_when_no_order() async {
        MockURLProtocol.handler = { _ in (self.resp(200), Data(#"{"data":{"order":null}}"#.utf8)) }
        do {
            _ = try await service().fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .malformed = error {} else { XCTFail("expected .malformed") }
        } catch { XCTFail("wrong error type") }
    }

    func test_fetchPrinters_filtersReceiptPrinters() async throws {
        MockURLProtocol.handler = { _ in (self.resp(200), Data(#"{"data":{"printers":[{"id":"1","name":"Κουζίνα","isReceiptPrinter":false},{"id":"2","name":"Ταμείο","isReceiptPrinter":true}]}}"#.utf8)) }
        let printers = try await service().fetchPrinters()
        XCTAssertEqual(printers.map(\.name), ["Ταμείο"])
    }

    func test_createPrintJob_sendsVariables() async throws {
        var body: Data?
        MockURLProtocol.handler = { req in body = req.bodyData; return (self.resp(200), Data(#"{"data":{"createPrintJob":true}}"#.utf8)) }
        try await service().createPrintJob(printer: "Ταμείο", xml: "<epos-print/>")
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: XCTUnwrap(body)) as? [String: Any])
        XCTAssertTrue((json["query"] as? String ?? "").contains("createPrintJob"))
        let vars = try XCTUnwrap(json["variables"] as? [String: Any])
        XCTAssertEqual(vars["printer"] as? String, "Ταμείο")
        XCTAssertEqual(vars["xml"] as? String, "<epos-print/>")
    }
}
