# iOS Update-Order Slice — Design

**Date:** 2026-10-07
**Status:** Approved (brainstorming) — pending implementation plan
**Platform:** Native iOS (SwiftUI, min iOS 17), XcodeGen, URLSession GraphQL client

## Goal

Add an "update an existing open order" screen to the native iOS orders app,
a faithful replica of the web orders-app `update_order` page, reusing the
existing token-guarded GraphQL API. The web orders app stays untouched; web
and mobile operate simultaneously on shared data.

## Scope (settled in brainstorming)

Full fidelity, **including transfer**:

- Load an existing **OPEN** order by id.
- Edit `table` / `adults` / `minors` (breadcrumb gating, same as create).
- **Add new items** as a new order-entry group — full options (kg weight,
  extras, per-item timing/family, notes), reusing the create-order
  item-composition views.
- Edit existing (already-saved) entries:
  - **Increment (+):** clones the entry into the *new* group (a kitchen-sent
    quantity is never raised in place; more of an item is an added extra).
  - **Decrement (−):** opens a **cancellation-with-reason** sheet; records an
    `OrderEntryCancellation` and decrements the displayed quantity.
  - **Discount:** per-entry € discount, plus an **"on the house"** button
    (discount = the entry's full no-discount price, reason `ON_THE_HOUSE`).
  - **Transfer:** move the entry to another active order (table); persists
    **immediately** via `transferOrderEntry` (not batched into Save).
- **Save** everything else in one `updateOrder` mutation.

**Deferred (not in this slice):** client-side thermal printing / reprint
(hardware phase); catch-of-the-day.

## Global constraints

- Swift language version 6.0 (strict concurrency). `@MainActor` on async VM
  methods and VM-driving test classes; `@unchecked Sendable` on services with
  immutable storage; `nonisolated(unsafe)` only for test-only statics.
- iOS deployment target 17.0.
- All network via the existing `GraphQLClient` against `AppConfig.graphQLPath`
  (`/api/graph-ql`) with the bearer token from `TokenStore.read()`. No new
  endpoints or networking primitives.
- Numbers parsed via `NSNumber`; ids via the existing `stringId(_:)` helper.
- Greek UI strings, matching the web (`Αποθήκευση`, `Τραπέζι`, `Ενήλικες`,
  `Aνήλικοι`, `Σχόλια`, `Χρόνος`, `Οικογένεια`, `Προσθήκη`, `Επιλογές`,
  `Έκπτωση`, `Μάγαζι`, `Μεταφορά`, `Λόγος ακύρωσης`, `Πίσω`, `Ok`,
  `Κλείσιμο`, etc.).
- The web orders app and its routes are not modified. No backend changes.

## Backend facts (already in place — no backend changes)

All queryable/mutable through the token-guarded `/api/graph-ql` with a valid
bearer token (shared schema with `/admin/graph-ql`). The web `update_order`
page already issues the equivalent query/mutations.

### Query used (one combined request)

```graphql
{
  order(id: <ID>) {
    id
    table { id name }
    adults minors status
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
```

Notes:
- Each saved entry's nested `menuItem` includes `priceUnit`/`isDrink`/`extras`
  so the "increment existing" clone and the price math work without a lookup.
- `activeOrders` supplies transfer targets (and, as in create, greys out
  occupied tables in the table picker).
- The web redirects a non-OPEN order back to the list; the iOS order list
  shows only active (OPEN) orders, so every row is editable. Treat a loaded
  order whose `status != "OPEN"` as an error ("Η παραγγελία δεν είναι
  ανοιχτή.") and do not present the editor.

### `updateOrder` mutation

```graphql
mutation($input: Json!) { updateOrder(input: $input) { id } }
```

`input` shape (exactly what the resolver reads — `MutationType.php`
`updateOrder`):

```json
{
  "order": {
    "id": "<orderId>",
    "table": { "id": "<tableId>" },
    "adults": 4,
    "minors": 0,
    "orderEntryGroups": [
      {
        "orderEntries": [
          {
            "id": "<entryId>",
            "quantity": 2,
            "discount": 0.0,
            "discountReason": null,
            "orderEntryCancellations": [ { "cancellationReason": "λάθος" } ]
          }
        ]
      }
    ]
  },
  "newOrderEntryGroup": {
    "notes": "<group notes>",
    "orderEntries": [
      {
        "menuItem": { "id": "<id>" },
        "quantity": 1,
        "discount": 0,
        "family": 1,
        "timing": 1,
        "notes": "<entry notes>",
        "weight": 500,
        "orderEntryExtras": [ { "name": "Extra", "price": 0.5 } ]
      }
    ]
  }
}
```

Resolver behavior that the client must honor:
- For every existing entry sent under `order.orderEntryGroups[].orderEntries`,
  the resolver sets `quantity`, `discount` (float), `discountReason`, and
  creates an `OrderEntryCancellation` for each `orderEntryCancellations`
  element **without** an `id`. So the client sends **all** existing entries
  with their current values, and includes only the **newly added** (unsaved,
  `id == nil`) cancellations in each entry's `orderEntryCancellations`.
- `newOrderEntryGroup` creates a group **only when its `orderEntries` is
  non-empty**; send it always (empty array is fine when nothing was added).
  New entries read `menuItem.id`, `quantity`, `discount` (int), `family`,
  `timing`, `notes`, `weight` (kg items only), `orderEntryExtras[].{name,price}`.
- `order.notes` is NOT read by the resolver — do not send it (matches web).

### `transferOrderEntry` mutation

```graphql
mutation($input: Json!) { transferOrderEntry(input: $input) { id } }
```

`input`: `{ "orderEntryId": "<id>", "targetOrderId": "<id>" }`. Persists
immediately; on success the client removes that entry from the local order.

## Price formula (replicated from the web `calculateOrderEntryPrice`)

Per entry, rounded to 1 dp; **uses `menuItemPrice`** (the price snapshot on the
saved entry) and subtracts the discount:

```
if quantity <= 0: return 0
price = menuItemPrice            // for a new (unsaved) entry, = menuItem.price
if weight != nil && weight > 0:
    if weight < 1000: price -= price * ((1000 - weight) / 1000)
    else:             price += price * ((weight - 1000) / 1000)
for each extra: price += extra.price
return round(price * quantity - discount, 1)
```

`priceNoDiscount(entry)` = the same without the `- discount` term (used by the
"on the house" button to set `discount = priceNoDiscount`).

`totalPrice` = sum of `entryPrice` over all existing groups' entries plus the
new group's entries, rounded to 1 dp.

`orderHasManyFamilies` = any entry (existing or new) has `family != 1`.

## Timing & grouping semantics (as in create)

- `timing` buckets: `0` = bread, `1..5` = food, `6` = drinks.
- `isBread` = the item's `en` translation name == `"Bread"`; `isDrink` = the
  server `isDrink` field. On add/clone: bread → `timing 0`, drink → `timing 6`,
  else the chosen/global timing.
- Both the new group and each existing group render buckets `0..6` in order,
  sorted within a bucket by `menuItem.menuPosition`.

## Architecture

Request lifecycle: `UpdateOrderView` → `UpdateOrderViewModel` →
`UpdateOrderService` → `GraphQLClient` → `/api/graph-ql`.

### New / modified files

- `ios/Sources/OrdersApp/Domain/Models.swift` (modify) — add `OrderDetail`,
  `LoadedEntryGroup`, `LoadedOrderEntry`, `EntryCancellation`; add a defaulted
  `discount: Double = 0` to the existing `DraftOrderEntry` (new-group entries
  can carry a discount; create is unaffected — `createOrder` never serializes
  it).
- `ios/Sources/OrdersApp/Features/Orders/OrderComposerViews.swift` (create) —
  the shared, VM-agnostic item-composition subviews **extracted** from
  `CreateOrderView.swift`: `TablePickerView`, `CoversPickerView`,
  `MenuSectionPickerView`, `ItemOptionsView`, `OrderNotesView` (made
  `internal`, rewired to plain data + closures — see below).
- `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift` (modify) —
  remove the now-extracted private subviews; update `OrderBuilderView` to use
  the shared ones via data/closures. `CreateOrderViewModel` is unchanged.
- `ios/Sources/OrdersApp/Features/Orders/UpdateOrderService.swift` (create).
- `ios/Sources/OrdersApp/Features/Orders/UpdateOrderViewModel.swift` (create).
- `ios/Sources/OrdersApp/Features/Orders/UpdateOrderView.swift` (create) —
  container + new-group list + existing-groups list + cancellation/discount/
  transfer sheets.
- `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift` (modify) — make
  each order row tappable to present `UpdateOrderView(orderId:)`; refresh the
  list on finish.
- `ios/Sources/OrdersApp/App/OrdersAppApp.swift` + `App/RootView.swift`
  (modify) — add a `makeUpdateOrderModel: (String) -> UpdateOrderViewModel`
  factory threaded to `OrderListView`, mirroring `makeCreateOrderModel`.

### Shared composer views (VM-agnostic interfaces)

Extracted so both create and update use them; decoupled from any concrete
view model by taking plain data and closures:

```
struct TablePickerView: View {
    init(title: String = "Τραπέζι", tables: [RestaurantTable],
         isOccupied: (RestaurantTable) -> Bool, onPick: @escaping (RestaurantTable) -> Void)
}

struct CoversPickerView: View {   // already data-driven in create
    init(title: String, range: [Int], onPick: @escaping (Int) -> Void)
}

struct MenuSectionPickerView: View {
    init(menuSections: [MenuSection],
         onPickItem: @escaping (MenuItem) -> Void,
         onOptionsItem: @escaping (MenuItem) -> Void)
}

struct ItemOptionsView: View {     // add-only; no discount (discount lives in update's edit sheet)
    init(menuItem: MenuItem, defaultTiming: Int, defaultFamily: Int,
         onAdd: @escaping (_ weight: Int?, _ extras: [Extra], _ timing: Int, _ family: Int, _ notes: String) -> Void,
         onCancel: @escaping () -> Void)
    // MUST preserve the create slice's guard: for a kg item the "Ok" button
    // stays disabled until a positive integer weight is entered.
}

struct OrderNotesView: View {      // already data-driven in create
    init(notes: Binding<String>, onDone: @escaping () -> Void)
}
```

`CreateOrderView.OrderBuilderView` passes `model.tables` / `model.isTableOccupied`
/ `model.menuSections` and closures that call `model.addEntry(...)`. The
create screen keeps its own `OrderEntryRow` / `EditEntryView` (create-specific).

### Domain read models (`Models.swift`)

```
struct EntryCancellation: Equatable {
    var id: String?            // nil = newly added this session (sent to server)
    var createdAt: String?
    var cancellationReason: String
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
    init(json: [String: Any])    // + memberwise init for tests
}

struct LoadedEntryGroup: Identifiable, Equatable {
    let id: String
    let createdAt: String
    let notes: String
    var entries: [LoadedOrderEntry]
    init(json: [String: Any])
}

struct OrderDetail: Equatable {
    let id: String
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var groups: [LoadedEntryGroup]
    init(json: [String: Any])    // parses table/adults/minors/orderEntryGroups
}
```

`DraftOrderEntry` gains `var discount: Double` with a default:
`init(id: UUID = UUID(), menuItem:…, extras:…, discount: Double = 0)`.

### Service (`UpdateOrderService.swift`)

```
final class UpdateOrderService {            // @unchecked Sendable
    init(client: GraphQLClient, tokenStore: TokenStore)

    struct UpdateOrderData {
        let order: OrderDetail
        let menuSections: [MenuSection]
        let tables: [RestaurantTable]
        let occupiedTableIds: Set<String>
        let activeOrders: [OrderSummary]    // transfer targets (id + table)
        let waiter: AppUser?
    }

    func fetchOrder(id: String) async throws -> UpdateOrderData
    func updateOrder(order: OrderDetail, newGroupNotes: String, newEntries: [DraftOrderEntry]) async throws -> String
    func transferOrderEntry(entryId: String, targetOrderId: String) async throws
}
```

- `fetchOrder` runs the combined query and parses all roots; throws
  `GraphQLError.message("Η παραγγελία δεν είναι ανοιχτή.")` if the loaded
  order's `status != "OPEN"`.
- `updateOrder` serializes the exact `input` above. For existing groups it
  emits every entry with `id`, `quantity`, `discount`, `discountReason`
  (`NSNull` when nil), and `orderEntryCancellations` = **only** the entry's
  `cancellations` whose `id == nil`, each as `{ "cancellationReason": … }`.
  `newOrderEntryGroup.orderEntries` serialized like create's `createOrder`
  plus `discount` (Int); `weight` is `Int` for kg items else `NSNull`.
- `transferOrderEntry` sends `{orderEntryId, targetOrderId}`.

### View model (`UpdateOrderViewModel`, `@Observable @MainActor`)

State: `loadState` (loading/loaded/failed), reference data (`menuSections`,
`tables`, `occupiedTableIds`, `activeOrders`, `waiter`), the editable
`order: OrderDetail`, `newGroupNotes: String`, `newEntries: [DraftOrderEntry]`,
global `timing`/`family` (default 1), `isSaving`, `saveError`, `didSave`,
and transfer/cancellation sheet targets.

Methods:
- `load(id:)`.
- Breadcrumb: `setTable`/`setAdults`/`setMinors` + clear-to-repick helpers;
  `isTableOccupied(_:)`.
- New group: `addNewEntry(menuItem:timing:family:notes:extras:weight:)`
  (dedup + ordered insertion, identical to create), `incrementNew`,
  `decrementNew` (deletes at qty 1), `deleteNew`, `setNewEntryDiscount`.
- Existing entries: `incrementExisting(entry)` → `addNewEntry` cloned from it
  (bread/drink force timing; else `1`); `cancelExisting(entry, reason)` →
  append `EntryCancellation(id:nil, cancellationReason:reason)` and
  `quantity -= 1` (guard quantity > 0); `applyDiscount(entry, amount)` /
  `onTheHouse(entry)` (sets `discount = priceNoDiscount(entry)`,
  `discountReason = "ON_THE_HOUSE"`).
- `transfer(entry, toOrderId:)` async → `service.transferOrderEntry`; on
  success remove the entry from its group locally.
- Price: `entryPrice(…)`, `priceNoDiscount(…)`, `totalPrice`,
  `orderHasManyFamilies`, `existingEntries(group:timing:)`,
  `newEntries(forTiming:)`.
- `save()` async → `service.updateOrder(order:newGroupNotes:newEntries:)`;
  success → `didSave`; `GraphQLError.unauthorized` → `onUnauthorized()`;
  errors set `saveError` and preserve edits.

### Views (`UpdateOrderView.swift` + the shared composer views)

- `UpdateOrderView(model:onFinished:)` container: loading/error/loaded;
  breadcrumb (`🍴 / table / adults / minors / €total`, segments clear);
  `Αποθήκευση` (spinner while saving); `Προσθήκη` opens the shared
  `MenuSectionPickerView` → add via `ItemOptionsView` (kg/extras) or direct;
  `Σχόλια` opens shared `OrderNotesView` bound to `newGroupNotes`.
- Table/adults/minors gating via the shared `TablePickerView`/`CoversPickerView`.
- **New-group section** (shown when `newEntries` non-empty): timing-grouped
  rows with +/- and tap-to-edit (weight/extras/discount/timing/family/notes).
- **Existing groups:** each group shows its createdAt/notes header and
  timing-grouped entries; each row shows `qty × name / €price`, a `−` button
  (opens the cancellation-reason sheet), a `+` button (clones into the new
  group), and tapping the price opens the **discount sheet** (€ field + Μάγαζι
  + Μεταφορά). The discount sheet's Μεταφορά opens the **transfer sheet**
  listing other active orders (`activeOrders` where `id != order.id`) → calls
  `transfer`. Cancellation lines and existing discounts render under the row.

### Entry point & wiring

`OrderListView` rows become buttons presenting `UpdateOrderView(model:
makeUpdateOrderModel(order.id))` in a `fullScreenCover`; on `onFinished`
dismiss and `await model.load()`. `makeUpdateOrderModel` is built in
`OrdersAppApp` (capturing `client`/`tokenStore`/`authVM`,
`onUnauthorized: { Task { await authVM.logout() } }`) and threaded through
`RootView`, mirroring `makeCreateOrderModel`.

## Error handling

- Load failure → error view with Retry.
- Save failure (non-auth) → inline alert, edits preserved.
- Transfer failure → alert; local state unchanged.
- `GraphQLError.unauthorized` anywhere → propagate to logout (existing pattern).

## Testing (XCTest + existing `MockURLProtocol`)

Unit tests, no live network:

1. **Order parsing** — `OrderDetail`/`LoadedEntryGroup`/`LoadedOrderEntry`/
   `EntryCancellation` from a GraphQL fixture (nested menuItem, extras,
   cancellations, discount/discountReason, weight).
2. **Price** — existing entry with `menuItemPrice` + discount; kg weight
   scaling; extras; `quantity<=0 → 0`; `priceNoDiscount`; `totalPrice` over
   existing + new; `orderHasManyFamilies`.
3. **Existing-entry edits** — `incrementExisting` clones into `newEntries`
   (does not change the saved quantity); `cancelExisting` appends an
   `id==nil` cancellation and decrements quantity (guards at 0); `onTheHouse`
   sets discount = no-discount price + reason.
4. **New group** — add/dedup/ordered-insert; `setNewEntryDiscount`.
5. **Service** — `fetchOrder` parses all roots and rejects non-OPEN;
   `updateOrder` serializes the exact `input` (existing entries incl.
   `discount`/`discountReason` NSNull, only `id==nil` cancellations; new group
   entries incl. discount/weight); `transferOrderEntry` posts
   `{orderEntryId,targetOrderId}`.
6. **View model save/transfer** — save success sets `didSave`; error sets
   `saveError`, preserves edits; unauthorized propagates; `transfer` success
   removes the entry locally.
7. **Create regression** — the extracted shared views keep the create screen
   building and the full suite green (no create-VM/service/model test changes).

## Out of scope (future slices)

- Client-side thermal printing / reprint (hardware phase).
- Order payment screen (separate slice).
- Catch-of-the-day.
