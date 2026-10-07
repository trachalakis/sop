# iOS Update-Order Slice Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a native iOS "update an existing open order" screen that faithfully replicates the web orders-app `update_order` page (add items, cancel/discount/transfer existing entries), reusing the existing token-guarded GraphQL API.

**Architecture:** `UpdateOrderView` (SwiftUI) → `UpdateOrderViewModel` (`@Observable`) → `UpdateOrderService` → existing `GraphQLClient` → `/api/graph-ql`. One combined query loads the order + reference data; edits batch into one `updateOrder` mutation; transfer persists immediately via `transferOrderEntry`. The create-order item-composition subviews are extracted into shared, VM-agnostic views used by both screens. The web app and backend are untouched.

**Tech Stack:** Swift 6.0, SwiftUI, iOS 17, XcodeGen, URLSession, XCTest + `MockURLProtocol`.

**Spec:** `docs/superpowers/specs/2026-10-07-ios-update-order-design.md`

## Global Constraints

- Swift language version `6.0` (strict concurrency). Async VM methods marked `@MainActor`; services get `extension X: @unchecked Sendable {}` (immutable stored deps), matching `OrdersService`/`CreateOrderService`.
- iOS deployment target `17.0`.
- All network through the existing `GraphQLClient` against `AppConfig.graphQLPath` (`/api/graph-ql`) with the bearer token from `TokenStore.read()`. No new endpoints/primitives.
- Numbers parsed via `NSNumber`; ids via `stringId(_:)`.
- Greek UI strings matching the web (`Αποθήκευση`, `Τραπέζι`, `Ενήλικες`, `Aνήλικοι`, `Σχόλια`, `Χρόνος`, `Οικογένεια`, `Προσθήκη`, `Επιλογές`, `Έκπτωση`, `Μάγαζι`, `Μεταφορά`, `Λόγος ακύρωσης`, `Πίσω`, `Ok`, `Κλείσιμο`, `Άκυρο`, `Διαγραφή`, `Δοκιμάστε ξανά`).
- `updateOrder` input shape (exact): `{ order:{ id, table:{id}, adults:Int, minors:Int, orderEntryGroups:[{orderEntries:[{id, quantity:Int, discount:Double, discountReason:String|null, orderEntryCancellations:[{cancellationReason}] (only id==nil ones)}]}] }, newOrderEntryGroup:{ notes:String, orderEntries:[{menuItem:{id}, quantity:Int, discount:Int, family:Int, timing:Int, notes:String, weight:Int|null, orderEntryExtras:[{name,price}]}] } }`. Do NOT send `order.notes`.
- `transferOrderEntry` input: `{ orderEntryId, targetOrderId }`.
- Price (per entry, rounded 1 dp): `if quantity<=0 → 0`; base = `menuItemPrice` (saved) or `menuItem.price` (new); if `weight!=nil && weight>0`: `weight<1000 → base -= base*((1000-weight)/1000)` else `base += base*((weight-1000)/1000)`; `+= Σ extra.price`; `round(base*quantity - discount, 1)`.
- Timing buckets: `0`=bread, `1..5`=food, `6`=drinks. `isBread` = item `en` name == `"Bread"`; `isDrink` = server field. Bread→0, drink→6 on add/clone.
- The web app, its routes, and the backend are not modified.

**Build/test commands** (from repo root). After adding/removing Swift files, regenerate the Xcode project first:

```bash
cd ios && xcodegen generate
xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" 2>&1 | grep -iE "Executed [0-9]+ test|TEST SUCCEEDED|TEST FAILED|BUILD FAILED|error:|unsigned" | tail -6
```

Single test class: append `-only-testing:OrdersAppTests/<ClassName>`.

**KNOWN FLAKE:** after `xcodegen generate`, `xcodebuild test` may fail with *"The bundle OrdersAppTests couldn't be loaded … Trying to load an unsigned library"* — NOT a code failure. Fix: `rm -rf ~/Library/Developer/Xcode/DerivedData/OrdersApp-*` then re-run.

Baseline suite before this plan: **41 tests passing**.

---

### Task 1: Extract shared composer views (refactor create, no behavior change)

Extract the VM-agnostic item-composition subviews from `CreateOrderView.swift` into a shared file so the update screen can reuse them. Create's behavior is unchanged; it's rewired to pass data/closures instead of its view model.

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/OrderComposerViews.swift`
- Modify: `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift`
- Test: none new (verified by build + full suite; create has no view unit tests).

**Interfaces:**
- Produces (all `internal`):
  - `TablePickerView(title: String = "Τραπέζι", tables: [RestaurantTable], isOccupied: @escaping (RestaurantTable) -> Bool, onPick: @escaping (RestaurantTable) -> Void)`
  - `CoversPickerView(title: String, range: [Int], onPick: @escaping (Int) -> Void)`
  - `MenuSectionPickerView(menuSections: [MenuSection], onPickItem: @escaping (MenuItem) -> Void, onOptionsItem: @escaping (MenuItem) -> Void)`
  - `ItemOptionsView(menuItem: MenuItem, defaultTiming: Int, defaultFamily: Int, onAdd: @escaping (Int?, [Extra], Int, Int, String) -> Void, onCancel: @escaping () -> Void)` — preserves the kg-weight `okDisabled` guard.
  - `OrderNotesView(notes: Binding<String>, onDone: @escaping () -> Void)`

- [ ] **Step 1: Create the shared file**

Create `ios/Sources/OrdersApp/Features/Orders/OrderComposerViews.swift`:

```swift
import SwiftUI

struct TablePickerView: View {
    var title: String = "Τραπέζι"
    let tables: [RestaurantTable]
    let isOccupied: (RestaurantTable) -> Bool
    let onPick: (RestaurantTable) -> Void
    private let columns = [GridItem(.adaptive(minimum: 100), spacing: 8)]

    var body: some View {
        ScrollView {
            Text(title).font(.headline).padding(.top)
            LazyVGrid(columns: columns, spacing: 8) {
                ForEach(tables, id: \.id) { table in
                    Button(table.name) { onPick(table) }
                        .buttonStyle(.bordered)
                        .frame(maxWidth: .infinity)
                        .disabled(isOccupied(table))
                }
            }.padding()
        }
    }
}

struct CoversPickerView: View {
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

struct MenuSectionPickerView: View {
    let menuSections: [MenuSection]
    let onPickItem: (MenuItem) -> Void
    let onOptionsItem: (MenuItem) -> Void
    @State private var activeSection: MenuSection?

