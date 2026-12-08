import { t, plural } from '../../lib/i18n.js'
import { money } from './labels.js'

// Pure rules of the "change a sent item" sheet (ChangeItem / ChangeItemWeb): the summary line, the confirm button's
// copy and whether it may be pressed, the reason sent with a cancellation, the discount field, the next family and
// the move preview. Figures here are display arithmetic only; the server prices and decides.

export const MAX_QUANTITY = 99
export const REASON_MAX = 255
/** The design's six reasons, in its order; the Greek text of the chosen one is what the server stores. */
export const REASON_KEYS = Object.freeze(['changedMind', 'mistake', 'tooLong', 'outOfStock', 'quality', 'other'])

const otherOk = (otherText) => {
  const text = String(otherText || '').trim()
  return text.length > 0 && text.length <= REASON_MAX
}

/** The text a cancellation is recorded with: the reason's Greek label, or the typed text for "Other". */
export function reasonText(reason, otherText = '') {
  if (!reason) return ''
  if (reason === 'other') return String(otherText || '').trim()
  return t(`orders.change.reasons.${reason}`)
}

/** `{text, tone}`: tone 'none' | 'cut' | 'add' (the design's grey, red and green summary). */
export function summary({ sent, quantity, unit, held = false }) {
  const diff = quantity - sent
  if (diff < 0 && quantity === 0) return { text: plural('orders.change.summary.all', sent, { amount: money(unit * sent) }), tone: 'cut' }
  if (diff < 0) return { text: plural('orders.change.summary.cut', -diff, { total: money(unit * quantity) }), tone: 'cut' }
  if (diff > 0) return { text: plural(held ? 'orders.change.summary.addHeld' : 'orders.change.summary.addNow', diff, { amount: money(unit * diff) }), tone: 'add' }
  return { text: t('orders.change.summary.none'), tone: 'none' }
}

/** A change may be confirmed when the quantity differs and, going down, a reason (and Other's text) is given. */
export function isValid({ sent, quantity, reason, otherText = '' }) {
  const diff = quantity - sent
  if (diff === 0 || quantity < 0 || quantity > MAX_QUANTITY) return false
  if (diff > 0) return true
  if (!reason) return false
  return reason !== 'other' || otherOk(otherText)
}

/** The confirm button's copy, which says why it is disabled when it is. */
export function confirmLabel({ sent, quantity, reason, otherText = '', held = false }) {
  const diff = quantity - sent
  if (diff < 0 && !reason) return t('orders.change.pickReason')
  if (diff < 0 && reason === 'other' && !otherOk(otherText)) return t('orders.change.describeReason')
  if (diff > 0) return t(held ? 'orders.change.addHeld' : 'orders.change.add', { n: diff })
  if (diff < 0) return t('orders.change.cancel', { n: -diff, reason: reasonText(reason, otherText) })
  return t('orders.change.confirm')
}

/** "2,50", "2.50", "2,5", "2" → integer cents; anything else (empty, negative, 3 decimals, letters) → null. */
export function parseCents(text) {
  const s = String(text ?? '').trim()
  const m = /^(\d{1,6})(?:[.,](\d{1,2}))?$/.exec(s)
  if (!m) return null
  return Number(m[1]) * 100 + Number((m[2] || '').padEnd(2, '0'))
}

/** The line's undiscounted total in cents: what the server allows as the largest discount. */
export const discountLimit = (line) => (line.total || 0) + (line.discount || 0)

/** The smallest family number the table does not use yet. */
export function nextFamily(families) {
  const used = new Set((families || []).map((f) => f.n))
  let n = 1
  while (used.has(n)) n++
  return n
}

/** Cents that leave the source when `n` of the line move: the line's own total when it moves whole. */
export const moveAmount = (line, n) => (n >= line.quantity ? line.total : line.unit * n)
