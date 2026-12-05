<script setup>
import { computed, ref } from 'vue'
import { BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { deliveryText, supplierGroups } from './supplies.js'

const props = defineProps({
  suppliers: { type: Array, required: true },
  supplies: { type: Array, required: true },
  groups: { type: Array, required: true },
  emptyText: { type: String, required: true },
})
const emit = defineEmits(['open'])

const contactLine = (supplier) => [supplier.telephone, supplier.email].filter(Boolean).join(' · ')
const preferredCount = (supplier) => props.supplies.filter((s) => s.supplierId === supplier.id).length

// Inactive suppliers are hidden until the owner asks for them (the button under the table) — the Staff people-table
// pattern. Local view state: not deep-linked, and a reload starts hidden again.
const showInactive = ref(false)
const inactiveCount = computed(() => props.suppliers.reduce((n, s) => n + (s.isActive === false ? 1 : 0), 0))
const visibleRows = computed(() => (showInactive.value ? props.suppliers : props.suppliers.filter((s) => s.isActive !== false)))
</script>

<template>
  <div class="bo-table__scroll">
    <section class="bo-table bo-table--suppliers" :aria-label="t('supplies.list.columns.supplier')">
      <div class="bo-table__head">
        <span>{{ t('supplies.list.columns.supplier') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.contact') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.supplies') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.delivers') }}</span>
        <span class="bo-col-hide-narrow">{{ t('supplies.list.columns.preferredFor') }}</span>
        <span></span>
      </div>
      <BoEmpty v-if="visibleRows.length === 0">{{ emptyText }}</BoEmpty>
      <div v-for="supplier in visibleRows" :key="supplier.id" class="bo-table__row" :class="{ 'is-faded': supplier.isActive === false }" :data-test="`row-${supplier.id}`">
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click="emit('open', supplier.id)">{{ supplier.name }}</button>
          <span v-if="supplier.note" class="bo-table__sub bo-table__sub--wrap">{{ supplier.note }}</span>
        </span>
        <span class="bo-stack bo-col-hide-narrow" style="gap: 2px; min-width: 0" data-test="contact">
          <span>{{ supplier.contactPerson || t('supplies.list.none') }}</span>
          <span v-if="contactLine(supplier)" class="bo-table__sub bo-table__sub--wrap">{{ contactLine(supplier) }}</span>
        </span>
        <span class="bo-row bo-col-hide-narrow" style="gap: 4px; flex-wrap: wrap" data-test="groups">
          <BoChip v-for="name in supplierGroups(supplier.id, supplies, groups)" :key="name">{{ name }}</BoChip>
          <template v-if="supplierGroups(supplier.id, supplies, groups).length === 0">{{ t('supplies.list.none') }}</template>
        </span>
        <span class="bo-col-hide-narrow" data-test="delivers">{{ deliveryText(supplier.deliveryDays) }}</span>
        <span class="bo-col-hide-narrow" data-test="preferred-for">{{ plural('supplies.list.preferredFor', preferredCount(supplier)) }}</span>
        <span class="bo-table__right bo-table__controls"><button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="edit" :aria-label="t('supplies.list.edit', { name: supplier.name })" @click="emit('open', supplier.id)"><BoIcon name="pencil" /></button></span>
      </div>
    </section>
  </div>

  <div v-if="inactiveCount > 0" class="bo-people__more">
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive" :aria-pressed="showInactive ? 'true' : 'false'" @click="showInactive = !showInactive">
      {{ showInactive ? t('supplies.suppliers.hideInactive') : t('supplies.suppliers.showInactive', { n: inactiveCount }) }}
    </button>
  </div>
</template>
