<script setup>
import { ref, computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoIcon } from '../../components/index.js'
import { DAY, dayFullOf, shiftDay } from './orders.js'

// The day on screen between a previous and a next arrow; the day's name opens the native date picker. Orders exist
// only between the earliest order's day (`min`) and today, so the arrows and the picker stop there.
const props = defineProps({ date: { type: String, required: true }, today: { type: String, required: true }, min: { type: String, default: '' } })
const emit = defineEmits(['go'])

const picker = ref(null)
const canPrev = computed(() => !props.min || props.date > props.min)
const canNext = computed(() => props.date < props.today)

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
  // A cleared or half-typed date asks nothing; the field goes back to the day on screen.
  if (DAY.test(value)) emit('go', value)
  else event.target.value = props.date
}
</script>

<template>
  <div class="ord-bar" data-test="daybar">
    <span v-if="date === today" class="ord-today" data-test="is-today">{{ t('orders.day.isToday') }}</span>
    <div class="ord-nav" role="group" :aria-label="t('orders.day.aria')">
      <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev" :disabled="!canPrev" :aria-label="t('orders.day.prev')" @click="emit('go', shiftDay(date, -1))"><BoIcon name="chevron-left" /></button>
      <span class="ord-daywrap">
        <button type="button" class="ord-daylabel" data-test="label" :title="t('orders.day.pick')" @click="openPicker">{{ dayFullOf(date) }}</button>
        <!-- The native picker, opened by the label above; it sits invisibly under it so the calendar drops from there. -->
        <input ref="picker" type="date" class="ord-picker" data-test="picker" tabindex="-1" aria-hidden="true" :value="date" :min="min || undefined" :max="today" @change="pick">
      </span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :disabled="!canNext" :aria-label="t('orders.day.next')" @click="emit('go', shiftDay(date, 1))"><BoIcon name="chevron-right" /></button>
    </div>
  </div>
</template>
