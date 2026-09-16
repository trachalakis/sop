# Orders App — Native Flutter Rewrite (Design Spec)

**Date:** 2026-09-16
**Status:** Approved design, pending implementation plan
**Author:** Giannis Trachalakis (with Claude Code)

## 1. Summary

Rewrite the existing web-based **orders app** (waiter interface for table
orders) as a native mobile application for **iOS and Android**, built with
**Flutter** (single codebase). The rewrite is motivated by future **deep
hardware integration** (Bluetooth/USB thermal printers, card/NFC/barcode
scanning, payment terminals, audio recording).

The existing Slim/PHP + Doctrine + PostgreSQL backend is **reused unchanged
at the domain level**. Backend changes are **additive only**: a new
token-authenticated GraphQL endpoint with mutations. The current web orders
app continues to work untouched; the Flutter app is an additional client.

### Hard constraint: web and Flutter apps run simultaneously on shared data

Both clients must be **fully functional at the same time**, operating on the
**same live backend data** concurrently:

- An order created/edited on the **web** app is immediately visible and
  editable in the **Flutter** app, and vice versa — they read and write the
  same Postgres rows through the same Doctrine repositories.
- Both clients feed the **same print-job queue** (`print_jobs` +
  Server Direct Print), so receipts print identically regardless of origin.
- Concurrency is not a new problem: the web app already supports multiple
  simultaneous waiters. The Flutter app is simply another concurrent client
  of the same backend, subject to the same last-write-wins behavior the web
  app has today. No new locking/merge layer is introduced in v1.
- Neither client depends on the other being present; either can be used
  alone or both together.

### Hard constraint: the current web orders app stays intact

The existing web orders app **must not be modified in any way**. This is a
non-negotiable constraint that governs the whole design:

- **Do not touch** the orders-app Twig templates
  (`src/templates/orders_app/*`), the existing Action classes
  (`src/Application/Actions/OrdersApp/*`, `Admin\CreatePrintJob`, etc.),
  the existing `/orders-app/*` routes, or `Admin\GraphQl` / its
  `/admin/graph-ql` route.
- **Do not refactor** write logic out of the existing Action `__invoke()`
  methods into shared services. That logic currently lives inline in the
  actions; extracting it would modify the web app. Instead, the new
  mutation resolvers call the **same Doctrine repositories/entities
  directly** and re-implement equivalent write steps. Minor logic
  duplication between the actions and the resolvers is accepted as the
  price of leaving the web app untouched.
- All new backend code is **new files**: a new route, a new endpoint
  action, a new `MutationType`, new mutation resolvers, a new middleware,
  a new migration. Existing files are not edited.

## 2. Scope

### In scope (v1)
- Flutter app for iOS + Android.
- Screens: **Login**, **Order list (home)**, **Create order**,
  **Update order** (incl. transfer entry), **Payment**, **Print receipt**.
- New backend GraphQL **mutations** for all write operations.
- New **token authentication** path for the API.
- On-device receipt rendering + printing via the **existing server-side
  print-job queue**.

### Out of scope (v1)
- **Catch-of-the-day** screen (explicitly excluded).
- **Offline mode** — the app is **online-only** for v1 (like the current
  web app). Offline-first sync may be added later.
- **Direct** Bluetooth/USB device printing (v1 uses the server print-job
  queue; direct printing is a later hardware phase).
- Card/NFC/barcode scanning, payment terminals, audio recording — their
  service **interfaces** are defined in v1 but implementations are deferred
  to later hardware phases.
- Take-out, reservations, users, admin apps — not part of this rewrite.
- Migrating the existing **web** orders app to the new API (it keeps its
  current session-based path).

## 3. Architecture Overview

```
Flutter app (iOS + Android)
        │  Authorization: Bearer <token>
        ▼
POST /api/graph-ql   ── TokenAuthentication middleware
        │
        ▼
GraphQL Schema { query: AdminQueryType, mutation: MutationType }
        │
        ▼
Existing Doctrine repositories / services  →  PostgreSQL
```

- No database schema changes to existing tables; **one new table**
  (`api_tokens`) via a standalone migration.
- Reuses existing GraphQL query types and existing repositories/services
  for all reads and writes — no duplication of domain logic.

## 4. Backend Design

### 4.1 New API endpoint

- New route: `POST /api/graph-ql`, **outside** the `/admin` session group.
- Guarded by a new `TokenAuthentication` middleware (Bearer token), **not**
  the session-based `Authentication` middleware.
