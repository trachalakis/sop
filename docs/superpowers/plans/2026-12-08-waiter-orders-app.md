# Waiter Orders app — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** replace the legacy `/orders-app/` pages with a phone + tablet Vue section over a guarded JSON API:
tables, rounds, hold and fire, families, change / cancel / move, payments, bill printing.

**Architecture:** one Vue section `frontend/src/users/sections/orders/` on `users_app/app_skeleton.twig`; JSON
API under `/orders-app/api/` in `Application\Actions\OrdersApp\Api\`; every write through `OrderWriter` and every
figure through the pure `OrderMoney`. Tickets are composed in the browser and queued via `/admin/print-jobs/create`.

**Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL (`ddev exec vendor/bin/phpunit`); Vue 3.5 + Vitest
(`cd frontend && npx vitest run`, `npm run build`).

**Spec:** `docs/superpowers/specs/2026-12-08-waiter-orders-app-design.md` — read it. Its **Rules** section is
binding, verbatim: every bound, refusal code and formula a task needs is there and is not repeated here.
**Design:** `design/orders-app-design/` (`README.md`, then the screen's `screens/*.dc.html` and `png/`).

## Global Constraints

- Layout, colour, spacing and behaviour follow the screen files exactly; sample data is thrown away. Copy is
  Greek in `frontend/src/users/messages/el.js` (translate the design's English); disabled buttons say why.
- Prices, option prices and totals are computed on the server only. Money in payloads is **integer cents**;
  timestamps ISO-8601 with offset; one Athens `$now` per request (`HoursSupport::now()`).
- No client clock in the section (`Date.now(` / `new Date()` / `performance.now(` banned by a structural test).
- Line totals are `OrderEntry::getPrice()`; no second pricing formula anywhere.
- One `OrderEntryCancellation` row **per cancelled unit**.
- A refusal is a returned value, never an exception thrown out of `wrapInTransaction` (ORM 3 closes the EM).
- Do not edit `public/assets/js/receipt-canvas.js`, `receipt-builder.js`, the GraphQL mutations, `ios/`, or the
  take-away app's behaviour (moving a pure helper out of it into `users/lib/` with its tests is allowed).
- The two migrations are **written and run by the controller**; implementers make no schema change and run none.
- Commit by file name only (never `git add -A` / `.` / `-u`); never touch `CLAUDE.md`, `design/`, or files
  outside the task.

## Review Focus

- A replayed `POST …/rounds` (same `clientKey`) creating a second round or decrementing stock twice. (Task 4)
- `is_paid` left ticked after a non-payment write raises a family's due (new round, quantity up, line moved in,
  payment voided), or left unticked when a cancellation brings a due to 0. (Tasks 1, 4, 6, 8)
- A split share accepted after the table total moved under it, a paid index paid twice, a changed count. (Task 8)
- Reservation candidates at the window edges (exactly ±60 min), a table-less booking, a booking already held by
  another order, a cancelled / no-show booking. (Task 2)
- Garbage in a line: unknown / inactive / out-of-stock item, a choice id from another item, a required group
  unmet, `max` exceeded, a `kg` item without weight, quantity 0 or 100, a discount above the line. (Tasks 4, 6)

---

### Task 0 (controller): migrations

Write `migrations/add_orders_app_schema.php` and `migrations/restrict_orders_app_to_waiters.php` per the spec's
**Data changes** (shared `migrations/lib/` helpers, `--dry-run`, idempotent; the first also prints the count of
open table orders with ticked lines and no payments). Show the owner the `--dry-run` output; run the first on
approval. The second runs at Task 10.

### Task 1: entities and `OrderMoney`

**Files:** modify `src/Domain/Entities/{OrderEntry,OrderEntryGroup,OrderEntryCancellation,Order}.php`; create
`src/Domain/Entities/OrderPayment.php`, `src/Domain/Repositories/OrderPaymentsRepository.php`,
`src/Application/Services/Orders/OrderMoney.php`; bind the repository in `app/dependencies.php`; tests
`tests/Unit/Orders/OrderMoneyTest.php`, `tests/Functional/OrdersApp/OrderEntitiesTest.php`.

**Produces:**

```php
// entities (columns per the spec's Data changes)
OrderEntry::isHeld(): bool / setHeld(bool)
OrderEntryGroup::getUser(): ?User / setUser(?User); getClientKey(): ?string / setClientKey(?string)
OrderEntryCancellation::getUser(): ?User / setUser(?User)
Order::getBillPrintedAt(): ?DateTimeImmutable / setBillPrintedAt(?DateTimeImmutable)
Order::getPayments(): Collection<OrderPayment>            // OneToMany, cascade persist, ordered id ASC
OrderPayment: id, order, amount (cents via getAmountCents()/setAmountCents(int)), method ('cash'|'card'|'other'),
  family ?int, shareIndex ?int, shareCount ?int, shareBaseCents ?int, tenderedCents ?int, user ?User,
  createdAt, voidedAt ?, voidedBy ?User; isVoided(): bool; void(DateTimeImmutable, ?User): void

final class OrderMoney   // pure, integer cents, no DB
{
    /** @param list<array{id:int, family:int, total:int, quantity:int}> $lines   live and cancelled lines
     *  @param list<array{family:?int, amount:int, shareIndex:?int, shareCount:?int, shareBase:?int}> $payments
     *         non-voided, oldest first
     *  @return array{total:int, paid:int, due:int,
     *    families: array<int, array{total:int, paid:int, due:int, itemCount:int}>,   // keyed by family number, ASC
     *    paidLineIds: list<int>,
     *    split: null|array{count:int, base:int, shares:list<int>, paidIndexes:list<int>}} */
    public static function figures(array $lines, array $payments): array;
    /** @return list<int> floor(base/count) each, the last takes the remainder */
    public static function shares(int $base, int $count): array;
    public static function of(Order $order): array;   // builds the two lists from the entity, calls figures()
}
```

`itemCount` = Σ quantity. Family dues, `paidLineIds` and the active split follow the spec's **Money**,
**Payments** and **Even split** rules exactly (pool applied in family order; a line is paid iff its family's due
is 0 or the table due ≤ 0).

**Tests (hand-computed):** no payments; a family payment settling A only (`paidLineIds` = A's lines); the spec
reviewer's case — total 100 (A 60, B 40), table payment 50 → dues A 10, B 40, Σ = 50; a family over-paid after a
cancellation feeds the pool; due negative → every line paid, dues 0; `shares(1000, 3)` = `[333, 333, 334]`;
split active after share 1 of 3; inactive once all paid, once a later non-share payment exists, and once
`due ≠ base − Σ paid shares`; a zero-quantity line counts nothing; an empty order → all zeros, `split` null.
Entity test: each new column round-trips; voiding a payment removes it from `of()`.

Unit + functional suites green; commit.

### Task 2: read API, the writer, opening a table

**Files:** create in `src/Application/Actions/OrdersApp/Api/`: `BoardData.php`, `OrderData.php`, `MenuData.php`,
`OrderWriter.php`, `ReservationLink.php`, `ShowOrder.php`, `ShowMenu.php`, `OpenTable.php`, `SetGuests.php`;
modify `src/Application/Actions/OrdersApp/Homepage.php`, `src/Application/Actions/Login.php`,
`src/Application/Http/JsonResponse.php` (+ `tests/Unit/JsonResponseTest.php`), `app/routes.php`,
`src/Domain/Repositories/OrdersRepository.php`; tests `tests/Functional/OrdersApp/{BoardDataTest,OrderDataTest,
MenuDataTest,OpenTableTest,ReservationLinkTest,OrdersAppPageTest}.php`.

**Consumes:** Task 1. **Produces:**

```php
BoardData::payload(?DateTimeImmutable $now = null): array
// {serverNow, user:{name}, nav:[{key,label,href}], summary:{open, attention, free},
//  orders:[{id, table:{id,name}, state:'seated'|'ordered'|'attention', held:int, partPaid:bool, paidUp:bool,
//           adults, children, seatedAt, total, paid}],                       // table position, then id
//  freeTables:[{id, name, candidates:[{id, name, time:'HH:MM', adults, children, hasTable:bool}],
//               nextBooking:null|{time, name, people}}],
//  printers:[{id, name, isReceiptPrinter}]}                                   // active printers
OrderData::payload(int $orderId, ?DateTimeImmutable $now = null): ?array      // null → 404
// {serverNow, id, table:{id,name}, adults, children, seatedAt, state, waiter, reservation:null|{id,name,time},
//  total, paid, due, heldCount, itemCount, nextRound:int, billPrintedAt,
//  families:[{n, label, total, paid, due, itemCount}], split,
//  rounds:[{id, number, sentAt, by, note, lines:[{id, itemId, name, quantity, total, unit, held, family, note,
//    options:[string], weight, discount, onTheHouse, isDrink, menuPosition, printerIds:[int],
//    cancelled:[{count, reason, by, at}]}]}],                                 // rounds oldest first
//  payments:[{id, amount, method, family, shareIndex, shareCount, by, at}]}   // non-voided
MenuData::payload(): array
// {sections:[{id, name, items:[{id, name, description, price, priceUnit, outOfStock, isDrink, menuPosition,
//   printerIds, optionGroups:[{id, title, required, max, choices:[{id, name, price}]}]}]}]}
//   menu named "Default"; an item with no option groups gets one optional group built from its extras
//   (choice id = "x<extraId>"), mirroring take-out's optionGroupsOf.
OrderWriter::write(int $orderId, callable $work, ?int $otherOrderId = null): array
//   $work(Order $order, DateTimeImmutable $now, User $user, ?Order $other): array  — ['refusal'=>[status,code,
//   message,fields?]] or extra keys for the answer. Does: transaction; FOR UPDATE on the order(s), lower id
//   first; 404 on a miss; 409 `closed` unless OPEN and not cancelled; runs $work; recomputes every line's
//   is_paid from OrderMoney (both orders); flush. Returns ['refusal'=>…] or ['orderId'=>int] + extra.
OrderWriter::respond(Response $r, array $result): Response   // JsonResponse::error, or ok(OrderData payload + extra)
ReservationLink::candidatesFor(string $tableName, DateTimeImmutable $now): list<Reservation>
ReservationLink::isCandidate(Reservation $r, string $tableName, DateTimeImmutable $now): bool
```

Routes (inside the `/orders-app` group): `GET /api/data`, `GET /api/orders/{id}`, `GET /api/menu`,
`POST /api/orders` `{tableId, adults, children, reservationId?}`, `PUT /api/orders/{id}/guests`. `OpenTable`
takes `pg_advisory_xact_lock(20261208, tableId)` itself (there is no order yet) and answers `OrderData`.
`Homepage` renders `users_app/app_skeleton.twig` with `section:'orders'`, `pageTitle`, props = `BoardData::payload()`
(the legacy twigs stay on disk until Task 10; `GET /orders-app/` fails until Task 3 builds the entry — expected).
`Login`: per the spec. Add `'/orders-app/api/'` to `JsonResponse::API_PREFIXES`.

**Tests:** board lists open table orders only (no take-away, no cancelled, no closed), each state and overlay,
free tables = active minus occupied, summary counts; order payload figures == `Order::getPrice()` in cents, a
cancelled line's `cancelled[]`, a round's `by`; menu hides inactive items, marks `in_stock=false` and tracked
quantity ≤ 0 as `outOfStock`, extras fallback group, effective `printerIds`; open: 201 shape, **409 `taken`** on
an occupied table, 422 on inactive table / zero guests / 100 adults, lock statement present (`QueryLog`);
reservation: the five Review-Focus cases, link sets `arrived`, writes the table name onto a table-less booking,
a non-candidate `reservationId` → 422 and nothing written; guests bounds; a write without `X-Requested-With` →
400; page test: props == `GET /api/data`. Full `phpunit` green; commit.

### Task 3: front end — scaffold, board, open a table, table detail (read)

**Files:** create `frontend/src/users/sections/orders/`: `main.js`, `OrdersApp.vue`, `useOrders.js`, `Board.vue`,
`TableTile.vue`, `OpenTable.vue`, `TableDetail.vue`, `GuestCounters.vue`, `labels.js` (family label, elapsed /
"ago" from `serverNow`), `orders.css`, `fixtures.js`, tests for each incl. `noClientClock.test.js`; modify
`frontend/src/users/lib/api.js` (add `delete`), `frontend/src/users/messages/el.js` (`orders` block).

**Consumes:** Task 2's three payloads and two writes. **Screens:** OrdersHome, TablesWeb, OpenTable, TableDetail.

**Produces (later front-end tasks build on these):**

```js
useOrders(initialBoard) → { board, order, view, loading, stale,
  openOrder(id), closeOrder(), setView('menu'|'pay'|'bill'|null),
  createOrder({tableId, adults, children, reservationId}),      // → {ok, order} | {ok:false, status, code, message, fields}
  write(method, path, body),   // every order write: applies the answered payload to `order`, bumps the poll
                               // token, returns {ok, data} | {ok:false, status, code, message, fields}
  refresh() }
