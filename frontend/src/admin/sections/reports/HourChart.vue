<script setup>
import { computed, ref } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { axisLabel, barHeights, count, decimal, money, money0 } from './reports.js'

// The sales-by-hour card. `buckets` arrive RAW: `{hour, sales, tables, guests, days}` are totals plus the number of
// days the bucket covers (a trading day crosses midnight, so a single day holds hours of 2 days and of 1; a week's
// buckets carry about 7 and a month's 30 or 31), and the chart shows a per-day average, so it divides here. The other components receive formatted strings because they only
// display; this one needs the numbers to scale the bars, so it formats with Task 9's helpers.
//
// `hovered` is an HOUR (a bucket's `hour`, 0-23), not a position: the list is a trading day (05:00 to 02:00) and
// starts wherever the period does. `null`, or an hour that is not in the list, is "nothing picked". `note` is the
// secondary line beside the title (total or average per hour). The component never writes `hovered` itself: it asks
// for it through `update:hovered`, on hover, click and focus, so the keyboard drives the status line as the pointer does.
const props = defineProps({
  buckets: { type: Array, required: true },
  note: { type: String, default: '' },
  hovered: { type: Number, default: null },
  emptyLabel: { type: String, default: '' },
})
const emit = defineEmits(['update:hovered'])

// The plot's height in pixels. components.css gives `.bo-hours__plot` and `.bo-hours__bar` the same figure and
// styles.test.js reads this line to hold them together: the y-axis, the mid gridline and the bar heights are all one
// scale, and a bar scaled to 180 in a 160px plot would read as more than it is.
const PLOT_PX = 180

// More bars than this and the hour labels no longer fit under them, so only every second one is shown (the others are
// hidden by the stylesheet, which also thins them further on a phone; every bar keeps its own aria-label).
const DENSE_ABOVE = 12

const pad = (h) => String(h).padStart(2, '0')
const hourText = (h) => t('reports.hours.hour', { h: pad(h) })
const span = (h, key) => t(key, { from: hourText(h), to: hourText((h + 1) % 24) })

const perDay = (n, days) => (Number(n) || 0) / (Number(days) > 0 ? Number(days) : 1)

// A non-zero average must never print as a flat zero beside a figure that is not zero: one late table in a month is
// 1/31 of a table a day, and one 9-euro hour is under 30 cents. `lessThan` carries the marker so no `<` is glued on here.
//
// On the chart (a width-constrained label) money is whole euros, and a figure under half a euro says "<€1".
const chartMoney = (v) => (v > 0 && money0(v) === '€0' ? t('reports.hours.lessThan', { value: '€1' }) : money0(v))

// A count of tables or guests per day: under 0,05 it is "<0,1", under 1 one decimal, otherwise a whole number. It
// returns the text AND the number the noun must agree with, which is the printed figure and not the raw one: 0,5
// prints "0,5" (plural), 1,4 prints "1" (singular), 0,96 prints "1" (singular, not "1,0").
const perDayCount = (v) => {
  if (!(v > 0)) return { text: '0', n: 0 }
  if (v < 0.05) return { text: t('reports.hours.lessThan', { value: decimal(0.1) }), n: 0.1 }
  if (v < 1) {
    const printed = Number(v.toFixed(1))
    return printed === 1 ? { text: '1', n: 1 } : { text: decimal(v), n: printed }
  }
  return { text: count(v), n: Math.round(v) }
}
const counted = (key, v) => {
  const { text, n } = perDayCount(v)
  return plural(key, n, { n: text })
}

const rows = computed(() =>
  props.buckets.map((b) => ({
    hour: b.hour,
    sales: perDay(b.sales, b.days),
    tables: perDay(b.tables, b.days),
    guests: perDay(b.guests, b.days),
  })),
)

const scale = computed(() => barHeights(rows.value.map((r) => r.sales), PLOT_PX))

// The first of the tallest, and none at all when nothing was sold: a "busiest hour" in a day with no sales is a lie.
const peak = computed(() => {
  let best = -1
  rows.value.forEach((r, i) => {
    if (r.sales > 0 && (best < 0 || r.sales > rows.value[best].sales)) best = i
  })
  return best
})

const current = computed(() => rows.value.findIndex((r) => r.hour === props.hovered))

