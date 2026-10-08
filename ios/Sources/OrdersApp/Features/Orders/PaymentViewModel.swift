import Foundation
import Observation

// PaymentService holds only immutable deps; touched from this VM's calling
// context only. Mirrors the other services' opt-out so load/pay can hop onto
// the concurrent executor.
extension PaymentService: @unchecked Sendable {}

enum PaymentLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class PaymentViewModel {
    private let orderId: String
    private let service: PaymentService
    private let onUnauthorized: () -> Void

    var loadState: PaymentLoadState = .loading
    var order = OrderDetail(id: "", table: nil, adults: nil, minors: nil, groups: [])
    var selectedEntryIds: Set<String> = []

    var isSaving = false
    var saveError: String?
    var didSave = false

    init(orderId: String, service: PaymentService, onUnauthorized: @escaping () -> Void) {
        self.orderId = orderId
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        loadState = .loading
        do {
            order = try await service.fetchOrder(id: orderId)
            selectInitialUnpaid()
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    /// Select every unpaid entry. Called after a successful load (and directly in tests).
    func selectInitialUnpaid() {
        selectedEntryIds = Set(unpaidEntries.map(\.id))
    }

    // MARK: derived

    var allEntries: [LoadedOrderEntry] {
        order.groups.flatMap(\.entries)
    }

    var unpaidEntries: [LoadedOrderEntry] {
        allEntries.filter { !$0.isPaid }
    }

    var orderFamilies: [Int] {
        Array(Set(unpaidEntries.map(\.family))).sorted()
    }

    var orderHasManyFamilies: Bool {
        Set(allEntries.map(\.family)).count > 1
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

    var totalPrice: Double {
        let sum = allEntries
            .filter { selectedEntryIds.contains($0.id) }
            .reduce(0.0) { $0 + entryPrice($1) }
        return (sum * 10).rounded() / 10
    }

    // MARK: selection

    func isSelected(_ entry: LoadedOrderEntry) -> Bool {
        selectedEntryIds.contains(entry.id)
    }

    func toggle(_ entry: LoadedOrderEntry) {
        guard !entry.isPaid else { return }
        if selectedEntryIds.contains(entry.id) { selectedEntryIds.remove(entry.id) }
        else { selectedEntryIds.insert(entry.id) }
    }

    var allSelected: Bool {
        !unpaidEntries.isEmpty && selectedEntryIds.count == unpaidEntries.count
    }

    func toggleAll() {
        if selectedEntryIds.isEmpty { selectInitialUnpaid() }
        else { selectedEntryIds = [] }
    }

    func selectFamily(_ family: Int) {
        selectedEntryIds = Set(unpaidEntries.filter { $0.family == family }.map(\.id))
    }

    func entriesBelongTo(_ family: Int) -> Bool {
        guard !selectedEntryIds.isEmpty else { return false }
        let selected = allEntries.filter { selectedEntryIds.contains($0.id) }
        return selected.allSatisfy { $0.family == family }
    }

    // MARK: pay

    @MainActor
    func pay() async {
        guard !isSaving, !selectedEntryIds.isEmpty else { return }
        isSaving = true
        saveError = nil
        do {
            try await service.processPayment(orderId: orderId, entryIds: Array(selectedEntryIds))
            didSave = true
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            saveError = error.errorDescription ?? "Σφάλμα πληρωμής."
        } catch {
            saveError = "Σφάλμα πληρωμής."
        }
        isSaving = false
    }
}
