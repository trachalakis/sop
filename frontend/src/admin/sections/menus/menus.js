import { t } from '../../lib/i18n.js'
import { normalize } from '../../lib/text.js'

export { moveInList } from '../../lib/list.js'
export { normalize } from '../../lib/text.js'

let keySeq = 0
/** Client-only key for v-for over draft groups/choices (the API has no ids for unsaved rows). */
export function nextKey() { return `k${++keySeq}` }

/**
 * A language's short label: "en_EN" → "EN". When another language in the list shares those two letters
 * — pt_PT beside pt_BR — the whole locale is shown instead ("PT-PT", "PT-BR"), because the point of keying
 * on the row is that the two are not the same language.
 */
export function langLabel(code, languages = []) {
  const locale = String(code || '')
  const short = locale.slice(0, 2).toUpperCase()
  // Counts the OTHER languages sharing those two letters, so the answer does not depend on `code` itself
  // being one of `languages`.
  const sharing = languages.filter((l) => String(l.code || '') !== locale && String(l.code || '').slice(0, 2).toUpperCase() === short).length
  return sharing >= 1 ? locale.toUpperCase().replace('_', '-') : short
}

/** `languageId` keys `translations`: numbers index the payload's string keys without conversion. */
export function nameOf(record, languageId) {
  const tr = record && record.translations ? record.translations[languageId] : null
  return tr && tr.name ? tr.name : ''
}

export function descriptionOf(item, languageId) {
  const tr = item && item.translations ? item.translations[languageId] : null
  return tr && tr.description ? tr.description : ''
}

export function typeLabel(menuType) { return t(`menus.types.${menuType}`) }

/** The tab's second line: the note when set, else the type label. */
export function tabNote(menu) { return menu.note || typeLabel(menu.menuType) }

export function formatPrice(price) {
  return '€' + (Number(price) || 0).toFixed(2).replace('.', ',')
}

/** "12,50" style text for inputs. */
export function priceText(price) { return (Number(price) || 0).toFixed(2).replace('.', ',') }

/** Number or null: digits with an optional comma/dot and up to two decimals. */
export function parsePrice(text) {
  const s = String(text ?? '').trim()
  if (!/^\d+([.,]\d{1,2})?$/.test(s)) return null
  return Number(s.replace(',', '.'))
}

/**
 * A choice's price: like parsePrice, but it may be negative — a choice can take money OFF the item («μισή μερίδα»
 * −3,50). The typographic minus (−) a phone keyboard or a paste may give is read as a minus.
 */
export function parseChoicePrice(text) {
  const s = String(text ?? '').trim().replace('−', '-')
  if (!/^-?\d+([.,]\d{1,2})?$/.test(s)) return null
  return Number(s.replace(',', '.'))
}

export function printerNames(ids, printers) {
  return (ids || []).map((id) => (printers.find((p) => p.id === id) || {}).name).filter(Boolean).join(', ')
}

/**
 * The category's own default - `ownPrinterIds`, what an item with no printers of its own prints to. NEVER the
 * section's `printerIds`: that is the union of its items' routes, read-only, and on day one it is full while every
 * default is empty.
 */
export function sectionDefaultIds(sections, sectionId) {
  const section = (sections || []).find((s) => s.id === sectionId)
  return section && section.ownPrinterIds ? section.ownPrinterIds : []
}

/** Rows for the current category filter (all rows when no category is chosen). */
export function visibleItems(items, { catId = null }) {
  return items.filter((item) => catId === null || item.sectionId === catId)
}

export function optionChips(item) {
  const groups = item.optionGroups || []
  const required = groups.filter((g) => g.isRequired).length
  const optional = groups.length - required
  const chips = []
  if (required > 0) chips.push({ tone: 'amber', text: t('menus.list.required', { n: required }) })
  if (optional > 0) chips.push({ tone: 'default', text: t('menus.list.optional', { n: optional }) })
  return chips.length > 0 ? chips : [{ tone: 'default', text: t('menus.list.none') }]
}

/** ctx: { languages, defaultLanguageId, printers, sections, sectionNames }. Parts in the spec's order, joined by " · ". */
export function itemSubline(item, ctx) {
  const parts = []
  if (!item.isActive) parts.push(t('menus.list.hidden'))
  const missing = ctx.languages.filter((l) => l.id !== ctx.defaultLanguageId && !nameOf(item, l.id)).map((l) => langLabel(l.code, ctx.languages))
  if (missing.length > 0) parts.push(t('menus.list.missingName', { lang: missing.join('/') }))
  if (item.printerIds && item.printerIds.length > 0) parts.push(t('menus.list.prints', { names: printerNames(item.printerIds, ctx.printers) }))
  else {
    // No list of its own: it prints to its category's default (empty on day one, and then the line stays silent).
    const inherited = printerNames(sectionDefaultIds(ctx.sections, item.sectionId), ctx.printers)
    if (inherited !== '') parts.push(t('menus.list.printsInherited', { names: inherited }))
  }
  parts.push(descriptionOf(item, ctx.defaultLanguageId) || t('menus.list.noDescription'))
  return parts.filter(Boolean).join(' · ')
}

