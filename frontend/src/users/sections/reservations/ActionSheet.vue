<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { timeOf } from '../../lib/format.js'
import { guestsText, statusName } from './labels.js'

// R2's per-booking action sheet: set the status, call, edit (opens the form), assign or change the table. There is no
// delete: a booking that will not happen is cancelled, a status. The booking is read live from the payload, so a table
// toggled here shows at once from the refreshed answer. A status change closes the sheet when the server accepted it;
// table changes keep it open (a joined party takes several taps) and "Done" goes back to the actions.
const props = defineProps({
  reservation: { type: Object, required: true },
  tables: { type: Array, required: true },
  /** `(status) => Promise<{ok}>`, `(names) => Promise<{ok}>`: the composable's writes. */
  onStatus: { type: Function, required: true },
  onTables: { type: Function, required: true },
})
const emit = defineEmits(['close', 'edit'])

const step = ref('actions')
const r = computed(() => props.reservation)
const title = computed(() => `${r.value.name} · ${timeOf(r.value.dateTime)}`)
const tablesText = computed(() => (r.value.tables.length ? r.value.tables.join(' + ') : null))
const sub = computed(() => [guestsText(r.value), tablesText.value || t('reservations.sheet.noTableYet'), r.value.telephone].filter(Boolean).join(' · '))
const phoneHref = computed(() => `tel:${(r.value.telephone || '').replace(/[^0-9+]/g, '')}`)
const knownTables = computed(() => new Set(props.tables.map((tb) => tb.name)))

/** The status moves on offer: every status but the current one, labelled as the design words them. */
const statusActions = computed(() => {
  const s = r.value.status
  const back = s === 'no_show' || s === 'cancelled'
  const all = {
    arrived: {
      name: tablesText.value ? t('reservations.sheet.seat', { tables: tablesText.value }) : t('reservations.sheet.seatNoTable'),
      dot: '#1E6B4E', danger: false,
    },
    pending: { name: back ? t('reservations.sheet.putBack') : t('reservations.sheet.markPending'), dot: '#1E6B4E', danger: false },
    no_show: { name: t('reservations.sheet.markNoShow'), dot: '#B4412C', danger: true },
    cancelled: { name: t('reservations.sheet.cancel'), dot: '#B4412C', danger: true },
  }
  return ['arrived', 'pending', 'no_show', 'cancelled'].filter((k) => k !== s).map((k) => ({ key: k, ...all[k] }))
})
const lead = computed(() => statusActions.value.filter((a) => a.key === 'arrived' || a.key === 'pending'))
const trail = computed(() => statusActions.value.filter((a) => a.key === 'no_show' || a.key === 'cancelled'))

async function setStatus(key) {
  const out = await props.onStatus(key)
  if (out && out.ok) emit('close')
}
function toggleTable(name) {
  const held = r.value.tables
  const next = held.includes(name) ? held.filter((n) => n !== name) : [...held, name]
  props.onTables(next.filter((n) => knownTables.value.has(n)))
}
</script>

<template>
  <div class="rv-sheet-wrap">
    <div class="rv-sheet-scrim" data-testid="sheet-scrim" @click="emit('close')" />
    <div class="rv-sheet" role="dialog" aria-modal="true" :aria-label="t('reservations.sheet.label')" data-testid="sheet">
      <span class="rv-sheet__grip" aria-hidden="true" />
      <div class="rv-sheet__head">
        <span class="rv-sheet__title" data-testid="sheet-title">{{ title }}</span>
        <span class="rv-sheet__sub" data-testid="sheet-sub">{{ sub }}</span>
        <span class="rv-pill" :class="`rv-st--${r.status}`" data-testid="sheet-status">{{ statusName(r.status) }}</span>
      </div>

      <template v-if="step === 'actions'">
        <button v-for="a in lead" :key="a.key" type="button" class="rv-act" :class="{ 'rv-act--danger': a.danger }" :data-testid="`act-${a.key}`" @click="setStatus(a.key)">
          <i :style="{ background: a.dot }" />{{ a.name }}
        </button>
        <a class="rv-act" data-testid="act-call" :href="phoneHref"><i style="background: #1F4E8C" />{{ t('reservations.sheet.call', { phone: r.telephone }) }}</a>
        <button type="button" class="rv-act" data-testid="act-edit" @click="emit('edit', r.id)"><i style="background: #5B5E63" />{{ t('reservations.sheet.edit') }}</button>
        <button type="button" class="rv-act" data-testid="act-tables" @click="step = 'tables'"><i style="background: #1F4E8C" />{{ r.tables.length ? t('reservations.sheet.changeTable') : t('reservations.sheet.assignTable') }}</button>
        <button v-for="a in trail" :key="a.key" type="button" class="rv-act" :class="{ 'rv-act--danger': a.danger }" :data-testid="`act-${a.key}`" @click="setStatus(a.key)">
          <i :style="{ background: a.dot }" />{{ a.name }}
        </button>
        <button type="button" class="rv-sheet__close" data-testid="sheet-close" @click="emit('close')">{{ t('reservations.sheet.close') }}</button>
      </template>

      <template v-else>
        <div class="rv-sheet__hint" data-testid="sheet-tables-hint">{{ r.tables.length > 1 ? t('reservations.drawer.tablesJoined', { n: r.tables.length }) : t('reservations.sheet.pickTables') }}</div>
        <div class="rv-chips">
          <button
            v-for="tb in tables"
            :key="tb.id"
            type="button"
            class="rv-chip"
            :class="{ 'rv-chip--on': r.tables.includes(tb.name) }"
            :data-testid="`sheet-chip-${tb.name}`"
            :aria-pressed="r.tables.includes(tb.name) ? 'true' : 'false'"
            :title="t('reservations.drawer.tableChip', { name: tb.name })"
            @click="toggleTable(tb.name)"
          >{{ tb.name }}</button>
        </div>
        <button type="button" class="rv-sheet__close" data-testid="sheet-back" @click="step = 'actions'">{{ t('reservations.sheet.done') }}</button>
      </template>
    </div>
  </div>
</template>
