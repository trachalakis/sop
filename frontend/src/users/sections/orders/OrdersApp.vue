<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Board from './Board.vue'
import OpenTable from './OpenTable.vue'
import TableDetail from './TableDetail.vue'
import PendingView from './PendingView.vue'
import { useOrders } from './useOrders.js'
import { useBreakpoint } from '../take-out/useBreakpoint.js'
import { t } from '../../lib/i18n.js'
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
  if (event.key === 'Escape' && opening.value) opening.value = false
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
const siteName = (() => {
  if (typeof document === 'undefined') return ''
  const parts = document.title.split(' | ')
  return parts.length > 1 ? parts[parts.length - 1].trim() : ''
})()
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

// Wired by later tasks: fire (Task 5), change a line and move a table (Task 7).
function onFire() {}
function onChangeLine() {}
function onMoveTable() {}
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

      <main v-if="view" class="ord-main ord-main--view">
        <PendingView :view="view" :table-name="order ? order.table.name : ''" @back="app.setView(null)" />
      </main>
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
            @view="app.setView"
            @guests="setGuests"
            @fire="onFire"
            @change-line="onChangeLine"
            @move-table="onMoveTable"
          />
          <p v-else class="ord-aside__empty" data-testid="aside-empty">{{ t('orders.board.pickTable') }}</p>
        </aside>
      </template>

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
      <PendingView v-else-if="order && view" :view="view" :table-name="order.table.name" @back="app.setView(null)" />
      <TableDetail
        v-else-if="order"
        :order="order"
        :busy="busy"
        @back="app.closeOrder()"
        @view="app.setView"
        @guests="setGuests"
        @fire="onFire"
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

    <p v-if="app.stale.value" class="ord-stale" role="status" data-testid="stale">{{ t('orders.stale') }}</p>
    <div v-if="toast" class="ord-toast" :class="`ord-toast--${toast.tone}`" role="status" data-testid="toast">{{ toast.text }}</div>
  </div>
</template>
