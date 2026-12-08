# Waiter Orders app — design

Date: 2026-12-08. Design source: `design/orders-app-design/` (README, `manifest.json`, 17 screens, `png/`).

## Intent

Replace the legacy waiter pages at `/orders-app/` with the phone + tablet app the design draws: open a table,
take the order in rounds, hold and fire, split by family, change / cancel / move, take payment, print the bill.
The floor gets one app that works the way service works; the server, not the browser, owns every rule and price.

## Goals

- The 17 screens, as one responsive Vue section (phone ≤ the take-out breakpoint, tablet beside it).
- Open only to the `waiter` role (webmaster bypasses, as everywhere).
- Hold and fire **replaces** course numbers (owner decision).
- Real payments: amount, method, part payments, by family / whole table / even split.
- A reservation can be linked to the order when its table is opened (owner request).
- Reports, the Dashboard and the back-office Orders page keep working with **no change** to their code.

## Non-goals

- Kitchen display, "Served" per line, table rooms, seat counts per table — the design's "Main room" kicker,
  "N seats" label and the guests-exceed-seats warning are dropped from the screens.
- Undo on toasts (a fired or sent ticket is already on paper; undoing a move is another move).
- Refunds (an over-paid table closes as it is; the payments record stands). Fiscal receipts / invoices.
- A kitchen ticket for a cancellation (the legacy app prints none either).
- Any change to the iOS app, to `receipt-canvas.js` / `receipt-builder.js`, or to take-away.
- Showing the linked order inside the Reservations app (the link is stored and shown on the order; the reverse
  view is a follow-up).

## Anti-goals

- A price or option price taken from the browser.
- A double tap or a retried request producing a second round (and a second kitchen ticket).
- A figure on screen (total, paid, due) summed in the browser from a partial payload.
- Two open orders on one table created through this app.
- A sales figure that changes because of how a table was paid.

## Approaches

1. **New Vue section over a new JSON API with one guarded writer (chosen by the owner).** Mirrors take-away and
   reservations. Every rule server-side; legacy pages and endpoints removed.
2. New screens over the legacy endpoints. Rejected: payments, hold/fire and table moves need new server code
   anyway, and the legacy writes have no validation, lock or transaction and trust client option prices.
3. Extend the GraphQL mutations the iOS app uses and build the web app on them. Rejected: untyped `Json!` inputs,
   no refusal contract, and it would couple the web app's release to the iOS app's.

## What exists and is reused

- `Order` (table, adults, minors, waiter, status, `reservation` OneToOne — written by nobody useful, read by
  nobody), `OrderEntryGroup` (= a round), `OrderEntry` (family int, quantity, weight grams, discount €,
  `discount_reason`, `is_paid`, price snapshot), `OrderEntryExtra` (name + price), `OrderEntryCancellation`
  (**one row per cancelled unit** — `ReportSql::cancelledAmount` depends on that).
- Money: `OrderEntry::getPrice()` / `Order::getPrice()` (weight scaling, extras, minus discount, rounded to
  10 cents) — the same math `ReportSql` mirrors. The app's totals come from these, never a new formula.
- "Paid" for the back-office Orders page = every non-zero line has `is_paid` (`OrdersRepository::paidPredicate`,
  `Order::isPaid()`); Reports do not read `is_paid` or `status`, only `cancelled_at`, `created_at`, and `paid_at`
  for table time. So payments must keep `is_paid` and `paid_at` in step and need touch nothing else.
- Kitchen tickets: `public/assets/js/receipt-canvas.js` `drawReceiptOnCanvas(ctx, printer, entries, header,
  helpers)` → ePOS XML → `POST /admin/print-jobs/create` (`waiter` already holds that permission). It groups by
  `timing` only to order/separate; a constant value prints one group. A non-take-away `header.label` prints as a
  big line. Take-away's `useTakeoutPrint.js` holds the reusable loader / canvas / POST loop.
