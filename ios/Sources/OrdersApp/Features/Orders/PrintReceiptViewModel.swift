import Foundation
import Observation

// PrintReceiptService holds only immutable deps; touched from this VM's calling
// context only. Mirrors the other services' opt-out so load/print can hop onto
// the concurrent executor.
extension PrintReceiptService: @unchecked Sendable {}

enum PrintLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class PrintReceiptViewModel {
    private let orderId: String
    private let service: PrintReceiptService
    private let payloadBuilder: ReceiptPayloadBuilding
    private let onUnauthorized: () -> Void

    var loadState: PrintLoadState = .loading
    var order = OrderDetail(id: "", table: nil, adults: nil, minors: nil, groups: [])
    var printers: [ReceiptPrinter] = []
    var selectedFamilies: [Int] = []
    var isoCode: String = "el"

    var isPrinting = false
    var printError: String?
    var didPrint = false

    init(orderId: String, service: PrintReceiptService, payloadBuilder: ReceiptPayloadBuilding, onUnauthorized: @escaping () -> Void) {
        self.orderId = orderId
        self.service = service
        self.payloadBuilder = payloadBuilder
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        loadState = .loading
        do {
            order = try await service.fetchOrder(id: orderId)
            printers = try await service.fetchPrinters()
            selectedFamilies = orderFamilies
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    // MARK: derived

    var allEntries: [LoadedOrderEntry] {
        order.groups.flatMap(\.entries)
    }

    var orderFamilies: [Int] {
        Array(Set(allEntries.map(\.family))).sorted()
    }

    var orderHasManyFamilies: Bool {
        orderFamilies.count > 1
    }

    private func computePrice(base: Double, weight: Int?, extras: [Extra], quantity: Int, discount: Double) -> Double {
        if quantity <= 0 { return 0 }
        var price = base
        if let w = weight, w > 0 {
            if w < 1000 { price -= price * (Double(1000 - w) / 1000) }
            else { price += price * (Double(w - 1000) / 1000) }
        }
        price += extras.reduce(0) { $0 + $1.price }
        return ((price * Double(quantity) - discount) * 10).rounded() / 10
    }

    func entryPrice(_ e: LoadedOrderEntry) -> Double {
        computePrice(base: e.menuItemPrice, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: e.discount)
    }

    /// Total of the entries belonging to the selected families.
    var totalPrice: Double {
        let sum = allEntries
            .filter { selectedFamilies.contains($0.family) }
            .reduce(0.0) { $0 + entryPrice($1) }
        return (sum * 10).rounded() / 10
    }

    /// Entries of a group for one timing bucket (preview grouping).
    func entries(in group: LoadedEntryGroup, timing: Int) -> [LoadedOrderEntry] {
        group.entries.filter { $0.timing == timing }
    }

    /// Distinct timing buckets present in the order, ascending.
    var timings: [Int] {
        Array(Set(allEntries.map(\.timing))).sorted()
    }

    // MARK: selection

    func isFamilySelected(_ family: Int) -> Bool {
        selectedFamilies.contains(family)
    }

    func toggleFamily(_ family: Int) {
        if let i = selectedFamilies.firstIndex(of: family) { selectedFamilies.remove(at: i) }
        else { selectedFamilies.append(family) }
    }

    var allFamiliesSelected: Bool {
        !orderFamilies.isEmpty && Set(selectedFamilies) == Set(orderFamilies)
    }

    func toggleAll() {
        if selectedFamilies.isEmpty { selectedFamilies = orderFamilies }
        else { selectedFamilies = [] }
    }

    // MARK: print

    @MainActor
    func print(printer: ReceiptPrinter) async {
        guard !isPrinting, !selectedFamilies.isEmpty else { return }
        isPrinting = true
        printError = nil
        do {
            for family in selectedFamilies.sorted() {
                let xml = payloadBuilder.buildXml(order: order, family: family,
                                                  isoCode: isoCode, hasManyFamilies: orderHasManyFamilies)
                try await service.createPrintJob(printer: printer.name, xml: xml)
            }
            didPrint = true
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            printError = error.errorDescription ?? "Σφάλμα εκτύπωσης."
        } catch {
            printError = "Σφάλμα εκτύπωσης."
        }
        isPrinting = false
    }
}
