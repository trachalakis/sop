<script setup>
import { computed, onMounted } from 'vue'
import { money } from '../../lib/labels.js'
import { monthName } from '../../lib/format.js'
import { t, plural } from '../../lib/i18n.js'

// The My orders tab: this month's tile beside the all-time tile (where the drawing had "Saved so far", which is not
// built), then "Month by month": one row per payload month, one open at a time (`month`, mirrored to `?month=`).
// Every label, day and time is the server's.
const props = defineProps({
  thisMonth: { type: Object, required: true },
  months: { type: Array, default: () => [] },
  allTime: { type: Object, default: () => ({ total: 0, since: null }) },
  month: { type: String, default: null },
})
const emit = defineEmits(['month'])

const orderCount = computed(() => props.months.reduce((n, m) => n + m.orders, 0))
const sinceLabel = computed(() => {
  const m = props.months.find((x) => x.key === props.allTime.since)
  return m ? m.label : ''
})
const rows = computed(() => props.months.map((m) => ({
  ...m,
  open: props.month === m.key,
  current: m.key === props.thisMonth.key,
})))

function toggle(key) {
  emit('month', props.month === key ? null : key)
}

// The current month opens by default when it has orders (and nothing else is asked for).
onMounted(() => {
  if (props.month == null && props.months.some((m) => m.key === props.thisMonth.key && m.orders > 0)) emit('month', props.thisMonth.key)
})
</script>

<template>
  <div class="so-history" data-testid="history-tab">
    <div v-if="!months.length" class="so-card so-empty-card" data-testid="history-empty">
      <strong>{{ t('staffOrders.history.emptyTitle') }}</strong>
      <span>{{ t('staffOrders.history.empty') }}</span>
    </div>
    <template v-else>
      <div class="so-tiles">
        <div class="so-tile" data-testid="tile-month">
          <span class="so-tile__label">{{ t('staffOrders.history.thisMonth', { month: monthName(thisMonth.key) }) }}</span>
          <span class="so-tile__big">{{ money(thisMonth.total) }}</span>
          <span class="so-tile__sub">{{ plural('staffOrders.count', thisMonth.orders) }}</span>
        </div>
        <div class="so-tile" data-testid="tile-all">
          <span class="so-tile__label">{{ t('staffOrders.history.allTime') }}</span>
          <span class="so-tile__big so-tile__big--accent">{{ money(allTime.total) }}</span>
          <span class="so-tile__sub">{{ plural('staffOrders.count', orderCount) }}<template v-if="sinceLabel"> · {{ t('staffOrders.history.firstOrder', { month: sinceLabel }) }}</template></span>
        </div>
      </div>

      <span class="so-heading">{{ t('staffOrders.history.months') }}</span>
      <section class="so-card" :aria-label="t('staffOrders.history.monthsLabel')">
        <template v-for="m in rows" :key="m.key">
          <button type="button" class="so-month" :class="{ 'so-month--open': m.open }" :aria-expanded="m.open ? 'true' : 'false'" data-testid="month" @click="toggle(m.key)">
            <span class="so-month__text">
              <span class="so-month__name">{{ m.label }}</span>
              <span class="so-month__sub">{{ plural('staffOrders.count', m.orders) }}<template v-if="m.current"> · {{ t('staffOrders.soFar') }}</template></span>
            </span>
            <span class="so-month__total">{{ money(m.total) }}</span>
            <span class="so-month__chev" aria-hidden="true">{{ m.open ? '▴' : '▾' }}</span>
          </button>
          <div v-if="m.open" class="so-month__orders" data-testid="month-orders">
            <div v-for="o in m.list" :key="o.id" class="so-past" data-testid="past-order">
              <span class="so-past__when"><strong>{{ o.day }}</strong><span>{{ o.time }}</span></span>
              <span class="so-past__items">{{ o.items }}</span>
              <span class="so-past__total">{{ money(o.total) }}</span>
            </div>
          </div>
        </template>
      </section>
    </template>
    <span class="so-foot">{{ t('staffOrders.history.footnote') }}</span>
  </div>
</template>
