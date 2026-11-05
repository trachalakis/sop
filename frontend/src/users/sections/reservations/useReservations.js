import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useUrlState } from '../../lib/urlState.js'
import { timeOf } from '../../lib/format.js'
import { addDays, durText } from './time.js'

const BASE = '/reservations-app/api'
const DATE_KEY = /^\d{4}-\d{2}-\d{2}$/
/** How often the day is re-read, so the now line moves and new bookings appear without a reload. */
export const POLL_MS = 30000

/**
 * State, the poll and the writes of the Reservations app. `props` is `GET /reservations-app/api/data`'s own payload
 * (the page embeds it), so first paint and the first read cannot disagree.
 *
 * **The clock is the server's.** Nothing here asks the browser what time or day it is: `serverNow` is the payload's and
 * moves only when a payload arrives (the poll, a write, or a day change), and "today" is a request WITHOUT `?date=`,
 * so the server decides which trading day that is, rollover included. A phone or tablet clock is the thing a
 * restaurant gets wrong.
 *
 * **Every answer is applied wholesale.** Each write answers the refreshed payload for the booking's own trading day
 * (with `overlap` flags and the server's duration clamp), and that is what is drawn; nothing is patched locally. A
 * token makes the newest read or answer win, so a slow poll that lands after a write cannot put old figures back.
 */
export function useReservations(props) {
  const payload = ref(pick(props))
  const { date: dateParam } = useUrlState(['date'])
  if (dateParam.value !== null && !DATE_KEY.test(dateParam.value)) dateParam.value = null

  const date = computed(() => payload.value.date)
  const serverNow = computed(() => payload.value.serverNow)
  const tables = computed(() => payload.value.tables)
  const reservations = computed(() => payload.value.reservations)

  const toast = ref(null)
  let toastTimer = null
  function showToast(text, tone = 'ok', ms = 5000) {
    toast.value = { text, tone }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => { toast.value = null }, ms)
  }

  const writes = ref(0)
  const busy = computed(() => writes.value > 0)
  /** The newest read or applied answer; an older answer arriving late is dropped. */
  let token = 0

  function pick(source) {
    return {
      date: source.date,
      serverNow: source.serverNow,
      window: source.window,
      tables: source.tables || [],
      reservations: source.reservations || [],
    }
  }

  /**
   * Take an answer as the truth. A read keeps `?date=` as asked (null stays null, so "today" keeps following the
   * server) unless the server opened another day than the one asked for; a write follows the booking to its day.
   */
  function apply(answer, { write = false } = {}) {
    token++
    const shown = payload.value.date
    payload.value = pick(answer)
    if (dateParam.value !== null || (write && answer.date !== shown)) dateParam.value = answer.date
  }

  function urlFor(key) {
    return key ? `${BASE}/data?date=${key}` : `${BASE}/data`
  }

  async function reload() {
    const mine = ++token
    try {
      const answer = await api.get(urlFor(dateParam.value))
      if (mine !== token) return
      apply(answer)
    } catch {
      // a failed refresh leaves what is on screen; the next poll tries again
    }
  }

  async function goTo(key) {
    dateParam.value = key
    await reload()
  }
  const prevDay = () => goTo(addDays(date.value, -1))
  const nextDay = () => goTo(addDays(date.value, 1))
  async function goToday() {
    dateParam.value = null
    await reload()
  }

  // ── the poll ──────────────────────────────────────────────────────────────────────────────────────────────────
  let interval = null
  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') reload()
  }
  function start() {
    stop()
    interval = setInterval(reload, POLL_MS)
    document.addEventListener('visibilitychange', onVisible)
    // The page renders the server's today and ignores the query string: a ?date= it did not render is read at once.
    if (dateParam.value !== null && dateParam.value !== payload.value.date) reload()
  }
  function stop() {
    clearInterval(interval)
    interval = null
    document.removeEventListener('visibilitychange', onVisible)
    clearTimeout(toastTimer)
  }

  // ── the writes ────────────────────────────────────────────────────────────────────────────────────────────────
  /**
   * One door for every write: `{ok: true, answer}` or `{ok: false, error}`. A refusal applies nothing and toasts the
   * server's sentence (the form reads `error.fields` itself); a 404/409/network failure also re-reads, because the
   * screen was out of date.
   */
  async function write(method, url, body) {
    writes.value++
    try {
      const answer = await api[method](url, body)
      apply(answer, { write: true })
      return { ok: true, answer }
    } catch (error) {
      showToast(error.message || t('common.error.generic'), 'error')
      if (error.status === 404 || error.status === 409 || error.code === 'network') await reload()
      return { ok: false, error }
    } finally {
      writes.value--
    }
  }

  const create = (fields) => write('post', `${BASE}/reservations`, fields)
  const update = (id, fields) => write('put', `${BASE}/reservations/${id}`, fields)
  const setStatus = (id, status) => write('put', `${BASE}/reservations/${id}/status`, { status })
  const setTables = (id, names) => write('put', `${BASE}/reservations/${id}/tables`, { tables: names })

  /** The server clamps; what comes back is drawn, and the toast says what the stay now is. */
  async function setDuration(id, durationMinutes) {
    const out = await write('put', `${BASE}/reservations/${id}/duration`, { durationMinutes })
    if (out.ok) {
      const r = reservations.value.find((x) => x.id === id)
      if (r) showToast(`${r.name} · ${timeOf(r.dateTime)}–${timeOf(r.endTime)} · ${durText(r.durationMinutes)}`)
    }
    return out
  }

  return {
    date, serverNow, tables, reservations, toast, busy,
    reload, goTo, prevDay, nextDay, goToday, showToast,
    create, update, setStatus, setTables, setDuration,
    start, stop,
  }
}
