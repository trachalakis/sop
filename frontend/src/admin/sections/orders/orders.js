import { t, plural } from '../../lib/i18n.js'

export const BASE = '/admin/api/orders'
export const PAGE_SIZE = 40
export const DAY = /^\d{4}-\d{2}-\d{2}$/

const TZ = 'Europe/Athens'

const athensParts = (date) => {
  const parts = {}
  for (const p of new Intl.DateTimeFormat('en-GB', {
    timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(date)) parts[p.type] = p.value
  return parts
}

const dayOfMonth = (key) => new Date(`${key}T12:00:00Z`)

/** A day key moved by whole days. Arithmetic on the GIVEN key at UTC noon; reads no clock. */
export function shiftDay(key, by) {
  const d = dayOfMonth(key)
  d.setUTCDate(d.getUTCDate() + by)
  return d.toISOString().slice(0, 10)
}

export const eur = (n) => `€${(Math.round(n * 100) / 100).toFixed(2)}`
export const eur0 = (n) => `€${Math.round(n).toLocaleString('en-GB', { maximumFractionDigits: 0 })}`

/** "Σάββατο 31 Οκτωβρίου 2026" for a day key, formatted at UTC noon so the browser's zone cannot shift it. */
export function dayFullOf(key) {
  if (!DAY.test(key || '')) return ''
  return new Intl.DateTimeFormat('el-GR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
    .format(dayOfMonth(key))
}
export function timeOf(iso) {
  const p = athensParts(new Date(iso))
  return `${p.hour}:${p.minute}`
}

const TONES = { paid: 'ok', unpaid: 'warn', voided: 'muted' }
export function statusPill(status) {
  const key = TONES[status] ? status : 'paid'
  return { text: t(`orders.status.${key}`), tone: TONES[key] }
}

export function kpiCards(kpis, isToday) {
  const ordersNote = kpis.voidedCount
    ? t('orders.kpi.ordersVoided', { n: kpis.voidedCount })
    : t(isToday ? 'orders.kpi.ordersToday' : 'orders.kpi.ordersDay')
  const owing = kpis.unpaidCount > 0
  return [
    { label: t('orders.kpi.orders'), value: String(kpis.orders), note: ordersNote, tone: 'plain' },
    { label: t('orders.kpi.sales'), value: eur0(kpis.sales), note: plural('orders.kpi.paid', kpis.paidCount), tone: 'ok' },
    {
      label: t('orders.kpi.average'),
      value: kpis.averageOrder == null ? '—' : eur(kpis.averageOrder),
      note: t('orders.kpi.perOrder'),
      tone: 'plain',
    },
    {
      label: t('orders.kpi.notPaid'),
      value: owing ? eur(kpis.notPaid) : '—',
      note: owing ? t('orders.kpi.stillOpen', { n: kpis.unpaidCount }) : t('orders.kpi.allSettled'),
      tone: owing ? 'warn' : 'muted',
    },
  ]
}

/** One list row. `nextDay`: rung up after midnight, so its clock time belongs to the calendar day after the one on screen. */
export function rowView(row) {
  const p = athensParts(new Date(row.createdAt))
  return {
    no: row.no,
    where: row.where,
    waiter: row.waiter,
    items: String(row.items),
    total: eur(row.total),
    totalMuted: row.status === 'voided',
    status: statusPill(row.status),
    time: `${p.hour}:${p.minute}`,
    nextDay: !!row.tradingDay && `${p.year}-${p.month}-${p.day}` !== row.tradingDay,
    tint: row.status === 'unpaid',
  }
}

export const emptyNote = (kind) => t(kind === 'all' || !kind ? 'orders.empty.all' : 'orders.empty.filtered')
export const moreLabel = (total, loaded, pageSize = PAGE_SIZE) =>
  t('orders.more', { n: Math.min(pageSize, Math.max(0, total - loaded)) })
export const shownNote = (loaded, total) =>
  total > loaded ? t('orders.shown.partial', { shown: loaded, total }) : plural('orders.shown.all', total)
