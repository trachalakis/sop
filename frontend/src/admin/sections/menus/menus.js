import { t } from '../../lib/i18n.js'

export { moveInList } from '../../lib/list.js'

let keySeq = 0
/** Client-only key for v-for over draft groups/choices (the API has no ids for unsaved rows). */
export function nextKey() { return `k${++keySeq}` }

/** "en" → "EN". */
export function langLabel(code) { return String(code).slice(0, 2).toUpperCase() }

export function nameOf(record, lang) {
  const tr = record && record.translations ? record.translations[lang] : null
  return tr && tr.name ? tr.name : ''
}

export function descriptionOf(item, lang) {
  const tr = item && item.translations ? item.translations[lang] : null
  return tr && tr.description ? tr.description : ''
}

/** Lower-cases and strips accents so "σαλατα" matches "Σαλάτα". */
export function normalize(text) {
  return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ς/g, 'σ').trim()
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

export function printerNames(ids, printers) {
  return (ids || []).map((id) => (printers.find((p) => p.id === id) || {}).name).filter(Boolean).join(', ')
}

/** Rows for the current filters. A search ignores the category; archived rows only with showArchived. */
export function visibleItems(items, { catId = null, q = '', showArchived = false, sectionNames = {} }) {
  const needle = normalize(q)
  return items.filter((item) => {
    if (item.isArchived && !showArchived) return false
    if (needle === '') return catId === null || item.sectionId === catId
    const texts = [sectionNames[item.sectionId]]
    for (const tr of Object.values(item.translations || {})) texts.push(tr.name, tr.description)
    return texts.some((text) => normalize(text).includes(needle))
  })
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

/** ctx: { languages, defaultLanguage, printers, sectionNames, searching }. Parts in the spec's order, joined by " · ". */
export function itemSubline(item, ctx) {
  const parts = []
  if (!item.isActive) parts.push(t('menus.list.hidden'))
  if (item.isArchived) parts.push(t('menus.list.archived'))
  if (ctx.searching) parts.push(ctx.sectionNames[item.sectionId] || '')
  const missing = ctx.languages.filter((l) => l.code !== ctx.defaultLanguage && !nameOf(item, l.code)).map((l) => langLabel(l.code))
  if (missing.length > 0) parts.push(t('menus.list.missingName', { lang: missing.join('/') }))
  if (item.printerIds && item.printerIds.length > 0) parts.push(t('menus.list.prints', { names: printerNames(item.printerIds, ctx.printers) }))
  parts.push(descriptionOf(item, ctx.defaultLanguage) || t('menus.list.noDescription'))
  return parts.filter(Boolean).join(' · ')
}

/** "EN ✓ · DE λείπει" over the non-default languages. */
export function languageSummary(translations, languages, defaultLanguage) {
  return languages
    .filter((l) => l.code !== defaultLanguage)
    .map((l) => `${langLabel(l.code)} ${translations[l.code] && translations[l.code].name ? t('menus.translations.ok') : t('menus.translations.missing')}`)
    .join(' · ')
}

export function catalogueText({ q, catName, menuName, n }) {
  if (q) return t('menus.list.searchTitle', { q, n })
  if (catName) return t('menus.list.catTitle', { cat: catName, n })
  return t('menus.list.allTitle', { menu: menuName, n })
}

function orderKey(x, sectionOrder) {
  return [sectionOrder.get(x.sectionId) ?? Number.MAX_SAFE_INTEGER, x.position ?? Number.MAX_SAFE_INTEGER, x.id ?? Number.MAX_SAFE_INTEGER]
}

function keyAfter(a, b) {
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return a[i] > b[i]
  return false
}

/** A copy ordered by section position, item position, id; items of unknown sections come last. */
export function sortItems(items, sections) {
  const order = new Map(sections.map((s) => [s.id, s.position]))
  return [...items].sort((a, b) => {
    const ka = orderKey(a, order)
    const kb = orderKey(b, order)
    return keyAfter(ka, kb) ? 1 : keyAfter(kb, ka) ? -1 : 0
  })
}

/** Replaces or inserts `saved`, keeping the list ordered by section position, item position, id. */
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

/** A list summary computed from a detail payload. */
export function summaryOf(detail) {
  const live = detail.items.filter((i) => !i.isArchived).length
  return {
    id: detail.id, name: detail.name, note: detail.note, menuType: detail.menuType, isActive: detail.isActive,
    sectionCount: detail.sections.length, itemCount: live, archivedCount: detail.items.length - live,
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
    choices: g.choices.filter((c) => c.name.trim() !== '').map((c) => ({ name: c.name.trim(), price: parsePrice(c.price === '' ? '0' : c.price) ?? 0 })),
  }))
}

