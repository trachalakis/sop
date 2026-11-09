<script setup>
import { computed } from 'vue'
import { BoSegmented } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { RANGES } from './rota.js'

/** All / Lunch / Dinner: which hours the grid shows. Presentational; the range itself is `useRota`'s. */
defineProps({ modelValue: { type: String, default: 'all' } })
const emit = defineEmits(['update:modelValue'])
const options = computed(() => RANGES.map((id) => ({ id, label: t(`rota.ranges.${id}`) })))
</script>

<template>
  <div role="group" :aria-label="t('rota.ranges.aria')">
    <BoSegmented :options="options" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
  </div>
</template>
