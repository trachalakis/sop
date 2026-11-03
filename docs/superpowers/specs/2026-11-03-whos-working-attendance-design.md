# Who's working (Attendance) — B10 — design

**Date:** 2026-11-03
**Design reference:** `design/08-back-office/B10 - Who's working/BOAttendance.dc.html` (+ `support.js`)
**Foundation:** the `scans` payroll table and the `Scan` entity math built for the employee Hours app
(2026-11-03) and the Timesheets page (`docs/superpowers/specs/2026-11-03-timesheets-page-design.md`).

## Intent

A back-office screen that answers one question at a glance: **who is working, and who worked on a given day.**
It is the inverse axis of Timesheets — Timesheets is *one person × one month, editable*; this is *one day ×
everyone, read-only.* The owner leaves it open on a laptop or phone during service to see who has checked in, and
opens a past day to see what happened. It reads the same `scans` rows the employee Hours app writes (each person
starts and ends their own shift from their phone) and the Timesheets page corrects.

## Goals

- For a chosen day, list every recorded shift with: person (name + role), checked-in time, checked-out time,
  hours, pay-so-far (+ the rate), and a status — **On shift / No check-out / Finished**.
- On **today**, a prominent **"On shift now"** strip of the people currently clocked in, with running hours; and
  the figures **auto-update** (poll) so a new check-in and the ticking hours appear without a reload.
- A **totals** line (people · shifts · hours · pay) and a **warning** that names any forgotten check-outs.
- **Day navigation**: previous / next day, "Back to today", and a date picker to jump; never into the future.
- **Works on phone as well as laptop**: the table reflows to one card per person on a narrow screen.

## Non-goals

- **No editing here.** Corrections (a forgotten check-out, a wrong time) are made on the Timesheets page, which
  this screen links to. This screen never writes `scans`.
- No month/range view (that is Timesheets/Reports), no per-person drill-down beyond the row, no export (yet).
- No "trading day" (05:00–02:00) grouping — see below; a shift belongs to its check-in calendar day, as in Hours.

## Anti-goals

- Pay figures that disagree with Timesheets for the same shift. The two screens must price a shift identically.
- A running total that silently includes a forgotten (open, past-day) shift as if it were real worked time.
- A "now" that comes from the client clock (a phone in another zone would show the wrong people/hours).

## The data rules (one shift at a time)

Every rule below reuses the existing `Scan` methods — `getMinutes(?$now)`, `getSalary(?$now)`,
`isUnaccountable($now)` — and the Athens clock (`HoursSupport::athens()`); nothing re-implements shift math.
A shift's **day** is its **check-in**'s Athens calendar day. `now` is one Athens instant built per request on the
server and sent to the client as `serverNow`; the client never computes "now" or "today" from its own clock.

For each scan on the selected day:
- **Finished** — closed (has a check-out). hours = `getMinutes()`, pay = `getSalary()` (the **snapshotted** rate on
  the scan, so it matches Timesheets). Shows the check-out time, "+1" appended when it fell past midnight.
- **On shift (running)** — open **and** the selected day is today. hours = check-in → `serverNow`, pay accrues to
  now; it appears in the "On shift now" strip. Check-out shows "—".
- **No check-out (missing)** — open **and** the selected day is in the past. Someone forgot to end the shift.
  hours and pay show "—", it counts **0** in the totals, and it is named in the warning banner. This is the same
  condition the Timesheets serializer flags `no_checkout`.

A person may have more than one shift in a day (a split shift); each is its own row, the sub-line reads "first
shift"/"second shift", and the rate line shows the person's day total ("€X today"). Rows sort running → missing →
finished, then by check-in time. "On shift now" is open scans checked in **today** (an open scan from a past day
is a forgotten check-out on that day, not someone still working — the data cannot tell the two apart, and the
forgotten-check-out reading is the safe one; the midnight-spanning live shift is the known, accepted edge).

