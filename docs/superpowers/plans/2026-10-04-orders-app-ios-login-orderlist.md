# iOS Orders App — Login + Order List Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A native SwiftUI iOS app (in `ios/`) that logs in against the existing backend and shows the active order list — runnable on the iOS 27 simulator, built and tested entirely from the CLI.

**Architecture:** XcodeGen-generated Xcode project. A thin `GraphQLClient` on `URLSession` (async/await) talks to `POST /api/login` (no token) and `POST /api/graph-ql` (Bearer). The token lives in the Keychain behind a `TokenStore` protocol. `@Observable` view models drive thin SwiftUI views; all logic is unit-tested via a mock `URLProtocol` and an in-memory token store.

**Tech Stack:** Swift 6 / SwiftUI, min iOS 17, Apple frameworks only (Foundation, SwiftUI, Security, Observation), XcodeGen, XCTest. No third-party packages, no CocoaPods.

**Spec:** `docs/superpowers/specs/2026-10-04-orders-app-ios-swift-design.md`

**Backend it targets (already on `main`, unchanged):**
- Login (no token): `POST https://sop.ddev.site/api/login`, body `{"query":"mutation($e:String!,$p:String!,$d:String){login(emailAddress:$e,password:$p,deviceName:$d){token user{id fullName}}}","variables":{"e":...,"p":...,"d":...}}` → `data.login.{token,user}`; invalid/role-denied → `errors` + null `login`.
- Authed: `POST https://sop.ddev.site/api/graph-ql`, header `Authorization: Bearer <token>`; missing/invalid token → 401; role-lacking → 403.
- Order list: `{ activeOrders { id status price createdAt table { id name } } }` → `data.activeOrders` (array). `id` string, `price` number, `createdAt` string `"yyyy-MM-dd HH:mm:ss"`, `table` present for these but modeled nullable.
- Logout: `mutation { logout }` on `/api/graph-ql` (Bearer).

## Global Constraints

- **Location:** everything under `ios/`. All commands run from `ios/` (`cd ios && ...`). Nothing outside `ios/` is created or committed (pre-existing repo-root changes exist — never stage them).
- **Scaffolding:** XcodeGen. `project.yml` is committed; the generated `ios/OrdersApp.xcodeproj` is gitignored. **Run `xcodegen generate` before every build/test** (XcodeGen globs `Sources/**` and `Tests/**`, so newly added files are only picked up after regenerating). Requires `brew install xcodegen` (Task 1 installs it).
- **Build/test command** (headless; boots the sim automatically):
  `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "$IOS_DEST" -quiet`
  where `IOS_DEST='platform=iOS Simulator,name=iPhone 17e'`. If that device isn't present, pick any available iOS simulator from `xcrun simctl list devices available` and use its name. A green run ends with `** TEST SUCCEEDED **`.
- **Min iOS 17**, bundle id `gr.trachalakis.ordersapp`, app display name "Orders", Dart-equivalent package name N/A. `@Observable` view models (add `import Observation` if the macro isn't found).
- **No third-party dependencies.** Apple frameworks only.
- **GraphQL transport:** a thin client returning the response's `data` object as `[String: Any]` (JSONSerialization), throwing a typed `GraphQLError` on 401/403/≥400/`errors`/malformed. Models map from `[String: Any]` via `init(json:)`. (This lightweight JSON mapping refines the spec's "Codable" wording for simplicity and to handle dynamic GraphQL shapes — behavior is identical.)
- **AppConfig.baseURL** default `https://sop.ddev.site`, overridable via the `API_BASE_URL` environment/build setting; `devHost` is its host.
- **Dev TLS:** a `#if DEBUG`-only `URLSessionDelegate` trusts the server cert ONLY for `AppConfig.devHost`; release builds use default validation.

---

## File Structure (all under `ios/`)

```
ios/
  project.yml                       # XcodeGen spec (Task 1)
  .gitignore                        # ignores OrdersApp.xcodeproj/ (Task 1)
  Sources/OrdersApp/
    App/      OrdersAppApp.swift, RootView.swift            (placeholder T1 → real T10)
    Core/     AppConfig.swift (T2), GraphQLError.swift (T2),
              GraphQLClient.swift (T3), DevTrust.swift (T10)
    Data/     TokenStore.swift (T4)
    Domain/   Models.swift (T5)
    Features/Auth/    AuthService.swift (T6), AuthViewModel.swift (T7), LoginView.swift (T10)
    Features/Orders/  OrdersService.swift (T8), OrderListViewModel.swift (T9), OrderListView.swift (T10)
  Tests/OrdersAppTests/
    SmokeTests.swift (T1→removed T2), MockURLProtocol.swift (T3),
    GraphQLClientTests.swift (T3), TokenStoreTests.swift (T4), ModelsTests.swift (T5),
    AuthServiceTests.swift (T6), AuthViewModelTests.swift (T7),
    OrdersServiceTests.swift (T8), OrderListViewModelTests.swift (T9)
```

