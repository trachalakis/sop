<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Board from './Board.vue'
import MenuView from './MenuView.vue'
import OpenTable from './OpenTable.vue'
import TableDetail from './TableDetail.vue'
import PaymentView from './PaymentView.vue'
import PrintBill from './PrintBill.vue'
import ChangeItem from './ChangeItem.vue'
import MoveTable from './MoveTable.vue'
import { useOrders, BASE } from './useOrders.js'
import { useOrdersPrint } from './useOrdersPrint.js'
import { api } from '../../lib/api.js'
import { money, siteNameOf, timeLabel } from './labels.js'
import { useBreakpoint } from '../take-out/useBreakpoint.js'
import { t, plural } from '../../lib/i18n.js'
import './orders.css'

// The payload of GET /orders-app/api/data, spread by main.js as props.
const props = defineProps({
  serverNow: { type: String, required: true },
  user: { type: Object, default: () => ({ name: '' }) },
  nav: { type: Array, default: () => [] },
  summary: { type: Object, default: () => ({ open: 0, attention: 0, free: 0 }) },
  orders: { type: Array, default: () => [] },
  freeTables: { type: Array, default: () => [] },
  printers: { type: Array, default: () => [] },
})

const app = useOrders({ ...props })
const { board, order, view } = app
const { wide } = useBreakpoint()

const opening = ref(false)
const busy = ref(false)
const toast = ref(null)
let toastTimer = null
function showToast(text, tone = 'error') {
  toast.value = { text, tone }
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => { toast.value = null }, 6000)
}

function onKey(event) {
  if (event.key !== 'Escape') return
  if (sheet.value) sheet.value = null
  else if (opening.value) opening.value = false
}
onMounted(() => {
  app.start()
  document.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  app.stop()
  document.removeEventListener('keydown', onKey)
  clearTimeout(toastTimer)
})

/** The site's name is the second half of the skeleton's «<page> | <site>» title; the props do not carry it. */
const siteName = siteNameOf()
const userName = computed(() => (board.value.user && board.value.user.name) || '')
const initials = computed(() => userName.value.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase())

const selectedId = computed(() => (order.value ? order.value.id : null))

function openTile(id) {
  opening.value = false
  app.openOrder(id)
}

async function submitOpen(body, mode) {
  const out = await app.createOrder(body)
  if (!out.ok) return out
  opening.value = false
  if (mode === 'menu') {
    await app.openOrder(out.order.id)
    app.setView('menu')
  } else {
    app.closeOrder()
  }
  return out
}

async function setGuests(next) {
  if (!order.value) return
  busy.value = true
  try {
    const out = await app.write('put', `/orders/${order.value.id}/guests`, next)
    if (!out.ok) showToast(out.message)
  } finally {
    busy.value = false
  }
}

// ── kitchen tickets ─────────────────────────────────────────────────────────────────────────────────────────────
const printer = useOrdersPrint(board, order)
const printFailures = printer.failures
/** The last round's print: `{pending, queued, failed}` for the sent view. */
const printState = ref(null)

// ── the menu (re-read every time the menu view opens: stock changes; the last one shows meanwhile) ──────────────
const menu = ref(null)
const menuLoading = ref(false)
const menuError = ref(false)
let menuToken = 0
async function loadMenu() {
  const mine = ++menuToken
  menuLoading.value = true
  menuError.value = false
  try {
    const data = await api.get(`${BASE}/menu`)
    if (mine !== menuToken) return
    menu.value = data
  } catch {
    if (mine === menuToken) menuError.value = true
  } finally {
    if (mine === menuToken) menuLoading.value = false
  }
}
watch(view, (v) => { if (v === 'menu') loadMenu() }, { immediate: true })

/** POST …/rounds; on success queue the round's non-held lines (label '' for round 1, EXTRA after). */
async function sendRound(body) {
  if (!order.value) return { ok: false, status: 404, code: 'not_found', message: '', fields: {} }
  const out = await app.write('post', `/orders/${order.value.id}/rounds`, body)
  if (!out.ok) {
    if (out.status === 404 || (out.status === 409 && out.code === 'closed')) showToast(out.message)
    return out
  }
  const data = out.data
  const round = (data.rounds || []).find((r) => r.id === data.roundId)
  const label = round && round.number > 1 ? 'EXTRA' : ''
  printState.value = { pending: true, queued: 0, failed: 0 }
  printer.printRound(data.roundId, data.printLineIds || [], label).then((r) => { printState.value = { pending: false, ...r } })
  return out
}

