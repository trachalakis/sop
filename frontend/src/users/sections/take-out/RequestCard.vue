<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { dueText } from './waiting.js'

// One online request waiting for an answer: who, how long ago (from the payload's `serverNow`, never the device clock),
// the lines with their options, the note, the total, Accept and Reject. Rejecting turns a customer away, so it takes two
// taps: the first turns the button into "Yes, reject". It only EMITS; the panel opens the ETA dialog and the shell writes.
const props = defineProps({
  request: { type: Object, required: true },
  serverNow: { type: String, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['accept', 'reject'])

const confirming = ref(false)
const name = computed(() => props.request.customerName || t('takeout.requests.anon'))
const due = computed(() => dueText(props.serverNow, props.request.createdAt))
const total = computed(() => euros(props.request.total))
const lines = computed(() =>
  (props.request.entries || []).map((e) => {
    const extras = e.extras && e.extras.length ? ` (${e.extras.join(', ')})` : ''
    return `${e.quantity}× ${e.name}${extras}`
  })
)

function reject() {
  if (!confirming.value) {
    confirming.value = true
    return
  }
  emit('reject', props.request)
}
</script>

<template>
  <section class="to-card to-req" :aria-label="name" data-testid="request-card">
    <div class="to-req__top">
      <span class="to-req__who">
        <strong data-testid="request-name">{{ name }}</strong>
        <a v-if="request.customerPhone" class="to-req__phone" :href="`tel:${request.customerPhone}`" data-testid="request-phone">{{ request.customerPhone }}</a>
        <span class="to-due to-req__due" data-testid="request-due">{{ due }}</span>
      </span>
      <span class="to-total" data-testid="request-total">{{ total }}</span>
    </div>
    <ul class="to-req__lines">
      <li v-for="(line, i) in lines" :key="i" data-testid="request-line">{{ line }}</li>
    </ul>
    <span v-if="request.notes" class="to-note to-req__note" data-testid="request-note">{{ request.notes }}</span>
    <div class="to-card__actions">
      <button type="button" class="to-pay" :disabled="busy" data-testid="request-accept" @click="emit('accept', request)">{{ t('takeout.requests.accept') }}</button>
      <button type="button" class="to-req__reject" :class="{ 'to-req__reject--sure': confirming }" :disabled="busy" data-testid="request-reject" @click="reject">{{ confirming ? t('takeout.requests.rejectSure') : t('takeout.requests.reject') }}</button>
    </div>
  </section>
</template>
