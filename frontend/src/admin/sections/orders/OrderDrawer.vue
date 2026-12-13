<script setup>
import { computed } from 'vue'
import { BoDrawer, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { statusPill, eur, timeOf } from './orders.js'

const props = defineProps({
  orderId: { type: String, required: true },
  order: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'reprint', 'delete'])
const pill = computed(() => (props.order ? statusPill(props.order.status) : null))
const money = (v) => (typeof v === 'number' ? eur(v) : v)
</script>

<template>
  <BoDrawer :open="true" :title="order ? order.no : `#${orderId}`" :kicker="order ? order.where : ''" @close="emit('close')">
    <p v-if="!order && loading" class="ord-note" data-test="drawer-loading">{{ t('orders.drawer.loading') }}</p>
    <p v-else-if="!order" class="ord-note" role="alert" data-test="drawer-error">{{ t('orders.drawer.error') }}</p>
    <template v-else>
      <div class="ord-details" data-test="details">
        <span>{{ t('orders.drawer.payment') }}</span>
        <span class="ord-status" :class="`is-${pill.tone}`"><i />{{ pill.text }}</span>
        <span>{{ t('orders.drawer.waiter') }}</span><span class="ord-strong">{{ order.waiter }}</span>
        <span>{{ t('orders.drawer.opened') }}</span><span>{{ timeOf(order.opened) }}</span>
        <span>{{ t('orders.drawer.closed') }}</span><span>{{ order.closed }}</span>
        <span>{{ order.sizeLabel }}</span><span>{{ order.sizeValue }}</span>
      </div>
      <section :aria-label="t('orders.drawer.lines')">
        <span class="ord-h">{{ t('orders.drawer.lines') }}</span>
        <div class="ord-lines">
          <div v-for="(l, i) in order.lines" :key="i" class="ord-line" data-test="line">
            <span class="ord-mono">{{ l.qty }}</span>
            <span><span>{{ l.name }}</span><span v-if="l.note" class="ord-linenote">{{ l.note }}</span></span>
            <span class="ord-mono ord-right">{{ money(l.money) }}</span>
          </div>
          <div class="ord-line ord-line--total" data-test="total">
            <span>{{ t('orders.cols.total') }}</span><span class="ord-mono ord-right">{{ money(order.total) }}</span>
          </div>
        </div>
      </section>
      <section :aria-label="t('orders.drawer.history')">
        <span class="ord-h">{{ t('orders.drawer.history') }}</span>
        <div v-for="(e, i) in order.history" :key="i" class="ord-hist" :class="`is-${e.tone}`" data-test="history">
          <span class="ord-mono">{{ e.at ? timeOf(e.at) : '' }}</span><span>{{ e.text }}</span>
        </div>
      </section>
    </template>
    <template #footer>
      <button v-if="order" type="button" class="bo-btn bo-btn--danger-outline" data-test="drawer-delete" @click="emit('delete')"><BoIcon name="trash" :size="16" />{{ t('orders.delete.button') }}</button>
      <button v-if="order" type="button" class="bo-btn" data-test="reprint" @click="emit('reprint')">{{ t('orders.drawer.reprint') }}</button>
      <button type="button" class="bo-btn" data-test="close" @click="emit('close')">{{ t('orders.drawer.close') }}</button>
    </template>
  </BoDrawer>
</template>
