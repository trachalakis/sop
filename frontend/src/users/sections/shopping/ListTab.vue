<script setup>
import { computed } from 'vue'
import SupplierGroup from './SupplierGroup.vue'
import { t, plural } from '../../lib/i18n.js'
import { eurosWhole } from './format.js'

const props = defineProps({
  dateLabel: { type: String, default: '' },
  /** 'today' | 'tomorrow', the server's word for the active day */
  relative: { type: String, default: 'today' },
  groups: { type: Array, default: () => [] },
  itemCount: { type: Number, default: 0 },
  supplierCount: { type: Number, default: 0 },
  estimateTotal: { type: Number, default: 0 },
  note: { type: String, default: '' },
  layout: { type: String, default: 'phone' },
})
const emit = defineEmits(['set', 'remove', 'note', 'pick'])

const title = computed(() => `${t(`shopping.relative.${props.relative === 'tomorrow' ? 'tomorrow' : 'today'}`)} · ${props.dateLabel}`)
const totals = computed(() => {
  const parts = [plural('shopping.items', props.itemCount), plural('shopping.suppliers', props.supplierCount)]
  if (props.estimateTotal > 0) parts.push(t('shopping.estimateTotal', { amount: eurosWhole(props.estimateTotal) }))
  return parts.join(' · ')
})
</script>

<template>
  <section class="sh-list" data-testid="list-tab" :aria-label="title">
    <div class="sh-list__head">
      <div class="sh-list__titles">
        <h2>{{ title }}</h2>
        <span class="sh-list__totals" data-testid="totals">{{ totals }}</span>
      </div>
      <input class="sh-note" data-testid="note" :value="note" :placeholder="t('shopping.notePlaceholder')" :aria-label="t('shopping.notePlaceholder')" @input="emit('note', $event.target.value)">
    </div>

    <div class="sh-list__body">
      <p v-if="groups.length === 0" class="sh-list__empty" data-testid="empty">{{ layout === 'wide' ? t('shopping.emptyWide') : t('shopping.emptyPhone') }}</p>
      <SupplierGroup
        v-for="group in groups"
        :key="group.supplierId === null ? 'none' : group.supplierId"
        :group="group"
        @set="(id, q) => emit('set', id, q)"
        @remove="(id) => emit('remove', id)"
      />
    </div>

    <div class="sh-list__foot">
      <button v-if="layout === 'phone'" type="button" class="sh-outline" data-testid="open-pick" @click="emit('pick')">{{ t('shopping.addSupplies') }}</button>
      <slot name="actions" />
    </div>
  </section>
</template>
