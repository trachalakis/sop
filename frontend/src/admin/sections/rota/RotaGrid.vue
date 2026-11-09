<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { plural, t } from '../../lib/i18n.js'
import { GRID, blockGeometry, hm, snapResize, stackLanes } from './rota.js'
import ShiftBlock from './ShiftBlock.vue'

/**
 * The grid: one row per schedulable role, one column per hour of the visible window. Everything is measured in minutes
 * from the rota day's Athens midnight (`rota.js`); blocks are placed in percent of the track, so the layout needs no
 * clock and no zone. The grid owns the pointer work only, and says what the owner meant:
 *
 *  - `add(roleId, minute)`   a click on an empty stretch of a role row (minute on the 15-minute grid);
 *  - `edit(id)`              a click on a block;
 *  - `resize(id, minute)`    a drag of a block's right edge ended (the page snaps and saves it);
 *  - `copy`                  the empty-day call to action.
 *
 * `shifts` arrive in minutes with a NORMALISED end (the page does that for a live draft), `{id, userId, roleId, in, out,
 * preview?}`.
 */
const props = defineProps({
  roles: { type: Array, default: () => [] },
  shifts: { type: Array, default: () => [] },
  people: { type: Array, default: () => [] },
  view: { type: Object, required: true },
  /** The server's now as minutes on the day, null when it is not within the day on screen. */
  nowMinute: { type: Number, default: null },
  empty: { type: Boolean, default: false },
  weekdayGen: { type: String, default: '' },
})
const emit = defineEmits(['add', 'edit', 'resize', 'copy'])

const length = computed(() => props.view.endMinute - props.view.startMinute)
const ticks = computed(() => {
  const out = []
  for (let m = Math.ceil(props.view.startMinute / 60) * 60; m < props.view.endMinute; m += 60) {
    out.push({ minute: m, label: hm(m), left: ((m - props.view.startMinute) / length.value) * 100 })
  }
  return out
})
const nowLeft = computed(() => (
  props.nowMinute !== null && props.nowMinute >= props.view.startMinute && props.nowMinute <= props.view.endMinute
    ? ((props.nowMinute - props.view.startMinute) / length.value) * 100
    : null
))
const gridLines = computed(() => ({
  backgroundImage: 'linear-gradient(to right, var(--bo-divider) 1px, transparent 1px)',
  backgroundSize: `${(60 / length.value) * 100}% 100%`,
}))

const personById = (id) => props.people.find((p) => p.id === id) || null
const anyShift = computed(() => props.shifts.some((s) => !s.preview))

// The width of a track, so a very short block never draws thinner than a thumb (see `blockGeometry`).
const trackEls = ref([])
const trackPx = ref(0)
function measure() {
  const el = trackEls.value.find(Boolean)
  trackPx.value = el ? el.getBoundingClientRect().width : 0
}
onMounted(() => { measure(); window.addEventListener('resize', measure) })
onBeforeUnmount(() => { window.removeEventListener('resize', measure); stopDrag() })

const LANE = 44
const PAD = 6

/** The stretches of the visible window nobody in this role covers. */
function gapsOf(spans) {
  const sorted = spans.map((s) => [Math.max(s.in, props.view.startMinute), Math.min(s.out, props.view.endMinute)])
    .filter(([a, b]) => b > a).sort((a, b) => a[0] - b[0])
  const out = []
  let cursor = props.view.startMinute
  for (const [a, b] of sorted) {
    if (a > cursor) out.push([cursor, a])
    cursor = Math.max(cursor, b)
  }
  if (cursor < props.view.endMinute) out.push([cursor, props.view.endMinute])
  return out.map(([a, b]) => ({
    left: ((a - props.view.startMinute) / length.value) * 100,
    width: ((b - a) / length.value) * 100,
  }))
}

/** A shift as the drag is showing it. */
const dragged = (shift) => (sizing.value && sizing.value.moved && sizing.value.id === shift.id ? { ...shift, out: sizing.value.end } : shift)

const rows = computed(() => props.roles.map((role) => {
  const mine = props.shifts.filter((s) => s.roleId === role.id)
  const lanes = stackLanes(mine)
  const blocks = mine
    .map((shift, i) => ({ shift, lane: lanes[i], geometry: blockGeometry(dragged(shift), props.view, trackPx.value) }))
    .filter((b) => b.geometry.widthPct > 0)
  const real = mine.filter((s) => !s.preview).length
  const laneCount = blocks.length ? Math.max(...blocks.map((b) => b.lane)) + 1 : 1
  return {
    role,
    blocks,
    count: real,
    covered: real > 0,
    height: Math.max(56, laneCount * LANE + PAD * 2),
    gaps: anyShift.value ? gapsOf(mine) : [],
  }
}))

// ---- pointer work -------------------------------------------------------------------------------------------------

