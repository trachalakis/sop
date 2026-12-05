import { describe, it, expect } from 'vitest'
import {
  defaultBase, unitLabel, groupName, supplierName, daysText, deliveryText, priceText, summaryText, searchSupplies, searchSuppliers,
  supplierGroups, sortByName, activeFirst, supplyDraft, supplyInput, supplierDraft, supplierInput, offeredSuppliers,
} from './supplies.js'

const units = [{ id: 'kg', label: 'Κιλό' }, { id: 'liters', label: 'Λίτρο' }]
const groups = [{ id: 1, name: 'Ψάρια', position: 1, count: 2 }, { id: 2, name: 'Λαχανικά', position: 2, count: 1 }, { id: 3, name: 'Ποτά', position: 3, count: 0 }]
const suppliers = [
  { id: 10, name: 'Αλφα Ψαράδικο', contactPerson: 'Μανώλης', telephone: '2821000000', email: 'a@b.gr', deliveryDays: [1, 3, 5], note: '', preferredCount: 2, backupCount: 0, invoiceCount: 0 },
  { id: 20, name: 'Βήτα Λαχανικά', contactPerson: null, telephone: null, email: null, deliveryDays: [], note: null, preferredCount: 1, backupCount: 1, invoiceCount: 0 },
]
const supply = (over) => ({
  id: 1, name: 'Τσιπούρα', note: null, groupId: 1, unit: 'kg', price: 12.5, vatRate: null, baseUnit: 'g', baseQuantity: 1000, isActive: true,
  supplierId: 10, backupSupplierIds: [], previousPrice: null, ...over,
})
const supplies = [
  supply({ id: 1, name: 'Τσιπούρα' }),
  supply({ id: 2, name: 'Λαβράκι', note: 'Ελληνικό, ψάρι ημέρας' }),
  supply({ id: 3, name: 'Ντομάτες', groupId: 2, supplierId: 20 }),
  supply({ id: 4, name: 'Αγγούρια', groupId: 2, supplierId: null }),
]

describe('lookups', () => {
  it('unitLabel, groupName, supplierName', () => {
    expect(unitLabel(units, 'liters')).toBe('Λίτρο')
    expect(unitLabel(units, 'nope')).toBe('')
    expect(groupName(groups, 2)).toBe('Λαχανικά')
    expect(groupName(groups, 99)).toBe('')
    expect(supplierName(suppliers, 20)).toBe('Βήτα Λαχανικά')
    expect(supplierName(suppliers, null)).toBe('')
  })
})

describe('days', () => {
  it('daysText', () => {
    expect(daysText([1, 2, 3, 4, 5, 6, 7])).toBe('κάθε μέρα')
    expect(daysText([1, 2, 3, 4, 5, 6])).toBe('Δευ–Σάβ')
    expect(daysText([1, 2, 3, 4, 5])).toBe('Δευ–Παρ')
    expect(daysText([1, 3, 5])).toBe('Δευ, Τετ, Παρ')
    expect(daysText([5, 1, 3])).toBe('Δευ, Τετ, Παρ')
    expect(daysText([])).toBe('')
    expect(daysText(null)).toBe('')
  })

  it('deliveryText falls back to the collect text', () => {
    expect(deliveryText([1, 3, 5])).toBe('Δευ, Τετ, Παρ')
    expect(deliveryText([])).toBe('Χωρίς παράδοση · παραλαβή')
  })
})

describe('priceText', () => {
  it('formats price per unit, empty without a price', () => {
    expect(priceText({ price: 12.5, unit: 'kg' }, units)).toBe('€12,50 / Κιλό')
    expect(priceText({ price: 0, unit: 'kg' }, units)).toBe('')
  })
})

describe('summaryText', () => {
  it('counts supplies, groups and suppliers', () => {
    const all = supplies.filter((s) => s.supplierId !== null)
    expect(summaryText({ supplies: all, groups, suppliers })).toBe('3 προμήθειες σε 3 κατηγορίες · 2 προμηθευτές')
  })

  it('uses singular wording for counts of 1', () => {
    expect(summaryText({ supplies: [supplies[0]], groups: [groups[0]], suppliers: [suppliers[0]] })).toBe('1 προμήθεια σε 1 κατηγορία · 1 προμηθευτής')
  })

  it('appends the no-supplier part only when there are such supplies', () => {
    expect(summaryText({ supplies, groups, suppliers })).toBe('4 προμήθειες σε 3 κατηγορίες · 2 προμηθευτές · 1 χωρίς προμηθευτή')
  })
})