- The `login` mutation is exempt from the auth requirement.
- Implemented as a **new endpoint action** (new file) that composes its own
  `Schema { query: AdminQueryType, mutation: MutationType }`. It **reuses**
  the existing `AdminQueryType` (read-only — reusing does not modify it) but
  does **not** edit the existing `Admin\GraphQl` action or its
  `/admin/graph-ql` route.

### 4.2 GraphQL schema changes

Add a **`MutationType`** root alongside the existing `AdminQueryType`.
Mutations wrap the *same* repository/service calls the current form-POST
actions use (see §4.4 mapping):

- `login(emailAddress, password): AuthPayload` — `{ token, user }`
- `createOrder(input): Order`
- `updateOrder(id, input): Order`
- `transferOrderEntry(input): Order`
- `processPayment(input): Order`
- `createPrintJob(printer, xml): PrintJobResult`

Existing queries used by the app (already present): `menuSections`
(`activeMenuItems`), `tables`, `printers`, `activeOrders`, `activeUser`,
`order(id)`.

### 4.3 Token authentication

- **Opaque DB tokens** (not JWT), chosen for instant revocation of
  lost/stolen staff devices without new crypto/secret management.
- New table `api_tokens`:
  - `id`
  - `user_id` (FK → users)
  - `token_hash` (store a hash of the token, never the raw token)
  - `device_name` (nullable)
  - `created_at`
  - `last_used_at` (nullable)
  - `expires_at`
- Added via a standalone migration script in `migrations/` (project
  convention — no migration runner).
- **`login` mutation:** verifies `emailAddress` + `password` via the same
  `UsersRepository` + `password_verify` check as the web `Login` action;
  on success generates a cryptographically random token, stores its hash,
  returns the raw token once.
- **`TokenAuthentication` middleware:** reads `Authorization: Bearer
  <token>`, hashes and looks up a non-expired `api_tokens` row, loads the
  user into the GraphQL context in the same shape resolvers expect from
  `$_SESSION['user']`, updates `last_used_at`. Missing/invalid/expired →
  HTTP `401`.
- **Authorization:** orders mutations require an **active** user with the
  `terminal` or `webmaster` role (mirrors who may use the web orders app).
- **Logout:** delete the `api_tokens` row + clear device secure storage.

### 4.4 Web → mutation mapping

| Web write (today) | New mutation |
|---|---|
| `POST /orders-app/create` | `createOrder` |
| `POST /orders-app/update` | `updateOrder` |
| `POST /orders-app/transfer-entry` | `transferOrderEntry` |
| `POST /orders-app/payment` | `processPayment` |
| `POST /admin/print-jobs/create` | `createPrintJob` |

### 4.5 Caching

The existing `Admin\GraphQl` action APCu-caches responses by request-body
hash. The new `/api/graph-ql` endpoint must **not** cache per-user or
mutation traffic (`activeUser`, `activeOrders`, all mutations). Only safe,
non-user-specific menu reads may be cached (opt-in, as today via
`useCachedResults`).

## 5. Flutter App Design

### 5.1 State management & client

- **Riverpod** for state management (testable, DI-friendly, keeps hardware
  services injectable behind providers).
- **`graphql_flutter`** as the GraphQL client (typed codegen via `ferry`
  may be adopted later).
- **`flutter_secure_storage`** for the auth token (iOS Keychain / Android
  Keystore).

### 5.2 Layered structure

```
lib/
  core/            # config, env, error types, Result wrapper
  data/
    graphql/       # query + mutation documents
    api_client.dart# GraphQL client + Bearer token injection
    auth/          # token storage, login
  domain/
    models/        # Order, OrderEntry, MenuItem, Table, Printer, User, ...
    repositories/  # abstract OrderRepository, MenuRepository, ...
  services/
    printing/      # PrintService (abstract), ReceiptRenderer,
                   #   ServerQueuePrinter (v1 impl)
    hardware/      # ScannerService, NfcService, PaymentTerminalService,
                   #   AudioRecorderService — interfaces (v1 stubs)
  features/
    auth/          # login screen
    order_list/    # home (activeOrders)
    create_order/
    update_order/  # edit + transfer entry
    payment/
  shared/          # widgets, theme, money/date formatting
  main.dart
```

- All hardware concerns sit behind **service interfaces** from day one so
  future integrations are additive (no UI/business-logic rewrite).

### 5.3 Design language

Rebuild screens as idiomatic Flutter (Material) — **functional/layout
parity** with the current orders app, native in feel (not a pixel clone of
Bootstrap).

## 6. Printing Design (v1)

- v1 reuses the **existing server-side print-job queue**: a `PrintJob` row
  holds `{ printer, xml, status }`; Epson **Server Direct Print**
  (`Sdp.php`) polls and prints pending jobs. No backend printing changes.
