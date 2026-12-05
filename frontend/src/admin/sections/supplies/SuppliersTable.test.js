import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SuppliersTable from './SuppliersTable.vue'

const supplier = (id, name, extra = {}) => ({ id, name, contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', ...extra })

function mountTable(suppliers, showInactive = false) {
  return mount(SuppliersTable, {
    props: { suppliers, supplies: [], groups: [], emptyText: 'Δεν υπάρχουν προμηθευτές ακόμη.', showInactive },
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

  it('shows inactive suppliers when showInactive is true', () => {
    const w = mountTable([
      supplier(1, 'Αλφα'),
      supplier(2, 'Βήτα', { isActive: false }),
      supplier(3, 'Γάμμα', { isActive: false }),
    ], true)
    expect(rowIds(w)).toEqual(['row-1', 'row-2', 'row-3'])
    expect(w.find('[data-test="row-2"]').classes()).toContain('is-faded')
  })

  it('renders no toggle itself (the parent owns it)', () => {
    const w = mountTable([supplier(1, 'Αλφα'), supplier(2, 'Βήτα', { isActive: false })])
    expect(w.find('[data-test="toggle-inactive"]').exists()).toBe(false)
  })
})
