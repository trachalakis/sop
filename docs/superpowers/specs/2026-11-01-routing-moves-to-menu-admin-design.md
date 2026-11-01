# Routing moves to menu administration — design

**Status:** design, for approval. **Second draft** — the first was wrong about where routing is read, and a
builder check found it. §0.1's inventory is now verified twice, by that check and by me.
**Supersedes parts of:** `docs/superpowers/specs/2026-10-30-printers-page-design.md` (merged 2026-11-01).
**Sub-project 10** of the back-office redesign.

---

## 0. Why

The owner's instruction: *"remove the printer roles from the printers back office pages. What prints where should
be defined in the menu administration. Both in the sections, if we want to define section wide printers, and in
the menu items pages."*

The design file the Printers page was built from put routing on the Printers page. That was wrong about **where**
the decision belongs: a printer is a device with an address and a health; what goes to it is a property of the
**menu**. So routing moves to menu administration, and the Printers page keeps only the device.

**This reverses eight rulings from the last sub-project** (13, 14, 17, 30, 31, 32, 33, 36) and deletes reviewed,
merged work. That is the correct consequence of being told the premise was wrong; §4 names every reversal.

### 0.1 Where per-item routing is actually read — verified, and not what the first draft said

The composer that routes is `public/assets/js/receipt-canvas.js`, which filters on `e.menuItem.printers` at
**:109** and **:155**. So **every screen that calls `drawReceiptOnCanvas` is a routing consumer**, plus two
hand-written copies of the same filter. **Six live paths:**

| GraphQL query | consumer |
|---|---|
| `orders_app/create_order.twig:657` | `printOrder()` → `drawReceiptOnCanvas` `:739` |
| `orders_app/update_order.twig:904` | `printOrder()` → `drawReceiptOnCanvas` `:1297` |
| `orders_app/update_order.twig:944` | `printOrderEntryGroup()` → `_.findIndex(orderEntry.menuItem.printers, …)` **`:1214`** |
| `users_app/create_order.twig:436` | `drawReceiptOnCanvas` `:507` |
| `take_out_app/create_order.twig:403` | `drawReceiptOnCanvas` `:476` |
| `take_out_app/update_order.twig:250` | `_.findIndex(oe.menuItem.printers, …)` **`:404`, `:444`** |
| `TakeOutApp/AcceptRequest.php:115` | `buildPrintEntries()` → `take_out_app/homepage.twig:247` → `drawReceiptOnCanvas` |

**Three further per-item reads are dead** — the field is requested and nothing consumes it. I verified the
decisive fact myself: `grep -c printer public/assets/js/receipt-builder.js` → **0**.

| dead read | why |
|---|---|
| `orders_app/print_order_receipt.twig:270` | **the first draft's headline edit.** Prints via `ReceiptBuilder`; nothing reads `menuItem.printers`. |
| `orders_app/order_payment.twig:179` | never prints — no canvas, no `print-jobs/create`. |
| `admin/view_order.twig:215` | also `ReceiptBuilder`. |

**Two lines look identical to a per-item query and are the top-level printer *list*. They must not be touched:**
`orders_app/print_order_receipt.twig:309` and `orders_app/catch_of_the_day.twig:53`.

**Other verified facts.** `menu_items_printers` holds **859 rows** over **858 distinct item ids**, of which **5
are orphans** (`menu_item_id` 448/449/450/452 → station 1, 453 → station 9) — the table has **no foreign key on
either column**. So **853 live items** carry their own routing and **4 carry none**.
`menu_sections_printers` has real FKs with `ON DELETE CASCADE` and **0 rows**.
`MenuItem::getEffectivePrinters()` (`:362`) returns the item's own list when non-empty and the section's
otherwise. `receipt-canvas.js:106,119,165` branch on `isReceiptPrinter` for which entries print, whether prices
print, and the total. `role = bill` iff `is_receipt_printer`, and **no `bar` row exists**. iOS is clean —
`PrintReceiptService.swift:44` queries receipts only, no role, no per-item routing.

### 0.2 A live bug found while checking the above, and it is worse than a missing list

`orders_app/catch_of_the_day.twig:53` requests `printers { … hasReceiptPrinter }`. The field does not exist
(`PrinterType` has `isReceiptPrinter`), and I validated the query against the live schema:

```
Cannot query field "hasReceiptPrinter" on type "Printer". Did you mean "isReceiptPrinter"?
```

graphql-php rejects the **whole document**, and `menuItems` is in that document — so `this.menuItems` is
undefined too, and `print()` fires on the next line.

