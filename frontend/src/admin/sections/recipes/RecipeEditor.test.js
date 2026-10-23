import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import RecipeEditor from './RecipeEditor.vue'

const units = [{ id: 'g', label: 'Γραμμάρια' }, { id: 'ml', label: 'Μιλιλίτρα' }, { id: 'pc', label: 'Τεμάχια' }, { id: 'portion', label: 'Μερίδα' }]
const supplies = [{ id: 1, name: 'Μοσχαρίσιος κιμάς', groupName: 'Κρέατα', price: 9.2, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0092 }]
const summaries = [
  { id: 1, name: 'Μπιφτέκι', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.84, batchCost: 2.84, ingredientCount: 2, menuItemCount: 1, usedInCount: 0, hasProblems: false },
  { id: 2, name: 'Τζατζίκι', kind: 'prep', yield: 2000, yieldUnit: 'g', perUnitCost: 0.0042, batchCost: 8.4, ingredientCount: 6, menuItemCount: 0, usedInCount: 1, hasProblems: false },
]

const line = (over = {}) => ({ id: 101, kind: 'supply', refId: 1, name: 'Μοσχαρίσιος κιμάς', quantity: 180, unit: 'g', cost: 1.66, shareOfBatch: 0.6, problem: null, ...over })
const dish = (over = {}) => ({
  id: 1, name: 'Μπιφτέκι', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.84, batchCost: 2.84,
  ingredientCount: 3, menuItemCount: 2, usedInCount: 0, hasProblems: false, method: 'Ψήσε και σερβίρισε.',
  ingredients: [line()],
  menuItems: [{ id: 11, name: 'Μπιφτέκι', menuName: 'À la carte', price: 12.5, foodCost: 0.3 }],
  usedIn: [], problems: [], ...over,
})
const prep = (over = {}) => dish({
  id: 2, name: 'Τζατζίκι', kind: 'prep', yield: 2000, yieldUnit: 'g', perUnitCost: 0.0042, batchCost: 8.4,
  ingredientCount: 6, menuItemCount: 0, usedInCount: 1, menuItems: [],
  usedIn: [{ recipeId: 1, name: 'Μπιφτέκι', kind: 'dish', quantity: 150, unit: 'g' }], ...over,
})

const apiError = (message, status = 409) => Object.assign(new Error(message), { name: 'ApiError', status, code: status === 409 ? 'conflict' : 'validation', fields: {} })

function mountEditor(over = {}, props = {}) {
  const handlers = {
    onPatch: vi.fn().mockResolvedValue({}),
    onAddIngredient: vi.fn().mockResolvedValue({}),
    onQuantity: vi.fn().mockResolvedValue({}),
    onRemoveIngredient: vi.fn().mockResolvedValue({}),
    onLink: vi.fn().mockResolvedValue({}),
    onUnlink: vi.fn().mockResolvedValue({}),
    onDelete: vi.fn().mockResolvedValue({}),
    onDuplicate: vi.fn().mockResolvedValue({}),
    ...over,
  }
  const w = mount(RecipeEditor, {
    props: {
      recipe: dish(), supplies, recipes: summaries, units, linkable: [], busy: false, pickerOpen: false,
      pickerRows: [{ kind: 'supply', refId: 1, name: 'Μοσχαρίσιος κιμάς' }],
      ...handlers, ...props,
    },
    attachTo: document.body,
  })
  return { w, ...handlers }
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)