labels.js: familyLabel(n) /* 1→'A' … 26→'Z', then String(n) */, agoLabel(iso, serverNow), elapsedLabel(iso, serverNow)
```

`?order=&view=` via `users/lib/urlState.js`; board poll ~15 s with a request token and a quiet stale notice (as
`useTakeout`), re-reading the open order too; a 404 on the order clears `?order=`. Tablet = board with the
detail in the right panel and `OpenTable` as a centred dialog; phone = one screen at a time. `OpenTable`: the
design's banner rules minus seats; when the picked table has `candidates`, the link question (one → yes/no; more
→ a list with "neither"; a yes pre-fills the counters from the booking); both exits. `TableDetail` shows rounds,
held banner, cancelled lines, round and line notes, payment summary, guest counters (live), and the three
toolbar buttons + pencil + table-name button as **emitted events** (wired in Tasks 5, 7, 9); the Fire buttons
render but are wired in Task 5. No "Served" pill, no room, no seats.

**Tests:** tile per state / overlay incl. aria label; header and footer counts with singular / plural; OpenTable
disabled copy for each reason, candidate prompt one / many / none, booking banner; TableDetail renders a
part-cancelled and a wholly cancelled line, held banner list; `useOrders` drops a stale poll answer after a
write, clears the order on 404; `labels` at 0 min ("just now"), 59 min, 70 min; no-client-clock. `vitest` +
`npm run build` green; commit.

### Task 4: backend — send a round, fire

**Files:** create `Api/SendRound.php`, `Api/FireLines.php`, `src/Application/Services/Orders/RoundBuilder.php`;
routes `POST /api/orders/{id}/rounds`, `POST /api/orders/{id}/fire`; tests
`tests/Functional/OrdersApp/{SendRoundTest,FireLinesTest}.php`.

**Consumes:** `OrderWriter`, `MenuData`'s choice-id convention. **Produces:**

```
POST rounds  {clientKey, note, lines:[{itemId, family, quantity, hold, note, weight?, choiceIds:[string]}]}
   → OrderData + {roundId, printLineIds:[int]}          // the round's non-held line ids; identical on a replay