**Amended during Task 5 (2026-11-01): the paragraph above understated it — the screen does not even get that
far.** The action itself (`OrdersApp\CatchOfTheDay`) calls `findBy(['isPricePerKg' => true])`, and `MenuItem`
has no such field, so the route **500s before any GraphQL is sent**; the implementer confirmed the
`UnrecognizedField` throw in the container. The page has three defects, not one — the dead action, `isPricePerKg`
inside the GraphQL document too, and a `printer.hasReceiptPrinter` property read in the script — and it was dead
before this branch. Task 5 still fixed the one word named here (it is in a file the change touches anyway, and
leaves the document one error from valid), and `GraphQlQueryValidationTest` pins the remaining document error and
the stale property read, so whoever revives the page is pointed at all three. Reviving it is a feature decision,
not a routing one, and stays out of this sub-project.

### 0.3 Goals, non-goals, anti-goals

**Goals**

1. The Printers page describes **devices**: name, connection, health, test page, Try again, Discard, add/edit/
   remove, active. **No role, no routing.**
2. A **section** may name printers; they apply to every item in it that names none of its own.
3. An **item** may name printers, overriding its section's.
4. Routing is editable **only** from menu administration, in those two places.
5. **Nothing about what prints changes on the day this ships.**

**Non-goals** — a bulk or cross-menu routing tool (the matrix is deleted, not relocated); any change to how a
ticket is composed; a settings store.

**Anti-goals**

- **A routing change that silently alters the floor.** 859 rows decide what the kitchen cooks.
- **An inherited default that does not inherit.** The first draft's two edits would have left five of six print
  paths reading `printers`, so an item cleared to "inherit" would print on take-out and **silently not** on the
  waiter's new-order ticket — half the tickets for one dish, found at the pass during service. §1.3 exists
  against exactly that.
- **Renaming a field the composer reads by name.** §1.3 aliases rather than renames.
- **A category drawer that looks broken.** §1.2.
- **Two screens that can write the same rows.**

**The owner's two decisions, recorded here because they shape everything below.**
**Forward-only: no routing data is migrated.** 853 of 857 items keep their own list, so on this install the
section default fires for **4 items** on day one and otherwise serves new items and ones the owner clears
deliberately. A behaviour-preserving roll-up was available (61 of 66 sections have every live item agreeing) and
was **declined** — the feature is forward-looking by choice, not by oversight.
**An empty item list means inherit**, so those 4 items will print once their category has a default.

---

## 1. The design

### 1.1 `printers.role` goes

A migration drops the column; `Domain\Enums\PrinterRole`, the serializer's `role`, the drawer's radio group and
`PrinterInput`'s role handling go with it, along with the `getRole()`/`setRole()` normalisation and the
`bill`-iff-receipt invariant. One boolean needs no invariant.

