<script setup>
import { computed, ref, watch } from 'vue'
import PrintFailures from '../../components/PrintFailures.vue'
import TicketPreview from './TicketPreview.vue'
import { t, plural } from '../../lib/i18n.js'
import { familyColor, familyLabel, money, siteNameOf } from './labels.js'
import { ticketsFor } from './billTicket.js'
import { pickBillPrinter, receiptPrinters, rememberBillPrinter } from './useOrdersPrint.js'

// Print the bill (PrintBill on the phone; PrintBillWeb on the tablet — options on the left, preview and Print on the
// right; the done state replaces the body). The tickets are `billTicket.ticketsFor` models: the preview below renders
// the same model the canvas is drawn from. The printer list is the board's active receipt printers, names only (no
// status: nothing reliable to show); the choice is remembered on this device. After the first ticket reaches the
// queue the order is stamped `bill-printed`, once.
const props = defineProps({
  order: { type: Object, required: true },
  board: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  write: { type: Function, required: true },
  printBill: { type: Function, required: true }, // (models, {printerId, copies, onFirstQueued}) → {queued, failed}
  printFailures: { type: Array, default: () => [] },
})
const emit = defineEmits(['back', 'view', 'dismiss-failure'])

const o = computed(() => props.order)
const siteName = siteNameOf()
const tableName = computed(() => o.value.table.name)
const fams = computed(() => (o.value.families || []).filter((f) => f.itemCount > 0))
const labelOf = (f) => f.label || familyLabel(f.n)

const mode = ref(fams.value.length > 1 ? 'family' : 'one')
watch(() => fams.value.length, (n) => { if (n <= 1 && mode.value === 'family') mode.value = 'one' })

const deselected = ref(new Set()) // families un-ticked (a family that appears later starts ticked)
const selected = computed(() => fams.value.filter((f) => !deselected.value.has(f.n)).map((f) => f.n))
const allTicked = computed(() => selected.value.length === fams.value.length)
function toggleFamily(n) {
  const next = new Set(deselected.value)
  if (next.has(n)) next.delete(n)
  else next.add(n)
  deselected.value = next
  idx.value = 0
}
function toggleAll() {
  deselected.value = allTicked.value ? new Set(fams.value.map((f) => f.n)) : new Set()
  idx.value = 0
}

const groupByFamily = ref(true)
const showPayments = ref(true)
const copies = ref(1)

const tickets = computed(() => ticketsFor(o.value, {
  mode: mode.value,
  familyNs: selected.value,
  groupByFamily: groupByFamily.value,
  showPayments: showPayments.value,
}))
const idx = ref(0)
const ticket = computed(() => tickets.value[Math.min(idx.value, Math.max(0, tickets.value.length - 1))] || null)
const pageIndex = computed(() => Math.min(idx.value, Math.max(0, tickets.value.length - 1)))
function setMode(m) {
  mode.value = m
  idx.value = 0
}

// ── printer ──────────────────────────────────────────────────────────────────────────────────────────────────────
const printers = computed(() => receiptPrinters(props.board))
const chosenId = ref(null)
const printer = computed(() => printers.value.find((p) => p.id === chosenId.value) || pickBillPrinter(printers.value))
function choose(p) {
  chosenId.value = p.id
  rememberBillPrinter(p.id)
}

const count = computed(() => tickets.value.length * copies.value)
const busy = ref(false)
const done = ref(null)
const canPrint = computed(() => Boolean(printer.value) && tickets.value.length > 0 && !busy.value)
const printLabel = computed(() => {
  if (!printer.value) return t('orders.bill.noPrinterBtn')
  if (!tickets.value.length) return t('orders.bill.pickFamily')
  if (busy.value) return t('orders.bill.busy')
  return plural('orders.bill.print', count.value, { printer: printer.value.name })
})

function familiesPhrase(labels) {
  if (labels.length === 1) return t('orders.bill.familyOne', { label: labels[0] })
  return t('orders.bill.familiesMany', { list: labels.slice(0, -1).join(', '), last: labels[labels.length - 1] })
}

async function print() {
  if (!canPrint.value) return
  const p = printer.value
  const models = tickets.value
  const doneMode = mode.value
  const labels = models.map((m) => m.familyLabel).filter(Boolean)
  rememberBillPrinter(p.id)
  busy.value = true
  let r
  try {
    r = await props.printBill(models, {
      printerId: p.id,
      copies: copies.value,
      onFirstQueued: () => props.write('post', `/orders/${o.value.id}/bill-printed`),
    })
  } catch {
    r = { queued: 0, failed: models.length * copies.value }
  } finally {
    busy.value = false
  }
  if (!r || r.queued === 0) return // the failures list says which tickets did not make it, each with Print again
  let text
  if (doneMode === 'family') text = t(labels.length > 1 ? 'orders.bill.doneFamilies' : 'orders.bill.doneFamily', { families: familiesPhrase(labels), printer: p.name })
  else text = t('orders.bill.doneOne', { name: tableName.value, printer: p.name })
  done.value = { title: plural('orders.bill.doneTitle', r.queued), text }
}

