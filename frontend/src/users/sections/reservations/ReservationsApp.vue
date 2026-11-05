<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Timeline from './Timeline.vue'
import ListView from './ListView.vue'
import BookingDrawer from './BookingDrawer.vue'
import BookingForm from './BookingForm.vue'
import DayList from './DayList.vue'
import ActionSheet from './ActionSheet.vue'
import { useReservations } from './useReservations.js'
import { useBreakpoint } from './useBreakpoint.js'
import { t, plural } from '../../lib/i18n.js'
import { statusName } from './labels.js'
import { longDayOf } from '../../lib/format.js'
import { RANGES, isoAt, minutesOf, tradingDateOf } from './time.js'
import './reservations.css'

// The payload of GET /reservations-app/api/data, spread by main.js as props.
const props = defineProps({
  date: { type: String, required: true },
  serverNow: { type: String, required: true },
  window: { type: Object, default: () => ({}) },
  tables: { type: Array, default: () => [] },
  reservations: { type: Array, default: () => [] },
})

const res = useReservations(props)
const { wide } = useBreakpoint()
onMounted(() => {
  res.start()
  document.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  res.stop()
  document.removeEventListener('keydown', onKey)
})

const view = ref('timeline')
const range = ref('dinner')
const rangeKeys = ['lunch', 'dinner', 'all']

/** The open drawer: `{id}` for a booking, `{init}` for a new one, null for none. */
const drawer = ref(null)
const errors = ref({})
const current = computed(() => (drawer.value && drawer.value.id != null ? res.reservations.value.find((r) => r.id === drawer.value.id) || null : null))
// A booking that has left the payload (moved to another day by an edit, removed since) takes its drawer with it.
watch([drawer, res.reservations], () => {
  if (drawer.value && drawer.value.id != null && !current.value) drawer.value = null
})
const openBooking = (id) => { errors.value = {}; drawer.value = { id } }
const closeDrawer = () => { drawer.value = null; errors.value = {} }
function onKey(event) {
  if (event.key !== 'Escape') return
  if (form.value) form.value = null
  else if (drawer.value) closeDrawer()
  else if (sheetId.value != null) sheetId.value = null
}

/** Phone only: the booking whose action sheet is open (R2). */
const sheetId = ref(null)
const sheetFor = computed(() => (sheetId.value != null ? res.reservations.value.find((r) => r.id === sheetId.value) || null : null))
// a booking that has left the payload takes its sheet with it
watch([sheetId, res.reservations], () => {
  if (sheetId.value != null && !sheetFor.value) sheetId.value = null
})
const sheetStatus = async (status) => {
  const id = sheetId.value
  const out = await res.setStatus(id, status)
  if (out.ok) {
    const r = res.reservations.value.find((x) => x.id === id)
    if (r) res.showToast(t('reservations.sheet.changed', { name: r.name, status: statusName(r.status) }))
  }
  return out
}
const sheetTables = (names) => res.setTables(sheetId.value, names)

/**
 * Phone only (R3): the booking form, full screen over the list. `{id}` edits a booking, `{init}` starts a new one. The
 * wide layout keeps the tablet's BookingDrawer; these two paths are the only ones that open the form.
 */
const form = ref(null)
const formFor = computed(() => (form.value && form.value.id != null ? res.reservations.value.find((r) => r.id === form.value.id) || null : null))
// a booking that has left the payload (removed since, a poll) takes its form with it
watch([form, res.reservations], () => {
  if (form.value && form.value.id != null && !formFor.value) form.value = null
})
function openForm(id) {
  sheetId.value = null
  form.value = { id }
}
const closeForm = () => { form.value = null }
/** Create and edit share one form; each save answers the refreshed payload, which the composable has applied. */
const formSave = (fields) => (form.value && form.value.id != null ? res.update(form.value.id, fields) : res.create(fields))
const formStatus = (status) => res.setStatus(form.value.id, status)
const formTables = (names) => res.setTables(form.value.id, names)
const formSaved = () => res.showToast(t('reservations.form.saved'))

