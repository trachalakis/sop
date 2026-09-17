# Orders App Flutter Rewrite — Sub-Plan 2B: Update Order (edit + add items)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tapping an order on the home screen opens an update-order screen that loads the order, lets the user change quantities of existing items and add new items from the menu, and saves via the `updateOrder` mutation — then returns to a refreshed home list.

**Architecture:** Builds directly on the merged 2A app in `mobile/`. Adds order-detail + menu models, repository methods (`fetchOrder`, `updateOrder`, `fetchDefaultMenuSections`), a Riverpod `UpdateOrderController` holding an editable draft (existing-entry quantity edits + a list of pending new entries) that builds the exact `updateOrder` input the backend expects, an update-order screen, a menu-picker screen, and home-row navigation. All logic is headless-testable with `flutter test`.

**Tech Stack:** Flutter 3.47.x / Dart 3.13.x, flutter_riverpod 2.6.1, http, flutter_secure_storage (all already in the app).

**Spec:** `docs/superpowers/specs/2026-09-16-orders-app-flutter-rewrite-design.md` (§7 update-order; this sub-plan is the edit-quantities + add-items slice — extras, discounts, formal cancellations, transfer-entry, and printing are deferred).

## Backend contract (already merged; verified against the PHP)

- **Load order:** query to `POST /api/graph-ql` (Bearer):
  ```graphql
  query($id: ID!) {
    order(id: $id) {
      id status adults minors
      table { id name }
      orderEntryGroups {
        id
        orderEntries {
          id quantity discount discountReason family timing notes menuItemPrice
          menuItem { id price priceUnit translations { name language } }
        }
      }
    }
  }
  ```
  `order(id:)` resolves via `AdminQueryType`'s dynamic `resolveField` → `OrderType::resolveType`. `discount` is a float, `discountReason` may be null, ids are strings, `menuItemPrice`/`price` are numbers.
- **Menu for adding items:** the web app hardcodes the menu name `"Default"`:
  ```graphql
  query($menu: String!) {
    menuSections(menu: $menu) {
      id
      translations { name language }
      activeMenuItems { id price priceUnit translations { name language } }
    }
  }
  ```
  Send `{"menu":"Default"}`. Names are localized; the app uses the `el` translation (fallback: first translation).
- **Save:** `updateOrder(input: Json!): Order` — `input` is a Dart `Map` sent as the `variables.input`. Shape (mirrors `UpdateOrder.php` exactly):
  ```json
  {
    "order": {
      "id": "<id>",
      "table": { "id": "<tableId>" },
      "adults": <int>, "minors": <int>,
      "orderEntryGroups": [
        { "orderEntries": [
            { "id": "<entryId>", "quantity": <int>, "discount": <num>,
              "discountReason": <string|null>, "orderEntryCancellations": [] }
        ] }
      ]
    },
    "newOrderEntryGroup": {
      "notes": "",
      "orderEntries": [
        { "menuItem": { "id": "<menuItemId>" }, "quantity": <int>, "family": <int>,
          "timing": <int>, "notes": "<string>", "weight": 0, "discount": 0,
          "orderEntryExtras": [] }
      ]
    }
  }
  ```
  Backend behavior to respect: existing entries are matched by `id` and updated (quantity/discount/discountReason); `orderEntryCancellations: []` creates none and leaves existing ones intact; a new group is created only when `newOrderEntryGroup.orderEntries` is non-empty. Setting an existing entry's `quantity` to 0 voids it (price calc treats qty ≤ 0 as 0). The mutation requires a `terminal`/`webmaster` token (the app already has one). `mutation($input: Json!){ updateOrder(input:$input){ id } }`.

## Global Constraints

- **App location:** everything under `mobile/`. All commands run from `mobile/` (`cd mobile && flutter test` / `flutter analyze`). Nothing outside `mobile/` may be committed (pre-existing repo-root changes exist — never stage them).
- **Verification is headless:** every task ends green on `cd mobile && flutter test` and clean on `cd mobile && flutter analyze`.
- **Reuse 2A, don't duplicate:** use the existing `GraphQlClient` (`core/graphql_client.dart`), `TokenStore`, `AppConfig`, `graphQlClientProvider`/`tokenStoreProvider`/`ordersRepositoryProvider`/`activeOrdersProvider`, and the existing `OrderSummary`/`RestaurantTable` models. Extend `providers.dart` additively (never remove existing providers). Extend `OrdersRepository` additively.
- **State management:** flutter_riverpod 2.6.1 (`Notifier`/`NotifierProvider`, `Provider`, `FutureProvider.autoDispose`, `ProviderContainer`, `overrideWith`/`overrideWithValue`). Do NOT use Riverpod 3.x APIs.
- **Riverpod caveats learned in 2A (apply them):** providers referenced by widgets live in `providers.dart` (import from there, not from the class file); when a widget test needs a fake `Notifier`, override its provider with a subclass that sets initial state via an overridden `build()` (do NOT assign `.state` via cascade — it trips `invalid_use_of_protected_member`); use `_` (single underscore) for unused callback params.
- **Menu name:** add `AppConfig.defaultMenuName = 'Default'`.
- **Translation:** the `el` translation is preferred; a shared helper does the lookup.
- The `updateOrder` `input` payload must match the shape above **exactly** — it is the one place a mismatch silently corrupts data.

---

## File Structure (all under `mobile/`)

