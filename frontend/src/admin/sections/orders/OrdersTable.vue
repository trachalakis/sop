<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { BoIcon } from '../../components/index.js'
import { rowView } from './orders.js'
const props = defineProps({ rows: { type: Array, required: true } })
const emit = defineEmits(['open', 'delete'])
const views = computed(() => props.rows.map((r) => ({ id: r.id, ...rowView(r) })))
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
      <span></span>
    </div>
    <div v-for="v in views" :key="v.id" class="ord-row ord-grid" :class="{ 'is-tint': v.tint }" data-test="row">
      <button type="button" class="ord-open" data-test="open" @click="emit('open', v.id)">
        <span class="ord-no">{{ v.no }}</span>
        <span class="ord-where">{{ v.where }}</span>
        <span class="sm">{{ v.time }}<template v-if="v.nextDay"> +1</template></span>
      </button>
      <span class="wcol ord-waiter">{{ v.waiter }}</span>
      <span class="icol">{{ v.items }}</span>
      <span class="ord-total" :class="{ 'is-muted': v.totalMuted }" data-test="total">{{ v.total }}</span>
      <span class="ord-status" :class="`is-${v.status.tone}`" data-test="status"><i />{{ v.status.text }}</span>
      <span class="tcol ord-time" data-test="time">{{ v.time }}<small v-if="v.nextDay" class="ord-next">+1</small></span>
      <span class="ord-act">
        <button type="button" class="bo-btn bo-btn--danger-outline bo-btn--sm bo-btn--icon" data-test="delete" :aria-label="t('orders.delete.aria', { no: v.no })" :title="t('orders.delete.button')" @click="emit('delete', { id: v.id, no: v.no })"><BoIcon name="trash" :size="15" /></button>
      </span>
    </div>
  </div>
</template>
