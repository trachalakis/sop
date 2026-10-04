# Orders App — Native iOS (Swift) Client (Design Spec)

**Date:** 2026-10-04
**Status:** Approved design, pending implementation plan
**Author:** Giannis Trachalakis (with Claude Code)

## 1. Summary

Build a **native iOS app in Swift/SwiftUI** for the restaurant orders workflow, talking to the existing backend GraphQL API over HTTP. This replaces the scrapped Flutter app (removed in commit `eb12c92`); the **backend API is reused unchanged**. A separate native **Android/Kotlin** app is a parallel future effort with its own spec — this document covers **iOS only**.

The first milestone (this spec) is the **login + active-order-list** slice: a runnable, log-in-able app. Create/update/payment/print are later increments with their own plans.

## 2. Scope

### In scope (iOS v1)
- Native iOS app (SwiftUI, min iOS 17), scaffolded via **XcodeGen**, buildable/testable from the CLI (`xcodegen generate` + `xcodebuild test`) on the iOS 27 simulator.
- **Login** against `POST /api/login` (opaque token stored in the **Keychain**).
- **Active order list** from `POST /api/graph-ql` (`activeOrders`), with logout.
- Auth-gated root (restore session from Keychain on launch).
- Debug-only TLS trust for the local DDEV dev certificate.

### Out of scope (later iOS increments / other specs)
- Create order, update order, payment, print receipt (later plans).
- The **Android/Kotlin** app (separate spec + plans).
- Any backend changes — the API already exists and is reused as-is.

## 3. Reused backend contract (already on `main`, unchanged)

- **Login (no token):** `POST https://sop.ddev.site/api/login`, body `{"query":"mutation($e:String!,$p:String!,$d:String){login(emailAddress:$e,password:$p,deviceName:$d){token user{id fullName}}}","variables":{...}}`. Returns `data.login.{token,user}`; invalid creds or a non-`terminal`/`webmaster` user → `errors` + null `login`.
- **Authenticated ops:** `POST https://sop.ddev.site/api/graph-ql`, header `Authorization: Bearer <token>`. Missing/invalid/expired token → HTTP 401; valid token lacking the role → HTTP 403.
- **Order list:** `{ activeOrders { id status price createdAt table { id name } } }` → `data.activeOrders` (array). `id` is a string, `price` a number, `createdAt` a string `"yyyy-MM-dd HH:mm:ss"`, `table` non-null for these (active table orders), nullable in the model for safety.
- **Logout:** `mutation { logout }` on `/api/graph-ql` (Bearer) → revokes the token server-side.

## 4. Architecture

```
iOS app (SwiftUI, min iOS 17)
  RootView  ── observes AuthViewModel (restore on launch)
     ├── LoginView        ⇄ AuthViewModel ⇄ AuthService
     └── OrderListView    ⇄ OrderListViewModel ⇄ OrdersService
                                    │
             GraphQLClient (URLSession, async/await) ──► /api/login, /api/graph-ql
             TokenStore (Keychain)
```

### 4.1 Project scaffolding (XcodeGen)
- Location: `ios/`. `project.yml` (committed) defines an **app target** `OrdersApp` (bundle id `gr.trachalakis.ordersapp`, min iOS 17) and a **unit-test target** `OrdersAppTests`.
- The generated `ios/OrdersApp.xcodeproj` is **gitignored** and produced by `xcodegen generate` (requires `brew install xcodegen`).
- Build/test: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination 'platform=iOS Simulator,name=<an available iOS 27 sim>'`.
- Dependencies: Apple frameworks only (Foundation, SwiftUI, Security). No SPM third-party packages, no CocoaPods.

### 4.2 File layout
```
ios/
  project.yml
  Sources/OrdersApp/
    App/        OrdersAppApp.swift (@main), RootView.swift
    Core/       AppConfig.swift, GraphQLClient.swift, DevTrust.swift
    Data/       TokenStore.swift
    Domain/     Models.swift
    Features/Auth/    AuthService.swift, AuthViewModel.swift, LoginView.swift
    Features/Orders/  OrdersService.swift, OrderListViewModel.swift, OrderListView.swift
  Tests/OrdersAppTests/
    GraphQLClientTests.swift, TokenStoreTests.swift, ModelsTests.swift,
    AuthViewModelTests.swift, OrdersServiceTests.swift