describe('search', () => {
  it('searchSupplies returns everything for an empty query', () => {
    expect(searchSupplies(supplies, '', { groups, suppliers })).toHaveLength(4)
    expect(searchSupplies(supplies, '   ', { groups, suppliers })).toHaveLength(4)
  })

  it('matches name, note, group name and preferred supplier name ignoring accents and final sigma', () => {
    const ids = (q) => searchSupplies(supplies, q, { groups, suppliers }).map((s) => s.id)
    expect(ids('τσιπουρα')).toEqual([1])
    expect(ids('ημερασ')).toEqual([2])
    expect(ids('ΛΑΧΑΝΙΚΑ')).toEqual([3, 4])
    expect(ids('αλφα ψαραδικο')).toEqual([1, 2])
    expect(ids('βητα')).toEqual([3])
    expect(ids('zzz')).toEqual([])
  })

  it('searchSuppliers matches name, contact, telephone and email', () => {
    expect(searchSuppliers(suppliers, '').map((s) => s.id)).toEqual([10, 20])
    expect(searchSuppliers(suppliers, '2821').map((s) => s.id)).toEqual([10])
    expect(searchSuppliers(suppliers, 'μανωλησ').map((s) => s.id)).toEqual([10])
    expect(searchSuppliers(suppliers, 'a@b').map((s) => s.id)).toEqual([10])
    expect(searchSuppliers(suppliers, 'βητα').map((s) => s.id)).toEqual([20])
  })
})

describe('supplierGroups', () => {
  it('lists the distinct group names a supplier is preferred for', () => {
    const more = [...supplies, supply({ id: 5, name: 'Σαργός', groupId: 1 })]
    expect(supplierGroups(10, more, groups)).toEqual(['Ψάρια'])
    expect(supplierGroups(20, more, groups)).toEqual(['Λαχανικά'])
    expect(supplierGroups(99, more, groups)).toEqual([])
  })
})

describe('sortByName', () => {
  it('orders Greek names and does not mutate', () => {
    const list = [{ name: 'Ψάρια' }, { name: 'Άλφα' }, { name: 'Βήτα' }]
    expect(sortByName(list).map((x) => x.name)).toEqual(['Άλφα', 'Βήτα', 'Ψάρια'])
    expect(list[0].name).toBe('Ψάρια')
  })
})

describe('activeFirst', () => {
  it('sinks inactive to the bottom, keeps incoming order within each group, and does not mutate', () => {
    const list = [
      { id: 1, name: 'Α', isActive: true },
      { id: 2, name: 'Β', isActive: false },
      { id: 3, name: 'Γ', isActive: true },
      { id: 4, name: 'Δ', isActive: false },
    ]
    expect(activeFirst(list).map((x) => x.id)).toEqual([1, 3, 2, 4])
    expect(list.map((x) => x.id)).toEqual([1, 2, 3, 4])
  })
})

