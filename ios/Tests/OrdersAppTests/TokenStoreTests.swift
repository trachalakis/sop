import XCTest
@testable import OrdersApp

final class TokenStoreTests: XCTestCase {
    func test_inmemory_roundtrip_and_clear() {
        let store: TokenStore = InMemoryTokenStore()
        XCTAssertNil(store.read())
        store.write("abc")
        XCTAssertEqual(store.read(), "abc")
        store.clear()
        XCTAssertNil(store.read())
    }
}
