<script setup>
import { BoChip, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { duration, money } from './attendance.js'

// The row's unusual-shift chips. The four shift flags reuse the Timesheets wording (so the two screens read alike);
// `multiple` is Attendance's own. The copy is the payload's flag string resolved to a label — no threshold is re-decided here.
const FLAG_COPY = {
  over12: 'timesheets.flag.over12',
  under1: 'timesheets.flag.under1',
  wrong: 'timesheets.flag.wrong',
  no_rate: 'timesheets.flag.noRate',
  multiple: 'attendance.flag.multiple',
}
const flagText = (flag) => t(FLAG_COPY[flag] || `attendance.flag.${flag}`)

/**
 * The day, one row per shift. Presentational: every figure and every status is the payload's. The rows arrive in the
 * server's order (on shift, then forgotten, then finished, each by check-in); nothing here sorts, sums, or decides a
 * status. A forgotten shift (`no_checkout`) has no hours and no pay, and shows a dash for both. Each row offers two
 * controls — Edit and Delete — which only EMIT the row's `scanId` up; the page opens the dialog and runs the write.
 * Under the phone breakpoint each row is a card (the CSS does it; the cells carry `data-label`).
 */
const props = defineProps({
  /** `rows` of the payload. */
  rows: { type: Array, required: true },
  /** `totals` of the payload: `{people, shifts, minutes, pay, openCount, missingCount}`. */
  totals: { type: Object, required: true },
})
const emit = defineEmits(['edit', 'delete'])

const STATUS_CLASS = { on_shift: 'is-running', no_checkout: 'is-missing', finished: 'is-finished' }
const statusClass = (r) => STATUS_CLASS[r.status] || 'is-finished'

const rate = (r) =>
  r.dayPay !== null && r.dayPay !== undefined
    ? t('attendance.table.rateDay', { rate: money(r.rate), total: money(r.dayPay) })
    : t('attendance.table.rate', { rate: money(r.rate) })

function totalNote() {
  const totals = props.totals
  if (totals.openCount > 0) return plural('attendance.total.open', totals.openCount)
  if (totals.missingCount > 0) return plural('attendance.total.missing', totals.missingCount)
  return t('attendance.total.closed')
}
</script>

<template>
  <section class="bo-at-table" :aria-label="t('attendance.table.aria')" data-test="day-table">
    <div class="bo-at-scroll">
      <div class="bo-at-grid bo-at-grid--head">
        <span>{{ t('attendance.table.name') }}</span>
        <span>{{ t('attendance.table.in') }}</span>
        <span>{{ t('attendance.table.out') }}</span>
        <span>{{ t('attendance.table.hours') }}</span>
        <span>{{ t('attendance.table.pay') }}</span>
        <span class="bo-at-grid__note" data-test="rows-count">{{ plural('attendance.summary.shifts', rows.length) }}</span>
      </div>

      <div v-for="r in rows" :key="r.scanId" class="bo-at-grid bo-at-row" :class="statusClass(r)" data-test="row">
        <div class="bo-at-cell bo-at-cell--person bo-at-person">
          <span class="bo-at-avatar" :class="statusClass(r)" data-test="initials">{{ r.initials }}</span>
          <span class="bo-at-person__text">
            <span class="bo-at-person__name" data-test="name">{{ r.name }}</span>
            <span class="bo-at-person__sub" data-test="sub">{{ r.sub }}</span>
          </span>
        </div>
        <span class="bo-at-cell bo-at-cell--in bo-at-time" :data-label="t('attendance.table.in')" data-test="in">{{ r.inAt }}</span>
        <span class="bo-at-cell bo-at-cell--out bo-at-time" :class="{ 'is-none': r.outAt === null }" :data-label="t('attendance.table.out')" data-test="out">{{ r.outAt === null ? '—' : r.outAt + (r.pastMidnight ? ' +1' : '') }}</span>
        <span class="bo-at-cell bo-at-cell--hours bo-at-figure" :class="{ 'is-running': r.status === 'on_shift', 'is-none': r.minutes === null }" :data-label="t('attendance.table.hours')" data-test="hours">{{ r.minutes === null ? '—' : duration(r.minutes) }}</span>
        <span class="bo-at-cell bo-at-cell--pay bo-at-pay" :data-label="t('attendance.table.pay')">
          <span class="bo-at-figure" :class="{ 'is-none': r.pay === null }" data-test="pay">{{ r.pay === null ? '—' : money(r.pay) }}</span>
          <span class="bo-at-pay__rate" data-test="rate">{{ rate(r) }}</span>
        </span>
        <span class="bo-at-cell bo-at-cell--chip bo-at-chipcell">
          <span v-if="r.flags.length" class="bo-at-flags" data-test="flags">
            <BoChip v-for="f in r.flags" :key="f" tone="amber" data-test="flag">{{ flagText(f) }}</BoChip>
          </span>
          <span class="bo-at-chip" :class="statusClass(r)" data-test="chip"><span class="bo-at-chip__dot" />{{ t(`attendance.status.${r.status}`) }}</span>
          <span class="bo-at-actions">
            <button type="button" class="bo-btn bo-btn--outline bo-btn--icon bo-at-action" data-test="edit" :aria-label="t('attendance.table.edit', { name: r.name, time: r.inAt })" :title="t('attendance.table.edit', { name: r.name, time: r.inAt })" @click="emit('edit', r.scanId)"><BoIcon name="pencil" :size="15" /></button>
            <button type="button" class="bo-btn bo-btn--outline bo-btn--icon bo-at-action" data-test="delete" :aria-label="t('attendance.table.delete', { name: r.name, time: r.inAt })" :title="t('attendance.table.delete', { name: r.name, time: r.inAt })" @click="emit('delete', r.scanId)"><BoIcon name="trash" :size="15" /></button>
          </span>
        </span>
      </div>

      <div v-if="rows.length === 0" class="bo-at-empty" data-test="empty">
        <span class="bo-at-empty__title">{{ t('attendance.table.emptyTitle') }}</span>
        <span class="bo-at-empty__body">{{ t('attendance.table.emptyBody') }}</span>
      </div>

      <div v-if="rows.length > 0" class="bo-at-grid bo-at-total">
        <span class="bo-at-total__label bo-at-cell--person" data-test="total-label">{{ plural('attendance.summary.people', totals.people) }} · {{ plural('attendance.summary.shifts', totals.shifts) }}</span>
        <span class="bo-at-total__spacer" />
        <span class="bo-at-total__spacer" />
        <span class="bo-at-total__hours bo-at-cell--hours" :data-label="t('attendance.table.hours')" data-test="total-hours">{{ duration(totals.minutes) }}</span>
        <span class="bo-at-total__pay bo-at-cell--pay" :data-label="t('attendance.table.pay')" data-test="total-pay">{{ money(totals.pay) }}</span>
        <span class="bo-at-grid__note bo-at-total__note" data-test="total-note">{{ totalNote() }}</span>
      </div>
    </div>
  </section>
</template>
