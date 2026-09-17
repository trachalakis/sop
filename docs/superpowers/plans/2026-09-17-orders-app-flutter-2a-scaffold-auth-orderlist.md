# Orders App Flutter Rewrite — Sub-Plan 2A: Scaffold + Auth + Order List

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stand up the Flutter app (iOS + Android) with a token-authenticated GraphQL-over-HTTP client, secure token storage, a login screen, and an order-list (home) screen that reads `activeOrders` from the real backend — a runnable, log-in-able app.

**Architecture:** A new Flutter project in `mobile/` (monorepo). A thin GraphQL-over-HTTP client (`package:http`) targets the merged backend: `POST /api/login` (unauthenticated, login mutation) and `POST /api/graph-ql` (Bearer token). State via Riverpod; the token lives in `flutter_secure_storage` behind a `TokenStore` interface. Repositories depend on abstractions so every unit is testable headless with `flutter test` (no device needed).

**Tech Stack:** Flutter stable 3.47.x / Dart 3.13.x, flutter_riverpod, http, flutter_secure_storage, flutter_test.

**Spec:** `docs/superpowers/specs/2026-09-16-orders-app-flutter-rewrite-design.md` (this sub-plan implements §5 app structure, §7 login + order-list rows, §8 error handling, §9 testing — for the auth + order-list slice only).

**Backend it targets (already merged to `main`):**
- Login (no token): `POST https://sop.ddev.site/api/login`, body `{"query":"mutation($e:String!,$p:String!,$d:String){login(emailAddress:$e,password:$p,deviceName:$d){token user{id fullName}}}","variables":{"e":...,"p":...,"d":...}}`. Returns `data.login.{token,user}`; invalid creds → `errors` + null `login`; a non-`terminal`/`webmaster` user → `errors` ("not permitted") + null `login`.
- Authenticated ops: `POST https://sop.ddev.site/api/graph-ql`, header `Authorization: Bearer <token>`. Missing/invalid token → HTTP 401; valid token lacking the role → HTTP 403.
- Order list query: `{ activeOrders { id status price createdAt table { id name } } }` → `data.activeOrders` (array). `createdAt` is a string `"yyyy-MM-dd HH:mm:ss"`; `id` is a string; `price` is a number.
- Logout: `mutation { logout }` to `/api/graph-ql` with the Bearer token → `data.logout` boolean.

## Global Constraints

