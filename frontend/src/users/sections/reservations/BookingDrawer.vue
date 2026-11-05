<script setup>
import { computed, reactive, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { timeOf, longDayOf } from '../../lib/format.js'
import { guestsLine, statusName } from './labels.js'

// One booking, open: edit its fields, set its status, assign or join tables. There is no delete: a booking that will
// not happen is CANCELLED (a status), so the day's record stays whole.
//
// Status and tables are their own writes and apply at once (the answer redraws the grid and this drawer, which reads
// them from the live `reservation`); the other fields are a draft saved with one call. A NEW booking has no status (it
// is always pending) and holds its tables in the draft until it is created.
const props = defineProps({
  /** The live booking from the payload, or null for a new one. */
  reservation: { type: Object, default: null },
  /** A new booking's starting point: `{dateTime: 'YYYY-MM-DDTHH:mm', tables: [name]}`. */
  init: { type: Object, default: () => ({ dateTime: '', tables: [] }) },
  tables: { type: Array, required: true },
  /** The server's field errors from the last refusal, keyed by field name. */
  errors: { type: Object, default: () => ({}) },
  onSave: { type: Function, required: true },
  onStatus: { type: Function, required: true },
  onTables: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const STATUSES = ['pending', 'arrived', 'no_show', 'cancelled']
const isNew = computed(() => props.reservation === null)

const source = props.reservation
  ? { ...props.reservation, dateTime: props.reservation.dateTime.slice(0, 16) }
  : { name: '', telephone: '', adults: 2, minors: 0, customerRequests: '', comments: '', dateTime: props.init.dateTime }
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
const newTables = ref([...(props.init.tables || [])])
const saving = ref(false)

const pad = (n) => String(n).padStart(2, '0')
/** 11:00 to 01:45 in 15-minute steps (service runs past midnight); a stored time that is off the grid stays an option. */
const times = computed(() => {
  const list = []
  for (let m = 11 * 60; m < 26 * 60; m += 15) list.push(`${pad(Math.floor(m / 60) % 24)}:${pad(m % 60)}`)
  if (!list.includes(draft.time)) list.push(draft.time)
  return list
})

const heldTables = computed(() => (props.reservation ? props.reservation.tables : newTables.value))
const knownTables = computed(() => new Set(props.tables.map((tb) => tb.name)))
const tableHint = computed(() => {
  const n = heldTables.value.length
  if (n === 0) return t('reservations.drawer.tablesNone')
  return n > 1 ? t('reservations.drawer.tablesJoined', { n }) : ''
})

const title = computed(() => (props.reservation ? props.reservation.name : t('reservations.drawer.newTitle')))
const sub = computed(() => {
  const r = props.reservation
  if (!r) return longDayOf(`${draft.date}T12:00:00Z`)
  return [longDayOf(r.dateTime), timeOf(r.dateTime), guestsLine(r)].join(' · ')
})

const canSave = computed(() => draft.name.trim() !== '' && !saving.value)
const err = (key) => props.errors[key] || ''

function toggleTable(name) {
  const held = heldTables.value
  const next = held.includes(name) ? held.filter((n) => n !== name) : [...held, name]
  if (isNew.value) newTables.value = next
  else props.onTables(next.filter((n) => knownTables.value.has(n)))
}

async function save() {
  if (!canSave.value) return
  const fields = {
    name: draft.name.trim(),
    telephone: draft.telephone,
    adults: draft.adults,
    minors: draft.minors,
    dateTime: `${draft.date}T${draft.time}`,
    customerRequests: draft.customerRequests,
    comments: draft.comments,
  }
  if (isNew.value) fields.tables = [...newTables.value]
  saving.value = true
  try {
    await props.onSave(fields)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <aside class="rv-drawer" role="dialog" aria-modal="true" :aria-label="t('reservations.drawer.label')" data-testid="drawer">
    <div class="rv-drawer__head">
      <div class="rv-drawer__titles">
        <h2>{{ title }}</h2>
        <span class="rv-drawer__sub" data-testid="sub">{{ sub }}</span>
      </div>
      <button type="button" class="rv-drawer__x" data-testid="close" :aria-label="t('reservations.drawer.close')" @click="emit('close')">×</button>
    </div>

    <div class="rv-drawer__body">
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
      <div v-else class="rv-newnote" data-testid="new-pending">
        <span class="rv-pill rv-st--pending">{{ t('reservations.drawer.newPending') }}</span>
        {{ t('reservations.drawer.newPendingNote') }}
      </div>

      <div class="rv-fields">
        <label class="rv-field rv-field--wide">{{ t('reservations.drawer.name') }}
          <input v-model="draft.name" data-testid="f-name" class="rv-input rv-input--strong" :placeholder="t('reservations.drawer.namePlaceholder')" />
          <span v-if="err('name')" class="rv-err" data-testid="err-name">{{ err('name') }}</span>
        </label>
        <label class="rv-field rv-field--wide">{{ t('reservations.drawer.telephone') }}
          <input v-model="draft.telephone" type="tel" data-testid="f-phone" class="rv-input" :placeholder="t('reservations.drawer.telephonePlaceholder')" />
          <span v-if="err('telephone')" class="rv-err" data-testid="err-telephone">{{ err('telephone') }}</span>
        </label>
        <div class="rv-field">{{ t('reservations.drawer.adults') }}
          <div class="rv-stepper">
            <button type="button" data-testid="adults-down" :aria-label="t('reservations.drawer.adultsLess')" @click="draft.adults = Math.max(1, draft.adults - 1)">−</button>
            <span data-testid="adults">{{ draft.adults }}</span>
            <button type="button" data-testid="adults-up" :aria-label="t('reservations.drawer.adultsMore')" @click="draft.adults++">+</button>
          </div>
          <span v-if="err('adults')" class="rv-err" data-testid="err-adults">{{ err('adults') }}</span>
        </div>
        <div class="rv-field">{{ t('reservations.drawer.minors') }}
          <div class="rv-stepper">
            <button type="button" data-testid="minors-down" :aria-label="t('reservations.drawer.minorsLess')" @click="draft.minors = Math.max(0, draft.minors - 1)">−</button>
            <span data-testid="minors">{{ draft.minors }}</span>
            <button type="button" data-testid="minors-up" :aria-label="t('reservations.drawer.minorsMore')" @click="draft.minors++">+</button>
          </div>
          <span v-if="err('minors')" class="rv-err" data-testid="err-minors">{{ err('minors') }}</span>
        </div>
        <label class="rv-field">{{ t('reservations.drawer.date') }}
          <input v-model="draft.date" type="date" data-testid="f-date" class="rv-input" />
        </label>
        <label class="rv-field">{{ t('reservations.drawer.time') }}
          <select v-model="draft.time" data-testid="f-time" class="rv-input">
            <option v-for="tm in times" :key="tm" :value="tm">{{ tm }}</option>
          </select>
          <span v-if="err('dateTime')" class="rv-err" data-testid="err-dateTime">{{ err('dateTime') }}</span>
        </label>
      </div>

      <div class="rv-tables">
        <div class="rv-tables__head">{{ t('reservations.drawer.tables') }} <span data-testid="table-hint">{{ tableHint }}</span></div>
        <div class="rv-chips">
          <button
            v-for="tb in tables"
            :key="tb.id"
            type="button"
            class="rv-chip"
            :class="{ 'rv-chip--on': heldTables.includes(tb.name) }"
            :data-testid="`chip-${tb.name}`"
            :aria-pressed="heldTables.includes(tb.name) ? 'true' : 'false'"
            :title="t('reservations.drawer.tableChip', { name: tb.name })"
            @click="toggleTable(tb.name)"
          >{{ tb.name }}</button>
        </div>
        <span v-if="err('tables')" class="rv-err" data-testid="err-tables">{{ err('tables') }}</span>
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

    <div class="rv-drawer__foot">
      <button type="button" class="rv-btn" data-testid="dismiss" @click="emit('close')">{{ isNew ? t('reservations.drawer.discard') : t('reservations.drawer.closeButton') }}</button>
      <button type="button" class="rv-btn rv-btn--primary" data-testid="save" :disabled="!canSave" @click="save">
        {{ saving ? t('reservations.drawer.saving') : isNew ? t('reservations.drawer.add') : t('reservations.drawer.save') }}
      </button>
    </div>
  </aside>
</template>