- **On-device rendering (Dart):** port the client-side JS `ReceiptBuilder`
  (`public/assets/js/receipt-canvas.js`) — `buildReceiptCanvas` and
  `canvasToEposXml` — to a Dart `ReceiptRenderer`:
  - Draw the receipt on a Flutter canvas.
  - Convert to a 1-bit raster.
  - Encode as Epson **ePOS-Print `<image>` XML**.
- The app posts the resulting XML via the `createPrintJob` mutation.
- **Roadmap alignment:** the `ReceiptRenderer` (order data → receipt image)
  is reusable when direct Bluetooth/USB ESC/POS printing is added later —
  v1 wraps its output in ePOS-XML-for-the-queue; the hardware phase wraps
  the same image in ESC/POS-for-device. This is why on-device rendering
  (Option B) was chosen over server-side PHP rendering (Option A).

### 6.1 PrintService seam

```dart
abstract class PrintService {
  Future<void> printReceipt(Receipt receipt, Printer printer);
}
// v1:    ServerQueuePrinter   → ReceiptRenderer → ePOS XML → createPrintJob
// later: BluetoothEscposPrinter, UsbEscposPrinter (same interface)
```

`ReceiptRenderer` (order → image) is shared by all `PrintService` impls.

## 7. Per-Screen Data Flow

| Screen | Reads (existing queries) | Writes (new mutations) |
|---|---|---|
| Login | — | `login` |
| Order list (home) | `activeOrders` | — |
| Create order | `menuSections`/`activeMenuItems`, `tables`, `printers`, `activeUser` | `createOrder`, `createPrintJob` |
| Update order | `order(id)`, `activeOrders`, menus/printers | `updateOrder`, `transferOrderEntry`, `createPrintJob` |
| Payment | `order(id)` | `processPayment` |
| Print receipt | `order(id)`, `printers` | `createPrintJob` (per selected family) |

Flow: UI → Riverpod provider → repository → `ApiClient` (GraphQL + Bearer)
→ `/api/graph-ql`. Domain models are plain Dart classes deserialized from
GraphQL responses.

Price/discount math (`calculateOrderEntryPrice`, incl. weight/discount and
zero-quantity rules) is ported to a **pure Dart utility** — the logic most
prone to drift, given the heaviest test coverage.

## 8. Error Handling

- **401 (auth):** clear token → route to Login.
- **Network/timeout:** repositories return a typed `Result`
  (success/failure); UI shows a retry affordance. No silent failures.
- **Print failures:** per-printer status feedback (mirrors today's
  `printOk` per-printer behavior) so the waiter sees which printer failed.
- **Validation:** mirror server rules client-side (e.g. max families,
  quantities) for fast feedback; server remains source of truth.

## 9. Testing Strategy

- **Unit:** price calculation; `ReceiptRenderer` (deterministic
  raster/XML snapshot); token storage; model (de)serialization.
- **Repository:** mocked `ApiClient` verifying correct GraphQL
  documents/variables per operation.
- **Widget:** key create/update flows with mocked providers.
- **Backend (PHP):** the new mutations and `TokenAuthentication`
  middleware. No existing PHP test suite — add a minimal harness for just
  these additions rather than retrofitting the whole app.

## 10. Key Decisions (locked)

1. **Flutter** (single codebase) over true native (Swift+Kotlin) or React
   Native — best fit for cross-platform parity + the hardware list.
2. **Extend GraphQL** (add mutations) over a new REST API — reuses existing
   types/resolvers.
3. **Online-only** v1 — no offline sync.
4. **Server print-job queue** in v1 — direct device printing deferred.
5. **On-device Dart receipt rendering** (Option B) — roadmap-aligned with
   future direct printing.
6. **Separate `/api/graph-ql` + opaque DB token auth** — clean isolation
   from the browser session path; instant device revocation.
7. Scope excludes **catch-of-the-day** and all non-orders apps.

## 11. Risks & Notes

- **ePOS raster encoding in Dart:** porting `canvasToEposXml` requires
  matching Epson's 1-bit raster/base64 image format exactly. Bounded but
  fiddly — validate against a real printer early.
- **Receipt layout drift:** two renderers (JS web + Dart app) coexist until
  the web app is retired. The Dart `ReceiptRenderer` is the reference for
  the app; changes to receipt layout must be applied in both until then.
- **App Store review:** a functional native app (not a thin WebView) — low
  risk, but budget for Apple review cycles.
- **No existing PHP tests:** new backend tests introduce a minimal harness;
  don't assume broader coverage exists.
