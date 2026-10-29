<script setup>
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

// Every figure arrives already formatted: `value` is a string, `delta` is { text, tone } or null, and `vs` is the line
// that names the population the figure is over (§1.3 — the three KPIs are over three different denominators, and the
// legacy page prints another number for sales per guest). The row formats nothing and composes nothing.
// `note` is one sentence that explains a figure the cards cannot: it is a visible line UNDER the grid, never inside a
// card (a sentence that long in a 170px card would stretch every sibling of the grid row) and never a tooltip (it would
// hide the explanation behind a hover, and fail on touch). The page composes it so that it names the figure it is about.
defineProps({
  kpis: { type: Array, required: true },
  note: { type: String, default: '' },
})

// A delta is a comparison, not a colour: the tone was decided where the metric's direction is known.
const TONES = { good: 'success', bad: 'red' }
const tone = (delta) => (delta && TONES[delta.tone]) || 'default'
</script>

<template>
  <div class="bo-kpis-wrap">
    <div class="bo-kpis">
      <div v-for="(kpi, i) in kpis" :key="i" class="bo-kpi" data-test="kpi">
        <span class="bo-kpi__label" data-test="label">{{ kpi.label }}</span>
        <span class="bo-kpi__value" data-test="value" :style="{ '--kpi-chars': String(kpi.value).length }">{{ kpi.value }}</span>
        <span class="bo-kpi__foot">
          <BoChip data-test="delta" :tone="tone(kpi.delta)">{{ kpi.delta ? kpi.delta.text : t('reports.delta.none') }}</BoChip>
          <span data-test="vs">{{ kpi.vs }}</span>
        </span>
      </div>
    </div>
    <p v-if="note" class="bo-kpis__note" data-test="note">{{ note }}</p>
  </div>
</template>
