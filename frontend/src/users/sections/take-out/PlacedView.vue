<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { nameOf, lineTotal } from './menu.js'

// The order is taken. The numbered customer ticket is drawn ONLY for pay-at-pickup (that is the one that prints a ticket
// the customer keeps and pays against); a paid order just says it was paid. `printed` is whether the print jobs were
// QUEUED -- never that paper came out -- and when they were not, the order is still placed and the page says how to
// print it from the list.
const props = defineProps({
  placed: { type: Object, required: true },
})
defineEmits(['back', 'again'])

const number = computed(() => (props.placed.ticketNumber != null ? `#${props.placed.ticketNumber}` : '#—'))
const total = computed(() => euros(props.placed.total))
const unpaid = computed(() => !props.placed.markAsPaid)
const rows = computed(() => props.placed.lines.map((l) => ({ key: l.key, qty: l.quantity, name: nameOf(l.menuItem), price: euros(lineTotal(l)) })))
const footnote = computed(() => {
  const base = unpaid.value
    ? t('takeout.new.laterNote', { total: total.value, number: number.value })
    : props.placed.printed ? t('takeout.new.paidNote') : ''
  return [base, props.placed.notes ? t('takeout.new.noteLine', { note: props.placed.notes }) : ''].filter(Boolean).join(' ')
})
</script>

<template>
  <div class="to-placed" data-testid="placed">
    <div class="to-placed__head">
      <span class="to-placed__tick" aria-hidden="true">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
      </span>
      <h1 data-testid="placed-title">{{ t('takeout.new.placedTitle', { number }) }}</h1>
      <p v-if="placed.printed" data-testid="placed-printed">{{ t('takeout.new.printed') }}</p>
      <p v-else class="to-error" role="alert" data-testid="placed-not-printed">{{ t('takeout.new.notPrinted') }}</p>
    </div>
    <section class="to-placed__order" :aria-label="t('takeout.new.cartTitle')">
      <div v-for="row in rows" :key="row.key" class="to-placed__row" data-testid="placed-row">
        <span class="to-placed__qty">{{ row.qty }}×</span><span class="to-placed__name">{{ row.name }}</span><span class="to-placed__price">{{ row.price }}</span>
      </div>
      <div class="to-placed__total"><span>{{ unpaid ? t('takeout.new.laterLabel') : t('takeout.new.paidLabel') }}</span><strong data-testid="placed-total">{{ total }}</strong></div>
    </section>
    <div v-if="unpaid" class="to-ticket" role="img" :aria-label="t('takeout.new.ticketAria')" data-testid="placed-ticket">
      <span class="to-ticket__label">TAKE-AWAY</span>
      <span class="to-ticket__rule" />
      <span class="to-ticket__no" data-testid="ticket-number">{{ placed.ticketNumber != null ? placed.ticketNumber : '—' }}</span>
      <span class="to-ticket__rule" />
      <span class="to-ticket__due">{{ t('takeout.new.ticketToPay', { total }) }}</span>
      <span class="to-ticket__keep">{{ t('takeout.new.ticketKeep') }}</span>
    </div>
    <p v-if="footnote" class="to-placed__note" data-testid="placed-note">{{ footnote }}</p>
    <div class="to-placed__actions">
      <button type="button" class="to-primary" data-testid="placed-back" @click="$emit('back')">{{ t('takeout.new.backToList') }}</button>
      <button type="button" class="to-secondary" data-testid="placed-again" @click="$emit('again')">{{ t('takeout.new.another') }}</button>
    </div>
  </div>
</template>
