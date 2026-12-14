<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BoChip, BoDrawer, BoIcon, BoModal, BoToast } from '../../components/index.js'
import EditForm from './EditForm.vue'

// One day's reservations (the payload of GET /admin/api/reservations?date=). A booking opens in a details drawer,
// where it can be edited (PUT, the Reservations app's own rules) or deleted for good.
// The day is `?date=`; today is the empty key. Day arithmetic is on the day key, never on the browser's clock.
// A search (`?q=`) lists matches from the WHOLE history in place of the day, until it is cleared.
const props = defineProps({ date: String, today: String, serverNow: String, tables: Array, reservations: Array })

const BASE = '/admin/api/reservations'
const DAY = /^\d{4}-\d{2}-\d{2}$/
const url = useUrlState(['date', 'q'])
const date = ref(props.date)
const today = ref(props.today)
const loading = ref(false)
let seq = 0
const rows = ref(Array.isArray(props.reservations) ? props.reservations : [])
const tables = ref(Array.isArray(props.tables) ? props.tables : [])
const asking = ref(null)
const busy = ref(false)
const { show } = useToast()

const TONES = { pending: 'amber', arrived: 'success', cancelled: 'red', no_show: 'red' }

// The day key formatted at UTC noon, so the browser's zone cannot shift it.
const dayFormat = new Intl.DateTimeFormat('el-GR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
const dayText = (day) => (DAY.test(day || '') ? dayFormat.format(new Date(`${day}T12:00:00Z`)) : '')
const dateLabel = computed(() => dayText(date.value))

// The details drawer shows a row of the list as it is now, so a deleted or vanished booking closes it by itself.
const openId = ref(null)
const detail = computed(() => shown.value.find((r) => r.id === openId.value) || null)

function durationText(minutes) {
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  return [h ? t('bookings.detail.hours', { n: h }) : '', m ? t('bookings.detail.minutes', { n: m }) : ''].filter(Boolean).join(' ')
}
function createdText(stamp) {
  const m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})$/.exec(stamp || '')
  return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}` : ''
}
// Editing happens inside the drawer; it ends when the drawer shows another booking or closes.
const editing = ref(false)
const saving = ref(false)
const editErrors = ref({})
watch(openId, () => { editing.value = false; editErrors.value = {} })
function closeDrawer() {
  if (saving.value) return
  openId.value = null
}
async function saveEdit(changes) {
  const row = detail.value
  if (!row || saving.value) return
  saving.value = true
  editErrors.value = {}
  try {
    seq++
    apply(await api.put(`${BASE}/${row.id}${query(date.value)}`, changes))
    if (active.value) await runSearch()
    editing.value = false
    show(t('bookings.edit.saved', { name: changes.name || row.name }))
  } catch (e) {
    if (e && e.status === 404) {
      // Deleted meanwhile: show the list as it is now (the drawer closes by itself).
      try { apply(await api.get(`${BASE}${query(date.value)}`)) } catch { rows.value = rows.value.filter((r) => r.id !== row.id) }
      if (active.value) await runSearch()
      show(errorMessage(e))
    } else if (e && e.status === 422 && e.fields && Object.keys(e.fields).length) {
      editErrors.value = e.fields
    } else {
      show(errorMessage(e))
    }
  } finally {
    saving.value = false
  }
}

const guests = computed(() => rows.value.reduce((n, r) => n + (r.adults || 0) + (r.minors || 0), 0))

const isToday = computed(() => date.value === today.value)

// Search: name or phone number, over every booking ever made (GET …/search). `found` is the last answer.
const MIN_QUERY = 2
const q = ref(url.q.value || '')
const found = ref(null)
const searching = ref(false)
let searchSeq = 0
let timer = null
const active = computed(() => q.value.trim().length >= MIN_QUERY)
const shown = computed(() => (active.value ? (found.value ? found.value.results : []) : rows.value))
const dayShort = (day) => (DAY.test(day || '') ? `${day.slice(8, 10)}/${day.slice(5, 7)}/${day.slice(0, 4)}` : '')

async function runSearch() {
  clearTimeout(timer)
  const text = q.value.trim()
  const mine = ++searchSeq
  url.q.value = text.length >= MIN_QUERY ? text : null
  if (text.length < MIN_QUERY) {
    found.value = null
    searching.value = false
    return
  }
  searching.value = true
  try {
    const answer = await api.get(`${BASE}/search?q=${encodeURIComponent(text)}`)
    if (mine === searchSeq) found.value = answer
  } catch (e) {
    if (mine === searchSeq) show(errorMessage(e))
  } finally {
    if (mine === searchSeq) searching.value = false
  }
}
// Typing waits a moment before asking, so a name costs one request and not one per letter.
function onType(event) {
  q.value = event.target.value
  clearTimeout(timer)
  timer = setTimeout(runSearch, 250)
}
function clearSearch() {
  q.value = ''
  return runSearch()
}
onBeforeUnmount(() => clearTimeout(timer))

function apply(answer) {
  date.value = answer.date
  today.value = answer.today
  rows.value = answer.reservations || []
  if (Array.isArray(answer.tables)) tables.value = answer.tables
  url.date.value = answer.date === answer.today ? null : answer.date
}

const query = (day) => (day && day !== today.value ? `?date=${day}` : '')

function shift(day, by) {
  const d = new Date(`${day}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + by)
  return d.toISOString().slice(0, 10)
}

