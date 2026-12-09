<script setup>
import { computed, ref, watch } from 'vue'
import PaySheet from './PaySheet.vue'
import PrintFailures from '../../components/PrintFailures.vue'
import { t, plural } from '../../lib/i18n.js'
import { familyColor, familyLabel, money, timeLabel } from './labels.js'
import { shares as splitShares } from './money.js'
import { ticketsFor } from './billTicket.js'
import { pickBillPrinter, receiptPrinters } from './useOrdersPrint.js'

// Take payment (Payment on the phone; PaymentWeb on the tablet — bills on the left, the pay sheet / done state / an
// idle hint in the right-hand panel). Every figure is the payload's: totals, paid, dues, per-family dues and the split
// are read, never summed here. The only arithmetic is the even-split CALCULATOR before a first share is paid, which
// mirrors `OrderMoney::shares` (and the server re-checks the share amount).
const props = defineProps({
  order: { type: Object, required: true },
  board: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  write: { type: Function, required: true },
  printBill: { type: Function, required: true }, // (models, {printerId, copies}) → {queued, failed}
  closeTable: { type: Function, required: true }, // () → {ok, message}
  printFailures: { type: Array, default: () => [] },
})
const emit = defineEmits(['back', 'toast', 'refresh', 'dismiss-failure'])

const o = computed(() => props.order)
const tableName = computed(() => o.value.table.name)
const families = computed(() => o.value.families || [])

const kicker = computed(() => {
  const base = t('orders.pay.kicker', {
    name: tableName.value,
    adults: plural('orders.tile.adults', o.value.adults || 0),
    children: plural('orders.tile.children', o.value.children || 0),
  })
  return props.wide && o.value.seatedAt ? `${base} · ${t('orders.pay.seated', { time: timeLabel(o.value.seatedAt) })}` : base
})
const settled = computed(() => o.value.due <= 0)

// ── tabs ─────────────────────────────────────────────────────────────────────────────────────────────────────────
const tab = ref(families.value.length > 1 ? 'family' : 'whole')

// ── family cards ─────────────────────────────────────────────────────────────────────────────────────────────────
const open = ref({})
function familyLines(n) {
  const out = []
  for (const r of o.value.rounds || []) for (const ln of r.lines || []) if (ln.family === n && ln.quantity > 0) out.push(ln)
  return out
}
function familySub(f) {
  if (!f.itemCount) return t('orders.pay.noItems')
  let sub = plural('orders.pay.items', f.itemCount)
  if (f.due > 0 && f.due < f.total) sub += t('orders.pay.paidSoFar', { amount: money(f.total - f.due) })
  if (f.due <= 0 && f.total > 0) {
    const own = (o.value.payments || []).filter((p) => p.family === f.n)
    sub += ` · ${own.length ? own.map((p) => `${t(`orders.pay.method.${p.method}`)} ${money(p.amount)}`).join(', ') : t('orders.pay.paidWithTable')}`
  }
  return sub
}
function chip(f) {
  if (!f.total) return { key: 'empty', text: t('orders.pay.chipEmpty') }
  if (f.due <= 0) return { key: 'paid', text: t('orders.pay.chipPaid') }
  return { key: 'due', text: t('orders.pay.chipDue', { amount: money(f.due) }) }
}
const labelOf = (f) => f.label || familyLabel(f.n)
const dueFamilies = computed(() => families.value.filter((f) => f.due > 0).length)

// ── even split ───────────────────────────────────────────────────────────────────────────────────────────────────
const splitOn = ref(false)
const splitN = ref(2)
const split = computed(() => o.value.split || null)
const showSplit = computed(() => Boolean(split.value) || splitOn.value)
const splitCount = computed(() => (split.value ? split.value.count : splitN.value))
const shareRows = computed(() => {
  if (split.value) {
    const paid = new Set(split.value.paidIndexes || [])
    return split.value.shares.map((amount, i) => ({ index: i + 1, amount, paid: paid.has(i + 1) }))
  }
  return splitShares(Math.max(0, o.value.due), splitN.value).map((amount, i) => ({ index: i + 1, amount, paid: false }))
})
const splitNote = computed(() => (split.value
  ? t('orders.pay.splitLocked', { base: money(split.value.base), n: split.value.count })
  : t('orders.pay.splitCalc', { base: money(Math.max(0, o.value.due)), n: splitN.value })))
