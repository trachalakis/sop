import { t } from '../../lib/i18n.js'

/** The floor's GraphQL endpoint; `?useCachedResults=true` is the opt-in the other floor apps use for the menu. */
const GRAPHQL_MENU_URL = '/admin/graph-ql?useCachedResults=true'
/** The `Take Out` menu's whole shape in one read. `printers: effectivePrinters` is the alias the floor depends on (inheritance). */
export const MENU_QUERY = `{
  menuSections(menu: "Take Out") {
    id, translations { name, language },
    menuItems: activeMenuItems {
      id, barcode, trackAvailableQuantity, availableQuantity, priceUnit, isDrink, price, translations { name, language }, menuPosition,
      optionGroups { id, title, isRequired, maxChoices, position, choices { id, name, price } },
      extras: allExtras { id, name, price },
      printers: effectivePrinters { id, name, printerAddress }
    }
  }
}`

/** The id of the one group `allExtras` makes when an item has no real groups (it cannot collide with a stored id). */
export const EXTRAS_GROUP_KEY = '__extras'

/**
 * Read the menu: the endpoint takes the RAW body as the query, so this cannot go through the JSON `api` client.
 * Resolves `[{id, name, items: [item]}]` for the categories that have something to sell.
 */
export async function fetchMenu() {
  const response = await fetch(GRAPHQL_MENU_URL, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: MENU_QUERY,
  })
  if (response.status === 401) {
    window.location.assign('/login')
    throw new Error('unauthenticated')
  }
  const body = await response.json().catch(() => null)
  if (!response.ok || !body || body.errors || !body.data) throw new Error('GraphQL request failed')
  return (body.data.menuSections || [])
    .map((s) => ({ id: s.id, name: nameOf(s), items: s.menuItems || [] }))
    .filter((s) => s.items.length > 0)
}

/** A translated name: Greek first (the floor's language), else the first one stored, else the id. */
export function nameOf(thing) {
  const all = thing.translations || []
  const found = all.find((x) => x.language === 'el') || all[0]
  return found && found.name ? found.name : `#${thing.id}`
}

export const isSoldOut = (item) => Boolean(item.trackAvailableQuantity && item.availableQuantity <= 0)
export const isKg = (item) => item.priceUnit === 'kg'
/** Drinks go out with the first drinks course (timing 6), everything else with the first food one, as the legacy page did. */
export const timingOf = (item) => (item.isDrink ? 6 : 1)

// ── option groups ───────────────────────────────────────────────────────────────────────────────────────────────
/**
 * The groups an item is ordered through: its real `optionGroups`, and ONE optional group of every extra that sits in
 * none of them. For an item with no groups at all (today's live data) that is every `allExtras` row, so those items
 * still offer their extras, as one optional group with no cap. Group `key` is the string a selection is keyed by.
 */
export function optionGroupsOf(item) {
  const real = (item.optionGroups || []).filter((g) => (g.choices || []).length > 0)
  const grouped = new Set(real.flatMap((g) => g.choices.map((c) => String(c.id))))
  const loose = (item.extras || []).filter((e) => !grouped.has(String(e.id)))
  const groups = real.map((g) => ({
    key: String(g.id),
    title: g.title,
    required: Boolean(g.isRequired),
    max: g.maxChoices > 0 ? g.maxChoices : g.choices.length,
    choices: g.choices.map(normChoice),
  }))
  if (loose.length) {
    groups.push({ key: EXTRAS_GROUP_KEY, title: t('takeout.new.extras'), required: false, max: loose.length, choices: loose.map(normChoice) })
  }
  return groups
}
const normChoice = (c) => ({ id: String(c.id), name: c.name, price: Number(c.price) || 0 })

/** `selection` is `{ [groupKey]: [choiceId, ...] }`. */
export const chosenIn = (selection, group) => (selection && selection[group.key]) || []

/** The titles of the required groups with nothing chosen. Empty = the item can be added. */
export function requiredMissing(item, selection) {
  return optionGroupsOf(item).filter((g) => g.required && chosenIn(selection, g).length === 0).map((g) => g.title)
}

/** Toggle a choice: a one-choice group swaps (or clears); a many-choice group adds up to its cap and refuses beyond it. */
export function toggleChoice(group, selection, choiceId) {
  const id = String(choiceId)
  const current = chosenIn(selection, group)
  let next
  if (current.includes(id)) next = current.filter((x) => x !== id)
  else if (group.max === 1) next = [id]
  else if (current.length >= group.max) return selection
  else next = [...current, id]
  return { ...selection, [group.key]: next }
}

