<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros, timeOf } from '../../lib/format.js'

// "Take €12.50?" -- the one question before an order leaves the list as paid. `busy` while the payment is in flight, so
// a second tap cannot post it twice.
const props = defineProps({
  order: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['confirm', 'cancel'])

const total = computed(() => euros(props.order.total))
const number = computed(() => (props.order.number != null ? `#${props.order.number}` : '#—'))
</script>

<template>
  <div>
    <div class="to-scrim" data-testid="confirm-scrim" @click="emit('cancel')" />
    <div class="to-confirm" role="alertdialog" aria-modal="true" :aria-label="t('takeout.confirm.label')" data-testid="confirm">
      <div class="to-confirm__head">
        <span class="to-confirm__no" data-testid="confirm-number">{{ number }}</span>
        <div class="to-confirm__text">
          <span class="to-confirm__title" data-testid="confirm-title">{{ t('takeout.confirm.title', { total }) }}</span>
          <span class="to-confirm__sub">{{ t('takeout.confirm.taken', { time: timeOf(order.createdAt) }) }}</span>
        </div>
      </div>
      <span class="to-confirm__items" data-testid="confirm-items">{{ order.itemsText }}</span>
      <span class="to-confirm__hint">{{ t('takeout.confirm.hint') }}</span>
      <div class="to-confirm__buttons">
        <button type="button" class="to-confirm__no-btn" data-testid="confirm-no" @click="emit('cancel')">{{ t('takeout.confirm.no') }}</button>
        <button type="button" class="to-confirm__yes" :disabled="busy" data-testid="confirm-yes" @click="emit('confirm')">{{ t('takeout.confirm.yes', { total }) }}</button>
      </div>
    </div>
  </div>
</template>