const isToday = computed(() => tradingDateOf(res.serverNow.value) === res.date.value)
const nowMinute = computed(() => minutesOf(res.serverNow.value, res.date.value))

function openNew(init) {
  errors.value = {}
  drawer.value = { init }
}
/** A click on an empty slot: that table at that time. */
const newAt = ({ minutes, table }) => openNew({ dateTime: isoAt(res.date.value, minutes), tables: table ? [table] : [] })
/** The "+ New" button: the next half hour a table can still be given (30 minutes after the server's now, on today). */
function newDefault() {
  const from = RANGES[range.value].from
  const minute = isToday.value ? Math.max(from, Math.ceil((nowMinute.value + 30) / 30) * 30) : from
  const init = { dateTime: isoAt(res.date.value, minute), tables: [] }
  if (wide.value) openNew(init)
  else form.value = { init }
}

async function save(fields) {
  errors.value = {}
  const out = drawer.value && drawer.value.id != null ? await res.update(drawer.value.id, fields) : await res.create(fields)
  if (out.ok) closeDrawer()
  else errors.value = (out.error && out.error.fields) || {}
  return out
}
const setStatus = (status) => res.setStatus(drawer.value.id, status)
const setTables = (names) => res.setTables(drawer.value.id, names)
const commitResize = (id, minutes) => res.setDuration(id, minutes)

// ── the header ──────────────────────────────────────────────────────────────────────────────────────────────────
const dayName = computed(() => longDayOf(`${res.date.value}T12:00:00Z`))
const dateLabel = computed(() => (isToday.value ? t('reservations.day.todayMark', { date: dayName.value }) : dayName.value))
const summary = computed(() => {
  const live = res.reservations.value.filter((r) => r.status !== 'cancelled')
  const guests = live.reduce((n, r) => n + r.adults + r.minors, 0)
  const noTable = live.filter((r) => r.tables.length === 0).length
  const parts = [plural('reservations.summary.reservations', live.length), t('reservations.summary.guests', { n: guests })]
  if (noTable) parts.push(t('reservations.summary.noTable', { n: noTable }))
  return parts.join(' · ')
})
</script>

