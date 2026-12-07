<script setup>
import { computed } from 'vue'
import { BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { groupName, supplierName, unitLabel, priceText } from './supplies.js'

const props = defineProps({
  showInactive: { type: Boolean, default: false },
  supplies: { type: Array, required: true },
  groups: { type: Array, required: true },
  suppliers: { type: Array, required: true },
  units: { type: Array, required: true },
  searching: { type: Boolean, default: false },
  emptyText: { type: String, required: true },
})
const emit = defineEmits(['open'])
const visibleRows = computed(() => (props.showInactive ? props.supplies : props.supplies.filter((s) => s.isActive !== false)))

/** "Ανενεργή" first, then the note, or the category name when search results mix categories. */
function subline(supply, groups, searching) {
  const parts = []
  if (!supply.isActive) parts.push(t('supplies.list.inactive'))
  const text = searching ? groupName(groups, supply.groupId) : supply.note
  if (text) parts.push(text)
  return parts.join(' · ')
}

function backups(supply, suppliers) {
  return supply.backupSupplierIds.map((id) => supplierName(suppliers, id)).filter(Boolean)
}

const lacksBase = (supply) => supply.baseQuantity === null || supply.baseQuantity === undefined

const hasSupplier = (supply) => supply.supplierId !== null && supply.supplierId !== undefined
</script>

<template>
  <div class="bo-table__scroll">
    <section class="bo-table bo-table--supplies" :aria-label="t('supplies.list.columns.supply')">
      <div class="bo-table__head">
        <span>{{ t('supplies.list.columns.supply') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.category') }}</span>
        <span>{{ t('supplies.list.columns.unit') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.preferred') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.also') }}</span>
        <span></span>
      </div>
      <BoEmpty v-if="visibleRows.length === 0">{{ emptyText }}</BoEmpty>
      <div v-for="supply in visibleRows" :key="supply.id" class="bo-table__row" :class="{ 'is-faded': !supply.isActive }" :data-test="`row-${supply.id}`">
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click="emit('open', supply.id)">{{ supply.name }}</button>
          <span v-if="subline(supply, groups, searching)" class="bo-table__sub bo-table__sub--wrap" data-test="sub">{{ subline(supply, groups, searching) }}</span>
        </span>
        <span class="bo-col-hide-narrow" data-test="cat">{{ groupName(groups, supply.groupId) }}</span>
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <span data-test="unit">{{ unitLabel(units, supply.unit) || supply.unit }}</span>
          <span v-if="lacksBase(supply)" class="bo-table__sub" style="color: var(--bo-red-text)" data-test="missing-base">{{ t('supplies.list.missingBase') }}</span>
        </span>
        <span class="bo-stack bo-col-hide-narrow" style="gap: 2px; min-width: 0">
          <span v-if="hasSupplier(supply)" data-test="preferred">{{ supplierName(suppliers, supply.supplierId) }}</span>
          <span v-else data-test="preferred" style="color: var(--bo-red-text)">{{ t('supplies.list.noSupplier') }}</span>
          <span v-if="priceText(supply, units)" class="bo-table__sub" data-test="price">{{ priceText(supply, units) }}</span>
        </span>
        <span class="bo-row bo-col-hide-narrow" style="gap: 4px; flex-wrap: wrap" data-test="also">
          <BoChip v-for="name in backups(supply, suppliers)" :key="name">{{ name }}</BoChip>
          <template v-if="backups(supply, suppliers).length === 0">{{ t('supplies.list.none') }}</template>
        </span>
        <span class="bo-table__right bo-table__controls"><button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="edit" :aria-label="t('supplies.list.edit', { name: supply.name })" @click="emit('open', supply.id)"><BoIcon name="pencil" /></button></span>
      </div>
    </section>
  </div>
</template>
