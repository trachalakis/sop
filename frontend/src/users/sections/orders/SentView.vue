<script setup>
import { computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import PrintFailures from '../../components/PrintFailures.vue'

// "Round N sent" (MenuA's `sent` view; on the tablet it covers the review panel). The figures are the ANSWERED
// round's; the print line says tickets were QUEUED, never printed.
const props = defineProps({
  number: { type: Number, required: true },
  now: { type: Number, required: true }, // units that went to the kitchen
  held: { type: Number, required: true }, // units on hold
  tableName: { type: String, required: true },
  wide: { type: Boolean, default: false },
  printState: { type: Object, default: null }, // { pending, queued, failed }
  failures: { type: Array, default: () => [] },
})
const emit = defineEmits(['table', 'tables', 'dismiss'])

const text = computed(() => plural('orders.sent.went', props.now) + (props.held > 0 ? plural('orders.sent.held', props.held) : '.'))
const printLine = computed(() => {
  const s = props.printState
  if (!s) return ''
  if (s.pending) return t('orders.print.queuing')
  if (s.queued > 0) return plural('orders.print.queued', s.queued)
  return s.failed > 0 ? '' : t('orders.print.none')
})
</script>

<template>
  <div class="ord-sent" :class="{ 'ord-sent--wide': wide }" role="status" data-testid="sent">
    <div class="ord-sent__tick">
      <svg :width="wide ? 34 : 40" :height="wide ? 34 : 40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
    </div>
    <div class="ord-sent__text">
      <h2 data-testid="sent-title">{{ t('orders.sent.title', { n: number }) }}</h2>
      <p data-testid="sent-text">{{ text }}</p>
      <p v-if="printLine" class="ord-sent__print" data-testid="sent-print">{{ printLine }}</p>
    </div>
    <PrintFailures v-if="failures.length" :failures="failures" @dismiss="emit('dismiss', $event)" />
    <div class="ord-sent__actions">
      <template v-if="wide">
        <button type="button" class="ord-primary ord-sent__btn" data-testid="sent-table" @click="emit('table')">{{ t('orders.sent.backTables') }}</button>
      </template>
      <template v-else>
        <button type="button" class="ord-primary ord-sent__btn" data-testid="sent-table" @click="emit('table')">{{ t('orders.sent.backTable', { name: tableName }) }}</button>
        <button type="button" class="ord-secondary ord-sent__btn" data-testid="sent-tables" @click="emit('tables')">{{ t('orders.sent.allTables') }}</button>
      </template>
    </div>
  </div>
</template>
