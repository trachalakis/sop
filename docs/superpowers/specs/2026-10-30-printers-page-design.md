# The Printers page — design

**Status:** design, approved by the owner on the two questions in §0.4.
**Design file:** `design/05-back-office/BOPrinters.dc.html`.
**Builds on:** `docs/superpowers/specs/2026-10-29-printer-liveness-design.md` (merged 2026-10-30), whose §4 lists
what it deliberately left for this page.
**Sub-project 9** of the back-office redesign.

This document was corrected after a builder check against the code. Nine factual claims in the first draft were
wrong; where the correction changes a decision, the old claim is named so a reader of both drafts is not misled.

---

## 0. Why this, and what changed since the design file was drawn

The design file shows an online/offline chip on every printer card. When this programme first reached it, that
chip had **no source of truth** — nothing recorded whether a printer had ever been heard from. That is why
liveness was built first. It now exists: `printers.last_poll_at`, `last_seen_at`, `last_status`, `last_error`,
and a derived `health` of `seen | notSeen | neverSeen | inactive` from `Domain\Services\PrinterHealth`. The
queue can fail a job, so **Try again** has something to act on.

So this page is mostly a matter of exposing facts that now exist. The parts that are **not** are named in §0.2,
because the point of doing liveness first was to stop this page showing controls that do nothing.

### 0.1 What exists today

- `printers`: `id`, `name` (varchar 64, uniquely indexed), `printer_address` (varchar 64 **NOT NULL**, though
  the entity types it `?string` at `Printer.php:31-32` and `CreatePrinter` hard-codes `'0.0.0.0'`), `is_active`,
  `is_receipt_printer`, `is_utility_printer`, `printer_type` (NOT NULL, default `server_direct_print`), plus the
  six liveness columns. **Four live rows:** `Bar` (receipt f, utility f), `Pass` (f, t), `Receipts` (t, f),
  `Test` (t, f, **inactive**). All `server_direct_print`; `cloud_prnt` has 0 rows.
- **Routing at print time is per menu item**, through `menu_items_printers(menu_item_id, **station_id**)` — note
  the column is `station_id`, not `printer_id`. **859 rows, no foreign key on either column.** Consumers:
  GraphQL `menuItem.printers`, read by the client-side composer, and `TakeOutApp\AcceptRequest.php:115`.
  - Bar: 572 rows / 568 items. Pass: 286 rows / **285 items** (239 active, 20 archived, 46 inactive).
    Receipts: 1 row.
  - **5 orphan rows**, and they are orphaned by `menu_item_id`, not by printer — items 448/449/450/452 → station
    1, 453 → station 9. *The first draft cited these as evidence that a printer delete orphans routes. It is
    not: no printer delete has ever orphaned a row.* The hazard in §0.3 is real because there is no FK, not
    because there is precedent. These 5 rows belong to no section, so the matrix can neither show nor clear
    them.
- `menu_sections_printers(menu_section_id, printer_id)` has a proper FK to `printers` and **0 rows of 72
  sections**. *The first draft called it dead. It is not:* `MenuItem::getEffectivePrinters()`
  (`MenuItem.php:362`) falls back to the section's printers when an item has none, and publishes it as GraphQL
  `menuItem.effectivePrinters`. No client reads that field, so it does not route — **but the Menus page already
  edits this table** (`frontend/src/admin/sections/menus/CategoryDrawer.vue:104` → `SectionWriter::apply()` →
  `$section->setPrinters()`). See §1.5, which exists mainly to resolve that.
- The ticket is composed **client-side** in `public/assets/js/receipt-canvas.js` (171 lines) as a **576 px raster
  canvas**, posted through `ReceiptBuilder.canvasToEposXml()`
  (`src/templates/orders_app/print_order_receipt.twig:408-412`).
- **There is no settings table in this database.** `app/settings.php` is a hard-coded array.
- Every waiter app reads printers and routes through `/admin/graph-ql?useCachedResults=true`, cached **43,200
  seconds** (`GraphQl.php:48`). Legacy `CreatePrinter`/`UpdatePrinter` and `MenuApiSupport::flush()` all call
  `apcu_clear_cache()`.
- `user_permissions` holds 9 rows and **none for `/admin/printers`** — the only printer-ish row is
  `/print-jobs/create`.
