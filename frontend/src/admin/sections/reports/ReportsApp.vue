<script setup>
import { computed, ref, watch } from 'vue'
import { BoEmpty, BoToast } from '../../components/index.js'
import { graphql, PRINTERS_QUERY } from '../../lib/billPrinter.js'
import { t, plural } from '../../lib/i18n.js'
import CancellationList from './CancellationList.vue'
import CategoryBars from './CategoryBars.vue'
import HourChart from './HourChart.vue'
import KpiRow from './KpiRow.vue'
import OpenTables from './OpenTables.vue'
import PeriodBar from './PeriodBar.vue'
import PrinterPicker from '../../components/PrinterPicker.vue'
import { printReport } from './reportTicket.js'
import WaiterDetail from './WaiterDetail.vue'
import WaiterTable from './WaiterTable.vue'
import { count, decimal, delta, money, periodLabel, sharePercent1, waiterName } from './reports.js'
import { useReports } from './useReports.js'

/**
 * The Reports page. It is composition: `useReports` owns the state and the one fetch, the components draw, and what is
 * decided here is what none of them can know for themselves.
 *
 *  - WHAT IS ON SCREEN is `data`, never the state. After a failed fetch, or during a slow one, the tabs say one thing
 *    and the figures are another's, so the heading text, the hour note, the unreportable year and which view is drawn
 *    all come from the payload (`data.period`, and `data.overview` / `data.waiters`), and the tabs from the state.
 *  - A PERIOD BEFORE THE CUTOFF cannot be priced. The API answers it with zeroes by design, and every panel that draws
 *    zeroes would tell the owner their data is gone, so the figures are replaced by one sentence that says why. The
 *    live open tables are not a figure of the period and stay.
 *  - NOTHING SIGNALS A RETRY: clicking the tab that is already selected asks nothing, and a failure only toasts. So when
 *    the figures on screen are not the ones the state asks for (and nothing is pending) the page says so and carries a
 *    button that fetches again.
 *  - `hovered` (an hour 0-23) belongs to the page because both views have a chart and the figures under it change with
 *    the period and the filters; it is reset whenever the question or the answer changes.
 */
const props = defineProps({
  /** The API payload the page was rendered with: `{period, filters, overview?, waiters?}`. Can be null. */
  data: { type: Object, default: null },
  /** `[{id, name}]`, ids numeric: the menu chips compare them with `===`. */
  menus: { type: Array, default: () => [] },
})

const { view, period, from, to, menuId, waiterId, query, data, loading, reload, pickWaiter } = useReports(props)

const shown = computed(() => (data.value && data.value.period ? data.value.period : null))
const reportable = computed(() => shown.value === null || shown.value.reportable !== false)
const overview = computed(() => (data.value && data.value.overview) || null)
const waiters = computed(() => (data.value && data.value.waiters) || null)

const periodText = computed(() => periodLabel(shown.value))

/**
 * The menu the figures on screen cover, named for the paper: print hides the chips, so the report has to say it itself.
 * Read off the payload's own filters (what was actually asked, after the server's sanitising), like the period text, and
 * never off the chips' state, which after a failed fetch is another menu's. A menu the list does not know names nothing.
 */
const menuText = computed(() => {
  const filters = data.value && data.value.filters
  if (!filters) return ''
  const id = filters.menu ?? null
  if (id === null) return t('reports.menus.printed', { name: t('reports.menus.all') })
  const menu = props.menus.find((m) => m.id === id)
  return menu ? t('reports.menus.printed', { name: menu.name }) : ''
})

