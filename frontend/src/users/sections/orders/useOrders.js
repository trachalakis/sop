import { ref, computed } from 'vue'
import { api, ApiError } from '../../lib/api.js'
import { useUrlState } from '../../lib/urlState.js'
import { t } from '../../lib/i18n.js'

export const BASE = '/orders-app/api'
/** How often the board (and the open order) is re-read. */
export const POLL_MS = 15000
export const VIEWS = ['menu', 'pay', 'bill']

const isOrderPayload = (data) => data != null && typeof data === 'object' && data.id != null && Array.isArray(data.rounds)

function refusal(error) {
  if (error instanceof ApiError || (error && typeof error.status === 'number')) {
    return { ok: false, status: error.status, code: error.code, message: error.message, fields: error.fields || {} }
  }
  return { ok: false, status: 0, code: 'error', message: t('common.error.generic'), fields: {} }
}

const parseId = (value) => (value != null && /^[1-9]\d{0,9}$/.test(String(value)) ? Number(value) : null)

/**
 * State, the poll and the writes of the waiter Orders app. `initialBoard` is `GET /orders-app/api/data`'s payload
 * (the page embeds it), so first paint and the first read cannot disagree.
 *
 * `?order=&view=` live in the URL. The board and the open order are read on separate request tokens; an answer is
 * applied only while its token is still the newest, and every write bumps both, so a slow poll that lands after a
 * write cannot put old figures back. Every figure comes from the server; nothing here reads the device's clock.
 */
export function useOrders(initialBoard) {
  const board = ref(initialBoard)
  const order = ref(null)
  const loading = ref(false)
  const stale = ref(false)
  const url = useUrlState(['order', 'view'])

  const view = computed(() => (order.value && VIEWS.includes(url.view.value) ? url.view.value : null))

  let boardToken = 0
  let orderToken = 0
  /** The answer of a create, so opening the order it made needs no second read. */
  let primed = null

  async function refreshBoard() {
    const mine = ++boardToken
    try {
      const data = await api.get(`${BASE}/data`)
      if (mine !== boardToken) return
      board.value = data
      stale.value = false
    } catch {
      if (mine === boardToken) stale.value = true
    }
  }

  function clearOrder() {
    orderToken++
    order.value = null
    loading.value = false
    url.order.value = null
    url.view.value = null
  }

  async function readOrder(id) {
    const mine = ++orderToken
    try {
      const data = await api.get(`${BASE}/orders/${id}`)
      if (mine !== orderToken) return
      order.value = data
      stale.value = false
    } catch (error) {
      if (mine !== orderToken) return
      if (error && error.status === 404) clearOrder()
      else stale.value = true
    } finally {
      if (mine === orderToken) loading.value = false
    }
  }

  /** Re-read the board, and the open order with it. */
  async function refresh() {
    const id = order.value ? order.value.id : parseId(url.order.value)
    await Promise.all([refreshBoard(), id != null ? readOrder(id) : Promise.resolve()])
  }

  function openOrder(id) {
    const n = parseId(id)
    if (n == null) return clearOrder()
    url.order.value = String(n)
    if (primed && primed.id === n) {
      orderToken++
      order.value = primed
      primed = null
      loading.value = false
      return Promise.resolve()
    }
    if (!order.value || order.value.id !== n) {
      order.value = null
      url.view.value = null
    }
    loading.value = true
    return readOrder(n)
  }

  function closeOrder() {
    clearOrder()
  }

  function setView(next) {
    url.view.value = VIEWS.includes(next) ? next : null
  }

  async function createOrder({ tableId, adults, children, reservationId = null }) {
    const body = { tableId, adults, children }
    if (reservationId != null) body.reservationId = reservationId
    try {
      const data = await api.post(`${BASE}/orders`, body)
      primed = data
      boardToken++
      refreshBoard()
      return { ok: true, order: data }
    } catch (error) {
      if (error && error.status === 409) {
        boardToken++
        refreshBoard()
      }
      return refusal(error)
    }
  }

  /**
   * Every order write. `path` is relative to /orders-app/api (e.g. '/orders/12/guests'). An answer that is an order
   * payload replaces `order`; the board is re-read either way. A refusal is returned, never thrown; a 404, or a 409
   * `closed`, means the table is gone from under the waiter: the order is cleared and the board re-read.
   */
  async function write(method, path, body) {
    const verb = String(method).toLowerCase()
    boardToken++
    orderToken++
    try {
      const data = await api[verb](`${BASE}${path}`, body)
      if (isOrderPayload(data)) {
        orderToken++
        order.value = data
        url.order.value = String(data.id)
      }
      refreshBoard()
      return { ok: true, data }
    } catch (error) {
      const out = refusal(error)
      if (out.status === 404 || (out.status === 409 && out.code === 'closed')) {
        clearOrder()
        refreshBoard()
      }
      return out
    }
  }

  // ── the poll ──────────────────────────────────────────────────────────────────────────────────────────────────
  let interval = null
  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') refresh()
  }
  function start() {
    stop()
    const id = parseId(url.order.value)
    if (id != null) {
      loading.value = true
      readOrder(id)
    } else if (url.order.value != null || url.view.value != null) {
      url.order.value = null
      url.view.value = null
    }
    interval = setInterval(refresh, POLL_MS)
    document.addEventListener('visibilitychange', onVisible)
  }
  function stop() {
    clearInterval(interval)
    interval = null
    document.removeEventListener('visibilitychange', onVisible)
  }

  return { board, order, view, loading, stale, openOrder, closeOrder, setView, createOrder, write, refresh, start, stop }
}