describe('supply draft and input', () => {
  it('supplyDraft(null) is the blank draft in the given group', () => {
    expect(supplyDraft(null, { groupId: 3 })).toEqual({
      id: null, name: '', note: '', groupId: 3, unit: 'kg', price: '', vatRate: '', baseUnit: 'g', baseQuantity: '1000', isActive: true, supplierId: null, backupSupplierIds: [],
    })
  })

  it('supplyDraft(supply) turns numbers into input text and nulls into blanks', () => {
    const draft = supplyDraft(supply({ price: 3.5, vatRate: 13, note: null, backupSupplierIds: [20] }))
    expect(draft).toEqual({
      id: 1, name: 'Τσιπούρα', note: '', groupId: 1, unit: 'kg', price: '3,5', vatRate: '13', baseUnit: 'g', baseQuantity: '1000', isActive: true, supplierId: 10, backupSupplierIds: [20],
    })
    expect(supplyDraft(supply({ price: 0 })).price).toBe('')
  })

  it('supplyDraft copies the back-up list', () => {
    const s = supply({ backupSupplierIds: [20] })
    const draft = supplyDraft(s)
    draft.backupSupplierIds.push(30)
    expect(s.backupSupplierIds).toEqual([20])
  })

  it('supplyInput converts the price, vat and text fields', () => {
    const body = supplyInput({ ...supplyDraft(null, { groupId: 1 }), name: '  Τσιπούρα ', price: '3,5', vatRate: '13', note: '  5 L ', supplierId: 10 })
    expect(body).toEqual({
      name: 'Τσιπούρα', note: '5 L', groupId: 1, unit: 'kg', price: 3.5, vatRate: 13, baseUnit: 'g', baseQuantity: 1000, isActive: true, supplierId: 10, backupSupplierIds: [],
    })
  })

  it('supplyInput: empty price is 0, empty vat is null, empty note is null', () => {
    const body = supplyInput({ ...supplyDraft(null, { groupId: 1 }), name: 'Α', note: '   ' })
    expect(body.price).toBe(0)
    expect(body.vatRate).toBeNull()
    expect(body.note).toBeNull()
  })

  it('supplyInput accepts a dot decimal and rejects garbage as null', () => {
    expect(supplyInput({ ...supplyDraft(null, { groupId: 1 }), name: 'Α', price: '2.25' }).price).toBe(2.25)
    expect(supplyInput({ ...supplyDraft(null, { groupId: 1 }), name: 'Α', price: 'abc' }).price).toBeNull()
  })

  it('defaultBase gives the obvious pack size of the three plain units and blanks for the rest', () => {
    expect(defaultBase('kg')).toEqual({ baseUnit: 'g', baseQuantity: '1000' })
    expect(defaultBase('liters')).toEqual({ baseUnit: 'ml', baseQuantity: '1000' })
    expect(defaultBase('item')).toEqual({ baseUnit: 'pc', baseQuantity: '1' })
    for (const unit of ['carton', 'crate', 'bottle', 'pack']) expect(defaultBase(unit)).toEqual({ baseUnit: '', baseQuantity: '' })
  })

  it('supplyDraft shows the pack size as input text, blank when unknown', () => {
    expect(supplyDraft(supply({ unit: 'item', baseUnit: 'pc', baseQuantity: 30.5 }))).toMatchObject({ baseUnit: 'pc', baseQuantity: '30,5' })
    expect(supplyDraft(supply({ baseUnit: null, baseQuantity: null }))).toMatchObject({ baseUnit: '', baseQuantity: '' })
  })

  it('supplyInput sends the pack size and maps a blank quantity or unit to null', () => {
    const draft = { ...supplyDraft(null, { groupId: 1 }), name: 'Α', unit: 'crate', baseUnit: 'pc', baseQuantity: '30' }
    expect(supplyInput(draft)).toMatchObject({ baseUnit: 'pc', baseQuantity: 30 })
    expect(supplyInput({ ...draft, baseQuantity: '12,5' }).baseQuantity).toBe(12.5)
    expect(supplyInput({ ...draft, baseQuantity: '  ' })).toMatchObject({ baseUnit: 'pc', baseQuantity: null })
    expect(supplyInput({ ...draft, baseUnit: '', baseQuantity: '' })).toMatchObject({ baseUnit: null, baseQuantity: null })
  })

  it('supplyInput passes a garbage quantity on as text so the server can refuse it', () => {
    const draft = { ...supplyDraft(null, { groupId: 1 }), name: 'Α', baseUnit: 'g', baseQuantity: 'abc' }
    expect(supplyInput(draft).baseQuantity).toBe('abc')
  })

  it('supplyInput drops the preferred supplier from the back-ups', () => {
    const body = supplyInput({ ...supplyDraft(null, { groupId: 1 }), name: 'Α', supplierId: 10, backupSupplierIds: [10, 20, 20] })
    expect(body.backupSupplierIds).toEqual([20])
  })
})

describe('supplier draft and input', () => {
  it('supplierDraft(null) is blank and active', () => {
    expect(supplierDraft(null)).toEqual({ id: null, name: '', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', isActive: true })
  })

  it('round trips a supplier with sorted unique days', () => {
    const draft = supplierDraft({ ...suppliers[0], deliveryDays: [5, 1, 3, 3], note: 'Ελάχιστη €80' })
    expect(draft.deliveryDays).toEqual([5, 1, 3, 3])
    expect(supplierInput(draft)).toEqual({
      name: 'Αλφα Ψαράδικο', contactPerson: 'Μανώλης', telephone: '2821000000', email: 'a@b.gr', deliveryDays: [1, 3, 5], note: 'Ελάχιστη €80', isActive: true,
    })
  })

  it('supplierInput trims and turns blank optional texts into null; nulls in the draft become blanks', () => {
    const draft = supplierDraft(suppliers[1])
    expect(draft).toEqual({ id: 20, name: 'Βήτα Λαχανικά', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', isActive: true })
    expect(supplierInput({ ...draft, name: ' Βήτα ', email: ' x@y.gr ' })).toEqual({
      name: 'Βήτα', contactPerson: null, telephone: null, email: 'x@y.gr', deliveryDays: [], note: null, isActive: true,
    })
  })

  it('supplierDraft reflects a stored inactive flag and supplierInput carries it', () => {
    const draft = supplierDraft({ ...suppliers[0], isActive: false })
    expect(draft.isActive).toBe(false)
    expect(supplierInput(draft).isActive).toBe(false)
  })
})

describe('offeredSuppliers', () => {
  const list = [
    { id: 1, name: 'Αλφα', isActive: true },
    { id: 2, name: 'Βήτα', isActive: false },
    { id: 3, name: 'Γάμμα' },
  ]

  it('offers active (and keyless) suppliers, dropping the unselected inactive ones', () => {
    expect(offeredSuppliers(list).map((s) => s.id)).toEqual([1, 3])
  })

  it('keeps an inactive supplier that is the current preferred or a current back-up', () => {
    expect(offeredSuppliers(list, 2).map((s) => s.id)).toEqual([1, 2, 3])
    expect(offeredSuppliers(list, null, [2]).map((s) => s.id)).toEqual([1, 2, 3])
  })
})
