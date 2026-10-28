<script setup>
import { computed } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { count, money, waiterName } from './reports.js'

// Items cancelled after they were sent to the kitchen. Everything arrives RAW from the API and is formatted here:
//  - `rows` are `{time, item, table, waiter, reason, amount}`, newest first. They carry NO id, so a deleted waiter can
//    say no more than "a waiter who was deleted": there is no #id to print, and none is invented. `waiter` is a name,
//    `''` (whoever keyed it was deleted) or `null` (nobody keyed it), and waiterName() keeps those two apart.
//  - `reasons` are the folded top six, `{reason, count}`, and `otherCount` is everything folded away behind them. The
//    folding (accent- and case-insensitive) is done by the server and a chip prints the label it was sent; a ROW keeps
//    its own verbatim reason. An empty reason is a group like any other.
//  - The API caps the list at 200 rows and `totalCount` is how many there really are (3.001 over the whole era). A list
//    that looks complete and is not is the one thing this panel may not be, so when `totalCount` is more than what is
//    shown, a visible line says "200 of 3.001".
//  - `summary` is the line beside the title ("N items · €X"): the page composes it, because the same panel is the whole
//    restaurant's and one waiter's.
const props = defineProps({
  rows: { type: Array, required: true },
  reasons: { type: Array, required: true },
  otherCount: { type: Number, default: 0 },
  totalCount: { type: Number, required: true },
  summary: { type: String, default: '' },
})

// A reason of only whitespace is no reason: it would print as a blank cell. (null is the same, and never prints "null".)
const reasonLabel = (reason) => (reason === null || reason === undefined || String(reason).trim() === '' ? t('reports.cancellations.noReason') : reason)

const chips = computed(() => {
  const list = props.reasons.map((r, i) => ({ key: i, label: reasonLabel(r.reason), n: count(r.count) }))
  if (props.otherCount > 0) list.push({ key: 'other', label: t('reports.cancellations.other'), n: count(props.otherCount) })
  return list
})

// The API writes each time in the restaurant's own zone (an ISO string with its offset), so the clock and the date are
// read off the text. Going through a Date would show them in the BROWSER's zone, and move a 00:35 to the day before.
const STAMP = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/
const stamp = (iso) => {
  const m = STAMP.exec(iso || '')
  return m ? { time: `${m[4]}:${m[5]}`, date: `${m[3]}/${m[2]}` } : { time: '', date: '' }
}

const lines = computed(() =>
  props.rows.map((r) => ({
    ...stamp(r.time),
    item: r.item === null || r.item === undefined ? t('reports.cancellations.noItem') : r.item,
    sub: [
      r.table === null || r.table === undefined ? t('reports.cancellations.noTable') : r.table,
      waiterName(r.waiter),
      reasonLabel(r.reason),
    ].join(' · '),
    amount: money(r.amount),
  })),
)

const capped = computed(() => props.totalCount > props.rows.length)
</script>

<template>
  <section class="bo-rep-panel bo-rep-cancels" :aria-label="t('reports.cancellations.title')">
    <div class="bo-rep-panel__head">
      <h2 class="bo-rep-panel__title">{{ t('reports.cancellations.title') }}</h2>
      <span v-if="summary" class="bo-rep-panel__note" data-test="summary">{{ summary }}</span>
    </div>

    <BoEmpty v-if="!rows.length" data-test="empty">{{ t('reports.cancellations.empty') }}</BoEmpty>

    <template v-else>
      <div v-if="chips.length" class="bo-rep-cancels__chips">
        <span v-for="chip in chips" :key="chip.key" class="bo-rep-cancels__chip" data-test="chip" :title="`${chip.label} · ${chip.n}`">
          <!-- A reason is free text and can be long: the label is what gives way, the count never does. -->
          <span class="bo-rep-cancels__chip-label">{{ chip.label }}</span><span class="bo-rep-cancels__chip-count">{{ ' · ' + chip.n }}</span>
        </span>
      </div>

      <!-- Up to 200 rows: the list scrolls inside the card, so it is a focusable region and the keyboard can reach the rest. -->
      <div class="bo-rep-cancels__list" role="region" tabindex="0" :aria-label="t('reports.cancellations.list')">
        <div v-for="(line, i) in lines" :key="i" class="bo-rep-cancels__row" data-test="row">
          <span class="bo-rep-cancels__when">
            <span data-test="time">{{ line.time }}</span>
            <span class="bo-rep-cancels__date" data-test="date">{{ line.date }}</span>
          </span>
          <span class="bo-rep-cancels__what">
            <span class="bo-rep-cancels__item" data-test="item">{{ line.item }}</span>
            <span class="bo-rep-cancels__sub" data-test="sub">{{ line.sub }}</span>
          </span>
          <span class="bo-rep-cancels__amount" data-test="amount">{{ line.amount }}</span>
        </div>
      </div>

      <p v-if="capped" class="bo-rep-cancels__capped" data-test="capped">{{ t('reports.cancellations.capped', { shown: count(rows.length), total: count(totalCount) }) }}</p>
    </template>
  </section>
</template>
