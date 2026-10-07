import Foundation
import Observation

// CreateOrderService holds only immutable deps (a GraphQLClient reference and a
// TokenStore), touched from this view model's calling context only. Mirrors the
// OrdersService opt-out so `load`/`save` can hop onto the concurrent executor.
extension CreateOrderService: @unchecked Sendable {}

enum CreateOrderLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class CreateOrderViewModel {
    private let service: CreateOrderService
    private let onUnauthorized: () -> Void

    var loadState: CreateOrderLoadState = .loading
    var menuSections: [MenuSection] = []
    var tables: [RestaurantTable] = []
    var occupiedTableIds: Set<String> = []
    var waiter: AppUser?

    var draft = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
    var timing: Int = 1
    var family: Int = 1

    var isSaving = false
    var saveError: String?
    var didSave = false

    init(service: CreateOrderService, onUnauthorized: @escaping () -> Void) {
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    func isTableOccupied(_ table: RestaurantTable) -> Bool { occupiedTableIds.contains(table.id) }

    func addEntry(menuItem: MenuItem, timing: Int, family: Int, notes: String, extras: [Extra], weight: Int?) {
        let effectiveTiming: Int
        if menuItem.isBread { effectiveTiming = 0 }
        else if menuItem.isDrink { effectiveTiming = 6 }
        else { effectiveTiming = timing }

        if let idx = draft.entries.firstIndex(where: {
            $0.menuItem.id == menuItem.id && $0.family == family &&
            $0.timing == effectiveTiming && $0.notes == notes && $0.extras == extras
        }) {
            draft.entries[idx].quantity += 1
            return
        }

        let breadCount = draft.entries.filter { $0.menuItem.isBread }.count
        let foodCount = draft.entries.filter { !$0.menuItem.isBread && !$0.menuItem.isDrink }.count
        let drinkCount = draft.entries.filter { $0.menuItem.isDrink }.count

        let insertIndex: Int
        if menuItem.isBread { insertIndex = breadCount }
        else if menuItem.isDrink { insertIndex = breadCount + foodCount + drinkCount }
        else { insertIndex = breadCount + foodCount }

        draft.entries.insert(
            DraftOrderEntry(menuItem: menuItem, quantity: 1, family: family, timing: effectiveTiming, notes: notes, weight: weight, extras: extras),
            at: insertIndex
        )
    }

    func incrementQuantity(_ entry: DraftOrderEntry) {
        if let i = draft.entries.firstIndex(where: { $0.id == entry.id }) { draft.entries[i].quantity += 1 }
    }

    func decrementQuantity(_ entry: DraftOrderEntry) {
        guard let i = draft.entries.firstIndex(where: { $0.id == entry.id }) else { return }
        if draft.entries[i].quantity > 1 { draft.entries[i].quantity -= 1 }
        else { draft.entries.remove(at: i) }
    }

    func deleteEntry(_ entry: DraftOrderEntry) {
        draft.entries.removeAll { $0.id == entry.id }
    }

    func entryPrice(_ entry: DraftOrderEntry) -> Double {
        var price = entry.menuItem.price
        if entry.menuItem.priceUnit == "kg" {
            let weight = Double(entry.weight ?? 0)
            if weight < 1000 { price -= price * ((1000 - weight) / 1000) }
            else { price += price * ((weight - 1000) / 1000) }
        }
        for extra in entry.extras { price += extra.price }
        return ((price * Double(entry.quantity)) * 10).rounded() / 10
    }

    var totalPrice: Double {
        let sum = draft.entries.reduce(0.0) { $0 + entryPrice($1) }
        return (sum * 10).rounded() / 10
    }

    var orderHasManyFamilies: Bool { draft.entries.contains { $0.family != 1 } }

    func entries(forTiming timing: Int) -> [DraftOrderEntry] {
        draft.entries.filter { $0.timing == timing }
    }

    @MainActor
    func load() async {
        loadState = .loading
        do {
            let data = try await service.fetchCreateOrderData()
            menuSections = data.menuSections
            tables = data.tables
            occupiedTableIds = data.occupiedTableIds
            waiter = data.waiter
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    @MainActor
    func save() async {
        guard !draft.entries.isEmpty, !isSaving else { return }
        isSaving = true
        saveError = nil
        do {
            _ = try await service.createOrder(draft: draft)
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
