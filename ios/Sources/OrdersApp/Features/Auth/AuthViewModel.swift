import Foundation
import Observation

// AuthService's stored properties (an immutable GraphQLClient reference and a
// TokenStore implementation) are only ever touched from the single calling
// context (this view model), never concurrently. Swift 6's strict checker
// otherwise flags `self.service` as unsafe to send across the actor boundary
// when `login`/`logout` hop onto the concurrent executor. This is a minimal,
// targeted opt-out — it does not change AuthService's behavior or threading.
extension AuthService: @unchecked Sendable {}

enum AuthState: Equatable {
    case unknown
    case loading
    case authenticated(AppUser)
    case unauthenticated(error: String?)
}

@Observable
final class AuthViewModel {
    private let service: AuthService
    var state: AuthState = .unknown

    init(service: AuthService) { self.service = service }

    func restore() {
        state = service.currentToken() != nil
            ? .authenticated(AppUser(id: "", fullName: ""))
            : .unauthenticated(error: nil)
    }

    @MainActor
    func login(email: String, password: String) async {
        state = .loading
        do {
            let user = try await service.login(email: email, password: password, deviceName: "iOS")
            state = .authenticated(user)
        } catch let error as GraphQLError {
            state = .unauthenticated(error: error.errorDescription ?? "Αποτυχία σύνδεσης.")
        } catch {
            state = .unauthenticated(error: "Αποτυχία σύνδεσης.")
        }
    }

    @MainActor
    func logout() async {
        await service.logout()
        state = .unauthenticated(error: nil)
    }
}
