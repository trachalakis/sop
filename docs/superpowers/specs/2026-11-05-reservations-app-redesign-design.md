# Reservations app — redesign (R1/R2/R3) — design

**Date:** 2026-11-05
**Design reference:** `design/03-reservations-app/` — sources `source/R1-ReservationsWeb.dc.html` (R1 timeline,
tablet/web), `source/R2-Reservations.dc.html` (R2 day list, phone), `source/R3-Reservation.dc.html` (R3 new/edit
form, phone); rendered `html/*.html`, screenshots `images/*.png`, and `README.md` (the rules the screens encode).
**Replaces:** the legacy `/reservations-app` UI (`src/templates/reservations_app/{homepage,create_reservation,
update_reservation}.twig`, actions `Homepage`/`CreateReservation`/`UpdateReservation`).

## Intent

The restaurant's reservations, redesigned around how they're actually used: a **tablet timeline at the host
stand** is the main view through service, and **floor staff use their phones** to glance at the day and take a new
booking. It reuses the existing `Reservation`/`Table` data and the `employee`/`terminal` access; it adds the few
fields the new design needs and normalises the status vocabulary.

## Goals

- **R1 — the timeline (tablet/web):** tables down the side, time across the top, one block per reservation;
  a red "now" line; a **"No table yet"** row for bookings with no table. Click a block to open it (a booking
  drawer), click an empty slot to **book that table at that time**, and **drag a block's right edge to change how
  long the party stays** (15-minute steps, 30-minute minimum, capped at the end of service). This is the headline
  interaction and it **persists**.
- **R2 — the day as a list (phone):** the same day, filtered by **Pending / Arrived / No table**, with a
  per-booking action sheet (change status, assign a table, edit, open the form).
- **R3 — the booking form (phone):** status line, name, telephone, adults, children, date, time, table chips,
  customer requests, and the manager's comments. Reached from R2 (and R1's "book this slot").
- One responsive codebase across tablet and phone; Greek UI.

## Non-goals

- **No table areas** (owner's call): R1 and R3 list tables flat — no area filter, no area grouping. (The design's
  area filter/grouping is dropped.)
