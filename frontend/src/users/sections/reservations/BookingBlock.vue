<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { timeOf } from '../../lib/format.js'
import { durText, hm } from './time.js'
import { guestsText, statusName } from './labels.js'

// One booking on the grid. Everything positional arrives precomputed in `view` (Timeline owns the geometry and the
// drag); this draws it and reports the two gestures: open, and grab the right edge.
const props = defineProps({
  view: { type: Object, required: true },
})
defineEmits(['open', 'grab'])

const r = computed(() => props.view.r)
const meta = computed(() => {
  const v = props.view
  if (v.sizing) return `${hm(v.start)}–${hm(v.start + v.dur)} · ${durText(v.dur)}`
  return `${r.value.adults}${r.value.minors ? `+${r.value.minors}` : ''} · ${timeOf(r.value.dateTime)}`
})
const aria = computed(() => {
  const base = t('reservations.block.aria', {
    name: r.value.name,
    guests: guestsText(r.value),
    time: timeOf(r.value.dateTime),
    duration: durText(props.view.dur),
    status: statusName(r.value.status),
  })
  return props.view.overlap ? `${base}, ${t('reservations.block.overlap')}` : base
})
</script>

<template>
  <button
    type="button"
    class="rv-block"
    :class="[`rv-st--${r.status}`, { 'rv-block--selected': view.selected, 'rv-block--sizing': view.sizing, 'rv-block--overlap': view.overlap }]"
    data-testid="block"
    :data-id="r.id"
    :style="{ left: view.left, width: view.width, top: view.top }"
    :aria-label="aria"
    @click.stop="$emit('open', r.id)"
  >
    <span class="rv-block__name">{{ r.name }}</span>
    <span class="rv-block__meta">{{ meta }}</span>
    <span v-if="view.joined" class="rv-block__join" data-testid="joined">{{ view.joined }}</span>
    <span v-if="view.overlap" class="rv-block__warn" data-testid="overlap" :title="t('reservations.block.overlapTitle')">!</span>
    <span
      class="rv-block__grip"
      data-testid="grip"
      role="separator"
      :aria-label="t('reservations.block.grab', { name: r.name, duration: durText(view.dur) })"
      @pointerdown="$emit('grab', $event)"
      @click.stop
    ><i /></span>
  </button>
</template>