/** Fire held lines (one, or every held one), then queue what was fired, labelled FIRE. */
async function onFire(lineIds) {
  if (!order.value || busy.value) return
  busy.value = true
  try {
    const out = await app.write('post', `/orders/${order.value.id}/fire`, { lineIds })
    if (!out.ok) {
      showToast(out.message)
      return
    }
    const ids = out.data.printLineIds || []
    const all = (out.data.rounds || []).flatMap((r) => r.lines.map((l) => ({ l, r })))
    const fired = all.filter((x) => ids.includes(x.l.id))
    if (fired.length) {
      printer.printRound(fired[0].r.id, ids, 'FIRE')
      const list = fired.map((x) => `${x.l.quantity}× ${x.l.name}`).join(', ')
      showToast(t('orders.fire.toast', { time: timeLabel(out.data.serverNow), list }), 'info')
    }
  } finally {
    busy.value = false
  }
}

async function onReprint(roundId) {
  const round = order.value && order.value.rounds.find((r) => r.id === roundId)
  if (!round) return
  const r = await printer.reprintRound(roundId)
  if (r.queued > 0) showToast(t('orders.print.reprinted', { n: round.number }), 'info')
  else if (r.failed === 0) showToast(t('orders.print.reprintNone', { n: round.number }))
}

// ── change a sent line / move the table: one sheet at a time, over the table screen or the tablet's panel ───────
/** null | { kind: 'change', lineId, round: {number, sentAt} } | { kind: 'moveTable' } */
const sheet = ref(null)
function onChangeLine(ln, round) {
  if (!order.value || !ln) return
  sheet.value = { kind: 'change', lineId: ln.id, round: round || null }
}
function onMoveTable() {
  if (!order.value) return
  sheet.value = { kind: 'moveTable' }
}
function closeSheet() {
  sheet.value = null
}
// closing the order (or opening another one, or a view) closes the sheet over it
watch([selectedId, view], ([id, v], [was]) => { if (id === null || id !== was || v) sheet.value = null })

function onSheetToast({ text, tone }) {
  if (text) showToast(text, tone || 'error')
}
/** Units a quantity change added to a line that is not held: a kitchen ticket of just those, labelled EXTRA. */
function onExtra({ lineId, quantity }) {
  printer.printLineUnits(lineId, quantity, 'EXTRA')
}

// ── close the table (payment screen, its done state, and the table screen once nothing is owed) ─────────────────
/** The order this device is closing right now: its `status: 'closed'` answer is ours, not "closed elsewhere". */
let closingId = null
/**
 * POST …/close. On success: back to the board with a toast. A refusal is returned as `{ok:false, message}` for the
 * caller to show inline (`held` / `due` — the latter also re-reads); a vanished table is toasted.
 */
async function closeTable() {
  if (!order.value) return { ok: false, message: '' }
  const id = order.value.id
  const name = order.value.table.name
  closingId = id
  let out
  try {
    out = await app.write('post', `/orders/${id}/close`)
    if (out.ok) app.closeOrder() // before `closingId` is cleared, so the status watch below never sees our own close
  } finally {
    closingId = null
  }
  if (out.ok) {
    showToast(t('orders.close.done', { name }), 'info')
    return { ok: true }
  }
  const fields = out.fields || {}
  if (out.status === 409 && out.code === 'held') return { ok: false, message: plural('orders.close.held', Number(fields.held) || 0) }
  if (out.status === 409 && out.code === 'due') {
    app.refresh()
    return { ok: false, message: t('orders.close.due', { amount: money(Number(fields.due) || 0) }) }
  }
  if (out.status === 404 || (out.status === 409 && out.code === 'closed')) {
    showToast(out.message)
    return { ok: false, message: '' }
  }
  return { ok: false, message: out.message }
}

