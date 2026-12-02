<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoToast } from '../../components/index.js'
import { useOrders } from './useOrders.js'
import { rangeLine, emptyNote, moreLabel, shownNote } from './orders.js'
import PeriodBar from './PeriodBar.vue'
import KpiCards from './KpiCards.vue'
import KindTabs from './KindTabs.vue'
import OrdersTable from './OrdersTable.vue'
import OrderDrawer from './OrderDrawer.vue'

const props = defineProps({
  serverNow: String, period: Object, kinds: Array, kpis: Object, rows: Array, total: Number, limit: Number, offset: Number,
})
const o = useOrders(props)
const period = computed(() => o.data.value.period)
const reportable = computed(() => period.value && period.value.reportable !== false)
const kinds = computed(() => o.data.value.kinds || [])
</script>

<template>
  <div class="ord-page">
    <header class="ord-head">
      <div class="ord-titlerow">
        <h1>{{ t('orders.title') }}</h1>
        <span class="ord-range">{{ rangeLine(period) }}</span>
        <span v-if="o.status.value" role="status" class="ord-status-line" data-test="status-line">{{ o.status.value }}</span>
      </div>
      <PeriodBar :period="period" :preset="o.preset.value" @preset="o.setPreset" @from="o.setFrom" @to="o.setTo" />
    </header>
    <div class="ord-body">
      <p v-if="!reportable" class="ord-note" data-test="unreportable">{{ t('orders.unreportable') }}</p>
      <template v-else>
        <KpiCards :kpis="o.data.value.kpis" :period="period" />
        <div class="ord-card">
          <div class="ord-cardhead">
            <KindTabs :kinds="kinds" :kind="o.kind.value" @kind="o.setKind" />
            <span class="ord-shown" data-test="shown">{{ shownNote(o.rows.value.length, o.data.value.total) }}</span>
          </div>
          <p v-if="o.failed.value" class="ord-note" role="alert" data-test="failed">{{ t('orders.failed') }}
            <button type="button" class="bo-btn" @click="o.load()">{{ t('orders.retry') }}</button></p>
          <OrdersTable v-if="o.rows.value.length" :rows="o.rows.value" :server-now="o.data.value.serverNow" @open="o.openOrder" />
          <div v-else class="ord-empty" data-test="empty">
            <span class="ord-strong">{{ emptyNote(o.kind.value) }}</span>
          </div>
          <div v-if="o.hasMore.value" class="ord-more">
            <button type="button" class="bo-btn" data-test="more" :disabled="o.loading.value" @click="o.showMore()">
              {{ moreLabel(o.data.value.total, o.rows.value.length, o.data.value.limit || undefined) }}</button>
          </div>
        </div>
      </template>
      <div class="ord-foot"><span>{{ t('orders.foot') }}</span><a href="/admin/reports">{{ t('orders.reportsLink') }}</a></div>
    </div>
    <OrderDrawer v-if="o.orderId.value" :order-id="o.orderId.value" :order="o.drawer.value" :loading="o.drawerLoading.value"
      @close="o.closeOrder" @reprint="o.reprint" />
    <BoToast />
  </div>
</template>
