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
const minus1 = (key) => new Date(dayOfMonth(key).getTime() - 86400000).toISOString().slice(0, 10)

/** The trading day (05:00 start, Athens) a server instant falls on. Formats a GIVEN string; reads no clock. */
export function tradingDayOf(serverNow) {
  const p = athensParts(new Date(serverNow))
  const key = `${p.year}-${p.month}-${p.day}`
  return Number(p.hour) < 5 ? minus1(key) : key
}

export const eur = (n) => `€${(Math.round(n * 100) / 100).toFixed(2)}`
export const eur0 = (n) => `€${Math.round(n).toLocaleString('en-GB', { maximumFractionDigits: 0 })}`

/** "Παρ 31 Οκτ" for a calendar day key. */
export function dayLabelOf(key) {
  return new Intl.DateTimeFormat('el-GR', { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short' })
    .format(dayOfMonth(key))
}
export function dayShortOf(key) {
  return new Intl.DateTimeFormat('el-GR', { timeZone: 'UTC', day: 'numeric', month: 'short' }).format(dayOfMonth(key))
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

export function rangeLine(period) {
  const label = dayLabelOf(period.from)
  if (period.singleDay) return period.toToday ? t('orders.range.todayLine', { day: label }) : label
  return t('orders.range.span', { from: label, to: dayLabelOf(period.to), n: period.days })
}

export function kpiCards(kpis, period) {
  const single = !!period.singleDay
  const ordersNote = kpis.voidedCount
    ? t('orders.kpi.ordersVoided', { n: kpis.voidedCount })
    : single
      ? t(period.toToday ? 'orders.kpi.ordersToday' : 'orders.kpi.ordersDay')
      : t('orders.kpi.ordersSpan', { n: kpis.tradingDays })
  const averageNote = single || kpis.salesPerDay == null
    ? t('orders.kpi.perOrder')
    : t('orders.kpi.perDay', { amount: eur0(kpis.salesPerDay) })
  const owing = kpis.unpaidCount > 0
  return [
    { label: t('orders.kpi.orders'), value: String(kpis.orders), note: ordersNote, tone: 'plain' },
    { label: t('orders.kpi.sales'), value: eur0(kpis.sales), note: plural('orders.kpi.paid', kpis.paidCount), tone: 'ok' },
    {
      label: t('orders.kpi.average'),
      value: kpis.averageOrder == null ? '—' : eur(kpis.averageOrder),
      note: averageNote,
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

export function rowView(row, serverNow) {
  const today = tradingDayOf(serverNow)
  const isToday = row.tradingDay === today
  const time = timeOf(row.createdAt)
  const dayLabel = isToday ? t('orders.today') : dayLabelOf(row.tradingDay)
  return {
    no: row.no,
    where: row.where,
    waiter: row.waiter,
    items: String(row.items),
    total: eur(row.total),
    totalMuted: row.status === 'voided',
    status: statusPill(row.status),
    time,
    dayLabel,
    whenShort: `${isToday ? t('orders.todayShort') : dayShortOf(row.tradingDay)} ${time}`,
    tint: row.status === 'unpaid',
  }
}

export const emptyNote = (kind) => t(kind === 'all' || !kind ? 'orders.empty.all' : 'orders.empty.filtered')
export const moreLabel = (total, loaded, pageSize = PAGE_SIZE) =>
  t('orders.more', { n: Math.min(pageSize, Math.max(0, total - loaded)) })
export const shownNote = (loaded, total) =>
  total > loaded ? t('orders.shown.partial', { shown: loaded, total }) : plural('orders.shown.all', total)
