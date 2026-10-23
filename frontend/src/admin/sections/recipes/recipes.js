import { t, plural } from '../../lib/i18n.js'
import { normalize } from '../../lib/text.js'

const KINDS = ['dish', 'prep']
// The problems the server reports on an ingredient line. A kind outside this set gets the generic message
// rather than a raw key on screen and an [i18n] warning in the console.
const PROBLEMS = ['missing_base_quantity', 'missing_record', 'cycle', 'zero_yield', 'nested_problem']
const PURCHASE_UNITS = ['kg', 'liters', 'item', 'carton', 'crate', 'bottle', 'pack']

export function kindLabel(kind) {
  return KINDS.includes(kind) ? t(`recipes.kind.${kind}`) : ''
}

export function unitLabel(units, id) {
  return (units.find((u) => u.id === id) || {}).label || ''
}

export const money = (n) => '€' + (Number(n) || 0).toFixed(2).replace('.', ',')

/** 12.5 → "12,5", 1000 → "1000", 0.3333 → "0,333": at most three decimals, comma, no trailing zeros. */
export function quantityText(n) {
  const value = Number(n)
  if (!Number.isFinite(value)) return ''
  return String(Number(value.toFixed(3))).replace('.', ',')
}

/** "12,5" → 12.5, "0" → 0; blank, negative or non-numeric text → null (the field shows an error, nothing is saved). */
export function parseQuantity(text) {
  const s = String(text ?? '').trim()
  if (!/^\d+([.,]\d+)?$/.test(s)) return null
  return Number(s.replace(',', '.'))
}

/** The short unit a recipe is measured in, as written inside a sentence ("g", "τεμ.", "μερίδα"). */
export const shortUnit = (units, id) => {
  if (['g', 'ml', 'pc', 'portion'].includes(id)) return t(`recipes.unitsShort.${id}`)
  return unitLabel(units, id) || id || ''
}

/** The message to show beside a control when a write is refused: the server's own text, or a generic fallback. */
export const errorMessage = (e) => (e && e.message) || t('common.error.generic')

/** For the handlers that toast their own failures: nothing to render, but an unhandled rejection must not escape. */
export const quietly = (promise) => { Promise.resolve(promise).catch(() => {}) }

/**
 * The one pricing rule, written once: a piece is priced per piece, a gram or millilitre per 100 of them,
 * anything else per its own unit. Returns the price to show and the text naming its unit, so the four
 * places that print it (a list row, the cost card, an ingredient line, the picker) only choose a message key.
 * `per` is 'piece', 'per100' or 'whole'.
 */
export function perUnitPrice(unit, perUnitCost, units = []) {
  const cost = Number(perUnitCost) || 0
  const label = shortUnit(units, unit)
  if (unit === 'pc') return { per: 'piece', price: money(cost), unit: label }
  if (unit === 'g' || unit === 'ml') return { per: 'per100', price: money(cost * 100), unit: label }
  return { per: 'whole', price: money(cost), unit: label }
}

const LIST_COST_KEY = { piece: 'piece', per100: 'per100', whole: 'other' }

/** "€2,84 / μερίδα" for a dish, "€0,42 / 100 g" for a g or ml preparation, "€0,30 / τεμ." for a piece. */
export function costText(summary, units = []) {
  const unit = summary.kind === 'dish' ? 'portion' : summary.yieldUnit
  if (unit === 'portion') return t('recipes.list.cost.portion', { price: money(Number(summary.perUnitCost) || 0) })
  const price = perUnitPrice(unit, summary.perUnitCost, units)
  return t(`recipes.list.cost.${LIST_COST_KEY[price.per]}`, { price: price.price, unit: price.unit })
}

const CARD_COST_KEY = { piece: 'perPiece', per100: 'per100', whole: 'perPortion' }

/**
 * The editor's read-only cost card: the server's per-unit cost, shown in the unit the label names
 * ("Κόστος ανά μερίδα" €2,84, "Κόστος ανά 100 g" €0,42, "Κόστος ανά τεμάχιο" €0,35), plus the line
 * under it — the ingredient count for a one-portion dish, the batch price otherwise.
 */
export function costCard(recipe, units = []) {
  const unit = recipe.kind === 'dish' ? 'portion' : recipe.yieldUnit
  const price = perUnitPrice(unit, recipe.perUnitCost, units)
  const sub = recipe.kind === 'dish' && Number(recipe.yield) === 1
    ? plural('recipes.editor.cost.subIngredients', Number(recipe.ingredientCount) || 0)
    : t('recipes.editor.cost.subBatch', { price: money(recipe.batchCost) })
  return { label: t(`recipes.editor.cost.${CARD_COST_KEY[price.per]}`, { unit: price.unit }), value: price.price, sub }
}

