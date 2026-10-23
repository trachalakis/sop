<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { BoChip, BoIcon } from '../../components/index.js'
import { pushOverlay } from '../../lib/overlays.js'
import { normalize } from '../../lib/text.js'
import { t } from '../../lib/i18n.js'
import { money, purchaseUnit, shortUnit } from './recipes.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  // pickerRows from useRecipes: [{kind: 'supply'|'preparation', refId, name}], already free of cycles and duplicates.
  rows: { type: Array, required: true },
  recipes: { type: Array, required: true },
  supplies: { type: Array, required: true },
  units: { type: Array, required: true },
})
const emit = defineEmits(['close', 'pick'])

const q = ref('')
const search = ref(null)
let unregister = null

function release() {
  if (unregister) {
    unregister()
    unregister = null
  }
}

watch(() => props.open, (open) => {
  release()
  if (!open) return
  q.value = ''
  unregister = pushOverlay(() => emit('close'))
  nextTick(() => search.value && search.value.focus())
}, { immediate: true })
onBeforeUnmount(release)

const matches = computed(() => {
  const needle = normalize(q.value)
  return needle === '' ? props.rows : props.rows.filter((row) => normalize(row.name).includes(needle))
})
const preparations = computed(() => matches.value.filter((row) => row.kind === 'preparation'))
const rawSupplies = computed(() => matches.value.filter((row) => row.kind === 'supply'))

const recipeOf = (row) => props.recipes.find((r) => r.id === row.refId)
const supplyOf = (row) => props.supplies.find((s) => s.id === row.refId)

// A supply whose pack size nobody has filled in has no honest unit to store, and the server refuses it.
const blocked = (row) => row.kind === 'supply' && (!supplyOf(row) || !supplyOf(row).baseUnit)

function sub(row) {
  if (row.kind === 'preparation') {
    const recipe = recipeOf(row)
    if (!recipe) return ''
    const cost = Number(recipe.perUnitCost) || 0
    if (recipe.yieldUnit === 'pc') return t('recipes.picker.prepSubPiece', { price: money(cost) })
    return t('recipes.picker.prepSub', { price: money(cost * 100), unit: shortUnit(props.units, recipe.yieldUnit) })
  }
  const supply = supplyOf(row)
  if (!supply || !supply.baseUnit) return t('recipes.picker.missingBase')
  if (!(Number(supply.price) > 0)) return t('recipes.picker.noPrice')
  return t('recipes.picker.supplySub', { price: money(supply.price), unit: purchaseUnit(supply.priceUnit) })
}

function pick(row) {
  if (blocked(row)) return
  emit('pick', row.kind, row.refId)
}

const hookOf = (row) => `pick-${row.kind === 'preparation' ? 'prep' : 'supply'}-${row.refId}`
</script>

<template>
  <div v-if="open" class="bo-card bo-picker" role="group" data-test="picker" :aria-label="t('recipes.picker.title')">
    <div class="bo-picker__head">
      <label class="bo-search bo-picker__search">
        <BoIcon name="search" :size="16" />
        <input ref="search" v-model="q" type="search" data-test="picker-search" :placeholder="t('recipes.picker.search')" :aria-label="t('recipes.picker.search')" />
      </label>
      <button type="button" class="bo-btn bo-btn--icon bo-btn--round" :aria-label="t('recipes.picker.close')" @click="emit('close')"><BoIcon name="close" :size="16" /></button>
    </div>

    <div class="bo-picker__body">
      <template v-for="group in [{ key: 'preparations', list: preparations }, { key: 'supplies', list: rawSupplies }]" :key="group.key">
        <template v-if="group.list.length">
          <h3 class="bo-picker__heading">{{ t(`recipes.picker.${group.key}`) }}</h3>
          <button
            v-for="row in group.list"
            :key="`${row.kind}-${row.refId}`"
            type="button"
            class="bo-picker__row"
            :class="{ 'is-blocked': blocked(row) }"
            :data-test="hookOf(row)"
            :disabled="blocked(row)"
            :aria-disabled="blocked(row) ? 'true' : 'false'"
            @click="pick(row)"
          >
            <span class="bo-picker__name">{{ row.name }}</span>
            <BoChip v-if="row.kind === 'preparation'" tone="purple" class="bo-picker__chip">{{ t('recipes.editor.ingredients.prepChip') }}</BoChip>
            <span class="bo-picker__sub">{{ sub(row) }}</span>
          </button>
        </template>
      </template>
      <p v-if="matches.length === 0" class="bo-picker__empty" data-test="picker-empty">{{ t('recipes.picker.empty') }}</p>
    </div>

    <p v-if="matches.length > 0" class="bo-picker__note">{{ t('recipes.picker.note') }}</p>
  </div>
</template>
