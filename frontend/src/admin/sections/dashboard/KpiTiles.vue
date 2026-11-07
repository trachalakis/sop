<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { count, deltaText, deltaTone, money, money0 } from './dashboard.js'

/**
 * The four KPI tiles. A tile's delta chip exists only when the payload carries a `delta` for it (the server leaves it
 * out when there is nothing to compare with), so "no comparison" is never drawn as 0%. Orders has no delta and says
 * how its count splits: at a table, or take-away.
 */
const props = defineProps({ kpis: { type: Object, required: true } })

const tiles = computed(() => {
  const k = props.kpis
  const withDelta = (key, kpi, format) => {
    const has = kpi.delta !== undefined && kpi.delta !== null
    return {
      key,
      label: t(`dashboard.kpi.${key}`),
      value: format(kpi.value),
      delta: has ? deltaText(kpi.delta) : null,
      tone: has ? deltaTone(kpi.delta) : null,
      sub: t(`dashboard.kpi.${key}${has ? 'Vs' : 'Sub'}`),
    }
  }
  return [
    withDelta('sales', k.sales, money0),
    withDelta('guests', k.guests, count),
    withDelta('perGuest', k.perGuest, money),
    {
      key: 'orders',
      label: t('dashboard.kpi.orders'),
      value: count(k.orders.value),
      delta: null,
      tone: null,
      sub: t('dashboard.kpi.ordersSub', { atTable: count(k.orders.atTable), takeAway: count(k.orders.takeAway) }),
    },
  ]
})
</script>

<template>
  <div class="bo-db-kpis" role="group" :aria-label="t('dashboard.kpi.aria')">
    <section v-for="k in tiles" :key="k.key" class="bo-db-kpi" :aria-label="k.label" data-test="kpi">
      <span class="bo-db-kpi__label" data-test="label">{{ k.label }}</span>
      <span class="bo-db-kpi__value" data-test="value">{{ k.value }}</span>
      <span class="bo-db-kpi__foot">
        <span v-if="k.delta" class="bo-db-delta" :class="`is-${k.tone}`" data-test="delta">{{ k.delta }}</span>
        <span data-test="sub">{{ k.sub }}</span>
      </span>
    </section>
  </div>
</template>
