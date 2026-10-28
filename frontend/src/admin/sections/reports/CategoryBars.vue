<script setup>
import { computed } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { money0, percent, shareWidth } from './reports.js'

// Sales by category. `rows` arrive RAW from the API: `{id, name, sales, share}`, EVERY section, biggest first. The API
// does not cap them (a cap in SQL would break the property that the sections add up to the headline), so the cap is
// here: the seven biggest are named and everything after them is gathered into ONE row that is the SUM of what it
// dropped, so what is on screen still totals what the API's rows total. The order is the API's; nothing is re-sorted.
//
// `title` and `subtitle` come from the page, because the same panel is "what Maria sells" in the per-waiter view.
const props = defineProps({
  rows: { type: Array, required: true },
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
})

// The design shows seven and "everything else".
const NAMED = 7

const shown = computed(() => {
  const named = props.rows.slice(0, NAMED).map((r) => ({ key: r.id, name: r.name, sales: Number(r.sales) || 0, share: Number(r.share) || 0 }))
  const dropped = props.rows.slice(NAMED)
  if (!dropped.length) return named
  const sum = (field) => dropped.reduce((a, r) => a + (Number(r[field]) || 0), 0)
  return [...named, { key: 'other', name: t('reports.categories.other'), sales: sum('sales'), share: sum('share') }]
})

// Bars are drawn against the biggest row ON SCREEN, which can be the gathered row: against the biggest section alone
// it would be clipped at 100% and no longer comparable with the rows above it.
const biggest = computed(() => Math.max(0, ...shown.value.map((r) => r.sales)))

// A share that sold something never prints as "0%" beside a non-zero amount (era-wide there are dozens of sections, so
// small shares are the common case). Under half a percent it gains a decimal, and under 0,05% (which would still print
// "0,0%") it is "<0,1%", the same marker the hour chart uses, so the figure printed is never smaller than the true one.
const sharePct = (share) => {
  const whole = percent(share)
  if (!(share > 0) || whole !== '0%') return whole
  const tenths = percent(share, 1)
  return tenths === '0,0%' ? t('reports.hours.lessThan', { value: '0,1%' }) : tenths
}

const lines = computed(() =>
  shown.value.map((r) => ({
    key: r.key,
    name: r.name,
    width: shareWidth(r.sales, biggest.value),
    pct: sharePct(r.share),
    amount: money0(r.sales),
  })),
)
</script>

<template>
  <section class="bo-rep-panel bo-rep-cats" :aria-label="title">
    <div class="bo-rep-panel__head">
      <h2 class="bo-rep-panel__title">{{ title }}</h2>
      <span v-if="subtitle" class="bo-rep-panel__note" data-test="subtitle">{{ subtitle }}</span>
    </div>

    <BoEmpty v-if="!lines.length" data-test="empty">{{ t('reports.categories.empty') }}</BoEmpty>

    <div v-else class="bo-rep-cats__list">
      <div v-for="line in lines" :key="line.key" class="bo-rep-cats__row" data-test="row">
        <span class="bo-rep-cats__name" data-test="name" :title="line.name">{{ line.name }}</span>
        <span class="bo-rep-cats__track"><span class="bo-rep-cats__bar" data-test="bar" :style="{ width: line.width }"></span></span>
        <span class="bo-rep-cats__pct" data-test="pct">{{ line.pct }}</span>
        <span class="bo-rep-cats__amount" data-test="amount">{{ line.amount }}</span>
      </div>
    </div>
  </section>
</template>
