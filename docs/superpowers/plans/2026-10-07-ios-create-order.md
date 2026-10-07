# iOS Create-Order Slice Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a native iOS "create a new order" screen that faithfully replicates the web orders-app `create_order` page, reusing the existing token-guarded GraphQL API.

**Architecture:** `CreateOrderView` (SwiftUI) → `CreateOrderViewModel` (`@Observable`) → `CreateOrderService` → existing `GraphQLClient` → `/api/graph-ql`. Reference data (menu sections, tables, active orders, waiter) comes from one combined query; the order is saved with the existing `createOrder` mutation, which queues the kitchen `EcrJob` server-side. No client-side printing. The web orders app is untouched.

**Tech Stack:** Swift 6.0, SwiftUI, iOS 17, XcodeGen, URLSession, XCTest + `MockURLProtocol`.

**Spec:** `docs/superpowers/specs/2026-10-07-ios-create-order-design.md`

## Global Constraints

- Swift language version `6.0` (strict concurrency). Async VM methods marked `@MainActor`; services get `extension X: @unchecked Sendable {}` (immutable stored deps), matching `OrderListViewModel`/`OrdersService`.
- iOS deployment target `17.0`.
- All network calls go through the existing `GraphQLClient` against `AppConfig.graphQLPath` (`/api/graph-ql`) with the bearer token from `TokenStore.read()`. No new endpoints or networking primitives.
- Numbers parsed via `NSNumber`; ids via the existing `stringId(_:)` helper.
- Greek UI strings matching the web (`Αποθήκευση`, `Τραπέζι`, `Ενήλικες`, `Aνήλικοι`, `Σχόλια`, `Χρόνος`, `Οικογένεια`, `Προσθήκη`, `Προσθήκη`, `Επιλογές`, etc.).
- `createOrder` input JSON shape (exact): `{ table:{id}, adults:Int, minors:Int, notes:String, reservationId:null, orderEntries:[{ menuItem:{id}, quantity:Int, family:Int, timing:Int, notes:String, weight:Int|null, orderEntryExtras:[{name,price}] }] }`.
- Timing buckets: `0`=bread, `1..5`=food, `6`=drinks. `isBread` = item's `en` translation name == `"Bread"`; `isDrink` = server `isDrink` field.
- Price formula (per entry, rounded to 1 decimal): `price = item.price`; if `priceUnit=="kg"`: `weight<1000 → price -= price*((1000-weight)/1000)` else `price += price*((weight-1000)/1000)`; `+= Σ extra.price`; `*= quantity`.
- The web orders app and its routes are not modified. No backend changes.

**Build/test commands** (run from repo root unless noted). New Swift files are picked up only after regenerating the Xcode project:

```bash
cd ios && xcodegen generate
xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" 2>&1 | grep -iE "Executed [0-9]+ test|TEST SUCCEEDED|TEST FAILED" | tail -3
```

To run a single test class, append `-only-testing:OrdersAppTests/<ClassName>` to the `xcodebuild test` command.

---

### Task 1: Domain models (read + draft)

**Files:**
- Modify: `ios/Sources/OrdersApp/Domain/Models.swift`
- Test: `ios/Tests/OrdersAppTests/CreateOrderModelsTests.swift`

