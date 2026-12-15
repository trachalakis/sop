<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoModal, BoToast } from '../../components/index.js'
import { useOrders } from './useOrders.js'
import { emptyNote, moreLabel, shownNote } from './orders.js'
import DayBar from './DayBar.vue'
import KpiCards from './KpiCards.vue'
import MenuTabs from './MenuTabs.vue'
import OrdersTable from './OrdersTable.vue'
import OrderDrawer from './OrderDrawer.vue'

const props = defineProps({
  serverNow: String, date: String, today: String, minDate: String, menu: Number, menus: Array, kpis: Object, rows: Array, total: Number, limit: Number, offset: Number,
})
const o = useOrders(props)
const menus = computed(() => o.data.value.menus || [])

// The order waiting for the "delete for good?" answer: {id, no}.
const asking = ref(null)
const busy = ref(false)
const askDrawer = () => { asking.value = { id: Number(o.orderId.value), no: o.drawer.value ? o.drawer.value.no : `#${o.orderId.value}` } }
async function remove() {
  if (!asking.value || busy.value) return
  busy.value = true
  await o.remove(asking.value)
  busy.value = false
  asking.value = null
}
</script>

<template>
  <div class="ord-page">
    <header class="ord-head">
      <div class="ord-titlerow">
        <h1>{{ t('orders.title') }}</h1>
        <span v-if="o.status.value" role="status" class="ord-status-line" data-test="status-line">{{ o.status.value }}</span>
      </div>
      <DayBar :date="o.data.value.date" :today="o.data.value.today" :min="o.data.value.minDate || ''" @go="o.setDay" />
    </header>
    <div class="ord-body">
      <KpiCards :kpis="o.data.value.kpis" :is-today="o.isToday.value" />
      <div class="ord-card" :class="{ 'is-loading': o.loading.value }">
        <div class="ord-cardhead">
          <MenuTabs :menus="menus" :menu="o.menu.value" @menu="o.setMenu" />
          <span class="ord-shown" data-test="shown">{{ shownNote(o.rows.value.length, o.data.value.total) }}</span>
        </div>
        <p v-if="o.failed.value" class="ord-note" role="alert" data-test="failed">{{ t('orders.failed') }}
          <button type="button" class="bo-btn" @click="o.load()">{{ t('orders.retry') }}</button></p>
        <OrdersTable v-if="o.rows.value.length" :rows="o.rows.value" @open="o.openOrder" @delete="asking = $event" />
        <div v-else class="ord-empty" data-test="empty">
          <span class="ord-strong">{{ emptyNote(o.menu.value) }}</span>
        </div>
        <div v-if="o.hasMore.value" class="ord-more">
          <button type="button" class="bo-btn" data-test="more" :disabled="o.loading.value" @click="o.showMore()">
            {{ moreLabel(o.data.value.total, o.rows.value.length, o.data.value.limit || undefined) }}</button>
        </div>
      </div>
      <div class="ord-foot"><span>{{ t('orders.foot') }}</span><a href="/admin/reports">{{ t('orders.reportsLink') }}</a></div>
    </div>
    <OrderDrawer v-if="o.orderId.value" :order-id="o.orderId.value" :order="o.drawer.value" :loading="o.drawerLoading.value"
      @close="o.closeOrder" @reprint="o.reprint" @delete="askDrawer" />
    <BoModal :open="!!asking" :title="asking ? t('orders.delete.title', { no: asking.no }) : ''" @close="busy || (asking = null)">
      <p class="ord-confirm" data-test="confirm-text">{{ t('orders.delete.text') }}</p>
      <template #actions>
        <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" data-test="keep" @click="asking = null">{{ t('orders.delete.keep') }}</button>
        <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" data-test="confirm" @click="remove">{{ t('orders.delete.yes') }}</button>
      </template>
    </BoModal>
    <BoToast />
  </div>
</template>