Totals: **people** = distinct persons with a shift that day; **shifts** = row count; **hours**/**pay** = Σ over
rows (running shifts included and noted; missing shifts excluded). The header summary mirrors this, and on a past
day reads "N people · M shifts · hours · pay" (no "on shift now").

## Read API and payload

`GET /admin/api/attendance?day=YYYY-MM-DD`, built by `Api\Attendance\ListAttendance::payload(?string $day, ?$now)`
— the **one** builder the page props and every poll answer, exactly as the other sections do. A missing or
garbled `day`, or a future day, opens **today** (never 422). The payload carries: the resolved day (key, label,
`today`, and whether a previous/next day exists), `serverNow`, the "on shift now" list, the sorted rows (with the
presentational values the design computes — initials, chip, colours are the client's, but the numbers and the
status are the server's), the totals, and the forgotten-check-out list for the banner. One repository query
returns the day's scans (every scan whose check-in is on the day, in Athens) with the person joined; the roster of
who exists is not needed — only who has a scan that day appears.

## The page

- `/admin/attendance?day=YYYY-MM-DD` renders `bo_skeleton.twig` (`section: 'attendance'`, props =
  `ListAttendance::payload($day)`), the Vue section `frontend/src/admin/sections/attendance/`, action
  `Admin\Attendance`. Sidebar link «Ποιος δουλεύει» under Staff, before Timesheets (the design's order), with a
  badge counting people on shift now.
- Live: a composable owns a poll (~15 s) of `GET /admin/api/attendance?day=` for the **current** day only; a past
  day is static. The poll re-applies the whole answer; "now"/"today"/running-hours derive from the payload's
  `serverNow`, never the client clock (the same discipline as Timesheets/Print-queue). Pausing is not required.
- Mobile: the "On shift now" grid already reflows (auto-fill). The per-day **table reflows to one stacked card per
  person** under a phone breakpoint; the shell's existing responsive nav handles the sidebar.
- Read-only: the only actions are day navigation and a link to Staff / Timesheets. No row is editable.

## Permissions & deploy

- `migrations/add_api_permissions_for_attendance.php` (copy the Timesheets one): inserts `/admin/attendance` and
  `admin/api/attendance`, roleless on this install → **webmaster-only until the Staff matrix grants both**.
- No schema change (read-only over `scans`). `sync_po_strings.php` for the sidebar literal. Build the front end.

## Builder-check resolutions (settled calls)

- **Day stepping:** one **calendar** day at a time; previous is bounded by the **earliest scan day** (a new
  day-granular query, since `earliestScanMonth` is month-granular), next is bounded by today (no future). The date
  picker's `min` is the earliest scan day, `max` is today. An empty day in between is reachable and shows the
  "Nobody checked in" state — the arrows do not skip it.
- **Role:** the person's **current** role label via the same source Timesheets uses (`TimesheetSerializer::roleOf`
  / the user's roles), not the scan's snapshot (which can be null on old rows); a person with no role shows no
  sub-role.
- **Running shift math:** computed **server-side** per request from `serverNow` — minutes = `intdiv(serverNow −
  checkIn, 60)` (floored, as `getMinutes()` does), pay = minutes/60 × the scan's snapshotted rate, rounded with
  the same money rounding as the Hours/Timesheets screens. The poll re-applies the whole answer; the client does
  **not** tick between polls. A running shift whose own rate is 0/NULL shows its hours and **€0** (the rate
  sub-line `€0.00/h` says why) — no separate "no rate" state.
- **Doubtful closed rows:** a closed row the Timesheets serializer would flag `wrong` (inverted / ends in the
  future → `getMinutes()` is 0) or `no_rate` (rate 0/NULL → pay €0) shows as **Finished** with its true figure;
  the rate sub-line explains a €0, and the correction is made on Timesheets. **No fourth status or flag UI is
  added** — the approved three-chip design stands, the figures match Timesheets, and the only problem class this
  screen calls out on its own is the forgotten check-out (the banner), as designed.

## What's left to the builder

- The exact repository query for "scans checked in on an Athens day" (mirror `findUserScans`'s offset-carrying
  midnight binding; a shift's day is its check-in).
- The precise payload field names and the serializer that maps a `Scan` to a row (reuse the Timesheets
  serializer's building blocks where they fit, but this screen's three statuses and "pay so far" are its own).
- The Vue components (strip, table/cards, totals, banner, day bar with date picker) and the poll composable,
  mirroring the `reports`/`print-queue`/`timesheets` sections and the shared `admin/lib` (`urlState`, `api`,
  `errors`, `toast`) and `messages/el.js`; all copy Greek, `el-GR`/`Europe/Athens` formatting (the jsdom `en-GB`
  default is the test trap).
- The poll interval and the mobile breakpoint value (sensible defaults; ~15 s and the shell's existing breakpoint).
