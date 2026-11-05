<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import BookingBlock from './BookingBlock.vue'
import { t } from '../../lib/i18n.js'
import { overlapFlags } from './overlap.js'
import { RANGES, clampDuration, hm, minutesOf } from './time.js'

// The R1 grid: tables down the side, time across the top, one block per booking, the red now line, and a row for the
// bookings that have no table yet. Geometry is in minutes from 00:00 of `date`, so All-day (12:00 to 02:00) shows
// after-midnight bookings to the right of 23:30 where service puts them.
//
// The now line stands where the payload's `serverNow` says: nothing here reads a clock.
const props = defineProps({
  date: { type: String, required: true },
  serverNow: { type: String, required: true },
  tables: { type: Array, required: true },
  reservations: { type: Array, required: true },
  range: { type: String, default: 'dinner' },
  selectedId: { type: Number, default: null },
  /** (id, durationMinutes) => Promise: the drop. The preview stays drawn until it settles. */
  commitResize: { type: Function, default: null },
})
const emit = defineEmits(['open', 'create'])

const win = computed(() => RANGES[props.range] || RANGES.dinner)
const len = computed(() => win.value.to - win.value.from)
const colSize = computed(() => `${(30 / len.value) * 100}% 100%`)

// ── the drag ────────────────────────────────────────────────────────────────────────────────────────────────────
/** `{id, startX, startDur, startMin, perMin, dur, committing}` while a block's right edge is held (or its drop is in flight). */
const drag = ref(null)
let swallowClick = false

function onGrab(event, item) {
  event.preventDefault()
  event.stopPropagation()
  const track = event.currentTarget.closest('[data-track]')
  const px = track ? track.getBoundingClientRect().width : 0
  drag.value = {
    id: item.r.id,
    startX: event.clientX ?? 0,
    startDur: item.r.durationMinutes,
    startMin: item.start,
    perMin: (px > 0 ? px : 1000) / len.value,
    dur: item.r.durationMinutes,
    committing: false,
  }
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', onUp)
}

function onMove(event) {
  const g = drag.value
  if (!g || g.committing) return
  const raw = g.startDur + ((event.clientX ?? g.startX) - g.startX) / g.perMin
  drag.value = { ...g, dur: clampDuration(raw, g.startMin) }
}

function stopListening() {
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
  window.removeEventListener('pointercancel', onUp)
}

async function onUp() {
  const g = drag.value
  stopListening()
  if (!g || g.committing) return
  if (g.dur === g.startDur || !props.commitResize) {
    drag.value = null
    return
  }
  // The click that ends a drag lands on the block; it is not a request to open it.
  swallowClick = true
  setTimeout(() => { swallowClick = false }, 0)
  drag.value = { ...g, committing: true }
  try {
    await props.commitResize(g.id, g.dur)
  } finally {
    drag.value = null
  }
}
onBeforeUnmount(stopListening)

// ── the day ─────────────────────────────────────────────────────────────────────────────────────────────────────
const items = computed(() =>
  props.reservations.map((r) => ({
    r,
    start: minutesOf(r.dateTime, props.date),
    dur: drag.value && drag.value.id === r.id ? drag.value.dur : r.durationMinutes,
  }))
)

/** While an edge is held the server has not been asked: the overlap rule is re-run on the draft. Otherwise the payload's flags. */
const flags = computed(() => (drag.value ? overlapFlags(items.value.map((i) => ({ ...i.r, durationMinutes: i.dur }))) : null))
const overlapOf = (r) => (flags.value ? flags.value[r.id] : r.overlap)

// Only the occupying statuses sit on the grid: a cancelled or no-show booking leaves it entirely (its table is
// cleared server-side too), so neither a table row nor the "no table yet" row shows it.
const live = computed(() => items.value.filter((i) => i.r.status === 'pending' || i.r.status === 'arrived').sort((a, b) => a.start - b.start))
const inRange = (i) => i.start < win.value.to && i.start + i.dur > win.value.from
const tableNames = computed(() => new Set(props.tables.map((tb) => tb.name)))
/** The booking's tables that this screen has a row for; a booking holding none of them (a deactivated table) counts as unassigned. */
const placed = (i) => i.r.tables.filter((n) => tableNames.value.has(n))

function view(i, rowTable, top) {
  const from = win.value.from
  const start = Math.max(i.start, from)
  const end = Math.min(i.start + i.dur, win.value.to)
  const others = rowTable === null ? [] : placed(i).filter((n) => n !== rowTable)
  return {
    r: i.r,
    start: i.start,
    dur: i.dur,
    left: `${((start - from) / len.value) * 100}%`,
    width: `${Math.max(4, ((end - start) / len.value) * 100 - 0.4)}%`,
    top,
    overlap: overlapOf(i.r),
    sizing: Boolean(drag.value && drag.value.id === i.r.id),
    selected: props.selectedId === i.r.id,
    joined: others.length ? t('reservations.block.joinedWith', { tables: others.join(' + ') }) : '',
    item: i,
  }
}

