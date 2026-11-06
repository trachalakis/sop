<script setup>
import { computed } from 'vue'
import { plural, t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { nameOf, lineTotal, cartTotal, cartCount, optionsText } from './menu.js'

// The order so far: its lines (quantity steppers), the total, how it is paid (the only two modes there are: paid now, or
// at pickup -- which prints the numbered customer ticket), a note for the kitchen, and Place. On the tablet it is the
// right-hand panel; on the phone it is step 2, where the same lines are the last look before placing.
const props = defineProps({
  lines: { type: Array, required: true },
  placing: { type: Boolean, default: false },
  error: { type: String, default: '' },
  /** Tablet: the panel carries its own heading and an empty state. */
  panel: { type: Boolean, default: false },
})
/** 'now' (paid at the counter, `markAsPaid`) or 'later' (pay at pickup). */
const payMode = defineModel('payMode', { type: String, default: 'later' })
const notes = defineModel('notes', { type: String, default: '' })
const emit = defineEmits(['more', 'less', 'place'])

const total = computed(() => euros(cartTotal(props.lines)))
const empty = computed(() => props.lines.length === 0)
const summary = computed(() => {
  const n = cartCount(props.lines)
  if (!n) return t('takeout.new.cartEmpty')
  return plural('takeout.new.cartCount', n, { names: props.lines.map((l) => `${l.quantity > 1 ? `${l.quantity}× ` : ''}${nameOf(l.menuItem)}`).join(', ') })
})
const placeLabel = computed(() => {
  if (props.placing) return t('takeout.new.placing')
  return payMode.value === 'now' ? t('takeout.new.placePaid', { total: total.value }) : t('takeout.new.placeLater')
})
const modes = computed(() => [
  { value: 'now', name: t('takeout.new.payNow'), sub: t('takeout.new.payNowSub') },
  { value: 'later', name: t('takeout.new.payLater'), sub: t('takeout.new.payLaterSub') },
])
</script>

<template>
  <section class="to-cart" :class="{ 'to-cart--panel': panel }" :aria-label="t('takeout.new.cartTitle')" data-testid="cart">
    <div v-if="panel" class="to-cart__head">
      <h2>{{ t('takeout.new.cartTitle') }}</h2>
      <span data-testid="cart-summary">{{ summary }}</span>
    </div>
    <div class="to-cart__lines">
      <p v-if="empty" class="to-cart__empty" data-testid="cart-empty">{{ t('takeout.new.cartEmpty') }}</p>
      <div v-for="line in lines" :key="line.key" class="to-line" data-testid="cart-line">
        <span class="to-line__what">
          <span class="to-line__name">{{ nameOf(line.menuItem) }}</span>
          <span v-if="optionsText(line)" class="to-line__opts" data-testid="cart-line-opts">{{ optionsText(line) }}</span>
        </span>
        <span class="to-stepper to-stepper--sm">
          <button type="button" :aria-label="t('takeout.new.qtyLess')" data-testid="line-less" @click="emit('less', line)">−</button>
          <span data-testid="line-qty">{{ line.quantity }}</span>
          <button type="button" :aria-label="t('takeout.new.qtyMore')" data-testid="line-more" @click="emit('more', line)">+</button>
        </span>
        <span class="to-line__price" data-testid="line-price">{{ euros(lineTotal(line)) }}</span>
      </div>
    </div>

    <div class="to-cart__foot">
      <div class="to-cart__total"><span>{{ t('takeout.new.total') }}</span><strong data-testid="cart-total">{{ total }}</strong></div>
      <div class="to-pay-modes" role="radiogroup" :aria-label="t('takeout.new.payment')">
        <button
          v-for="mode in modes"
          :key="mode.value"
          type="button"
          role="radio"
          class="to-pay-mode"
          :aria-checked="payMode === mode.value ? 'true' : 'false'"
          :data-testid="`pay-${mode.value}`"
          @click="payMode = mode.value"
        >
          <span class="to-pay-mode__name">{{ mode.name }}</span>
          <span class="to-pay-mode__sub">{{ mode.sub }}</span>
        </button>
      </div>
      <p v-if="payMode === 'later'" class="to-hint" data-testid="pay-later-hint">{{ t('takeout.new.payLaterHint', { total }) }}</p>
      <label class="to-field">
        <span class="to-field__label">{{ t('takeout.new.kitchenNote') }} <em>{{ t('takeout.new.optionalTag') }}</em></span>
        <textarea v-model="notes" rows="2" class="to-input to-input--area" :placeholder="t('takeout.new.kitchenNotePlaceholder')" data-testid="kitchen-note" />
      </label>
      <p v-if="error" class="to-error" role="alert" data-testid="place-error">{{ error }}</p>
      <button type="button" class="to-primary to-place" :disabled="empty || placing" data-testid="place" @click="emit('place')">{{ placeLabel }}</button>
      <span class="to-place__note">{{ t('takeout.new.placeNote') }}</span>
    </div>
  </section>
</template>
