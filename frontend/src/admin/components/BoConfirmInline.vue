<script setup>
defineProps({ title: { type: String, required: true }, hint: { type: String, default: '' }, confirmLabel: { type: String, required: true }, keepLabel: { type: String, required: true }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['confirm', 'keep'])
</script>

<template>
  <div class="bo-confirm" role="alertdialog" :aria-label="title">
    <span class="bo-confirm__title">{{ title }}</span>
    <span v-if="hint" class="bo-confirm__hint">{{ hint }}</span>
    <div class="bo-confirm__actions">
      <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" @click="emit('confirm')">{{ confirmLabel }}</button>
      <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" @click="emit('keep')">{{ keepLabel }}</button>
    </div>
  </div>
</template>
