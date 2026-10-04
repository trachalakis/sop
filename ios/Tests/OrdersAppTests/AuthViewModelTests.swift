import XCTest
@testable import OrdersApp

@MainActor
final class AuthViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }

    private func makeVM(_ store: TokenStore) -> AuthViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        return AuthViewModel(service: AuthService(client: client, tokenStore: store))
    }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_login_success_sets_authenticated() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"login":{"token":"T","user":{"id":"1","fullName":"Boss"}}}}"#.utf8)) }
        let vm = makeVM(InMemoryTokenStore())
        await vm.login(email: "a@b.gr", password: "pw")
        guard case .authenticated(let user) = vm.state else { return XCTFail("expected authenticated, got \(vm.state)") }
        XCTAssertEqual(user.fullName, "Boss")
    }

    func test_login_failure_sets_unauthenticated_with_error() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":null,"errors":[{"message":"Invalid credentials."}]}"#.utf8)) }
        let vm = makeVM(InMemoryTokenStore())
        await vm.login(email: "a", password: "b")
        guard case .unauthenticated(let error) = vm.state else { return XCTFail("expected unauthenticated") }
        XCTAssertEqual(error, "Invalid credentials.")
    }

    func test_restore_with_token_authenticates() {
        let store = InMemoryTokenStore(); store.write("T")
        let vm = makeVM(store)
        vm.restore()
        guard case .authenticated = vm.state else { return XCTFail("expected authenticated") }
    }

    func test_restore_without_token_unauthenticated() {
        let vm = makeVM(InMemoryTokenStore())
        vm.restore()
        guard case .unauthenticated = vm.state else { return XCTFail("expected unauthenticated") }
    }
}
