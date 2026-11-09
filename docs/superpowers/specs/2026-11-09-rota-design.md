# Back-office Rota (B12) — design

**Date:** 2026-11-09
**Design reference:** `design/B12 - Rota /BORota.dc.html` (+ `README.md`). Laptop.
**Scope note:** the owner **opted out of brainstorming** ("skip the questions and just build from the design") and
said **`minimumManHours` is not needed**. So the decisions below are the builder's (mine), taken from the design;
they are binding for the plan. The design file is the visual + behavioural source of truth.

## Intent

A back-office screen to **assign employees to roles for a given day** — a planning rota laid out as a **role × hour**
timeline. Each cell is a *shift*: an employee (or "to fill") on a role for a time window. Managers build the day's
rota, see the wage it implies, and spot who's double-booked or unassigned. It is the design's "who works which role,
hour by hour". It replaces nothing live (the old work-schedule / `DailyRoleSlot` tables were dropped 2026-11-04;
this is a **fresh** persistent model).

## Goals

- **A day's rota of shifts**, navigable day by day (prev / Today / next, a date label). A **shift** is
  `date · employee-or-open · role · start–end`. The restaurant day runs roughly **12:00 → 01:00** (a shift may cross
  midnight; kitchen prep may start before noon), so a shift is stored against an explicit rota **date** plus a start
  and end instant, and belongs to its date regardless of crossing midnight.
- **The grid**: rows are the **roles** (from the `roles` table, shown by `label`); columns are the hours of the day.
  **Range tabs** All day / Lunch (12–18) / Dinner (18–01) narrow the visible window. Within a role row, shift
  **blocks** are positioned on the timeline and stack into lanes when they overlap; a **scheduled** block (has an
  employee) is solid green, a **to-fill** block (open) is dashed amber. A role row with **no** shift reads "nobody on".
- **Direct editing** on the grid: click an empty slot to **add** a shift there, **drag a block's right edge** to
  change its end time (snap to 15 min, min 1 h), click a block to **edit** it. All edits persist.
