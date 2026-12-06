# Attendance page: flag unusual shifts — design

**Date:** 2026-12-06
**Scope:** surface "unusual shift" flags on the Attendance page, the same way the Timesheets page does, plus a
new per-person "more than one shift that day" flag.

## Intent & decisions

- The owner wants Attendance to **notify when a shift is unusual**, like Timesheets — e.g. a shift over 12 h, a
  shift of only a few minutes, or a person with **multiple entries that day**.
- **Reuse the Timesheets rule** (`TimesheetSerializer::flagOf`, the single owner of the flag decision): the same
  thresholds (`OVER_MINUTES = 720` → `over12`, `UNDER_MINUTES = 60` → `under1`) and the same `wrong`
  (inverted/future) and `no_rate` flags. These are **per shift**, exactly as Timesheets computes them (my call —
  "the same as Timesheets"; not a day-total). No new thresholds, no second copy of the rule.
- `no_checkout` is **not** added as a row flag here: the Attendance page already surfaces an open past-day shift
  as the `no_checkout` **status** (€0, named in the banner). A shift that is **on now** is never flagged (its
  `flagOf` is null), consistent with Timesheets.
- **New flag `multiple`**: every row of a person who has **≥ 2 shifts on the viewed day** is flagged `multiple`.
  The per-person day count is already computed in `AttendanceSerializer` (`$perPerson[$id]`, used for `sub`), so
  this is free. `multiple` is **orthogonal** to the shift's own flag — a row can be both `over12` and `multiple`
  — so a row carries a **list** of flags, not one.
- Flags are a **notice, not a block**: nothing about editing/deleting or the figures changes.

## Backend (`AttendanceSerializer`)

- Each shift row gains `flags: string[]`:
  - the shift's own flag from `TimesheetSerializer::flagOf($scan, $now)` **when it is one of**
    `over12 | under1 | wrong | no_rate` (drop `no_checkout` and null), then
  - `multiple` when `$perPerson[$id] >= 2`.
  Order: the shift flag first (if any), then `multiple`. Keep every existing field unchanged.
- Add a day-level **count of flagged rows** to the payload (a row is flagged when `flags` is non-empty) — e.g.
  `summary.flagged` / a `flaggedCount` — so the page can show a "needs a look" note like Timesheets' KPI. (One
  count; the per-flag breakdown is derivable on the client from the rows if wanted.)
- `TimesheetSerializer` is **not changed** (it is the rule's owner; Attendance only calls `flagOf`). The
  `multiple` string is Attendance's own (Timesheets has no such flag).

## Front end (`frontend/src/admin/sections/attendance/`)

- `DayTable.vue`: render a **flag chip per entry in `row.flags`** (amber/warn tone, like Timesheets' flag chips),
  with copy per flag. Reuse the Timesheets wording for `over12/under1/wrong/no_rate` (the `timesheets.flag.*`
  keys, already reused cross-section by the attendance `EditDialog`), and add a new key for `multiple`
  (e.g. «Πολλαπλές βάρδιες»). A clean row shows no chip.
- Surface the day's flagged count where the page already shows day context (the banner / summary area) — a short
  note like Timesheets' "needs a look", only when `> 0`. Keep it a notice; it does not change the totals or the
  `no_checkout` banner.
- **No client clock** — the flags come from the payload; the structural `clock.test.js` glob must stay green
  (no `Date` in whatever renders them).
- No new permission, no route, no migration (read-payload shape change only). The poll already re-reads, so flags
  refresh with the day.

## Tests

- Backend: `flagOf` reuse — a row > 12 h carries `over12`, a row < 1 h carries `under1`, an inverted/future row
  `wrong`, a zero/NULL-rate real span `no_rate`; an on-now shift carries **no** flag; an open past-day row is a
  `no_checkout` status and gets **no** row flag; two shifts for one person both carry `multiple` (and a row can
  carry `over12` **and** `multiple`); the day's flagged count matches the non-empty-`flags` rows.
- Front end: `DayTable` renders one chip per flag with the right copy; a clean row has none; the flagged-count
  note shows only when `> 0`; `clock.test.js` green over any new source.
- Full `ddev exec vendor/bin/phpunit` + `cd frontend && npx vitest run` + `npm run build` green.

## Non-goals

- No change to Timesheets, to the flag thresholds/rule, to the figures, or to the `no_checkout` status/banner.
  No day-total 12 h aggregate (per-shift, like Timesheets) — `multiple` is the "several shifts" signal instead.