- Patterns: `TakeOutApp\CancelOrder` (transaction, `FOR UPDATE`, refusal as a returned value, one Athens `$now`),
  `users_app/app_skeleton.twig`, `frontend/src/users/lib/api.js`, `useBreakpoint`, `messages/el.js`, the
  structural no-client-clock test, take-out `menu.js` `optionGroupsOf` (real option groups, falling back to one
  optional group built from extras).

## Data changes

Migration `add_orders_app_schema.php` — additive, idempotent, `--dry-run`, **before the code**:

- `order_entries.is_held BOOLEAN NOT NULL DEFAULT false`
- `order_entry_groups.user_id INT NULL → users ON DELETE SET NULL` (who sent the round),
  `order_entry_groups.client_key VARCHAR(36) NULL UNIQUE` (idempotency)
- `order_entry_cancellations.user_id INT NULL → users ON DELETE SET NULL`
- `orders.bill_printed_at TIMESTAMPTZ NULL`
- `order_payments (id, order_id → orders ON DELETE CASCADE, amount NUMERIC(10,2) NOT NULL, method VARCHAR(8)
  — cash|card|other, family INT NULL, share_index INT NULL, share_count INT NULL, share_base NUMERIC(10,2) NULL,
  tendered NUMERIC(10,2) NULL, user_id INT NULL → users ON DELETE SET NULL, created_at TIMESTAMPTZ NOT NULL,
  voided_at TIMESTAMPTZ NULL, voided_by INT NULL → users ON DELETE SET NULL)`, index on `order_id`.

Migration `restrict_orders_app_to_waiters.php` (`--dry-run`, idempotent): sets the `/orders-app/*` row's roles to
`waiter` (today `employee,terminal`), prints the before/after. The unanchored row covers `/orders-app/api/…`.

`timing`: no course is chosen any more; a line stores **6 for a drink (`MenuItem.isDrink`), 1 otherwise** — the
two values the take-away app already writes — so tickets still separate drinks from food and `view_order.twig`
(which hides 0) shows every line. Column, GraphQL field and iOS behaviour untouched.

**Deploy note.** Close every open table before deploying. An order left open from the legacy page has ticked
lines with no payment rows and would read as owed again; the schema migration prints the count of such orders
and warns.

## Rules

**Tables and orders.** A tile is an **open order** (`status='OPEN'`, table not null, not cancelled). A table is
free when it is active and has none. Opening a table takes `pg_advisory_xact_lock(20261208, tableId)` and refuses
(409 `taken`) if an open order exists. States: `seated` (no live line), `ordered`, `attention` (`bill_printed_at`
set and due > 0); "on hold", "part paid" and "paid" (due ≤ 0 with something on it — the table stays open until
closed by hand) are overlays. Sending a round clears `bill_printed_at`. A tile carries: order id, table name,
state, overlays, adults, children, seatedAt, total, paid, held count. Two open orders on one table (iOS or old
data can make them) simply show as two tiles.

**Rounds.** A round is one `OrderEntryGroup` with `user_id` and optional note; number = position by `created_at`.
`POST …/rounds` carries a client-generated `clientKey`; a replay creates nothing and answers exactly as the
first call did, round id included, so the client prints that round's non-held lines either way.
Each line: item must be active and `in_stock`; quantity 1–99; family ≥ 1; note ≤ 255; **choices are ids** resolved
and priced on the server against the item's option groups (required groups satisfied, `max` respected) or, for an
item without groups, its extras; a `kg` item requires `weight` grams (50–20000) and ignores it otherwise (the
options sheet gains a grams field for such items, drawn like its note input, and a tap on the name opens the
sheet as for "must choose options"); price
snapshot from the item; tracked stock decremented (as today, without refusing; APCu cleared).

**Hold and fire.** `is_held` per line, chosen per line before sending (sheet and review). Held lines are on the
bill but not on a kitchen ticket. `POST …/fire` with line ids (or all) clears the flag; already-fired ids are
ignored and the answer lists every requested id that is now not held, so a replay after a lost response still
prints. A table with held lines cannot be closed (409 `held`).

