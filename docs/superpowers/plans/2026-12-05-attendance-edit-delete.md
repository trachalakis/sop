# Attendance inline edit/delete — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development.

**Goal:** Edit and delete a shift directly on the Attendance page, reusing the Timesheets write core, answering the attendance day payload.

**Spec:** `docs/superpowers/specs/2026-12-05-attendance-edit-delete-design.md` (read it — rules + reuse constraints).

## Global Constraints

- Reuse `HoursSupport::write` (advisory lock keyed on the shift's person) and `TimesheetWriter::parse/validate`; **do not change Timesheets' behaviour** (its tests stay green). Prefer a shared base/trait over duplicating `TimesheetEntryAction`'s generic helpers (`run`/`idOf`/`body`/`notFound`).
- Attendance writes answer `ListAttendance::payload($viewedDay, $now)`, not the timesheets payload.
- No schema change, no permission migration (the unanchored `admin/api/attendance` row covers `/entries/{id}`).
- Edit sets the two instants only; hard delete; not audited. Edit+delete only — no add.
- No client clock on the front end; dialog composes Athens wall time `YYYY-MM-DDTHH:MM:SS` with no offset/`Date`.

## Review Focus

- A `> 16 h` edit → 422; an overlapping edit → 409; a valid edit updates and answers the viewed day; delete removes the row and answers the day. (Task 1.)
- Editing/deleting an **open** (on_shift / no_checkout) row is safe under the lock. (Task 1.)
- The edit dialog never uses a client clock and shows 409/422 inline; a write bumps `seq` so a poll can't overwrite it; a 404 closes the dialog and re-reads. (Task 2.)
- `AttendanceSerializer` exposes the raw check-in/out the dialog prefills from. (Task 1.)

---

### Task 1: Backend — attendance edit/delete actions + serializer fields

**Files:** `src/Application/Actions/Admin/Api/Attendance/EditEntry.php` (new), `DeleteEntry.php` (new), a shared base/trait if extracted; `src/Application/Serializers/AttendanceSerializer.php` (add raw check-in/out per row); `app/routes.php` (PUT/DELETE `/api/attendance/entries/{scanId}`). Tests in `tests/`.

**Consumes:** `Timesheets\TimesheetEntryAction` helpers, `TimesheetWriter`, `HoursSupport::write`, `ScansRepository`, `ListAttendance::payload`.
**Produces:** `PUT`/`DELETE /admin/api/attendance/entries/{scanId}` answering `ListAttendance::payload(viewedDay, now)` + `result`; attendance rows carry `checkInAt`/`checkOutAt`.

**Steps (TDD):** mirror `Timesheets\EditEntry`/`DeleteEntry` but build the `ListAttendance` answer for the viewed `day` (from the request; `resolveDay` defaults a bad day to today). Extract the generic skeleton so nothing is copied verbatim, leaving Timesheets behaviour intact. Add the raw check-in/out to `AttendanceSerializer` rows. Register the routes beside the attendance GET. Tests for the 16h/overlap/valid/delete/open-row/viewed-day cases; confirm Timesheets tests still pass. Full `phpunit` green; commit.

### Task 2: Front end — row actions, edit dialog, delete, wiring

**Files:** `frontend/src/admin/sections/attendance/` — `DayTable.vue` (+ `AttendanceApp.vue` as needed) for per-row edit/delete; a new `EditDialog.vue` modelled on `frontend/src/admin/sections/timesheets/EditDialog.vue`; a delete confirm; `useAttendance.js` (the two writes); `frontend/src/admin/messages/el.js`. Matching `*.test.js`.

**Consumes:** Task 1's endpoints + the row `checkInAt`/`checkOutAt`.

**Steps (TDD):** add edit/delete affordances per shift row; build the attendance edit dialog from the timesheets one (Athens wall time, no `Date`, >16h disables Save, inline 409/422); in `useAttendance` add `editEntry`/`deleteEntry` that carry the viewed `day`, apply the refreshed answer via `adopt`, bump `seq`, and return `{ok:false,…}` on refusal (404 → close + re-read). el.js copy. Keep `clock.test.js` green over the new files. Full `vitest` green + `npm run build`; commit.
