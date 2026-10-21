<script setup>
const props = defineProps({ modelValue: { type: Boolean, default: false }, label: { type: String, default: '' }, disabled: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <button type="button" role="switch" class="bo-switch" :class="{ 'is-on': modelValue }" :aria-checked="modelValue ? 'true' : 'false'" :aria-label="label || undefined" :disabled="disabled" @click.stop="emit('update:modelValue', !modelValue)">
    <span class="bo-switch__track"><span class="bo-switch__knob" /></span>
    <span v-if="label"><slot>{{ label }}</slot></span>
  </button>
</template>
