<script setup>
import { computed } from 'vue'
import { BoChip, BoEmpty, BoHeader, BoIcon, BoToast } from '../../components/index.js'
import { plural, t } from '../../lib/i18n.js'
import DayBar from './DayBar.vue'
import EditDialog from './EditDialog.vue'
import RosterList from './RosterList.vue'
import {
  BAD_FLAGS, athensDate, athensTime, dayLabel, duration, flagKey, initials, money, monthShort, monthYearName, runningMinutes,
} from './timesheets.js'
import { useTimesheets } from './useTimesheets.js'

/**
 * The Timesheets page: one person's one month, day by day, with the month's roster beside it. The props ARE the
 * `GET /admin/api/timesheets` payload the page was rendered with; `useTimesheets` owns the state, the URL
 * (`?person=&month=`) and the write calls, and what is decided here is what no component can know for itself.
 *
 *  - WHAT IS ON SCREEN is the payload (`sheet`), never the URL: headings, the month label and the month buttons are read
 *    off it, so after a failed read they still describe the figures that are drawn, and a retry is offered.
 *  - TIME is the payload's: a shift still running is measured from its check-in to `serverNow`, never to the browser's
 *    clock, and every time of day is read on the Athens clock. A running shift is not in the totals (the server counts an
 *    open shift as nothing), so its row shows the hours but no pay and the total says so.
 *  - The AFFORDANCES that change an entry (a day off's «+», a row's pencil, an issue's «Διόρθωση») only open the dialog
 *    (`dialog`); `EditDialog` is drawn from it, keyed by what it opened on, and calls the composable's writes.
 */
const props = defineProps({
  person: { type: Object, default: null },
  roster: { type: Array, default: () => [] },
  month: { type: Object, required: true },
  kpis: { type: Object, required: true },
  days: { type: Array, default: () => [] },
  issues: { type: Array, default: () => [] },
  serverNow: { type: String, default: null },
})

const {
  data: sheet, onlyFlagged, dialog, loading, failed, canPrev, canNext, prevMonth, nextMonth, pick, goToMonth, reload, openEdit, openAdd, closeDialog, addEntry, editEntry, deleteEntry,
} = useTimesheets(props)

const person = computed(() => sheet.value.person)
const month = computed(() => sheet.value.month)
const key = computed(() => (month.value && month.value.key) || '')
const short = computed(() => (key.value ? monthShort(key.value) : ''))
const days = computed(() => sheet.value.days || [])
const issues = computed(() => sheet.value.issues || [])
const kpis = computed(() => sheet.value.kpis)

const monthLabel = computed(() => (month.value && month.value.current ? t('timesheets.month.soFar', { label: month.value.label }) : (month.value && month.value.label) || ''))
const firstName = computed(() => (person.value ? person.value.name.split(' ')[0] : ''))
const summary = computed(() => {
  if (!person.value) return month.value ? month.value.label : ''
  const vars = { name: firstName.value, month: month.value.label, n: days.value.length }
  return month.value.current ? plural('timesheets.summarySoFar', days.value.length, vars) : t('timesheets.summary', vars)
})

const whoSub = computed(() => {
  const p = person.value
  if (!p) return ''
  return [
    p.role,
    p.rateNow > 0 ? t('timesheets.who.rate', { rate: money(p.rateNow) }) : '',
    p.since ? t('timesheets.who.since', { month: monthYearName(p.since) }) : '',
  ].filter(Boolean).join(' · ')
})

// ---- the tiles ----

const FLAG_ORDER = ['no_checkout', 'over12', 'under1', 'wrong', 'no_rate']