```
lib/
  core/app_config.dart                         # + defaultMenuName (Task 1)
  domain/
    order_detail.dart                          # OrderDetail, OrderEntryGroupDetail, OrderEntryDetail, MenuItemRef, localizedName (Task 1)
    menu.dart                                   # MenuSection, MenuItemOption (Task 1)
  features/orders/
    orders_repository.dart                     # + fetchOrder, updateOrder (Task 2)
    menu_repository.dart                        # fetchDefaultMenuSections (Task 3)
    update_order_controller.dart               # UpdateOrderState + PendingEntry + UpdateOrderController + provider (Task 4)
    menu_picker_screen.dart                    # (Task 5)
    update_order_screen.dart                   # (Task 6)
    order_list_screen.dart                     # tap row → navigate (Task 7)
  providers.dart                               # + menuRepositoryProvider (Task 3)
test/
  domain/order_detail_test.dart, domain/menu_test.dart          (Task 1)
  features/orders/orders_repository_update_test.dart            (Task 2)
  features/orders/menu_repository_test.dart                     (Task 3)
  features/orders/update_order_controller_test.dart             (Task 4)
  features/orders/menu_picker_screen_test.dart                 (Task 5)
  features/orders/update_order_screen_test.dart                (Task 6)
  features/orders/order_list_navigation_test.dart              (Task 7)
```

---

## Task 1: Models — order detail + menu + localized-name helper

**Files:**
- Modify: `mobile/lib/core/app_config.dart` (add `defaultMenuName`)
- Create: `mobile/lib/domain/order_detail.dart`, `mobile/lib/domain/menu.dart`, `mobile/test/domain/order_detail_test.dart`, `mobile/test/domain/menu_test.dart`

**Interfaces:**
- Produces:
  - `AppConfig.defaultMenuName` = `'Default'`.
  - `String localizedName(List<dynamic> translations, [String lang = 'el'])` (top-level fn in `order_detail.dart`) — returns the `name` whose `language == lang`, else the first translation's `name`, else `''`. Each translation is a `Map` `{name, language}`.
  - `MenuItemRef { String id; String name; double price; String priceUnit; }` with `MenuItemRef.fromMenuItemJson(Map)` (reads nested `translations`).
  - `OrderEntryDetail { String id; int quantity; double discount; String? discountReason; int family; int timing; String notes; double menuItemPrice; MenuItemRef menuItem; }` + `fromJson`.
  - `OrderEntryGroupDetail { String id; List<OrderEntryDetail> entries; }` + `fromJson`.
  - `OrderDetail { String id; String status; int adults; int minors; RestaurantTable table; List<OrderEntryGroupDetail> groups; }` + `fromJson`. (Reuses `RestaurantTable` from `models.dart`.)
  - In `menu.dart`: `MenuItemOption { String id; String name; double price; String priceUnit; }` + `fromJson`; `MenuSection { String id; String name; List<MenuItemOption> items; }` + `fromJson` (reads `translations` + `activeMenuItems`).

- [ ] **Step 1: Write the failing tests**

`mobile/test/domain/order_detail_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/order_detail.dart';

void main() {
  test('localizedName prefers el, falls back to first', () {
    final tr = [
      {'name': 'Water', 'language': 'en'},
      {'name': 'Νερό', 'language': 'el'},
    ];
    expect(localizedName(tr), 'Νερό');
    expect(localizedName([{'name': 'Only', 'language': 'en'}]), 'Only');
    expect(localizedName(const []), '');
  });

  test('OrderDetail.fromJson parses groups, entries, menuItem name', () {
    final json = {
      'id': '12', 'status': 'OPEN', 'adults': 2, 'minors': 1,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [
        {
          'id': 'g1',
          'orderEntries': [
            {
              'id': 'e1', 'quantity': 2, 'discount': 0.0, 'discountReason': null,
              'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
              'menuItem': {
                'id': 'm1', 'price': 3.5, 'priceUnit': 'each',
                'translations': [{'name': 'Νερό', 'language': 'el'}],
              },
            },
          ],
        },
      ],
    };

    final o = OrderDetail.fromJson(json);
    expect(o.id, '12');
    expect(o.adults, 2);
    expect(o.table.name, 'A3');
    expect(o.groups.single.entries.single.quantity, 2);
    expect(o.groups.single.entries.single.menuItem.name, 'Νερό');
    expect(o.groups.single.entries.single.menuItemPrice, 3.5);
  });
}
```

`mobile/test/domain/menu_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/menu.dart';

void main() {
  test('MenuSection.fromJson parses el name + active items', () {
    final json = {
      'id': 's1',
      'translations': [{'name': 'Ποτά', 'language': 'el'}, {'name': 'Drinks', 'language': 'en'}],
      'activeMenuItems': [
        {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      ],
    };
    final s = MenuSection.fromJson(json);
    expect(s.name, 'Ποτά');
    expect(s.items.single.name, 'Νερό');
    expect(s.items.single.price, 3.5);
  });
}
```

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mobile && flutter test test/domain/order_detail_test.dart test/domain/menu_test.dart
```
Expected: FAIL — `order_detail.dart` / `menu.dart` do not exist.

- [ ] **Step 3: Add `defaultMenuName` to AppConfig**

In `mobile/lib/core/app_config.dart`, add inside the class:
```dart
  static const String defaultMenuName = 'Default';
```

- [ ] **Step 4: Implement `order_detail.dart`**

`mobile/lib/domain/order_detail.dart`:
```dart
import 'models.dart';

String localizedName(List<dynamic> translations, [String lang = 'el']) {
  if (translations.isEmpty) return '';
  for (final t in translations) {
    if (t is Map && t['language'] == lang) {
      return (t['name'] as String?) ?? '';
    }
  }
  final first = translations.first;
  return first is Map ? ((first['name'] as String?) ?? '') : '';
}

class MenuItemRef {
  const MenuItemRef({
    required this.id,
    required this.name,
    required this.price,
    required this.priceUnit,
  });

  final String id;
  final String name;
  final double price;
  final String priceUnit;

  factory MenuItemRef.fromMenuItemJson(Map<String, dynamic> json) => MenuItemRef(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        priceUnit: (json['priceUnit'] as String?) ?? 'each',
      );
}

class OrderEntryDetail {
  const OrderEntryDetail({
    required this.id,
    required this.quantity,
    required this.discount,
    required this.discountReason,
    required this.family,
    required this.timing,
    required this.notes,
    required this.menuItemPrice,
    required this.menuItem,
  });

  final String id;
  final int quantity;
  final double discount;
  final String? discountReason;
  final int family;
  final int timing;
  final String notes;
  final double menuItemPrice;
  final MenuItemRef menuItem;

