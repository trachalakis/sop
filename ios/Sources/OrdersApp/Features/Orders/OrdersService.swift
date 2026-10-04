import Foundation

final class OrdersService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    private static let activeOrdersQuery = """
    {
      activeOrders {
        id status price createdAt
        table { id name }
      }
    }
    """

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchActiveOrders() async throws -> [OrderSummary] {
        let token = tokenStore.read()
        let data = try await client.execute(path: AppConfig.graphQLPath, query: Self.activeOrdersQuery, variables: nil, bearerToken: token)
        let list = (data["activeOrders"] as? [[String: Any]]) ?? []
        return list.map { OrderSummary(json: $0) }
    }
}
