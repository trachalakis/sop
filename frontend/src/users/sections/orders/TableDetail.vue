<script setup>
import { computed, ref, watch } from 'vue'
import GuestCounters from './GuestCounters.vue'
import PrintFailures from '../../components/PrintFailures.vue'
import { t, plural } from '../../lib/i18n.js'
import { elapsedLabel, familyLabel, money, percent, timeLabel } from './labels.js'

// One table (screen 2 on the phone; the right-hand panel of TablesWeb on the tablet): the order by round, what is
// held back from the kitchen, the payment so far and the live guest counters. Every action is an emitted event the
// app wires: `view` (menu | pay | bill), `move-table`, `fire` (line ids), `change-line` (the line, and its round's
// `{id, number, sentAt}`), `guests`.
const props = defineProps({
  order: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  printFailures: { type: Array, default: () => [] }, // tickets that did not reach the print queue, each with retry()
  closeTable: { type: Function, default: null }, // () → {ok, message}: shown once nothing is owed (seated-and-left too)
})
const emit = defineEmits(['back', 'view', 'move-table', 'fire', 'change-line', 'guests', 'reprint', 'dismiss-failure'])

const o = computed(() => props.order)
const tableName = computed(() => t('orders.table', { name: o.value.table.name }))
const kicker = computed(() => t('orders.detail.seated', { time: timeLabel(o.value.seatedAt), elapsed: elapsedLabel(o.value.seatedAt, o.value.serverNow) }))

const numbered = computed(() => o.value.rounds.filter((r) => r.number > 0).length)
const countLine = computed(() => `${plural('orders.detail.rounds', numbered.value)} · ${plural('orders.detail.items', o.value.itemCount)}`)

const heldLines = computed(() => {
  const out = []
  for (const round of o.value.rounds) {
    for (const ln of round.lines) if (ln.held && ln.quantity > 0) out.push({ line: ln, sentAt: round.sentAt })
  }
  return out
})
const heldSince = computed(() => {
  let earliest = null
  for (const h of heldLines.value) if (earliest === null || Date.parse(h.sentAt) < Date.parse(earliest)) earliest = h.sentAt
  return earliest
})
const heldList = computed(() => {
  const names = heldLines.value.map((h) => `${h.line.quantity}× ${h.line.name}`)
  if (heldSince.value) names.push(t('orders.detail.heldSince', { time: timeLabel(heldSince.value) }))
  return names.join(' · ')
})

const cancelledCount = (ln) => (ln.cancelled || []).reduce((n, c) => n + c.count, 0)
const reasons = (ln) => [...new Set((ln.cancelled || []).map((c) => c.reason))].join(', ')

function sub(ln) {
  const parts = [...(ln.options || [])]
  if (ln.weight) parts.push(t('orders.detail.weight', { grams: ln.weight }))
  if (ln.note) parts.push(ln.note)
  return parts.join(', ')
}
function cancelledPill(c) {
  if (c.by) return t('orders.detail.cancelledBy', { reason: c.reason, by: c.by, time: timeLabel(c.at) })
  return t('orders.detail.cancelledAt', { reason: c.reason, time: timeLabel(c.at) })
}
function partNote(ln) {
  const n = cancelledCount(ln)
  return n === 1 ? t('orders.detail.partCancelledOne', { reason: reasons(ln) }) : t('orders.detail.partCancelled', { n, reason: reasons(ln) })
}
function lineMoney(ln) {
  return ln.quantity > 0 ? money(ln.total) : money(ln.unit * cancelledCount(ln))
}
const qtyOf = (ln) => (ln.quantity > 0 ? ln.quantity : cancelledCount(ln))
function roundTime(r) {
  const time = timeLabel(r.sentAt)
  return r.by ? t('orders.detail.sentBy', { time, by: r.by }) : t('orders.detail.sent', { time })
}

const chips = computed(() => {
  const out = [{ key: o.value.state, text: t(`orders.state.${o.value.state}`) }]
  if (o.value.paid > 0 && o.value.due > 0) out.push({ key: 'partPaid', text: t('orders.state.partPaid') })
  if (o.value.due <= 0 && o.value.total > 0) out.push({ key: 'paidUp', text: t('orders.state.paidUp') })
  if (o.value.heldCount > 0) out.push({ key: 'held', text: plural('orders.detail.heldTitle', o.value.heldCount) })
  return out
})

const pct = computed(() => (o.value.due <= 0 && o.value.total > 0 ? 100 : percent(o.value.paid, o.value.total)))
function paymentSub(p) {
  const parts = [timeLabel(p.at)]
  if (p.family != null) parts.push(t('orders.detail.family', { label: familyLabel(p.family) }))
  if (p.shareIndex != null && p.shareCount != null) parts.push(t('orders.detail.share', { index: p.shareIndex, count: p.shareCount }))
  return parts.join(' · ')
}
const methodLabel = (m) => t(`orders.detail.method.${m}`)

