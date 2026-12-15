import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { t } from '../../lib/i18n.js'
import { reprintBill } from '../../lib/billPrinter.js'
import { BASE, DAY } from './orders.js'

const FIELDS = ['serverNow', 'date', 'today', 'minDate', 'menu', 'menus', 'kpis', 'total', 'limit']

function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State of the Orders page: ONE trading day's orders. `props` is the `GET /admin/api/orders` payload the page rendered
 * with. The URL holds `?date=&menu=&order=`, today and the "all" tab being the empty keys; the server decides what an
 * unusable day or menu opens and the answer is read back. A day or menu-tab change re-reads from offset 0 and
 * replaces the rows; "show more" appends the next page. There is no client clock: "today" and day arithmetic come
 * from the payload's day keys.
 */
export function useOrders(props) {
  const data = ref(payloadOf(props))
  const rows = ref(Array.isArray(props.rows) ? [...props.rows] : [])
  const url = useUrlState(['date', 'menu', 'order'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const status = ref('')
  const drawer = ref(null)
  const drawerLoading = ref(false)

  let seq = 0
  let drawerSeq = 0

  const isToday = computed(() => !!data.value.date && data.value.date === data.value.today)
  const menu = computed(() => (/^\d+$/.test(url.menu.value || '') ? url.menu.value : 'all'))
  const orderId = computed(() => (/^\d+$/.test(url.order.value || '') ? url.order.value : null))
  const hasMore = computed(() => rows.value.length < (data.value.total || 0))

  /** Today is asked with no `date`, so a page left open past the day's end follows the server's today. */
  function queryOf(offset, day = data.value.date, base = BASE) {
    const q = new URLSearchParams()
    if (day && DAY.test(day) && day !== data.value.today) q.set('date', day)
    if (menu.value !== 'all') q.set('menu', menu.value)
    if (offset > 0) q.set('offset', String(offset))
    const s = q.toString()
    return s ? `${base}?${s}` : base
  }

  /** Makes the URL say what the answer is for. Today is the empty key. */
  function adopt() {
    const d = data.value
    if (!d.date) return
    url.date.value = d.date === d.today ? null : d.date
    // A menu the server does not offer as a tab (parked, deleted, garbled) comes back as "all".
    url.menu.value = d.menu == null ? null : String(d.menu)
  }

  async function load(day) {
    const mine = ++seq
    loading.value = true
    try {
      const answer = await api.get(queryOf(0, day))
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

  function setDay(day) {
    if (!DAY.test(day || '') || day === data.value.date) return
    status.value = ''
    closeOrder()
    return load(day)
  }

  function setMenu(k) {
    status.value = ''
    url.menu.value = k === 'all' ? null : String(k)
    closeOrder()
    return load()
  }

  /**
   * Deletes an order for good. The answer is the refreshed first page of the day and menu tab on screen; a 404 means
   * someone else removed it already, so the day is simply re-read. Never throws; answers whether the order is gone.
   */
  async function remove(order) {
    const mine = ++seq
    try {
      const answer = await api.delete(queryOf(0, data.value.date, `${BASE}/${order.id}`))
      if (String(order.id) === orderId.value) closeOrder()
      if (mine === seq) {
        data.value = payloadOf(answer)
        rows.value = [...(answer.rows || [])]
        failed.value = false
        adopt()
      }
      status.value = ''
      show(t('orders.delete.done', { no: order.no }))
      return true
    } catch (e) {
      if (e && e.status === 404) {
        if (String(order.id) === orderId.value) closeOrder()
        await load()
        return true
      }
      show(errorMessage(e))
      return false
    }
  }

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
    data, rows, loading, failed, status, drawer, drawerLoading, isToday, menu, orderId, hasMore,
    load, showMore, openOrder, closeOrder, remove, setDay, setMenu, notifyReprint, clearStatus, reprint,
  }
}
