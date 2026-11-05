<script setup>
import { computed, reactive, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { timeOf, longDayOf, dayMonthOf } from '../../lib/format.js'
import { guestsLine, statusName } from './labels.js'
import { conflicts } from './overlap.js'
import Stepper from './Stepper.vue'
import TableChips from './TableChips.vue'

// R3: the phone's booking form, create and edit in one. A NEW booking is always pending (the status line is read-only
// and the body never carries one); once it exists the status is editable through its own call, as in the tablet drawer.
// There is no delete: a booking that will not happen is cancelled, a status.
//
// Everything but the status is a DRAFT until Save. On create the tables travel in the POST body; on edit Save sends the
// fields with `onSave` and then, only if the chips changed and that succeeded, the tables with `onTables` (they are a
// separate endpoint). A refusal keeps the form open with the server's field errors under the fields.
const props = defineProps({
  /** The live booking from the payload, or null for a new one. */
  reservation: { type: Object, default: null },
  /** A new booking's starting point: `{dateTime: 'YYYY-MM-DDTHH:mm', tables: [name]}`. */
  init: { type: Object, default: () => ({ dateTime: '', tables: [] }) },
  tables: { type: Array, required: true },
  /** The day's bookings, for the overlap warning. */
  reservations: { type: Array, default: () => [] },
  /** `(fields) => Promise<{ok, error?}>`, `(status)`, `(names)`: the composable's writes, bound by the page. */
  onSave: { type: Function, required: true },
  onStatus: { type: Function, required: true },
  onTables: { type: Function, required: true },
})
/** `saved` after an EDIT is written (a create shows its own saved screen); `close` leaves the form. */
const emit = defineEmits(['close', 'saved'])

/** The server's default stay for a new booking (ReservationWriter::DEFAULT_DURATION). */
const DEFAULT_DURATION = 120
const STATUSES = ['pending', 'arrived', 'no_show', 'cancelled']
const isNew = computed(() => props.reservation === null)

const source = props.reservation
  ? { ...props.reservation, dateTime: props.reservation.dateTime.slice(0, 16) }
  : { name: '', telephone: '', adults: 2, minors: 0, customerRequests: '', comments: '', dateTime: props.init.dateTime, tables: props.init.tables || [] }
const draft = reactive({
  name: source.name,
  telephone: source.telephone || '',
  adults: source.adults,
  minors: source.minors,
  date: source.dateTime.slice(0, 10),
  time: source.dateTime.slice(11, 16),
  customerRequests: source.customerRequests || '',
  comments: source.comments || '',
})
const heldTables = ref([...source.tables])
const saving = ref(false)
const touched = ref(false)
const errors = ref({})
/** The snapshot the saved screen shows; null while the form is up. */
const saved = ref(null)

const pad = (n) => String(n).padStart(2, '0')
/** 11:00 to 01:45 in 15-minute steps (service runs past midnight); a stored time that is off the grid stays an option. */
const times = computed(() => {
  const list = []
  for (let m = 11 * 60; m < 26 * 60; m += 15) list.push(`${pad(Math.floor(m / 60) % 24)}:${pad(m % 60)}`)
  if (!list.includes(draft.time)) list.push(draft.time)
  return list
})
const setDate = (event) => {
  // an emptied date input is a half-typed one; keep the last good day, as the design does
  if (event.target.value) draft.date = event.target.value
  else event.target.value = draft.date
}

const knownTables = computed(() => new Set(props.tables.map((tb) => tb.name)))
const known = (names) => names.filter((n) => knownTables.value.has(n))
const tableHint = computed(() => {
  const n = heldTables.value.length
  if (n === 0) return t('reservations.drawer.tablesNone')
  return n > 1 ? t('reservations.drawer.tablesJoined', { n }) : ''
})

const dayAt = (date) => `${date}T12:00:00Z`
const title = computed(() => (props.reservation ? props.reservation.name : t('reservations.drawer.newTitle')))
const sub = computed(() => {
  const r = props.reservation
  if (!r) return longDayOf(dayAt(draft.date))
  return [longDayOf(r.dateTime), timeOf(r.dateTime), guestsLine(r)].join(' · ')
})

const nameOk = computed(() => draft.name.trim() !== '')
const canSave = computed(() => nameOk.value && !saving.value)
const total = computed(() => draft.adults + draft.minors)
const summary = computed(() => {
  if (!nameOk.value) return t('reservations.form.addName')
  const where = heldTables.value.length ? heldTables.value.join(' + ') : t('reservations.form.noTableYet')
  return [plural('reservations.guests', total.value), `${dayMonthOf(dayAt(draft.date))} ${t('reservations.form.at', { time: draft.time })}`, where].join(' · ')
})
const err = (key) => errors.value[key] || ''

// ── the soft overlap warning ────────────────────────────────────────────────────────────────────────────────────
// The same rule as the server and the timeline (overlap.js), asked of the DRAFT: its tables, its date and time, and the
// booking's own duration (a new booking gets the server's default). Both sides are read as Athens wall clock (the
// payload's own digits, offset dropped), so the draft needs no offset and no zone can move it. It informs, never blocks.
const wall = (dateTime) => `${dateTime.slice(0, 16)}:00Z`
const clash = computed(() => {
  if (heldTables.value.length === 0) return []
  const me = {
    dateTime: wall(`${draft.date}T${draft.time}`),
    durationMinutes: props.reservation ? props.reservation.durationMinutes : DEFAULT_DURATION,
    status: props.reservation ? props.reservation.status : 'pending',
    tables: heldTables.value,
  }
  const own = props.reservation ? props.reservation.id : null
  return props.reservations
    .filter((r) => r.id !== own && conflicts(me, { ...r, dateTime: wall(r.dateTime) }))
    .map((r) => ({
      id: r.id,
      name: r.name,
      tables: r.tables.filter((n) => heldTables.value.includes(n)).join(' + '),
      span: `${timeOf(r.dateTime)}–${timeOf(r.endTime)}`,
    }))
})

// ── saving ──────────────────────────────────────────────────────────────────────────────────────────────────────
async function save() {
  touched.value = true
  if (!canSave.value) return
  const fields = {
    name: draft.name.trim(),
    telephone: draft.telephone.trim(),
    adults: draft.adults,
    minors: draft.minors,
    dateTime: `${draft.date}T${draft.time}`,
    customerRequests: draft.customerRequests.trim(),
    comments: draft.comments.trim(),
  }
  if (isNew.value) fields.tables = known(heldTables.value)
  errors.value = {}
  saving.value = true
  try {
    const out = await props.onSave(fields)
    if (!out || !out.ok) {
      errors.value = (out && out.error && out.error.fields) || {}
      return
    }
    if (isNew.value) {
      saved.value = { ...fields, tables: [...fields.tables] }
      return
    }
    const want = known(heldTables.value)
    const had = known(props.reservation.tables)
    if (want.join('\u0000') !== had.join('\u0000')) {
      const tout = await props.onTables(want)
      if (!tout || !tout.ok) {
        errors.value = (tout && tout.error && tout.error.fields) || {}
        return
      }
    }
    emit('saved')
    emit('close')
  } finally {
    saving.value = false
  }
}

/** «Add another»: a blank booking on the same date and time, as the design does. */
function again() {
  Object.assign(draft, { name: '', telephone: '', adults: 2, minors: 0, customerRequests: '', comments: '' })
  heldTables.value = []
  touched.value = false
  errors.value = {}
  saved.value = null
}

const savedRows = computed(() => {
  const s = saved.value
  if (!s) return []
  const guests = `${total.value} · ${plural('reservations.form.adultsCount', s.adults)}${s.minors ? ` · ${plural('reservations.form.minorsCount', s.minors)}` : ''}`
  const none = t('reservations.form.none')
  return [
    { key: 'name', label: t('reservations.drawer.name'), value: s.name, strong: true },
    { key: 'telephone', label: t('reservations.drawer.telephone'), value: s.telephone || t('reservations.form.notGiven'), dim: !s.telephone },
    { key: 'guests', label: t('reservations.form.guests'), value: guests },
    { key: 'when', label: t('reservations.form.when'), value: `${dayMonthOf(dayAt(s.dateTime.slice(0, 10)))} ${t('reservations.form.at', { time: s.dateTime.slice(11, 16) })}` },
    { key: 'table', label: t('reservations.drawer.tables'), value: s.tables.length ? s.tables.join(' + ') : t('reservations.timeline.noTable'), warn: !s.tables.length, strong: !s.tables.length },
    { key: 'requests', label: t('reservations.form.requests'), value: s.customerRequests || none, dim: !s.customerRequests },
    { key: 'note', label: t('reservations.form.note'), value: s.comments || none, dim: !s.comments },
  ]
})
const savedLine = computed(() => (saved.value ? `${saved.value.name} · ${longDayOf(dayAt(saved.value.dateTime.slice(0, 10)))} ${t('reservations.form.at', { time: saved.value.dateTime.slice(11, 16) })}` : ''))
const savedHint = computed(() => (saved.value && !saved.value.tables.length ? t('reservations.form.savedHintNoTable') : t('reservations.form.savedHint')))
</script>

<template>
  <div class="rv-form" role="dialog" aria-modal="true" :aria-label="t('reservations.drawer.label')" data-testid="booking-form">
    <template v-if="!saved">
      <div data-testid="form" class="rv-form__page">
        <div class="rv-form__head">
          <button type="button" class="rv-form__back" data-testid="back" :aria-label="t('reservations.form.back')" @click="emit('close')">‹</button>
          <div class="rv-form__titles">
            <h1 data-testid="form-title">{{ title }}</h1>
            <span class="rv-form__sub" data-testid="form-sub">{{ sub }}</span>
          </div>
        </div>

        <div class="rv-form__body">
          <div v-if="reservation" class="rv-seg" role="radiogroup" :aria-label="t('reservations.drawer.status')">
            <button
              v-for="s in STATUSES"
              :key="s"
              type="button"
              role="radio"
              class="rv-seg__btn"
              :class="{ 'rv-seg__btn--on': reservation.status === s, [`rv-st--${s}`]: reservation.status === s }"
              :aria-checked="reservation.status === s ? 'true' : 'false'"
              :data-testid="`status-${s}`"
              @click="onStatus(s)"
            >{{ statusName(s) }}</button>
          </div>
          <div v-else class="rv-newnote rv-newnote--form" data-testid="new-pending">
            <span class="rv-pill rv-st--pending">{{ t('reservations.drawer.newPending') }}</span>
            {{ t('reservations.drawer.newPendingNote') }}
          </div>

          <label class="rv-field">{{ t('reservations.drawer.name') }}
            <input v-model="draft.name" data-testid="f-name" class="rv-input rv-input--form rv-input--strong" :class="{ 'rv-input--bad': touched && !nameOk }" :placeholder="t('reservations.drawer.namePlaceholder')" @blur="touched = true" />
            <span v-if="err('name')" class="rv-err" data-testid="err-name">{{ err('name') }}</span>
          </label>
          <label class="rv-field">{{ t('reservations.drawer.telephone') }}
            <input v-model="draft.telephone" type="tel" inputmode="tel" data-testid="f-phone" class="rv-input rv-input--form" :placeholder="t('reservations.drawer.telephonePlaceholder')" />
            <span v-if="err('telephone')" class="rv-err" data-testid="err-telephone">{{ err('telephone') }}</span>
          </label>

          <div class="rv-fields">
            <div class="rv-field">{{ t('reservations.drawer.adults') }}
              <Stepper v-model="draft.adults" name="adults" :min="1" :max="30" :less-label="t('reservations.drawer.adultsLess')" :more-label="t('reservations.drawer.adultsMore')" />
              <span v-if="err('adults')" class="rv-err" data-testid="err-adults">{{ err('adults') }}</span>
            </div>
            <div class="rv-field">{{ t('reservations.drawer.minors') }}
              <Stepper v-model="draft.minors" name="minors" :min="0" :max="20" :less-label="t('reservations.drawer.minorsLess')" :more-label="t('reservations.drawer.minorsMore')" />
              <span v-if="err('minors')" class="rv-err" data-testid="err-minors">{{ err('minors') }}</span>
            </div>
            <label class="rv-field">{{ t('reservations.drawer.date') }}
              <input :value="draft.date" type="date" data-testid="f-date" class="rv-input rv-input--form" @change="setDate" />
            </label>
            <label class="rv-field">{{ t('reservations.drawer.time') }}
              <select v-model="draft.time" data-testid="f-time" class="rv-input rv-input--form">
                <option v-for="tm in times" :key="tm" :value="tm">{{ tm }}</option>
              </select>
              <span v-if="err('dateTime')" class="rv-err" data-testid="err-dateTime">{{ err('dateTime') }}</span>
            </label>
          </div>

          <div class="rv-tables">
            <div class="rv-tables__head">{{ t('reservations.drawer.tables') }} <span data-testid="table-hint">{{ tableHint }}</span></div>
            <TableChips v-model="heldTables" :tables="tables" />
            <span v-if="err('tables')" class="rv-err" data-testid="err-tables">{{ err('tables') }}</span>
            <div v-if="clash.length" class="rv-warn" role="status" data-testid="overlap-warning">
              <strong>{{ t('reservations.block.overlapTitle') }}</strong>
              <ul>
                <li v-for="c in clash" :key="c.id" data-testid="overlap-with">{{ t('reservations.form.overlapLine', { name: c.name, tables: c.tables, span: c.span }) }}</li>
              </ul>
              <span>{{ t('reservations.form.overlapNote') }}</span>
            </div>
          </div>

          <label class="rv-field">{{ t('reservations.drawer.requests') }} <span class="rv-hint">{{ t('reservations.drawer.requestsHint') }}</span>
            <textarea v-model="draft.customerRequests" rows="2" data-testid="f-requests" class="rv-input rv-input--area" :placeholder="t('reservations.drawer.requestsPlaceholder')" />
            <span v-if="err('customerRequests')" class="rv-err" data-testid="err-customerRequests">{{ err('customerRequests') }}</span>
          </label>
          <label class="rv-field">{{ t('reservations.drawer.comments') }} <span class="rv-hint">{{ t('reservations.drawer.commentsHint') }}</span>
            <textarea v-model="draft.comments" rows="2" data-testid="f-comments" class="rv-input rv-input--area" :placeholder="t('reservations.drawer.commentsPlaceholder')" />
            <span v-if="err('comments')" class="rv-err" data-testid="err-comments">{{ err('comments') }}</span>
          </label>
        </div>

        <div class="rv-form__foot">
          <span class="rv-form__summary" :class="{ 'rv-form__summary--bad': !nameOk }" role="status" data-testid="summary">{{ summary }}</span>
          <button type="button" class="rv-form__save" data-testid="save" :disabled="!canSave" @click="save">
            {{ saving ? t('reservations.drawer.saving') : isNew ? t('reservations.drawer.add') : t('reservations.drawer.save') }}
          </button>
          <button type="button" class="rv-form__dismiss" data-testid="dismiss" @click="emit('close')">{{ isNew ? t('reservations.drawer.discard') : t('reservations.drawer.closeButton') }}</button>
        </div>
      </div>
    </template>

    <div v-else class="rv-saved" data-testid="saved">
      <div class="rv-saved__top">
        <span class="rv-saved__tick"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5" /></svg></span>
        <span class="rv-saved__title" data-testid="saved-title">{{ t('reservations.form.savedTitle') }}</span>
        <span class="rv-saved__line" data-testid="saved-line">{{ savedLine }}</span>
      </div>
      <section class="rv-saved__card" :aria-label="t('reservations.form.summaryLabel')">
        <div v-for="r in savedRows" :key="r.key" class="rv-saved__row" data-testid="saved-row" :data-key="r.key">
          <span class="rv-saved__label">{{ r.label }}</span>
          <span class="rv-saved__value" :class="{ 'rv-saved__value--strong': r.strong, 'rv-saved__value--dim': r.dim, 'rv-saved__value--warn': r.warn }">{{ r.value }}</span>
        </div>
      </section>
      <span class="rv-saved__hint">{{ savedHint }}</span>
      <div class="rv-saved__actions">
        <button type="button" class="rv-form__save" data-testid="again" @click="again">{{ t('reservations.form.again') }}</button>
        <button type="button" class="rv-form__dismiss" data-testid="back-to-day" @click="emit('close')">{{ t('reservations.form.backToDay') }}</button>
      </div>
    </div>
  </div>
</template>
