<script setup>
import { computed } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { count, decimal, delta, elapsedText, money, money0, percent, shareWidth, waiterName } from './reports.js'
import CancellationList from './CancellationList.vue'
import CategoryBars from './CategoryBars.vue'
import HourChart from './HourChart.vue'
import KpiRow from './KpiRow.vue'
import OpenTables from './OpenTables.vue'

// The per-waiter view. It MIRRORS the overview, so the four panels under the cards are the overview's own components
// and nothing here draws a second copy of them; what is built here is the picker list, the six cards (through KpiRow,
// which only prints what it is handed) and the pace panel. Everything arrives RAW, `waiters` as the API sends it:
//  - `list` is `[{id, name, sales, tables, guests, share}]`, biggest first. `share` is a ratio of `team.sales`, the
//    WAITER-ATTRIBUTED sales, and not of the overview's headline: self-meals and take-away are in the headline and out
//    of the waiters, so a share of the headline could never reach 100%. The picker says so under the list.
//  - `selected` is `null` when nobody is chosen and nobody sold (no cards, no panels, and no live panel at all: the live
//    panel belongs to a waiter), else `{id, name, kpis, hours, pace, categories, cancellations, openTables}`. A waiter who
//    sold nothing is not in `list` and is still answered, with zeroes.
//  - `name` can be '' (the `users` row is gone) and here the id is known, so it prints as #id.
// `hovered` is the hour chart's (an hour 0-23) and is only passed through: the page owns it. `hourNote` is the chart's
// note ("total per hour" or "per-day average"), which depends on the period and so comes from the page.
const props = defineProps({
  list: { type: Array, required: true },
  selected: { type: Object, default: null },
  periodText: { type: String, default: '' },
  hourNote: { type: String, required: true },
  hovered: { type: Number, default: null },
})
const emit = defineEmits(['pick', 'update:hovered'])

const num = (n) => {
  const v = Number(n)
  return Number.isFinite(v) ? v : 0
}
// A ratio of two figures, and 0 where there is nothing to divide by: a share of nothing is nothing, never NaN.
const ratio = (part, whole) => (num(whole) > 0 ? num(part) / num(whole) : 0)

// A share that is not zero never prints as "0%" (the graduated rule the category shares use): one decimal from 0,05% to
// 0,5%, and "<0,1%" below that, through the same `lessThan` marker. A true zero is "0%".
const sharePct = (r) => {
  const whole = percent(r)
  if (!(r > 0) || whole !== '0%') return whole
  const tenths = percent(r, 1)
  return tenths === '0,0%' ? t('reports.hours.lessThan', { value: '0,1%' }) : tenths
}
// The same, always with its decimal, for a figure that is one percentage of another ("2,8% of the waiter's sales").
const sharePct1 = (r) => {
  const text = percent(r, 1)
  return r > 0 && text === '0,0%' ? t('reports.hours.lessThan', { value: '0,1%' }) : text
}

const name = computed(() => (props.selected ? waiterName(props.selected.name, props.selected.id) : ''))

// ---- the picker ----

const top = computed(() => Math.max(0, ...props.list.map((r) => num(r.sales))))

const people = computed(() =>
  props.list.map((r) => ({
    id: r.id,
    name: waiterName(r.name, r.id),
    sales: money0(r.sales),
    sub: t('reports.waiters.sub', {
      tables: plural('reports.unit.tables', num(r.tables), { n: count(r.tables) }),
      guests: plural('reports.unit.guests', num(r.guests), { n: count(r.guests) }),
    }),
    width: shareWidth(r.sales, top.value),
    share: t('reports.waiter.share', { pct: sharePct(num(r.share)) }),
    pressed: props.selected !== null && props.selected.id === r.id,
  })),
)

// ---- the six cards ----

// The payload's key, the card's label, and how each side of it is written. Which sentence a card speaks is its `kind`
// (a share of the team's total, or a comparison with the team's average), never its position.
const CARDS = [
  { key: 'sales', label: 'sales', fmt: money },
  { key: 'tables', label: 'tables', fmt: count },
  { key: 'guests', label: 'guests', fmt: count },
  { key: 'perTable', label: 'perTable', fmt: money, over: 'tables' },
  { key: 'perGuest', label: 'perGuest', fmt: money, over: 'guests' },
  { key: 'cancelledAmount', label: 'cancelled', fmt: money },
]