---

## Task 1: XcodeGen scaffold + green test target

**Files:**
- Create: `ios/project.yml`, `ios/.gitignore`, `ios/Sources/OrdersApp/App/OrdersAppApp.swift`, `ios/Tests/OrdersAppTests/SmokeTests.swift`

**Interfaces:**
- Produces: a buildable `OrdersApp` app target + `OrdersAppTests` unit-test target, a scheme `OrdersApp` whose `test` action runs the tests, and the `cd ios && xcodegen generate && xcodebuild test ...` loop passing.

- [ ] **Step 1: Install XcodeGen**

```bash
brew install xcodegen
xcodegen --version
```
Expected: a version prints.

- [ ] **Step 2: Write `ios/project.yml`**

```yaml
name: OrdersApp
options:
  bundleIdPrefix: gr.trachalakis
  deploymentTarget:
    iOS: "17.0"
  createIntermediateGroups: true
settings:
  base:
    SWIFT_VERSION: "6.0"
    MARKETING_VERSION: "0.1.0"
    CURRENT_PROJECT_VERSION: "1"
targets:
  OrdersApp:
    type: application
    platform: iOS
    sources:
      - Sources/OrdersApp
    settings:
      base:
        PRODUCT_BUNDLE_IDENTIFIER: gr.trachalakis.ordersapp
        GENERATE_INFOPLIST_FILE: YES
        INFOPLIST_KEY_UILaunchScreen_Generation: YES
        INFOPLIST_KEY_CFBundleDisplayName: Orders
        TARGETED_DEVICE_FAMILY: "1"
  OrdersAppTests:
    type: bundle.unit-test
    platform: iOS
    sources:
      - Tests/OrdersAppTests
    dependencies:
      - target: OrdersApp
    settings:
      base:
        GENERATE_INFOPLIST_FILE: YES
schemes:
  OrdersApp:
    build:
      targets:
        OrdersApp: all
    test:
      targets:
        - OrdersAppTests
```

- [ ] **Step 3: Write `ios/.gitignore`**

```
OrdersApp.xcodeproj/
DerivedData/
.build/
*.xcuserstate
```

- [ ] **Step 4: Write the placeholder app**

`ios/Sources/OrdersApp/App/OrdersAppApp.swift`:
```swift
import SwiftUI

@main
struct OrdersAppApp: App {
    var body: some Scene {
        WindowGroup {
            Text("Orders")
        }
    }
}
```

- [ ] **Step 5: Write a smoke test**

`ios/Tests/OrdersAppTests/SmokeTests.swift`:
```swift
import XCTest

final class SmokeTests: XCTestCase {
    func test_harness_runs() {
        XCTAssertEqual(1 + 1, 2)
    }
}
```

- [ ] **Step 6: Generate, build, test**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: ends with `** TEST SUCCEEDED **`. (If `iPhone 17e` is unavailable, substitute an available iOS sim name from `xcrun simctl list devices available`.)

- [ ] **Step 7: Commit**

```bash
git add ios/project.yml ios/.gitignore ios/Sources ios/Tests
git commit -m "chore(ios): scaffold SwiftUI app via XcodeGen with green test target"
```

---

## Task 2: AppConfig + GraphQLError

**Files:**
- Create: `ios/Sources/OrdersApp/Core/AppConfig.swift`, `ios/Sources/OrdersApp/Core/GraphQLError.swift`, `ios/Tests/OrdersAppTests/CoreTests.swift`
- Delete: `ios/Tests/OrdersAppTests/SmokeTests.swift`

**Interfaces:**
- Produces:
  - `enum AppConfig { static let baseURL: String; static let loginPath = "/api/login"; static let graphQLPath = "/api/graph-ql"; static var devHost: String }` — `baseURL` from `ProcessInfo` env `API_BASE_URL` else `https://sop.ddev.site`; `devHost` is the URL host.
  - `enum GraphQLError: Error, LocalizedError, Equatable { case unauthorized, forbidden, http(Int), message(String), malformed, network(String) }` with `errorDescription`.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/CoreTests.swift`:
```swift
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
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `AppConfig`/`GraphQLError` undefined).

- [ ] **Step 3: Implement AppConfig**

`ios/Sources/OrdersApp/Core/AppConfig.swift`:
```swift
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
```

- [ ] **Step 4: Implement GraphQLError**