/** null when every group has a title and at least one named choice with a valid (or empty) price. */
export function groupProblem(groups) {
  for (const g of groups) {
    if (!g.title || g.title.trim() === '') return 'title'
    const named = g.choices.filter((c) => c.name && c.name.trim() !== '')
    if (named.length === 0) return 'choice'
    if (named.some((c) => c.price !== '' && parsePrice(c.price) === null)) return 'choice'
  }
  return null
}

/* ---------- item drafts ---------- */

function translationsDraft(record, languages, withDescription) {
  const out = {}
  for (const l of languages) {
    const tr = record && record.translations ? record.translations[l.code] || {} : {}
    out[l.code] = withDescription ? { name: tr.name || '', description: tr.description || '' } : { name: tr.name || '' }
  }
  return out
}

export function itemDraft(item, { sectionId, languages }) {
  if (!item) {
    return {
      id: null, sectionId, translations: translationsDraft(null, languages, true), price: '', priceUnit: 'item',
      isActive: true, inStock: true, sameAsCategory: true, printerIds: [], optionGroups: [],
    }
  }
  return {
    id: item.id, sectionId: item.sectionId, translations: translationsDraft(item, languages, true), price: priceText(item.price),
    priceUnit: item.priceUnit || 'item', isActive: !!item.isActive, inStock: !!item.inStock,
    sameAsCategory: !item.printerIds || item.printerIds.length === 0, printerIds: [...(item.printerIds || [])],
    optionGroups: groupsFromApi(item.optionGroups),
  }
}

/** The first thing blocking a save: 'name' | 'price' | 'group' | null. */
export function itemDraftProblem(draft, defaultLanguage) {
  if (!draft.translations[defaultLanguage] || draft.translations[defaultLanguage].name.trim() === '') return 'name'
  if (parsePrice(draft.price) === null) return 'price'
  if (groupProblem(draft.optionGroups) !== null) return 'group'
  return null
}

/** The full ItemInput body. Never includes the advanced fields (barcode, fiscal, drink, quantity). */
export function itemInput(draft) {
  const translations = {}
  for (const [code, tr] of Object.entries(draft.translations)) {
    translations[code] = { name: tr.name.trim(), description: tr.description && tr.description.trim() !== '' ? tr.description.trim() : null }
  }
  return {
    sectionId: draft.sectionId,
    translations,
    price: parsePrice(draft.price),
    priceUnit: draft.priceUnit,
    isActive: !!draft.isActive,
    inStock: !!draft.inStock,
    printerIds: draft.sameAsCategory ? [] : [...draft.printerIds],
    optionGroups: groupsToInput(draft.optionGroups),
  }
}

/* ---------- section drafts ---------- */

export function sectionDraft(section, languages) {
  return {
    id: section.id, translations: translationsDraft(section, languages, false),
    printerIds: [...(section.printerIds || [])], optionGroups: groupsFromApi(section.optionGroups),
  }
}

export function sectionInput(draft) {
  const translations = {}
  for (const [code, tr] of Object.entries(draft.translations)) translations[code] = { name: tr.name.trim() }
  return { translations, printerIds: [...draft.printerIds], optionGroups: groupsToInput(draft.optionGroups) }
}

/** How many non-archived items lack at least one of the given group titles (case- and accent-insensitive). */
export function itemsMissingGroups(groupTitles, items) {
  const wanted = groupTitles.map(normalize).filter(Boolean)
  if (wanted.length === 0) return 0
  return items.filter((i) => !i.isArchived).filter((i) => {
    const have = new Set((i.optionGroups || []).map((g) => normalize(g.title)))
    return wanted.some((w) => !have.has(w))
  }).length
}
