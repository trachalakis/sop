import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import IngredientRow from './IngredientRow.vue'

const units = [{ id: 'g', label: 'Γραμμάρια' }, { id: 'ml', label: 'Μιλιλίτρα' }, { id: 'pc', label: 'Τεμάχια' }]
const supplies = [{ id: 1, name: 'Ντομάτες', groupName: 'Λαχανικά', price: 1.5, priceUnit: 'kg', baseUnit: 'g', baseQuantity: 1000, costPerBase: 0.0015 }]
const supplyLine = (over = {}) => ({ id: 11, kind: 'supply', refId: 1, name: 'Ντομάτες', quantity: 200, unit: 'g', cost: 0.3, shareOfBatch: 0.25, problem: null, ...over })
const prepLine = (over = {}) => supplyLine({ id: 12, kind: 'preparation', refId: 2, name: 'Σάλτσα', quantity: 100, unit: 'g', cost: 0.5, shareOfBatch: 0.5, ...over })

const apiError = (message, fields = {}) => Object.assign(new Error(message), { name: 'ApiError', status: 422, code: 'validation', fields })

function mountRow(over = {}, props = {}) {
  const onQuantity = over.onQuantity || vi.fn().mockResolvedValue({})
  const w = mount(IngredientRow, {
    props: { ingredient: supplyLine(), supplies, units, busy: false, onQuantity, ...props },
    attachTo: document.body,
  })
  return { w, onQuantity }
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)
const type = async (w, text) => { await hook(w, 'qty').setValue(text) }