  factory OrderEntryDetail.fromJson(Map<String, dynamic> json) => OrderEntryDetail(
        id: json['id'].toString(),
        quantity: (json['quantity'] as num?)?.toInt() ?? 0,
        discount: (json['discount'] as num?)?.toDouble() ?? 0.0,
        discountReason: json['discountReason'] as String?,
        family: (json['family'] as num?)?.toInt() ?? 1,
        timing: (json['timing'] as num?)?.toInt() ?? 1,
        notes: (json['notes'] as String?) ?? '',
        menuItemPrice: (json['menuItemPrice'] as num?)?.toDouble() ?? 0.0,
        menuItem: MenuItemRef.fromMenuItemJson(json['menuItem'] as Map<String, dynamic>),
      );
}

class OrderEntryGroupDetail {
  const OrderEntryGroupDetail({required this.id, required this.entries});

  final String id;
  final List<OrderEntryDetail> entries;

  factory OrderEntryGroupDetail.fromJson(Map<String, dynamic> json) => OrderEntryGroupDetail(
        id: json['id'].toString(),
        entries: ((json['orderEntries'] as List?) ?? const [])
            .map((e) => OrderEntryDetail.fromJson(e as Map<String, dynamic>))
            .toList(),
      );
}

class OrderDetail {
  const OrderDetail({
    required this.id,
    required this.status,
    required this.adults,
    required this.minors,
    required this.table,
    required this.groups,
  });

  final String id;
  final String status;
  final int adults;
  final int minors;
  final RestaurantTable table;
  final List<OrderEntryGroupDetail> groups;

  factory OrderDetail.fromJson(Map<String, dynamic> json) => OrderDetail(
        id: json['id'].toString(),
        status: (json['status'] as String?) ?? '',
        adults: (json['adults'] as num?)?.toInt() ?? 0,
        minors: (json['minors'] as num?)?.toInt() ?? 0,
        table: RestaurantTable.fromJson(json['table'] as Map<String, dynamic>),
        groups: ((json['orderEntryGroups'] as List?) ?? const [])
            .map((g) => OrderEntryGroupDetail.fromJson(g as Map<String, dynamic>))
            .toList(),
      );
}
```

- [ ] **Step 5: Implement `menu.dart`**

`mobile/lib/domain/menu.dart`:
```dart
import 'order_detail.dart' show localizedName;

class MenuItemOption {
  const MenuItemOption({
    required this.id,
    required this.name,
    required this.price,
    required this.priceUnit,
  });

  final String id;
  final String name;
  final double price;
  final String priceUnit;

  factory MenuItemOption.fromJson(Map<String, dynamic> json) => MenuItemOption(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        priceUnit: (json['priceUnit'] as String?) ?? 'each',
      );
}

class MenuSection {
  const MenuSection({required this.id, required this.name, required this.items});

  final String id;
  final String name;
  final List<MenuItemOption> items;

  factory MenuSection.fromJson(Map<String, dynamic> json) => MenuSection(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        items: ((json['activeMenuItems'] as List?) ?? const [])
            .map((m) => MenuItemOption.fromJson(m as Map<String, dynamic>))
            .toList(),
      );
}
```

- [ ] **Step 6: Run the tests + analyze**

```bash
cd mobile && flutter test test/domain/order_detail_test.dart test/domain/menu_test.dart && flutter analyze
```
Expected: all PASS; analyze clean.

- [ ] **Step 7: Commit**

```bash
git add mobile/lib/core/app_config.dart mobile/lib/domain/order_detail.dart mobile/lib/domain/menu.dart mobile/test/domain/order_detail_test.dart mobile/test/domain/menu_test.dart
git commit -m "feat(mobile): add order-detail + menu models and localizedName helper"
```

---

## Task 2: OrdersRepository — fetchOrder + updateOrder

**Files:**
- Modify: `mobile/lib/features/orders/orders_repository.dart`
- Create: `mobile/test/features/orders/orders_repository_update_test.dart`

**Interfaces:**
- Consumes: `GraphQlClient`, `TokenStore`, `AppConfig`, `OrderDetail`.
- Produces on `OrdersRepository`:
  - `Future<OrderDetail> fetchOrder(String id)` — bearer query `order(id:)` (shape above), returns `OrderDetail.fromJson(data['order'])`.
  - `Future<void> updateOrder(Map<String, dynamic> input)` — bearer `mutation($input: Json!){ updateOrder(input:$input){ id } }` with `variables: {'input': input}`. Throws `GraphQlException` on failure (client already does).

- [ ] **Step 1: Write the failing test**

`mobile/test/features/orders/orders_repository_update_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/orders_repository.dart';

