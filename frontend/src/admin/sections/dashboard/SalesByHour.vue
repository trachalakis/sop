<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { barPixels, hourLabel, hourShort, money0 } from './dashboard.js'

/**
 * Sales by hour of the trading day, one bar per bucket of `chart.bars` (`{hour, money}`, hour 0-23, in trading order, so
 * a day running past midnight reads 22, 23, 00, 01). Plain markup, no charting library. The peak carries its amount;
 * hovering, clicking or focusing a bar puts that hour's amount in the note beside the title (so the keyboard drives it
 * as the pointer does). Every figure is the payload's: nothing here reads a clock.
 */
const props = defineProps({ chart: { type: Object, required: true } })

const hovered = ref(null)
const bars = computed(() => props.chart.bars || [])
const heights = computed(() => barPixels(bars.value))
const peak = computed(() => {
  let best = -1
  let max = 0
  bars.value.forEach((b, i) => { if (b.money > max) { max = b.money; best = i } })
  return best
})
const note = computed(() => {
  const b = hovered.value === null ? null : bars.value[hovered.value]
  return b ? `${hourLabel(b.hour)} · ${money0(b.money)}` : t('dashboard.chart.note')
})
const label = (b) => `${hourLabel(b.hour)} · ${money0(b.money)}`
</script>

<template>
  <section class="bo-db-card bo-db-chart" :aria-label="t('dashboard.chart.title')">
    <div class="bo-db-card__head">
      <h2 class="bo-db-card__title">{{ t('dashboard.chart.title') }}</h2>
      <span class="bo-db-card__note" data-test="note">{{ note }}</span>
      <span class="bo-db-card__aside" data-test="total">{{ money0(chart.total) }}</span>
    </div>
    <p v-if="!bars.length" class="bo-db-empty" data-test="empty">{{ t('dashboard.chart.empty') }}</p>
    <template v-else>
      <div class="bo-db-bars" @mouseleave="hovered = null">
        <button
          v-for="(b, i) in bars"
          :key="b.hour"
          type="button"
          class="bo-db-bar"
          :aria-label="label(b)"
          data-test="bar"
          @mouseenter="hovered = i"
          @click="hovered = i"
          @focus="hovered = i"
          @mouseleave="hovered = null"
          @blur="hovered = null"
        >
          <span v-if="i === peak || i === hovered" class="bo-db-bar__label" data-test="peak">{{ money0(b.money) }}</span>
          <span
            class="bo-db-bar__fill"
            :class="{ 'is-zero': b.money <= 0, 'is-hover': i === hovered }"
            :style="{ height: heights[i] + 'px' }"
            data-test="fill"
          ></span>
        </button>
      </div>
      <div class="bo-db-axis">
        <span v-for="(b, i) in bars" :key="b.hour" :class="{ 'is-hover': i === hovered }" data-test="axis">{{ hourShort(b.hour) }}</span>
      </div>
    </template>
  </section>
</template>
