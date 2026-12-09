# My orders (staff meals) — design

Date: 2026-12-09. Design source: `design/07-employee-apps/StaffOrders.dc.html` (H2, phone).

## Intent

Bring the last legacy employee pages — `/users-app/orders`, `/users-app/create-order`, `/users-app/view-order` —
to the new design: one phone screen where an employee orders their own meal from the staff menu and sees what they
have ordered, month by month.

## Goals

- One Vue section at `/users-app/orders` with two tabs: **Order** and **My orders**.
- The server prices everything (today the form posts option prices from the browser).
- The kitchen/bar ticket and the stored order stay exactly what they are today.

## Non-goals

- The regular menu price beside the staff price, and any "saved" figure (owner decision 2026-12-09: no link exists
  between a staff item and a regular one).
- Editing or cancelling a staff order; choosing another employee; payroll deduction of meals.
- Any schema or permission change (`/users-app/*` already covers the new paths).

## Approaches

1. **New section over a small JSON API that reuses the waiter app's menu and line builder (chosen).** The
   waiter app already has a server-side menu payload, server-priced options, and an idempotent send; staff orders
   are the same thing against another menu.
2. New screen posting to the legacy `/users-app/create-order`. Rejected: that action trusts client prices and has
   no validation or replay guard.

## What stays the same

A staff order is an `Order` with `table = null`, `employee` = the session user, `waiter = null`, `status = 'CLOSED'`,
`paid_at = now`, a `ticket_number` from `OrdersRepository::getNextTicketNumber()`, one round, lines at family 1 —
as `UsersApp\CreateOrder` builds it today (including what it stores for `is_paid`). The menu is the one named
**"Stuff"**. The ticket is `receipt-canvas.js` with `label: 'ΑΥΤΟΠΑΡΑΔΟΣΗ'`, `employeeName`, the order note and the
total, queued to each active printer through `/admin/print-jobs/create` with title `Αυτοπαράδοση · <name>`.

## Backend

- `MenuData::payload()` and `RoundBuilder` take the menu name (default `"Default"`, unchanged for the waiter app).
- `GET /users-app/api/orders` → `Api\UsersApp\StaffOrdersData::payload(User, ?now)` — page props and re-read:
  `{serverNow, user{name}, menu{sections[…as the waiter menu…]}, printers[{id,name,isReceiptPrinter}],
  thisMonth{key, label, orders, total}, months[{key, label, orders, total, list[{id, day, time, items, total}]}],
  allTime{total, since}}`. Session user only — no user parameter exists. Months = every month the user has an order
  in, newest first, each with its orders (newest first; `items` = "2× name, name"); money in integer cents from
  `OrderEntry::getPrice()`; month = the order's Athens calendar month. Cancelled orders are left out.
- `POST /users-app/api/orders` `{clientKey, note, lines:[{itemId, quantity, note, weight?, choiceIds}]}` → 201 with
  the refreshed payload plus `{order:{id, ticketNumber, total, lines[…what the ticket needs…]}}`. Validation and
  pricing are `RoundBuilder`'s (active, in stock, on the Stuff menu; choices resolved and priced server-side; `kg`
  needs weight; stock decremented); a replayed `clientKey` creates nothing and answers the same order. `hold` is
  not accepted (always sent now). One transaction; refusals are 422 with `fields` keyed `lines.<index>`.

## Front end

`frontend/src/users/sections/staff-orders/`, layout and colours from the screen file, Greek copy in `messages/el.js`,
`?tab=history&month=` in the URL, no client clock (structural test).

- **Order tab:** the month strip ("Δεκέμβριος · N παραγγελίες · €x"), items grouped by menu section with the staff
  price only; a tap adds one; a line in the cart shows the − / qty / + stepper. An item with options or sold by
  weight opens the waiter app's options sheet (shared component, without its "kitchen timing" control) and each
  save is its own line. Out-of-stock items cannot be added. Bottom bar: cart summary, **Clear**, "Send order · €x";
  an optional note for the kitchen. Sending prints the ticket (queued, never throws; a failed printer is listed
  with a retry) and shows the **Order sent** view with the lines, the total and the two buttons.
- **My orders tab:** this month's total and order count; "month by month" rows that open to that month's orders
  (day, time, items, total) — for every month, not only the last three; the all-time total with its first month.
  No "saved" tile. The footnote reads as a running total, with no claim about pay.
- The header's grid button goes to `/users-app/`.

## Retired

`users_app/orders.twig`, `create_order.twig`, `view_order.twig`, the actions `UsersApp\CreateOrder` and `ViewOrder`,
route `/users-app/view-order`; `GET /users-app/create-order` 302s to `/users-app/orders` (old bookmarks). The
test sweeps that name `users_app/create_order.twig` (`FloorQueries`, `EffectivePrintersTest`,
`GraphQlQueryValidationTest`, `PrintJobTitleSweepTest`) are repointed or trimmed without dropping a live rule.
`users_app/skeleton.twig` stays (the PIN page uses it).

## Testing

Functional: payload shape and that it is the session user's orders only; month grouping at a month boundary;
create — stored order identical in shape to a legacy one, server prices, each validation refusal, the replay,
stock; routes and the redirect. Vitest: cart maths, tap/stepper/options rules, send and its failure paths, the
sent view, history rows, no-client-clock. Both suites and the build green.
