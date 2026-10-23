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
  <div v-if="open" class="bo-card" role="group" data-test="picker" :aria-label="t('recipes.picker.title')" style="overflow: hidden; box-shadow: 0 10px 28px rgba(23, 25, 28, 0.12)">
    <div class="bo-row" style="flex-wrap: nowrap; padding: 10px; border-bottom: 1px solid var(--bo-divider)">
      <label class="bo-search" style="flex: 1; min-width: 0">
        <BoIcon name="search" :size="16" />
        <input ref="search" v-model="q" type="search" data-test="picker-search" :placeholder="t('recipes.picker.search')" :aria-label="t('recipes.picker.search')" />
      </label>
      <button type="button" class="bo-btn bo-btn--icon bo-btn--round" :aria-label="t('recipes.picker.close')" @click="emit('close')"><BoIcon name="close" :size="16" /></button>
    </div>

    <div style="max-height: 280px; overflow-y: auto; padding: 6px">
      <template v-for="group in [{ key: 'preparations', list: preparations }, { key: 'supplies', list: rawSupplies }]" :key="group.key">
        <template v-if="group.list.length">
          <h3 style="margin: 6px 10px 2px; font-size: 11px; font-weight: 700; color: var(--bo-ink-3); text-transform: uppercase; letter-spacing: 0.4px">{{ t(`recipes.picker.${group.key}`) }}</h3>
          <button
            v-for="row in group.list"
            :key="`${row.kind}-${row.refId}`"
            type="button"
            class="bo-btn bo-btn--ghost"
            :data-test="hookOf(row)"
            :disabled="blocked(row)"
            :aria-disabled="blocked(row) ? 'true' : 'false'"
            :style="`width: 100%; justify-content: flex-start; gap: 10px; min-height: 40px; padding: 0 10px; font-weight: 400; color: var(--bo-ink); text-align: left; ${blocked(row) ? 'opacity: 0.6; cursor: not-allowed' : ''}`"
            @click="pick(row)"
          >
            <span style="font-size: 14px; font-weight: 700; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ row.name }}</span>
            <BoChip v-if="row.kind === 'preparation'" tone="purple" style="flex: none">{{ t('recipes.editor.ingredients.prepChip') }}</BoChip>
            <span :style="`margin-left: auto; font-size: 12px; white-space: nowrap; color: ${blocked(row) ? 'var(--bo-red-text)' : 'var(--bo-ink-3)'}`">{{ sub(row) }}</span>
          </button>
        </template>
      </template>
      <p v-if="matches.length === 0" data-test="picker-empty" style="margin: 0; padding: 14px; font-size: 13px; color: var(--bo-ink-3)">{{ t('recipes.picker.empty') }}</p>
    </div>

    <p v-if="matches.length > 0" class="bo-field__hint" style="margin: 0; padding: 8px 16px; border-top: 1px solid var(--bo-divider)">{{ t('recipes.picker.note') }}</p>
  </div>
</template>