`ios/Sources/OrdersApp/Core/GraphQLError.swift`:
```swift
import Foundation

enum GraphQLError: Error, LocalizedError, Equatable {
    case unauthorized
    case forbidden
    case http(Int)
    case message(String)
    case malformed
    case network(String)

    var errorDescription: String? {
        switch self {
        case .unauthorized: return "Μη εξουσιοδοτημένη πρόσβαση."
        case .forbidden: return "Δεν επιτρέπεται η πρόσβαση σε αυτόν τον λογαριασμό."
        case .http(let code): return "Σφάλμα διακομιστή (\(code))."
        case .message(let m): return m
        case .malformed: return "Μη έγκυρη απόκριση διακομιστή."
        case .network(let m): return "Σφάλμα δικτύου: \(m)"
        }
    }
}
```

- [ ] **Step 5: Delete the smoke test**

```bash
rm ios/Tests/OrdersAppTests/SmokeTests.swift
```

- [ ] **Step 6: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **`.

- [ ] **Step 7: Commit**

```bash
git add ios/Sources/OrdersApp/Core ios/Tests/OrdersAppTests
git commit -m "feat(ios): add AppConfig and GraphQLError"
```

---

## Task 3: GraphQLClient (URLSession) + MockURLProtocol

**Files:**
- Create: `ios/Sources/OrdersApp/Core/GraphQLClient.swift`, `ios/Tests/OrdersAppTests/MockURLProtocol.swift`, `ios/Tests/OrdersAppTests/GraphQLClientTests.swift`

**Interfaces:**
- Consumes: `AppConfig`, `GraphQLError`.
- Produces:
  - `final class GraphQLClient { init(baseURL: String, session: URLSession); func execute(path: String, query: String, variables: [String: Any]?, bearerToken: String?) async throws -> [String: Any] }` — POSTs `{query, variables?}`; sets `Authorization: Bearer` when a token is given; 401→`.unauthorized`, 403→`.forbidden`, other ≥400→`.http`, non-empty `errors`→`.message(first)`, non-JSON→`.malformed`; returns the `data` object (or `[:]`).
  - Test helper `MockURLProtocol` with `static var handler: ((URLRequest) throws -> (HTTPURLResponse, Data))?` and a `URLRequest.bodyData` accessor for reading the sent body.

- [ ] **Step 1: Write the MockURLProtocol helper**

`ios/Tests/OrdersAppTests/MockURLProtocol.swift`:
```swift
import Foundation

final class MockURLProtocol: URLProtocol {
    static var handler: ((URLRequest) throws -> (HTTPURLResponse, Data))?

    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }

    override func startLoading() {
        guard let handler = MockURLProtocol.handler else {
            client?.urlProtocol(self, didFailWithError: URLError(.badURL)); return
        }
        do {
            let (response, data) = try handler(request)
            client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: data)
            client?.urlProtocolDidFinishLoading(self)
        } catch {
            client?.urlProtocol(self, didFailWithError: error)
        }
    }

    override func stopLoading() {}

    static func session() -> URLSession {
        let config = URLSessionConfiguration.ephemeral
        config.protocolClasses = [MockURLProtocol.self]
        return URLSession(configuration: config)
    }
}

extension URLRequest {
    /// URLProtocol delivers the body via httpBodyStream; read it back for assertions.
    var bodyData: Data? {
        if let httpBody { return httpBody }
        guard let stream = httpBodyStream else { return nil }
        stream.open(); defer { stream.close() }
        var data = Data()
        let size = 4096
        var buffer = [UInt8](repeating: 0, count: size)
        while stream.hasBytesAvailable {
            let read = stream.read(&buffer, maxLength: size)
            if read <= 0 { break }
            data.append(buffer, count: read)
        }
        return data
    }
}
```

- [ ] **Step 2: Write the failing client test**

`ios/Tests/OrdersAppTests/GraphQLClientTests.swift`:
```swift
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
```

- [ ] **Step 3: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `GraphQLClient` undefined).

- [ ] **Step 4: Implement GraphQLClient**

`ios/Sources/OrdersApp/Core/GraphQLClient.swift`:
```swift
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
```

- [ ] **Step 5: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (5 client tests).

- [ ] **Step 6: Commit**

```bash
git add ios/Sources/OrdersApp/Core/GraphQLClient.swift ios/Tests/OrdersAppTests/MockURLProtocol.swift ios/Tests/OrdersAppTests/GraphQLClientTests.swift
git commit -m "feat(ios): add GraphQLClient over URLSession with mock-protocol tests"
```

---

## Task 4: TokenStore (Keychain + in-memory)

**Files:**
- Create: `ios/Sources/OrdersApp/Data/TokenStore.swift`, `ios/Tests/OrdersAppTests/TokenStoreTests.swift`

**Interfaces:**
- Produces:
  - `protocol TokenStore { func read() -> String?; func write(_ token: String); func clear() }`
  - `final class KeychainTokenStore: TokenStore` (Security framework; service `"gr.trachalakis.ordersapp"`, account `"apiToken"`).
  - `final class InMemoryTokenStore: TokenStore` (holds a `String?`), for tests.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/TokenStoreTests.swift`:
```swift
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
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `TokenStore`/`InMemoryTokenStore` undefined).

- [ ] **Step 3: Implement TokenStore**

`ios/Sources/OrdersApp/Data/TokenStore.swift`:
```swift
import Foundation
import Security

protocol TokenStore {
    func read() -> String?
    func write(_ token: String)
    func clear()
}

final class InMemoryTokenStore: TokenStore {
    private var token: String?
    func read() -> String? { token }
    func write(_ token: String) { self.token = token }
    func clear() { token = nil }
}

final class KeychainTokenStore: TokenStore {
    private let service = "gr.trachalakis.ordersapp"
    private let account = "apiToken"

    func read() -> String? {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account,
            kSecReturnData as String: true,
            kSecMatchLimit as String: kSecMatchLimitOne,
        ]
        var item: CFTypeRef?
        guard SecItemCopyMatching(query as CFDictionary, &item) == errSecSuccess,
              let data = item as? Data,
              let token = String(data: data, encoding: .utf8) else {
            return nil
        }
        return token
    }

    func write(_ token: String) {
        let data = Data(token.utf8)
        let base: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account,
        ]
        SecItemDelete(base as CFDictionary)
        var add = base
        add[kSecValueData as String] = data
        SecItemAdd(add as CFDictionary, nil)
    }

    func clear() {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account,
        ]
        SecItemDelete(query as CFDictionary)
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **`.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Data ios/Tests/OrdersAppTests/TokenStoreTests.swift
git commit -m "feat(ios): add TokenStore (Keychain + in-memory)"
```

---

## Task 5: Domain models

**Files:**
- Create: `ios/Sources/OrdersApp/Domain/Models.swift`, `ios/Tests/OrdersAppTests/ModelsTests.swift`

**Interfaces:**
- Produces (each with a `init(json: [String: Any])` that coerces defensively):
  - `struct AppUser { let id: String; let fullName: String }`
  - `struct RestaurantTable { let id: String; let name: String }`
  - `struct OrderSummary { let id: String; let status: String; let price: Double; let createdAt: Date?; let table: RestaurantTable?; var isTakeAway: Bool { table == nil } }`
  - A shared helper `func stringId(_ any: Any?) -> String` and a `DateFormatter` for `yyyy-MM-dd HH:mm:ss`.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/ModelsTests.swift`:
```swift
import XCTest
@testable import OrdersApp

final class ModelsTests: XCTestCase {
    func test_appuser_fromJson_coerces_numeric_id() {
        let u = AppUser(json: ["id": 7, "fullName": "Maria"])
        XCTAssertEqual(u.id, "7")
        XCTAssertEqual(u.fullName, "Maria")
    }

    func test_ordersummary_with_table_and_date() {
        let o = OrderSummary(json: [
            "id": "12", "status": "OPEN", "price": 23.5,
            "createdAt": "2026-10-04 14:30:00",
            "table": ["id": "3", "name": "A3"],
        ])
        XCTAssertEqual(o.id, "12")
        XCTAssertEqual(o.price, 23.5, accuracy: 0.0001)
        XCTAssertEqual(o.table?.name, "A3")
        XCTAssertFalse(o.isTakeAway)
        XCTAssertNotNil(o.createdAt)
    }

    func test_ordersummary_null_table_and_int_price() {
        let o = OrderSummary(json: [
            "id": "9", "status": "OPEN", "price": 10,
            "createdAt": "2026-10-04 09:05:00", "table": NSNull(),
        ])
        XCTAssertNil(o.table)
        XCTAssertTrue(o.isTakeAway)
        XCTAssertEqual(o.price, 10.0, accuracy: 0.0001)
    }
}
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — models undefined).

- [ ] **Step 3: Implement the models**

`ios/Sources/OrdersApp/Domain/Models.swift`:
```swift
import Foundation

func stringId(_ any: Any?) -> String {
    if let s = any as? String { return s }
    if let i = any as? Int { return String(i) }
    if let d = any as? Double { return String(Int(d)) }
    if let n = any as? NSNumber { return n.stringValue }
    return ""
}

enum OrderDateFormat {
    static let formatter: DateFormatter = {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone.current
        f.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return f
    }()
}

struct AppUser: Equatable {
    let id: String
    let fullName: String

    init(id: String, fullName: String) { self.id = id; self.fullName = fullName }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.fullName = (json["fullName"] as? String) ?? ""
    }
}

struct RestaurantTable: Equatable {
    let id: String
    let name: String

    init(id: String, name: String) { self.id = id; self.name = name }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.name = (json["name"] as? String) ?? ""
    }
}

struct OrderSummary: Equatable, Identifiable {
    let id: String
    let status: String
    let price: Double
    let createdAt: Date?
    let table: RestaurantTable?

    var isTakeAway: Bool { table == nil }

    init(id: String, status: String, price: Double, createdAt: Date?, table: RestaurantTable?) {
        self.id = id; self.status = status; self.price = price; self.createdAt = createdAt; self.table = table
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.status = (json["status"] as? String) ?? ""
        if let n = json["price"] as? NSNumber { self.price = n.doubleValue } else { self.price = 0 }
        if let s = json["createdAt"] as? String { self.createdAt = OrderDateFormat.formatter.date(from: s) } else { self.createdAt = nil }
        if let t = json["table"] as? [String: Any] { self.table = RestaurantTable(json: t) } else { self.table = nil }
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (3 model tests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Domain ios/Tests/OrdersAppTests/ModelsTests.swift
git commit -m "feat(ios): add AppUser, RestaurantTable, OrderSummary models"
```