    var body: some View {
        NavigationStack {
            List {
                if let section = activeSection {
                    ForEach(section.menuItems) { item in
                        HStack {
                            Button { onPickItem(item) } label: {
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
                            Spacer()
                            Button { onOptionsItem(item) } label: { Image(systemName: "ellipsis") }
                                .buttonStyle(.borderless)
                                .disabled(item.trackAvailableQuantity && item.availableQuantity == 0)
                        }
                    }
                } else {
                    ForEach(menuSections) { section in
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

struct ItemOptionsView: View {
    let menuItem: MenuItem
    let defaultTiming: Int
    let defaultFamily: Int
    let onAdd: (_ weight: Int?, _ extras: [Extra], _ timing: Int, _ family: Int, _ notes: String) -> Void
    let onCancel: () -> Void

    @State private var weightText = ""
    @State private var selectedExtras: [Extra] = []
    @State private var timing = 1
    @State private var family = 1
    @State private var notes = ""

    private var forcedTiming: Bool { menuItem.isBread || menuItem.isDrink }
    private var okDisabled: Bool { menuItem.priceUnit == "kg" && (Int(weightText) ?? 0) <= 0 }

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
                            Button { toggle(extra) } label: {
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
                ToolbarItem(placement: .topBarLeading) { Button("Πίσω") { onCancel() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        let weight = menuItem.priceUnit == "kg" ? Int(weightText) : nil
                        onAdd(weight, selectedExtras, timing, family, notes)
                    }
                    .disabled(okDisabled)
                }
            }
            .onAppear { timing = defaultTiming; family = defaultFamily }
        }
    }

    private func toggle(_ extra: Extra) {
        if let i = selectedExtras.firstIndex(of: extra) { selectedExtras.remove(at: i) }
        else { selectedExtras.append(extra) }
    }
}

struct OrderNotesView: View {
    @Binding var notes: String
    let onDone: () -> Void
    private let presets = ["!!!ΠΡΟΣΟΧΗ!!!", "Ότι βγαίνει πάει", "Όλα μαζί", "Πρώτα δεύτερα μαζί", "Κυρίως μαζί"]

    var body: some View {
        NavigationStack {
            Form {
                Section { ForEach(presets, id: \.self) { preset in Button(preset) { notes = preset } } }
                Section("Σχόλια") { TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(3...6) }
            }
            .navigationTitle("Σχόλια")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .topBarTrailing) { Button("Κλείσιμο") { onDone() } } }
        }
    }
}
```

- [ ] **Step 2: Remove the extracted structs from `CreateOrderView.swift` and rewire**

In `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift`, DELETE the five now-duplicated `private struct` definitions: `TablePickerView`, `CoversPickerView`, `MenuSectionPickerView`, `ItemOptionsView`, `OrderNotesView`. KEEP `CreateOrderView`, `OrderBuilderView`, `OrderEntryRow`, `EditEntryView`.

Replace the `content` computed property's body with data/closure-driven calls:

```swift
    @ViewBuilder private var content: some View {
        if model.draft.table == nil {
            TablePickerView(tables: model.tables, isOccupied: { model.isTableOccupied($0) }, onPick: { model.draft.table = $0 })
        } else if model.draft.adults == nil {
            CoversPickerView(title: "Ενήλικες", range: Array(1...25)) { model.draft.adults = $0 }
        } else if model.draft.minors == nil {
            CoversPickerView(title: "Aνήλικοι", range: Array(0...25)) { model.draft.minors = $0 }
        } else {
            OrderBuilderView(model: model)
        }
    }
```

Replace `OrderBuilderView`'s four `.sheet` modifiers with:

```swift
        .sheet(isPresented: $showSectionPicker) {
            MenuSectionPickerView(menuSections: model.menuSections,
                onPickItem: { item in showSectionPicker = false; handlePick(item) },
                onOptionsItem: { item in showSectionPicker = false; optionsItem = item })
        }
        .sheet(item: $optionsItem) { item in
            ItemOptionsView(menuItem: item, defaultTiming: model.timing, defaultFamily: model.family,
                onAdd: { weight, extras, timing, family, notes in
                    model.addEntry(menuItem: item, timing: timing, family: family, notes: notes, extras: extras, weight: weight)
                    optionsItem = nil
                },
                onCancel: { optionsItem = nil })
        }
        .sheet(item: $editingEntry) { entry in
            EditEntryView(model: model, entry: entry) { editingEntry = nil }
        }
        .sheet(isPresented: $showNotes) {
            OrderNotesView(notes: $model.draft.notes) { showNotes = false }
        }
```

(`OrderEntryRow` and `EditEntryView` remain unchanged, still referencing `model`.)

- [ ] **Step 3: Regenerate, build, and run the full suite**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" 2>&1 | grep -iE "error:|TEST SUCCEEDED|TEST FAILED|Executed" | tail -5`
Expected: build succeeds; `TEST SUCCEEDED`; **41 tests, 0 failures** (create behavior unchanged). Clean DerivedData if the unsigned-bundle flake appears.

- [ ] **Step 4: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/OrderComposerViews.swift ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift ios/project.yml
git commit -m "refactor(ios): extract shared order-composer views from create screen"
```

---

### Task 2: Loaded-order domain models + DraftOrderEntry.discount

**Files:**
- Modify: `ios/Sources/OrdersApp/Domain/Models.swift`
- Test: `ios/Tests/OrdersAppTests/UpdateOrderModelsTests.swift`

**Interfaces:**
- Consumes: `MenuItem`, `Extra`, `RestaurantTable`, `stringId`.
- Produces:
  - `struct EntryCancellation: Equatable { var id: String?; var createdAt: String?; var cancellationReason: String }` with `init(id:createdAt:cancellationReason:)` and `init(json:)`.
  - `struct LoadedOrderEntry: Identifiable, Equatable { let id: String; let menuItem: MenuItem; let menuItemPrice: Double; var quantity: Int; var discount: Double; var discountReason: String?; let timing: Int; let family: Int; let notes: String; let weight: Int?; let extras: [Extra]; var cancellations: [EntryCancellation] }` with memberwise + `init(json:)`.
  - `struct LoadedEntryGroup: Identifiable, Equatable { let id: String; let createdAt: String; let notes: String; var entries: [LoadedOrderEntry] }` with memberwise + `init(json:)`.
  - `struct OrderDetail: Equatable { let id: String; var table: RestaurantTable?; var adults: Int?; var minors: Int?; var groups: [LoadedEntryGroup] }` with memberwise + `init(json:)`.
  - `DraftOrderEntry` gains `var discount: Double`, added as a trailing defaulted init parameter `discount: Double = 0` (existing create call sites keep compiling).

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/UpdateOrderModelsTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class UpdateOrderModelsTests: XCTestCase {
    private let entryJson: [String: Any] = [
        "id": "100",
        "menuItemPrice": 10.0,
        "quantity": 2,
        "discount": 1.5,
        "discountReason": "ON_THE_HOUSE",
        "timing": 3,
        "family": 2,
        "notes": "χωρίς",
        "weight": 500,
        "menuItem": [
            "id": "8", "price": 10.0, "priceUnit": "kg", "isDrink": false,
            "trackAvailableQuantity": false, "availableQuantity": 0, "menuPosition": 1,
            "translations": [["name": "Τυρί", "language": "el"], ["name": "Cheese", "language": "en"]],
            "extras": [],
        ],
        "orderEntryExtras": [["name": "Λάδι", "price": 0.5]],
        "orderEntryCancellations": [["id": "9", "createdAt": "2026-10-07 12:00:00", "cancellationReason": "λάθος"]],
    ]

    func test_loadedOrderEntry_parses() {
        let e = LoadedOrderEntry(json: entryJson)
        XCTAssertEqual(e.id, "100")
        XCTAssertEqual(e.menuItem.nameEl, "Τυρί")
        XCTAssertEqual(e.menuItemPrice, 10.0, accuracy: 0.001)
        XCTAssertEqual(e.quantity, 2)
        XCTAssertEqual(e.discount, 1.5, accuracy: 0.001)
        XCTAssertEqual(e.discountReason, "ON_THE_HOUSE")
        XCTAssertEqual(e.timing, 3)
        XCTAssertEqual(e.family, 2)
        XCTAssertEqual(e.weight, 500)
        XCTAssertEqual(e.extras, [Extra(id: "", name: "Λάδι", price: 0.5)])
        XCTAssertEqual(e.cancellations.count, 1)
        XCTAssertEqual(e.cancellations[0].id, "9")
        XCTAssertEqual(e.cancellations[0].cancellationReason, "λάθος")
    }

    func test_orderDetail_parses_groups_and_header() {
        let json: [String: Any] = [
            "id": "50",
            "table": ["id": "2", "name": "B2"],
            "adults": 4, "minors": 1, "status": "OPEN",
            "orderEntryGroups": [[
                "id": "70", "createdAt": "2026-10-07 11:00:00", "notes": "Όλα μαζί",
                "orderEntries": [entryJson],
            ]],
        ]
        let o = OrderDetail(json: json)
        XCTAssertEqual(o.id, "50")
        XCTAssertEqual(o.table?.name, "B2")
        XCTAssertEqual(o.adults, 4)
        XCTAssertEqual(o.minors, 1)
        XCTAssertEqual(o.groups.count, 1)
        XCTAssertEqual(o.groups[0].notes, "Όλα μαζί")
        XCTAssertEqual(o.groups[0].entries.count, 1)
    }

    func test_newCancellation_has_nil_id() {
        let c = EntryCancellation(cancellationReason: "test")
        XCTAssertNil(c.id)
        XCTAssertEqual(c.cancellationReason, "test")
    }

    func test_draftOrderEntry_discount_defaults_zero() {
        let item = MenuItem(id: "1", nameEl: "x", nameEn: "x", price: 1, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
        let e = DraftOrderEntry(menuItem: item, quantity: 1, family: 1, timing: 1, notes: "", weight: nil, extras: [])
        XCTAssertEqual(e.discount, 0, accuracy: 0.001)
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderModelsTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — the new types / `discount` are undefined.

- [ ] **Step 3: Add the models to `Models.swift`**

Append to `ios/Sources/OrdersApp/Domain/Models.swift`:

```swift
struct EntryCancellation: Equatable {
    var id: String?
    var createdAt: String?
    var cancellationReason: String

    init(id: String? = nil, createdAt: String? = nil, cancellationReason: String) {
        self.id = id; self.createdAt = createdAt; self.cancellationReason = cancellationReason
    }

    init(json: [String: Any]) {
        if let raw = json["id"], !(raw is NSNull) { self.id = stringId(raw) } else { self.id = nil }
        self.createdAt = json["createdAt"] as? String
        self.cancellationReason = (json["cancellationReason"] as? String) ?? ""
    }
}

struct LoadedOrderEntry: Identifiable, Equatable {
    let id: String
    let menuItem: MenuItem
    let menuItemPrice: Double
    var quantity: Int
    var discount: Double
    var discountReason: String?
    let timing: Int
    let family: Int
    let notes: String
    let weight: Int?
    let extras: [Extra]
    var cancellations: [EntryCancellation]

    init(id: String, menuItem: MenuItem, menuItemPrice: Double, quantity: Int, discount: Double, discountReason: String?, timing: Int, family: Int, notes: String, weight: Int?, extras: [Extra], cancellations: [EntryCancellation]) {
        self.id = id; self.menuItem = menuItem; self.menuItemPrice = menuItemPrice; self.quantity = quantity
        self.discount = discount; self.discountReason = discountReason; self.timing = timing; self.family = family
        self.notes = notes; self.weight = weight; self.extras = extras; self.cancellations = cancellations
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.menuItem = MenuItem(json: (json["menuItem"] as? [String: Any]) ?? [:])
        self.menuItemPrice = (json["menuItemPrice"] as? NSNumber)?.doubleValue ?? 0
        self.quantity = (json["quantity"] as? NSNumber)?.intValue ?? 0
        self.discount = (json["discount"] as? NSNumber)?.doubleValue ?? 0
        self.discountReason = json["discountReason"] as? String
        self.timing = (json["timing"] as? NSNumber)?.intValue ?? 0
        self.family = (json["family"] as? NSNumber)?.intValue ?? 1
        self.notes = (json["notes"] as? String) ?? ""
        if let w = json["weight"] as? NSNumber { self.weight = w.intValue } else { self.weight = nil }
        self.extras = ((json["orderEntryExtras"] as? [[String: Any]]) ?? []).map { Extra(json: $0) }
        self.cancellations = ((json["orderEntryCancellations"] as? [[String: Any]]) ?? []).map { EntryCancellation(json: $0) }
    }
}

struct LoadedEntryGroup: Identifiable, Equatable {
    let id: String
    let createdAt: String
    let notes: String
    var entries: [LoadedOrderEntry]

    init(id: String, createdAt: String, notes: String, entries: [LoadedOrderEntry]) {
        self.id = id; self.createdAt = createdAt; self.notes = notes; self.entries = entries
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.createdAt = (json["createdAt"] as? String) ?? ""
        self.notes = (json["notes"] as? String) ?? ""
        self.entries = ((json["orderEntries"] as? [[String: Any]]) ?? []).map { LoadedOrderEntry(json: $0) }
    }
}

struct OrderDetail: Equatable {
    let id: String
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var groups: [LoadedEntryGroup]

    init(id: String, table: RestaurantTable?, adults: Int?, minors: Int?, groups: [LoadedEntryGroup]) {
        self.id = id; self.table = table; self.adults = adults; self.minors = minors; self.groups = groups
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        if let t = json["table"] as? [String: Any] { self.table = RestaurantTable(json: t) } else { self.table = nil }
        self.adults = (json["adults"] as? NSNumber)?.intValue
        self.minors = (json["minors"] as? NSNumber)?.intValue
        self.groups = ((json["orderEntryGroups"] as? [[String: Any]]) ?? []).map { LoadedEntryGroup(json: $0) }
    }
}
```

Then, in the existing `DraftOrderEntry` struct, add the `discount` stored property and extend its init with a trailing defaulted parameter. Change the property block to include:

```swift
    var discount: Double
```

and change the initializer signature/body to:

```swift
    init(id: UUID = UUID(), menuItem: MenuItem, quantity: Int, family: Int, timing: Int, notes: String, weight: Int?, extras: [Extra], discount: Double = 0) {
        self.id = id; self.menuItem = menuItem; self.quantity = quantity; self.family = family
        self.timing = timing; self.notes = notes; self.weight = weight; self.extras = extras; self.discount = discount
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderModelsTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS. Also run the full suite once to confirm the `DraftOrderEntry` change didn't break create: `xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -2` → all pass.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Domain/Models.swift ios/Tests/OrdersAppTests/UpdateOrderModelsTests.swift ios/project.yml
git commit -m "feat(ios): add loaded-order domain models and draft entry discount"
```

---

### Task 3: `UpdateOrderService.fetchOrder`

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift`
- Test: `ios/Tests/OrdersAppTests/UpdateOrderServiceTests.swift`

**Interfaces:**
- Consumes: `GraphQLClient`, `TokenStore`, `AppConfig.graphQLPath`, `OrderDetail`, `MenuSection`, `RestaurantTable`, `OrderSummary`, `AppUser`, `GraphQLError`, `stringId`.
- Produces:
  - `final class UpdateOrderService { init(client: GraphQLClient, tokenStore: TokenStore) }`.
  - `struct UpdateOrderService.UpdateOrderData { let order: OrderDetail; let menuSections: [MenuSection]; let tables: [RestaurantTable]; let occupiedTableIds: Set<String>; let activeOrders: [OrderSummary]; let waiter: AppUser? }`.
  - `func fetchOrder(id: String) async throws -> UpdateOrderData` (throws `GraphQLError.message` if the order's `status != "OPEN"`, `.malformed` if no order).

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/UpdateOrderServiceTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class UpdateOrderServiceTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func http(_ code: Int) -> HTTPURLResponse {
        HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: code, httpVersion: nil, headerFields: nil)!
    }

    func test_fetchOrder_parses_roots_and_sends_token() async throws {
        let payload = #"""
        {"data":{
          "order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":4,"minors":1,
            "orderEntryGroups":[{"id":"70","createdAt":"2026-10-07 11:00:00","notes":"",
              "orderEntries":[{"id":"100","menuItemPrice":5.0,"quantity":2,"discount":0,"discountReason":null,"timing":1,"family":1,"notes":"","weight":null,
                "menuItem":{"id":"9","price":5.0,"priceUnit":"piece","isDrink":false,"trackAvailableQuantity":false,"availableQuantity":0,"menuPosition":1,"translations":[{"name":"Σαλάτα","language":"el"},{"name":"Salad","language":"en"}],"extras":[]},
                "orderEntryExtras":[],"orderEntryCancellations":[]}]}]},
          "menuSections":[{"id":"1","translations":[{"name":"Ορεκτικά","language":"el"}],"menuItems":[]}],
          "tables":[{"id":"2","name":"B2"},{"id":"3","name":"B3"}],
          "activeOrders":[{"id":"50","table":{"id":"2","name":"B2"}},{"id":"51","table":{"id":"3","name":"B3"}}],
          "activeUser":{"id":"77","fullName":"W"}
        }}
        """#
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T-upd")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let data = try await UpdateOrderService(client: client, tokenStore: store).fetchOrder(id: "50")
        XCTAssertEqual(captured?.value(forHTTPHeaderField: "Authorization"), "Bearer T-upd")
        XCTAssertEqual(data.order.id, "50")
        XCTAssertEqual(data.order.groups[0].entries[0].menuItem.nameEl, "Σαλάτα")
        XCTAssertEqual(data.menuSections.count, 1)
        XCTAssertEqual(data.tables.map(\.name), ["B2", "B3"])
        XCTAssertEqual(data.occupiedTableIds, ["2", "3"])
        XCTAssertEqual(data.activeOrders.count, 2)
        XCTAssertEqual(data.waiter?.fullName, "W")
    }

    func test_fetchOrder_rejects_non_open() async {
        let payload = #"{"data":{"order":{"id":"50","status":"PAID","orderEntryGroups":[]},"menuSections":[],"tables":[],"activeOrders":[],"activeUser":null}}"#
        MockURLProtocol.handler = { _ in (self.http(200), Data(payload.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        do {
            _ = try await UpdateOrderService(client: client, tokenStore: store).fetchOrder(id: "50")
            XCTFail("expected error")
        } catch let error as GraphQLError {
            if case .message = error {} else { XCTFail("expected .message") }
        } catch { XCTFail("wrong error type") }
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderServiceTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `UpdateOrderService` undefined.

- [ ] **Step 3: Create the service**

Create `ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift`:

```swift
import Foundation

final class UpdateOrderService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore

    struct UpdateOrderData {
        let order: OrderDetail
        let menuSections: [MenuSection]
        let tables: [RestaurantTable]
        let occupiedTableIds: Set<String>
        let activeOrders: [OrderSummary]
        let waiter: AppUser?
    }

    init(client: GraphQLClient, tokenStore: TokenStore) {
        self.client = client
        self.tokenStore = tokenStore
    }

    func fetchOrder(id: String) async throws -> UpdateOrderData {
        let token = tokenStore.read()
        let query = """
        {
          order(id: \(id)) {
            id status
            table { id name }
            adults minors
            orderEntryGroups {
              id createdAt notes
              orderEntries {
                id discount discountReason timing family quantity notes menuItemPrice weight
                menuItem {
                  id price priceUnit isDrink trackAvailableQuantity availableQuantity menuPosition
                  translations { name language }
                  extras: allExtras { id name price }
                }
                orderEntryExtras { name price }
                orderEntryCancellations { id createdAt cancellationReason }
              }
            }
          }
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
        let data = try await client.execute(path: AppConfig.graphQLPath, query: query, variables: nil, bearerToken: token)
        guard let orderJson = data["order"] as? [String: Any] else { throw GraphQLError.malformed }
        if (orderJson["status"] as? String) != "OPEN" { throw GraphQLError.message("Η παραγγελία δεν είναι ανοιχτή.") }
        let order = OrderDetail(json: orderJson)
        let sections = ((data["menuSections"] as? [[String: Any]]) ?? []).map { MenuSection(json: $0) }
        let tables = ((data["tables"] as? [[String: Any]]) ?? []).map { RestaurantTable(json: $0) }
        let activeRaw = (data["activeOrders"] as? [[String: Any]]) ?? []
        var occupied = Set<String>()
        for o in activeRaw { if let t = o["table"] as? [String: Any] { occupied.insert(stringId(t["id"])) } }
        let activeOrders = activeRaw.map { OrderSummary(json: $0) }
        let waiter = (data["activeUser"] as? [String: Any]).map { AppUser(json: $0) }
        return UpdateOrderData(order: order, menuSections: sections, tables: tables, occupiedTableIds: occupied, activeOrders: activeOrders, waiter: waiter)
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderServiceTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift ios/Tests/OrdersAppTests/UpdateOrderServiceTests.swift ios/project.yml
git commit -m "feat(ios): add UpdateOrderService.fetchOrder"
```

---

### Task 4: `UpdateOrderService.updateOrder` + `transferOrderEntry`

**Files:**
- Modify: `ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift`
- Test: `ios/Tests/OrdersAppTests/UpdateOrderServiceTests.swift` (add methods)

**Interfaces:**
- Consumes: `OrderDetail`, `LoadedOrderEntry`, `EntryCancellation`, `DraftOrderEntry`, `Extra`.
- Produces:
  - `func updateOrder(order: OrderDetail, newGroupNotes: String, newEntries: [DraftOrderEntry]) async throws -> String`
  - `func transferOrderEntry(entryId: String, targetOrderId: String) async throws`

- [ ] **Step 1: Write the failing test**

Add to `UpdateOrderServiceTests`:

```swift
    private func kgItem() -> MenuItem {
        MenuItem(id: "8", nameEl: "Τυρί", nameEn: "Cheese", price: 10, priceUnit: "kg", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func pieceItem() -> MenuItem {
        MenuItem(id: "5", nameEl: "Σαλάτα", nameEn: "Salad", price: 3, priceUnit: "piece", isDrink: false, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }

    func test_updateOrder_serializes_expected_input_and_returns_id() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"updateOrder":{"id":"50"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())

        let existing = LoadedOrderEntry(id: "100", menuItem: pieceItem(), menuItemPrice: 3, quantity: 1, discount: 2.0, discountReason: "ON_THE_HOUSE", timing: 1, family: 1, notes: "", weight: nil, extras: [], cancellations: [EntryCancellation(id: "9", createdAt: "x", cancellationReason: "old"), EntryCancellation(cancellationReason: "νεα")])
        let plainExisting = LoadedOrderEntry(id: "101", menuItem: pieceItem(), menuItemPrice: 3, quantity: 2, discount: 0, discountReason: nil, timing: 1, family: 1, notes: "", weight: nil, extras: [], cancellations: [])
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [existing, plainExisting])
        let order = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 4, minors: 1, groups: [group])
        let newEntry = DraftOrderEntry(menuItem: kgItem(), quantity: 1, family: 2, timing: 3, notes: "νέο", weight: 500, extras: [Extra(id: "1", name: "Λάδι", price: 0.5)], discount: 1)

        let id = try await UpdateOrderService(client: client, tokenStore: store).updateOrder(order: order, newGroupNotes: "Όλα μαζί", newEntries: [newEntry])
        XCTAssertEqual(id, "50")

        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        let orderInput = try XCTUnwrap(input["order"] as? [String: Any])
        XCTAssertEqual((orderInput["table"] as? [String: Any])?["id"] as? String, "2")
        XCTAssertEqual(orderInput["adults"] as? Int, 4)
        XCTAssertNil(orderInput["notes"])  // order.notes must NOT be sent
        let groups = try XCTUnwrap(orderInput["orderEntryGroups"] as? [[String: Any]])
        let entries = try XCTUnwrap(groups[0]["orderEntries"] as? [[String: Any]])
        XCTAssertEqual(entries[0]["id"] as? String, "100")
        XCTAssertEqual((entries[0]["discount"] as? NSNumber)?.doubleValue, 2.0)
        XCTAssertEqual(entries[0]["discountReason"] as? String, "ON_THE_HOUSE")
        // only the id==nil cancellation is sent
        let cancels = try XCTUnwrap(entries[0]["orderEntryCancellations"] as? [[String: Any]])
        XCTAssertEqual(cancels.count, 1)
        XCTAssertEqual(cancels[0]["cancellationReason"] as? String, "νεα")
        XCTAssertTrue(entries[1]["discountReason"] is NSNull)
        let newGroup = try XCTUnwrap(input["newOrderEntryGroup"] as? [String: Any])
        XCTAssertEqual(newGroup["notes"] as? String, "Όλα μαζί")
        let newEntries = try XCTUnwrap(newGroup["orderEntries"] as? [[String: Any]])
        XCTAssertEqual((newEntries[0]["menuItem"] as? [String: Any])?["id"] as? String, "8")
        XCTAssertEqual(newEntries[0]["weight"] as? Int, 500)
        XCTAssertEqual(newEntries[0]["discount"] as? Int, 1)
        XCTAssertEqual((newEntries[0]["orderEntryExtras"] as? [[String: Any]])?.first?["name"] as? String, "Λάδι")
    }

    func test_transferOrderEntry_posts_ids() async throws {
        var captured: URLRequest?
        MockURLProtocol.handler = { req in captured = req; return (self.http(200), Data(#"{"data":{"transferOrderEntry":{"id":"51"}}}"#.utf8)) }
        let store = InMemoryTokenStore(); store.write("T")
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        try await UpdateOrderService(client: client, tokenStore: store).transferOrderEntry(entryId: "100", targetOrderId: "51")
        let body = try XCTUnwrap(captured?.bodyData)
        let json = try XCTUnwrap(try JSONSerialization.jsonObject(with: body) as? [String: Any])
        let input = try XCTUnwrap((json["variables"] as? [String: Any])?["input"] as? [String: Any])
        XCTAssertEqual(input["orderEntryId"] as? String, "100")
        XCTAssertEqual(input["targetOrderId"] as? String, "51")
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderServiceTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `updateOrder`/`transferOrderEntry` undefined.

- [ ] **Step 3: Add the two methods**

Add inside `UpdateOrderService` (after `fetchOrder`):

```swift
    func updateOrder(order: OrderDetail, newGroupNotes: String, newEntries: [DraftOrderEntry]) async throws -> String {
        let token = tokenStore.read()

        var groupsJson: [[String: Any]] = []
        for group in order.groups {
            var entriesJson: [[String: Any]] = []
            for e in group.entries {
                let newCancellations = e.cancellations
                    .filter { $0.id == nil }
                    .map { ["cancellationReason": $0.cancellationReason] }
                var entryDict: [String: Any] = [
                    "id": e.id,
                    "quantity": e.quantity,
                    "discount": e.discount,
                    "orderEntryCancellations": newCancellations,
                ]
                if let reason = e.discountReason { entryDict["discountReason"] = reason } else { entryDict["discountReason"] = NSNull() }
                entriesJson.append(entryDict)
            }
            groupsJson.append(["orderEntries": entriesJson])
        }

        var newEntriesJson: [[String: Any]] = []
        for e in newEntries {
            var dict: [String: Any] = [
                "menuItem": ["id": e.menuItem.id],
                "quantity": e.quantity,
                "discount": Int(e.discount),
                "family": e.family,
                "timing": e.timing,
                "notes": e.notes,
                "orderEntryExtras": e.extras.map { ["name": $0.name, "price": $0.price] },
            ]
            if e.menuItem.priceUnit == "kg" { dict["weight"] = e.weight ?? 0 } else { dict["weight"] = NSNull() }
            newEntriesJson.append(dict)
        }

        let input: [String: Any] = [
            "order": [
                "id": order.id,
                "table": ["id": order.table?.id ?? ""],
                "adults": order.adults ?? 0,
                "minors": order.minors ?? 0,
                "orderEntryGroups": groupsJson,
            ],
            "newOrderEntryGroup": [
                "notes": newGroupNotes,
                "orderEntries": newEntriesJson,
            ],
        ]

        let mutation = "mutation($input: Json!) { updateOrder(input: $input) { id } }"
        let data = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
        return stringId((data["updateOrder"] as? [String: Any])?["id"])
    }

    func transferOrderEntry(entryId: String, targetOrderId: String) async throws {
        let token = tokenStore.read()
        let input: [String: Any] = ["orderEntryId": entryId, "targetOrderId": targetOrderId]
        let mutation = "mutation($input: Json!) { transferOrderEntry(input: $input) { id } }"
        _ = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderServiceTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS (all UpdateOrderServiceTests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift ios/Tests/OrdersAppTests/UpdateOrderServiceTests.swift
git commit -m "feat(ios): add UpdateOrderService.updateOrder and transferOrderEntry"
```

---

### Task 5: `UpdateOrderViewModel` — load, price, grouping, new-group add

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift`
- Test: `ios/Tests/OrdersAppTests/UpdateOrderViewModelTests.swift`

**Interfaces:**
- Consumes: `UpdateOrderService`, `OrderDetail`, `LoadedOrderEntry`, `LoadedEntryGroup`, `DraftOrderEntry`, `MenuItem`, `Extra`, `RestaurantTable`, `OrderSummary`, `AppUser`, `GraphQLError`.
- Produces (load/price/grouping/new-group surface; existing-entry edits + save + transfer land in Task 6):
  - `extension UpdateOrderService: @unchecked Sendable {}`
  - `enum UpdateOrderLoadState: Equatable { case loading, loaded, failed(String) }`
  - `@Observable final class UpdateOrderViewModel` with `init(orderId: String, service: UpdateOrderService, onUnauthorized: @escaping () -> Void)` and stored vars: `loadState`, `menuSections`, `tables`, `occupiedTableIds`, `activeOrders`, `waiter`, `order: OrderDetail`, `newGroupNotes: String`, `newEntries: [DraftOrderEntry]`, `timing: Int`, `family: Int`, `isSaving: Bool`, `saveError: String?`, `didSave: Bool`.
  - Methods: `@MainActor load() async`, `isTableOccupied(_:) -> Bool`, `addNewEntry(menuItem:timing:family:notes:extras:weight:)`, `incrementNew(_:)`, `decrementNew(_:)`, `deleteNew(_:)`, `updateNewEntry(_:family:notes:discount:)`, `entryPrice(_ e: LoadedOrderEntry) -> Double`, `entryPrice(_ e: DraftOrderEntry) -> Double`, `priceNoDiscount(_ e: LoadedOrderEntry) -> Double`, `totalPrice: Double`, `orderHasManyFamilies: Bool`, `newGroupEntries(forTiming:) -> [DraftOrderEntry]`, `existingEntries(_:timing:) -> [LoadedOrderEntry]`.

- [ ] **Step 1: Write the failing test**

Create `ios/Tests/OrdersAppTests/UpdateOrderViewModelTests.swift`:

```swift
import XCTest
@testable import OrdersApp

final class UpdateOrderViewModelTests: XCTestCase {
    override func tearDown() { MockURLProtocol.handler = nil; super.tearDown() }
    private func vm(order: OrderDetail = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [])) -> UpdateOrderViewModel {
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let service = UpdateOrderService(client: client, tokenStore: InMemoryTokenStore())
        let m = UpdateOrderViewModel(orderId: "50", service: service, onUnauthorized: {})
        m.order = order
        return m
    }
    private func item(_ id: String, _ nameEn: String, price: Double = 5, unit: String = "piece", drink: Bool = false) -> MenuItem {
        MenuItem(id: id, nameEl: nameEn, nameEn: nameEn, price: price, priceUnit: unit, isDrink: drink, trackAvailableQuantity: false, availableQuantity: 0, menuPosition: 0, extras: [])
    }
    private func loaded(_ id: String, _ nameEn: String, price: Double, qty: Int, discount: Double = 0, weight: Int? = nil, family: Int = 1) -> LoadedOrderEntry {
        LoadedOrderEntry(id: id, menuItem: item("m\(id)", nameEn, price: price), menuItemPrice: price, quantity: qty, discount: discount, discountReason: nil, timing: 1, family: family, notes: "", weight: weight, extras: [], cancellations: [])
    }

    func test_entryPrice_loaded_with_discount() {
        let m = vm()
        let e = loaded("1", "Food", price: 10, qty: 2, discount: 1.5)
        XCTAssertEqual(m.entryPrice(e), 18.5, accuracy: 0.001)      // 10*2 - 1.5
        XCTAssertEqual(m.priceNoDiscount(e), 20.0, accuracy: 0.001)
    }

    func test_entryPrice_kg_and_zero_quantity() {
        let m = vm()
        let kg = LoadedOrderEntry(id: "2", menuItem: item("k", "Cheese", price: 10, unit: "kg"), menuItemPrice: 10, quantity: 1, discount: 0, discountReason: nil, timing: 1, family: 1, notes: "", weight: 500, extras: [], cancellations: [])
        XCTAssertEqual(m.entryPrice(kg), 5.0, accuracy: 0.001)
        let zero = loaded("3", "Food", price: 10, qty: 0)
        XCTAssertEqual(m.entryPrice(zero), 0, accuracy: 0.001)
    }

    func test_totalPrice_and_manyFamilies_over_existing_and_new() {
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [loaded("1", "Food", price: 4, qty: 1, family: 3)])
        let m = vm(order: OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [group]))
        m.addNewEntry(menuItem: item("9", "Cola", price: 2, drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.totalPrice, 6.0, accuracy: 0.001)
        XCTAssertTrue(m.orderHasManyFamilies)
    }

    func test_addNewEntry_dedup_and_ordering() {
        let m = vm()
        m.addNewEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        m.addNewEntry(menuItem: item("d", "Cola", drink: true), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        m.addNewEntry(menuItem: item("b", "Bread"), timing: 1, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.newEntries.map(\.menuItem.id), ["b", "f", "d"])
        m.addNewEntry(menuItem: item("f", "Food"), timing: 2, family: 1, notes: "", extras: [], weight: nil)
        XCTAssertEqual(m.newEntries.first(where: { $0.menuItem.id == "f" })?.quantity, 2)
    }

    @MainActor
    func test_load_populates_and_sets_loaded() async {
        let payload = #"""
        {"data":{"order":{"id":"50","status":"OPEN","table":{"id":"2","name":"B2"},"adults":3,"minors":0,"orderEntryGroups":[]},
          "menuSections":[],"tables":[{"id":"2","name":"B2"}],"activeOrders":[{"id":"50","table":{"id":"2","name":"B2"}}],"activeUser":{"id":"1","fullName":"W"}}}
        """#
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(payload.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = UpdateOrderViewModel(orderId: "50", service: UpdateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        await m.load()
        XCTAssertEqual(m.loadState, .loaded)
        XCTAssertEqual(m.order.adults, 3)
        XCTAssertEqual(m.tables.map(\.name), ["B2"])
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderViewModelTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — `UpdateOrderViewModel` undefined.

- [ ] **Step 3: Create the view model (load + price + new-group surface)**

Create `ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift`:

```swift
import Foundation
import Observation

// UpdateOrderService holds only immutable deps; touched from this VM's calling
// context only. Mirrors OrdersService/CreateOrderService's opt-out so load/save
// can hop onto the concurrent executor.
extension UpdateOrderService: @unchecked Sendable {}

enum UpdateOrderLoadState: Equatable {
    case loading
    case loaded
    case failed(String)
}

@Observable
final class UpdateOrderViewModel {
    private let orderId: String
    private let service: UpdateOrderService
    private let onUnauthorized: () -> Void

    var loadState: UpdateOrderLoadState = .loading
    var menuSections: [MenuSection] = []
    var tables: [RestaurantTable] = []
    var occupiedTableIds: Set<String> = []
    var activeOrders: [OrderSummary] = []
    var waiter: AppUser?

    var order = OrderDetail(id: "", table: nil, adults: nil, minors: nil, groups: [])
    var newGroupNotes = ""
    var newEntries: [DraftOrderEntry] = []
    var timing = 1
    var family = 1

    var isSaving = false
    var saveError: String?
    var didSave = false

    init(orderId: String, service: UpdateOrderService, onUnauthorized: @escaping () -> Void) {
        self.orderId = orderId
        self.service = service
        self.onUnauthorized = onUnauthorized
    }

    @MainActor
    func load() async {
        loadState = .loading
        do {
            let data = try await service.fetchOrder(id: orderId)
            order = data.order
            menuSections = data.menuSections
            tables = data.tables
            occupiedTableIds = data.occupiedTableIds
            activeOrders = data.activeOrders
            waiter = data.waiter
            loadState = .loaded
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            loadState = .failed(error.errorDescription ?? "Σφάλμα φόρτωσης.")
        } catch {
            loadState = .failed("Σφάλμα φόρτωσης.")
        }
    }

    func isTableOccupied(_ table: RestaurantTable) -> Bool { occupiedTableIds.contains(table.id) }

    // MARK: new group

    func addNewEntry(menuItem: MenuItem, timing: Int, family: Int, notes: String, extras: [Extra], weight: Int?) {
        let effectiveTiming = menuItem.isBread ? 0 : (menuItem.isDrink ? 6 : timing)
        if let idx = newEntries.firstIndex(where: {
            $0.menuItem.id == menuItem.id && $0.family == family &&
            $0.timing == effectiveTiming && $0.notes == notes && $0.extras == extras
        }) {
            newEntries[idx].quantity += 1
            return
        }
        let breadCount = newEntries.filter { $0.menuItem.isBread }.count
        let foodCount = newEntries.filter { !$0.menuItem.isBread && !$0.menuItem.isDrink }.count
        let drinkCount = newEntries.filter { $0.menuItem.isDrink }.count
        let insertIndex: Int
        if menuItem.isBread { insertIndex = breadCount }
        else if menuItem.isDrink { insertIndex = breadCount + foodCount + drinkCount }
        else { insertIndex = breadCount + foodCount }
        newEntries.insert(
            DraftOrderEntry(menuItem: menuItem, quantity: 1, family: family, timing: effectiveTiming, notes: notes, weight: weight, extras: extras),
            at: insertIndex
        )
    }

    func incrementNew(_ entry: DraftOrderEntry) {
        if let i = newEntries.firstIndex(where: { $0.id == entry.id }) { newEntries[i].quantity += 1 }
    }

    func decrementNew(_ entry: DraftOrderEntry) {
        guard let i = newEntries.firstIndex(where: { $0.id == entry.id }) else { return }
        if newEntries[i].quantity > 1 { newEntries[i].quantity -= 1 } else { newEntries.remove(at: i) }
    }

    func deleteNew(_ entry: DraftOrderEntry) { newEntries.removeAll { $0.id == entry.id } }

    func updateNewEntry(_ entry: DraftOrderEntry, family: Int, notes: String, discount: Double) {
        if let i = newEntries.firstIndex(where: { $0.id == entry.id }) {
            newEntries[i].family = family
            newEntries[i].notes = notes
            newEntries[i].discount = discount
        }
    }

    // MARK: price & grouping

    private func computePrice(base: Double, weight: Int?, extras: [Extra], quantity: Int, discount: Double) -> Double {
        if quantity <= 0 { return 0 }
        var price = base
        if let w = weight, w > 0 {
            if w < 1000 { price -= price * (Double(1000 - w) / 1000) }
            else { price += price * (Double(w - 1000) / 1000) }
        }
        for extra in extras { price += extra.price }
        return ((price * Double(quantity) - discount) * 10).rounded() / 10
    }

    func entryPrice(_ e: LoadedOrderEntry) -> Double {
        computePrice(base: e.menuItemPrice, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: e.discount)
    }

    func priceNoDiscount(_ e: LoadedOrderEntry) -> Double {
        computePrice(base: e.menuItemPrice, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: 0)
    }

    func entryPrice(_ e: DraftOrderEntry) -> Double {
        computePrice(base: e.menuItem.price, weight: e.weight, extras: e.extras, quantity: e.quantity, discount: e.discount)
    }

    var totalPrice: Double {
        var sum = 0.0
        for g in order.groups { for e in g.entries { sum += entryPrice(e) } }
        for e in newEntries { sum += entryPrice(e) }
        return (sum * 10).rounded() / 10
    }

    var orderHasManyFamilies: Bool {
        order.groups.contains { $0.entries.contains { $0.family != 1 } } || newEntries.contains { $0.family != 1 }
    }

    func newGroupEntries(forTiming timing: Int) -> [DraftOrderEntry] {
        newEntries.filter { $0.timing == timing }
    }

    func existingEntries(_ group: LoadedEntryGroup, timing: Int) -> [LoadedOrderEntry] {
        group.entries.filter { $0.timing == timing }
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderViewModelTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift ios/Tests/OrdersAppTests/UpdateOrderViewModelTests.swift ios/project.yml
git commit -m "feat(ios): add UpdateOrderViewModel load, price, and new-group add"
```

---

### Task 6: `UpdateOrderViewModel` — existing-entry edits, save, transfer

**Files:**
- Modify: `ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift`
- Test: `ios/Tests/OrdersAppTests/UpdateOrderViewModelTests.swift` (add methods)

**Interfaces:**
- Produces: `incrementExisting(_:)`, `cancelExisting(_:reason:)`, `applyDiscount(_:amount:reason:)`, `onTheHouse(_:)`, `@MainActor transfer(_:toOrderId:) async`, `@MainActor save() async`.

- [ ] **Step 1: Write the failing test**

Add to `UpdateOrderViewModelTests`:

```swift
    func test_incrementExisting_clones_into_new_group_not_saved() {
        let e = loaded("1", "Food", price: 4, qty: 2, family: 3)
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [e])
        let m = vm(order: OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [group]))
        m.incrementExisting(e)
        XCTAssertEqual(m.order.groups[0].entries[0].quantity, 2)   // unchanged
        XCTAssertEqual(m.newEntries.count, 1)
        XCTAssertEqual(m.newEntries[0].menuItem.id, "m1")
        XCTAssertEqual(m.newEntries[0].family, 3)
    }

    func test_cancelExisting_adds_nil_cancellation_and_decrements() {
        let e = loaded("1", "Food", price: 4, qty: 2)
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [e])
        let m = vm(order: OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [group]))
        m.cancelExisting(e, reason: "λάθος")
        XCTAssertEqual(m.order.groups[0].entries[0].quantity, 1)
        XCTAssertEqual(m.order.groups[0].entries[0].cancellations.count, 1)
        XCTAssertNil(m.order.groups[0].entries[0].cancellations[0].id)
    }

    func test_onTheHouse_sets_full_discount_and_reason() {
        let e = loaded("1", "Food", price: 10, qty: 2)
        let group = LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [e])
        let m = vm(order: OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [group]))
        m.onTheHouse(e)
        XCTAssertEqual(m.order.groups[0].entries[0].discount, 20.0, accuracy: 0.001)
        XCTAssertEqual(m.order.groups[0].entries[0].discountReason, "ON_THE_HOUSE")
    }

    @MainActor
    func test_save_success_sets_didSave() async {
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(#"{"data":{"updateOrder":{"id":"50"}}}"#.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = UpdateOrderViewModel(orderId: "50", service: UpdateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        m.order = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [])
        await m.save()
        XCTAssertTrue(m.didSave)
        XCTAssertFalse(m.isSaving)
        XCTAssertNil(m.saveError)
    }

    @MainActor
    func test_transfer_success_removes_entry() async {
        MockURLProtocol.handler = { _ in (HTTPURLResponse(url: URL(string: "https://example.test")!, statusCode: 200, httpVersion: nil, headerFields: nil)!, Data(#"{"data":{"transferOrderEntry":{"id":"51"}}}"#.utf8)) }
        let client = GraphQLClient(baseURL: "https://example.test", session: MockURLProtocol.session())
        let m = UpdateOrderViewModel(orderId: "50", service: UpdateOrderService(client: client, tokenStore: InMemoryTokenStore()), onUnauthorized: {})
        let e = loaded("1", "Food", price: 4, qty: 1)
        m.order = OrderDetail(id: "50", table: RestaurantTable(id: "2", name: "B2"), adults: 2, minors: 0, groups: [LoadedEntryGroup(id: "70", createdAt: "x", notes: "", entries: [e])])
        await m.transfer(e, toOrderId: "51")
        XCTAssertTrue(m.order.groups[0].entries.isEmpty)
        XCTAssertNil(m.saveError)
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderViewModelTests 2>&1 | grep -iE "error:|TEST FAILED|Executed" | tail -5`
Expected: FAIL — the edit/save/transfer methods are undefined.

- [ ] **Step 3: Add the methods**

Add inside `UpdateOrderViewModel`:

```swift
    // MARK: existing-entry edits

    private func indexOf(_ entry: LoadedOrderEntry) -> (group: Int, entry: Int)? {
        for (gi, g) in order.groups.enumerated() {
            if let ei = g.entries.firstIndex(where: { $0.id == entry.id }) { return (gi, ei) }
        }
        return nil
    }

    func incrementExisting(_ entry: LoadedOrderEntry) {
        let timing = entry.menuItem.isBread ? 0 : (entry.menuItem.isDrink ? 6 : 1)
        addNewEntry(menuItem: entry.menuItem, timing: timing, family: entry.family, notes: entry.notes, extras: entry.extras, weight: entry.weight)
    }

    func cancelExisting(_ entry: LoadedOrderEntry, reason: String) {
        guard let idx = indexOf(entry), order.groups[idx.group].entries[idx.entry].quantity > 0 else { return }
        order.groups[idx.group].entries[idx.entry].cancellations.append(EntryCancellation(cancellationReason: reason))
        order.groups[idx.group].entries[idx.entry].quantity -= 1
    }

    func applyDiscount(_ entry: LoadedOrderEntry, amount: Double, reason: String? = nil) {
        guard let idx = indexOf(entry) else { return }
        order.groups[idx.group].entries[idx.entry].discount = amount
        order.groups[idx.group].entries[idx.entry].discountReason = reason
    }

    func onTheHouse(_ entry: LoadedOrderEntry) {
        guard let idx = indexOf(entry) else { return }
        order.groups[idx.group].entries[idx.entry].discount = priceNoDiscount(entry)
        order.groups[idx.group].entries[idx.entry].discountReason = "ON_THE_HOUSE"
    }

    // MARK: transfer & save

    @MainActor
    func transfer(_ entry: LoadedOrderEntry, toOrderId: String) async {
        do {
            try await service.transferOrderEntry(entryId: entry.id, targetOrderId: toOrderId)
            if let idx = indexOf(entry) { order.groups[idx.group].entries.remove(at: idx.entry) }
        } catch let error as GraphQLError {
            if case .unauthorized = error { onUnauthorized() }
            saveError = error.errorDescription ?? "Σφάλμα μεταφοράς."
        } catch {
            saveError = "Σφάλμα μεταφοράς."
        }
    }

    @MainActor
    func save() async {
        guard !isSaving else { return }
        isSaving = true
        saveError = nil
        do {
            _ = try await service.updateOrder(order: order, newGroupNotes: newGroupNotes, newEntries: newEntries)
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

Run: `cd ios && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" -only-testing:OrdersAppTests/UpdateOrderViewModelTests 2>&1 | grep -iE "TEST SUCCEEDED|TEST FAILED|Executed" | tail -3`
Expected: PASS (all UpdateOrderViewModelTests).

- [ ] **Step 5: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift ios/Tests/OrdersAppTests/UpdateOrderViewModelTests.swift
git commit -m "feat(ios): add UpdateOrderViewModel existing-entry edits, save, transfer"
```

---

### Task 7: `UpdateOrderView` and subviews

**Files:**
- Create: `ios/Sources/OrdersApp/Features/Orders/UpdateOrderView.swift`
- Test: build + full suite (SwiftUI views have no unit tests in this project).

**Interfaces:**
- Consumes: `UpdateOrderViewModel`, the shared composer views (`TablePickerView`, `CoversPickerView`, `MenuSectionPickerView`, `ItemOptionsView`, `OrderNotesView`), `MenuItem`, `DraftOrderEntry`, `LoadedOrderEntry`, `LoadedEntryGroup`, `OrderSummary`.
- Produces: `struct UpdateOrderView: View { init(model: UpdateOrderViewModel, onFinished: @escaping () -> Void) }`.

- [ ] **Step 1: Create the view file**

Create `ios/Sources/OrdersApp/Features/Orders/UpdateOrderView.swift`:

```swift
import SwiftUI

struct UpdateOrderView: View {
    @State var model: UpdateOrderViewModel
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
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }.buttonStyle(.bordered)
                    }
                case .loaded:
                    content
                }
            }
            .navigationTitle("Παραγγελία")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Άκυρο") { onFinished() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button { Task { await model.save() } } label: {
                        if model.isSaving { ProgressView() } else { Text("Αποθήκευση").bold() }
                    }
                    .disabled(model.isSaving)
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
        if model.order.table == nil {
            TablePickerView(tables: model.tables, isOccupied: { model.isTableOccupied($0) }, onPick: { model.order.table = $0 })
        } else if model.order.adults == nil {
            CoversPickerView(title: "Ενήλικες", range: Array(1...25)) { model.order.adults = $0 }
        } else if model.order.minors == nil {
            CoversPickerView(title: "Aνήλικοι", range: Array(0...25)) { model.order.minors = $0 }
        } else {
            UpdateOrderBuilderView(model: model)
        }
    }
}

private struct UpdateOrderBuilderView: View {
    @Bindable var model: UpdateOrderViewModel
    @State private var showSectionPicker = false
    @State private var optionsItem: MenuItem?
    @State private var editingNew: DraftOrderEntry?
    @State private var showNotes = false
    @State private var cancelTarget: LoadedOrderEntry?
    @State private var cancelReason = ""
    @State private var discountTarget: LoadedOrderEntry?
    @State private var transferTarget: LoadedOrderEntry?

    var body: some View {
        VStack(spacing: 0) {
            breadcrumb
            List {
                if !model.newEntries.isEmpty {
                    Section("Νέα") {
                        ForEach(0...6, id: \.self) { bucket in
                            ForEach(model.newGroupEntries(forTiming: bucket)) { entry in
                                NewEntryRow(model: model, entry: entry) { editingNew = entry }
                            }
                        }
                    }
                }
                ForEach(model.order.groups) { group in
                    Section(group.createdAt) {
                        ForEach(0...6, id: \.self) { bucket in
                            ForEach(model.existingEntries(group, timing: bucket)) { entry in
                                ExistingEntryRow(model: model,
                                                 entry: entry,
                                                 onCancel: { cancelTarget = entry; cancelReason = "" },
                                                 onDiscount: { discountTarget = entry })
                            }
                        }
                    }
                }
            }
            .listStyle(.plain)
        }
        .safeAreaInset(edge: .top) {
            HStack {
                Button("Προσθήκη") { showSectionPicker = true }.buttonStyle(.borderedProminent)
                Button("Σχόλια") { showNotes = true }.buttonStyle(.bordered)
            }
            .padding(8).frame(maxWidth: .infinity).background(.bar)
        }
        .sheet(isPresented: $showSectionPicker) {
            MenuSectionPickerView(menuSections: model.menuSections,
                onPickItem: { item in showSectionPicker = false; handlePick(item) },
                onOptionsItem: { item in showSectionPicker = false; optionsItem = item })
        }
        .sheet(item: $optionsItem) { item in
            ItemOptionsView(menuItem: item, defaultTiming: model.timing, defaultFamily: model.family,
                onAdd: { weight, extras, timing, family, notes in
                    model.addNewEntry(menuItem: item, timing: timing, family: family, notes: notes, extras: extras, weight: weight)
                    optionsItem = nil
                },
                onCancel: { optionsItem = nil })
        }
        .sheet(item: $editingNew) { entry in
            NewEntryEditView(model: model, entry: entry) { editingNew = nil }
        }
        .sheet(isPresented: $showNotes) {
            OrderNotesView(notes: $model.newGroupNotes) { showNotes = false }
        }
        .sheet(item: $discountTarget) { entry in
            DiscountView(model: model, entry: entry,
                         onTransfer: { discountTarget = nil; transferTarget = entry },
                         onDone: { discountTarget = nil })
        }
        .sheet(item: $transferTarget) { entry in
            TransferView(model: model, entry: entry) { transferTarget = nil }
        }
        .alert("Λόγος ακύρωσης", isPresented: Binding(get: { cancelTarget != nil }, set: { if !$0 { cancelTarget = nil } })) {
            TextField("Λόγος", text: $cancelReason)
            Button("Ok") { if let e = cancelTarget, !cancelReason.isEmpty { model.cancelExisting(e, reason: cancelReason) }; cancelTarget = nil }
            Button("Άκυρο", role: .cancel) { cancelTarget = nil }
        }
    }

    private func handlePick(_ item: MenuItem) {
        if item.priceUnit == "kg" || !item.extras.isEmpty {
            optionsItem = item
        } else {
            model.addNewEntry(menuItem: item, timing: model.timing, family: model.family, notes: "", extras: [], weight: nil)
        }
    }

    private var breadcrumb: some View {
        HStack {
            Button(model.order.table?.name ?? "—") { model.order.table = nil }
            Text("/")
            Button("\(model.order.adults ?? 0)") { model.order.adults = nil }
            Text("/")
            Button("\(model.order.minors ?? 0)") { model.order.minors = nil }
            Spacer()
            Text(String(format: "€%.1f", model.totalPrice)).bold()
        }
        .font(.subheadline).padding(.horizontal).padding(.vertical, 6)
    }
}

private struct NewEntryRow: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: DraftOrderEntry
    let onTap: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Spacer()
                Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.secondary)
                Button { model.decrementNew(entry) } label: { Image(systemName: "minus") }.buttonStyle(.bordered)
                Button { model.incrementNew(entry) } label: { Image(systemName: "plus") }.buttonStyle(.bordered)
            }
            detailLines
        }
        .contentShape(Rectangle())
        .onTapGesture(perform: onTap)
    }

    @ViewBuilder private var detailLines: some View {
        let hasWeight = (entry.weight ?? 0) > 0
        if hasWeight || model.orderHasManyFamilies {
            HStack(spacing: 4) {
                if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
            }.foregroundStyle(.secondary)
        }
        if !entry.extras.isEmpty { Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary) }
        if !entry.notes.isEmpty { Text(entry.notes).font(.caption).foregroundStyle(.secondary) }
    }
}

private struct ExistingEntryRow: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onCancel: () -> Void
    let onDiscount: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Button { onDiscount() } label: { Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.blue) }
                    .buttonStyle(.plain)
                Spacer()
                Button { onCancel() } label: { Image(systemName: "minus") }.buttonStyle(.bordered).disabled(entry.quantity == 0)
                Button { model.incrementExisting(entry) } label: { Image(systemName: "plus") }.buttonStyle(.bordered)
            }
            let hasWeight = (entry.weight ?? 0) > 0
            if hasWeight || model.orderHasManyFamilies {
                HStack(spacing: 4) {
                    if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                    if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
                }.foregroundStyle(.secondary)
            }
            if !entry.extras.isEmpty { Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary) }
            if !entry.notes.isEmpty { Text(entry.notes).font(.caption).foregroundStyle(.secondary) }
            ForEach(Array(entry.cancellations.enumerated()), id: \.offset) { _, c in
                Text(c.cancellationReason).font(.caption).foregroundStyle(.red)
            }
            if entry.discount > 0 {
                Text(entry.discountReason == "ON_THE_HOUSE" ? "Κέρασμα από μαγαζί (-€\(String(format: "%.1f", entry.discount)))" : "-€\(String(format: "%.1f", entry.discount))")
                    .font(.caption).foregroundStyle(.red)
            }
        }
    }
}

private struct NewEntryEditView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: DraftOrderEntry
    let onDone: () -> Void
    @State private var family = 1
    @State private var notes = ""
    @State private var discountText = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Οικογένεια") { Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } } }
                Section("Έκπτωση") { TextField("0", text: $discountText).keyboardType(.decimalPad) }
                Section("Σχόλια") { TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4) }
                Section { Button("Διαγραφή", role: .destructive) { model.deleteNew(entry); onDone() } }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        model.updateNewEntry(entry, family: family, notes: notes, discount: Double(discountText) ?? 0)
                        onDone()
                    }
                }
            }
            .onAppear { family = entry.family; notes = entry.notes; discountText = entry.discount == 0 ? "" : String(entry.discount) }
        }
    }
}

private struct DiscountView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onTransfer: () -> Void
    let onDone: () -> Void
    @State private var discountText = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Έκπτωση (€)") {
                    TextField("0", text: $discountText).keyboardType(.decimalPad)
                    Button("Μάγαζι") { model.onTheHouse(entry); onDone() }
                }
                Section { Button("Μεταφορά") { onTransfer() } }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Άκυρο") { onDone() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") { model.applyDiscount(entry, amount: Double(discountText) ?? 0, reason: nil); onDone() }
                }
            }
            .onAppear { discountText = entry.discount == 0 ? "" : String(entry.discount) }
        }
    }
}

private struct TransferView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onDone: () -> Void

    var body: some View {
        NavigationStack {
            List(model.activeOrders.filter { $0.id != model.order.id }) { target in
                Button(target.table?.name ?? "—") {
                    Task { await model.transfer(entry, toOrderId: target.id); onDone() }
                }
            }
            .navigationTitle("Μεταφορά σε τραπέζι")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .topBarTrailing) { Button("Πίσω") { onDone() } } }
        }
    }
}
```

- [ ] **Step 2: Regenerate, build, and run the full suite**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" 2>&1 | grep -iE "error:|TEST SUCCEEDED|TEST FAILED|Executed" | tail -5`
Expected: build succeeds; `TEST SUCCEEDED`; all tests pass (no regressions).

- [ ] **Step 3: Commit**

```bash
git add ios/Sources/OrdersApp/Features/Orders/UpdateOrderView.swift ios/project.yml
git commit -m "feat(ios): add UpdateOrderView and edit/discount/transfer subviews"
```

---

### Task 8: Wire the update flow into the order list

**Files:**
- Modify: `ios/Sources/OrdersApp/App/OrdersAppApp.swift`
- Modify: `ios/Sources/OrdersApp/App/RootView.swift`
- Modify: `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`
- Test: build + full suite + manual smoke on the simulator.

**Interfaces:**
- Consumes: `UpdateOrderViewModel`, `UpdateOrderService`, existing `OrderListViewModel`, `AuthViewModel`, `makeCreateOrderModel`.
- Produces: a `makeUpdateOrderModel: (String) -> UpdateOrderViewModel` factory threaded `OrdersAppApp` → `RootView` → `OrderListView`; tapping an order row presents `UpdateOrderView(orderId:)`; the list reloads on finish.

- [ ] **Step 1: Add the factory in `OrdersAppApp.swift`**

In `ios/Sources/OrdersApp/App/OrdersAppApp.swift`, add the stored factory, build it in `init`, and pass it to `RootView`:

```swift
@main
struct OrdersAppApp: App {
    private let auth: AuthViewModel
    private let makeOrderListModel: () -> OrderListViewModel
    private let makeCreateOrderModel: () -> CreateOrderViewModel
    private let makeUpdateOrderModel: (String) -> UpdateOrderViewModel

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
        self.makeUpdateOrderModel = { orderId in
            UpdateOrderViewModel(
                orderId: orderId,
                service: UpdateOrderService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
    }

    var body: some Scene {
        WindowGroup {
            RootView(auth: auth, makeOrderListModel: makeOrderListModel, makeCreateOrderModel: makeCreateOrderModel, makeUpdateOrderModel: makeUpdateOrderModel)
                .onAppear { auth.restore() }
        }
    }
}
```

- [ ] **Step 2: Thread the factory through `RootView.swift`**

Replace `ios/Sources/OrdersApp/App/RootView.swift`:

```swift
import SwiftUI

struct RootView: View {
    @Bindable var auth: AuthViewModel
    let makeOrderListModel: () -> OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel

    var body: some View {
        switch auth.state {
        case .authenticated:
            OrderListView(auth: auth, model: makeOrderListModel(), makeCreateOrderModel: makeCreateOrderModel, makeUpdateOrderModel: makeUpdateOrderModel)
        case .unauthenticated:
            LoginView(auth: auth)
        case .unknown, .loading:
            ProgressView()
        }
    }
}
```

- [ ] **Step 3: Make rows tappable in `OrderListView.swift`**

Modify `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift`: add the `makeUpdateOrderModel` property and an `updatingOrderId` state, make each list row a button that sets it, and present `UpdateOrderView` in a `fullScreenCover(item:)`:

```swift
import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel
    @State private var creatingOrder = false
    @State private var updatingOrderId: String?

    var body: some View {
        NavigationStack {
            Group {
                switch model.state {
                case .loading:
                    ProgressView()
                case .error(let message):
                    VStack(spacing: 8) {
                        Text(message)
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }.buttonStyle(.bordered)
                    }
                case .loaded(let orders):
                    if orders.isEmpty {
                        Text("Καμία ανοιχτή παραγγελία")
                    } else {
                        List(orders) { order in
                            Button { updatingOrderId = order.id } label: {
                                HStack {
                                    Text(order.isTakeAway ? "Take away" : (order.table?.name ?? ""))
                                    Spacer()
                                    Text(String(format: "€%.2f", order.price)).foregroundStyle(.secondary)
                                }
                            }
                            .buttonStyle(.plain)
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
            .fullScreenCover(item: $updatingOrderId) { orderId in
                UpdateOrderView(model: makeUpdateOrderModel(orderId)) {
                    updatingOrderId = nil
                    Task { await model.load() }
                }
            }
        }
    }
}

extension String: Identifiable { public var id: String { self } }
```

(The `String: Identifiable` conformance lets `fullScreenCover(item:)` take the order id directly. If the project already declares it elsewhere, omit this line to avoid a duplicate-conformance error.)

- [ ] **Step 4: Regenerate, build, and run the full suite**

Run: `cd ios && xcodegen generate && xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro" 2>&1 | grep -iE "error:|TEST SUCCEEDED|TEST FAILED|Executed" | tail -5`
Expected: build succeeds; `TEST SUCCEEDED`; all tests pass.

- [ ] **Step 5: Manual smoke test**

Boot the app, log in, tap an existing order row → the update screen loads it; add an item; decrement an existing entry (enter a cancellation reason); set a discount / "Μάγαζι"; transfer an entry to another table; `Αποθήκευση` → the sheet dismisses and the list refreshes. (Exercises the live `/api/graph-ql` against DDEV.)

- [ ] **Step 6: Commit**

```bash
git add ios/Sources/OrdersApp/App/OrdersAppApp.swift ios/Sources/OrdersApp/App/RootView.swift ios/Sources/OrdersApp/Features/Orders/OrderListView.swift
git commit -m "feat(ios): open the update-order screen from the order list"
```

---

## Notes for the executor

- After every task that adds a new `.swift` file, run `xcodegen generate` before `xcodebuild`. Commit `ios/project.yml` only if it changed.
- Simulator: `iPhone 18 Pro` (iOS 27). If the "unsigned library" test-bundle flake appears after `xcodegen generate`, `rm -rf ~/Library/Developer/Xcode/DerivedData/OrdersApp-*` and re-run.
- Task 1 is a refactor of the already-merged create screen — verify the full suite stays green (41 tests) with no create-test changes before moving on.
- `fullScreenCover(item:)` in Task 8 needs `String: Identifiable`; if the compiler reports it already exists, drop the extension line.
- Do NOT touch the web orders app, its routes, or the backend. All reads/writes go through `/api/graph-ql`.