describe('IngredientRow', () => {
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

  it('renders the name, quantity, unit, cost and sub-line of a supply, with no preparation chip', () => {
    const { w } = mountRow()
    expect(hook(w, 'name').text()).toBe('Ντομάτες')
    expect(hook(w, 'prep-chip').exists()).toBe(false)
    expect(hook(w, 'sub').text()).toBe('€1,50 / kg · 25% του κόστους')
    expect(hook(w, 'sub').classes()).not.toContain('is-warn')
    expect(hook(w, 'qty').element.value).toBe('200')
    expect(hook(w, 'qty').attributes('aria-label')).toBe('Ποσότητα: Ντομάτες')
    expect(hook(w, 'unit').text()).toBe('g')
    expect(hook(w, 'cost').text()).toBe('€0,30')
    expect(hook(w, 'cost').classes()).toContain('bo-col-cost')
    expect(hook(w, 'remove').attributes('aria-label')).toBe('Αφαίρεση Ντομάτες')
  })

  it('shows the preparation chip only for a preparation, and its price per 100', () => {
    const { w } = mountRow({}, { ingredient: prepLine() })
    expect(hook(w, 'prep-chip').text()).toBe('ΠΑΡΑΣΚΕΥΗ')
    expect(hook(w, 'sub').text()).toBe('€0,50 ανά 100 g · 50% του κόστους')
  })

  it('writes a decimal quantity with the Greek comma', () => {
    const { w } = mountRow({}, { ingredient: supplyLine({ quantity: 12.5 }) })
    expect(hook(w, 'qty').element.value).toBe('12,5')
  })

  it('labels a piece unit in short form', () => {
    const { w } = mountRow({}, { ingredient: supplyLine({ unit: 'pc' }) })
    expect(hook(w, 'unit').text()).toBe('τεμ.')
  })

  it('saves 12,5 as 12.5 once, 600 ms after the last keystroke', async () => {
    const { w, onQuantity } = mountRow()
    await type(w, '12,')
    vi.advanceTimersByTime(500)
    await type(w, '12,5')
    vi.advanceTimersByTime(599)
    expect(onQuantity).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    await flushPromises()
    expect(onQuantity).toHaveBeenCalledTimes(1)
    expect(onQuantity).toHaveBeenCalledWith(11, 12.5)
    expect(hook(w, 'qty-error').exists()).toBe(false)
    expect(hook(w, 'qty').element.value).toBe('12,5')
  })

  it('saves immediately on blur and does not save again when the timer would have fired', async () => {
    const { w, onQuantity } = mountRow()
    await type(w, '30')
    await hook(w, 'qty').trigger('blur')
    await flushPromises()
    expect(onQuantity).toHaveBeenCalledTimes(1)
    expect(onQuantity).toHaveBeenCalledWith(11, 30)
    vi.advanceTimersByTime(2000)
    expect(onQuantity).toHaveBeenCalledTimes(1)
  })

  it('does not save an unchanged quantity on blur', async () => {
    const { w, onQuantity } = mountRow()
    await hook(w, 'qty').trigger('blur')
    await type(w, '200')
    await hook(w, 'qty').trigger('blur')
    vi.advanceTimersByTime(2000)
    expect(onQuantity).not.toHaveBeenCalled()
  })

  it('rejects_a_malformed_quantity_without_saving', async () => {
    const { w, onQuantity } = mountRow()
    for (const bad of ['', 'abc', '-3', '1,2,3']) {
      await type(w, bad)
      await hook(w, 'qty').trigger('blur')
      vi.advanceTimersByTime(2000)
      await flushPromises()
      expect(onQuantity).not.toHaveBeenCalled()
      expect(hook(w, 'qty-error').text()).toBe('Δώστε έναν αριθμό, π.χ. 12,5.')
      expect(hook(w, 'qty').element.value).toBe(bad)
    }
  })

  it('points the quantity field at its error, so it is read out on the way back to the field', async () => {
    const { w } = mountRow()
    expect(hook(w, 'qty').attributes('aria-describedby')).toBeUndefined()
    await type(w, 'abc')
    await hook(w, 'qty').trigger('blur')
    await flushPromises()
    const id = hook(w, 'qty-error').attributes('id')
    // Carries the line's id: several rows render at once and must not share one.
    expect(id).toBe('bo-ing-qty-error-11')
    expect(hook(w, 'qty').attributes('aria-describedby')).toBe(id)
    expect(hook(w, 'qty').attributes('aria-invalid')).toBe('true')
    await type(w, '5')
    expect(hook(w, 'qty').attributes('aria-describedby')).toBeUndefined()
  })

  it('shows the format error after the pause, not while the owner is still typing, and clears it on a good value', async () => {
    const { w, onQuantity } = mountRow()
    await type(w, '1,')
    expect(hook(w, 'qty-error').exists()).toBe(false)
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(hook(w, 'qty-error').exists()).toBe(true)
    await type(w, '1,5')
    expect(hook(w, 'qty-error').exists()).toBe(false)
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(onQuantity).toHaveBeenCalledWith(11, 1.5)
  })

  it('shows the server message on a rejected save and keeps what was typed', async () => {
    const onQuantity = vi.fn().mockRejectedValue(apiError('Η ποσότητα πρέπει να είναι μεγαλύτερη από μηδέν.', { quantity: 'x' }))
    const { w } = mountRow({ onQuantity })
    await type(w, '0')
    await hook(w, 'qty').trigger('blur')
    await flushPromises()
    expect(onQuantity).toHaveBeenCalledWith(11, 0)
    expect(hook(w, 'qty-error').text()).toBe('Η ποσότητα πρέπει να είναι μεγαλύτερη από μηδέν.')
    expect(hook(w, 'qty').element.value).toBe('0')
    await type(w, '5')
    expect(hook(w, 'qty-error').exists()).toBe(false)
  })

  it('keeps the typed text when the server answer moves the quantity prop while editing', async () => {
    const { w } = mountRow()
    await type(w, '7')
    await w.setProps({ ingredient: supplyLine({ quantity: 200, cost: 0.31 }) })
    expect(hook(w, 'qty').element.value).toBe('7')
    expect(hook(w, 'cost').text()).toBe('€0,31')
  })

  it('follows the quantity prop when the owner is not editing', async () => {
    const { w } = mountRow()
    await w.setProps({ ingredient: supplyLine({ quantity: 350 }) })
    expect(hook(w, 'qty').element.value).toBe('350')
  })

  it('normalises the typed text to the saved value once the save lands', async () => {
    const { w } = mountRow()
    await type(w, '12.50')
    await hook(w, 'qty').trigger('blur')
    await flushPromises()
    expect(hook(w, 'qty').element.value).toBe('12,5')
  })

  it('cancels a pending autosave when the row is removed from the page', async () => {
    const { w, onQuantity } = mountRow()
    await type(w, '44')
    w.unmount()
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(onQuantity).not.toHaveBeenCalled()
  })

  it('renders the problem sub-lines in red', () => {
    for (const [problem, text] of [
      ['missing_record', 'Διαγράφηκε — αφαιρέστε τη γραμμή'],
      ['missing_base_quantity', 'Λείπει το περιεχόμενο της μονάδας — ορίστε το στις Προμήθειες'],
      ['cycle', 'Κυκλική αναφορά — αφαιρέστε τη γραμμή'],
    ]) {
      const { w } = mountRow({}, { ingredient: supplyLine({ problem, cost: 0 }) })
      expect(hook(w, 'sub').text()).toBe(text)
      expect(hook(w, 'sub').classes()).toContain('is-warn')
      w.unmount()
    }
  })

  it('names a line whose record is gone', () => {
    const { w } = mountRow({}, { ingredient: supplyLine({ name: '', problem: 'missing_record' }) })
    expect(hook(w, 'name').text()).toBe('Υλικό που διαγράφηκε')
  })

  it('emits remove with the line id, and cannot while busy', async () => {
    const { w } = mountRow()
    await hook(w, 'remove').trigger('click')
    expect(w.emitted('remove')).toEqual([[11]])
    await w.setProps({ busy: true })
    expect(hook(w, 'remove').attributes('disabled')).toBeDefined()
  })
})