const kpiTiles = computed(() => {
  const k = kpis.value
  const rate = person.value && person.value.rateNow > 0 ? person.value.rateNow : null
  const counts = FLAG_ORDER.map((flag) => ({ flag, n: issues.value.filter((i) => i.flag === flag).length })).filter((c) => c.n > 0)
  const average = k.daysWorked > 0 ? Math.round(k.minutes / k.daysWorked) : 0
  return [
    { label: t('timesheets.kpi.days'), value: String(k.daysWorked), sub: plural('timesheets.kpi.daysSub', days.value.length, { month: short.value }), bad: false },
    { label: t('timesheets.kpi.hours'), value: duration(k.minutes), sub: average ? t('timesheets.kpi.average', { duration: duration(average) }) : t('timesheets.kpi.none'), bad: false },
    { label: t('timesheets.kpi.pay'), value: money(k.pay), sub: rate ? t('timesheets.kpi.paySub', { rate: money(rate) }) : t('timesheets.kpi.paySubNoRate'), good: true },
    {
      label: t('timesheets.kpi.needsLook'),
      value: String(k.needsLook),
      sub: k.needsLook > 0 ? counts.map((c) => t(`timesheets.flagCount.${flagKey(c.flag)}`, { n: c.n })).join(' · ') : t('timesheets.kpi.nothingOdd'),
      bad: k.needsLook > 0,
    },
  ]
})

// ---- the banner ----

const bannerBad = computed(() => issues.value.some((i) => BAD_FLAGS.includes(i.flag)))
const issueRows = computed(() =>
  issues.value.map((i) => ({
    id: i.scanId,
    day: dayLabel(i.date),
    times: `${athensTime(i.in)} → ${i.out === null ? t('timesheets.issues.noCheckout') : athensTime(i.out) + (athensDate(i.out) > athensDate(i.in) ? ' +1' : '')}`,
    why: i.why,
    warn: !BAD_FLAGS.includes(i.flag),
  }))
)

// ---- the table ----

const toneOf = (flag) => (BAD_FLAGS.includes(flag) ? 'bad' : 'warn')

const rows = computed(() => {
  const out = []
  const now = sheet.value.serverNow
  for (const day of days.value) {
    const label = dayLabel(day.date)
    if (day.shifts.length === 0) {
      if (onlyFlagged.value) continue
      out.push({ key: `${day.date}-off`, off: true, day: label, weekend: day.weekend, date: day.date, chips: [{ key: 'off', tone: 'default', text: t('timesheets.chip.off') }], addLabel: t('timesheets.table.add', { day: label }) })
      continue
    }
    let shown = 0
    for (const sh of day.shifts) {
      if (onlyFlagged.value && !sh.flag) continue
      const running = sh.open && sh.onShift
      const chips = []
      if (running) chips.push({ key: 'run', tone: 'success', text: t('timesheets.chip.onShift') })
      if (sh.flag) chips.push({ key: sh.flag, tone: toneOf(sh.flag) === 'bad' ? 'red' : 'amber', text: t(`timesheets.flag.${flagKey(sh.flag)}`) })
      if (!chips.length && day.shifts.length > 1) {
        const lunch = parseInt(athensTime(sh.in), 10) < 16
        chips.push({ key: 'part', tone: 'default', text: t(lunch ? 'timesheets.chip.lunch' : 'timesheets.chip.dinner') })
      }
      const counted = !sh.open
      out.push({
        key: `shift-${sh.id}`,
        off: false,
        id: sh.id,
        day: shown === 0 ? label : '',
        weekend: day.weekend,
        in: athensTime(sh.in),
        out: sh.out === null ? '—' : athensTime(sh.out) + (athensDate(sh.out) > athensDate(sh.in) ? ' +1' : ''),
        hours: running ? duration(runningMinutes(sh.in, now)) : counted ? duration(sh.minutes) : '—',
        pay: counted ? money(sh.pay) : '—',
        tone: running ? 'run' : sh.flag ? toneOf(sh.flag) : '',
        chips,
        editLabel: t('timesheets.table.edit', { day: label, time: athensTime(sh.in) }),
      })
      shown++
    }
  }
  return out
})

const notCounted = computed(() => days.value.reduce((n, d) => n + d.shifts.filter((s) => s.flag === 'no_checkout').length, 0))
const running = computed(() => days.value.reduce((n, d) => n + d.shifts.filter((s) => s.open && s.onShift).length, 0))
const totalNote = computed(() => {
  if (notCounted.value > 0) return plural('timesheets.total.notCounted', notCounted.value)
  return running.value > 0 ? t('timesheets.total.running') : t('timesheets.total.closed')
})
</script>

