import Foundation

final class CreateOrderService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    struct CreateOrderData {
        let menuSections: [MenuSection]
        let tables: [RestaurantTable]
        let occupiedTableIds: Set<String>
        let waiter: AppUser?
    }

    private static let referenceQuery = """
    {
      menuSections(menu: "Default") {
        id
        translations { name language }
        menuItems: activeMenuItems {
          id trackAvailableQuantity availableQuantity isDrink price priceUnit menuPosition
          translations { name language }
          extras: allExtras { id name price }
        }
      }
      tables { id name }
      activeOrders { id table { id name } }
      activeUser { id fullName }
    }
    """

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchCreateOrderData() async throws -> CreateOrderData {
        let token = tokenStore.read()
        let data = try await client.execute(path: AppConfig.graphQLPath, query: Self.referenceQuery, variables: nil, bearerToken: token)
        let sections = ((data["menuSections"] as? [[String: Any]]) ?? []).map { MenuSection(json: $0) }
        let tables = ((data["tables"] as? [[String: Any]]) ?? []).map { RestaurantTable(json: $0) }
        var occupied = Set<String>()
        for order in (data["activeOrders"] as? [[String: Any]]) ?? [] {
            if let table = order["table"] as? [String: Any] { occupied.insert(stringId(table["id"])) }
        }
        let waiter = (data["activeUser"] as? [String: Any]).map { AppUser(json: $0) }
        return CreateOrderData(menuSections: sections, tables: tables, occupiedTableIds: occupied, waiter: waiter)
    }
}
