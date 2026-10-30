# The Printers page — design

**Status:** design, for approval.
**Design file:** `design/05-back-office/BOPrinters.dc.html`.
**Builds on:** `docs/superpowers/specs/2026-10-29-printer-liveness-design.md` (merged 2026-10-30), whose §4 lists
what it deliberately left for this page.
**Sub-project 9** of the back-office redesign.

---

## 0. Why this, and what changed since the design file was drawn

The design file shows an online/offline chip on every printer card. When this programme first reached it, that
chip had **no source of truth** — nothing in the database recorded whether a printer had ever been heard from.
That is why liveness was built first. It now exists: `printers.last_poll_at`, `last_seen_at`, `last_status`,
`last_error`, and a derived `health` of `seen | notSeen | neverSeen | inactive` from
`Domain\Services\PrinterHealth`. The queue can fail a job, so **Try again** has something to act on, and
`/admin/print-jobs` shows a jam instead of an empty table.

So this page is now mostly a matter of exposing facts that exist. The parts that are **not** are named in §0.2,
because the whole point of doing liveness first was to stop this page from showing controls that do nothing.

### 0.1 What exists today

- `printers`: `id`, `name` (varchar 64, now uniquely indexed), `printer_address` (varchar 64), `is_active`,
  `is_receipt_printer`, `is_utility_printer`, `printer_type` (varchar 64, NOT NULL, default
  `server_direct_print`), plus the six liveness columns. **Four live rows:** `Bar` (ticket), `Pass` (utility),
  `Receipts` (receipt), `Test` (inactive). All four are `server_direct_print`; `cloud_prnt` has 0 rows.