- `FRESHNESS_SECONDS = 180` is settled (see the liveness spec §1.1).

### 0.2 What the design file asks for that nothing can honour

Each is excluded for the same reason: honouring it means changing how a ticket is **composed**, and composition
happens client-side in the waiter-facing apps this programme has not touched.

| Design element | Why it is not in this sub-project |
|---|---|
| **Tab 3, "Tickets & bills"** — seven ticket toggles, text size, bill header/footer, language, "not a tax receipt" | There is no settings table at all, and the options describe what `receipt-canvas.js` draws. Making them true needs a store, that store delivered to the orders and take-out apps, and the composer rewritten. |
| **"Categories with no printer go to X"** (fallback) | The design's control is a **standing rule** for categories created later, and that needs the settings store. *The first draft said "storing it would change nothing", which is only true of the standing version* — a one-off "route everything unrouted to X" is cheap over §1.5's machinery, and is recorded in §4 as the obvious follow-up. |
| **Paper width 58/80 mm** | Nothing reads it; `receipt-canvas.js` has `W = 576` baked in. The design only *displays* it on the card, so §1.2 drops the row rather than storing a number that means nothing. |
| **Beep when a ticket prints** | Nothing reads it. The buzzer is an ePOS instruction the composer would emit. |
| **"Fiscal receipts & invoices — Connected"** | There is no fiscal integration. The card can render nothing truthful. |
| **`model`** | *The first draft added a `model varchar(64)` column.* Dropped: the design has **no model input anywhere** in the drawer — it only displays `p.model` and defaults it to `'Thermal printer'`. A column with no editor and no source of values is not worth a migration. |

**A control that does not do what it says is worse than a missing control**, because the owner changes it,
believes it took effect, and finds out from paper. This table is the decision, not an oversight.

*One correction to the first draft's reasoning, which was backwards:* it said `receipt-canvas.js` "prints prices
unconditionally at `:120`". Lines 119-120 sit inside `if (printer.isReceiptPrinter)`, so a kitchen or bar ticket
**never** prints a price. The design's "Prices — usually off for the kitchen" toggle therefore describes
behaviour already hard-coded *off*. The exclusion stands; the reason was wrong.

### 0.3 Goals, non-goals, anti-goals

**Goals**

1. Every printer on one screen, with an honest status, the reason when it is unhealthy, and what it prints.
2. Add, edit, activate, deactivate and remove a printer without a crash — `/admin/printers/create` **500s
   today**.
3. A **test page**, which is the only way to answer "is this thing working?"
4. **Try again** that actually works. Today's "back to pending" does not.
5. A category → printer matrix that makes 859 invisible per-item routes manageable, and that **agrees with the
   Menus page**.
6. Removing or renaming a printer cannot silently break printing.

**Non-goals** — tab 3 and the §0.2 exclusions; changing ticket composition or touching the orders / take-out /
iOS apps; a settings store; retiring `/admin/printers/requests` or `/admin/print-jobs`.

**Anti-goals** — what would make this a failure even if it technically worked

- **A status chip that lies.** The page reads `PrinterHealth` and never forms a second opinion. This includes
  the page header: the design's `{{summary}}` counts "4 printers · 0 online · 4 offline", which re-introduces
  the binary the chip was fixed to avoid.
- **A label the owner believes is a setting.** §1.1.
- **A rename that breaks printing silently.** `print_jobs.printer` stores the **name**, and a device's SDP `ID`
  must equal that name. §1.4.
- **A delete that orphans routes or strands a queue.** No FK on `menu_items_printers`, and none on
  `print_jobs.printer` either. §1.4.
- **Two screens disagreeing about where a category prints.** §1.5.
- **Shipping over the 285 unsaveable items.** §1.6.

### 0.4 The two decisions the owner made

1. **`role` is a label, and never writes the old booleans** (§1.1). Put to the owner because the first draft's
   recommendation was made without knowing that kitchen and bar are indistinguishable in composition, and that
   writing the booleans would silently flip the shopping-list printer.
2. **Try again is offered only for jobs the queue can still serve** (§1.7); older failures are offered a
   discard instead.

---

## 1. The design

### 1.1 `printers.role` — a label, deliberately

The design distinguishes **Kitchen tickets**, **Bar tickets** and **Bills & receipts**. The database has two
booleans that cannot express it, and the first draft proposed deriving them from a new `role`. The builder check
showed why that is unsafe, and the owner has settled it:

