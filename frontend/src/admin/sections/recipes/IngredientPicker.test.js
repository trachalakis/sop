import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import IngredientPicker from './IngredientPicker.vue'

const units = [{ id: 'g', label: 'Γραμμάρια' }, { id: 'ml', label: 'Μιλιλίτρα' }, { id: 'pc', label: 'Τεμάχια' }]
const recipe = (id, name, over = {}) => ({ id, name, kind: 'prep', yield: 1000, yieldUnit: 'g', perUnitCost: 0.004, batchCost: 4, ingredientCount: 2, menuItemCount: 0, usedInCount: 0, hasProblems: false, ...over })
const supply = (id, name, over = {}) => ({ id, name, groupName: 'Λαχανικά', price: 1.5, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0015, ...over })

const recipes = [recipe(2, 'Σάλτσα'), recipe(3, 'Ζύμη', { yieldUnit: 'pc', yield: 10, perUnitCost: 0.3 })]
const supplies = [
  supply(1, 'Ντομάτες'),
  supply(2, 'Φέτα', { price: 9 }),
  supply(3, 'Μπουκάλι κρασί', { priceUnit: 'bottle', baseUnit: null, baseQuantity: null, costPerBase: null }),
  supply(4, 'Αλάτι', { price: 0 }),
]
const rows = [
  { kind: 'preparation', refId: 2, name: 'Σάλτσα' },
  { kind: 'preparation', refId: 3, name: 'Ζύμη' },
  { kind: 'supply', refId: 1, name: 'Ντομάτες' },
  { kind: 'supply', refId: 2, name: 'Φέτα' },
  { kind: 'supply', refId: 3, name: 'Μπουκάλι κρασί' },
  { kind: 'supply', refId: 4, name: 'Αλάτι' },
]
const mountPicker = (props = {}) => mount(IngredientPicker, { props: { open: true, rows, recipes, supplies, units, ...props }, attachTo: document.body })
const hook = (w, name) => w.find(`[data-test="${name}"]`)

describe('IngredientPicker', () => {
  let errors
  let warns
  beforeEach(() => {
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('renders nothing while closed', () => {
    const w = mountPicker({ open: false })
    expect(hook(w, 'picker').exists()).toBe(false)
  })

  it('lists preparations before supplies, in the order it was given, with their sub-lines', () => {
    const w = mountPicker()
    const order = w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test'))
    expect(order).toEqual(['pick-prep-2', 'pick-prep-3', 'pick-supply-1', 'pick-supply-2', 'pick-supply-3', 'pick-supply-4'])
    const headings = w.findAll('h3').map((h) => h.text())
    expect(headings).toEqual(['Παρασκευές', 'Προμήθειες'])
    expect(hook(w, 'pick-prep-2').text()).toContain('Σάλτσα')
    expect(hook(w, 'pick-prep-2').text()).toContain('ΠΑΡΑΣΚΕΥΗ')
    expect(hook(w, 'pick-prep-2').text()).toContain('€0,40 ανά 100 g')
    expect(hook(w, 'pick-prep-3').text()).toContain('€0,30 ανά τεμ.')
    expect(hook(w, 'pick-supply-1').text()).toContain('€1,50 / kg')
    expect(hook(w, 'pick-supply-4').text()).toContain('Χωρίς τιμή')
    expect(hook(w, 'pick-supply-4').attributes('disabled')).toBeUndefined()
  })

  it('offers a supply with no base unit but disabled, with the reason, and emits nothing for it', async () => {
    const w = mountPicker()
    const button = hook(w, 'pick-supply-3')
    expect(button.exists()).toBe(true)
    expect(button.text()).toContain('Μπουκάλι κρασί')
    expect(button.text()).toContain('Λείπει το περιεχόμενο — ορίστε το στις Προμήθειες')
    expect(button.attributes('disabled')).toBeDefined()
    expect(button.attributes('aria-disabled')).toBe('true')
    await button.trigger('click')
    button.element.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    expect(w.emitted('pick')).toBeUndefined()
  })

  it('emits pick with kind and id, for a preparation and for a supply', async () => {
    const w = mountPicker()
    await hook(w, 'pick-prep-3').trigger('click')
    await hook(w, 'pick-supply-2').trigger('click')
    expect(w.emitted('pick')).toEqual([['preparation', 3], ['supply', 2]])
  })

  it('searches without regard to accents, case or final sigma, and drops a group with no match', async () => {
    const w = mountPicker()
    await hook(w, 'picker-search').setValue('ΣΑΛΤΣΑ')
    expect(w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test'))).toEqual(['pick-prep-2'])
    expect(w.findAll('h3').map((h) => h.text())).toEqual(['Παρασκευές'])
    await hook(w, 'picker-search').setValue('φετα')
    expect(w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test'))).toEqual(['pick-supply-2'])
    expect(w.findAll('h3').map((h) => h.text())).toEqual(['Προμήθειες'])
    await hook(w, 'picker-search').setValue('κρασι')
    expect(w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test'))).toEqual(['pick-supply-3'])
  })

  it('shows the empty state with the note about Supplies when nothing matches', async () => {
    const w = mountPicker()
    await hook(w, 'picker-search').setValue('ψψψ')
    expect(hook(w, 'picker-empty').text()).toBe('Δεν βρέθηκε τίποτα. Τα νέα υλικά δημιουργούνται στις Προμήθειες.')
    expect(w.findAll('[data-test^="pick-"]')).toHaveLength(0)
  })

  it('shows the empty state when it was given no rows at all', () => {
    const w = mountPicker({ rows: [] })
    expect(hook(w, 'picker-empty').exists()).toBe(true)
  })

  it('does not search on its own: it renders exactly the rows it was given', () => {
    const w = mountPicker({ rows: [{ kind: 'supply', refId: 1, name: 'Ντομάτες' }] })
    expect(w.findAll('[data-test^="pick-"]')).toHaveLength(1)
  })

  it('closes from its button and from Escape, and forgets the search when reopened', async () => {
    const w = mountPicker()
    await hook(w, 'picker-search').setValue('φετα')
    await w.find('[aria-label="Κλείσιμο"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(w.emitted('close')).toHaveLength(2)
    await w.setProps({ open: false })
    await w.setProps({ open: true })
    expect(hook(w, 'picker-search').element.value).toBe('')
    expect(w.findAll('[data-test^="pick-"]').length).toBe(6)
  })

  it('stops listening for Escape once closed', async () => {
    const w = mountPicker()
    await w.setProps({ open: false })
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(w.emitted('close')).toBeUndefined()
  })

  it('focuses the search box when it opens', async () => {
    const w = mountPicker({ open: false })
    await w.setProps({ open: true })
    await w.vm.$nextTick()
    expect(document.activeElement).toBe(hook(w, 'picker-search').element)
  })
})