- **App location:** everything for this plan lives under `mobile/` in this repo. All Flutter/Dart commands run from `mobile/` (e.g. `cd mobile && flutter test`).
- **Flutter/Dart:** stable channel, Flutter 3.47.x, Dart 3.13.x (already installed). Do not change the channel.
- **Verification is headless:** every task's tests run via `cd mobile && flutter test` (Dart VM, no device/simulator). Keep `cd mobile && flutter analyze` clean (zero issues) before each commit.
- **Transport:** a hand-rolled GraphQL-over-HTTP client on `package:http`, behind abstractions — NOT `graphql_flutter`. Two endpoints: `/api/login` (no token) and `/api/graph-ql` (Bearer).
- **State management:** `flutter_riverpod` (non-codegen `Notifier`/`Provider`/`FutureProvider` APIs). **Secure storage:** `flutter_secure_storage` behind a `TokenStore` interface, with an `InMemoryTokenStore` for tests.
- **API base URL:** `const String.fromEnvironment('API_BASE_URL', defaultValue: 'https://sop.ddev.site')` in `AppConfig` — overridable via `--dart-define=API_BASE_URL=...`.
- **GraphQL documents** must match the shapes in "Backend it targets" verbatim.
- **Dart package name:** `orders_app`. **Bundle org:** `gr.trachalakis`.
- **Do not touch** the PHP backend or any file outside `mobile/` (except this repo's root `.gitignore` is NOT modified — `flutter create` writes `mobile/.gitignore`).
- Pre-existing unrelated uncommitted files may exist in the repo root working tree; never stage or commit them. Each commit stages only files under `mobile/` that the task names.

---

## File Structure (created across this plan, all under `mobile/`)

```
mobile/
  pubspec.yaml                      # deps (Task 1)
  analysis_options.yaml             # lints (Task 1)
  lib/
    main.dart                       # app root + auth-gated routing (Task 10)
    core/
      app_config.dart               # base URL, endpoint paths (Task 2)
      result.dart                   # Result<T> success/failure (Task 2)
      graphql_client.dart           # http-based GraphQL client + GraphQlException (Task 3)
    data/
      token_store.dart              # TokenStore interface + Secure + InMemory impls (Task 4)
    domain/
      models.dart                   # AppUser, RestaurantTable, OrderSummary (Task 5)
    features/
      auth/
        auth_repository.dart        # login/logout/currentToken (Task 6)
        auth_controller.dart        # AuthState + AuthController + provider (Task 6)
        login_screen.dart           # login UI (Task 8)
      orders/
        orders_repository.dart      # fetchActiveOrders (Task 7)
        orders_providers.dart       # activeOrdersProvider (Task 7)
        order_list_screen.dart      # home UI (Task 9)
    providers.dart                  # graphQlClientProvider, tokenStoreProvider, repo providers (Tasks 3,4,6,7)
  test/
    core/graphql_client_test.dart
    data/token_store_test.dart
    domain/models_test.dart
    features/auth/auth_repository_test.dart
    features/auth/auth_controller_test.dart
    features/orders/orders_repository_test.dart
    features/auth/login_screen_test.dart
    features/orders/order_list_screen_test.dart
    app_test.dart
```

Note on `providers.dart`: it accumulates provider declarations across tasks. Each task that introduces a provider adds it there (additively) — later tasks must not remove earlier providers.

---

## Task 1: Scaffold the Flutter project

**Files:**
- Create (via `flutter create`): the `mobile/` project tree.
- Modify: `mobile/pubspec.yaml` (add dependencies), `mobile/analysis_options.yaml` (lints).
- Delete: `mobile/test/widget_test.dart` (the default counter test, which won't compile after we strip the counter app).
- Replace: `mobile/lib/main.dart` with a minimal placeholder (real root comes in Task 10).

**Interfaces:**
- Produces: a compiling Flutter project under `mobile/` with `flutter_riverpod`, `http`, `flutter_secure_storage` in `pubspec.yaml`; `flutter test` and `flutter analyze` both pass on an empty/placeholder app.

- [ ] **Step 1: Create the project**

From the repo root:
```bash
flutter create --project-name orders_app --org gr.trachalakis --platforms ios,android mobile
```
Expected: `mobile/` created with `lib/main.dart`, `test/widget_test.dart`, `ios/`, `android/`, `pubspec.yaml`.

- [ ] **Step 2: Add dependencies**

```bash
cd mobile && flutter pub add flutter_riverpod http flutter_secure_storage
```
Expected: `pubspec.yaml` gains these under `dependencies:` and `flutter pub get` resolves successfully. (Versions are whatever the resolver picks for Dart 3.13 — do not hand-pin.)

- [ ] **Step 3: Tighten lints**

Replace `mobile/analysis_options.yaml` with:
```yaml
include: package:flutter_lints/flutter.yaml

linter:
  rules:
    prefer_const_constructors: true
    prefer_final_locals: true
    avoid_print: true
```

- [ ] **Step 4: Replace the default app with a placeholder**

Overwrite `mobile/lib/main.dart`:
```dart
import 'package:flutter/material.dart';

void main() {
  runApp(const OrdersApp());
}

class OrdersApp extends StatelessWidget {
  const OrdersApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'Orders',
      theme: ThemeData(useMaterial3: true, colorSchemeSeed: Colors.indigo),
      home: const Scaffold(body: Center(child: Text('Orders App'))),
    );
  }
}
```

- [ ] **Step 5: Remove the default counter test**

```bash
rm mobile/test/widget_test.dart
```
(The default test references the counter app we just deleted and would fail to compile.)

- [ ] **Step 6: Verify analyze + test are clean**

```bash
cd mobile && flutter analyze
```
Expected: `No issues found!`
```bash
cd mobile && flutter test
```
Expected: `No tests ran.` (or a "no tests found" success) — there are no tests yet, and the command exits 0. If it exits non-zero due to "no tests", add a trivial `test/placeholder_test.dart` with `void main() { test('boots', () { expect(1, 1); }); }` (import `package:flutter_test/flutter_test.dart`) and re-run; keep it until Task 2 adds real tests, then delete it in Task 2's commit.

- [ ] **Step 7: Commit**

```bash
git add mobile
git commit -m "chore(mobile): scaffold Flutter app with riverpod, http, secure_storage"
```

---

## Task 2: Core — AppConfig + Result

**Files:**
- Create: `mobile/lib/core/app_config.dart`, `mobile/lib/core/result.dart`, `mobile/test/core/result_test.dart`
- Delete (if present): `mobile/test/placeholder_test.dart` (from Task 1 Step 6)

**Interfaces:**
- Produces:
  - `AppConfig.baseUrl` (String), `AppConfig.loginPath` (`'/api/login'`), `AppConfig.graphQlPath` (`'/api/graph-ql'`).
  - `sealed class Result<T>` with `Success<T>(T value)` and `Failure<T>(String message)`; helpers `bool get isSuccess`, `T? get valueOrNull`.

- [ ] **Step 1: Write the failing test**

`mobile/test/core/result_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/core/result.dart';

void main() {
  test('Success carries the value and reports success', () {
    const Result<int> r = Success(42);
    expect(r.isSuccess, isTrue);
    expect(r.valueOrNull, 42);
  });

  test('Failure carries a message and reports not-success', () {
    const Result<int> r = Failure('boom');
    expect(r.isSuccess, isFalse);
    expect(r.valueOrNull, isNull);
    expect((r as Failure).message, 'boom');
  });
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mobile && flutter test test/core/result_test.dart
```
Expected: FAIL — `orders_app/core/result.dart` does not exist (compile error).

- [ ] **Step 3: Implement AppConfig and Result**

`mobile/lib/core/app_config.dart`:
```dart
/// Static app configuration. Override the base URL at build/run time with
/// `--dart-define=API_BASE_URL=https://your-host`.
class AppConfig {
  const AppConfig._();

  static const String baseUrl =
      String.fromEnvironment('API_BASE_URL', defaultValue: 'https://sop.ddev.site');

  static const String loginPath = '/api/login';
  static const String graphQlPath = '/api/graph-ql';
}
```

`mobile/lib/core/result.dart`:
```dart
sealed class Result<T> {
  const Result();

  bool get isSuccess => this is Success<T>;
  T? get valueOrNull => this is Success<T> ? (this as Success<T>).value : null;
}

class Success<T> extends Result<T> {
  const Success(this.value);
  final T value;
}

class Failure<T> extends Result<T> {
  const Failure(this.message);
  final String message;
}
```

- [ ] **Step 4: Delete the placeholder test if it exists**

```bash
rm -f mobile/test/placeholder_test.dart
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mobile && flutter test test/core/result_test.dart && flutter analyze
```
Expected: test PASS; analyze `No issues found!`

- [ ] **Step 6: Commit**

```bash
git add mobile/lib/core mobile/test/core
git rm --cached mobile/test/placeholder_test.dart 2>/dev/null || true
git commit -m "feat(mobile): add AppConfig and Result core types"
```

---

## Task 3: GraphQL-over-HTTP client

**Files:**
- Create: `mobile/lib/core/graphql_client.dart`, `mobile/test/core/graphql_client_test.dart`
- Create/Modify: `mobile/lib/providers.dart` (add `graphQlClientProvider`)

**Interfaces:**
- Consumes: `AppConfig` (Task 2), `package:http`.
- Produces:
  - `class GraphQlException implements Exception { final String message; final int? statusCode; }`
  - `class GraphQlClient { GraphQlClient({required String baseUrl, http.Client? httpClient}); Future<Map<String,dynamic>> execute(String path, {required String query, Map<String,dynamic>? variables, String? bearerToken}); }` — POSTs `{query, variables}` JSON; sets `Authorization: Bearer` when `bearerToken != null`; throws `GraphQlException('Unauthorized', statusCode:401)` on 401, `GraphQlException('Forbidden', statusCode:403)` on 403, a generic `GraphQlException` on other `>=400`, and a `GraphQlException` carrying the first GraphQL error message when the body has a non-null `errors`; otherwise returns `data` (a `Map`, `{}` if null).
  - `final graphQlClientProvider = Provider<GraphQlClient>(...)` in `providers.dart`.

- [ ] **Step 1: Write the failing test**

`mobile/test/core/graphql_client_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';

void main() {
  GraphQlClient clientReturning(http.Response Function(http.Request) handler) {
    return GraphQlClient(baseUrl: 'https://example.test', httpClient: MockClient((req) async => handler(req)));
  }

  test('returns data map on success and sends bearer header', () async {
    late http.Request captured;
    final client = clientReturning((req) {
      captured = req;
      return http.Response(jsonEncode({'data': {'activeUser': {'id': '1'}}}), 200,
          headers: {'content-type': 'application/json'});
    });

    final data = await client.execute('/api/graph-ql',
        query: '{ activeUser { id } }', bearerToken: 'tok123');

    expect(data['activeUser']['id'], '1');
    expect(captured.headers['Authorization'], 'Bearer tok123');
    expect(jsonDecode(captured.body)['query'], '{ activeUser { id } }');
  });

  test('throws Unauthorized on 401', () async {
    final client = clientReturning((_) => http.Response('{"error":"Unauthorized"}', 401));
    expect(
      () => client.execute('/api/graph-ql', query: '{x}', bearerToken: 'bad'),
      throwsA(isA<GraphQlException>().having((e) => e.statusCode, 'statusCode', 401)),
    );
  });

  test('throws with the first GraphQL error message', () async {
    final client = clientReturning((_) => http.Response(
        jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200));
    expect(
      () => client.execute('/api/login', query: 'mutation{login}'),
      throwsA(isA<GraphQlException>().having((e) => e.message, 'message', 'Invalid credentials.')),
    );
  });

  test('omits Authorization header when no token given', () async {
    late http.Request captured;
    final client = clientReturning((req) {
      captured = req;
      return http.Response(jsonEncode({'data': {}}), 200);
    });
    await client.execute('/api/login', query: 'mutation{login}');
    expect(captured.headers.containsKey('Authorization'), isFalse);
  });
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mobile && flutter test test/core/graphql_client_test.dart
```
Expected: FAIL — `graphql_client.dart` does not exist.

- [ ] **Step 3: Implement the client**

`mobile/lib/core/graphql_client.dart`:
```dart
import 'dart:convert';
import 'package:http/http.dart' as http;

class GraphQlException implements Exception {
  const GraphQlException(this.message, {this.statusCode});
  final String message;
  final int? statusCode;

  @override
  String toString() => 'GraphQlException($statusCode): $message';
}

class GraphQlClient {
  GraphQlClient({required this.baseUrl, http.Client? httpClient})
      : _http = httpClient ?? http.Client();

  final String baseUrl;
  final http.Client _http;

  Future<Map<String, dynamic>> execute(
    String path, {
    required String query,
    Map<String, dynamic>? variables,
    String? bearerToken,
  }) async {
    final uri = Uri.parse('$baseUrl$path');
    final headers = <String, String>{'Content-Type': 'application/json'};
    if (bearerToken != null) {
      headers['Authorization'] = 'Bearer $bearerToken';
    }

    final http.Response resp;
    try {
      resp = await _http.post(
        uri,
        headers: headers,
        body: jsonEncode({
          'query': query,
          if (variables != null) 'variables': variables,
        }),
      );
    } catch (e) {
      throw GraphQlException('Network error: $e');
    }

    if (resp.statusCode == 401) {
      throw const GraphQlException('Unauthorized', statusCode: 401);
    }
    if (resp.statusCode == 403) {
      throw const GraphQlException('Forbidden', statusCode: 403);
    }
    if (resp.statusCode >= 400) {
      throw GraphQlException('HTTP ${resp.statusCode}', statusCode: resp.statusCode);
    }

    final Map<String, dynamic> decoded;
    try {
      decoded = jsonDecode(resp.body) as Map<String, dynamic>;
    } catch (_) {
      throw const GraphQlException('Malformed response');
    }

    final errors = decoded['errors'];
    if (errors is List && errors.isNotEmpty) {
      final first = errors.first;
      final message = first is Map && first['message'] != null
          ? first['message'].toString()
          : 'GraphQL error';
      throw GraphQlException(message);
    }

    return (decoded['data'] as Map<String, dynamic>?) ?? <String, dynamic>{};
  }
}
```

- [ ] **Step 4: Add the provider**

Create `mobile/lib/providers.dart`:
```dart
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/app_config.dart';
import 'core/graphql_client.dart';

final graphQlClientProvider = Provider<GraphQlClient>(
  (ref) => GraphQlClient(baseUrl: AppConfig.baseUrl),
);
```

- [ ] **Step 5: Run the test + analyze**

```bash
cd mobile && flutter test test/core/graphql_client_test.dart && flutter analyze
```
Expected: 4 tests PASS; analyze clean.

- [ ] **Step 6: Commit**

```bash
git add mobile/lib/core/graphql_client.dart mobile/lib/providers.dart mobile/test/core/graphql_client_test.dart
git commit -m "feat(mobile): add GraphQL-over-HTTP client and provider"
```

---

## Task 4: TokenStore

**Files:**
- Create: `mobile/lib/data/token_store.dart`, `mobile/test/data/token_store_test.dart`
- Modify: `mobile/lib/providers.dart` (add `tokenStoreProvider`)

**Interfaces:**
- Consumes: `flutter_secure_storage`.
- Produces:
  - `abstract interface class TokenStore { Future<String?> read(); Future<void> write(String token); Future<void> clear(); }`
  - `class SecureTokenStore implements TokenStore` — uses `FlutterSecureStorage` (key `'orders_app_token'`); constructor accepts an optional `FlutterSecureStorage` for injection.
  - `class InMemoryTokenStore implements TokenStore` — holds the token in a field; for tests.
  - `final tokenStoreProvider = Provider<TokenStore>((ref) => SecureTokenStore());` in `providers.dart`.

- [ ] **Step 1: Write the failing test**

`mobile/test/data/token_store_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/data/token_store.dart';

void main() {
  test('InMemoryTokenStore round-trips and clears', () async {
    final TokenStore store = InMemoryTokenStore();

    expect(await store.read(), isNull);

    await store.write('abc');
    expect(await store.read(), 'abc');

    await store.clear();
    expect(await store.read(), isNull);
  });
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mobile && flutter test test/data/token_store_test.dart
```
Expected: FAIL — `token_store.dart` does not exist.

- [ ] **Step 3: Implement the store**

`mobile/lib/data/token_store.dart`:
```dart
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

abstract interface class TokenStore {
  Future<String?> read();
  Future<void> write(String token);
  Future<void> clear();
}

class SecureTokenStore implements TokenStore {
  SecureTokenStore([FlutterSecureStorage? storage])
      : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;
  static const _key = 'orders_app_token';

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String token) => _storage.write(key: _key, value: token);

  @override
  Future<void> clear() => _storage.delete(key: _key);
}

class InMemoryTokenStore implements TokenStore {
  String? _token;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String token) async => _token = token;

  @override
  Future<void> clear() async => _token = null;
}
```

- [ ] **Step 4: Add the provider**

Append to `mobile/lib/providers.dart`:
```dart
import 'data/token_store.dart';
```
(add with the other imports at the top), and:
```dart
final tokenStoreProvider = Provider<TokenStore>((ref) => SecureTokenStore());
```

- [ ] **Step 5: Run the test + analyze**

```bash
cd mobile && flutter test test/data/token_store_test.dart && flutter analyze
```
Expected: PASS; analyze clean.

- [ ] **Step 6: Commit**

```bash
git add mobile/lib/data mobile/lib/providers.dart mobile/test/data
git commit -m "feat(mobile): add TokenStore (secure + in-memory) and provider"
```

---

## Task 5: Domain models

**Files:**
- Create: `mobile/lib/domain/models.dart`, `mobile/test/domain/models_test.dart`

**Interfaces:**
- Produces (all with `const` constructors and `fromJson` factories):
  - `class AppUser { final String id; final String fullName; }` — `AppUser.fromJson(Map<String,dynamic>)`.
  - `class RestaurantTable { final String id; final String name; }` — `RestaurantTable.fromJson(...)`.
  - `class OrderSummary { final String id; final String status; final double price; final DateTime createdAt; final RestaurantTable? table; }` — `OrderSummary.fromJson(...)`; `table` is null for take-away orders. `price` parses from `num`; `createdAt` parses `"yyyy-MM-dd HH:mm:ss"` via `DateTime.parse`.

- [ ] **Step 1: Write the failing test**

`mobile/test/domain/models_test.dart`:
```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/models.dart';

void main() {
  test('AppUser.fromJson', () {
    final u = AppUser.fromJson({'id': '7', 'fullName': 'Maria'});
    expect(u.id, '7');
    expect(u.fullName, 'Maria');
  });

  test('OrderSummary.fromJson with a table', () {
    final o = OrderSummary.fromJson({
      'id': '12',
      'status': 'OPEN',
      'price': 23.5,
      'createdAt': '2026-09-17 14:30:00',
      'table': {'id': '3', 'name': 'A3'},
    });
    expect(o.id, '12');
    expect(o.status, 'OPEN');
    expect(o.price, 23.5);
    expect(o.createdAt, DateTime(2026, 9, 17, 14, 30, 0));
    expect(o.table!.name, 'A3');
  });

  test('OrderSummary.fromJson with null table (take-away) and int price', () {
    final o = OrderSummary.fromJson({
      'id': '9',
      'status': 'OPEN',
      'price': 10,
      'createdAt': '2026-09-17 09:05:00',
      'table': null,
    });
    expect(o.table, isNull);
    expect(o.price, 10.0);
  });
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mobile && flutter test test/domain/models_test.dart
```
Expected: FAIL — `models.dart` does not exist.

- [ ] **Step 3: Implement the models**

`mobile/lib/domain/models.dart`:
```dart
class AppUser {
  const AppUser({required this.id, required this.fullName});

  final String id;
  final String fullName;

  factory AppUser.fromJson(Map<String, dynamic> json) => AppUser(
        id: json['id'].toString(),
        fullName: (json['fullName'] as String?) ?? '',
      );
}

class RestaurantTable {
  const RestaurantTable({required this.id, required this.name});

  final String id;
  final String name;

  factory RestaurantTable.fromJson(Map<String, dynamic> json) => RestaurantTable(
        id: json['id'].toString(),
        name: (json['name'] as String?) ?? '',
      );
}

class OrderSummary {
  const OrderSummary({
    required this.id,
    required this.status,
    required this.price,
    required this.createdAt,
    this.table,
  });

  final String id;
  final String status;
  final double price;
  final DateTime createdAt;
  final RestaurantTable? table;

  bool get isTakeAway => table == null;

  factory OrderSummary.fromJson(Map<String, dynamic> json) => OrderSummary(
        id: json['id'].toString(),
        status: (json['status'] as String?) ?? '',
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        createdAt: DateTime.parse(json['createdAt'] as String),
        table: json['table'] == null
            ? null
            : RestaurantTable.fromJson(json['table'] as Map<String, dynamic>),
      );
}
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/domain/models_test.dart && flutter analyze
```
Expected: 3 tests PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/domain mobile/test/domain
git commit -m "feat(mobile): add AppUser, RestaurantTable, OrderSummary models"
```

---

## Task 6: Auth repository + controller

**Files:**
- Create: `mobile/lib/features/auth/auth_repository.dart`, `mobile/lib/features/auth/auth_controller.dart`, `mobile/test/features/auth/auth_repository_test.dart`, `mobile/test/features/auth/auth_controller_test.dart`
- Modify: `mobile/lib/providers.dart` (add `authRepositoryProvider`, `authControllerProvider`)

**Interfaces:**
- Consumes: `GraphQlClient` (Task 3), `TokenStore` (Task 4), `AppUser` (Task 5), `AppConfig`.
- Produces:
  - `class AuthRepository { AuthRepository(this._client, this._tokenStore); Future<AppUser> login(String email, String password, {String? deviceName}); Future<void> logout(); Future<String?> currentToken(); }`
    - `login` POSTs the login mutation to `AppConfig.loginPath` (no token). On success stores the token and returns the `AppUser`. If `data.login` is null it throws `GraphQlException` (the client already throws on `errors`).
    - `logout` reads the token; if present, best-effort POSTs `mutation { logout }` to `AppConfig.graphQlPath` with the Bearer token (swallowing any error), then clears the store.
  - `sealed class AuthState` with `AuthUnknown`, `AuthLoading`, `AuthUnauthenticated({String? error})`, `AuthAuthenticated(AppUser user)`.
  - `class AuthController extends Notifier<AuthState>` with `build()` → `AuthUnknown()`, `Future<void> restore()`, `Future<void> login(String email, String password)`, `Future<void> logout()`.
  - Providers: `authRepositoryProvider`, `authControllerProvider` (`NotifierProvider<AuthController, AuthState>`).

- [ ] **Step 1: Write the failing repository test**

`mobile/test/features/auth/auth_repository_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/auth/auth_repository.dart';

void main() {
  test('login stores the token and returns the user', () async {
    final store = InMemoryTokenStore();
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        expect(req.url.path, '/api/login');
        expect(req.headers.containsKey('Authorization'), isFalse);
        return http.Response(
          jsonEncode({'data': {'login': {'token': 'T-1', 'user': {'id': '1', 'fullName': 'Boss'}}}}),
          200,
        );
      }),
    );
    final repo = AuthRepository(client, store);

    final user = await repo.login('boss@example.test', 'pw', deviceName: 'iPhone');

    expect(user.fullName, 'Boss');
    expect(await store.read(), 'T-1');
  });

  test('login propagates invalid-credentials error and stores no token', () async {
    final store = InMemoryTokenStore();
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response(
          jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200)),
    );
    final repo = AuthRepository(client, store);

    await expectLater(
      repo.login('x@example.test', 'bad'),
      throwsA(isA<GraphQlException>()),
    );
    expect(await store.read(), isNull);
  });

  test('logout clears the token even if the server call fails', () async {
    final store = InMemoryTokenStore();
    await store.write('T-9');
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response('boom', 500)),
    );
    final repo = AuthRepository(client, store);

    await repo.logout();

    expect(await store.read(), isNull);
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/auth/auth_repository_test.dart
```
Expected: FAIL — `auth_repository.dart` does not exist.

- [ ] **Step 3: Implement the repository**

`mobile/lib/features/auth/auth_repository.dart`:
```dart
import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/models.dart';

const _loginMutation = r'''
mutation($e: String!, $p: String!, $d: String) {
  login(emailAddress: $e, password: $p, deviceName: $d) {
    token
    user { id fullName }
  }
}
''';

const _logoutMutation = 'mutation { logout }';

class AuthRepository {
  AuthRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  Future<String?> currentToken() => _tokenStore.read();

  Future<AppUser> login(String email, String password, {String? deviceName}) async {
    final data = await _client.execute(
      AppConfig.loginPath,
      query: _loginMutation,
      variables: {'e': email, 'p': password, 'd': deviceName},
    );
    final login = data['login'] as Map<String, dynamic>?;
    if (login == null) {
      throw const GraphQlException('Login failed');
    }
    await _tokenStore.write(login['token'] as String);
    return AppUser.fromJson(login['user'] as Map<String, dynamic>);
  }

  Future<void> logout() async {
    final token = await _tokenStore.read();
    if (token != null) {
      try {
        await _client.execute(AppConfig.graphQlPath,
            query: _logoutMutation, bearerToken: token);
      } catch (_) {
        // Best-effort server revoke; always clear locally below.
      }
    }
    await _tokenStore.clear();
  }
}
```

- [ ] **Step 4: Write the failing controller test**

`mobile/test/features/auth/auth_controller_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/providers.dart';

ProviderContainer containerWith(http.Client mock, TokenStore store) {
  return ProviderContainer(overrides: [
    graphQlClientProvider.overrideWithValue(
        GraphQlClient(baseUrl: 'https://example.test', httpClient: mock)),
    tokenStoreProvider.overrideWithValue(store),
  ]);
}

void main() {
  test('successful login moves state to AuthAuthenticated', () async {
    final c = containerWith(
      MockClient((_) async => http.Response(
          jsonEncode({'data': {'login': {'token': 'T', 'user': {'id': '1', 'fullName': 'Boss'}}}}), 200)),
      InMemoryTokenStore(),
    );
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).login('a@b.c', 'pw');

    final state = c.read(authControllerProvider);
    expect(state, isA<AuthAuthenticated>());
    expect((state as AuthAuthenticated).user.fullName, 'Boss');
  });

  test('failed login moves state to AuthUnauthenticated with an error', () async {
    final c = containerWith(
      MockClient((_) async => http.Response(
          jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200)),
      InMemoryTokenStore(),
    );
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).login('a@b.c', 'bad');

    final state = c.read(authControllerProvider);
    expect(state, isA<AuthUnauthenticated>());
    expect((state as AuthUnauthenticated).error, contains('Invalid credentials'));
  });

  test('restore with a stored token authenticates', () async {
    final store = InMemoryTokenStore();
    await store.write('T-existing');
    final c = containerWith(MockClient((_) async => http.Response('{}', 200)), store);
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).restore();

    expect(c.read(authControllerProvider), isA<AuthAuthenticated>());
  });

  test('restore with no token is unauthenticated', () async {
    final c = containerWith(MockClient((_) async => http.Response('{}', 200)), InMemoryTokenStore());
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).restore();

    expect(c.read(authControllerProvider), isA<AuthUnauthenticated>());
  });
}
```

Note: `restore` authenticates purely from the presence of a stored token (it does not need the user's full profile for this slice); it sets an `AuthAuthenticated` with a minimal placeholder user (`id` empty, `fullName` empty) — the login flow provides the real user. A later sub-plan can fetch `activeUser` on restore.

- [ ] **Step 5: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/auth/auth_controller_test.dart
```
Expected: FAIL — `auth_controller.dart` does not exist.

- [ ] **Step 6: Implement the controller + providers**

`mobile/lib/features/auth/auth_controller.dart`:
```dart
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/models.dart';
import '../../providers.dart';

sealed class AuthState {
  const AuthState();
}

class AuthUnknown extends AuthState {
  const AuthUnknown();
}

class AuthLoading extends AuthState {
  const AuthLoading();
}

class AuthUnauthenticated extends AuthState {
  const AuthUnauthenticated({this.error});
  final String? error;
}

class AuthAuthenticated extends AuthState {
  const AuthAuthenticated(this.user);
  final AppUser user;
}

class AuthController extends Notifier<AuthState> {
  @override
  AuthState build() => const AuthUnknown();

  Future<void> restore() async {
    final repo = ref.read(authRepositoryProvider);
    final token = await repo.currentToken();
    state = token == null
        ? const AuthUnauthenticated()
        : const AuthAuthenticated(AppUser(id: '', fullName: ''));
  }

  Future<void> login(String email, String password) async {
    state = const AuthLoading();
    try {
      final user = await ref.read(authRepositoryProvider).login(email, password);
      state = AuthAuthenticated(user);
    } catch (e) {
      final message = e is Exception ? e.toString() : 'Login failed';
      state = AuthUnauthenticated(error: _clean(message));
    }
  }

  Future<void> logout() async {
    await ref.read(authRepositoryProvider).logout();
    state = const AuthUnauthenticated();
  }

  String _clean(String raw) =>
      raw.replaceFirst(RegExp(r'^GraphQlException\([^)]*\):\s*'), '');
}
```

Append to `mobile/lib/providers.dart` (imports at top, providers below the existing ones):
```dart
import 'features/auth/auth_repository.dart';
import 'features/auth/auth_controller.dart';
```
```dart
final authRepositoryProvider = Provider<AuthRepository>(
  (ref) => AuthRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);

final authControllerProvider =
    NotifierProvider<AuthController, AuthState>(AuthController.new);
```

- [ ] **Step 7: Run both auth test files + analyze**

```bash
cd mobile && flutter test test/features/auth && flutter analyze
```
Expected: all auth tests PASS; analyze clean.

- [ ] **Step 8: Commit**

```bash
git add mobile/lib/features/auth mobile/lib/providers.dart mobile/test/features/auth
git commit -m "feat(mobile): add auth repository, controller, and providers"
```

---

## Task 7: Orders repository + active-orders provider

**Files:**
- Create: `mobile/lib/features/orders/orders_repository.dart`, `mobile/lib/features/orders/orders_providers.dart`, `mobile/test/features/orders/orders_repository_test.dart`
- Modify: `mobile/lib/providers.dart` (add `ordersRepositoryProvider`)

**Interfaces:**
- Consumes: `GraphQlClient`, `TokenStore`, `OrderSummary`, `AppConfig`.
- Produces:
  - `class OrdersRepository { OrdersRepository(this._client, this._tokenStore); Future<List<OrderSummary>> fetchActiveOrders(); }` — reads the token, GETs it as Bearer to `AppConfig.graphQlPath` with the active-orders query, maps `data.activeOrders` to `List<OrderSummary>`.
  - `final ordersRepositoryProvider = Provider<OrdersRepository>(...)` in `providers.dart`.
  - `final activeOrdersProvider = FutureProvider.autoDispose<List<OrderSummary>>(...)` in `orders_providers.dart`.

- [ ] **Step 1: Write the failing test**

`mobile/test/features/orders/orders_repository_test.dart`:
```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/orders_repository.dart';

void main() {
  test('fetchActiveOrders sends the token and maps orders', () async {
    final store = InMemoryTokenStore();
    await store.write('T-active');
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        return http.Response(
          jsonEncode({
            'data': {
              'activeOrders': [
                {'id': '1', 'status': 'OPEN', 'price': 12.0, 'createdAt': '2026-09-17 12:00:00', 'table': {'id': '2', 'name': 'B2'}},
                {'id': '2', 'status': 'OPEN', 'price': 7.5, 'createdAt': '2026-09-17 12:05:00', 'table': null},
              ],
            },
          }),
          200,
        );
      }),
    );
    final repo = OrdersRepository(client, store);

    final orders = await repo.fetchActiveOrders();

    expect(captured.headers['Authorization'], 'Bearer T-active');
    expect(orders, hasLength(2));
    expect(orders.first.table!.name, 'B2');
    expect(orders[1].isTakeAway, isTrue);
  });

  test('fetchActiveOrders returns empty list when none', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response(jsonEncode({'data': {'activeOrders': []}}), 200)),
    );
    final repo = OrdersRepository(client, store);

    expect(await repo.fetchActiveOrders(), isEmpty);
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/orders_repository_test.dart
```
Expected: FAIL — `orders_repository.dart` does not exist.

- [ ] **Step 3: Implement the repository + providers**

`mobile/lib/features/orders/orders_repository.dart`:
```dart
import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/models.dart';

const _activeOrdersQuery = r'''
{
  activeOrders {
    id
    status
    price
    createdAt
    table { id name }
  }
}
''';

class OrdersRepository {
  OrdersRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  Future<List<OrderSummary>> fetchActiveOrders() async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _activeOrdersQuery,
      bearerToken: token,
    );
    final list = (data['activeOrders'] as List?) ?? const [];
    return list
        .map((e) => OrderSummary.fromJson(e as Map<String, dynamic>))
        .toList();
  }
}
```

`mobile/lib/features/orders/orders_providers.dart`:
```dart
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/models.dart';
import '../../providers.dart';

