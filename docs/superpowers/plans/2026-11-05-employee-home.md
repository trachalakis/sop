# Employee home (0b) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Redesign the `/users-app/` employee home to the new phone design, scoped to the shift start/end and an app launcher of the apps the signed-in user can open.

**Architecture:** A read `payload()` the page props and refreshes answer, giving the shift state, today's minutes, the user's name, and the accessible-app tiles; the shift write reuses the existing guarded toggle; app access reuses one rule extracted from the `Authorization` middleware. A Vue section on the users-app skeleton.

**Tech Stack:** PHP 8.4 / Slim 4 / Doctrine ORM 3 / PostgreSQL; Vue 3.5 + Vite 6 + Vitest 3; DDEV.

**Spec:** `docs/superpowers/specs/2026-11-05-employee-home-design.md` (its **Builder-check resolutions** are binding).

## Global Constraints

- **Reuse, don't duplicate:** the shift write is the existing `POST /users-app/api/hours/toggle` (`ToggleShift`,
  the one advisory-locked writer); `openShift` is `HoursSerializer::openShift`; `minutesToday` is built on
  `HoursSupport`/`ListHours`'s Athens **check-in-day** rule (so it can't disagree with the Hours month view),
  counting closed-today **plus** the running shift. No client clock (figures from `serverNow`).
- **Access = one extracted rule:** extract a `PermissionRule` service from `Middleware\Authorization` (behaviour
  preserving; the middleware calls it; a **parity test** pins its answers). The home probes each app's **entry
  path** with it. Add **no** permission rows; a no-row path is webmaster-only, so its tile is **hidden** for others.
- **Sign out is included** (`/logout`), since `app_skeleton.twig` has none. A **"my orders" tile** (`/users-app/orders`)
  keeps the staff self-order pages reachable after the legacy home is retired; those pages stay legacy.
- Greek via `messages/el.js`; `el-GR`. The `/users-app/*` permission row covers the new `/api/home` — no migration,
  no `sync_po_strings`. Front end under the users namespace (`frontend/src/users/sections/home/`, auto-built entry
  `users/home`). Never stage the owner's WIP files; commit by name; CLAUDE.md is the controller's.

## Review Focus

- **`PermissionRule` extraction is behaviour-identical** — the parity test proves `Authorization` is unchanged (T1).
- **`minutesToday` equals the Hours page** for the same day (closed + running, check-in-day attribution) (T1).
- **Launcher matches real access** — hides a webmaster-only (no-row) path; shows the apps the user can open (T1).
- **Sign out reachable** and the **my-orders tile** keeps `/users-app/orders` reachable after retirement (T2/T3).
- **No client clock** — shift status/today from `serverNow`; a structural test globs the section (T3).

---

## Task 1: Backend — PermissionRule, home payload, route

**Files:** Create `src/Application/Services/PermissionRule.php` (or `Domain\Services`), `src/Application/Actions/UsersApp/Api/HomeData.php`. Modify `src/Middleware/Authorization.php` (call the service), `app/routes.php` (`GET /users-app/api/home`). Test `tests/Functional/EmployeeHomeApiTest.php`, and a parity test for the rule (extend/mirror `PermissionRolesRuleTest` if present).

- `PermissionRule`: `rolesAllowedOn(string $path, array $permissionRows): string[]` and/or `userMayOpen(User $user, string $path): bool` (webmaster bypass), lifting the middleware's exact unanchored-match loop. `Authorization::process()` now calls it; its behaviour is unchanged (the parity test asserts identical allow/deny across a path matrix, including API vs page paths).
- `HomeData::payload(User $user, ?DateTimeInterface $now = null): array` → `{ serverNow:ISO, user:{name}, shift: HoursSerializer::openShift($open,$now)|null, minutesToday:int, apps:[{key,label,href}] }`. `minutesToday` = Σ `getMinutes()` of the user's scans whose check-in is today (Athens, Hours rule) + the running shift's minutes to `serverNow` (reuse `ListHours`/`HoursSupport` so the figure matches the month view). `apps` = the fixed entry-point list (spec table + the `staff`→`/users-app/orders` tile), filtered through `PermissionRule::userMayOpen`; Greek labels; `/users-app/hours` and `/users-app/orders` always pass (the user is inside `/users-app/*`).
- Route `GET /users-app/api/home` → `HomeData` (read-only; inside the `/users-app` group).
- [ ] Tests: parity test (Authorization unchanged); `minutesToday` matches a hand-figure and equals what `ListHours` would show for the same scans (closed + running); the apps list for a seeded `employee` is Orders/Reservations/My hours/My orders, excludes Take-out/Office/Shopping; a `webmaster` gets all; a `shopping_lists_manager` also gets Shopping; `shift` is the `openShift` serialization when on shift, null when off. Run suite. Commit.