<template>
  <div class="rv-app" :data-layout="wide ? 'wide' : 'phone'">
    <header class="rv-top">
      <h1>{{ t('reservations.title') }}</h1>
      <div class="rv-day">
        <button type="button" class="rv-nav" data-testid="prev-day" :aria-label="t('reservations.day.prev')" @click="res.prevDay()">‹</button>
        <button type="button" class="rv-nav rv-nav--text" data-testid="today" @click="res.goToday()">{{ t('reservations.day.today') }}</button>
        <button type="button" class="rv-nav" data-testid="next-day" :aria-label="t('reservations.day.next')" @click="res.nextDay()">›</button>
        <span class="rv-day__label" data-testid="date-label">{{ dateLabel }}</span>
        <span class="rv-day__summary" data-testid="summary">{{ summary }}</span>
      </div>
      <div v-if="wide" class="rv-top__actions">
        <div class="rv-seg" role="tablist" :aria-label="t('reservations.views.label')">
          <button type="button" role="tab" class="rv-seg__btn" :class="{ 'rv-seg__btn--on': view === 'timeline' }" :aria-selected="view === 'timeline' ? 'true' : 'false'" data-testid="view-timeline" @click="view = 'timeline'">{{ t('reservations.views.timeline') }}</button>
          <button type="button" role="tab" class="rv-seg__btn" :class="{ 'rv-seg__btn--on': view === 'list' }" :aria-selected="view === 'list' ? 'true' : 'false'" data-testid="view-list" @click="view = 'list'">{{ t('reservations.views.list') }}</button>
        </div>
        <button type="button" class="rv-btn rv-btn--primary" data-testid="new-reservation" @click="newDefault">{{ t('reservations.newReservation') }}</button>
        <a class="rv-home" href="/users-app/" :aria-label="t('reservations.home')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
        </a>
      </div>
      <a v-else class="rv-home rv-home--phone" href="/users-app/" :aria-label="t('reservations.home')" data-testid="home">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
      </a>
    </header>

    <template v-if="wide">
      <div v-if="view === 'timeline'" class="rv-controls">
        <div class="rv-seg" role="tablist" :aria-label="t('reservations.ranges.label')">
          <button
            v-for="key in rangeKeys"
            :key="key"
            type="button"
            role="tab"
            class="rv-seg__btn"
            :class="{ 'rv-seg__btn--on': range === key }"
            :aria-selected="range === key ? 'true' : 'false'"
            :data-testid="`range-${key}`"
            @click="range = key"
          >{{ t(`reservations.ranges.${key}`) }}</button>
        </div>
        <div class="rv-legend">
          <span><i class="rv-key rv-st--pending" />{{ t('reservations.status.pending') }}</span>
          <span><i class="rv-key rv-st--arrived" />{{ t('reservations.status.arrived') }}</span>
          <span><i class="rv-key rv-st--no_show" />{{ t('reservations.status.no_show') }}</span>
          <span><i class="rv-key rv-key--now" />{{ t('reservations.legend.now') }}</span>
        </div>
      </div>

      <div class="rv-main">
        <Timeline
          v-if="view === 'timeline'"
          :date="res.date.value"
          :server-now="res.serverNow.value"
          :tables="res.tables.value"
          :reservations="res.reservations.value"
          :range="range"
          :selected-id="drawer && drawer.id != null ? drawer.id : null"
          :commit-resize="commitResize"
          @open="openBooking"
          @create="newAt"
        />
        <ListView v-else :reservations="res.reservations.value" @open="openBooking" />
        <p v-if="view === 'timeline'" class="rv-hint">{{ t('reservations.hint') }}</p>
      </div>
    </template>
    <template v-else>
      <main class="rv-main rv-main--phone">
        <DayList :date="res.date.value" :server-now="res.serverNow.value" :reservations="res.reservations.value" @open="sheetId = $event" />
      </main>
      <div class="rv-bar">
        <button type="button" class="rv-bar__new" data-testid="new-reservation" @click="newDefault">{{ t('reservations.newReservation') }}</button>
      </div>
      <ActionSheet
        v-if="sheetFor"
        :key="sheetFor.id"
        :reservation="sheetFor"
        :tables="res.tables.value"
        :on-status="sheetStatus"
        :on-tables="sheetTables"
        @close="sheetId = null"
        @edit="openForm"
      />
    </template>

    <template v-if="drawer">
      <div class="rv-scrim" data-testid="scrim" @click="closeDrawer" />
      <BookingDrawer
        :key="drawer.id != null ? `r${drawer.id}` : `new:${drawer.init.dateTime}:${drawer.init.tables.join(',')}`"
        :reservation="current"
        :init="drawer.init"
        :tables="res.tables.value"
        :errors="errors"
        :on-save="save"
        :on-status="setStatus"
        :on-tables="setTables"
        @close="closeDrawer"
      />
    </template>

    <BookingForm
      v-if="form"
      :key="form.id != null ? `r${form.id}` : `new:${form.init.dateTime}`"
      :reservation="formFor"
      :init="form.init"
      :tables="res.tables.value"
      :reservations="res.reservations.value"
      :on-save="formSave"
      :on-status="formStatus"
      :on-tables="formTables"
      @saved="formSaved"
      @close="closeForm"
    />

    <div v-if="res.toast.value" class="rv-toast" :class="`rv-toast--${res.toast.value.tone}`" role="status" data-testid="toast">{{ res.toast.value.text }}</div>
  </div>
</template>