final activeOrdersProvider =
    FutureProvider.autoDispose<List<OrderSummary>>(
  (ref) => ref.watch(ordersRepositoryProvider).fetchActiveOrders(),
);
```

Append to `mobile/lib/providers.dart`:
```dart
import 'features/orders/orders_repository.dart';
```
```dart
final ordersRepositoryProvider = Provider<OrdersRepository>(
  (ref) => OrdersRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/orders_repository_test.dart && flutter analyze
```
Expected: 2 tests PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders mobile/lib/providers.dart mobile/test/features/orders
git commit -m "feat(mobile): add orders repository and active-orders provider"
```

---

## Task 8: Login screen

**Files:**
- Create: `mobile/lib/features/auth/login_screen.dart`, `mobile/test/features/auth/login_screen_test.dart`

**Interfaces:**
- Consumes: `authControllerProvider` + `AuthState` (Task 6).
- Produces: `class LoginScreen extends ConsumerStatefulWidget` — email + password fields, a submit button, an error banner when state is `AuthUnauthenticated` with an `error`, and a progress indicator when state is `AuthLoading`. Tapping submit calls `authControllerProvider.notifier.login(email, password)`.

- [ ] **Step 1: Write the failing widget test**

`mobile/test/features/auth/login_screen_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/features/auth/login_screen.dart';

class _FakeAuthController extends AuthController {
  _FakeAuthController(this._onLogin);
  final void Function(String, String) _onLogin;

  @override
  AuthState build() => const AuthUnauthenticated();

  @override
  Future<void> login(String email, String password) async {
    _onLogin(email, password);
  }
}

void main() {
  testWidgets('entering credentials and tapping submit calls login', (tester) async {
    String? gotEmail;
    String? gotPassword;

    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(
            () => _FakeAuthController((e, p) { gotEmail = e; gotPassword = p; })),
      ],
      child: const MaterialApp(home: LoginScreen()),
    ));

    await tester.enterText(find.byKey(const Key('login-email')), 'boss@example.test');
    await tester.enterText(find.byKey(const Key('login-password')), 'secret');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pump();

    expect(gotEmail, 'boss@example.test');
    expect(gotPassword, 'secret');
  });

  testWidgets('shows the error banner when unauthenticated with an error', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(
            () => _FakeAuthController((_, __) {})..state = const AuthUnauthenticated(error: 'Invalid credentials.')),
      ],
      child: const MaterialApp(home: LoginScreen()),
    ));
    await tester.pump();

    expect(find.text('Invalid credentials.'), findsOneWidget);
  });
}
```

Note: the second test constructs the fake with an error state via cascade; `state` is settable on a `Notifier` after build in tests. If `..state =` before the provider is first read causes an issue, set it inside an overridden `build()` returning `AuthUnauthenticated(error: 'Invalid credentials.')` instead — pick whichever compiles; the assertion (error text visible) is what matters.

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/auth/login_screen_test.dart
```
Expected: FAIL — `login_screen.dart` does not exist.

- [ ] **Step 3: Implement the screen**

`mobile/lib/features/auth/login_screen.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'auth_controller.dart';

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  final _email = TextEditingController();
  final _password = TextEditingController();

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(authControllerProvider);
    final isLoading = state is AuthLoading;
    final error = state is AuthUnauthenticated ? state.error : null;

    return Scaffold(
      appBar: AppBar(title: const Text('Σύνδεση')),
      body: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            if (error != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: Text(error, style: TextStyle(color: Theme.of(context).colorScheme.error)),
              ),
            TextField(
              key: const Key('login-email'),
              controller: _email,
              keyboardType: TextInputType.emailAddress,
              autocorrect: false,
              decoration: const InputDecoration(labelText: 'Email'),
            ),
            const SizedBox(height: 12),
            TextField(
              key: const Key('login-password'),
              controller: _password,
              obscureText: true,
              decoration: const InputDecoration(labelText: 'Κωδικός'),
            ),
            const SizedBox(height: 20),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const Key('login-submit'),
                onPressed: isLoading
                    ? null
                    : () => ref
                        .read(authControllerProvider.notifier)
                        .login(_email.text.trim(), _password.text),
                child: isLoading
                    ? const SizedBox(
                        height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Text('Σύνδεση'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/auth/login_screen_test.dart && flutter analyze
```
Expected: 2 tests PASS; analyze clean. (If the cascade-`state` approach in the test failed to compile, switch that test to the overridden-`build()` variant noted in Step 1 and re-run.)

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/auth/login_screen.dart mobile/test/features/auth/login_screen_test.dart
git commit -m "feat(mobile): add login screen"
```

---

## Task 9: Order-list (home) screen

**Files:**
- Create: `mobile/lib/features/orders/order_list_screen.dart`, `mobile/test/features/orders/order_list_screen_test.dart`

**Interfaces:**
- Consumes: `activeOrdersProvider` (Task 7), `OrderSummary`, `authControllerProvider` (for logout).
- Produces: `class OrderListScreen extends ConsumerWidget` — watches `activeOrdersProvider`; shows a loading spinner, an error message with a retry button, or a `ListView` of orders. Each row shows the table name (or "Take away") and the price. An app-bar action invalidates `activeOrdersProvider` to refresh, and an app-bar logout action calls `authControllerProvider.notifier.logout()`.

- [ ] **Step 1: Write the failing widget test**

`mobile/test/features/orders/order_list_screen_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/models.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';

void main() {
  testWidgets('renders active orders', (tester) async {
    final orders = [
      OrderSummary(id: '1', status: 'OPEN', price: 12.0, createdAt: DateTime(2026, 9, 17, 12), table: const RestaurantTable(id: '2', name: 'B2')),
      OrderSummary(id: '2', status: 'OPEN', price: 7.5, createdAt: DateTime(2026, 9, 17, 12, 5), table: null),
    ];

    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => orders),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.text('B2'), findsOneWidget);
    expect(find.textContaining('Take away'), findsOneWidget);
  });

  testWidgets('shows an error with a retry button on failure', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => throw Exception('offline')),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('orders-retry')), findsOneWidget);
  });
}
```

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/features/orders/order_list_screen_test.dart
```
Expected: FAIL — `order_list_screen.dart` does not exist.

- [ ] **Step 3: Implement the screen**

`mobile/lib/features/orders/order_list_screen.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../auth/auth_controller.dart';
import 'orders_providers.dart';

class OrderListScreen extends ConsumerWidget {
  const OrderListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ordersAsync = ref.watch(activeOrdersProvider);

    return Scaffold(
      appBar: AppBar(
        title: const Text('Παραγγελίες'),
        actions: [
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: () => ref.invalidate(activeOrdersProvider),
          ),
          IconButton(
            icon: const Icon(Icons.logout),
            onPressed: () => ref.read(authControllerProvider.notifier).logout(),
          ),
        ],
      ),
      body: ordersAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (err, _) => Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('Σφάλμα φόρτωσης'),
              const SizedBox(height: 8),
              FilledButton(
                key: const Key('orders-retry'),
                onPressed: () => ref.invalidate(activeOrdersProvider),
                child: const Text('Δοκιμάστε ξανά'),
              ),
            ],
          ),
        ),
        data: (orders) => orders.isEmpty
            ? const Center(child: Text('Καμία ανοιχτή παραγγελία'))
            : ListView.separated(
                itemCount: orders.length,
                separatorBuilder: (_, __) => const Divider(height: 1),
                itemBuilder: (context, i) {
                  final o = orders[i];
                  return ListTile(
                    title: Text(o.isTakeAway ? 'Take away' : o.table!.name),
                    trailing: Text('€${o.price.toStringAsFixed(2)}'),
                  );
                },
              ),
      ),
    );
  }
}
```

- [ ] **Step 4: Run the test + analyze**

```bash
cd mobile && flutter test test/features/orders/order_list_screen_test.dart && flutter analyze
```
Expected: 2 tests PASS; analyze clean.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/features/orders/order_list_screen.dart mobile/test/features/orders/order_list_screen_test.dart
git commit -m "feat(mobile): add order-list (home) screen"
```

