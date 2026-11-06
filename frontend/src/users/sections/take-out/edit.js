import { entryPrice } from './useTakeoutPrint.js'

// The editor's model of a placed order. A line can be changed three ways and no more -- cancel units (with a reason),
// discount (with a reason), and nothing that adds a brand-new line -- and the whole point of this file is that each of
// them is exactly what `POST /take-out/update` (UpdateOrder) reads:
//
//  - a quantity only ever goes DOWN, by cancelling units: one `OrderEntryCancellation` row per unit (the reports price a
//    cancelled unit per row), each carrying the reason; UpdateOrder resets the line's discount when it adds one;
//  - a discount is an amount in euros and a reason; 'ON_THE_HOUSE' is the legacy key for "the house's treat".
//
// The functions are pure: they take a line and answer the changed line.

/** The reason key the legacy page and the reports know for a line given away. */
export const ON_THE_HOUSE = 'ON_THE_HOUSE'

const round2 = (n) => Math.round(n * 100) / 100

/** The order as loaded, with each line remembering what it started as (`base`) and the cancellations added this edit. */
export function draftOf(order) {
  return {
    id: order.id,
    ticketNumber: order.ticketNumber,
    groups: (order.orderEntryGroups || []).map((group) => ({
      id: group.id,
      createdAt: group.createdAt,
      notes: group.notes || '',
      entries: (group.orderEntries || []).map((entry) => ({
        ...entry,
        discount: entry.discount || 0,
        discountReason: entry.discountReason || '',
        orderEntryExtras: entry.orderEntryExtras || [],
        orderEntryCancellations: entry.orderEntryCancellations || [],
        added: [],
        base: { quantity: entry.quantity, discount: entry.discount || 0, discountReason: entry.discountReason || '' },
      })),
    })),
  }
}

/** A line's price before its discount, and after it. */
export const grossOf = (entry) => entryPrice({ ...entry, discount: 0 })
export const priceOf = (entry) => entryPrice(entry)
export const totalOf = (draft) => round2(draft.groups.reduce((n, g) => n + g.entries.reduce((m, e) => m + priceOf(e), 0), 0))

/** Cancel `n` units of a line (never more than remain) for `reason`: one row each, and the discount is reset. */
export function cancelUnits(entry, n, reason) {
  const units = Math.max(0, Math.min(n, entry.quantity))
  if (units === 0) return entry
  return {
    ...entry,
    quantity: entry.quantity - units,
    added: [...entry.added, ...Array.from({ length: units }, () => reason)],
    discount: 0,
    discountReason: '',
  }
}

/** Undo this edit's most recent cancellation. Earlier, saved cancellations are history and stay. */
export function restoreUnit(entry) {
  if (entry.added.length === 0) return entry
  const added = entry.added.slice(0, -1)
  const back = { ...entry, quantity: entry.quantity + 1, added }
  // the discount was reset by the first cancellation; the last one undone gives it back
  return added.length === 0 ? { ...back, discount: entry.base.discount, discountReason: entry.base.discountReason } : back
}

/** Set a line's discount, clamped to what the line is worth; an amount of zero is no discount, so no reason. */
export function withDiscount(entry, amount, reason) {
  const value = Math.max(0, Math.min(round2(Number(amount) || 0), grossOf(entry)))
  return { ...entry, discount: value, discountReason: value > 0 ? reason : '' }
}

export const isChanged = (entry) =>
  entry.added.length > 0 || entry.quantity !== entry.base.quantity || entry.discount !== entry.base.discount || entry.discountReason !== entry.base.discountReason

export const isDirty = (draft) => draft.groups.some((g) => g.entries.some(isChanged))

/**
 * The body of `POST /take-out/update?id=`. Only the lines that changed travel, so a save cannot overwrite a colleague's
 * edit of another line with stale figures. New cancellations carry no `id` (that is how UpdateOrder tells them from the
 * ones already stored).
 */
export function updateBody(draft) {
  const orderEntryGroups = draft.groups
    .map((group) => ({
      id: group.id,
      orderEntries: group.entries.filter(isChanged).map((e) => ({
        id: e.id,
        quantity: e.quantity,
        discount: e.discount,
        discountReason: e.discountReason,
        orderEntryCancellations: e.added.map((cancellationReason) => ({ cancellationReason })),
      })),
    }))
    .filter((group) => group.orderEntries.length > 0)
  return { order: { id: draft.id, orderEntryGroups } }
}
