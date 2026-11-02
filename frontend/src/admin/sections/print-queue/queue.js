import { api } from '../../lib/api.js'
import { t, plural } from '../../lib/i18n.js'

/** `/admin/api/print-jobs`, spelled once (spec 2026-11-02-print-queue-page 1.9). */
export const BASE = '/admin/api/print-jobs'

/** The five chips, in the order the page lists them. The server answers an unknown one with the default. */
export const CHIPS = Object.freeze(['pending', 'failed', 'printed', 'cancelled', 'all'])
export const DEFAULT_CHIP = 'pending'

/** How often the page asks for the queue again (spec 1.4). */
export const POLL_MS = 5000

// Every write carries `?chip=`: each answers the refreshed LIST payload for the chip the page is on.
const at = (path, chip) => `${BASE}${path}?chip=${encodeURIComponent(chip)}`

export const listJobs = (chip) => api.get(`${BASE}?chip=${encodeURIComponent(chip)}`)
// A body, empty but present, so the request carries `Content-Type: application/json` like every other write.
export const retryJob = (id, chip) => api.post(at(`/${id}/retry`, chip), {})
export const cancelJob = (id, chip) => api.post(at(`/${id}/cancel`, chip), {})
export const retryAllFailed = (chip) => api.post(at('/retry-all', chip), {})
export const clearPrinted = (before, chip) => api.post(at('/clear-printed', chip), { before })

/**
 * The wall clock of a timestamp as the SERVER wrote it.
 *
 * Every timestamp in the payload is ISO 8601 with the Athens offset already applied, so `HH:MM` is read off the string
 * itself. `Date#getHours()` would answer in the BROWSER's zone, which is wrong for an owner reading the page abroad
 * and wrong in a test runner set to UTC.
 */
export function clock(iso) {
  const m = typeof iso === 'string' ? /^\d{4}-\d\d-\d\dT(\d\d:\d\d)/.exec(iso) : null

  return m ? m[1] : ''
}

/** `Σήμερα 21:47`, or `19/10 21:47` for any other day. "Today" is the SERVER's today, never the browser's. */
export function created(iso, serverNow) {
  const m = typeof iso === 'string' ? /^(\d{4})-(\d\d)-(\d\d)T(\d\d:\d\d)/.exec(iso) : null
  if (!m) return ''
  const sameDay = typeof serverNow === 'string' && serverNow.slice(0, 10) === iso.slice(0, 10)

  return sameDay ? `${t('printQueue.today')} ${m[4]}` : `${m[3]}/${m[2]} ${m[4]}`
}

/**
 * "πριν από 3 λεπτά", measured against `serverNow` and never against `Date.now()`: a browser whose clock is wrong
 * must not make a ticket from a minute ago look like one from last week. Empty when either end is unreadable, so a
 * missing date shows nothing rather than "NaN".
 */
export function relative(iso, serverNow) {
  const then = typeof iso === 'string' ? Date.parse(iso) : NaN
  const now = typeof serverNow === 'string' ? Date.parse(serverNow) : NaN
  if (Number.isNaN(then) || Number.isNaN(now)) return ''

  const minutes = Math.floor(Math.max(0, now - then) / 60000)
  if (minutes < 1) return t('printQueue.rel.now')
  if (minutes < 60) return plural('printQueue.rel.minutes', minutes)
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return plural('printQueue.rel.hours', hours)

  return plural('printQueue.rel.days', Math.floor(hours / 24))
}