POST fire    {lineIds:[int]} | {all:true}
   → OrderData + {printLineIds:[int]}                   // every requested id that is now not held
RoundBuilder::build(Order, array $body, User, DateTimeImmutable): array   // ['refusal'=>…] | ['group'=>OrderEntryGroup]
```

Validation and effects per the spec's **Rounds** and **Hold and fire** (timing 6 for a drink else 1; price and
option prices from the server; stock decrement + APCu clear; `bill_printed_at` cleared). An empty `lines` → 422.
A replay is detected by `client_key` **before** anything is built. A refusal names the offending line index in
`fields`.

**Tests:** happy path (snapshot price, extras resolved by id with server prices, weight kept for `kg` only,
held flag, family, round `user`, drink → timing 6); the round total equals the menu maths; the replay case (one
round, stock decremented once, same `roundId` / `printLineIds`); each Review-Focus garbage case → 422 and
nothing written; `is_paid` unticked on a previously settled family; fire one / all / already-fired (ids still
answered) / a line of another order (422); closed order → 409. `phpunit` green; commit.

### Task 5: front end — menu, options, review, send, kitchen tickets, fire

**Files:** create `sections/orders/`: `MenuView.vue`, `OptionsSheet.vue`, `ReviewPanel.vue`, `FamilyBar.vue`,
`SentView.vue`, `draft.js`, `useOrdersPrint.js`, tests; create `frontend/src/users/lib/ticketPrint.js` (the
script loader, canvas context, ePOS wrap and print-job POST loop moved out of
`sections/take-out/useTakeoutPrint.js`, which then imports them — its tests stay green); modify `TableDetail.vue`,
`OrdersApp.vue`, `el.js`.

**Screens:** MenuA, Review, MenuWeb, ItemOptions(+Web). **Consumes:** `GET /api/menu`, Task 4's two writes,
`board.printers`.

```js
draft.js (pure): emptyDraft(), addPlain(draft, item, family), removePlain(draft, item, family),
  addConfigured(draft, {item, family, quantity, hold, note, weight, choiceIds}), updateLine, removeLine,
  toggleHold(draft, key), reassign(draft, key, quantity, family) /* partial → splits the line */,
  addFamily(draft, existingFamilies), lineUnit(item, choiceIds, weight), roundTotal(draft, menu),
  missingFor(item, choiceIds, weight) /* the group title or 'weight' that blocks Save, else null */,
  toBody(draft, clientKey) /* the POST rounds body */
