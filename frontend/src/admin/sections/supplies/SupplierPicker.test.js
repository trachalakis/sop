import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SupplierPicker from './SupplierPicker.vue'

const supplier = (id, name, extra = {}) => ({ id, name, contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', preferredCount: 0, backupCount: 0, invoiceCount: 0, ...extra })
const three = [
  supplier(1, 'Αλφα', { contactPerson: 'Νίκος', telephone: '2310 111111', deliveryDays: [1, 2, 3, 4, 5, 6] }),
  supplier(2, 'Βήτα', { telephone: '2310 222222' }),
  supplier(3, 'Γάμμα'),
]
const mountPicker = (props = {}) => mount(SupplierPicker, { props: { suppliers: three, preferredId: null, backupIds: [], ...props } })

describe('SupplierPicker', () => {
  it('selects "no supplier" when there is no preferred supplier', () => {
    const w = mountPicker()
    expect(w.find('[data-test="pick-none"]').text()).toBe('Χωρίς προμηθευτή')
    expect(w.find('[data-test="pick-none"]').attributes('aria-checked')).toBe('true')
    expect(w.find('[data-test="pick-1"]').attributes('aria-checked')).toBe('false')
    expect(w.find('[data-test="pick-1"]').attributes('role')).toBe('radio')
    expect(w.findAll('.bo-supplier-card')).toHaveLength(3)
  })

  it('shows the contact line, skipping empty parts', () => {
    const w = mountPicker()
    expect(w.find('[data-test="pick-1"] .bo-supplier-card__meta').text()).toBe('Νίκος · 2310 111111 · παραδίδει Δευ–Σάβ')
    expect(w.find('[data-test="pick-2"] .bo-supplier-card__meta').text()).toBe('2310 222222')
    expect(w.find('[data-test="pick-3"] .bo-supplier-card__meta').exists()).toBe(false)
  })

  it('emits the preferred id, and clears "none" with null', async () => {
    const w = mountPicker({ preferredId: 1 })
    expect(w.find('[data-test="pick-1"]').attributes('aria-checked')).toBe('true')
    expect(w.find('[data-test="pick-none"]').attributes('aria-checked')).toBe('false')
    await w.find('[data-test="pick-2"]').trigger('click')
    expect(w.emitted('update:preferredId')).toEqual([[2]])
    expect(w.emitted('update:backupIds')).toBeUndefined()
    await w.find('[data-test="pick-none"]').trigger('click')
    expect(w.emitted('update:preferredId')[1]).toEqual([null])
  })

  it('removes a newly preferred supplier from the back-ups', async () => {
    const w = mountPicker({ backupIds: [2, 3] })
    await w.find('[data-test="pick-2"]').trigger('click')
    expect(w.emitted('update:preferredId')).toEqual([[2]])
    expect(w.emitted('update:backupIds')).toEqual([[[3]]])
  })

  it('disables "also" on the preferred supplier and toggles it on the others', async () => {
    const w = mountPicker({ preferredId: 2, backupIds: [3] })
    expect(w.find('[data-test="also-2"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="also-2"]').text()).toBe('Επίσης')
    expect(w.find('[data-test="also-3"]').text()).toBe('Επίσης ✓')
    expect(w.find('[data-test="also-3"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="also-1"]').trigger('click')
    expect(w.emitted('update:backupIds')[0]).toEqual([[3, 1]])
    await w.find('[data-test="also-3"]').trigger('click')
    expect(w.emitted('update:backupIds')[1]).toEqual([[]])
    expect(w.emitted('update:preferredId')).toBeUndefined()
  })

  it('does not offer an inactive supplier that is not selected', () => {
    const withInactive = [three[0], { ...three[1], isActive: false }, three[2]]
    const w = mountPicker({ suppliers: withInactive })
    expect(w.findAll('.bo-supplier-card')).toHaveLength(2)
    expect(w.find('[data-test="pick-2"]').exists()).toBe(false)
    expect(w.find('[data-test="pick-1"]').exists()).toBe(true)
    expect(w.find('[data-test="pick-3"]').exists()).toBe(true)
  })

  it('still shows an inactive supplier when it is the current preferred, and it can be deselected', async () => {
    const withInactive = [three[0], { ...three[1], isActive: false }, three[2]]
    const w = mountPicker({ suppliers: withInactive, preferredId: 2 })
    expect(w.find('[data-test="pick-2"]').exists()).toBe(true)
    expect(w.find('[data-test="pick-2"]').attributes('aria-checked')).toBe('true')
    expect(w.find('[data-test="inactive-2"]').exists()).toBe(true)
    await w.find('[data-test="pick-none"]').trigger('click')
    expect(w.emitted('update:preferredId')[0]).toEqual([null])
  })

  it('still shows an inactive supplier when it is a current back-up, and it can be turned off', async () => {
    const withInactive = [three[0], { ...three[1], isActive: false }, three[2]]
    const w = mountPicker({ suppliers: withInactive, backupIds: [2] })
    expect(w.find('[data-test="pick-2"]').exists()).toBe(true)
    expect(w.find('[data-test="also-2"]').text()).toBe('Επίσης ✓')
    await w.find('[data-test="also-2"]').trigger('click')
    expect(w.emitted('update:backupIds')[0]).toEqual([[]])
  })

  it('shows the filter only above eight suppliers and filters by name', async () => {
    expect(mountPicker().find('[data-test="pick-filter"]').exists()).toBe(false)
    const many = Array.from({ length: 9 }, (_, i) => supplier(i + 1, i === 4 ? 'Ψαράς' : `Προμηθευτής ${i + 1}`))
    const w = mountPicker({ suppliers: many })
    expect(w.findAll('.bo-supplier-card')).toHaveLength(9)
    await w.find('[data-test="pick-filter"]').setValue('ψαρας')
    expect(w.findAll('.bo-supplier-card')).toHaveLength(1)
    expect(w.find('[data-test="pick-5"]').exists()).toBe(true)
    expect(w.find('[data-test="pick-none"]').exists()).toBe(true)
  })
})
