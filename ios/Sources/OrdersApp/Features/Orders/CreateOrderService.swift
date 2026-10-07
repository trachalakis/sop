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

    func createOrder(draft: DraftOrder) async throws -> String {
        let token = tokenStore.read()

        var orderEntries: [[String: Any]] = []
        for entry in draft.entries {
            var dict: [String: Any] = [
                "menuItem": ["id": entry.menuItem.id],
                "quantity": entry.quantity,
                "family": entry.family,
                "timing": entry.timing,
                "notes": entry.notes,
                "orderEntryExtras": entry.extras.map { ["name": $0.name, "price": $0.price] },
            ]
            if entry.menuItem.priceUnit == "kg" {
                dict["weight"] = entry.weight ?? 0
            } else {
                dict["weight"] = NSNull()
            }
            orderEntries.append(dict)
        }

        let input: [String: Any] = [
            "table": ["id": draft.table?.id ?? ""],
            "adults": draft.adults ?? 0,
            "minors": draft.minors ?? 0,
            "notes": draft.notes,
            "reservationId": NSNull(),
            "orderEntries": orderEntries,
        ]

        let mutation = "mutation($input: Json!) { createOrder(input: $input) { id } }"
        let data = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
        return stringId((data["createOrder"] as? [String: Any])?["id"])
    }
}
