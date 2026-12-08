// The round being taken, before it is sent — pure: no Vue, no storage, no clock. Every function returns a NEW draft
// and leaves its argument alone. Money here is a display PREVIEW in integer cents; once a round is sent every figure
// comes from the server's answer.
//
// draft = { lines: [{ key, itemId, family, quantity, hold, note, weight, choiceIds, plain }],
//           families: [n…]   // families added in the draft (the table's own come from the order payload)
//           note, clientKey, inDoubt, seq }
// A `plain` line is one made by tapping a name: further taps on the same item for the same family merge into it.
// A line saved from the options sheet is never plain and never merges.

export const MAX_QUANTITY = 99
export const MIN_WEIGHT = 50
export const MAX_WEIGHT = 20000
export const NOTE_MAX = 255

export function emptyDraft() {
  return { lines: [], families: [], note: '', clientKey: null, inDoubt: false, seq: 0 }
}

const clampQty = (n) => Math.max(0, Math.min(MAX_QUANTITY, Math.trunc(Number(n) || 0)))
const withLines = (draft, lines, extra = {}) => ({ ...draft, ...extra, lines })
const nextKey = (draft) => ({ key: `l${draft.seq + 1}`, seq: draft.seq + 1 })

/** One more of `item` for `family`, merged into the plain line for that item and family if there is one. */
export function addPlain(draft, item, family) {
  const i = draft.lines.findIndex((l) => l.plain && l.itemId === item.id && l.family === family)
  if (i >= 0) {
    const lines = draft.lines.slice()
    lines[i] = { ...lines[i], quantity: clampQty(lines[i].quantity + 1) }
    return withLines(draft, lines)
  }
  const { key, seq } = nextKey(draft)
  const line = { key, itemId: item.id, family, quantity: 1, hold: false, note: '', weight: null, choiceIds: [], plain: true }
  return withLines(draft, [...draft.lines, line], { seq })
}

/** One less of the plain line for `item` and `family`; the line goes at 0. */
export function removePlain(draft, item, family) {
  const line = draft.lines.find((l) => l.plain && l.itemId === item.id && l.family === family)
  return line ? updateLine(draft, line.key, { quantity: line.quantity - 1 }) : draft
}

/** The plain line for `item` and `family`, or null. */
export const plainLineOf = (draft, item, family) => draft.lines.find((l) => l.plain && l.itemId === item.id && l.family === family) || null

/** A line saved from the options sheet: always a line of its own. */
export function addConfigured(draft, { item, family, quantity = 1, hold = false, note = '', weight = null, choiceIds = [] }) {
  const qty = clampQty(quantity)
  if (qty < 1) return draft
  const { key, seq } = nextKey(draft)
  const line = { key, itemId: item.id, family, quantity: qty, hold: Boolean(hold), note: String(note || '').trim().slice(0, NOTE_MAX), weight: weight ?? null, choiceIds: [...choiceIds], plain: false }
  return withLines(draft, [...draft.lines, line], { seq })
}

/**
 * Patch one line. A quantity below 1 removes it. Changing anything but the quantity or family (choices, note, weight,
 * hold) makes it a configured line, so later taps on the name no longer merge into it.
 */
export function updateLine(draft, key, patch) {
  const i = draft.lines.findIndex((l) => l.key === key)
  if (i < 0) return draft
  const next = { ...draft.lines[i], ...patch }
  if ('quantity' in patch) next.quantity = clampQty(patch.quantity)
  if ('note' in patch) next.note = String(patch.note || '').trim().slice(0, NOTE_MAX)
  if ('choiceIds' in patch) next.choiceIds = [...patch.choiceIds]
  if (['choiceIds', 'note', 'weight', 'hold'].some((k) => k in patch)) next.plain = false
  if (next.quantity < 1) return removeLine(draft, key)
  const lines = draft.lines.slice()
  lines[i] = next
  return withLines(draft, lines)
}

export function removeLine(draft, key) {
  return withLines(draft, draft.lines.filter((l) => l.key !== key))
}

export function toggleHold(draft, key) {
  const line = draft.lines.find((l) => l.key === key)
  return line ? updateLine(draft, key, { hold: !line.hold }) : draft
}

/**
 * Charge `quantity` units of a line to `family`. All of it moves the line; part of it SPLITS the line (the rest stays
 * where it was). Units of a plain line land on the target family's plain line for that item when there is one.
 */
