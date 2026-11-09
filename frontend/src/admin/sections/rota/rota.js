// The Rota's pure logic: geometry, lane stacking, resize snapping, cost and warnings. No DOM, no Vue, no clock.
//
// Everything is measured in MINUTES FROM THE ROTA DAY'S ATHENS MIDNIGHT (the payload's own `window` unit): 17:00 is
// 1020 and 01:00 the next morning is 1500. A shift is `{in, out}` in those minutes (`minuteShifts()` makes them from the
// payload). Money and "paid once" follow `Serializers\RotaSerializer` exactly: a person's overlapping shifts are paid as
// the merged union of their time, never twice. Nothing here reads the browser's clock or zone: instants are placed on
// the Athens calendar by name (Intl with `timeZone`), so a manager's phone in another zone cannot move a block.

export const GRID = 15 // drag and edit steps, minutes
export const MIN_SHIFT = 60 // the server refuses less than an hour
export const MAX_SHIFT = 14 * 60 // and more than fourteen
export const SEED_LENGTH = 300 // click on an empty row: a five-hour shift
export const MIN_BLOCK_PX = 24 // a block never draws narrower than this
export const DAY_MINUTES = 1440
export const DEFAULT_WINDOW = { startMinute: 720, endMinute: 1500 }
export const DAY = /^\d{4}-\d{2}-\d{2}$/
export const BASE = '/admin/api/rota'

/** The range tabs. The split is 18:00; lunch starts and dinner ends wherever the (possibly widened) window does. */
export const RANGES = ['all', 'lunch', 'dinner']
const SPLIT = 1080

export function rangeWindow(range, window) {
  const w = window || DEFAULT_WINDOW
  if (range === 'lunch') return { startMinute: w.startMinute, endMinute: SPLIT }
  if (range === 'dinner') return { startMinute: SPLIT, endMinute: w.endMinute }
  return { startMinute: w.startMinute, endMinute: w.endMinute }
}

const pad = (n) => String(n).padStart(2, '0')

/** An end at or before its start is the next morning (the ONE spelling of the rule; the components import it) (the server rolls it once, the editor shows it the same way). */
export const endOf = (inM, outM) => (outM <= inM ? outM + DAY_MINUTES : outM)

/** `{leftPct, widthPct}` of a shift's block within `window`, clipped to it. `trackPx` (0 = unknown) enforces a minimum width. */
export function blockGeometry(shift, window, trackPx = 0) {
  const len = window.endMinute - window.startMinute
  const from = Math.max(shift.in, window.startMinute)
  const to = Math.min(shift.out, window.endMinute)
  if (len <= 0 || to <= from) return { leftPct: 0, widthPct: 0 }
  const leftPct = ((from - window.startMinute) / len) * 100
  let widthPct = ((to - from) / len) * 100
  if (trackPx > 0) widthPct = Math.min(Math.max(widthPct, (MIN_BLOCK_PX / trackPx) * 100), 100 - leftPct)
  return { leftPct, widthPct }
}

/**
 * The lane (row inside a role row) of each shift so overlapping blocks stack instead of covering each other. Aligned
 * with the INPUT order; first-fit by start time, and back-to-back shifts (one ends where the next starts) share a lane.
 */
export function stackLanes(shifts) {
  const order = shifts.map((_, i) => i).sort((a, b) => shifts[a].in - shifts[b].in || shifts[a].out - shifts[b].out || a - b)
  const ends = []
  const lanes = new Array(shifts.length)
  for (const i of order) {
    let lane = 0
    while (ends[lane] !== undefined && ends[lane] > shifts[i].in) lane++
    ends[lane] = shifts[i].out
    lanes[i] = lane
  }
  return lanes
}

/** The end a drag lands on: the 15-minute grid (half rounds up), at least an hour after the start, no later than the window's end. */
export function snapResize(endMinute, startMinute, windowEndMinute) {
  const snapped = Math.round(endMinute / GRID) * GRID
  return Math.max(startMinute + MIN_SHIFT, Math.min(windowEndMinute, snapped))
}

