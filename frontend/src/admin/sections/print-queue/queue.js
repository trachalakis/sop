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
// `print-again` takes NO target: it reprints on the job's own printer and the server refuses if that one is parked or
// gone. `move` is the verb with a target, and it carries the printer's ID (the job holds a NAME).
export const moveJob = (id, printer, chip) => api.post(at(`/${id}/move`, chip), { printer })
export const printJobAgain = (id, chip) => api.post(at(`/${id}/print-again`, chip), {})
/** One job WITH its xml and `lastAttemptedAt`, for ANY id and age: what the drawer opens on, and what a pasted `?job=` link needs. */
export const getJob = (id) => api.get(`${BASE}/${id}`)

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

/**
 * The drawer's history, DERIVED from the columns (spec 1.8): there is no event table, so it can only say what the row
 * still records. Of the attempts only the LAST time exists (`lastAttemptedAt`), and the line says so rather than
 * pretending to a log. Each entry is `{key, at, text, tone}`; `at` is `—` where the row holds no time.
 *
 * A job the owner cancelled that the device then printed anyway (`Sdp` marks `completed` on a late success and keeps
 * `cancelled_at`) shows BOTH lines, the cancellation and the print: that pair is the diagnosis, not a contradiction.
 * The print has no time of its own (nothing stamps one), so its `at` is `—` and never a guessed one.
 */
export function history(job, serverNow) {
  const when = (iso) => created(iso, serverNow) || '\u2014'
  const out = [
    { key: 'created', at: when(job.createdAt), tone: 'default', text: job.createdBy ? t('printQueue.drawer.history.created', { by: job.createdBy }) : t('printQueue.drawer.history.createdAnon') },
  ]
  if (job.attempts > 0) {
    out.push({ key: 'attempt', at: when(job.lastAttemptedAt), tone: 'default', text: t('printQueue.drawer.history.attempt', { n: job.attempts }) })
  }
  if (job.failedAt || job.status === 'failed') {
    out.push({ key: 'failed', at: when(job.failedAt), tone: 'bad', text: job.error ? t('printQueue.drawer.history.failedWith', { error: job.error }) : t('printQueue.drawer.history.failed') })
  }
  if (job.cancelledAt || job.status === 'cancelled') {
    out.push({ key: 'cancelled', at: when(job.cancelledAt), tone: 'muted', text: job.cancelledBy ? t('printQueue.drawer.history.cancelled', { by: job.cancelledBy }) : t('printQueue.drawer.history.cancelledAnon') })
  }
  if (job.status === 'completed' && job.cancelledAt) {
    out.push({ key: 'printedAnyway', at: '\u2014', tone: 'good', text: t('printQueue.drawer.history.printedAnyway') })
  }

  return out
}
