import Foundation

enum AppConfig {
    // Local dev points at DDEV over HTTP (DDEV serves http://sop.ddev.site reliably;
    // its local https cert is not trusted by the simulator). Production/staging must
    // set API_BASE_URL to the real https host — ATS then fully applies to that host,
    // since the cleartext exception is scoped to sop.ddev.site only (see Info.plist).
    static let baseURL: String = {
        if let override = ProcessInfo.processInfo.environment["API_BASE_URL"], !override.isEmpty {
            return override
        }
        return "http://sop.ddev.site"
    }()

    static let loginPath = "/api/login"
    static let graphQLPath = "/api/graph-ql"

    static var devHost: String {
        URL(string: baseURL)?.host ?? ""
    }
}
