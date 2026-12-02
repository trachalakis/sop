import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { t } from '../../lib/i18n.js'
import { reprintBill } from '../../lib/billPrinter.js'
import { BASE, DAY } from './orders.js'

const FIELDS = ['serverNow', 'period', 'kinds', 'kpis', 'total', 'limit']

function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State of the Orders page. `props` is the `GET /admin/api/orders` payload the page rendered with. The URL holds
 * `?period=&from=&to=&kind=&order=`; the server decides what an unusable value opens, and the answer is read back.
 * A period/kind/date change re-reads from offset 0 and replaces the rows; "show more" appends the next page. There is
 * no client clock: "today" and every label come from `serverNow` and the payload.
 */
export function useOrders(props) {
  const data = ref(payloadOf(props))
  const rows = ref(Array.isArray(props.rows) ? [...props.rows] : [])
  const url = useUrlState(['period', 'from', 'to', 'kind', 'order'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const status = ref('')
  const drawer = ref(null)
  const drawerLoading = ref(false)

  let seq = 0
  let drawerSeq = 0

  const preset = computed(() => (data.value.period ? data.value.period.preset : 'today'))
  const kind = computed(() => url.kind.value || 'all')
  const orderId = computed(() => (/^\d+$/.test(url.order.value || '') ? url.order.value : null))
  const hasMore = computed(() => rows.value.length < (data.value.total || 0))

  function queryOf(offset) {
    const q = new URLSearchParams()
    if (url.period.value) q.set('period', url.period.value)
    if (url.from.value && DAY.test(url.from.value)) q.set('from', url.from.value)
    if (url.to.value && DAY.test(url.to.value)) q.set('to', url.to.value)
    if (url.kind.value && url.kind.value !== 'all') q.set('kind', url.kind.value)
    if (offset > 0) q.set('offset', String(offset))
    const s = q.toString()
    return s ? `${BASE}?${s}` : BASE
  }

  /** Makes the URL say what the answer is for. Defaults are the empty key. */
  function adopt() {
    const p = data.value.period
    if (!p) return
    url.period.value = p.preset === 'today' ? null : p.preset
    if (p.preset === 'custom') {
      const asked = url.from.value || url.to.value
      if (asked && (url.from.value !== p.from || url.to.value !== p.to)) status.value = t('orders.messages.clamped')
      url.from.value = p.from
      url.to.value = p.to
    } else {
      url.from.value = null
      url.to.value = null
    }
  }

  async function load() {
    const mine = ++seq
    loading.value = true
    try {
      const answer = await api.get(queryOf(0))
      if (mine !== seq) return
      data.value = payloadOf(answer)
      rows.value = [...(answer.rows || [])]
      failed.value = false
      adopt()
    } catch (e) {
      if (mine !== seq) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  async function showMore() {
    if (loading.value || !hasMore.value) return
    const mine = ++seq
    loading.value = true
    try {
      const answer = await api.get(queryOf(rows.value.length))
      if (mine !== seq) return
      data.value = payloadOf(answer)
      rows.value = [...rows.value, ...(answer.rows || [])]
    } catch (e) {
      if (mine !== seq) return
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  function closeOrder() {
    drawerSeq++
    url.order.value = null
    drawer.value = null
    drawerLoading.value = false
  }

  async function loadDrawer(id) {
    const mine = ++drawerSeq
    drawerLoading.value = true
    try {
      const answer = await api.get(`${BASE}/${id}`)
      if (mine !== drawerSeq) return
      drawer.value = answer
    } catch (e) {
      if (mine !== drawerSeq) return
      if (e && e.status === 404) closeOrder()
      else show(errorMessage(e))
    } finally {
      if (mine === drawerSeq) drawerLoading.value = false
    }
  }

  function openOrder(id) {
    url.order.value = String(id)
    status.value = ''
    drawer.value = null
    return loadDrawer(id)
  }

  function setPreset(name) {
    status.value = ''
    if (name === 'custom') {
      status.value = t('orders.messages.customHint')
      url.period.value = 'custom'
      return
    }
    url.period.value = name === 'today' ? null : name
    url.from.value = null
    url.to.value = null
    closeOrder()
    return load()
  }

  function setKind(k) {
    status.value = ''
    url.kind.value = k === 'all' ? null : k
    closeOrder()
    return load()
  }

  /** Custom dates: a start after the end drags the end along (and vice versa); the server clamps the rest. */
  function setDates(from, to, moved = '') {
    const p = data.value.period || {}
    let f = DAY.test(from || '') ? from : p.from
    let tt = DAY.test(to || '') ? to : p.to
    if (f > tt) {
      if (moved === 'from') tt = f
      else f = tt
      status.value = t(moved === 'from' ? 'orders.messages.fromMoved' : 'orders.messages.toMoved')
    } else status.value = ''
    url.period.value = 'custom'
    url.from.value = f
    url.to.value = tt
    closeOrder()
    return load()
  }
  const setFrom = (v) => setDates(v, url.to.value || (data.value.period || {}).to, 'from')
  const setTo = (v) => setDates(url.from.value || (data.value.period || {}).from, v, 'to')

  const notifyReprint = () => { status.value = t('orders.messages.reprintQueued') }
  const reprint = async () => {
    const id = orderId.value
    if (!id) return
    const result = await reprintBill(id, { api })
    if (result.ok) notifyReprint()
    else status.value = t(`orders.messages.reprint_${result.reason}`)
  }
  const clearStatus = () => { status.value = '' }

  if (orderId.value) loadDrawer(orderId.value)

  return {
    data, rows, loading, failed, status, drawer, drawerLoading, preset, kind, orderId, hasMore,
    load, showMore, openOrder, closeOrder, setPreset, setKind, setFrom, setTo, notifyReprint, clearStatus, reprint,
  }
}