```

### 4.3 Components
- **AppConfig** — `baseURL` (default `https://sop.ddev.site`, overridable via an `API_BASE_URL` build setting / env), `loginPath = "/api/login"`, `graphQLPath = "/api/graph-ql"`, `devHost` (host of `baseURL`).
- **GraphQLClient** — `struct`/`final class` with an injected `URLSession`. `func execute(path:query:variables:bearerToken:) async throws -> Data` (or a generic `decode`): builds the JSON body `{query, variables?}`, sets `Authorization: Bearer` when a token is given, maps HTTP 401 → `GraphQLError.unauthorized`, 403 → `.forbidden`, other ≥400 → `.http(status)`, a non-empty `errors` array → `.message(first)`, else returns `data`. Decoding into `Codable` models happens in the services.
- **GraphQLError** — `enum: unauthorized | forbidden | http(Int) | message(String) | malformed | network(Error)`, with user-facing `errorDescription`.
- **TokenStore** — `protocol { func read() -> String?; func write(_:); func clear() }` (async or sync). `KeychainTokenStore` uses the Security framework (service/account keyed to the app); `InMemoryTokenStore` for tests.
- **Models** (`Codable`): `AppUser {id:String, fullName:String}`, `RestaurantTable {id:String, name:String}`, `OrderSummary {id:String, status:String, price:Double, createdAt:Date, table:RestaurantTable?}`. Decoders coerce `id` from string/number, parse `createdAt` with a fixed `DateFormatter` (`yyyy-MM-dd HH:mm:ss`), tolerate null `table`.
- **AuthService** — `login(email:password:) async throws -> AppUser` (posts login mutation, stores token on success), `logout() async` (best-effort logout mutation + clear store), `currentToken() -> String?`.
- **AuthViewModel** (`@Observable`) — `AuthState { unknown, loading, authenticated(AppUser), unauthenticated(error:String?) }`; `restore()`, `login(email:password:)`, `logout()`. Strips internal error prefixes for display.
- **OrdersService** — `fetchActiveOrders() async throws -> [OrderSummary]` (Bearer query → map).
- **OrderListViewModel** (`@Observable`) — `ListState { loading, loaded([OrderSummary]), error(String) }`; `load()`, `refresh()`. On a `.unauthorized` error it signals the auth layer to clear the token and route to login.
- **DevTrust** — a `URLSessionDelegate` compiled under `#if DEBUG` only that, for a server-trust challenge whose host equals `AppConfig.devHost`, accepts the certificate; all other hosts and all release builds use default system validation. Wired into the `URLSession` the `GraphQLClient` uses (DEBUG only).

## 5. Screens & data flow

| Screen | Reads | Writes |
|---|---|---|
| Login | — | `login` mutation (→ token in Keychain) |
| Order list (home) | `activeOrders` (Bearer) | `logout` mutation (on logout) |

- **RootView** renders by `AuthViewModel.state`: splash while `unknown/loading`, `LoginView` while `unauthenticated`, `OrderListView` while `authenticated`. `restore()` runs once on launch.
- **LoginView** → `login(email,password)`; shows an error banner from `unauthenticated(error:)`; disables submit + shows spinner while `loading`.
- **OrderListView** → `load()` on appear; loading/error-with-retry/list; rows show table name or "Take away" + price; toolbar logout.

## 6. Error handling

- Typed `GraphQLError` → user-facing messages (no raw internals shown).
- **401 → clear token → route to login** (built in from the start, in `OrderListViewModel`/`AuthViewModel`).
- Network/timeout → error state with Retry.
- Invalid credentials and the role-not-permitted case both surface clear messages on login.

## 7. Testing

- `xcodebuild test` on an iOS 27 simulator (CLI; no GUI).
- **Unit (XCTest):**
  - `GraphQLClient` via a mock `URLProtocol`: success; 401→unauthorized; 403→forbidden; `errors`→message; Bearer header present/absent.
  - `TokenStore` (in-memory) round-trip (read nil → write → read → clear → nil).
  - `Models` Codable: order with table; null table; number vs string `id`; `createdAt` parse.
  - `AuthViewModel`: login success → authenticated; failure → unauthenticated(error); restore with/without token (injected mock client + in-memory store).
  - `OrdersService`: maps orders; sends Bearer token.
- SwiftUI views are thin and driven by the tested view models; XCUITest deferred (no third-party UI-test deps).

## 8. Key decisions (locked)

1. **Native SwiftUI** (min iOS 17), not Flutter/cross-platform — this is the Apple-ecosystem app; Android/Kotlin is a separate native effort.
2. **URLSession + a thin hand-rolled GraphQL client**, no Apollo, no third-party deps, no CocoaPods — our API is plain JSON GraphQL at two endpoints.
3. **XcodeGen** for a CLI-buildable, reproducible project (`project.yml` committed, `.xcodeproj` generated/gitignored). Needs `brew install xcodegen`.
4. **Keychain** token storage behind a `TokenStore` protocol (in-memory fake for tests).
5. **Backend reused unchanged**; v1 = login + order list; later slices add the rest.
6. **DEBUG-only, host-scoped TLS trust** for the DDEV dev cert; release builds keep full validation.
7. **401 handling** (clear token → login) included from v1.

## 9. Risks & notes

- **XcodeGen dependency:** requires `brew install xcodegen`; `project.yml` must stay in sync with added files (XcodeGen globs `Sources/**` so new files are picked up on regenerate).
- **Keychain in tests:** Keychain access under `xcodebuild test` can be entitlement-sensitive; tests use `InMemoryTokenStore`, and `KeychainTokenStore` is a thin, separately-validated wrapper (manually on-device/simulator if needed).
- **Dev TLS:** the DEBUG-only trust override must be strictly host-scoped and compiled out of release — mis-scoping would weaken production security.
- **Simulator name drift:** the exact available iOS 27 simulator device name/id is environment-specific; the plan resolves it at build time rather than hard-coding.
- **Dev host from a physical device:** `sop.ddev.site` resolves via the Mac's hosts file (fine on the simulator); a physical device would need `API_BASE_URL` pointed at a LAN-reachable address.
