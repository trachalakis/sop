<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { count, duration, money0, percent } from './dashboard.js'

/**
 * Staff today: who is on shift now, the trading day's worked time and wage, and the wage as a share of sales. Hours
 * arrive as minutes; the share is a ratio (0.21 = 21%). All of it the payload's.
 */
const props = defineProps({ staff: { type: Object, required: true } })
const share = computed(() => t('dashboard.staff.share', { share: percent(props.staff.wageShareOfSales) }))
</script>

<template>
  <section class="bo-db-card bo-db-staff" :aria-label="t('dashboard.staff.title')">
    <div class="bo-db-card__head">
      <h2 class="bo-db-card__title">{{ t('dashboard.staff.title') }}</h2>
      <a class="bo-db-card__aside bo-db-link" href="/admin/attendance" data-test="attendance">{{ t('dashboard.staff.link') }}</a>
    </div>
    <div class="bo-db-stats">
      <span class="bo-db-stat"><span class="bo-db-stat__value" data-test="on-now">{{ count(staff.onNow) }}</span><span class="bo-db-stat__label">{{ t('dashboard.staff.onNow') }}</span></span>
      <span class="bo-db-stat"><span class="bo-db-stat__value" data-test="hours">{{ duration(staff.hoursToday) }}</span><span class="bo-db-stat__label">{{ t('dashboard.staff.hours') }}</span></span>
      <span class="bo-db-stat"><span class="bo-db-stat__value" data-test="wage">{{ money0(staff.wageToday) }}</span><span class="bo-db-stat__label" data-test="share">{{ share }}</span></span>
    </div>
    <p v-if="!staff.names.length" class="bo-db-empty bo-db-empty--left" data-test="empty">{{ t('dashboard.staff.empty') }}</p>
    <div v-else class="bo-db-people">
      <span v-for="(name, i) in staff.names" :key="i" class="bo-db-person" data-test="person"><span class="bo-db-person__dot"></span>{{ name }}</span>
    </div>
  </section>
</template>