function chipOf(f) {
  if (f.due <= 0) return { key: 'paid', text: t('orders.pay.chipPaid') }
  return { key: 'due', text: t('orders.pay.chipDue', { amount: money(f.due) }) }
}
</script>

<template>
  <section class="ord-pb" :class="{ 'ord-pb--wide': wide }" data-testid="print-bill">
    <header class="ord-pv__head ord-pb__head">
      <div class="ord-pv__titlebar">
        <button type="button" class="ord-back" :aria-label="t('orders.bill.back', { name: tableName })" data-testid="bill-back" @click="emit('back')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
        </button>
        <div class="ord-pv__title">
          <span data-testid="bill-kicker">{{ t('orders.bill.kicker', { name: tableName, total: money(order.total), paid: money(order.paid) }) }}</span>
          <h1 id="ord-pb-title">{{ t('orders.bill.title') }}</h1>
        </div>
      </div>
    </header>

    <div v-if="done" role="status" class="ord-pv__done" :class="{ 'ord-pv__done--cover': !wide }" data-testid="bill-done">
      <div class="ord-pv__tick" aria-hidden="true">
        <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>
      </div>
      <h2 data-testid="bill-done-title">{{ done.title }}</h2>
      <p data-testid="bill-done-text">{{ done.text }}</p>
      <PrintFailures v-if="printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />
      <div class="ord-pv__donebtns">
        <button type="button" class="ord-primary" data-testid="bill-take-payment" @click="emit('view', 'pay')">{{ t('orders.bill.takePayment') }}</button>
        <button type="button" class="ord-secondary" data-testid="bill-back-table" @click="emit('back')">{{ t('orders.bill.backTable', { name: tableName }) }}</button>
        <button type="button" class="ord-pb__again" data-testid="bill-again" @click="done = null">{{ t('orders.bill.again') }}</button>
      </div>
    </div>

    <div v-else class="ord-pb__main">
      <div class="ord-pb__left">
        <PrintFailures v-if="printFailures.length" :failures="printFailures" @dismiss="emit('dismiss-failure', $event)" />
        <section class="ord-pb__what" :aria-label="t('orders.bill.what')">
          <div v-if="fams.length > 1" role="tablist" :aria-label="t('orders.bill.layout')" class="ord-seg ord-pb__tabs">
            <button type="button" role="tab" :class="{ 'ord-seg--on': mode === 'one' }" :aria-selected="mode === 'one' ? 'true' : 'false'" data-testid="mode-one" @click="setMode('one')">{{ t('orders.bill.one') }}</button>
            <button type="button" role="tab" :class="{ 'ord-seg--on': mode === 'family' }" :aria-selected="mode === 'family' ? 'true' : 'false'" data-testid="mode-family" @click="setMode('family')">{{ t('orders.bill.perFamily', { n: fams.length }) }}</button>
          </div>
          <div v-if="mode === 'family'" class="ord-pb__card ord-pb__families">
            <div class="ord-pb__famhead">
              <span>{{ t('orders.bill.families') }}</span>
              <button type="button" class="ord-link" data-testid="toggle-all" @click="toggleAll">{{ allTicked ? t('orders.bill.clear') : t('orders.bill.selectAll') }}</button>
            </div>
            <label v-for="f in fams" :key="f.n" class="ord-pb__famrow" data-testid="family-row">
              <input type="checkbox" :checked="selected.includes(f.n)" data-testid="family-tick" @change="toggleFamily(f.n)">
              <span class="ord-pv__avatar ord-pb__avatar" :style="{ background: familyColor(f.n) }" aria-hidden="true">{{ labelOf(f) }}</span>
              <span class="ord-pb__famtext">
                <strong>{{ t('orders.bill.family', { label: labelOf(f), total: money(f.total) }) }}</strong>
                <small>{{ plural('orders.pay.items', f.itemCount) }}</small>
              </span>
              <span class="ord-pv__chip" :class="`ord-pv__chip--${chipOf(f).key}`" data-testid="family-chip">{{ chipOf(f).text }}</span>
            </label>
          </div>
        </section>

        <section class="ord-pb__card ord-pb__options" :aria-label="t('orders.bill.options')">
          <label v-if="mode === 'one' && fams.length > 1" class="ord-pb__opt" data-testid="opt-group">
            <span><span>{{ t('orders.bill.group') }}</span><small>{{ t('orders.bill.groupHint') }}</small></span>
            <input v-model="groupByFamily" type="checkbox" data-testid="group-tick">
          </label>
          <label class="ord-pb__opt" data-testid="opt-payments">
            <span><span>{{ t('orders.bill.payments') }}</span><small>{{ t('orders.bill.paymentsHint') }}</small></span>
            <input v-model="showPayments" type="checkbox" data-testid="payments-tick">
          </label>
          <div class="ord-pb__opt">
            <span>{{ t('orders.bill.copies') }}</span>
            <span class="ord-pb__stepper">
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="copies <= 1" :aria-label="t('orders.bill.fewerCopies')" data-testid="copies-less" @click="copies = Math.max(1, copies - 1)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
              </button>
              <strong data-testid="copies">{{ copies }}</strong>
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="copies >= 3" :aria-label="t('orders.bill.moreCopies')" data-testid="copies-more" @click="copies = Math.min(3, copies + 1)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
              </button>
            </span>
          </div>
        </section>

        <section v-if="!wide" class="ord-pb__previewwrap" :aria-label="t('orders.bill.preview')">
          <div class="ord-pb__previewhead">
            <span class="ord-pb__caps">{{ t('orders.bill.preview') }}</span>
            <div v-if="tickets.length > 1" class="ord-pb__pager">
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="pageIndex <= 0" :aria-label="t('orders.bill.prev')" data-testid="pager-prev" @click="idx = pageIndex - 1"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg></button>
              <span data-testid="pager">{{ t('orders.bill.pager', { i: pageIndex + 1, n: tickets.length }) }}</span>
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="pageIndex >= tickets.length - 1" :aria-label="t('orders.bill.next')" data-testid="pager-next" @click="idx = pageIndex + 1"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7" /></svg></button>
            </div>
          </div>
          <p v-if="!ticket" class="ord-pb__none" data-testid="no-tickets">{{ t('orders.bill.none') }}</p>
          <TicketPreview v-else :ticket="ticket" :site-name="siteName" />
        </section>

        <section class="ord-pb__printers" :aria-label="t('orders.bill.printer')">
          <span class="ord-pb__caps">{{ t('orders.bill.printer') }}</span>
          <p v-if="!printers.length" class="ord-note ord-note--warn" data-testid="no-printer"><span>{{ t('orders.bill.noPrinter') }}</span></p>
          <div v-else class="ord-pb__plist">
            <button
              v-for="p in printers"
              :key="p.id"
              type="button"
              class="ord-pb__printer"
              :class="{ 'ord-pb__printer--on': printer && printer.id === p.id }"
              :aria-pressed="printer && printer.id === p.id ? 'true' : 'false'"
              data-testid="printer"
              @click="choose(p)"
            >{{ p.name }}</button>
          </div>
        </section>
      </div>

      <aside v-if="wide" class="ord-pb__right" :aria-label="t('orders.bill.preview')">
        <div class="ord-pb__rightscroll">
          <div class="ord-pb__previewhead">
            <span class="ord-pb__caps">{{ t('orders.bill.preview') }}</span>
            <div v-if="tickets.length > 1" class="ord-pb__pager">
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="pageIndex <= 0" :aria-label="t('orders.bill.prev')" data-testid="pager-prev" @click="idx = pageIndex - 1"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg></button>
              <span data-testid="pager">{{ t('orders.bill.pager', { i: pageIndex + 1, n: tickets.length }) }}</span>
              <button type="button" class="ord-round-btn ord-pb__step" :disabled="pageIndex >= tickets.length - 1" :aria-label="t('orders.bill.next')" data-testid="pager-next" @click="idx = pageIndex + 1"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7" /></svg></button>
            </div>
          </div>
          <p v-if="!ticket" class="ord-pb__none" data-testid="no-tickets">{{ t('orders.bill.none') }}</p>
          <TicketPreview v-else :ticket="ticket" :site-name="siteName" :wide="true" />
        </div>
        <div class="ord-pb__foot">
          <button type="button" class="ord-primary ord-pb__print" :disabled="!canPrint" data-testid="bill-print" @click="print">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>{{ printLabel }}
          </button>
        </div>
      </aside>
    </div>

    <div v-if="!wide && !done" class="ord-pb__foot">
      <button type="button" class="ord-primary ord-pb__print" :disabled="!canPrint" data-testid="bill-print" @click="print">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>{{ printLabel }}
      </button>
    </div>
  </section>
</template>
