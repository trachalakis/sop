import { describe, it, expect, vi } from 'vitest'
import {
  kindLabel, unitLabel, perUnitPrice, costText, costCard, yieldText, listSubline, ingredientSubline, foodCostBand, foodCostText, summaryText, unlinkedCount,
  searchRecipes, parseQuantity, quantityText, errorMessage, quietly,
} from './recipes.js'

const units = [{ id: 'g', label: 'Γραμμάρια' }, { id: 'ml', label: 'Μιλιλίτρα' }, { id: 'pc', label: 'Τεμάχια' }, { id: 'portion', label: 'Μερίδα' }]

const recipe = (over) => ({
  id: 1, name: 'Μουσακάς', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.84, batchCost: 2.84,
  ingredientCount: 4, menuItemCount: 1, usedInCount: 0, hasProblems: false, ...over,
})
const prep = (over) => recipe({ id: 2, name: 'Τζατζίκι', kind: 'prep', yield: 1000, yieldUnit: 'g', perUnitCost: 0.0042, batchCost: 4.2, menuItemCount: 0, usedInCount: 1, ...over })

describe('labels', () => {
  it('kindLabel and unitLabel', () => {
    expect(kindLabel('dish')).toBe('Πιάτο')
    expect(kindLabel('prep')).toBe('Παρασκευή')
    expect(kindLabel('other')).toBe('')
    expect(unitLabel(units, 'ml')).toBe('Μιλιλίτρα')
    expect(unitLabel(units, 'nope')).toBe('')
  })
})

describe('perUnitPrice', () => {
  it('prices a piece per piece, a gram or millilitre per 100, anything else per its own unit', () => {
    expect(perUnitPrice('pc', 0.3, units)).toEqual({ per: 'piece', price: '€0,30', unit: 'τεμ.' })
    expect(perUnitPrice('g', 0.0042, units)).toEqual({ per: 'per100', price: '€0,42', unit: 'g' })
    expect(perUnitPrice('ml', 0.01, units)).toEqual({ per: 'per100', price: '€1,00', unit: 'ml' })
    expect(perUnitPrice('portion', 2.84, units)).toEqual({ per: 'whole', price: '€2,84', unit: 'μερίδα' })
    expect(perUnitPrice('l', 1.5, [{ id: 'l', label: 'Λίτρο' }])).toEqual({ per: 'whole', price: '€1,50', unit: 'Λίτρο' })
  })
  it('reads a missing or unparsable cost as zero', () => {
    expect(perUnitPrice('g', null, units).price).toBe('€0,00')
    expect(perUnitPrice('pc', undefined, units).price).toBe('€0,00')
  })
})

describe('errorMessage and quietly', () => {
  it('errorMessage prefers the server message and falls back to the generic one', () => {
    expect(errorMessage({ message: 'Το προϊόν ανήκει σε άλλη συνταγή.' })).toBe('Το προϊόν ανήκει σε άλλη συνταγή.')
    expect(errorMessage(new Error(''))).toBe('Κάτι πήγε στραβά. Δοκιμάστε ξανά.')
    expect(errorMessage(null)).toBe('Κάτι πήγε στραβά. Δοκιμάστε ξανά.')
  })
  it('quietly swallows a rejection the handler has already toasted', async () => {
    const refused = Promise.reject(new Error('refused'))
    expect(quietly(refused)).toBeUndefined()
    await expect(refused).rejects.toThrow('refused')
  })
})

describe('costText', () => {
  it('a dish costs per portion', () => {
    expect(costText(recipe(), units)).toBe('€2,84 / μερίδα')
  })
  it('a g or ml preparation costs per 100', () => {
    expect(costText(prep(), units)).toBe('€0,42 / 100 g')
    expect(costText(prep({ yieldUnit: 'ml', perUnitCost: 0.01 }), units)).toBe('€1,00 / 100 ml')
  })
  it('a pc preparation costs per piece', () => {
    expect(costText(prep({ yieldUnit: 'pc', yield: 24, perUnitCost: 0.3 }), units)).toBe('€0,30 / τεμ.')
  })
})

