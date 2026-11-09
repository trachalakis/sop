<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { duration } from '../timesheets/timesheets.js'
import { hm } from './rota.js'

/**
 * One shift on the grid. Presentational: the grid hands it the placement (`geometry` in percent of the track, the
 * lane's `top`), the person (null = to fill) and says whether it is being dragged (`sizing`, with the `end` the drag
 * is showing). `shift.out` is expected normalised (never at or before `in`): the grid does that for a live draft.
 */
const props = defineProps({
  shift: { type: Object, required: true },
  person: { type: Object, default: null },
  roleLabel: { type: String, default: '' },
  geometry: { type: Object, required: true },
  top: { type: Number, default: 6 },
  sizing: { type: Boolean, default: false },
  end: { type: Number, default: null },
  /** A live draft being typed in the editor: drawn, never interactive. */
  preview: { type: Boolean, default: false },
  /** Whether the drag handle is offered (not when the shift runs past the visible window). */
  resizable: { type: Boolean, default: true },
})
const emit = defineEmits(['open', 'grab'])

const isOpen = computed(() => props.shift.userId === null || props.shift.userId === undefined)
const out = computed(() => (props.sizing && props.end !== null ? props.end : props.shift.out))
const name = computed(() => (isOpen.value ? t('rota.open') : props.person ? props.person.name : '—'))
const initials = computed(() => (isOpen.value ? '?' : props.person ? props.person.initials : '—'))
const length = computed(() => duration(out.value - props.shift.in))
const aria = computed(() => t('rota.blockAria', { who: name.value, role: props.roleLabel, from: hm(props.shift.in), to: hm(out.value) }))
const grabAria = computed(() => t('rota.grab', { name: name.value, time: hm(out.value) }))
</script>

<template>
  <div
    class="bo-rota-block"
    :class="{ 'is-open': isOpen, 'is-sizing': sizing, 'is-preview': preview }"
    :style="{ left: `${geometry.leftPct}%`, width: `${geometry.widthPct}%`, top: `${top}px` }"
    role="button"
    :tabindex="preview ? -1 : 0"
    :aria-label="aria"
    :title="`${hm(shift.in)}–${hm(out)}`"
    data-test="block"
    @click.stop="emit('open', shift.id)"
    @keydown.enter.prevent.stop="emit('open', shift.id)"
    @keydown.space.prevent.stop="emit('open', shift.id)"
  >
    <span class="bo-rota-block__av" aria-hidden="true">{{ initials }}</span>
    <span class="bo-rota-block__name">{{ name }}</span>
    <span class="bo-rota-block__meta">{{ length }}</span>
    <span
      v-if="resizable && !preview"
      class="bo-rota-grip"
      role="separator"
      :aria-label="grabAria"
      @pointerdown.stop="emit('grab', $event, shift)"
      @click.stop
    />
  </div>
</template>
