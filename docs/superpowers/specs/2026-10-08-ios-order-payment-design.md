# iOS Order Payment Slice — Design

**Date:** 2026-10-08
**Status:** Approved for planning

## Goal

Add a native iOS payment screen that faithfully replicates the web orders-app `order_payment` page: load an open order, let the waiter select which unpaid entries to settle (per-entry, per-family, or all), show a running total of the selection, and mark them paid via the existing `processPayment` GraphQL mutation. When every entry on the order becomes paid, the backend flips the order to `PAID`.

## Non-Goals / Constraints

- **No backend or web changes.** The web orders app, its routes, and the GraphQL schema stay untouched. The `processPayment(input: Json!)` mutation already exists and does exactly what the web's `POST /orders-app/payment` does. Mobile and web must keep working simultaneously on shared data through `/api/graph-ql`.
- **No client-side printing.** The web has a separate `print-receipt` page; receipts are out of scope for this slice (consistent with the create/update slices).
- **No new/partial editing of entries.** Payment only toggles `isPaid`; it never changes quantities, discounts, cancellations, table, or covers. That is the update slice's job.

## Backend Reference (read-only, already present)

`src/Application/GraphQl/Types/MutationType.php` — `processPayment`:

```php
'processPayment' => [
    'type' => Types::order(),
    'args' => ['input' => Type::nonNull(Types::json())],
    'resolve' => function ($root, $args, $context, $info) {
        $this->assertOrdersRole($context);
        $requestData = $args['input'];
        $order = $context->get(OrdersRepository::class)->find($requestData['orderId']);
        foreach ($requestData['orderEntries'] as $entry) {
            $orderEntry = $context->get(OrderEntriesRepository::class)->find($entry['id']);
            $orderEntry->setIsPaid(true);
            $context->get(OrderEntriesRepository::class)->persist($orderEntry);
        }
        if ($order->IsPaid()) {               // true only when ALL entries are paid
            $order->setStatus('PAID');
            $order->setPaidAt(new \DateTimeImmutable());
            $context->get(OrdersRepository::class)->persist($order);
        }
        return $order;
    },
],
```

Input shape expected: `{ "orderId": <id>, "orderEntries": [ { "id": <entryId> }, ... ] }`. Returns the order (`{ id }` is enough for us).

## Web Behavior Being Replicated (`src/templates/orders_app/order_payment.twig`)

1. On mount, fetch the order by id (groups → timing-bucketed entries, each with `isPaid`). If status ≠ OPEN the web redirects to the list.
2. `unpaidOrderEntries` = all entries with `isPaid == false`. On load, `selectedOrderEntries` is initialized to **all** unpaid entries.
3. `orderFamilies` = distinct `family` values among unpaid entries. A family quick-select row ("Όλα" + one button per family) is shown only when there is **more than one** family.
4. Each entry row shows `quantity × <el name>`, and below it: `βάρος <weight>gr` and/or `οικογένεια <family>` (family shown when the order spans many families), extras joined by `/`, notes, and any cancellation reasons (in red). A checkbox appears **only on unpaid entries**; paid entries show no checkbox.
5. Header/breadcrumb shows table / adults / minors / €total, where **total is the sum of the currently selected entries** (`calculateOrderEntryPrice`), rounded to 1 decimal.
6. "Πληρωμή" is disabled when nothing is selected. It POSTs `{ orderId, orderEntries: selected }`; on `ok` it returns to the list.
7. `toggleAll`: if nothing selected → select all unpaid; else clear. `selectFamily(f)`: select exactly the entries whose family is `f`. `entriesBelongTo(f)`: true when the current selection is non-empty and every selected entry has family `f` (used to highlight the active family button).

Price formula (`calculateOrderEntryPrice`, already replicated in the iOS create/update slices):

```
price = menuItemPrice
if weight > 0:
    if weight < 1000: price -= price * ((1000 - weight) / 1000)
    else:             price += price * ((weight - 1000) / 1000)
price += Σ extra.price
return (price * quantity) - discount
```

The iOS `computePrice` already implements this and rounds the per-entry and total results to 1 decimal via `(x * 10).rounded() / 10`.

## iOS Architecture

Three new files plus small edits, mirroring the update slice exactly.

### 1. `Models.swift` (modify)

Add `isPaid` to `LoadedOrderEntry`:

