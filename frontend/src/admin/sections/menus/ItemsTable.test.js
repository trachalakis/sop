import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ItemsTable from './ItemsTable.vue'

const ctx = {
  languages: [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }],
  defaultLanguageId: 2, printers: [{ id: 1, name: 'Κουζίνα' }], sectionNames: { 10: 'Σαλάτες' }, searching: false,
}
const item = (over) => ({
  id: 1, sectionId: 10, position: 3, price: 12.5, priceUnit: 'item', isActive: true, inStock: true, printerIds: [],
  optionGroups: [{ isRequired: true }], translations: { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: null } }, ...over,
})

function mountTable(over = {}) {
  return mount(ItemsTable, { props: { items: [item(), item({ id: 2, position: 4, priceUnit: 'kg', isActive: false, inStock: false, optionGroups: [] })], selectedIds: [2], canReorder: true, busy: false, ctx, emptyText: 'κενό', ...over } })
}

describe('ItemsTable', () => {
  it('renders the columns, rows, prices, chips, states and emits', async () => {
    // Reveal the inactive row-2 so both rows are on screen for the assertions below.
    const w = mountTable()
    await w.find('[data-test="toggle-inactive"]').trigger('click')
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
    expect(rows[1].classes()).toEqual(expect.arrayContaining(['is-selected', 'is-inactive', 'is-out']))
    expect(rows[1].find('[data-test="sub"]').text()).toBe('Κρυφό · Με φέτα')
    expect(rows[1].find('[data-test="select"]').element.checked).toBe(true)
    await rows[0].find('[data-test="select"]').trigger('change')
    expect(w.emitted('toggle-select')[0]).toEqual([1])
    await w.find('[data-test="select-all"]').trigger('change')
    // Select-all carries the ids of the rows on screen (both, now that inactive is shown).
    expect(w.emitted('toggle-all')[0]).toEqual([[1, 2]])
    await rows[0].find('[data-test="active"]').setValue(false)
    expect(w.emitted('active')[0]).toEqual([1, false])
    expect(rows[0].find('[data-test="stock"]').exists()).toBe(false)
    await rows[0].find('[data-test="name"]').trigger('click')
    expect(w.emitted('open')[0]).toEqual([1])
    await rows[1].find('[data-test="edit"]').trigger('click')
    expect(w.emitted('open')[1]).toEqual([2])
    await rows[0].find('.bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')[0]).toEqual([1, 1])
    expect(rows[0].find('.bo-reorder__btn:first-child').attributes('disabled')).toBeDefined()
  })

  it('disables the arrows when reorder is not allowed and shows the category while searching', async () => {
    const w = mountTable({ canReorder: false, ctx: { ...ctx, searching: true } })
    await w.find('[data-test="toggle-inactive"]').trigger('click')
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

  it('hides inactive rows until the button is clicked, then shows and hides them again', async () => {
    const w = mountTable({
      items: [item({ id: 1 }), item({ id: 2, isActive: false }), item({ id: 3, isActive: false })],
      selectedIds: [],
    })
    // Hidden by default: only the active row, and the button names the count.
    expect(w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test'))).toEqual(['row-1'])
    const button = w.find('[data-test="toggle-inactive"]')
    expect(button.text()).toBe('Εμφάνιση ανενεργών (2)')
    expect(button.attributes('aria-pressed')).toBe('false')
    await button.trigger('click')
    expect(w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test'))).toEqual(['row-1', 'row-2', 'row-3'])
    expect(w.find('[data-test="toggle-inactive"]').text()).toBe('Απόκρυψη ανενεργών')
    expect(w.find('[data-test="toggle-inactive"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="toggle-inactive"]').trigger('click')
    expect(w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test'))).toEqual(['row-1'])
  })

  it('shows no toggle button when every item is active', () => {
    const w = mountTable({ items: [item({ id: 1 }), item({ id: 2 })], selectedIds: [] })
    expect(w.find('[data-test="toggle-inactive"]').exists()).toBe(false)
  })

  it('select-all while inactive is hidden carries only the shown ids, and is checked only when they are all selected', async () => {
    const w = mountTable({
      items: [item({ id: 1 }), item({ id: 3 }), item({ id: 2, isActive: false })],
      selectedIds: [1, 3],
    })
    // Only the two active rows are shown; both are selected, so the header checkbox reads checked.
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(2)
    expect(w.find('[data-test="select-all"]').element.checked).toBe(true)
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.emitted('toggle-all')[0]).toEqual([[1, 3]])
  })
})
