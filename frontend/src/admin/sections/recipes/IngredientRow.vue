<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { BoChip, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { ingredientSubline, money, parseQuantity, quantityText, shortUnit } from './recipes.js'

const SAVE_DELAY = 600

const props = defineProps({
  ingredient: { type: Object, required: true },
  supplies: { type: Array, required: true },
  units: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  // (id, quantity) => Promise; rejects with an ApiError when the server refuses the value.
  onQuantity: { type: Function, required: true },
})
const emit = defineEmits(['remove'])

const text = ref(quantityText(props.ingredient.quantity))
const error = ref('')
// True from the first keystroke until the typed value has been saved (or found equal to what is stored).
let dirty = false
let timer = null

const isPrep = computed(() => props.ingredient.kind === 'preparation')
const name = computed(() => props.ingredient.name || t('recipes.editor.ingredients.removedName'))
const sub = computed(() => ingredientSubline(props.ingredient, props.supplies))
const unit = computed(() => shortUnit(props.units, props.ingredient.unit))

// A new answer from the server replaces the field, unless the owner is in the middle of typing.
watch(() => props.ingredient.quantity, (quantity) => {
  if (!dirty) text.value = quantityText(quantity)
})

function cancel() {
  if (timer !== null) {
    clearTimeout(timer)
    timer = null
  }
}

function onInput() {
  dirty = true
  error.value = ''
  cancel()
  timer = setTimeout(save, SAVE_DELAY)
}

async function save() {
  cancel()
  if (!dirty) return
  const sent = text.value
  const quantity = parseQuantity(sent)
  if (quantity === null) {
    error.value = t('recipes.editor.ingredients.quantityInvalid')
    return
  }
  if (quantity === Number(props.ingredient.quantity)) {
    dirty = false
    text.value = quantityText(quantity)
    return
  }
  try {
    await props.onQuantity(props.ingredient.id, quantity)
    if (text.value !== sent) return
    dirty = false
    text.value = quantityText(quantity)
  } catch (e) {
    if (text.value !== sent) return
    error.value = (e && e.message) || t('common.error.generic')
  }
}

onBeforeUnmount(cancel)
</script>

<template>
  <div class="bo-table__row">
    <div class="bo-stack" style="gap: 1px; min-width: 0">
      <div class="bo-row" style="flex-wrap: nowrap; gap: 6px; min-width: 0">
        <span class="bo-table__name" data-test="name" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ name }}</span>
        <BoChip v-if="isPrep" tone="purple" data-test="prep-chip" style="flex: none">{{ t('recipes.editor.ingredients.prepChip') }}</BoChip>
      </div>
      <span class="bo-table__sub" :class="{ 'is-warn': sub.warn }" data-test="sub" :style="sub.warn ? 'color: var(--bo-red-text)' : ''">{{ sub.text }}</span>
    </div>

    <div class="bo-field" :class="{ 'is-error': error }" style="gap: 2px">
      <div class="bo-qty">
        <input
          v-model="text"
          type="text"
          inputmode="decimal"
          class="bo-input"
          data-test="qty"
          :aria-label="t('recipes.editor.ingredients.quantityOf', { name })"
          :aria-invalid="error ? 'true' : 'false'"
          @input="onInput"
          @blur="save"
        />
        <span class="bo-qty__unit" data-test="unit">{{ unit }}</span>
      </div>
      <span v-if="error" class="bo-field__hint" role="alert" data-test="qty-error">{{ error }}</span>
    </div>

    <span class="bo-table__right bo-col-cost" data-test="cost">{{ money(ingredient.cost) }}</span>

    <button type="button" class="bo-btn bo-btn--icon bo-btn--round bo-btn--sm" data-test="remove" :disabled="busy" :aria-label="t('recipes.editor.ingredients.remove', { name })" @click="emit('remove', ingredient.id)"><BoIcon name="close" :size="16" /></button>
  </div>
</template>
