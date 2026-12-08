<script setup>
import { t } from '../../lib/i18n.js'
import { familyColor, familyLabel } from './labels.js'

// "Family" tabs under the menu (MenuA / MenuWeb): which family new items are charged to. Each chip carries its
// family's DRAFT item count; "+" adds the next unused family and selects it.
defineProps({
  chips: { type: Array, required: true }, // [{ n, count }]
  selected: { type: Number, required: true },
})
const emit = defineEmits(['pick', 'add'])
</script>

<template>
  <div role="tablist" :aria-label="t('orders.family.tabs')" class="ord-fambar" data-testid="family-bar">
    <span class="ord-fambar__label">{{ t('orders.family.label') }}</span>
    <button
      v-for="c in chips"
      :key="c.n"
      type="button"
      role="tab"
      class="ord-fambar__tab"
      :aria-selected="c.n === selected ? 'true' : 'false'"
      :style="c.n === selected ? { background: familyColor(c.n), color: '#FFFFFF' } : null"
      :data-testid="`family-${c.n}`"
      @click="emit('pick', c.n)"
    >
      {{ familyLabel(c.n) }}<span v-if="c.count > 0" class="ord-fambar__count">{{ c.count }}</span>
    </button>
    <button type="button" class="ord-fambar__add" :aria-label="t('orders.family.add')" data-testid="family-add" @click="emit('add')">+</button>
  </div>
</template>