const bars = computed(() =>
  rows.value.map((r, i) => ({
    hour: r.hour,
    height: scale.value.heights[i],
    on: i === current.value,
    // The tallest and the one under the pointer or the focus carry their figure; nothing else does.
    label: i === peak.value || i === current.value ? chartMoney(r.sales) : '',
    aria: t('reports.hours.range', { from: hourText(r.hour), to: hourText((r.hour + 1) % 24), sales: money(r.sales) }),
    tick: hourText(r.hour),
    minor: i % 2 === 1,
    // One tab stop for the whole row: the hovered bar, else the first. The arrows do the rest.
    tab: i === (current.value < 0 ? 0 : current.value) ? 0 : -1,
  })),
)

const status = computed(() => {
  const r = rows.value[current.value]
  if (!r) return null
  // The status line is prose and has the room, so it says the real figure to the cent. Two nouns, so two plural()
  // calls: one on the tables and one on the guests, each on the figure as it is printed.
  const line = t('reports.hours.hover', {
    sales: money(r.sales),
    tables: counted('reports.unit.tables', r.tables),
    guests: counted('reports.unit.guests', r.guests),
  })
  const text = current.value === peak.value ? t('reports.hours.hoverPeak', { line, peak: t('reports.hours.peak') }) : line
  return { title: span(r.hour, 'reports.hours.span'), text }
})

const dense = computed(() => rows.value.length > DENSE_ABOVE)

const axis = computed(() => [axisLabel(scale.value.top), axisLabel(scale.value.mid), t('reports.hours.axisZero')])

const pick = (hour) => emit('update:hovered', hour)

const plot = ref(null)
const focusAt = (index) => {
  // Past either end there is no button, so focus stays where it is.
  plot.value?.querySelectorAll('[data-test="bar"]')[index]?.focus()
}
const keyed = (event, index) => {
  // Alt+Left is the browser's Back, and Ctrl/Cmd+Home and +End are the page's: not ours to swallow.
  if (event.altKey || event.ctrlKey || event.metaKey) return
  const to = {
    ArrowRight: index + 1,
    ArrowLeft: index - 1,
    Home: 0,
    End: bars.value.length - 1,
  }[event.key]
  if (to === undefined) return
  event.preventDefault()
  focusAt(to)
}
</script>

<template>
  <section class="bo-hours" :aria-label="t('reports.hours.title')">
    <div class="bo-hours__head">
      <h2 class="bo-hours__title">{{ t('reports.hours.title') }}</h2>
      <span class="bo-hours__note" data-test="note">{{ note }}</span>
    </div>

    <BoEmpty v-if="!bars.length" data-test="empty">{{ emptyLabel }}</BoEmpty>

    <template v-else>
      <div class="bo-hours__chart">
        <div class="bo-hours__y" aria-hidden="true">
          <span v-for="(label, i) in axis" :key="i" data-test="y">{{ label }}</span>
        </div>
        <div class="bo-hours__main">
          <div ref="plot" class="bo-hours__plot" role="group" :aria-label="t('reports.hours.title')">
            <button
              v-for="(bar, i) in bars"
              :key="bar.hour"
              type="button"
              class="bo-hours__bar"
              :class="{ 'bo-hours__bar--on': bar.on }"
              data-test="bar"
              :aria-label="bar.aria"
              :tabindex="bar.tab"
              @mouseenter="pick(bar.hour)"
              @click="pick(bar.hour)"
              @focus="pick(bar.hour)"
              @keydown="keyed($event, i)"
            >
              <span v-if="bar.label" class="bo-hours__value" data-test="value">{{ bar.label }}</span>
              <span class="bo-hours__fill" data-test="fill" :style="{ height: bar.height + 'px' }"></span>
            </button>
          </div>
          <div class="bo-hours__ticks" :class="{ 'bo-hours__ticks--dense': dense }" data-test="ticks" aria-hidden="true">
            <span
              v-for="bar in bars"
              :key="bar.hour"
              class="bo-hours__tick"
              :class="{ 'bo-hours__tick--on': bar.on, 'bo-hours__tick--minor': bar.minor }"
              data-test="tick"
            >{{ bar.tick }}</span>
          </div>
        </div>
      </div>

      <div class="bo-hours__status" role="status">
        <template v-if="status">
          <span class="bo-hours__status-title" data-test="status-title">{{ status.title }}</span>
          <span class="bo-hours__status-text" data-test="status-text">{{ status.text }}</span>
        </template>
        <span v-else class="bo-hours__status-text">{{ t('reports.hours.hint') }}</span>
      </div>
      <p class="bo-hours__footnote" data-test="guests-note">{{ t('reports.hours.guestsNote') }}</p>
    </template>
  </section>
</template>
