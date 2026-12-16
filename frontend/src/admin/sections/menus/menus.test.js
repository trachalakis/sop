import { describe, it, expect } from 'vitest'
import {
  langLabel, nameOf, normalize, tabNote, formatPrice, visibleItems, optionChips, itemSubline, languageSummary,
  catalogueText, insertItemInOrder, replaceSectionRun, sortMenus, summaryOf, sortItems, groupProblem, parsePrice,
  itemDraft, itemDraftProblem, itemInput, sectionDraft, sectionInput, itemsMissingGroups, groupsFromApi, vatRateLabel, parseChoicePrice, groupsToInput,
} from './menus.js'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const sections = [
  { id: 10, position: 1, translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } } },
  { id: 20, position: 2, translations: { 2: { name: 'Κυρίως' }, 1: { name: '' } } },
]
const sectionNames = { 10: 'Σαλάτες', 20: 'Κυρίως' }
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true,
  printerIds: [], optionGroups: [], translations: { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: null } },
  ...over,
})

describe('text helpers', () => {
  it('langLabel, nameOf, normalize', () => {
    expect(langLabel('en_EN')).toBe('EN')
    expect(langLabel('pt_BR', [{ id: 8, code: 'pt_PT' }, { id: 9, code: 'pt_BR' }])).toBe('PT-BR')
    expect(langLabel('pt_BR', [{ id: 9, code: 'pt_BR' }])).toBe('PT')
    expect(langLabel('pt_BR', [{ id: 8, code: 'pt_PT' }])).toBe('PT-BR', 'a language outside the list is still disambiguated')
    expect(nameOf(item(), 2)).toBe('Χωριάτικη')
    expect(nameOf(item(), 3)).toBe('')
    expect(normalize('  Σαλάτα ')).toBe('σαλατα')
    expect(normalize('Ελιές')).toBe(normalize('ελιεσ'))
  })

  it('tabNote prefers the note over the type label', () => {
    expect(tabNote({ note: 'Βεράντα', menuType: 'a_la_carte' })).toBe('Βεράντα')
    expect(tabNote({ note: null, menuType: 'take_out' })).toBe('Take-out')
  })

  it('formatPrice uses a comma and two decimals', () => {
    expect(formatPrice(12.5)).toBe('€12,50')
    expect(formatPrice(11)).toBe('€11,00')
  })

  it('catalogueText picks the category or menu title', () => {
    expect(catalogueText({ catName: 'Σαλάτες', menuName: 'M', n: 4 })).toBe('Σαλάτες · 4')
    expect(catalogueText({ catName: null, menuName: 'À la carte', n: 40 })).toBe('À la carte · όλα τα 40 προϊόντα')
  })
})

describe('visibleItems', () => {
  const items = [
    item({ id: 1 }),
    item({ id: 2, sectionId: 20, translations: { 2: { name: 'Μπριζόλα', description: 'Σχάρας' }, 1: { name: 'Steak', description: null } } }),
    item({ id: 3, sectionId: 20, isActive: false, translations: { 2: { name: 'Παλιό πιάτο', description: null }, 1: { name: '', description: null } } }),
  ]

  it('filters by category and never hides by active state (the table owns that)', () => {
    expect(visibleItems(items, { catId: null, sectionNames }).map((x) => x.id)).toEqual([1, 2, 3])
    expect(visibleItems(items, { catId: 20, sectionNames }).map((x) => x.id)).toEqual([2, 3])
  })

})

