<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'

// Adults and children, each 0–99. `minTotal` is 0 while opening a table (the banner says why 0 cannot open) and 1 on
// a seated table (the server refuses an empty table): the minus that would break it is disabled, not refused later.
const props = defineProps({
  adults: { type: Number, required: true },
  children: { type: Number, required: true },
  minTotal: { type: Number, default: 0 },
  max: { type: Number, default: 99 },
  variant: { type: String, default: 'open' }, // 'open' (white cards) | 'detail' (tinted, inside the Guests card)
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update'])

const total = computed(() => props.adults + props.children)
const counters = computed(() => [
  { key: 'adults', label: t('orders.guests.adults'), value: props.adults, less: t('orders.guests.lessAdult'), more: t('orders.guests.moreAdult') },
  { key: 'children', label: t('orders.guests.children'), value: props.children, less: t('orders.guests.lessChild'), more: t('orders.guests.moreChild') },
].map((c) => ({ ...c, atMin: c.value <= 0 || total.value - 1 < props.minTotal, atMax: c.value >= props.max })))

function change(key, delta) {
  const next = { adults: props.adults, children: props.children }
  next[key] = Math.max(0, Math.min(props.max, next[key] + delta))
  if (next.adults + next.children < props.minTotal) return
  emit('update', next)
}
</script>

<template>
  <div class="ord-counters" :class="`ord-counters--${variant}`">
    <div v-for="c in counters" :key="c.key" class="ord-counter" :data-testid="`counter-${c.key}`">
      <span class="ord-counter__label">
        <svg v-if="c.key === 'adults'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="6" r="3" /><path d="M6.5 21v-5.5a5.5 5.5 0 0 1 11 0V21" /></svg>
        <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="11" r="2.5" /><path d="M8.5 21v-3.5a3.5 3.5 0 0 1 7 0V21" /></svg>
        {{ c.label }}
      </span>
      <div class="ord-counter__row">
        <button type="button" class="ord-round-btn" :disabled="disabled || c.atMin" :aria-label="c.less" data-testid="less" @click="change(c.key, -1)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
        </button>
        <span class="ord-counter__value" data-testid="value">{{ c.value }}</span>
        <button type="button" class="ord-round-btn" :disabled="disabled || c.atMax" :aria-label="c.more" data-testid="more" @click="change(c.key, 1)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
        </button>
      </div>
    </div>
  </div>
</template>
