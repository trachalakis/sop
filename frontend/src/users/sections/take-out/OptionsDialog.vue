<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { nameOf, optionGroupsOf, chosenIn, toggleChoice, requiredMissing, extrasOf, linePrice, isKg } from './menu.js'

// The pencil on a menu row, and the + of an item that cannot be added bare (a required group, or a price per kilo):
// structured option groups with their rules, a note for this item, a quantity, and Add. Add stays disabled until every
// required group has a choice (and a per-kilo item a weight); the line is priced base + the chosen options, times quantity.
const props = defineProps({
  item: { type: Object, required: true },
})
const emit = defineEmits(['add', 'close'])

const groups = computed(() => optionGroupsOf(props.item))
const kg = computed(() => isKg(props.item))
const selection = ref({})
const notes = ref('')
const quantity = ref(1)
const weightText = ref('')
const weight = computed(() => {
  const n = Number(weightText.value)
  return Number.isInteger(n) && n > 0 ? n : null
})

const missing = computed(() => requiredMissing(props.item, selection.value))
const weightMissing = computed(() => kg.value && weight.value === null)
const blocked = computed(() => missing.value.length > 0 || weightMissing.value)
const total = computed(() => euros(linePrice(props.item, selection.value, weight.value) * quantity.value))
const sub = computed(() => (kg.value ? t('takeout.new.perKg', { price: euros(props.item.price) }) : euros(props.item.price)))

function rule(group) {
  if (group.required) return group.max === 1 ? t('takeout.new.chooseOne') : t('takeout.new.chooseUpTo', { n: group.max })
  return group.max === 1 || group.choices.length === 1 ? t('takeout.new.optional') : t('takeout.new.optionalUpTo', { n: group.max })
}
const on = (group, choice) => chosenIn(selection.value, group).includes(choice.id)
const toggle = (group, choice) => { selection.value = toggleChoice(group, selection.value, choice.id) }
const plus = (price) => (price > 0 ? `+${euros(price)}` : '')

function add() {
  if (blocked.value) return
  emit('add', {
    quantity: quantity.value,
    notes: notes.value.trim(),
    weight: kg.value ? weight.value : null,
    extras: extrasOf(props.item, selection.value),
  })
}
</script>

<template>
  <div>
    <div class="to-scrim" data-testid="options-scrim" @click="emit('close')" />
    <div class="to-sheet to-options" role="dialog" aria-modal="true" :aria-label="t('takeout.new.optionsLabel')" data-testid="options">
      <span class="to-sheet__grip" aria-hidden="true" />
      <div class="to-options__head">
        <div class="to-sheet__head">
          <span class="to-sheet__title" data-testid="options-name">{{ nameOf(item) }}</span>
          <span class="to-sheet__sub">{{ sub }}</span>
        </div>
        <button type="button" class="to-x" :aria-label="t('takeout.new.close')" data-testid="options-close" @click="emit('close')">×</button>
      </div>
      <div class="to-options__body">
        <label v-if="kg" class="to-field">
          <span class="to-field__label">{{ t('takeout.new.weight') }}</span>
          <input v-model="weightText" type="number" inputmode="numeric" min="1" step="1" class="to-input" data-testid="options-weight" />
        </label>
        <section v-for="group in groups" :key="group.key" class="to-group" :aria-label="group.title" data-testid="options-group">
          <div class="to-group__head">
            <span class="to-group__title">{{ group.title }}</span>
            <span class="to-group__rule" :class="{ 'to-group__rule--req': group.required }" data-testid="options-rule">{{ rule(group) }}</span>
          </div>
          <div class="to-group__choices">
            <button
              v-for="choice in group.choices"
              :key="choice.id"
              type="button"
              class="to-choice"
              :aria-pressed="on(group, choice) ? 'true' : 'false'"
              data-testid="options-choice"
              @click="toggle(group, choice)"
            >
              <span class="to-choice__name">{{ choice.name }}</span>
              <span class="to-choice__price">{{ plus(choice.price) }}</span>
            </button>
          </div>
        </section>
        <label class="to-field">
          <span class="to-field__label">{{ t('takeout.new.itemNote') }} <em>{{ t('takeout.new.optionalTag') }}</em></span>
          <input v-model="notes" type="text" class="to-input" :placeholder="t('takeout.new.itemNotePlaceholder')" data-testid="options-note" />
        </label>
      </div>
      <div class="to-options__foot">
        <span v-if="blocked" class="to-options__missing" role="status" data-testid="options-missing">{{ missing.length ? t('takeout.new.missing', { groups: missing.join(', ') }) : t('takeout.new.weightMissing') }}</span>
        <div class="to-options__buy">
          <span class="to-stepper to-stepper--lg">
            <button type="button" :aria-label="t('takeout.new.qtyLess')" data-testid="options-less" :disabled="quantity <= 1" @click="quantity--">−</button>
            <span data-testid="options-qty">{{ quantity }}</span>
            <button type="button" :aria-label="t('takeout.new.qtyMore')" data-testid="options-more" @click="quantity++">+</button>
          </span>
          <button type="button" class="to-primary to-options__add" :disabled="blocked" data-testid="options-add" @click="add">{{ t('takeout.new.addTotal', { total }) }}</button>
        </div>
      </div>
    </div>
  </div>
</template>
