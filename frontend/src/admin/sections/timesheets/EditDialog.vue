<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { BoConfirmInline, BoDrawer, BoField } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import {
  athensDate, athensTime, dayName, duration, entryBody, entryRate, formatClock, isDateKey, money, nudgeClock, parseClock, previewEntry,
} from './timesheets.js'

/**
 * Add, edit or delete one entry (the Timesheets page's edit dialog). The page hands it the payload it is drawn from
 * (`person`, `days`, `serverNow`) and the two calls that write (`submit(body)`, `remove(scanId)`: the composable's own, which
 * answer `{ok: true}` or `{ok: false, status, fields, message}` and have already applied the refreshed month); this
 * component holds only what the manager is typing.
 *
 *  - TIME is wall time. The posted datetime is the typed date and clock, 'YYYY-MM-DDTHH:MM:SS' with NO offset, which the
 *    server reads as Europe/Athens; nothing here builds a `Date` from it or asks the browser for its offset, so the manager's
 *    own zone cannot move a shift. A check-out at or before the check-in keeps the same date: the SERVER rolls it to the next
 *    day, so it is not rolled twice. «Today» is the payload's `serverNow` on the Athens calendar, never the browser's.
 *  - The PREVIEW is a guide (hours, pay, the flags a save would leave); the server is the authority. It prices an add at
 *    the rate now and an edit at the entry's own rate, as the server does. A span past 16 hours mirrors the server's hard
 *    422 and disables Save.
 *  - An entry already out of bounds (26,000 hours, ends before it starts, in the future) opens like any other: the fields
 *    are only its two clocks and its date, and the manager sets what is right.
 *  - A refusal from the server (409 overlap, 422 a field) shows under the field and changes nothing; the dialog stays open.
 */
