import Foundation

final class AuthService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    private static let loginMutation = """
    mutation($e: String!, $p: String!, $d: String) {
      login(emailAddress: $e, password: $p, deviceName: $d) {
        token
        user { id fullName }
      }
    }
    """
    private static let logoutMutation = "mutation { logout }"

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func currentToken() -> String? { tokenStore.read() }

    func login(email: String, password: String, deviceName: String?) async throws -> AppUser {
        let variables: [String: Any] = ["e": email, "p": password, "d": deviceName ?? NSNull()]
        let data = try await client.execute(path: AppConfig.loginPath, query: Self.loginMutation, variables: variables, bearerToken: nil)
        guard let login = data["login"] as? [String: Any],
              let token = login["token"] as? String,
              let userJSON = login["user"] as? [String: Any] else {
            throw GraphQLError.message("Login failed")
        }
        tokenStore.write(token)
        return AppUser(json: userJSON)
    }

    func logout() async {
        if let token = tokenStore.read() {
            _ = try? await client.execute(path: AppConfig.graphQLPath, query: Self.logoutMutation, variables: nil, bearerToken: token)
        }
        tokenStore.clear()
    }
}