const kpis = computed(() => {
  const s = props.selected
  if (!s) return []
  const own = (key) => num(s.kpis?.[key]?.value)
  return CARDS.flatMap((card) => {
    const k = s.kpis?.[card.key]
    if (!k) return []
    const value = num(k.value)
    const team = num(k.team)
    const average = k.kind === 'average'

    let chip
    if (average) {
      // An average over no tables (or no guests) is not a figure: it is 0 by the API's guard, and "-100%" against the
      // team would say the waiter was bad at something they did not do.
      chip = card.over && own(card.over) === 0 ? { text: t('reports.delta.none'), tone: 'neutral' } : delta(value, team, card.key)
    } else {
      chip = { text: t('reports.waiter.share', { pct: sharePct(ratio(value, team)) }), tone: 'neutral' }
    }

    let vs
    if (average) vs = t('reports.waiter.average', { value: card.fmt(team) })
    else if (card.key === 'guests') vs = t('reports.waiter.sub.guestsPerTable', { n: decimal(ratio(value, own('tables'))) })
    else if (card.key === 'cancelledAmount') vs = t('reports.kpi.sub.cancelledOwn', { share: sharePct1(ratio(value, own('sales'))) })
    else vs = t('reports.waiter.team', { value: card.fmt(team) })

    return [{ label: t(`reports.waiter.kpi.${card.label}`), value: card.fmt(value), delta: chip, vs }]
  })
})

// ---- the pace panel ----

// Three measures: the fourth ("first order after seating") is cut, because nothing in the schema records a seating time.
// Only the table time is a SAMPLE (orders with no payment time cannot be timed), so only it carries a size; the other two
// are over every order, and no size is invented for them.
const minutesText = (m, sample) => {
  if (!(sample > 0)) return t('reports.pace.noSample')
  const v = num(m)
  return v > 0 && v < 1 ? t('reports.hours.lessThan', { value: t('reports.elapsed.minutes', { m: 1 }) }) : elapsedText(v)
}
const perGuestText = (v) => {
  const n = num(v)
  return n > 0 && decimal(n) === '0,0' ? t('reports.hours.lessThan', { value: decimal(0.1) }) : decimal(n)
}

const pace = computed(() => {
  const p = props.selected?.pace
  if (!p) return []
  const mins = p.tableMinutes || {}
  const sample = num(mins.sampleSize)
  const teamSample = num(mins.teamSampleSize)
  return [
    {
      key: 'tableMinutes',
      label: t('reports.pace.tableMinutes'),
      value: minutesText(mins.value, sample),
      none: !(sample > 0),
      team: t('reports.pace.team', { value: minutesText(mins.team, teamSample) }),
      sample: sample > 0 ? plural('reports.pace.sample', sample, { n: count(sample) }) : '',
      teamSample: teamSample > 0 ? plural('reports.pace.teamSample', teamSample, { n: count(teamSample) }) : '',
    },
    {
      key: 'itemsPerGuest',
      label: t('reports.pace.itemsPerGuest'),
      value: perGuestText(p.itemsPerGuest?.value),
      none: false,
      team: t('reports.pace.team', { value: perGuestText(p.itemsPerGuest?.team) }),
      sample: '',
      teamSample: '',
    },
    {
      key: 'drinksShare',
      label: t('reports.pace.drinksShare'),
      value: sharePct(num(p.drinksShare?.value)),
      none: false,
      team: t('reports.pace.team', { value: sharePct(num(p.drinksShare?.team)) }),
      sample: '',
      teamSample: '',
    },
  ]
})

// ---- the reused panels ----

const chartNote = computed(() => t('reports.waiter.only', { name: name.value, note: props.hourNote }))
const categoriesNote = computed(() => t('reports.waiter.only', { name: name.value, note: t('reports.waiter.categoriesNote') }))

