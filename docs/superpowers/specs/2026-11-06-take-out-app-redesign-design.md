# Take-away (take-out) app redesign — design

**Date:** 2026-11-06
**Design reference:** `design/T1 - Take-away/Takeaway.dc.html` (phone), `design/T2 - Take-away/TakeawayWeb.dc.html` (tablet/web).
**Replaces:** the UI of the existing `/take-out/` app (`src/templates/take_out_app/{homepage,create_order,update_order}.twig`) with a new Vue section, **keeping the existing backend, entities, routes-group, numbering, fiscal queue and printing**.

## Intent

Counter staff at the restaurant/café take **walk-in take-away orders** and collect payment; the kitchen gets a ticket, the customer gets a numbered ticket when they'll pay on pickup. Separately, customers submit **online order requests** from the public website that staff **accept or reject**. The current UI is a legacy Bootstrap/jQuery-ish set of Twig pages; this redesigns it to the new look (phone + tablet) while preserving every behaviour the floor relies on. The owner's framing: "the take-out order works by people walking in at the restaurant/café and just ordering," and "keep the online request → accept/reject feature, clearly visible inside the take-away screen."

**Naming:** keep the **old naming convention** — the app stays `/take-out/` and `TakeOutApp` in code and **"Take-away"** in the UI (as the codebase and mockups already have it). No rename.

## Goals

- **The "To pay" list** — the orders waiting to be collected (every OPEN, unpaid take-out order: walk-in *pay-at-pickup* orders **and** accepted online orders). Each card shows the day number `#N`, its items, how long it has been waiting (amber past a threshold), any note, and the total; with a primary **Mark as paid** (confirm dialog → the order leaves the list) and a ⋯ menu.
- **New order** — pick from the **live menu** (categories → items), with the item's **real structured option groups** (required / optional, "pick one" / "up to N"), per-item note, quantity, and **weight** for per-kg items; an order-level kitchen note; choose **Paid now** or **Pay at pickup**; **place** → the order is created, fires to the kitchen and prints, and a **numbered customer ticket** prints for pay-at-pickup. Phone builds it in two steps (items → payment); tablet shows menu and order side-by-side.
- **The ⋯ menu per order**: **reprint the customer ticket**, **reprint the kitchen ticket**, **edit the order**, **cancel the order**.
- **Edit an order** (kept from today): change line quantities, apply a **discount** (with reason), and **cancel single lines** on an already-placed OPEN order; reprint. (Adding brand-new lines to a placed order is **not** supported, as today.)
- **Online requests, folded into the same screen** — a clearly visible area with a **count of what's waiting**, each request showing the customer, items and total, with **Accept** (choosing an ETA) and **Reject**. Accepting creates the order and fires/prints it exactly as today.
- **Phone-first and tablet**, Greek UI, on the users-app skeleton, matching the design's colours/spacing/type.

## Non-goals

- No change to **who can order online or how** (the public `/order/submit` customer site is untouched), to the **menu system**, to the **fiscal `EcrJob` queue**, to **order numbering**, or to the **print pipeline** (client-side ePOS canvas → `POST /admin/print-jobs/create`).
- No new **payment modes** — only *paid-now* vs *pay-at-pickup*, exactly as the design and today's code have it. No card/split/cash-drawer handling.
- No **add-new-line** editing of a placed order (only qty/discount/cancel-line, as today).
- No redesign of the **customer-facing** order/status pages, the waiter (`/orders-app`) or take-away **kitchen** screens.
- Not a data-model change: take-out orders remain the shared `Order` with `table IS NULL`.

## Anti-goals

- A second order-creation, payment, numbering or printing path. The redesign is **UI + the take-out JSON API**; it must route order creation through `TakeOutOrderFactory`, payment through the existing payment semantics, numbering through `OrdersRepository::getNextTicketNumber()`, and printing through the browser canvas → `/admin/print-jobs/create`.
- Losing the **online-request inbox**, its 15s refresh, or the accept/reject + ETA flow.
- Losing **editing or discounts** on placed orders.
- A cancel that silently corrupts the **fiscal** side or **reports** (see the cancel decision below).
- "On shift / now / waiting time" taken from the **client clock** (must come from the server).

## How it works today (the ground the redesign builds on)

Mapped from the code (see `TakeOutApp/*`, `TakeOutOrderFactory`, `OrdersRepository`, `take_out_requests`):