**Interfaces:**
- Consumes: existing `stringId(_:)`, `RestaurantTable`, `AppUser` from `Models.swift`.
- Produces:
  - `struct Extra: Equatable, Identifiable { let id: String; let name: String; let price: Double }` with `init(id:name:price:)` and `init(json:)`.
  - `struct MenuItem: Equatable, Identifiable { let id, nameEl, nameEn, priceUnit: String; let price: Double; let isDrink, trackAvailableQuantity: Bool; let availableQuantity, menuPosition: Int; let extras: [Extra]; var isBread: Bool { nameEn == "Bread" } }` with memberwise `init(...)` and `init(json:)`.
  - `struct MenuSection: Equatable, Identifiable { let id, name: String; let menuItems: [MenuItem] }` with `init(id:name:menuItems:)` and `init(json:)`.
  - `struct DraftOrderEntry: Identifiable, Equatable { let id: UUID; var menuItem: MenuItem; var quantity: Int; var family: Int; var timing: Int; var notes: String; var weight: Int?; var extras: [Extra] }` with `init(id: UUID = UUID(), menuItem:quantity:family:timing:notes:weight:extras:)`.
  - `struct DraftOrder: Equatable { var table: RestaurantTable?; var adults: Int?; var minors: Int?; var notes: String; var entries: [DraftOrderEntry] }`.

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/CreateOrderModelsTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class CreateOrderModelsTests: XCTestCase {
    func test_menuSection_parses_el_name_and_items() throws {
        let json: [String: Any] = [
            "id": 7,
            "translations": [["name": "Ορεκτικά", "language": "el"], ["name": "Starters", "language": "en"]],
            "menuItems": [[
                "id": "5",
                "trackAvailableQuantity": true,
                "availableQuantity": 3,
                "isDrink": false,
                "price": 4.5,
                "priceUnit": "piece",
                "menuPosition": 2,
                "translations": [["name": "Ψωμί", "language": "el"], ["name": "Bread", "language": "en"]],
                "extras": [["id": "1", "name": "Λάδι", "price": 0.5]],
            ]],
        ]
        let section = MenuSection(json: json)
        XCTAssertEqual(section.id, "7")
        XCTAssertEqual(section.name, "Ορεκτικά")
        XCTAssertEqual(section.menuItems.count, 1)
        let item = section.menuItems[0]
        XCTAssertEqual(item.id, "5")
        XCTAssertEqual(item.nameEl, "Ψωμί")
        XCTAssertEqual(item.nameEn, "Bread")
        XCTAssertTrue(item.isBread)
        XCTAssertFalse(item.isDrink)
        XCTAssertEqual(item.price, 4.5, accuracy: 0.001)
        XCTAssertTrue(item.trackAvailableQuantity)
        XCTAssertEqual(item.availableQuantity, 3)
        XCTAssertEqual(item.menuPosition, 2)
        XCTAssertEqual(item.extras, [Extra(id: "1", name: "Λάδι", price: 0.5)])
    }

    func test_draft_order_defaults_equatable() {
        let a = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
        let b = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
        XCTAssertEqual(a, b)
        let entry = DraftOrderEntry(menuItem: MenuItem(id: "1", nameEl: "x", nameEn: "x", price: 1, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: []), quantity: 1, family: 1, timing: 1, notes: "", weight: nil, extras: [])
        XCTAssertEqual(entry.quantity, 1)
        XCTAssertNotEqual(entry.id, UUID(uuid: (0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0)))
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderModelsTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `MenuSection`/`MenuItem`/`Extra`/`DraftOrder`/`DraftOrderEntry` are undefined (compile error).

- [ ] **Step 3: Append the models to `Models.swift`**

Add to the end of `ios/Sources/OrdersApp/Domain/Models.swift`:

```swift
struct Extra: Equatable, Identifiable {
    let id: String
    let name: String
    let price: Double

    init(id: String, name: String, price: Double) { self.id = id; self.name = name; self.price = price }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.name = (json["name"] as? String) ?? ""
        self.price = (json["price"] as? NSNumber)?.doubleValue ?? 0
    }
}

struct MenuItem: Equatable, Identifiable {
    let id: String
    let nameEl: String
    let nameEn: String
    let price: Double
    let priceUnit: String
    let isDrink: Bool
    let trackAvailableQuantity: Bool
    let availableQuantity: Int
    let menuPosition: Int
    let extras: [Extra]

    var isBread: Bool { nameEn == "Bread" }

    init(id: String, nameEl: String, nameEn: String, price: Double, priceUnit: String, isDrink: Bool, trackAvailableQuantity: Bool, availableQuantity: Int, menuPosition: Int, extras: [Extra]) {
        self.id = id; self.nameEl = nameEl; self.nameEn = nameEn; self.price = price
        self.priceUnit = priceUnit; self.isDrink = isDrink
        self.trackAvailableQuantity = trackAvailableQuantity; self.availableQuantity = availableQuantity
        self.menuPosition = menuPosition; self.extras = extras
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        let translations = (json["translations"] as? [[String: Any]]) ?? []
        func name(_ lang: String) -> String {
            for t in translations where (t["language"] as? String) == lang { return (t["name"] as? String) ?? "" }
            return ""
        }
        self.nameEl = name("el")
        self.nameEn = name("en")
        self.price = (json["price"] as? NSNumber)?.doubleValue ?? 0
        self.priceUnit = (json["priceUnit"] as? String) ?? ""
        self.isDrink = (json["isDrink"] as? Bool) ?? false
        self.trackAvailableQuantity = (json["trackAvailableQuantity"] as? Bool) ?? false
        self.availableQuantity = (json["availableQuantity"] as? NSNumber)?.intValue ?? 0
        self.menuPosition = (json["menuPosition"] as? NSNumber)?.intValue ?? 0
        self.extras = ((json["extras"] as? [[String: Any]]) ?? []).map { Extra(json: $0) }
    }
}

struct MenuSection: Equatable, Identifiable {
    let id: String
    let name: String
    let menuItems: [MenuItem]

    init(id: String, name: String, menuItems: [MenuItem]) { self.id = id; self.name = name; self.menuItems = menuItems }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        let translations = (json["translations"] as? [[String: Any]]) ?? []
        self.name = translations.first(where: { ($0["language"] as? String) == "el" })
            .flatMap { $0["name"] as? String } ?? ""
        self.menuItems = ((json["menuItems"] as? [[String: Any]]) ?? []).map { MenuItem(json: $0) }
    }
}

struct DraftOrderEntry: Identifiable, Equatable {
    let id: UUID
    var menuItem: MenuItem
    var quantity: Int
    var family: Int
    var timing: Int
    var notes: String
    var weight: Int?
    var extras: [Extra]

    init(id: UUID = UUID(), menuItem: MenuItem, quantity: Int, family: Int, timing: Int, notes: String, weight: Int?, extras: [Extra]) {
        self.id = id; self.menuItem = menuItem; self.quantity = quantity; self.family = family
        self.timing = timing; self.notes = notes; self.weight = weight; self.extras = extras
    }
}

struct DraftOrder: Equatable {
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var notes: String
    var entries: [DraftOrderEntry]
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderModelsTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Domain/Models.swift ios/Tests/OrdersAppTests/CreateOrderModelsTests.swift ios/project.yml
git commit -m "feat(ios): add create-order domain models"
```

---

### Task 2: `CreateOrderService.fetchCreateOrderData()`

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift`
- Test: `ios/Tests/OrdersAppTests/CreateOrderServiceTests.swift`

**Interfaces:**
- Consumes: `GraphQLClient`, `TokenStore`, `AppConfig.graphQLPath`, `MenuSection`, `RestaurantTable`, `AppUser`, `stringId`.
- Produces:
  - `final class CreateOrderService { init(client: GraphQLClient, tokenStore: TokenStore) }`.
  - `struct CreateOrderService.CreateOrderData { let menuSections: [MenuSection]; let tables: [RestaurantTable]; let occupiedTableIds: Set<String>; let waiter: AppUser? }`.
  - `func fetchCreateOrderData() async throws -> CreateOrderData`.

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/CreateOrderServiceTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class CreateOrderServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetch_parses_all_roots_and_sends_token() async throws {
        var captured: URLRequest?
        let payload = #"""
        {"data":{
          "menuSections":[{"id":"1","translations":[{"name":"Ορεκτικά","language":"el"}],
            "menuItems":[{"id":"9","trackAvailableQuantity":false,"availableQuantity":0,"isDrink":false,"price":3.0,"priceUnit":"piece","menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"},{"name":"Salad","language":"en"}],"extras":[]}]}],
          "tables":[{"id":"2","name":"B2"},{"id":"3","name":"B3"}],
          "activeOrders":[{"id":"50","table":{"id":"3","name":"B3"}},{"id":"51","table":null}],
          "activeUser":{"id":"77","fullName":"Waiter One"}
        }}
        """#
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-ref")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let data = try await CreateOrderService(client: client, tokenStore: store).fetchCreateOrderData()
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-ref")
        XCTAssertEqual(data.menuSections.count, 1)
        XCTAssertEqual(data.menuSections[0].menuItems[0].nameEl, "Σαλάτα")
        XCTAssertEqual(data.tables.map(\.name), ["B2", "B3"])
        XCTAssertEqual(data.occupiedTableIds, ["3"])
        XCTAssertEqual(data.waiter?.fullName, "Waiter One")
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderServiceTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `CreateOrderService` undefined.

- [ ] **Step 3: Create the service with the combined query**

Create `ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift`:

```swift
import Foundation

final class CreateOrderService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    struct CreateOrderData {
        let menuSections: [MenuSection]
        let tables: [RestaurantTable]
        let occupiedTableIds: Set<String>
        let waiter: AppUser?
    }

    private static let referenceQuery = """
    {
      menuSections(menu: "Default") {
        id
        translations { name language }
        menuItems: activeMenuItems {
          id trackAvailableQuantity availableQuantity isDrink price priceUnit menuPosition
          translations { name language }
          extras: allExtras { id name price }
        }
      }
      tables { id name }
      activeOrders { id table { id name } }
      activeUser { id fullName }
    }
    """

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchCreateOrderData() async throws -> CreateOrderData {
        let token = tokenStore.read()
        let data = try await client.execute(path: AppConfig.graphQLPath, query: Self.referenceQuery, variables: nil, bearerToken: token)
        let sections = ((data["menuSections"] as? [[String: Any]]) ?? []).map { MenuSection(json: $0) }
        let tables = ((data["tables"] as? [[String: Any]]) ?? []).map { RestaurantTable(json: $0) }
        var occupied = Set<String>()
        for order in (data["activeOrders"] as? [[String: Any]]) ?? [] {
            if let table = order["table"] as? [String: Any] { occupied.insert(stringId(table["id"])) }
        }
        let waiter = (data["activeUser"] as? [String: Any]).map { AppUser(json: $0) }
        return CreateOrderData(menuSections: sections, tables: tables, occupiedTableIds: occupied, waiter: waiter)
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderServiceTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift ios/Tests/OrdersAppTests/CreateOrderServiceTests.swift ios/project.yml
git commit -m "feat(ios): add CreateOrderService.fetchCreateOrderData"
```

---

### Task 3: `CreateOrderService.createOrder(draft:)`

**Files:**
- Modify: `ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift`
- Test: `ios/Tests/OrdersAppTests/CreateOrderServiceTests.swift` (add a method)

**Interfaces:**
- Consumes: `DraftOrder`, `DraftOrderEntry`, `Extra`, `MenuItem`.
- Produces: `func createOrder(draft: DraftOrder) async throws -> String` (returns the created order's id). Builds the `input` variable per the Global Constraints shape and calls `mutation($input: Json!) { createOrder(input: $input) { id } }`.

- [ ] **Step 1: Write the failing test**

Add to `CreateOrderServiceTests`:

```swift
    func test_createOrder_posts_expected_input_and_returns_id() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in
            captured = req
            return (self.http(200), Data(#"{"data":{"createOrder":{"id":"99"}}}"#.utf8))
        }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())

        let salad = MenuItem(id: "5", nameEl: "Σαλάτα", nameEn: "Salad", price: 3.0, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 1, extras: [])
        let cheese = MenuItem(id: "8", nameEl: "Τυρί", nameEn: "Cheese", price: 10.0, priceUnit: "kg", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 2, extras: [])
        let saladEntry = DraftOrderEntry(menuItem: salad, quantity: 2, family: 1, timing: 1, notes: "χωρίς", weight: nil, extras: [Extra(id: "1", name: "Λάδι", price: 0.5)])
        let cheeseEntry = DraftOrderEntry(menuItem: cheese, quantity: 1, family: 2, timing: 3, notes: "", weight: 500, extras: [])
        let draft = DraftOrder(table: RestaurantTable(id: "2", name: "B2"), adults: 4, minors: 1, notes: "Όλα μαζί", entries: [saladEntry, cheeseEntry])

        let id = try await CreateOrderService(client: client, tokenStore: store).createOrder(draft: draft)
        XCTAssertEqual(id, "99")

        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        XCTAssertEqual((input["table"] as? [String: Any])?["id"] as? String, "2")
        XCTAssertEqual(input["adults"] as? Int, 4)
        XCTAssertEqual(input["minors"] as? Int, 1)
        XCTAssertEqual(input["notes"] as? String, "Όλα μαζί")
        XCTAssertTrue(input["reservationId"] is NSNull)
        let entries = try XCTUnwrap(input["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries.count, 2)
        XCTAssertEqual((entries[0]["menuItem"] as? [String: Any])?["id"] as? String, "5")
        XCTAssertEqual(entries[0]["quantity"] as? Int, 2)
        XCTAssertEqual(entries[0]["timing"] as? Int, 1)
        XCTAssertEqual(entries[0]["notes"] as? String, "χωρίς")
        XCTAssertTrue(entries[0]["weight"] is NSNull)
        let extras = try XCTUnwrap(entries[0]["orderEntryExtras"] as? [[String: Any]])
        XCTAssertEqual(extras[0]["name"] as? String, "Λάδι")
        XCTAssertEqual((extras[0]["price"] as? NSNumber)?.doubleValue, 0.5)
        XCTAssertEqual(entries[1]["weight"] as? Int, 500)
    }

    func test_createOrder_maps_graphql_error() async {
        MockURLProtocol.handler = { _ in (self.http(200), Data(#"{"errors":[{"message":"boom"}]}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let draft = DraftOrder(table: RestaurantTable(id: "2", name: "B2"), adults: 1, minors: 0, notes: "", entries: [])
        do {
            _ = try await CreateOrderService(client: client, tokenStore: store).createOrder(draft: draft)
            XCTFail("expected error")
        } catch let error as GraphQLError {
            XCTAssertEqual(error, .message("boom"))
        } catch { XCTFail("wrong error type") }
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderServiceTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `createOrder(draft:)` undefined.

- [ ] **Step 3: Add the `createOrder` method**

Add inside `CreateOrderService` (after `fetchCreateOrderData`):

```swift
    func createOrder(draft: DraftOrder) async throws -> String {
        let token = tokenStore.read()

        var orderEntries: [[String: Any]] = []
        for entry in draft.entries {
            var dict: [String: Any] = [
                "menuItem": ["id": entry.menuItem.id],
                "quantity": entry.quantity,
                "family": entry.family,
                "timing": entry.timing,
                "notes": entry.notes,
                "orderEntryExtras": entry.extras.map { ["name": $0.name, "price": $0.price] },
            ]
            if entry.menuItem.priceUnit == "kg" {
                dict["weight"] = entry.weight ?? 0
            } else {
                dict["weight"] = NSNull()
            }
            orderEntries.append(dict)
        }

        let input: [String: Any] = [
            "table": ["id": draft.table?.id ?? ""],
            "adults": draft.adults ?? 0,
            "minors": draft.minors ?? 0,
            "notes": draft.notes,
            "reservationId": NSNull(),
            "orderEntries": orderEntries,
        ]

        let mutation = "mutation($input: Json!) { createOrder(input: $input) { id } }"
        let data = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
        return stringId((data["createOrder"] as? [String: Any])?["id"])
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderServiceTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS (all CreateOrderServiceTests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift ios/Tests/OrdersAppTests/CreateOrderServiceTests.swift
git commit -m "feat(ios): add CreateOrderService.createOrder mutation"
```

---

### Task 4: `CreateOrderViewModel` — draft math & grouping

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift`
- Test: `ios/Tests/OrdersAppTests/CreateOrderViewModelTests.swift`

**Interfaces:**
- Consumes: `CreateOrderService`, `MenuItem`, `Extra`, `DraftOrder`, `DraftOrderEntry`, `RestaurantTable`, `AppUser`, `GraphQLError`.
- Produces (this task implements the non-network surface; `load`/`save` come in Task 5):
  - `enum CreateOrderLoadState: Equatable { case loading, loaded, failed(String) }`
  - `@Observable final class CreateOrderViewModel` with `init(service: CreateOrderService, onUnauthorized: @escaping () -> Void)` and stored vars: `loadState`, `menuSections: [MenuSection]`, `tables: [RestaurantTable]`, `occupiedTableIds: Set<String>`, `waiter: AppUser?`, `draft: DraftOrder`, `timing: Int`, `family: Int`, `isSaving: Bool`, `saveError: String?`, `didSave: Bool`.
  - Methods: `isTableOccupied(_:) -> Bool`, `addEntry(menuItem:timing:family:notes:extras:weight:)`, `incrementQuantity(_:)`, `decrementQuantity(_:)`, `deleteEntry(_:)`, `entryPrice(_:) -> Double`, `totalPrice: Double`, `orderHasManyFamilies: Bool`, `entries(forTiming:) -> [DraftOrderEntry]`.
  - `extension CreateOrderService: @unchecked Sendable {}` (declared in this file; needed by Task 5's actor hop).

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/CreateOrderViewModelTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class CreateOrderViewModelTests: XCTestCase {
    private func vm() -> CreateOrderViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let service = CreateOrderService(client: client, tokenStore: InMemoryTokenStore())
        return CreateOrderViewModel(service: service, onUnauthorized: {})
    }
    private func item(_ id: String, _ nameEn: String, price: Double = 5, unit: String = "piece", drink: Bool = false) -> MenuItem {
        MenuItem(id: id, nameEl: nameEn, nameEn: nameEn, price: price, priceUnit: unit, isDrink: drink, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }

    func test_addEntry_dedups_identical() {
        let m = vm()
        let salad = item("1", "Salad")
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.count, 1)
        XCTAssertEqual(m.draft.entries[0].quantity, 2)
    }

    func test_addEntry_distinct_family_creates_separate() {
        let m = vm()
        let salad = item("1", "Salad")
        m.addEntry(menuItem: salad, timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: salad, timing: 1, family: 2, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.count, 2)
    }

    func test_addEntry_orders_bread_food_drink() {
        let m = vm()
        m.addEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("d", "Cola", drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("b", "Bread"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.draft.entries.map(\.menuItem.id), ["b", "f", "d"])
        XCTAssertEqual(m.draft.entries[0].timing, 0) // bread forced
        XCTAssertEqual(m.draft.entries[2].timing, 6) // drink forced
    }

    func test_entryPrice_plain_and_extras_and_quantity() {
        let m = vm()
        let e = DraftOrderEntry(menuItem: item("1", "x", price: 4), quantity: 3, family: 1, timing: 1, notes: "", weight: nil, extras: [Extra(id: "1", name: "e", price: 0.5)])
        XCTAssertEqual(m.entryPrice(e), 13.5, accuracy: 0.001) // (4 + 0.5) * 3
    }

    func test_entryPrice_kg_under_and_over_1000() {
        let m = vm()
        let kg = item("1", "Cheese", price: 10, unit: "kg")
        let under = DraftOrderEntry(menuItem: kg, quantity: 1, family: 1, timing: 1, notes: "", weight: 500, extras: [])
        XCTAssertEqual(m.entryPrice(under), 5.0, accuracy: 0.001)
        let over = DraftOrderEntry(menuItem: kg, quantity: 1, family: 1, timing: 1, notes: "", weight: 1500, extras: [])
        XCTAssertEqual(m.entryPrice(over), 15.0, accuracy: 0.001)
    }

    func test_totalPrice_and_manyFamilies_and_filtering() {
        let m = vm()
        m.addEntry(menuItem: item("1", "Food", price: 4), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addEntry(menuItem: item("2", "Cola", price: 2, drink: true), timing: 1, family: 3, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.totalPrice, 6.0, accuracy: 0.001)
        XCTAssertTrue(m.orderHasManyFamilies)
        XCTAssertEqual(m.entries(forTiming: 2).map(\.menuItem.id), ["1"])
        XCTAssertEqual(m.entries(forTiming: 6).map(\.menuItem.id), ["2"])
    }

    func test_increment_decrement_delete() {
        let m = vm()
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        let e = m.draft.entries[0]
        m.incrementQuantity(e)
        XCTAssertEqual(m.draft.entries[0].quantity, 2)
        m.decrementQuantity(e)
        XCTAssertEqual(m.draft.entries[0].quantity, 1)
        m.decrementQuantity(e) // qty 1 -> removes
        XCTAssertTrue(m.draft.entries.isEmpty)
    }

    func test_isTableOccupied() {
        let m = vm()
        m.occupiedTableIds = ["3"]
        XCTAssertTrue(m.isTableOccupied(RestaurantTable(id: "3", name: "B3")))
        XCTAssertFalse(m.isTableOccupied(RestaurantTable(id: "2", name: "B2")))
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderViewModelTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `CreateOrderViewModel` undefined.

- [ ] **Step 3: Create the view model (math/grouping surface)**

Create `ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift`:

```swift
import Foundation
import Observation

// CreateOrderService holds only immutable deps (a GraphQLClient reference and a
// TokenStore), touched from this view model's calling context only. Mirrors the
// OrdersService opt-out so `load`/`save` can hop onto the concurrent executor.
extension CreateOrderService: @unchecked Sendable {}

enum CreateOrderLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class CreateOrderViewModel {
    private let service: CreateOrderService
    private let onUnauthorized: () -> Void

    var loadState: CreateOrderLoadState = .loading
    var menuSections: [MenuSection] = []
    var tables: [RestaurantTable] = []
    var occupiedTableIds: Set<String> = []
    var waiter: AppUser?

    var draft = DraftOrder(table: nil, adults: nil, minors: nil, notes: "", entries: [])
    var timing: Int = 1
    var family: Int = 1

    var isSaving = false
    var saveError: String?
    var didSave = false

    init(service: CreateOrderService, onUnauthorized: @escaping () -> Void) {
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    func isTableOccupied(_ table: RestaurantTable) -> Bool { occupiedTableIds.contains(table.id) }

    func addEntry(menuItem: MenuItem, timing: Int, family: Int, notes: String, extras: [Extra], weight: Int?) {
        let effectiveTiming: Int
        if menuItem.isBread { effectiveTiming = 0 }
        else if menuItem.isDrink { effectiveTiming = 6 }
        else { effectiveTiming = timing }

        if let idx = draft.entries.firstIndex(where: {
            $0.menuItem.id == menuItem.id && $0.family == family &&
            $0.timing == effectiveTiming && $0.notes == notes && $0.extras == extras
        }) {
            draft.entries[idx].quantity += 1
            return
        }

        let breadCount = draft.entries.filter { $0.menuItem.isBread }.count
        let foodCount = draft.entries.filter { !$0.menuItem.isBread && !$0.menuItem.isDrink }.count
        let drinkCount = draft.entries.filter { $0.menuItem.isDrink }.count

        let insertIndex: Int
        if menuItem.isBread { insertIndex = breadCount }
        else if menuItem.isDrink { insertIndex = breadCount + foodCount + drinkCount }
        else { insertIndex = breadCount + foodCount }

        draft.entries.insert(
            DraftOrderEntry(menuItem: menuItem, quantity: 1, family: family, timing: effectiveTiming, notes: notes, weight: weight, extras: extras),
            at: insertIndex
        )
    }

    func incrementQuantity(_ entry: DraftOrderEntry) {
        if let i = draft.entries.firstIndex(where: { $0.id == entry.id }) { draft.entries[i].quantity += 1 }
    }

    func decrementQuantity(_ entry: DraftOrderEntry) {
        guard let i = draft.entries.firstIndex(where: { $0.id == entry.id }) else { return }
        if draft.entries[i].quantity > 1 { draft.entries[i].quantity -= 1 }
        else { draft.entries.remove(at: i) }
    }

    func deleteEntry(_ entry: DraftOrderEntry) {
        draft.entries.removeAll { $0.id == entry.id }
    }

    func entryPrice(_ entry: DraftOrderEntry) -> Double {
        var price = entry.menuItem.price
        if entry.menuItem.priceUnit == "kg" {
            let weight = Double(entry.weight ?? 0)
            if weight < 1000 { price -= price * ((1000 - weight) / 1000) }
            else { price += price * ((weight - 1000) / 1000) }
        }
        for extra in entry.extras { price += extra.price }
        return ((price * Double(entry.quantity)) * 10).rounded() / 10
    }

    var totalPrice: Double {
        let sum = draft.entries.reduce(0.0) { $0 + entryPrice($1) }
        return (sum * 10).rounded() / 10
    }

    var orderHasManyFamilies: Bool { draft.entries.contains { $0.family != 1 } }

    func entries(forTiming timing: Int) -> [DraftOrderEntry] {
        draft.entries.filter { $0.timing == timing }
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderViewModelTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift ios/Tests/OrdersAppTests/CreateOrderViewModelTests.swift ios/project.yml
git commit -m "feat(ios): add CreateOrderViewModel draft math and grouping"
```

---

### Task 5: `CreateOrderViewModel.load()` and `save()`

**Files:**
- Modify: `ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift`
- Test: `ios/Tests/OrdersAppTests/CreateOrderViewModelTests.swift` (add methods)

**Interfaces:**
- Produces: `@MainActor func load() async`, `@MainActor func save() async`. `load` populates reference data and sets `loadState`; `save` guards (`!entries.isEmpty && !isSaving`), calls `service.createOrder`, sets `didSave` on success / `saveError` on failure, and calls `onUnauthorized()` on `GraphQLError.unauthorized` (both `load` and `save`).

- [ ] **Step 1: Write the failing test**

Add to `CreateOrderViewModelTests` (add a mutable-flag helper for the unauthorized callback):

```swift
    @MainActor
    func test_load_success_populates_and_sets_loaded() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"data":{"menuSections":[],"tables":[{"id":"2","name":"B2"}],"activeOrders":[],"activeUser":{"id":"1","fullName":"W"}}}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.load()
        XCTAssertEqual(m.loadState, .loaded)
        XCTAssertEqual(m.tables.map(\.name), ["B2"])
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_load_unauthorized_triggers_callback_and_failed() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 401, httpVersion: nil, headerFields: nil)!, Data("{}".utf8))
        }
        var loggedOut = false
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: { loggedOut = true })
        await m.load()
        XCTAssertTrue(loggedOut)
        if case .failed = m.loadState {} else { XCTFail("expected failed") }
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_success_sets_didSave() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"data":{"createOrder":{"id":"42"}}}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.draft.table = RestaurantTable(id: "2", name: "B2"); m.draft.adults = 2; m.draft.minors = 0
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        await m.save()
        XCTAssertTrue(m.didSave)
        XCTAssertNil(m.saveError)
        XCTAssertFalse(m.isSaving)
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_error_sets_saveError_and_preserves_draft() async {
        MockURLProtocol.handler = { _ in
            (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!,
             Data(#"{"errors":[{"message":"nope"}]}"#.utf8))
        }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.addEntry(menuItem: item("1", "Food"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        await m.save()
        XCTAssertFalse(m.didSave)
        XCTAssertEqual(m.saveError, "nope")
        XCTAssertEqual(m.draft.entries.count, 1)
        MockURLProtocol.handler = nil
    }

    @MainActor
    func test_save_noop_when_no_entries() async {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = CreateOrderViewModel(service: CreateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.save()
        XCTAssertFalse(m.didSave)
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderViewModelTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `load`/`save` undefined.

- [ ] **Step 3: Add `load()` and `save()`**

Add inside `CreateOrderViewModel`:

```swift
    @MainActor
    func load() async {
        loadState = .loading
        do {
            let data = try await service.fetchCreateOrderData()
            menuSections = data.menuSections
            tables = data.tables
            occupiedTableIds = data.occupiedTableIds
            waiter = data.waiter
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    @MainActor
    func save() async {
        guard !draft.entries.isEmpty, !isSaving else { return }
        isSaving = true
        saveError = nil
        do {
            _ = try await service.createOrder(draft: draft)
            didSave = true
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            saveError = error.errorDescription ?? "Σφάλμα αποθήκευσης."
        } catch {
            saveError = "Σφάλμα αποθήκευσης."
        }
        isSaving = false
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" -only-testing:OrdersAppTests/CreateOrderViewModelTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS (all CreateOrderViewModelTests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift ios/Tests/OrdersAppTests/CreateOrderViewModelTests.swift
git commit -m "feat(ios): add CreateOrderViewModel load and save"
```

---

### Task 6: `CreateOrderView` and subviews

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift`
- Test: build + full suite (SwiftUI views have no unit tests in this project, matching `LoginView`/`OrderListView`).

**Interfaces:**
- Consumes: `CreateOrderViewModel`, `MenuSection`, `MenuItem`, `Extra`, `RestaurantTable`, `DraftOrderEntry`.
- Produces: `struct CreateOrderView: View { init(model: CreateOrderViewModel, onFinished: @escaping () -> Void) }`. Calls `onFinished()` when the user cancels or after a successful save.

- [ ] **Step 1: Create the view file**

Create `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift`:

```swift
import SwiftUI

struct CreateOrderView: View {
    @State var model: CreateOrderViewModel
    let onFinished: () -> Void

    var body: some View {
        NavigationStack {
            Group {
                switch model.loadState {
                case .loading:
                    ProgressView()
                case .failed(let message):
                    VStack(spacing: 8) {
                        Text(message)
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }
                            .buttonStyle(.bordered)
                    }
                case .loaded:
                    content
                }
            }
            .navigationTitle("Νέα παραγγελία")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Άκυρο") { onFinished() }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button {
                        Task { await model.save() }
                    } label: {
                        if model.isSaving { ProgressView() } else { Text("Αποθήκευση").bold() }
                    }
                    .disabled(model.isSaving || model.draft.entries.isEmpty)
                }
            }
            .task { await model.load() }
            .onChange(of: model.didSave) { _, saved in if saved { onFinished() } }
            .alert("Σφάλμα", isPresented: Binding(get: { model.saveError != nil }, set: { if !$0 { model.saveError = nil } })) {
                Button("OK", role: .cancel) { model.saveError = nil }
            } message: { Text(model.saveError ?? "") }
        }
    }

    @ViewBuilder private var content: some View {
        if model.draft.table == nil {
            TablePickerView(model: model)
        } else if model.draft.adults == nil {
            CoversPickerView(title: "Ενήλικες", range: Array(1...25)) { model.draft.adults = $0 }
        } else if model.draft.minors == nil {
            CoversPickerView(title: "Aνήλικοι", range: Array(0...25)) { model.draft.minors = $0 }
        } else {
            OrderBuilderView(model: model)
        }
    }
}

private struct TablePickerView: View {
    @Bindable var model: CreateOrderViewModel
    private let columns = [GridItem(.adaptive(minimum: 100), spacing: 8)]

    var body: some View {
        ScrollView {
            Text("Τραπέζι").font(.headline).padding(.top)
            LazyVGrid(columns: columns, spacing: 8) {
                ForEach(model.tables) { table in
                    Button(table.name) { model.draft.table = table }
                        .buttonStyle(.bordered)
                        .frame(maxWidth: .infinity)
                        .disabled(model.isTableOccupied(table))
                }
            }.padding()
        }
    }
}

private struct CoversPickerView: View {
    let title: String
    let range: [Int]
    let onPick: (Int) -> Void
    private let columns = [GridItem(.adaptive(minimum: 70), spacing: 8)]

    var body: some View {
        ScrollView {
            Text(title).font(.headline).padding(.top)
            LazyVGrid(columns: columns, spacing: 8) {
                ForEach(range, id: \.self) { n in
                    Button("\(n)") { onPick(n) }
                        .buttonStyle(.bordered)
                        .frame(maxWidth: .infinity)
                }
            }.padding()
        }
    }
}

private struct OrderBuilderView: View {
    @Bindable var model: CreateOrderViewModel
    @State private var showSectionPicker = false
    @State private var optionsItem: MenuItem?
    @State private var editingEntry: DraftOrderEntry?
    @State private var showNotes = false

    var body: some View {
        VStack(spacing: 0) {
            breadcrumb
            List {
                ForEach(0...6, id: \.self) { bucket in
                    let entries = model.entries(forTiming: bucket)
                    if !entries.isEmpty {
                        Section {
                            ForEach(entries) { entry in
                                OrderEntryRow(model: model, entry: entry) { editingEntry = entry }
                            }
                        }
                    }
                }
            }
            .listStyle(.plain)
        }
        .safeAreaInset(edge: .top) {
            HStack {
                Button("Προσθήκη") { showSectionPicker = true }
                    .buttonStyle(.borderedProminent)
                Button("Σχόλια") { showNotes = true }
                    .buttonStyle(.bordered)
            }
            .padding(8)
            .frame(maxWidth: .infinity)
            .background(.bar)
        }
        .sheet(isPresented: $showSectionPicker) {
            MenuSectionPickerView(model: model, onPickItem: { item in
                showSectionPicker = false
                handlePick(item)
            })
        }
        .sheet(item: $optionsItem) { item in
            ItemOptionsView(model: model, menuItem: item) { optionsItem = nil }
        }
        .sheet(item: $editingEntry) { entry in
            EditEntryView(model: model, entry: entry) { editingEntry = nil }
        }
        .sheet(isPresented: $showNotes) {
            OrderNotesView(notes: $model.draft.notes) { showNotes = false }
        }
    }

    private func handlePick(_ item: MenuItem) {
        // kg items or items with extras need the options sheet; otherwise add directly.
        if item.priceUnit == "kg" || !item.extras.isEmpty {
            optionsItem = item
        } else {
            model.addEntry(menuItem: item, timing: model.timing, family: model.family, notes: "", extras: [], weight: nil)
        }
    }

    private var breadcrumb: some View {
        HStack {
            Button(model.draft.table?.name ?? "—") { model.draft.table = nil }
            Text("/")
            Button("\(model.draft.adults ?? 0)") { model.draft.adults = nil }
            Text("/")
            Button("\(model.draft.minors ?? 0)") { model.draft.minors = nil }
            Spacer()
            Text(String(format: "€%.1f", model.totalPrice)).bold()
        }
        .font(.subheadline)
        .padding(.horizontal)
        .padding(.vertical, 6)
    }
}

private struct OrderEntryRow: View {
    @Bindable var model: CreateOrderViewModel
    let entry: DraftOrderEntry
    let onTap: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Spacer()
                Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.secondary)
                Button { model.decrementQuantity(entry) } label: { Image(systemName: "minus") }
                    .buttonStyle(.bordered)
                Button { model.incrementQuantity(entry) } label: { Image(systemName: "plus") }
                    .buttonStyle(.bordered)
            }
            let hasWeight = (entry.weight ?? 0) > 0
            if hasWeight || model.orderHasManyFamilies {
                HStack(spacing: 4) {
                    if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                    if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
                }.foregroundStyle(.secondary)
            }
            if !entry.extras.isEmpty {
                Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary)
            }
            if !entry.notes.isEmpty {
                Text(entry.notes).font(.caption).foregroundStyle(.secondary)
            }
        }
        .contentShape(Rectangle())
        .onTapGesture(perform: onTap)
    }
}

private struct MenuSectionPickerView: View {
    @Bindable var model: CreateOrderViewModel
    let onPickItem: (MenuItem) -> Void
    @State private var activeSection: MenuSection?

    var body: some View {
        NavigationStack {
            List {
                if let section = activeSection {
                    ForEach(section.menuItems) { item in
                        Button {
                            onPickItem(item)
                        } label: {
                            HStack {
                                Text(item.nameEl)
                                if item.priceUnit == "kg" {
                                    Text(String(format: "(€%.2f/Kg)", item.price)).foregroundStyle(.secondary)
                                } else {
                                    Text(String(format: "(€%.2f)", item.price)).foregroundStyle(.secondary)
                                }
                                Spacer()
                                if item.trackAvailableQuantity && item.availableQuantity <= 7 {
                                    Text("\(item.availableQuantity)")
                                        .font(.caption).padding(.horizontal, 6).padding(.vertical, 2)
                                        .background(.red, in: Capsule()).foregroundStyle(.white)
                                }
                            }
                        }
                        .disabled(item.trackAvailableQuantity && item.availableQuantity == 0)
                    }
                } else {
                    ForEach(model.menuSections) { section in
                        Button(section.name) { activeSection = section }
                    }
                }
            }
            .navigationTitle(activeSection?.name ?? "Επιλογή κατηγορίας")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                if activeSection != nil {
                    ToolbarItem(placement: .topBarLeading) { Button("Πίσω") { activeSection = nil } }
                }
            }
        }
    }
}

private struct ItemOptionsView: View {
    @Bindable var model: CreateOrderViewModel
    let menuItem: MenuItem
    let onDone: () -> Void

    @State private var weightText = ""
    @State private var selectedExtras: [Extra] = []
    @State private var timing = 1
    @State private var family = 1
    @State private var notes = ""

    private var forcedTiming: Bool { menuItem.isBread || menuItem.isDrink }

    var body: some View {
        NavigationStack {
            Form {
                if menuItem.priceUnit == "kg" {
                    Section("Βάρος (γρ)") {
                        TextField("500", text: $weightText).keyboardType(.numberPad)
                    }
                }
                if !menuItem.extras.isEmpty {
                    Section("Επιλογές") {
                        ForEach(menuItem.extras) { extra in
                            Button {
                                toggle(extra)
                            } label: {
                                HStack {
                                    Image(systemName: selectedExtras.contains(extra) ? "checkmark.square" : "square")
                                    Text(extra.name)
                                    if extra.price != 0 { Text(String(format: "(€%.2f)", extra.price)).foregroundStyle(.secondary) }
                                }
                            }
                        }
                    }
                }
                if !forcedTiming {
                    Section("Χρόνος") {
                        Picker("Χρόνος", selection: $timing) { ForEach(1...5, id: \.self) { Text("\($0)") } }
                    }
                }
                Section("Οικογένεια") {
                    Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } }
                }
                Section("Σχόλια") {
                    TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4)
                }
            }
            .navigationTitle(menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Πίσω") { onDone() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        let weight = menuItem.priceUnit == "kg" ? Int(weightText) : nil
                        model.addEntry(menuItem: menuItem, timing: timing, family: family, notes: notes, extras: selectedExtras, weight: weight)
                        onDone()
                    }
                }
            }
            .onAppear { timing = model.timing; family = model.family }
        }
    }

    private func toggle(_ extra: Extra) {
        if let i = selectedExtras.firstIndex(of: extra) { selectedExtras.remove(at: i) }
        else { selectedExtras.append(extra) }
    }
}

