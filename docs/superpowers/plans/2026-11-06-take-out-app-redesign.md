# Take-away (take-out) app redesign Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Redesign the `/take-out/` app UI to the new phone (T1) + tablet (T2) look as one responsive Vue section, keeping the existing order/numbering/fiscal/printing plumbing, folding the online-request inbox into the screen, and adding a proper whole-order cancel.

**Architecture:** A Vue section `frontend/src/users/sections/take-out/` on `users_app/app_skeleton.twig`. Take-out-specific reads come from one JSON builder `Api\TakeOutApp\ListData::payload()` (`GET /take-out/api/data`); the menu is read via the existing GraphQL `menuSections(menu:"Take Out")`; order creation/payment/edit/accept/reject reuse the existing `/take-out/*` endpoints; printing stays client-side (ePOS canvas → `POST /admin/print-jobs/create`). Whole-order **cancel** is a new backend capability (marker + report exclusion + fiscal-job void + stock restore).

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 + Vite 6 + Vitest 3; DDEV; PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-06-take-out-app-redesign-design.md` (its **Builder-check resolutions** are binding).

## Global Constraints

- **Keep the old naming**: `/take-out/` + `TakeOutApp` in code, **"Take-away"** in the UI. No rename.
- **Reuse the plumbing, no second path**: order creation through `TakeOutOrderFactory`; day number through `OrdersRepository::getNextTicketNumber()`; fiscal through the `EcrJob` queue; printing through the browser ePOS canvas → `POST /admin/print-jobs/create` (label `TAKE AWAY`; reprint label `REPRINT`; receipt-printer copies `markAsPaid ? 1 : 2`, others 1; per-item routing from `effectivePrinters`).
- **Payment modes are only** paid-now (factory `markAsPaid=true` → `CLOSED`) vs pay-at-pickup (`markAsPaid=false` → `OPEN`, shows on the list; later `POST /take-out/payment` → `PAID`). No card/split.
- **Edit = qty / discount(+reason) / cancel-line only** (reuse `UpdateOrder` semantics); **no adding new lines** to a placed order.
- **Access = `terminal` only** (new `/take-out/*` permission row); `webmaster` bypasses.
- **JSON writes carry `X-Requested-With: XMLHttpRequest`**; errors use `Application\Http\JsonResponse` shapes; `/take-out/api/` is added to `JsonResponse::API_PREFIXES`.
- **No client clock**: waiting times / "now" / day summary / ticket time derive from the payload's `serverNow`; a structural `noClientClock.test.js` globs the section (bans `Date.now(`, `new Date()`, `performance.now(`).
- **Greek UI** via `frontend/src/users/messages/el.js`; `el-GR` / `Europe/Athens` formatting.
- **Cancel (owner "build it properly")**: leaves the "To pay" list, excluded from **both** `ReportService`/`ReportSql` **and** legacy `OrdersReportService`, **voids the pending `EcrJob`** (status `pending`/`failed` → `cancelled`), **always proceeds and warns** when the `EcrJob` is already `sent` (`fiscalAlreadyIssued` flag), **restores stock** for `trackAvailableQuantity` items, and **leaves an accepted `TakeOutRequest` as `ACCEPTED`**.

## Review Focus

- **Cancel with the fiscal job already `sent`** → the order still cancels and the response flags `fiscalAlreadyIssued: true` (never blocked) — Task 2.
- **A cancelled take-out order's money is gone from sales in BOTH report services** (new `ReportService` and legacy `OrdersReportService`) — Task 2.
- **Cancelling an order created from an accepted request** leaves the `TakeOutRequest` `ACCEPTED` and does not error — Task 2.
- **A menu item with only flat `allExtras` (no `optionGroups`)** still renders and adds (one optional group fallback) — Task 5.
- **No client clock**: a page left open past the amber threshold still derives waiting time from `serverNow`, not the device clock — Task 3 (structural test) + Task 3 waiting-time test.

---

## Task 1: Read payload, page shell, wiring, permissions

**Files:**
- Create: `src/Application/Actions/TakeOutApp/Api/ListData.php`; `migrations/add_api_permissions_for_take_out.php`; `frontend/src/users/sections/take-out/main.js` (placeholder).
- Modify: `app/routes.php` (add `GET /take-out/api/data` → `ListData`; repoint `GET /take-out/` to render the new skeleton); `src/Application/Actions/TakeOutApp/Homepage.php` (render `users_app/app_skeleton.twig` with `section: 'take-out'`, `pageTitle`, `props`); `src/Application/Http/JsonResponse.php` (`API_PREFIXES` += `'/take-out/api/'`).
- Delete (end of task): `src/templates/take_out_app/homepage.twig`.
- Test: `tests/Functional/TakeOutApiTest.php`, `tests/Functional/TakeOutPageTest.php`, `tests/Unit/JsonResponseApiPrefixTest.php` (extend if present).

**Interfaces:**
- Produces: `Api\TakeOutApp\ListData::payload(?\DateTimeInterface $now = null): array` returning
  `{ serverNow: ISO8601+offset, dayLabel: string, summary: { owedTotal: float, owedCount: int },
  orders: [ { id:int, number:?int, itemsText:string, total:float, createdAt: ISO8601+offset, note:string, fromRequest:bool, customerName:?string } ],
  requests: [ { id:int, createdAt: ISO8601+offset, customerName:string, customerPhone:string, notes:string, entries:[{name:string, quantity:int, extras:[string], price:float}], total:float } ] }`.
  `orders` from `OrdersRepository::findActiveTakeOutOrders()` (status `OPEN`, `table IS NULL`); `fromRequest`/`customerName` from a linked `TakeOutRequest` (reverse of `TakeOutRequest::order`); `requests` from `TakeOutRequestsRepository::findPending()` (same JSON the existing `PendingRequests` action builds — reuse that shaping). `owedTotal` = Σ `Order::getPrice()`, `owedCount` = count. `serverNow`/`createdAt` in `Europe/Athens`, ISO 8601 with offset. `dayLabel` is the business day in `el-GR`.

- [ ] **Step 1 (payload test):** `tests/Functional/TakeOutApiTest.php` — seed two take-out `Order`s (`table=null`, status `OPEN`) and one `PENDING` `TakeOutRequest`; assert `payload()` returns both orders with their totals, `summary.owedCount === 2`, `owedTotal` = their summed `getPrice()`, one `requests` entry, and that every timestamp parses as ISO-8601-with-offset. Seed an accepted-request order and assert its row has `fromRequest: true` + `customerName`.
- [ ] **Step 2:** Run `ddev exec vendor/bin/phpunit --filter TakeOutApiTest` → FAIL (class missing).
- [ ] **Step 3:** Implement `ListData` (constructor-inject `OrdersRepository`, `TakeOutRequestsRepository`; build the array above). Reuse the request-JSON shaping from `TakeOutApp\PendingRequests`.
- [ ] **Step 4:** Add route `GET /take-out/api/data` → `ListData` inside the `/take-out` group; `API_PREFIXES += '/take-out/api/'`. Run the test → PASS.
- [ ] **Step 5 (page test):** `tests/Functional/TakeOutPageTest.php` — `GET /take-out/` renders `app_skeleton.twig` with `section="take-out"` and a `data-props` JSON carrying the `ListData` payload. Repoint `Homepage` to render it; delete `homepage.twig`.
- [ ] **Step 6:** `migrations/add_api_permissions_for_take_out.php` (mirror `add_api_permissions_for_print_queue.php`): insert one unanchored `user_permissions` row `path='/take-out/*'`, `allowed_roles='terminal'` (idempotent; `--dry-run`). Placeholder `main.js` that mounts nothing (mirror an existing placeholder) so `vite_asset('src/users/sections/take-out/main.js')` resolves; run `cd frontend && npm run build`.
- [ ] **Step 7:** Run `ddev exec vendor/bin/phpunit --filter 'TakeOut'`; run the permissions migration with `--dry-run`. Commit.

**Review:** full (touches `API_PREFIXES` + permissions + the money summary).

## Task 2: Whole-order cancel (migration, reports exclusion, fiscal void, stock, endpoint)

**Files:**
- Create: `migrations/add_order_cancelled_at.php`; `src/Application/Actions/TakeOutApp/CancelOrder.php`.
- Modify: `src/Domain/Entities/Order.php` (`cancelledAt` mapping + `cancel(\DateTimeImmutable $now)` setting `status='CANCELLED'` + `cancelledAt`); `src/Domain/Repositories/EcrJobsRepository.php` (`findByOrder(Order): ?EcrJob`); `src/Application/Services/ReportSql.php` / `src/Application/Services/ReportService.php` and `src/Application/Services/OrdersReportService.php` (exclude `orders.cancelled_at IS NOT NULL`); `app/routes.php` (`POST /take-out/api/orders/{id}/cancel` → `CancelOrder`).
- Test: `tests/Functional/CancelTakeOutOrderTest.php`, `tests/Functional/ReportExcludesCancelledTest.php`.

**Interfaces:**
- Consumes: `ListData::payload()` (Task 1) — the cancel response returns the refreshed payload plus a flag.
- Produces: `POST /take-out/api/orders/{id}/cancel` → `JsonResponse::ok([... ListData::payload(), 'fiscalAlreadyIssued' => bool])`; 404 if not an open take-out order, 409 if already cancelled/paid. `Order::cancel(\DateTimeImmutable $now): void`. `EcrJobsRepository::findByOrder(Order $order): ?EcrJob`.

- [ ] **Step 1 (cancel test):** `CancelTakeOutOrderTest` — seed an `OPEN` take-out order with a `trackAvailableQuantity` item (note its stock) and a **`pending`** `EcrJob`. `POST .../cancel`: assert the order is gone from `findActiveTakeOutOrders()`, `status==='CANCELLED'` + `cancelledAt` set, the `EcrJob` is now `cancelled` (so `findPending()` excludes it), the item's `availableQuantity` is restored by the entry quantity, and the response `fiscalAlreadyIssued === false`. Second case: `EcrJob` status `sent` → order still cancels, `EcrJob` stays `sent`, `fiscalAlreadyIssued === true`. Third case: an order linked from an `ACCEPTED` `TakeOutRequest` → cancels fine, the request stays `ACCEPTED`.
- [ ] **Step 2:** Run `--filter CancelTakeOutOrderTest` → FAIL.
- [ ] **Step 3:** `migrations/add_order_cancelled_at.php` adds nullable `orders.cancelled_at timestamptz` (additive, `--dry-run`, idempotent; runs **before** code). Map `cancelledAt` on `Order`; add `Order::cancel()`. Implement `EcrJobsRepository::findByOrder()`. Implement `CancelOrder` through one guarded transaction: load order (404/409 guards), `cancel()`, if its `EcrJob` status ≠ `sent` set it `cancelled` (else set `$fiscalAlreadyIssued`), restore stock for `trackAvailableQuantity` entries (mirror `TakeOutOrderFactory` lines 71-72, add the quantity back), flush, return payload + flag. Run the test → PASS.
- [ ] **Step 4 (reports test):** `ReportExcludesCancelledTest` — a cancelled take-out order's `getPrice()` does **not** appear in `ReportService`'s sales total **and** not in legacy `OrdersReportService`'s report for the same day; a non-cancelled sibling does. Add `cancelled_at IS NULL` (or `status <> 'CANCELLED'`, consistent with step 3) to the order selection in both services. Run → PASS. Verify no other consumer of `Order::status` breaks (grep `=== 'OPEN'`/`'PAID'`/`'CLOSED'`; `activeTakeOutOrders`, `/admin/report`, GraphQL).
- [ ] **Step 5:** Run `ddev exec vendor/bin/phpunit` (whole suite) → green. Run both migrations `--dry-run`. Commit.

**Review:** full (money, fiscal queue, reports, stock).

## Task 3: Vue — app shell, "To pay" list, mark-as-paid, ⋯ actions, printing, poll

**Files:**
- Create under `frontend/src/users/sections/take-out/`: `main.js` (real mount), `TakeoutApp.vue`, `useTakeout.js`, `useTakeoutPrint.js`, `OrderList.vue`, `OrderCard.vue`, `ConfirmPayDialog.vue`, `OrderActionsSheet.vue`, `take-out.css`, `fixtures.js`; Vitest beside each; `noClientClock.test.js`.
- Modify: `frontend/src/users/messages/el.js` (new `takeout` namespace).

**Interfaces:**
- Consumes: `GET /take-out/api/data` (Task 1); `POST /take-out/payment {orderId}` (existing, mark-as-paid); `POST /take-out/api/orders/{id}/cancel` (Task 2); `POST /admin/print-jobs/create {printer, xml, title}` (existing) via `useTakeoutPrint`.
- Produces: `useTakeout(props)` → payload refs + `markPaid(id)`, `cancel(id)`, `refetch()`, a ~15 s poll with a request token, `serverNow`; `useTakeoutPrint()` → the **shared** `printEntries(entries, { ticketNumber, notes, label, markAsPaid })` that composes the ePOS canvas per printer (reuse `/assets/js/receipt-canvas.js`, label `TAKE AWAY`, receipt-printer copies `markAsPaid ? 1 : 2` else 1, per-item `effectivePrinters`) and POSTs each to `/admin/print-jobs/create` — exactly as the legacy `printOrder`/`printAcceptedOrder` do — plus `reprint(order, which)` (label `REPRINT`, customer = receipt printers / kitchen = non-receipt printers) built on it. Tasks 4 and 5 consume `printEntries`; Task 3's ⋯ uses `reprint`. `OrderActionsSheet` emits `edit`/`reprint-customer`/`reprint-kitchen`/`cancel`.

- [ ] **Step 1 (list + waiting-time test):** `OrderCard.test.js` — a card renders number, items text, total, and the waiting line computed from `serverNow − createdAt` (amber past the design's threshold); advancing the fake clock does **not** change it (value comes from `serverNow`, not `Date.now`). `useTakeout.test.js` — `markPaid` POSTs `/take-out/payment`, applies the refreshed payload (order leaves the list); `cancel` POSTs `/take-out/api/orders/{id}/cancel`, applies the payload, and surfaces a warning toast when the answer's `fiscalAlreadyIssued` is true; the poll re-reads `/take-out/api/data` and a stale poll is dropped by the request token.
- [ ] **Step 2:** `cd frontend && npx vitest run src/users/sections/take-out` → FAIL.
- [ ] **Step 3:** Build the shell (responsive: phone single-column with a bottom "New take-away order" bar per T1; tablet with the left rail + grid per T2), `OrderList`/`OrderCard`, `ConfirmPayDialog` (confirm → `markPaid`), `OrderActionsSheet` (reprint customer/kitchen via `useTakeoutPrint`, edit → emits `edit`, cancel → `cancel`), `useTakeout`, `useTakeoutPrint`. Greek copy in `el.js`. Replicate the design's values.
- [ ] **Step 4:** `noClientClock.test.js` globs the section sources and bans `Date.now(`/`new Date()`/`performance.now(`. Run vitest → PASS; `npm run build` emits `users/take-out`.
- [ ] **Step 5:** Commit.

**Review:** self-verified (controller spot-review); final review covers integration.

## Task 4: Vue — online requests region (accept with ETA, reject)

**Files:**
- Create under the section: `RequestsPanel.vue`, `RequestCard.vue`, `AcceptDialog.vue`; Vitest beside each.
- Modify: `TakeoutApp.vue` (place the requests region "clearly visible" — a panel on the tablet rail, a count-badged segment on the phone), `useTakeout.js` (`accept(id, etaMinutes)`, `reject(id)`), `el.js`.

**Interfaces:**
- Consumes: `payload.requests` (Task 1); `POST /take-out/requests/{id}/accept {etaMinutes}` → `{ticketNumber, notes, entries}` (existing — fire/print the returned entries via `useTakeoutPrint.printEntries`, whose entries already carry `effectivePrinters` per item, `markAsPaid: false`); `POST /take-out/requests/{id}/reject` (existing).
- Produces: a visible **waiting count**; `AcceptDialog` ETA presets **15 / 25 / 40 / 60**, default **25**, range **5–180**.

- [ ] **Step 1 (test):** `RequestsPanel.test.js` — renders the payload's requests with the waiting count; accepting calls `/take-out/requests/{id}/accept` with the chosen ETA, then prints the returned entries and re-reads the payload (the accepted order appears in "To pay"); rejecting calls `/reject` and drops the card. No client clock.
- [ ] **Step 2:** vitest → FAIL. 
- [ ] **Step 3:** Build `RequestsPanel`/`RequestCard`/`AcceptDialog`; wire `accept`/`reject` in `useTakeout`; place the region per the design intent (count always visible). Keep the ~15 s refresh (already in `useTakeout`'s poll). Greek copy.
- [ ] **Step 4:** vitest → PASS; `npm run build`. Commit.

**Review:** self-verified.

## Task 5: Vue — new order (menu, structured options, cart, place/print, placed)

**Files:**
- Create under the section: `NewOrder.vue`, `MenuPicker.vue`, `OptionsDialog.vue`, `OrderCart.vue`, `PlacedView.vue`, `menu.js` (GraphQL fetch + option-group helpers); Vitest beside each.
- Modify: `TakeoutApp.vue` (route to new-order: phone two-step items→payment per T1; tablet menu+cart side-by-side per T2), `app/routes.php` (drop `GET /take-out/create`, keep `POST`), delete `src/templates/take_out_app/create_order.twig`, `el.js`.

**Interfaces:**
- Consumes: GraphQL `POST /admin/graph-ql` `menuSections(menu:"Take Out"){ ...activeMenuItems{ id,name,price,priceUnit, optionGroups{ isRequired, maxChoices, choices{ id,name,price } }, allExtras{...}, printers: effectivePrinters{ id } } }` (reuse the query from the legacy `create_order.twig`); `POST /take-out/create` (existing cart JSON + `markAsPaid`) → `{ticketNumber}`; `useTakeoutPrint.printEntries` for the kitchen + customer ticket (`markAsPaid` from the chosen mode).
- Produces: `menu.js` helpers — `optionGroupsOf(item)` (fall back to one optional group built from `allExtras` when `optionGroups` is empty), `requiredMissing(item, selection)`, `linePrice(item, selection)`. A built cart line = `{menuItemId, quantity, weight?, notes, extras:[{name,price}]}` matching what `CreateOrder` expects.

- [ ] **Step 1 (options test):** `OptionsDialog.test.js` — an item with a required `optionGroups` group disables **Add** until a choice is picked, prices the line as base + chosen option prices × qty, and emits the flattened `extras` (name+price). **An item with only `allExtras` and no `optionGroups` renders as one optional group and adds with no required-selection.** `NewOrder.test.js` — placing POSTs `/take-out/create` with the cart + `markAsPaid` from the chosen payment mode, then prints and shows `PlacedView` (numbered customer ticket only for pay-at-pickup).
- [ ] **Step 2:** vitest → FAIL.
- [ ] **Step 3:** Build `menu.js`, `MenuPicker` (categories + rows + qty + pencil), `OptionsDialog` (structured groups, required validation, per-item note, qty), `OrderCart` (lines, payment mode, kitchen note, place), `PlacedView`. Phone = two steps; tablet = side-by-side. Place → `/take-out/create` → print → placed. Drop `GET /take-out/create`; delete `create_order.twig`.
- [ ] **Step 4:** vitest → PASS; `ddev exec vendor/bin/phpunit --filter TakeOut` still green; `npm run build`. Commit.

**Review:** self-verified; the options/extras mapping gets a spot-review.

## Task 6: Vue — edit order (qty, discount, cancel-line, reprint)

**Files:**
- Create under the section: `EditOrder.vue`; Vitest beside it.
- Modify: `TakeoutApp.vue` (⋯ edit → `EditOrder`), `app/routes.php` (drop `GET /take-out/update`, keep `POST`), delete `src/templates/take_out_app/update_order.twig`, `el.js`.

**Interfaces:**
- Consumes: GraphQL `order(id:)` for the order's lines; `POST /take-out/update?id=` (existing — per-entry `quantity`, `discount`/`discountReason`, add `OrderEntryCancellation`); `useTakeoutPrint.reprint` (label `REPRINT`).
- Produces: nothing downstream.

- [ ] **Step 1 (test):** `EditOrder.test.js` — loads an order's lines; changing a quantity, applying a discount(+reason), and cancelling a line each POST `/take-out/update?id=` with the right payload; reprint calls `useTakeoutPrint`. **No add-new-line control exists.** After save it re-reads `/take-out/api/data` and returns to the list.
- [ ] **Step 2:** vitest → FAIL.
- [ ] **Step 3:** Build `EditOrder` (lines with qty steppers, per-line discount + reason, cancel-line, reprint); wire to `/take-out/update`. Drop `GET /take-out/update`; delete `update_order.twig`. Greek copy.
- [ ] **Step 4:** vitest → PASS; whole PHP suite once → green; `npm run build`. Commit.

**Review:** self-verified; final whole-branch review covers the integration.
