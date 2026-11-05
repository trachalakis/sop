<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { duration, timeOf, dayMonthOfNear } from '../../lib/format.js'

// The home's shift card (design/0b - Employee home): the state pill, today's worked time, one Start / End button.
// It is a sibling of the Hours card, not a re-skin: the Hours card's big figure is the RUNNING shift ticking on a
// monotonic clock, whereas this one's is the day's total, which only a payload moves. What the two share is the
// vocabulary (the `hours.*` copy) and the toggle (`useHome` calls the Hours endpoint and toasts with its sentences).
const props = defineProps({
  state: { type: String, required: true },
  shift: { type: Object, default: null },
  minutesToday: { type: Number, default: 0 },
  /** The server's now, ISO: «θα καταγραφεί στις …» is the time the press will be recorded at. */
  serverNow: { type: String, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle'])

const isOn = computed(() => props.state === 'on')
const isStale = computed(() => props.state === 'stale')

const pill = computed(() => {
  if (isOn.value) return t('hours.state.on', { time: timeOf(props.shift.checkInAt) })
  if (isStale.value) return t('hours.state.stale', { date: dayMonthOfNear(props.shift.checkInAt, Date.parse(props.serverNow)) })
  return t('hours.state.off')
})
const sub = computed(() => {
  if (props.minutesToday <= 0 && !isOn.value) return t('home.shift.nothingToday')
  return t(isOn.value ? 'home.shift.todaySoFar' : 'home.shift.today')
})
const note = computed(() => (isStale.value ? '' : t(isOn.value ? 'hours.card.noteOn' : 'hours.card.noteOff', { time: timeOf(props.serverNow) })))
</script>

<template>
  <section class="hm-shift" :class="`hm-shift--${state}`" :data-state="state" :aria-label="t('home.shift.label')">
    <div class="hm-shift__top">
      <span class="hm-pill" data-testid="pill"><span class="hm-pill__dot"></span>{{ pill }}</span>
      <span class="hm-shift__figure">
        <span class="hm-shift__big" :class="{ 'hm-shift__big--zero': minutesToday <= 0 && !isOn }" data-testid="today">{{ duration(minutesToday) }}</span>
        <span class="hm-shift__sub" data-testid="today-sub">{{ sub }}</span>
      </span>
    </div>
    <span v-if="isStale" class="hm-shift__manager" role="alert" data-testid="manager-line">{{ t('hours.card.staleManager') }}</span>
    <button
      type="button"
      class="hm-shift__button"
      :class="{ 'hm-shift__button--end': state !== 'off' }"
      data-testid="toggle"
      :disabled="busy || isStale"
      @click="emit('toggle')"
    >
      <svg v-if="state === 'off'" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 5l12 7-12 7z"/></svg>
      <svg v-else width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>
      {{ state === 'off' ? t('hours.toggle.start') : t('hours.toggle.end') }}
    </button>
    <span v-if="note" class="hm-shift__note" data-testid="note">{{ note }}</span>
  </section>
</template>
