// What the Who's working page prints, formatted once. The locale and the zone are NAMED (in `timesheets.js`), never the
// runtime's: Vitest/jsdom and some phones default to en-GB, and a manager's phone may sit in another timezone. Nothing
// here reads the clock: every figure and every "now" comes off the payload (`serverNow`, `minutes`).
export { duration, money, athensTime } from '../timesheets/timesheets.js'

export const POLL_MS = 15_000
export const BASE = '/admin/api/attendance'

/** A well-formed `YYYY-MM-DD` (whether it is a real day is the server's to say: it opens today on one it cannot use). */
export const DAY = /^\d{4}-\d{2}-\d{2}$/

/** 'YYYY-MM-DD' moved by whole days. Pure calendar arithmetic at UTC noon, so no zone and no clock can move it. */
export function shiftDay(key, delta) {
  const [y, m, d] = key.split('-').map(Number)
  const moved = new Date(Date.UTC(y, m - 1, d + delta, 12))
  return moved.toISOString().slice(0, 10)
}
