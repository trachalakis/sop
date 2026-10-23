import { describe, it, expect, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { flushPromises } from '@vue/test-utils'
import CategoryPane from './CategoryPane.vue'

const groups = [
  { id: 10, name: 'Λαχανικά', position: 1, count: 4 },
  { id: 20, name: 'Κρέατα', position: 2, count: 0 },
  { id: 30, name: 'Ποτά', position: 3, count: 1 },
]
const base = { groups, counts: { 10: 4, 30: 1 }, total: 5, selectedId: 10, busy: false, onRename: () => Promise.resolve() }
const mountPane = (props = {}) => mount(CategoryPane, { props: { ...base, ...props } })

describe('CategoryPane', () => {
  it('lists categories with counts, marks the selection and shows tools only for the selected category', async () => {
    const w = mountPane({ selectedId: 20 })
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες')
    expect(w.find('[data-test="cat-all"]').text()).toContain('Όλες οι προμήθειες')
    expect(w.find('[data-test="cat-all"]').text()).toContain('5')
    expect(w.find('[data-test="cat-all"]').classes()).not.toContain('is-selected')
    expect(w.find('[data-test="cat-10"]').text()).toContain('Λαχανικά')
    expect(w.find('[data-test="cat-10"] .bo-cats__count').text()).toBe('4')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-empty')
    expect(w.findAll('.bo-reorder')).toHaveLength(1)
    expect(w.findAll('[data-test="cat-rename"]')).toHaveLength(1)
    expect(w.findAll('[data-test="cat-delete"]')).toHaveLength(1)
    expect(w.find('[data-test="cat-rename"]').text()).toBe('Μετονομασία')
    expect(w.find('[data-test="cat-delete"]').text()).toBe('Διαγραφή')
    await w.setProps({ selectedId: null })
    expect(w.find('[data-test="cat-rename"]').exists()).toBe(false)
    expect(w.find('.bo-reorder').exists()).toBe(false)
  })

  it('selects once per activation of a row button, and moves without selecting', async () => {
    const w = mountPane()
    const main = w.find('[data-test="cat-30"] .bo-cats__row-main')
    expect(main.attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="cat-10"] .bo-cats__row-main').attributes('aria-pressed')).toBe('true')
    await main.trigger('click')
    expect(w.emitted('select')).toEqual([[30]])
    await w.find('[data-test="cat-all"]').trigger('click')
    expect(w.emitted('select')[1]).toEqual([null])
    await w.find('.bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')).toEqual([[10, 1]])
    expect(w.emitted('select')).toHaveLength(2)
  })

  it('keeps the category tools outside the list block so they stay reachable beside the chip row', async () => {
    const w = mountPane({ selectedId: 20 })
    for (const hook of ['[data-test="cat-rename"]', '[data-test="cat-delete"]', '.bo-reorder']) {
      expect(w.find(hook).exists()).toBe(true)
      expect(w.find(`.bo-cats--list ${hook}`).exists()).toBe(false)
      expect(w.find(`.bo-cats--chips ${hook}`).exists()).toBe(false)
    }
    await w.find('[data-test="cat-rename"]').trigger('click')
    expect(w.find('[data-test="rename-input"]').exists()).toBe(true)
    expect(w.find('.bo-cats--list [data-test="rename-input"]').exists()).toBe(false)
    await w.setProps({ selectedId: null })
    expect(w.find('[data-test="cat-rename"]').exists()).toBe(false)
  })

  it('disables the arrows at the ends of the list and while busy', async () => {
    const arrows = (w) => w.findAll('.bo-reorder__btn').map((b) => b.attributes('disabled') !== undefined)
    expect(arrows(mountPane({ selectedId: 10 }))).toEqual([true, false])
    expect(arrows(mountPane({ selectedId: 20 }))).toEqual([false, false])
    expect(arrows(mountPane({ selectedId: 30 }))).toEqual([false, true])
    expect(arrows(mountPane({ selectedId: 20, busy: true }))).toEqual([true, true])
  })

  it('renames inline and closes when the save resolves', async () => {
    const onRename = vi.fn(() => Promise.resolve())
    const w = mountPane({ onRename })
    expect(w.find('[data-test="rename-input"]').exists()).toBe(false)
    await w.find('[data-test="cat-rename"]').trigger('click')
    const input = w.find('[data-test="rename-input"]')
    expect(input.element.value).toBe('Λαχανικά')
    expect(w.find('[data-test="cat-rename"]').exists()).toBe(false)
    expect(w.find('[data-test="rename-save"]').text()).toBe('Αποθήκευση')
    expect(w.find('[data-test="rename-cancel"]').text()).toBe('Ακύρωση')
    await input.setValue('  Νέο ')
    await w.find('form.bo-cats__rename').trigger('submit')
    await flushPromises()
    expect(onRename).toHaveBeenCalledWith(10, 'Νέο')
    expect(w.find('[data-test="rename-input"]').exists()).toBe(false)
    expect(w.find('[data-test="cat-rename"]').exists()).toBe(true)
  })

  it('shows the field error from a rejected rename and stays in rename mode', async () => {
    const onRename = vi.fn(() => Promise.reject(Object.assign(new Error('x'), { fields: { name: 'Υπάρχει ήδη κατηγορία με αυτό το όνομα.' } })))
    const w = mountPane({ onRename })
    await w.find('[data-test="cat-rename"]').trigger('click')
    await w.find('[data-test="rename-input"]').setValue('Κρέατα')
    await w.find('form.bo-cats__rename').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test="rename-error"]').text()).toBe('Υπάρχει ήδη κατηγορία με αυτό το όνομα.')
    expect(w.find('[data-test="rename-input"]').element.value).toBe('Κρέατα')
    await w.find('[data-test="rename-input"]').setValue('Άλλο')
    onRename.mockImplementationOnce(() => Promise.reject(new Error('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')))
    await w.find('form.bo-cats__rename').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test="rename-error"]').text()).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
  })

  it('cancels a rename, and drops it when the selection changes', async () => {
    const w = mountPane()
    await w.find('[data-test="cat-rename"]').trigger('click')
    await w.find('[data-test="rename-cancel"]').trigger('click')
    expect(w.find('[data-test="rename-input"]').exists()).toBe(false)
    await w.find('[data-test="cat-rename"]').trigger('click')
    await w.setProps({ selectedId: 30 })
    expect(w.find('[data-test="rename-input"]').exists()).toBe(false)
    expect(w.find('[data-test="cat-30"]').classes()).toContain('is-selected')
  })

  it('blocks deleting a category that still has supplies', () => {
    const w = mountPane({ selectedId: 10 })
    const del = w.find('[data-test="cat-delete"]')
    expect(del.attributes('disabled')).toBeDefined()
    expect(del.attributes('title')).toBe('Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες')
  })

  it('confirms before deleting an empty category', async () => {
    const w = mountPane({ selectedId: 20 })
    const del = w.find('[data-test="cat-delete"]')
    expect(del.attributes('disabled')).toBeUndefined()
    expect(del.attributes('title')).toBeUndefined()
    await del.trigger('click')
    expect(w.emitted('delete')).toBeUndefined()
    expect(w.find('[data-test="cat-confirm"]').text()).toContain('Διαγραφή της κενής κατηγορίας «Κρέατα»;')
    await w.find('[data-test="cat-confirm"] .bo-btn--outline').trigger('click')
    expect(w.find('[data-test="cat-confirm"]').exists()).toBe(false)
    await w.find('[data-test="cat-delete"]').trigger('click')
    await w.find('[data-test="cat-confirm"] .bo-btn--danger').trigger('click')
    expect(w.emitted('delete')).toEqual([[20]])
    expect(w.find('[data-test="cat-confirm"]').exists()).toBe(false)
  })

  it('adds a trimmed category name and clears the field', async () => {
    const w = mountPane({ selectedId: null })
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="new-cat"]').attributes('placeholder')).toBe('Νέα κατηγορία')
    await w.find('[data-test="new-cat"]').setValue('  Γλυκά ')
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeUndefined()
    await w.find('form.bo-cats__add').trigger('submit')
    expect(w.emitted('add')).toEqual([['Γλυκά']])
    expect(w.find('[data-test="new-cat"]').element.value).toBe('')
  })

  it('mirrors the categories as chips for narrow screens', async () => {
    const w = mountPane()
    const chips = w.findAll('.bo-cats--chips button')
    expect(chips.map((c) => c.text())).toEqual(['Όλες οι προμήθειες · 5', 'Λαχανικά · 4', 'Κρέατα · 0', 'Ποτά · 1'])
    expect(chips[1].attributes('aria-pressed')).toBe('true')
    await chips[3].trigger('click')
    expect(w.emitted('select')).toEqual([[30]])
  })
})