describe('costText on an unexpected unit', () => {
  it('falls back to the unit label from the payload', () => {
    expect(costText(prep({ yieldUnit: 'l', perUnitCost: 1.5 }), [{ id: 'l', label: 'Λίτρο' }])).toBe('€1,50 / Λίτρο')
  })
})

describe('costCard', () => {
  it('shows a dish per portion, with its ingredient count under it', () => {
    expect(costCard(recipe({ ingredientCount: 3 }), units)).toEqual({
      label: 'Κόστος ανά μερίδα', value: '€2,84', sub: '3 υλικά · με τις τελευταίες τιμές',
    })
    expect(costCard(recipe({ ingredientCount: 1 }), units).sub).toBe('1 υλικό · με τις τελευταίες τιμές')
  })
  it('shows a dish of several portions with its batch price', () => {
    expect(costCard(recipe({ yield: 4, batchCost: 11.36 }), units)).toEqual({
      label: 'Κόστος ανά μερίδα', value: '€2,84', sub: 'παρτίδα €11,36 · με τις τελευταίες τιμές',
    })
  })
  it('shows a preparation per 100 of its unit, or per piece', () => {
    expect(costCard(prep({ batchCost: 4.2 }), units)).toEqual({
      label: 'Κόστος ανά 100 g', value: '€0,42', sub: 'παρτίδα €4,20 · με τις τελευταίες τιμές',
    })
    expect(costCard(prep({ yieldUnit: 'pc', yield: 24, perUnitCost: 0.35 }), units).label).toBe('Κόστος ανά τεμάχιο')
    expect(costCard(prep({ yieldUnit: 'pc', yield: 24, perUnitCost: 0.35 }), units).value).toBe('€0,35')
  })
})

describe('yieldText', () => {
  it('a dish counts portions with Greek agreement', () => {
    expect(yieldText(recipe({ yield: 1 }))).toBe('1 μερίδα')
    expect(yieldText(recipe({ yield: 4 }))).toBe('4 μερίδες')
    expect(yieldText(recipe({ yield: 1.5 }))).toBe('1,5 μερίδες')
  })
  it('a preparation names its batch', () => {
    expect(yieldText(prep({ yield: 2000 }))).toBe('2000 g ανά παρτίδα')
    expect(yieldText(prep({ yield: 24, yieldUnit: 'pc' }))).toBe('24 τεμ. ανά παρτίδα')
  })
})

describe('listSubline', () => {
  it('a dish on no menu warns, otherwise counts its items', () => {
    expect(listSubline(recipe({ menuItemCount: 0 }))).toEqual({ text: 'Δεν είναι σε μενού', warn: true })
    expect(listSubline(recipe({ menuItemCount: 1 }))).toEqual({ text: '1 προϊόν μενού', warn: false })
    expect(listSubline(recipe({ menuItemCount: 3 }))).toEqual({ text: '3 προϊόντα μενού', warn: false })
  })
  it('an unused preparation warns, otherwise counts the recipes using it', () => {
    expect(listSubline(prep({ usedInCount: 0 }))).toEqual({ text: 'Δεν χρησιμοποιείται', warn: true })
    expect(listSubline(prep({ usedInCount: 1 }))).toEqual({ text: 'Σε 1 συνταγή', warn: false })
    expect(listSubline(prep({ usedInCount: 2 }))).toEqual({ text: 'Σε 2 συνταγές', warn: false })
  })
})