/** dd/mm/yyyy of the cutoff, for the note under a range that straddles it. */
const cutoffDate = computed(() => {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec((shown.value && shown.value.formatChangedAt) || '')
  return m ? `${m[3]}/${m[2]}/${m[1]}` : ''
})
const truncatedNote = computed(() => (shown.value && shown.value.truncatedAt && cutoffDate.value ? t('reports.period.truncatedNote', { date: cutoffDate.value }) : ''))
// The year the cutoff names. Without a cutoff in the payload the sentence is the one that names no year, never "( )".
const cutoffYear = computed(() => {
  const m = /^(\d{4})/.exec(String((shown.value && shown.value.formatChangedAt) || ''))
  return m ? m[1] : ''
})
const unreportable = computed(() => (cutoffYear.value ? t('reports.empty.unreportable', { year: cutoffYear.value }) : t('reports.empty.unreportableNoYear')))

/**
 * A day (or less) is a total per hour; anything longer is a per-day average. Read off the period on screen: the chart
 * divides each bucket by its own `days`, which is 1 for a single trading day, so the two notes tell the truth about
 * the same arithmetic.
 */
const hourNote = computed(() => {
  const p = shown.value
  const span = p ? Date.parse(p.end) - Date.parse(p.start) : NaN
  return span <= 24 * 60 * 60 * 1000 ? t('reports.hours.noteTotal') : t('reports.hours.noteAverage')
})

// ---- the figures on screen are not the figures asked for ----

/**
 * True when nothing is pending and what is on screen answers a different question from the one the controls state:
 * the fetch failed (or was refused), or the page was opened on a URL the server corrected. Compared field by field,
 * on the fields that change the QUERY. (Not while a custom range is half-filled: see below.)
 */
const stale = computed(() => {
  const d = data.value
  if (loading.value || !d || !d.period || !d.filters) return false
  const f = d.filters
  // A custom period with a date missing is not a question yet (the composable asks nothing and says nothing), so the
  // figures on screen are not "the wrong ones": nothing failed, and a retry would have nothing to fetch. Without this the
  // custom button raised a failure alert, to a screen reader too, on the first click.
  if (period.value === 'custom' && (from.value === null || to.value === null)) return false
  if (d.period.period !== period.value) return true
  if (period.value === 'custom' && (f.from !== from.value || f.to !== to.value)) return true
  if (f.view !== view.value) return true
  if ((f.menu ?? null) !== menuId.value) return true
  return view.value === 'waiters' && waiterId.value !== null && (f.waiter ?? null) !== waiterId.value
})

// ---- the overview ----

const num = (n) => {
  const v = Number(n)
  return Number.isFinite(v) ? v : 0
}
// A ratio of two figures, 0 where there is nothing to divide by: never NaN, and the delta then reads "no comparison".
const ratio = (part, whole) => (num(whole) > 0 ? num(part) / num(whole) : 0)

const kpis = computed(() => {
  const o = overview.value
  if (!o) return []
  const k = o.kpis || {}
  const value = (name) => num(k[name] && k[name].value)
  // null is "nothing to compare with", and it has to stay null through the division.
  const before = (name) => (k[name] && k[name].comparison !== null && k[name].comparison !== undefined ? num(k[name].comparison) : null)
  const compared = shown.value && shown.value.comparisonLabel ? shown.value.comparisonLabel : ''
  // Every delta names the period it compares with, once, after the line that names the population of its figure.
  const vs = (sub, name) => [sub, before(name) === null ? '' : compared].filter(Boolean).join(' · ')
  // The two derived averages compare like with like: the comparison window's own ratio, by the same rule.
  const average = (money_, over) => (before(money_) === null || before(over) === null ? null : ratio(before(money_), before(over)))

  const sales = value('sales')
  const tables = value('tables')
  const guests = value('guests')
  const perTable = ratio(value('tableSales'), tables)
  const perGuest = ratio(value('guestSales'), guests)
  // Cancellations against sales of nothing is not "0,0%": that would say nothing was cancelled. It is no line at all, and
  // not "no comparison" either: that phrase means there is nothing to compare WITH, and this card has a comparison (the
  // badge beside it, and the period `vs` names after this line).
  const cancelledSub = sales === 0 && value('cancelledAmount') > 0
    ? ''
    : t('reports.kpi.sub.cancelled', { share: sharePercent1(ratio(value('cancelledAmount'), sales)) })

  return [
    { label: t('reports.kpi.sales'), value: money(sales), delta: delta(sales, before('sales'), 'sales'), vs: vs(t('reports.kpi.sub.sales'), 'sales') },
    { label: t('reports.kpi.tables'), value: count(tables), delta: delta(tables, before('tables'), 'tables'), vs: vs(t('reports.kpi.sub.tables'), 'tables') },
    {
      label: t('reports.kpi.avgPerTable'),
      value: money(perTable),
      delta: delta(perTable, average('tableSales', 'tables'), 'perTable'),
      vs: vs(plural('reports.kpi.sub.avgPerTable', tables, { tables: count(tables) }), 'tableSales'),
    },
    {
      label: t('reports.kpi.perGuest'),
      value: money(perGuest),
      delta: delta(perGuest, average('guestSales', 'guests'), 'perGuest'),
      vs: vs(plural('reports.kpi.sub.perGuest', guests, { guests: count(guests), perTable: decimal(ratio(guests, tables)) }), 'guestSales'),
    },
    { label: t('reports.kpi.cancelled'), value: money(value('cancelledAmount')), delta: delta(value('cancelledAmount'), before('cancelledAmount'), 'cancelledAmount'), vs: vs(cancelledSub, 'cancelledAmount') },
  ]
})
// The hint explains one card, and it is a line under the grid, so it says which.
const kpiNote = computed(() => `${t('reports.kpi.perGuest')}: ${t('reports.kpi.perGuestHint')}`)

