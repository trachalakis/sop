<script setup>
import BoSwitch from './BoSwitch.vue'
const props = defineProps({ modelValue: { type: Boolean, default: false }, title: { type: String, required: true }, description: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <button type="button" class="bo-toggle-row" role="switch" :aria-checked="modelValue ? 'true' : 'false'" @click="emit('update:modelValue', !modelValue)">
    <BoSwitch :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
    <span class="bo-toggle-row__text">
      <span class="bo-toggle-row__title">{{ title }}</span>
      <span v-if="description" class="bo-toggle-row__desc">{{ description }}</span>
    </span>
  </button>
</template>
