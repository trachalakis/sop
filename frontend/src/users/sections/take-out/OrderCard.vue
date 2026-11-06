<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { dueText, isLate } from './waiting.js'

// One "to pay" order (T1/T2): number badge, items (clamped to three lines), "taken HH:MM · N min ago", the note, the
// total, the primary Mark-as-paid and the ⋯. The waiting line and the late flag come from the payload's `serverNow`
// and the order's `createdAt` -- never the device's clock -- so they move only when a fresh payload arrives.
const props = defineProps({
  order: { type: Object, required: true },
  serverNow: { type: String, required: true },
  busy: { type: Boolean, default: false },
})
defineEmits(['pay', 'more'])

const number = computed(() => (props.order.number != null ? String(props.order.number) : '—'))
const late = computed(() => isLate(props.serverNow, props.order.createdAt))
const due = computed(() => dueText(props.serverNow, props.order.createdAt))
const total = computed(() => euros(props.order.total))
const online = computed(() => (props.order.customerName ? t('takeout.card.online', { name: props.order.customerName }) : t('takeout.card.onlineAnon')))
</script>

<template>
  <section class="to-card" :class="{ 'to-card--late': late }" :data-late="late ? 'true' : 'false'" :aria-label="t('takeout.card.aria', { number })" data-testid="order-card">
    <div class="to-card__top">
      <span class="to-no" data-testid="order-number">{{ number }}</span>
      <span class="to-card__body">
        <span class="to-items" data-testid="order-items">{{ order.itemsText }}</span>
        <span class="to-due" data-testid="order-due">{{ due }}</span>
        <span v-if="order.fromRequest" class="to-online" data-testid="order-online">{{ online }}</span>
        <span v-if="order.note" class="to-note" data-testid="order-note">{{ order.note }}</span>
      </span>
      <span class="to-total" data-testid="order-total">{{ total }}</span>
    </div>
    <div class="to-card__actions">
      <button type="button" class="to-pay" :disabled="busy" data-testid="order-pay" @click="$emit('pay', order)">{{ t('takeout.card.pay', { total }) }}</button>
      <button type="button" class="to-more" :aria-label="t('takeout.card.more', { number })" data-testid="order-more" @click="$emit('more', order)">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 6h.01M12 12h.01M12 18h.01" /></svg>
      </button>
    </div>
  </section>
</template>