**Review:** full (touches `Authorization`; access + hours figures).

## Task 2: Page, legacy retirement, link repointing

**Files:** Create `src/Application/Actions/UsersApp/Home.php`, placeholder `frontend/src/users/sections/home/main.js`. Modify `app/routes.php` (`GET /users-app/` → `Home`). Delete `src/Application/Actions/UsersApp/Homepage.php`, `src/templates/users_app/homepage.twig`. Test `tests/Functional/EmployeeHomePageTest.php`.

- `Home` renders `users_app/app_skeleton.twig` (`section: 'home'`, `pageTitle`, props = `HomeData::payload($sessionUser)`). Mirror a users-app Vue page action.
- Retire `Homepage`/`homepage.twig`. **Repoint consumers** the builder-check named: tests that invoke the old `Homepage` (`HoursToggleTest`, `ScanTotalsActionsTest`) move to `Home` (or are removed if they only exercised the retired order/hours cards — keep whatever real behaviour they still assert; the employee-homepage hours-total tests may move to `EmployeeHomeApiTest`'s `minutesToday`). Keep `/users-app/orders`, `/users-app/create-order` and their twigs — they are the staff self-order pages the new "my orders" tile links to. Verify no other inbound link breaks (grep `/users-app/` in `src/templates`, `app_nav.twig`).
- [ ] Tests: `GET /users-app/` renders the skeleton with the payload; the legacy `Homepage`/twig are gone; `/users-app/orders` + `/users-app/create-order` still resolve; `/users-app/*` still admits `employee`. `npm run build` emits the `users/home` placeholder. Run suite + build. Commit.

**Review:** self-verified (controller spot-review).

## Task 3: Vue — the home (shift card + launcher + sign out)

**Files:** Create `frontend/src/users/sections/home/{HomeApp.vue, AppLauncher.vue, useHome.js}` + Vitest beside each, real `main.js`, `fixtures.js`; modify `frontend/src/users/messages/el.js`, styles. Reuse `frontend/src/users/sections/hours/ShiftCard.vue` (and the toggle handling pattern from `useHours.js`).

- `useHome` holds the payload; the **shift toggle** POSTs `/users-app/api/hours/toggle`, applies the answer's `openShift`, then **re-reads** `GET /users-app/api/home` (settle-false then re-read, as `useHours` does) so `minutesToday` refreshes; a 409 `stale`/`two_open` surfaces as a toast (reuse the Hours handling). No client clock (serverNow).
- `HomeApp.vue`: a header with the user's **name** (greeting) and an **"Αποσύνδεση"** link to `/logout`; the **shift card** (reuse `ShiftCard.vue` or a thin equivalent: "Σήμερα · Xω Ym", "Σε βάρδια από HH:MM"/"Εκτός βάρδιας", Start/End button); the **`AppLauncher`** grid of the payload's `apps` as tiles linking to each `href`. Replicate the design's values. Phone-first.
- [ ] Tests: the shift card shows on/off state and today's minutes from the payload (not the client clock); tapping toggles via `/api/hours/toggle` and re-reads; a 409 toast; the launcher renders exactly the payload's `apps` as links (no extras); the sign-out link points at `/logout`; `el-GR`; the structural no-client-clock test. Run tests + build, then the whole PHP suite once (last task). Commit.

**Review:** self-verified; the final whole-branch review covers the integration.
