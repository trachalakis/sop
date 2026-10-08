import Foundation

final class PrintReceiptService {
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

    func fetchPrinters() async throws -> [ReceiptPrinter] {
        let token = tokenStore.read()
        let query = "{ printers { id name isReceiptPrinter } }"
        let data = try await client.execute(path: AppConfig.graphQLPath, query: query, variables: [:], bearerToken: token)
        guard let list = data["printers"] as? [[String: Any]] else { throw GraphQLError.malformed }
        return list.map { ReceiptPrinter(json: $0) }.filter { $0.isReceiptPrinter }
    }

    func createPrintJob(printer: String, xml: String) async throws {
        let token = tokenStore.read()
        let mutation = "mutation($printer: String!, $xml: String!) { createPrintJob(printer: $printer, xml: $xml) }"
        _ = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["printer": printer, "xml": xml], bearerToken: token)
    }
}