**Change a sent line** (`PUT …/lines/{id}/quantity`, body `{quantity, expected, reason?}`; `expected` ≠ the stored
quantity → 409 `changed`):
- down by n → n cancellation rows (reason text, `user_id`, now), quantity − n, tracked stock restored.
  A reason is required: one of the design's six, or free text for "Other".
- up by n → quantity + n, stock decremented; the extra units share the line's held state.
- **Any** quantity change resets the line's discount to 0 (take-away's rule, extended to increases so a line can
  never be worth less than nothing or stay "on the house" while partly charged); the sheet says so beforehand.
- A line at quantity 0 stays, struck through, with its reason / who / when. A partly cancelled line shows its
  remaining quantity and a small "n cancelled · reason" note (the design shows only the whole case).

**Discount** (`PUT …/lines/{id}/discount`, in the change sheet — not in the design, kept from the legacy page):
a euro amount 0 … the line's undiscounted total (beyond → 422), or "on the house" = the full line with
`discount_reason = 'ON_THE_HOUSE'`.

**Family of a sent line** (`PUT …/lines/{id}/family`, `{family}`, in the change sheet as a row of family chips
with "+"): re-charges the whole line to another family of the table. (The design leaves this as dead code on the
payment screen; without it a moved line could never be put on the right bill.)

**Move a line** (`POST …/lines/{id}/move`, `{quantity, targetOrderId}`): target must be another **open order**
(free tables are not offered — a deviation from the design, which would create a guest-less table). Moving the
whole line re-parents it into a new round on the target noted "Μεταφορά από τραπέζι X" (as today), discount
included; a partial move splits it (same snapshot price, extras, note, weight, held state) and is refused (422)
for a discounted line. The moved line joins family 1 on the target. Both orders are locked, lower id first.

**Move a table** (`POST …/orders/{id}/move`, `{tableId}`): target must be free; both table locks taken; order,
held lines, payments and reservation link move with it; a linked booking's `tables` is rewritten to the new
table's name so the Reservations timeline follows.

**Guests** (`PUT …/orders/{id}/guests`): adults 0–99, children 0–99, total ≥ 1.

**Money.** `total` = `Order::getPrice()`; `paid` = Σ non-voided payments; `due` = total − paid (may go negative
after a cancellation or move; the screens then say how much to give back, and closing is allowed).
Per family: `familyTotal` = Σ its lines, `familyPaid` = Σ payments naming that family. Money not tied to a
family — table and share payments, plus anything a family paid beyond its total — forms a pool that is applied
to the families' remaining balances in family order (A first). `familyDue` is what is left, so
**Σ familyDue = max(0, due)** always and the by-family list can never contradict "still to pay".