useOrdersPrint(board, order) → { printRound(roundId, lineIds, label), reprintRound(roundId), failures }
```

The draft persists per order in `sessionStorage` (try/catch; the page works without it) together with its
`clientKey` (`crypto.randomUUID()`), cleared on a successful send. `lineUnit` mirrors `OrderEntry::getPrice()`
for one unit (weight scaling, then extras) for display only — the sent figures come from the answer. A tap on a
name adds a plain line unless the item has a required group or is `kg` (then the sheet opens); out-of-stock
does nothing. Send-button copy per the design ("send N" / "save N on hold" / "nothing to send"). After a 200:
print `printLineIds` — for each active printer, `drawReceiptOnCanvas` with the lines routed by the composer's
own rule (entries shaped from the order payload: `timing` = 6 for `isDrink` else 1, `printers` from
`printerIds`, the item name as its translation), `header.label` `''` for round 1 / `'EXTRA'` after / `'FIRE'` /
`'REPRINT'`, `header.notes` = the round note, title `<printer> · Τραπέζι <t> · γύρος N`. A failed queue lists
the printer with **Print again**; nothing throws. Fire / Fire all call the fire write then print with `'FIRE'`.
Each round header gets the small reprint button.

**Tests:** `draft` — merge of plain taps per item+family, sheet saves never merge, partial reassign splits,
family letters, `missingFor` for required / min>1 / kg, `roundTotal` incl. held lines, `toBody`; OptionsSheet
tags ("Required · pick 1" → done, "up to N" disables at max), Save copy for each blocked state, grams field only
for `kg`; Review totals rows and send copy; `useOrdersPrint` builds entries / header / title per label, skips a
printer with no lines, records a failure and retries it; sessionStorage throwing does not break the view;
take-out's print tests still pass. `vitest` + build green; commit.

### Task 6: backend — change, cancel, discount, family, moves

**Files:** create `Api/ChangeQuantity.php`, `Api/SetDiscount.php`, `Api/SetFamily.php`, `Api/MoveLine.php`,
`Api/MoveTable.php`; routes `PUT /api/lines/{id}/quantity` `{quantity, expected, reason?}`,
`PUT /api/lines/{id}/discount` `{amount}` | `{onTheHouse:true}`, `PUT /api/lines/{id}/family` `{family}`,
`POST /api/lines/{id}/move` `{quantity, targetOrderId}`, `POST /api/orders/{id}/move` `{tableId}`; tests
`tests/Functional/OrdersApp/{ChangeQuantityTest,SetDiscountTest,SetFamilyTest,MoveLineTest,MoveTableTest}.php`.

Line routes resolve the owning order id from `order_entries.order_id` as a bare column **before** entering
`OrderWriter::write`. Rules per the spec's **Change a sent line**, **Discount**, **Family of a sent line**,
**Move a line**, **Move a table** (the table move takes both table advisory locks, lower id first, namespace
`20261208`). The quantity answer adds `{printLineId, printQuantity}` when units were added to a non-held line.

**Tests:** down by 2 → two cancellation rows with user + reason, stock restored, discount reset; down without a
reason → 422; "Other" with blank text → 422; `expected` mismatch → 409 `changed`; up → stock decremented, held
state kept, discount reset, print hint only when not held; quantity to 0 keeps the line; discount at the bound,
above it (422), on the house sets the reason, 0 clears it; family change moves the money between families
(`OrderData` dues); whole-line move (new round on the target with the transfer note, family 1, discount kept),
partial move (split, source quantity reduced, no cancellation rows), partial move of a discounted line → 422,
target closed / same order → 422/409, `is_paid` recomputed on both; table move to an occupied table → 409,
linked booking's `tables` rewritten; every route on a closed order → 409. `phpunit` green; commit.

### Task 7: front end — change item, move table

**Files:** create `sections/orders/`: `ChangeItem.vue`, `MoveTable.vue`, `change.js` (pure: summary line and
confirm-button copy from `{sent, quantity, reason, otherText}`), tests; modify `TableDetail.vue`, `OrdersApp.vue`,
`useOrdersPrint.js` (print the added units, label `'EXTRA'`), `el.js`.

**Screens:** ChangeItem(+Web), MoveTable(+Web). The stepper opens at the sent quantity. Beyond the drawings (per
the spec): a discount block (amount field + "on the house"), a family-chips row, the "discount will be removed"
note when the quantity differs and the line is discounted, and move targets = other **open** tables only
(`board.orders`; no free-table grid). No Undo buttons; the done states keep their other buttons. A 409 `changed`
re-reads and says the line changed.

**Tests:** `change.js` for every confirm-label state in the design; reason list + "Other" text rule; move stepper
1…sent and disabled "pick a table"; MoveTable lists free tables only and its done state; discount field bound.
`vitest` + build green; commit.

### Task 8: backend — payments, void, close, bill printed

**Files:** create `Api/TakePayment.php`, `Api/VoidPayment.php`, `Api/CloseOrder.php`, `Api/BillPrinted.php`;
routes `POST /api/orders/{id}/payments`, `DELETE /api/payments/{id}`, `POST /api/orders/{id}/close`,
`POST /api/orders/{id}/bill-printed`; tests `tests/Functional/OrdersApp/{TakePaymentTest,VoidPaymentTest,
CloseOrderTest,OrdersAppReportsParityTest}.php`.

Rules per the spec's **Payments**, **Even split**, **Close**, **Bill printed**. The payment answer adds
`{paymentId, change}` (`change` = tendered − amount, cash only).

**Tests:** family payment settles that family's lines only; part payment leaves them unticked; table payment at
due → all ticked; amount above the scope's due / zero / bad method / tender below amount → 422; `expectedDue`
mismatch → 409; split: first share fixes the base, shares 2…n, last takes the remainder, the three Review-Focus
refusals, part of a share → 422; void restores dues and unticks, void on a closed order → 409, double void is a
no-op; close: due > 0 → 409 `due`, held line → 409 `held`, happy path sets `PAID` + `paid_at` + all ticked, an
order with no line is cancelled (`cancelled_at` set) instead, an all-cancelled order closes `PAID`; bill-printed
turns the board state to `attention` and a later round clears it. Parity: a closed order reads **paid** from
`Admin\Api\Orders\ListData` and its drawer; `ReportService::overview()` sales for the day are identical before
and after payments are recorded. `phpunit` green; commit.

### Task 9: front end — payment, print bill

**Files:** create `sections/orders/`: `PaymentView.vue`, `PaySheet.vue`, `PrintBill.vue`, `money.js` (pure:
`tenderPresets(amountCents)`, `shares(base, count)` mirroring `OrderMoney::shares`), `billTicket.js`, tests;
modify `TableDetail.vue`, `OrdersApp.vue`, `useOrdersPrint.js` (`printBill`), `el.js`.

**Screens:** Payment(+Web), PrintBill(+Web). **Consumes:** Task 8's routes.

```js
billTicket.js: ticketsFor(order, {mode:'one'|'family', familyNs, groupByFamily, showPayments}) → [ticketModel]
               drawBill(ctx, ticketModel, {siteName}) → height          // 576 px canvas
