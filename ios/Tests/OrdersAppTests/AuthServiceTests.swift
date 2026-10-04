import XCTest
@testable import OrdersApp

final class AuthServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }

    private func makeService(_ store: TokenStore) -> AuthService {
        AuthService(client: GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session()), tokenStore: store)
    }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_login_stores_token_and_returns_user() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            return (self.http(200), Data(#"{"data":{"login":{"token":"T-1","user":{"id":"1","fullName":"Boss"}}}}"#.utf8))
        }
        let store = InMemoryTokenStore()
        let user = try await makeService(store).login(email: "b@x.gr", password: "pw", deviceName: "iPhone")
        XCTAssertEqual(user.fullName, "Boss")
        XCTAssertEqual(store.read(), "T-1")
        XCTAssertEqual(captured?.url?.path, "/api/login")
        XCTAssertNil(captured?.value(forHTTPHeaderField: "Authorization"))
    }

    func test_login_failure_stores_no_token() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":null,"errors":[{"message":"Invalid credentials."}]}"#.utf8)) }
        let store = InMemoryTokenStore()
        do { _ = try await makeService(store).login(email: "x", password: "y", deviceName: nil); XCTFail("expected throw") }
        catch { /* expected */ }
        XCTAssertNil(store.read())
    }

    func test_logout_clears_token_even_on_server_error() async {
        MockURLProtocol.handler = { _ in (self.http(500), Data("boom".utf8)) }
        let store = InMemoryTokenStore()
        store.write("T-9")
        await makeService(store).logout()
        XCTAssertNil(store.read())
    }
}