void main() {
  test('fetchOrder sends token and parses OrderDetail', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        return http.Response(jsonEncode({'data': {'order': {
          'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
          'table': {'id': '2', 'name': 'B2'},
          'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
            'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': null,
            'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
            'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
          }]}],
        }}}), 200);
      }),
    );
    final repo = OrdersRepository(client, store);

    final order = await repo.fetchOrder('5');

    expect(captured.headers['Authorization'], 'Bearer T');
    expect(order.id, '5');
    expect(order.groups.single.entries.single.menuItem.name, 'Νερό');
  });

  test('updateOrder sends the input variable and token', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late Map<String, dynamic> body;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        body = jsonDecode(req.body) as Map<String, dynamic>;
        return http.Response(jsonEncode({'data': {'updateOrder': {'id': '5'}}}), 200);
      }),
    );
    final repo = OrdersRepository(client, store);

    await repo.updateOrder({'order': {'id': '5'}, 'newOrderEntryGroup': {'notes': '', 'orderEntries': []}});

    expect((body['variables'] as Map)['input'], isA<Map>());
    expect(((body['variables'] as Map)['input'] as Map)['order'], isA<Map>());
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/orders_repository_update_test.dart
```
Expected: FAIL — `fetchOrder`/`updateOrder` not defined.

- [ ] **Step 3: Add the methods**

In `mobile/lib/features/orders/orders_repository.dart`, add the import and two methods (keep the existing `fetchActiveOrders`):
```dart
import '../../domain/order_detail.dart';
```
```dart
  static const _orderQuery = r'''
query($id: ID!) {
  order(id: $id) {
    id status adults minors
    table { id name }
    orderEntryGroups {
      id
      orderEntries {
        id quantity discount discountReason family timing notes menuItemPrice
        menuItem { id price priceUnit translations { name language } }
      }
    }
  }
}
''';

  static const _updateOrderMutation =
      r'mutation($input: Json!) { updateOrder(input: $input) { id } }';

  Future<OrderDetail> fetchOrder(String id) async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _orderQuery,
      variables: {'id': id},
      bearerToken: token,
    );
    return OrderDetail.fromJson(data['order'] as Map<String, dynamic>);
  }

  Future<void> updateOrder(Map<String, dynamic> input) async {
    final token = await _tokenStore.read();
    await _client.execute(
      AppConfig.graphQlPath,
      query: _updateOrderMutation,
      variables: {'input': input},
      bearerToken: token,
    );
  }
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/orders_repository_update_test.dart && flutter analyze
```
Expected: 2 tests PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/orders_repository.dart mobile/test/features/orders/orders_repository_update_test.dart
git commit -m "feat(mobile): add fetchOrder and updateOrder to OrdersRepository"
```

---

## Task 3: MenuRepository — fetch the Default menu

**Files:**
- Create: `mobile/lib/features/orders/menu_repository.dart`, `mobile/test/features/orders/menu_repository_test.dart`
- Modify: `mobile/lib/providers.dart` (add `menuRepositoryProvider`)

**Interfaces:**
- Consumes: `GraphQlClient`, `TokenStore`, `AppConfig`, `MenuSection`.
- Produces:
  - `class MenuRepository { MenuRepository(this._client, this._tokenStore); Future<List<MenuSection>> fetchDefaultMenuSections(); }` — bearer query `menuSections(menu: AppConfig.defaultMenuName)` (shape above), maps `data['menuSections']` → `List<MenuSection>`.
  - `final menuRepositoryProvider = Provider<MenuRepository>(...)` in `providers.dart`.

- [ ] **Step 1: Write the failing test**

`mobile/test/features/orders/menu_repository_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/menu_repository.dart';

void main() {
  test('fetchDefaultMenuSections sends token + Default menu, maps sections', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late Map<String, dynamic> body;
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        body = jsonDecode(req.body) as Map<String, dynamic>;
        return http.Response(jsonEncode({'data': {'menuSections': [
          {'id': 's1', 'translations': [{'name': 'Ποτά', 'language': 'el'}],
           'activeMenuItems': [{'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]}]},
        ]}}), 200);
      }),
    );
    final repo = MenuRepository(client, store);

    final sections = await repo.fetchDefaultMenuSections();

    expect(captured.headers['Authorization'], 'Bearer T');
    expect((body['variables'] as Map)['menu'], 'Default');
    expect(sections.single.name, 'Ποτά');
    expect(sections.single.items.single.name, 'Νερό');
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/menu_repository_test.dart
```
Expected: FAIL — `menu_repository.dart` does not exist.

- [ ] **Step 3: Implement the repository + provider**

`mobile/lib/features/orders/menu_repository.dart`:
```dart
import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/menu.dart';

class MenuRepository {
  MenuRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  static const _menuQuery = r'''
query($menu: String!) {
  menuSections(menu: $menu) {
    id
    translations { name language }
    activeMenuItems { id price priceUnit translations { name language } }
  }
}
''';

  Future<List<MenuSection>> fetchDefaultMenuSections() async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _menuQuery,
      variables: {'menu': AppConfig.defaultMenuName},
      bearerToken: token,
    );
    final list = (data['menuSections'] as List?) ?? const [];
    return list.map((e) => MenuSection.fromJson(e as Map<String, dynamic>)).toList();
  }
}
```

Append to `mobile/lib/providers.dart`:
```dart
import 'features/orders/menu_repository.dart';
```
```dart
final menuRepositoryProvider = Provider<MenuRepository>(
  (ref) => MenuRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/menu_repository_test.dart && flutter analyze
```
Expected: PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/menu_repository.dart mobile/lib/providers.dart mobile/test/features/orders/menu_repository_test.dart
git commit -m "feat(mobile): add MenuRepository for the Default menu"
```

---

## Task 4: UpdateOrderController — editable draft + payload builder + save

**Files:**
- Create: `mobile/lib/features/orders/update_order_controller.dart`, `mobile/test/features/orders/update_order_controller_test.dart`
- Modify: `mobile/lib/providers.dart` (add `updateOrderControllerProvider`)

**Interfaces:**
- Consumes: `OrdersRepository` (Task 2), `OrderDetail`/`MenuItemOption`, `ordersRepositoryProvider`.
- Produces:
  - `class PendingEntry { final String menuItemId; final String name; final double price; int quantity; int family; int timing; String notes; }` — a mutable draft row for a new item (constructed with `quantity:1, family:1, timing:1, notes:''`).
  - `sealed class UpdateOrderState` → `UpdateOrderLoading`, `UpdateOrderError(String message)`, `UpdateOrderReady(OrderDetail order, Map<String,int> quantities, List<PendingEntry> pending, {bool saving, String? saveError})`. `UpdateOrderReady` has a `copyWith`.
  - `class UpdateOrderController extends FamilyNotifier<UpdateOrderState, String>` (family arg = orderId): `build(orderId)` kicks off load → returns `UpdateOrderLoading` then updates; methods `setExistingQuantity(String entryId, int qty)`, `addPending(MenuItemOption item)`, `removePending(int index)`, `setPendingQuantity(int index, int qty)`, `Future<bool> save()` (builds the input, calls `ordersRepository.updateOrder`, returns true on success; on error sets `saveError` and returns false).
  - `Map<String,dynamic> buildUpdateInput(...)` — pure, testable; builds the exact backend shape (see contract). Expose it as a top-level function or a static so the test can call it directly.
  - `final updateOrderControllerProvider = NotifierProvider.family<UpdateOrderController, UpdateOrderState, String>(UpdateOrderController.new);` in `providers.dart`.

- [ ] **Step 1: Write the failing test**

`mobile/test/features/orders/update_order_controller_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/menu.dart';
import 'package:orders_app/domain/order_detail.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';