export function reassign(draft, key, quantity, family) {
  const i = draft.lines.findIndex((l) => l.key === key)
  if (i < 0) return draft
  const src = draft.lines[i]
  const n = Math.max(1, Math.min(src.quantity, Math.trunc(Number(quantity) || 0)))
  if (src.family === family) return draft
  const lines = draft.lines.slice()
  const j = src.plain ? lines.findIndex((l) => l.plain && l.itemId === src.itemId && l.family === family) : -1
  let seq = draft.seq
  if (j >= 0) {
    lines[j] = { ...lines[j], quantity: clampQty(lines[j].quantity + n) }
    if (n >= src.quantity) lines.splice(i, 1)
    else lines[i] = { ...src, quantity: src.quantity - n }
  } else if (n >= src.quantity) {
    lines[i] = { ...src, family }
  } else {
    seq += 1
    lines[i] = { ...src, quantity: src.quantity - n }
    lines.splice(i + 1, 0, { ...src, key: `l${seq}`, family, quantity: n, choiceIds: [...src.choiceIds] })
  }
  return withLines(draft, lines, { seq })
}

/** Every family the round can be charged to: the table's, the draft's own and its lines', ascending. */
export function familiesOf(draft, existingFamilies = []) {
  const set = new Set([1, ...existingFamilies, ...draft.families, ...draft.lines.map((l) => l.family)])
  return [...set].filter((n) => Number.isInteger(n) && n >= 1).sort((a, b) => a - b)
}

/** Add the next unused family number. Returns `{ draft, family }`. */
export function addFamily(draft, existingFamilies = []) {
  const used = familiesOf(draft, existingFamilies)
  let family = 1
  while (used.includes(family)) family++
  return { draft: { ...draft, families: [...draft.families, family] }, family }
}

// ── money (display preview, integer cents) ───────────────────────────────────────────────────────────────────────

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

const asIndex = (menu) => (menu instanceof Map ? menu : indexMenu(menu))

/** The draft line's own display total, or 0 when its item is not on the menu. */
export function draftLineTotal(line, menu) {
  const hit = asIndex(menu).get(line.itemId)
  return hit ? lineTotal(line.quantity, lineUnit(hit.item, line.choiceIds, line.weight)) : 0
}

/** Σ the lines' display totals, held lines included (they are on the bill). */
export function roundTotal(draft, menu) {
  const index = asIndex(menu)
  return draft.lines.reduce((sum, l) => sum + draftLineTotal(l, index), 0)
}

/** Units: all, to send now, to hold. */
export function counts(draft) {
  let now = 0
  let held = 0
  for (const l of draft.lines) {
    if (l.hold) held += l.quantity
    else now += l.quantity
  }
  return { total: now + held, now, held }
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

/** A tap on the name cannot add a plain line: a required group to pick, or a weight to enter. */
export const needsSheet = (item) => item.priceUnit === 'kg' || (item.optionGroups || []).some((g) => g.required)

/** The POST …/rounds body. Choice ids go back verbatim; `weight` only when there is one. */
export function toBody(draft, clientKey) {
  return {
    clientKey,
    note: String(draft.note || '').trim(),
    lines: draft.lines.map((l) => {
      const out = { itemId: l.itemId, family: l.family, quantity: l.quantity, hold: Boolean(l.hold), note: String(l.note || '').trim(), choiceIds: [...l.choiceIds] }
      if (l.weight != null) out.weight = Number(l.weight)
      return out
    }),
  }
}

// ── stored drafts ────────────────────────────────────────────────────────────────────────────────────────────────

const isInt = (n) => Number.isInteger(n)

/** A stored value that is shaped like a draft (anything else is discarded, never repaired). */
export function isDraftShape(value) {
  if (!value || typeof value !== 'object' || !Array.isArray(value.lines) || !Array.isArray(value.families)) return false
  if (typeof value.note !== 'string' || !isInt(value.seq)) return false
  if (value.clientKey !== null && typeof value.clientKey !== 'string') return false
  if (!value.families.every((n) => isInt(n) && n >= 1)) return false
  return value.lines.every((l) => l && typeof l === 'object' && typeof l.key === 'string' && isInt(l.itemId) && isInt(l.family) && l.family >= 1
    && isInt(l.quantity) && l.quantity >= 1 && l.quantity <= MAX_QUANTITY && typeof l.hold === 'boolean' && typeof l.note === 'string'
    && (l.weight === null || isInt(l.weight)) && Array.isArray(l.choiceIds) && l.choiceIds.every((c) => typeof c === 'string' || isInt(c))
    && typeof l.plain === 'boolean')
}

/** Drop the lines whose item is no longer on the menu. */
export function pruneToMenu(draft, menu) {
  const index = asIndex(menu)
  const lines = draft.lines.filter((l) => index.has(l.itemId))
  return lines.length === draft.lines.length ? draft : withLines(draft, lines)
}
