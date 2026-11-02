<script setup>
import { computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { dayOfDate, duration, euros, eurosWhole, monthName, timeOf } from '../../lib/format.js'

const props = defineProps({
  /** The 'YYYY-MM' the URL asks for. */
  month: { type: String, required: true },
  /** `detail` from the payload. It is the CURRENT month's until the read for `month` lands, so it is only drawn when it names `month`. */
  detail: { type: Object, default: null },
  months: { type: Array, default: () => [] },
  me: { type: Object, default: () => ({ rateNow: null, hasRate: false }) },
  failed: { type: Boolean, default: false },
})
defineEmits(['back', 'retry'])

const ready = computed(() => Boolean(props.detail && props.detail.month === props.month))
const days = computed(() => (ready.value ? props.detail.days || [] : []))

/**
 * The totals-only note keys on what the payload itself proves: the server answers `days: []` for a month older than
 * the display window while its totals survive. A month with no scans at all also has `days: []`, but its totals are
 * zero, and it must not claim anything is hidden — so the note needs the empty days AND a total that is not zero.
 */
const totalsOnly = computed(() => ready.value && days.value.length === 0 && (props.detail.minutes > 0 || props.detail.money > 0))
const empty = computed(() => ready.value && days.value.length === 0 && !totalsOnly.value)

const shifts = computed(() => {
  const row = props.months.find((m) => m.month === props.month)
  return row ? row.shifts : 0
})
const sub = computed(() => {
  const rate = props.me.hasRate ? t('hours.month.rate', { rate: euros(props.me.rateNow) }) : t('hours.month.noRate')
  return `${plural('hours.months.shifts', shifts.value)} · ${rate}`
})

/** One row per span; the day label sits on the first span of its day, and the day IS the payload's `date` (the check-in day). */
const rows = computed(() =>
  days.value.map((day) => ({
    key: day.date,
    date: day.date,
    name: dayOfDate(day.date),
    flagged: day.flagged,
    spans: day.spans.map((s, i) => ({
      key: `${day.date}-${i}`,
      text: s.open ? `${timeOf(s.in)} –` : `${timeOf(s.in)} – ${timeOf(s.out)}`,
      open: s.open,
      flag: s.open ? t('hours.monthView.stillOpen') : s.reason ? t(`hours.monthView.reason.${s.reason}`) : null,
      hours: s.open || typeof s.minutes !== 'number' ? '—' : duration(s.minutes),
      money: s.open || typeof s.money !== 'number' ? '—' : euros(s.money),
    })),
  }))
)
</script>

<template>
  <section class="hr-monthview" data-testid="month-view" :data-month="month">
    <header class="hr-top">
      <button type="button" class="hr-top__back" :aria-label="t('hours.monthView.back')" data-testid="back" @click="$emit('back')">‹</button>
      <div class="hr-top__text">
        <h1>{{ monthName(month) }}</h1>
        <span class="hr-top__line" data-testid="month-sub">{{ sub }}</span>
      </div>
    </header>

    <div class="hr-body">
      <div v-if="!ready" class="hr-empty" data-testid="month-loading">
        <template v-if="failed">
          <span>{{ t('common.error.network') }}</span>
          <button type="button" class="hr-retry" data-testid="retry" @click="$emit('retry')">{{ t('hours.monthView.retry') }}</button>
        </template>
        <span v-else>{{ t('hours.monthView.loading') }}</span>
      </div>

      <template v-else>
        <div class="hr-pair">
          <div class="hr-big"><span>{{ t('hours.month.hours') }}</span><strong data-testid="month-hours">{{ duration(detail.minutes) }}</strong></div>
          <div class="hr-big hr-big--money"><span>{{ t('hours.month.earned') }}</span><strong data-testid="month-money">{{ eurosWhole(detail.money) }}</strong></div>
        </div>

        <section v-if="rows.length" class="hr-days" data-testid="days">
          <div class="hr-days__head"><span>{{ t('hours.monthView.day') }}</span><span>{{ t('hours.monthView.shift') }}</span><span>{{ t('hours.month.hours') }}</span><span>{{ t('hours.month.earned') }}</span></div>
          <div v-for="day in rows" :key="day.key" class="hr-day" data-testid="day" :data-date="day.date" :data-flagged="day.flagged">
            <span class="hr-day__name">{{ day.name }}</span>
            <div class="hr-day__spans">
              <div v-for="s in day.spans" :key="s.key" class="hr-span" data-testid="span">
                <span class="hr-span__text"><span data-testid="span-text">{{ s.text }}</span><small v-if="s.flag" class="hr-span__flag" data-testid="span-flag">{{ s.flag }}</small></span>
                <span class="hr-span__hours" data-testid="span-hours">{{ s.hours }}</span>
                <span class="hr-span__money" data-testid="span-money">{{ s.money }}</span>
              </div>
            </div>
          </div>
        </section>
        <div v-else-if="totalsOnly" class="hr-empty" data-testid="totals-only">{{ t('hours.monthView.totalsOnly') }}</div>
        <div v-else-if="empty" class="hr-empty" data-testid="month-empty">{{ t('hours.monthView.empty') }}</div>

        <span class="hr-foot">{{ t(rows.length ? 'hours.monthView.footRows' : 'hours.monthView.foot') }}</span>
      </template>
    </div>
  </section>
</template>
