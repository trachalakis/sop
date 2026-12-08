<script setup>
import { computed, ref, watch } from 'vue'
import GuestCounters from './GuestCounters.vue'
import { t, plural } from '../../lib/i18n.js'

// Open a table (screen 0b; a centred dialog on the tablet). Pick a free table, set adults and children, open it and
// either go straight to the menu or just seat them. When the picked table has bookings that could be theirs, the
// waiter is asked which (or none) before either button works; a "yes" pre-fills the counters from the booking.
const props = defineProps({
  freeTables: { type: Array, required: true },
  waiter: { type: String, default: '' },
  wide: { type: Boolean, default: false },
  /** async (body, mode: 'menu' | 'seat') → {ok} | {ok:false, status, code, message} */
  submit: { type: Function, required: true },
})
const emit = defineEmits(['back'])

const tableId = ref(null)
const adults = ref(2)
const children = ref(0)
/** null = not answered yet; 0 = none of these / no; otherwise the chosen booking's id. */
const answer = ref(null)
const busy = ref(false)
const error = ref('')

const picked = computed(() => props.freeTables.find((tb) => tb.id === tableId.value) || null)
// a table that a poll has just taken leaves the list; so does the selection
watch(() => props.freeTables, () => { if (tableId.value != null && !picked.value) tableId.value = null })
watch(tableId, () => { answer.value = null })

const candidates = computed(() => (picked.value ? picked.value.candidates || [] : []))
const guests = computed(() => adults.value + children.value)
const people = (c) => c.adults + c.children

const reason = computed(() => {
  if (!picked.value) return 'table'
  if (guests.value === 0) return 'guests'
  if (candidates.value.length && answer.value === null) return 'booking'
  return null
})
const ready = computed(() => reason.value === null && !busy.value)

const note = computed(() => {
  if (!picked.value) return { tone: 'info', text: t('orders.open.noteNoTable') }
  if (guests.value === 0) return { tone: 'warn', text: t('orders.open.noteNoGuests') }
  if (candidates.value.length) return null // the booking question stands in the banner's place
  const next = picked.value.nextBooking
  if (next) return { tone: 'warn', text: t('orders.open.noteBooked', { time: next.time, name: next.name, people: next.people }) }
  const key = props.waiter ? 'orders.open.noteReady' : 'orders.open.noteReadyAnon'
  return { tone: 'info', text: plural(key, guests.value, { name: picked.value.name, waiter: props.waiter }) }
})

const goLabel = computed(() => {
  if (busy.value) return t('orders.open.busy')
  if (reason.value === 'table') return t('orders.open.pickTable')
  if (reason.value === 'guests') return t('orders.open.addGuest')
  if (reason.value === 'booking') return t('orders.open.answerBooking')
  return t('orders.open.go', { name: picked.value.name })
})

function pick(id) {
  tableId.value = id
  error.value = ''
}

function choose(value) {
  answer.value = value
  if (value) {
    const booking = candidates.value.find((c) => c.id === value)
    if (booking) {
      adults.value = Math.max(0, Math.min(99, booking.adults))
      children.value = Math.max(0, Math.min(99, booking.children))
    }
  }
}

function setGuests(next) {
  adults.value = next.adults
  children.value = next.children
}