void main() {
  test('buildUpdateInput echoes order + existing quantities and adds new entries', () {
    final order = OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 2, 'minors': 1,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': 'x',
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });

    final input = buildUpdateInput(
      order: order,
      quantities: {'e1': 4},
      pending: [PendingEntry(menuItemId: 'm9', name: 'Ουζο', price: 5.0)..quantity = 2..family = 3],
    );

    final orderMap = input['order'] as Map<String, dynamic>;
    expect(orderMap['id'], '5');
    expect((orderMap['table'] as Map)['id'], '3');
    expect(orderMap['adults'], 2);
    final existing = ((orderMap['orderEntryGroups'] as List).first as Map)['orderEntries'] as List;
    expect((existing.first as Map)['id'], 'e1');
    expect((existing.first as Map)['quantity'], 4); // edited
    expect((existing.first as Map)['discount'], 0.0); // echoed
    expect((existing.first as Map)['discountReason'], 'x');
    expect((existing.first as Map)['orderEntryCancellations'], isEmpty);

    final newGroup = input['newOrderEntryGroup'] as Map<String, dynamic>;
    final newEntries = newGroup['orderEntries'] as List;
    expect(newEntries, hasLength(1));
    expect((newEntries.first as Map)['menuItem'], {'id': 'm9'});
    expect((newEntries.first as Map)['quantity'], 2);
    expect((newEntries.first as Map)['family'], 3);
    expect((newEntries.first as Map)['orderEntryExtras'], isEmpty);
    expect((newEntries.first as Map)['weight'], 0);
    expect((newEntries.first as Map)['discount'], 0);
  });

  test('addPending / setExistingQuantity mutate a ready draft', () {
    final order = OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': null,
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });
    var state = UpdateOrderReady(order: order, quantities: {'e1': 1}, pending: const []);

    state = state.withExistingQuantity('e1', 3);
    expect(state.quantities['e1'], 3);

    state = state.withPendingAdded(const MenuItemOption(id: 'm9', name: 'Ουζο', price: 5, priceUnit: 'each'));
    expect(state.pending.single.menuItemId, 'm9');
    expect(state.pending.single.quantity, 1);
  });
}
```
Note: the second test exercises immutable-style helpers on `UpdateOrderReady` (`withExistingQuantity`, `withPendingAdded`) so the state stays a value the Notifier can reassign — no Riverpod container needed. The two behaviors under test are: the `buildUpdateInput` shape, and that editing an existing quantity + adding a pending item are reflected in state.

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/update_order_controller_test.dart
```
Expected: FAIL — `update_order_controller.dart` does not exist.

- [ ] **Step 3: Implement the controller**

`mobile/lib/features/orders/update_order_controller.dart`:
```dart
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../domain/order_detail.dart';
import '../../providers.dart';

class PendingEntry {
  PendingEntry({
    required this.menuItemId,
    required this.name,
    required this.price,
    this.quantity = 1,
    this.family = 1,
    this.timing = 1,
    this.notes = '',
  });

  final String menuItemId;
  final String name;
  final double price;
  int quantity;
  int family;
  int timing;
  String notes;
}

sealed class UpdateOrderState {
  const UpdateOrderState();
}

class UpdateOrderLoading extends UpdateOrderState {
  const UpdateOrderLoading();
}

class UpdateOrderError extends UpdateOrderState {
  const UpdateOrderError(this.message);
  final String message;
}

class UpdateOrderReady extends UpdateOrderState {
  const UpdateOrderReady({
    required this.order,
    required this.quantities,
    required this.pending,
    this.saving = false,
    this.saveError,
  });

  final OrderDetail order;
  final Map<String, int> quantities;
  final List<PendingEntry> pending;
  final bool saving;
  final String? saveError;

  UpdateOrderReady copyWith({
    Map<String, int>? quantities,
    List<PendingEntry>? pending,
    bool? saving,
    String? saveError,
    bool clearSaveError = false,
  }) =>
      UpdateOrderReady(
        order: order,
        quantities: quantities ?? this.quantities,
        pending: pending ?? this.pending,
        saving: saving ?? this.saving,
        saveError: clearSaveError ? null : (saveError ?? this.saveError),
      );

  UpdateOrderReady withExistingQuantity(String entryId, int qty) =>
      copyWith(quantities: {...quantities, entryId: qty});

  UpdateOrderReady withPendingAdded(MenuItemOption item) => copyWith(
        pending: [
          ...pending,
          PendingEntry(menuItemId: item.id, name: item.name, price: item.price),
        ],
      );

  UpdateOrderReady withPendingRemoved(int index) =>
      copyWith(pending: [...pending]..removeAt(index));
}

Map<String, dynamic> buildUpdateInput({
  required OrderDetail order,
  required Map<String, int> quantities,
  required List<PendingEntry> pending,
}) {
  return {
    'order': {
      'id': order.id,
      'table': {'id': order.table.id},
      'adults': order.adults,
      'minors': order.minors,
      'orderEntryGroups': order.groups
          .map((g) => {
                'orderEntries': g.entries
                    .map((e) => {
                          'id': e.id,
                          'quantity': quantities[e.id] ?? e.quantity,
                          'discount': e.discount,
                          'discountReason': e.discountReason,
                          'orderEntryCancellations': const [],
                        })
                    .toList(),
              })
          .toList(),
    },
    'newOrderEntryGroup': {
      'notes': '',
      'orderEntries': pending
          .map((p) => {
                'menuItem': {'id': p.menuItemId},
                'quantity': p.quantity,
                'family': p.family,
                'timing': p.timing,
                'notes': p.notes,
                'weight': 0,
                'discount': 0,
                'orderEntryExtras': const [],
              })
          .toList(),
    },
  };
}

class UpdateOrderController extends FamilyNotifier<UpdateOrderState, String> {
  @override
  UpdateOrderState build(String orderId) {
    _load(orderId);
    return const UpdateOrderLoading();
  }

  Future<void> _load(String orderId) async {
    try {
      final order = await ref.read(ordersRepositoryProvider).fetchOrder(orderId);
      final quantities = <String, int>{
        for (final g in order.groups)
          for (final e in g.entries) e.id: e.quantity,
      };
      state = UpdateOrderReady(order: order, quantities: quantities, pending: const []);
    } catch (e) {
      state = UpdateOrderError(_clean(e.toString()));
    }
  }

  void setExistingQuantity(String entryId, int qty) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withExistingQuantity(entryId, qty < 0 ? 0 : qty);
  }

  void addPending(MenuItemOption item) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withPendingAdded(item);
  }

  void removePending(int index) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withPendingRemoved(index);
  }

  void setPendingQuantity(int index, int qty) {
    final s = state;
    if (s is UpdateOrderReady) {
      final list = [...s.pending];
      list[index].quantity = qty < 1 ? 1 : qty;
      state = s.copyWith(pending: list);
    }
  }

  Future<bool> save() async {
    final s = state;
    if (s is! UpdateOrderReady) return false;
    state = s.copyWith(saving: true, clearSaveError: true);
    try {
      final input = buildUpdateInput(
        order: s.order,
        quantities: s.quantities,
        pending: s.pending,
      );
      await ref.read(ordersRepositoryProvider).updateOrder(input);
      state = s.copyWith(saving: false);
      return true;
    } catch (e) {
      state = s.copyWith(saving: false, saveError: _clean(e.toString()));
      return false;
    }
  }

  String _clean(String raw) =>
      raw.replaceFirst(RegExp(r'^GraphQlException\([^)]*\):\s*'), '');
}
```