private struct EditEntryView: View {
    @Bindable var model: CreateOrderViewModel
    let entry: DraftOrderEntry
    let onDone: () -> Void

    @State private var family = 1
    @State private var notes = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Οικογένεια") {
                    Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } }
                }
                Section("Σχόλια") {
                    TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4)
                }
                Section {
                    Button("Διαγραφή", role: .destructive) { model.deleteEntry(entry); onDone() }
                }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        if let i = model.draft.entries.firstIndex(where: { $0.id == entry.id }) {
                            model.draft.entries[i].family = family
                            model.draft.entries[i].notes = notes
                        }
                        onDone()
                    }
                }
            }
            .onAppear { family = entry.family; notes = entry.notes }
        }
    }
}

private struct OrderNotesView: View {
    @Binding var notes: String
    let onDone: () -> Void

    private let presets = ["!!!ΠΡΟΣΟΧΗ!!!", "Ότι βγαίνει πάει", "Όλα μαζί", "Πρώτα δεύτερα μαζί", "Κυρίως μαζί"]

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    ForEach(presets, id: \.self) { preset in
                        Button(preset) { notes = preset }
                    }
                }
                Section("Σχόλια") {
                    TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(3...6)
                }
            }
            .navigationTitle("Σχόλια")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) { Button("Κλείσιμο") { onDone() } }
            }
        }
    }
}
```

- [ ] **Step 2: Regenerate, build, and run the full suite**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" 2>&1 | grep -iE "error:|TEST SUCCEEDED|TEST FAILED|Executed" | tail -5`
Expected: build succeeds; `TEST SUCCEEDED`; all existing + new tests pass (no regressions).