// The open order closed (or was cancelled) on another device: the poll's re-read says so; leave to the board.
watch(() => (order.value ? `${order.value.id}:${order.value.status || 'open'}` : null), () => {
  const o = order.value
  if (!o || !o.status || o.status === 'open' || o.id === closingId) return
  const name = o.table.name
  app.closeOrder()
  showToast(t('orders.close.elsewhere', { name }))
})
</script>

<template>
  <div class="ord-app" :data-layout="wide ? 'wide' : 'phone'">
    <!-- ── tablet ─────────────────────────────────────────────────────────────────────────────────────────── -->
    <template v-if="wide">
      <nav class="ord-side" :aria-label="t('orders.mainNav')">
        <div v-if="siteName" class="ord-side__brand"><span data-testid="site-name">{{ siteName }}</span></div>
        <div class="ord-side__links">
          <a v-for="n in board.nav" :key="n.key" class="ord-side__link" :href="n.href" :data-testid="`nav-${n.key}`">
            <svg v-if="n.key === 'takeaway'" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8h14l-1.2 12.2a1.5 1.5 0 0 1-1.5 1.3H7.7a1.5 1.5 0 0 1-1.5-1.3z" /><path d="M8.5 8V6a3.5 3.5 0 0 1 7 0v2" /></svg>
            <svg v-else-if="n.key === 'reservations'" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>
            <svg v-else width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4" /><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6" /></svg>
            {{ n.label }}
          </a>
        </div>
        <div class="ord-side__user">
          <span class="ord-side__avatar" aria-hidden="true">{{ initials }}</span>
          <span class="ord-side__who"><strong data-testid="user-name">{{ userName }}</strong><a href="/logout" data-testid="sign-out">{{ t('orders.signOut') }}</a></span>
        </div>
      </nav>

      <MenuView
        v-if="view === 'menu' && order"
        :key="`menu-${order.id}`"
        :order="order"
        :menu="menu"
        :menu-loading="menuLoading"
        :menu-error="menuError"
        :send="sendRound"
        :wide="true"
        :print-state="printState"
        :print-failures="printFailures"
        @back="app.setView(null)"
        @tables="app.closeOrder()"
        @reload-menu="loadMenu"
        @dismiss-failure="printer.dismiss"
      />
      <template v-else>
        <main class="ord-main">
          <Board :board="board" :wide="true" :selected-id="selectedId" @open="openTile" @new="opening = true" />
        </main>
        <aside class="ord-aside" :aria-label="order ? t('orders.table', { name: order.table.name }) : t('orders.board.tables')">
          <TableDetail
            v-if="order"
            :order="order"
            :wide="true"
            :busy="busy"
            :print-failures="printFailures"
            :close-table="closeTable"
            @view="app.setView"
            @guests="setGuests"
            @fire="onFire"
            @reprint="onReprint"
            @dismiss-failure="printer.dismiss"
            @change-line="onChangeLine"
            @move-table="onMoveTable"
          />
          <p v-else class="ord-aside__empty" data-testid="aside-empty">{{ t('orders.board.pickTable') }}</p>
        </aside>
      </template>

      <div v-if="order && (view === 'pay' || view === 'bill')" class="ord-dialog ord-dialog--view">
        <div class="ord-dialog__scrim" aria-hidden="true" />
        <div
          class="ord-dialog__box ord-dialog__box--view"
          :class="view === 'bill' ? 'ord-dialog__box--bill' : 'ord-dialog__box--pay'"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="view === 'pay' ? 'ord-pv-title' : 'ord-pb-title'"
        >
          <PaymentView
            v-if="view === 'pay'"
            :key="`pay-${order.id}`"
            :order="order"
            :board="board"
            :wide="true"
            :write="app.write"
            :print-bill="printer.printBill"
            :close-table="closeTable"
            :print-failures="printFailures"
            @back="app.setView(null)"
            @toast="onSheetToast"
            @refresh="app.refresh()"
            @dismiss-failure="printer.dismiss"
          />
          <PrintBill
            v-else
            :key="`bill-${order.id}`"
            :order="order"
            :board="board"
            :wide="true"
            :write="app.write"
            :print-bill="printer.printBill"
            :print-failures="printFailures"
            @back="app.setView(null)"
            @view="app.setView"
            @dismiss-failure="printer.dismiss"
          />
        </div>
      </div>

      <div v-if="opening" class="ord-dialog">
        <div class="ord-dialog__scrim" aria-hidden="true" @click="opening = false" />
        <div class="ord-dialog__box" role="dialog" aria-modal="true" aria-labelledby="ord-open-title" data-testid="open-dialog">
          <OpenTable :free-tables="board.freeTables" :waiter="userName" :wide="true" :submit="submitOpen" @back="opening = false" />
        </div>
      </div>
    </template>

    <!-- ── phone: one screen at a time ────────────────────────────────────────────────────────────────────── -->
    <template v-else>
      <OpenTable v-if="opening" :free-tables="board.freeTables" :waiter="userName" :submit="submitOpen" @back="opening = false" />
      <MenuView
        v-else-if="order && view === 'menu'"
        :key="`menu-${order.id}`"
        :order="order"
        :menu="menu"
        :menu-loading="menuLoading"
        :menu-error="menuError"
        :send="sendRound"
        :print-state="printState"
        :print-failures="printFailures"
        @back="app.setView(null)"
        @tables="app.closeOrder()"
        @reload-menu="loadMenu"
        @dismiss-failure="printer.dismiss"
      />
      <PaymentView
        v-else-if="order && view === 'pay'"
        :key="`pay-${order.id}`"
        :order="order"
        :board="board"
        :write="app.write"
        :print-bill="printer.printBill"
        :close-table="closeTable"
        :print-failures="printFailures"
        @back="app.setView(null)"
        @toast="onSheetToast"
        @refresh="app.refresh()"
        @dismiss-failure="printer.dismiss"
      />
      <PrintBill
        v-else-if="order && view === 'bill'"
        :key="`bill-${order.id}`"
        :order="order"
        :board="board"
        :write="app.write"
        :print-bill="printer.printBill"
        :print-failures="printFailures"
        @back="app.setView(null)"
        @view="app.setView"
        @dismiss-failure="printer.dismiss"
      />
      <TableDetail
        v-else-if="order"
        :order="order"
        :busy="busy"
        :print-failures="printFailures"
        :close-table="closeTable"
        @back="app.closeOrder()"
        @view="app.setView"
        @guests="setGuests"
        @fire="onFire"
        @reprint="onReprint"
        @dismiss-failure="printer.dismiss"
        @change-line="onChangeLine"
        @move-table="onMoveTable"
      />
      <template v-else>
        <Board :board="board" @open="openTile" @new="opening = true" />
        <nav class="ord-mini" :aria-label="t('orders.miniApps')">
          <a v-for="n in board.nav" :key="n.key" :href="n.href" :data-testid="`nav-${n.key}`">
            <svg v-if="n.key === 'takeaway'" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8h14l-1.2 12.2a1.5 1.5 0 0 1-1.5 1.3H7.7a1.5 1.5 0 0 1-1.5-1.3z" /><path d="M8.5 8V6a3.5 3.5 0 0 1 7 0v2" /></svg>
            <svg v-else-if="n.key === 'reservations'" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>
            <svg v-else width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4" /><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6" /></svg>
            {{ n.label }}
          </a>
        </nav>
      </template>
    </template>

    <ChangeItem
      v-if="sheet && sheet.kind === 'change' && order"
      :key="`ci-${sheet.lineId}`"
      :order="order"
      :line-id="sheet.lineId"
      :round="sheet.round"
      :board="board"
      :wide="wide"
      :write="app.write"
      @close="closeSheet"
      @toast="onSheetToast"
      @extra="onExtra"
      @refresh="app.refresh()"
    />
    <MoveTable
      v-if="sheet && sheet.kind === 'moveTable' && order"
      :key="`mt-${order.id}`"
      :order="order"
      :board="board"
      :wide="wide"
      :write="app.write"
      @close="closeSheet"
      @toast="onSheetToast"
      @refresh="app.refresh()"
    />

    <p v-if="app.stale.value" class="ord-stale" role="status" data-testid="stale">{{ t('orders.stale') }}</p>
    <div v-if="toast" class="ord-toast" :class="`ord-toast--${toast.tone}`" role="status" data-testid="toast">{{ toast.text }}</div>
  </div>
</template>
