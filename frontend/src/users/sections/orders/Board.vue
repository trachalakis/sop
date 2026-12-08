<script setup>
import { computed } from 'vue'
import TableTile from './TableTile.vue'
import { t, plural } from '../../lib/i18n.js'

// The tables board (OrdersHome on the phone, the middle of TablesWeb on the tablet): only tables with an open order;
// free ones are counted underneath, not drawn. Every count is the server's `summary`.
const props = defineProps({
  board: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  selectedId: { type: Number, default: null },
})
defineEmits(['open', 'new'])

const summary = computed(() => props.board.summary || { open: 0, attention: 0, free: 0 })
const countText = computed(() => {
  const head = plural('orders.board.count', summary.value.open)
  return summary.value.attention > 0 ? `${head} · ${t('orders.board.needs', { n: summary.value.attention })}` : head
})
const freeText = computed(() => plural('orders.board.free', summary.value.free))
</script>

<template>
  <section class="ord-board" :class="{ 'ord-board--wide': wide }">
    <header class="ord-board__head">
      <div class="ord-board__title">
        <h1>{{ t('orders.title') }}</h1>
        <span class="ord-board__count" :class="{ 'ord-board__count--needs': summary.attention > 0 }" data-testid="count">{{ countText }}</span>
      </div>
      <button type="button" class="ord-fab" :aria-label="t('orders.board.openTable')" :title="t('orders.board.openTable')" data-testid="new" @click="$emit('new')">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
      </button>
    </header>
    <div class="ord-board__scroll">
      <div class="ord-legend" :aria-label="t('orders.board.legend')">
        <span><span class="ord-dot ord-dot--seated" />{{ t('orders.state.seated') }}</span>
        <span><span class="ord-dot ord-dot--ordered" />{{ t('orders.state.ordered') }}</span>
        <span><span class="ord-dot ord-dot--attention" />{{ t('orders.state.attention') }}</span>
        <span class="ord-legend__held"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1" /><rect x="14" y="5" width="4" height="14" rx="1" /></svg>{{ t('orders.state.held') }}</span>
      </div>
      <div class="ord-grid" :aria-label="t('orders.board.tables')">
        <TableTile
          v-for="tile in board.orders"
          :key="tile.id"
          :tile="tile"
          :server-now="board.serverNow"
          :selected="wide && tile.id === selectedId"
          @open="$emit('open', $event)"
        />
      </div>
      <span class="ord-board__free" data-testid="free">{{ freeText }}</span>
    </div>
  </section>
</template>
