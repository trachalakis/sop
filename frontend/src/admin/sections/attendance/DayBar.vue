<script setup>
import { ref } from 'vue'
import { BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { shiftDay } from './attendance.js'

/**
 * The day bar, the Orders and Reservations pages' own: a previous and a next arrow with the day's name between them,
 * and the name is a button that opens the native date picker. There is no back-to-today button and no separate date
 * field. Presentational: the day is the payload's (`day`, whose `hasPrev`/`hasNext`/`min`/`max` the SERVER decided),
 * and the only thing it does is say which day the owner asked for, as `go` with a `YYYY-MM-DD`. The arrows are calendar
 * arithmetic on the day key, never on the clock. The picker is clamped to `[day.min, day.max]` twice (the native
 * attributes, and here, since a typed date ignores them): an out-of-range or cleared value asks nothing and the field
 * is put back.
 */
const props = defineProps({
  /** `day` of the payload: `{key, label, today, hasPrev, hasNext, min, max}`. */
  day: { type: Object, required: true },
})
const emit = defineEmits(['go'])

const picker = ref(null)

function openPicker() {
  const el = picker.value
  if (!el) return
  // showPicker() needs a user gesture (this click) and is missing in old browsers, where focus + click still opens it.
  try {
    if (typeof el.showPicker === 'function') { el.showPicker(); return }
  } catch { /* fall through */ }
  el.focus()
  el.click()
}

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
      <span class="bo-at-bar__daywrap">
        <button type="button" class="bo-at-bar__label" data-test="label" :title="t('attendance.day.pick')" @click="openPicker">{{ day.label }}</button>
        <!-- The native picker, opened by the label above; it sits invisibly under it so the calendar drops from there. -->
        <input ref="picker" type="date" class="bo-at-bar__picker" data-test="picker" tabindex="-1" aria-hidden="true" :value="day.key" :min="day.min" :max="day.max" @change="pick">
      </span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :aria-label="t('attendance.day.next')" :disabled="!day.hasNext" @click="emit('go', shiftDay(day.key, 1))"><BoIcon name="chevron-right" /></button>
    </div>
  </div>
</template>
