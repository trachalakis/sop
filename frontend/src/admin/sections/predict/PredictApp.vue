<script setup>
import { computed, ref } from 'vue'
import { BoToast } from '../../components/index.js'
import PrinterPicker from '../../components/PrinterPicker.vue'
import { graphql, PRINTERS_QUERY } from '../../lib/billPrinter.js'
import { t, plural } from '../../lib/i18n.js'
import { usePredict } from './usePredict.js'
import { printable } from './predict.js'
import { printForecast } from './forecastTicket.js'
import WeekStrip from './WeekStrip.vue'
import DayDetail from './DayDetail.vue'
import AccuracyPanel from './AccuracyPanel.vue'

/**
 * The Forecast page. `usePredict` owns the payload, `?date=` and the two exclusion writes; the components draw. What
 * is decided here: the stale notice, the exclusion refusal shown inline, and print (picker over the ACTIVE UTILITY
 * printers, compose in the browser, queue; reports "queued", never throws).
 */
const props = defineProps({
  serverNow: String, today: String, date: String, dateLabel: String, isPast: Boolean, staleDays: Number,
  week: Array, prevWeek: String, nextWeek: String, day: Object, accuracy: Object, excluded: Array,
})
const p = usePredict(props)
const d = computed(() => p.data.value)
const stale = computed(() => typeof d.value.staleDays === 'number' && d.value.staleDays > 14)
const canPrint = computed(() => printable(d.value))

// ---- exclusion ----
const writeError = ref('')
async function onExclude(note) {
  writeError.value = ''
  const r = await p.exclude(note)
  if (!r.ok) writeError.value = r.message
}
async function onInclude() {
  writeError.value = ''
  const r = await p.include()
  if (!r.ok) writeError.value = r.message
}
function go(date) {
  writeError.value = ''
  return p.go(date)
}

// ---- print ----
const picking = ref(false)
const printers = ref([])
const printersLoading = ref(false)
const printersFailed = ref(false)
const printStatus = ref('')
let printToken = 0

async function openPicker() {
  picking.value = true
  printersLoading.value = true
  printersFailed.value = false
  printStatus.value = ''
  const token = ++printToken
  try {
    const list = ((await graphql(PRINTERS_QUERY)).printers || []).filter((x) => x.isActive && x.isUtilityPrinter)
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
  const result = await printForecast(printer, d.value)
  printStatus.value = result.ok ? t('predict.printer.queued') : t('predict.printer.failed')
}
</script>

<template>
  <div class="pr-page">
    <header class="pr-head">
      <div class="pr-titlerow">
        <h1>{{ t('predict.title') }}</h1>
        <span class="pr-datelabel" data-test="date-label">{{ d.dateLabel }}</span>
        <span v-if="printStatus" role="status" class="pr-status-line" data-test="print-status">{{ printStatus }}</span>
        <button type="button" class="bo-btn bo-btn--outline pr-print" data-test="print" :disabled="!canPrint" @click="openPicker">{{ t('predict.print') }}</button>
      </div>
      <p class="pr-lede">{{ t('predict.lede') }}</p>
      <WeekStrip :week="d.week || []" :date="d.date" :today="d.today" :prev-week="d.prevWeek" :next-week="d.nextWeek" @go="go" />
    </header>
    <div class="pr-body" :class="{ 'is-loading': p.loading.value }">
      <p v-if="stale" class="pr-notice" role="note" data-test="stale">{{ plural('predict.stale', d.staleDays) }}</p>
      <div class="pr-columns">
        <DayDetail
          v-if="d.day"
          :day="d.day"
          :is-past="Boolean(d.isPast)"
          :excluded="p.isExcluded.value"
          :excluded-note="p.excludedRow.value ? p.excludedRow.value.note : null"
          :busy="p.busy.value"
          :error="writeError"
          @exclude="onExclude"
          @include="onInclude"
        />
        <aside class="pr-side">
          <AccuracyPanel :accuracy="d.accuracy" />
          <section v-if="d.excluded && d.excluded.length" class="pr-card" data-test="excluded-list">
            <h2 class="pr-card__title">{{ t('predict.excludedList.title') }}</h2>
            <ul class="pr-based">
              <li v-for="e in d.excluded" :key="e.day">
                <button type="button" class="pr-link" data-test="excluded-day" @click="go(e.day)">{{ e.label }}</button>
                <span v-if="e.note" class="pr-note">{{ e.note }}</span>
              </li>
            </ul>
          </section>
        </aside>
      </div>
    </div>
    <PrinterPicker
      v-if="picking"
      :printers="printers"
      :loading="printersLoading"
      :error="printersFailed"
      :hint="t('predict.printer.hint')"
      @choose="onChoosePrinter"
      @close="closePicker"
    />
    <BoToast />
  </div>
</template>