- **No "Finished" or "Confirmed" status** (owner's call): the lifecycle is the four below; an arrived party simply
  stays `arrived`.
- No online/customer-facing booking, no SMS/email notifications, no waitlist, no deposits.
- No change to who may use it (`employee`/`terminal`, via the existing `/reservations-app/*` permission row).

## Anti-goals

- A resize that doesn't survive a reload (so the length must be stored, not session-only).
- A hard block on double-booking a table — overlaps are **warned about, never prevented** (the owner may seat two
  parties at one table deliberately).
- Losing or mis-migrating a live reservation when the status vocabulary changes.

## The data model

Reuse `Reservation` (table `reservations`: id, adults, minors, name, telephone_number, email_address, date_time,
comments, status, tables `simple_array`, is_table_locked, created_at) and `Table` (id, name unique, position,
is_active). **Add:**

- `reservations.duration_minutes` **int, NOT NULL, default 120** — the booking's length; R1 resize writes it
  (clamped to 15-min steps, ≥ 30, ≤ end-of-service from the start). Every booking starts at 120.
- `reservations.customer_requests` **string, nullable** — what the guest asked for, distinct from `comments`
  (the manager's own note). The form shows both.

**Status** becomes a fixed set of four, lower-case, owned by a `ReservationStatus` enum
(`pending | arrived | cancelled | no_show`):

- A new reservation is **always `pending`**; the status is editable only once the reservation exists.
- **Migration** (`reservations.status` is a free string today holding `PENDING`, `CONFIRMED`, `CANCELLED`):
  `PENDING`→`pending`, `CANCELLED`→`cancelled`, **`CONFIRMED`→`pending`** (a confirmed-but-not-arrived booking is
  just pending now). The migration is written with `--dry-run`, prints the per-value counts it will change, and is
  idempotent. No `arrived`/`no_show` rows exist yet.
- Transitions: from `pending` the floor marks `arrived`, `no_show` or `cancelled`; the set is otherwise freely
  settable among the four once the booking exists (the design does not restrict it further). `tables` is optional
  (empty = the "No table yet" row); two table names in `tables` is a **joined** booking ("— 2 tables joined").

## The rules the screens encode (from the README, as amended by the owner)

- Default length **120 min**; only R1's drag changes it (15-min steps, min 30, capped at end of service). R3 has
  no duration input.
- A table is optional; a booking with none sits in **"No table yet"**. Two tables can be **joined** for one
  booking.
- **Double-booking is a soft, non-blocking warning**: when a booking's `[start, start+duration)` overlaps another
  booking on a **shared table name**, the UI warns (on R1 when a block overlaps, and on R3/booking when the chosen
  table + time collides) but never prevents the save. The overlap predicate is server-owned (one place) so R1, R3
  and the data agree.
- Times render in the service window; `is_table_locked` is preserved (the existing lock toggle stays —
  `ToggleTableLock`).

## Screens & delivery

- Redesign the existing `/reservations-app` into a responsive Vue app (R1 tablet/web layout + R2/R3 phone
  layouts, one codebase, CSS breakpoints), rendered on a skeleton like `users_app/app_skeleton.twig` (or a
  dedicated reservations skeleton), built the way the users-app sections are (`frontend/src/...`, manifest keyed
  by source path). Replicate the design sources' values (the tokens table in the README is the palette). Greek
  copy; `el-GR`/`Europe/Athens` formatting; no client clock for "now"/"today" (the server supplies it, as the
  other new screens do).
- R1 is the main view: the timeline grid, the now line, the booking drawer, click-empty-to-book, drag-to-resize.
  R2 is the phone list with the Pending/Arrived/No-table filters and the action sheet. R3 is the form. The three
  share one read payload and the write API.

## Read API & payload

`GET /reservations-app/api/data?date=YYYY-MM-DD` (the existing `/reservations-app/data` is modernised or a new
`/api/data` added), built by one `payload(?date, ?now)` the screens and every write answer. It carries: the
resolved date, `serverNow`, the service window, the active **tables** (id, name, position — no area), and the
day's **reservations** (id, name, telephone, adults, minors, dateTime, durationMinutes, status, tables,
customerRequests, comments, isTableLocked, and the derived start/end + overlap flags for the timeline). A missing/
garbled/`date` opens today, never 422. (The legacy `/reservations-app/data` endpoint shape is the starting point;
extend it rather than inventing a parallel one.)

## Write API

Inside the existing group (`X-Requested-With` on writes, `JsonResponse`-style answers), reusing/retiring the
legacy `/create`, `/update`, `/assign-tables`, `ToggleTableLock`:

- **Create** a reservation (always `pending`): name, telephone, adults, minors, dateTime, tables?, customerRequests?,
  comments?; duration defaults to 120.
- **Edit** the form fields; **set status** (to one of the four, only on an existing booking); **assign/clear/join
  tables**; **set duration** (R1 resize — clamped server-side to 15-min steps, ≥ 30, ≤ end-of-service); toggle the
  table lock. Each write answers the refreshed payload (or the booking) and the overlap warnings.

## Permissions & deploy

- Reuse the `/reservations-app/*` permission row (`employee`, `terminal`) — no new role. Confirm the new `/api/`
  paths are covered (the row is a `/*` wildcard, so they are).
- Migrations (each `--dry-run`, idempotent): add `duration_minutes` (default 120, backfills existing rows to 120),
  add `customer_requests` (nullable), normalise `status` to the four lower-case values (`CONFIRMED`→`pending`). No
  table-area migration. `sync_po_strings` for any new sidebar/label literals.

## Builder-check resolutions (settled — these are binding)

**Owner decisions:**
- **Scope: today + upcoming only.** The app never browses past days, so there is **no cleanup migration** for the
  ~2,200 corrupted historic `tables` rows or the ~4,700 old bookings. The serializer **decodes `tables`
  defensively** (a PHP-serialized legacy value, `N;`, or NULL → an empty table list) so nothing crashes if an old
  row is ever read; today/future rows hold clean names and are unaffected.
- **Day = the trading day 05:00→02:00 in `Europe/Athens`** (as Reports' `ReportPeriod` does — reuse that notion;
  do **not** reuse `findByDate`'s `DATE(date_time)` calendar-day query). A 01:00 booking belongs to the night
  before. Build every "now" in Athens; the server owns the date resolution and `serverNow`.
- **Cancel only — no hard delete.** A booking is removed by `status = cancelled` (the record stays). The design's
  R1 drawer delete flow is **not** built; the write API has no delete.

**Status / migration:** `ReservationStatus` enum `pending | arrived | cancelled | no_show` (lower-case). One
idempotent migration normalises `reservations.status`: `PENDING`→`pending`, `CANCELLED`→`cancelled`,
`CONFIRMED`→`pending`, and (legacy already writes these) `ARRIVED`→`arrived`, `NO_SHOW`→`no_show`; anything else →
`pending`. Past rows becoming `pending` is harmless (never shown). Do **not** depend on or touch the owner's
untracked `migrations/mark_previous_year_reservations_arrived.php`.

**Tables keying:** a reservation's `tables` stays a list of **table names** (as today); the payload also carries
the active **tables** list (id, name, position) for rendering. Writes accept names of **active** tables; a name
that isn't an active table renders the booking under **"No table yet"** (never a 422 on read; a write to an
unknown active-table name is a `validation` error). Overlap is by **shared table name**.

**Overlap predicate (one server-owned function the payload, R1 drag-preview and R3 all read):** two bookings
conflict when they are on the **same table name**, both in **`pending` or `arrived`** (cancelled/no_show never
occupy), and their half-open intervals overlap — `a.start < b.start+b.dur && b.start < a.start+a.dur` using
`duration_minutes`. A **joined** booking (two names) conflicts on **either** name. The flag marks **both**
bookings. It rides the **read payload** (so R1 blocks show the warning) **and** every write response; the client
re-computes it for a live drag preview. It is a **warning only**, never a block.

**Resize / window:** the server clamps `duration_minutes` to 15-min steps, **≥ 30**, and **≤ the end of the
trading day (02:00)** from the booking's start. R1 keeps the design's **Lunch (12–18) / Dinner (18–24) / All-day**
range toggle and the **Timeline / List** toggle as client-side **display** zooms (not the authority on the cap).

**Retire the legacy UI, build a new read endpoint:** add a **new** `GET /reservations-app/api/data` with the
`payload(?date, ?now)` envelope (graceful date handling — bad/missing → today, never 422); **leave the legacy
`/reservations-app/data` bare-array endpoint until the old UI is deleted, then retire it** with
`CreateReservation`/`UpdateReservation`/`AssignReservationTables`/`Homepage`, the three twigs, and the orphaned
`ToggleTableLock` (unrouted; `is_table_locked` is surfaced nowhere in the design — leave the column, drop the
lock concept from the UI). **First verify no other consumer** (the iOS app uses GraphQL, not these routes; check
template links) before deleting a route.

**Smaller settled calls:** R3 is **both create and edit** (one form, prefilled when editing; R1's drawer opens the
same editor). **Stop force-uppercasing** name/comments — store trimmed as entered (`customerRequests` too); the
design shows mixed case. **Telephone is optional** (only name is required) — store `''` when blank (keep the
column NOT NULL). **No past-datetime rejection** on create (a late walk-in is fine). R2 filters are **Pending /
Arrived / No table** plus an **All** view that includes cancelled/no_show; "No table" excludes cancelled/no_show.
The red **now line refreshes by periodic refetch** of the payload, never a client clock.

## What's left to the builder

- The exact timeline geometry and the drag/click interactions (replicate R1's source — the pixel math, the
  15-min snap, the service-window bounds, the now line), and the R2 action sheet + R3 form layout, from the design
  sources.
- The precise payload field names + the serializer(s); the overlap predicate (one server-owned function the
  payload, R1 and R3 all read); whether the read endpoint is the extended `/data` or a new `/api/data`.
- The front-end structure (R1 timeline components, R2 list, R3 form, the shared composable), the breakpoint, the
  Greek copy, and the skeleton/Vite wiring (mirror the users-app Hours/Shopping sections).
- The status enum's PHP home and the transition handling; the migration scripts.
