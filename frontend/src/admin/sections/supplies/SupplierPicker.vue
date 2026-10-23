<script setup>
import { computed, ref } from 'vue'
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { daysText, searchSuppliers, sortByName } from './supplies.js'

const props = defineProps({
  suppliers: { type: Array, required: true },
  preferredId: { type: Number, default: null },
  backupIds: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:preferredId', 'update:backupIds'])

const filter = ref('')
const FILTER_FROM = 8

const showFilter = computed(() => props.suppliers.length > FILTER_FROM)
const visible = computed(() => sortByName(showFilter.value ? searchSuppliers(props.suppliers, filter.value) : props.suppliers))

function metaText(supplier) {
  const days = daysText(supplier.deliveryDays)
  return [supplier.contactPerson, supplier.telephone, days ? t('supplies.supply.delivers', { days }) : '']
    .filter((part) => part)
    .join(' · ')
}

function pick(id) {
  emit('update:preferredId', id)
  if (id !== null && props.backupIds.includes(id)) emit('update:backupIds', props.backupIds.filter((b) => b !== id))
}

function toggleBackup(id) {
  emit('update:backupIds', props.backupIds.includes(id) ? props.backupIds.filter((b) => b !== id) : [...props.backupIds, id])
}
</script>

<template>
  <div role="radiogroup" class="bo-stack" style="gap: 6px" :aria-label="t('supplies.supply.preferred')">
    <input v-if="showFilter" v-model="filter" type="search" class="bo-input" data-test="pick-filter" :placeholder="t('supplies.supply.filterSuppliers')" :aria-label="t('supplies.supply.filterSuppliers')" />

    <button type="button" role="radio" class="bo-radio-card" :class="{ 'is-on': preferredId === null }" data-test="pick-none" :aria-checked="preferredId === null ? 'true' : 'false'" @click="pick(null)">
      <span class="bo-radio-card__dot" />
      <span class="bo-radio-card__title">{{ t('supplies.supply.noSupplier') }}</span>
    </button>

    <div v-for="supplier in visible" :key="supplier.id" class="bo-supplier-card" style="gap: 8px; align-items: center">
      <button type="button" role="radio" class="bo-radio-card" :class="{ 'is-on': supplier.id === preferredId }" :data-test="`pick-${supplier.id}`" :aria-checked="supplier.id === preferredId ? 'true' : 'false'" @click="pick(supplier.id)">
        <span class="bo-radio-card__dot" />
        <span class="bo-radio-card__text">
          <span class="bo-radio-card__title">{{ supplier.name }}</span>
          <span v-if="metaText(supplier)" class="bo-supplier-card__meta">{{ metaText(supplier) }}</span>
        </span>
      </button>
      <BoChip filter :tone="backupIds.includes(supplier.id) ? 'on' : 'default'" :disabled="supplier.id === preferredId" :data-test="`also-${supplier.id}`" @click="toggleBackup(supplier.id)">{{ backupIds.includes(supplier.id) ? t('supplies.supply.alsoOn') : t('supplies.supply.also') }}</BoChip>
    </div>
  </div>
</template>