let suppressClick = false
const sizing = ref(null) // {id, left, width, startX, moved, end}
let listening = false

function minuteAt(clientX, left, width) {
  if (!(width > 0)) return props.view.startMinute
  const ratio = Math.min(1, Math.max(0, (clientX - left) / width))
  return props.view.startMinute + ratio * length.value
}

function onTrackClick(role, event) {
  if (suppressClick) return
  const rect = event.currentTarget.getBoundingClientRect()
  const minute = Math.round(minuteAt(event.clientX, rect.left, rect.width) / GRID) * GRID
  emit('add', role.id, minute)
}

function onOpen(id) {
  // A resize released over its own block makes the browser click the block: that is the end of a drag, not an edit.
  if (suppressClick) return
  emit('edit', id)
}

function onGrab(event, shift) {
  const track = event.target.closest('.bo-rota-track')
  if (!track || (event.button !== undefined && event.button > 0)) return
  const rect = track.getBoundingClientRect()
  if (!(rect.width > 0)) return
  sizing.value = { id: shift.id, in: shift.in, left: rect.left, width: rect.width, startX: event.clientX, moved: false, end: shift.out }
  listening = true
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', onCancel)
}

function onMove(event) {
  const s = sizing.value
  if (!s) return
  if (Math.abs(event.clientX - s.startX) > 3) s.moved = true
  if (s.moved) s.end = snapResize(minuteAt(event.clientX, s.left, s.width), s.in, props.view.endMinute)
}

function stopDrag() {
  if (!listening) return
  listening = false
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
  window.removeEventListener('pointercancel', onCancel)
}

function onUp(event) {
  const s = sizing.value
  stopDrag()
  sizing.value = null
  if (!s || !s.moved) return
  // A drag that ends off the block makes the browser click the common ancestor: that click is not a new shift.
  suppressClick = true
  setTimeout(() => { suppressClick = false }, 0)
  emit('resize', s.id, minuteAt(event.clientX, s.left, s.width))
}

function onCancel() {
  stopDrag()
  sizing.value = null
}
</script>

<template>
  <section class="bo-rota-grid" data-test="grid">
    <div class="bo-rota-axis">
      <div />
      <div class="bo-rota-axis__track">
        <span v-for="tick in ticks" :key="tick.minute" class="bo-rota-tick" :style="{ left: `${tick.left}%` }">{{ tick.label }}</span>
        <span v-if="nowLeft !== null" class="bo-rota-now" :style="{ left: `${nowLeft}%` }" />
      </div>
    </div>

    <div v-if="!roles.length" class="bo-rota-empty">{{ t('rota.noRoles') }}</div>

    <div v-for="(row, i) in rows" :key="row.role.id" class="bo-rota-row" data-test="row">
      <div class="bo-rota-row__label">
        <span class="bo-rota-row__name" :class="{ 'is-uncovered': anyShift && !row.covered }">{{ row.role.label }}</span>
        <span class="bo-rota-row__sub" :class="{ 'is-gap': anyShift && !row.covered }">{{ row.covered ? plural('rota.shiftsCount', row.count) : t('rota.nobodyOn') }}</span>
      </div>
      <div
        :ref="(el) => { trackEls[i] = el }"
        class="bo-rota-track"
        :style="[gridLines, { minHeight: `${row.height}px` }]"
        data-test="track"
        @click="onTrackClick(row.role, $event)"
      >
        <span v-for="(gap, g) in row.gaps" :key="g" class="bo-rota-gap" :title="t('rota.legend.gap')" :style="{ left: `${gap.left}%`, width: `${gap.width}%` }" />
        <ShiftBlock
          v-for="b in row.blocks"
          :key="b.shift.id"
          :shift="b.shift"
          :person="personById(b.shift.userId)"
          :role-label="row.role.label"
          :geometry="b.geometry"
          :top="PAD + b.lane * LANE"
          :sizing="!!sizing && sizing.id === b.shift.id && sizing.moved"
          :end="sizing && sizing.id === b.shift.id ? sizing.end : null"
          :preview="!!b.shift.preview"
          :resizable="b.shift.out <= view.endMinute"
          @open="onOpen"
          @grab="onGrab"
        />
        <span v-if="nowLeft !== null" class="bo-rota-now" :style="{ left: `${nowLeft}%` }" />
      </div>
    </div>

    <div v-if="empty && roles.length" class="bo-rota-empty" data-test="empty">
      <span class="bo-rota-empty__title">{{ t('rota.emptyDay') }}</span>
      <span>{{ t('rota.copy.hint', { day: weekdayGen }) }}</span>
      <button type="button" class="bo-btn bo-btn--primary" data-test="copy" @click="emit('copy')">{{ t('rota.copy.action', { day: weekdayGen }) }}</button>
    </div>
  </section>
</template>