describe('row composition', () => {
  it('optionChips counts required and optional groups', () => {
    const groups = [{ isRequired: true }, { isRequired: true }, { isRequired: false }]
    expect(optionChips(item({ optionGroups: groups }))).toEqual([{ tone: 'amber', text: 'Υποχρεωτικές ×2' }, { tone: 'default', text: 'Προαιρετικές ×1' }])
    expect(optionChips(item())).toEqual([{ tone: 'default', text: 'Καμία' }])
  })

  it('itemSubline joins the parts in order', () => {
    const ctx = { languages, defaultLanguageId: 2, printers, sectionNames }
    const it1 = item({ isActive: false, printerIds: [2], translations: { 2: { name: 'Χ', description: 'Με φέτα' }, 1: { name: '', description: null } } })
    expect(itemSubline(it1, ctx)).toBe('Κρυφό · Χωρίς όνομα EN · Εκτυπώνει: Μπαρ · Με φέτα')
    expect(itemSubline(item({ translations: { 2: { name: 'Χ', description: null }, 1: { name: 'X', description: null } } }), ctx)).toBe('—')
  })

  it('itemSubline shows inherited printers, labelled, for an item with none of its own', () => {
    // Per section: own default, derived union, and (item) own list are three different lists.
    //   10: own [1] Κουζίνα, derived [2] Μπαρ.   20: own [2] Μπαρ, derived [1].   30: own [] , derived [1, 2].
    const withDefaults = [
      { id: 10, ownPrinterIds: [1], printerIds: [2] },
      { id: 20, ownPrinterIds: [2], printerIds: [1] },
      { id: 30, ownPrinterIds: [], printerIds: [1, 2] },
    ]
    const ctx = { languages, defaultLanguageId: 2, printers: [...printers, { id: 3, name: 'Πάσο' }], sections: withDefaults, sectionNames }
    const plain = { translations: { 2: { name: 'Χ', description: null }, 1: { name: 'X', description: null } } }
    expect(itemSubline(item({ ...plain, sectionId: 10 }), ctx)).toBe('Εκτυπώνει: Κουζίνα (από την κατηγορία) · —')
    expect(itemSubline(item({ ...plain, sectionId: 20 }), ctx)).toBe('Εκτυπώνει: Μπαρ (από την κατηγορία) · —')
    // Its own list wins and is not labelled as inherited.
    expect(itemSubline(item({ ...plain, sectionId: 10, printerIds: [3] }), ctx)).toBe('Εκτυπώνει: Πάσο · —')
    // A category with no default leaves the line out, as for an item that prints nowhere.
    expect(itemSubline(item({ ...plain, sectionId: 30 }), ctx)).toBe('—')
  })

  it('languageSummary lists the other languages', () => {
    expect(languageSummary(item().translations, languages, 2)).toBe('EN ✓')
    expect(languageSummary({ 2: { name: 'Χ' }, 1: { name: '' } }, [...languages, { id: 3, code: 'de_DE', name: 'Deutsch' }], 2)).toBe('EN λείπει · DE λείπει')
  })
})

describe('list maintenance', () => {
  const items = [item({ id: 1, sectionId: 10, position: 1 }), item({ id: 2, sectionId: 10, position: 2 }), item({ id: 3, sectionId: 20, position: 1 })]

  it('insertItemInOrder replaces in place and moves an item to the end of its new category', () => {
    const same = insertItemInOrder(items, item({ id: 2, sectionId: 10, position: 2, price: 9 }), sections)
    expect(same.map((x) => x.id)).toEqual([1, 2, 3])
    expect(same[1].price).toBe(9)
    const moved = insertItemInOrder(items, item({ id: 1, sectionId: 20, position: 2 }), sections)
    expect(moved.map((x) => x.id)).toEqual([2, 3, 1])
    const added = insertItemInOrder(items, item({ id: 9, sectionId: 10, position: 3 }), sections)
    expect(added.map((x) => x.id)).toEqual([1, 2, 9, 3])
  })

  it('replaceSectionRun swaps the run of one category', () => {
    const run = [items[1], items[0]].map((x, i) => ({ ...x, position: i + 1 }))
    expect(replaceSectionRun(items, 10, run).map((x) => [x.id, x.position])).toEqual([[2, 1], [1, 2], [3, 1]])
  })

  it('sortItems orders by section position, item position and id, with unknown sections last', () => {
    const reversed = [{ id: 10, position: 2 }, { id: 20, position: 1 }]
    const mixed = [item({ id: 5, sectionId: 99, position: 1 }), item({ id: 2, sectionId: 10, position: 2 }), item({ id: 1, sectionId: 10, position: 1 }), item({ id: 4, sectionId: 20, position: 1 }), item({ id: 3, sectionId: 20, position: 1 })]
    expect(sortItems(mixed, reversed).map((x) => x.id)).toEqual([3, 4, 1, 2, 5])
    expect(mixed[0].id).toBe(5)
  })

  it('sortItems sinks inactive items to the bottom of their section, whatever their position', () => {
    const sections = [{ id: 10, position: 1 }, { id: 20, position: 2 }]
    const items = [
      item({ id: 1, sectionId: 10, position: 1, isActive: false }),
      item({ id: 2, sectionId: 10, position: 2, isActive: true }),
      item({ id: 3, sectionId: 10, position: 3, isActive: true }),
      item({ id: 4, sectionId: 20, position: 1, isActive: true }),
      item({ id: 5, sectionId: 20, position: 2, isActive: false }),
    ]
    // Section 10: active 2,3 first then inactive 1; section 20: active 4 then inactive 5.
    expect(sortItems(items, sections).map((x) => x.id)).toEqual([2, 3, 1, 4, 5])
  })

  it('sortMenus and summaryOf', () => {
    const sorted = sortMenus([{ id: 1, name: 'B', isActive: true }, { id: 2, name: 'A', isActive: false }, { id: 3, name: 'A', isActive: true }])
    expect(sorted.map((m) => m.id)).toEqual([3, 1, 2])
    // itemCount is every item now (there is no hidden subset to split out).
    expect(summaryOf({ id: 5, name: 'N', note: null, menuType: 'stuff', isActive: true, sections: [{ id: 1 }], items: [item(), item({ isActive: false })] }))
      .toEqual({ id: 5, name: 'N', note: null, menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 2 })
  })
})

