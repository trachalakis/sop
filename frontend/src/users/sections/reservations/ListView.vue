<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { timeOf } from '../../lib/format.js'
import { guestsLine, statusName } from './labels.js'
import { durText } from './time.js'

// The day as a table, every booking including the cancelled ones (the grid hides those). Wide screens only; the
// phone's list is Task 6's.
const props = defineProps({
  reservations: { type: Array, required: true },
})
defineEmits(['open'])

const rows = computed(() =>
  [...props.reservations]
    .sort((a, b) => (a.dateTime < b.dateTime ? -1 : a.dateTime > b.dateTime ? 1 : a.id - b.id))
    .map((r) => ({
      r,
      time: timeOf(r.dateTime),
      until: t('reservations.list.until', { time: timeOf(r.endTime) }),
      stay: durText(r.durationMinutes),
      table: r.tables.length ? r.tables.join(' + ') : t('reservations.timeline.noTable'),
      notes: [r.customerRequests, r.comments].filter(Boolean).join(' · ') || '—',
      dim: r.status === 'cancelled',
    }))
)
</script>

<template>
  <section class="rv-list" data-testid="list" :aria-label="t('reservations.list.label')">
    <div class="rv-list__head">
      <span>{{ t('reservations.list.time') }}</span>
      <span>{{ t('reservations.list.name') }}</span>
      <span>{{ t('reservations.list.telephone') }}</span>
      <span>{{ t('reservations.list.guests') }}</span>
      <span>{{ t('reservations.list.table') }}</span>
      <span>{{ t('reservations.list.status') }}</span>
      <span>{{ t('reservations.list.notes') }}</span>
    </div>
    <div v-if="!rows.length" class="rv-list__empty">{{ t('reservations.list.empty') }}</div>
    <div
      v-for="row in rows"
      :key="row.r.id"
      class="rv-list__row"
      :class="{ 'rv-list__row--dim': row.dim }"
      data-testid="list-row"
      role="button"
      tabindex="0"
      @click="$emit('open', row.r.id)"
      @keydown.enter="$emit('open', row.r.id)"
    >
      <span class="rv-list__time">{{ row.time }}</span>
      <span class="rv-list__name"><b>{{ row.r.name }}</b><small>{{ row.until }} · {{ row.stay }}</small></span>
      <span>{{ row.r.telephone }}</span>
      <span>{{ guestsLine(row.r) }}</span>
      <span :class="{ 'rv-list__notable': !row.r.tables.length }">{{ row.table }}</span>
      <span><span class="rv-pill" :class="`rv-st--${row.r.status}`">{{ statusName(row.r.status) }}</span></span>
      <span class="rv-list__notes">{{ row.notes }}</span>
    </div>
  </section>
</template>