---

## Task 10: App root with auth-gated routing

**Files:**
- Modify: `mobile/lib/main.dart`
- Create: `mobile/test/app_test.dart`

**Interfaces:**
- Consumes: `authControllerProvider` + `AuthState`, `LoginScreen`, `OrderListScreen`.
- Produces: `main()` wrapping the app in `ProviderScope`; a root `ConsumerStatefulWidget` that calls `authControllerProvider.notifier.restore()` once on init and renders: a splash spinner while `AuthUnknown`/`AuthLoading`, `LoginScreen` while `AuthUnauthenticated`, `OrderListScreen` while `AuthAuthenticated`.

- [ ] **Step 1: Write the failing test**

`mobile/test/app_test.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/features/auth/login_screen.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';
import 'package:orders_app/main.dart';

class _AuthedController extends AuthController {
  @override
  AuthState build() => const AuthAuthenticated(AppUserStub());
  @override
  Future<void> restore() async {}
}

// Minimal stand-in so we don't need a real AppUser import here.
class AppUserStub extends AppUser {
  const AppUserStub() : super(id: '1', fullName: 'Boss');
}

void main() {
  testWidgets('shows LoginScreen when unauthenticated', (tester) async {
    await tester.pumpWidget(const ProviderScope(child: OrdersApp()));
    await tester.pump(); // let restore() resolve to unauthenticated (no token)
    expect(find.byType(LoginScreen), findsOneWidget);
  });

  testWidgets('shows OrderListScreen when authenticated', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(_AuthedController.new),
        activeOrdersProvider.overrideWith((ref) async => []),
      ],
      child: const OrdersApp(),
    ));
    await tester.pumpAndSettle();
    expect(find.byType(OrderListScreen), findsOneWidget);
  });
}
```

