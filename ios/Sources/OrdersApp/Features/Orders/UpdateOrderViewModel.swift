import Foundation
import Observation

// UpdateOrderService holds only immutable deps; touched from this VM's calling
// context only. Mirrors OrdersService/CreateOrderService's opt-out so load/save
// can hop onto the concurrent executor.
extension UpdateOrderService: @unchecked Sendable {}

enum UpdateOrderLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class UpdateOrderViewModel {
    private let orderId: String
    private let service: UpdateOrderService
    private let onUnauthorized: () -> Void

    var loadState: UpdateOrderLoadState = .loading
    var menuSections: [MenuSection] = []
    var tables: [RestaurantTable] = []
    var occupiedTableIds: Set<String> = []
    var activeOrders: [OrderSummary] = []
    var waiter: AppUser?

    var order = OrderDetail(id: "", table: nil, adults: nil, minors: nil, groups: [])
    var newGroupNotes = ""
    var newEntries: [DraftOrderEntry] = []
    var timing = 1
    var family = 1

    var isSaving = false
    var saveError: String?
    var didSave = false

    init(orderId: String, service: UpdateOrderService, onUnauthorized: @escaping () -> Void) {
        self.orderId = orderId
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        loadState = .loading
        do {
            let data = try await service.fetchOrder(id: orderId)
            order = data.order
            menuSections = data.menuSections
            tables = data.tables
            occupiedTableIds = data.occupiedTableIds
            activeOrders = data.activeOrders
            waiter = data.waiter
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    func isTableOccupied(_ table: RestaurantTable) -> Bool { occupiedTableIds.contains(table.id) }

    // MARK: new group

    func addNewEntry(menuItem: MenuItem, timing: Int, family: Int, notes: String, extras: [Extra], weight: Int?) {
        let effectiveTiming = menuItem.isBread ? 0 : (menuItem.isDrink ? 6 : timing)
        if let idx = newEntries.firstIndex(where: {
            $0.menuItem.id == menuItem.id && $0.family == family &&
            $0.timing == effectiveTiming && $0.notes == notes && $0.extras == extras
        }) {
            newEntries[idx].quantity += 1
            return
        }
        let breadCount = newEntries.filter { $0.menuItem.isBread }.count
        let foodCount = newEntries.filter { !$0.menuItem.isBread && !$0.menuItem.isDrink }.count
        let drinkCount = newEntries.filter { $0.menuItem.isDrink }.count
        let insertIndex: Int
        if menuItem.isBread { insertIndex = breadCount }
        else if menuItem.isDrink { insertIndex = breadCount + foodCount + drinkCount }
        else { insertIndex = breadCount + foodCount }
        newEntries.insert(
            DraftOrderEntry(menuItem: menuItem, quantity: 1, family: family, timing: effectiveTiming, notes: notes, weight: weight, extras: extras),
            at: insertIndex
        )
    }

    func incrementNew(_ entry: DraftOrderEntry) {
        if let i = newEntries.firstIndex(where: { $0.id == entry.id }) { newEntries[i].quantity += 1 }
    }

    func decrementNew(_ entry: DraftOrderEntry) {
        guard let i = newEntries.firstIndex(where: { $0.id == entry.id }) else { return }
        if newEntries[i].quantity > 1 { newEntries[i].quantity -= 1 } else { newEntries.remove(at: i) }
    }

    func deleteNew(_ entry: DraftOrderEntry) { newEntries.removeAll { $0.id == entry.id } }

    func updateNewEntry(_ entry: DraftOrderEntry, family: Int, notes: String, discount: Double) {
        if let i = newEntries.firstIndex(where: { $0.id == entry.id }) {
            newEntries[i].family = family
            newEntries[i].notes = notes
            newEntries[i].discount = discount
        }
    }

    // MARK: price & grouping

    private func computePrice(base: Double, weight: Int?, extras: [Extra], quantity: Int, discount: Double) -> Double {
        if quantity <= 0 { return 0 }
        var price = base
        if let w = weight, w > 0 {
            if w < 1000 { price -= price * (Double(1000 - w) / 1000) }
            else { price += price * (Double(w - 1000) / 1000) }
        }
        for extra in extras { price += extra.price }
        return ((price * Double(quantity) - discount) * 10).rounded() / 10
    }

    func entryPrice(_ e: LoadedOrderEntry) -> Double {
        computePrice(base: e.menuItemPrice, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: e.discount)
    }

    func priceNoDiscount(_ e: LoadedOrderEntry) -> Double {
        computePrice(base: e.menuItemPrice, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: 0)
    }

    func entryPrice(_ e: DraftOrderEntry) -> Double {
        computePrice(base: e.menuItem.price, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: e.discount)
    }

    var totalPrice: Double {
        var sum = 0.0
        for g in order.groups { for e in g.entries { sum += entryPrice(e) } }
        for e in newEntries { sum += entryPrice(e) }
        return (sum * 10).rounded() / 10
    }

    var orderHasManyFamilies: Bool {
        order.groups.contains { $0.entries.contains { $0.family != 1 } } || newEntries.contains { $0.family != 1 }
    }

    func newGroupEntries(forTiming timing: Int) -> [DraftOrderEntry] {
        newEntries.filter { $0.timing == timing }
    }

    func existingEntries(_ group: LoadedEntryGroup, timing: Int) -> [LoadedOrderEntry] {
        group.entries.filter { $0.timing == timing }
    }

    // MARK: existing-entry edits

    private func indexOf(_ entry: LoadedOrderEntry) -> (group: Int, entry: Int)? {
        for (gi, g) in order.groups.enumerated() {
            if let ei = g.entries.firstIndex(where: { $0.id == entry.id }) { return (gi, ei) }
        }
        return nil
    }

    func incrementExisting(_ entry: LoadedOrderEntry) {
        let timing = entry.menuItem.isBread ? 0 : (entry.menuItem.isDrink ? 6 : 1)
        addNewEntry(menuItem: entry.menuItem, timing: timing, family: entry.family, notes: entry.notes, extras: entry.extras, weight: entry.weight)
    }

    func cancelExisting(_ entry: LoadedOrderEntry, reason: String) {
        guard let idx = indexOf(entry), order.groups[idx.group].entries[idx.entry].quantity > 0 else { return }
        order.groups[idx.group].entries[idx.entry].cancellations.append(EntryCancellation(cancellationReason: reason))
        order.groups[idx.group].entries[idx.entry].quantity -= 1
    }

    func applyDiscount(_ entry: LoadedOrderEntry, amount: Double, reason: String? = nil) {
        guard let idx = indexOf(entry) else { return }
        order.groups[idx.group].entries[idx.entry].discount = amount
        order.groups[idx.group].entries[idx.entry].discountReason = reason
    }

    func onTheHouse(_ entry: LoadedOrderEntry) {
        guard let idx = indexOf(entry) else { return }
        order.groups[idx.group].entries[idx.entry].discount = priceNoDiscount(entry)
        order.groups[idx.group].entries[idx.entry].discountReason = "ON_THE_HOUSE"
    }

    // MARK: transfer & save

    @MainActor
    func transfer(_ entry: LoadedOrderEntry, toOrderId: String) async {
        do {
            try await service.transferOrderEntry(entryId: entry.id, targetOrderId: toOrderId)
            if let idx = indexOf(entry) { order.groups[idx.group].entries.remove(at: idx.entry) }
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            saveError = error.errorDescription ?? "Σφάλμα μεταφοράς."
        } catch {
            saveError = "Σφάλμα μεταφοράς."
        }
    }

    @MainActor
    func save() async {
        guard !isSaving else { return }
        isSaving = true
        saveError = nil
        do {
            _ = try await service.updateOrder(order: order, newGroupNotes: newGroupNotes, newEntries: newEntries)
            didSave = true
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            saveError = error.errorDescription ?? "Σφάλμα αποθήκευσης."
        } catch {
            saveError = "Σφάλμα αποθήκευσης."
        }
        isSaving = false
    }
}