- **A take-out order is the shared `Order`** with `table = NULL`. Per-day human number is `Order::ticketNumber`, assigned by `OrdersRepository::getNextTicketNumber()` (MAX+1 over take-out orders since the **05:00 business-day** start; restarts at 1 daily). Lines are `OrderEntry` (menuItem, `menuItemPrice` snapshot, quantity, `weight`, `timing`, `notes`, `isPaid`, `discount`/`discountReason`) with `OrderEntryExtra` children (name+price **snapshots**) and an `OrderEntryGroup` holding the order-level note. Status is a free-text string: `OPEN` / `PAID` / `CLOSED`.
- **Walk-in create** — `POST /take-out/create` (raw JSON cart; prices re-read server-side) → `TakeOutOrderFactory::create($entrySpecs, $notes, $waiter, $markAsPaid)`. `markAsPaid=false` → `OPEN` (unpaid, shows on the list); `markAsPaid=true` → `CLOSED`+`paidAt` (never on the list). Creates a **pending `EcrJob`** (fiscal queue) tied to the order. Decrements stock for tracked items.
- **The list** — GraphQL `activeTakeOutOrders` = `OrdersRepository::findActiveTakeOutOrders()` = `status='OPEN' AND table IS NULL`. Any status change off `OPEN` removes an order.
- **Mark as paid** — `POST /take-out/payment {orderId}` sets every entry `isPaid=true`, `status='PAID'`, `paidAt=now`.
- **Edit** — `GET/POST /take-out/update?id=` (OPEN only): change entry `quantity`, set `discount`/`discountReason`, add `OrderEntryCancellation` rows (cancelling a line resets its discount). Does **not** add lines or change payment. Reprint lives here (label `REPRINT`).
- **Printing** — entirely client-side: `drawReceiptOnCanvas()` (`/assets/js/receipt-canvas.js`) builds an Epson ePOS XML per printer and POSTs `{printer, xml, title}` to `POST /admin/print-jobs/create` → `PrintJobCreator`. Label `TAKE AWAY`; receipt-printer copies `markAsPaid ? 1 : 2`. Per-item printer routing comes from `getEffectivePrinters()` (item's own printers, else category's), emitted as `{id}` for the canvas to match.
- **Online requests** — `take_out_requests` (`TakeOutRequest` → `Entry` → `EntryExtra`; status `PENDING|ACCEPTED|REJECTED`; nullable `order` FK; `etaMinutes`, `respondedAt`, customer `name`/`phone`/`notes`, UUID `token`). Written by the **public** `POST /order/submit` (customer site; honeypot; ≤3 pending/phone; prices snapshotted server-side). Listed by `GET /take-out/requests/pending` (JSON, oldest first). **Accept** `POST /take-out/requests/{id}/accept {etaMinutes 5–180}` → creates an `Order` via the factory (`markAsPaid=false`, so it joins the "To pay" list), sets `ACCEPTED`+`etaMinutes`+`respondedAt`, links `order`, returns `{ticketNumber, notes, entries}` for the client to fire/print (drinks `timing=6`). **Reject** `POST /take-out/requests/{id}/reject` → `REJECTED`. The homepage polls pending every 15s and beeps when the count grows.
- **Access** — the `/take-out` route group has `Authentication` + `Authorization`; access is governed by a `user_permissions` row whose unanchored path matches `/take-out/` (plus `webmaster`). The menu read is GraphQL `menuSections(menu: "Take Out")` (which exposes `optionGroups`, `allExtras`, and `effectivePrinters`).

## The redesign — decided shape

**Architecture (my call).** A Vue section `frontend/src/users/sections/take-out/` (kebab to match the route) rendered on `users_app/app_skeleton.twig` by a new `TakeOutApp` page action, following the shopping/reservations pattern. Reuse, don't rebuild:

- **Reads that are take-out-specific** (the "To pay" list, the pending requests, the day summary/owed total, `serverNow`) come from **one JSON builder** `Api\TakeOutApp\ListData::payload(?now)` behind `GET /take-out/api/data` — the page props **and** the poll **and** every write's answer, so first paint and every refresh agree. The list rows carry enough to render and to open the ⋯/edit actions (number, items text, per-line detail for edit, total, created-at, note, and whether each order is an accepted online order). Add `/take-out/api/` to `JsonResponse::API_PREFIXES`.
- **The menu** for the new-order/edit screens is read via the **existing GraphQL** `menuSections(menu: "Take Out")` including `optionGroups` and `effectivePrinters` (do not duplicate it as JSON). A single placed/edited **order's** lines for the edit screen may be read via the existing GraphQL `order(id:)` or carried in the list payload — builder's choice, but one source.
- **Writes** are JSON POSTs that reuse the existing server logic: create → `TakeOutOrderFactory` (keep `EcrJob` + stock + numbering); mark-paid → the existing payment semantics; edit → the existing update semantics (qty / discount / cancel-line); accept/reject → the existing request actions. Where the current endpoints already do exactly this (`/take-out/create`, `/take-out/payment`, `/take-out/update`, `/take-out/requests/{id}/accept|reject`), **keep them** and have the Vue app call them (they already return the JSON the client needs); only add new endpoints where a genuinely new capability needs one (the read payload, and **cancel-whole-order**). Keep the write contract: `X-Requested-With` on writes, `JsonResponse` error shapes.
- **Printing stays client-side**: the Vue app composes the receipt on the ePOS canvas and POSTs to `/admin/print-jobs/create`, exactly as today (same label, copies rule, per-item `effectivePrinters`). Reprint re-draws with label `REPRINT`; the "reprint kitchen ticket" vs "reprint customer ticket" distinction follows which printers/label the current code uses.
- **No client clock**: waiting times, "now", the day summary and the ticket time derive from the payload's `serverNow` / order timestamps; a structural `noClientClock.test.js` globs the section (as in the other users sections).

