import { t } from '../../lib/i18n.js'
import { count, decimal, money, money0 } from '../reports/reports.js'

/**
 * Everything the Forecast page prints as a figure is formatted here. Pure: no clock, no network. Covers and item counts
 * are whole numbers on screen (ranges "low–high"), money is the admin's own formatting, kg one decimal, miss
 * percentages as the server gave them.
 */

export const BASE = '/admin/api/predict'
export const DAY = /^\d{4}-\d{2}-\d{2}$/

const finite = (n) => typeof n === 'number' && Number.isFinite(n)

/** A whole number ("1.234"), or "—" for nothing. */
export function whole(n) {
  return finite(n) ? count(n) : '—'
}

/** `{value, low, high}` → "low–high", whole numbers; "" when there is no range. */
export function rangeText(r, format = count) {
  if (!r || !finite(r.low) || !finite(r.high)) return ''
  return `${format(r.low)}–${format(r.high)}`
}

export const moneyRange = (r) => rangeText(r, money0)

/** kg with one decimal: 2.345 → "2,3 kg"; null → "". */
export function kg(n) {
  return finite(n) ? `${decimal(n, 1)} kg` : ''
}

/** A miss percentage as the server gave it (already ×100, one decimal): 14.3 → "14,3%"; null → "—". */
export function pct(n) {
  return finite(n) ? `${decimal(n, 1)}%` : '—'
}

/** How far a forecast missed the actual, relative to the actual (the model's own rule). null when it cannot say. */
export function missOf(forecast, actual) {
  if (!finite(forecast) || !finite(actual)) return null
  if (actual === 0) return forecast === 0 ? 0 : 100
  return Math.round((Math.abs(forecast - actual) / actual) * 1000) / 10
}

/** The trend ratio as a signed percentage: 1.08 → "+8%", 0.95 → "−5%", 1 → "0%". */
export function trendText(trend) {
  if (!finite(trend)) return ''
  const p = Math.round((trend - 1) * 100)
  if (p === 0) return '0%'
  return p > 0 ? `+${p}%` : `−${Math.abs(p)}%`
}

/** A weight in [0, 1] as a whole percentage: 0.2222 → "22%". */
export function weightPct(w) {
  return finite(w) ? `${Math.round(w * 100)}%` : ''
}

/** A covers adjustment, signed, whole: 3.4 → "+3", −2.6 → "−3". */
export function signedWhole(n) {
  if (!finite(n)) return ''
  const v = Math.round(n)
  if (v === 0) return '0'
  return v > 0 ? `+${count(v)}` : `−${count(-v)}`
}

/** The four KPI tiles of the day detail: forecast value + range, and on a past day the actual and the miss. */
export function kpiTiles(day) {
  const f = (day && day.forecast) || null
  const a = (day && day.actual) || null
  const tiles = [
    { key: 'covers', format: count, rangeFormat: (r) => rangeText(r) },
    { key: 'sales', format: money0, rangeFormat: moneyRange },
    { key: 'takeAway', format: money0, rangeFormat: moneyRange },
    { key: 'perCover', format: money, rangeFormat: (r) => rangeText(r, money) },
  ]
  return tiles.map(({ key, format, rangeFormat }) => {
    const r = f ? f[key] : null
    const actual = a && finite(a[key]) ? a[key] : null
    return {
      key,
      label: t(`predict.kpi.${key}`),
      value: r ? format(r.value) : '—',
      range: r ? rangeFormat(r) : '',
      actual: actual === null ? null : format(actual),
      miss: r && actual !== null ? pct(missOf(r.value, actual)) : null,
    }
  })
}

/** The sentence of the bookings line. */
export function bookingsLine(res) {
  if (!res) return ''
  const base = t('predict.how.bookings', { booked: whole(res.booked), usual: whole(res.usual) })
  return `${base} ${res.applied ? t('predict.how.applied', { n: signedWhole(res.adjustment) }) : t('predict.how.notApplied')}`
}

/** The settings in plain words. */
export function settingsLine(settings) {
  if (!settings) return ''
  const trend = settings.trendDays > 0 ? t('predict.how.trendDays', { n: settings.trendDays }) : t('predict.how.noTrend')
  const res = settings.reservationWeight > 0
    ? t('predict.how.bookingsWeight', { n: weightPct(settings.reservationWeight) })
    : t('predict.how.noBookings')
  return `${t('predict.how.weeks', { n: settings.weeks })} ${trend} ${res}`
}

/**
 * The printed ticket as lines: title, the date, then per section its items with a non-zero rounded count. A section
 * with no such item is left out. `kind`: title | sub | rule | heading | item {name, qty}.
 */
export function ticketLines(data) {
  const lines = [{ kind: 'title', text: t('predict.ticket.title') }]
  if (data && data.dateLabel) lines.push({ kind: 'sub', text: data.dateLabel })
  lines.push({ kind: 'rule' })
  const sections = (data && data.day && data.day.sections) || []
  for (const s of sections) {
    const items = (s.items || []).filter((i) => Math.round(i.count) > 0)
    if (!items.length) continue
    lines.push({ kind: 'heading', text: s.name })
    for (const i of items) lines.push({ kind: 'item', name: i.name, qty: `x${Math.round(i.count)}` })
  }
  return lines
}

/** Whether there is anything to print. */
export const printable = (data) => ticketLines(data).some((l) => l.kind === 'item')
