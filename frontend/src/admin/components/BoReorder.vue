<script setup>
defineProps({ upDisabled: { type: Boolean, default: false }, downDisabled: { type: Boolean, default: false }, upLabel: { type: String, required: true }, downLabel: { type: String, required: true } })
const emit = defineEmits(['up', 'down'])
</script>

<template>
  <span class="bo-reorder">
    <button type="button" class="bo-reorder__btn" :disabled="upDisabled" :aria-label="upLabel" @click.stop="emit('up')">▲</button>
    <button type="button" class="bo-reorder__btn" :disabled="downDisabled" :aria-label="downLabel" @click.stop="emit('down')">▼</button>
  </span>
</template>
