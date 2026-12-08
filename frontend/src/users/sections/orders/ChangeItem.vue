<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { familyColor, familyLabel, money, timeLabel } from './labels.js'
import { parseEuros } from './money.js'
import {
  MAX_QUANTITY, REASON_KEYS, REASON_MAX, confirmLabel, discountLimit, isValid, moveAmount, nextFamily, reasonText, summary,
} from './change.js'

// Change a sent item (ChangeItem: a bottom sheet on the phone; ChangeItemWeb: a centred dialog on the tablet). Mode
// `change`: the quantity stepper opens AT the sent quantity, a reduction needs one of the six reasons, and two blocks
// the design does not draw (spec): the line's discount and the family it is charged to — both write at once and keep
// the sheet open. Mode `move`: some or all of the line to another OPEN table (never a free one). The line is re-found
// by id in the live order payload after every answer; every write goes through `write` (useOrders.write).
const props = defineProps({
  order: { type: Object, required: true },
  lineId: { type: Number, required: true },
  round: { type: Object, default: null }, // { number, sentAt } of the line's round when opened (the live one wins)
  board: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  write: { type: Function, required: true },
})
const emit = defineEmits(['close', 'toast', 'extra', 'refresh'])

const found = computed(() => {
  for (const r of props.order.rounds || []) for (const l of r.lines) if (l.id === props.lineId) return { line: l, round: r }
  return null
})
const line = computed(() => (found.value ? found.value.line : null))
const round = computed(() => (found.value ? found.value.round : props.round) || { number: 0, sentAt: null })
const busy = ref(false)

// a line that vanished (moved, or the order re-read without it) closes the sheet — but not in the middle of a write,
// whose own ending decides what to say
watch(line, (l) => { if (!busy.value && (!l || l.quantity < 1)) emit('close') })

// the quantity the sheet opened with: it is `expected` on the quantity write (a poll that moves the line under the
// sheet does not move it, so the server answers 409 `changed` instead of applying a change against a figure nobody saw)
const sent = ref(line.value ? line.value.quantity : 0)
const unit = computed(() => (line.value ? line.value.unit : 0))
const held = computed(() => Boolean(line.value && line.value.held))
const name = computed(() => (line.value ? line.value.name : ''))

const mode = ref('change')
const qty = ref(sent.value)
const reason = ref(null)
const otherText = ref('')
const moveQty = ref(sent.value)
const target = ref(null)

// ── header ─────────────────────────────────────────────────────────────────────────────────────────────────────
const kicker = computed(() => {
  const time = round.value.sentAt ? timeLabel(round.value.sentAt) : ''
  const base = props.wide
    ? t('orders.change.kickerTable', { name: props.order.table.name, n: round.value.number, time })
    : t('orders.change.kicker', { n: round.value.number, time })
  return held.value ? base + t('orders.change.onHold') : base
})
const each = computed(() => plural('orders.change.each', sent.value, { unit: money(unit.value) }))

// ── change ─────────────────────────────────────────────────────────────────────────────────────────────────────
const state = computed(() => ({ sent: sent.value, quantity: qty.value, unit: unit.value, held: held.value, reason: reason.value, otherText: otherText.value }))
const sum = computed(() => summary(state.value))
const reducing = computed(() => qty.value < sent.value)
const valid = computed(() => isValid(state.value))
const btnLabel = computed(() => (busy.value ? t('orders.change.busy') : confirmLabel(state.value)))
const reasons = computed(() => REASON_KEYS.map((key) => ({ key, label: t(`orders.change.reasons.${key}`), on: reason.value === key })))
const discountWarn = computed(() => line.value && line.value.discount > 0 && qty.value !== sent.value)
const errors = ref({})

