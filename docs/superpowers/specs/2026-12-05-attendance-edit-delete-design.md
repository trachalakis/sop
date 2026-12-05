# Attendance page: edit / delete a shift inline — design

**Date:** 2026-12-05
**Scope:** add **edit** and **delete** of a shift directly on the "Who's working" / Attendance page
(`/admin/attendance`), which is read-only today. Reuse the Timesheets write machinery wholesale; the only new
backend surface is two thin actions that answer the **attendance** day payload instead of the timesheets month
payload.

## Intent & decisions

- The owner wants to correct a recorded shift without leaving the Attendance page: **edit** its check-in /
  check-out, or **delete** it. (No *add* on Attendance — adding a shift stays on Timesheets, which Attendance
  still links to.)
- **Reuse the Timesheets write core exactly** (my call): the same `HoursSupport::write()` advisory lock
  (`pg_advisory_xact_lock` keyed on the shift's **person**, so a manager's edit and that employee's live
  clock-toggle serialise), the same `TimesheetWriter::parse()/validate()` rules (check-out ≤ check-in rolls +1
  day once; span > 16 h is a hard 422; overlap against the person's **other closed** shifts is a 409; an
  already-out-of-bounds row is editable toward a valid value), and the same **hard delete**
  (`ScansRepository::delete`). Editing is **not audited** and delete is permanent — identical to Timesheets, so
  there is **no scans migration**.
- **Every row is editable/deletable**, including an open `on_shift` or a past-day `no_checkout` row (the lock
  makes an open-row edit safe). Edit sets the two instants and nothing else (rate/roles stay as the clock
  snapshotted them), exactly as `Timesheets\EditEntry` does.
- **No new permission row / migration:** the stored `admin/api/attendance` path matches
  `/admin/api/attendance/entries/{scanId}` through the unanchored authorization regex (as `admin/api/timesheets`
  covers its entries). The page stays webmaster-only until the Staff matrix grants it; a write naturally requires
  `X-Requested-With: XMLHttpRequest` (the admin `api` lib sends it) — so the old "read only, so no
  X-Requested-With" note no longer holds.

## Backend

- **Routes** (`app/routes.php`, in the admin group, beside the attendance GET):
  - `PUT /admin/api/attendance/entries/{scanId:[0-9]+}` → `Api\Attendance\EditEntry`
  - `DELETE /admin/api/attendance/entries/{scanId:[0-9]+}` → `Api\Attendance\DeleteEntry`
- **Actions** `Api\Attendance\EditEntry` / `DeleteEntry`: behave like the Timesheets pair — resolve the person
  from the scan row as a bare id, run inside `HoursSupport::write`, read the scan **under the lock**, validate
  (edit) / hard-delete (delete) — **but answer `ListAttendance::payload($day, $now)`** for the day the page is
  viewing, not the timesheets month. The viewed `$day` comes from the request (a `day` in the body/query);
  `ListAttendance::resolveDay` already defaults a missing/garbled day to today, so a write can't 422 on the day.
  The answer carries `result` (`edited`/`deleted`) like the timesheets one.
- **Reuse, don't duplicate:** the generic helpers in `Timesheets\TimesheetEntryAction` (`run()` over
  `HoursSupport::write`, `idOf`, `body`, `notFound`) and `TimesheetWriter` are the shared core. Prefer a small
  shared base/trait for those generic helpers over copying them; **do not change Timesheets' behaviour** (its
  tests must stay green). The only genuinely attendance-specific part is building the `ListAttendance` answer, so
  inject `ListAttendance` into the attendance actions.
- **`AttendanceSerializer` row additions:** each shift row must carry the **raw check-in / check-out** the edit
  dialog prefills from (Athens wall-time components or ISO-with-offset), alongside the existing formatted
  `inAt`/`outAt`. Keep every existing field; add e.g. `checkInAt` / `checkOutAt` (`checkOutAt` null for an open
  shift). The serializer stays the owner of the figures; this only exposes what edit needs.

## Front end (`frontend/src/admin/sections/attendance/`)

- **Each shift row** in `DayTable.vue` gains an **Edit** affordance and a **Delete** affordance (buttons /
  controls consistent with the page; a row-level action area). Delete asks for confirmation (inline confirm or a
  small dialog), since it is permanent.
- **Edit dialog**: model it on the Timesheets `EditDialog.vue` — it composes the posted datetime as the typed
  **Athens wall time** `YYYY-MM-DDTHH:MM:SS` with **no offset / no `Date`/`toISOString`** (so the manager's
  browser zone can't leak into a payroll timestamp), shows a `> 16 h` preview that disables Save (mirror of the
  server 422), and places 409/422 messages **inline under the field** (not toasted). Prefill from the row's raw
  check-in/out. Reuse the timesheets dialog's logic/shape (extract/share if clean, else mirror in the attendance
  section).
- **`useAttendance.js`**: add the two writes — `PUT`/`DELETE /admin/api/attendance/entries/{scanId}` carrying the
  viewed `day` — each **applies the refreshed answer** (the attendance day payload) via the existing `adopt`, and
  **bumps the `seq` token** so an in-flight poll can't overwrite the post-write figures. A 409/422 returns
  `{ok:false, status, fields, message}` for inline display (not a toast); a 404 (the row vanished — a race with
  the employee's toggle) closes the dialog and re-reads. Keep the **no-client-clock** rule: the dialog's
  "today"/validation derive from `serverNow`/the payload, and the structural `clock.test.js` glob must stay green
  (the new files included).
- **`el.js`**: edit/delete labels, the dialog copy, the delete-confirm copy, and the refusal sentences (reuse the
  timesheets wording where it fits).

## Tests

- Backend: attendance `EditEntry`/`DeleteEntry` go through the lock and `TimesheetWriter` (a 16 h edit → 422; an
  overlapping edit → 409; a valid edit updates and answers the attendance day; delete removes the row and answers
  the day); the viewed `day` round-trips; a bad `day` opens today, never 422; **Timesheets' own tests stay
  green** (shared-core extraction is behaviour-preserving). `AttendanceSerializer` emits the raw check-in/out.
- Front end: `DayTable` renders edit/delete per row; the edit dialog composes Athens wall time (no `Date`),
  disables Save over 16 h, and shows 409/422 inline; `useAttendance` applies the refreshed day and drops a stale
  poll after a write; `clock.test.js` passes over the new sources.
- Full `ddev exec vendor/bin/phpunit` + `cd frontend && npx vitest run` + `npm run build` green.

## Non-goals

- No *add* on Attendance; no change to Timesheets' behaviour, to pay/rate snapshotting, or to auditing (there is
  none). No schema change, no permission migration. The Attendance read, poll, seq-token and today-only polling
  are unchanged except that a write now refreshes the day and bumps `seq`.
