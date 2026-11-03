# Shopping Lists app — redesign (S1) — design

**Date:** 2026-11-04
**Design reference:** `design/06-shopping-app/S1 - Shopping lists - Phone/Shopping.dc.html` (phone) and
`design/06-shopping-app/S1 - Shopping lists - Web tablet/ShoppingWeb.dc.html` (tablet/PC) + their `support.js`.
**Replaces:** the legacy `/shopping-lists-app` UI (`src/templates/shopping_lists_app/update_shopping_list.twig`,
actions `ShoppingListsApp\UpdateShoppingList` + `SaveShoppingList`).

## Intent

The person who does the restaurant's buying (the **shopping list manager**) builds the day's shopping list on a
phone or tablet and prints it. The app already exists in a rough form; this is a redesign to the new two-layout
UI. The buying is routine and time-pressured, so the app opens straight on the one list that matters right now and
keeps everything else out of the way.

This is **not** greenfield. It reuses the existing `ShoppingList`/`ShoppingListEntry` entities, the
`/shopping-lists-app` route group (already gated by the `shopping_lists_manager` role via the `Authorization`
middleware), the existing supplies/suppliers/categories data, and `Domain\Services\PrintJobCreator`. **No schema
change.**

## Goals

- Open on the **one active list** (see the clock rule) and let the manager build it: browse supplies by category
  or search and tap **+/−** to set quantities, with a free-text note on the list.
