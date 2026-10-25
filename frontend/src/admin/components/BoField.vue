<script setup>
defineProps({ label: { type: String, required: true }, hint: { type: String, default: '' }, error: { type: String, default: '' }, for: { type: String, default: undefined } })
</script>

<template>
  <div class="bo-field" :class="{ 'is-error': !!error }">
    <label class="bo-field__label" :for="$props.for">{{ label }}</label>
    <slot />
    <span v-if="error || hint" :id="$props.for ? `${$props.for}-hint` : undefined" class="bo-field__hint">{{ error || hint }}</span>
  </div>
</template>
