import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useRecipes } from './useRecipes.js'

const summary = (over) => ({
  id: 1, name: 'Μουσακάς', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.5, batchCost: 2.5,
  ingredientCount: 2, menuItemCount: 1, usedInCount: 0, hasProblems: false, ...over,
})
const detail = (over) => ({
  ...summary(over), method: '', ingredients: [], menuItems: [], usedIn: [], problems: [], ...over,
})
const line = (over) => ({ id: 11, kind: 'supply', refId: 1, name: 'Ντομάτες', quantity: 100, unit: 'g', cost: 0.5, shareOfBatch: 1, problem: null, ...over })
const item = (over) => ({ id: 1, name: 'Μουσακάς', menuName: 'Κυρίως', price: 9, recipeId: 1, isDrink: false, ...over })

function data() {
  return {
    recipes: [
      summary({ id: 1, name: 'Μουσακάς', menuItemCount: 2 }),
      summary({ id: 2, name: 'Σάλτσα', kind: 'prep', yield: 1000, yieldUnit: 'g', menuItemCount: 0, usedInCount: 1 }),
      summary({ id: 3, name: 'Τζατζίκι', menuItemCount: 0 }),
    ],
    supplies: [
      { id: 1, name: 'Ντομάτες', groupName: 'Λαχανικά', price: 1.5, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0015 },
      { id: 2, name: 'Φέτα', groupName: 'Γαλακτοκομικά', price: 9, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.009 },
    ],
    menuItems: [
      item({ id: 1, name: 'Μουσακάς', recipeId: 1 }),
      item({ id: 2, name: 'Μουσακάς μικρός', recipeId: 1 }),
      item({ id: 3, name: 'Χωριάτικη', recipeId: null }),
      item({ id: 4, name: 'Κόλα', recipeId: null, isDrink: true }),
      item({ id: 5, name: 'Παστίτσιο', recipeId: 3 }),
    ],
    units: [{ id: 'g', label: 'Γραμμάρια' }, { id: 'pc', label: 'Τεμάχια' }],
  }
}