/** What a click on an empty stretch of a role row opens: five hours from the click, capped at the window's end, never under an hour. */
export function seedShift(roleId, clickMinute, windowEndMinute) {
  const start = Math.min(clickMinute, windowEndMinute - MIN_SHIFT)
  return { roleId, in: start, out: Math.min(windowEndMinute, start + SEED_LENGTH) }
}

/** Minutes covered by a set of `{in, out}` spans, overlaps counted once (sort, then merge): the server's `unionSeconds`. */
export function unionMinutes(shifts) {
  const spans = shifts.filter((x) => x.out > x.in).map((x) => [x.in, x.out]).sort((a, b) => a[0] - b[0] || a[1] - b[1])
  let total = 0
  let curStart = null
  let curEnd = null
  for (const [from, to] of spans) {
    if (curEnd === null || from > curEnd) {
      if (curEnd !== null) total += curEnd - curStart
      curStart = from
      curEnd = to
    } else {
      curEnd = Math.max(curEnd, to)
    }
  }
  return curEnd === null ? total : total + (curEnd - curStart)
}

/**
 * What this shift adds to a person's pay: its minutes NOT already covered by their other shifts, at their rate. A null
 * rate costs nothing and says so (`noRate`).
 */
export function shiftCost(shift, personRate, personOtherShifts = []) {
  const span = { in: shift.in, out: endOf(shift.in, shift.out) }
  const others = personOtherShifts.map((x) => ({ in: x.in, out: endOf(x.in, x.out) }))
  const paidMinutes = Math.max(0, unionMinutes([...others, span]) - unionMinutes(others))
  if (personRate === null || personRate === undefined) return { paidMinutes, cost: 0, noRate: true }
  return { paidMinutes, cost: Math.round((paidMinutes / 60) * personRate * 100) / 100, noRate: false }
}

/**
 * The editor's warnings, as keys the copy block words. Never blocks a save (the server's own hard limits are the only
 * refusals). `unusual_role` fires only for a person who HAS roles and none of them is the one assigned; an open shift
 * (`person` null) has nobody to warn about. `others` are the person's other shifts that day. `roleLabel` is accepted so
 * call sites can pass what they will word the warning with; the keys do not depend on it.
 */
export function warningsFor(draft, person, roleLabel, others = []) {
  void roleLabel
  const out = []
  const span = { in: draft.in, out: endOf(draft.in, draft.out) }
  const minutes = span.out - span.in
  if (minutes < MIN_SHIFT) out.push('under_1h')
  if (minutes > MAX_SHIFT) out.push('over_14h')
  if (person) {
    const roles = Array.isArray(person.roleIds) ? person.roleIds : []
    if (roles.length > 0 && !roles.includes(draft.roleId)) out.push('unusual_role')
    if (others.some((x) => span.in < endOf(x.in, x.out) && x.in < span.out)) out.push('double_booked')
  }
  return out
}

// ---- clock minutes and calendar days (no Date objects, so no clock and no zone) ----------------------------------

/** 1020 -> '17:00', 1500 -> '01:00'. */
export const hm = (minute) => {
  const m = ((Math.round(minute) % DAY_MINUTES) + DAY_MINUTES) % DAY_MINUTES
  return `${pad(Math.floor(m / 60))}:${pad(m % 60)}`
}

/** '17:30' -> 1050; null for anything that is not a time of day. */
export function parseHm(text) {
  const m = /^(\d{1,2}):(\d{2})$/.exec(String(text ?? '').trim())
  if (!m) return null
  const h = Number(m[1])
  const min = Number(m[2])
  return h > 23 || min > 59 ? null : h * 60 + min
}

const daysFromCivil = (y, m, d) => Math.floor(Date.UTC(y, m - 1, d) / 86400000)