- `receipt-canvas.js` branches **only** on `isReceiptPrinter`. Kitchen and bar are indistinguishable in anything
  that prints, so `role = bar` cannot change what comes out of a printer.
- Both booleans are read outside the Menus page — the **shopping-lists app** filters on `is_utility_printer`
  (`ShoppingListsApp\UpdateShoppingList.php:57-58`, `update_shopping_list.twig:244`), and `Pass` is its printer.
  Since the migration must map both `(f,f)` and `(f,t)` onto `kitchen`, no canonical pair round-trips: whichever
  pair `kitchen` wrote, one live printer's booleans would flip on first save, with 572 menu items or the
  shopping list's only printer downstream. *The first draft promised "a test asserts every role round-trips
  through the booleans"; that test is unsatisfiable, which is how the draft hid the problem.*

So: `role varchar(16) NOT NULL` holding `kitchen | bar | bill`, behind a PHP enum `Domain\Enums\PrinterRole`,
migrated as `is_receipt_printer = true → bill`, everything else → `kitchen`.

**The booleans are never written from `role`.** `is_receipt_printer` and `is_utility_printer` remain editable
only where they are today, and `role` is additive. The card and the drawer say in plain Greek that kitchen
versus bar **changes how this page groups printers, not what prints** — the one sentence that stops this being a
control that lies. A test asserts a role change leaves both booleans untouched.

`bill` is the one role with teeth, because `is_receipt_printer` genuinely backs it: a `bill` printer is excluded
from the routing matrix (§1.5) and gets "Bills, receipts, invoices" as its *Prints* line. The invariant is
`role = bill` **iff** `is_receipt_printer`, asserted in both directions, and the drawer offers `bill` by editing
`is_receipt_printer` itself rather than a parallel field.

### 1.2 What a printer card shows

- **Name**, and the role label.
- **Status chip** from `PrinterHealth::of()`, four states: `seen` → *Σε σύνδεση*, `notSeen` → *Εκτός σύνδεσης*,
  `neverSeen` → *Καμία επικοινωνία*, `inactive` → *Ανενεργός*. Not the design's two: `neverSeen` is **the true
  state of all four printers today**, and rendering it as "Offline" would imply it had once been online.
- **Last seen**, from `PrinterHealth::lastContact()` — a fact, where a chip is a judgement.
- **The page header** counts the four states, never "online / offline".
- **Grid rows: Connection, Last seen, Prints.** Connection is `printer_address` for a `server_direct_print`
  printer. Not the design's Network/USB/Bluetooth, which the schema cannot express: `printer_type` is the
  *transport*, not the physical link. Paper is gone (§0.2).
- **The unhealthy note** is `last_error` where the device gave one, else "Never contacted the server"
  (`neverSeen`) or "Last seen <when>" (`notSeen`). The design's copy — *"Not reachable at 192.168.1.23. Tickets
  for Grill go to Kitchen until it's back."* — must not ship: the server never probes the IP, so "not
  reachable" is a claim we do not have, and there is no fallback printer.
- **When `PRINTER_ENDPOINT_KEY` is set and a printer has never polled, the note says so.** A key set on the
  server but missing from one device's two URLs makes that printer read dead and every test page for it sit
  queued for ever — indistinguishable on this page from a real outage unless the page mentions the key. This is
  the obvious place to mention it.
- **Buttons:** *Print test page*, *Edit*, and *Try again* when the printer has retryable failures (§1.7).

**The design's `disabled="{{ p.offline }}"` on *Print test page* is overridden: it is always enabled.** Under the
design's rule the one control that answers "is this thing working?" would be permanently disabled on all four
printers, because all four are `neverSeen`. Queueing a test page for a printer we have never heard from is
exactly the diagnostic worth having.

An **active / inactive toggle** is added, which the design drawer does not have. Without it, retiring the legacy
editor (§1.6) would leave `is_active` unwritable: `Test` could never come back and no printer could be parked.

### 1.3 Test page

A new endpoint `POST /admin/api/printers/{id}/test` validates the printer and enqueues one job, then the page
polls it and reports **queued → printed**, or **failed with the device's reason**.