const cancelSummary = computed(() => {
  const c = overview.value && overview.value.cancellations
  const total = num(c && c.totalCount)
  if (!(total > 0)) return ''
  return t('reports.cancellations.summary', {
    count: plural('reports.cancellations.count', total, { n: count(total) }),
    amount: money(overview.value.kpis && overview.value.kpis.cancelledAmount && overview.value.kpis.cancelledAmount.value),
  })
})

// A period with no order in it says so, and names the period. (Not for a period before the cutoff: that one is not empty,
// it is unpriced, and has its own sentence.)
const noOrders = computed(() => {
  const o = overview.value
  if (!o || !reportable.value) return false
  const k = o.kpis || {}
  return num(k.sales && k.sales.value) === 0 && num(k.tables && k.tables.value) === 0 && !(o.waiters || []).length && !(o.categories || []).length
})

// ---- the per-waiter view ----

const selectedName = computed(() => {
  const s = waiters.value && waiters.value.selected
  return s ? waiterName(s.name, s.id) : ''
})

// ---- the hour chart's one interaction ----

const hovered = ref(null)
// An hour is only meaningful against the figures it was read from: a new question, or a new answer, clears it.
watch([query, data], () => { hovered.value = null })

// ---- the header's choices ----

function onRange(range) {
  // One tick: the period and both dates move together, so the composable sees one change and asks once.
  period.value = 'custom'
  from.value = range.from
  to.value = range.to
}

const picking = ref(false)
const printers = ref([])
const printersLoading = ref(false)
const printersFailed = ref(false)
const printStatus = ref('')
let printToken = 0
let statusTimer = null

/** The selected menu's name for the ticket's header ('' for all menus: the ticket then says nothing about it). */
const ticketMenuName = computed(() => {
  const id = data.value && data.value.filters ? data.value.filters.menu ?? null : null
  const menu = id === null ? null : props.menus.find((m) => m.id === id)
  return menu ? menu.name : ''
})

/** Print goes to a thermal printer through the queue: open the picker, and fetch the active printers behind it. */
async function onPrint() {
  picking.value = true
  printersLoading.value = true
  printersFailed.value = false
  const token = ++printToken
  try {
    const list = ((await graphql(PRINTERS_QUERY)).printers || []).filter((p) => p.isActive !== false)
    if (token === printToken) printers.value = list
  } catch (e) {
    if (token === printToken) { printers.value = []; printersFailed.value = true }
  } finally {
    if (token === printToken) printersLoading.value = false
  }
}

