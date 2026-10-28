import { t } from '../../lib/i18n.js'

// Everything the Reports screen prints as a figure is formatted here, once, so the euro sign, the decimal comma and
// the colour of a delta are decided in one place. (The money helpers in recipes.js and menus.js write prices with no
// thousands separator, which a month of sales needs; they are left as they are.)

const finite = (n) => {
  const value = Number(n)
  return Number.isFinite(value) ? value : 0
}

/** "1234567" -> "1.234.567". */
const group = (digits) => digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.')

const signed = (negative, text) => (negative ? '-' : '') + text

/** €1.234,50 — the euro before the number, a comma for the decimals, a dot between thousands. Zero is "€0,00". */
export function money(n) {
  const value = finite(n)
  const [whole, cents] = Math.abs(value).toFixed(2).split('.')
  // "-0,00" is not a figure: a sign belongs only to an amount that survives rounding.
  return signed(value < 0 && (whole !== '0' || cents !== '00'), '€' + group(whole) + ',' + cents)
}

/** €1.235 — whole euros, half away from zero. */
export function money0(n) {
  const value = finite(n)
  const whole = Math.round(Math.abs(value))
  return signed(value < 0 && whole !== 0, '€' + group(String(whole)))
}

/** A ratio as a Greek percentage: 0.123 -> "12%", (0.1234, 1) -> "12,3%". */
export function percent(ratio, digits = 0) {
  const value = finite(ratio) * 100
  const text = Math.abs(value).toFixed(digits)
  return signed(value < 0 && Number(text) !== 0, text.replace('.', ',') + '%')
}

/** A whole number with a dot between thousands: 3001 -> "3.001". */
export function count(n) {
  const value = Math.round(finite(n))
  return signed(value < 0, group(String(Math.abs(value))))
}

/** A fixed number of decimals with a comma: (2.6) -> "2,6". */
export function decimal(n, digits = 1) {
  return finite(n).toFixed(digits).replace('.', ',')
}

// Which way is good. A delta is a comparison, not a colour: more sales is good, more cancellations is not.
const BETTER = {
  sales: 'up',
  tableSales: 'up',
  tables: 'up',
  guestSales: 'up',
  guests: 'up',
  avgPerTable: 'up',
  perGuest: 'up',
  cancelledAmount: 'down',
  cancelledCount: 'down',
}

const noComparison = () => ({ text: t('reports.delta.none'), tone: 'neutral' })

/**
 * The change of `value` against `comparison`, as the chip's text and tone. `comparison` is null when there is
 * nothing to compare with (the ordinary case for a custom range) and the answer is then the no-comparison text,
 * never NaN or +∞; so is a comparison of zero against something, which no percentage can express. A metric this
 * does not know is shown but never coloured.
 */
export function delta(value, comparison, metric) {
  if (comparison === null || comparison === undefined || !Number.isFinite(Number(comparison))) return noComparison()
  const was = Number(comparison)
  const now = finite(value)
  if (was === 0 && now !== 0) return noComparison()

  const change = was === 0 ? 0 : ((now - was) / Math.abs(was)) * 100
  const rounded = Math.round(Math.abs(change)) * Math.sign(change)
  if (rounded === 0) return { text: '0%', tone: 'neutral' }

  const better = BETTER[metric]
  const tone = better === undefined ? 'neutral' : (rounded > 0) === (better === 'up') ? 'good' : 'bad'
  return { text: (rounded > 0 ? '+' : '-') + Math.abs(rounded) + '%', tone }
}

/** The y-axis step for a tallest bar of `max`: the design's ladder, 100 / 200 / 500 / 1000. */
export function axisStep(max) {
  const value = finite(max)
  if (value > 2000) return 1000
  if (value > 800) return 500
  if (value > 400) return 200
  return 100
}

/** An axis tick: 500, 1K, 1,5K. */
export function axisLabel(n) {
  const value = finite(n)
  return value >= 1000 ? String(value / 1000).replace('.', ',') + 'K' : String(value)
}

/**
 * Pixel heights for a row of bars. The axis tops out at the tallest bucket rounded up to the step, and the bars
 * scale to that, not to the tallest bucket. Every bar is at least 2px, so a quiet hour is visible and an empty one
 * is a sliver rather than a gap. `mid` is the middle tick.
 */
export function barHeights(buckets, pixels) {
  const values = (buckets || []).map((b) => finite(b))
  const max = Math.max(0, ...values)
  const step = axisStep(max)
  const top = Math.max(step, Math.ceil(max / step) * step)
  return {
    heights: values.map((v) => Math.max(2, Math.round((v / top) * pixels))),
    top,
    mid: top / 2,
  }
}

/** A bar's CSS width as a share of `whole`: "33%". Nothing to divide by is "0%", and the bar never leaves its track. */
export function shareWidth(part, whole) {
  const p = finite(part)
  const w = finite(whole)
  if (w <= 0 || p <= 0) return '0%'
  return Math.min(100, Math.round((p / w) * 100)) + '%'
}

/** The period's own label, and from when it is measured if the range reaches before the format cutoff. */
export function periodLabel(period) {
  if (!period) return ''
  const label = period.label || ''
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(period.truncatedAt || '')
  if (!match) return label
  return t('reports.period.truncated', { label, date: `${match[3]}/${match[2]}/${match[1]}` })
}

/** How long a table has been open: 34 λ, 1ω 05λ, or, for an order left open since May, 159 ημ. 17ω. */
export function elapsedText(minutes) {
  const total = Math.max(0, Math.floor(finite(minutes)))
  if (total < 60) return t('reports.elapsed.minutes', { m: total })
  if (total < 1440) return t('reports.elapsed.hours', { h: Math.floor(total / 60), m: String(total % 60).padStart(2, '0') })
  return t('reports.elapsed.days', { d: Math.floor(total / 1440), h: Math.floor((total % 1440) / 60) })
}

/**
 * Who a row belongs to. The API sends `null` when nobody keyed the order and `''` when the `users` row is gone
 * (the id is in the payload where there is one, and the CSV writes it the same way): two different things.
 */
export function waiterName(name, id) {
  if (name === null || name === undefined) return t('reports.waiter.nobody')
  if (name !== '') return name
  return id === null || id === undefined ? t('reports.waiter.deleted') : '#' + id
}
