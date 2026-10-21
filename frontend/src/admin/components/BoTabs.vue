<script setup>
defineProps({ tabs: { type: Array, required: true }, modelValue: { type: [String, Number], default: null } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="bo-tabs" role="tablist">
    <button v-for="tab in tabs" :key="tab.id" type="button" role="tab" class="bo-tab" :class="{ 'is-active': tab.id === modelValue }" :aria-selected="tab.id === modelValue ? 'true' : 'false'" @click="emit('update:modelValue', tab.id)">
      {{ tab.label }}<span v-if="tab.count !== undefined" class="bo-tab__count">{{ tab.count }}</span>
    </button>
  </div>
</template>
