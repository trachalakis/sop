<script setup>
import { reactive, computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoField } from '../../components/index.js'

// The edit form of one booking. It starts from the row on screen and emits ONLY what changed (the PUT writes just
// the keys it carries). The date and time are sent as the typed Athens wall time, never through a Date.
const props = defineProps({
  row: { type: Object, required: true },
  tables: { type: Array, default: () => [] },   // active table names, in floor order
  errors: { type: Object, default: () => ({}) }, // the server's 422 `fields`
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['save', 'cancel'])

const STATUSES = ['pending', 'arrived', 'cancelled', 'no_show']
const DAY = /^\d{4}-\d{2}-\d{2}$/
const TIME = /^\d{2}:\d{2}$/

const draft = reactive({
  name: props.row.name || '',
  telephone: props.row.telephone || '',
  day: props.row.day || '',
  time: props.row.time || '',
  adults: props.row.adults ?? 0,
  minors: props.row.minors ?? 0,
  durationMinutes: props.row.durationMinutes ?? 120,
  status: props.row.status,
  tables: [...(props.row.tables || [])],
  customerRequests: props.row.customerRequests || '',
  comments: props.row.comments || '',
})

function durationText(minutes) {
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  return [h ? t('bookings.detail.hours', { n: h }) : '', m ? t('bookings.detail.minutes', { n: m }) : ''].filter(Boolean).join(' ')
}
// 30 minutes to 6 hours by the quarter, plus the booking's own length when it is something else.
const durations = computed(() => {
  const list = []
  for (let m = 30; m <= 360; m += 15) list.push(m)
  const own = props.row.durationMinutes
  if (Number.isInteger(own) && !list.includes(own)) list.push(own)
  return list.sort((a, b) => a - b)
})

// A cancelled or no-show booking holds no table (the server clears them), so the chips are off for those.
const closing = computed(() => draft.status === 'cancelled' || draft.status === 'no_show')
// Offered: the active tables, then any table the booking names that is no longer active (still shown, so it can be removed).
const tableOptions = computed(() => [...props.tables, ...(props.row.tables || []).filter((n) => !props.tables.includes(n))])
function toggleTable(name) {
  const at = draft.tables.indexOf(name)
  if (at === -1) draft.tables.push(name)
  else draft.tables.splice(at, 1)
}

const whole = (v) => (Number.isInteger(Number(v)) && String(v).trim() !== '' && Number(v) >= 0 ? Number(v) : null)
const same = (a, b) => a.length === b.length && [...a].sort().join('\n') === [...b].sort().join('\n')

const changes = computed(() => {
  const r = props.row
  const out = {}
  if (draft.name.trim() !== (r.name || '')) out.name = draft.name.trim()
  if (draft.telephone.trim() !== (r.telephone || '')) out.telephone = draft.telephone.trim()
  if (draft.day !== r.day || draft.time !== r.time) out.dateTime = `${draft.day}T${draft.time}`
  if (whole(draft.adults) !== r.adults) out.adults = whole(draft.adults)
  if (whole(draft.minors) !== r.minors) out.minors = whole(draft.minors)
  if (Number(draft.durationMinutes) !== r.durationMinutes) out.durationMinutes = Number(draft.durationMinutes)
  if (draft.status !== r.status) out.status = draft.status
  if (!closing.value && !same(draft.tables, r.tables || [])) out.tables = tableOptions.value.filter((n) => draft.tables.includes(n))
  if (draft.customerRequests.trim() !== (r.customerRequests || '')) out.customerRequests = draft.customerRequests.trim()
  if (draft.comments.trim() !== (r.comments || '')) out.comments = draft.comments.trim()
  return out
})

const problems = computed(() => {
  const out = {}
  if (draft.name.trim() === '') out.name = t('bookings.edit.nameRequired')
  if (!DAY.test(draft.day) || !TIME.test(draft.time)) out.dateTime = t('bookings.edit.whenRequired')
  if (whole(draft.adults) === null) out.adults = t('bookings.edit.wholeNumber')
  if (whole(draft.minors) === null) out.minors = t('bookings.edit.wholeNumber')
  return out
})
const error = (key) => problems.value[key] || props.errors[key] || ''
const canSave = computed(() => !props.busy && Object.keys(changes.value).length > 0 && Object.keys(problems.value).length === 0)

function submit() {
  if (canSave.value) emit('save', changes.value)
}
</script>

<template>
  <form class="rv-form" data-test="edit-form" novalidate @submit.prevent="submit">
    <BoField :label="t('bookings.cols.name')" for="rv-e-name" :error="error('name')">
      <input id="rv-e-name" v-model="draft.name" type="text" class="bo-input" maxlength="128" data-test="e-name">
    </BoField>
    <BoField :label="t('bookings.detail.telephone')" for="rv-e-tel" :error="error('telephone')">
      <input id="rv-e-tel" v-model="draft.telephone" type="tel" class="bo-input" maxlength="32" data-test="e-telephone">
    </BoField>
    <div class="rv-form__pair">
      <BoField :label="t('bookings.detail.date')" for="rv-e-day" :error="error('dateTime')">
        <input id="rv-e-day" v-model="draft.day" type="date" class="bo-input" data-test="e-day">
      </BoField>
      <BoField :label="t('bookings.cols.time')" for="rv-e-time">
        <input id="rv-e-time" v-model="draft.time" type="time" class="bo-input" data-test="e-time">
      </BoField>
    </div>
    <BoField :label="t('bookings.edit.duration')" for="rv-e-dur" :error="error('durationMinutes')" :hint="t('bookings.edit.durationHint')">
      <select id="rv-e-dur" v-model.number="draft.durationMinutes" class="bo-select" data-test="e-duration">
        <option v-for="m in durations" :key="m" :value="m">{{ durationText(m) }}</option>
      </select>
    </BoField>
    <div class="rv-form__pair">
      <BoField :label="t('bookings.edit.adults')" for="rv-e-adults" :error="error('adults')">
        <input id="rv-e-adults" v-model="draft.adults" type="number" min="0" step="1" inputmode="numeric" class="bo-input" data-test="e-adults">
      </BoField>
      <BoField :label="t('bookings.edit.minors')" for="rv-e-minors" :error="error('minors')">
        <input id="rv-e-minors" v-model="draft.minors" type="number" min="0" step="1" inputmode="numeric" class="bo-input" data-test="e-minors">
      </BoField>
    </div>
    <BoField :label="t('bookings.cols.status')" for="rv-e-status" :error="error('status')">
      <select id="rv-e-status" v-model="draft.status" class="bo-select" data-test="e-status">
        <option v-for="s in STATUSES" :key="s" :value="s">{{ t(`bookings.status.${s}`) }}</option>
      </select>
    </BoField>
    <BoField :label="t('bookings.cols.tables')" :error="error('tables')" :hint="closing ? t('bookings.edit.tablesFreed') : t('bookings.edit.tablesHint')">
      <div class="rv-form__tables" role="group" :aria-label="t('bookings.cols.tables')">
        <button v-for="name in tableOptions" :key="name" type="button" class="bo-chip bo-chip--filter rv-form__table"
          :class="{ 'is-on': !closing && draft.tables.includes(name) }" :aria-pressed="!closing && draft.tables.includes(name)"
          :disabled="closing" data-test="e-table" @click="toggleTable(name)">{{ name }}<template v-if="!tables.includes(name)"> {{ t('bookings.edit.inactiveTable') }}</template></button>
        <span v-if="!tableOptions.length" class="rv-sub">{{ t('bookings.noTable') }}</span>
      </div>
    </BoField>
    <BoField :label="t('bookings.detail.requests')" for="rv-e-req" :error="error('customerRequests')">
      <textarea id="rv-e-req" v-model="draft.customerRequests" class="bo-textarea rv-form__area" maxlength="255" data-test="e-requests" />
    </BoField>
    <BoField :label="t('bookings.detail.comments')" for="rv-e-com" :error="error('comments')">
      <textarea id="rv-e-com" v-model="draft.comments" class="bo-textarea rv-form__area" data-test="e-comments" />
    </BoField>
    <div class="rv-form__actions">
      <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" data-test="e-cancel" @click="emit('cancel')">{{ t('bookings.edit.cancel') }}</button>
      <button type="submit" class="bo-btn bo-btn--primary" :disabled="!canSave" data-test="e-save">{{ t('bookings.edit.save') }}</button>
    </div>
  </form>
</template>
