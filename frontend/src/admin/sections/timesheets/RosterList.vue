<script setup>
import { computed } from 'vue'
import { plural, t } from '../../lib/i18n.js'
import { duration, initials, money } from './timesheets.js'

/**
 * The left-hand list: everyone who has hours in the month shown (a leaver's past months included, which the server
 * decides), each with their hours, pay and a count of entries that want a look. Presentational: a click emits `pick`
 * with the person's id and the page decides what that means (`?person=`).
 * The foot adds up what the list shows, so it cannot disagree with it.
 */
const props = defineProps({
  /** `[{id, name, role, minutes, pay, flagCount}]`. */
  roster: { type: Array, required: true },
  selectedId: { type: Number, default: null },
  /** «Νοε»: the month the foot names. */
  monthShort: { type: String, default: '' },
})
defineEmits(['pick'])

const totalMinutes = computed(() => props.roster.reduce((n, p) => n + (p.minutes || 0), 0))
// Summed in cents: a sum of floats prints €670,74999 on the day it matters.
const totalPay = computed(() => props.roster.reduce((n, p) => n + Math.round((p.pay || 0) * 100), 0) / 100)
</script>

<template>
  <div class="bo-ts-roster" role="tablist" :aria-label="t('timesheets.roster.aria')" data-test="roster">
    <button
      v-for="p in roster"
      :key="p.id"
      type="button"
      role="tab"
      class="bo-ts-person"
      :class="{ 'is-selected': p.id === selectedId }"
      :aria-selected="p.id === selectedId ? 'true' : 'false'"
      data-test="person"
      :data-id="p.id"
      @click="$emit('pick', p.id)"
    >
      <span class="bo-ts-avatar" data-test="initials">{{ initials(p.name) }}</span>
      <span class="bo-ts-person__main">
        <span class="bo-ts-person__name">{{ p.name }}</span>
        <span class="bo-ts-person__sub">{{ [p.role, duration(p.minutes)].filter(Boolean).join(' · ') }}</span>
      </span>
      <span class="bo-ts-person__figures">
        <span class="bo-ts-person__pay">{{ money(p.pay) }}</span>
        <span v-if="p.flagCount > 0" class="bo-ts-person__flag" data-test="flag">{{ t('timesheets.roster.toCheck', { n: p.flagCount }) }}</span>
      </span>
    </button>
    <p v-if="roster.length === 0" class="bo-ts-roster__empty" data-test="roster-empty">{{ t('timesheets.roster.empty') }}</p>
    <div v-else class="bo-ts-roster__foot" data-test="everyone">
      <span class="bo-ts-roster__foot-label">{{ t('timesheets.roster.everyone', { month: monthShort }) }}</span>
      <span class="bo-ts-roster__foot-figures">
        <span class="bo-ts-roster__foot-pay">{{ money(totalPay) }}</span>
        <span>{{ duration(totalMinutes) }} · {{ plural('timesheets.people', roster.length) }}</span>
      </span>
    </div>
  </div>
</template>
