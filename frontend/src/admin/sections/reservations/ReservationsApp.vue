<script setup>
import { ref, computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { BoChip, BoModal, BoToast } from '../../components/index.js'

// Today's reservations (the payload of GET /admin/api/reservations), read-only except for a hard delete.
const props = defineProps({ date: String, serverNow: String, reservations: Array })

const date = ref(props.date)
const rows = ref(Array.isArray(props.reservations) ? props.reservations : [])
const asking = ref(null)
const busy = ref(false)
const { show } = useToast()

const TONES = { pending: 'amber', arrived: 'success', cancelled: 'red', no_show: 'red' }

// The day key formatted at UTC noon, so the browser's zone cannot shift it.
const dateLabel = computed(() => {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date.value || '')) return ''
  return new Intl.DateTimeFormat('el-GR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
    .format(new Date(`${date.value}T12:00:00Z`))
})
const guests = computed(() => rows.value.reduce((n, r) => n + (r.adults || 0) + (r.minors || 0), 0))

function apply(answer) {
  date.value = answer.date
  rows.value = answer.reservations || []
}

async function remove() {
  const row = asking.value
  if (!row || busy.value) return
  busy.value = true
  try {
    apply(await api.delete(`/admin/api/reservations/${row.id}`))
    show(t('bookings.deleted', { name: row.name }))
    asking.value = null
  } catch (e) {
    if (e && e.status === 404) {
      // Someone else removed it already: show the day as it is now.
      asking.value = null
      try { apply(await api.get('/admin/api/reservations')) } catch { rows.value = rows.value.filter((r) => r.id !== row.id) }
    } else {
      show(errorMessage(e))
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="rv-page">
    <header class="rv-head">
      <h1>{{ t('bookings.title') }}</h1>
      <p class="rv-lede" data-test="lede">{{ t('bookings.lede', { date: dateLabel }) }}</p>
    </header>
    <div class="rv-body">
      <div class="rv-card">
        <div v-if="rows.length" class="rv-cardhead" data-test="summary">
          {{ plural('bookings.count', rows.length) }} · {{ plural('bookings.guests', guests) }}
        </div>
        <div v-if="rows.length" class="rv-table">
          <div class="rv-thead rv-grid">
            <span>{{ t('bookings.cols.time') }}</span>
            <span>{{ t('bookings.cols.name') }}</span>
            <span>{{ t('bookings.cols.people') }}</span>
            <span>{{ t('bookings.cols.tables') }}</span>
            <span>{{ t('bookings.cols.status') }}</span>
            <span></span>
          </div>
          <div v-for="r in rows" :key="r.id" class="rv-row rv-grid" data-test="row">
            <span class="rv-time" data-test="time">{{ r.time }}<small v-if="r.nextDay" class="rv-next">+1</small></span>
            <span class="rv-who">
              <span class="rv-name" data-test="name">{{ r.name }}</span>
              <span v-if="r.telephone" class="rv-sub">{{ r.telephone }}</span>
              <span v-if="r.notes" class="rv-sub rv-notes" data-test="notes">{{ r.notes }}</span>
            </span>
            <span data-test="people">{{ r.adults }}<template v-if="r.minors"> + {{ plural('bookings.minors', r.minors) }}</template></span>
            <span data-test="tables">{{ r.tables && r.tables.length ? r.tables.join(', ') : t('bookings.noTable') }}</span>
            <span><BoChip :tone="TONES[r.status] || 'default'">{{ t(`bookings.status.${r.status}`) }}</BoChip></span>
            <span class="rv-act">
              <button type="button" class="bo-btn bo-btn--outline bo-btn--sm rv-del" data-test="delete" @click="asking = r">{{ t('bookings.delete') }}</button>
            </span>
          </div>
        </div>
        <div v-else class="rv-empty" data-test="empty">{{ t('bookings.empty') }}</div>
      </div>
    </div>
    <BoModal :open="!!asking" :title="t('bookings.confirm.title')" @close="busy || (asking = null)">
      <p v-if="asking" class="rv-confirm" data-test="confirm-text">{{ t('bookings.confirm.text', { name: asking.name, time: asking.time }) }}</p>
      <template #actions>
        <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" data-test="keep" @click="asking = null">{{ t('bookings.confirm.keep') }}</button>
        <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" data-test="confirm" @click="remove">{{ t('bookings.confirm.yes') }}</button>
      </template>
    </BoModal>
    <BoToast />
  </div>
</template>