function closePicker() {
  printToken++
  picking.value = false
}

async function onChoosePrinter(printer) {
  closePicker()
  const result = await printReport(printer, data.value, t, { menuName: ticketMenuName.value })
  printStatus.value = result.ok ? t('reports.printer.queued') : t('reports.printer.failed')
  clearTimeout(statusTimer)
  statusTimer = setTimeout(() => { printStatus.value = '' }, 6000)
}
</script>

<template>
  <PeriodBar
    :view="view"
    :period="period"
    :from="from"
    :to="to"
    :menus="menus"
    :menu-id="menuId"
    :period-text="periodText"
    :menu-text="menuText"
    @update:view="view = $event"
    @update:period="period = $event"
    @update:range="onRange"
    @update:menu-id="menuId = $event"
    @print="onPrint"
  />

  <div class="bo-page bo-rep-page" :aria-busy="loading ? 'true' : 'false'">
    <p v-if="truncatedNote" class="bo-rep-note" data-test="truncated">{{ truncatedNote }}</p>

    <div v-if="stale" class="bo-rep-banner" role="alert" data-test="stale">
      <span>{{ t('reports.failed') }}</span>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="retry" @click="reload">{{ t('reports.retry') }}</button>
    </div>
    <p v-else-if="loading" class="bo-rep-note bo-rep-note--pending" role="status" data-test="loading">{{ t('reports.loading') }}</p>

    <!-- What is drawn follows the PAYLOAD, not the tab: while a view switch is in flight the old view stays, dimmed. -->
    <div v-if="overview" class="bo-rep-body" :class="{ 'is-loading': loading }" data-test="overview">
      <BoEmpty v-if="!reportable" data-test="unreportable">{{ unreportable }}</BoEmpty>
      <template v-else>
        <BoEmpty v-if="noOrders" data-test="no-orders">{{ t('reports.empty.period', { period: shown.label }) }}</BoEmpty>
        <KpiRow :kpis="kpis" :note="kpiNote" />
        <HourChart
          :buckets="overview.hours"
          :note="hourNote"
          :hovered="hovered"
          :empty-label="t('reports.hours.empty')"
          @update:hovered="hovered = $event"
        />
        <div class="bo-rep-pair">
          <CategoryBars :rows="overview.categories" :title="t('reports.categories.title')" />
          <WaiterTable :rows="overview.waiters" @open="pickWaiter" />
        </div>
      </template>
      <div class="bo-rep-pair">
        <CancellationList
          v-if="reportable"
          :rows="overview.cancellations.rows"
          :reasons="overview.cancellations.reasons"
          :other-count="overview.cancellations.otherCount"
          :total-count="overview.cancellations.totalCount"
          :summary="cancelSummary"
        />
        <OpenTables :data="overview.openTables" />
      </div>
    </div>

    <div v-else-if="waiters" class="bo-rep-body" :class="{ 'is-loading': loading }" data-test="waiters">
      <template v-if="!reportable">
        <BoEmpty data-test="unreportable">{{ unreportable }}</BoEmpty>
        <OpenTables v-if="waiters.selected" :data="waiters.selected.openTables" :waiter-name="selectedName" />
      </template>
      <WaiterDetail
        v-else
        :list="waiters.list"
        :selected="waiters.selected"
        :period-text="periodText"
        :hour-note="hourNote"
        :hovered="hovered"
        @pick="pickWaiter"
        @update:hovered="hovered = $event"
      />
    </div>

    <BoEmpty v-else-if="!loading" data-test="nothing">{{ t('reports.failed') }}</BoEmpty>
  </div>

  <PrinterPicker
    v-if="picking"
    :printers="printers"
    :loading="printersLoading"
    :error="printersFailed"
    @choose="onChoosePrinter"
    @close="closePicker"
  />
  <p v-if="printStatus" class="bo-rep-note" role="status" data-test="print-status">{{ printStatus }}</p>

  <BoToast />
</template>