**The document is composed by the production composer, in the browser, not by new server-side code.** Real
tickets are a 576 px raster canvas built by `receipt-canvas.js` and wrapped by
`ReceiptBuilder.canvasToEposXml()`. A server-composed *text* ePOS document would be the first text print this
system has ever produced, over a codepage the device may not have for Greek, on a path production never uses — a
test page that prints while real tickets do not, or the reverse, answers the wrong question. Reusing the
production composer means the test page travels exactly the path a ticket travels.

*The first draft specified server-side composition to avoid an endpoint that accepts client-supplied print
payloads. That trade is recorded and taken the other way:* the endpoint is admin-authenticated, and
representativeness is worth more than narrowing a door that `Admin\CreatePrintJob` already leaves open. The
endpoint still validates the printer by **id** (never a client-supplied name) and marks the job so the page can
find it.

The page reports **queued** honestly: a test page for a printer that never polls stays queued for ever, and
that *is* the answer — "queued, waiting for the printer to collect it", not the design's "Test page sent to X",
which is the one thing we cannot know.

### 1.4 Rename, delete, deactivate

`print_jobs.printer` holds the printer's **name** with no foreign key, and a device's SDP `ID` must equal that
name for `/printers/sdp` to recognise it. So:

**Rename** is allowed and tells the truth. In one transaction it also runs `UPDATE print_jobs SET printer = :new
WHERE printer = :old`; the dialog says how many jobs will move and warns that the device's own configuration
must be changed to match, naming the new value. The name is validated by length (64), uniqueness (**409**, not a
500 from the unique index) and `Domain\Services\PrinterName::isAddressable()` — the same one-copy rule both
device endpoints already use, which rejects a NUL, bad encoding, empty and non-string.

**Delete** is **refused with 409 while the printer has pending or failed jobs**, saying how many and linking to
the queue; the owner deactivates or clears the queue first. Deleting `Receipts` today would strand 24 rows naming
a printer that no longer exists, invisible to every screen. When it does proceed it explicitly clears
`menu_items_printers` rows for that printer in the same transaction, because there is no FK to do it
(`menu_sections_printers` cascades on its own).

The removal dialog's copy is rewritten: the design's *"Categories routed here will fall back to X"* rests on the
fallback that §0.2 excludes. It states how many categories lose their only printer and that their items will
print nowhere until re-routed — which is the truth.

### 1.5 The routing matrix, and the two editors problem

**This is the part the builder check changed most.** The design routes by category; the system routes by item;
and the Menus page **already** has a category→printer control, writing a different table that does not route at
print time. Shipping a second editor over `menu_items_printers` would give two back-office screens two answers.

So one service — `Domain\Services\CategoryRouting` — owns category→printer routing, and **both** screens call
it:

- It writes `menu_items_printers` for every non-archived item in the section, because that is the only table
  that routes.
- It writes `menu_sections_printers` in the same transaction, so the Menus drawer keeps showing the same answer
  and `getEffectivePrinters()` stays coherent.
- `Menus\SectionWriter::apply()` is changed to go through it. That is a one-call-site change to a merged
  sub-project, and it fixes an existing defect rather than adding one: today the Menus drawer's printer control
  writes a table nothing reads at print time, so setting it changes nothing that prints.
- A test asserts the two tables agree after every write, from both call sites.

`menu_sections_printers` is therefore a denormalised mirror with no print-time consumer. Collapsing the two
tables, or making the composer read `effectivePrinters`, is recorded in §4 as the follow-up it is.

The matrix itself:

- Rows are the selected menu's sections, named in the default language via `Domain\Services\DefaultLanguage`,
  trimmed. Columns are the **active, non-`bill`** printers.
- A cell is **all**, **some**, **none** — or **"no items"** for a section that has none, which is 6 of the 72
  live sections and is rendered as text, not a control, because a vacuous "all" is a lie and clicking it would
  write nothing.
- `some` is a real state: 859 hand-made rows guarantee it. A checkbox rendering it as on-or-off would silently
  rewrite the owner's data on the first click. Clicking `some` sets **all**.
- The write set is the section's **non-archived** items. Computed over all 144 live cells, including or
  excluding archived items gives an **identical three-state display today**, so this changes no pixel — but
  "set all" would otherwise mint rows for 150 archived items.
- Every write returns the new counts, so the page cannot drift from the database, and reports them in the
  design's existing `role="status"` toast.
