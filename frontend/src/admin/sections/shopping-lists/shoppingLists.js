import { t, plural } from '../../lib/i18n.js'

export const BASE = '/admin/api/shopping-lists'
export const PAGE_SIZE = 50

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

export const moreLabel = (total, loaded, pageSize = PAGE_SIZE) =>
  t('shoppingLists.more', { n: Math.min(pageSize, Math.max(0, total - loaded)) })

export const shownNote = (loaded, total) =>
  total > loaded ? t('shoppingLists.shown.partial', { shown: loaded, total }) : plural('shoppingLists.shown.all', total)
