// Pure time helpers for the Reservations screens. Nothing here reads a clock: every instant is one the server wrote
// (ISO 8601 with the Athens offset), and the axis is measured in MINUTES FROM 00:00 OF THE TRADING DAY'S DATE, so a
// booking at 00:30 on the next calendar date is minute 1470 and sits to the right of 23:30, where service puts it.
export const STEP = 15
export const MIN_DURATION = 30
/** Service ends at 02:00 on the calendar day after the trading day's date; ReservationWriter::SERVICE_ENDS_AT. */
export const SERVICE_END = 26 * 60

/** The three hour windows of the timeline. All-day runs to 02:00 so after-midnight bookings are visible. */
export const RANGES = {
  lunch: { from: 12 * 60, to: 18 * 60 },
  dinner: { from: 18 * 60, to: 24 * 60 },
  all: { from: 12 * 60, to: SERVICE_END },
}

const pad = (n) => String(n).padStart(2, '0')

/** A calendar key 'YYYY-MM-DD' as a day number; formatting and arithmetic happen on UTC so no zone can move a date. */
function dayNumber(key) {
  const [y, m, d] = key.split('-').map(Number)
  return Date.UTC(y, m - 1, d) / 86400000
}

export function addDays(key, n) {
  return new Date((dayNumber(key) + n) * 86400000).toISOString().slice(0, 10)
}

/**
 * Minutes from 00:00 of `baseKey` to the wall-clock of a payload instant. The server wrote the string in Athens, so its
 * own digits ARE the Athens wall clock; reading them avoids any dependence on the phone's zone.
 */
export function minutesOf(iso, baseKey) {
  const days = dayNumber(iso.slice(0, 10)) - dayNumber(baseKey)
  return days * 1440 + Number(iso.slice(11, 13)) * 60 + Number(iso.slice(14, 16))
}

/** The trading day (its date) an Athens instant belongs to: the day runs 05:00 to 05:00, so 01:10 is the night before. */
export function tradingDateOf(iso) {
  const date = iso.slice(0, 10)
  return Number(iso.slice(11, 13)) < 5 ? addDays(date, -1) : date
}

/** 'HH:MM' for an axis minute, wrapping at midnight (1470 -> 00:30). */
export function hm(minutes) {
  return `${pad(Math.floor(minutes / 60) % 24)}:${pad(((minutes % 60) + 60) % 60)}`
}

/** The offset-less Athens wall-clock string the write API accepts, for a minute on `baseKey`'s axis. */
export function isoAt(baseKey, minutes) {
  const day = addDays(baseKey, Math.floor(minutes / 1440))
  return `${day}T${hm(minutes)}`
}

/** 120 -> «2ω», 90 -> «1ω 30λ», 45 -> «45λ». */
export function durText(minutes) {
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  return `${h ? `${h}ω` : ''}${m ? `${h ? ' ' : ''}${m}λ` : ''}`
}

/**
 * The drag's hint of what the server will answer: snap to 15 minutes (a half-step rounds UP), cap so the booking ends by
 * 02:00 measured from its own start, and a 30 minute floor applied LAST, so it beats the cap. The server's clamp
 * (ReservationWriter::clampDuration) is the authority; this only draws the preview.
 */
export function clampDuration(requested, startMinute) {
  const snapped = Math.floor((Math.max(0, requested) + Math.floor(STEP / 2)) / STEP) * STEP
  const cap = Math.floor((SERVICE_END - startMinute) / STEP) * STEP
  return Math.max(MIN_DURATION, Math.min(snapped, cap))
}
