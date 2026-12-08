<script setup>
import { computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { agoLabel, money, percent } from './labels.js'

// One open table on the board (OrdersHome / TablesWeb). The colour is the state; "on hold", "part paid" and "paid"
// are overlays. The sub-line of a seated table is how long ago they sat down, measured against the payload's clock.
const props = defineProps({
  tile: { type: Object, required: true },
  serverNow: { type: String, required: true },
  selected: { type: Boolean, default: false },
})
defineEmits(['open'])

const label = computed(() => t(`orders.state.${props.tile.state}`))
const showMoney = computed(() => props.tile.partPaid || props.tile.paidUp)
const sub = computed(() => {
  const { state, seatedAt, total } = props.tile
  if (state === 'attention') return t('orders.tile.wantsBill')
  if (state === 'seated') return agoLabel(seatedAt, props.serverNow)
  return t('orders.tile.totalLine', { total: money(total) })
})
const pct = computed(() => (props.tile.paidUp ? 100 : percent(props.tile.paid, props.tile.total)))
const aria = computed(() => {
  const { table, adults, children, partPaid, paidUp, held, total, paid } = props.tile
  const parts = [
    t('orders.table', { name: table.name }),
    label.value,
    plural('orders.tile.adults', adults),
    plural('orders.tile.children', children),
  ]
  if (partPaid) parts.push(t('orders.tile.ariaMoney', { total: money(total), paid: money(paid) }))
  if (paidUp) parts.push(t('orders.tile.ariaPaidUp'))
  if (held > 0) parts.push(plural('orders.tile.ariaHeld', held))
  return parts.join(', ')
})
</script>

<template>
  <button
    type="button"
    class="ord-tile"
    :class="[`ord-tile--${tile.state}`, { 'ord-tile--selected': selected }]"
    :aria-label="aria"
    :aria-pressed="selected ? 'true' : 'false'"
    data-testid="tile"
    @click="$emit('open', tile.id)"
  >
    <span class="ord-tile__top"><span class="ord-tile__name">{{ tile.table.name }}</span></span>
    <span class="ord-tile__body">
      <span class="ord-tile__label">{{ label }}</span>
      <span v-if="tile.held > 0" class="ord-tile__held" data-testid="tile-held">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1" /><rect x="14" y="5" width="4" height="14" rx="1" /></svg>{{ t('orders.tile.heldShort', { n: tile.held }) }}
      </span>
      <span class="ord-tile__guests">
        <span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="6" r="3" /><path d="M6.5 21v-5.5a5.5 5.5 0 0 1 11 0V21" /></svg>{{ tile.adults }}</span>
        <span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="11" r="2.5" /><path d="M8.5 21v-3.5a3.5 3.5 0 0 1 7 0V21" /></svg>{{ tile.children }}</span>
      </span>
      <span v-if="showMoney" class="ord-tile__money" data-testid="tile-money">
        <span class="ord-tile__row"><span>{{ t('orders.tile.total') }}</span><strong>{{ money(tile.total) }}</strong></span>
        <span v-if="tile.paidUp" class="ord-tile__row"><span>{{ t('orders.tile.paidUp') }}</span><strong>{{ money(tile.paid) }}</strong></span>
        <span v-else class="ord-tile__row"><span>{{ t('orders.tile.paid') }}</span><strong>{{ money(tile.paid) }}</strong></span>
        <span class="ord-tile__bar"><span :style="{ width: `${pct}%` }" /></span>
      </span>
      <span v-else class="ord-tile__sub" data-testid="tile-sub">{{ sub }}</span>
    </span>
  </button>
</template>