/** "EN ✓ · DE λείπει" over the non-default languages. */
export function languageSummary(translations, languages, defaultLanguageId) {
  return languages
    .filter((l) => l.id !== defaultLanguageId)
    .map((l) => `${langLabel(l.code, languages)} ${translations[l.id] && translations[l.id].name ? t('menus.translations.ok') : t('menus.translations.missing')}`)
    .join(' · ')
}

export function catalogueText({ catName, menuName, n }) {
  if (catName) return t('menus.list.catTitle', { cat: catName, n })
  return t('menus.list.allTitle', { menu: menuName, n })
}

function orderKey(x, sectionOrder) {
  // Inactive items sink to the bottom of their section, whatever their position.
  return [sectionOrder.get(x.sectionId) ?? Number.MAX_SAFE_INTEGER, x.isActive === false ? 1 : 0, x.position ?? Number.MAX_SAFE_INTEGER, x.id ?? Number.MAX_SAFE_INTEGER]
}

function keyAfter(a, b) {
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return a[i] > b[i]
  return false
}

/** A copy ordered by section position, then active-before-inactive, then item position, id; unknown sections last. */
export function sortItems(items, sections) {
  const order = new Map(sections.map((s) => [s.id, s.position]))
  return [...items].sort((a, b) => {
    const ka = orderKey(a, order)
    const kb = orderKey(b, order)
    return keyAfter(ka, kb) ? 1 : keyAfter(kb, ka) ? -1 : 0
  })
}

/** Replaces or inserts `saved`, keeping the list ordered by section position, active-first, item position, id. */
export function insertItemInOrder(items, saved, sections) {
  const rest = items.filter((x) => x.id !== saved.id)
  const order = new Map(sections.map((s) => [s.id, s.position]))
  const mine = orderKey(saved, order)
  const index = rest.findIndex((x) => keyAfter(orderKey(x, order), mine))
  if (index === -1) return [...rest, saved]
  return [...rest.slice(0, index), saved, ...rest.slice(index)]
}

/** Replaces every item of `sectionId` with `run` (in run order) at the place the first of them held. */
export function replaceSectionRun(items, sectionId, run) {
  const out = []
  let done = false
  for (const x of items) {
    if (x.sectionId !== sectionId) { out.push(x); continue }
    if (!done) { out.push(...run); done = true }
  }
  if (!done) out.push(...run)
  return out
}

/** Server order: active first, then by name. */
export function sortMenus(menus) {
  return [...menus].sort((a, b) => (a.isActive === b.isActive ? a.name.localeCompare(b.name, 'el') : a.isActive ? -1 : 1))
}

/** A list summary computed from a detail payload. `itemCount` is every item (there is no hidden subset to split out). */
export function summaryOf(detail) {
  return {
    id: detail.id, name: detail.name, note: detail.note, menuType: detail.menuType, isActive: detail.isActive,
    sectionCount: detail.sections.length, itemCount: detail.items.length,
  }
}

/* ---------- option groups ---------- */

export function newChoice() { return { key: nextKey(), name: '', price: '' } }

export function newGroup() { return { key: nextKey(), title: '', isRequired: false, maxChoices: 1, choices: [newChoice()] } }

export function groupsFromApi(groups) {
  return (groups || []).map((g) => ({
    key: nextKey(), title: g.title, isRequired: !!g.isRequired, maxChoices: g.maxChoices || 1,
    choices: (g.choices || []).map((c) => ({ key: nextKey(), name: c.name, price: priceText(c.price) })),
  }))
}

export function groupsToInput(groups) {
  return groups.map((g) => ({
    title: g.title.trim(), isRequired: !!g.isRequired, maxChoices: Number(g.maxChoices) || 1,
    choices: g.choices.filter((c) => c.name.trim() !== '').map((c) => ({ name: c.name.trim(), price: parseChoicePrice(c.price === '' ? '0' : c.price) ?? 0 })),
  }))
}

/** null when every group has a title and at least one named choice with a valid (or empty) price. */
export function groupProblem(groups) {
  for (const g of groups) {
    if (!g.title || g.title.trim() === '') return 'title'
    const named = g.choices.filter((c) => c.name && c.name.trim() !== '')
    if (named.length === 0) return 'choice'
    if (named.some((c) => c.price !== '' && parseChoicePrice(c.price) === null)) return 'choice'
  }
  return null
}

/* ---------- item drafts ---------- */

function translationsDraft(record, languages, withDescription) {
  const out = {}
  for (const l of languages) {
    const tr = record && record.translations ? record.translations[l.id] || {} : {}
    out[l.id] = withDescription ? { name: tr.name || '', description: tr.description || '' } : { name: tr.name || '' }
  }
  return out
}

