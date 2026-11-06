<script setup>
import { computed, onMounted, ref } from 'vue'
import { api } from '../../lib/api.js'
import { plural, t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import MenuPicker from './MenuPicker.vue'
import OptionsDialog from './OptionsDialog.vue'
import OrderCart from './OrderCart.vue'
import PlacedView from './PlacedView.vue'
import { useTakeoutPrint } from './useTakeoutPrint.js'
import { fetchMenu, addToCart, stepLine, createBody, printEntriesOf, cartTotal, cartCount, nameOf } from './menu.js'

// A new take-away order. Phone (T1): two steps, items then payment. Tablet (T2): the menu and the order side by side.
// Placing posts the whole cart to the existing `POST /take-out/create`, prints through the same door every ticket uses
// (the kitchen ticket, and for pay-at-pickup the second copy the customer keeps) and shows the placed view. The order
// EXISTS the moment the POST answers, so a print that fails still lands on the placed view, saying it did not print.
defineProps({
  wide: { type: Boolean, default: false },
})
const emit = defineEmits(['cancel', 'placed', 'done'])

const print = useTakeoutPrint()

// ── the menu ────────────────────────────────────────────────────────────────────────────────────────────────────
const sections = ref([])
const menuState = ref('loading') // loading | ready | error
async function loadMenu() {
  menuState.value = 'loading'
  try {
    sections.value = await fetchMenu()
    menuState.value = 'ready'
  } catch {
    menuState.value = 'error'
  }
}
onMounted(loadMenu)

// ── the cart ────────────────────────────────────────────────────────────────────────────────────────────────────
let keySeq = 0
const nextKey = () => `line-${++keySeq}`
const lines = ref([])
const payMode = ref('later')
const notes = ref('')
const stage = ref('items') // items | details | placed
const optionsItem = ref(null)
const placing = ref(false)
const error = ref('')
const placed = ref(null)

const quantities = computed(() => {
  const by = {}
  for (const l of lines.value) by[l.menuItem.id] = (by[l.menuItem.id] || 0) + l.quantity
  return by
})
const count = computed(() => cartCount(lines.value))
const total = computed(() => euros(cartTotal(lines.value)))
const barLine = computed(() => {
  if (!count.value) return t('takeout.new.cartEmpty')
  return plural('takeout.new.cartCount', count.value, { names: lines.value.map((l) => `${l.quantity > 1 ? `${l.quantity}× ` : ''}${nameOf(l.menuItem)}`).join(', ') })
})

const add = (item, spec) => { lines.value = addToCart(lines.value, item, spec, nextKey) }
/** The most recently added line of an item: what a row's − and + act on. */
const lastLineOf = (item) => [...lines.value].reverse().find((l) => String(l.menuItem.id) === String(item.id))
const more = (item) => { const l = lastLineOf(item); if (l) lines.value = stepLine(lines.value, l.key, 1); else add(item) }
const less = (item) => { const l = lastLineOf(item); if (l) lines.value = stepLine(lines.value, l.key, -1) }
const stepKey = (line, delta) => { lines.value = stepLine(lines.value, line.key, delta) }

function addFromDialog(spec) {
  add(optionsItem.value, spec)
  optionsItem.value = null
}

// ── placing ─────────────────────────────────────────────────────────────────────────────────────────────────────
async function place() {
  if (placing.value || lines.value.length === 0) return
  placing.value = true
  error.value = ''
  const cart = lines.value
  const markAsPaid = payMode.value === 'now'
  const kitchenNote = notes.value.trim()

  let ticketNumber
  try {
    const answer = await api.post('/take-out/create', createBody(cart, kitchenNote, markAsPaid))
    ticketNumber = answer && answer.ticketNumber != null ? answer.ticketNumber : null
  } catch (e) {
    // nothing was created: the cart stays, so placing again is one tap
    error.value = e && e.message ? e.message : t('takeout.new.placeFailed')
    placing.value = false
    return
  }

  let printed = false
  if (ticketNumber != null) {
    try {
      const out = await print.printEntries(printEntriesOf(cart), { ticketNumber, notes: kitchenNote, label: 'TAKE AWAY', markAsPaid })
      printed = out.queued > 0
    } catch {
      printed = false
    }
  }
  placed.value = { ticketNumber, markAsPaid, notes: kitchenNote, lines: cart, total: cartTotal(cart), printed }
  stage.value = 'placed'
  placing.value = false
  emit('placed')
}

function another() {
  lines.value = []
  notes.value = ''
  payMode.value = 'later'
  placed.value = null
  error.value = ''
  stage.value = 'items'
}
</script>

<template>
  <div class="to-new" data-testid="view-new">
    <PlacedView v-if="stage === 'placed' && placed" :placed="placed" @back="emit('done')" @again="another" />

    <template v-else>
      <!-- phone step 2 -->
      <template v-if="!wide && stage === 'details'">
        <header class="to-new__top">
          <button type="button" class="to-back" :aria-label="t('takeout.new.backToItems')" data-testid="back-to-items" @click="stage = 'items'">‹</button>
          <div class="to-new__title"><h1>{{ t('takeout.new.payment') }}</h1><span>{{ t('takeout.new.stepPayment') }}</span></div>
        </header>
        <div class="to-new__scroll">
          <OrderCart v-model:pay-mode="payMode" v-model:notes="notes" :lines="lines" :placing="placing" :error="error" @more="stepKey($event, 1)" @less="stepKey($event, -1)" @place="place" />
        </div>
      </template>

      <!-- phone step 1 and the whole tablet screen -->
      <template v-else>
        <header class="to-new__top" :class="{ 'to-new__top--wide': wide }">
          <button v-if="!wide" type="button" class="to-back" :aria-label="t('takeout.new.back')" data-testid="back" @click="emit('cancel')">‹</button>
          <div class="to-new__title"><h1>{{ t('takeout.new.title') }}</h1><span>{{ wide ? t('takeout.new.tapHint') : t('takeout.new.stepItems') }}</span></div>
          <button v-if="wide" type="button" class="to-secondary to-new__cancel" data-testid="back" @click="emit('cancel')">{{ t('takeout.new.cancel') }}</button>
        </header>

        <div class="to-new__body" :class="{ 'to-new__body--wide': wide }">
          <div class="to-new__menu">
            <p v-if="menuState === 'loading'" class="to-empty" role="status" data-testid="menu-loading">{{ t('takeout.new.loading') }}</p>
            <div v-else-if="menuState === 'error'" class="to-empty" data-testid="menu-error">
              <p>{{ t('takeout.new.loadFailed') }}</p>
              <button type="button" class="to-secondary" data-testid="menu-retry" @click="loadMenu">{{ t('takeout.new.retry') }}</button>
            </div>
            <p v-else-if="sections.length === 0" class="to-empty" data-testid="menu-empty">{{ t('takeout.new.emptyMenu') }}</p>
            <MenuPicker v-else :sections="sections" :quantities="quantities" @add="add($event)" @more="more" @less="less" @options="optionsItem = $event" />
          </div>
          <aside v-if="wide" class="to-new__aside">
            <OrderCart v-model:pay-mode="payMode" v-model:notes="notes" panel :lines="lines" :placing="placing" :error="error" @more="stepKey($event, 1)" @less="stepKey($event, -1)" @place="place" />
          </aside>
        </div>

        <div v-if="!wide" class="to-bar to-bar--cart" data-testid="cart-bar">
          <div class="to-bar__line"><span data-testid="bar-line">{{ barLine }}</span><strong data-testid="bar-total">{{ total }}</strong></div>
          <button type="button" class="to-primary" :disabled="count === 0" data-testid="to-payment" @click="stage = 'details'">{{ t('takeout.new.toPayment') }}</button>
        </div>
      </template>
    </template>

    <OptionsDialog v-if="optionsItem" :key="optionsItem.id" :item="optionsItem" @add="addFromDialog" @close="optionsItem = null" />
  </div>
</template>