/** The chosen choices flattened, in the order the groups list them: `[{name, price}]`, which is what the order stores. */
export function extrasOf(item, selection) {
  return optionGroupsOf(item).flatMap((g) => g.choices.filter((c) => chosenIn(selection, g).includes(c.id)).map((c) => ({ name: c.name, price: c.price })))
}

// ── prices ──────────────────────────────────────────────────────────────────────────────────────────────────────
const cents = (n) => Math.round(n * 100) / 100

/**
 * One unit: the item's price (scaled by `weight` in grams for a per-kilo item: 1000 g is the listed price), plus every
 * chosen option's price.
 */
export function linePrice(item, selection, weight = null) {
  let price = Number(item.price) || 0
  if (isKg(item) && weight > 0) price = price * (weight / 1000)
  return cents(price + extrasOf(item, selection).reduce((n, e) => n + e.price, 0))
}

/** A cart line's price: its unit price (its stored extras, not a selection) times quantity. */
export function lineTotal(line) {
  let price = Number(line.menuItem.price) || 0
  if (isKg(line.menuItem) && line.weight > 0) price = price * (line.weight / 1000)
  return cents((price + line.extras.reduce((n, e) => n + e.price, 0)) * line.quantity)
}
export const cartTotal = (lines) => cents(lines.reduce((n, l) => n + lineTotal(l), 0))
export const cartCount = (lines) => lines.reduce((n, l) => n + l.quantity, 0)

// ── the cart ────────────────────────────────────────────────────────────────────────────────────────────────────
const sameExtras = (a, b) => a.length === b.length && a.every((e, i) => e.name === b[i].name && e.price === b[i].price)

/**
 * Put `quantity` of an item into a cart (a new array): onto an existing line when the item, its note, weight and extras
 * all match (the legacy page merged exactly these), else as a new line. A line is
 * `{key, menuItem, quantity, timing, notes, weight, extras: [{name, price}]}`.
 */
export function addToCart(lines, item, { quantity = 1, notes = '', weight = null, extras = [] } = {}, nextKey = () => `l${lines.length + 1}-${item.id}`) {
  const timing = timingOf(item)
  const at = lines.findIndex(
    (l) => String(l.menuItem.id) === String(item.id) && l.timing === timing && l.notes === notes && (l.weight ?? null) === (weight ?? null) && sameExtras(l.extras, extras)
  )
  if (at !== -1) return lines.map((l, i) => (i === at ? { ...l, quantity: l.quantity + quantity } : l))
  return [...lines, { key: nextKey(), menuItem: item, quantity, timing, notes, weight: weight ?? null, extras }]
}

/** Change a line's quantity by `delta`; reaching zero removes it. */
export function stepLine(lines, key, delta) {
  return lines.flatMap((l) => {
    if (l.key !== key) return [l]
    const quantity = l.quantity + delta
    return quantity > 0 ? [{ ...l, quantity }] : []
  })
}

/** The body `POST /take-out/create` reads: `menuItem.id`, `quantity`, `timing`, `notes`, `weight`, `orderEntryExtras`. */
export function createBody(lines, notes, markAsPaid) {
  return {
    notes,
    markAsPaid: Boolean(markAsPaid),
    orderEntries: lines.map((l) => ({
      menuItem: { id: l.menuItem.id },
      quantity: l.quantity,
      timing: l.timing,
      notes: l.notes,
      weight: l.weight,
      orderEntryExtras: l.extras.map((e) => ({ name: e.name, price: e.price })),
    })),
  }
}

/** The same lines as the ticket composer reads them (it needs the item: names, position, price, printers). */
export function printEntriesOf(lines) {
  return lines.map((l) => ({
    quantity: l.quantity,
    family: 1,
    timing: l.timing,
    menuItem: l.menuItem,
    menuItemPrice: l.menuItem.price,
    orderEntryExtras: l.extras.map((e) => ({ name: e.name, price: e.price })),
    notes: l.notes,
    weight: l.weight,
    discount: 0,
  }))
}

/** «2× Γύρος · Πίτα, Τζατζίκι» style option line for a cart row. */
export const optionsText = (line) => [...line.extras.map((e) => e.name), ...(isKg(line.menuItem) && line.weight ? [t('takeout.new.grams', { n: line.weight })] : []), ...(line.notes ? [`«${line.notes}»`] : [])].join(', ')
