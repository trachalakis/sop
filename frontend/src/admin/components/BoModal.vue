<script setup>
import { watch, onBeforeUnmount } from 'vue'
const props = defineProps({ open: { type: Boolean, default: false }, title: { type: String, required: true } })
const emit = defineEmits(['close'])
function onKeydown(e) { if (e.key === 'Escape') emit('close') }
watch(() => props.open, (open) => {
  if (open) window.addEventListener('keydown', onKeydown)
  else window.removeEventListener('keydown', onKeydown)
}, { immediate: true })
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div v-if="open" class="bo-modal">
    <button type="button" class="bo-modal__backdrop" aria-hidden="true" tabindex="-1" @click="emit('close')" />
    <div class="bo-modal__dialog" role="dialog" aria-modal="true" :aria-label="title">
      <h2 class="bo-modal__title">{{ title }}</h2>
      <slot />
      <div v-if="$slots.actions" class="bo-modal__actions"><slot name="actions" /></div>
    </div>
  </div>
</template>