const props = defineProps({
  dialog: { type: Object, required: true },
  person: { type: Object, default: null },
  days: { type: Array, default: () => [] },
  serverNow: { type: String, default: null },
  submit: { type: Function, required: true },
  remove: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const isEdit = computed(() => props.dialog.mode === 'edit')
const findShift = () => {
  for (const day of props.days) {
    const found = day.shifts.find((s) => s.id === props.dialog.scanId)
    if (found) return found
  }
  return null
}
// What the dialog opened on, read once: the form is the manager's from here on, and the rate it prices an edit at is the entry's own.
const opened = isEdit.value ? findShift() : null
const rate = isEdit.value ? entryRate(opened, props.person && props.person.rateNow) : (props.person && props.person.rateNow) || 0

const draft = reactive({
  date: opened ? athensDate(opened.in) : props.dialog.date || '',
  inStr: opened ? athensTime(opened.in) : '',
  outStr: opened && opened.out !== null ? athensTime(opened.out) : '',
})

// The entry is gone (deleted elsewhere, read again after a 404): nothing left to edit.
watch(findShift, (now) => { if (isEdit.value && !now) emit('close') })
if (isEdit.value && !opened) emit('close')

const preview = computed(() => previewEntry({ date: draft.date, inStr: draft.inStr, outStr: draft.outStr, rate, serverNow: props.serverNow }))
const dateBad = computed(() => !isDateKey(draft.date))

function tidy(which) {
  const key = which === 'in' ? 'inStr' : 'outStr'
  const minutes = parseClock(draft[key])
  if (minutes !== null) draft[key] = formatClock(minutes)
}
const nudge = (which, direction) => { const key = which === 'in' ? 'inStr' : 'outStr'; draft[key] = nudgeClock(draft[key], which, direction) }

// ---- the figures ----

const hours = computed(() => {
  const p = preview.value
  if (p.bad) return '—'
  if (p.noCheckout) return t('timesheets.edit.noCheckout')
  return duration(p.counted)
})
const pay = computed(() => {
  const p = preview.value
  if (p.bad || p.noCheckout) return '—'
  return money(p.pay)
})
const note = computed(() => {
  const p = preview.value
  if (p.bad) return t('timesheets.edit.noteBad')
  if (p.noCheckout) return t('timesheets.edit.noteNothing')
  if (p.onShift) return t('timesheets.edit.noteOnShift')
  return rate > 0 ? t('timesheets.edit.noteRate', { rate: money(rate) }) : t('timesheets.edit.noteNoRate')
})
// bad (red): a time cannot be read or the span is refused; warn (amber): it saves, and is flagged or counts for nothing
const tone = computed(() => {
  const p = preview.value
  if (p.bad || p.tooLong || dateBad.value) return 'bad'
  return p.noCheckout || p.long || p.short ? 'warn' : p.onShift ? 'run' : 'ok'
})

const messages = computed(() => {
  const p = preview.value
  const out = []
  if (p.bad) return out
  if (p.tooLong) { out.push(t('timesheets.edit.tooLong', { duration: duration(p.minutes) })); return out }
  if (p.nextDay) out.push(t('timesheets.edit.nextDay', { day: isDateKey(draft.date) ? dayName(draft.date) : '' }))
  if (p.long) out.push(t('timesheets.edit.long'))
  if (p.short) out.push(t('timesheets.edit.short'))
  if (p.onShift) out.push(t('timesheets.edit.onShift'))
  if (p.noCheckout) out.push(t('timesheets.edit.noCheckoutNote'))
  return out
})
const messageTone = computed(() => (preview.value.tooLong ? 'bad' : 'warn'))

// ---- the server's answer ----

const busy = ref(false)
const errors = reactive({ in: '', out: '', general: '' })
const clearErrors = () => { errors.in = ''; errors.out = ''; errors.general = '' }
watch(draft, clearErrors)

const dateError = computed(() => (dateBad.value ? t('timesheets.edit.dateBad') : ''))
const inError = computed(() => (preview.value.inBad ? t('timesheets.edit.inBad') : errors.in))
const outError = computed(() => (preview.value.outBad ? t('timesheets.edit.outBad') : errors.out))
const cantSave = computed(() => busy.value || preview.value.bad || preview.value.tooLong || dateBad.value)

/** A refusal shows beside what it refused; anything else the composable has already toasted. */
function refused(result) {
  if (result.status === 404) { emit('close'); return }
  if (result.status !== 409 && result.status !== 422) return
  const fields = result.fields || {}
  errors.in = typeof fields.checkIn === 'string' ? fields.checkIn : ''
  errors.out = typeof fields.checkOut === 'string' ? fields.checkOut : ''
  errors.general = errors.in || errors.out ? '' : result.message || t('common.error.generic')
}

async function run(call) {
  if (busy.value) return
  busy.value = true
  clearErrors()
  try {
    const result = await call()
    if (result && result.ok) emit('close')
    else refused(result || { status: 0 })
  } finally {
    busy.value = false
  }
}

const save = () => { if (!cantSave.value) run(() => props.submit(entryBody(draft.date, draft.inStr, draft.outStr))) }

const confirming = ref(false)
const doDelete = () => run(() => props.remove(props.dialog.scanId))

const title = computed(() => (isDateKey(draft.date) ? dayName(draft.date) : t('timesheets.edit.titleNoDate')))
const kicker = computed(() => (props.person ? [props.person.name, props.person.role].filter(Boolean).join(' · ') : ''))
</script>

<template>
  <BoDrawer open :title="title" :kicker="kicker" @close="emit('close')">
    <BoField :label="t('timesheets.edit.date')" :error="dateError" for="ts-date">
      <input id="ts-date" v-model="draft.date" class="bo-input" type="date" data-test="date">
    </BoField>

    <div class="bo-ts-edit__times">
      <div class="bo-ts-edit__time">
        <BoField :label="t('timesheets.edit.in')" for="ts-in">
          <div class="bo-ts-edit__row">
            <input id="ts-in" v-model="draft.inStr" class="bo-input bo-ts-edit__input" :class="{ 'is-bad': !!inError }" inputmode="numeric" autocomplete="off" placeholder="17:05" data-test="in" @change="tidy('in')">
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.earlier')" data-test="in-down" @click="nudge('in', -1)">−</button>
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.later')" data-test="in-up" @click="nudge('in', 1)">+</button>
          </div>
        </BoField>
        <span v-if="inError" class="bo-ts-edit__error" role="alert" data-test="error-in">{{ inError }}</span>
      </div>
      <div class="bo-ts-edit__time">
        <BoField :label="t('timesheets.edit.out')" for="ts-out">
          <div class="bo-ts-edit__row">
            <input id="ts-out" v-model="draft.outStr" class="bo-input bo-ts-edit__input" :class="{ 'is-bad': !!outError }" inputmode="numeric" autocomplete="off" placeholder="23:30" data-test="out" @change="tidy('out')">
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.earlier')" data-test="out-down" @click="nudge('out', -1)">−</button>
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.later')" data-test="out-up" @click="nudge('out', 1)">+</button>
          </div>
        </BoField>
        <span v-if="outError" class="bo-ts-edit__error" role="alert" data-test="error-out">{{ outError }}</span>
      </div>
    </div>

    <div class="bo-ts-edit__sum" :class="`is-${tone}`">
      <span class="bo-ts-edit__sumtext">
        <span class="bo-ts-edit__sumfig" data-test="sum-hours">{{ hours }}</span>
        <span class="bo-ts-edit__sumnote" data-test="sum-note">{{ note }}</span>
      </span>
      <span class="bo-ts-edit__sumfig" data-test="sum-pay">{{ pay }}</span>
    </div>

    <div v-if="messages.length" class="bo-ts-edit__messages" :class="`is-${messageTone}`" data-test="messages">
      <span v-for="m in messages" :key="m">{{ m }}</span>
    </div>
    <div v-if="errors.general" class="bo-ts-edit__messages is-bad" role="alert" data-test="error-general">{{ errors.general }}</div>

    <div v-if="isEdit" class="bo-ts-edit__delete">
      <button v-if="!confirming" type="button" class="bo-btn bo-btn--outline bo-ts-edit__del" :disabled="busy" data-test="delete" @click="confirming = true">{{ t('timesheets.edit.delete') }}</button>
      <BoConfirmInline v-else :title="t('timesheets.edit.confirmTitle')" :hint="t('timesheets.edit.confirmHint')" :confirm-label="t('timesheets.edit.confirm')" :keep-label="t('timesheets.edit.keep')" :busy="busy" @confirm="doDelete" @keep="confirming = false" />
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" :class="{ 'is-bad': tone === 'bad' }">{{ isEdit ? t('timesheets.edit.hintEdit') : t('timesheets.edit.hintAdd') }}</span>
      <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" :disabled="cantSave" data-test="save" @click="save">{{ isEdit ? t('timesheets.edit.saveEdit') : t('timesheets.edit.saveAdd') }}</button>
    </template>
  </BoDrawer>
</template>