- Routing is **per menu item**: `menu_items_printers`, **859 rows, no foreign keys, 5 orphans**. The consumers
  are GraphQL `menuItem.printers` (read by the orders app's client-side composer) and
  `TakeOutApp\AcceptRequest.php:115`.
- `menu_sections_printers` exists with a proper FK to `printers` and holds **0 rows of 72 sections**. Nothing
  outside serializers and the clone services reads it.
- The ticket itself is composed **client-side** in `public/assets/js/receipt-canvas.js` (171 lines), rendered to
  a canvas and sent through `epos-2.24.0.js`.
- `Admin\CreatePrintJob` accepts a printer **name** and a raw `xml` string from the client and queues it.
- Legacy pages: `/admin/printers` (list), `/admin/printers/create`, `/admin/printers/update`,
  `/admin/printers/delete`, `/admin/printers/requests`, `/admin/print-jobs` and its update/delete.
- **`FRESHNESS_SECONDS = 180` is now the accepted value.** The liveness spec shipped it provisional, to be
  replaced by 3× a measured poll interval. The owner cannot run the measurement, so 180 stands and the two
  tests that pin it are no longer a tripwire. The constant's comment, that spec's §3 and CLAUDE.md all say so.

### 0.2 What the design file asks for that nothing can honour

Each of these is excluded, and the reason is the same in every case: honouring it means changing how a ticket is
**composed**, and composition happens in the client, in the waiter-facing apps this programme has not touched.

| Design element | Why it is not in this sub-project |
|---|---|
| **Tab 3, "Tickets & bills"** — seven ticket toggles, text size, bill header/footer, bill language, "not a tax receipt" | There is **no settings table in this database at all**; `app/settings.php` is a hard-coded array. And the options describe what `receipt-canvas.js` draws — it prints prices unconditionally at `:120`. Making the toggles true needs a settings store, that store delivered to the orders and take-out apps, and the composer rewritten. |
| **"Categories with no printer go to X"** (fallback printer) | The client matches printers by id (`p.id === printer.id`); a fallback is a composition-time decision. Storing it would change nothing. |
| **Paper width 58/80 mm** | `receipt-canvas.js` bakes its widths in. A printer set to 58 mm would still print 80 mm wide. |
| **Beep when a ticket prints** | Nothing reads it. The buzzer is an ePOS-Print instruction the composer would have to emit. |
| **"Fiscal receipts & invoices — Connected"** | There is no fiscal integration. The card can render nothing truthful, as the liveness spec §4 already recorded. |

**A control that does not do what it says is worse than a missing control**, because the owner changes it,
believes the change took effect, and finds out from paper. This table is the decision, not an oversight.

### 0.3 Goals, non-goals, anti-goals

**Goals**

1. Every printer the app can send to, on one screen, with an honest status, the reason when it is unhealthy, and
   what it prints.
2. Add, edit and remove a printer through the back office without a crash — `/admin/printers/create` **500s
   today**.
3. A **test page** the owner can send to one printer, which is the only way to answer "is this thing working?"
4. **Try again** for a failed job, which actually works — today's "back to pending" does not.
5. A category → printer matrix that makes 859 invisible per-item routes manageable.
6. Removing or renaming a printer cannot silently break printing.

**Non-goals**

- Tab 3 and the four excluded controls in §0.2.
- Changing how a ticket is composed, or touching the orders / take-out / iOS apps.
- A settings store. It is the next sub-project's problem and deserves its own design.
- Retiring `/admin/printers/requests` or `/admin/print-jobs`. They stay legacy and keep working.

**Anti-goals** — things that would make this a failure even if it technically worked

- **A status chip that lies.** The liveness work exists so this cannot happen; the page must not add a second
  opinion about what "online" means. It reads `PrinterHealth` and nothing else.
- **A rename that breaks printing silently.** `print_jobs.printer` stores the printer's **name**, and every
  device's SDP `ID` must equal that name. Renaming therefore orphans queued jobs *and* stops the device being
  recognised, until someone walks to the hardware. See §1.4.
- **A delete that orphans routes.** `menu_items_printers` has **no foreign key**; it already holds 5 orphans.
- **Shipping over the 286 unsaveable items.** `MenuApiSupport.php:61,70` excludes utility printers, so 286 menu
  items (239 active) routed to `Pass` return 422 `Άγνωστος εκτυπωτής` from the Menus page. A printers page that
  can set routing while the Menus page cannot save it is incoherent. §1.6.

---

## 1. The design

### 1.1 `printers.role` — kitchen, bar or bill

The design distinguishes **Kitchen tickets**, **Bar tickets** and **Bills & receipts**. The database has two
booleans that cannot express it: `is_receipt_printer` and `is_utility_printer` — a transport-and-purpose mix
where `Pass` is "utility" and `Bar` is neither.

A `role varchar(16) NOT NULL` column holding `kitchen | bar | bill`, migrated as:

| existing | role |
|---|---|
| `is_receipt_printer = true` | `bill` |
| `is_utility_printer = true` | `kitchen` |
| neither | `kitchen` |

Nothing in the data distinguishes kitchen from bar, so the migration cannot invent it; everything that is not a
receipt printer becomes `kitchen` and the owner re-labels `Bar` on the page in one click. The migration prints
the mapping it will apply and supports `--dry-run`.

**The two booleans stay, and the API writes both.** `is_receipt_printer` and `is_utility_printer` are read by
`MenuApiSupport`, the orders app and the GraphQL printer type. Dropping them is a separate change with its own
blast radius. So `role` is the column the page edits and the booleans are **derived on write**, in one place —
`Domain\Services\PrinterRole` — which maps a role to the pair and back. Two representations of one fact is a
thing this programme has paid for twice; the mitigation is that exactly one class is allowed to know the mapping,
and a test asserts every role round-trips through the booleans.

### 1.2 What a printer card shows

Per the design file, from real data only:

- **Name**, and `role · model`.
- **Status chip** from `PrinterHealth::of()`: `seen` → *Σε σύνδεση*, `notSeen` → *Εκτός σύνδεσης*, `neverSeen` →
  *Καμία επικοινωνία*, `inactive` → *Ανενεργός*. Four states, not two: the design's binary online/offline cannot
  say "we have never heard from this printer", which is **the true state of all four printers today**, and
  showing that as "Offline" would imply it was once online.
- **Last seen** as a fact next to the chip (`PrinterHealth::lastContact()`), because a timestamp is honest where
  a chip is a judgement.
- **Connection**: `printer_address` for a `server_direct_print` printer. Not the design's Network/USB/Bluetooth
  choice, which the schema cannot express — `printer_type` is the *transport* (`server_direct_print` /
  `cloud_prnt`), not the physical link.
- **Prints**: the categories routed here, from the per-item routes aggregated by section (§1.5), or
  "Bills, receipts, invoices" for a `bill` printer.
- **The unhealthy note**, when health is not `seen`: `last_error` where the device gave one, else the honest
  alternative — "Never contacted the server" for `neverSeen`, "Last seen <when>" for `notSeen`. The design's
  invented copy ("Not reachable at <ip>. Tickets go to <fallback> until it's back") must not ship: there is no
  fallback, and the server does not probe the IP, so "not reachable" is a claim we cannot make.
- **Buttons**: *Print test page*, *Edit*, and *Try again* only when the printer has failed jobs.

A `model varchar(64)` column is added for the label. It is informational and claims to change nothing, which is
why it is allowed where paper width is not.

### 1.3 Test page

A new endpoint composes the ePOS-Print XML **server-side** and enqueues it for one printer, then the page polls
that job and reports *queued → printed* or *failed, with the device's reason*.

Server-side composition, not the existing `CreatePrintJob`, which takes a raw `xml` string from the client: a
test page is a fixed document, and an authenticated admin endpoint that queues arbitrary print payloads for an
arbitrary printer name is a wider door than this feature needs.

The page must report the **queued** state honestly. A test page for a printer that never polls stays queued for
ever, and that is the answer — so the UI says "queued, waiting for the printer to collect it", not "sent".
"Test page sent to X", the design's wording, is the one thing we cannot know.

### 1.4 Rename, and why it is guarded

`print_jobs.printer` holds the printer's **name**, not its id, and every device's SDP `ID` must equal that name
for `/printers/sdp` to recognise it. A rename therefore does two invisible things: queued jobs under the old name
become unreachable, and the device stops being recognised until someone reconfigures the hardware.

So a rename is allowed, and the page tells the truth about it:

- If the printer has **pending or failed jobs**, the rename moves them: one `UPDATE print_jobs SET printer = :new
  WHERE printer = :old`, in the same transaction. The dialog says how many jobs will move.
- The dialog always warns that the device's own configuration must be changed to match, naming the new value.
- The name keeps its 64-character limit, and a duplicate returns **409** rather than a 500 from the unique index
  — the index exists only because the liveness migration added it; the entity had claimed `unique: true` with no
  index behind it.

### 1.5 The routing matrix

The design routes by category. The system routes by **item**. This matrix is therefore an **editor over per-item
routes**, and it says so:

- Rows are the selected menu's sections; columns are the non-`bill` printers.
- A cell is **all**, **some** or **none** of that section's items routed to that printer. `some` is a real state
  — 859 hand-made rows guarantee it — and a matrix that renders it as on or off would silently rewrite the
  owner's data on the first click. It renders as a third, visibly partial state, and clicking it sets **all**.
- Writing a cell writes every item in that section. The response returns the new counts so the page cannot drift
  from the database.
- "Use this routing on all menus (by category name)" applies the selected menu's section→printer sets to
  same-named sections in other menus. It reports how many sections matched and how many items changed, and does
  nothing silently.

`menu_sections_printers` is **not** used. It has a proper FK and zero rows, but nothing reads it at print time,
so writing it would create a second routing table that does not route — a worse version of the problem this page
exists to solve. It is left alone, and the fact that it is dead is recorded in CLAUDE.md.

### 1.6 Two repairs this page cannot ship without

**`/admin/printers/create` 500s.** `CreatePrinter.php:29` calls `setHasReceiptPrinter()`, which does not exist on
the entity, so PHP creates a **dynamic property** and `is_receipt_printer` is never set — a not-null violation.
Proven in a rolled-back transaction. The new JSON API replaces this action, and the legacy create/update/delete
routes are retired the way every prior sub-project retired its editors: `/admin/printers` redirects to the new
page, and the stale POST targets stop resolving so a bookmarked form cannot reach an action.

**286 menu items cannot be saved.** `MenuApiSupport.php:61,70` builds its allowed-printer list excluding utility
printers, so any item routed to `Pass` returns 422 `Άγνωστος εκτυπωτής` from the Menus page — 286 items, 239 of
them active. With `role` (§1.1) the exclusion has no basis left: a printer is a printer, and the role says what
it prints. The filter is removed and a test pins that an item routed to each role saves.

### 1.7 Try again

Re-enqueue a failed job: set `pending`, and **reset `attempts`, `last_attempted_at`, `error` and `failed_at`**.
Today `UpdatePrintJob` re-pends without resetting `attempts`, so `exhaustedFor()` fails the job again on the next
poll and the owner's button does nothing — the bug the liveness review called the difference between delayed
printing and lost printing. The reset belongs in one place on the entity, beside `markFailed()`.

*Try again* on a **card** re-enqueues every failed job for that printer and says how many. The legacy
`/admin/print-jobs/update` is fixed too, since it is the same defect reached from the other page.

### 1.8 Page, API and permissions

Per CLAUDE.md's conventions: the page is `/admin/printers?tab=&printer=&menu=`, rendering
`admin/bo_skeleton.twig` with the Vue section `frontend/src/admin/sections/printers/`. The API is
`/admin/api/printers` (list, create, update, delete, test, retry) and `/admin/api/printer-routes` (the matrix),
returning `JsonResponse::ok/error` with the usual codes, write requests carrying `X-Requested-With`. A migration
grants both paths to the roles allowed on `/admin/printers`.

---

## 2. Testing

The named failure mode on this programme is **coinciding populations**: a fixture whose populations coincide
cannot distinguish the predicates under test, however many assertions it carries. It has bitten fourteen times.
So, specifically:

1. **Role round-trips.** Every role → booleans → role, and the three live shapes (`receipt`, `utility`, neither)
   map as §1.1 says. A fixture with one role proves nothing.
2. **The matrix's three states.** A section with *all*, one with *some* and one with *none* of its items routed,
   in the same fixture — a section whose items all agree cannot tell `all` from `some`.
3. **Writing a cell changes exactly that section's items**, with a second section routed to the same printer left
   untouched.
4. **Rename moves the jobs**, with a second printer's identically-staged jobs left alone, and a duplicate name
   returning 409 rather than 500.
5. **Delete cleans `menu_items_printers`**, verified by counting that table and not only the printer's absence.
6. **Try again resets all four fields** and the job survives the next poll — the assertion that would have caught
   the existing bug is "it is still pending after a poll", not "it is pending".
7. **The four health states render**, including `neverSeen` distinct from `notSeen`, which is the distinction the
   design file does not have.
8. **A test page for a never-polling printer stays queued** and the page says so.
9. **A menu item routed to each of the three roles saves** from the Menus API (§1.6).

The front end is Vitest + `@vue/test-utils`, as the eight prior sections.

---

## 3. Migrations and deploy order

```bash
# 1. rehearse each
ddev exec php migrations/add_printer_role_and_model.php --dry-run
ddev exec php migrations/add_api_permissions_for_printers.php --dry-run
# 2. apply
ddev exec php migrations/add_printer_role_and_model.php
ddev exec php migrations/add_api_permissions_for_printers.php
# 3. build, which the legacy admin skeleton also needs
cd frontend && npm ci && npm run build
```

**The two liveness migrations must already have run.** The entities map their columns, so on a server where
`add_printer_health_and_job_attempts.php` and `add_print_job_failed_at.php` have not been applied, every page
that loads a printer or a print job fails — this page included. They cannot be deferred past this deploy.

## 4. What this leaves

A settings store, and with it the seven ticket options, text size, the bill header/footer/language, paper width,
the beep and the fallback printer. All of them are one project: a store, delivery to the waiter-facing apps, and
`receipt-canvas.js` reading it. The fiscal card waits on there being a fiscal integration.

Also left, and recorded rather than forgotten: `menu_items_printers` has no foreign key and 5 orphan rows;
`menu_sections_printers` is dead; `print_jobs.printer`/`status`/`xml` are nullable in the database but typed
non-nullable, so a hand-written NULL row would 500 the queue page; and neither printers migration has a test.