Note: the first test relies on the default providers: with no stored token, `restore()` resolves to `AuthUnauthenticated`, so `LoginScreen` shows. The real `SecureTokenStore` on the test VM returns null (no plugin), which is the desired "no token" path; if the plugin throws on the test VM instead of returning null, override `tokenStoreProvider` with `InMemoryTokenStore()` in this test's `ProviderScope` to force the empty-token path. `AppUser` is imported transitively via `auth_controller.dart`; if the analyzer needs it explicitly, add `import 'package:orders_app/domain/models.dart';`.

- [ ] **Step 2: Run it to verify it fails**

```bash
cd mobile && flutter test test/app_test.dart
```
Expected: FAIL — `OrdersApp` still renders the Task 1 placeholder, so neither `LoginScreen` nor `OrderListScreen` is found.

- [ ] **Step 3: Implement the root**

Replace `mobile/lib/main.dart`:
```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'features/auth/auth_controller.dart';
import 'features/auth/login_screen.dart';
import 'features/orders/order_list_screen.dart';

void main() {
  runApp(const ProviderScope(child: OrdersApp()));
}

class OrdersApp extends StatelessWidget {
  const OrdersApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'Orders',
      theme: ThemeData(useMaterial3: true, colorSchemeSeed: Colors.indigo),
      home: const _AuthGate(),
    );
  }
}

class _AuthGate extends ConsumerStatefulWidget {
  const _AuthGate();

  @override
  ConsumerState<_AuthGate> createState() => _AuthGateState();
}

class _AuthGateState extends ConsumerState<_AuthGate> {
  @override
  void initState() {
    super.initState();
    Future.microtask(() => ref.read(authControllerProvider.notifier).restore());
  }

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(authControllerProvider);
    return switch (state) {
      AuthAuthenticated() => const OrderListScreen(),
      AuthUnauthenticated() => const LoginScreen(),
      _ => const Scaffold(body: Center(child: CircularProgressIndicator())),
    };
  }
}
```

