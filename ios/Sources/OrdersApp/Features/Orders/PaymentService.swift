import Foundation

final class PaymentService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchOrder(id: String) async throws -> OrderDetail {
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
                id discount discountReason timing family quantity notes menuItemPrice weight isPaid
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
        }
        """
        let data = try await client.execute(path: AppConfig.graphQLPath, query: query, variables: ["id": id], bearerToken: token)
        guard let orderJson = data["order"] as? [String: Any] else { throw GraphQLError.malformed }
        if (orderJson["status"] as? String) != "OPEN" { throw GraphQLError.message("Η παραγγελία δεν είναι ανοιχτή.") }
        return OrderDetail(json: orderJson)
    }

    func processPayment(orderId: String, entryIds: [String]) async throws {
        let token = tokenStore.read()
        let input: [String: Any] = [
            "orderId": orderId,
            "orderEntries": entryIds.map { ["id": $0] },
        ]
        let mutation = "mutation($input: Json!) { processPayment(input: $input) { id } }"
        _ = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
    }
}
