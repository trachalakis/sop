<script setup>
import { computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { qty, parseQty, euros, eurosWhole } from './format.js'

const props = defineProps({
  group: { type: Object, required: true },
})
const emit = defineEmits(['set', 'remove'])

const sub = computed(() => {
  const g = props.group
  const count = plural('shopping.items', g.count)
  return g.estimate > 0 ? `${count} · ${t('shopping.estimate', { amount: eurosWhole(g.estimate) })}` : count
})
/** The server's hint, except for "No supplier", whose line is ours; a supplier whose hint has not arrived yet has no line. */
const delivery = computed(() => {
  const d = props.group.delivery || { kind: 'none', text: '' }
  return d.kind === 'none' ? t('shopping.delivery.none') : d.text
})
const deliveryKind = computed(() => (props.group.delivery || { kind: 'none' }).kind)

const itemSub = (item) => item.note || (item.lastPrice > 0 ? `${euros(item.lastPrice)} / ${item.unit}` : '')

/** A typed quantity: a number sets it (zero removes the item), anything else puts the old figure back. */
function typed(event, item) {
  const n = parseQty(event.target.value)
  if (Number.isNaN(n)) {
    event.target.value = qty(item.quantity)
    return
  }
  emit('set', item.supplyId, n)
}
</script>

<template>
  <section class="sh-group" :data-supplier="group.supplierId === null ? 'none' : group.supplierId">
    <div class="sh-group__head">
      <span class="sh-group__top">
        <span class="sh-group__name" data-testid="group-name">{{ group.supplierName }}</span>
        <span class="sh-group__sub" data-testid="group-sub">{{ sub }}</span>
      </span>
      <span v-if="delivery" class="sh-delivery" :class="`sh-delivery--${deliveryKind}`" data-testid="group-delivery">{{ delivery }}</span>
    </div>
    <div v-for="item in group.items" :key="item.supplyId" class="sh-row" :data-supply="item.supplyId">
      <span class="sh-row__text">
        <span class="sh-row__name">{{ item.name }}</span>
        <span class="sh-row__sub">{{ itemSub(item) }}</span>
      </span>
      <span class="sh-stepper">
        <button type="button" class="sh-stepper__btn" :aria-label="t('shopping.qty.less')" @click="emit('set', item.supplyId, item.quantity - 1)">−</button>
        <input class="sh-stepper__input" inputmode="decimal" :value="qty(item.quantity)" :aria-label="t('shopping.qty.label')" @change="typed($event, item)">
        <span class="sh-stepper__unit">{{ item.unit }}</span>
        <button type="button" class="sh-stepper__btn" :aria-label="t('shopping.qty.more')" @click="emit('set', item.supplyId, item.quantity + 1)">+</button>
      </span>
      <button type="button" class="sh-remove" data-testid="remove" :aria-label="t('shopping.qty.remove', { name: item.name })" @click="emit('remove', item.supplyId)">×</button>
    </div>
  </section>
</template>
