import { t, plural } from '../../lib/i18n.js'
import { euros, timeOf } from '../../lib/format.js'

// Pure labels of the Orders app. Every relative time is measured between two payload timestamps (an event and the
// payload's `serverNow`), never against the device's clock; every clock time is formatted el-GR in Europe/Athens.

/** 1 → 'A' … 26 → 'Z'; anything else is the number itself (the server's `OrderData::familyLabel`). */
export function familyLabel(n) {
  return Number.isInteger(n) && n >= 1 && n <= 26 ? String.fromCharCode(64 + n) : String(n)
}

/** Whole minutes from `iso` to `serverNowIso`, floored; never negative (a clock a second ahead is "just now"). */
export function minutesBetween(iso, serverNowIso) {
  const ms = Date.parse(serverNowIso) - Date.parse(iso)
  return Number.isFinite(ms) && ms > 0 ? Math.floor(ms / 60000) : 0
}

function span(minutes) {
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  if (h === 0) return t('orders.time.minutes', { m })
  if (m === 0) return t('orders.time.hours', { h })
  return t('orders.time.hoursMinutes', { h, m })
}

/** «1ω 10λ» for 70 minutes, «45λ» for 45, «2ω» for 120. */
export function elapsedLabel(iso, serverNowIso) {
  return span(minutesBetween(iso, serverNowIso))
}

/** «μόλις τώρα» under a minute, «πριν 12 λεπτά» under an hour, «πριν 1ω 10λ» beyond. */
export function agoLabel(iso, serverNowIso) {
  const minutes = minutesBetween(iso, serverNowIso)
  if (minutes < 1) return t('orders.time.justNow')
  if (minutes < 60) return plural('orders.time.ago', minutes)
  return t('orders.time.agoLong', { elapsed: span(minutes) })
}

/** 'HH:MM' in Athens. */
export const timeLabel = (iso) => timeOf(iso)

/** Integer cents → «84,00 €». */
export const money = (cents) => euros((cents || 0) / 100)

/** paid as a whole percentage of total, 0–100. */
export function percent(part, total) {
  if (!total || total <= 0) return 0
  return Math.max(0, Math.min(100, Math.round((part / total) * 100)))
}

/** The design's family colours (A ink, B blue, C orange, …), by family number so a family keeps its colour. */
export const FAMILY_COLORS = Object.freeze(['#17191C', '#1F4E8C', '#C2641B', '#4A3478', '#0E7C7B', '#9C3D24', '#5B5E63'])
export const familyColor = (n) => FAMILY_COLORS[((Number(n) || 1) - 1) % FAMILY_COLORS.length]

/**
 * The site's name: the second half of the skeleton's «<page> | <site>» title (the props do not carry it). '' when the
 * title has no « | » or there is no document.
 */
export function siteNameOf(title = typeof document === 'undefined' ? '' : document.title) {
  const parts = String(title || '').split(' | ')
  return parts.length > 1 ? parts[parts.length - 1].trim() : ''
}
