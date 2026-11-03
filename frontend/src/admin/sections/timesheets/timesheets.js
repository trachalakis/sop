// Every figure and name the Timesheets page prints, in Greek, formatted here once. The locale is NAMED, never the
// runtime's: Vitest/jsdom (and some phones) default to en-GB, and a month printed «November» on a Greek screen is the
// trap this file exists to close. Instants are read in Europe/Athens (the server builds every "now" there and writes
// every timestamp with an offset); a calendar date ('YYYY-MM-DD') or month ('YYYY-MM') key is formatted in UTC at noon so
// no zone can move it.
import { initials as staffInitials } from '../staff/staff.js'

export { money } from '../reports/reports.js'

const LOCALE = 'el-GR'
const ZONE = 'Europe/Athens'

const clockFmt = new Intl.DateTimeFormat(LOCALE, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: ZONE })
const datePartsFmt = new Intl.DateTimeFormat(LOCALE, { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: ZONE })
const dayShortFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' })
const dayLongFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
const monthShortFmt = new Intl.DateTimeFormat(LOCALE, { month: 'short', timeZone: 'UTC' })
// `{month: 'long'}` alone is the genitive («Νοεμβρίου»); only month-with-year yields the nominative a heading wants.
const monthYearFmt = new Intl.DateTimeFormat(LOCALE, { month: 'long', year: 'numeric', timeZone: 'UTC' })

const pad = (n) => String(n).padStart(2, '0')
const noon = (key) => {
  const [y, m, d] = key.split('-').map(Number)
  return new Date(Date.UTC(y, m - 1, d || 15, 12))
}

export const initials = staffInitials

/** 187 minutes -> «3ω 07λ» (the Hours app's own form). */
export function duration(minutes) {
  const total = Math.max(0, Math.round(Number(minutes) || 0))
  return `${Math.floor(total / 60)}ω ${pad(total % 60)}λ`
}

/** «Πέμ 5 Νοε» for '2026-11-05'. */
export const dayLabel = (key) => dayShortFmt.format(noon(key))
/** «Πέμπτη 5 Νοεμβρίου» for '2026-11-05'. */
export const dayName = (key) => dayLongFmt.format(noon(key))
/** «Νοε» for '2026-11'. */
export const monthShort = (key) => monthShortFmt.format(noon(key))
/** «Νοέμβριος 2026» for '2026-11'. */
export const monthYearName = (key) => monthYearFmt.formatToParts(noon(key)).map((p) => p.value).join('')

/** «17:05» for an instant, on the Athens clock whatever the browser's own zone is. */
export const athensTime = (iso) => clockFmt.format(new Date(iso))

/** 'YYYY-MM-DD' of an instant on the Athens calendar: what tells a check-out on the next day (+1) from the same one. */
export function athensDate(iso) {
  const parts = datePartsFmt.formatToParts(new Date(iso))
  const get = (type) => parts.find((p) => p.type === type).value
  return `${get('year')}-${get('month')}-${get('day')}`
}

/** Whole minutes from a check-in to the SERVER's clock: a running shift is measured against `serverNow`, never the browser's. */
export function runningMinutes(inIso, serverNowIso) {
  return Math.max(0, Math.floor((Date.parse(serverNowIso) - Date.parse(inIso)) / 60000))
}

/** 'YYYY-MM' moved by whole months, across a year boundary. */
export function shiftMonth(key, delta) {
  const [y, m] = key.split('-').map(Number)
  const index = y * 12 + (m - 1) + delta
  return `${Math.floor(index / 12)}-${pad((index % 12) + 1)}`
}

/** The flags that mean a shift is wrong (red) and the ones that mean it is incomplete (amber). `no_checkout` and `no_rate` count nothing. */
export const BAD_FLAGS = ['over12', 'under1', 'wrong']
export const WARN_FLAGS = ['no_checkout', 'no_rate']

/** 'bad' when any shift is wrong, else 'warn' when any is incomplete, else ''. */
export function worstOf(shifts) {
  if (shifts.some((s) => BAD_FLAGS.includes(s.flag))) return 'bad'
  if (shifts.some((s) => WARN_FLAGS.includes(s.flag))) return 'warn'
  return ''
}

/** The i18n key suffix of a server flag: 'no_checkout' -> 'noCheckout'. */
export const flagKey = (flag) => flag.replace(/_(\w)/g, (_, c) => c.toUpperCase())
