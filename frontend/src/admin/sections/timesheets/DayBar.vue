<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { dayLabel, duration, money, worstOf } from './timesheets.js'

/**
 * The month's hours, one bar per day: presentational, drawn only from `days` (the payload's own). The one thing it
 * owns is which bar is hovered, because that is a reading aid and nothing else on the page depends on it. The scale is
 * the design's: the longest day is 112px, any other is at least 2px so that a day with an entry is never invisible.
 * A bar's colour is the worst thing in its day (red for a long, short or wrong shift, amber for one that is incomplete),
 * a day off is grey, and the hovered bar is the dark green.
 */
const props = defineProps({
  /** `days` of the payload: `[{date, weekday, weekend, shifts, dayMinutes, dayPay}]`. */
  days: { type: Array, required: true },
})

const PLOT_PX = 112

const hover = ref(null)

const peakMinutes = computed(() => props.days.reduce((n, d) => Math.max(n, d.dayMinutes || 0), 0))
const peak = computed(() => (peakMinutes.value > 0 ? props.days.find((d) => d.dayMinutes === peakMinutes.value) : null))
const hovered = computed(() => (hover.value === null ? null : props.days.find((d) => d.date === hover.value) || null))

const bars = computed(() =>
  props.days.map((d) => {
    const off = d.shifts.length === 0
    const worst = worstOf(d.shifts)
    return {
      date: d.date,
      n: Number(d.date.slice(8, 10)),
      weekend: d.weekend,
      height: Math.max(2, Math.round(((d.dayMinutes || 0) / (peakMinutes.value || 1)) * PLOT_PX)),
      off,
      worst,
      label: off ? t('timesheets.bar.off', { day: dayLabel(d.date) }) : t('timesheets.bar.label', { day: dayLabel(d.date), hours: duration(d.dayMinutes) }),
    }
  })
)

const note = computed(() => {
  const h = hovered.value
  if (h) {
    return h.shifts.length
      ? t('timesheets.bar.hover', { day: dayLabel(h.date), hours: duration(h.dayMinutes), pay: money(h.dayPay) })
      : t('timesheets.bar.off', { day: dayLabel(h.date) })
  }
  const p = peak.value
  return p ? t('timesheets.bar.peak', { day: dayLabel(p.date), hours: duration(p.dayMinutes) }) : t('timesheets.bar.none')
})
</script>

<template>
  <section class="bo-ts-bar" :aria-label="t('timesheets.bar.title')" data-test="daybar">
    <div class="bo-ts-bar__head">
      <span class="bo-ts-bar__title">{{ t('timesheets.bar.title') }}</span>
      <span class="bo-ts-bar__note" data-test="note">{{ note }}</span>
    </div>
    <div class="bo-ts-bar__plot">
      <button
        v-for="bar in bars"
        :key="bar.date"
        type="button"
        class="bo-ts-bar__col"
        data-test="bar"
        :aria-label="bar.label"
        @mouseenter="hover = bar.date"
        @focus="hover = bar.date"
        @click="hover = bar.date"
      >
        <span
          class="bo-ts-bar__fill"
          data-test="fill"
          :class="{ 'is-off': bar.off, 'is-bad': bar.worst === 'bad', 'is-warn': bar.worst === 'warn', 'is-hover': hover === bar.date }"
          :style="{ height: `${bar.height}px` }"
        />
      </button>
    </div>
    <div class="bo-ts-bar__ticks">
      <span v-for="bar in bars" :key="bar.date" class="bo-ts-bar__tick" data-test="tick" :class="{ 'is-weekend': bar.weekend, 'is-hover': hover === bar.date }">{{ bar.n }}</span>
    </div>
  </section>
</template>
