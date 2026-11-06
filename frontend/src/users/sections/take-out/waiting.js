import { timeOf } from '../../lib/format.js'
import { plural, t } from '../../lib/i18n.js'

/** A take-away order waiting longer than this is flagged on its card (the design's threshold, T1/T2). */
export const LATE_AFTER_MINUTES = 20

/**
 * Whole minutes an order has waited: the payload's own `serverNow` minus its `createdAt`. Both are the server's
 * instants, so the figure is the same on a tablet whose clock is wrong, and it moves only when a payload arrives.
 */
export function waitingMinutes(serverNow, createdAt) {
  return Math.max(0, Math.floor((Date.parse(serverNow) - Date.parse(createdAt)) / 60000))
}

export const isLate = (serverNow, createdAt) => waitingMinutes(serverNow, createdAt) > LATE_AFTER_MINUTES

/** «ελήφθη 20:12 · πριν 38 λεπτά». */
export function dueText(serverNow, createdAt) {
  const minutes = waitingMinutes(serverNow, createdAt)
  const ago = minutes === 0 ? t('takeout.card.justNow') : plural('takeout.card.ago', minutes)
  return t('takeout.card.taken', { time: timeOf(createdAt), ago })
}