- Show the chosen items **grouped by preferred supplier**, each group with a read-only **delivery hint** (does
  this supplier deliver on the list's date, or do we collect) and an estimated cost from last prices.
- **Print** the whole list as **one ticket grouped by supplier** through the existing **print queue**; the manager
  **picks the printer** each time.
- **Browse** supplies and suppliers read-only (the two other tabs).
- Work well on **phone and tablet/PC** (two responsive layouts, one codebase). Greek UI throughout.

## Non-goals

- No editing of supplies, suppliers, categories, units or prices here — that stays in `/admin/supplies`, which is
  untouched. These tabs are **read-only**.
- No list history/navigation UI (past lists stay in the DB, unreachable in the app for now — a future feature).
- No "sent"/"received" status, no supplier transmission (email/SMS), no price write-back on receipt.
- No schema change, no new role, no new route group.

## Anti-goals

- Editing any list other than the clock-active one — the server must refuse it, not just the UI.
- A "now"/"today"/"tomorrow" decision taken from the client clock (a tablet in another zone would target the
  wrong day's list). The server is the authority on which date is active.
- A print path that bypasses `PrintJobCreator` (every job is created through the one door, so it prunes, stamps
  `created_by`, and lands on the same queue the Printers/Print-queue pages manage).

## The active-list rule (server-authoritative)

The **active date** is computed on the server in **Europe/Athens**: if the current time is **before 12:00**, the
active date is **today**; from **12:00** onward it is **tomorrow**. (This formalises the legacy `getTargetDate()`,
which used the host clock; the redesign pins Athens like the Hours/Timesheets/Attendance screens, since nothing
sets PHP's default zone.) The app always opens on the active date's list, **creating it on first write** if it
does not exist (a get-or-create keyed on the unique `shopping_lists.date`). **Only the active list is editable** —
every write re-derives the active date on the server and refuses a body aimed at any other date.

## The data (reused as-is)

- `ShoppingList`: `id`, unique `date` (one per day), `notes` (text), `created_at`/`updated_at` (datetimetz). No
  status.
- `ShoppingListEntry`: `shopping_list` (FK), `supply` (FK), `quantity` (float), `unit_cost` (float, nullable) — the
  snapshot of the supply's price **at the time the entry was last written**, so the ticket and estimate reflect
  what was known then.
- Read-only from the supplies domain: `Supply` (name, `SupplyGroup` = category, `SupplyUnit` = unit, `supplier` =
  preferred, `backupSuppliers` = alternates, `price` = last price, `note`, `isActive`), `Supplier` (name,
  `contact_person`, `telephone_number`, `email_address`, `delivery_days` = ISO weekdays Mon=1, `note`),
  `SupplyGroup` (category, with `position`). Only **active** supplies are offered.

## Screens (both layouts share one Vue app and one payload)

Three tabs: **Shopping list** (the default, the active list), **Supplies** (read-only browse), **Suppliers**
(read-only browse). The phone layout is single-column with a bottom/segment tab bar and a Pick/List split on the
list tab; the tablet/PC layout is a wider two-pane arrangement (picker beside the grouped list). Replicate the
design files' values (colours, spacing, radii, chips). All copy Greek; `el-GR` date formatting on `Europe/Athens`.

- **Shopping list tab.** Header: the active date (with "Σήμερα"/"Αύριο" relative label), item/supplier counts, and
  an estimated total from last prices. A **Pick** affordance browses active supplies by category/search and
  tap **+/−** adjusts quantities (an item at qty 0 is not in the list). The **grouped view** lists the chosen
  items under their **preferred supplier** (items whose supply has no preferred supplier fall under a "No
  supplier" group), each group showing the delivery hint and a per-group item count + estimate; each row shows
  qty + unit + name (+ item note), editable qty, and remove. A list **note**. A **Print** button opens the
  printer picker and queues the ticket.
- **Supplies tab (read-only).** Categories with counts; search; each supply shows name, unit, preferred supplier
  (or "no supplier yet"), last price, note, alternates. No add/edit/delete.
- **Suppliers tab (read-only).** Each supplier shows name, contact, phone, email, delivery days, note, and how
  many supplies name it as preferred. No add/edit/delete.

## Read API and payload

`GET /shopping-lists-app/api/data` (inside the existing group), built by one `payload(?now)` builder — the one
builder the app's first paint (embedded as props) and any refetch read. It carries: the **active list** (date key,
Greek label, relative label, the entries with quantities, the note), the **grouped-by-supplier** view (with the
delivery hint and per-supplier + total estimates), the **catalogue** for browsing/picking (active supplies grouped
by category, each with unit/price/preferred-supplier/alternates/note) and the **suppliers** list, the **active
printers** for the picker, and `serverNow`/the active date. Prices and delivery hints are read-only and computed
from existing data. The payload is embedded on first render (so first paint and first read agree) and re-read after
a write.

## Write API

Editing the active list (inside the group, `X-Requested-With` on writes, `JsonResponse`-style answers; every write
re-derives the active date server-side and **refuses** a stale/foreign date):

- Set the whole list in one call (entries + note), get-or-creating the active date's list, snapshotting each
  entry's `unit_cost` from the supply's current price, and answering the refreshed payload. (This keeps the
  legacy save's shape — clear-and-rewrite the entries — which suits the mobile +/- model with a debounced save;
  the builder may instead expose per-entry add/remove/set-quantity + a note write if that proves cleaner, as long
  as all of them go through the active-date guard and answer the refreshed payload.)
- An unknown or inactive supply id in the body is ignored, not an error (as the legacy save does).

## Print

`POST /shopping-lists-app/api/print` with the chosen printer id: composes **one ticket, the whole active list
grouped by supplier**, and queues it through **`PrintJobCreator::create($printerName, $xml, $title, $now)`** — the
same door and queue as every other ticket, so it prunes and stamps `created_by`. The ticket, per supplier group:
the supplier name + contact/phone, then each line as **qty + unit + supply name** (+ item note); the list's date
and note at the top. The printer picker offers the **active** printers; paper width follows the chosen printer.
Composition produces a valid ePOS payload for the queue (reusing the existing thermal-ticket composition where it
fits; a small dedicated composer otherwise) — the builder decides where composition happens (server-side from the
payload is simplest for a text ticket; the browser-composed path the Printers test page uses is the alternative).
It reports **queued** (never "printed" — the device poll is what prints), surfacing the queue's answer.

## Auth / role / route

- Reuse the existing `/shopping-lists-app` group (already `Authentication` + `Authorization`) and the existing
  **`shopping_lists_manager`** role; `webmaster` bypasses. Confirm/!add the `user_permissions` rows for the group's
  paths (the unanchored regex means one row for `/shopping-lists-app` covers the new `/api/...` paths; add a row
  only if none exists). No new role, no new migration beyond a permissions top-up if needed.
- The legacy `GET /shopping-lists-app/update` (the twig page) and `POST /shopping-lists-app/save` are **retired**:
  `/update` renders the new Vue app (or a new `GET /shopping-lists-app` does, with `/update` redirecting), and
  `/save` is replaced by the write API above. The legacy `update_shopping_list.twig` is removed.

## Front-end delivery

A single responsive Vue app (phone + tablet/PC via CSS breakpoints), not two builds. It renders on a skeleton
like `users_app/app_skeleton.twig` (its own `shopping_lists_app` skeleton or a reuse), with the Vite entry built
the way the users-app Hours section is (`frontend/src/...` with the manifest keyed by source path; a missing build
throws). Shared front-end libs (`api`, `errors`, `toast`, URL/tab state) are reused where they fit.

## Builder-check resolutions (settled calls — these supersede looser wording above)

1. **Print reuses the existing door, browser-composed.** There is **no new `/api/print` endpoint** and **no
   per-printer paper width** (the entity has none; a Printers test forbids one, so the mockup's 58/80 mm toggle is
   dropped). The ticket is composed **in the browser on a fixed 576 px canvas → ePOS** (reusing the legacy page's
   and the Printers test page's composer — canvas → `canvasToEposXml`), and **POSTed to the existing
   `POST /admin/print-jobs/create`** (the `PrintJobCreator` door, already granted to `shopping_lists_manager`).
2. **Printer picker offers utility printers only** (`is_utility_printer`, active) — as the legacy app does — so a
   shopping ticket never prints on the till or kitchen. Handle the zero-utility-printer state with a message.
3. **Save-then-print; the ticket carries no prices.** Print flushes the pending save first, then composes from the
   persisted list. The ticket, per supplier group: supplier name + contact/phone, then each line **qty + unit +
   supply name (+ supply note)**; list date + note at the top; **no prices or total** (matching the new design —
   the on-screen estimate stays, the paper order does not). Title `Λίστα αγορών · <date>`; the Print button
   disables while the request is in flight (client guard); no server throttle (a deliberate reprint is allowed).
4. **Write = whole-list save**, debounced: body carries `{entries:[{supplyId, quantity}], notes, date}` where
   `date` is the active date the client believes it is editing. The server **re-derives the active date (Athens)
   and refuses (409) a mismatch**; on that refusal the client re-reads (rolling onto the new active list) and
   notes the rollover, discarding the stale draft. The save get-or-creates the active list and **re-snapshots each
   entry's `unit_cost`** from the supply's current price (simpler than a diff; the ticket shows no price). An
   unknown/inactive supply id is ignored, not an error.
5. **Quantity** is a float > 0; **+/− steps by 1**, a typed quantity accepts fractions (for kg/litre); qty ≤ 0
   removes the item; no unit-based integer rule; a sane upper cap guards typos.
6. **"Item note" is the supply's `note`** (read-only) — `ShoppingListEntry` gains no note column.
7. **Delivery hint** is computed from the **active date's Athens weekday** vs `Supplier.deliveryDays` (null/empty →
   "we collect"; weekday ∈ days → delivers that day; else → doesn't deliver that day, name the days). Per-supplier
   hint data rides in the payload; the supplier's free-text note (e.g. "order by 22:00") is shown verbatim, not
   parsed.
8. **Permissions:** one idempotent migration adds a `shopping-lists-app` permission row →
   `shopping_lists_manager` (the unanchored regex then covers `/shopping-lists-app`, its `/api/...` and
   `/print-again` — everything under it); `/admin/print-jobs/create` is already granted. The legacy
   `shopping-lists-app/update|save` rows may stay (harmless).
9. **Legacy URLs:** `GET /shopping-lists-app` renders the new app; `GET /shopping-lists-app/update` **302s** to it
   (keeps bookmarks/PWA shortcuts working); `POST /shopping-lists-app/save` is removed (replaced by the write API).
   `update_shopping_list.twig` and the two legacy action classes are removed.

## What's left to the builder

- The exact repositories/methods for the catalogue and suppliers reads (`SuppliesRepository`,
  `SupplyGroupsRepository`, `SuppliersRepository`) and the active-printers read (`PrintersRepository`), and the
  precise payload field names and serializer(s).
- Whether the write is one whole-list save or per-entry calls (both acceptable; the active-date guard and the
  refreshed-payload answer are the invariants).
- Where the print ticket is composed (server-side vs browser) and the exact ePOS payload, within the
  `PrintJobCreator` contract.
- The front-end structure (components for the two layouts, the pick/grouped views, the printer picker), the exact
  breakpoint, and the Greek copy, replicating the design files' values.
- The delivery-hint wording and the relative-date labels in Greek (the design's English strings are placeholders).
