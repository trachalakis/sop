<script setup>
import { computed } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { money } from './reports.js'

// The VAT in the period's sales, by rate. `data` arrives RAW from the API (`overview.vat`):
// `{rows: [{id|null, name, rate, gross, net, vat}], totals: {gross, net, vat}, unrated: {gross, items}}`. Every figure is
// the server's — menu prices include VAT, so `gross` is what was sold and `net` / `vat` are split out of it per rate;
// nothing is recomputed here. Sales of items that name no rate are not in the table (there is no VAT to compute for
// them): they are said in a line under it, with the way to fix it.
const props = defineProps({ data: { type: Object, required: true } })

const rateText = (rate) => `${String(Number(rate)).replace('.', ',')}%`
// A row is a rate AT a percentage (a rate re-priced inside the period is two rows), and a rate since deleted has no
// id and no name left, only its percentage: so the key is the pair, and the name may be empty.
const rows = computed(() => (props.data.rows || []).map((r) => ({
  key: `${r.id ?? 'gone'}:${r.rate}`, name: r.name || '', rate: rateText(r.rate), gross: money(r.gross), net: money(r.net), vat: money(r.vat),
})))
const totals = computed(() => {
  const s = props.data.totals || {}
  return { gross: money(s.gross), net: money(s.net), vat: money(s.vat) }
})
const unrated = computed(() => props.data.unrated || { gross: 0, items: 0 })
const unratedText = computed(() => (unrated.value.items > 0
  ? plural('reports.vat.unrated', unrated.value.items, { amount: money(unrated.value.gross) })
  : ''))
</script>

<template>
  <section class="bo-rep-panel bo-vat" :aria-label="t('reports.vat.title')" data-test="vat">
    <div class="bo-rep-panel__head">
      <h2 class="bo-rep-panel__title">{{ t('reports.vat.title') }}</h2>
      <span class="bo-rep-panel__note" data-test="vat-note">{{ t('reports.vat.note') }}</span>
    </div>

    <BoEmpty v-if="!rows.length" data-test="vat-empty">{{ t('reports.vat.empty') }}</BoEmpty>

    <div v-else class="bo-vat__table">
      <div class="bo-vat__inner" role="table" :aria-label="t('reports.vat.table')">
        <div class="bo-vat__grid bo-vat__header" role="row">
          <span role="columnheader">{{ t('reports.vat.columns.rate') }}</span>
          <span class="bo-vat__num" role="columnheader">{{ t('reports.vat.columns.gross') }}</span>
          <span class="bo-vat__num" role="columnheader">{{ t('reports.vat.columns.net') }}</span>
          <span class="bo-vat__num" role="columnheader">{{ t('reports.vat.columns.vat') }}</span>
        </div>
        <div v-for="row in rows" :key="row.key" class="bo-vat__grid bo-vat__row" role="row" data-test="vat-row">
          <span role="cell" data-test="vat-name">{{ row.name }} <span class="bo-vat__rate" data-test="vat-rate">{{ row.rate }}</span></span>
          <span class="bo-vat__num" role="cell" data-test="vat-gross">{{ row.gross }}</span>
          <span class="bo-vat__num" role="cell" data-test="vat-net">{{ row.net }}</span>
          <span class="bo-vat__num bo-vat__amount" role="cell" data-test="vat-amount">{{ row.vat }}</span>
        </div>
        <div class="bo-vat__grid bo-vat__total" role="row" data-test="vat-total">
          <span role="cell">{{ t('reports.vat.total') }}</span>
          <span class="bo-vat__num" role="cell" data-test="vat-total-gross">{{ totals.gross }}</span>
          <span class="bo-vat__num" role="cell" data-test="vat-total-net">{{ totals.net }}</span>
          <span class="bo-vat__num bo-vat__amount" role="cell" data-test="vat-total-amount">{{ totals.vat }}</span>
        </div>
      </div>
    </div>

    <p v-if="unratedText" class="bo-vat__unrated" role="status" data-test="vat-unrated">
      <span>{{ unratedText }}</span>
      <a href="/admin/menus" data-test="vat-menus">{{ t('reports.vat.setRates') }}</a>
    </p>
  </section>
</template>
