import XCTest
@testable import OrdersApp

final class GraphQLClientTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }

    private func makeClient() -> GraphQLClient {
        GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
    }

    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: ["Content-Type": "application/json"])!
    }

    func test_success_returns_data_and_sends_bearer_and_body() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            let body = #"{"data":{"activeUser":{"id":"1"}}}"#.data(using: .utf8)!
            return (self.http(200), body)
        }
        let data = try await makeClient().execute(path: "/api/graph-ql", query: "{ activeUser { id } }", variables: nil, bearerToken: "tok123")
        let user = data["activeUser"] as? [String: Any]
        XCTAssertEqual(user?["id"] as? String, "1")
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer tok123")
        let sent = try XCTUnwrap(captured?.bodyData)
        let sentJSON = try JSONSerialization.jsonObject(with: sent) as? [String: Any]
        XCTAssertEqual(sentJSON?["query"] as? String, "{ activeUser { id } }")
    }

    func test_401_throws_unauthorized() async {
        MockURLProtocol.handler = { _ in (self.http(401), Data(#"{"error":"Unauthorized"}"#.utf8)) }
        await assertThrows(.unauthorized) { try await self.makeClient().execute(path: "/api/graph-ql", query: "{x}", variables: nil, bearerToken: "bad") }
    }

    func test_403_throws_forbidden() async {
        MockURLProtocol.handler = { _ in (self.http(403), Data("{}".utf8)) }
        await assertThrows(.forbidden) { try await self.makeClient().execute(path: "/api/graph-ql", query: "{x}", variables: nil, bearerToken: "t") }
    }

    func test_errors_array_throws_first_message() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":null,"errors":[{"message":"Invalid credentials."}]}"#.utf8)) }
        await assertThrows(.message("Invalid credentials.")) { try await self.makeClient().execute(path: "/api/login", query: "mutation{login}", variables: nil, bearerToken: nil) }
    }

    func test_no_token_omits_authorization_header() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{}}"#.utf8)) }
        _ = try await makeClient().execute(path: "/api/login", query: "mutation{login}", variables: nil, bearerToken: nil)
        XCTAssertNil(captured?.value(forHTTPHeaderField: "Authorization"))
    }

    // Helper: assert a specific GraphQLError is thrown.
    private func assertThrows(_ expected: GraphQLError, _ body: () async throws -> Void) async {
        do { try await body(); XCTFail("expected throw") }
        catch let error as GraphQLError { XCTAssertEqual(error, expected) }
        catch { XCTFail("unexpected error \(error)") }
    }
}