Append to `mobile/lib/providers.dart`:
```dart
import 'features/orders/update_order_controller.dart';
```
```dart
final updateOrderControllerProvider =
    NotifierProvider.family<UpdateOrderController, UpdateOrderState, String>(
  UpdateOrderController.new,
);
```

Note: the test's second case uses `UpdateOrderReady(...).withExistingQuantity/withPendingAdded` directly (no Riverpod), so it needs no container. Delete the `sampleOrder`/`RestaurantTableRefUnused` scaffolding from the test if unused. If `FamilyNotifier`/`NotifierProvider.family` names differ in flutter_riverpod 2.6.1, use the exact 2.6.1 family API that compiles (the family notifier base class + `NotifierProvider.family`), keeping `build(String orderId)` semantics.

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/update_order_controller_test.dart && flutter analyze
```
Expected: PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/update_order_controller.dart mobile/lib/providers.dart mobile/test/features/orders/update_order_controller_test.dart
git commit -m "feat(mobile): add UpdateOrderController with draft state and payload builder"
```

---

## Task 5: Menu picker screen

**Files:**
- Create: `mobile/lib/features/orders/menu_picker_screen.dart`, `mobile/test/features/orders/menu_picker_screen_test.dart`

**Interfaces:**
- Consumes: `menuRepositoryProvider` (Task 3), `MenuSection`/`MenuItemOption`.
- Produces:
  - `final menuSectionsProvider = FutureProvider.autoDispose<List<MenuSection>>((ref) => ref.watch(menuRepositoryProvider).fetchDefaultMenuSections());` (declare in this file).
  - `class MenuPickerScreen extends ConsumerWidget` — watches `menuSectionsProvider`; loading spinner / error+retry / a list of sections each with their items; tapping an item calls `Navigator.pop(context, item)` returning the chosen `MenuItemOption`. App-bar title "Προσθήκη". Each item row keyed `Key('menu-item-<id>')`.

- [ ] **Step 1: Write the failing widget test**

`mobile/test/features/orders/menu_picker_screen_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/menu.dart';
import 'package:orders_app/features/orders/menu_picker_screen.dart';

void main() {
  testWidgets('renders sections + items and pops the tapped item', (tester) async {
    const section = MenuSection(id: 's1', name: 'Ποτά', items: [
      MenuItemOption(id: 'm1', name: 'Νερό', price: 0.5, priceUnit: 'each'),
    ]);
    MenuItemOption? popped;

    await tester.pumpWidget(ProviderScope(
      overrides: [menuSectionsProvider.overrideWith((ref) async => [section])],
      child: MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: ElevatedButton(
              onPressed: () async {
                popped = await Navigator.of(context).push<MenuItemOption>(
                  MaterialPageRoute(builder: (_) => const MenuPickerScreen()),
                );
              },
              child: const Text('open'),
            ),
          ),
        ),
      ),
    ));

    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    expect(find.text('Ποτά'), findsOneWidget);
    expect(find.text('Νερό'), findsOneWidget);

    await tester.tap(find.byKey(const Key('menu-item-m1')));
    await tester.pumpAndSettle();
    expect(popped?.id, 'm1');
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/menu_picker_screen_test.dart
```
Expected: FAIL — `menu_picker_screen.dart` does not exist.

- [ ] **Step 3: Implement the screen**

