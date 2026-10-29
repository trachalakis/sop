<script setup>
import { computed } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { count, elapsedText, money, waiterName as nameOf } from './reports.js'

// The live panel: the tables with an order open RIGHT NOW. `data` is the API's `{count, total, guests, rows}`, each row
// `{id, table, waiter, guests, minutes, total}`, oldest first, and this component formats it.
//  - It ignores the period and the menu filter altogether, so it answers even for a period before the format cutoff.
//  - `id` is the ORDER's id, which is the key: two open orders can share a table, so nothing else is stable. It is not
//    a waiter's id, so it is never handed to waiterName(): a row whose waiter was deleted says so, without a #number.
//  - `minutes` can run to months (an order left open since May is 230.000), so it reads as days through elapsedText().
//  - `guests` is a HEAD COUNT of whoever is sitting there. The overview's guests follow the covers rule (tables that
//    ate), so they are a different measure and the panel says so rather than leave the two to be compared.
//  - `table` and `waiter` can both be null.
//  - The tiles are the API's figures (`count`, `total`, `guests`) and are NEVER recomputed from `rows`: the list is the thing
//    most likely to be capped one day, and a tile derived from it would then disagree with the API without a word.
//    The first tile counts ORDERS (two open orders can share a table) and its label says so, so its value is a bare number.
// `waiterName` is set when the panel is one waiter's (the per-waiter view): it says whose, beside "live".
const props = defineProps({
  data: { type: Object, required: true },
  waiterName: { type: String, default: '' },
})

// The title already says "now", so the whole restaurant's panel has nothing to add; one waiter's says whose.
const live = computed(() => (props.waiterName ? t('reports.openTables.only', { name: props.waiterName }) : ''))

const tiles = computed(() => [
  { key: 'open', label: t('reports.openTables.open'), value: count(props.data.count) },
  { key: 'total', label: t('reports.openTables.onTables'), value: money(props.data.total) },
  { key: 'guests', label: t('reports.openTables.guests'), value: count(props.data.guests) },
])

const lines = computed(() =>
  props.data.rows.map((r) => ({
    id: r.id,
    table: r.table === null || r.table === undefined ? t('reports.openTables.noTable') : r.table,
    sub: plural('reports.openTables.sub', r.guests, { guests: count(r.guests), waiter: nameOf(r.waiter), elapsed: elapsedText(r.minutes) }),
    total: money(r.total),
  })),
)
</script>

<template>
  <section class="bo-rep-panel bo-rep-open" :aria-label="t('reports.openTables.title')">
    <div class="bo-rep-panel__head">
      <h2 class="bo-rep-panel__title">{{ t('reports.openTables.title') }}</h2>
      <span v-if="live" class="bo-rep-panel__note" data-test="live">{{ live }}</span>
    </div>

    <BoEmpty v-if="!lines.length" data-test="empty">{{ t('reports.openTables.empty') }}</BoEmpty>

    <template v-else>
      <div class="bo-rep-open__tiles">
        <div v-for="tile in tiles" :key="tile.key" class="bo-rep-open__tile" data-test="tile">
          <span class="bo-rep-open__label" data-test="tile-label">{{ tile.label }}</span>
          <span class="bo-rep-open__value" data-test="tile-value">{{ tile.value }}</span>
        </div>
      </div>
      <p class="bo-rep-open__note" data-test="guests-note">{{ t('reports.openTables.guestsNote') }}</p>

      <div class="bo-rep-open__list">
        <div v-for="line in lines" :key="line.id" class="bo-rep-open__row" data-test="row">
          <span class="bo-rep-open__table" data-test="table">{{ line.table }}</span>
          <span class="bo-rep-open__sub" data-test="sub">{{ line.sub }}</span>
          <span class="bo-rep-open__total" data-test="total">{{ line.total }}</span>
        </div>
      </div>
    </template>
  </section>
</template>