- **The matrix governs only the printers it shows**, and preserves the rest. Writing a cell sets the item's
  printers to the matrix's selection **plus** any printer already on that item that is `bill` or inactive.
  Without that rule a plain replace would silently drop the one live route to `Receipts` the first time the
  owner touched that item's section — "left alone" has to mean preserved on write, not merely absent from the
  columns. *Found by the plan's self-review, after this spec said "left alone" and specified a replace.*
- The 5 orphan rows belong to no section and are untouched. §4.
- A column header for an unhealthy printer carries the design's red dot, from `PrinterHealth`.

**"Use this routing on all menus (by category name)"** copies only **unambiguous** cells — `all` or `none` — to
same-named sections in other menus, and reports how many sections matched, how many items changed, and **which
sections it skipped because they were partial**. A `some` cell is not a set but a per-item pattern, and the live
data contains exactly this case: `Επιδόρπια` is `some` on Bar in one menu and `none` in another.

Two shapes need no rule, because the schema forbids them: `menu_items.menu_section_id` is NOT NULL with an FK,
and `menu_sections.menu_id` is NOT NULL and single-valued, so there is no item in no section and no section in
two menus.

### 1.6 Two repairs this page cannot ship without

**`/admin/printers/create` 500s.** `Printer::setHasReceiptPrinter()` **does exist** (`Printer.php:104-107`) — the
first draft said it did not, which would send a builder looking for a fatal "undefined method". What it does is
assign `$this->hasReceiptPrinter` at `Printer.php:108`, creating a **dynamic property**, so the typed
`isReceiptPrinter` stays uninitialised and Doctrine sends NULL into `is_receipt_printer NOT NULL`. Confirmed in a
rolled-back transaction. The new JSON API replaces this action.

**285 menu items cannot be saved.** `MenuApiSupport.php:61,70` builds its allowed-printer list excluding utility
printers, so any item routed to `Pass` returns 422 `Άγνωστος εκτυπωτής` from the Menus page — 286 rows, 285 real
items, 239 active. A printers page that can set routing the Menus page then refuses to save is incoherent. The
filter is removed and a test pins that an item routed to a printer of each role saves.

### 1.7 Try again

Re-enqueue a failed job: set `pending` and reset `attempts`, `last_attempted_at`, `error` and `failed_at`, in one
place on the entity beside `markFailed()`. Today `UpdatePrintJob` re-pends without resetting `attempts`, so
`exhaustedFor()` fails the job again on the next poll and the button does nothing — the defect the liveness
review called the difference between delayed printing and lost printing. `/admin/print-jobs/update` is fixed
too, since it is the same defect from the other page.

**But a reset is not enough, and this is what the owner settled.** The live queue is **0 pending, 0 completed, 37
failed**, created between 2026-05-14 and 2026-10-09. `nextFor()` refuses any job older than
`PrinterHealth::STRANDED_AFTER_SECONDS` and `strandedFor()` re-fails it on the next poll, so retrying those 37
would either do nothing — the same "button does nothing" bug, now with a fresh `failed_at` putting all 37 back
on `/admin/print-jobs`, which the liveness work deliberately kept off it — or, if nothing ever polls, recreate
the jam as 37 unbounded `pending` rows.

So **Try again is offered only for failures younger than the stranding bound**, where it is guaranteed to work.
For older ones the card says they are too old to retry and offers **Discard**, which deletes them. The 37 get
cleared deliberately rather than queued into a loop. Test 6 in §2 must therefore use a job younger than 48
hours — a fixture built from the live shape would fail.

### 1.8 Page, API, cache and permissions

The page **is** `/admin/printers?tab=&printer=&menu=`, rendering `admin/bo_skeleton.twig` with the Vue section
`frontend/src/admin/sections/printers/`. *The first draft also said `/admin/printers` redirects to the new page,
which contradicted this:* the new page takes the legacy path, so the legacy list action is replaced in place and
**nothing redirects**. The legacy `create`, `update` and `delete` routes are retired as every prior sub-project
retired its editors — gone for every verb, so a bookmarked form cannot reach an action.

API: `/admin/api/printers` (list, create, update, delete, test, retry, discard) and `/admin/api/printer-routes`
(the matrix), returning `JsonResponse::ok/error` with the usual codes, writes carrying `X-Requested-With`.