/** "4 μερίδες" for a dish, "2000 g ανά παρτίδα" for a preparation. */
export function yieldText(recipe) {
  const n = quantityText(recipe.yield)
  if (recipe.kind === 'dish') return plural('recipes.list.yield.dish', recipe.yield, { n })
  return t('recipes.list.yield.batch', { n, unit: shortUnit([], recipe.yieldUnit) })
}

/** The second line of a list row; red (warn) when the recipe's cost reaches nobody. */
export function listSubline(summary) {
  if (summary.kind === 'dish') {
    const n = summary.menuItemCount
    return n > 0 ? { text: plural('recipes.list.sub.dish', n), warn: false } : { text: t('recipes.list.sub.dishNone'), warn: true }
  }
  const n = summary.usedInCount
  return n > 0 ? { text: plural('recipes.list.sub.prep', n), warn: false } : { text: t('recipes.list.sub.prepNone'), warn: true }
}

const sharePercent = (ingredient) => Math.round((Number(ingredient.shareOfBatch) || 0) * 100)

export const purchaseUnit = (id) => (PURCHASE_UNITS.includes(id) ? t(`recipes.purchaseUnits.${id}`) : id)

/**
 * The line under an ingredient's name: its price and share of the batch cost, or a red problem.
 * A preparation's price per 100 (per piece) is derived from the line itself, so it needs no recipe list.
 */
export function ingredientSubline(ingredient, supplies) {
  if (ingredient.problem) {
    const kind = PROBLEMS.includes(ingredient.problem) ? ingredient.problem : 'unknown'
    return { text: t(`recipes.editor.line.problem.${kind}`), warn: true }
  }
  const share = sharePercent(ingredient)
  const shareOnly = { text: t('recipes.editor.line.share', { share }), warn: false }
  if (ingredient.kind === 'preparation') {
    const quantity = Number(ingredient.quantity) || 0
    if (quantity <= 0) return shareOnly
    // A line's unit is the preparation's own unit, so only 'piece' and 'per100' can come back here.
    const price = perUnitPrice(ingredient.unit, (Number(ingredient.cost) || 0) / quantity)
    const key = price.per === 'piece' ? 'prepPiece' : 'prep'
    return { text: t(`recipes.editor.line.${key}`, { price: price.price, unit: price.unit, share }), warn: false }
  }
  const supply = supplies.find((s) => s.id === ingredient.refId)
  if (!supply || !(Number(supply.price) > 0)) return shareOnly
  return { text: t('recipes.editor.line.supply', { price: money(supply.price), unit: purchaseUnit(supply.priceUnit), share }), warn: false }
}

const BAND_EPSILON = 1e-9

/**
 * Food cost as a fraction of the menu price: up to 35% good, up to 45% warn, above that bad.
 * An unknown price (null) has no band: its chip reads "—" and must not sit amber next to the dishes that are slipping.
 */
export function foodCostBand(fraction) {
  if (fraction === null || fraction === undefined || Number.isNaN(Number(fraction))) return 'default'
  if (fraction <= 0.35 + BAND_EPSILON) return 'good'
  if (fraction <= 0.45 + BAND_EPSILON) return 'warn'
  return 'bad'
}

/** "32% food cost", or "—" when the menu price is 0 and there is nothing to divide by. */
export function foodCostText(fraction) {
  if (fraction === null || fraction === undefined || Number.isNaN(Number(fraction))) return t('recipes.fc.none')
  return t('recipes.fc.chip', { n: Math.round(fraction * 100) })
}

/** Active non-drink menu items with no recipe: the ones whose cost is unknown to the reports (drinks would be noise). */
export function unlinkedCount(menuItems) {
  return menuItems.filter((item) => !item.isDrink && (item.recipeId === null || item.recipeId === undefined)).length
}

export function summaryText({ recipes, menuItems }) {
  const dishes = recipes.filter((r) => r.kind === 'dish').length
  const preps = recipes.filter((r) => r.kind === 'prep').length
  const base = t('recipes.summary.line', {
    dishes: plural('recipes.summary.dishes', dishes),
    preps: plural('recipes.summary.preps', preps),
  })
  const unlinked = unlinkedCount(menuItems)
  return unlinked > 0 ? base + plural('recipes.summary.unlinked', unlinked) : base
}

/** Recipes of the given kind ('all', 'dish' or 'prep') whose name contains the query, ignoring accents and case. */
export function searchRecipes(recipes, q, filter = 'all') {
  const needle = normalize(q)
  return recipes.filter((r) => (filter === 'all' || r.kind === filter) && (needle === '' || normalize(r.name).includes(needle)))
}