function civilFromDays(z) {
  // Howard Hinnant's algorithm: days since 1970-01-01 -> proleptic Gregorian y-m-d.
  z += 719468
  const era = Math.floor(z / 146097)
  const doe = z - era * 146097
  const yoe = Math.floor((doe - Math.floor(doe / 1460) + Math.floor(doe / 36524) - Math.floor(doe / 146096)) / 365)
  const doy = doe - (365 * yoe + Math.floor(yoe / 4) - Math.floor(yoe / 100))
  const mp = Math.floor((5 * doy + 2) / 153)
  const d = doy - Math.floor((153 * mp + 2) / 5) + 1
  const m = mp < 10 ? mp + 3 : mp - 9
  return [yoe + era * 400 + (m <= 2 ? 1 : 0), m, d]
}

const parseKey = (key) => key.split('-').map(Number)

/** 'YYYY-MM-DD' moved by whole days. */
export function shiftDay(key, delta) {
  const [y, m, d] = parseKey(key)
  const [ny, nm, nd] = civilFromDays(daysFromCivil(y, m, d) + delta)
  return `${String(ny).padStart(4, '0')}-${pad(nm)}-${pad(nd)}`
}

/** 0 = Sunday ... 6 = Saturday, of a calendar day. */
export function weekdayIndex(key) {
  const [y, m, d] = parseKey(key)
  return (((daysFromCivil(y, m, d) + 4) % 7) + 7) % 7 // 1970-01-01 was a Thursday
}

/** The Athens wall-clock string the write API takes: `YYYY-MM-DDTHH:MM`, the day rolled for minutes past midnight. */
export function wallTime(key, minute) {
  const days = Math.floor(minute / DAY_MINUTES)
  return `${shiftDay(key, days)}T${hm(minute)}`
}

const ATHENS = 'Europe/Athens'
const offsetFmt = new Intl.DateTimeFormat('en-US', { timeZone: ATHENS, timeZoneName: 'shortOffset' })
const datePartsFmt = new Intl.DateTimeFormat('en-GB', { timeZone: ATHENS, year: 'numeric', month: '2-digit', day: '2-digit' })

/** Athens' offset from UTC at an instant, in minutes (+120 / +180). */
function offsetMinutes(ts) {
  const part = offsetFmt.formatToParts(ts).find((p) => p.type === 'timeZoneName')
  const m = part && /GMT([+-])(\d{1,2})(?::(\d{2}))?/.exec(part.value)
  if (!m) return 0
  return (m[1] === '-' ? -1 : 1) * (Number(m[2]) * 60 + Number(m[3] || 0))
}

/** The instant (ms) of a rota day's Athens midnight. The offset is read half a day earlier, which is on the same side of any 03:00/04:00 clock change. */
function midnightMs(key) {
  const [y, m, d] = parseKey(key)
  const utc = Date.UTC(y, m - 1, d)
  return utc - offsetMinutes(utc - 12 * 3600000) * 60000
}

/** Real minutes from the rota day's Athens midnight to an ISO instant (floored), whatever offset the string is written in. */
export function dayMinutes(iso, key) {
  return Math.floor((Date.parse(iso) - midnightMs(key)) / 60000)
}

/** 'YYYY-MM-DD' of the server's own now on the Athens calendar: what "today" is, with no client clock. */
export function serverToday(serverNowIso) {
  const parts = datePartsFmt.formatToParts(Date.parse(serverNowIso))
  const get = (type) => parts.find((p) => p.type === type).value
  return `${get('year')}-${get('month')}-${get('day')}`
}

/** The payload's shifts in minutes: `{id, userId, roleId, in, out}`. */
export function minuteShifts(shifts, key) {
  return (shifts || []).map((x) => ({
    id: x.id,
    userId: x.userId,
    roleId: x.roleId,
    in: dayMinutes(x.startAt, key),
    out: dayMinutes(x.endAt, key),
  }))
}
