# Employee home (0b) — redesign — design

**Date:** 2026-11-05
**Design reference:** `design/0b - Employee home/EmployeeHome.dc.html` (+ `README.md`, `support.js`). Phone.
**Scope (owner's call):** **shift + app launcher only** — not the design's KPIs, sales-by-hour chart,
"Needs attention" feed, or tonight's-reservations sections (those are a larger dashboard, several of whose signals
aren't modelled today).
**Replaces:** the legacy `/users-app/` home (`Application\Actions\UsersApp\Homepage`, `src/templates/users_app/homepage.twig`).

## Intent

The phone home an employee lands on after signing in (`/users-app/`). Two jobs, nothing more: **start or end their
shift**, and **open the apps their role can use**. The current home is a legacy Bootstrap page showing today's
hours and some order cards; this redesigns it to the new look and trims it to the two things the README names.

## Goals

- **My shift:** show whether the person is on shift and since when (and the time worked today), with a single
  **Start shift / End shift** button. The button reuses the existing, guarded shift toggle — no second writer.
- **The apps for the role:** a launcher of tiles, each a link to an app's entry screen, showing **only the apps
  the signed-in user can actually open** (derived from the real permission system, not a hard-coded role map).
- Phone-first, Greek UI, on the users-app skeleton; reuse the Hours/Shopping section pattern.

## Non-goals

- No KPIs / metric tiles, no sales-by-hour chart, no "Needs attention" feed, no reservations list (the design's
  other sections — out of scope this round).
- No change to the shift-toggle rules, the scans data, or the permission model. No new role.
- No sign-in / lock / PIN here (that's the login screen, already done) — this is the post-login home.

## Anti-goals

- A second shift writer (the toggle's advisory lock must stay the one door, or a manager edit and a phone toggle
  could corrupt each other).
- A launcher that offers an app the user would get a 403 from (the tiles must match real access).
- "On shift"/"now" taken from the client clock.

## My shift

Reuse the users-app Hours foundation (2026-11-03):

- The open-shift state is `HoursSerializer::openShift($openScan, $now)` (as `ListHours::payload` exposes it): since
  when, running minutes, `stale`/`no_rate` flags. The home shows **"Σε βάρδια από HH:MM · Xω Ym"** when on shift,
  else **"Εκτός βάρδιας"**, with today's worked time.
- The **Start/End button** POSTs the existing **`/users-app/api/hours/toggle`** (`ToggleShift` — the one guarded
  writer: `pg_advisory_xact_lock`, none→start, one→end, two+→409 `two_open`). Its answer carries `openShift`; the
  home applies it. No new write endpoint, no new lock.
- `now`/`since`/today's minutes come from the server (`serverNow`), never the client clock.

## The app launcher

A fixed list of the app entry points, each shown **iff the signed-in user may open it**:

| key | label (Greek) | entry path |
|---|---|---|
| orders | Παραγγελίες | `/orders-app/` |
| takeaway | Take away | `/take-out/` |
| reservations | Κρατήσεις | `/reservations-app/` |
| hours | Οι ώρες μου | `/users-app/hours` |
| shopping | Λίστες αγορών | `/shopping-lists-app` |
| office | Διαχείριση | `/admin/` |

**Visibility rule (one owner):** a tile shows iff the user's roles (or `webmaster`, which sees all) are allowed on
that entry path by the **same permission rule the `Authorization` middleware uses** — reuse
`migrations/lib/permission_roles.php`'s rule / `UserPermissionsRepository`, not a hard-coded role→apps map (the
design's `waiter/bar/manager/owner` map does not match this app's roles). `/users-app/hours` (My hours) is always
available to anyone who reached the home (they're already inside `/users-app/*`). An app with no matching
permission row is webmaster-only (the middleware's own default), so the tile follows that. The home's own
`/users-app/` is not a tile.

(Builder: confirm each entry path against its route group's `Authorization`; `/take-out/` and `/admin/` may have
no blanket permission row — then they are webmaster-only, which the rule yields naturally. A short per-app `sub`
line is optional and static if used.)

## Read API & page

- `GET /users-app/api/home` → `Application\Actions\UsersApp\Api\HomeData::payload(User, ?now)` — the one builder
  the page props and any refresh use: `{ serverNow, shift: openShift|null, minutesToday:int, apps:[{key,label,href}] }`.
  The session user only (no user parameter), mirroring `ListHours`.
- `GET /users-app/` renders `users_app/app_skeleton.twig` (`section: 'home'`, props = the payload) via the new
  `UsersApp\Home` action; the Vue section is `frontend/src/users/sections/home/`. The legacy `Homepage` action and
  `homepage.twig` are retired; `/users-app/` keeps its path and the `/users-app/*` permission row.
- The shift button calls `/users-app/api/hours/toggle` and applies the returned `openShift`; the home re-reads its
  own payload after a toggle (or applies the toggle answer's `openShift` directly — both are the same serializer).

## Builder-check resolutions (binding)

1. **A "my orders" tile fixes the orphan.** The legacy home was the only entry to the staff self-consumption pages
   `/users-app/orders` (list) and `/users-app/create-order` (new). So the launcher gains a tile **`staff` →
   "Οι παραγγελίες μου" → `/users-app/orders`** (always available — it's under `/users-app/*`, which the employee
   already reached). Those two pages **stay legacy** and reachable from this tile; this also matches the design's
   "My orders / staff menu" tile.
2. **Access check = one extracted rule, not a third copy.** `Authorization` currently inlines the rule and nothing
   is callable. Extract a small **`PermissionRule`** service (e.g. `rolesAllowedOn(path, rows)` / `userMayOpen(user,
   path)`) from the middleware's loop — **behaviour-preserving**: `Authorization` calls it, and a **parity test**
   pins the middleware's answers unchanged. `HomeData` calls the same service to probe each app's **entry path**
   (exactly as the middleware receives it: `/orders-app/`, `/reservations-app/`, `/users-app/hours`,
   `/shopping-lists-app`, `/take-out/`, `/admin/`). This is a refactor, not a permission-model change.
3. **Tiles reflect real access; add no permission rows.** `Authorization` denies a no-row path to non-webmaster,
   so on this install an **employee** sees **Orders, Reservations, My hours, My orders**; Shopping needs
   `shopping_lists_manager`; **Take-out and Back office are webmaster-only** and hidden for others. Non-accessible
   tiles are **hidden**, not dimmed (the mockup dims; a focused employee home hides). *(Flag for the owner: if
   employees should have Take-out, that's a separate permission grant, not this screen.)*
3b. **A single `webmaster` sees every tile** (the bypass), which is fine.
4. **`minutesToday` = today's total worked (closed + running), by the Hours page's Athens check-in-day rule** —
   built on `HoursSupport`/`ListHours` so it can never disagree with the month view (NOT the legacy 05:00 cutoff).
   The shift card shows **"Σήμερα · Xω Ym"** plus the status line **"Σε βάρδια από HH:MM"** (on shift) or
   **"Εκτός βάρδιας"** (off) — a total and a start-time, so no double count. `now`/figures from `serverNow`.
5. **After a toggle:** apply the answer's `openShift` immediately, **then re-read `GET /users-app/api/home`** (to
   refresh `minutesToday`; the whole payload is replaced), mirroring `useHours` (`settle:false` then re-read). The
   home payload stays one piece — the static `apps` list re-sent is cheap.
6. **Stale / two_open / refused toggles: reuse the Hours behaviour.** Reuse `ShiftCard.vue` for the shift display
   and the toggle handling from `useHours` (the `stale` flag, the 409 `stale`/`two_open` → toast) rather than
   re-deriving any rule; the home composable wraps the shift toggle and adds the launcher.
7. **Header + Sign out are included** (necessary — `app_skeleton.twig` has no logout, so without this an employee
   on the home can't sign out). The home shows the user's **name** (a greeting) and a **"Αποσύνδεση"** link to
   **`/logout`**. The payload gains `user: {name}`.
8. **Payload shape:** `{ serverNow, user:{name}, shift: openShift|null, minutesToday:int, apps:[{key,label,href}] }`.
   `href` is the entry path; no per-tile `sub` (keep it simple). No `sync_po_strings` (the Vue section uses
   `messages/el.js`, not `|_`); no permission migration (the `/users-app/*` row covers `/api/home`).

## What's left to the builder

- The exact `openShift` fields to surface and the "today's minutes" computation (reuse `ListHours`/`HoursSupport`;
  one `$now`, Athens).
- The per-app access check (reuse `permission_roles.php` + the user's role names; webmaster bypass) and the final
  entry paths + Greek labels; whether a static `sub` line per tile is worth it.
- The Vue section (shift card + launcher grid), the skeleton/Vite wiring (mirror the Hours/Shopping sections), the
  design's values, `el-GR` formatting, and the structural no-client-clock test.
- Retiring the legacy homepage without breaking any link to `/users-app/` (grep first).