- [ ] **Step 3: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift ios/project.yml
git commit -m "feat(ios): add CreateOrderView and order-building subviews"
```

---

### Task 7: Wire the create flow into the order list

**Files:**
- Modify: `ios/Sources/OrdersApp/App/OrdersAppApp.swift`
- Modify: `ios/Sources/OrdersApp/App/RootView.swift`
- Modify: `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`
- Test: build + full suite + manual smoke on the simulator.

**Interfaces:**
- Consumes: `CreateOrderViewModel`, `CreateOrderService`, existing `OrderListViewModel`, `AuthViewModel`.
- Produces: a `+` toolbar button on `OrderListView` that presents `CreateOrderView`; on finish, the sheet dismisses and the order list reloads.

- [ ] **Step 1: Add the factory in `OrdersAppApp.swift`**

In `ios/Sources/OrdersApp/App/OrdersAppApp.swift`, add a stored factory and build it in `init`, then pass it to `RootView`:

```swift
@main
struct OrdersAppApp: App {
    private let auth: AuthViewModel
    private let makeOrderListModel: () -> OrderListViewModel
    private let makeCreateOrderModel: () -> CreateOrderViewModel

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
        self.makeCreateOrderModel = {
            CreateOrderViewModel(
                service: CreateOrderService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
    }

    var body: some Scene {
        WindowGroup {
            RootView(auth: auth, makeOrderListModel: makeOrderListModel, makeCreateOrderModel: makeCreateOrderModel)
                .onAppear { auth.restore() }
        }
    }
}
```

- [ ] **Step 2: Thread the factory through `RootView.swift`**

Replace `ios/Sources/OrdersApp/App/RootView.swift` body with the factory passed down:

```swift
import SwiftUI

struct RootView: View {
    @Bindable var auth: AuthViewModel
    let makeOrderListModel: () -> OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel

