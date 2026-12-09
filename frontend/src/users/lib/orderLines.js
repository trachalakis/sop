// The pure line arithmetic and rules shared by the waiter Orders app's draft round and the My orders cart (moved out
// of sections/orders/draft.js, which re-exports them). Money is a display PREVIEW in integer cents: once an order is
// sent every figure comes from the server's answer.

export const MAX_QUANTITY = 99
export const MIN_WEIGHT = 50
export const MAX_WEIGHT = 20000
export const NOTE_MAX = 255

/**
 * One unit as `OrderEntry::getPrice()` prices it: the item's price, scaled by weight (grams / 1000) when there is
 * one, then plus each chosen option's price (options are not weight-scaled). May be fractional; lineTotal rounds.
 */
export function lineUnit(item, choiceIds = [], weight = null) {
  let unit = item.price || 0
  if (weight != null && weight !== '' && Number(weight) > 0) unit = (unit * Number(weight)) / 1000
  const picked = new Set((choiceIds || []).map(String))
  for (const group of item.optionGroups || []) {
    for (const choice of group.choices || []) if (picked.has(String(choice.id))) unit += choice.price || 0
  }
  return unit
}

/** quantity × unit, rounded half up to 10 cents — PHP's `round(quantity * unitEuros, 1)`. */
export function lineTotal(quantity, unit) {
  return Math.round((quantity * unit) / 10 + 1e-9) * 10
}

/** id → { item, section } over a menu payload. */
export function indexMenu(menu) {
  const index = new Map()
  for (const section of (menu && menu.sections) || []) {
    for (const item of section.items || []) index.set(item.id, { item, section })
  }
  return index
}

/** Weight is required for a `kg` item: whole grams 50–20000. */
export function weightValid(weight) {
  const n = Number(weight)
  return weight !== null && weight !== '' && Number.isInteger(n) && n >= MIN_WEIGHT && n <= MAX_WEIGHT
}

/**
 * What blocks saving this item with these choices: the title of the first required group with nothing picked, or
 * 'weight' for a `kg` item without a valid weight, else null. (The server requires one pick per required group.)
 */
export function missingFor(item, choiceIds = [], weight = null) {
  const picked = new Set((choiceIds || []).map(String))
  for (const group of item.optionGroups || []) {
    if (group.required && !(group.choices || []).some((c) => picked.has(String(c.id)))) return group.title
  }
  if (item.priceUnit === 'kg' && !weightValid(weight)) return 'weight'
  return null
}
