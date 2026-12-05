import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SuppliersTable from './SuppliersTable.vue'

const supplier = (id, name, extra = {}) => ({ id, name, contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', ...extra })

function mountTable(suppliers) {
  return mount(SuppliersTable, {
    props: { suppliers, supplies: [], groups: [], emptyText: 'Δεν υπάρχουν προμηθευτές ακόμη.' },
  })
}

const rowIds = (w) => w.findAll('.bo-table__row').map((r) => r.attributes('data-test'))

describe('SuppliersTable', () => {
  it('hides inactive suppliers by default, keeping active (and keyless) ones', () => {
    const w = mountTable([
      supplier(1, 'Αλφα'),
      supplier(2, 'Βήτα', { isActive: false }),
      supplier(3, 'Γάμμα', { isActive: true }),
    ])
    expect(rowIds(w)).toEqual(['row-1', 'row-3'])
  })

  it('offers a bottom toggle counting the inactive suppliers and reveals them when pressed', async () => {
    const w = mountTable([
      supplier(1, 'Αλφα'),
      supplier(2, 'Βήτα', { isActive: false }),
      supplier(3, 'Γάμμα', { isActive: false }),
    ])
    const toggle = w.find('[data-test="toggle-inactive"]')
    expect(toggle.exists()).toBe(true)
    expect(w.find('.bo-people__more').exists()).toBe(true)
    expect(toggle.text()).toBe('Εμφάνιση ανενεργών (2)')
    expect(toggle.attributes('aria-pressed')).toBe('false')

    await toggle.trigger('click')
    expect(rowIds(w)).toEqual(['row-1', 'row-2', 'row-3'])
    expect(toggle.text()).toBe('Απόκρυψη ανενεργών')
    expect(toggle.attributes('aria-pressed')).toBe('true')
  })

  it('shows no toggle when every supplier is active', () => {
    const w = mountTable([supplier(1, 'Αλφα'), supplier(2, 'Βήτα', { isActive: true })])
    expect(w.find('[data-test="toggle-inactive"]').exists()).toBe(false)
  })
})
