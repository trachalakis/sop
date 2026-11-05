<script setup>
import { computed, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import BookingRow from './BookingRow.vue'
import { minutesOf, tradingDateOf } from './time.js'

// R2: the day as a phone list. Sorted by time; a chip filters it. The filters partition by one rule each:
//   Pending  -> status pending            Arrived -> status arrived
//   No table -> holds no table AND is pending or arrived (a cancelled or no-show booking needs no table)
//   All      -> everything, cancelled and no-show included (the only view that shows those two)
// "Now" and "today" are the payload's serverNow, never the phone's clock.
const props = defineProps({
  date: { type: String, required: true },
  serverNow: { type: String, required: true },
  reservations: { type: Array, required: true },
})
defineEmits(['open'])

const FILTERS = ['all', 'pending', 'arrived', 'noTable']
const live = (r) => r.status === 'pending' || r.status === 'arrived'
const MATCH = {
  all: () => true,
  pending: (r) => r.status === 'pending',
  arrived: (r) => r.status === 'arrived',
  noTable: (r) => live(r) && r.tables.length === 0,
}

const filter = ref('all')
const sorted = computed(() => [...props.reservations].sort((a, b) => (a.dateTime < b.dateTime ? -1 : a.dateTime > b.dateTime ? 1 : a.id - b.id)))
const counts = computed(() => Object.fromEntries(FILTERS.map((key) => [key, props.reservations.filter(MATCH[key]).length])))
const shown = computed(() => sorted.value.filter(MATCH[filter.value]))

const isToday = computed(() => tradingDateOf(props.serverNow) === props.date)
const nowMinute = computed(() => minutesOf(props.serverNow, props.date))
/** A pending booking on today whose time is within 15 minutes of the server's now (or already past it). */
const isDue = (r) => isToday.value && r.status === 'pending' && minutesOf(r.dateTime, props.date) <= nowMinute.value + 15

const emptyText = computed(() => (props.reservations.length === 0 ? t('reservations.list.empty') : t('reservations.dayList.emptyFilter')))
const showBanner = computed(() => counts.value.noTable > 0 && filter.value !== 'noTable')
</script>

<template>
  <section class="rv-day-list" data-testid="day-list" :aria-label="t('reservations.list.label')">
    <div class="rv-filters" role="group" :aria-label="t('reservations.dayList.filters')">
      <button
        v-for="key in FILTERS"
        :key="key"
        type="button"
        class="rv-fchip"
        :class="{ 'rv-fchip--on': filter === key }"
        :aria-pressed="filter === key ? 'true' : 'false'"
        :data-testid="`filter-${key}`"
        @click="filter = key"
      >{{ t(`reservations.dayList.${key}`) }} · {{ counts[key] }}</button>
    </div>

    <button v-if="showBanner" type="button" class="rv-banner" data-testid="no-table-banner" @click="filter = 'noTable'">
      <i class="rv-banner__dot" />
      <span class="rv-banner__text">{{ plural('reservations.dayList.needTable', counts.noTable) }}</span>
      <span class="rv-banner__go">{{ t('reservations.dayList.show') }} ›</span>
    </button>

    <div v-if="!shown.length" class="rv-day-list__empty" data-testid="empty">{{ emptyText }}</div>
    <BookingRow v-for="r in shown" :key="r.id" :reservation="r" :due="isDue(r)" @open="$emit('open', $event)" />
  </section>
</template>