/** A refusal: 409 `changed` / 404 close the sheet (the payload under it is stale); a 422 lands under its field. */
function refused(out, field) {
  if ((out.status === 409 && out.code === 'changed') || out.status === 404 || (out.status === 409 && out.code === 'closed')) {
    emit('toast', { text: out.message, tone: 'error' })
    if (out.status === 409 && out.code === 'changed') emit('refresh')
    emit('close')
    return
  }
  const fields = out.fields || {}
  if (out.status === 422 && fields[field]) errors.value = { [field]: fields[field] }
  else emit('toast', { text: out.message, tone: 'error' })
}

async function confirm() {
  if (!valid.value || busy.value || !line.value) return
  const diff = qty.value - sent.value
  const body = { quantity: qty.value, expected: sent.value }
  const why = diff < 0 ? reasonText(reason.value, otherText.value) : ''
  if (diff < 0) body.reason = why
  const what = { name: name.value, held: held.value }
  errors.value = {}
  // busy stays set until the answer is handled, so the "line vanished" watcher leaves the closing to this function
  busy.value = true
  try {
    const out = await props.write('put', `/lines/${props.lineId}/quantity`, body)
    if (!out.ok) return refused(out, diff < 0 ? 'reason' : 'quantity')
    if (out.data && out.data.printLineId != null) emit('extra', { lineId: out.data.printLineId, quantity: out.data.printQuantity })
    let text
    if (diff < 0) text = t('orders.change.toastCancelled', { n: -diff, name: what.name, reason: why })
    else text = t(what.held ? 'orders.change.toastAddedHeld' : 'orders.change.toastAdded', { n: diff, name: what.name })
    emit('toast', { text, tone: 'info' })
    emit('close')
  } finally {
    busy.value = false
  }
}

// ── discount ───────────────────────────────────────────────────────────────────────────────────────────────────
const limit = computed(() => (line.value ? discountLimit(line.value) : 0))
const amountText = ref('')
const cents = computed(() => parseEuros(amountText.value))
const amountOk = computed(() => cents.value !== null && cents.value > 0 && cents.value <= limit.value)
const discountState = computed(() => {
  if (!line.value) return ''
  if (line.value.onTheHouse) return t('orders.change.discount.onTheHouse')
  if (line.value.discount > 0) return t('orders.change.discount.current', { amount: money(line.value.discount) })
  return t('orders.change.discount.none')
})
const applyLabel = computed(() => (amountOk.value ? t('orders.change.discount.apply') : t('orders.change.discount.upTo', { max: money(limit.value) })))

async function lineWrite(path, body, field) {
  if (busy.value) return false
  errors.value = {}
  busy.value = true
  try {
    const out = await props.write('put', `/lines/${props.lineId}/${path}`, body)
    if (!out.ok) {
      refused(out, field)
      return false
    }
    if (!line.value || line.value.quantity < 1) emit('close')
    return true
  } finally {
    busy.value = false
  }
}
async function applyDiscount() {
  if (!amountOk.value) return
  if (await lineWrite('discount', { amount: cents.value }, 'amount')) amountText.value = ''
}
const onTheHouse = () => lineWrite('discount', { onTheHouse: true }, 'amount')
const removeDiscount = () => lineWrite('discount', { amount: 0 }, 'amount')

// ── family ─────────────────────────────────────────────────────────────────────────────────────────────────────
const families = computed(() => {
  const ns = (props.order.families || []).map((f) => f.n)
  if (line.value && !ns.includes(line.value.family)) ns.push(line.value.family)
  return ns.sort((a, b) => a - b)
})
const newFamily = computed(() => nextFamily(families.value.map((n) => ({ n }))))
function setFamily(n) {
  if (!line.value || n === line.value.family) return
  lineWrite('family', { family: n }, 'family')
}