function stepSplit(d) {
  if (split.value) return
  splitN.value = Math.max(2, Math.min(8, splitN.value + d))
}

// ── the pay sheet ────────────────────────────────────────────────────────────────────────────────────────────────
/** null | { scope, expectedDue } — snapshotted when the sheet opens, so what is sent is what was shown. */
const paying = ref(null)
const done = ref(null)
function openPay(scope) {
  done.value = null
  paying.value = { scope, expectedDue: o.value.due }
}
const payFamily = (f) => openPay({ kind: 'family', n: f.n, label: labelOf(f), due: f.due })
const payTable = () => openPay({ kind: 'table', due: o.value.due })
const payShare = (row) => openPay({ kind: 'share', index: row.index, count: splitCount.value, amount: row.amount })

function receiptModels(order, scope) {
  return scope.kind === 'family'
    ? ticketsFor(order, { mode: 'family', familyNs: [scope.n], groupByFamily: true, showPayments: true })
    : ticketsFor(order, { mode: 'one', groupByFamily: true, showPayments: true })
}

/** Print a receipt for `scope` on the remembered bill printer. Resolves 'queued' | 'failed' | 'noPrinter'. */
async function printReceipt(order, scope) {
  const printer = pickBillPrinter(receiptPrinters(props.board))
  if (!printer) return 'noPrinter'
  try {
    const r = await props.printBill(receiptModels(order, scope), { printerId: printer.id, copies: 1 })
    return r && r.queued > 0 ? 'queued' : 'failed'
  } catch {
    return 'failed'
  }
}

async function onPaid({ data, amount, receipt }) {
  const scope = paying.value.scope
  paying.value = null
  const change = data && typeof data.change === 'number' ? data.change : null
  done.value = { scope, amount, change, receipt: receipt ? 'pending' : 'none' }
  if (!receipt) return
  const state = await printReceipt(data || o.value, scope)
  if (done.value && done.value.scope === scope) done.value = { ...done.value, receipt: state }
}
function onChanged() {
  paying.value = null
  emit('toast', { text: t('orders.pay.changed'), tone: 'error' })
  emit('refresh')
}
function onGone(message) {
  paying.value = null
  if (message) emit('toast', { text: message, tone: 'error' })
}

const doneTitle = computed(() => {
  const d = done.value
  if (!d) return ''
  const amount = money(d.amount)
  if (d.scope.kind === 'family') return t('orders.pay.done.titleFamily', { label: d.scope.label, amount })
  if (d.scope.kind === 'share') return t('orders.pay.done.titleShare', { index: d.scope.index, amount })
  return t('orders.pay.done.titleTable', { name: tableName.value, amount })
})
const doneText = computed(() => {
  const d = done.value
  if (!d) return ''
  let text = d.change > 0 ? t('orders.pay.done.change', { amount: money(d.change) }) : ''
  text += settled.value
    ? t('orders.pay.done.paidInFull', { name: tableName.value })
    : t('orders.pay.done.stillDue', { amount: money(o.value.due), name: tableName.value })
  if (d.receipt === 'queued') text += t('orders.pay.done.receiptQueued')
  else if (d.receipt === 'pending') text += t('orders.pay.done.receiptPending')
  else if (d.receipt === 'noPrinter') text += t('orders.pay.done.receiptNoPrinter')
  return text
})

// family card "Print receipt": that family's ticket with its payments
async function familyReceipt(f) {
  const state = await printReceipt(o.value, { kind: 'family', n: f.n })
  if (state === 'queued') emit('toast', { text: t('orders.pay.receiptQueued', { label: labelOf(f) }), tone: 'info' })
  else if (state === 'noPrinter') emit('toast', { text: t('orders.pay.noPrinter'), tone: 'error' })
}

