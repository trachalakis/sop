<script setup>
import { ref, computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BoChip, BoIcon, BoModal, BoToast } from '../../components/index.js'

// One day's reservations (the payload of GET /admin/api/reservations?date=), read-only except for a hard delete.
// The day is `?date=`; today is the empty key. Day arithmetic is on the day key, never on the browser's clock.
const props = defineProps({ date: String, today: String, serverNow: String, reservations: Array })

const BASE = '/admin/api/reservations'
const DAY = /^\d{4}-\d{2}-\d{2}$/
const url = useUrlState(['date'])
const date = ref(props.date)
const today = ref(props.today)
const loading = ref(false)
let seq = 0
const rows = ref(Array.isArray(props.reservations) ? props.reservations : [])
const asking = ref(null)
const busy = ref(false)
const { show } = useToast()

const TONES = { pending: 'amber', arrived: 'success', cancelled: 'red', no_show: 'red' }

// The day key formatted at UTC noon, so the browser's zone cannot shift it.
const dateLabel = computed(() => {
  if (!DAY.test(date.value || '')) return ''
  return new Intl.DateTimeFormat('el-GR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
    .format(new Date(`${date.value}T12:00:00Z`))
})
const guests = computed(() => rows.value.reduce((n, r) => n + (r.adults || 0) + (r.minors || 0), 0))

const isToday = computed(() => date.value === today.value)

function apply(answer) {
  date.value = answer.date
  today.value = answer.today
  rows.value = answer.reservations || []
  url.date.value = answer.date === answer.today ? null : answer.date
}

const query = (day) => (day && day !== today.value ? `?date=${day}` : '')

function shift(day, by) {
  const d = new Date(`${day}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + by)
  return d.toISOString().slice(0, 10)
}

async function go(day) {
  if (!DAY.test(day || '') || day === date.value) return
  const mine = ++seq
  loading.value = true
  try {
    const answer = await api.get(`${BASE}${query(day)}`)
    if (mine === seq) apply(answer)
  } catch (e) {
    if (mine === seq) show(errorMessage(e))
  } finally {
    if (mine === seq) loading.value = false
  }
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
  // A cleared or half-typed date asks nothing; the field goes back to the day on screen.
  if (DAY.test(value)) go(value)
  else event.target.value = date.value
}

async function remove() {
  const row = asking.value
  if (!row || busy.value) return
  busy.value = true
  try {
    seq++
    apply(await api.delete(`${BASE}/${row.id}${query(date.value)}`))
    show(t('bookings.deleted', { name: row.name }))
    asking.value = null
  } catch (e) {
    if (e && e.status === 404) {
      // Someone else removed it already: show the day as it is now.
      asking.value = null
      try { apply(await api.get(`${BASE}${query(date.value)}`)) } catch { rows.value = rows.value.filter((r) => r.id !== row.id) }
    } else {
      show(errorMessage(e))
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="rv-page">
    <header class="rv-head">
      <h1>{{ t('bookings.title') }}</h1>
      <p class="rv-lede">{{ t('bookings.lede') }}</p>
      <div class="rv-bar" data-test="daybar">
        <div class="rv-nav" role="group" :aria-label="t('bookings.day.aria')">
          <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev" :aria-label="t('bookings.day.prev')" @click="go(shift(date, -1))"><BoIcon name="chevron-left" /></button>
          <span class="rv-day">
            <button type="button" class="rv-daylabel" data-test="label" :title="t('bookings.day.pick')" @click="openPicker">{{ dateLabel }}</button>
            <!-- The native picker, opened by the label above; it sits invisibly under it so the calendar drops from there. -->
            <input ref="picker" type="date" class="rv-picker" data-test="picker" tabindex="-1" aria-hidden="true" :value="date" @change="pick">
          </span>
          <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :aria-label="t('bookings.day.next')" @click="go(shift(date, 1))"><BoIcon name="chevron-right" /></button>
        </div>
        <span v-if="isToday" class="rv-today" data-test="is-today">{{ t('bookings.day.isToday') }}</span>
        <button v-else type="button" class="bo-btn bo-btn--outline" data-test="to-today" @click="go(today)">{{ t('bookings.day.today') }}</button>
      </div>
    </header>
    <div class="rv-body">
      <div class="rv-card" :class="{ 'is-loading': loading }">
        <div v-if="rows.length" class="rv-cardhead" data-test="summary">
          {{ plural('bookings.count', rows.length) }} · {{ plural('bookings.guests', guests) }}
        </div>
        <div v-if="rows.length" class="rv-table">
          <div class="rv-thead rv-grid">
            <span>{{ t('bookings.cols.time') }}</span>
            <span>{{ t('bookings.cols.name') }}</span>
            <span>{{ t('bookings.cols.people') }}</span>
            <span>{{ t('bookings.cols.tables') }}</span>
            <span>{{ t('bookings.cols.status') }}</span>
            <span></span>
          </div>
          <div v-for="r in rows" :key="r.id" class="rv-row rv-grid" data-test="row">
            <span class="rv-time" data-test="time">{{ r.time }}<small v-if="r.nextDay" class="rv-next">+1</small></span>
            <span class="rv-who">
              <span class="rv-name" data-test="name">{{ r.name }}</span>
              <span v-if="r.telephone" class="rv-sub">{{ r.telephone }}</span>
              <span v-if="r.notes" class="rv-sub rv-notes" data-test="notes">{{ r.notes }}</span>
            </span>
            <span data-test="people">{{ r.adults }}<template v-if="r.minors"> + {{ plural('bookings.minors', r.minors) }}</template></span>
            <span data-test="tables">{{ r.tables && r.tables.length ? r.tables.join(', ') : t('bookings.noTable') }}</span>
            <span><BoChip :tone="TONES[r.status] || 'default'">{{ t(`bookings.status.${r.status}`) }}</BoChip></span>
            <span class="rv-act">
              <button type="button" class="bo-btn bo-btn--outline bo-btn--sm rv-del" data-test="delete" @click="asking = r">{{ t('bookings.delete') }}</button>
            </span>
          </div>
        </div>
        <div v-else class="rv-empty" data-test="empty">{{ t(isToday ? 'bookings.empty' : 'bookings.emptyDay') }}</div>
      </div>
    </div>
    <BoModal :open="!!asking" :title="t('bookings.confirm.title')" @close="busy || (asking = null)">
      <p v-if="asking" class="rv-confirm" data-test="confirm-text">{{ t('bookings.confirm.text', { name: asking.name, time: asking.time }) }}</p>
      <template #actions>
        <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" data-test="keep" @click="asking = null">{{ t('bookings.confirm.keep') }}</button>
        <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" data-test="confirm" @click="remove">{{ t('bookings.confirm.yes') }}</button>
      </template>
    </BoModal>
    <BoToast />
  </div>
</template>