// ── move ───────────────────────────────────────────────────────────────────────────────────────────────────────
const targets = computed(() => (props.board.orders || []).filter((o) => o.id !== props.order.id))
const targetTile = computed(() => targets.value.find((o) => o.id === target.value) || null)
watch(targets, () => { if (target.value !== null && !targetTile.value) target.value = null })
function tileSub(o) {
  if (o.state === 'seated') return t('orders.move.seated')
  return t(o.state === 'attention' ? 'orders.move.attention' : 'orders.move.ordered', { total: money(o.total) })
}
const partialBlocked = computed(() => Boolean(line.value && line.value.discount > 0 && moveQty.value < sent.value))
const moveSummary = computed(() => {
  const tile = targetTile.value
  if (!tile || !line.value) return ''
  const amount = moveAmount(line.value, moveQty.value)
  const text = t('orders.move.summary', {
    from: props.order.table.name,
    fromBefore: money(props.order.total),
    fromAfter: money(props.order.total - amount),
    to: tile.table.name,
    toBefore: money(tile.total),
    toAfter: money(tile.total + amount),
  })
  return held.value ? text + t('orders.move.staysHeld') : text
})
const moveDisabled = computed(() => busy.value || !targetTile.value || partialBlocked.value)
const moveLabel = computed(() => {
  if (partialBlocked.value) return t('orders.move.discountedWhole')
  if (!targetTile.value) return t('orders.move.pick')
  if (busy.value) return t('orders.change.busy')
  return t('orders.move.go', { n: moveQty.value, name: targetTile.value.table.name })
})

async function doMove() {
  if (moveDisabled.value) return
  const tile = targetTile.value
  const n = moveQty.value
  const what = { name: name.value, held: held.value }
  errors.value = {}
  busy.value = true
  try {
    const out = await props.write('post', `/lines/${props.lineId}/move`, { quantity: n, targetOrderId: tile.id })
    if (!out.ok) return refused(out, 'quantity')
    let text = t('orders.move.toast', { n, name: what.name, table: tile.table.name })
    if (what.held) text += t('orders.move.staysHeld')
    emit('toast', { text, tone: 'info' })
    emit('close')
  } finally {
    busy.value = false
  }
}

function toMove() {
  errors.value = {}
  moveQty.value = Math.max(1, sent.value)
  target.value = null
  mode.value = 'move'
}
function backToChange() {
  errors.value = {}
  mode.value = 'change'
}

const closeBtn = ref(null)
onMounted(() => nextTick(() => closeBtn.value && closeBtn.value.focus && closeBtn.value.focus()))
</script>