describe('drafts', () => {
  it('parsePrice accepts comma or dot and rejects junk', () => {
    expect(parsePrice('12,5')).toBe(12.5)
    expect(parsePrice(' 8 ')).toBe(8)
    expect(parsePrice('0')).toBe(0)
    expect(parsePrice('')).toBeNull()
    expect(parsePrice('1,234')).toBeNull()
    expect(parsePrice('-1')).toBeNull()
  })

  it('groupProblem reports a missing title or a group without a valid choice', () => {
    expect(groupProblem([])).toBeNull()
    expect(groupProblem([{ title: ' ', choices: [{ name: 'a', price: '' }] }])).toBe('title')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: ' ', price: '' }] }])).toBe('choice')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: 'Μεγάλο', price: 'x' }] }])).toBe('choice')
    expect(groupProblem([{ title: 'Μέγεθος', choices: [{ name: 'Μεγάλο', price: '1,5' }] }])).toBeNull()
    // A choice may take money OFF the item (a half portion at −3,50): it is valid, and it survives a save.
    expect(groupProblem([{ title: 'Έξτρα', choices: [{ name: 'μισή μερίδα', price: '-3,50' }] }])).toBeNull()
    expect(groupProblem([{ title: 'Έξτρα', choices: [{ name: 'μισή μερίδα', price: '−3.5' }] }])).toBeNull()
    expect(groupProblem([{ title: 'Έξτρα', choices: [{ name: 'μισή μερίδα', price: '--3' }] }])).toBe('choice')
    expect(parseChoicePrice('-3,50')).toBe(-3.5)
    expect(parseChoicePrice('−0.5')).toBe(-0.5)
    expect(parseChoicePrice('2')).toBe(2)
    expect(parseChoicePrice('-')).toBeNull()
    expect(parsePrice('-3,50')).toBeNull() // the ITEM's own price is still never negative
    const stored = groupsFromApi([{ title: 'Έξτρα', isRequired: false, maxChoices: 1, choices: [{ name: 'μισή μερίδα', price: -3.5 }] }])
    expect(stored[0].choices[0].price).toBe('-3,50')
    expect(groupsToInput(stored)[0].choices).toEqual([{ name: 'μισή μερίδα', price: -3.5 }])
  })

  it('itemDraft starts new items from the category and copies existing ones', () => {
    const fresh = itemDraft(null, { sectionId: 20, languages, defaultLanguageId: 2 })
    expect(fresh).toMatchObject({ id: null, sectionId: 20, price: '', priceUnit: 'item', isActive: true, inStock: true, printerIds: [], optionGroups: [] })
    expect(fresh.sameAsCategory).toBeUndefined()
    expect(fresh.translations).toEqual({ 2: { name: '', description: '' }, 1: { name: '', description: '' } })
    const existing = itemDraft(item({ price: 11, printerIds: [2], optionGroups: [{ id: 7, title: 'Μέγεθος', isRequired: true, maxChoices: 1, position: 1, choices: [{ id: 70, name: 'Μεγάλο', price: 1.5, position: 1 }] }] }), { sectionId: 10, languages, defaultLanguageId: 2 })
    expect(existing).toMatchObject({ id: 1, price: '11,00', printerIds: [2] })
    expect(existing.translations[1]).toEqual({ name: 'Greek salad', description: '' })
    expect(existing.optionGroups[0]).toMatchObject({ title: 'Μέγεθος', isRequired: true, maxChoices: 1 })
    expect(existing.optionGroups[0].choices[0]).toMatchObject({ name: 'Μεγάλο', price: '1,50' })
    expect(existing.optionGroups[0].key).toBeDefined()
  })

  it('itemDraftProblem and itemInput', () => {
    const draft = itemDraft(null, { sectionId: 20, languages, defaultLanguageId: 2 })
    expect(itemDraftProblem(draft, 2)).toBe('name')
    draft.translations[2].name = 'Νέο'
    expect(itemDraftProblem(draft, 2)).toBe('price')
    draft.price = '7,90'
    expect(itemDraftProblem(draft, 2)).toBeNull()
    draft.optionGroups = groupsFromApi([{ title: 'Σως', isRequired: false, maxChoices: 2, choices: [{ name: 'Τζατζίκι', price: 0 }] }])
    draft.optionGroups[0].choices[0].name = ''
    expect(itemDraftProblem(draft, 2)).toBe('group')
    draft.optionGroups[0].choices[0].name = 'Τζατζίκι'
    draft.printerIds = [1]
    expect(itemInput(draft)).toEqual({
      sectionId: 20,
      translations: { 2: { name: 'Νέο', description: null }, 1: { name: '', description: null } },
      price: 7.9,
      priceUnit: 'item',
      isActive: true,
      inStock: true,
      printerIds: [1],
      optionGroups: [{ title: 'Σως', isRequired: false, maxChoices: 2, choices: [{ name: 'Τζατζίκι', price: 0 }] }],
      vatRateId: null,
    })
    // The VAT rate travels as an id, or null for none; an item from an older payload reads as none.
    expect(itemInput({ ...draft, vatRateId: 7 }).vatRateId).toBe(7)
    expect(itemDraft(item({ vatRateId: 7 }), { sectionId: 10, languages }).vatRateId).toBe(7)
    expect(itemDraft(item(), { sectionId: 10, languages }).vatRateId).toBeNull()
    expect(vatRateLabel({ id: 1, name: 'Φαγητό', rate: 13 })).toBe('Φαγητό · 13%')
    expect(vatRateLabel({ id: 2, name: 'Νησιά', rate: 9.5 })).toBe('Νησιά · 9,5%')
    // Two printers, not one: every other case here uses a single printer, so a body that truncated the list to
    // its first entry would have looked right everywhere.
    draft.printerIds = [1, 2]
    expect(itemInput(draft).printerIds).toEqual([1, 2])

    // No flag can blank this list any more: an empty list means "prints nowhere", and only the chips set it.
    draft.printerIds = []
    expect(itemInput(draft).printerIds).toEqual([])
    expect(Object.keys(itemInput(draft))).not.toContain('barcode')
  })

  it('sectionDraft / sectionInput and itemsMissingGroups', () => {
    // printerIds (the items' derived union, [1]) and ownPrinterIds (the category's own default, [2]) differ on purpose.
    const draft = sectionDraft({ ...sections[0], printerIds: [1], ownPrinterIds: [2], optionGroups: [{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }] }] }, languages)
    expect(draft.translations).toEqual({ 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } })
    expect(draft.printerIds).toBeUndefined()
    expect(draft.ownPrinterIds).toEqual([2])
    // ownPrinterIds is sent; printerIds never is, even though the section payload carries it: it is the items'
    // derived union, output-only, and the API ignores it.
    // Untouched since it was seeded, so the key is absent: a body without it leaves the list alone.
    expect(sectionInput(draft)).toEqual({
      translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } },
      optionGroups: [{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }] }],
    })
    expect(Object.keys(sectionInput(draft))).not.toContain('printerIds')
    // Edited: now it is sent, and printerIds still is not.
    draft.ownPrinterIds = [2, 1]
    expect(sectionInput(draft).ownPrinterIds).toEqual([2, 1])
    expect(Object.keys(sectionInput(draft))).not.toContain('printerIds')
    // A deliberate clear differs from a non-empty seed and is sent as [].
    draft.ownPrinterIds = []
    expect(sectionInput(draft).ownPrinterIds).toEqual([])
    // The same set in another order is not a change (the API publishes in name order).
    const reordered = sectionDraft({ ...sections[0], ownPrinterIds: [1, 2] }, languages)
    reordered.ownPrinterIds = [2, 1]
    expect(Object.keys(sectionInput(reordered))).not.toContain('ownPrinterIds')
    // The seed is the saved default, not the derived union: ownPrinterIds equal to printerIds is not "unchanged".
    const derived = sectionDraft({ ...sections[0], ownPrinterIds: [2], printerIds: [1] }, languages)
    derived.ownPrinterIds = [1]
    expect(sectionInput(derived).ownPrinterIds).toEqual([1])
    expect(Object.keys(sectionInput(derived))).not.toContain('savedOwnPrinterIds')
    const items = [item({ optionGroups: [{ title: 'μέγεθος' }] }), item({ id: 2, optionGroups: [] }), item({ id: 3, isActive: false, optionGroups: [] })]
    expect(itemsMissingGroups(['Μέγεθος'], items)).toBe(1)
    expect(itemsMissingGroups([], items)).toBe(0)
  })
})