export function itemDraft(item, { sectionId, languages }) {
  if (!item) {
    return {
      id: null, sectionId, translations: translationsDraft(null, languages, true), price: '', priceUnit: 'item',
      isActive: true, inStock: true, printerIds: [], optionGroups: [], vatRateId: null,
    }
  }
  return {
    id: item.id, sectionId: item.sectionId, translations: translationsDraft(item, languages, true), price: priceText(item.price),
    priceUnit: item.priceUnit || 'item', isActive: !!item.isActive, inStock: !!item.inStock,
    printerIds: [...(item.printerIds || [])],
    optionGroups: groupsFromApi(item.optionGroups),
    // One of the VAT rates listed on the Settings page, or null for none.
    vatRateId: item.vatRateId ?? null,
  }
}

/** The first thing blocking a save: 'name' | 'price' | 'group' | null. */
export function itemDraftProblem(draft, defaultLanguageId) {
  if (!draft.translations[defaultLanguageId] || draft.translations[defaultLanguageId].name.trim() === '') return 'name'
  if (parsePrice(draft.price) === null) return 'price'
  if (groupProblem(draft.optionGroups) !== null) return 'group'
  return null
}

/** The full ItemInput body. Never includes the advanced fields (barcode, fiscal, drink, quantity). */
export function itemInput(draft) {
  // Object.entries gives the ids back as strings; the API parses a numeric key as the language id.
  const translations = {}
  for (const [languageId, tr] of Object.entries(draft.translations)) {
    translations[languageId] = { name: tr.name.trim(), description: tr.description && tr.description.trim() !== '' ? tr.description.trim() : null }
  }
  return {
    sectionId: draft.sectionId,
    translations,
    price: parsePrice(draft.price),
    priceUnit: draft.priceUnit,
    isActive: !!draft.isActive,
    inStock: !!draft.inStock,
    // The item's own printers, full stop. The inheritance flag is gone: inheritance is not real at print time
    // (ruling 17), and a flag that blanked this list on save would have been that fiction in the data.
    printerIds: [...draft.printerIds],
    optionGroups: groupsToInput(draft.optionGroups),
    vatRateId: draft.vatRateId ?? null,
  }
}

/** "Φαγητό · 13%": a VAT rate as the item drawer lists it. The percentage keeps its decimals only when it has any. */
export const vatRateLabel = (rate) => `${rate.name} · ${String(rate.rate).replace('.', ',')}%`

/* ---------- section drafts ---------- */

export function sectionDraft(section, languages) {
  return {
    id: section.id, translations: translationsDraft(section, languages, false),
    // The category's OWN default - what an item with no printers of its own inherits. Not section.printerIds, which
    // is the items' derived union and has nothing to seed from.
    ownPrinterIds: [...(section.ownPrinterIds || [])],
    // What the default was when this draft was seeded, so sectionInput() can tell an edit from a bystander.
    savedOwnPrinterIds: [...(section.ownPrinterIds || [])],
    optionGroups: groupsFromApi(section.optionGroups),
  }
}

/**
 * `ownPrinterIds` is the category's own default and the one routing field this body can write, replaced wholesale
 * (`[]` clears it). It is sent ONLY when the draft differs from the value it was seeded with (`savedOwnPrinterIds`,
 * compared as a set: the API publishes the list in name order, so order is not a difference). A body without the key
 * leaves the list alone, so fixing a typo in a name from a tab opened before someone else set the default cannot
 * clear it; a deliberate edit, including a deliberate clear, still differs from its seed and flows.
 *
 * It touches `menu_sections_printers` only, never an item. `printerIds` is deliberately never sent: it is the items'
 * derived union (with `partialPrinterIds`), output-only, and the API ignores it.
 */
export function sectionInput(draft) {
  const translations = {}
  for (const [languageId, tr] of Object.entries(draft.translations)) translations[languageId] = { name: tr.name.trim() }
  const body = { translations, optionGroups: groupsToInput(draft.optionGroups) }
  const saved = new Set(draft.savedOwnPrinterIds || [])
  const now = new Set(draft.ownPrinterIds)
  const changed = saved.size !== now.size || [...now].some((id) => !saved.has(id))
  if (changed) body.ownPrinterIds = [...draft.ownPrinterIds]
  return body
}

/** How many active items lack at least one of the given group titles (case- and accent-insensitive). */
export function itemsMissingGroups(groupTitles, items) {
  const wanted = groupTitles.map(normalize).filter(Boolean)
  if (wanted.length === 0) return 0
  return items.filter((i) => i.isActive !== false).filter((i) => {
    const have = new Set((i.optionGroups || []).map((g) => normalize(g.title)))
    return wanted.some((w) => !have.has(w))
  }).length
}