const rows = computed(() =>
  props.tables.map((tb) => ({
    table: tb,
    blocks: live.value.filter((i) => inRange(i) && placed(i).includes(tb.name)).map((i) => view(i, tb.name, '4px')),
  }))
)

/** Bookings with no table: stacked in lanes so two that overlap in time do not hide each other. */
const unassigned = computed(() => {
  const lanes = []
  const blocks = live.value
    .filter((i) => inRange(i) && placed(i).length === 0)
    .map((i) => {
      let lane = 0
      while (lanes[lane] !== undefined && lanes[lane] > i.start) lane++
      lanes[lane] = i.start + i.dur
      return view(i, null, `${4 + lane * 40}px`)
    })
  return { blocks, height: `${8 + Math.max(1, lanes.length) * 40}px` }
})

const ticks = computed(() => {
  const out = []
  for (let m = win.value.from; m < win.value.to; m += 30) out.push({ minute: m, hour: m % 60 === 0, label: m % 60 === 0 ? hm(m) : '' })
  return out
})

const now = computed(() => {
  const minute = minutesOf(props.serverNow, props.date)
  const show = minute >= win.value.from && minute <= win.value.to
  return { show, left: `${((minute - win.value.from) / len.value) * 100}%`, label: hm(minute) }
})

// ── clicks ──────────────────────────────────────────────────────────────────────────────────────────────────────
function openBlock(id) {
  if (swallowClick) {
    swallowClick = false
    return
  }
  emit('open', id)
}

/** An empty slot books that table at that half hour. */
function onTrackClick(event, table) {
  if (swallowClick) return
  const rect = event.currentTarget.getBoundingClientRect()
  let minute = win.value.from
  if (rect.width > 0) {
    const slot = Math.floor((((event.clientX - rect.left) / rect.width) * len.value) / 30)
    minute = win.value.from + Math.max(0, Math.min(len.value / 30 - 1, slot)) * 30
  }
  emit('create', { minutes: minute, table: table.name })
}
</script>

<template>
  <section class="rv-timeline" data-testid="timeline" :aria-label="t('reservations.timeline.label')" :class="{ 'rv-timeline--dragging': drag }">
    <div class="rv-axis">
      <div class="rv-axis__corner">{{ t('reservations.timeline.table') }}</div>
      <div class="rv-axis__ticks">
        <span v-for="tk in ticks" :key="tk.minute" class="rv-tick" :class="{ 'rv-tick--hour': tk.hour }" data-testid="tick">{{ tk.label }}</span>
        <template v-if="now.show">
          <span class="rv-nowline" data-testid="now-line" :style="{ left: now.left }" />
          <span class="rv-nowpill" data-testid="now-label" :style="{ left: now.left }">{{ now.label }}</span>
        </template>
      </div>
    </div>

    <div class="rv-grid">
      <div v-if="unassigned.blocks.length" class="rv-row rv-row--unassigned" data-testid="unassigned-row">
        <div class="rv-row__label rv-row__label--unassigned">
          <span class="rv-row__title">{{ t('reservations.timeline.noTable') }}</span>
          <span class="rv-row__note">{{ t('reservations.timeline.toSeat', { n: unassigned.blocks.length }) }}</span>
        </div>
        <div class="rv-track rv-track--unassigned" data-track data-testid="unassigned-track" :style="{ minHeight: unassigned.height, backgroundSize: colSize }">
          <BookingBlock v-for="b in unassigned.blocks" :key="b.r.id" :view="b" @open="openBlock" @grab="onGrab($event, b.item)" />
          <span v-if="now.show" class="rv-nowline rv-nowline--row" data-testid="now-line-row" :style="{ left: now.left }" />
        </div>
      </div>

      <div v-for="row in rows" :key="row.table.id" class="rv-row">
        <div class="rv-row__label"><span class="rv-row__title">{{ row.table.name }}</span></div>
        <div
          class="rv-track"
          data-track
          data-testid="track"
          :data-table="row.table.name"
          role="button"
          :aria-label="t('reservations.timeline.book', { table: row.table.name })"
          :style="{ backgroundSize: colSize }"
          @click="onTrackClick($event, row.table)"
        >
          <BookingBlock v-for="b in row.blocks" :key="b.r.id" :view="b" @open="openBlock" @grab="onGrab($event, b.item)" />
          <span v-if="now.show" class="rv-nowline rv-nowline--row" data-testid="now-line-row" :style="{ left: now.left }" />
        </div>
      </div>
    </div>
  </section>
</template>
