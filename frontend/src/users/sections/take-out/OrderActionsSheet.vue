<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros, timeOf } from '../../lib/format.js'

// The ⋯ menu of one order: bottom sheet on the phone, centred modal on the tablet (take-out.css). It only EMITS what was
// chosen -- reprint-customer, reprint-kitchen, edit, cancel -- and the shell does the work. Cancelling a whole order is
// the one action with money behind it, so it takes two taps: the first turns the row into "Yes, cancel #N".
const props = defineProps({
  order: { type: Object, required: true },
})
const emit = defineEmits(['close', 'reprint-customer', 'reprint-kitchen', 'edit', 'cancel'])

const confirming = ref(false)
const number = computed(() => (props.order.number != null ? props.order.number : '—'))
const title = computed(() => t('takeout.sheet.title', { number: number.value, time: timeOf(props.order.createdAt) }))
const sub = computed(() => `${props.order.itemsText} · ${euros(props.order.total)}`)

function cancel() {
  if (!confirming.value) {
    confirming.value = true
    return
  }
  emit('cancel')
}
</script>

<template>
  <div>
    <div class="to-scrim" data-testid="sheet-scrim" @click="emit('close')" />
    <div class="to-sheet" role="dialog" aria-modal="true" :aria-label="t('takeout.sheet.label')" data-testid="sheet">
      <span class="to-sheet__grip" aria-hidden="true" />
      <div class="to-sheet__head">
        <span class="to-sheet__title" data-testid="sheet-title">{{ title }}</span>
        <span class="to-sheet__sub" data-testid="sheet-sub">{{ sub }}</span>
      </div>
      <button type="button" class="to-act" data-testid="act-reprint-customer" @click="emit('reprint-customer')"><i style="background: #5B5E63" />{{ t('takeout.sheet.reprintCustomer') }}</button>
      <button type="button" class="to-act" data-testid="act-reprint-kitchen" @click="emit('reprint-kitchen')"><i style="background: #1F3E66" />{{ t('takeout.sheet.reprintKitchen') }}</button>
      <button type="button" class="to-act" data-testid="act-edit" @click="emit('edit')"><i style="background: #1E6B4E" />{{ t('takeout.sheet.edit') }}</button>
      <button type="button" class="to-act to-act--danger" :class="{ 'to-act--sure': confirming }" data-testid="act-cancel" @click="cancel"><i style="background: #B4412C" />{{ confirming ? t('takeout.sheet.cancelSure', { number }) : t('takeout.sheet.cancel') }}</button>
      <span v-if="confirming" class="to-sheet__hint" data-testid="cancel-hint">{{ t('takeout.sheet.cancelHint') }}</span>
      <button type="button" class="to-sheet__close" data-testid="sheet-close" @click="emit('close')">{{ t('takeout.sheet.close') }}</button>
    </div>
  </div>
</template>
