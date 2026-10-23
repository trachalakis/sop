<script setup>
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

const props = defineProps({ modelValue: { type: Array, default: () => [] } })
const emit = defineEmits(['update:modelValue'])

const DAYS = [1, 2, 3, 4, 5, 6, 7]

function toggle(day) {
  const next = props.modelValue.includes(day) ? props.modelValue.filter((d) => d !== day) : [...props.modelValue, day]
  emit('update:modelValue', next.sort((a, b) => a - b))
}
</script>

<template>
  <div class="bo-day-chips" role="group" :aria-label="t('supplies.supplier.days')">
    <BoChip v-for="day in DAYS" :key="day" filter class="bo-chip--toggle" :tone="modelValue.includes(day) ? 'on' : 'default'" :data-test="`day-${day}`" @click="toggle(day)">{{ t(`supplies.days.short.${day - 1}`) }}</BoChip>
  </div>
</template>