describe('RecipeEditor', () => {
  let errors
  let warns
  beforeEach(() => {
    vi.useFakeTimers()
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('invites the owner to pick a recipe when none is open', () => {
    const { w } = mountEditor({}, { recipe: null })
    expect(hook(w, 'editor-empty').text()).toBe('Διαλέξτε μια συνταγή αριστερά, ή ξεκινήστε μια νέα.')
    expect(hook(w, 'name').exists()).toBe(false)
  })

  it('shows the name, the kind, the yield and the method of the open recipe', () => {
    const { w } = mountEditor()
    expect(hook(w, 'name').element.value).toBe('Μπιφτέκι')
    expect(hook(w, 'kind-dish').attributes('aria-checked')).toBe('true')
    expect(hook(w, 'kind-prep').attributes('aria-checked')).toBe('false')
    expect(hook(w, 'yield').element.value).toBe('1')
    expect(w.text()).toContain('κάνει')
    expect(w.text()).toContain('μερίδα')
    expect(hook(w, 'yield-unit').exists()).toBe(false)
    expect(hook(w, 'method').element.value).toBe('Ψήσε και σερβίρισε.')
    expect(hook(w, 'save-note').text()).toBe('Αποθηκεύεται αυτόματα · τα κόστη χρησιμοποιούν τις τελευταίες τιμές από τις Προμήθειες')
  })

  it('offers the yield unit of a preparation, without μερίδα', () => {
    const { w } = mountEditor({}, { recipe: prep() })
    expect(hook(w, 'kind-prep').attributes('aria-checked')).toBe('true')
    expect(hook(w, 'yield').element.value).toBe('2000')
    expect(hook(w, 'yield-unit').element.value).toBe('g')
    expect(hook(w, 'yield-unit').findAll('option').map((o) => o.element.value)).toEqual(['g', 'ml', 'pc'])
    expect(w.text()).toContain('ανά παρτίδα')
  })

  it('patches kind, yield and yield unit in one call when the kind switches', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'kind-prep').trigger('click')
    await flushPromises()
    expect(onPatch).toHaveBeenCalledTimes(1)
    expect(onPatch).toHaveBeenCalledWith({ kind: 'prep', yield: 1000, yieldUnit: 'g' })

    const { w: w2, onPatch: patch2 } = mountEditor({}, { recipe: prep() })
    await hook(w2, 'kind-dish').trigger('click')
    await flushPromises()
    expect(patch2).toHaveBeenCalledTimes(1)
    expect(patch2).toHaveBeenCalledWith({ kind: 'dish', yield: 1, yieldUnit: 'portion' })
  })

  it('does nothing when the kind already open is clicked', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'kind-dish').trigger('click')
    await flushPromises()
    expect(onPatch).not.toHaveBeenCalled()
  })

  it('shows the server message on a refused kind switch and leaves the control where it was', async () => {
    const onPatch = vi.fn().mockRejectedValue(apiError('Συνδεδεμένο με: Μπιφτέκι — αποσυνδέστε τα πρώτα'))
    const { w } = mountEditor({ onPatch })
    await hook(w, 'kind-prep').trigger('click')
    await flushPromises()
    expect(hook(w, 'kind-error').text()).toBe('Συνδεδεμένο με: Μπιφτέκι — αποσυνδέστε τα πρώτα')
    expect(hook(w, 'kind-dish').attributes('aria-checked')).toBe('true')
    expect(hook(w, 'kind-prep').attributes('aria-checked')).toBe('false')
  })

  it('points the kind control and the yield field at their errors, so each is read out', async () => {
    const onPatch = vi.fn().mockRejectedValue(apiError('Συνδεδεμένο με: Μπιφτέκι — αποσυνδέστε τα πρώτα'))
    const { w } = mountEditor({ onPatch })
    const group = () => w.find('[role="radiogroup"]')
    expect(group().attributes('aria-describedby')).toBeUndefined()
    expect(hook(w, 'yield').attributes('aria-describedby')).toBeUndefined()

    await hook(w, 'kind-prep').trigger('click')
    await flushPromises()
    expect(hook(w, 'kind-error').attributes('id')).toBe('bo-recipe-kind-error')
    expect(group().attributes('aria-describedby')).toBe('bo-recipe-kind-error')

    await hook(w, 'yield').setValue('0')
    await hook(w, 'yield').trigger('blur')
    await flushPromises()
    expect(hook(w, 'yield-error').attributes('id')).toBe('bo-recipe-yield-error')
    expect(hook(w, 'yield').attributes('aria-describedby')).toBe('bo-recipe-yield-error')
    expect(hook(w, 'yield').attributes('aria-invalid')).toBe('true')
  })

  it('saves the name once, 600 ms after the last keystroke', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'name').setValue('Μπιφτέκι σχάρας')
    vi.advanceTimersByTime(599)
    expect(onPatch).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    await flushPromises()
    expect(onPatch).toHaveBeenCalledTimes(1)
    expect(onPatch).toHaveBeenCalledWith({ name: 'Μπιφτέκι σχάρας' })
    expect(hook(w, 'name-error').exists()).toBe(false)
  })

  it('refuses to save an empty name', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'name').setValue('   ')
    await hook(w, 'name').trigger('blur')
    vi.advanceTimersByTime(2000)
    await flushPromises()
    expect(onPatch).not.toHaveBeenCalled()
    expect(hook(w, 'name-error').text()).toBe('Δώστε όνομα.')
  })

  it('saves the method once per typing pause', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'method').setValue('Βήμα 1')
    vi.advanceTimersByTime(300)
    await hook(w, 'method').setValue('Βήμα 1, βήμα 2')
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(onPatch).toHaveBeenCalledTimes(1)
    expect(onPatch).toHaveBeenCalledWith({ method: 'Βήμα 1, βήμα 2' })
  })

  it('saves the yield, and refuses a yield of zero or nonsense', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'yield').setValue('4')
    await hook(w, 'yield').trigger('blur')
    await flushPromises()
    expect(onPatch).toHaveBeenCalledWith({ yield: 4 })

    await hook(w, 'yield').setValue('0')
    await hook(w, 'yield').trigger('blur')
    await flushPromises()
    expect(onPatch).toHaveBeenCalledTimes(1)
    expect(hook(w, 'yield-error').text()).toBe('Δώστε αριθμό μεγαλύτερο από μηδέν.')
  })

  it('saves a new yield unit, and falls back to the stored one when it is refused', async () => {
    const { w, onPatch } = mountEditor({}, { recipe: prep() })
    await hook(w, 'yield-unit').setValue('ml')
    await flushPromises()
    expect(onPatch).toHaveBeenCalledWith({ yieldUnit: 'ml' })

    const onPatchFails = vi.fn().mockRejectedValue(apiError('Χρησιμοποιείται σε: Μπιφτέκι — αφαιρέστε το από εκεί πρώτα'))
    const { w: w2 } = mountEditor({ onPatch: onPatchFails }, { recipe: prep() })
    await hook(w2, 'yield-unit').setValue('pc')
    await flushPromises()
    expect(hook(w2, 'yield-error').text()).toBe('Χρησιμοποιείται σε: Μπιφτέκι — αφαιρέστε το από εκεί πρώτα')
    expect(hook(w2, 'yield-unit').element.value).toBe('g')
  })

  it('drops a pending edit when another recipe is opened', async () => {
    const { w, onPatch } = mountEditor()
    await hook(w, 'name').setValue('Μισογραμμένο')
    await w.setProps({ recipe: prep() })
    vi.advanceTimersByTime(2000)
    await flushPromises()
    expect(onPatch).not.toHaveBeenCalled()
    expect(hook(w, 'name').element.value).toBe('Τζατζίκι')
  })

  it('reads the cost card off the server numbers, per portion for a dish', () => {
    const { w } = mountEditor()
    expect(hook(w, 'cost-label').text()).toBe('Κόστος ανά μερίδα')
    expect(hook(w, 'cost-value').text()).toBe('€2,84')
    expect(hook(w, 'cost-sub').text()).toBe('3 υλικά · με τις τελευταίες τιμές')
    expect(hook(w, 'cost-card').exists()).toBe(true)
  })

  it('reads the cost card per 100 g for a preparation, and per piece for a pc one', () => {
    const { w } = mountEditor({}, { recipe: prep() })
    expect(hook(w, 'cost-label').text()).toBe('Κόστος ανά 100 g')
    expect(hook(w, 'cost-value').text()).toBe('€0,42')
    expect(hook(w, 'cost-sub').text()).toBe('παρτίδα €8,40 · με τις τελευταίες τιμές')

    const { w: pieces } = mountEditor({}, { recipe: prep({ yieldUnit: 'pc', yield: 24, perUnitCost: 0.35, batchCost: 8.4 }) })
    expect(hook(pieces, 'cost-label').text()).toBe('Κόστος ανά τεμάχιο')
    expect(hook(pieces, 'cost-value').text()).toBe('€0,35')
  })

  it('heads the ingredient table and keeps the cost column hidable', () => {
    const { w } = mountEditor()
    const head = hook(w, 'ingredients').find('.bo-table__head')
    expect(head.findAll('span').map((s) => s.text())).toEqual(['Υλικό', 'Ποσότητα', 'Κόστος', ''])
    expect(head.find('.bo-col-cost').text()).toBe('Κόστος')
  })

  it('renders one row per ingredient and passes the quantity handler through', async () => {
    const { w, onQuantity } = mountEditor({}, { recipe: dish({ ingredients: [line(), line({ id: 102, name: 'Ψωμάκι', quantity: 1, unit: 'pc', cost: 0.4 })] }) })
    const rows = hook(w, 'ingredients').findAll('.bo-table__row')
    expect(rows).toHaveLength(2)
    expect(rows[1].find('[data-test="name"]').text()).toBe('Ψωμάκι')
    await rows[0].find('[data-test="qty"]').setValue('200')
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(onQuantity).toHaveBeenCalledWith(101, 200)
  })

  it('keys the rows by ingredient id, so a removed row cannot save under its neighbour', async () => {
    const two = [line(), line({ id: 102, name: 'Ψωμάκι', quantity: 1, unit: 'pc', cost: 0.4 })]
    const { w, onQuantity } = mountEditor({}, { recipe: dish({ ingredients: two }) })
    await hook(w, 'ingredients').findAll('.bo-table__row')[0].find('[data-test="qty"]').setValue('55')
    await w.setProps({ recipe: dish({ ingredients: [two[1]] }) })
    vi.advanceTimersByTime(2000)
    await flushPromises()
    expect(onQuantity).not.toHaveBeenCalled()
  })

  it('still renders a line whose record is gone, with its remove button', async () => {
    const { w, onRemoveIngredient } = mountEditor({}, { recipe: dish({ ingredients: [line({ name: '', problem: 'missing_record', cost: 0 }), line({ id: 102 })] }) })
    const row = hook(w, 'ingredients').findAll('.bo-table__row')[0]
    expect(row.find('[data-test="name"]').text()).toBe('Υλικό που διαγράφηκε')
    expect(row.find('[data-test="sub"]').text()).toBe('Διαγράφηκε — αφαιρέστε τη γραμμή')
    await row.find('[data-test="remove"]').trigger('click')
    await flushPromises()
    expect(onRemoveIngredient).toHaveBeenCalledWith(101)
  })

  it('asks before removing the last ingredient', async () => {
    const { w, onRemoveIngredient } = mountEditor()
    await hook(w, 'ingredients').find('[data-test="remove"]').trigger('click')
    expect(onRemoveIngredient).not.toHaveBeenCalled()
    expect(hook(w, 'ingredient-confirm').text()).toContain('Αφαίρεση του μοναδικού υλικού;')
    expect(hook(w, 'ingredient-confirm').text()).toContain('Η συνταγή θα μείνει χωρίς υλικά και το κόστος της θα γίνει μηδέν.')
    const buttons = hook(w, 'ingredient-confirm').findAll('button')
    expect(buttons.map((b) => b.text())).toEqual(['Αφαίρεση', 'Διατήρηση'])
    await buttons[1].trigger('click')
    expect(onRemoveIngredient).not.toHaveBeenCalled()
    expect(hook(w, 'ingredient-confirm').exists()).toBe(false)

    await hook(w, 'ingredients').find('[data-test="remove"]').trigger('click')
    await hook(w, 'ingredient-confirm').findAll('button')[0].trigger('click')
    await flushPromises()
    expect(onRemoveIngredient).toHaveBeenCalledWith(101)
  })

  it('shows the ingredient empty state and the add button', async () => {
    const { w } = mountEditor({}, { recipe: dish({ ingredients: [], ingredientCount: 0 }) })
    expect(hook(w, 'ingredients').text()).toContain('Κανένα υλικό ακόμη — προσθέστε προμήθειες ή παρασκευές.')
    expect(hook(w, 'add-ingredient').text()).toBe('+ Προσθήκη υλικού')
    await hook(w, 'add-ingredient').trigger('click')
    expect(w.emitted('update:pickerOpen')).toEqual([[true]])
  })

  it('adds the ingredient the picker offers and closes it', async () => {
    const { w, onAddIngredient } = mountEditor({}, { pickerOpen: true, recipe: dish({ ingredients: [] }) })
    expect(hook(w, 'add-ingredient').exists()).toBe(false)
    expect(hook(w, 'picker').exists()).toBe(true)
    await hook(w, 'pick-supply-1').trigger('click')
    await flushPromises()
    expect(onAddIngredient).toHaveBeenCalledWith('supply', 1)
    expect(w.emitted('update:pickerOpen')).toEqual([[false]])
  })

  it('shows the menu panel for a dish and the used-in panel for a preparation', async () => {
    const { w, onLink } = mountEditor({}, { linkable: [{ id: 21, name: 'Μπιφτέκι', menuName: 'Take away', price: 9.5, recipeId: null, isDrink: false }] })
    expect(hook(w, 'link-11').exists()).toBe(true)
    expect(hook(w, 'fc-11').text()).toBe('30% food cost')
    expect(hook(w, 'used-in-1').exists()).toBe(false)
    await hook(w, 'link-select').setValue('21')
    await flushPromises()
    expect(onLink).toHaveBeenCalledWith(21)

    const { w: w2 } = mountEditor({}, { recipe: prep() })
    expect(hook(w2, 'link-select').exists()).toBe(false)
    expect(hook(w2, 'used-in-1').text()).toContain('Μπιφτέκι')
    expect(hook(w2, 'used-in-1').text()).toContain('150 g ανά μερίδα')
    await hook(w2, 'used-in-1').trigger('click')
    expect(w2.emitted('select')).toEqual([[1]])
  })

  it('says when a preparation is used nowhere', () => {
    const { w } = mountEditor({}, { recipe: prep({ usedIn: [], usedInCount: 0 }) })
    expect(hook(w, 'used-in-empty').text()).toBe('Δεν χρησιμοποιείται σε καμία συνταγή ακόμη.')
  })

  it('asks before deleting and names what the menu items lose', async () => {
    const { w, onDelete } = mountEditor()
    expect(hook(w, 'delete').text()).toBe('Διαγραφή συνταγής')
    await hook(w, 'delete').trigger('click')
    expect(onDelete).not.toHaveBeenCalled()
    expect(hook(w, 'delete-confirm').text()).toContain('Διαγραφή «Μπιφτέκι»;')
    expect(hook(w, 'delete-confirm').text()).toContain('2 προϊόντα μενού θα μείνουν χωρίς συνταγή.')
    await hook(w, 'delete-confirm').findAll('button')[1].trigger('click')
    expect(hook(w, 'delete-confirm').exists()).toBe(false)
    expect(onDelete).not.toHaveBeenCalled()

    await hook(w, 'delete').trigger('click')
    await hook(w, 'delete-confirm').findAll('button')[0].trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledWith(1)
  })

  it('leaves out the menu-item warning when no item is linked, and shows a refusal', async () => {
    const onDelete = vi.fn().mockRejectedValue(apiError('Χρησιμοποιείται σε: Μπιφτέκι — αφαιρέστε το από εκεί πρώτα'))
    const { w } = mountEditor({ onDelete }, { recipe: prep() })
    await hook(w, 'delete').trigger('click')
    expect(hook(w, 'delete-confirm').text()).not.toContain('χωρίς συνταγή')
    await hook(w, 'delete-confirm').findAll('button')[0].trigger('click')
    await flushPromises()
    expect(hook(w, 'delete-error').text()).toBe('Χρησιμοποιείται σε: Μπιφτέκι — αφαιρέστε το από εκεί πρώτα')
  })

  it('drops a refused delete when the confirmation is asked again', async () => {
    const onDelete = vi.fn().mockRejectedValue(apiError('Χρησιμοποιείται σε: Μπιφτέκι — αφαιρέστε το από εκεί πρώτα'))
    const { w } = mountEditor({ onDelete }, { recipe: prep() })
    await hook(w, 'delete').trigger('click')
    await hook(w, 'delete-confirm').findAll('button')[0].trigger('click')
    await flushPromises()
    expect(hook(w, 'delete-error').exists()).toBe(true)

    await hook(w, 'delete').trigger('click')
    await hook(w, 'delete-confirm').findAll('button')[1].trigger('click')
    expect(hook(w, 'delete-error').exists()).toBe(false)
  })

  it('duplicates through its handler', async () => {
    const { w, onDuplicate } = mountEditor()
    expect(hook(w, 'duplicate').text()).toBe('Αντίγραφο')
    await hook(w, 'duplicate').trigger('click')
    await flushPromises()
    expect(onDuplicate).toHaveBeenCalledWith(1)
  })

  it('sends the kitchen print view the open recipe', () => {
    const { w } = mountEditor({}, { recipe: prep() })
    expect(hook(w, 'print').text()).toBe('Εκτύπωση')
    expect(hook(w, 'print').attributes('href')).toBe('/admin/recipes/print?id=2')
  })
})
