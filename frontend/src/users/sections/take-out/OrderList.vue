<script setup>
import { t } from '../../lib/i18n.js'
import OrderCard from './OrderCard.vue'

// The list under the header: one OrderCard per open take-away order, or the empty line. A single column on the phone,
// an auto-fill grid on the tablet (take-out.css, keyed off the app's data-layout).
defineProps({
  orders: { type: Array, required: true },
  serverNow: { type: String, required: true },
  busy: { type: Boolean, default: false },
})
defineEmits(['pay', 'more'])
</script>

<template>
  <div class="to-list" data-testid="order-list">
    <span v-if="orders.length" class="to-section-label" data-testid="list-label">{{ t('takeout.list.label') }}</span>
    <div v-if="!orders.length" class="to-empty" data-testid="list-empty">{{ t('takeout.list.empty') }}</div>
    <div v-else class="to-grid">
      <OrderCard v-for="o in orders" :key="o.id" :order="o" :server-now="serverNow" :busy="busy" @pay="$emit('pay', $event)" @more="$emit('more', $event)" />
    </div>
  </div>
</template>
