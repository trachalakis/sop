<script setup>
import { computed } from 'vue'
import { BoHeader, BoIcon, BoToast } from '../../components/index.js'
import { plural, t } from '../../lib/i18n.js'
import { duration, money } from './attendance.js'
import DayBar from './DayBar.vue'
import DayTable from './DayTable.vue'
import OnShiftStrip from './OnShiftStrip.vue'
import { useAttendance } from './useAttendance.js'

/**
 * The Who's working page: one Athens day, everyone who checked in on it. The props ARE the
 * `GET /admin/api/attendance` payload the page was rendered with; `useAttendance` owns the state, the URL (`?day=`)
 * and the poll, and everything drawn here is read off the payload.
 *
 *  - READ-ONLY. The only things that act are the day bar (which day) and two links out, to Staff (the rate) and to
 *    Timesheets (the correction of a forgotten check-out). Nothing on this page writes.
 *  - TIME is the payload's: hours are the server's `minutes`, the clock note is `serverNow`, and "today" is
 *    `day.today`. A manager's phone in another timezone, or with a wrong clock, shows the same figures.
 */
const props = defineProps({
  day: { type: Object, required: true },
  serverNow: { type: String, default: null },
  summary: { type: Object, required: true },
  onShiftNow: { type: Array, default: () => [] },
  rows: { type: Array, default: () => [] },
  totals: { type: Object, required: true },
  banner: { type: Object, default: null },
})

const { data: page, failed, stale, goTo, reload } = useAttendance(props)

const day = computed(() => page.value.day)
const onShift = computed(() => page.value.onShiftNow || [])
const rows = computed(() => page.value.rows || [])
const missing = computed(() => (page.value.banner && page.value.banner.missing) || [])

const summary = computed(() => {
  const s = page.value.summary
  const lead = day.value.today
    ? (onShift.value.length ? plural('attendance.summary.onNow', onShift.value.length) : t('attendance.summary.nobodyNow'))
    : plural('attendance.summary.people', s.people)
  return [lead, plural('attendance.summary.shifts', s.shifts), duration(s.minutes), money(s.pay)].join(' · ')
})

// The Timesheets page opens on a month and has no person to name here (the payload carries none), so the link goes to
// the month the day belongs to, where the flagged entry is listed.
const timesheetsHref = computed(() => `/admin/timesheets?month=${day.value.key.slice(0, 7)}`)
</script>

<template>
  <BoHeader :title="t('attendance.title')" :summary="summary">
    <template #below>
      <DayBar :day="day" :server-now="page.serverNow" @go="goTo" />
    </template>
  </BoHeader>

  <div class="bo-at-page">
    <div v-if="failed" class="bo-at-notice is-bad" role="alert" data-test="failed">
      <span>{{ t('attendance.failed') }}</span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="retry" @click="reload">{{ t('attendance.retry') }}</button>
    </div>
    <div v-else-if="stale" class="bo-at-notice" role="status" data-test="stale">{{ t('attendance.stale') }}</div>

    <OnShiftStrip :people="onShift" />

    <div v-if="missing.length" class="bo-at-banner" role="status" data-test="banner">
      <BoIcon name="info" />
      <span class="bo-at-banner__text">
        {{ plural('attendance.banner.head', missing.length) }}<template v-for="(m, i) in missing" :key="m.scanId"><span data-test="missing">{{ t('attendance.banner.person', { name: m.name, at: m.inAt }) }}</span><template v-if="i < missing.length - 1">, </template></template>. {{ t('attendance.banner.tail') }}
      </span>
      <a class="bo-at-banner__link" :href="timesheetsHref" data-test="banner-link">{{ t('attendance.banner.link') }}</a>
    </div>

    <DayTable :rows="rows" :totals="page.totals" />

    <p class="bo-at-foot">
      <span>{{ t('attendance.foot') }}</span>
      <a class="bo-at-foot__link" href="/admin/staff" data-test="staff-link">{{ t('attendance.staff') }}</a>
    </p>
  </div>

  <BoToast />
</template>
