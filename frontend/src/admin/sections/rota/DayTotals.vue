<script setup>
import { t } from '../../lib/i18n.js'
import { duration, money } from '../timesheets/timesheets.js'

/** The day's figures under the grid, straight from the payload's `totals` (the server's union maths, not ours). */
defineProps({ totals: { type: Object, required: true } })
</script>

<template>
  <div class="bo-rota-totals" data-test="totals">
    <div class="bo-rota-total" data-test="scheduled">
      <span class="bo-rota-total__label">{{ t('rota.totals.scheduled') }}</span>
      <span class="bo-rota-total__value">{{ duration(totals.scheduledMinutes) }}</span>
    </div>
    <div class="bo-rota-total" data-test="wage">
      <span class="bo-rota-total__label">{{ t('rota.totals.wage') }}</span>
      <span class="bo-rota-total__value">{{ money(totals.wage) }}</span>
    </div>
    <div class="bo-rota-total" :class="{ 'is-warn': totals.openCount > 0 }" data-test="open">
      <span class="bo-rota-total__label">{{ t('rota.totals.open') }}</span>
      <span class="bo-rota-total__value">{{ totals.openCount }}</span>
    </div>
    <div v-if="totals.doubledMinutes > 0" class="bo-rota-total" data-test="doubled">
      <span class="bo-rota-total__label">{{ t('rota.totals.doubled') }}</span>
      <span class="bo-rota-total__value">{{ duration(totals.doubledMinutes) }}</span>
    </div>
    <a class="bo-rota-totals__link" href="/admin/timesheets">{{ t('rota.totals.link') }}</a>
  </div>
</template>
