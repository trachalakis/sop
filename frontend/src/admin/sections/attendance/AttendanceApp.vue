<script setup>
import { computed, ref } from 'vue'
import { BoHeader, BoIcon, BoModal, BoToast } from '../../components/index.js'
import { plural, t } from '../../lib/i18n.js'
import { athensTime, duration, money } from './attendance.js'
import DayBar from './DayBar.vue'
import DayTable from './DayTable.vue'
import EditDialog from './EditDialog.vue'
import { useAttendance } from './useAttendance.js'

/**
 * The Who's working page: one Athens day, everyone who checked in on it. The props ARE the
 * `GET /admin/api/attendance` payload the page was rendered with; `useAttendance` owns the state, the URL (`?day=`)
 * and the poll, and everything drawn here is read off the payload.
 *
 *  - The day bar (which day) sits in the header, beside the title. Two links lead out, to Staff (the rate) and to
 *    Timesheets (the correction of a forgotten check-out). Nothing on this page writes.
 *  - TIME is the payload's: hours are the server's `minutes`, the clock note is `serverNow`, and "today" is
 *    `day.today`. A manager's phone in another timezone, or with a wrong clock, shows the same figures.
 *  - A shift can be CORRECTED in place: a row's pencil opens `EditDialog`, its bin asks a confirmation and deletes.
 *    Both only carry the row's `scanId`; `useAttendance` owns the writes (which refresh the day and outrun any poll).
 */
const props = defineProps({
  day: { type: Object, required: true },
  serverNow: { type: String, default: null },
  summary: { type: Object, required: true },
  rows: { type: Array, default: () => [] },
  totals: { type: Object, required: true },
  flaggedCount: { type: Number, default: 0 },
  banner: { type: Object, default: null },
})

const { data: page, failed, stale, editing, goTo, reload, openEdit, closeDialog, editEntry, deleteEntry } = useAttendance(props)

const day = computed(() => page.value.day)
const rows = computed(() => page.value.rows || [])
const clock = computed(() => (day.value.today && page.value.serverNow ? t('attendance.day.clockNow', { time: athensTime(page.value.serverNow) }) : ''))
const missing = computed(() => (page.value.banner && page.value.banner.missing) || [])
// How many shift rows carry an unusual-shift flag today (the payload's own count). Mirrors Timesheets' "needs a look".
const flaggedCount = computed(() => page.value.flaggedCount || 0)

// The row-level delete: a scan id waiting for the confirmation, and whether the delete is in flight.
const deleting = ref(null)
const deleteBusy = ref(false)
const askDelete = (scanId) => { deleting.value = scanId }
async function confirmDelete() {
  if (deleteBusy.value) return
  deleteBusy.value = true
  try {
    await deleteEntry(deleting.value)
  } finally {
    deleteBusy.value = false
    deleting.value = null
  }
}

const summary = computed(() => {
  const s = page.value.summary
  const lead = day.value.today
    ? (s.onNow ? plural('attendance.summary.onNow', s.onNow) : t('attendance.summary.nobodyNow'))
    : plural('attendance.summary.people', s.people)
  return [lead, plural('attendance.summary.shifts', s.shifts), duration(s.minutes), money(s.pay)].join(' · ')
})

// The Timesheets page opens on a month and has no person to name here (the payload carries none), so the link goes to
// the month the day belongs to, where the flagged entry is listed.
const timesheetsHref = computed(() => `/admin/timesheets?month=${day.value.key.slice(0, 7)}`)
</script>

<template>
  <!-- The day controls sit at the top, beside the title, as on the Orders and Reservations pages. -->
  <BoHeader :title="t('attendance.title')" :summary="summary">
    <template #actions>
      <DayBar :day="day" @go="goTo" />
    </template>
  </BoHeader>

  <div class="bo-at-page">
    <div v-if="failed" class="bo-at-notice is-bad" role="alert" data-test="failed">
      <span>{{ t('attendance.failed') }}</span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="retry" @click="reload">{{ t('attendance.retry') }}</button>
    </div>
    <div v-else-if="stale" class="bo-at-notice" role="status" data-test="stale">{{ t('attendance.stale') }}</div>

    <!-- Today only: when the figures were read (the server's clock, never the browser's), since open shifts keep counting. -->
    <p v-if="clock" class="bo-at-clock" data-test="clock">{{ clock }}</p>

    <div v-if="missing.length" class="bo-at-banner" role="status" data-test="banner">
      <BoIcon name="info" />
      <span class="bo-at-banner__text">
        {{ plural('attendance.banner.head', missing.length) }}<template v-for="(m, i) in missing" :key="m.scanId"><span data-test="missing">{{ t('attendance.banner.person', { name: m.name, at: m.inAt }) }}</span><template v-if="i < missing.length - 1">, </template></template>. {{ t('attendance.banner.tail') }}
      </span>
      <a class="bo-at-banner__link" :href="timesheetsHref" data-test="banner-link">{{ t('attendance.banner.link') }}</a>
    </div>

    <p v-if="flaggedCount > 0" class="bo-at-flagnote" role="status" data-test="flag-note">
      <BoIcon name="info" />
      <span>{{ plural('attendance.flagged', flaggedCount) }}</span>
    </p>

    <DayTable :rows="rows" :totals="page.totals" @edit="openEdit" @delete="askDelete" />

    <p class="bo-at-foot">
      <span>{{ t('attendance.foot') }}</span>
      <a class="bo-at-foot__link" href="/admin/staff" data-test="staff-link">{{ t('attendance.staff') }}</a>
    </p>
  </div>

  <EditDialog
    v-if="editing !== null"
    :key="editing"
    :rows="rows"
    :scan-id="editing"
    :server-now="page.serverNow"
    :submit="(body) => editEntry(editing, body)"
    @close="closeDialog"
  />

  <BoModal v-if="deleting !== null" open :title="t('attendance.edit.confirmTitle')" data-test="delete-confirm" @close="deleting = null">
    <p class="bo-at-confirm__hint">{{ t('attendance.edit.confirmHint') }}</p>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" :disabled="deleteBusy" data-test="confirm-keep" @click="deleting = null">{{ t('attendance.edit.keep') }}</button>
      <button type="button" class="bo-btn bo-btn--danger" :disabled="deleteBusy" data-test="confirm-delete" @click="confirmDelete">{{ t('attendance.edit.confirm') }}</button>
    </template>
  </BoModal>

  <BoToast />
</template>
