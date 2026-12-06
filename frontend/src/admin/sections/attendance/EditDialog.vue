<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { BoDrawer, BoField } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import {
  dayName, duration, entryBody, entryRate, formatClock, isDateKey, money, nudgeClock, parseClock, previewEntry,
} from '../timesheets/timesheets.js'

/**
 * Correct one recorded shift from the Attendance page — the Timesheets edit dialog, edit-only (there is no «add» here,
 * and a row's delete is a control on the row, not in this drawer). The page hands it the rows on screen, the id of the
 * one being edited, `serverNow`, and `submit(body)` (the composable's `editEntry`, which answers `{ok}` or
 * `{ok:false,status,fields,message}` and has already applied the refreshed day).
 *
 *  - TIME is wall time. It PREFILLS from the row's `checkInAt`/`checkOutAt` — already 'YYYY-MM-DDTHH:MM:SS' with no
 *    offset, read in Athens by the server — by string slicing, never a `Date`, so the browser's own zone is never
 *    consulted. The posted datetime (`entryBody`) is the typed date and clock with NO offset; a check-out at or before
 *    the check-in keeps the same date and the SERVER rolls it to the next day. «Today» is `serverNow` on the Athens
 *    calendar, never the browser's.
 *  - The PREVIEW is a guide; the server is the authority. It prices the edit at the entry's OWN rate (`entryRate`), as
 *    the server does, and a span past 16 hours mirrors the server's hard 422 and disables Save.
 *  - A refusal (409 overlap, 422 a field) shows under the field and changes nothing; the dialog stays open. A 404 (the
 *    row vanished under a race with the employee's clock) closes it.
 */
const props = defineProps({
  rows: { type: Array, default: () => [] },
  scanId: { type: [Number, String], required: true },
  serverNow: { type: String, default: null },
  submit: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const findRow = () => props.rows.find((r) => r.scanId === props.scanId) || null
// Read once: the form is the manager's from here on, and the rate it prices at is the entry's own.
const opened = findRow()

// The row is gone (deleted elsewhere, or a poll removed it): nothing left to edit.
watch(findRow, (now) => { if (!now) emit('close') })
if (!opened) emit('close')

const rate = opened ? entryRate(opened, opened.rate) : 0

const draft = reactive({
  date: opened ? opened.checkInAt.slice(0, 10) : '',
  inStr: opened ? opened.checkInAt.slice(11, 16) : '',
  outStr: opened && opened.checkOutAt ? opened.checkOutAt.slice(11, 16) : '',
})

const preview = computed(() => previewEntry({ date: draft.date, inStr: draft.inStr, outStr: draft.outStr, rate, serverNow: props.serverNow }))
const dateBad = computed(() => !isDateKey(draft.date))

function tidy(which) {
  const key = which === 'in' ? 'inStr' : 'outStr'
  const minutes = parseClock(draft[key])
  if (minutes !== null) draft[key] = formatClock(minutes)
}
const nudge = (which, direction) => { const key = which === 'in' ? 'inStr' : 'outStr'; draft[key] = nudgeClock(draft[key], which, direction) }

// ---- the figures (shared wording with the Timesheets dialog) ----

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

const title = computed(() => (isDateKey(draft.date) ? dayName(draft.date) : t('attendance.edit.titleNoDate')))
const kicker = computed(() => (opened ? [opened.name, opened.role].filter(Boolean).join(' · ') : ''))
</script>

<template>
  <BoDrawer open :title="title" :kicker="kicker" @close="emit('close')">
    <BoField :label="t('timesheets.edit.date')" :error="dateError" for="at-date">
      <input id="at-date" v-model="draft.date" class="bo-input" type="date" data-test="date">
    </BoField>

    <div class="bo-ts-edit__times">
      <div class="bo-ts-edit__time">
        <BoField :label="t('timesheets.edit.in')" for="at-in">
          <div class="bo-ts-edit__row">
            <input id="at-in" v-model="draft.inStr" class="bo-input bo-ts-edit__input" :class="{ 'is-bad': !!inError }" inputmode="numeric" autocomplete="off" placeholder="17:05" data-test="in" @change="tidy('in')">
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.earlier')" data-test="in-down" @click="nudge('in', -1)">−</button>
            <button type="button" class="bo-btn bo-btn--outline bo-ts-edit__nudge" :aria-label="t('timesheets.edit.later')" data-test="in-up" @click="nudge('in', 1)">+</button>
          </div>
        </BoField>
        <span v-if="inError" class="bo-ts-edit__error" role="alert" data-test="error-in">{{ inError }}</span>
      </div>
      <div class="bo-ts-edit__time">
        <BoField :label="t('timesheets.edit.out')" for="at-out">
          <div class="bo-ts-edit__row">
            <input id="at-out" v-model="draft.outStr" class="bo-input bo-ts-edit__input" :class="{ 'is-bad': !!outError }" inputmode="numeric" autocomplete="off" placeholder="23:30" data-test="out" @change="tidy('out')">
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

    <template #footer>
      <span class="bo-drawer__footer-hint" :class="{ 'is-bad': tone === 'bad' }">{{ t('attendance.edit.hint') }}</span>
      <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" :disabled="cantSave" data-test="save" @click="save">{{ t('attendance.edit.saveEdit') }}</button>
    </template>
  </BoDrawer>
</template>
