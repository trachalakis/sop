import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ItemsTable from './ItemsTable.vue'

const ctx = {
  languages: [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }],
  defaultLanguageId: 2, printers: [{ id: 1, name: 'Κουζίνα' }], sectionNames: { 10: 'Σαλάτες' }, searching: false,
}
const item = (over) => ({
  id: 1, sectionId: 10, position: 3, price: 12.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false, printerIds: [],
  optionGroups: [{ isRequired: true }], translations: { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: null } }, ...over,
})

function mountTable(over = {}) {
  return mount(ItemsTable, { props: { items: [item(), item({ id: 2, position: 4, priceUnit: 'kg', isActive: false, inStock: false, isArchived: true, optionGroups: [] })], selectedIds: [2], allSelected: false, canReorder: true, busy: false, ctx, emptyText: 'κενό', ...over } })
}

describe('ItemsTable', () => {
  it('renders the columns, rows, prices, chips, states and emits', async () => {
    const w = mountTable()
    expect(w.find('.bo-table__head').text()).toContain('Σειρά')
    const rows = w.findAll('.bo-table__row')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('[data-test="pos"]').text()).toBe('3')
    expect(rows[0].find('[data-test="name"]').text()).toBe('Χωριάτικη')
    expect(rows[0].find('[data-test="sub"]').text()).toBe('Με φέτα')
    expect(rows[0].find('[data-test="price"]').text()).toBe('€12,50')
    expect(rows[0].find('.bo-chip--amber').text()).toBe('Υποχρεωτικές ×1')
    expect(rows[1].find('[data-test="price"]').text()).toBe('€12,50 / κιλό')
    expect(rows[1].find('.bo-chip').text()).toBe('Καμία')
    expect(rows[1].classes()).toEqual(expect.arrayContaining(['is-selected', 'is-inactive', 'is-out', 'is-archived']))
    expect(rows[1].find('[data-test="sub"]').text()).toBe('Κρυφό · Αρχειοθετημένο · Με φέτα')
    expect(rows[1].find('[data-test="select"]').element.checked).toBe(true)
    await rows[0].find('[data-test="select"]').trigger('change')
    expect(w.emitted('toggle-select')[0]).toEqual([1])
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.emitted('toggle-all')).toHaveLength(1)
    await rows[0].find('[data-test="active"]').setValue(false)
    expect(w.emitted('active')[0]).toEqual([1, false])
    await rows[1].find('[data-test="stock"]').setValue(true)
    expect(w.emitted('stock')[0]).toEqual([2, true])
    await rows[0].find('[data-test="name"]').trigger('click')
    expect(w.emitted('open')[0]).toEqual([1])
    await rows[1].find('[data-test="edit"]').trigger('click')
    expect(w.emitted('open')[1]).toEqual([2])
    await rows[0].find('.bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')[0]).toEqual([1, 1])
    expect(rows[0].find('.bo-reorder__btn:first-child').attributes('disabled')).toBeDefined()
  })

  it('disables the arrows when reorder is not allowed and shows the category while searching', () => {
    const w = mountTable({ canReorder: false, ctx: { ...ctx, searching: true } })
    const rows = w.findAll('.bo-table__row')
    expect(rows[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeDefined()
    expect(rows[0].find('.bo-table__pos').attributes('title')).toBe('Η αλλαγή σειράς γίνεται μέσα σε μια κατηγορία, χωρίς αναζήτηση')
    expect(rows[0].find('[data-test="sub"]').text()).toBe('Σαλάτες · Με φέτα')
  })

  it('shows the empty text', () => {
    const w = mountTable({ items: [] })
    expect(w.find('.bo-empty').text()).toBe('κενό')
    expect(w.find('[data-test="select-all"]').attributes('disabled')).toBeDefined()
  })
})
