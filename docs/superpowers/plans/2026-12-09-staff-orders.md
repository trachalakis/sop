# My orders (staff meals) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** replace the legacy `/users-app/orders`, `/create-order`, `/view-order` pages with one Vue section over a
small JSON API that reuses the waiter Orders app's menu reader, line builder and options sheet.

**Spec:** `docs/superpowers/specs/2026-12-09-staff-orders-design.md` (binding). **Design:**
`design/07-employee-apps/StaffOrders.dc.html`.

**Stack:** PHP 8.4 / Slim 4 / Doctrine 3 (`ddev exec vendor/bin/phpunit`); Vue 3.5 + Vitest (`cd frontend && npx
vitest run`, `npm run build`).

## Global Constraints

- The stored order and the printed ticket must match what `UsersApp\CreateOrder` / `users_app/create_order.twig`
  produce today, field for field (spec "What stays the same").
- Prices and option prices come from the server only; money in payloads is integer cents; one Athens `$now`.
- The session user only — no user id is ever read from a request.
- The waiter Orders app's behaviour and tests do not change (the menu name becomes a parameter defaulting to
  `"Default"`).
- No client clock in the section; Greek copy in `frontend/src/users/messages/el.js`; no schema or permission change.
- Do not edit `public/assets/js/*`, the GraphQL mutations, `ios/`, `CLAUDE.md`, `design/`.
- Commit by file name only (never `git add -A` / `.` / `-u`).

## Review Focus

- A replayed `POST` (same `clientKey`) creating a second order, a second ticket number, or decrementing stock twice.
- An item from another menu (e.g. a "Default" item id) accepted on the staff route, or a staff item on the waiter route.
- Another employee's orders appearing in the payload; a cancelled order counted in a month total.
- An order at 00:30 on the 1st grouped into the wrong month (Athens calendar month of `created_at`).
- The legacy sweeps (`FloorQueries`, `EffectivePrintersTest`, `GraphQlQueryValidationTest`,
  `PrintJobTitleSweepTest`) losing a live rule when `users_app/create_order.twig` goes.

---

### Task 1: backend

**Files:** modify `src/Application/Actions/OrdersApp/Api/MenuData.php`, `src/Application/Services/Orders/RoundBuilder.php`,
`src/Application/Actions/UsersApp/Orders.php`, `app/routes.php`; create
`src/Application/Actions/UsersApp/Api/StaffOrdersData.php`, `ListStaffOrders.php`, `CreateStaffOrder.php`,
`src/Application/Actions/UsersApp/CreateOrderRedirect.php`; tests `tests/Functional/StaffOrders/*`.

**Produces (Task 2 consumes exactly this):**

```php
MenuData::payload(string $menuName = MenuData::MENU_NAME): array          // unchanged shape
RoundBuilder::build(Order, array $body, User, DateTimeImmutable, string $menuName = MenuData::MENU_NAME): array
StaffOrdersData::MENU_NAME = 'Stuff';
StaffOrdersData::payload(User $user, ?DateTimeImmutable $now = null): array
// {serverNow, user:{name}, menu:{sections:[…MenuData shape…]}, printers:[{id,name,isReceiptPrinter}],
//  thisMonth:{key:'YYYY-MM', label, orders:int, total:int},
//  months:[{key, label, orders, total, list:[{id, day:'Τρί 8', time:'HH:MM', items:'2× …, …', total}]}],  // newest first
//  allTime:{total:int, since:null|'YYYY-MM'}}
```

Routes in the `/users-app` group: `GET /api/orders` (`ListStaffOrders`), `POST /api/orders` (`CreateStaffOrder`,
body and answer per the spec: 201, payload + `order:{id, ticketNumber, total, note, lines:[{id, name, quantity,
total, unit, note, options, weight, isDrink, menuPosition, printerIds}]}`), `GET /orders` renders
`users_app/app_skeleton.twig` (`section:'staff-orders'`, props = the payload), `GET /create-order` →
`CreateOrderRedirect` (302 `/users-app/orders`); `POST /create-order` and `/view-order` are removed with their
actions' routes **in Task 2** (the legacy templates still post there until then) — Task 1 leaves them routed.

`CreateStaffOrder`: validate the body shape, then in one transaction look for a round with this `client_key`
whose order's `employee` is the session user → answer that order (200); belonging to anyone else → 409
`conflict`; otherwise build the `Order` exactly as `UsersApp\CreateOrder` does, call `RoundBuilder::build` with the
Stuff menu (a `hold` key in a line → 422; every line family 1), set `is_paid` on the lines as the legacy action
does for a body without `markAsPaid`, persist, clear APCu when stock moved. `this month` and month keys use the
Athens calendar month.

**Tests:** payload shape; only the session user's orders; a cancelled order excluded; the month boundary case;
empty history (`thisMonth` zeroes, `months: []`, `allTime.since: null`); create — stored fields equal a legacy
order's (status, table, employee, waiter, ticket number, paid_at, one round, family 1, timing 6/1), server-priced
choice, each refusal (unknown/inactive/out-of-stock item, a "Default"-menu item id, required group unmet, `kg`
without weight, quantity 0/100, `hold` present, empty lines), the replay (one order, one ticket number, stock
once), a foreign `clientKey` → 409; the waiter route still refuses a Stuff item; routes incl. the 302; a write
without `X-Requested-With` refused. Full `phpunit` green; commit.

### Task 2: front end, and retiring the legacy pages

**Files:** create `frontend/src/users/sections/staff-orders/` (`main.js`, `StaffOrdersApp.vue`, `useStaffOrders.js`,
`OrderTab.vue`, `HistoryTab.vue`, `SentView.vue`, `cart.js` (pure), `staff-orders.css`, `fixtures.js`, tests incl.
`noClientClock.test.js`); move `sections/orders/OptionsSheet.vue` (+ what it needs from `draft.js`) to a shared
place both sections import, adding a prop that hides "kitchen timing" (the waiter app's tests stay green); modify
`messages/el.js` (`staffOrders` block); delete `src/templates/users_app/{orders,create_order,view_order}.twig`,
`UsersApp\CreateOrder`, `UsersApp\ViewOrder` and their routes; update the four test sweeps named in the spec.

**Screens and behaviour:** the spec's "Front end" section and the screen file. Printing through
`users/lib/ticketPrint.js` + `receipt-canvas.js` (`label: 'ΑΥΤΟΠΑΡΑΔΟΣΗ'`, `employeeName`, `notes`, `total`), one
job per printer that has lines, title `Αυτοπαράδοση · <name>`; failures listed with a retry (reuse the waiter
app's `PrintFailures.vue`). The cart and its `clientKey` survive a reload (`sessionStorage`, try/catch); a send
with no answer keeps both so the retry is a replay.

**Tests:** `cart.js` (add/merge plain lines, configured lines never merge, totals with the 10-cent line rounding
mirrored from `draft.js`, body); tap / stepper / options / out-of-stock rules; send success → storage cleared,
ticket composed with the header above, sent view figures from the answer; 422 `fields` on the right lines;
no-answer keeps the cart and key; history tab rows and month toggling from the payload only; URL state;
no-client-clock. `vitest` + build + full `phpunit` green; commit.

### Task 3 (controller): docs

`CLAUDE.md` section via git plumbing; memory index.
