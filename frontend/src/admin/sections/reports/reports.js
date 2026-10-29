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
  const text = finite(n).toFixed(digits)
  // Same rule as money, money0 and percent: a sign belongs only to a figure that survives rounding.
  return (Number(text) === 0 ? text.replace('-', '') : text).replace('.', ',')
}

/**
 * A share of a whole that is never "0%" while it is not zero: whole percent, one decimal from 0,05% up to 0,5%, and
 * "<0,1%" below that (the hour chart's own `lessThan` marker), so the figure printed is never smaller than the true
 * one. A true zero, and anything not a positive number, is "0%".
 */
export function sharePercent(ratio) {
  const whole = percent(ratio)
  if (!(finite(ratio) > 0) || whole !== '0%') return whole
  const tenths = percent(ratio, 1)
  return tenths === '0,0%' ? t('reports.hours.lessThan', { value: '0,1%' }) : tenths
}

/** The same with its decimal always: "2,8%", and "<0,1%" for a positive share that one decimal would print as zero. */
export function sharePercent1(ratio) {
  const text = percent(ratio, 1)
  return finite(ratio) > 0 && text === '0,0%' ? t('reports.hours.lessThan', { value: '0,1%' }) : text
}

// Which way is good. A delta is a comparison, not a colour: more sales is good, more cancellations is not.
const BETTER = {
  sales: 'up',
  tableSales: 'up',
  tables: 'up',
  guestSales: 'up',
  guests: 'up',
  perTable: 'up',
  perGuest: 'up',
  cancelledAmount: 'down',
  cancelledCount: 'down',
}

// A figure that can be compared: present and finite. null is "nothing there", not zero.
const usable = (n) => n !== null && n !== undefined && Number.isFinite(Number(n))

// Past this the exact figure tells the owner nothing the cap does not, and the chip is narrow.
const CAP = 999

const noComparison = () => ({ text: t('reports.delta.none'), tone: 'neutral' })

/**
 * The change of `value` against `comparison`, as the chip's text and tone. `metric` is a key of the payload (`sales`,
 * `perTable`, `cancelledCount`...) and says which way is good; one this does not know, or none, throws, and it throws
 * before anything else is looked at. A custom range has no comparison and so returns early, which would let a typo
 * pass silently on every custom range and only fail on a week or a month: checked first, it fails on the first render
 * in any period.
 *
 * The answer is the no-comparison text, neutral, when `comparison` is null (the ordinary case for a custom range) or
 * not finite, when it is zero against something (no percentage expresses that), and when `value` itself is not
 * finite: a malformed payload is not a fall of 100%. The text is capped at ">+999%" / "<-999%"; the tone is not.
 */
export function delta(value, comparison, metric) {
  if (!Object.hasOwn(BETTER, metric)) throw new Error(`delta(): unknown metric "${metric}"`)
  if (!usable(comparison) || !usable(value)) return noComparison()
  const was = Number(comparison)
  const now = Number(value)
  if (was === 0 && now !== 0) return noComparison()

  const change = was === 0 ? 0 : ((now - was) / Math.abs(was)) * 100
  const rounded = Math.round(Math.abs(change)) * Math.sign(change)
  if (rounded === 0) return { text: '0%', tone: 'neutral' }

  const tone = (rounded > 0) === (BETTER[metric] === 'up') ? 'good' : 'bad'
  const size = Math.abs(rounded)
  const text = size > CAP ? (rounded > 0 ? '>+' : '<-') + CAP + '%' : (rounded > 0 ? '+' : '-') + size + '%'
  return { text, tone }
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
 * scale to that, not to the tallest bucket. A non-zero bucket is at least 2px, so a quiet hour is visible; an empty
 * one is 0px, a zero-height bar and not a gap (the spec's own words), because the grid is 24 hours wide and the
 * restaurant opens at 05:00, and a 2px stub across every closed hour would imply activity that did not happen.
 * `mid` is the middle tick.
 *
 * `heights[i]` is the height of the fill only, not of the button: each bar is a <button> that must be hovered,
 * clicked, focused and arrowed across all 24 hours, and a 0px button can be none of those. The button spans the full
 * column and the fill sits inside it.
 */
export function barHeights(buckets, pixels) {
  const values = (buckets || []).map((b) => finite(b))
  const max = Math.max(0, ...values)
  const step = axisStep(max)
  const top = Math.max(step, Math.ceil(max / step) * step)
  return {
    // A negative is not > 0, so it takes the zero branch: no clamp is needed, and none should be added back.
    heights: values.map((v) => (v > 0 ? Math.max(2, Math.round((v / top) * pixels)) : 0)),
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
 * An AVERAGE duration in minutes: rounded to the nearest minute, then written as `elapsedText` writes it. (An elapsed
 * time is floored, because it is how long something has been; an average is a statistic and rounds.) A measured figure
 * that rounds to nothing is "<1 λ", never "0 λ". 0 itself (and anything not a positive number) is "0 λ": "no
 * measurement" is the caller's to say.
 */
export function averageMinutes(minutes) {
  const value = finite(minutes)
  const rounded = Math.round(value)
  if (value > 0 && rounded < 1) return t('reports.hours.lessThan', { value: t('reports.elapsed.minutes', { m: 1 }) })
  return elapsedText(rounded)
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
