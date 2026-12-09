<script setup>
import { computed } from 'vue'
import PrintFailures from '../../components/PrintFailures.vue'
import { money } from '../../lib/labels.js'
import { t, plural } from '../../lib/i18n.js'

// "Order sent" (the drawing's `sent` view). Every figure is the ANSWER's order; the print line says the ticket was
// QUEUED, never printed.
const props = defineProps({
  order: { type: Object, required: true }, // the POST answer's `order`
  printState: { type: Object, default: null }, // { pending, queued, failed }
  failures: { type: Array, default: () => [] },
})
const emit = defineEmits(['again', 'history', 'dismiss'])

const rows = computed(() => (props.order.lines || []).filter((l) => l.quantity > 0))
const printLine = computed(() => {
  const s = props.printState
  if (!s) return ''
  if (s.pending) return t('staffOrders.sent.queuing')
  if (s.queued > 0) return plural('staffOrders.sent.queued', s.queued)
  return s.failed > 0 ? '' : t('staffOrders.sent.none')
})
</script>

<template>
  <div class="so-sent" role="status" data-testid="sent">
    <div class="so-sent__head">
      <span class="so-sent__tick">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5" /></svg>
      </span>
      <h2 data-testid="sent-title">{{ t('staffOrders.sent.title') }}</h2>
      <span class="so-sent__where" data-testid="sent-where">{{ t('staffOrders.sent.where', { total: money(order.total) }) }}</span>
    </div>
    <section class="so-sent__card" :aria-label="t('staffOrders.sent.lines')">
      <div v-for="l in rows" :key="l.id" class="so-sent__row" data-testid="sent-row">
        <span class="so-sent__qty">{{ l.quantity }}×</span>
        <span class="so-sent__name">{{ l.name }}<template v-if="l.options && l.options.length"> · {{ l.options.join(', ') }}</template></span>
        <span class="so-sent__line">{{ money(l.total) }}</span>
      </div>
      <div class="so-sent__total">
        <span>{{ t('staffOrders.sent.total') }}</span>
        <strong data-testid="sent-total">{{ money(order.total) }}</strong>
      </div>
    </section>
    <span v-if="printLine" class="so-sent__note" data-testid="sent-print">{{ printLine }}</span>
    <PrintFailures v-if="failures.length" :failures="failures" @dismiss="emit('dismiss', $event)" />
    <div class="so-sent__actions">
      <button type="button" class="so-send" data-testid="sent-again" @click="emit('again')">{{ t('staffOrders.sent.again') }}</button>
      <button type="button" class="so-secondary" data-testid="sent-history" @click="emit('history')">{{ t('staffOrders.sent.history') }}</button>
    </div>
  </div>
</template>
