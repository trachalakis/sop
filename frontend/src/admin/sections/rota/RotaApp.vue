<script setup>
import { computed, ref, watch } from 'vue'
import { BoHeader, BoIcon, BoToast } from '../../components/index.js'
import { plural, t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import DayTotals from './DayTotals.vue'
import EditorDrawer from './EditorDrawer.vue'
import RangeTabs from './RangeTabs.vue'
import RotaGrid from './RotaGrid.vue'
import { DAY, DAY_MINUTES, dayMinutes, endOf } from './rota.js'
import { useRota } from './useRota.js'

/**
 * The Rota page: one Athens day, a row per schedulable role, who works it hour by hour. The props ARE the
 * `GET /admin/api/rota` payload the page was rendered with; `useRota` owns the state, the URL (`?date=`) and the writes
 * (each answers the whole refreshed day), and everything drawn here is read off the payload.
 *
 * Nothing here reads the browser's clock: the "now" line is the payload's `serverNow` as minutes on the day.
 */
const props = defineProps({
  date: { type: Object, required: true },
  serverNow: { type: String, default: null },
  window: { type: Object, default: null },
  roles: { type: Array, default: () => [] },
  people: { type: Array, default: () => [] },
  shifts: { type: Array, default: () => [] },
  totals: { type: Object, required: true },
})

const rota = useRota(props)
const { show } = useToast()
const {
  data, failed, saving, range, draft, view, shifts, people, roles, hasShifts, shownKey, isToday, weekdayGen, editor,
} = rota

const day = computed(() => data.value.date)
const summary = computed(() => plural('rota.shiftsCount', shifts.value.length))

const nowMinute = computed(() => (isToday.value && data.value.serverNow && shownKey.value ? dayMinutes(data.value.serverNow, shownKey.value) : null))
const inDay = computed(() => (nowMinute.value !== null && nowMinute.value >= 0 && nowMinute.value < 2 * DAY_MINUTES ? nowMinute.value : null))

/** An end at or before the start is the next morning: drawn as such, or the live preview would have no width. */
const normalised = (d) => ({ ...d, out: endOf(d.in, d.out) })

// The grid draws the shifts as they are, except the one being edited, which follows the draft live (and a new draft appears).
const drawn = computed(() => {
  const d = draft.value
  if (!d) return shifts.value
  const live = { ...normalised(d), preview: true }
  if (d.id === null) return [...shifts.value, { ...live, id: 'draft' }]
  return shifts.value.map((s) => (s.id === d.id ? { ...live, id: d.id } : s))
})

const refusal = ref('')
const savedUserId = computed(() => {
  const d = draft.value
  const saved = d && d.id !== null ? shifts.value.find((s) => s.id === d.id) : null
  return saved && saved.userId !== null ? saved.userId : null
})
watch(() => draft.value && draft.value.id, () => { refusal.value = '' })

function patch(changes) {
  refusal.value = ''
  rota.setDraft(changes)
}
// A 404 means the shift is gone (useRota has toasted and re-read the day): the editor has nothing left to act on.
function refused(result) {
  if (result.status === 404) rota.closeEditor()
  else refusal.value = result.message
}
async function save() {
  const result = await rota.save()
  if (result.ok) show(t('rota.saved'))
  else refused(result)
}
async function remove() {
  const result = await rota.remove()
  if (result.ok) show(t('rota.removed'))
  else refused(result)
}
// A drag and the copy button have no editor to show a 409/422 in (useRota leaves those to the caller), so say it here.
async function resize(id, minute) {
  const result = await rota.resize(id, minute)
  if (!result.ok && result.message && (result.status === 409 || result.status === 422)) show(result.message)
}
async function copy() {
  const result = await rota.copyLastWeek()
  if (!result.ok) {
    if (result.message && (result.status === 409 || result.status === 422)) show(result.message)
    return
  }
  show(t(rota.hasShifts.value ? 'rota.copy.done' : 'rota.copy.nothing', { day: weekdayGen.value }))
}
function add() {
  const first = roles.value[0]
  if (first) rota.openNew(first.id, null)
}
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
  if (DAY.test(value)) rota.goTo(value)
  else event.target.value = day.value.key
}
</script>

<template>
  <!-- The day controls sit at the top, beside the title, and are the Orders / Reservations ones: previous and next
       arrows with the day's name between them, which opens the native date picker. No today button, no date field.
       «Add shift» is not here: it sits in the row above the grid. -->
  <BoHeader :title="t('rota.title')" :summary="summary">
    <template #actions>
      <div class="bo-rota-bar" data-test="daybar">
        <div class="bo-rota-bar__nav" role="group" :aria-label="t('rota.day.aria')">
          <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev" :aria-label="t('rota.day.prev')" @click="rota.goPrev"><BoIcon name="chevron-left" /></button>
          <span class="bo-rota-bar__daywrap">
            <button type="button" class="bo-rota-bar__label" data-test="label" :title="t('rota.day.pick')" @click="openPicker">{{ day.label }}</button>
            <input ref="picker" type="date" class="bo-rota-bar__picker" data-test="picker" tabindex="-1" aria-hidden="true" :value="day.key" @change="pick">
          </span>
          <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :aria-label="t('rota.day.next')" @click="rota.goNext"><BoIcon name="chevron-right" /></button>
        </div>
      </div>
    </template>
  </BoHeader>

  <div class="bo-rota-body">
    <div v-if="failed" class="bo-rota-notice" role="alert" data-test="failed">
      <span>{{ t('rota.failed') }}</span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="retry" @click="rota.reload">{{ t('rota.retry') }}</button>
    </div>

    <div class="bo-rota-tools">
      <RangeTabs :model-value="range" @update:model-value="rota.setRange" />
      <div class="bo-rota-legend">
        <span><span class="bo-rota-legend__swatch is-scheduled" />{{ t('rota.legend.scheduled') }}</span>
        <span><span class="bo-rota-legend__swatch is-open" />{{ t('rota.legend.open') }}</span>
      </div>
      <button type="button" class="bo-btn bo-btn--primary bo-rota-tools__add" data-test="add" :disabled="!roles.length" @click="add">{{ t('rota.add') }}</button>
    </div>

    <RotaGrid
      :roles="roles"
      :shifts="drawn"
      :people="people"
      :view="view"
      :now-minute="inDay"
      :empty="!hasShifts && !draft"
      :weekday-gen="weekdayGen"
      @add="rota.openNew"
      @edit="rota.openEdit"
      @resize="resize"
      @copy="copy"
    />

    <DayTotals :totals="data.totals" />
  </div>

  <EditorDrawer
    v-if="draft && editor"
    :draft="draft"
    :editor="editor"
    :people="people"
    :roles="roles"
    :day-label="day.label"
    :saving="saving"
    :refusal="refusal"
    :saved-user-id="savedUserId"
    @patch="patch"
    @save="save"
    @remove="remove"
    @close="rota.closeEditor"
  />

  <BoToast />
</template>
