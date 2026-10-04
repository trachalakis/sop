import Foundation

final class GraphQLClient {
    private let baseURL: String
    private let session: URLSession

    init(baseURL: String, session: URLSession) {
        self.baseURL = baseURL
        self.session = session
    }

    func execute(path: String, query: String, variables: [String: Any]? = nil, bearerToken: String? = nil) async throws -> [String: Any] {
        guard let url = URL(string: baseURL + path) else { throw GraphQLError.malformed }

        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        if let bearerToken {
            request.setValue("Bearer \(bearerToken)", forHTTPHeaderField: "Authorization")
        }

        var body: [String: Any] = ["query": query]
        if let variables { body["variables"] = variables }
        request.httpBody = try JSONSerialization.data(withJSONObject: body)

        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await session.data(for: request)
        } catch {
            throw GraphQLError.network(error.localizedDescription)
        }

        guard let http = response as? HTTPURLResponse else { throw GraphQLError.malformed }
        switch http.statusCode {
        case 401: throw GraphQLError.unauthorized
        case 403: throw GraphQLError.forbidden
        case 400..<600: throw GraphQLError.http(http.statusCode)
        default: break
        }

        guard let json = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any] else {
            throw GraphQLError.malformed
        }
        if let errors = json["errors"] as? [[String: Any]], let first = errors.first {
            throw GraphQLError.message((first["message"] as? String) ?? "GraphQL error")
        }
        return (json["data"] as? [String: Any]) ?? [:]
    }
}
