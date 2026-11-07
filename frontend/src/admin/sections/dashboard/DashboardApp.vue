<script setup>
import { BoHeader } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import KpiTiles from './KpiTiles.vue'
import RightNow from './RightNow.vue'
import SalesByHour from './SalesByHour.vue'
import StaffToday from './StaffToday.vue'
import TopItems from './TopItems.vue'
import { useDashboard } from './useDashboard.js'

/**
 * The back office's front door: the current trading day at a glance. The props ARE the `GET /admin/api/dashboard`
 * payload the page was rendered with; `useDashboard` owns the live poll. Everything drawn is read off the payload, the
 * date line included, so a manager's phone with a wrong clock or another timezone shows the same page. Read-only: the
 * only things that act are links out to the screens that handle each thing.
 */
const props = defineProps({
  serverNow: { type: String, default: null },
  dateLine: { type: String, default: '' },
  kpis: { type: Object, required: true },
  chart: { type: Object, required: true },
  topItems: { type: Array, default: () => [] },
  rightNow: { type: Object, required: true },
  staff: { type: Object, required: true },
})

const { data: page, stale } = useDashboard(props)
</script>

<template>
  <BoHeader :title="t('dashboard.title')" :summary="page.dateLine" />

  <div class="bo-db-body">
    <div v-if="stale" class="bo-db-notice" role="status" data-test="stale">{{ t('dashboard.stale') }}</div>

    <KpiTiles :kpis="page.kpis" />

    <div class="bo-db-cols">
      <div class="bo-db-col">
        <SalesByHour :chart="page.chart" />
        <TopItems :items="page.topItems || []" />
      </div>
      <div class="bo-db-col">
        <RightNow :right-now="page.rightNow" />
        <StaffToday :staff="page.staff" />
      </div>
    </div>
  </div>
</template>
