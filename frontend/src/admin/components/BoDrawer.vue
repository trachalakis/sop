<script setup>
import { watch, onBeforeUnmount } from 'vue'
import BoIcon from './BoIcon.vue'
import { t } from '../lib/i18n.js'
const props = defineProps({ open: { type: Boolean, default: false }, title: { type: String, required: true }, kicker: { type: String, default: '' }, width: { type: Number, default: 460 } })
const emit = defineEmits(['close'])
function onKeydown(e) { if (e.key === 'Escape') emit('close') }
watch(() => props.open, (open) => {
  if (open) window.addEventListener('keydown', onKeydown)
  else window.removeEventListener('keydown', onKeydown)
}, { immediate: true })
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div v-if="open" class="bo-drawer" :class="`bo-drawer--${width}`">
    <button type="button" class="bo-drawer__backdrop" aria-hidden="true" tabindex="-1" @click="emit('close')" />
    <div class="bo-drawer__panel" role="dialog" aria-modal="true" :aria-label="title">
      <div class="bo-drawer__header">
        <div class="bo-stack" style="gap: 2px; flex: 1; min-width: 0">
          <span v-if="kicker" class="bo-drawer__kicker">{{ kicker }}</span>
          <h2 class="bo-drawer__title">{{ title }}</h2>
        </div>
        <button type="button" class="bo-btn bo-btn--icon bo-btn--round" :aria-label="t('common.close')" @click="emit('close')"><BoIcon name="close" /></button>
      </div>
      <div class="bo-drawer__body"><slot /></div>
      <div v-if="$slots.footer" class="bo-drawer__footer"><slot name="footer" /></div>
    </div>
  </div>
</template>
