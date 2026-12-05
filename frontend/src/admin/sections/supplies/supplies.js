import { t, plural } from '../../lib/i18n.js'
import { normalize } from '../../lib/text.js'

export function unitLabel(units, id) {
  return (units.find((u) => u.id === id) || {}).label || ''
}

/** What one purchase unit is measured in for recipe costing: grams, millilitres or pieces. */
export const BASE_UNITS = ['g', 'ml', 'pc']

const DEFAULT_BASE = { kg: ['g', '1000'], liters: ['ml', '1000'], item: ['pc', '1'] }

/** What one purchase unit obviously contains (as draft text); blank for crate, carton, bottle, pack. Mirrors SupplyUnit::defaultBase(). */
export function defaultBase(unit) {
  const [baseUnit, baseQuantity] = DEFAULT_BASE[unit] || ['', '']
  return { baseUnit, baseQuantity }
}

export function baseUnitLabel(id) {
  return BASE_UNITS.includes(id) ? t(`supplies.supply.baseUnits.${id}`) : ''
}

export function groupName(groups, id) {
  return (groups.find((g) => g.id === id) || {}).name || ''
}

export function supplierName(suppliers, id) {
  return (suppliers.find((s) => s.id === id) || {}).name || ''
}

const sameDays = (days, last) => days.length === last && days.every((d, i) => d === i + 1)

/** "κάθε μέρα", "Δευ–Σάβ", "Δευ–Παρ", else the short names ("Δευ, Τετ, Παρ"); "" for no days. */
export function daysText(days) {
  const list = [...new Set(days || [])].filter((d) => d >= 1 && d <= 7).sort((a, b) => a - b)
  if (list.length === 0) return ''
  if (sameDays(list, 7)) return t('supplies.days.everyDay')
  if (sameDays(list, 6)) return t('supplies.days.monSat')
  if (sameDays(list, 5)) return t('supplies.days.monFri')
  return list.map((d) => t(`supplies.days.short.${d - 1}`)).join(', ')
}

export function deliveryText(days) {
  return daysText(days) || t('supplies.days.none')
}

/** "€12,50 / Κιλό", or "" when no price is known. */
export function priceText(supply, units) {
  const price = Number(supply.price) || 0
  if (price <= 0) return ''
  return t('supplies.list.perUnit', { price: price.toFixed(2).replace('.', ','), unit: unitLabel(units, supply.unit) || supply.unit })
}

export function summaryText({ supplies, groups, suppliers }) {
  const without = supplies.filter((s) => s.supplierId === null || s.supplierId === undefined).length
  const base = t('supplies.summary.line', {
    supplies: plural('supplies.summary.supplies', supplies.length),
    groups: plural('supplies.summary.groups', groups.length),
    suppliers: plural('supplies.summary.suppliers', suppliers.length),
  })
  return without > 0 ? base + t('supplies.summaryNoSupplier', { k: without }) : base
}

const matches = (texts, needle) => texts.some((text) => normalize(text).includes(needle))

/** Name, note, category name or preferred supplier name; an empty query returns every supply. */
export function searchSupplies(supplies, q, { groups, suppliers }) {
  const needle = normalize(q)
  if (needle === '') return supplies
  return supplies.filter((s) => matches([s.name, s.note, groupName(groups, s.groupId), supplierName(suppliers, s.supplierId)], needle))
}

export function searchSuppliers(suppliers, q) {
  const needle = normalize(q)
  if (needle === '') return suppliers
  return suppliers.filter((s) => matches([s.name, s.contactPerson, s.telephone, s.email], needle))
}

/** Distinct names of the categories holding supplies this supplier is preferred for. */
export function supplierGroups(supplierId, supplies, groups) {
  const names = supplies.filter((s) => s.supplierId === supplierId).map((s) => groupName(groups, s.groupId)).filter(Boolean)
  return [...new Set(names)]
}

export function sortByName(list) {
  return [...list].sort((a, b) => a.name.localeCompare(b.name, 'el'))
}

