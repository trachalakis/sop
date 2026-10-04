import Foundation

enum AppConfig {
    static let baseURL: String = {
        if let override = ProcessInfo.processInfo.environment["API_BASE_URL"], !override.isEmpty {
            return override
        }
        return "https://sop.ddev.site"
    }()

    static let loginPath = "/api/login"
    static let graphQLPath = "/api/graph-ql"

    static var devHost: String {
        URL(string: baseURL)?.host ?? ""
    }
}