**`is_receipt_printer` stays and becomes an explicit toggle**, labelled for what it does ("prints bills and
receipts") rather than as a role, because unlike `role` it genuinely changes what prints.
`is_utility_printer` keeps its toggle; the shopping-lists app reads it.

`PrinterSerializer::routeNames()`'s bill branch (`:105`) currently keys on `getRole() === PrinterRole::bill`; it
becomes `getIsReceiptPrinter()`.

### 1.2 Section printers are the section's own list — and the drawer must show two things

A section's printers are **its own list** in `menu_sections_printers`, edited in the category drawer. An item
with no list of its own prints to its section's; an item with its own list prints to that.

**This is simpler than what it replaces.** The matrix needed a governed set, a preservation rule, a partial cell,
a stale-grid check and apply-all skip reasons because it wrote *through* a category to every item. A section's
own list has no such state. So that machinery becomes **unnecessary rather than ported**, and
`Domain\Services\CategoryRouting` dissolves: `Sections/SectionWriter` returns to setting the section's printers
and loses the `printerIds` refusal it gained.

**The trap the builder check found, and the thing most likely to look like a bug on day one.**
`MenuSectionSerializer.php:28,33` builds `printerIds` from `CategoryRouting::routesOf($section)` — *the union of
its items' routes* — plus `partialPrinterIds`, and `CategoryDrawer.vue:61,64` renders that read-only. The new
model **flips that field's meaning**. If the drawer simply shows the section's own list, then on day one it goes
from naming real printers on 65 of 72 categories to naming **none** on all 72, while 859 rows keep routing — a
working system that reads as broken.

So the drawer shows **both**, distinctly:

- **the section's own list**, editable — "this category's default";
- **what its items actually route to**, read-only, derived as today, with the partial marker — "its items print
  to: Bar, Pass (some)".

`printerIds` keeps its current derived meaning for the read-only line, and the section's own list is published
as a **new, separately named field** so no shipped consumer silently changes under its own key.

`SectionWriter` validates ids through `MenuApiSupport::printersFor()`, exactly as `ItemWriter:24` does — which
accepts any stored id, so a parked printer on a section stays saveable.

### 1.3 All six live reads take a GraphQL **alias**, not a rename

`receipt-canvas.js` and the two `_.findIndex` sites read the property `menuItem.printers` **by name**. So every
query in §0.1's live table becomes:

```graphql
menuItem { … printers: effectivePrinters { id, name, printerAddress } }
```

**Alias, never rename.** The alias keeps the JSON key the composer expects, so `receipt-canvas.js`,
`update_order.twig:1214` and `take_out_app/update_order.twig:404,444` need **no change at all** — which is the
whole point, because three copies of the routing filter exist and only one is named anywhere.
`AcceptRequest.php:115` builds a `'printers'` key by hand, so only its value source moves to
`getEffectivePrinters()`.

**The three dead reads in §0.1 are aliased too**, for consistency, and the plan must mark them **behaviourally
inert** so nobody later reads their presence as evidence the path works.

**Cost, which "no new logic is needed" hid.** `getEffectivePrinters()` dereferences the lazy `$menuSection` and
then its lazy `printers` collection, so an uncached `order(id:)` query can cost two extra queries per entry.
`MenuSectionsRepository.php:47` already carries a fetch-join added for exactly this reason; the queries behind
§0.1's live paths need the same treatment, and a `QueryLog` budget test.

### 1.4 The item drawer says what it inherits, and warns when a move would re-route

Ruling 17 removed the item drawer's "same as category" display because nothing honoured inheritance, recording:
*"if section inheritance is ever made real at print time, this copy has to come back, together with the composer
change that would make it true."* §1.3 is that change, so it returns — and is now true.

An item with no list of its own shows its **section's** printers, labelled as inherited and naming the category;
an item with its own list shows those. Clearing an item is how the owner opts into the default, and the drawer
says so. The inherited chips follow **`draft.sectionId`**, not the saved section, because the drawer can change
both in one save — and for an inheriting item **a category change silently re-routes it**, so the drawer warns,
naming the printers it would move to.

`menus.js:89`'s item-list "prints: …" line must show inherited names too, or it lies for exactly the items this
section is about.

### 1.5 The matrix is deleted, and so are about 3,500 lines of its tests

Gone: `Api/PrinterRoutes/{ListRoutes,UpdateRoute,ApplyToAllMenus}`, `RouteMatrix`, `Domain\Services\
CategoryRouting`'s write half, `RoutingMatrix.vue`, the Printers page's tab bar, its `messages/el.js` keys, its
`.bo-routes*` CSS and the `--bo-unrouted-bg` token, its three routes, and the `admin/api/printer-routes`
permission row. `PrintersApp.vue` returns to rendering the card grid directly and reading only `?printer=` —
where Task 8 left it before Task 9 wrapped it.

**Tests that must be deleted or rewritten, enumerated because the first draft's "deletes a lot" undersold it:**
`PrinterRoutesApiTest.php` (1457), `CategoryRoutingTest.php` (810), `RoutingMatrix.test.js` (684),
`PrinterRoleMigrationTest.php` (223), `PrinterRoleTest.php` (175), `PrinterRoleColumnTest.php` (164),
`AdminRoutesTest.php:234-246`, `SectionsApiTest.php:24-25`, `MenuSerializersTest.php:58`, role assertions in
`PrintersApiTest.php` (25 hits, including the shell test at `:615`) and `PrintersWriteApiTest.php` (55 hits).

**Two will throw rather than fail, so they come first:** `frontend/tests/styles.test.js:239` reads
`RoutingMatrix.vue` and will `ENOENT` the whole suite, and `:201-206` asserts `.bo-routes` rules exist.

### 1.6 What the Printers page still shows about routing

Read-only, and its meaning widens: *what would print here* is the items whose own list names this printer,
**plus** the items with no list whose section names it. The card's *Prints* line and the delete dialog's count
both read through that rule. Expressible as the existing DQL `OR`'d with
a "has no resolvable printer of its own" branch — **but not literally**: the existing query reaches printers
through an **inner** `JOIN mi.printers`, which drops exactly the items the new branch describes before the
`WHERE` is read, so the join must become a `LEFT JOIN` with the two branches bracketed and `mi.isArchived =
false` outside them (Task 3, ruling 7). And `SIZE(mi.printers)` counts join-table **rows** while hydration counts
rows that resolve to a real printer — `menu_items_printers` has no FK on either column — so the branch is a
resolve-aware `NOT EXISTS (… MEMBER OF mi.printers)` rather than `SIZE() = 0` (ruling 10).

One service keeps that inverse lookup — `CategoryRouting` renamed to `SectionRouting`, read-only, holding
`sectionsForPrinter()` and the union rule. Deleting a printer still clears `menu_items_printers` explicitly (no
FK) and lets `menu_sections_printers` cascade, and is still refused with 409 while jobs are queued.

---

## 2. Testing

The named failure mode is **coinciding populations**, and this change has an obvious one: a fixture where an
item's own printers and its section's are the **same printer** cannot tell inheritance from override. Every
§1.3 test needs three items in one section — one inheriting, one overriding with a **different** printer, one
whose own list is empty — and must assert the **payload the composer receives**, not the entity.

1. **Day one is byte-identical.** With `menu_sections_printers` empty, the aliased `printers` equals today's for
   every one of the 853 live routed items. This is the claim the floor rests on. *(As built: the GraphQL half of
   the comparison runs over active items only, because the top-level `menuItems` resolver filters `isActive`; a
   PHP half compares all non-archived items, inactive included, against the same rule.)*
2. **Inheritance reaches all seven consumers** in §0.1's live table — six queries and `AcceptRequest` — each
   asserted at its own payload. A test that covers two and passes is the first draft's failure mode.
3. **An override wins**, with a different printer from its section's.
4. **An item and a section both empty prints nowhere** (4 items today).
5. **A section's list is not written through to its items**: editing it leaves `menu_items_printers` untouched.
6. **The category drawer shows both lines** (§1.2), and the derived line still reports partial sections.
7. **A category change on an inheriting item warns**, and the warning names the new printers.
8. **`role` is gone** and no code path reads it; `is_receipt_printer` still drives the composer's three branches.
9. **The matrix's routes resolve for no verb**; its permission row is gone.
10. **The per-item queries we touch validate against the live schema**, running `DocumentValidator` over them.
    *(Amended at review: as built, the test does not hold copies of the query strings — it reads each document
    out of its template at test time through `tests/Support/FloorQueries.php`, a fixed list of nine anchored
    sites where each anchor must occur exactly once, only `${id}`/`${this.menuName}` are substituted and anything
    else is refused. A held copy is a second source of truth, and the §0.2 bug lived in a template where a held
    copy would have stayed green. The scope limit this line was protecting — no general extractor for
    template-literal queries — still stands.)* This is the test that would have caught §0.2.

---

## 3. Migrations and deploy order

**The order matters more than usual, and the first draft had it wrong.** `Printer::$role` is a **non-nullable
mapped column**, so dropping it before the new PHP ships makes every page that loads a printer 500. The code
goes first.

```bash
# 1. code first — the entity must already have stopped mapping `role`
cd frontend && npm ci && npm run build
composer install            # or ddev composer install

# 2. then the drop
ddev exec php migrations/drop_printer_role.php --dry-run    # prints the per-role counts it will lose
ddev exec php migrations/drop_printer_role.php
ddev exec php migrations/remove_printer_routes_permission.php --dry-run
ddev exec php migrations/remove_printer_routes_permission.php
```

Both support `--dry-run` and are idempotent. **Reversibility is better than the first draft claimed:** every
`role` value here is derivable from `is_receipt_printer` (bill iff receipt, else kitchen — no `bar` row exists),
so re-adding the column reconstructs the data exactly. Removing the permission row is safe and reversible —
`admin/api/printer-routes` is a distinct stored path matched by no other route.

**No routing data is migrated** (§0.3).

---

## 4. What this reverses, named

| Ruling | Was | Now |
|---|---|---|
| 13 | `setForSection()` takes a governed set | gone — a section's list is its own |
| 14 | the category drawer is read-only; routing lives on the Printers page | reversed — it edits the section's list, and keeps the derived line |
| 17 | the item drawer stops claiming inheritance | reversed — §1.3 makes the claim true |
| 30 | a `PUT` to an item-less category is refused | gone with the matrix |
| 31 | apply-all skips a partial target | gone with apply-all |
| 32 | the `PUT` carries `columnIds` | gone with the grid |
| 33 | `skipped` is `[{name, reason}]` | gone with apply-all |
| 36 | the matrix confirms before flattening a row | gone — nothing flattens a row |

Rulings 9, 10, 12, 34 and 37 lose their role halves; their `is_receipt_printer` halves stand.

**Kept, and worth saying so:** the four health states, the test page reporting *queued* rather than *sent*, Try
again gated on what the queue can serve, Discard, the rename that moves the queue, the delete refused while jobs
exist, and `printersFor()` accepting any stored id — which matters *more* once sections can route too.

## 5. What this leaves

A settings store, and with it the ticket and bill options, paper width, the beep and a standing fallback. A
general schema-validation harness for queries embedded in Twig (§2.10). The 5 orphan `menu_items_printers` rows
and the absence of any foreign key on that table. `CloneMenuItem.php:30` passing a source `PersistentCollection`
to its clone where `CloneMenuSection` copies it. And the roll-up migration the owner declined, which stays
available: 61 of 66 sections have every live item agreeing, so it remains a one-script change if the section
default later deserves to be live rather than forward-looking.
