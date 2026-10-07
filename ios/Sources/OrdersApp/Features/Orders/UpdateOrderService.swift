import Foundation

final class UpdateOrderService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    struct UpdateOrderData {
        let order: OrderDetail
        let menuSections: [MenuSection]
        let tables: [RestaurantTable]
        let occupiedTableIds: Set<String>
        let activeOrders: [OrderSummary]
        let waiter: AppUser?
    }

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchOrder(id: String) async throws -> UpdateOrderData {
        let token = tokenStore.read()
        let query = """
        query($id: ID!) {
          order(id: $id) {
            id status
            table { id name }
            adults minors
            orderEntryGroups {
              id createdAt notes
              orderEntries {
                id discount discountReason timing family quantity notes menuItemPrice weight
                menuItem {
                  id price priceUnit isDrink trackAvailableQuantity availableQuantity menuPosition
                  translations { name language }
                  extras: allExtras { id name price }
                }
                orderEntryExtras { name price }
                orderEntryCancellations { id createdAt cancellationReason }
              }
            }
          }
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
        let data = try await client.execute(path: AppConfig.graphQLPath, query: query, variables: ["id": id], bearerToken: token)
        guard let orderJson = data["order"] as? [String: Any] else { throw GraphQLError.malformed }
        if (orderJson["status"] as? String) != "OPEN" { throw GraphQLError.message("Η παραγγελία δεν είναι ανοιχτή.") }
        let order = OrderDetail(json: orderJson)
        let sections = ((data["menuSections"] as? [[String: Any]]) ?? []).map { MenuSection(json: $0) }
        let tables = ((data["tables"] as? [[String: Any]]) ?? []).map { RestaurantTable(json: $0) }
        let activeRaw = (data["activeOrders"] as? [[String: Any]]) ?? []
        var occupied = Set<String>()
        for o in activeRaw {
            if stringId(o["id"]) == id { continue }
            if let t = o["table"] as? [String: Any] { occupied.insert(stringId(t["id"])) }
        }
        let activeOrders = activeRaw.map { OrderSummary(json: $0) }
        let waiter = (data["activeUser"] as? [String: Any]).map { AppUser(json: $0) }
        return UpdateOrderData(order: order, menuSections: sections, tables: tables, occupiedTableIds: occupied, activeOrders: activeOrders, waiter: waiter)
    }

    func updateOrder(order: OrderDetail, newGroupNotes: String, newEntries: [DraftOrderEntry]) async throws -> String {
        let token = tokenStore.read()

        var groupsJson: [[String: Any]] = []
        for group in order.groups {
            var entriesJson: [[String: Any]] = []
            for e in group.entries {
                let newCancellations = e.cancellations
                    .filter { $0.id == nil }
                    .map { ["cancellationReason": $0.cancellationReason] }
                var entryDict: [String: Any] = [
                    "id": e.id,
                    "quantity": e.quantity,
                    "discount": e.discount,
                    "orderEntryCancellations": newCancellations,
                ]
                if let reason = e.discountReason { entryDict["discountReason"] = reason } else { entryDict["discountReason"] = NSNull() }
                entriesJson.append(entryDict)
            }
            groupsJson.append(["orderEntries": entriesJson])
        }

        var newEntriesJson: [[String: Any]] = []
        for e in newEntries {
            var dict: [String: Any] = [
                "menuItem": ["id": e.menuItem.id],
                "quantity": e.quantity,
                "discount": Int(e.discount),
                "family": e.family,
                "timing": e.timing,
                "notes": e.notes,
                "orderEntryExtras": e.extras.map { ["name": $0.name, "price": $0.price] },
            ]
            if e.menuItem.priceUnit == "kg" { dict["weight"] = e.weight ?? 0 } else { dict["weight"] = NSNull() }
            newEntriesJson.append(dict)
        }

        let input: [String: Any] = [
            "order": [
                "id": order.id,
                "table": ["id": order.table?.id ?? ""],
                "adults": order.adults ?? 0,
                "minors": order.minors ?? 0,
                "orderEntryGroups": groupsJson,
            ],
            "newOrderEntryGroup": [
                "notes": newGroupNotes,
                "orderEntries": newEntriesJson,
            ],
        ]

        let mutation = "mutation($input: Json!) { updateOrder(input: $input) { id } }"
        let data = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
        return stringId((data["updateOrder"] as? [String: Any])?["id"])
    }

    func transferOrderEntry(entryId: String, targetOrderId: String) async throws {
        let token = tokenStore.read()
        let input: [String: Any] = ["orderEntryId": entryId, "targetOrderId": targetOrderId]
        let mutation = "mutation($input: Json!) { transferOrderEntry(input: $input) { id } }"
        _ = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
    }
}
