<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoToast } from '../../components/index.js'
import { useShoppingLists } from './useShoppingLists.js'
import { costText, itemCount, itemsText, money } from './shoppingLists.js'
import DayBar from './DayBar.vue'

// One day's shopping list (today by default), read-only; the header's day bar is the Orders / Reservations one.
const props = defineProps({ serverNow: String, date: String, dateLabel: String, today: String, minDate: String, maxDate: String, list: Object })
const s = useShoppingLists(props)
const list = computed(() => s.data.value.list)
</script>

<template>
  <div class="sl-page">
    <header class="sl-head">
      <div class="sl-titlerow">
        <h1>{{ t('shoppingLists.title') }}</h1>
        <p class="sl-lede">{{ t('shoppingLists.lede') }}</p>
      </div>
      <DayBar :date="s.data.value.date" :min="s.data.value.minDate || ''" :max="s.data.value.maxDate || ''" @go="s.setDay" />
    </header>
    <div class="sl-body">
      <div class="sl-card" :class="{ 'is-loading': s.loading.value }">
        <p v-if="s.failed.value" class="sl-note" role="alert" data-test="failed">{{ t('shoppingLists.failed') }}</p>
        <div v-if="!list" class="sl-empty" data-test="empty">{{ t(s.isToday.value ? 'shoppingLists.emptyToday' : 'shoppingLists.emptyDay') }}</div>
        <template v-else>
          <div class="sl-cardhead">
            <span class="sl-count" data-test="count">{{ itemsText(itemCount(list)) }}</span>
            <span class="sl-shown" data-test="cost">{{ costText(list.total, list.hasUnknown) }}</span>
          </div>
          <div class="sl-detail">
            <p v-if="list.notes" class="sl-notes" data-test="notes">{{ list.notes }}</p>
            <p v-if="!list.groups.length" class="sl-note" data-test="list-empty">{{ t('shoppingLists.drawer.empty') }}</p>
            <section v-for="g in list.groups" :key="g.supplierId ?? 'none'" class="sl-group" data-test="group">
              <div class="sl-grouphead">
                <span class="sl-h">{{ g.supplierName }}</span>
                <span class="sl-subtotal" data-test="subtotal">{{ money(g.subtotal) }}</span>
              </div>
              <div class="sl-lines">
                <div v-for="(l, i) in g.items" :key="i" class="sl-line" data-test="line">
                  <span class="sl-qty">{{ l.quantity }} {{ l.unit }}</span>
                  <span class="sl-name"><span>{{ l.name }}</span><span v-if="l.note" class="sl-linenote">{{ l.note }}</span></span>
                  <span class="sl-unitcost" data-test="unitcost">{{ money(l.unitCost) }}</span>
                  <span class="sl-right" data-test="linetotal">{{ money(l.lineTotal) }}</span>
                </div>
              </div>
            </section>
            <div v-if="list.groups.length" class="sl-total" data-test="total">
              <span>{{ t('shoppingLists.drawer.total') }}</span>
              <span class="sl-right">{{ money(list.total) }}</span>
            </div>
            <p v-if="list.hasUnknown" class="sl-unknown" data-test="unknown-hint">{{ t('shoppingLists.drawer.unknownHint') }}</p>
          </div>
        </template>
      </div>
    </div>
    <BoToast />
  </div>
</template>