// ── payments so far ──────────────────────────────────────────────────────────────────────────────────────────────
const confirmRemove = ref(null)
const removing = ref(false)
function whoOf(p) {
  if (p.family != null) return t('orders.pay.whoFamily', { label: familyLabel(p.family) })
  if (p.shareIndex != null && p.shareCount != null) return t('orders.pay.whoShare', { index: p.shareIndex, count: p.shareCount })
  return t('orders.pay.whoTable')
}
async function removePayment(p) {
  if (removing.value) return
  removing.value = true
  let out
  try {
    out = await props.write('delete', `/payments/${p.id}`)
  } finally {
    removing.value = false
  }
  confirmRemove.value = null
  if (!out.ok) emit('toast', { text: out.message, tone: 'error' })
}
// a payment that vanished (voided elsewhere) cannot stay half-confirmed
watch(() => (o.value.payments || []).map((p) => p.id).join(','), () => {
  if (confirmRemove.value !== null && !(o.value.payments || []).some((p) => p.id === confirmRemove.value)) confirmRemove.value = null
})

// ── close ────────────────────────────────────────────────────────────────────────────────────────────────────────
const closeError = ref('')
const closing = ref(false)
async function close() {
  if (closing.value) return
  closing.value = true
  closeError.value = ''
  try {
    const out = await props.closeTable()
    if (out && !out.ok && out.message) closeError.value = out.message
  } finally {
    closing.value = false
  }
}
watch(settled, (v) => { if (!v) closeError.value = '' })
</script>