**Every printer and routing write calls `apcu_clear_cache()`**, following `MenuApiSupport::flush()` and the
legacy printer actions. Without it a routing change takes up to **12 hours** to reach the floor, because every
waiter app reads `/admin/graph-ql?useCachedResults=true` with a 43,200-second TTL. This is the single most
likely silent omission in the whole sub-project.

A migration grants `/admin/api/printers`, `/admin/api/printer-routes` and `/admin/printers` to the roles allowed
on `/admin/printers` — **which on this install is nobody**, since no such permission row exists. So it inserts
the rows with no roles and says so, and the page is webmaster-only until the Staff page's matrix grants it,
exactly as the Reports migration did.

---

## 2. Testing

The named failure mode on this programme is **coinciding populations**: a fixture whose populations coincide
cannot distinguish the predicates under test, however many assertions it carries. It has bitten fourteen times.

1. **A role change leaves both booleans untouched**, for every role, and `role = bill` iff `is_receipt_printer`
   in both directions. A fixture with one role proves nothing.
2. **The matrix's four cell states** — a section with *all*, one with *some*, one with *none*, and one with no
   items, in the same fixture. A section whose items all agree cannot tell `all` from `some`.
3. **Writing a cell changes exactly that section's non-archived items**, with a second section routed to the
   same printer left untouched, and an archived item in the written section left unrouted.
4. **Both routing tables agree after a write**, from the printers API *and* from `Menus\SectionWriter`.
5. **Apply-all skips partial cells and names them**, with a fixture containing one partial and one unambiguous
   section.
6. **Try again resets all four fields and the job survives the next poll** — the assertion that would have
   caught the existing bug is "still pending *after* a poll", not "pending". The job must be younger than 48
   hours or the age bound fails it (§1.7).
7. **Try again is not offered for a stranded failure**, and Discard deletes it.
8. **Rename moves the jobs**, with a second printer's identically-staged jobs untouched; a duplicate name is
   409; a name failing `isAddressable()` is 422.
9. **Delete is refused while jobs exist**, and when it proceeds it clears `menu_items_printers` — verified by
   counting that table, not only the printer's absence.
10. **The four health states render**, `neverSeen` distinct from `notSeen`.
11. **A test page for a never-polling printer stays queued** and the page says so.
12. **A menu item routed to a printer of each role saves** from the Menus API (§1.6).
13. **Every write clears the APCu cache** (§1.8).

Front end: Vitest + `@vue/test-utils`, as the eight prior sections.

---

## 3. Migrations and deploy order

```bash
ddev exec php migrations/add_printer_role.php --dry-run        # prints the mapping it will apply
ddev exec php migrations/add_api_permissions_for_printers.php --dry-run
ddev exec php migrations/add_printer_role.php
ddev exec php migrations/add_api_permissions_for_printers.php
cd frontend && npm ci && npm run build
```

**The two liveness migrations must already have run** — `add_printer_health_and_job_attempts.php` and
`add_print_job_failed_at.php`. The entities map their columns, so on a server where they have not been applied,
every page that loads a printer or a print job fails, this one included. They cannot be deferred past this
deploy. At the time of writing the owner has not been able to run them on production, so **this page cannot be
deployed there before they are**.

---

## 4. What this leaves

- **A settings store**, and with it the seven ticket options, text size, the bill header/footer/language, paper
  width, the beep, and the fallback printer as a standing rule. One project: a store, delivery to the
  waiter-facing apps, and `receipt-canvas.js` reading it.
- **A one-off "route everything unrouted to X"**, which is cheap over §1.5's machinery and is the useful half of
  the fallback.
- **Collapsing the two routing tables**, or making the composer read `effectivePrinters` so sections route
  directly. §1.5 keeps them in step; it does not make the duplication go away.
- **The fiscal card**, which waits on there being a fiscal integration.
- Recorded, not forgotten: `menu_items_printers` has no FK on either column and 5 rows orphaned by
  `menu_item_id`; `print_jobs.printer` has no FK either; `print_jobs.printer`/`status`/`xml` are nullable in the
  database but typed non-nullable, so a hand-written NULL row would 500 the queue page; `Printer::$printerAddress`
  is typed `?string` against a NOT NULL column; and neither printers migration has a test.
