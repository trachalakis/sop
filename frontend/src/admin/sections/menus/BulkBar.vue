<script setup>
import { BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'

defineProps({ count: { type: Number, required: true }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['copy', 'stock', 'clear'])
</script>

<template>
  <div class="bo-bulkbar" role="region" data-test="bulk" :aria-label="plural('menus.bulk.selected', count)">
    <span class="bo-bulkbar__text">{{ plural('menus.bulk.selected', count) }}</span>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-copy" :disabled="busy" @click="emit('copy')"><BoIcon name="copy" :size="14" />{{ t('menus.bulk.copy') }}</button>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-out" :disabled="busy" @click="emit('stock', false)">{{ t('menus.bulk.outOfStock') }}</button>
    <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="bulk-in" :disabled="busy" @click="emit('stock', true)">{{ t('menus.bulk.backInStock') }}</button>
    <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="bulk-clear" :aria-label="t('menus.bulk.clear')" @click="emit('clear')"><BoIcon name="close" /></button>
  </div>
</template>