<template>
  <div class="ord-ci" :class="{ 'ord-ci--wide': wide }" data-testid="change-item" @keydown.esc="emit('close')">
    <div class="ord-ci__scrim" aria-hidden="true" @click="emit('close')" />
    <div v-if="line" role="dialog" aria-modal="true" aria-labelledby="ord-ci-title" class="ord-ci__box">
      <div v-if="!wide" class="ord-ci__grip" aria-hidden="true" />
      <div class="ord-ci__head">
        <div class="ord-ci__title">
          <span class="ord-ci__kicker" data-testid="ci-kicker">{{ kicker }}</span>
          <h2 id="ord-ci-title">{{ line.name }}</h2>
          <span class="ord-ci__sub" data-testid="ci-sub">{{ each }}</span>
        </div>
        <button ref="closeBtn" type="button" class="ord-ci__close" :aria-label="t('orders.change.close')" data-testid="ci-close" @click="emit('close')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </div>

      <!-- ── change ─────────────────────────────────────────────────────────────────────────────────────── -->
      <div v-if="mode === 'change'" class="ord-ci__section">
        <div class="ord-ci__stepper">
          <span class="ord-ci__steplabel">{{ t('orders.change.quantity') }}</span>
          <div class="ord-ci__steps">
            <button type="button" class="ord-round-btn" :disabled="qty <= 0" :aria-label="t('orders.change.less')" data-testid="ci-less" @click="qty = Math.max(0, qty - 1)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
            </button>
            <span class="ord-ci__value" data-testid="ci-qty">{{ qty }}</span>
            <button type="button" class="ord-round-btn" :disabled="qty >= MAX_QUANTITY" :aria-label="t('orders.change.more')" data-testid="ci-more" @click="qty = Math.min(MAX_QUANTITY, qty + 1)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
            </button>
          </div>
        </div>
        <p v-if="errors.quantity" class="ord-ci__error" data-testid="ci-error-quantity">{{ errors.quantity }}</p>

        <div role="status" class="ord-ci__summary" :class="`ord-ci__summary--${sum.tone}`" data-testid="ci-summary">{{ sum.text }}</div>

        <fieldset v-if="reducing" class="ord-ci__fieldset" data-testid="ci-reasons">
          <legend>{{ t('orders.change.reasonLegend') }} <span class="ord-ci__required">{{ t('orders.change.reasonRequired') }}</span></legend>
          <div class="ord-ci__reasons">
            <label v-for="r in reasons" :key="r.key" class="ord-ci__reason" :class="{ 'ord-ci__reason--on': r.on }" data-testid="ci-reason">
              <input type="radio" name="ord-ci-reason" :value="r.key" :checked="r.on" @change="reason = r.key">
              {{ r.label }}
            </label>
          </div>
          <label v-if="reason === 'other'" class="ord-ci__other">{{ t('orders.change.otherLabel') }}
            <input v-model="otherText" type="text" :maxlength="REASON_MAX" :placeholder="t('orders.change.otherPh')" data-testid="ci-other">
          </label>
          <p v-if="errors.reason" class="ord-ci__error" data-testid="ci-error-reason">{{ errors.reason }}</p>
        </fieldset>

        <div v-if="discountWarn" class="ord-note ord-note--warn ord-ci__warn" data-testid="ci-discount-warn">
          <span>{{ t('orders.change.discountWarn', { amount: money(line.discount) }) }}</span>
        </div>

        <div class="ord-ci__actions">
          <button type="button" class="ord-primary ord-ci__confirm" :disabled="!valid || busy" data-testid="ci-confirm" @click="confirm">{{ btnLabel }}</button>
          <button type="button" class="ord-ci__cancelall" :disabled="busy" data-testid="ci-cancel-all" @click="qty = 0">{{ plural('orders.change.cancelAll', sent) }}</button>
        </div>
        <button type="button" class="ord-secondary ord-ci__tomove" :disabled="busy" data-testid="ci-to-move" @click="toMove">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h14M13 6l6 6-6 6" /></svg>{{ t('orders.change.toMove') }}
        </button>

        <fieldset class="ord-ci__fieldset" data-testid="ci-discount">
          <legend>{{ t('orders.change.discount.title') }} <span class="ord-ci__state" data-testid="ci-discount-state">· {{ discountState }}</span></legend>
          <div class="ord-ci__card">
            <label class="ord-ci__other">{{ t('orders.change.discount.amount', { max: money(limit) }) }}
              <input v-model="amountText" type="text" inputmode="decimal" autocomplete="off" :placeholder="t('orders.change.discount.amountPh')" data-testid="ci-amount">
            </label>
            <p v-if="errors.amount" class="ord-ci__error" data-testid="ci-error-amount">{{ errors.amount }}</p>
            <button type="button" class="ord-primary ord-ci__small" :disabled="!amountOk || busy" data-testid="ci-apply" @click="applyDiscount">{{ applyLabel }}</button>
            <div class="ord-ci__pair">
              <button v-if="!line.onTheHouse" type="button" class="ord-secondary" :disabled="busy" data-testid="ci-house" @click="onTheHouse">{{ t('orders.change.discount.house') }}</button>
              <button v-if="line.discount > 0" type="button" class="ord-secondary" :disabled="busy" data-testid="ci-remove-discount" @click="removeDiscount">{{ t('orders.change.discount.remove') }}</button>
            </div>
          </div>
        </fieldset>

        <fieldset class="ord-ci__fieldset" data-testid="ci-family">
          <legend>{{ t('orders.change.family.title') }}</legend>
          <div class="ord-ci__families">
            <button
              v-for="n in families"
              :key="n"
              type="button"
              class="ord-assign__target"
              :aria-pressed="n === line.family ? 'true' : 'false'"
              :aria-label="t('orders.change.family.chip', { label: familyLabel(n) })"
              :disabled="busy"
              :style="n === line.family ? { borderColor: familyColor(n), background: familyColor(n), color: '#FFFFFF' } : { borderColor: familyColor(n), color: familyColor(n) }"
              :data-testid="`ci-family-${n}`"
              @click="setFamily(n)"
            >
              <span class="ord-dot10" :style="{ background: n === line.family ? '#FFFFFF' : familyColor(n) }" />{{ familyLabel(n) }}
            </button>
            <button type="button" class="ord-assign__new" :disabled="busy" :aria-label="t('orders.change.family.add', { label: familyLabel(newFamily) })" data-testid="ci-family-add" @click="setFamily(newFamily)">+</button>
          </div>
          <p v-if="errors.family" class="ord-ci__error" data-testid="ci-error-family">{{ errors.family }}</p>
        </fieldset>
      </div>

      <!-- ── move ───────────────────────────────────────────────────────────────────────────────────────── -->
      <div v-else class="ord-ci__section" data-testid="ci-move">
        <button type="button" class="ord-ci__back" data-testid="ci-back" @click="backToChange">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>{{ t('orders.move.back') }}
        </button>
        <div v-if="sent > 1" class="ord-ci__stepper" data-testid="ci-move-stepper">
          <span class="ord-ci__steplabel">{{ t('orders.move.howMany') }}</span>
          <div class="ord-ci__steps ord-ci__steps--move">
            <button type="button" class="ord-round-btn" :disabled="moveQty <= 1" :aria-label="t('orders.move.less')" data-testid="ci-move-less" @click="moveQty = Math.max(1, moveQty - 1)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
            </button>
            <span class="ord-ci__value ord-ci__value--move" data-testid="ci-move-qty">{{ moveQty }}<span>{{ t('orders.move.ofN', { n: sent }) }}</span></span>
            <button type="button" class="ord-round-btn" :disabled="moveQty >= sent" :aria-label="t('orders.move.more')" data-testid="ci-move-more" @click="moveQty = Math.min(sent, moveQty + 1)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
            </button>
          </div>
        </div>
        <fieldset class="ord-ci__fieldset">
          <legend>{{ t('orders.move.busyTables') }}</legend>
          <div v-if="targets.length" class="ord-ci__tables">
            <button
              v-for="o in targets"
              :key="o.id"
              type="button"
              class="ord-ci__tile"
              :class="{ 'ord-ci__tile--on': o.id === target }"
              :aria-pressed="o.id === target ? 'true' : 'false'"
              :aria-label="t('orders.move.tileAria', { name: o.table.name, sub: tileSub(o) })"
              data-testid="ci-target"
              @click="target = o.id"
            >
              <span class="ord-ci__tilename">{{ o.table.name }}</span>
              <span class="ord-ci__tilesub">{{ tileSub(o) }}</span>
            </button>
          </div>
          <p v-else class="ord-open__none" data-testid="ci-no-targets">{{ t('orders.move.none') }}</p>
        </fieldset>
        <div v-if="moveSummary" role="status" class="ord-ci__movesum" data-testid="ci-move-summary">{{ moveSummary }}</div>
        <p v-if="errors.quantity" class="ord-ci__error" data-testid="ci-error-move">{{ errors.quantity }}</p>
        <button type="button" class="ord-primary ord-ci__confirm" :disabled="moveDisabled" data-testid="ci-move-go" @click="doMove">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h14M13 6l6 6-6 6" /></svg>{{ moveLabel }}
        </button>
      </div>
    </div>
  </div>
</template>