**Payments** (`POST …/orders/{id}/payments`, `{amount, method, family?, share?: {index, count}, tendered?,
expectedDue}`): 0 < amount ≤ the scope's due (family due, share amount, or table due), `expectedDue` ≠ current
table due → 409 `changed`; `tendered` (cash only) ≥ amount and is stored; change is shown, not stored or printed
(tender presets as the design computes them). **`is_paid` is recomputed at the end of every write through the
writer** (on both orders for a line move), not only after payments: a line is ticked iff its family's
`familyDue` is 0, and every line is ticked at table due ≤ 0 — so a new round, a cancellation, a move or a void
can never leave a tick the money does not support. `DELETE …/payments/{id}` voids a payment while the order is open
(not in the design; a mistyped amount needs a way out).
**Even split**: the **server** owns the base. The first share of a split fixes `share_base` = the table due at
that moment; a share is `floor(base / n)` cents, the last takes the remainder, n 2–8; a share is paid whole (no
"part of it"). The split is *active* while the most recent non-voided payment belongs to it, it has unpaid
indexes, and `due` still equals base − Σ its paid shares; the payload publishes it (count, base, paid indexes)
so a reload keeps it. A share naming a different count, a paid index, or a split the total has since moved under
→ 409 `changed`, and the waiter splits what is left afresh. Until a first share is paid the split is only a
calculator on the screen. Two-way must be reachable in one tap (the prototype's is not).
**Receipt choice** is Receipt / None (no Invoice: there is nothing to put on one). Receipt prints the bill for
that scope with payments shown — the family's ticket for a family payment, the whole table's for a table or
share payment — so a part payment prints what was paid and what is left.

**Close** (`POST …/orders/{id}/close`): requires due ≤ 0 and no held line → `status='PAID'`, `paid_at = now`,
every line `is_paid`. An order with **no line at all** (seated, then left) is instead `Order::cancel()`led, so
it never counts as a €0 table in Reports or the forecast; an order whose lines were all cancelled closes as
`PAID` and keeps its cancellations on record.

**Bill printed** (`POST …/orders/{id}/bill-printed`): stamps `bill_printed_at`; called after the bill is queued.

**Reservation link.** A booking is a candidate for table T when its status `occupies()`, no non-cancelled order
holds it, its start is within **60 minutes** either side of `serverNow` (same trading-day read as the
Reservations app), and its `tables` names T **or is empty** (a booking nobody gave a table to; listed after the
ones that name T). Free tables carry their candidates and their next later booking today. Opening with
`reservationId` re-checks the rule (422 otherwise), sets `order.reservation`, marks the booking `arrived`, and
gives a table-less booking this table. The order header then shows the booking's name and time.

**iOS.** Out of scope by owner decision (2026-12-08): table orders are taken on the web app only. The iOS app
and the GraphQL order mutations are left exactly as they are, and the two must not be used on the same table —
iOS pays by ticking lines, knows nothing of payments by amount, takes no table lock, and runs under the
`terminal` login. Each waiter signs in as themselves; the shared `terminal` login no longer takes table orders.

## Backend

Namespace `Application\Actions\OrdersApp\Api\`; routes in the existing `/orders-app` group; `'/orders-app/api/'`
joins `JsonResponse::API_PREFIXES` (flip the assertion in `JsonResponseTest`).

| | |
|---|---|
| `GET /orders-app/` | `OrdersApp\Homepage` → skeleton, `section:'orders'`, props = board payload |
| `GET api/data` | `BoardData::payload(?now)` — `{serverNow, user{name}, nav[{key,label,href}], summary{open, attention, free}, orders[tile], freeTables[{id, name, candidates[], nextBooking}], printers[{id, name, isReceiptPrinter}]}` |
| `GET api/orders/{id}` | `OrderData::payload(id, ?now)` — table, guests, seatedAt, state, reservation, `total/paid/due` (cents), `heldCount`, `families[{n, label, total, paid, due, itemCount}]`, `rounds[{id, number, sentAt, by, note, lines[{id, itemId, name, quantity, total, held, family, note, options[], weight, discount, onTheHouse, printerIds[], cancelled[{count, reason, by, at}]}]}]`, `payments[]`, `split`, `billPrintedAt`, `nextRound` |
| `GET api/menu` | menu **"Default"**: sections → active items `{id, name, description, price, priceUnit, outOfStock, optionGroups, printerIds (effective)}`, default-language names |
| writes | `POST api/orders`, and the routes named under Rules |

Every write goes through one door, `OrderWriter::write(orderId, callable)`: transaction, `FOR UPDATE` on the
order (and the second order / table locks where named), status must be `OPEN` (else 409 `closed`), one Athens
`$now`, refusal as a returned value, flush, then **answer `OrderData::payload()`** (the round and fire answers
also carry the ids of the lines to print). Money leaves the server as integer cents; timestamps ISO-8601 with
offset. `nav` is the take-away / employee home / reservations links filtered by `PermissionRule::openable()`.

Also: `Login` sends a `terminal` user to `/take-out/` (it pointed at `/orders-app/`, which that role loses) and
a user whose only landing role is `waiter` to `/orders-app/` (today such a user is signed in and sent nowhere).

## Front end

`frontend/src/users/sections/orders/`, Greek copy in `messages/el.js` (the design's English copy translated;
its disabled-button-says-why behaviour kept), URL state `?order=&view=` (`menu|pay|bill`) via the users
`useUrlState`. Layout, colour and spacing follow `design/orders-app-design/screens/*.dc.html` exactly; the
sample data is thrown away. Tablet has no Open-table drawing: it shows the phone screen as a centred dialog.

- Board polls ~15 s (request token, quiet stale notice), also re-reading an open order — never touching a draft.
- The draft round (lines, families, notes) lives in the browser and survives a reload (`sessionStorage`, per order).
- Families are the numbers on the table's lines plus any added in the draft; label A–Z, then the number.
- No client clock: "5 min ago", "1h 10m", "since 20:48" derive from `serverNow` (structural test over the
  section; the shared `receipt-canvas.js` stamps its own ticket time and is outside it, as for take-away).
- Review keeps the design's "charge n of q to…" split and "+ new family".
- Shared pure helpers are moved to `users/lib/`, not copied (option groups, ticket loader / POST loop);
  `api.js` gains `delete`.

**Printing** (browser-composed, queued, reports *queued*, never throws):
- Send round → for each active printer, the round's **non-held** lines through `drawReceiptOnCanvas`
  (label empty for round 1, `EXTRA` after; the round note in `header.notes`); title
  `<printer> · Τραπέζι <t> · γύρος N`.
- Fire → the fired lines, label `FIRE`. Quantity increase on a non-held line → the extra units, label `EXTRA`.
- A failed queue shows which printer did not get its ticket with **Print again**; each round on the table
  screen also has a small reprint (label `REPRINT`, the round's live lines at their current quantities) —
  kitchens lose tickets, and the legacy page had it.
- As today, a receipt printer also gets a copy of every round ticket (the composer's own routing rule).
- Bill → a section-local composer on a 576 px canvas → `ReceiptBuilder.canvasToEposXml`: one ticket or one per
  family, lines merged per item (no cancelled, no zero-price), optional family subtotals, optional payments and
  TO PAY / PAID IN FULL, copies 1–3, "Δεν αποτελεί απόδειξη". Printer list = active receipt printers (no
  status column — nothing reliable to show); the last choice is remembered on the device.

## Retired

Templates `orders_app/*.twig`; actions `CreateOrder`, `UpdateOrder`, `OrderPayment`, `PrintOrderReceipt`,
`TransferOrderEntry`, `CatchOfTheDay` (already dead) and their routes. Tests that pin them are updated, not
deleted blind: `PrintJobTitleSweepTest`, `FloorQueries` (+ `EffectivePrintersTest`'s use of it),
`GraphQlQueryValidationTest` counts, `PublicAssetTwigTest`. `users_app/create_order.twig` (staff meals), the
GraphQL mutations and `admin/view_order.twig` stay.

## Testing

Functional tests per write (happy path, each refusal, the replay / `expected` guards, lock presence), payload
tests (figures equal `Order::getPrice()`; a closed order reads *paid* on the back-office Orders page; Reports
sales unchanged by payments), the reservation candidate window at its edges, Vitest per component and for the
pure helpers (split shares, tender presets, family dues mirrored from the server rule), `npm run build`.

## Build order (one branch)

1. Schema, board, open a table (with the reservation prompt), table detail read.
2. Menu, options, families, review, send / hold, fire, kitchen tickets.
3. Change quantity / cancel / discount, move a line, move a table, guests.
4. Payments, split, void, close.
5. Print bill; retire the legacy pages; permissions migration; docs.

## Left to the builder

Component breakdown, payload field names beyond those listed, serializer layout, exact Greek wording.
