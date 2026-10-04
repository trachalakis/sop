import XCTest
@testable import OrdersApp

final class CoreTests: XCTestCase {
    func test_appconfig_paths_and_defaultHost() {
        XCTAssertEqual(AppConfig.loginPath, "/api/login")
        XCTAssertEqual(AppConfig.graphQLPath, "/api/graph-ql")
        // Default base URL host (no API_BASE_URL override in the test env)
        XCTAssertEqual(AppConfig.devHost, "sop.ddev.site")
    }

    func test_graphqlerror_messages() {
        XCTAssertEqual(GraphQLError.message("Invalid credentials.").errorDescription, "Invalid credentials.")
        XCTAssertEqual(GraphQLError.unauthorized, GraphQLError.unauthorized)
        XCTAssertNotNil(GraphQLError.forbidden.errorDescription)
    }
}
