<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { money } from './labels.js'
import { parseEuros, tenderPresets } from './money.js'

// The pay sheet (Payment: a bottom sheet on the phone; PaymentWeb: the right-hand panel). One payment for one SCOPE:
//   { kind: 'family', n, label, due }    — that family's due
//   { kind: 'table', due }                — the whole table's due
//   { kind: 'share', index, count, amount } — one share of an even split, paid WHOLE (no "part of it")
// plus `expectedDue`: the table's due as the screen showed it when the sheet opened (the server answers 409 `changed`
// if it has moved since). The body carries integer cents only. The sheet does the write itself and reports:
//   paid({data, amount, receipt})  — 201; `data` is the refreshed order payload + {paymentId, change}
//   changed(message)               — 409 changed: the bill moved under the waiter
//   gone(message)                  — 404 / 409 closed: the table is not there any more
const props = defineProps({
  orderId: { type: Number, required: true },
  scope: { type: Object, required: true },
  expectedDue: { type: Number, required: true },
  wide: { type: Boolean, default: false },
  write: { type: Function, required: true },
})
const emit = defineEmits(['close', 'paid', 'changed', 'gone'])

const isShare = computed(() => props.scope.kind === 'share')
const due = computed(() => (isShare.value ? props.scope.amount : props.scope.due))

const partial = ref(false)
const amountText = ref('')
const method = ref('cash')
const tender = ref(null)
const receipt = ref('receipt')
const busy = ref(false)
const error = ref('')

const amount = computed(() => (partial.value ? parseEuros(amountText.value) : due.value))
const amountOk = computed(() => amount.value !== null && amount.value > 0 && amount.value <= due.value)
const isCash = computed(() => method.value === 'cash')
const presets = computed(() => (amountOk.value ? tenderPresets(amount.value) : []))
const change = computed(() => (isCash.value && tender.value !== null && amountOk.value ? tender.value - amount.value : null))
const canPay = computed(() => amountOk.value && (!isCash.value || tender.value !== null) && !busy.value)

const kicker = computed(() => {
  const s = props.scope
  if (s.kind === 'family') return t('orders.pay.sheet.kickerFamily', { label: s.label, amount: money(s.due) })
  if (s.kind === 'share') return t('orders.pay.sheet.kickerShare', { index: s.index, count: s.count, amount: money(s.amount) })
  return t('orders.pay.sheet.kickerTable', { amount: money(s.due) })
})
const title = computed(() => t('orders.pay.sheet.title', { amount: money(amountOk.value ? amount.value : 0) }))
const partialNote = computed(() => (amountOk.value
  ? t('orders.pay.sheet.rest', { amount: money(due.value - amount.value) })
  : t('orders.pay.sheet.upTo', { amount: money(due.value) })))
const confirmLabel = computed(() => {
  if (busy.value) return t('orders.pay.sheet.busy')
  if (!amountOk.value) return t('orders.pay.sheet.invalid')
  if (isCash.value && tender.value === null) return t('orders.pay.sheet.chooseCash')
  const params = { amount: money(amount.value), method: t(`orders.pay.sheet.methodWord.${method.value}`) }
  return t(receipt.value === 'receipt' ? 'orders.pay.sheet.confirmPrint' : 'orders.pay.sheet.confirm', params)
})

function togglePartial() {
  partial.value = !partial.value
  amountText.value = (due.value / 100).toFixed(2).replace('.', ',')
  tender.value = null
  error.value = ''
}
function onAmount(event) {
  amountText.value = event.target.value
  tender.value = null
  error.value = ''
}
function pickMethod(m) {
  method.value = m
  tender.value = null
  error.value = ''
}

async function confirm() {
  if (!canPay.value) return
  const body = { amount: amount.value, method: method.value, expectedDue: props.expectedDue }
  const s = props.scope
  if (s.kind === 'family') body.family = s.n
  else if (s.kind === 'share') body.share = { index: s.index, count: s.count }
  if (isCash.value) body.tendered = tender.value
  busy.value = true
  error.value = ''
  let out
  try {
    out = await props.write('post', `/orders/${props.orderId}/payments`, body)
  } finally {
    busy.value = false
  }
  if (out.ok) {
    emit('paid', { data: out.data, amount: body.amount, receipt: receipt.value === 'receipt' })
    return
  }
  if (out.status === 409 && out.code === 'changed') {
    emit('changed', out.message)
    return
  }
  if (out.status === 404 || (out.status === 409 && out.code === 'closed')) {
    emit('gone', out.message)
    return
  }
  const f = out.fields || {}
  error.value = f.amount || f.tendered || f.share || f.family || f.method || out.message
}

