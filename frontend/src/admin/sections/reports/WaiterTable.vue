<script setup>
import { BoEmpty } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { count, money, money0, waiterName } from './reports.js'

// The overview's waiter table. Rows are the API's own, `{id, name, tables, guests, sales, perTable, perGuest,
// cancelledCount}`, biggest first, and this component formats them. Clicking a row is a SELECTION and not a drill-down
// (§2.2): it says which waiter was picked (`open(id)`, once) and the page decides what that does. The list stays.
//
// Here the id IS in the payload, so a waiter whose `users` row is gone (`name: ''`) prints as #id. `cancelledCount` is a
// count of cancellation rows, never money. The header's own button opens the per-waiter view without choosing anyone,
// `open(null)`: the API then answers the list and the top waiter.
defineProps({ rows: { type: Array, required: true } })
const emit = defineEmits(['open'])

const columns = ['waiter', 'tables', 'sales', 'perTable', 'perGuest', 'cancelled']
</script>

<template>
  <section class="bo-rep-panel bo-rep-waiters" :aria-label="t('reports.waiters.title')">
    <div class="bo-rep-panel__head">
      <h2 class="bo-rep-panel__title">{{ t('reports.waiters.title') }}</h2>
      <button type="button" class="bo-rep-waiters__all" data-test="all" @click="emit('open', null)">{{ t('reports.waiters.open') }}</button>
    </div>

    <BoEmpty v-if="!rows.length" data-test="empty">{{ t('reports.waiters.empty') }}</BoEmpty>

    <div v-else class="bo-rep-waiters__table">
      <!-- Six columns need more than a phone's card is wide: the table scrolls sideways inside it (components.css). -->
      <!-- A real table to a screen reader (roles, because the grid is CSS). A row cannot BE a button and also hold cells, so
           the waiter's name is the button and it is stretched over the whole row (components.css): the tap target is
           still the row, and the row is still six cells. -->
      <div class="bo-rep-waiters__inner" role="table" :aria-label="t('reports.waiters.table')">
        <div class="bo-rep-waiters__grid bo-rep-waiters__header" role="row">
          <span v-for="column in columns" :key="column" role="columnheader" data-test="column" :class="{ 'bo-rep-waiters__num': column !== 'waiter' }">{{ t(`reports.waiters.columns.${column}`) }}</span>
        </div>
        <div v-for="row in rows" :key="row.id" class="bo-rep-waiters__grid bo-rep-waiters__row" role="row" data-test="row">
          <span class="bo-rep-waiters__name" role="cell" data-test="name">
            <button
              type="button"
              class="bo-rep-waiters__open"
              data-test="open"
              :aria-label="t('reports.waiters.openAria', { name: waiterName(row.name, row.id) })"
              @click="emit('open', row.id)"
            >{{ waiterName(row.name, row.id) }}</button>
          </span>
          <span class="bo-rep-waiters__num" role="cell" data-test="tables">{{ count(row.tables) }}</span>
          <span class="bo-rep-waiters__num bo-rep-waiters__sales" role="cell" data-test="sales">{{ money0(row.sales) }}</span>
          <span class="bo-rep-waiters__num" role="cell" data-test="perTable">{{ money(row.perTable) }}</span>
          <span class="bo-rep-waiters__num" role="cell" data-test="perGuest">{{ money(row.perGuest) }}</span>
          <span class="bo-rep-waiters__num" role="cell" data-test="cancelled">{{ plural('reports.cancellations.count', row.cancelledCount, { n: count(row.cancelledCount) }) }}</span>
        </div>
      </div>
    </div>
  </section>
</template>
