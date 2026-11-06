<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import OrderList from './OrderList.vue'
import ConfirmPayDialog from './ConfirmPayDialog.vue'
import OrderActionsSheet from './OrderActionsSheet.vue'
import RequestsPanel from './RequestsPanel.vue'
import { useTakeout } from './useTakeout.js'
import { useTakeoutPrint } from './useTakeoutPrint.js'
import { useBreakpoint } from './useBreakpoint.js'
import { t, plural } from '../../lib/i18n.js'
import { euros, timeOf } from '../../lib/format.js'
import './take-out.css'

// The payload of GET /take-out/api/data, spread by main.js as props.
const props = defineProps({
  serverNow: { type: String, required: true },
  dayLabel: { type: String, default: '' },
  summary: { type: Object, default: () => ({ owedTotal: 0, owedCount: 0 }) },
  orders: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
})

const take = useTakeout(props)
const print = useTakeoutPrint()
const { wide } = useBreakpoint()
onMounted(() => {
  take.start()
  document.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  take.stop()
  document.removeEventListener('keydown', onKey)
})

/** `list` is the To-pay screen; `new` and `edit` are seams the next tasks fill (a placeholder shows until then). */
const view = ref('list')
/** Phone only: which segment of the To-pay screen is showing. The tablet shows the requests panel above the grid. */
const segment = ref('orders')
const editId = ref(null)

const payId = ref(null)
const sheetId = ref(null)
const byId = (id) => (id != null ? take.orders.value.find((o) => o.id === id) || null : null)
const payingOrder = computed(() => byId(payId.value))
const sheetOrder = computed(() => byId(sheetId.value))
// an order that has left the payload (paid on another device, cancelled, a poll) takes its dialog with it
watch(take.orders, () => {
  if (payId.value != null && !payingOrder.value) payId.value = null
  if (sheetId.value != null && !sheetOrder.value) sheetId.value = null
  if (editId.value != null && !byId(editId.value)) { editId.value = null; if (view.value === 'edit') view.value = 'list' }
})
function onKey(event) {
  if (event.key !== 'Escape') return
  if (payId.value != null) payId.value = null
  else if (sheetId.value != null) sheetId.value = null
}

async function confirmPay() {
  const out = await take.markPaid(payId.value)
  if (out.ok) payId.value = null
}

async function reprint(order, which) {
  sheetId.value = null
  try {
    const out = await print.reprint(order.id, which)
    const number = order.number != null ? order.number : '—'
    if (!out.queued) take.showToast(t('takeout.toast.noPrinter'), 'error')
    else take.showToast(t(which === 'kitchen' ? 'takeout.toast.reprintedKitchen' : 'takeout.toast.reprintedCustomer', { number }))
  } catch {
    take.showToast(t('takeout.toast.printFailed'), 'error')
  }
}

async function cancel(order) {
  sheetId.value = null
  await take.cancel(order.id)
}

function edit(order) {
  sheetId.value = null
  editId.value = order.id
  view.value = 'edit'
}
const backToList = () => { view.value = 'list'; editId.value = null }

// ── online requests ─────────────────────────────────────────────────────────────────────────────────────────────
const requestCount = computed(() => take.requests.value.length)

/**
 * Accept: the server creates the order and answers its ticket; the unpaid ticket is then printed through the same door
 * every ticket uses (the returned lines already carry their effective printers). The order is taken either way, so a
 * print that fails says to reprint from the order's ⋯ instead of pretending the accept failed.
 */
async function acceptRequest({ id, etaMinutes }) {
  const out = await take.accept(id, etaMinutes)
  if (!out.ok) return
  const { ticketNumber, notes, entries } = out.answer
  try {
    const printed = await print.printEntries(entries, { ticketNumber, notes, label: 'TAKE AWAY', markAsPaid: false })
    if (!printed.queued) take.showToast(t('takeout.toast.requestAcceptedNoPrint', { number: ticketNumber }), 'error', 9000)
    else take.showToast(t('takeout.toast.requestAccepted', { number: ticketNumber, eta: etaMinutes }))
  } catch {
    take.showToast(t('takeout.toast.requestAcceptedNoPrint', { number: ticketNumber }), 'error', 9000)
  }
}
const rejectRequest = (id) => take.reject(id)

// ── the header ──────────────────────────────────────────────────────────────────────────────────────────────────
const clock = computed(() => `${take.dayLabel.value} · ${timeOf(take.serverNow.value)}`)
const owedTotal = computed(() => euros(take.summary.value.owedTotal))
const summaryText = computed(() => {
  const { owedCount, owedTotal: total } = take.summary.value
  const head = owedCount ? plural('takeout.summary.orders', owedCount, { total: euros(total) }) : t('takeout.summary.nothing')
  return `${head} · ${t('takeout.summary.restart')}`
})
const countText = computed(() => plural('takeout.summary.count', take.summary.value.owedCount))
</script>