<template>
  <BoHeader :title="t('timesheets.title')" :summary="summary">
    <template #actions>
      <div class="bo-ts-months" role="group" :aria-label="t('timesheets.month.aria')">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="prev" :aria-label="t('timesheets.month.prev')" :disabled="!canPrev" @click="goToMonth(prevMonth)"><BoIcon name="chevron-left" /></button>
        <span class="bo-ts-months__label" data-test="month-label">{{ monthLabel }}</span>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="next" :aria-label="t('timesheets.month.next')" :disabled="!canNext" @click="goToMonth(nextMonth)"><BoIcon name="chevron-right" /></button>
      </div>
    </template>
  </BoHeader>

  <div class="bo-ts" :aria-busy="loading ? 'true' : 'false'">
    <RosterList :roster="sheet.roster || []" :selected-id="person ? person.id : null" :month-short="short" @pick="pick" />

    <div class="bo-ts-main" :class="{ 'is-loading': loading }">
      <div v-if="failed" class="bo-ts-failed" role="alert" data-test="failed">
        <span>{{ t('timesheets.failed') }}</span>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="retry" @click="reload">{{ t('timesheets.retry') }}</button>
      </div>

      <BoEmpty v-if="!person" data-test="nobody">{{ t('timesheets.nobody') }}</BoEmpty>

      <template v-else>
        <div class="bo-ts-who">
          <span class="bo-ts-avatar bo-ts-avatar--big">{{ initials(person.name) }}</span>
          <div class="bo-ts-who__text">
            <span class="bo-ts-who__name" data-test="who-name">{{ person.name }}</span>
            <span class="bo-ts-who__sub" data-test="who-sub">{{ whoSub }}</span>
          </div>
          <a class="bo-btn bo-btn--outline" data-test="staff-link" :href="`/admin/staff?person=${person.id}`">{{ t('timesheets.who.staff') }}</a>
        </div>

        <div class="bo-ts-kpis">
          <div v-for="tile in kpiTiles" :key="tile.label" class="bo-ts-kpi" data-test="kpi">
            <span class="bo-ts-kpi__label" data-test="label">{{ tile.label }}</span>
            <span class="bo-ts-kpi__value" :class="{ 'is-good': tile.good, 'is-bad': tile.bad }" data-test="value">{{ tile.value }}</span>
            <span class="bo-ts-kpi__sub" data-test="sub">{{ tile.sub }}</span>
          </div>
        </div>

        <section v-if="issueRows.length" class="bo-ts-issues" :class="bannerBad ? 'is-bad' : 'is-warn'" :aria-label="t('timesheets.issues.aria')" data-test="issues">
          <div class="bo-ts-issues__head">
            <BoIcon name="info" />
            <span class="bo-ts-issues__title" data-test="issues-title">{{ plural('timesheets.issues.title', issueRows.length) }}</span>
            <span class="bo-ts-issues__rule">{{ t('timesheets.issues.rule') }}</span>
          </div>
          <button v-for="i in issueRows" :key="i.id" type="button" class="bo-ts-issue" data-test="issue" @click="openEdit(i.id)">
            <span class="bo-ts-issue__dot" :class="{ 'is-warn': i.warn }" />
            <span class="bo-ts-issue__day">{{ i.day }}</span>
            <span class="bo-ts-issue__times">{{ i.times }}</span>
            <span class="bo-ts-issue__why" :class="{ 'is-warn': i.warn }">{{ i.why }}</span>
            <span class="bo-ts-issue__fix">{{ t('timesheets.issues.fix') }}</span>
          </button>
        </section>

        <DayBar :days="days" />

        <div class="bo-ts-tablehead">
          <span class="bo-ts-tablehead__title" data-test="table-title">{{ onlyFlagged ? t('timesheets.table.titleFlagged') : t('timesheets.table.title') }}</span>
          <label class="bo-ts-filter" :class="{ 'is-on': onlyFlagged }">
            <input v-model="onlyFlagged" type="checkbox" data-test="only-flagged">
            {{ t('timesheets.table.onlyFlagged') }}
          </label>
        </div>

        <section class="bo-ts-table" :aria-label="t('timesheets.table.aria')">
          <div class="bo-ts-table__scroll">
            <div class="bo-ts-grid bo-ts-grid--head">
              <span>{{ t('timesheets.table.day') }}</span>
              <span>{{ t('timesheets.table.in') }}</span>
              <span>{{ t('timesheets.table.out') }}</span>
              <span>{{ t('timesheets.table.hours') }}</span>
              <span>{{ t('timesheets.table.pay') }}</span>
              <span class="bo-ts-grid__note" data-test="days-note">{{ t('timesheets.table.daysNote', { worked: kpis.daysWorked, n: days.length }) }}</span>
              <span />
            </div>

            <p v-if="onlyFlagged && rows.length === 0" class="bo-ts-none" data-test="none-flagged">{{ t('timesheets.table.noneFlagged') }}</p>

            <div v-for="r in rows" :key="r.key" class="bo-ts-grid bo-ts-row" :class="r.off ? 'is-off' : r.tone ? `is-${r.tone}` : ''" data-test="row">
              <template v-if="r.off">
                <span class="bo-ts-row__day" data-test="day">{{ r.day }}</span>
                <span class="bo-ts-row__time is-none">—</span>
                <span class="bo-ts-row__time is-none">—</span>
                <span data-test="hours" />
                <span data-test="pay" />
                <span class="bo-ts-row__chips" data-test="chips"><BoChip v-for="c in r.chips" :key="c.key" :tone="c.tone">{{ c.text }}</BoChip></span>
                <button type="button" class="bo-btn bo-btn--outline bo-btn--icon bo-ts-row__btn" data-test="add" :aria-label="r.addLabel" :title="r.addLabel" @click="openAdd(r.date)"><BoIcon name="plus" :size="16" /></button>
              </template>
              <template v-else>
                <span class="bo-ts-row__day" :class="{ 'is-weekend': r.weekend }" data-test="day">{{ r.day }}</span>
                <span class="bo-ts-row__time" data-test="in">{{ r.in }}</span>
                <span class="bo-ts-row__time" :class="{ 'is-none': r.out === '—' }" data-test="out">{{ r.out }}</span>
                <span class="bo-ts-row__figure" :class="{ 'is-bad': r.tone === 'bad', 'is-run': r.tone === 'run', 'is-none': r.hours === '—' }" data-test="hours">{{ r.hours }}</span>
                <span class="bo-ts-row__figure" :class="{ 'is-run': r.tone === 'run', 'is-none': r.pay === '—' }" data-test="pay">{{ r.pay }}</span>
                <span class="bo-ts-row__chips" data-test="chips"><BoChip v-for="c in r.chips" :key="c.key" :tone="c.tone">{{ c.text }}</BoChip></span>
                <button type="button" class="bo-btn bo-btn--outline bo-btn--icon bo-ts-row__btn" data-test="edit" :aria-label="r.editLabel" :title="r.editLabel" @click="openEdit(r.id)"><BoIcon name="pencil" :size="15" /></button>
              </template>
            </div>

            <div class="bo-ts-grid bo-ts-total">
              <span class="bo-ts-total__label" data-test="total-label">{{ plural('timesheets.total.days', kpis.daysWorked) }}</span>
              <span />
              <span />
              <span class="bo-ts-total__hours" data-test="total-hours">{{ duration(kpis.minutes) }}</span>
              <span class="bo-ts-total__pay" data-test="total-pay">{{ money(kpis.pay) }}</span>
              <span class="bo-ts-grid__note" data-test="total-note">{{ totalNote }}</span>
              <span />
            </div>
          </div>
        </section>

        <p class="bo-ts-foot">{{ t('timesheets.foot') }}</p>
      </template>
    </div>
  </div>

  <EditDialog
    v-if="dialog && person"
    :key="dialog.mode === 'edit' ? `edit-${dialog.scanId}` : `add-${dialog.date}`"
    :dialog="dialog"
    :person="person"
    :days="days"
    :server-now="sheet.serverNow"
    :submit="(body) => (dialog.mode === 'edit' ? editEntry(dialog.scanId, body) : addEntry(body))"
    :remove="deleteEntry"
    @close="closeDialog"
  />

  <BoToast />
</template>