`mobile/lib/features/orders/menu_picker_screen.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../providers.dart';

final menuSectionsProvider = FutureProvider.autoDispose<List<MenuSection>>(
  (ref) => ref.watch(menuRepositoryProvider).fetchDefaultMenuSections(),
);

class MenuPickerScreen extends ConsumerWidget {
  const MenuPickerScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sectionsAsync = ref.watch(menuSectionsProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Προσθήκη')),
      body: sectionsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (err, _) => Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('Σφάλμα φόρτωσης μενού'),
              const SizedBox(height: 8),
              FilledButton(
                key: const Key('menu-retry'),
                onPressed: () => ref.invalidate(menuSectionsProvider),
                child: const Text('Δοκιμάστε ξανά'),
              ),
            ],
          ),
        ),
        data: (sections) => ListView(
          children: [
            for (final section in sections) ...[
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
                child: Text(section.name,
                    style: Theme.of(context).textTheme.titleMedium),
              ),
              for (final item in section.items)
                ListTile(
                  key: Key('menu-item-${item.id}'),
                  title: Text(item.name),
                  trailing: Text('€${item.price.toStringAsFixed(2)}'),
                  onTap: () => Navigator.of(context).pop(item),
                ),
            ],
          ],
        ),
      ),
    );
  }
}
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/menu_picker_screen_test.dart && flutter analyze
```
Expected: PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/menu_picker_screen.dart mobile/test/features/orders/menu_picker_screen_test.dart
git commit -m "feat(mobile): add menu picker screen"
```

---

## Task 6: Update-order screen

**Files:**
- Create: `mobile/lib/features/orders/update_order_screen.dart`, `mobile/test/features/orders/update_order_screen_test.dart`

**Interfaces:**
- Consumes: `updateOrderControllerProvider` + `UpdateOrderState` (Task 4), `MenuPickerScreen`/`MenuItemOption` (Task 5), `activeOrdersProvider` (2A, to refresh on save).
- Produces: `class UpdateOrderScreen extends ConsumerWidget { const UpdateOrderScreen({required this.orderId}); final String orderId; }` — watches `updateOrderControllerProvider(orderId)`. Loading → spinner; error → message + retry (`ref.invalidate(updateOrderControllerProvider(orderId))`); ready → app-bar title (table name), a list of existing entries each with name + a qty stepper (`Key('qty-<entryId>')` showing the number, `-`/`+` buttons calling `setExistingQuantity`), the pending new entries with their qty + a remove button, an "Add item" button (`Key('add-item')`) that pushes `MenuPickerScreen` and on a returned `MenuItemOption` calls `addPending`, and a Save button (`Key('save-order')`) that calls `save()`; on `true` it invalidates `activeOrdersProvider` and pops. A `saveError` shows a SnackBar/banner; `saving` disables Save.

- [ ] **Step 1: Write the failing widget test**

`mobile/test/features/orders/update_order_screen_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/order_detail.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';
import 'package:orders_app/features/orders/update_order_screen.dart';
import 'package:orders_app/providers.dart';

class _ReadyController extends UpdateOrderController {
  _ReadyController(this._order);
  final OrderDetail _order;
  @override
  UpdateOrderState build(String orderId) => UpdateOrderReady(
        order: _order,
        quantities: {
          for (final g in _order.groups)
            for (final e in g.entries) e.id: e.quantity,
        },
        pending: const [],
      );
}

OrderDetail _order() => OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 2, 'discount': 0.0, 'discountReason': null,
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });

void main() {
  testWidgets('renders existing entries with quantity and a save button', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        updateOrderControllerProvider('5').overrideWith(() => _ReadyController(_order())),
      ],
      child: const MaterialApp(home: UpdateOrderScreen(orderId: '5')),
    ));
    await tester.pump();

    expect(find.text('Νερό'), findsOneWidget);
    expect(find.byKey(const Key('qty-e1')), findsOneWidget);
    expect(find.text('2'), findsWidgets); // the quantity is shown
    expect(find.byKey(const Key('save-order')), findsOneWidget);
    expect(find.byKey(const Key('add-item')), findsOneWidget);
  });
}
```
Note on the family override: if `updateOrderControllerProvider('5').overrideWith(() => _ReadyController(...))` isn't the exact 2.6.1 form for overriding one family instance, use the form that compiles for a `.family` `NotifierProvider` in 2.6.1 (overriding the family with a builder that returns the fake for the argument). Keep the assertions: the existing entry name + `qty-e1` + `save-order` + `add-item` are present.

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/update_order_screen_test.dart
```
Expected: FAIL — `update_order_screen.dart` does not exist.

- [ ] **Step 3: Implement the screen**