/** Active suppliers first, inactive ones at the bottom; a stable sort keeps the incoming (name) order within each. */
export function activeFirst(list) {
  return [...list].sort((a, b) => (a.isActive === false ? 1 : 0) - (b.isActive === false ? 1 : 0))
}

/** "3,5" → 3.5, "" → 0, anything else that is not a non-negative number → null (the server answers 422). */
function parseDecimal(text) {
  const s = String(text ?? '').trim()
  if (s === '') return 0
  if (!/^\d+([.,]\d+)?$/.test(s)) return null
  return Number(s.replace(',', '.'))
}

const blankToNull = (text) => String(text ?? '').trim() || null

/** "30" → 30, "12,5" → 12.5, "" → null; text that is not a number goes on as typed, so the server answers 422. */
function parseBaseQuantity(text) {
  const s = String(text ?? '').trim()
  if (s === '') return null
  return /^\d+([.,]\d+)?$/.test(s) ? Number(s.replace(',', '.')) : s
}

export function supplyDraft(supply, { groupId = null } = {}) {
  if (!supply) {
    return { id: null, name: '', note: '', groupId, unit: 'kg', price: '', vatRate: '', ...defaultBase('kg'), isActive: true, supplierId: null, backupSupplierIds: [] }
  }
  return {
    id: supply.id,
    name: supply.name,
    note: supply.note || '',
    groupId: supply.groupId,
    unit: supply.unit,
    price: supply.price > 0 ? String(supply.price).replace('.', ',') : '',
    vatRate: supply.vatRate === null || supply.vatRate === undefined ? '' : String(supply.vatRate),
    baseUnit: supply.baseUnit || '',
    baseQuantity: supply.baseQuantity > 0 ? String(supply.baseQuantity).replace('.', ',') : '',
    isActive: supply.isActive,
    supplierId: supply.supplierId,
    backupSupplierIds: [...(supply.backupSupplierIds || [])],
  }
}

/** The API body for a supply draft. */
export function supplyInput(draft) {
  const vat = String(draft.vatRate ?? '').trim()
  return {
    name: draft.name.trim(),
    note: blankToNull(draft.note),
    groupId: draft.groupId,
    unit: draft.unit,
    price: parseDecimal(draft.price),
    vatRate: vat === '' ? null : parseDecimal(vat),
    baseUnit: draft.baseUnit || null,
    baseQuantity: parseBaseQuantity(draft.baseQuantity),
    isActive: draft.isActive,
    supplierId: draft.supplierId,
    backupSupplierIds: [...new Set(draft.backupSupplierIds)].filter((id) => id !== draft.supplierId),
  }
}

export function supplierDraft(supplier) {
  if (!supplier) return { id: null, name: '', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', isActive: true }
  return {
    id: supplier.id,
    name: supplier.name,
    contactPerson: supplier.contactPerson || '',
    telephone: supplier.telephone || '',
    email: supplier.email || '',
    deliveryDays: [...(supplier.deliveryDays || [])],
    note: supplier.note || '',
    isActive: supplier.isActive !== false,
  }
}

export function supplierInput(draft) {
  return {
    name: draft.name.trim(),
    contactPerson: blankToNull(draft.contactPerson),
    telephone: blankToNull(draft.telephone),
    email: blankToNull(draft.email),
    deliveryDays: [...new Set(draft.deliveryDays)].sort((a, b) => a - b),
    note: blankToNull(draft.note),
    isActive: draft.isActive,
  }
}

/**
 * Suppliers offered as a choice: active ones, plus any currently selected (the preferred id or a backup) even if
 * inactive — so an existing assignment to a now-inactive supplier stays visible and removable, and the current
 * preferred is never silently hidden. A supplier with no `isActive` key counts as active.
 */
export function offeredSuppliers(suppliers, preferredId = null, backupIds = []) {
  const kept = new Set([preferredId, ...(backupIds || [])].filter((id) => id !== null && id !== undefined))
  return suppliers.filter((s) => s.isActive !== false || kept.has(s.id))
}
