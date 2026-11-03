<script setup>
import { computed } from 'vue'
import { BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { athensTime, shiftDay } from './attendance.js'

/**
 * The day bar: previous, the day's name, next, Back to today, a date picker, and the clock note. Presentational: the
 * day is the payload's (`day`, whose `hasPrev`/`hasNext`/`min`/`max` the SERVER decided), and the only thing it does
 * is say which day the owner asked for, as `go` with a `YYYY-MM-DD`. The arrows are calendar arithmetic on the day
 * key, never on the clock. The picker is clamped to `[day.min, day.max]` twice (the native attributes, and here, since
 * a typed date ignores them): an out-of-range or cleared value asks nothing and the field is put back.
 */
const props = defineProps({
  /** `day` of the payload: `{key, label, today, hasPrev, hasNext, min, max}`. */
  day: { type: Object, required: true },
  /** The server's clock, for the "Now 21:40" note (never the browser's). */
  serverNow: { type: String, default: null },
})
const emit = defineEmits(['go'])

const clock = computed(() =>
  props.day.today && props.serverNow
    ? t('attendance.day.clockNow', { time: athensTime(props.serverNow) })
    : t('attendance.day.clockClosed')
)

function pick(event) {
  const value = event.target.value
  if (/^\d{4}-\d{2}-\d{2}$/.test(value) && value >= props.day.min && value <= props.day.max) {
    emit('go', value)
    return
  }
  event.target.value = props.day.key
}
</script>

<template>
  <div class="bo-at-bar" data-test="daybar">
    <div class="bo-at-bar__nav" role="group" :aria-label="t('attendance.day.aria')">
      <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev" :aria-label="t('attendance.day.prev')" :disabled="!day.hasPrev" @click="emit('go', shiftDay(day.key, -1))"><BoIcon name="chevron-left" /></button>
      <span class="bo-at-bar__label" data-test="label">{{ day.label }}</span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :aria-label="t('attendance.day.next')" :disabled="!day.hasNext" @click="emit('go', shiftDay(day.key, 1))"><BoIcon name="chevron-right" /></button>
    </div>
    <button v-if="!day.today" type="button" class="bo-btn bo-btn--outline" data-test="to-today" @click="emit('go', day.max)">{{ t('attendance.day.today') }}</button>
    <input type="date" class="bo-at-bar__picker" data-test="picker" :aria-label="t('attendance.day.pick')" :value="day.key" :min="day.min" :max="day.max" @change="pick">
    <span class="bo-at-bar__clock" data-test="clock">{{ clock }}</span>
  </div>
</template>