---

## Task 6: AuthService

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Auth/AuthService.swift`, `ios/Tests/OrdersAppTests/AuthServiceTests.swift`

**Interfaces:**
- Consumes: `GraphQLClient`, `TokenStore`, `AppConfig`, `AppUser`, `GraphQLError`.
- Produces:
  - `final class AuthService { init(client: GraphQLClient, tokenStore: TokenStore); func login(email: String, password: String, deviceName: String?) async throws -> AppUser; func logout() async; func currentToken() -> String? }`
    - `login` POSTs the login mutation to `AppConfig.loginPath` (no token); on success stores `token` and returns `AppUser(json:)`; if `data.login` is missing throws `GraphQLError.message("Login failed")`; does not store a token on failure (the client throws first on `errors`).
    - `logout` reads the token, best-effort POSTs `mutation { logout }` to `graphQLPath` (Bearer), ignores errors, then clears the store.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/AuthServiceTests.swift`:
```swift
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
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `AuthService` undefined).

- [ ] **Step 3: Implement AuthService**

`ios/Sources/OrdersApp/Features/Auth/AuthService.swift`:
```swift
import Foundation

final class AuthService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    private static let loginMutation = """
    mutation($e: String!, $p: String!, $d: String) {
      login(emailAddress: $e, password: $p, deviceName: $d) {
        token
        user { id fullName }
      }
    }
    """
    private static let logoutMutation = "mutation { logout }"

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func currentToken() -> String? { tokenStore.read() }

    func login(email: String, password: String, deviceName: String?) async throws -> AppUser {
        let variables: [String: Any] = ["e": email, "p": password, "d": deviceName ?? NSNull()]
        let data = try await client.execute(path: AppConfig.loginPath, query: Self.loginMutation, variables: variables, bearerToken: nil)
        guard let login = data["login"] as? [String: Any],
              let token = login["token"] as? String,
              let userJSON = login["user"] as? [String: Any] else {
            throw GraphQLError.message("Login failed")
        }
        tokenStore.write(token)
        return AppUser(json: userJSON)
    }

    func logout() async {
        if let token = tokenStore.read() {
            _ = try? await client.execute(path: AppConfig.graphQLPath, query: Self.logoutMutation, variables: nil, bearerToken: token)
        }
        tokenStore.clear()
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (3 auth-service tests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Auth/AuthService.swift ios/Tests/OrdersAppTests/AuthServiceTests.swift
git commit -m "feat(ios): add AuthService (login/logout) with tests"
```

---

## Task 7: AuthViewModel

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Auth/AuthViewModel.swift`, `ios/Tests/OrdersAppTests/AuthViewModelTests.swift`

**Interfaces:**
- Consumes: `AuthService`, `AppUser`, `GraphQLError`.
- Produces:
  - `enum AuthState: Equatable { case unknown, loading, authenticated(AppUser), unauthenticated(error: String?) }`
  - `@Observable final class AuthViewModel { init(service: AuthService); var state: AuthState; func restore(); func login(email: String, password: String) async; func logout() async }`
    - `restore()` → `authenticated(AppUser(id:"",fullName:""))` if a token exists, else `unauthenticated(nil)`.
    - `login` → `loading`, then `authenticated(user)` or `unauthenticated(error:)` (error text from `GraphQLError.errorDescription`, falling back to a generic message).
    - `logout` → calls service, then `unauthenticated(nil)`.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/AuthViewModelTests.swift`:
```swift
import XCTest
@testable import OrdersApp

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
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `AuthViewModel` undefined).

- [ ] **Step 3: Implement AuthViewModel**

`ios/Sources/OrdersApp/Features/Auth/AuthViewModel.swift`:
```swift
import Foundation
import Observation

enum AuthState: Equatable {
    case unknown
    case loading
    case authenticated(AppUser)
    case unauthenticated(error: String?)
}

@Observable
final class AuthViewModel {
    private let service: AuthService
    var state: AuthState = .unknown

    init(service: AuthService) { self.service = service }

    func restore() {
        state = service.currentToken() != nil
            ? .authenticated(AppUser(id: "", fullName: ""))
            : .unauthenticated(error: nil)
    }

    @MainActor
    func login(email: String, password: String) async {
        state = .loading
        do {
            let user = try await service.login(email: email, password: password, deviceName: "iOS")
            state = .authenticated(user)
        } catch let error as GraphQLError {
            state = .unauthenticated(error: error.errorDescription ?? "Αποτυχία σύνδεσης.")
        } catch {
            state = .unauthenticated(error: "Αποτυχία σύνδεσης.")
        }
    }

    @MainActor
    func logout() async {
        await service.logout()
        state = .unauthenticated(error: nil)
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (4 tests). If the compiler reports `@Observable` unknown, confirm `import Observation` is present (it is).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Auth/AuthViewModel.swift ios/Tests/OrdersAppTests/AuthViewModelTests.swift
git commit -m "feat(ios): add AuthViewModel with auth state machine"
```

---

## Task 8: OrdersService

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/OrdersService.swift`, `ios/Tests/OrdersAppTests/OrdersServiceTests.swift`

**Interfaces:**
- Consumes: `GraphQLClient`, `TokenStore`, `AppConfig`, `OrderSummary`.
- Produces:
  - `final class OrdersService { init(client: GraphQLClient, tokenStore: TokenStore); func fetchActiveOrders() async throws -> [OrderSummary] }` — reads the token, sends the active-orders query with Bearer, maps `data.activeOrders` → `[OrderSummary]`.

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/OrdersServiceTests.swift`:
```swift
import XCTest
@testable import OrdersApp

final class OrdersServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetch_sends_token_and_maps_orders() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            return (self.http(200), Data(#"{"data":{"activeOrders":[{"id":"1","status":"OPEN","price":12.0,"createdAt":"2026-10-04 12:00:00","table":{"id":"2","name":"B2"}},{"id":"2","status":"OPEN","price":7.5,"createdAt":"2026-10-04 12:05:00","table":null}]}}"#.utf8))
        }
        let store = InMemoryTokenStore(); store.write("T-active")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let orders = try await OrdersService(client: client, tokenStore: store).fetchActiveOrders()
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-active")
        XCTAssertEqual(orders.count, 2)
        XCTAssertEqual(orders.first?.table?.name, "B2")
        XCTAssertTrue(orders[1].isTakeAway)
    }

    func test_fetch_empty() async throws {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"activeOrders":[]}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let orders = try await OrdersService(client: client, tokenStore: store).fetchActiveOrders()
        XCTAssertTrue(orders.isEmpty)
    }
}
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `OrdersService` undefined).

- [ ] **Step 3: Implement OrdersService**

`ios/Sources/OrdersApp/Features/Orders/OrdersService.swift`:
```swift
import Foundation

final class OrdersService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    private static let activeOrdersQuery = """
    {
      activeOrders {
        id status price createdAt
        table { id name }
      }
    }
    """

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchActiveOrders() async throws -> [OrderSummary] {
        let token = tokenStore.read()
        let data = try await client.execute(path: AppConfig.graphQLPath, query: Self.activeOrdersQuery, variables: nil, bearerToken: token)
        let list = (data["activeOrders"] as? [[String: Any]]) ?? []
        return list.map { OrderSummary(json: $0) }
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (2 tests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/OrdersService.swift ios/Tests/OrdersAppTests/OrdersServiceTests.swift
git commit -m "feat(ios): add OrdersService (fetchActiveOrders) with tests"
```

---

## Task 9: OrderListViewModel

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/OrderListViewModel.swift`, `ios/Tests/OrdersAppTests/OrderListViewModelTests.swift`

**Interfaces:**
- Consumes: `OrdersService`, `OrderSummary`, `GraphQLError`.
- Produces:
  - `enum OrderListState: Equatable { case loading, loaded([OrderSummary]), error(String) }`
  - `@Observable final class OrderListViewModel { init(service: OrdersService, onUnauthorized: @escaping () -> Void); var state: OrderListState; func load() async }`
    - `load()` → `loading`, then `loaded(orders)` or `error(message)`. On `GraphQLError.unauthorized` it also calls `onUnauthorized()` (so the app can clear the token + route to login).

- [ ] **Step 1: Write the failing test**

`ios/Tests/OrdersAppTests/OrderListViewModelTests.swift`:
```swift
import XCTest
@testable import OrdersApp

final class OrderListViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }
    private func makeVM(onUnauthorized: @escaping () -> Void = {}) -> OrderListViewModel {
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        return OrderListViewModel(service: OrdersService(client: client, tokenStore: store), onUnauthorized: onUnauthorized)
    }

    func test_load_success_sets_loaded() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"data":{"activeOrders":[{"id":"1","status":"OPEN","price":12.0,"createdAt":"2026-10-04 12:00:00","table":{"id":"2","name":"B2"}}]}}"#.utf8)) }
        let vm = makeVM()
        await vm.load()
        guard case .loaded(let orders) = vm.state else { return XCTFail("expected loaded") }
        XCTAssertEqual(orders.count, 1)
    }

    func test_load_401_sets_error_and_signals_unauthorized() async {
        MockURLProtocol.handler = { _ in (self.http(401), Data("{}".utf8)) }
        var signaled = false
        let vm = makeVM(onUnauthorized: { signaled = true })
        await vm.load()
        if case .error = vm.state {} else { XCTFail("expected error state") }
        XCTAssertTrue(signaled)
    }
}
```

- [ ] **Step 2: Run to verify it fails**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: FAIL (compile error — `OrderListViewModel` undefined).

- [ ] **Step 3: Implement OrderListViewModel**

`ios/Sources/OrdersApp/Features/Orders/OrderListViewModel.swift`:
```swift
import Foundation
import Observation

enum OrderListState: Equatable {
    case loading
    case loaded([OrderSummary])
    case error(String)
}

@Observable
final class OrderListViewModel {
    private let service: OrdersService
    private let onUnauthorized: () -> Void
    var state: OrderListState = .loading

    init(service: OrdersService, onUnauthorized: @escaping () -> Void) {
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        state = .loading
        do {
            let orders = try await service.fetchActiveOrders()
            state = .loaded(orders)
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            state = .error(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            state = .error("Σφάλμα φόρτωσης.")
        }
    }
}
```

- [ ] **Step 4: Run to verify it passes**

```bash
cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: `** TEST SUCCEEDED **` (2 tests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/OrderListViewModel.swift ios/Tests/OrdersAppTests/OrderListViewModelTests.swift
git commit -m "feat(ios): add OrderListViewModel with 401 handling"
```

---

## Task 10: SwiftUI views + DevTrust + app wiring (runnable app)

**Files:**
- Create: `ios/Sources/OrdersApp/Core/DevTrust.swift`, `ios/Sources/OrdersApp/Features/Auth/LoginView.swift`, `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`, `ios/Sources/OrdersApp/App/RootView.swift`
- Modify: `ios/Sources/OrdersApp/App/OrdersAppApp.swift` (compose the real graph)

**Interfaces:**
- Consumes: `AuthViewModel`/`AuthState`, `OrderListViewModel`/`OrderListState`, `GraphQLClient`, `KeychainTokenStore`, `AuthService`, `OrdersService`, `AppConfig`, `OrderSummary`.
- Produces: a runnable app. `makeAppSession()` returns a `URLSession` with the DEBUG-only `DevTrustDelegate`; the App builds `GraphQLClient` + `KeychainTokenStore` + `AuthService` + `AuthViewModel` and shows `RootView`.

This task is UI + wiring; SwiftUI views are thin and driven by the already-tested view models, so its gate is **the app builds and the full unit suite stays green** (plus an optional manual run). Use `xcodebuild build` for the build check.

- [ ] **Step 1: Implement DevTrust (DEBUG-only) + session factory**

`ios/Sources/OrdersApp/Core/DevTrust.swift`:
```swift
import Foundation

func makeAppSession() -> URLSession {
    #if DEBUG
    return URLSession(configuration: .default, delegate: DevTrustDelegate(devHost: AppConfig.devHost), delegateQueue: nil)
    #else
    return URLSession(configuration: .default)
    #endif
}

#if DEBUG
/// Trusts the local DDEV dev certificate for the configured dev host ONLY.
/// Compiled out of release builds, where default system validation applies.
final class DevTrustDelegate: NSObject, URLSessionDelegate {
    private let devHost: String
    init(devHost: String) { self.devHost = devHost }

    func urlSession(_ session: URLSession,
                    didReceive challenge: URLAuthenticationChallenge,
                    completionHandler: @escaping (URLSession.AuthChallengeDisposition, URLCredential?) -> Void) {
        guard challenge.protectionSpace.authenticationMethod == NSURLAuthenticationMethodServerTrust,
              challenge.protectionSpace.host == devHost,
              let trust = challenge.protectionSpace.serverTrust else {
            completionHandler(.performDefaultHandling, nil)
            return
        }
        completionHandler(.useCredential, URLCredential(trust: trust))
    }
}
#endif
```

- [ ] **Step 2: Implement LoginView**

`ios/Sources/OrdersApp/Features/Auth/LoginView.swift`:
```swift
import SwiftUI

struct LoginView: View {
    @Bindable var auth: AuthViewModel
    @State private var email = ""
    @State private var password = ""

    private var isLoading: Bool {
        if case .loading = auth.state { return true }
        return false
    }
    private var errorText: String? {
        if case .unauthenticated(let error) = auth.state { return error }
        return nil
    }

    var body: some View {
        VStack(spacing: 16) {
            if let errorText {
                Text(errorText).foregroundStyle(.red).multilineTextAlignment(.center)
            }
            TextField("Email", text: $email)
                .textContentType(.emailAddress).keyboardType(.emailAddress)
                .autocorrectionDisabled().textInputAutocapitalization(.never)
                .textFieldStyle(.roundedBorder)
            SecureField("Κωδικός", text: $password)
                .textFieldStyle(.roundedBorder)
            Button {
                Task { await auth.login(email: email.trimmingCharacters(in: .whitespaces), password: password) }
            } label: {
                if isLoading { ProgressView() } else { Text("Σύνδεση").frame(maxWidth: .infinity) }
            }
            .buttonStyle(.borderedProminent)
            .disabled(isLoading)
        }
        .padding(24)
    }
}
```

- [ ] **Step 3: Implement OrderListView**

`ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`:
```swift
import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel

    var body: some View {
        NavigationStack {
            Group {
                switch model.state {
                case .loading:
                    ProgressView()
                case .error(let message):
                    VStack(spacing: 8) {
                        Text(message)
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }
                            .buttonStyle(.bordered)
                    }
                case .loaded(let orders):
                    if orders.isEmpty {
                        Text("Καμία ανοιχτή παραγγελία")
                    } else {
                        List(orders) { order in
                            HStack {
                                Text(order.isTakeAway ? "Take away" : (order.table?.name ?? ""))
                                Spacer()
                                Text(String(format: "€%.2f", order.price)).foregroundStyle(.secondary)
                            }
                        }
                    }
                }
            }
            .navigationTitle("Παραγγελίες")
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Έξοδος") { Task { await auth.logout() } }
                }
            }
            .task { await model.load() }
        }
    }
}
```

- [ ] **Step 4: Implement RootView**

`ios/Sources/OrdersApp/App/RootView.swift`:
```swift
import SwiftUI

struct RootView: View {
    @Bindable var auth: AuthViewModel
    let makeOrderListModel: () -> OrderListViewModel

    var body: some View {
        switch auth.state {
        case .authenticated:
            OrderListView(auth: auth, model: makeOrderListModel())
        case .unauthenticated:
            LoginView(auth: auth)
        case .unknown, .loading:
            ProgressView()
        }
    }
}
```

- [ ] **Step 5: Compose the real graph in the App entry**

Replace `ios/Sources/OrdersApp/App/OrdersAppApp.swift`:
```swift
import SwiftUI

@main
struct OrdersAppApp: App {
    private let auth: AuthViewModel
    private let makeOrderListModel: () -> OrderListViewModel

    init() {
        let session = makeAppSession()
        let client = GraphQLClient(baseURL: AppConfig.baseURL, session: session)
        let tokenStore = KeychainTokenStore()
        let authService = AuthService(client: client, tokenStore: tokenStore)
        let authVM = AuthViewModel(service: authService)
        self.auth = authVM
        self.makeOrderListModel = {
            OrderListViewModel(
                service: OrdersService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
    }

    var body: some Scene {
        WindowGroup {
            RootView(auth: auth, makeOrderListModel: makeOrderListModel)
                .onAppear { auth.restore() }
        }
    }
}
```

- [ ] **Step 6: Build + run the full suite**

```bash
cd ios && xcodegen generate && xcodebuild build -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet
```
Expected: build succeeds; `** TEST SUCCEEDED **` for the full suite (all prior tests still green). SwiftUI views compile; logic remains covered by the view-model/service tests.

- [ ] **Step 7: Commit**

```bash
git add ios/Sources/OrdersApp
git commit -m "feat(ios): add SwiftUI views, DevTrust, and app wiring (runnable app)"
```

---

## Post-implementation verification

- [ ] **Full suite green:** `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -quiet` → `** TEST SUCCEEDED **`.
- [ ] **Nothing outside `ios/` changed:** `git diff --name-only <merge-base>..HEAD | grep -v '^ios/\|^docs/'` → empty.
- [ ] **(Optional, manual) Live run** with DDEV up + a booted iOS 27 simulator that trusts the DDEV cert (the DEBUG `DevTrustDelegate` handles trust in-app): boot a sim, `cd ios && xcodebuild -scheme OrdersApp -destination '...' -derivedDataPath build build`, install the `.app` via `xcrun simctl install booted <path>` and `xcrun simctl launch booted gr.trachalakis.ordersapp`, or open the generated project in Xcode and Run. Log in as a `terminal`/`webmaster` user and confirm the order list loads.

## Handoff to later iOS increments
- Next slices (own plans): update order (edit + add), create order, payment, print receipt.
- Reuse: `GraphQLClient`, `TokenStore`, `AppConfig`, models, `@Observable` view-model pattern, `MockURLProtocol` test harness.
- The Android/Kotlin app is a separate spec + plan set.