**Structured options.** The option sheet/dialog renders the item's real `optionGroups` (required vs optional, `max`, "pick one" / "up to N"), validates required groups before "Add", and prices the line as base + chosen option prices (× qty), mirroring the design. The chosen options are sent to create/factory as the extras the factory already stores (name+price snapshots) — i.e. the **structured UI** resolves to the **existing flat `OrderEntryExtra`** storage, no schema change. (If an item has only legacy flat `allExtras` and no groups, render them as a single optional group.)

**The list & actions.** "To pay" cards as in T1/T2: number badge, items (clamped), "taken HH:MM · N min ago" (amber past the threshold the design uses), note, total. Primary **Mark as paid · €total** → confirm dialog → `payment` → leaves list. ⋯ sheet (phone bottom-sheet / tablet modal): **Reprint the ticket**, **Reprint the kitchen ticket**, **Edit**, **Cancel**. An **accepted online order** is a normal card in this list (it is OPEN/unpaid); show that it came from an online request (customer name) so staff recognise it.

**New order.** Categories + item rows with +/− and the pencil (options). Phone: step 1 items → step 2 payment (order lines editable, payment mode, kitchen note, place). Tablet: menu left, order aside right (lines, total, payment mode, note, place) — no step 2. **Place** button label and the pay-at-pickup hint as in the design. On place: create → draw/print (kitchen + customer ticket for pay-at-pickup) → **placed confirmation** (number, lines, total, the numbered customer-ticket preview for pay-at-pickup, "Back to the orders" / "Take another order").

**Edit view (new look, same abilities).** Opened from ⋯ → Edit. Lists the order's lines with qty steppers, a per-line **discount** (amount + reason) and **cancel-line**, and a reprint; saves via the existing update semantics. Designed in the new app's style (no mockup exists for it).

**Online requests, folded in (new look).** A clearly visible region with the **waiting count**; each pending request card shows customer name/phone, items, total; **Accept** opens an ETA chooser (keep the existing presets, e.g. 15/25/40/60 min, 5–180 range) then calls accept and fires/prints the created order; **Reject** calls reject. Keep the ~15s refresh of pending requests (and the new-request alert). Placement: on the tablet this fits the left rail / a panel; on the phone, a prominent entry (e.g. a banner/segment with the count) that opens the requests list — builder decides the exact placement to keep it "clearly visible," per the owner.

**Cancel-whole-order (new capability — owner approved "build it properly").** Today there is no whole-order cancel (only per-line cancellation). The new ⋯ offers "Cancel · nothing to collect", and it is built as a **real backend capability**, because cancel cannot be made correct as a UI-only change — the builder-check confirmed that `ReportService`/`ReportSql` and the legacy `OrdersReportService` count **every** order with **no status filter**, and the fiscal `EcrJob` is created `pending` at placement (for pay-at-pickup too, before payment) and issued by the fiscal device independent of payment. So cancel does all of:

