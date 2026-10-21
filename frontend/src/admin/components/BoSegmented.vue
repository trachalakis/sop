<script setup>
defineProps({ options: { type: Array, required: true }, modelValue: { type: [String, Number], default: null } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="bo-segmented" role="tablist">
    <button v-for="option in options" :key="option.id" type="button" role="tab" class="bo-segmented__btn" :class="{ 'is-active': option.id === modelValue }" :aria-selected="option.id === modelValue ? 'true' : 'false'" @click="emit('update:modelValue', option.id)">{{ option.label }}</button>
  </div>
</template>
