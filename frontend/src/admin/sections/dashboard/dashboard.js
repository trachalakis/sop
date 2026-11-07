// What the Dashboard prints, formatted once. Everything here is a pure function of payload values: nothing reads the
// clock (the page's "now" is the payload's `serverNow`/`dateLine`), and the locale is NAMED by the shared helpers
// (reports.js), never the runtime's, because Vitest/jsdom and some phones default to en-GB.
export { count, money, money0, percent } from '../reports/reports.js'
export { duration } from '../timesheets/timesheets.js'

export const BASE = '/admin/api/dashboard'
export const POLL_MS = 15_000

/** The plot's height in pixels; dashboard.css gives `.bo-db-bars` the same figure (the bars are scaled against it). */
export const PLOT_PX = 132

/** 7 -> "07", 12 -> "12": the axis label of an hour bucket. */
export const hourShort = (hour) => String(hour).padStart(2, '0')

/** 7 -> "07:00". */
export const hourLabel = (hour) => `${hourShort(hour)}:00`

/** A delta (percent, one decimal from the server) as the chip prints it: whole percent, "+12%" / "-3%" / "0%". */
export function deltaText(delta) {
  const whole = Math.round(Math.abs(Number(delta) || 0))
  if (whole === 0) return '0%'
  return `${delta < 0 ? '-' : '+'}${whole}%`
}

/** A chip is green unless the figure fell. */
export const deltaTone = (delta) => (Number(delta) < 0 ? 'down' : 'up')

/** Bar heights in pixels, scaled to the biggest bar; a bar is never thinner than 2px so a zero hour is still a mark. */
export function barPixels(bars, pixels = PLOT_PX) {
  const max = bars.reduce((n, b) => Math.max(n, Number(b.money) || 0), 0)
  return bars.map((b) => (max > 0 ? Math.max(2, Math.round(((Number(b.money) || 0) / max) * pixels)) : 2))
}
