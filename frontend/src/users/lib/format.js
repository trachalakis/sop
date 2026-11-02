// Every figure the Hours page prints, in Greek. Instants are formatted in Europe/Athens whatever the phone's own zone
// (the server builds every "now" there); a 'YYYY-MM' key is a calendar month and is formatted in UTC so no zone can
// move it. The month NAME goes through formatToParts: `{month: 'long'}` alone is the genitive («Νοεμβρίου»), and only
// month-with-year yields the nominative («Νοέμβριος») a heading wants.
const LOCALE = 'el-GR'
const ZONE = 'Europe/Athens'

const eur2 = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: 2 })
const eur0 = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: 'EUR', minimumFractionDigits: 0, maximumFractionDigits: 0 })
const monthParts = new Intl.DateTimeFormat(LOCALE, { month: 'long', year: 'numeric', timeZone: 'UTC' })
const clockFmt = new Intl.DateTimeFormat(LOCALE, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: ZONE })
const dayFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: 'numeric', timeZone: ZONE })
const dayMonthFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: 'numeric', month: 'short', timeZone: ZONE })
const dateKeyFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: 'numeric', timeZone: 'UTC' })
const dayMonthYearFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: ZONE })
const yearFmt = new Intl.DateTimeFormat(LOCALE, { year: 'numeric', timeZone: ZONE })
const longDayFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'long', day: 'numeric', month: 'long', timeZone: ZONE })

const pad = (n) => String(n).padStart(2, '0')

export const euros = (n) => eur2.format(n)
export const eurosWhole = (n) => eur0.format(n)

/** 187 minutes -> «3ω 07λ». */
export function duration(minutes) {
  const total = Math.max(0, Math.round(minutes))
  return `${Math.floor(total / 60)}ω ${pad(total % 60)}λ`
}

/** 7505 seconds -> «2:05:05», the ticking figure. */
export function clock(seconds) {
  const s = Math.max(0, Math.floor(seconds))
  return `${Math.floor(s / 3600)}:${pad(Math.floor((s % 3600) / 60))}:${pad(s % 60)}`
}

const at = (value) => (value instanceof Date ? value : new Date(value))

export const timeOf = (value) => clockFmt.format(at(value))
export const dayOf = (value) => dayFmt.format(at(value))
/** «Σάβ 31» for a calendar date 'YYYY-MM-DD' (the payload's own day key): formatted in UTC at noon so no zone can move it. */
export function dayOfDate(key) {
  const [y, m, d] = key.split('-').map(Number)
  return dateKeyFmt.format(new Date(Date.UTC(y, m - 1, d, 12)))
}
export const dayMonthOf = (value) => dayMonthFmt.format(at(value))
/**
 * «Δευ 30 Σεπ» for an instant in the same Athens year as `reference`, «Δευ 30 Σεπ 2024» for any other: a date a year
 * or more old must not read as the one this calendar has just had. `reference` is the server's now.
 */
export function dayMonthOfNear(value, reference) {
  return yearFmt.format(at(value)) === yearFmt.format(at(reference)) ? dayMonthFmt.format(at(value)) : dayMonthYearFmt.format(at(value))
}
export const longDayOf = (value) => longDayFmt.format(at(value))

/** «Νοέμβριος» for '2026-11'. */
export function monthName(key) {
  const [y, m] = key.split('-').map(Number)
  const parts = monthParts.formatToParts(new Date(Date.UTC(y, m - 1, 15, 12)))
  return parts.find((p) => p.type === 'month').value
}

/** The Athens wall-clock 'YYYY-MM' of an ISO string the server wrote with Athens's offset: its first seven characters. */
export const monthKeyOf = (iso) => iso.slice(0, 7)
export const yearOf = (iso) => iso.slice(0, 4)