    var body: some View {
        switch auth.state {
        case .authenticated:
            OrderListView(auth: auth, model: makeOrderListModel(), makeCreateOrderModel: makeCreateOrderModel)
        case .unauthenticated:
            LoginView(auth: auth)
        case .unknown, .loading:
            ProgressView()
        }
    }
}
```

- [ ] **Step 3: Add the `+` button and sheet to `OrderListView.swift`**

Modify `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`:

```swift
import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    @State private var creatingOrder = false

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
                ToolbarItem(placement: .topBarLeading) {
                    Button { creatingOrder = true } label: { Image(systemName: "plus") }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Έξοδος") { Task { await auth.logout() } }
                }
            }
            .task { await model.load() }
            .fullScreenCover(isPresented: $creatingOrder) {
                CreateOrderView(model: makeCreateOrderModel()) {
                    creatingOrder = false
                    Task { await model.load() }
                }
            }
        }
    }
}
```

- [ ] **Step 4: Regenerate, build, and run the full suite**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 17e" 2>&1 | grep -iE "error:|TEST SUCCEEDED|TEST FAILED|Executed" | tail -5`
Expected: build succeeds; `TEST SUCCEEDED`; all tests pass.

- [ ] **Step 5: Manual smoke test**

Boot the simulator app, log in, tap `+`, pick a table → adults → minors, add a menu item (and one with extras / a kg item), verify the total updates and timing grouping is correct, tap `Αποθήκευση`, and confirm the sheet dismisses and the new order appears in the list. (This exercises the real `/api/graph-ql` against the running DDEV backend.)

- [ ] **Step 6: Commit**

```bash
git add ios/Sources/OrdersApp/App/OrdersAppApp.swift ios/Sources/OrdersApp/App/RootView.swift ios/Sources/OrdersApp/Features/Orders/OrderListView.swift
git commit -m "feat(ios): wire create-order flow into the order list"
```

---

## Notes for the executor

- After every task that adds a new `.swift` file, run `xcodegen generate` before `xcodebuild` (XcodeGen picks up files only on regeneration). Commit `ios/project.yml` only if it actually changed.
- `project.yml` already pins `SWIFT_VERSION: "6.0"`; keep concurrency annotations (`@MainActor`, `@unchecked Sendable`) as written — they mirror the existing `OrdersService`/`OrderListViewModel`.
- Simulator name (`iPhone 17e`) matches what the suite last ran on; if that device is missing, substitute an available iOS 17+ simulator from `xcrun simctl list devices`.
- Do NOT touch the web orders app, its routes, or the backend. All reads/writes go through `/api/graph-ql`.
```
