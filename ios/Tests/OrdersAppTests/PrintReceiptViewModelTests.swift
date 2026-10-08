import XCTest
@testable import OrdersApp

final class FakePayloadBuilder: ReceiptPayloadBuilding {
    var calls: [(family: Int, iso: String)] = []
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String {
        calls.append((family, isoCode))
        return "<epos-print>f\(family)</epos-print>"
    }
}

final class PrintReceiptViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }

    private func resp(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }
    private func client() -> GraphQLClient {
        GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
    }
    private func makeVM(builder: FakePayloadBuilder = FakePayloadBuilder(), onUnauthorized: @escaping () -> Void = {}) -> PrintReceiptViewModel {
        PrintReceiptViewModel(orderId: "50",
                              service: PrintReceiptService(client: client(), tokenStore: InMemoryTokenStore()),
                              payloadBuilder: builder, onUnauthorized: onUnauthorized)
    }
    private func item(_ id: String) -> MenuItem {
        MenuItem(id: id, nameEl: "Φαγητό", nameEn: "Food", price: 5, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func entry(_ id: String, family: Int) -> LoadedOrderEntry {
        LoadedOrderEntry(id: id, menuItem: item("m\(id)"), menuItemPrice: 5, quantity: 1, discount: 0, discountReason: nil, timing: 1, family: family, notes: "", weight: nil, extras: [], cancellations: [], isPaid: false)
    }
    private func order(families: [Int]) -> OrderDetail {
        OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0,
                    groups: [LoadedEntryGroup(id: "70", createdAt: "2026-10-08 11:00:00", notes: "",
                                              entries: families.enumerated().map { entry("\($0.offset + 1)", family: $0.element) })])
    }
    private func orderJSON(families: [Int]) -> String {
        let entries = families.enumerated().map { i, f in
            #"{"id":"\#(i + 1)","menuItemPrice":5.0,"quantity":1,"discount":0,"discountReason":null,"timing":1,"family":\#(f),"notes":"","weight":null,"isPaid":false,"menuItem":{"id":"9","price":5.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"}],"extras":[]},"orderEntryExtras":[],"orderEntryCancellations":[]}"#
        }.joined(separator: ",")
        return #"{"data":{"order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":2,"minors":0,"orderEntryGroups":[{"id":"70","createdAt":"2026-10-08 11:00:00","notes":"","orderEntries":[\#(entries)]}]}}}"#
    }
    private let printer = ReceiptPrinter(id: "1", name: "Ταμείο", isReceiptPrinter: true)

    private func stubLoad(families: [Int]) {
        MockURLProtocol.handler = { req in
            let body = String(data: req.bodyData ?? Data(), encoding: .utf8) ?? ""
            if body.contains("printers") {
                return (self.resp(200), Data(#"{"data":{"printers":[{"id":"1","name":"Ταμείο","isReceiptPrinter":true}]}}"#.utf8))
            }
            return (self.resp(200), Data(self.orderJSON(families: families).utf8))
        }
    }

    @MainActor
    func test_load_selectsAllFamilies_initially() async {
        stubLoad(families: [2, 1, 2])
        let m = makeVM()
        await m.load()
        XCTAssertEqual(m.loadState, .loaded)
        XCTAssertEqual(m.orderFamilies, [1, 2])
        XCTAssertEqual(m.selectedFamilies, m.orderFamilies)
        XCTAssertEqual(m.printers.map(\.name), ["Ταμείο"])
    }

    @MainActor
    func test_singleFamily_hides_row_and_selects() async {
        stubLoad(families: [3, 3])
        let m = makeVM()
        await m.load()
        XCTAssertFalse(m.orderHasManyFamilies)
        XCTAssertEqual(m.selectedFamilies, [3])
    }

    func test_toggleAll_and_toggleFamily() {
        let m = makeVM()
        m.order = order(families: [1, 2])
        m.selectedFamilies = m.orderFamilies
        XCTAssertTrue(m.allFamiliesSelected)
        m.toggleFamily(2)
        XCTAssertFalse(m.isFamilySelected(2))
        XCTAssertTrue(m.isFamilySelected(1))
        XCTAssertFalse(m.allFamiliesSelected)
        m.toggleFamily(2)
        XCTAssertTrue(m.allFamiliesSelected)
        m.toggleAll()
        XCTAssertTrue(m.selectedFamilies.isEmpty)
        m.toggleAll()
        XCTAssertEqual(m.selectedFamilies, [1, 2])
    }

    func test_toggleAll_fromPartialSelection_selectsAll() {
        let m = makeVM()
        m.order = order(families: [1, 2, 3])
        m.selectedFamilies = [2]
        m.toggleAll()
        XCTAssertEqual(m.selectedFamilies, [1, 2, 3])
        m.toggleAll()
        XCTAssertEqual(m.selectedFamilies, [])
    }

    @MainActor
    func test_print_emptySelection_isNoop() async {
        var posts = 0
        MockURLProtocol.handler = { _ in posts += 1; return (self.resp(200), Data(#"{"data":{"createPrintJob":true}}"#.utf8)) }
        let builder = FakePayloadBuilder()
        let m = makeVM(builder: builder)
        m.order = order(families: [1, 2])
        m.selectedFamilies = []
        await m.print(printer: printer)
        XCTAssertEqual(builder.calls.count, 0)
        XCTAssertEqual(posts, 0)
        XCTAssertFalse(m.didPrint)
        XCTAssertFalse(m.isPrinting)
    }

    @MainActor
    func test_print_buildsPerFamily_andCreatesJobs() async {
        var posts = 0
        MockURLProtocol.handler = { _ in posts += 1; return (self.resp(200), Data(#"{"data":{"createPrintJob":true}}"#.utf8)) }
        let builder = FakePayloadBuilder()
        let m = makeVM(builder: builder)
        m.order = order(families: [1, 2])
        m.selectedFamilies = [2, 1]
        await m.print(printer: printer)
        XCTAssertEqual(builder.calls.map(\.family), [1, 2])
        XCTAssertEqual(builder.calls.map(\.iso), ["el", "el"])
        XCTAssertEqual(posts, 2)
        XCTAssertTrue(m.didPrint)
        XCTAssertNil(m.printError)
        XCTAssertFalse(m.isPrinting)
    }

    @MainActor
    func test_print_stopsOnFirstFailure() async {
        var posts = 0
        MockURLProtocol.handler = { _ in
            posts += 1
            if posts == 1 { return (self.resp(200), Data(#"{"data":{"createPrintJob":true}}"#.utf8)) }
            return (self.resp(200), Data(#"{"errors":[{"message":"boom"}]}"#.utf8))
        }
        let builder = FakePayloadBuilder()
        let m = makeVM(builder: builder)
        m.order = order(families: [1, 2, 3])
        m.selectedFamilies = [1, 2, 3]
        await m.print(printer: printer)
        XCTAssertEqual(posts, 2, "third family must not be attempted")
        XCTAssertEqual(builder.calls.map(\.family), [1, 2])
        XCTAssertFalse(m.didPrint)
        XCTAssertEqual(m.printError, GraphQLError.message("boom").errorDescription ?? "Σφάλμα εκτύπωσης.")
        XCTAssertFalse(m.isPrinting)
    }

    @MainActor
    func test_print_unauthorized_callsCallback() async {
        MockURLProtocol.handler = { _ in (self.resp(401), Data("no".utf8)) }
        var unauth = false
        let m = makeVM(onUnauthorized: { unauth = true })
        m.order = order(families: [1])
        m.selectedFamilies = [1]
        await m.print(printer: printer)
        XCTAssertTrue(unauth)
        XCTAssertFalse(m.didPrint)
        XCTAssertFalse(m.isPrinting)
    }

    @MainActor
    func test_load_unauthorized_callsCallback() async {
        MockURLProtocol.handler = { _ in (self.resp(401), Data("no".utf8)) }
        var unauth = false
        let m = makeVM(onUnauthorized: { unauth = true })
        await m.load()
        XCTAssertTrue(unauth)
        if case .failed = m.loadState {} else { XCTFail("expected .failed") }
    }
}
