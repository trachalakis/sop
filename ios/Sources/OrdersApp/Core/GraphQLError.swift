import Foundation

enum GraphQLError: Error, LocalizedError, Equatable {
    case unauthorized
    case forbidden
    case http(Int)
    case message(String)
    case malformed
    case network(String)

    var errorDescription: String? {
        switch self {
        case .unauthorized: return "Μη εξουσιοδοτημένη πρόσβαση."
        case .forbidden: return "Δεν επιτρέπεται η πρόσβαση σε αυτόν τον λογαριασμό."
        case .http(let code): return "Σφάλμα διακομιστή (\(code))."
        case .message(let m): return m
        case .malformed: return "Μη έγκυρη απόκριση διακομιστή."
        case .network(let m): return "Σφάλμα δικτύου: \(m)"
        }
    }
}
