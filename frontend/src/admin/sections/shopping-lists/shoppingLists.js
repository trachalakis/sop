import { plural } from '../../lib/i18n.js'

export const BASE = '/admin/api/shopping-lists'
export const DAY = /^\d{4}-\d{2}-\d{2}$/

/** A day key moved by whole days: calendar arithmetic on the key at UTC noon, never on the browser's clock. */
export function shiftDay(key, by) {
  const d = new Date(`${key}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + by)
  return d.toISOString().slice(0, 10)
}

/** "Πέμπτη 5 Νοεμβρίου 2026" for a day key. */
export function dayFullOf(key) {
  if (!DAY.test(key || '')) return ''
  return new Intl.DateTimeFormat('el-GR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
    .format(new Date(`${key}T12:00:00Z`))
}

/** "€12,50" in the el-GR comma convention the rest of the admin uses; a null amount reads "—". */
export function money(amount) {
  if (amount === null || amount === undefined) return '—'
  return `€${(Math.round(amount * 100) / 100).toFixed(2).replace('.', ',')}`
}

/** A "≥" hint prepended to a cost that leaves out unknown lines, else the plain amount. */
export function costText(amount, hasUnknown) {
  const text = money(amount)
  return hasUnknown ? `≥ ${text}` : text
}

export const itemsText = (n) => plural('shoppingLists.itemsCount', n)

/** How many lines a list holds, over all its supplier groups. */
export const itemCount = (list) => (list ? list.groups.reduce((n, g) => n + g.items.length, 0) : 0)