async function go(day) {
  if (!DAY.test(day || '')) return
  // Moving to a day leaves the search: the list is that day's again.
  if (q.value) clearSearch()
  if (day === date.value) return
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
    if (active.value) await runSearch()
  } catch (e) {
    if (e && e.status === 404) {
      // Someone else removed it already: show the day as it is now.
      asking.value = null
      try { apply(await api.get(`${BASE}${query(date.value)}`)) } catch { rows.value = rows.value.filter((r) => r.id !== row.id) }
      if (active.value) await runSearch()
    } else {
      show(errorMessage(e))
    }
  } finally {
    busy.value = false
  }
}

if (active.value) runSearch()
</script>

<template>
  <div class="rv-page">
    <header class="rv-head">
      <div class="rv-titles">
        <h1>{{ t('bookings.title') }}</h1>
        <p class="rv-lede">{{ t('bookings.lede') }}</p>
      </div>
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
      </div>
    </header>
    <div class="rv-body">
      <div class="rv-tools">
        <label class="bo-search rv-search">
          <BoIcon name="search" :size="16" />
          <input type="search" data-test="search" :value="q" :placeholder="t('bookings.search.placeholder')" :aria-label="t('bookings.search.aria')" @input="onType" @keydown.enter.prevent="runSearch">
        </label>
        <button v-if="q" type="button" class="bo-btn bo-btn--outline" data-test="search-clear" @click="clearSearch">{{ t('bookings.search.clear') }}</button>
      </div>
      <div class="rv-card" :class="{ 'is-loading': loading || searching }">
        <div v-if="active && found" class="rv-cardhead" data-test="found">
          {{ plural('bookings.search.count', found.total) }} {{ t('bookings.search.for', { q: found.q }) }}<template v-if="found.total > found.results.length"> · {{ t('bookings.search.capped', { n: found.results.length }) }}</template>
        </div>
        <div v-else-if="!active && rows.length" class="rv-cardhead" data-test="summary">
          {{ plural('bookings.count', rows.length) }} · {{ plural('bookings.guests', guests) }}
        </div>
        <div v-if="shown.length" class="rv-table" :class="{ 'is-found': active }">
          <div class="rv-thead rv-grid">
            <span>{{ t(active ? 'bookings.cols.when' : 'bookings.cols.time') }}</span>
            <span>{{ t('bookings.cols.name') }}</span>
            <span>{{ t('bookings.cols.people') }}</span>
            <span>{{ t('bookings.cols.tables') }}</span>
            <span>{{ t('bookings.cols.status') }}</span>
            <span></span>
          </div>
          <div v-for="r in shown" :key="r.id" class="rv-row rv-grid" data-test="row" @click="openId = r.id">
            <span v-if="active" class="rv-time rv-when" data-test="when"><span>{{ dayShort(r.day) }}</span><span class="rv-sub">{{ r.time }}</span></span>
            <span v-else class="rv-time" data-test="time">{{ r.time }}<small v-if="r.nextDay" class="rv-next">+1</small></span>
            <span class="rv-who">
              <button type="button" class="rv-name" data-test="name" :title="t('bookings.detail.open')" @click.stop="openId = r.id">{{ r.name }}</button>
              <span v-if="r.telephone" class="rv-sub">{{ r.telephone }}</span>
              <span v-if="r.notes" class="rv-sub rv-notes" data-test="notes">{{ r.notes }}</span>
            </span>
            <span data-test="people">{{ r.adults }}<template v-if="r.minors"> + {{ plural('bookings.minors', r.minors) }}</template></span>
            <span data-test="tables">{{ r.tables && r.tables.length ? r.tables.join(', ') : t('bookings.noTable') }}</span>
            <span><BoChip :tone="TONES[r.status] || 'default'">{{ t(`bookings.status.${r.status}`) }}</BoChip></span>
            <span class="rv-act">
              <button type="button" class="bo-btn bo-btn--danger-outline bo-btn--sm" data-test="delete" @click.stop="asking = r"><BoIcon name="trash" :size="15" />{{ t('bookings.delete') }}</button>
            </span>
          </div>
        </div>
        <div v-else-if="active" class="rv-empty" data-test="no-match">{{ found ? t('bookings.search.none', { q: found.q }) : t('bookings.search.busy') }}</div>
        <div v-else class="rv-empty" data-test="empty">{{ t(isToday ? 'bookings.empty' : 'bookings.emptyDay') }}</div>
      </div>
    </div>
    <BoDrawer :open="!!detail" :title="detail ? detail.name : ''" :kicker="t(editing ? 'bookings.edit.kicker' : 'bookings.detail.kicker')" @close="closeDrawer">
      <EditForm v-if="detail && editing" :key="detail.id" :row="detail" :tables="tables" :errors="editErrors" :busy="saving" @save="saveEdit" @cancel="editing = false" />
      <dl v-else-if="detail" class="rv-detail" data-test="detail">
        <div><dt>{{ t('bookings.detail.date') }}</dt><dd data-test="d-date">{{ dayText(detail.day) }}</dd></div>
        <div><dt>{{ t('bookings.detail.time') }}</dt><dd data-test="d-time">{{ detail.time }} – {{ detail.endTime }} · {{ durationText(detail.durationMinutes) }}</dd></div>
        <div><dt>{{ t('bookings.cols.status') }}</dt><dd><BoChip :tone="TONES[detail.status] || 'default'">{{ t(`bookings.status.${detail.status}`) }}</BoChip></dd></div>
        <div><dt>{{ t('bookings.cols.people') }}</dt><dd data-test="d-people">{{ plural('bookings.detail.adults', detail.adults) }}<template v-if="detail.minors"> · {{ plural('bookings.minors', detail.minors) }}</template></dd></div>
        <div><dt>{{ t('bookings.cols.tables') }}</dt><dd data-test="d-tables">{{ detail.tables && detail.tables.length ? detail.tables.join(', ') : t('bookings.noTable') }}</dd></div>
        <div><dt>{{ t('bookings.detail.telephone') }}</dt><dd data-test="d-telephone">{{ detail.telephone || '—' }}</dd></div>
        <div><dt>{{ t('bookings.detail.email') }}</dt><dd data-test="d-email">{{ detail.email || '—' }}</dd></div>
        <div><dt>{{ t('bookings.detail.requests') }}</dt><dd class="rv-pre" data-test="d-requests">{{ detail.customerRequests || '—' }}</dd></div>
        <div><dt>{{ t('bookings.detail.comments') }}</dt><dd class="rv-pre" data-test="d-comments">{{ detail.comments || '—' }}</dd></div>
        <div><dt>{{ t('bookings.detail.created') }}</dt><dd data-test="d-created">{{ createdText(detail.createdAt) || '—' }}</dd></div>
      </dl>
      <template v-if="detail && !editing" #footer>
        <button type="button" class="bo-btn bo-btn--primary" data-test="detail-edit" @click="editing = true"><BoIcon name="pencil" :size="16" />{{ t('bookings.edit.button') }}</button>
        <button v-if="detail" type="button" class="bo-btn bo-btn--danger-outline" data-test="detail-delete" @click="asking = detail"><BoIcon name="trash" :size="16" />{{ t('bookings.delete') }}</button>
      </template>
    </BoDrawer>
    <BoModal :open="!!asking" :title="t('bookings.confirm.title')" @close="busy || (asking = null)">
      <p v-if="asking" class="rv-confirm" data-test="confirm-text">{{ t('bookings.confirm.text', { name: asking.name, time: active ? `${dayShort(asking.day)} ${asking.time}` : asking.time }) }}</p>
      <template #actions>
        <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" data-test="keep" @click="asking = null">{{ t('bookings.confirm.keep') }}</button>
        <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" data-test="confirm" @click="remove">{{ t('bookings.confirm.yes') }}</button>
      </template>
    </BoModal>
    <BoToast />
  </div>
</template>
