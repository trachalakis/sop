<script setup>
import { t } from '../../lib/i18n.js'

// PLACEHOLDER — the `menu`, `pay` and `bill` views of an open table. Task 5 replaces `menu` (menu → review → send),
// Task 9 replaces `pay` and `bill`. Until then this only says so and leads back to the table.
defineProps({
  view: { type: String, required: true },
  tableName: { type: String, default: '' },
})
defineEmits(['back'])
</script>

<template>
  <section class="ord-pending" :data-view="view" data-testid="pending-view">
    <header class="ord-open__head">
      <button type="button" class="ord-back" :aria-label="t('orders.pending.back')" data-testid="pending-back" @click="$emit('back')">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
      </button>
      <div class="ord-open__title">
        <h1>{{ t(`orders.pending.${view}`) }}</h1>
        <span v-if="tableName">{{ t('orders.table', { name: tableName }) }}</span>
      </div>
    </header>
    <p class="ord-pending__body">{{ t('orders.pending.body') }}</p>
  </section>
</template>