const cancellations = computed(() => props.selected?.cancellations)
// "N items · €X": the count is the TRUE total (the list is capped at 200) and the money is the card's. Nothing cancelled
// has no summary at all.
const cancelSummary = computed(() => {
  const total = num(cancellations.value?.totalCount)
  if (!(total > 0)) return ''
  return t('reports.cancellations.summary', {
    count: plural('reports.cancellations.count', total, { n: count(total) }),
    amount: money(props.selected.kpis?.cancelledAmount?.value),
  })
})

const emptyText = computed(() => (props.list.length ? t('reports.waiter.select') : t('reports.waiters.empty')))
</script>

<template>
  <div class="bo-rep-wd">
    <section class="bo-rep-panel bo-rep-wd__picker" :aria-label="t('reports.waiters.pick')">
      <h2 class="bo-rep-wd__picker-title">{{ t('reports.waiters.pick') }}</h2>
      <button
        v-for="p in people"
        :key="p.id"
        type="button"
        class="bo-rep-wd__who"
        data-test="who"
        :aria-pressed="p.pressed ? 'true' : 'false'"
        @click="emit('pick', p.id)"
      >
        <span class="bo-rep-wd__line">
          <span class="bo-rep-wd__name" data-test="who-name">{{ p.name }}</span>
          <span class="bo-rep-wd__sales" data-test="who-sales">{{ p.sales }}</span>
        </span>
        <span class="bo-rep-wd__sub" data-test="who-sub">{{ p.sub }}</span>
        <span class="bo-rep-wd__shareline">
          <span class="bo-rep-wd__track"><span class="bo-rep-wd__fill" data-test="who-fill" :style="{ width: p.width }"></span></span>
          <span class="bo-rep-wd__pct" data-test="who-share">{{ p.share }}</span>
        </span>
      </button>
      <p v-if="people.length" class="bo-rep-wd__note" data-test="picker-note">{{ t('reports.waiter.shareOfWaiterSales') }}</p>
    </section>

    <div class="bo-rep-wd__main">
      <BoEmpty v-if="!selected" data-test="empty">{{ emptyText }}</BoEmpty>

      <template v-else>
        <div class="bo-rep-wd__head">
          <h2 class="bo-rep-wd__title" data-test="title">{{ name }}</h2>
          <span class="bo-rep-wd__period" data-test="period">{{ periodText }}</span>
        </div>

        <KpiRow :kpis="kpis" :note="t('reports.waiter.shareOfWaiterSales')" />

        <div class="bo-rep-wd__split">
          <HourChart
            :buckets="selected.hours"
            :note="chartNote"
            :hovered="hovered"
            :empty-label="t('reports.hours.empty')"
            @update:hovered="emit('update:hovered', $event)"
          />

          <section class="bo-rep-panel bo-rep-wd__pace" :aria-label="t('reports.pace.title')">
            <h2 class="bo-rep-panel__title">{{ t('reports.pace.title') }}</h2>
            <div v-for="row in pace" :key="row.key" class="bo-rep-wd__pace-row" data-test="pace">
              <span class="bo-rep-wd__pace-what">
                <span class="bo-rep-wd__pace-label" data-test="pace-label">{{ row.label }}</span>
                <span class="bo-rep-wd__pace-sub" data-test="pace-team">{{ row.team }}</span>
                <span v-if="row.sample" class="bo-rep-wd__pace-sub" data-test="pace-sample">{{ row.sample }}</span>
                <span v-if="row.teamSample" class="bo-rep-wd__pace-sub" data-test="pace-team-sample">{{ row.teamSample }}</span>
              </span>
              <span class="bo-rep-wd__pace-value" :class="{ 'bo-rep-wd__pace-value--none': row.none }" data-test="pace-value">{{ row.value }}</span>
            </div>
          </section>
        </div>

        <div class="bo-rep-wd__split bo-rep-wd__split--panels">
          <CategoryBars :rows="selected.categories" :title="t('reports.categories.title')" :subtitle="categoriesNote" />
          <div class="bo-rep-wd__stack">
            <CancellationList
              :rows="cancellations.rows"
              :reasons="cancellations.reasons"
              :other-count="cancellations.otherCount"
              :total-count="cancellations.totalCount"
              :summary="cancelSummary"
            />
            <OpenTables :data="selected.openTables" :waiter-name="name" />
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