useOrdersPrint: printBill(ticketModels, {printerId, copies}) → {queued, failures}   // then POST bill-printed once
```

Payment: tabs By family / Whole table; family cards from `order.families` (figures from the payload, never
summed locally); "pay everything remaining" when more than one family owes; even split as a calculator until the
first share is paid, then driven by `order.split` (two-way reachable in one tap; no "part of it" on a share);
pay sheet — full / part, Cash / Card / Other, cash tender presets required, receipt Receipt / None; done state
with change and the close button only at due ≤ 0; payments list where a row can be removed after a confirm;
close refusals shown inline with the server sentence. A Receipt prints `ticketsFor` that scope with payments
shown, on the remembered bill printer (`localStorage`, try/catch; default the first active receipt printer).
PrintBill per the design (tabs, family ticks, two options, copies 1–3, preview pager, printer list without a
status column, disabled copy, done state). Ticket lines merge per item, skip cancelled and zero-price lines;
a family ticket lists that family's payments; footer «Δεν αποτελεί απόδειξη»; title `Λογαριασμός · Τραπέζι <t>`.

**Tests:** `tenderPresets` (exact + next 5/10/20/50, de-duplicated, first four) and `shares`; PaySheet confirm
copy for each state and the reset of tender on method / amount change; family card chips Paid / Due / Empty;
split rows from `order.split`; close button absent while money is owed; `ticketsFor` — one vs per family,
merge, payments block → TO PAY / PAID IN FULL, grouping subtotals; `printBill` queues tickets × copies and
calls bill-printed once. `vitest` + build green; commit.

### Task 10: retire the legacy pages

**Files:** delete `src/templates/orders_app/*.twig` and `src/Application/Actions/OrdersApp/{CreateOrder,
UpdateOrder,OrderPayment,PrintOrderReceipt,TransferOrderEntry,CatchOfTheDay}.php`; remove their routes and
imports in `app/routes.php`; update `tests/Functional/PrintJobTitleSweepTest.php`, `tests/Support/FloorQueries.php`
(+ `EffectivePrintersTest`'s use of the deleted entry — repoint it at a surviving live query),
`GraphQlQueryValidationTest` (counts and the catch-of-the-day pins), `PublicAssetTwigTest`; fix any comment that
names a deleted class as live.

Grep `src/`, `frontend/src/`, `tests/` for each deleted route and class first; nothing else may still call
them (`users_app/create_order.twig`, `admin/view_order.twig`, the GraphQL mutations and `HomeData`'s tile
stay). No real assertion is dropped: a test about a deleted page goes; a test about a rule that survives is
repointed. Full `phpunit` + `vitest` + build green; commit. The controller then runs
`restrict_orders_app_to_waiters.php` (dry-run first).

### Task 11 (controller): docs

`CLAUDE.md` — an Orders-app section and the migration block, via git plumbing (the owner's uncommitted lines stay
unstaged); the memory index.
