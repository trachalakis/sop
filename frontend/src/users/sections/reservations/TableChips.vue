<script setup>
import { t } from '../../lib/i18n.js'

// The flat table picker (no areas): one chip per table in the payload's order, tapping toggles. `modelValue` is the
// list of held table NAMES, which is what the write API takes; the parent decides what a toggle means.
const props = defineProps({
  tables: { type: Array, required: true },
  modelValue: { type: Array, required: true },
})
const emit = defineEmits(['update:modelValue'])

const toggle = (name) => emit('update:modelValue', props.modelValue.includes(name) ? props.modelValue.filter((n) => n !== name) : [...props.modelValue, name])
</script>

<template>
  <div class="rv-chips rv-chips--form">
    <button
      v-for="tb in tables"
      :key="tb.id"
      type="button"
      class="rv-chip rv-chip--form"
      :class="{ 'rv-chip--on': modelValue.includes(tb.name) }"
      :data-testid="`chip-${tb.name}`"
      :aria-pressed="modelValue.includes(tb.name) ? 'true' : 'false'"
      :title="t('reservations.drawer.tableChip', { name: tb.name })"
      @click="toggle(tb.name)"
    >{{ tb.name }}</button>
  </div>
</template>