describe('ingredientSubline', () => {
  const supplies = [
    { id: 7, name: 'Φέτα', groupName: 'Γαλακτοκομικά', price: 9.8, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0098 },
    { id: 8, name: 'Αυγά', groupName: 'Γαλακτοκομικά', price: 9, priceUnit: 'crate', baseUnit: 'pc', baseQuantity: 30, costPerBase: 0.3 },
  ]
  const line = (over) => ({ id: 1, kind: 'supply', refId: 7, name: 'Φέτα', quantity: 100, unit: 'g', cost: 0.98, shareOfBatch: 0.34, problem: null, ...over })

  it('a supply line shows the purchase price and its share of the cost', () => {
    expect(ingredientSubline(line(), supplies)).toEqual({ text: '€9,80 / kg · 34% του κόστους', warn: false })
    expect(ingredientSubline(line({ refId: 8, unit: 'pc', quantity: 2, cost: 0.6 }), supplies)).toEqual({ text: '€9,00 / τελάρο · 34% του κόστους', warn: false })
  })
  it('a preparation line shows the cost per 100, or per piece', () => {
    const tzatziki = line({ kind: 'preparation', refId: 2, name: 'Τζατζίκι', quantity: 100, unit: 'g', cost: 0.42, shareOfBatch: 0.12 })
    expect(ingredientSubline(tzatziki, supplies)).toEqual({ text: '€0,42 ανά 100 g · 12% του κόστους', warn: false })
    const buns = line({ kind: 'preparation', refId: 3, quantity: 2, unit: 'pc', cost: 0.6, shareOfBatch: 0.5 })
    expect(ingredientSubline(buns, supplies)).toEqual({ text: '€0,30 ανά τεμ. · 50% του κόστους', warn: false })
  })
  it('falls back to the share when the supply is not in the list', () => {
    expect(ingredientSubline(line({ refId: 99 }), supplies)).toEqual({ text: '34% του κόστους', warn: false })
  })
  it('a missing pack size and a deleted record read as red problems', () => {
    expect(ingredientSubline(line({ problem: 'missing_base_quantity', cost: 0, shareOfBatch: 0 }), supplies))
      .toEqual({ text: 'Λείπει το περιεχόμενο της μονάδας — ορίστε το στις Προμήθειες', warn: true })
    expect(ingredientSubline(line({ kind: null, refId: null, name: null, problem: 'missing_record', cost: 0, shareOfBatch: 0 }), supplies))
      .toEqual({ text: 'Διαγράφηκε — αφαιρέστε τη γραμμή', warn: true })
  })
  it('a problem kind the server has not taught the page yet still reads as a red problem', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    expect(ingredientSubline(line({ problem: 'something_new' }), supplies))
      .toEqual({ text: 'Πρόβλημα στη γραμμή — ελέγξτε το υλικό', warn: true })
    expect(warn).not.toHaveBeenCalled()
    warn.mockRestore()
  })

  it('the cycle, zero-yield and nested problems are red too', () => {
    expect(ingredientSubline(line({ problem: 'cycle' }), supplies)).toEqual({ text: 'Κυκλική αναφορά — αφαιρέστε τη γραμμή', warn: true })
    expect(ingredientSubline(line({ problem: 'zero_yield' }), supplies).warn).toBe(true)
    expect(ingredientSubline(line({ kind: 'preparation', problem: 'nested_problem' }), supplies))
      .toEqual({ text: 'Πρόβλημα μέσα στην παρασκευή — ανοίξτε τη να το δείτε', warn: true })
  })
})

describe('food cost', () => {
  it('foodCostBand at its boundaries', () => {
    expect(foodCostBand(0.35)).toBe('good')
    expect(foodCostBand(0.351)).toBe('warn')
    expect(foodCostBand(0.45)).toBe('warn')
    expect(foodCostBand(0.451)).toBe('bad')
    expect(foodCostBand(0)).toBe('good')
  })
  it('bands an unpriced item neutrally, not amber: it is not a dish that is slipping', () => {
    expect(foodCostBand(null)).toBe('default')
    expect(foodCostBand(undefined)).toBe('default')
    expect(foodCostBand('nonsense')).toBe('default')
  })
  it('foodCostText rounds to a whole percent and dashes an unknown price', () => {
    expect(foodCostText(0.32)).toBe('32% food cost')
    expect(foodCostText(0.3449)).toBe('34% food cost')
    expect(foodCostText(null)).toBe('—')
  })
})

