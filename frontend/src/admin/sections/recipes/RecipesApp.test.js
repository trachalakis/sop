import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.name = 'ApiError'; this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import RecipesApp from './RecipesApp.vue'

const units = [
  { id: 'g', label: 'Γραμμάρια' }, { id: 'ml', label: 'Μιλιλίτρα' },
  { id: 'pc', label: 'Τεμάχια' }, { id: 'portion', label: 'Μερίδα' },
]
const supplies = [
  { id: 1, name: 'Μοσχαρίσιος κιμάς', groupName: 'Κρέατα', price: 9.2, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0092 },
  { id: 2, name: 'Γιαούρτι', groupName: 'Γαλακτοκομικά', price: 4, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.004 },
]
const menuItems = () => [
  { id: 11, name: 'Μπιφτέκι', menuName: 'À la carte', price: 12.5, recipeId: 1, isDrink: false },
  { id: 12, name: 'Μπιφτέκι Take-away', menuName: 'Take-away', price: 11, recipeId: null, isDrink: false },
  { id: 13, name: 'Μπύρα', menuName: 'À la carte', price: 4, recipeId: null, isDrink: true },
]
const dishRow = (over = {}) => ({
  id: 1, name: 'Μπιφτέκι', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.84, batchCost: 2.84,
  ingredientCount: 1, menuItemCount: 1, usedInCount: 0, hasProblems: false, ...over,
})
const prepRow = (over = {}) => ({
  id: 2, name: 'Τζατζίκι', kind: 'prep', yield: 2000, yieldUnit: 'g', perUnitCost: 0.0042, batchCost: 8.4,
  ingredientCount: 1, menuItemCount: 0, usedInCount: 0, hasProblems: false, ...over,
})

const mince = (over = {}) => ({ id: 101, kind: 'supply', refId: 1, name: 'Μοσχαρίσιος κιμάς', quantity: 180, unit: 'g', cost: 1.66, shareOfBatch: 0.58, problem: null, ...over })
const yoghurt = (over = {}) => ({ id: 102, kind: 'supply', refId: 2, name: 'Γιαούρτι', quantity: 100, unit: 'g', cost: 0.4, shareOfBatch: 0.12, problem: null, ...over })

const dish = (over = {}) => ({
  ...dishRow(), method: 'Ψήσε και σερβίρισε.',
  ingredients: [mince()],
  menuItems: [{ id: 11, name: 'Μπιφτέκι', menuName: 'À la carte', price: 12.5, foodCost: 0.227 }],
  usedIn: [], problems: [], ...over,
})
const prep = (over = {}) => ({
  ...prepRow(), method: '',
  ingredients: [yoghurt({ id: 201, quantity: 2000, cost: 8.4, shareOfBatch: 1 })],
  menuItems: [], usedIn: [], problems: [], ...over,
})

const data = () => ({ recipes: [dishRow(), prepRow()], supplies, menuItems: menuItems(), units })
const props = (over = {}) => ({ data: data(), selected: null, ...over })

/** The default server: the list payload for the list URL, the matching detail pair for a recipe URL. */
function serveGets() {
  api.get.mockImplementation((url) => {
    if (url === '/admin/api/recipes') return Promise.resolve(data())
    if (url === '/admin/api/recipes/1') return Promise.resolve({ recipe: dish(), summary: dishRow() })
    if (url === '/admin/api/recipes/2') return Promise.resolve({ recipe: prep(), summary: prepRow() })
    return Promise.reject(new ApiError(404, 'not_found', 'Η συνταγή δεν βρέθηκε'))
  })
}

const mounted = []
function mountApp(p = props()) {
  const w = mount(RecipesApp, { props: p, attachTo: document.body })
  mounted.push(w)
  return w
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)
// The list rows also carry a "name" hook, so the editor's field is always looked up inside the editor.
const editorName = (w) => w.find('.bo-editor [data-test="name"]')
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

/** Opens recipe 1 through the list, the way the owner does. */
async function open(w, id = 1) {
  await hook(w, `recipe-${id}`).trigger('click')
  await flushPromises()
}