const closeBtn = ref(null)
onMounted(() => nextTick(() => closeBtn.value && closeBtn.value.focus && closeBtn.value.focus()))
</script>

<template>
  <div class="ord-paysheet" :class="{ 'ord-paysheet--wide': wide }" data-testid="pay-sheet">
    <div class="ord-paysheet__head">
      <div v-if="!wide" class="ord-ci__grip" aria-hidden="true" />
      <div class="ord-paysheet__titlebar">
        <div class="ord-paysheet__title">
          <span data-testid="sheet-kicker">{{ kicker }}</span>
          <h2 id="ord-pay-title" data-testid="sheet-title">{{ title }}</h2>
        </div>
        <button ref="closeBtn" type="button" class="ord-ci__close" :aria-label="t('orders.pay.sheet.cancel')" data-testid="sheet-close" @click="emit('close')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </div>
    </div>

    <div class="ord-paysheet__body">
      <div class="ord-paysheet__group">
        <div class="ord-paysheet__row">
          <span class="ord-paysheet__label">{{ t('orders.pay.sheet.amount') }}</span>
          <button v-if="!isShare" type="button" class="ord-link" data-testid="toggle-partial" @click="togglePartial">
            {{ partial ? t('orders.pay.sheet.full', { amount: money(due) }) : t('orders.pay.sheet.part') }}
          </button>
        </div>
        <div v-if="!partial" class="ord-paysheet__amount" data-testid="sheet-amount">{{ money(due) }}</div>
        <template v-else>
          <label class="ord-paysheet__input">
            <span aria-hidden="true">€</span>
            <span class="ord-sr">{{ t('orders.pay.sheet.partLabel') }}</span>
            <input type="text" inputmode="decimal" autocomplete="off" :value="amountText" data-testid="amount-input" @input="onAmount">
          </label>
          <span class="ord-paysheet__note" data-testid="partial-note">{{ partialNote }}</span>
        </template>
      </div>

      <fieldset class="ord-fieldset ord-paysheet__fieldset">
        <legend>{{ t('orders.pay.sheet.method') }}</legend>
        <div class="ord-paysheet__methods">
          <button
            v-for="m in ['cash', 'card', 'other']"
            :key="m"
            type="button"
            class="ord-paysheet__method"
            :class="{ 'ord-paysheet__method--on': method === m }"
            :aria-pressed="method === m ? 'true' : 'false'"
            :data-testid="`method-${m}`"
            @click="pickMethod(m)"
          >{{ t(`orders.pay.method.${m}`) }}</button>
        </div>
      </fieldset>

      <div v-if="isCash" class="ord-paysheet__group" data-testid="cash">
        <span class="ord-paysheet__label">{{ t('orders.pay.sheet.tendered') }}</span>
        <div class="ord-paysheet__tenders">
          <button
            v-for="p in presets"
            :key="p.cents"
            type="button"
            class="ord-paysheet__tender"
            :class="{ 'ord-paysheet__tender--on': tender === p.cents }"
            :aria-pressed="tender === p.cents ? 'true' : 'false'"
            data-testid="tender"
            @click="tender = p.cents"
          >{{ p.label === 'exact' ? t('orders.pay.sheet.exact', { amount: money(p.cents) }) : money(p.cents) }}</button>
        </div>
        <div class="ord-paysheet__change" :class="{ 'ord-paysheet__change--on': change !== null }">
          <span>{{ t('orders.pay.sheet.change') }}</span>
          <strong data-testid="change">{{ change === null ? '—' : money(change) }}</strong>
        </div>
      </div>

      <fieldset class="ord-fieldset ord-paysheet__fieldset">
        <legend>{{ t('orders.pay.sheet.receipt') }}</legend>
        <div class="ord-seg">
          <button type="button" :class="{ 'ord-seg--on': receipt === 'receipt' }" :aria-pressed="receipt === 'receipt' ? 'true' : 'false'" data-testid="receipt-yes" @click="receipt = 'receipt'">{{ t('orders.pay.sheet.receiptYes') }}</button>
          <button type="button" :class="{ 'ord-seg--on': receipt === 'none' }" :aria-pressed="receipt === 'none' ? 'true' : 'false'" data-testid="receipt-none" @click="receipt = 'none'">{{ t('orders.pay.sheet.receiptNone') }}</button>
        </div>
      </fieldset>
      <p v-if="error" class="ord-ci__error" role="alert" data-testid="sheet-error">{{ error }}</p>
    </div>

    <div class="ord-paysheet__foot">
      <button type="button" class="ord-primary ord-paysheet__confirm" :disabled="!canPay" data-testid="sheet-confirm" @click="confirm">{{ confirmLabel }}</button>
    </div>
  </div>
</template>
