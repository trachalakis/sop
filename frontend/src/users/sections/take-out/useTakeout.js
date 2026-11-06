import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { createRequestAlert } from './requestAlert.js'

const BASE = '/take-out/api'
/** How often the list is re-read, so a new order or a colleague's payment shows without a reload. */
export const POLL_MS = 15000

/**
 * State, the poll and the writes of the Take-away app. `props` is `GET /take-out/api/data`'s own payload (the page
 * embeds it), so first paint and the first read cannot disagree.
 *
 * **The clock is the server's.** `serverNow` moves only when a payload arrives (the poll, a write); every waiting time
 * on screen is computed from it and each order's `createdAt`, never from the device's clock.
 *
 * **Every answer is applied wholesale.** A token makes the newest read or answer win, so a slow poll that lands after a
 * write cannot put an old list back.
 */
export function useTakeout(props) {
  const payload = ref(pick(props))
  const alert = createRequestAlert()

  const serverNow = computed(() => payload.value.serverNow)
  const dayLabel = computed(() => payload.value.dayLabel)
  const summary = computed(() => payload.value.summary)
  const orders = computed(() => payload.value.orders)
  const requests = computed(() => payload.value.requests)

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
      serverNow: source.serverNow,
      dayLabel: source.dayLabel || '',
      summary: source.summary || { owedTotal: 0, owedCount: 0 },
      orders: source.orders || [],
      requests: source.requests || [],
    }
  }

  /**
   * Put a fresh payload on screen, beeping if it carries a request ID the previous list did not have. IDs, not counts:
   * "one accepted elsewhere, one new" still beeps, and a list that only shrank or was merely re-read stays quiet. The
   * first paint (the page's own props) never goes through here.
   */
  function show(next) {
    const known = new Set(payload.value.requests.map((r) => r.id))
    payload.value = next
    if (next.requests.some((r) => !known.has(r.id))) alert.beep()
  }

  /** Take an answer as the truth (a write's answer bumps the token too, so an older in-flight read cannot undo it). */
  function apply(answer) {
    token++
    show(pick(answer))
  }

  async function reload() {
    const mine = ++token
    try {
      const answer = await api.get(`${BASE}/data`)
      if (mine !== token) return
      show(pick(answer))
    } catch {
      // a failed refresh leaves what is on screen; the next poll tries again
    }
  }

  // ── the poll ──────────────────────────────────────────────────────────────────────────────────────────────────
  let interval = null
  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') reload()
  }
  function start() {
    stop()
    alert.arm()
    interval = setInterval(reload, POLL_MS)
    document.addEventListener('visibilitychange', onVisible)
  }
  function stop() {
    clearInterval(interval)
    interval = null
    document.removeEventListener('visibilitychange', onVisible)
    alert.disarm()
    clearTimeout(toastTimer)
  }

  // ── the writes ────────────────────────────────────────────────────────────────────────────────────────────────
  const numberOf = (order) => (order && order.number != null ? order.number : '—')

  /** A refusal toasts the server's sentence; a 404/409/network failure also re-reads, because the screen was stale. */
  async function fail(error) {
    showToast(error.message || t('common.error.generic'), 'error')
    if (error.status === 404 || error.status === 409 || error.code === 'network') await reload()
  }

  /**
   * Mark an order as paid: the existing `POST /take-out/payment`, which answers a bare `ok`, then a re-read of the list
   * (the order has left it). `{ok}` so the dialog knows whether to close.
   */
  async function markPaid(id) {
    const order = orders.value.find((o) => o.id === id)
    writes.value++
    try {
      await api.post('/take-out/payment', { orderId: id })
      await reload()
      if (order) showToast(t('takeout.confirm.paid', { total: euros(order.total), number: numberOf(order) }))
      return { ok: true }
    } catch (error) {
      await fail(error)
      return { ok: false, error }
    } finally {
      writes.value--
    }
  }

  /**
   * Cancel the whole order. The answer is the refreshed payload plus `fiscalAlreadyIssued`; the payload is applied
   * either way, and when a fiscal receipt already went out the toast is a warning that says so (the cancel itself
   * went through, and the credit note is the accountant's).
   */
  async function cancel(id) {
    const order = orders.value.find((o) => o.id === id)
    writes.value++
    try {
      const answer = await api.post(`${BASE}/orders/${id}/cancel`, {})
      apply(answer)
      const number = numberOf(order)
      if (answer.fiscalAlreadyIssued) showToast(t('takeout.toast.fiscalIssued', { number }), 'warn', 12000)
      else showToast(t('takeout.toast.cancelled', { number }))
      return { ok: true, fiscalAlreadyIssued: Boolean(answer.fiscalAlreadyIssued) }
    } catch (error) {
      await fail(error)
      return { ok: false, error }
    } finally {
      writes.value--
    }
  }

  /**
   * Accept an online request with the time the customer is told: the existing `POST /take-out/requests/{id}/accept`,
   * which creates the order and answers `{ticketNumber, notes, entries}` for the caller to print. The list is re-read
   * either way (the order now sits in "To pay"; a refusal means the screen was stale). `{ok, answer}`.
   */
  async function accept(id, etaMinutes) {
    writes.value++
    try {
      const answer = await api.post(`/take-out/requests/${id}/accept`, { etaMinutes })
      await reload()
      return { ok: true, answer }
    } catch (error) {
      await fail(error)
      return { ok: false, error }
    } finally {
      writes.value--
    }
  }

  /** Turn an online request down: `POST /take-out/requests/{id}/reject`, then a re-read (the card has left). */
  async function reject(id) {
    writes.value++
    try {
      await api.post(`/take-out/requests/${id}/reject`)
      await reload()
      showToast(t('takeout.toast.requestRejected'))
      return { ok: true }
    } catch (error) {
      await fail(error)
      return { ok: false, error }
    } finally {
      writes.value--
    }
  }

  return {
    serverNow, dayLabel, summary, orders, requests, toast, busy,
    reload, refetch: reload, apply, showToast, markPaid, cancel, accept, reject,
    start, stop,
  }
}
