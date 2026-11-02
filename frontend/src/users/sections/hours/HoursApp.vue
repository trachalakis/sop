<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue'
import ShiftCard from './ShiftCard.vue'
import MonthView from './MonthView.vue'
import { useHours } from './useHours.js'
import { t, plural } from '../../lib/i18n.js'
import { duration, euros, eurosWhole, longDayOf, monthName } from '../../lib/format.js'
import './hours.css'

const props = defineProps({
  me: { type: Object, default: () => ({ name: '', rateNow: null, hasRate: false }) },
  openShift: { type: Object, default: null },
  months: { type: Array, default: () => [] },
  detail: { type: Object, default: null },
  serverNow: { type: String, required: true },
})

const h = useHours(props)
onMounted(h.start)
onBeforeUnmount(h.stop)

const dateLine = computed(() => longDayOf(new Date(h.nowMs.value)))
const tiles = computed(() => [
  { key: 'hours', label: t('hours.month.hours'), value: duration(h.currentMonth.value.minutes) },
  { key: 'shifts', label: t('hours.month.shifts'), value: String(h.currentMonth.value.shifts) },
  { key: 'earned', label: t('hours.month.earned'), value: eurosWhole(h.currentMonth.value.money) },
])
const rateText = computed(() =>
  h.me.value.hasRate ? t('hours.month.rate', { rate: euros(h.me.value.rateNow) }) : t('hours.month.noRate')
)
const monthNote = computed(() => t(h.openShift.value ? 'hours.month.noteRunning' : 'hours.month.noteIdle'))
const rows = computed(() =>
  h.months.value.map((m) => ({
    key: m.month,
    name: monthName(m.month),
    sub: plural('hours.months.shifts', m.shifts) + (m.current ? ` · ${t('hours.months.current')}` : ''),
    hours: duration(m.minutes),
    money: eurosWhole(m.money),
  }))
)
</script>

<template>
  <div class="hr-app">
    <template v-if="h.month.value === null">
      <header class="hr-top">
        <div class="hr-top__text">
          <span class="hr-top__line">{{ h.me.value.name }} · {{ dateLine }}</span>
          <h1>{{ t('hours.title') }}</h1>
        </div>
        <a class="hr-top__home" href="/users-app/" :aria-label="t('hours.home')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
        </a>
      </header>

      <div class="hr-body">
        <ShiftCard
          :state="h.cardState.value"
          :open-shift="h.openShift.value"
          :last-shift="h.lastShift.value"
          :elapsed-text="h.elapsedText.value"
          :earned="h.earned.value"
          :has-rate="h.cardHasRate.value"
          :now-ms="h.nowMs.value"
          :busy="h.busy.value"
          @toggle="h.toggle"
        />

        <div v-if="h.toast.value" class="hr-toast" :class="`hr-toast--${h.toast.value.tone}`" role="status" data-testid="toast">{{ h.toast.value.text }}</div>

        <section class="hr-month" data-testid="month-tiles">
          <div class="hr-month__head">
            <h2>{{ t('hours.month.soFar', { month: monthName(h.currentMonth.value.month) }) }}</h2>
            <span class="hr-month__rate" data-testid="rate">{{ rateText }}</span>
          </div>
          <div class="hr-tiles">
            <div v-for="tile in tiles" :key="tile.key" class="hr-tile" :data-tile="tile.key">
              <span class="hr-tile__label">{{ tile.label }}</span>
              <span class="hr-tile__value">{{ tile.value }}</span>
            </div>
          </div>
          <span class="hr-month__note" data-testid="month-note">{{ monthNote }}</span>
        </section>

        <span class="hr-heading">{{ t('hours.months.heading') }}</span>
        <section class="hr-months" data-testid="months">
          <button v-for="row in rows" :key="row.key" type="button" class="hr-row" :data-month="row.key" @click="h.openMonth(row.key)">
            <span class="hr-row__name"><strong>{{ row.name }}</strong><small>{{ row.sub }}</small></span>
            <span class="hr-row__figures"><strong>{{ row.hours }}</strong><em>{{ row.money }}</em></span>
            <span class="hr-row__chev" aria-hidden="true">›</span>
          </button>
        </section>
        <div class="hr-year" data-testid="year">
          <span>{{ t('hours.months.year', { year: h.yearLine.value.year }) }}</span>
          <strong>{{ duration(h.yearLine.value.minutes) }} · {{ eurosWhole(h.yearLine.value.money) }}</strong>
        </div>
        <span class="hr-foot">{{ t('hours.months.foot') }}</span>
      </div>
    </template>

    <template v-else>
      <MonthView :month="h.month.value" :detail="h.detail.value" :months="h.months.value" :me="h.me.value" :failed="h.failed.value" @back="h.closeMonth()" @retry="h.reload()" />
      <div v-if="h.toast.value" class="hr-toast hr-toast--floating" :class="`hr-toast--${h.toast.value.tone}`" role="status" data-testid="toast">{{ h.toast.value.text }}</div>
    </template>
  </div>
</template>