<template>
  <div class="to-app" :data-layout="wide ? 'wide' : 'phone'">
    <nav v-if="wide" class="to-rail" :aria-label="t('takeout.title')">
      <div class="to-rail__brand"><strong>{{ t('takeout.title') }}</strong></div>
      <span class="to-rail__nav" aria-current="page">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8h12l-1 12H7z" /><path d="M9 8V6.5a3 3 0 0 1 6 0V8M9 12h6" /></svg>
        {{ t('takeout.rail.toPay') }}
      </span>
      <span class="to-rail__requests" :class="{ 'to-rail__requests--some': requestCount > 0 }" data-testid="rail-requests">
        <span>{{ t('takeout.requests.railLabel') }}</span>
        <span class="to-count" :class="{ 'to-count--zero': !requestCount }" data-testid="rail-requests-count">{{ requestCount }}</span>
      </span>
      <div class="to-rail__owed">
        <small>{{ t('takeout.rail.waiting') }}</small>
        <strong data-testid="rail-owed">{{ owedTotal }}</strong>
        <small data-testid="rail-count">{{ countText }}</small>
      </div>
      <div class="to-rail__foot">
        <a class="to-home-link" href="/users-app/" data-testid="home">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></svg>
          {{ t('takeout.home') }}
        </a>
      </div>
    </nav>

    <main class="to-main">
      <template v-if="view === 'list'">
        <header class="to-top">
          <template v-if="wide">
            <div class="to-top__text">
              <h1>{{ t('takeout.title') }}</h1>
              <small data-testid="summary">{{ clock }} · {{ summaryText }}</small>
            </div>
            <button type="button" class="to-btn-new" data-testid="new-order" @click="view = 'new'">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
              {{ t('takeout.newOrder') }}
            </button>
          </template>
          <template v-else>
            <div class="to-top__row">
              <div class="to-top__text">
                <small data-testid="clock">{{ clock }}</small>
                <h1>{{ t('takeout.title') }}</h1>
                <small data-testid="summary">{{ summaryText }}</small>
              </div>
              <a class="to-home" href="/users-app/" :aria-label="t('takeout.home')" data-testid="home">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></svg>
              </a>
            </div>
          </template>
        </header>
        <div v-if="!wide" class="to-segments" role="tablist" data-testid="segments">
          <button type="button" role="tab" class="to-segment" :aria-selected="segment === 'orders' ? 'true' : 'false'" data-testid="segment-orders" @click="segment = 'orders'">{{ t('takeout.requests.segmentOrders') }}</button>
          <button type="button" role="tab" class="to-segment" :class="{ 'to-segment--alert': requestCount > 0 }" :aria-selected="segment === 'requests' ? 'true' : 'false'" data-testid="segment-requests" @click="segment = 'requests'">
            {{ t('takeout.requests.segmentRequests') }}
            <span class="to-count" :class="{ 'to-count--zero': !requestCount }" data-testid="segment-requests-count">{{ requestCount }}</span>
          </button>
        </div>
        <div v-if="wide && requestCount" class="to-requests-wrap" data-testid="requests-wrap">
          <RequestsPanel :requests="take.requests.value" :server-now="take.serverNow.value" :busy="take.busy.value" @accept="acceptRequest" @reject="rejectRequest" />
        </div>
        <div v-if="!wide && segment === 'requests'" class="to-requests-wrap">
          <RequestsPanel :requests="take.requests.value" :server-now="take.serverNow.value" :busy="take.busy.value" @accept="acceptRequest" @reject="rejectRequest" />
        </div>
        <OrderList v-else :orders="take.orders.value" :server-now="take.serverNow.value" :busy="take.busy.value" @pay="payId = $event.id" @more="sheetId = $event.id" />
        <div v-if="!wide" class="to-bar">
          <button type="button" class="to-bar__new" data-testid="new-order" @click="view = 'new'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
            {{ t('takeout.newOrder') }}
          </button>
        </div>
      </template>

      <div v-else-if="view === 'new'" class="to-stub" data-testid="view-new">
        <h1>{{ t('takeout.newOrder') }}</h1>
        <p>{{ t('takeout.placeholder.new') }}</p>
        <button type="button" class="to-stub__back" data-testid="back" @click="backToList">{{ t('takeout.placeholder.back') }}</button>
      </div>

      <div v-else class="to-stub" data-testid="view-edit">
        <h1>{{ t('takeout.sheet.edit') }}</h1>
        <p>{{ t('takeout.placeholder.edit') }}</p>
        <button type="button" class="to-stub__back" data-testid="back" @click="backToList">{{ t('takeout.placeholder.back') }}</button>
      </div>
    </main>

    <ConfirmPayDialog v-if="payingOrder" :key="payingOrder.id" :order="payingOrder" :busy="take.busy.value" @confirm="confirmPay" @cancel="payId = null" />
    <OrderActionsSheet
      v-if="sheetOrder"
      :key="sheetOrder.id"
      :order="sheetOrder"
      @close="sheetId = null"
      @reprint-customer="reprint(sheetOrder, 'customer')"
      @reprint-kitchen="reprint(sheetOrder, 'kitchen')"
      @edit="edit(sheetOrder)"
      @cancel="cancel(sheetOrder)"
    />

    <div v-if="take.toast.value" class="to-toast" :class="`to-toast--${take.toast.value.tone}`" role="status" data-testid="toast">{{ take.toast.value.text }}</div>
  </div>
</template>