async function go(mode) {
  if (!ready.value) return
  busy.value = true
  error.value = ''
  const body = { tableId: picked.value.id, adults: adults.value, children: children.value, reservationId: answer.value ? answer.value : null }
  try {
    const out = await props.submit(body, mode)
    if (out && !out.ok) {
      error.value = out.message || t('common.error.generic')
      if (out.code === 'taken') tableId.value = null
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="ord-open" :class="{ 'ord-open--wide': wide }">
    <header class="ord-open__head">
      <button type="button" class="ord-back" :aria-label="t('orders.open.back')" data-testid="back" @click="emit('back')">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
      </button>
      <div class="ord-open__title">
        <h1 :id="wide ? 'ord-open-title' : undefined">{{ t('orders.open.title') }}</h1>
        <span>{{ t('orders.open.freeCount', { n: freeTables.length }) }}</span>
      </div>
    </header>

    <div class="ord-open__body">
      <fieldset class="ord-fieldset">
        <legend>{{ t('orders.open.whichTable') }}</legend>
        <div v-if="freeTables.length" class="ord-open__tables">
          <button
            v-for="tb in freeTables"
            :key="tb.id"
            type="button"
            class="ord-free"
            :class="{ 'ord-free--on': tb.id === tableId }"
            :aria-pressed="tb.id === tableId ? 'true' : 'false'"
            :aria-label="tb.nextBooking ? t('orders.open.tableAriaBooked', { name: tb.name, time: tb.nextBooking.time }) : t('orders.open.tableAria', { name: tb.name })"
            data-testid="free-table"
            @click="pick(tb.id)"
          >
            <span class="ord-free__name">{{ tb.name }}</span>
            <span v-if="tb.nextBooking" class="ord-free__booked" data-testid="booked">{{ tb.nextBooking.time }}</span>
          </button>
        </div>
        <p v-else class="ord-open__none">{{ t('orders.open.noFree') }}</p>
      </fieldset>

      <fieldset class="ord-fieldset">
        <legend>{{ t('orders.open.howMany') }}</legend>
        <GuestCounters :adults="adults" :children="children" :min-total="0" variant="open" :disabled="busy" @update="setGuests" />
      </fieldset>

      <div v-if="error" class="ord-note ord-note--error" role="alert" data-testid="error">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5M12 16.5v.01" /></svg>
        <span>{{ error }}</span>
      </div>

      <div v-if="picked && guests > 0 && candidates.length" class="ord-question" role="group" :aria-label="t('orders.open.question.title')" data-testid="question">
        <template v-if="candidates.length === 1">
          <p class="ord-question__text">{{ t('orders.open.question.one', { name: candidates[0].name, time: candidates[0].time, people: people(candidates[0]) }) }}</p>
          <div class="ord-question__pair">
            <button type="button" class="ord-choice" :class="{ 'ord-choice--on': answer === candidates[0].id }" :aria-pressed="answer === candidates[0].id ? 'true' : 'false'" data-testid="yes" @click="choose(candidates[0].id)">{{ t('orders.open.question.yes') }}</button>
            <button type="button" class="ord-choice" :class="{ 'ord-choice--on': answer === 0 }" :aria-pressed="answer === 0 ? 'true' : 'false'" data-testid="no" @click="choose(0)">{{ t('orders.open.question.no') }}</button>
          </div>
        </template>
        <template v-else>
          <p class="ord-question__text">{{ t('orders.open.question.many') }}</p>
          <div class="ord-question__list" role="radiogroup">
            <button
              v-for="c in candidates"
              :key="c.id"
              type="button"
              role="radio"
              class="ord-choice ord-choice--row"
              :class="{ 'ord-choice--on': answer === c.id }"
              :aria-checked="answer === c.id ? 'true' : 'false'"
              data-testid="candidate"
              @click="choose(c.id)"
            >
              {{ t('orders.open.question.option', { name: c.name, time: c.time, people: people(c) }) }}<small v-if="!c.hasTable"> · {{ t('orders.open.question.noTable') }}</small>
            </button>
            <button type="button" role="radio" class="ord-choice ord-choice--row" :class="{ 'ord-choice--on': answer === 0 }" :aria-checked="answer === 0 ? 'true' : 'false'" data-testid="none" @click="choose(0)">{{ t('orders.open.question.none') }}</button>
          </div>
        </template>
      </div>

      <div v-else-if="note" class="ord-note" :class="`ord-note--${note.tone}`" role="status" data-testid="note">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5M12 16.5v.01" /></svg>
        <span>{{ note.text }}</span>
      </div>
    </div>

    <footer class="ord-open__foot">
      <button type="button" class="ord-primary" :disabled="!ready" data-testid="go" @click="go('menu')">{{ goLabel }}</button>
      <button type="button" class="ord-secondary" :disabled="!ready" data-testid="seat" @click="go('seat')">{{ t('orders.open.seat') }}</button>
    </footer>
  </div>
</template>
