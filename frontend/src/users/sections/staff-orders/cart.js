import { MAX_QUANTITY, NOTE_MAX, lineUnit, lineTotal, indexMenu } from '../../lib/orderLines.js'

// The My orders cart — pure: no Vue, no storage, no clock. Every function returns a NEW cart and leaves its argument
// alone. Money here is a display PREVIEW in integer cents (the waiter app's line arithmetic, lib/orderLines.js); once
// an order is sent every figure comes from the server's answer.
//
// cart = { lines: [{ key, itemId, quantity, note, weight, choiceIds, plain }], note, clientKey, inDoubt, seq }
// A `plain` line is one made by tapping a name or its "+": further taps on the same item merge into it. A line saved
// from the options sheet is never plain and never merges. There is no family and no hold: a staff order is one
// round at family 1, sent now, and the body never carries either key.

export function emptyCart() {
  return { lines: [], note: '', clientKey: null, inDoubt: false, seq: 0 }
}

const clampQty = (n) => Math.max(0, Math.min(MAX_QUANTITY, Math.trunc(Number(n) || 0)))
const cleanNote = (s) => String(s || '').trim().slice(0, NOTE_MAX)
const withLines = (cart, lines, extra = {}) => ({ ...cart, ...extra, lines })
const nextKey = (cart) => ({ key: `l${cart.seq + 1}`, seq: cart.seq + 1 })
const asIndex = (menu) => (menu instanceof Map ? menu : indexMenu(menu))

/** An item that cannot be added with a tap: it has option groups to choose from, or is sold by weight. */
export const opensSheet = (item) => item.priceUnit === 'kg' || (item.optionGroups || []).length > 0

/** The plain line of `item`, or null. */
export const plainLineOf = (cart, item) => cart.lines.find((l) => l.plain && l.itemId === item.id) || null

/** The lines of `item` saved from the options sheet. */
export const configuredLinesOf = (cart, item) => cart.lines.filter((l) => !l.plain && l.itemId === item.id)

/** One more of `item`, merged into its plain line if there is one. An out-of-stock item, or one that needs the sheet, is refused. */
export function addPlain(cart, item) {
  if (!item || item.outOfStock || opensSheet(item)) return cart
  const i = cart.lines.findIndex((l) => l.plain && l.itemId === item.id)
  if (i >= 0) {
    const lines = cart.lines.slice()
    lines[i] = { ...lines[i], quantity: clampQty(lines[i].quantity + 1) }
    return withLines(cart, lines)
  }
  const { key, seq } = nextKey(cart)
  return withLines(cart, [...cart.lines, { key, itemId: item.id, quantity: 1, note: '', weight: null, choiceIds: [], plain: true }], { seq })
}

/** One less of the plain line of `item`; the line goes at 0. */
export function removePlain(cart, item) {
  const line = plainLineOf(cart, item)
  return line ? updateLine(cart, line.key, { quantity: line.quantity - 1 }) : cart
}

/** A line saved from the options sheet: always a line of its own. An out-of-stock item is refused. */
export function addConfigured(cart, { item, quantity = 1, note = '', weight = null, choiceIds = [] }) {
  const qty = clampQty(quantity)
  if (!item || item.outOfStock || qty < 1) return cart
  const { key, seq } = nextKey(cart)
  const line = { key, itemId: item.id, quantity: qty, note: cleanNote(note), weight: weight ?? null, choiceIds: [...choiceIds], plain: false }
  return withLines(cart, [...cart.lines, line], { seq })
}

/** Patch one line (quantity, note, weight, choiceIds). A quantity below 1 removes it. */
export function updateLine(cart, key, patch) {
  const i = cart.lines.findIndex((l) => l.key === key)
  if (i < 0) return cart
  const next = { ...cart.lines[i] }
  if ('quantity' in patch) next.quantity = clampQty(patch.quantity)
  if ('note' in patch) next.note = cleanNote(patch.note)
  if ('weight' in patch) next.weight = patch.weight ?? null
  if ('choiceIds' in patch) next.choiceIds = [...patch.choiceIds]
  if (next.quantity < 1) return removeLine(cart, key)
  const lines = cart.lines.slice()
  lines[i] = next
  return withLines(cart, lines)
}

export function removeLine(cart, key) {
  return withLines(cart, cart.lines.filter((l) => l.key !== key))
}

/** An empty cart: lines, note and key all go (a new cart is a new order, with a new key). */
export const clear = () => emptyCart()

/** Units in the cart. */
export const count = (cart) => cart.lines.reduce((n, l) => n + l.quantity, 0)

/** One line's display total, or 0 when its item is not on the menu. */
export function lineTotalOf(line, menu) {
  const hit = asIndex(menu).get(line.itemId)
  return hit ? lineTotal(line.quantity, lineUnit(hit.item, line.choiceIds, line.weight)) : 0
}

/** Σ the lines' display totals, each rounded to 10 cents as the server rounds a line. */
export function total(cart, menu) {
  const index = asIndex(menu)
  return cart.lines.reduce((sum, l) => sum + lineTotalOf(l, index), 0)
}

/**
 * The bottom bar's cart line: `{ count, parts }` where `parts` is one «2× Name» / «Name» per item, in the order the
 * items were first added (an item's plain and configured lines are counted together).
 */
export function summary(cart, menu) {
  const index = asIndex(menu)
  const byItem = new Map()
  for (const l of cart.lines) byItem.set(l.itemId, (byItem.get(l.itemId) || 0) + l.quantity)
  const parts = [...byItem].map(([id, n]) => {
    const hit = index.get(id)
    const name = hit ? hit.item.name : '?'
    return n > 1 ? `${n}× ${name}` : name
  })
  return { count: count(cart), parts }
}

/** The POST /users-app/api/orders body. Choice ids go back verbatim; `weight` only when there is one; never `family` or `hold`. */
export function toBody(cart, note = cart.note, clientKey = cart.clientKey) {
  return {
    clientKey,
    note: cleanNote(note),
    lines: cart.lines.map((l) => {
      const out = { itemId: l.itemId, quantity: l.quantity, note: cleanNote(l.note), choiceIds: [...l.choiceIds] }
      if (l.weight != null) out.weight = Number(l.weight)
      return out
    }),
  }
}

// ── stored carts ─────────────────────────────────────────────────────────────────────────────────────────────────

const isInt = (n) => Number.isInteger(n)

/** A stored value shaped like a cart (anything else is discarded, never repaired). */
export function isCartShape(value) {
  if (!value || typeof value !== 'object' || !Array.isArray(value.lines)) return false
  if (typeof value.note !== 'string' || !isInt(value.seq)) return false
  if (value.clientKey !== null && typeof value.clientKey !== 'string') return false
  return value.lines.every((l) => l && typeof l === 'object' && typeof l.key === 'string' && isInt(l.itemId)
    && isInt(l.quantity) && l.quantity >= 1 && l.quantity <= MAX_QUANTITY && typeof l.note === 'string'
    && (l.weight === null || isInt(l.weight)) && Array.isArray(l.choiceIds) && l.choiceIds.every((c) => typeof c === 'string' || isInt(c))
    && typeof l.plain === 'boolean')
}

/** Drop the lines whose item is no longer on the menu; a cart left empty (and not in doubt) loses its key too. */
export function pruneToMenu(cart, menu) {
  const index = asIndex(menu)
  const lines = cart.lines.filter((l) => index.has(l.itemId))
  if (lines.length === cart.lines.length) return cart
  if (!lines.length && !cart.inDoubt) return { ...cart, lines, clientKey: null }
  return withLines(cart, lines)
}