<template>
  <section class="ord-pv" :class="{ 'ord-pv--wide': wide }" data-testid="payment-view">
    <header class="ord-pv__head">
      <div class="ord-pv__titlebar">
        <button type="button" class="ord-back" :aria-label="t('orders.pay.back', { name: tableName })" data-testid="pay-back" @click="emit('back')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
        </button>
        <div class="ord-pv__title">
          <span data-testid="pay-kicker">{{ kicker }}</span>
          <h1 id="ord-pv-title">{{ t('orders.pay.title') }}</h1>
        </div>
        <div v-if="wide" class="ord-pv__figwrap">
          <div class="ord-pv__figures">
            <div><span>{{ t('orders.pay.total') }}</span><strong data-testid="fig-total">{{ money(order.total) }}</strong></div>
            <div><span>{{ t('orders.pay.paid') }}</span><strong class="ord-pv__paid" data-testid="fig-paid">{{ money(order.paid) }}</strong></div>
            <div :class="settled ? 'ord-pv__fig--ok' : 'ord-pv__fig--due'">
              <span>{{ order.due < 0 ? t('orders.pay.giveBackLabel') : t('orders.pay.due') }}</span>
              <strong data-testid="fig-due">{{ money(Math.abs(order.due)) }}</strong>
            </div>
          </div>
        </div>
      </div>
      <div v-if="!wide" class="ord-pv__figures">
        <div><span>{{ t('orders.pay.total') }}</span><strong data-testid="fig-total">{{ money(order.total) }}</strong></div>
        <div><span>{{ t('orders.pay.paid') }}</span><strong class="ord-pv__paid" data-testid="fig-paid">{{ money(order.paid) }}</strong></div>
        <div :class="settled ? 'ord-pv__fig--ok' : 'ord-pv__fig--due'">
          <span>{{ order.due < 0 ? t('orders.pay.giveBackLabel') : t('orders.pay.due') }}</span>
          <strong data-testid="fig-due">{{ money(Math.abs(order.due)) }}</strong>
        </div>
      </div>
      <div v-if="!wide" role="tablist" :aria-label="t('orders.pay.tabs')" class="ord-seg ord-pv__tabs">
        <button type="button" role="tab" :class="{ 'ord-seg--on': tab === 'family' }" :aria-selected="tab === 'family' ? 'true' : 'false'" data-testid="tab-family" @click="tab = 'family'">{{ t('orders.pay.byFamily', { n: families.length }) }}</button>
        <button type="button" role="tab" :class="{ 'ord-seg--on': tab === 'whole' }" :aria-selected="tab === 'whole' ? 'true' : 'false'" data-testid="tab-whole" @click="tab = 'whole'">{{ t('orders.pay.whole') }}</button>
      </div>
    </header>

    <div class="ord-pv__main">
      <div class="ord-pv__bills">
        <div v-if="wide" role="tablist" :aria-label="t('orders.pay.tabs')" class="ord-seg">
          <button type="button" role="tab" :class="{ 'ord-seg--on': tab === 'family' }" :aria-selected="tab === 'family' ? 'true' : 'false'" data-testid="tab-family" @click="tab = 'family'">{{ t('orders.pay.byFamily', { n: families.length }) }}</button>
          <button type="button" role="tab" :class="{ 'ord-seg--on': tab === 'whole' }" :aria-selected="tab === 'whole' ? 'true' : 'false'" data-testid="tab-whole" @click="tab = 'whole'">{{ t('orders.pay.whole') }}</button>
        </div>

        <PrintFailures v-if="printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />

        <template v-if="tab === 'family'">
          <section v-for="f in families" :key="f.n" class="ord-pv__card" :aria-label="t('orders.pay.familyAria', { label: labelOf(f) })" data-testid="family-card">
            <div class="ord-pv__cardtop">
              <span class="ord-pv__avatar" :style="{ background: familyColor(f.n) }" aria-hidden="true">{{ labelOf(f) }}</span>
              <div class="ord-pv__cardtitle">
                <strong>{{ t('orders.pay.family', { label: labelOf(f), total: money(f.total) }) }}</strong>
                <span data-testid="family-sub">{{ familySub(f) }}</span>
              </div>
              <span class="ord-pv__chip" :class="`ord-pv__chip--${chip(f).key}`" data-testid="family-chip">{{ chip(f).text }}</span>
            </div>
            <div class="ord-pv__cardbtns">
              <button type="button" class="ord-pv__ghost" :aria-expanded="open[f.n] ? 'true' : 'false'" data-testid="family-items" @click="open = { ...open, [f.n]: !open[f.n] }">
                {{ open[f.n] ? t('orders.pay.hideItems') : t('orders.pay.showItems') }}
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :style="{ transform: open[f.n] ? 'rotate(180deg)' : 'none' }"><path d="M6 9l6 6 6-6" /></svg>
              </button>
              <button v-if="f.due > 0" type="button" class="ord-pv__pay" data-testid="family-pay" @click="payFamily(f)">{{ t('orders.pay.payAmount', { amount: money(f.due) }) }}</button>
              <button v-else-if="f.total > 0" type="button" class="ord-pv__ghost ord-pv__grow" data-testid="family-receipt" @click="familyReceipt(f)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>{{ t('orders.pay.printReceipt') }}
              </button>
            </div>
            <div v-if="open[f.n]" class="ord-pv__items" data-testid="family-lines">
              <div v-for="ln in familyLines(f.n)" :key="ln.id" class="ord-pv__item">
                <span>{{ ln.quantity }}× {{ ln.name }}</span>
                <strong>{{ money(ln.total) }}</strong>
              </div>
            </div>
          </section>
          <button v-if="dueFamilies > 1" type="button" class="ord-pv__payall" data-testid="pay-all" @click="payTable">{{ t('orders.pay.payAll', { amount: money(order.due) }) }}</button>
        </template>

        <section v-else class="ord-pv__card" :aria-label="t('orders.pay.wholeAria')" data-testid="whole-card">
          <div class="ord-pv__wholehead">
            <strong>{{ t('orders.pay.wholeTitle', { name: tableName, total: money(order.total) }) }}</strong>
            <span>{{ t('orders.pay.wholePaid', { amount: money(order.paid) }) }}</span>
          </div>
          <template v-if="order.due > 0">
            <button type="button" class="ord-pv__paybig" data-testid="pay-table" @click="payTable">{{ t('orders.pay.payAmount', { amount: money(order.due) }) }}</button>
            <div class="ord-pv__split">
              <div class="ord-pv__splithead">
                <span>{{ t('orders.pay.splitTitle') }}</span>
                <button v-if="!showSplit" type="button" class="ord-pv__ghost" data-testid="split-start" @click="splitOn = true">{{ t('orders.pay.splitStart') }}</button>
                <div v-else class="ord-pv__stepper" :aria-label="split ? t('orders.pay.splitLockedAria', { n: split.count }) : null">
                  <button type="button" class="ord-round-btn" :disabled="Boolean(split) || splitN <= 2" :aria-label="t('orders.pay.fewer')" data-testid="split-less" @click="stepSplit(-1)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
                  </button>
                  <span data-testid="split-count">{{ plural('orders.pay.people', splitCount) }}</span>
                  <button type="button" class="ord-round-btn" :disabled="Boolean(split) || splitN >= 8" :aria-label="t('orders.pay.more')" data-testid="split-more" @click="stepSplit(1)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
                  </button>
                </div>
              </div>
              <div v-if="showSplit" class="ord-pv__shares">
                <div v-for="row in shareRows" :key="row.index" class="ord-pv__share" data-testid="share-row">
                  <span class="ord-pv__sharename">{{ t('orders.pay.share', { n: row.index }) }}</span>
                  <strong data-testid="share-amount">{{ money(row.amount) }}</strong>
                  <span v-if="row.paid" class="ord-pv__chip ord-pv__chip--paid" data-testid="share-paid">{{ t('orders.pay.sharePaid') }}</span>
                  <button v-else-if="row.amount > 0" type="button" class="ord-pv__sharepay" :aria-label="t('orders.pay.sharePayAria', { n: row.index, amount: money(row.amount) })" data-testid="share-pay" @click="payShare(row)">{{ t('orders.pay.sharePay') }}</button>
                </div>
                <p class="ord-pv__note" data-testid="split-note">{{ splitNote }}</p>
              </div>
            </div>
          </template>
          <div v-else class="ord-pv__paidfull" data-testid="paid-in-full">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>{{ t('orders.pay.paidInFull') }}
          </div>
        </section>

        <section class="ord-pv__card ord-pv__card--payments" :aria-label="t('orders.pay.payments')" data-testid="payments">
          <div class="ord-pv__payhead">
            <h2>{{ t('orders.pay.payments') }}</h2>
            <span>{{ money(order.paid) }}</span>
          </div>
          <p v-if="!(order.payments || []).length" class="ord-pv__empty" data-testid="no-payments">{{ t('orders.pay.noPayments') }}</p>
          <div v-for="p in order.payments" :key="p.id" class="ord-pv__payrow" data-testid="payment">
            <template v-if="confirmRemove === p.id">
              <span class="ord-pv__ask" data-testid="remove-ask">{{ t('orders.pay.removeAsk', { amount: money(p.amount) }) }}</span>
              <span class="ord-pv__askbtns">
                <button type="button" class="ord-pv__danger" :disabled="removing" data-testid="remove-yes" @click="removePayment(p)">{{ t('orders.pay.removeYes') }}</button>
                <button type="button" class="ord-pv__ghost" :disabled="removing" data-testid="remove-no" @click="confirmRemove = null">{{ t('orders.pay.removeNo') }}</button>
              </span>
            </template>
            <template v-else>
              <span class="ord-pv__paywhat"><span>{{ t(`orders.pay.method.${p.method}`) }} · {{ whoOf(p) }}</span><small>{{ timeLabel(p.at) }}</small></span>
              <span class="ord-pv__payamt">
                <strong>{{ money(p.amount) }}</strong>
                <button type="button" class="ord-pv__remove" :aria-label="t('orders.pay.remove')" data-testid="remove-payment" @click="confirmRemove = p.id">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
              </span>
            </template>
          </div>
        </section>

        <template v-if="settled">
          <button type="button" class="ord-pv__close" :disabled="closing" data-testid="close-link" @click="close">{{ closing ? t('orders.close.busy') : t('orders.close.link', { name: tableName }) }}</button>
          <p v-if="closeError" class="ord-ci__error" role="alert" data-testid="close-error">{{ closeError }}</p>
        </template>
      </div>

      <!-- tablet: the right-hand panel — the sheet, the done state, or the idle hint -->
      <aside v-if="wide" class="ord-pv__panel" :aria-label="t('orders.pay.title')">
        <PaySheet
          v-if="paying"
          :key="JSON.stringify(paying.scope)"
          :order-id="order.id"
          :scope="paying.scope"
          :expected-due="paying.expectedDue"
          :wide="true"
          :write="write"
          @close="paying = null"
          @paid="onPaid"
          @changed="onChanged"
          @gone="onGone"
        />
        <div v-else-if="done" role="status" class="ord-pv__done" data-testid="pay-done">
          <div class="ord-pv__tick" aria-hidden="true"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg></div>
          <h2 data-testid="done-title">{{ doneTitle }}</h2>
          <p data-testid="done-text">{{ doneText }}</p>
          <PrintFailures v-if="done.receipt === 'failed' && printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />
          <div class="ord-pv__donebtns">
            <button v-if="settled" type="button" class="ord-primary" :disabled="closing" data-testid="done-close" @click="close">{{ t('orders.pay.done.close', { name: tableName }) }}</button>
            <p v-if="settled && closeError" class="ord-ci__error" role="alert">{{ closeError }}</p>
            <button type="button" class="ord-secondary" data-testid="done-back" @click="done = null">{{ settled ? t('orders.pay.done.stay') : t('orders.pay.done.back') }}</button>
          </div>
        </div>
        <div v-else class="ord-pv__idle" data-testid="pay-idle">
          <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="5.5" width="19" height="13" rx="2" /><path d="M2.5 10h19M6.5 15h4" /></svg>
          <strong>{{ t('orders.pay.idleTitle') }}</strong>
          <span>{{ t('orders.pay.idleText') }}</span>
        </div>
      </aside>
    </div>

    <!-- phone: the sheet slides up; the done state covers the screen -->
    <template v-if="!wide">
      <div v-if="paying" class="ord-ci" data-testid="pay-sheet-wrap">
        <div class="ord-ci__scrim" aria-hidden="true" @click="paying = null" />
        <div role="dialog" aria-modal="true" aria-labelledby="ord-pay-title" class="ord-ci__box ord-pv__sheetbox">
          <PaySheet
            :key="JSON.stringify(paying.scope)"
            :order-id="order.id"
            :scope="paying.scope"
            :expected-due="paying.expectedDue"
            :write="write"
            @close="paying = null"
            @paid="onPaid"
            @changed="onChanged"
            @gone="onGone"
          />
        </div>
      </div>
      <div v-if="done" role="status" class="ord-pv__done ord-pv__done--cover" data-testid="pay-done">
        <div class="ord-pv__tick" aria-hidden="true"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg></div>
        <h2 data-testid="done-title">{{ doneTitle }}</h2>
        <p data-testid="done-text">{{ doneText }}</p>
        <PrintFailures v-if="done.receipt === 'failed' && printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />
        <div class="ord-pv__donebtns">
          <button v-if="settled" type="button" class="ord-primary" :disabled="closing" data-testid="done-close" @click="close">{{ t('orders.pay.done.close', { name: tableName }) }}</button>
          <p v-if="settled && closeError" class="ord-ci__error" role="alert">{{ closeError }}</p>
          <button type="button" class="ord-secondary" data-testid="done-back" @click="done = null">{{ settled ? t('orders.pay.done.stay') : t('orders.pay.done.back') }}</button>
        </div>
      </div>
    </template>
  </section>
</template>