const props = (selected = null) => ({ data: data(), selected })
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const deferred = () => {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

describe('useRecipes', () => {
  let errors
  let warns
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/recipes')
    useToast().message.value = ''
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.restoreAllMocks()
  })

  it('starts from the payload, ordered, with the selected detail from the page', () => {
    window.history.replaceState(null, '', '/admin/recipes?recipe=1')
    const m = useRecipes(props(detail({ id: 1 })))
    expect(m.recipes.value.map((r) => r.id)).toEqual([1, 2, 3])
    expect(m.recipeId.value).toBe(1)
    expect(m.recipe.value.id).toBe(1)
    expect(m.loading.value).toBe(false)
    expect(m.filter.value).toBe('all')
    expect(m.pickerOpen.value).toBe(false)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('drops a recipe url key the page could not resolve and keeps item', async () => {
    window.history.replaceState(null, '', '/admin/recipes?recipe=99&item=3')
    const m = useRecipes(props(null))
    await nextTick()
    expect(m.recipeId.value).toBeNull()
    expect(m.itemId.value).toBe(3)
    expect(params()).toEqual({ item: '3' })
  })

  it('test_select_fetches_the_detail_and_mirrors_the_url', async () => {
    const m = useRecipes(props())
    api.get.mockResolvedValueOnce({ recipe: detail({ id: 2, name: 'Σάλτσα', kind: 'prep' }), summary: summary({ id: 2, name: 'Σάλτσα', kind: 'prep', perUnitCost: 0.01 }) })
    const pending = m.select(2)
    expect(m.loading.value).toBe(true)
    expect(m.recipeId.value).toBe(2)
    expect(m.recipe.value).toBeNull()
    await pending
    expect(api.get).toHaveBeenCalledWith('/admin/api/recipes/2')
    expect(m.recipe.value.id).toBe(2)
    expect(m.loading.value).toBe(false)
    expect(m.recipes.value.find((r) => r.id === 2).perUnitCost).toBe(0.01)
    await nextTick()
    expect(params()).toEqual({ recipe: '2' })
    await m.select(null)
    await nextTick()
    expect(m.recipe.value).toBeNull()
    expect(params()).toEqual({})
  })

  it('selecting clears item and closes the picker', async () => {
    window.history.replaceState(null, '', '/admin/recipes?item=3')
    const m = useRecipes(props())
    m.pickerOpen.value = true
    api.get.mockResolvedValueOnce({ recipe: detail({ id: 1 }), summary: summary({ id: 1 }) })
    await m.select(1)
    expect(m.itemId.value).toBeNull()
    expect(m.pickerOpen.value).toBe(false)
    await nextTick()
    expect(params()).toEqual({ recipe: '1' })
  })

  it('ignores_a_stale_detail_response', async () => {
    const m = useRecipes(props())
    const first = deferred()
    const second = deferred()
    api.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
    const a = m.select(2)
    const b = m.select(3)
    second.resolve({ recipe: detail({ id: 3, name: 'Τζατζίκι' }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
    await b
    expect(m.recipe.value.id).toBe(3)
    expect(m.loading.value).toBe(false)
    first.resolve({ recipe: detail({ id: 2, name: 'Σάλτσα', kind: 'prep' }), summary: summary({ id: 2, name: 'Σάλτσα', kind: 'prep' }) })
    await a
    expect(m.recipe.value.id).toBe(3)
    expect(m.recipeId.value).toBe(3)
    expect(m.loading.value).toBe(false)
  })

  it('a stale detail response does not toast its failure either', async () => {
    const m = useRecipes(props())
    const first = deferred()
    api.get.mockReturnValueOnce(first.promise)
    const a = m.select(2)
    await m.select(null)
    first.reject(new ApiError(404, 'not_found', 'Δεν βρέθηκε'))
    await a
    expect(useToast().message.value).toBe('')
    expect(m.loading.value).toBe(false)
    expect(m.recipeId.value).toBeNull()
  })

  it('a failed detail fetch toasts, clears the selection and stops loading', async () => {
    const m = useRecipes(props())
    api.get.mockRejectedValueOnce(new ApiError(404, 'not_found', 'Δεν βρέθηκε'))
    await m.select(2)
    expect(useToast().message.value).toBe('Δεν βρέθηκε')
    expect(m.recipeId.value).toBeNull()
    expect(m.recipe.value).toBeNull()
    expect(m.loading.value).toBe(false)
  })

  it('a write that lands after another recipe was selected updates only the list', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    const save = deferred()
    api.put.mockReturnValueOnce(save.promise)
    const patching = m.patchRecipe({ name: 'Νέο' })
    api.get.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι' }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
    await m.select(3)
    save.resolve({ recipe: detail({ id: 1, name: 'Νέο' }), summary: summary({ id: 1, name: 'Νέο' }) })
    await patching
    expect(m.recipe.value.id).toBe(3)
    expect(m.recipes.value.find((r) => r.id === 1).name).toBe('Νέο')
    expect(m.busy.value).toBe(false)
  })

  it('createRecipe posts the placeholder name and selects the new row', async () => {
    const m = useRecipes(props())
    api.post.mockResolvedValueOnce({ recipe: detail({ id: 9, name: 'Νέα παρασκευή', kind: 'prep', yield: 1000, yieldUnit: 'g', menuItemCount: 0 }), summary: summary({ id: 9, name: 'Νέα παρασκευή', kind: 'prep', yield: 1000, yieldUnit: 'g', menuItemCount: 0 }) })
    const created = await m.createRecipe('prep')
    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes', { name: 'Νέα παρασκευή', kind: 'prep' })
    expect(created.id).toBe(9)
    expect(m.recipeId.value).toBe(9)
    expect(m.recipe.value.id).toBe(9)
    expect(m.pickerOpen.value).toBe(true)
    expect(m.recipes.value.map((r) => r.name)).toEqual(['Μουσακάς', 'Νέα παρασκευή', 'Σάλτσα', 'Τζατζίκι'])
    expect(useToast().message.value).toBe('Δημιουργήθηκε · Νέα παρασκευή')
    await nextTick()
    expect(params()).toEqual({ recipe: '9' })
  })

  it('createRecipe toasts a failure and returns null', async () => {
    const m = useRecipes(props())
    api.post.mockRejectedValueOnce(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία'))
    expect(await m.createRecipe('dish')).toBeNull()
    expect(useToast().message.value).toBe('Μη έγκυρα στοιχεία')
    expect(m.recipes.value).toHaveLength(3)
    expect(m.pickerOpen.value).toBe(false)
  })

  it('createForItem creates then links in that order', async () => {
    window.history.replaceState(null, '', '/admin/recipes?item=3')
    const m = useRecipes(props())
    const order = []
    api.post.mockImplementationOnce(async () => {
      order.push('create')
      return { recipe: detail({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }), summary: summary({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }) }
    })
    api.put.mockImplementationOnce(async () => {
      order.push('link')
      return { recipe: detail({ id: 9, name: 'Χωριάτικη', menuItemCount: 1, menuItems: [{ id: 3, name: 'Χωριάτικη', menuName: 'Κυρίως', price: 9, foodCost: 0.1 }] }), summary: summary({ id: 9, name: 'Χωριάτικη', menuItemCount: 1 }) }
    })
    await m.createForItem(3)
    expect(order).toEqual(['create', 'link'])
    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes', { name: 'Χωριάτικη', kind: 'dish' })
    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/3/recipe', { recipeId: 9 })
    expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBe(9)
    expect(m.recipe.value.id).toBe(9)
    expect(m.recipe.value.menuItemCount).toBe(1)
    expect(m.recipes.value.find((r) => r.id === 9).menuItemCount).toBe(1)
    expect(m.itemId.value).toBeNull()
    expect(m.unlinkedCount.value).toBe(0)
    await nextTick()
    expect(params()).toEqual({ recipe: '9' })
  })

  it('createForItem keeps the new recipe when the link fails and says so', async () => {
    const m = useRecipes(props())
    api.post.mockResolvedValueOnce({ recipe: detail({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }), summary: summary({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }) })
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Δεν μπορεί να συνδεθεί'))
    await m.createForItem(3)
    expect(m.recipe.value.id).toBe(9)
    expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBeNull()
    expect(useToast().message.value).toBe('Δεν μπορεί να συνδεθεί')
  })

  it('patchRecipe swaps the detail and the summary', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.put.mockResolvedValueOnce({ recipe: detail({ id: 1, name: 'Ζεστός μουσακάς', yield: 4, perUnitCost: 1.25 }), summary: summary({ id: 1, name: 'Ζεστός μουσακάς', yield: 4, perUnitCost: 1.25 }) })
    await m.patchRecipe({ name: 'Ζεστός μουσακάς', yield: 4 })
    expect(api.put).toHaveBeenCalledWith('/admin/api/recipes/1', { name: 'Ζεστός μουσακάς', yield: 4 })
    expect(m.recipe.value.name).toBe('Ζεστός μουσακάς')
    expect(m.recipe.value.perUnitCost).toBe(1.25)
    expect(m.recipes.value.find((r) => r.id === 1)).toMatchObject({ name: 'Ζεστός μουσακάς', yield: 4, perUnitCost: 1.25 })
    expect(m.recipes.value.map((r) => r.id)).toEqual([1, 2, 3])
    expect(useToast().message.value).toBe('')
  })

  it('patchRecipe rethrows a 409 and keeps the state', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Χρησιμοποιείται'))
    await expect(m.patchRecipe({ kind: 'prep' })).rejects.toMatchObject({ status: 409 })
    expect(m.recipe.value.kind).toBe('dish')
    expect(useToast().message.value).toBe('')
    expect(m.busy.value).toBe(false)
  })

  it('addIngredient appends and updates the cost from the response', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.post.mockResolvedValueOnce({
      recipe: detail({ id: 1, perUnitCost: 3.1, ingredientCount: 1, ingredients: [line({ id: 11, refId: 2, name: 'Φέτα' })] }),
      summary: summary({ id: 1, perUnitCost: 3.1, ingredientCount: 1 }),
    })
    await m.addIngredient('supply', 2)
    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes/1/ingredients', { kind: 'supply', refId: 2 })
    expect(m.recipe.value.ingredients.map((i) => i.id)).toEqual([11])
    expect(m.recipe.value.perUnitCost).toBe(3.1)
    expect(m.recipes.value.find((r) => r.id === 1)).toMatchObject({ perUnitCost: 3.1, ingredientCount: 1 })
    expect(useToast().message.value).toBe('Προστέθηκε · Φέτα')
  })

  it('addIngredient toasts the server message on a cycle and changes nothing', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.post.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Κυκλική αναφορά'))
    await m.addIngredient('preparation', 2)
    expect(useToast().message.value).toBe('Κυκλική αναφορά')
    expect(m.recipe.value.ingredients).toEqual([])
  })

  it('setQuantity rethrows a 422 so the field can show it', async () => {
    const m = useRecipes(props(detail({ id: 1, ingredients: [line()] })))
    api.put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { quantity: 'Δώστε έναν αριθμό.' }))
    await expect(m.setQuantity(11, -1)).rejects.toMatchObject({ status: 422, fields: { quantity: 'Δώστε έναν αριθμό.' } })
    expect(api.put).toHaveBeenCalledWith('/admin/api/ingredients/11', { quantity: -1 })
    expect(m.recipe.value.ingredients[0].quantity).toBe(100)
    expect(useToast().message.value).toBe('')
    expect(m.busy.value).toBe(false)
  })

  it('setQuantity swaps in the recalculated cost', async () => {
    const m = useRecipes(props(detail({ id: 1, ingredients: [line()] })))
    api.put.mockResolvedValueOnce({ recipe: detail({ id: 1, perUnitCost: 5, ingredients: [line({ quantity: 250, cost: 1.25 })] }), summary: summary({ id: 1, perUnitCost: 5 }) })
    await m.setQuantity(11, 250)
    expect(m.recipe.value.ingredients[0].quantity).toBe(250)
    expect(m.recipes.value.find((r) => r.id === 1).perUnitCost).toBe(5)
  })

  it('removeIngredient drops the row', async () => {
    const m = useRecipes(props(detail({ id: 1, perUnitCost: 2.5, ingredientCount: 2, ingredients: [line({ id: 11 }), line({ id: 12, refId: 2, name: 'Φέτα' })] })))
    api.delete.mockResolvedValueOnce({ recipe: detail({ id: 1, perUnitCost: 1.5, ingredientCount: 1, ingredients: [line({ id: 12, refId: 2, name: 'Φέτα' })] }), summary: summary({ id: 1, perUnitCost: 1.5, ingredientCount: 1 }) })
    await m.removeIngredient(11)
    expect(api.delete).toHaveBeenCalledWith('/admin/api/ingredients/11')
    expect(m.recipe.value.ingredients.map((i) => i.id)).toEqual([12])
    expect(m.recipes.value.find((r) => r.id === 1)).toMatchObject({ perUnitCost: 1.5, ingredientCount: 1 })
    expect(useToast().message.value).toBe('Αφαιρέθηκε · Ντομάτες')
  })

  it('removeIngredient names a line whose record is gone', async () => {
    const m = useRecipes(props(detail({ id: 1, ingredients: [line({ id: 11, kind: null, refId: null, name: null, problem: 'missing_record' })] })))
    api.delete.mockResolvedValueOnce({ recipe: detail({ id: 1 }), summary: summary({ id: 1 }) })
    await m.removeIngredient(11)
    expect(useToast().message.value).toBe('Αφαιρέθηκε · Υλικό που διαγράφηκε')
  })

  it('deleteRecipe clears the selection and nulls its menu items locally', async () => {
    window.history.replaceState(null, '', '/admin/recipes?recipe=1')
    const m = useRecipes(props(detail({ id: 1, menuItems: [{ id: 1 }, { id: 2 }] })))
    api.delete.mockResolvedValueOnce(null)
    await m.deleteRecipe(1)
    expect(api.delete).toHaveBeenCalledWith('/admin/api/recipes/1')
    expect(m.recipes.value.map((r) => r.id)).toEqual([2, 3])
    expect(m.recipe.value).toBeNull()
    expect(m.recipeId.value).toBeNull()
    expect(m.menuItems.value.filter((i) => [1, 2].includes(i.id)).map((i) => i.recipeId)).toEqual([null, null])
    expect(m.menuItems.value.find((i) => i.id === 5).recipeId).toBe(3)
    expect(m.unlinkedCount.value).toBe(3)
    expect(useToast().message.value).toBe('Διαγράφηκε · Μουσακάς')
    await nextTick()
    expect(params()).toEqual({})
  })

  it('deleteRecipe of another recipe keeps the selection; a 409 rethrows and keeps everything', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Χρησιμοποιείται'))
    await expect(m.deleteRecipe(2)).rejects.toMatchObject({ status: 409 })
    expect(m.recipes.value).toHaveLength(3)
    api.delete.mockResolvedValueOnce(null)
    await m.deleteRecipe(3)
    expect(m.recipe.value.id).toBe(1)
    expect(m.menuItems.value.find((i) => i.id === 5).recipeId).toBeNull()
  })

  it('duplicateRecipe selects the copy', async () => {
    const m = useRecipes(props(detail({ id: 1 })))
    api.post.mockResolvedValueOnce({ recipe: detail({ id: 8, name: 'Μουσακάς (αντίγραφο)', menuItemCount: 0 }), summary: summary({ id: 8, name: 'Μουσακάς (αντίγραφο)', menuItemCount: 0 }) })
    const copy = await m.duplicateRecipe(1)
    expect(api.post).toHaveBeenCalledWith('/admin/api/recipes/1/duplicate')
    expect(copy.id).toBe(8)
    expect(m.recipeId.value).toBe(8)
    expect(m.recipe.value.id).toBe(8)
    expect(m.recipes.value.map((r) => r.id)).toEqual([1, 8, 2, 3])
    expect(useToast().message.value).toBe('Δημιουργήθηκε αντίγραφο · Μουσακάς (αντίγραφο)')
  })

  it('linkMenuItem moves an item from another recipe and decrements the old count locally', async () => {
    const m = useRecipes(props(detail({ id: 3, menuItemCount: 1 })))
    api.put.mockResolvedValueOnce({
      recipe: detail({ id: 3, menuItemCount: 2, menuItems: [{ id: 5, name: 'Παστίτσιο' }, { id: 1, name: 'Μουσακάς' }] }),
      summary: summary({ id: 3, name: 'Τζατζίκι', menuItemCount: 2 }),
    })
    await m.linkMenuItem(1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/1/recipe', { recipeId: 3 })
    expect(m.menuItems.value.find((i) => i.id === 1).recipeId).toBe(3)
    expect(m.recipes.value.find((r) => r.id === 3).menuItemCount).toBe(2)
    expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(1)
    expect(m.recipe.value.menuItems.map((i) => i.id)).toEqual([5, 1])
    expect(useToast().message.value).toBe('Συνδέθηκε · Μουσακάς')
  })

  it('linkMenuItem drops the item from the old recipe when that one is open and never goes below zero', async () => {
    const m = useRecipes(props(detail({ id: 1, menuItemCount: 2, menuItems: [{ id: 1, name: 'Μουσακάς' }, { id: 2, name: 'Μουσακάς μικρός' }] })))
    m.recipes.value = m.recipes.value.map((r) => (r.id === 1 ? { ...r, menuItemCount: 0 } : r))
    api.put.mockResolvedValueOnce({ recipe: detail({ id: 3, menuItemCount: 2 }), summary: summary({ id: 3, name: 'Τζατζίκι', menuItemCount: 2 }) })
    await m.linkMenuItem(1, 3)
    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/1/recipe', { recipeId: 3 })
    expect(m.recipe.value.id).toBe(1)
    expect(m.recipe.value.menuItems.map((i) => i.id)).toEqual([2])
    expect(m.recipe.value.menuItemCount).toBe(1)
    expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(0)
  })

  it('linkMenuItem links a free item without touching other counts, and rethrows a 409', async () => {
    const m = useRecipes(props(detail({ id: 1, menuItemCount: 2 })))
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Μόνο πιάτα'))
    await expect(m.linkMenuItem(3)).rejects.toMatchObject({ status: 409 })
    expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBeNull()
    api.put.mockResolvedValueOnce({ recipe: detail({ id: 1, menuItemCount: 3 }), summary: summary({ id: 1, menuItemCount: 3 }) })
    await m.linkMenuItem(3)
    expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBe(1)
    expect(m.recipes.value.find((r) => r.id === 3).menuItemCount).toBe(0)
    expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(3)
  })

  it('unlinkMenuItem swaps in the affected recipe and frees the item', async () => {
    const m = useRecipes(props(detail({ id: 1, menuItemCount: 2 })))
    api.put.mockResolvedValueOnce({ recipe: detail({ id: 1, menuItemCount: 1 }), summary: summary({ id: 1, menuItemCount: 1 }) })
    await m.unlinkMenuItem(2)
    expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/2/recipe', { recipeId: null })
    expect(m.menuItems.value.find((i) => i.id === 2).recipeId).toBeNull()
    expect(m.recipe.value.menuItemCount).toBe(1)
    expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(1)
    expect(m.unlinkedCount.value).toBe(2)
    expect(useToast().message.value).toBe('Αποσυνδέθηκε · Μουσακάς μικρός')
  })

  it('unlinkMenuItem tolerates a null pair for an item that had no recipe', async () => {
    const m = useRecipes(props(detail({ id: 1, menuItemCount: 2 })))
    api.put.mockResolvedValueOnce({ recipe: null, summary: null })
    await m.unlinkMenuItem(3)
    expect(m.recipe.value.id).toBe(1)
    expect(m.recipes.value).toHaveLength(3)
    expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(2)
    expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBeNull()
  })

  it('setSearch and setFilter narrow visibleRecipes', () => {
    const m = useRecipes(props())
    expect(m.visibleRecipes.value.map((r) => r.id)).toEqual([1, 2, 3])
    m.setFilter('prep')
    expect(m.visibleRecipes.value.map((r) => r.id)).toEqual([2])
    m.setFilter('dish')
    expect(m.visibleRecipes.value.map((r) => r.id)).toEqual([1, 3])
    m.setSearch('τζατζικι')
    expect(m.q.value).toBe('τζατζικι')
    expect(m.visibleRecipes.value.map((r) => r.id)).toEqual([3])
    m.setSearch('σαλτσα')
    expect(m.visibleRecipes.value).toEqual([])
    m.setFilter('all')
    expect(m.visibleRecipes.value.map((r) => r.id)).toEqual([2])
    m.setFilter('nonsense')
    expect(m.filter.value).toBe('all')
  })

  it('derives the header summary, the unlinked count and the linkable items', () => {
    const m = useRecipes(props(detail({ id: 1 })))
    expect(m.summary.value).toBe('2 συνταγές πιάτων · 1 παρασκευή · 1 προϊόν μενού χωρίς συνταγή')
    expect(m.unlinkedCount.value).toBe(1)
    // Only items with no recipe at all, drinks included: 1 and 2 are on this dish, 5 belongs to another one.
    expect(m.linkableItems.value.map((i) => i.id)).toEqual([3, 4])
    m.recipe.value = detail({ id: 2, kind: 'prep' })
    expect(m.linkableItems.value).toEqual([])
    m.recipe.value = null
    expect(m.linkableItems.value).toEqual([])
  })

  it('pickerRows lists preparations first and leaves out the recipe itself, used lines and its direct users', () => {
    const m = useRecipes(props(detail({ id: 1, ingredients: [line({ id: 11, kind: 'supply', refId: 1 })] })))
    expect(m.pickerRows.value.map((r) => `${r.kind}:${r.refId}`)).toEqual(['preparation:2', 'supply:2'])
    m.recipe.value = detail({ id: 3, kind: 'prep', usedIn: [{ recipeId: 1, name: 'Μουσακάς', kind: 'dish', quantity: 1, unit: 'g' }], ingredients: [] })
    expect(m.pickerRows.value.map((r) => `${r.kind}:${r.refId}`)).toEqual(['preparation:2', 'supply:1', 'supply:2'])
    m.recipe.value = detail({ id: 2, kind: 'prep', usedIn: [{ recipeId: 3, name: 'Τζατζίκι', kind: 'dish', quantity: 1, unit: 'g' }] })
    expect(m.pickerRows.value.map((r) => `${r.kind}:${r.refId}`)).toEqual(['supply:1', 'supply:2'])
  })

  describe('pickerRows exclusions', () => {
    const keys = (m) => m.pickerRows.value.map((r) => `${r.kind}:${r.refId}`)

    it('omits the open recipe itself', () => {
      const m = useRecipes(props(detail({ id: 2, kind: 'prep', yield: 1000, yieldUnit: 'g' })))
      expect(keys(m)).not.toContain('preparation:2')
      expect(keys(m)).toEqual(['supply:1', 'supply:2'])
    })

    it('omits a preparation the open recipe already holds', () => {
      const m = useRecipes(props(detail({ id: 1, ingredients: [line({ id: 12, kind: 'preparation', refId: 2, name: 'Σάλτσα' })] })))
      expect(keys(m)).not.toContain('preparation:2')
      expect(keys(m)).toEqual(['supply:1', 'supply:2'])
    })

    it('omits a supply the open recipe already holds, and offers the other', () => {
      const m = useRecipes(props(detail({ id: 1, ingredients: [line({ id: 11, kind: 'supply', refId: 2 })] })))
      expect(keys(m)).not.toContain('supply:2')
      expect(keys(m)).toContain('supply:1')
    })

    it('omits a recipe that uses the open one directly, because adding it would close a cycle', () => {
      const m = useRecipes(props(detail({ id: 3, kind: 'prep', yield: 1000, yieldUnit: 'g', usedIn: [{ recipeId: 2, name: 'Σάλτσα', kind: 'prep', quantity: 1, unit: 'g' }] })))
      expect(keys(m)).not.toContain('preparation:2')
      expect(keys(m)).toEqual(['supply:1', 'supply:2'])
    })

    it('offers nothing while no recipe is open', () => {
      expect(useRecipes(props(null)).pickerRows.value).toEqual([])
    })
  })

  describe('refreshing the list after a write', () => {
    const prepSummary = (over) => summary({ id: 2, name: 'Σάλτσα', kind: 'prep', yield: 1000, yieldUnit: 'g', menuItemCount: 0, usedInCount: 2, ...over })
    const prepDetail = (over) => detail({ ...prepSummary(), ingredients: [line()], ...over })
    const listPayload = (recipes) => ({ recipes, supplies: [], menuItems: [], units: [] })
    // The refresh is fire-and-forget, so tests let the event loop turn instead of awaiting the write.
    const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
    const used = (m) => { m.recipes.value = m.recipes.value.map((r) => (r.id === 2 ? prepSummary() : r)) }
    const fullList = (over = {}) => listPayload([
      summary({ id: 1, name: 'Μουσακάς', ...(over[1] || {}) }),
      prepSummary(over[2] || {}),
      summary({ id: 3, name: 'Τζατζίκι', menuItemCount: 0, ...(over[3] || {}) }),
    ])

    it('a quantity change on a preparation with usedInCount 2 refetches the list so the dependent dish carries the new cost', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      api.put.mockResolvedValueOnce({ recipe: prepDetail({ perUnitCost: 0.02, ingredients: [line({ quantity: 250, cost: 1.25 })] }), summary: prepSummary({ perUnitCost: 0.02 }) })
      api.get.mockResolvedValueOnce(fullList({ 1: { perUnitCost: 4.75, menuItemCount: 2 }, 2: { perUnitCost: 0.02 } }))
      await m.setQuantity(11, 250)
      await flush()
      expect(api.put).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenCalledWith('/admin/api/recipes')
      expect(m.recipes.value.find((r) => r.id === 1).perUnitCost).toBe(4.75)
      expect(m.recipes.value.find((r) => r.id === 2).perUnitCost).toBe(0.02)
      expect(m.recipe.value.id).toBe(2)
      expect(m.recipe.value.ingredients[0].quantity).toBe(250)
      expect(m.busy.value).toBe(false)
    })

    it('the write resolves on its own response, without waiting for the refresh', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      const refresh = deferred()
      api.put.mockResolvedValueOnce({ recipe: prepDetail(), summary: prepSummary() })
      api.get.mockReturnValueOnce(refresh.promise)
      await m.setQuantity(11, 250)
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.busy.value).toBe(false)
      refresh.resolve(fullList({ 1: { perUnitCost: 7 } }))
      await flush()
      expect(m.recipes.value.find((r) => r.id === 1).perUnitCost).toBe(7)
    })

    it('the same change on a preparation nothing uses makes no list call', async () => {
      const m = useRecipes(props(prepDetail({ usedInCount: 0 })))
      m.recipes.value = m.recipes.value.map((r) => (r.id === 2 ? prepSummary({ usedInCount: 0 }) : r))
      api.put.mockResolvedValueOnce({ recipe: prepDetail({ usedInCount: 0, ingredients: [line({ quantity: 250 })] }), summary: prepSummary({ usedInCount: 0, perUnitCost: 0.02 }) })
      await m.setQuantity(11, 250)
      await flush()
      expect(api.put).toHaveBeenCalledTimes(1)
      expect(api.get).not.toHaveBeenCalled()
      expect(m.recipes.value.find((r) => r.id === 2).perUnitCost).toBe(0.02)
    })

    it('patchRecipe, addIngredient (supply) and removeIngredient on a used preparation also refresh', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      const answer = { recipe: prepDetail(), summary: prepSummary() }
      api.put.mockResolvedValueOnce(answer)
      api.post.mockResolvedValueOnce(answer)
      api.delete.mockResolvedValueOnce(answer)
      api.get.mockResolvedValueOnce(fullList()).mockResolvedValueOnce(fullList()).mockResolvedValueOnce(fullList())
      await m.patchRecipe({ yield: 500 })
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      await m.addIngredient('supply', 2)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(2)
      await m.removeIngredient(11)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(3)
    })

    it('adding a preparation line to a recipe nothing uses refreshes, because that preparation is now used', async () => {
      const m = useRecipes(props(detail({ id: 3, name: 'Τζατζίκι' })))
      api.post.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι', ingredients: [line({ id: 31, kind: 'preparation', refId: 2, name: 'Σάλτσα' })] }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
      api.get.mockResolvedValueOnce(fullList({ 2: { usedInCount: 3 } }))
      await m.addIngredient('preparation', 2)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.recipes.value.find((r) => r.id === 2).usedInCount).toBe(3)
    })

    it('removing a preparation line refreshes; removing a supply line from an unused recipe does not', async () => {
      const m = useRecipes(props(detail({ id: 3, name: 'Τζατζίκι', ingredients: [line({ id: 31, kind: 'preparation', refId: 2, name: 'Σάλτσα' }), line({ id: 32 })] })))
      api.delete.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι', ingredients: [line({ id: 32 })] }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
      api.get.mockResolvedValueOnce(fullList({ 2: { usedInCount: 0 } }))
      await m.removeIngredient(31)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.recipes.value.find((r) => r.id === 2).usedInCount).toBe(0)
      api.delete.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι' }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
      await m.removeIngredient(32)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
    })

    it('a failed refresh keeps the list, does not toast over the write and leaves busy off', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      api.put.mockResolvedValueOnce({ recipe: prepDetail({ ingredients: [line({ quantity: 250 })] }), summary: prepSummary({ perUnitCost: 0.02 }) })
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
      await m.setQuantity(11, 250)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.recipes.value.map((r) => r.id)).toEqual([1, 2, 3])
      expect(m.recipes.value.find((r) => r.id === 2).perUnitCost).toBe(0.02)
      expect(m.recipe.value.ingredients[0].quantity).toBe(250)
      expect(useToast().message.value).toBe('')
      expect(m.busy.value).toBe(false)
    })

    it('a slow refresh cannot land over a newer one', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      const slow = deferred()
      const fast = deferred()
      api.put.mockResolvedValueOnce({ recipe: prepDetail(), summary: prepSummary() })
      api.put.mockResolvedValueOnce({ recipe: prepDetail(), summary: prepSummary() })
      api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)
      await m.setQuantity(11, 1)
      await m.setQuantity(11, 2)
      expect(api.get).toHaveBeenCalledTimes(2)
      fast.resolve(fullList({ 1: { perUnitCost: 9 } }))
      await flush()
      slow.resolve(fullList({ 1: { perUnitCost: 1 } }))
      await flush()
      expect(m.recipes.value.find((r) => r.id === 1).perUnitCost).toBe(9)
    })

    it('a refresh pending while another recipe is saved does not revert that row', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      const refresh = deferred()
      api.put.mockResolvedValueOnce({ recipe: prepDetail(), summary: prepSummary() })
      api.get.mockReturnValueOnce(refresh.promise)
      await m.setQuantity(11, 250)
      expect(api.get).toHaveBeenCalledTimes(1)
      api.get.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι' }), summary: summary({ id: 3, name: 'Τζατζίκι' }) })
      await m.select(3)
      api.put.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι', perUnitCost: 6 }), summary: summary({ id: 3, name: 'Τζατζίκι', perUnitCost: 6 }) })
      await m.patchRecipe({ yield: 2 })
      refresh.resolve(fullList({ 3: { perUnitCost: 1 } }))
      await flush()
      expect(m.recipes.value.find((r) => r.id === 3).perUnitCost).toBe(6)
      expect(m.recipe.value.perUnitCost).toBe(6)
    })

    it('a refresh pending while an item moves does not restore the old count', async () => {
      const m = useRecipes(props(prepDetail()))
      used(m)
      const refresh = deferred()
      api.put.mockResolvedValueOnce({ recipe: prepDetail(), summary: prepSummary() })
      api.get.mockReturnValueOnce(refresh.promise)
      await m.setQuantity(11, 250)
      api.put.mockResolvedValueOnce({ recipe: detail({ id: 3, menuItemCount: 2 }), summary: summary({ id: 3, name: 'Τζατζίκι', menuItemCount: 2 }) })
      await m.linkMenuItem(1, 3)
      expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(1)
      refresh.resolve(fullList({ 1: { menuItemCount: 2 } }))
      await flush()
      expect(m.recipes.value.find((r) => r.id === 1).menuItemCount).toBe(1)
    })

    it('a write landing while its own recipe is still being fetched is not overwritten by the older fetch', async () => {
      const m = useRecipes(props(detail({ id: 1 })))
      const fetch = deferred()
      api.get.mockReturnValueOnce(fetch.promise)
      const selecting = m.select(3)
      expect(m.loading.value).toBe(true)
      api.put.mockResolvedValueOnce({ recipe: detail({ id: 3, name: 'Τζατζίκι', perUnitCost: 6 }), summary: summary({ id: 3, name: 'Τζατζίκι', perUnitCost: 6 }) })
      await m.setQuantity(31, 5)
      expect(m.recipe.value.perUnitCost).toBe(6)
      expect(m.loading.value).toBe(false)
      fetch.resolve({ recipe: detail({ id: 3, name: 'Τζατζίκι', perUnitCost: 2.5 }), summary: summary({ id: 3, name: 'Τζατζίκι', perUnitCost: 2.5 }) })
      await selecting
      expect(m.recipe.value.perUnitCost).toBe(6)
      expect(m.recipes.value.find((r) => r.id === 3).perUnitCost).toBe(6)
      expect(m.loading.value).toBe(false)
    })

    it('duplicating a recipe that has preparation lines refreshes, and deleting one with lines does too', async () => {
      const m = useRecipes(props(detail({ id: 3, name: 'Τζατζίκι' })))
      api.post.mockResolvedValueOnce({ recipe: detail({ id: 8, name: 'Τζατζίκι 2', ingredients: [line({ id: 81, kind: 'preparation', refId: 2, name: 'Σάλτσα' })] }), summary: summary({ id: 8, name: 'Τζατζίκι 2' }) })
      const withCopy = fullList()
      withCopy.recipes.push(summary({ id: 8, name: 'Τζατζίκι 2', ingredientCount: 1 }))
      api.get.mockResolvedValueOnce(withCopy)
      await m.duplicateRecipe(3)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.recipes.value.find((r) => r.id === 8).ingredientCount).toBe(1)
      api.delete.mockResolvedValueOnce(null)
      api.get.mockResolvedValueOnce(fullList())
      await m.deleteRecipe(8)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(2)
    })

    it('createForItem links to the id of the recipe it just created', async () => {
      const m = useRecipes(props())
      api.post.mockResolvedValueOnce({ recipe: detail({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }), summary: summary({ id: 9, name: 'Χωριάτικη', menuItemCount: 0 }) })
      api.put.mockResolvedValueOnce({ recipe: detail({ id: 9, name: 'Χωριάτικη', menuItemCount: 1 }), summary: summary({ id: 9, name: 'Χωριάτικη', menuItemCount: 1 }) })
      const select = deferred()
      api.get.mockReturnValueOnce(select.promise)
      m.select(2)
      await m.createForItem(3)
      expect(api.put).toHaveBeenCalledWith('/admin/api/menu-items/3/recipe', { recipeId: 9 })
      expect(m.menuItems.value.find((i) => i.id === 3).recipeId).toBe(9)
    })
  })
})
