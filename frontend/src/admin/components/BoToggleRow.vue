<script setup>
defineProps({ modelValue: { type: Boolean, default: false }, title: { type: String, required: true }, description: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <button type="button" class="bo-toggle-row" role="switch" :aria-checked="modelValue ? 'true' : 'false'" @click="emit('update:modelValue', !modelValue)">
    <span class="bo-switch" :class="{ 'is-on': modelValue }" aria-hidden="true">
      <span class="bo-switch__track"><span class="bo-switch__knob" /></span>
    </span>
    <span class="bo-toggle-row__text">
      <span class="bo-toggle-row__title">{{ title }}</span>
      <span v-if="description" class="bo-toggle-row__desc">{{ description }}</span>
    </span>
  </button>
</template>
