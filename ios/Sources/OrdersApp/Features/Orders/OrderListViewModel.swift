import Foundation
import Observation

// OrdersService's stored properties (an immutable GraphQLClient reference and a
// TokenStore implementation) are only ever touched from the single calling
// context (this view model), never concurrently. Swift 6's strict checker
// otherwise flags `self.service` as unsafe to send across the actor boundary
// when `load` hops onto the concurrent executor. This is a minimal, targeted
// opt-out — it does not change OrdersService's behavior or threading.
extension OrdersService: @unchecked Sendable {}

enum OrderListState: Equatable {
    case loading
    case loaded([OrderSummary])
    case error(String)
}

@Observable
final class OrderListViewModel {
    private let service: OrdersService
    private let onUnauthorized: () -> Void
    var state: OrderListState = .loading

    init(service: OrdersService, onUnauthorized: @escaping () -> Void) {
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        state = .loading
        do {
            let orders = try await service.fetchActiveOrders()
            state = .loaded(orders)
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            state = .error(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            state = .error("Σφάλμα φόρτωσης.")
        }
    }

    /// Silent re-fetch for background polling and on-dismiss updates. Unlike
    /// `load()` it never flips to `.loading` (no spinner flash) and a transient
    /// failure keeps the last-good list on screen — mirroring the web app's
    /// 5s poll, which has no `.catch`. A 401 still forces logout.
    @MainActor
    func refresh() async {
        do {
            let orders = try await service.fetchActiveOrders()
            state = .loaded(orders)
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            // Keep the last-good list on any other error.
        } catch {
            // Keep the last-good list.
        }
    }
}
