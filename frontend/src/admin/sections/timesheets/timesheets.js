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

// ---- the edit dialog's arithmetic ----
//
// Everything below works in WALL CLOCK: a date ('YYYY-MM-DD') and minutes since midnight, as a manager types them. The
// browser's zone is never consulted, because these are payroll timestamps and the server reads an offset-less datetime as
// Europe/Athens. The only instants touched are the payload's own (`athensTime`/`athensDate` read them on the Athens clock).

/** The longest span the server accepts (`TimesheetWriter::MAX_SPAN_SECONDS`), in minutes. */
export const MAX_SPAN_MINUTES = 16 * 60
export const LONG_MINUTES = 12 * 60
export const SHORT_MINUTES = 60
const NUDGE_MINUTES = 15
const DAY_MINUTES = 24 * 60

/** «17:05», «1705», «17.05», «905», «9» -> minutes since midnight; null for blank or anything else. */
export function parseClock(str) {
  const text = String(str ?? '').trim()
  if (!text) return null
  let h = null
  let m = null
  if (text.indexOf(':') > 0 || text.indexOf('.') > 0) {
    const parts = text.split(/[:.]/)
    h = parseInt(parts[0], 10)
    m = parseInt(parts[1], 10)
  } else {
    const digits = text.replace(/[^0-9]/g, '')
    if (digits.length === 4) { h = parseInt(digits.slice(0, 2), 10); m = parseInt(digits.slice(2), 10) } else if (digits.length === 3) { h = parseInt(digits.slice(0, 1), 10); m = parseInt(digits.slice(1), 10) } else if (digits.length > 0) { h = parseInt(digits, 10); m = 0 }
  }
  if (h === null || Number.isNaN(h) || Number.isNaN(m) || h < 0 || h > 23 || m < 0 || m > 59) return null
  return h * 60 + m
}

/** Minutes since midnight -> «17:05», wrapping round midnight. */
export const formatClock = (minutes) => `${pad(Math.floor(minutes / 60) % 24)}:${pad(((minutes % 60) + 60) % 60)}`

/** The field's text moved by 15 minutes, wrapping round midnight. An empty or unreadable field starts from the usual 17:00 (in) or 23:00 (out). */
export function nudgeClock(str, which, direction) {
  const current = parseClock(str)
  const start = current === null ? (which === 'in' ? 17 * 60 : 23 * 60) : current
  return formatClock((start + direction * NUDGE_MINUTES + DAY_MINUTES) % DAY_MINUTES)
}

/** True for a real calendar date written 'YYYY-MM-DD'. */
export function isDateKey(str) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(str ?? ''))
  if (!m) return false
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]))
  return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3]
}

/**
 * What an entry would count for, from the typed times. A GUIDE: the server is the authority. Out at or before the in is the
 * next day; a blank out is «no check-out» (counts nothing) unless the date is today ON THE SERVER'S CLOCK, when it is a
 * shift still running (measured to `serverNow`'s Athens wall time, never to the browser's).
 *
 * `rate` is what the server would price the entry at: the person's rate now for an add, the entry's own rate on an edit.
 */
export function previewEntry({ date, inStr, outStr, rate, serverNow }) {
  const inMin = parseClock(inStr)
  const blank = String(outStr ?? '').trim() === ''
  const outMin = blank ? null : parseClock(outStr)
  const inBad = inMin === null
  const outBad = !blank && outMin === null
  const bad = inBad || outBad
  const nextDay = !bad && !blank && outMin <= inMin
  const minutes = !bad && !blank ? (nextDay ? outMin + DAY_MINUTES : outMin) - inMin : null
  const today = !!serverNow && date === athensDate(serverNow)
  const onShift = !bad && blank && today
  const sofar = onShift ? Math.max(0, parseClock(athensTime(serverNow)) - inMin) : null
  const counted = minutes !== null ? minutes : sofar
  return {
    inBad,
    outBad,
    bad,
    blank,
    nextDay,
    minutes,
    onShift,
    noCheckout: !bad && blank && !today,
    tooLong: minutes !== null && minutes > MAX_SPAN_MINUTES,
    long: minutes !== null && minutes > LONG_MINUTES && minutes <= MAX_SPAN_MINUTES,
    short: minutes !== null && minutes < SHORT_MINUTES,
    counted,
    pay: counted === null ? null : (counted / 60) * (rate || 0),
  }
}

/**
 * The rate the SERVER will price an edited entry at: it keeps the one snapshotted on the row, so it is read back from the
 * entry's own figures (pay over hours, to the cent) and falls back to the rate now when there are none to read (an open
 * entry, or one that counts for nothing).
 */
export function entryRate(shift, rateNow) {
  if (shift && shift.minutes > 0 && shift.pay !== null && shift.pay !== undefined) return Math.round(((shift.pay * 60) / shift.minutes) * 100) / 100
  return rateNow || 0
}

/** The body of an add or an edit: the typed WALL time, 'YYYY-MM-DDTHH:MM:SS' with no offset (the server reads it in Athens). The out keeps the in's date, and the server rolls a past-midnight one. */
export function entryBody(date, inStr, outStr) {
  const at = (str) => `${date}T${formatClock(parseClock(str))}:00`
  return { checkIn: at(inStr), checkOut: String(outStr ?? '').trim() === '' ? null : at(outStr) }
}
