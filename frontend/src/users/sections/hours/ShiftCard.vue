<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { duration, euros, timeOf, dayMonthOfNear, dayOf } from '../../lib/format.js'

// The clock card (design/07-employee-apps/Hours.dc.html). Three looks, one per `state`:
//   off   — big value is the last shift's length, green Start;
//   on    — big value ticks, «κερδισμένα ως τώρα» grows, red End;
//   stale — the shift's date and the manager line, NO money, the button disabled.
// «Δεν έχει οριστεί ωρομίσθιο» is not a state but a note that rides on off and on alike (`hasRate`).
const props = defineProps({
  state: { type: String, required: true },
  openShift: { type: Object, default: null },
  lastShift: { type: Object, default: null },
  /** Whole seconds the open shift has run, measured against the server's now by the caller. */
  elapsedText: { type: String, default: '' },
  /** Null when there is no honest figure (absent from the payload, or no rate): the line is then not drawn at all. */
  earned: { type: Number, default: null },
  hasRate: { type: Boolean, default: true },
  /** The server's now, in ms: «θα καταγραφεί στις …» is the time the press will be recorded at. */
  nowMs: { type: Number, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle'])

const isOn = computed(() => props.state === 'on')
const isStale = computed(() => props.state === 'stale')
const recordedAt = computed(() => timeOf(props.nowMs))

/** The stale shift's date; with the year when it is not this one, so 30 Sep 2024 cannot pass for last September. */
const staleDate = computed(() => dayMonthOfNear(props.openShift.checkInAt, props.nowMs))

const pill = computed(() => {
  if (isOn.value) return t('hours.state.on', { time: timeOf(props.openShift.checkInAt) })
  if (isStale.value) return t('hours.state.stale', { date: staleDate.value })
  return t('hours.state.off')
})

const big = computed(() => {
  if (isOn.value) return props.elapsedText
  if (isStale.value) return staleDate.value
  return props.lastShift ? duration(props.lastShift.minutes) : duration(0)
})

const earnedLine = computed(() => (props.earned === null || props.state === 'off' ? '' : t('hours.card.earnedSoFar', { amount: euros(props.earned) })))

const sub = computed(() => {
  if (isOn.value) return ''
  if (isStale.value) return t('hours.card.startedAt', { day: dayOf(props.openShift.checkInAt), time: timeOf(props.openShift.checkInAt) })
  if (!props.lastShift) return t('hours.card.noShiftsYet')
  return t('hours.card.lastShift', {
    day: dayOf(props.lastShift.in),
    span: `${timeOf(props.lastShift.in)} – ${timeOf(props.lastShift.out)}`,
  })
})

const note = computed(() => {
  if (isStale.value) return ''
  return t(isOn.value ? 'hours.card.noteOn' : 'hours.card.noteOff', { time: recordedAt.value })
})
</script>

<template>
  <section class="hr-card" :class="`hr-card--${state}`" :data-state="state" aria-label="Βάρδια">
    <span class="hr-pill" data-testid="pill"><span class="hr-pill__dot"></span>{{ pill }}</span>
    <span class="hr-card__big" data-testid="big" :aria-live="isOn ? 'off' : undefined">{{ big }}</span>
    <span v-if="sub" class="hr-card__sub" data-testid="sub">{{ sub }}</span>
    <span v-if="earnedLine" class="hr-card__earned" data-testid="earned">{{ earnedLine }}</span>
    <span v-if="isStale" class="hr-card__manager" role="alert" data-testid="manager-line">{{ t('hours.card.staleManager') }}</span>
    <span v-if="!hasRate && !isStale" class="hr-card__norate" data-testid="no-rate">{{ t('hours.card.noRate') }}</span>
    <button
      type="button"
      class="hr-card__button"
      :class="{ 'hr-card__button--end': state !== 'off' }"
      data-testid="toggle"
      :disabled="busy || isStale"
      @click="emit('toggle')"
    >{{ state === 'off' ? t('hours.toggle.start') : t('hours.toggle.end') }}</button>
    <span v-if="note" class="hr-card__note" data-testid="note">{{ note }}</span>
  </section>
</template>
