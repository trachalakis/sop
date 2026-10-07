# iOS Create-Order Slice — Design

**Date:** 2026-10-07
**Status:** Approved (brainstorming) — pending implementation plan
**Platform:** Native iOS (SwiftUI, min iOS 17), XcodeGen, URLSession GraphQL client

## Goal

Add a "create a new order" screen to the native iOS orders app that is a
faithful replica of the web orders-app `create_order` page, reusing the
existing token-guarded GraphQL API. The web orders app stays 100%
untouched; web and mobile operate simultaneously on shared data.

## Scope decisions (settled in brainstorming)

- **No client-side printing.** The web page draws receipts on a canvas and
  posts them to thermal printers (epson epos) on save. iOS v1 skips this
  entirely: the `createOrder` mutation already queues the kitchen job
  (`EcrJob`) server-side. Printer hardware is a deferred phase.
- **Full faithful replica** of the item-options flow: extras, per-kg weight,
  per-item timing (1–5) & family (1–25), item notes, order notes with preset
  buttons, timing-grouped entry list, +/- quantity, kg price scaling.
- **Catch-of-the-day** is out of scope (per earlier project decision); it is
  not part of the create-order flow anyway.

## Global constraints

- Swift language version 6.0 (strict concurrency). `@MainActor` on async VM
  methods and VM-driving test classes; `@unchecked Sendable` only on services
  with immutable storage; `nonisolated(unsafe)` only for test-only statics.
- iOS deployment target 17.0.
- All network calls go through the existing `GraphQLClient` against
  `AppConfig.graphQLPath` (`/api/graph-ql`) with the bearer token from
  `TokenStore`. No new endpoints, no new networking primitives.
- Greek UI strings, matching the web (`Αποθήκευση`, `Τραπέζι`, `Ενήλικες`,
  `Aνήλικοι`, `Σχόλια`, `Χρόνος`, `Οικογένεια`, `Προσθήκη`, etc.).
- The web orders app and its routes are not modified.

## Backend facts (already in place — no backend changes)

The token-guarded `/api/graph-ql` shares the same schema as `/admin/graph-ql`.
Everything below is already queryable/mutable with a valid bearer token.

### Queries used

```graphql
{
  menuSections(menu: "Default") {
    id
    translations { name language }
    menuItems: activeMenuItems {
      id
      trackAvailableQuantity
      availableQuantity
      isDrink
      price
      priceUnit
      menuPosition
      translations { name language }
      extras: allExtras { id name price }
    }
  }
  tables { id name }
  activeOrders { id table { id name } }
  activeUser { id fullName }
}
```