- New stored property: `let isPaid: Bool`.
- Memberwise `init(...)`: add trailing parameter `isPaid: Bool = false` (default keeps existing call sites — e.g. the update slice's tests — compiling unchanged).
- `init(json:)`: `self.isPaid = (json["isPaid"] as? Bool) ?? false`.

No other model changes: `OrderDetail`, `LoadedEntryGroup`, `MenuItem`, `Extra`, `EntryCancellation` already carry everything the payment screen displays.

### 2. `PaymentService.swift` (new)

```swift
final class PaymentService {
    private let client: GraphQLClient
    private let tokenStore: TokenStore
    init(client: GraphQLClient, tokenStore: TokenStore) { ... }

    func fetchOrder(id: String) async throws -> OrderDetail
    func processPayment(orderId: String, entryIds: [String]) async throws
}
```

- `fetchOrder(id:)` runs one query via the `$id: ID!` variable (no string interpolation — same safety choice as the update slice), requesting exactly the fields the screen needs **including `isPaid`**:

  ```graphql
  query($id: ID!) {
    order(id: $id) {
      id status
      table { id name }
      adults minors
      orderEntryGroups {
        id createdAt notes
        orderEntries {
          id discount discountReason timing family quantity notes menuItemPrice weight isPaid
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
  }
  ```

  Guards (identical to update slice): `guard let orderJson = data["order"] as? [String: Any] else { throw GraphQLError.malformed }`; `if (orderJson["status"] as? String) != "OPEN" { throw GraphQLError.message("Η παραγγελία δεν είναι ανοιχτή.") }`. Returns `OrderDetail(json: orderJson)`.

- `processPayment(orderId:entryIds:)`:

  ```swift
  let input: [String: Any] = [
      "orderId": orderId,
      "orderEntries": entryIds.map { ["id": $0] },
  ]
  let mutation = "mutation($input: Json!) { processPayment(input: $input) { id } }"
  _ = try await client.execute(path: AppConfig.graphQLPath, query: mutation, variables: ["input": input], bearerToken: token)
  ```

### 3. `PaymentViewModel.swift` (new)

```swift
extension PaymentService: @unchecked Sendable {}   // same opt-out pattern as the other services

enum PaymentLoadState: Equatable { case loading, loaded, failed(String) }

@Observable
final class PaymentViewModel {
    private let orderId: String
    private let service: PaymentService
    private let onUnauthorized: () -> Void

    var loadState: PaymentLoadState = .loading
    var order = OrderDetail(id: "", table: nil, adults: nil, minors: nil, groups: [])
    var selectedEntryIds: Set<String> = []
    var isSaving = false
    var saveError: String?
    var didSave = false

    init(orderId:service:onUnauthorized:)

    @MainActor func load() async        // fetch, then selectedEntryIds = all unpaid ids
    @MainActor func pay() async         // processPayment(selected); on success didSave = true

    // selection
    func toggle(_ entry: LoadedOrderEntry)
    func isSelected(_ entry: LoadedOrderEntry) -> Bool
    func toggleAll()                    // empty → all unpaid; else clear
    func selectFamily(_ family: Int)    // select exactly unpaid entries with that family
    func entriesBelongTo(_ family: Int) -> Bool
    var allSelected: Bool               // selection == all unpaid (for "Όλα" highlight)

    // derived
    var allEntries: [LoadedOrderEntry]      // flatten groups
    var unpaidEntries: [LoadedOrderEntry]   // isPaid == false
    var orderFamilies: [Int]                // distinct families among unpaid, sorted
    var orderHasManyFamilies: Bool          // distinct families across ALL entries > 1
    func entryPrice(_ e: LoadedOrderEntry) -> Double
    var totalPrice: Double                  // Σ price of selected entries, rounded 1 dp
}
```

Behavioral details (match the web exactly):

- **Initial selection:** after a successful load, `selectedEntryIds` = ids of every unpaid entry.
- **`toggle`:** only unpaid entries are ever in the set; toggling a paid entry is a no-op (the UI never offers it, but the guard keeps the model honest).
- **`selectFamily(f)`:** set selection to the ids of **unpaid** entries whose `family == f` (web filters `allOrderEntries` but paid entries are never shown with a checkbox; restricting to unpaid is the honest equivalent and avoids "paying" an already-paid entry).
- **`entriesBelongTo(f)`:** `!selectedEntryIds.isEmpty && every selected entry has family == f`.
- **`totalPrice`:** sum of `entryPrice` over selected entries, `(sum * 10).rounded() / 10`.
- **`pay()`:** if `selectedEntryIds` empty, no-op. Set `isSaving`, call `service.processPayment(orderId:, entryIds: Array(selectedEntryIds))`, on success `didSave = true`; on `GraphQLError` set `saveError` (and call `onUnauthorized()` on `.unauthorized`), leaving the selection intact; always clear `isSaving`.
- **`computePrice`:** copy the private helper from `UpdateOrderViewModel` verbatim (base `menuItemPrice`, kg weight scaling around 1000, + extras, × qty − discount, round 1 dp).

### 4. `PaymentView.swift` (new)

`PaymentView(model: PaymentViewModel, onFinished: () -> Void)`, structured like `UpdateOrderView`:

- `NavigationStack` with a `switch model.loadState` (loading → `ProgressView`; failed → message + "Δοκιμάστε ξανά" retry; loaded → content).
- Toolbar: leading "Άκυρο" → `onFinished()`; trailing "Πληρωμή" (bold) → `Task { await model.pay() }`, disabled when `model.isSaving || model.selectedEntryIds.isEmpty`, showing a `ProgressView` while saving.
- `.task { await model.load() }`; `.onChange(of: model.didSave)` → `onFinished()` when true; `.alert` bound to `model.saveError`.
- **Content:**
  - Breadcrumb line: `table.name / adults / minors` and a right-aligned `€<totalPrice>` in bold.
  - When `model.orderFamilies.count > 1`: a horizontal/wrapping row of buttons — "Όλα" (highlighted when `allSelected`) calling `toggleAll()`, then one "Οικογένεια N" per family (highlighted when `entriesBelongTo(N)`) calling `selectFamily(N)`.
  - A `List` over `model.order.groups`; for each group a `Section` whose header shows `createdAt` time (`HH:mm`, substring 11..<16 like the web) and notes when present; within a group, iterate timing buckets `0...6` and render each entry (filtered by timing) as a row.
  - **Entry row:** `quantity × menuItem.nameEl` on the left; on the right, for an **unpaid** entry a checkbox-style toggle reflecting `isSelected(entry)` (tap → `toggle(entry)`), and the per-entry `€price`; a **paid** entry shows no toggle and is visually dimmed (`.foregroundStyle(.secondary)` / a "πληρωμένο" affordance). Sub-lines: `βάρος <weight>gr` when `weight > 0`; `οικογένεια <family>` when `orderHasManyFamilies`; extras joined by `/`; notes; cancellation reasons in red. Reuse the row layout conventions from the update/create screens.

### 5. `OrderListView.swift` + `RootView.swift` + `OrdersAppApp.swift` (modify)

- Thread a `makePaymentModel: (String) -> PaymentViewModel` factory through `OrdersAppApp` → `RootView` → `OrderListView`, exactly like `makeUpdateOrderModel` (built from `PaymentService(client:tokenStore:)`, `onUnauthorized: { Task { await authVM.logout() } }`).
- In `OrderListView`, keep the row's `Button { updatingOrderId = order.id }` (tap → update). Add `.swipeActions(edge: .trailing)` with a "Πληρωμή" button that sets `payingOrderId = order.id`. Present via a second `.fullScreenCover(item: $payingOrderId)` → `PaymentView(model: makePaymentModel(orderId)) { payingOrderId = nil; Task { await model.load() } }`.
- `@State private var payingOrderId: String?` alongside `updatingOrderId`. `String: Identifiable` already exists.

## Data Flow

```
Order list  --swipe "Πληρωμή"-->  payingOrderId set
   -> PaymentView .task -> model.load() -> PaymentService.fetchOrder(id)
   -> selectedEntryIds = all unpaid
   -> waiter toggles entries / picks family / "Όλα"
   -> "Πληρωμή" -> model.pay() -> PaymentService.processPayment(orderId, selected ids)
   -> backend marks entries paid; flips order to PAID iff all entries paid
   -> didSave -> onFinished() -> cover dismissed -> order list reloads
      (order disappears if now fully PAID; otherwise shows reduced remaining price)
```

## Error Handling

- Load failure → `.failed(message)` with retry button (reuses `GraphQLError.errorDescription`, fallback "Σφάλμα φόρτωσης.").
- Non-OPEN order → friendly `.failed("Η παραγγελία δεν είναι ανοιχτή.")` (the fetch throws `.message`).
- Pay failure → `.alert` with the error; `isSaving` cleared; selection preserved so the waiter can retry.
- `.unauthorized` on either call → `onUnauthorized()` (logout), same as other VMs.

## Testing (XCTest + MockURLProtocol)

**`ModelsTests` (extend):** `isPaid` parses `true`/`false`/missing (→ `false`).

**`PaymentServiceTests` (new):**
- `fetchOrder` sends the `$id` variable and parses an order with mixed paid/unpaid entries (asserts `isPaid` per entry).
- `fetchOrder` throws `.malformed` when `order` is null.
- `fetchOrder` throws `.message("Η παραγγελία δεν είναι ανοιχτή.")` when status ≠ OPEN.
- `processPayment` posts `input.orderId` and `input.orderEntries == [{id}, ...]` for the given ids (assert the serialized request body).

**`PaymentViewModelTests` (new):**
- After `load()`, `selectedEntryIds` equals the set of unpaid entry ids (paid entries excluded).
- `toggle` adds/removes an unpaid entry; `isSelected` reflects it.
- `toggleAll` from empty selects all unpaid; from non-empty clears.
- `selectFamily(f)` selects exactly the unpaid entries with family `f`; `entriesBelongTo(f)` true only when every selected entry has family `f`.
- `orderFamilies` returns distinct unpaid families sorted; `orderHasManyFamilies` reflects the whole order.
- `totalPrice` equals the summed, 1-dp-rounded `entryPrice` of the selected entries (include a kg-weighted entry and an entry with extras + discount to exercise the formula).
- `pay()` with a mocked `ok` response sends only the selected ids and sets `didSave`; a mocked error sets `saveError`, clears `isSaving`, and leaves the selection intact.

## Build / Test Commands

```
cd ios && xcodegen generate
xcodebuild test -scheme OrdersApp -destination "platform=iOS Simulator,name=iPhone 18 Pro"
```

If the test bundle fails to load with an "unsigned library" error right after `xcodegen generate`, clear stale DerivedData: `rm -rf ~/Library/Developer/Xcode/DerivedData/OrdersApp-*` (a known environment flake, not a code failure).