describe('RecipesApp', () => {
  let errors
  let warns
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/recipes')
    useToast().message.value = ''
    serveGets()
  })

  afterEach(() => {
    while (mounted.length > 0) mounted.pop().unmount()
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('renders the header summary, both create buttons and the list from its props', () => {
    const w = mountApp()
    expect(w.find('.bo-header__title').text()).toBe('Συνταγές')
    expect(w.find('.bo-header__summary').text()).toBe('1 συνταγή πιάτου · 1 παρασκευή · 1 προϊόν μενού χωρίς συνταγή')
    expect(hook(w, 'new-prep').text()).toBe('+ Νέα παρασκευή')
    expect(hook(w, 'new-dish').text()).toBe('+ Νέα συνταγή πιάτου')
    expect(w.findAll('.bo-recipe-row [data-test="name"]').map((n) => n.text())).toEqual(['Μπιφτέκι', 'Τζατζίκι'])
    expect(hook(w, 'unlinked-note').text()).toBe('1 προϊόν μενού δεν έχει συνταγή — το κόστος του είναι άγνωστο στις αναφορές.')
    expect(hook(w, 'editor-empty').text()).toBe('Διαλέξτε μια συνταγή αριστερά, ή ξεκινήστε μια νέα.')
    expect(hook(w, 'create-for-item').exists()).toBe(false)
  })

  it('selecting a recipe in the list loads the editor and mirrors the url', async () => {
    const w = mountApp()
    await open(w)

    expect(api.get).toHaveBeenCalledWith('/admin/api/recipes/1')
    expect(hook(w, 'editor-empty').exists()).toBe(false)
    expect(editorName(w).element.value).toBe('Μπιφτέκι')
    expect(hook(w, 'cost-label').text()).toBe('Κόστος ανά μερίδα')
    expect(hook(w, 'cost-value').text()).toBe('€2,84')
    expect(hook(w, 'cost-sub').text()).toBe('1 υλικό · με τις τελευταίες τιμές')
    expect(hook(w, 'save-note').text()).toBe('Αποθηκεύεται αυτόματα · τα κόστη χρησιμοποιούν τις τελευταίες τιμές από τις Προμήθειες')
    expect(hook(w, 'recipe-1').classes()).toContain('is-selected')
    expect(params()).toEqual({ recipe: '1' })
  })

  it('opening a recipe refreshes its list row from the summary the detail came with', async () => {
    const w = mountApp()
    expect(hook(w, 'recipe-1').find('[data-test="cost"]').text()).toBe('€2,84 / μερίδα')

    // A supply's price moved since the page was served, so the pair the server answers with is dearer.
    api.get.mockImplementation(() => Promise.resolve({
      recipe: dish({ perUnitCost: 3.5, batchCost: 3.5 }),
      summary: dishRow({ perUnitCost: 3.5, batchCost: 3.5 }),
    }))
    await open(w)

    expect(hook(w, 'cost-value').text()).toBe('€3,50')
    expect(hook(w, 'recipe-1').find('[data-test="cost"]').text()).toBe('€3,50 / μερίδα')
  })

  it('opens the recipe the server pre-selected without fetching it again', () => {
    const w = mountApp(props({ selected: dish() }))
    expect(editorName(w).element.value).toBe('Μπιφτέκι')
    expect(api.get).not.toHaveBeenCalled()
    expect(params()).toEqual({ recipe: '1' })
  })

  it('filtering and searching the list narrow the rows', async () => {
    const w = mountApp()
    await hook(w, 'filter-prep').trigger('click')
    expect(w.findAll('.bo-recipe-row [data-test="name"]').map((n) => n.text())).toEqual(['Τζατζίκι'])

    await hook(w, 'filter-all').trigger('click')
    await hook(w, 'list-search').setValue('μπιφ')
    expect(w.findAll('.bo-recipe-row [data-test="name"]').map((n) => n.text())).toEqual(['Μπιφτέκι'])

    await hook(w, 'list-search').setValue('ζζζ')
    expect(hook(w, 'list-empty').text()).toBe('Καμία συνταγή δεν ταιριάζει.')
  })

  it('adding an ingredient through the picker updates the cost card from the response', async () => {
    const w = mountApp()
    await open(w)

    await hook(w, 'add-ingredient').trigger('click')
    expect(hook(w, 'picker').exists()).toBe(true)
    expect(hook(w, 'pick-supply-2').exists()).toBe(true)
    expect(hook(w, 'pick-prep-2').exists()).toBe(true)

    const grown = dish({ ingredients: [mince(), yoghurt()], ingredientCount: 2, perUnitCost: 3.24, batchCost: 3.24 })
    api.post.mockResolvedValueOnce({ recipe: grown, summary: dishRow({ ingredientCount: 2, perUnitCost: 3.24, batchCost: 3.24 }) })
    await hook(w, 'pick-supply-2').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes/1/ingredients', { kind: 'supply', refId: 2 })
    expect(hook(w, 'picker').exists()).toBe(false)
    expect(hook(w, 'cost-value').text()).toBe('€3,24')
    expect(hook(w, 'cost-sub').text()).toBe('2 υλικά · με τις τελευταίες τιμές')
    expect(w.findAll('[data-test="ingredients"] .bo-table__row [data-test="name"]').map((n) => n.text()))
      .toEqual(['Μοσχαρίσιος κιμάς', 'Γιαούρτι'])
    expect(hook(w, 'recipe-1').find('[data-test="cost"]').text()).toBe('€3,24 / μερίδα')
  })

  it('typing a quantity saves once and updates the cost from the response', async () => {
    const w = mountApp()
    await open(w)

    const heavier = dish({ ingredients: [mince({ quantity: 220, cost: 2.02 })], perUnitCost: 3.2, batchCost: 3.2 })
    api.put.mockResolvedValueOnce({ recipe: heavier, summary: dishRow({ perUnitCost: 3.2, batchCost: 3.2 }) })

    const qty = w.find('[data-test="ingredients"] [data-test="qty"]')
    await qty.setValue('220')
    vi.advanceTimersByTime(300)
    expect(api.put).not.toHaveBeenCalled()
    vi.advanceTimersByTime(300)
    await flushPromises()

    expect(api.put).toHaveBeenCalledTimes(1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/ingredients/101', { quantity: 220 })
    expect(hook(w, 'cost-value').text()).toBe('€3,20')
    expect(w.find('[data-test="ingredients"] [data-test="cost"]').text()).toBe('€2,02')
  })

  it('linking a menu item shows it with its food-cost chip', async () => {
    const w = mountApp()
    await open(w)
    expect(hook(w, 'fc-11').text()).toBe('23% food cost')

    const linked = dish({
      menuItemCount: 2,
      menuItems: [
        { id: 11, name: 'Μπιφτέκι', menuName: 'À la carte', price: 12.5, foodCost: 0.227 },
        { id: 12, name: 'Μπιφτέκι Take-away', menuName: 'Take-away', price: 11, foodCost: 0.258 },
      ],
    })
    api.put.mockResolvedValueOnce({ recipe: linked, summary: dishRow({ menuItemCount: 2 }) })

    await hook(w, 'link-select').setValue('12')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/12/recipe', { recipeId: 1 })
    expect(hook(w, 'link-12').find('[data-test="link-meta"]').text()).toBe('Take-away · πωλείται €11,00')
    expect(hook(w, 'fc-12').text()).toBe('26% food cost')
    expect(hook(w, 'fc-12').classes()).toContain('bo-chip--fc-good')
    // The item left the "needs a recipe" set, so the header and the list note follow.
    expect(w.find('.bo-header__summary').text()).toBe('1 συνταγή πιάτου · 1 παρασκευή')
    expect(hook(w, 'all-linked').text()).toBe('Κάθε προϊόν μενού έχει συνταγή.')
  })

  it('"+ Νέα παρασκευή" creates it, selects it and leaves the picker open', async () => {
    const w = mountApp()
    const made = prep({ id: 3, name: 'Νέα παρασκευή', yield: 1000, batchCost: 0, perUnitCost: 0, ingredients: [], ingredientCount: 0 })
    const madeRow = prepRow({ id: 3, name: 'Νέα παρασκευή', yield: 1000, batchCost: 0, perUnitCost: 0, ingredientCount: 0 })
    api.post.mockResolvedValueOnce({ recipe: made, summary: madeRow })

    await hook(w, 'new-prep').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes', { name: 'Νέα παρασκευή', kind: 'prep' })
    expect(editorName(w).element.value).toBe('Νέα παρασκευή')
    expect(hook(w, 'picker').exists()).toBe(true)
    expect(hook(w, 'recipe-3').classes()).toContain('is-selected')
    expect(params()).toEqual({ recipe: '3' })
    expect(w.find('.bo-toast').text()).toBe('Δημιουργήθηκε · Νέα παρασκευή')
  })

  it('deleting asks first, then clears the editor and the row', async () => {
    const w = mountApp()
    await open(w)

    await hook(w, 'delete').trigger('click')
    expect(hook(w, 'delete-confirm').text()).toContain('Διαγραφή «Μπιφτέκι»;')
    expect(hook(w, 'delete-confirm').text()).toContain('1 προϊόν μενού θα μείνει χωρίς συνταγή.')
    expect(api.delete).not.toHaveBeenCalled()

    api.delete.mockResolvedValueOnce(null)
    api.get.mockImplementationOnce(() => Promise.resolve({ ...data(), recipes: [prepRow()] }))
    await hook(w, 'delete-confirm').find('.bo-btn--danger').trigger('click')
    await flushPromises()

    expect(api.delete).toHaveBeenCalledWith('/admin/api/recipes/1')
    expect(hook(w, 'editor-empty').exists()).toBe(true)
    expect(hook(w, 'recipe-1').exists()).toBe(false)
    expect(params()).toEqual({})
    expect(w.find('.bo-toast').text()).toBe('Διαγράφηκε · Μπιφτέκι')
  })

  it('?item= with no recipe offers to create one, which creates then links', async () => {
    window.history.replaceState(null, '', '/admin/recipes?item=12')
    const w = mountApp()

    expect(hook(w, 'editor-empty').exists()).toBe(true)
    expect(hook(w, 'create-for-item').text()).toBe('Δημιουργία συνταγής για Μπιφτέκι Take-away')

    const made = dish({ id: 3, name: 'Μπιφτέκι Take-away', ingredients: [], ingredientCount: 0, menuItems: [], menuItemCount: 0, perUnitCost: 0, batchCost: 0 })
    const madeRow = dishRow({ id: 3, name: 'Μπιφτέκι Take-away', ingredientCount: 0, menuItemCount: 0, perUnitCost: 0, batchCost: 0 })
    api.post.mockResolvedValueOnce({ recipe: made, summary: madeRow })
    api.put.mockResolvedValueOnce({
      recipe: { ...made, menuItemCount: 1, menuItems: [{ id: 12, name: 'Μπιφτέκι Take-away', menuName: 'Take-away', price: 11, foodCost: 0 }] },
      summary: { ...madeRow, menuItemCount: 1 },
    })

    await hook(w, 'create-for-item').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes', { name: 'Μπιφτέκι Take-away', kind: 'dish' })
    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/12/recipe', { recipeId: 3 })
    expect(hook(w, 'create-for-item').exists()).toBe(false)
    expect(editorName(w).element.value).toBe('Μπιφτέκι Take-away')
    expect(hook(w, 'link-12').exists()).toBe(true)
    expect(params()).toEqual({ recipe: '3' })
  })

  it('?item= on an item that already has a recipe offers nothing, and drops the key it resolved', async () => {
    window.history.replaceState(null, '', '/admin/recipes?item=11')
    const w = mountApp(props({ selected: dish() }))
    expect(hook(w, 'create-for-item').exists()).toBe(false)

    // The server already turned ?item= into the selection, so only one key is left to read.
    await flushPromises()
    expect(params()).toEqual({ recipe: '1' })
  })

  it('?item= it could not resolve is kept, because it is why the offer is on screen', async () => {
    window.history.replaceState(null, '', '/admin/recipes?item=12')
    const w = mountApp()
    await flushPromises()

    expect(hook(w, 'create-for-item').exists()).toBe(true)
    expect(params()).toEqual({ item: '12' })
  })

  it('withholds the footer claim while a recipe is loading, keeping the search and filters', async () => {
    const w = mountApp()
    expect(hook(w, 'unlinked-note').exists()).toBe(true)

    let land
    api.get.mockImplementationOnce(() => new Promise((resolve) => { land = resolve }))
    await hook(w, 'recipe-1').trigger('click')

    expect(hook(w, 'unlinked-note').exists()).toBe(false)
    expect(hook(w, 'all-linked').exists()).toBe(false)
    expect(hook(w, 'list-search').exists()).toBe(true)
    expect(hook(w, 'filter-dish').exists()).toBe(true)
    expect(hook(w, 'recipe-1').exists()).toBe(true)

    land({ recipe: dish(), summary: dishRow() })
    await flushPromises()
    expect(hook(w, 'unlinked-note').exists()).toBe(true)
  })

  it('a 409 on a kind switch surfaces in the editor', async () => {
    const w = mountApp()
    await open(w)

    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Συνδεδεμένο με: Μπιφτέκι — αποσυνδέστε τα πρώτα'))
    await hook(w, 'kind-prep').trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/recipes/1', { kind: 'prep', yield: 1000, yieldUnit: 'g' })
    expect(hook(w, 'kind-error').text()).toBe('Συνδεδεμένο με: Μπιφτέκι — αποσυνδέστε τα πρώτα')
    expect(hook(w, 'kind-dish').attributes('aria-checked')).toBe('true')
  })

  it('a used-in row opens that recipe', async () => {
    const w = mountApp()
    api.get.mockImplementation((url) => {
      if (url === '/admin/api/recipes/2') {
        return Promise.resolve({ recipe: prep({ usedIn: [{ recipeId: 1, name: 'Μπιφτέκι', kind: 'dish', quantity: 150, unit: 'g' }], usedInCount: 1 }), summary: prepRow({ usedInCount: 1 }) })
      }
      return Promise.resolve({ recipe: dish(), summary: dishRow() })
    })

    await open(w, 2)
    expect(hook(w, 'used-in-1').text()).toContain('150 g ανά μερίδα')

    await hook(w, 'used-in-1').trigger('click')
    await flushPromises()

    expect(editorName(w).element.value).toBe('Μπιφτέκι')
    expect(params()).toEqual({ recipe: '1' })
  })
})