const closing = ref(false)
const closeError = ref('')
async function close() {
  if (!props.closeTable || closing.value) return
  closing.value = true
  closeError.value = ''
  try {
    const out = await props.closeTable()
    if (out && !out.ok && out.message) closeError.value = out.message
  } finally {
    closing.value = false
  }
}
watch(() => o.value.due > 0, (owed) => { if (owed) closeError.value = '' })
</script>

<template>
  <div class="ord-detail" :class="{ 'ord-detail--wide': wide }" data-testid="detail">
    <header class="ord-detail__head">
      <div class="ord-detail__titlebar">
        <button v-if="!wide" type="button" class="ord-back" :aria-label="t('orders.detail.back')" data-testid="back" @click="emit('back')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
        </button>
        <div class="ord-detail__title">
          <span class="ord-detail__kicker" data-testid="kicker">{{ kicker }}</span>
          <component :is="wide ? 'h2' : 'h1'" class="ord-detail__h">
            <button type="button" class="ord-detail__name" :aria-label="t('orders.detail.moveAria', { name: order.table.name })" data-testid="move-table" @click="emit('move-table')">{{ tableName }}</button>
          </component>
          <span v-if="order.reservation" class="ord-detail__booking" data-testid="booking">{{ t('orders.detail.booking', { name: order.reservation.name, time: order.reservation.time }) }}</span>
        </div>
      </div>
      <div v-if="wide" class="ord-chips" data-testid="chips">
        <span v-for="c in chips" :key="c.key" class="ord-chip" :class="`ord-chip--${c.key}`">{{ c.text }}</span>
      </div>
      <div role="toolbar" :aria-label="t('orders.detail.actions')" class="ord-toolbar">
        <button type="button" class="ord-tool ord-tool--primary" data-testid="add-items" @click="emit('view', 'menu')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>{{ t('orders.detail.addItems') }}
        </button>
        <button type="button" class="ord-tool ord-tool--strong" data-testid="take-payment" @click="emit('view', 'pay')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="5.5" width="19" height="13" rx="2" /><path d="M2.5 10h19M6.5 15h4" /></svg>{{ t('orders.detail.takePayment') }}
        </button>
        <button type="button" class="ord-tool" data-testid="print-bill" @click="emit('view', 'bill')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>{{ t('orders.detail.printBill') }}
        </button>
      </div>
    </header>

    <div class="ord-detail__body">
      <PrintFailures v-if="printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />
      <section class="ord-card" :aria-label="t('orders.detail.order')">
        <div class="ord-card__head">
          <component :is="wide ? 'h3' : 'h2'">{{ t('orders.detail.order') }}</component>
          <span data-testid="order-count">{{ countLine }}</span>
        </div>

        <div v-if="heldLines.length" class="ord-held" data-testid="held-banner">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#4A3478" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1" /><rect x="14" y="5" width="4" height="14" rx="1" /></svg>
          <div class="ord-held__text">
            <strong>{{ plural('orders.detail.heldTitle', order.heldCount) }}</strong>
            <span data-testid="held-list">{{ heldList }}</span>
          </div>
          <button type="button" class="ord-held__fire" :disabled="busy" data-testid="fire-all" @click="emit('fire', heldLines.map((h) => h.line.id))">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3c1 3 4.5 4.8 4.5 9a4.5 4.5 0 0 1-9 0c0-1.7.8-3 1.7-4 .2 1.4 1 2.3 1.8 2.3 0-2.8-.6-5 1-7.3z" /></svg>{{ t('orders.detail.fireAll') }}
          </button>
        </div>

        <p v-if="!order.rounds.length" class="ord-card__empty">{{ t('orders.detail.empty') }}</p>

        <div v-for="r in order.rounds" :key="r.id" class="ord-round" data-testid="round">
          <div v-if="r.number > 0" class="ord-round__head">
            <span class="ord-round__title">{{ t('orders.detail.round', { n: r.number }) }}</span>
            <span class="ord-round__right">
              <span class="ord-round__time">{{ roundTime(r) }}</span>
              <button type="button" class="ord-reprint" :aria-label="t('orders.print.reprint', { n: r.number })" data-testid="reprint" @click="emit('reprint', r.id)">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>
              </button>
            </span>
          </div>
          <p v-if="r.note" class="ord-round__note" data-testid="round-note">{{ r.note }}</p>
          <div v-for="ln in r.lines" :key="ln.id" class="ord-line" :class="{ 'ord-line--off': ln.quantity === 0 }" data-testid="line">
            <span class="ord-line__qty">{{ qtyOf(ln) }}×</span>
            <span class="ord-line__main">
              <span class="ord-line__name">{{ ln.name }}</span>
              <span v-if="sub(ln)" class="ord-line__sub" data-testid="line-sub">{{ sub(ln) }}</span>
              <span v-if="ln.quantity > 0 && cancelledCount(ln) > 0" class="ord-line__muted" data-testid="part-cancelled">{{ partNote(ln) }}</span>
              <span v-if="ln.quantity > 0 && ln.onTheHouse" class="ord-line__muted" data-testid="discount">{{ t('orders.detail.onTheHouse') }}</span>
              <span v-else-if="ln.quantity > 0 && ln.discount > 0" class="ord-line__muted" data-testid="discount">{{ t('orders.detail.discount', { amount: money(ln.discount) }) }}</span>
              <span v-if="ln.quantity === 0" class="ord-line__pills">
                <span v-for="(c, i) in ln.cancelled" :key="i" class="ord-pill ord-pill--cancelled" data-testid="cancelled-pill">{{ cancelledPill(c) }}</span>
              </span>
              <span v-else-if="ln.held" class="ord-line__pills">
                <span class="ord-pill ord-pill--held">{{ t('orders.detail.onHold') }}</span>
                <button type="button" class="ord-fire" :disabled="busy" :aria-label="t('orders.detail.fireAria', { quantity: ln.quantity, name: ln.name })" data-testid="fire" @click="emit('fire', [ln.id])">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3c1 3 4.5 4.8 4.5 9a4.5 4.5 0 0 1-9 0c0-1.7.8-3 1.7-4 .2 1.4 1 2.3 1.8 2.3 0-2.8-.6-5 1-7.3z" /></svg>{{ t('orders.detail.fire') }}
                </button>
              </span>
            </span>
            <span class="ord-line__total">{{ lineMoney(ln) }}</span>
            <button v-if="ln.quantity > 0" type="button" class="ord-pencil" :aria-label="t('orders.detail.change', { name: ln.name })" data-testid="change-line" @click="emit('change-line', ln, { id: r.id, number: r.number, sentAt: r.sentAt })">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z" /><path d="M13.5 6.5l4 4" /></svg>
            </button>
            <span v-else class="ord-line__spacer" />
          </div>
        </div>
      </section>

      <section class="ord-card" :aria-label="t('orders.detail.payment')" data-testid="payment">
        <component :is="wide ? 'h3' : 'h2'">{{ t('orders.detail.payment') }}</component>
        <div class="ord-pay__figures">
          <div><span>{{ t('orders.detail.total') }}</span><strong data-testid="pay-total">{{ money(order.total) }}</strong></div>
          <div><span>{{ t('orders.detail.paidSoFar') }}</span><strong class="ord-pay__paid" data-testid="pay-paid">{{ money(order.paid) }}</strong></div>
          <div v-if="order.due < 0"><span>{{ t('orders.detail.giveBack') }}</span><strong class="ord-pay__due" data-testid="pay-back">{{ money(-order.due) }}</strong></div>
          <div v-else><span>{{ t('orders.detail.due') }}</span><strong class="ord-pay__due" data-testid="pay-due">{{ money(order.due) }}</strong></div>
        </div>
        <div class="ord-pay__bar"><div :style="{ width: `${pct}%` }" /></div>
        <div v-if="order.payments.length" class="ord-pay__list">
          <div v-for="p in order.payments" :key="p.id" class="ord-pay__row" data-testid="payment-row">
            <span class="ord-pay__what"><span>{{ methodLabel(p.method) }}</span><small>{{ paymentSub(p) }}</small></span>
            <strong>{{ money(p.amount) }}</strong>
          </div>
        </div>
        <template v-if="closeTable && order.due <= 0">
          <button type="button" class="ord-secondary ord-detail__close" :disabled="closing" data-testid="close-table" @click="close">
            {{ closing ? t('orders.close.busy') : t('orders.close.action') }}
          </button>
          <p v-if="closeError" class="ord-ci__error" role="alert" data-testid="close-error">{{ closeError }}</p>
        </template>
      </section>

      <section class="ord-card ord-card--guests" :aria-label="t('orders.guests.title')">
        <component :is="wide ? 'h3' : 'h2'">{{ t('orders.guests.title') }}</component>
        <GuestCounters :adults="order.adults" :children="order.children" :min-total="1" variant="detail" :disabled="busy" @update="emit('guests', $event)" />
      </section>
    </div>
  </div>
</template>
