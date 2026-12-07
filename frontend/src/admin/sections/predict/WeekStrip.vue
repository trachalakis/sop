<script setup>
import { BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { DAY, rangeText, whole } from './predict.js'

/**
 * The week strip: previous / next week, Today, a date picker, and the seven day cards of the payload's week.
 * Presentational: it only says which day was asked for, as `go` with a `YYYY-MM-DD`. Week dates are the server's
 * (`prevWeek`/`nextWeek`), never the browser's clock.
 */
const props = defineProps({
  week: { type: Array, default: () => [] },
  date: { type: String, required: true },
  today: { type: String, required: true },
  prevWeek: { type: String, default: null },
  nextWeek: { type: String, default: null },
})
const emit = defineEmits(['go'])

function pick(event) {
  const value = event.target.value
  if (DAY.test(value)) emit('go', value)
  else event.target.value = props.date
}
</script>

<template>
  <div class="pr-strip" data-test="strip">
    <div class="pr-strip__bar">
      <div class="pr-strip__nav" role="group" :aria-label="t('predict.week.aria')">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev-week" :aria-label="t('predict.week.prev')" :disabled="!prevWeek" @click="emit('go', prevWeek)"><BoIcon name="chevron-left" /></button>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next-week" :aria-label="t('predict.week.next')" :disabled="!nextWeek" @click="emit('go', nextWeek)"><BoIcon name="chevron-right" /></button>
      </div>
      <button v-if="date !== today" type="button" class="bo-btn bo-btn--outline" data-test="to-today" @click="emit('go', today)">{{ t('predict.week.today') }}</button>
      <input type="date" class="pr-strip__picker" data-test="picker" :aria-label="t('predict.week.pick')" :value="date" @change="pick">
    </div>
    <div class="pr-strip__days">
      <button
        v-for="c in week" :key="c.day" type="button" class="pr-daycard" data-test="day"
        :class="{ 'is-selected': c.day === date, 'is-today': c.day === today, 'is-excluded': c.excluded }"
        :aria-pressed="c.day === date ? 'true' : 'false'" @click="emit('go', c.day)"
      >
        <span class="pr-daycard__label">{{ c.label }}</span>
        <template v-if="c.covers">
          <span class="pr-daycard__value" data-test="day-covers">{{ whole(c.covers.value) }}</span>
          <span class="pr-daycard__range">{{ rangeText(c.covers) }} {{ t('predict.week.people') }}</span>
        </template>
        <span v-else class="pr-daycard__range" data-test="day-none">{{ t('predict.week.noForecast') }}</span>
        <span v-if="c.booked" class="pr-daycard__meta" data-test="day-booked">{{ t('predict.week.booked', { n: whole(c.booked) }) }}</span>
        <span v-if="c.actual !== null && c.actual !== undefined" class="pr-daycard__meta pr-daycard__actual" data-test="day-actual">{{ t('predict.week.actual', { n: whole(c.actual) }) }}</span>
        <span v-if="c.excluded" class="bo-chip bo-chip--amber" data-test="day-excluded">{{ t('predict.week.excluded') }}</span>
      </button>
    </div>
  </div>
</template>