1. **Marks the order cancelled** with a durable marker so it leaves the `OPEN` "To pay" list and is a distinct, recognisable state (not reusing `PAID`/`CLOSED`). The exact representation (a new status value and/or a whole-order cancellation record) is the builder's, but it must be one both report services can filter on.
2. **Excludes the cancelled order from sales** in **both** `ReportService`/`ReportSql` **and** the legacy `/admin/report` `OrdersReportService` (they otherwise sum it as a sale). This is a required backend change, not optional.
3. **Voids the pending fiscal job**: if the order's `EcrJob` is still `pending`/`failed` (not yet `sent`), cancel removes/voids it so the device never issues a receipt for the cancelled order.
4. **Fiscal already-issued rule (owner's call): always allow the cancel, and warn.** If the `EcrJob` is already `sent` (a fiscal receipt was issued), the cancel **still proceeds** in the app (order leaves the list, excluded from reports) but staff are **warned** that a fiscal void/credit note must be done separately in accounting. Cancel is never blocked on fiscal state.
5. **Restores stock** for `trackAvailableQuantity` items (whole-order cancel means nothing was made — unlike today's per-line cancel, which does not restore).
6. **Leaves an accepted online request as-is**: if the cancelled order was created from an accepted `TakeOutRequest`, the request stays `ACCEPTED` with its `order` link intact (history); the customer status page is out of scope this round.

A small **additive migration** introduces the durable cancelled marker if a new column/record is needed; it runs **before** the code. Cancel is a new JSON write endpoint under `/take-out/api/` going through one guarded path (transaction: mark cancelled, void pending `EcrJob`, restore stock, flush).

## Permissions & deploy

- **Access is `terminal` only** (owner's call — a counter-till app, not every employee). The live DB has **no `/take-out` permission row at all today**, so the app is currently webmaster-only; a **permissions migration adds `/take-out/*` → `terminal`**, covering both the page `/take-out/` and the new JSON API `/take-out/api/*` (one unanchored prefix row). This also makes the employee-home "Take away" tile appear for terminal users. (`webmaster` still bypasses.) Not `employee,terminal` like orders/reservations — `terminal` only.
- Add `/take-out/api/` to `JsonResponse::API_PREFIXES` (so `Authentication`/`Authorization` answer JSON 401/403 and enforce `X-Requested-With` on writes).
- Front end builds under the users namespace (`frontend/src/users/sections/take-out/main.js`, entry `users/take-out`); Greek via `messages/el.js`. No `sync_po_strings` (Vue copy, not `|_`).
- **One additive migration** for the cancel marker (if a new column/record is needed), run **before** the code; plus the permissions migration above. Otherwise reuses `Order`/`OrderEntry`/`take_out_requests` with no schema change.

## Builder-check resolutions (binding)

1. **Cancel = build it properly** (owner), per the Cancel section above: durable cancelled marker, excluded from **both** report services, pending `EcrJob` voided, **always allow + warn** when the fiscal receipt is already issued, **stock restored**, accepted request left `ACCEPTED`. Migration before code.
2. **Access = `terminal` only** (owner): permissions migration adds `/take-out/*` → `terminal` (no existing row; currently webmaster-only).
3. **Structured options map cleanly**: GraphQL `menuSections(menu:"Take Out")` → item `optionGroups { isRequired, maxChoices, choices { id, name, price } }`; the UI validates required groups and resolves a selection to the existing flat `OrderEntryExtra` (name+price snapshots) the factory already stores — no schema change. An item with only legacy flat `allExtras` renders as one optional group.
4. **Edit view source** = the existing GraphQL `order(id:)`, with `UpdateOrder`'s qty / discount+reason / cancel-line semantics unchanged.
5. **Reprint**: customer ticket vs kitchen ticket map to the receipt-printer vs non-receipt-printer output of the same `drawReceiptOnCanvas` pass (receipt printer already takes `copies`, others 1); accept returns print-ready entries with `effectivePrinters` via `AcceptRequest::buildPrintEntries`.
6. **Accept ETA**: presets **15 / 25 / 40 / 60** min, default **25**, range **5–180** (as today).
7. **No client clock**: waiting times / "now" / day summary / ticket time from the payload's `serverNow` and order timestamps; structural `noClientClock.test.js` globs the section.

## What's left to the builder

- The exact JSON read payload shape (`ListData::payload`) for the list + requests + summary, and which single-order detail source the edit view uses (payload vs GraphQL `order(id)`).
- The precise placement of the online-requests region on phone vs tablet (must be "clearly visible" with the waiting count), and the accept-ETA chooser's presets/copy, matching today's behaviour.
- The structured-options → `OrderEntryExtra` mapping (how a chosen option group selection becomes the name+price extras the factory stores), and handling items that only have flat `allExtras`.
- The cancel representation (status/record) that keeps the "To pay" list, the fiscal queue and reports all correct — verified against `EcrJob` processing and `ReportService`, surfaced if it needs more than UI.
- Whether the two reprint actions (customer vs kitchen ticket) map to distinct printer sets/labels in the current canvas code, and reproducing that.
- Keeping barcode-scan add (present in the current create screen) if feasible in the new UI, or noting its omission.
- The design's exact values (colours, radii, spacing, type), `el-GR` formatting, the no-client-clock structural test, and the users-app skeleton/Vite wiring (mirror the shopping/reservations sections).