- **The editor drawer** (right slide-in) for add/edit: **Who** (chips of employees, plus "Leave to fill"), **Role**
  (chips of roles), **Starts / Ends** time inputs with −/+ 15-minute steppers, a **cost summary** (hours and the wage
  at the employee's `hourlyRate`), inline **warnings** (the employee's role isn't one of theirs — "usually works X";
  under an hour; over 14 h; **double-booked** — already on another shift that overlaps, "two roles at once, paid
  once"), **Remove this shift** (with a confirm step), and Save. A to-fill shift has no cost.
- **Day totals** under the grid: total **scheduled hours**, total **wages** (Σ each employee's paid hours ×
  `hourlyRate`, where overlapping shifts for one person are **paid once** — union of their time), an **open-shifts**
  count ("N still to fill"), and a **double-covered** note ("Xh covered twice over · paid once"). A **"Hours actually
  worked →"** link to Timesheets.
- **"Copy last <weekday>"** when a day is empty: seed it from the same weekday **one week earlier** (copies that day's
  shifts as new, unassigned-or-assigned as they were).
- Back-office admin shell (dark sidebar), Greek UI, laptop-first.

## Non-goals

- **No link to `scans` / attendance.** The rota is a **plan**; it does not create, pre-fill or reconcile against
  actual worked time. The only connection is the "Hours actually worked" link to the Timesheets page.
- **No per-role "cover window / gaps in cover" feature.** The design computes per-hour gaps against a per-role
  expected-hours window; there is **no such field** (and `minimumManHours` is explicitly unwanted), so the per-hour
  red "gap" bars, the "gap HH–HH" role subtitle, and the "N gaps in cover" footer note are **dropped**. ("Nobody on"
  for a role with zero shifts stays — it needs no window.)
- **No "% of a Saturday" cost share** (the design divides by a hard-coded number; no real comparison source) — the
  footer shows the wage total without the share.
- **Not live/polled** — it's a planning tool, loaded on open with optimistic writes; no auto-refresh.
- No new role, no staff/role editing here (roles and rates are owned by the Staff page), no publishing/notifying
  staff of the rota, no week view (day view only, as the design).

## Anti-goals

- A second source of worked-time truth. Rota hours are **planned**, Timesheets/scans are **actual**; they must never
  be conflated.
- A shift editor that lets you save an impossible shift (end before start with no day-cross meaning, zero/negative
  length) — validate (min 1 h, max 14 h, times parse) before save, mirroring the design's messages.
- Times taken from the client clock for "now"/"today" (derive from the server like the other admin sections).

## Data model (the builder's call)

- **`RotaShift` entity + `rota_shifts` table** (new migration, before the code). Fields: `id`; `date` (the rota day,
  a `date`); `user` (nullable FK `users` — null = open/"to fill"); `role` (FK `roles`); `startAt` / `endAt`
  (`datetimetz_immutable` instants, so a 18:30→01:00 shift is `date 18:30` → `date+1 01:00` and cost = `(endAt −
  startAt)` hours). No audit, hard delete. A shift's **day** is its `date` column (unambiguous across midnight).
- **Roles** = the `roles` table rows (all of them for v1; shown by `label`, ordered by the table's order). **Users** =
  active users with their `hourlyRate` and their `roles` (to flag an "unusual role" assignment). Cost uses the user's
  **current** `hourlyRate`.

## Read / write API & page (mirror the admin Vue-section pattern)

- **Page** `/admin/rota?date=YYYY-MM-DD` → `Admin\Rota` action renders `admin/bo_skeleton.twig`
  (`section: 'rota'`, `activeNavLink: 'rota'`, props = the read payload); Vue section `frontend/src/admin/sections/rota/`.
  A bad/absent `date` opens **today** (server's day), never 422. A **Rota** sidebar link is added to `bo_shell.twig`.
- **Read** `GET /admin/api/rota?date=` → `Api\Rota\ListData::payload(?date, ?now)` — the one builder the page props and
  every write answer use: `{ date, serverNow, dateLabel, roles:[{id,label}], people:[{id,name,initials,roleIds,rate,avatarColor?}],
  shifts:[{id, userId|null, roleId, startAt, endAt}], totals:{scheduledMinutes, wage, openCount, doubledMinutes} }`.
  Timestamps ISO-8601 with offset, Athens.
- **Writes** (JSON, `X-Requested-With`, `JsonResponse` shapes; each returns the refreshed `ListData` payload for the
  shift's date): `POST /admin/api/rota/shifts` (create: date, userId|null, roleId, startAt, endAt), `PUT
  /admin/api/rota/shifts/{id}` (edit the same fields), `DELETE /admin/api/rota/shifts/{id}` (hard delete), and
  `POST /admin/api/rota/copy-week` (date → copy the same-weekday-last-week shifts into `date`; refuses if the target
  day already has shifts). Server validates each shift: times present, length **≥ 1 h and ≤ 14 h**; an `endAt ≤
  startAt` time means the shift crosses midnight (roll end to next day, once). `userId`/`roleId` must exist; an unknown
  one is 422.
- **Permissions**: a migration adds roleless `/admin/rota` + `admin/api/rota` rows (webmaster-only until the Staff
  matrix grants them), mirroring the Dashboard. No `sync_po_strings` (Vue copy).

## Front end (mirror the other admin sections)

- `useRota(props)` holds the payload, `?date=` via `useUrlState`, and the writes (each applies the refreshed payload).
  The grid geometry (role lanes, block left/width from start/end vs the range window, the drag-resize against the
  track width) and the editor's derived state (parse times, cost with double-booked-paid-once, the warning set) live
  in a pure `rota.js` helper module, unit-tested. **No client clock** — "today"/the now-line/date labels from
  `serverNow`; a structural `noClientClock.test.js` globs the section. `el-GR`, Greek via `messages/el.js`.
- Replicate the design's values (dark sidebar is the shell; the grid, range tabs, legend, the shift blocks with the
  avatar/name/duration and the resize grip, the drawer, the day-totals bar, the empty-day "Copy last <weekday>").

## Builder-check resolutions (binding)

1. **Grid rows = schedulable roles only, not every `roles` row.** Showing technical/auth roles would render broken
   "Webmaster / Terminal / … nobody on" rows. **Exclude** the auth/system roles `webmaster`, `employee`, `terminal`,
   `shopping_lists_manager` (the `RESERVED_NAMES` that are not job functions — `waiter` stays). Every other role is a
   grid row and a drawer Role-chip, ordered by `id` ASC. (A proper `schedulable` flag is a future refinement; this
   fixed exclusion is the v1 rule.)
2. **Multi-role users (the real model is ManyToMany, the design assumed one role).** Payload `people[].roleIds` is the
   user's role-id list. The **"unusual role" warning** fires iff the assigned `roleId` is **not in** the user's
   `roleIds` **and** the user has ≥1 role; its Greek copy names the **assigned** role ("«{name}» δεν έχει τον ρόλο
   «{role}»"), not a single "usual" role. A user with no roles gets no such warning.
3. **Shifts referencing inactive/role-changed users still render.** `people` in the payload = **every active user
   UNION every user referenced by a shift on that date** (deduped), each with `name, initials, roleIds, rate,
   isActive`. The drawer's **Who** picker offers the **active** users (plus the shift's currently-assigned user even if
   inactive, so an existing assignment is editable); block rendering and the wage total resolve any shift-referenced
   user from this list.
4. **Null `hourlyRate`.** A user with `hourlyRate === null` contributes **0** to the wage total, and the editor cost
   summary shows "—" with a "χωρίς ωρομίσθιο" (no rate) note. The shift is otherwise valid and saveable.
5. **Copy-week edges.** `copy-week` copies the same-weekday-last-week shifts **verbatim** (same user/role/times,
   re-dated to the target, new ids), including assignments to now-inactive users (they render per #3). If last week
   has **no** shifts it is a successful no-op (toast "τίποτα από την προηγούμενη εβδομάδα"). It refuses (409) only if
   the **target** day already has shifts (the CTA is shown only on an empty day anyway).
6. **Role order**: `roles.id` ASC (there is no position column).

## What's left to the builder

- Exact storage/precision of `startAt`/`endAt` (instants built from the rota `date` + a time; cross-midnight), and the
  grid's hour window per range tab (the design's 12:00/18:00/01:00 bounds, generalised so an 11:00 prep shift still
  shows — e.g. clamp the window to include the day's earliest start/latest end).
- The drag-resize mechanics (snap 15 min, min 1 h, cap at the day end), lane-stacking for overlapping blocks, and the
  click-to-add seeding (the clicked hour → a default-length shift) — all per the design's logic, in `rota.js`.
- The editor's cost/double-booking math (union of a person's overlapping shifts; the "paid once" rule) and the exact
  Greek warning strings, modelled on the design's English ones.
- The `copy-week` semantics for the empty-day CTA and whether it's offered only when the day is empty (design: yes).
- The design's exact colours/radii/spacing/type, the responsive behaviour the dense grid can reasonably offer, and the
  empty states.