- [ ] **Step 4: Run the whole suite + analyze**

```bash
cd mobile && flutter test && flutter analyze
```
Expected: ALL tests across the project PASS; analyze `No issues found!`.

- [ ] **Step 5: Commit**

```bash
git add mobile/lib/main.dart mobile/test/app_test.dart
git commit -m "feat(mobile): add auth-gated app root wiring login and order list"
```

---

## Post-implementation verification

- [ ] **Full headless suite green:**
```bash
cd mobile && flutter test
```
Expected: all tests pass.

- [ ] **Analyzer clean:**
```bash
cd mobile && flutter analyze
```
Expected: `No issues found!`

- [ ] **(Optional, needs a running target + backend) Live smoke test.** With DDEV up and an iOS simulator (after `sudo xcodebuild -runFirstLaunch` + `brew install cocoapods`) or another device:
```bash
cd mobile && flutter run --dart-define=API_BASE_URL=https://sop.ddev.site
```
Log in with a real `terminal`/`webmaster` user's credentials and confirm the order list loads. (This step is manual and environment-dependent; the headless suite is the gating verification for this plan.)

---

## Handoff to Sub-Plan 2B

2B (create / update / payment screens) builds on: `GraphQlClient`, `TokenStore`, `AppConfig`, the models, `ordersRepositoryProvider`, and the auth session. It will add: menu/tables/printers reads, the order-entry data model, and mutations `createOrder`/`updateOrder`/`transferOrderEntry`/`processPayment` (all take `input: Json!` — send a Dart `Map` as the `variables` value). Receipt rendering + `createPrintJob` are deferred to 2C.
