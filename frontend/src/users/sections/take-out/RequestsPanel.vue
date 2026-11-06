<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n.js'
import RequestCard from './RequestCard.vue'
import AcceptDialog from './AcceptDialog.vue'

// The online-requests region: a heading with the waiting count, one card per request, and the ETA dialog. Used as a
// panel above the grid on the tablet and as the second segment on the phone. It owns only the dialog: confirming emits
// `accept {id, etaMinutes}` and closes at once (so a second tap cannot post twice -- the shell toasts the outcome and
// the card stays if the write failed); rejecting emits `reject id`.
const props = defineProps({
  requests: { type: Array, required: true },
  serverNow: { type: String, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['accept', 'reject'])

const acceptingId = ref(null)
const accepting = computed(() => (acceptingId.value != null ? props.requests.find((r) => r.id === acceptingId.value) || null : null))
// a request that has left the list (answered on another device, a poll) takes its dialog with it
watch(() => props.requests, () => { if (acceptingId.value != null && !accepting.value) acceptingId.value = null })

function confirm(etaMinutes) {
  const id = acceptingId.value
  acceptingId.value = null
  emit('accept', { id, etaMinutes })
}
</script>

<template>
  <section class="to-requests" :aria-label="t('takeout.requests.label')" data-testid="requests-panel">
    <div class="to-requests__head">
      <span class="to-section-label" data-testid="requests-title">{{ t('takeout.requests.title') }}</span>
      <span class="to-count" :class="{ 'to-count--zero': !requests.length }" data-testid="requests-count">{{ requests.length }}</span>
    </div>
    <div v-if="!requests.length" class="to-empty" data-testid="requests-empty">{{ t('takeout.requests.empty') }}</div>
    <div v-else class="to-grid">
      <RequestCard
        v-for="r in requests"
        :key="r.id"
        :request="r"
        :server-now="serverNow"
        :busy="busy"
        @accept="acceptingId = $event.id"
        @reject="emit('reject', $event.id)"
      />
    </div>
    <AcceptDialog v-if="accepting" :key="accepting.id" :request="accepting" :busy="busy" @confirm="confirm" @cancel="acceptingId = null" />
  </section>
</template>
