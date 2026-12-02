<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { rowView } from './orders.js'
const props = defineProps({ rows: { type: Array, required: true }, serverNow: { type: String, required: true } })
const emit = defineEmits(['open'])
const views = computed(() => props.rows.map((r) => ({ id: r.id, ...rowView(r, props.serverNow) })))
</script>

<template>
  <div class="ord-table">
    <div class="ord-thead ord-grid">
      <span>{{ t('orders.cols.order') }}</span>
      <span class="wcol">{{ t('orders.cols.waiter') }}</span>
      <span class="icol">{{ t('orders.cols.items') }}</span>
      <span class="ord-right">{{ t('orders.cols.total') }}</span>
      <span>{{ t('orders.cols.payment') }}</span>
      <span class="tcol">{{ t('orders.cols.time') }}</span>
    </div>
    <div v-for="v in views" :key="v.id" class="ord-row ord-grid" :class="{ 'is-tint': v.tint }" data-test="row">
      <button type="button" class="ord-open" data-test="open" @click="emit('open', v.id)">
        <span class="ord-no">{{ v.no }}</span>
        <span class="ord-where">{{ v.where }}</span>
        <span class="sm">{{ v.whenShort }}</span>
      </button>
      <span class="wcol ord-waiter">{{ v.waiter }}</span>
      <span class="icol">{{ v.items }}</span>
      <span class="ord-total" :class="{ 'is-muted': v.totalMuted }" data-test="total">{{ v.total }}</span>
      <span class="ord-status" :class="`is-${v.status.tone}`" data-test="status"><i />{{ v.status.text }}</span>
      <span class="tcol ord-time"><span>{{ v.time }}</span><span class="ord-day">{{ v.dayLabel }}</span></span>
    </div>
  </div>
</template>
