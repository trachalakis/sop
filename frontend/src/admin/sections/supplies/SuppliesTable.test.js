import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SuppliesTable from './SuppliesTable.vue'

const units = [{ id: 'kg', label: 'Κιλό' }, { id: 'crate', label: 'Τελάρο' }]
const supply = (over) => ({
  id: 1, name: 'Αυγά', note: null, groupId: 1, unit: 'crate', price: 9, vatRate: null, baseUnit: 'pc', baseQuantity: 30,
  isActive: true, supplierId: null, backupSupplierIds: [], previousPrice: null, ...over,
})

function mountTable(supplies) {
  return mount(SuppliesTable, { props: { supplies, groups: [{ id: 1, name: 'Γαλακτοκομικά' }], suppliers: [], units, emptyText: '—' } })
}

describe('SuppliesTable', () => {
  it('flags a supply with no pack size', () => {
    const w = mountTable([supply({ id: 1, baseUnit: null, baseQuantity: null }), supply({ id: 2, name: 'Αλεύρι', unit: 'kg', baseUnit: 'g', baseQuantity: 1000 })])
    expect(w.find('[data-test="row-1"] [data-test="missing-base"]').text()).toBe('Λείπει το περιεχόμενο')
    expect(w.find('[data-test="row-1"] [data-test="unit"]').text()).toContain('Τελάρο')
    expect(w.find('[data-test="row-2"] [data-test="missing-base"]').exists()).toBe(false)
  })

  it('hides inactive supplies unless showInactive is set', () => {
    const list = [supply({ id: 1 }), supply({ id: 2, name: 'Παλιό', isActive: false })]
    const hidden = mountTable(list)
    expect(hidden.find('[data-test="row-1"]').exists()).toBe(true)
    expect(hidden.find('[data-test="row-2"]').exists()).toBe(false)
    const shown = mount(SuppliesTable, { props: { supplies: list, groups: [], suppliers: [], units, emptyText: '—', showInactive: true } })
    expect(shown.find('[data-test="row-2"]').exists()).toBe(true)
  })
})
