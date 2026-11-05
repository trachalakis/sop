<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { timeOf } from '../../lib/format.js'
import { guestsLine, guestsText, statusName } from './labels.js'

// One booking in the phone's day list (R2): time and until, name and party, status, table, and the customer's
// requests. The whole card is the tap target for the action sheet. `due` is the list's judgement (a pending booking
// whose time is within 15 minutes of the server's now, on today), drawn as an amber outline.
const props = defineProps({
  reservation: { type: Object, required: true },
  due: { type: Boolean, default: false },
})
defineEmits(['open'])

const r = computed(() => props.reservation)
const time = computed(() => timeOf(r.value.dateTime))
const until = computed(() => t('reservations.list.until', { time: timeOf(r.value.endTime) }))
const guests = computed(() => guestsText(r.value) + (r.value.minors ? ` (${guestsLine(r.value)})` : ''))
const table = computed(() => (r.value.tables.length ? r.value.tables.join(' + ') : t('reservations.row.noTable')))
const dim = computed(() => r.value.status === 'no_show' || r.value.status === 'cancelled')
const aria = computed(() => t('reservations.row.aria', { name: r.value.name, time: time.value }))
</script>

<template>
  <button
    type="button"
    class="rv-card"
    :class="{ 'rv-card--dim': dim, 'rv-card--due': due }"
    data-testid="row"
    :data-id="r.id"
    :aria-label="aria"
    @click="$emit('open', r.id)"
  >
    <span class="rv-card__main">
      <span class="rv-card__when">
        <span class="rv-card__time" data-testid="row-time">{{ time }}</span>
        <span class="rv-card__until" data-testid="row-until">{{ until }}</span>
      </span>
      <span class="rv-card__who">
        <span class="rv-card__name" data-testid="row-name">{{ r.name }}<span v-if="r.overlap" class="rv-block__warn" data-testid="overlap" :title="t('reservations.block.overlapTitle')" role="img" :aria-label="t('reservations.block.overlap')">!</span></span>
        <span class="rv-card__guests" data-testid="row-guests">{{ guests }}</span>
      </span>
      <span class="rv-card__tags">
        <span class="rv-pill" :class="`rv-st--${r.status}`" data-testid="row-status">{{ statusName(r.status) }}</span>
        <span class="rv-tag" :class="{ 'rv-tag--none': !r.tables.length }" data-testid="row-table">{{ table }}</span>
      </span>
    </span>
    <span v-if="r.customerRequests" class="rv-card__req" data-testid="row-requests">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 17h.01M12 13a2.5 2.5 0 1 0-2.5-2.5" /><circle cx="12" cy="12" r="9" /></svg>
      <span>{{ r.customerRequests }}</span>
    </span>
  </button>
</template>