describe('summaryText and unlinkedCount', () => {
  const recipes = [recipe({ id: 1 }), recipe({ id: 2 }), prep({ id: 3 })]
  const item = (over) => ({ id: 1, name: 'Σαλάτα', menuName: 'Φαγητό', price: 8, recipeId: null, isDrink: false, ...over })

  it('counts only active non-drink items without a recipe', () => {
    const items = [item({ id: 1 }), item({ id: 2, isDrink: true }), item({ id: 3, recipeId: 5 })]
    expect(unlinkedCount(items)).toBe(1)
    expect(unlinkedCount([])).toBe(0)
  })
  it('with the unlinked tail', () => {
    expect(summaryText({ recipes, menuItems: [item({ id: 1 }), item({ id: 2, isDrink: true }), item({ id: 3, recipeId: 5 })] }))
      .toBe('2 συνταγές πιάτων · 1 παρασκευή · 1 προϊόν μενού χωρίς συνταγή')
    expect(summaryText({ recipes, menuItems: [item({ id: 1 }), item({ id: 2 })] }))
      .toBe('2 συνταγές πιάτων · 1 παρασκευή · 2 προϊόντα μενού χωρίς συνταγή')
  })
  it('without the tail when every item has a recipe', () => {
    expect(summaryText({ recipes: [recipe({ id: 1 }), prep({ id: 2 }), prep({ id: 3 })], menuItems: [item({ recipeId: 1 })] }))
      .toBe('1 συνταγή πιάτου · 2 παρασκευές')
  })
})

describe('searchRecipes', () => {
  const list = [recipe({ id: 1, name: 'Σαλάτα Χωριάτικη' }), prep({ id: 2, name: 'Σάλτσα ντομάτας' }), recipe({ id: 3, name: 'Μουσακάς' })]

  it('filters by kind', () => {
    expect(searchRecipes(list, '', 'all').map((r) => r.id)).toEqual([1, 2, 3])
    expect(searchRecipes(list, '', 'dish').map((r) => r.id)).toEqual([1, 3])
    expect(searchRecipes(list, '', 'prep').map((r) => r.id)).toEqual([2])
  })
  it('matches accentless Greek, and the final sigma', () => {
    expect(searchRecipes(list, 'σαλατα', 'all').map((r) => r.id)).toEqual([1])
    expect(searchRecipes(list, 'ΜΟΥΣΑΚΑΣ', 'all').map((r) => r.id)).toEqual([3])
    expect(searchRecipes(list, 'ντοματασ', 'all').map((r) => r.id)).toEqual([2])
  })
  it('combines the filter and the query', () => {
    expect(searchRecipes(list, 'σαλ', 'prep').map((r) => r.id)).toEqual([2])
    expect(searchRecipes(list, 'zzz', 'all')).toEqual([])
  })
})

describe('quantities', () => {
  it('parseQuantity accepts a decimal comma and rejects what is not a number', () => {
    expect(parseQuantity('12,5')).toBe(12.5)
    expect(parseQuantity('12.5')).toBe(12.5)
    expect(parseQuantity(' 3 ')).toBe(3)
    expect(parseQuantity('0')).toBe(0)
    expect(parseQuantity('')).toBeNull()
    expect(parseQuantity('   ')).toBeNull()
    expect(parseQuantity('abc')).toBeNull()
    expect(parseQuantity('1,2,3')).toBeNull()
    expect(parseQuantity('-1')).toBeNull()
    expect(parseQuantity(null)).toBeNull()
  })
  it('quantityText writes a decimal comma and drops trailing zeros', () => {
    expect(quantityText(12.5)).toBe('12,5')
    expect(quantityText(1000)).toBe('1000')
    expect(quantityText(0.3333333)).toBe('0,333')
    expect(quantityText(0)).toBe('0')
  })
})