`mobile/lib/features/orders/update_order_screen.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../domain/order_detail.dart';
import '../../providers.dart';
import 'menu_picker_screen.dart';
import 'update_order_controller.dart';

class UpdateOrderScreen extends ConsumerWidget {
  const UpdateOrderScreen({required this.orderId, super.key});

  final String orderId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(updateOrderControllerProvider(orderId));
    final controller = ref.read(updateOrderControllerProvider(orderId).notifier);

    return Scaffold(
      appBar: AppBar(
        title: Text(switch (state) {
          UpdateOrderReady(:final order) => order.table.name,
          _ => 'Παραγγελία',
        }),
      ),
      body: switch (state) {
        UpdateOrderLoading() => const Center(child: CircularProgressIndicator()),
        UpdateOrderError(:final message) => Center(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(message),
                const SizedBox(height: 8),
                FilledButton(
                  key: const Key('update-retry'),
                  onPressed: () =>
                      ref.invalidate(updateOrderControllerProvider(orderId)),
                  child: const Text('Δοκιμάστε ξανά'),
                ),
              ],
            ),
          ),
        UpdateOrderReady() => _ReadyBody(orderId: orderId, state: state, controller: controller),
      },
    );
  }
}

class _ReadyBody extends ConsumerWidget {
  const _ReadyBody({
    required this.orderId,
    required this.state,
    required this.controller,
  });

  final String orderId;
  final UpdateOrderReady state;
  final UpdateOrderController controller;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return Column(
      children: [
        Expanded(
          child: ListView(
            children: [
              for (final group in state.order.groups)
                for (final entry in group.entries)
                  ListTile(
                    title: Text(entry.menuItem.name),
                    trailing: _Stepper(
                      keyValue: 'qty-${entry.id}',
                      quantity: state.quantities[entry.id] ?? entry.quantity,
                      onChanged: (q) => controller.setExistingQuantity(entry.id, q),
                    ),
                  ),
              if (state.pending.isNotEmpty) const Divider(),
              for (var i = 0; i < state.pending.length; i++)
                ListTile(
                  leading: const Icon(Icons.fiber_new),
                  title: Text(state.pending[i].name),
                  trailing: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      _Stepper(
                        keyValue: 'pending-qty-$i',
                        quantity: state.pending[i].quantity,
                        onChanged: (q) => controller.setPendingQuantity(i, q),
                      ),
                      IconButton(
                        icon: const Icon(Icons.delete_outline),
                        onPressed: () => controller.removePending(i),
                      ),
                    ],
                  ),
                ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: OutlinedButton.icon(
                  key: const Key('add-item'),
                  icon: const Icon(Icons.add),
                  label: const Text('Προσθήκη είδους'),
                  onPressed: () async {
                    final picked = await Navigator.of(context).push<MenuItemOption>(
                      MaterialPageRoute(builder: (_) => const MenuPickerScreen()),
                    );
                    if (picked != null) controller.addPending(picked);
                  },
                ),
              ),
            ],
          ),
        ),
        SafeArea(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const Key('save-order'),
                onPressed: state.saving
                    ? null
                    : () async {
                        final ok = await controller.save();
                        if (!context.mounted) return;
                        if (ok) {
                          ref.invalidate(activeOrdersProvider);
                          Navigator.of(context).pop();
                        } else {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text(state.saveError ?? 'Σφάλμα αποθήκευσης')),
                          );
                        }
                      },
                child: state.saving
                    ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Text('Αποθήκευση'),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

class _Stepper extends StatelessWidget {
  const _Stepper({required this.keyValue, required this.quantity, required this.onChanged});

  final String keyValue;
  final int quantity;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    return Row(
      key: Key(keyValue),
      mainAxisSize: MainAxisSize.min,
      children: [
        IconButton(icon: const Icon(Icons.remove), onPressed: () => onChanged(quantity - 1)),
        Text('$quantity'),
        IconButton(icon: const Icon(Icons.add), onPressed: () => onChanged(quantity + 1)),
      ],
    );
  }
}
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/update_order_screen_test.dart && flutter analyze
```
Expected: PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/update_order_screen.dart mobile/test/features/orders/update_order_screen_test.dart
git commit -m "feat(mobile): add update-order screen (edit quantities + add items)"
```

---

## Task 7: Home row → navigate to update-order

**Files:**
- Modify: `mobile/lib/features/orders/order_list_screen.dart`
- Create: `mobile/test/features/orders/order_list_navigation_test.dart`

**Interfaces:**
- Consumes: `UpdateOrderScreen` (Task 6), `OrderSummary`.
- Produces: each order row in `OrderListScreen` becomes tappable (`onTap`) and pushes `UpdateOrderScreen(orderId: order.id)`. Keep the existing list/loading/error/logout behavior intact.

- [ ] **Step 1: Write the failing widget test**

`mobile/test/features/orders/order_list_navigation_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/models.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';
import 'package:orders_app/providers.dart';

// Keep the update screen from doing real work when navigated to: force its
// controller into a simple loading state for any order id.
class _LoadingController extends UpdateOrderController {
  @override
  UpdateOrderState build(String orderId) => const UpdateOrderLoading();
}

void main() {
  testWidgets('tapping an order navigates to the update screen', (tester) async {
    final orders = [
      OrderSummary(id: '5', status: 'OPEN', price: 12.0, createdAt: DateTime(2026, 9, 18), table: const RestaurantTable(id: '3', name: 'A3')),
    ];

    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => orders),
        updateOrderControllerProvider('5').overrideWith(_LoadingController.new),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    await tester.tap(find.text('A3'));
    await tester.pumpAndSettle();

    // The update screen's loading spinner is now shown (we've left the list).
    expect(find.byType(OrderListScreen), findsNothing);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });
}
```
Note: if overriding a single family instance isn't the exact 2.6.1 form, override the whole `updateOrderControllerProvider` family with a builder returning `_LoadingController` for any arg. The assertion that matters: after tapping the row, we navigated away from `OrderListScreen`.

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/order_list_navigation_test.dart
```
Expected: FAIL — rows aren't tappable / no navigation (or `UpdateOrderScreen` not imported yet).

- [ ] **Step 3: Wire the navigation**

In `mobile/lib/features/orders/order_list_screen.dart`, import the update screen and add `onTap` to the order `ListTile` (keep title/trailing as-is):
```dart
import 'update_order_screen.dart';
```
On the order row `ListTile`, add:
```dart
                    onTap: () => Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => UpdateOrderScreen(orderId: o.id),
                      ),
                    ),
```

- [ ] **Step 4: Run the test + FULL suite + analyze**

```bash
cd mobile && flutter test test/features/orders/order_list_navigation_test.dart && flutter test && flutter analyze
```
Expected: the navigation test passes; the full suite is green; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/order_list_screen.dart mobile/test/features/orders/order_list_navigation_test.dart
git commit -m "feat(mobile): open update-order screen when tapping an order"
```

---

## Post-implementation verification

- [ ] **Full headless suite green:** `cd mobile && flutter test`.
- [ ] **Analyzer clean:** `cd mobile && flutter analyze`.
- [ ] **(Optional, manual) Live check** with DDEV up + the iOS Simulator: `cd mobile && flutter run`, log in, tap an order, change a quantity, add an item from the menu, Save — confirm it returns to the home list and (reopening the order) the change persisted. Confirmed against the real backend, this exercises `order(id)`, `menuSections`, and `updateOrder` end-to-end.

## Handoff to later sub-plans
- 2B deferred (do in a later increment): order-entry **extras**, **discounts**, formal **cancellations** (vs. the qty-0 void used here), **weight** for kg-priced items, **transfer-entry**, and the **payment** screen.
- Still outstanding from 2A (carry in): the **401 → clear token → login** global handler (this screen's error path shows a retry; a 401 there should also route to login).
- 2C: on-device ePOS **receipt rendering** + `createPrintJob`.