- `menuSections` name is the `el` translation.
- A menu item's `isBread` is derived: its `en` translation name == `"Bread"`
  (replicating the web's `isBread`). Both `el` and `en` names must be kept.
- `tables` the waiter can pick; a table already present in `activeOrders`
  (`o.table.id == table.id`) is disabled.
- `activeUser` is the waiter (used only for display parity; the server sets the
  waiter from the session on create).

Note: the web adds `?useCachedResults=true` only to its menu query. We issue a
single combined query without that flag; correctness does not depend on it.

### `createOrder` mutation

```graphql
mutation($input: Json!) { createOrder(input: $input) { id } }
```

The `input` object shape (exactly what the resolver reads):

```json
{
  "table": { "id": "<tableId>" },
  "adults": 4,
  "minors": 0,
  "notes": "<order notes>",
  "reservationId": null,
  "orderEntries": [
    {
      "menuItem": { "id": "<menuItemId>" },
      "quantity": 2,
      "family": 1,
      "timing": 1,
      "notes": "<entry notes>",
      "weight": 500,
      "orderEntryExtras": [ { "name": "Extra name", "price": 0.5 } ]
    }
  ]
}
```

- `weight` is only meaningful when the item's `priceUnit == "kg"`; the server
  ignores it otherwise (stores null). Send the entered grams for kg items; for
  non-kg items the field may be null/omitted — the server does not read it.
- `reservationId` is always `null` from the create screen (reservation-linked
  orders are out of scope for this slice).
- The server sets status `OPEN`, the waiter from the session, and queues an
  `EcrJob`. On success it returns the created `Order`.

## Timing & grouping semantics (replicated from the web)

- `timing` buckets: `0` = bread, `1..5` = food service order, `6` = drinks.
- On add, timing is forced for special items:
  - bread (`isBread`) → `timing = 0`
  - drink (`isDrink`) → `timing = 6`
  - otherwise → the chosen/global `timing` (1–5).
- The entry list renders buckets `0..6` in order; each non-empty bucket is a
  section separated by a divider.

## Price formula (replicated from the web `calculateOrderEntryPrice`)

```
price = menuItem.price
if priceUnit == "kg":
    if weight < 1000: price -= price * ((1000 - weight) / 1000)
    else:             price += price * ((weight - 1000) / 1000)
for each extra: price += extra.price
return round(price * quantity, 1)   // 1 decimal place
```

`totalPrice` = sum of each entry's computed price, rounded to 1 dp.

`orderHasManyFamilies` = any entry has `family != 1`.

## addEntry semantics (replicated from the web `addOrderEntry`)

1. Find an existing entry with the **same** `menuItem.id`, `family`, `timing`,
   `notes`, and equal `extras` set. If found → increment its `quantity`.
2. Otherwise insert a new entry (quantity 1) at the position dictated by its
   kind, so the list stays grouped bread → food → drinks:
   - bread → inserted after existing bread entries
   - drink → appended after bread + food + drink entries
   - food → inserted after bread + food entries

## Architecture

Request lifecycle for this slice:
`CreateOrderView` → `CreateOrderViewModel` → `CreateOrderService` →
`GraphQLClient` → `/api/graph-ql`.

### New files

- `ios/Sources/OrdersApp/Domain/Models.swift` (modify) — add read models
  `MenuSection`, `MenuItem`, `Extra`; add draft models `DraftOrder`,
  `DraftOrderEntry`.
- `ios/Sources/OrdersApp/Features/Orders/CreateOrderService.swift` (create) —
  `fetchCreateOrderData()` and `createOrder(draft:)`.
- `ios/Sources/OrdersApp/Features/Orders/CreateOrderViewModel.swift` (create) —
  `@Observable @MainActor`; load, draft mutation, price/grouping logic, save.
- `ios/Sources/OrdersApp/Features/Orders/CreateOrderView.swift` (create) —
  container view + the step/modal subviews (table, covers, section picker,
  item picker, item options, order notes, entry row). May be split into a few
  files if it grows unwieldy; keep each view focused.
- `ios/Sources/OrdersApp/Features/Orders/OrderListView.swift` (modify) — add a
  toolbar "+" button that presents `CreateOrderView`; refresh the list on
  successful save.

### Read models (`Domain/Models.swift`)

```
struct Extra: Equatable, Identifiable { id: String; name: String; price: Double }

struct MenuItem: Equatable, Identifiable {
  id: String
  nameEl: String
  nameEn: String
  price: Double
  priceUnit: String           // "kg" or other
  isDrink: Bool
  trackAvailableQuantity: Bool
  availableQuantity: Int
  menuPosition: Int
  extras: [Extra]
  var isBread: Bool { nameEn == "Bread" }
}

struct MenuSection: Equatable, Identifiable {
  id: String
  name: String                // el translation
  menuItems: [MenuItem]
}
```

Parsing: translations are `[{ name, language }]`; pick `el`/`en` by `language`.
Numbers arrive as JSON numbers → parse via `NSNumber` like the existing models.

### Draft models (`Domain/Models.swift`)

```
struct DraftOrderEntry: Identifiable, Equatable {
  id: UUID                    // local identity for list + dedup target
  menuItem: MenuItem
  quantity: Int
  family: Int
  timing: Int
  notes: String
  weight: Int?                // grams, kg items only
  extras: [Extra]
}

struct DraftOrder: Equatable {
  table: RestaurantTable?
  adults: Int?
  minors: Int?
  notes: String
  entries: [DraftOrderEntry]
}
```

### Service (`CreateOrderService.swift`)

```
final class CreateOrderService {        // @unchecked Sendable, immutable deps
  init(client: GraphQLClient, tokenStore: TokenStore)

  struct CreateOrderData {
    let menuSections: [MenuSection]
    let tables: [RestaurantTable]
    let occupiedTableIds: Set<String>   // from activeOrders
    let waiter: AppUser?
  }

  func fetchCreateOrderData() async throws -> CreateOrderData
  func createOrder(draft: DraftOrder) async throws -> String   // returns new order id
}
```

- `fetchCreateOrderData` runs the combined query, parses the four roots.
- `createOrder` builds the `input` dictionary in the exact shape above and
  calls the `createOrder` mutation; returns `createOrder.id`. Throws the
  mapped `GraphQLError` on failure (unauthorized/forbidden/message/etc.).

### View model (`CreateOrderViewModel.swift`)

`@Observable @MainActor final class`. Holds:
- `loadState` (idle/loading/loaded/failed(message))
- reference data: `[MenuSection]`, `[RestaurantTable]`, `occupiedTableIds`,
  `waiter`
- `draft: DraftOrder`
- global defaults `timing: Int` (default 1), `family: Int` (default 1)
- `isSaving: Bool`, `saveError: String?`, `didSave: Bool`

Methods (mirroring the web):
- `load() async` — fetch reference data; set loadState.
- `isTableOccupied(_:) -> Bool`
- `addEntry(menuItem:timing:family:notes:extras:weight:)` — dedup + ordered
  insertion per the addEntry semantics above.
- `incrementQuantity(_:)`, `decrementQuantity(_:)` (deletes at qty 1),
  `deleteEntry(_:)`.
- `entryPrice(_:) -> Double`, `totalPrice -> Double`, `orderHasManyFamilies`.
- `entries(forTiming:) -> [DraftOrderEntry]`.
- `save() async` — guards (`!entries.isEmpty`, `!isSaving`); on success set
  `didSave = true`; on failure set `saveError`; on `GraphQLError.unauthorized`
  bubble up so the app logs out (same pattern as `OrderListViewModel`).

### Views (`CreateOrderView.swift` + subviews)

- `CreateOrderView` — container. Shows a loading/error state while
  `fetchCreateOrderData` runs. Enforces gating: if `draft.table == nil`
  present table picker; else if `adults == nil` present adults picker; else if
  `minors == nil` present minors picker; else show the order-building screen.
- Header breadcrumb: `🍴 / {table} / {adults} / {minors} / €{total}`. Tapping a
  segment clears that field (re-pick), matching the web.
- `Αποθήκευση` button disabled while saving or when there are no entries;
  shows a spinner while saving.
- `TablePicker` — grid of tables; occupied ones disabled.
- `CoversPicker` — reused for adults (1–25) and minors (0–25).
- `MenuSectionPicker` → `MenuItemPicker`. Item buttons: direct add for simple
  items; an options button (`⋯`) opens `ItemOptionsView`. kg items always open
  options (to enter weight). Items with `trackAvailableQuantity &&
  availableQuantity == 0` are disabled; a low-stock pill shows when
  `availableQuantity <= 7`.
- `ItemOptionsView` — weight field (kg only), extras checkboxes, timing select
  (hidden/forced for bread & drink), family select, notes. "Ok" adds the entry.
- `OrderNotesView` — preset buttons (the web's five presets) + free-text area.
- Entry list — buckets `0..6`, each a section with rows; `OrderEntryRow` shows
  `qty × name / €price`, +/- buttons (− deletes at qty 1), tap opens an edit
  options sheet; sub-line shows weight / family (when many families) / extras /
  notes.

### Entry point (`OrderListView.swift`)

Add a toolbar `+` button. Present `CreateOrderView` (full-screen cover). When
the VM's `didSave` flips true, dismiss and trigger the order-list reload.

## Error handling

- Load failure → error view with a Retry button (re-runs `load()`).
- Save failure (non-auth) → inline alert with the message; the draft is
  preserved so the waiter can retry.
- `GraphQLError.unauthorized` anywhere → propagate to the auth layer to log out,
  consistent with the existing `OrderListViewModel` 401 handling.

## Testing (XCTest + existing `MockURLProtocol`)

Unit tests, no live network:

1. **Model parsing** — `MenuSection`/`MenuItem`/`Extra` from a GraphQL JSON
   fixture: el/en name selection, numbers, extras, `isBread`, `isDrink`.
2. **Price formula** — plain item; kg under 1000g; kg over 1000g; with extras;
   quantity multiplier; 1-dp rounding.
3. **addEntry** — dedup increments quantity for identical entries; distinct
   family/timing/notes/extras create separate entries; ordered insertion keeps
   bread → food → drink grouping; bread forced to timing 0, drink to 6.
4. **orderHasManyFamilies** and **entries(forTiming:)** filtering.
5. **Service** — `fetchCreateOrderData` parses all four roots from a mock
   response; `createOrder` posts the exact `input` JSON shape (assert the
   serialized variables) and returns the new id.
6. **View model save** — success sets `didSave`; server error sets `saveError`
   and preserves the draft; `unauthorized` propagates.

## Out of scope (future slices)

- Thermal-printer hardware integration and client-side receipt rendering.
- Reservation-linked order creation (`reservationId`).
- Order update / payment / transfer screens (separate slices).
- Catch-of-the-day.
