import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CategoryPane from './CategoryPane.vue'

const groups = [
  { id: 10, name: 'Λαχανικά', position: 1, count: 4 },
  { id: 20, name: 'Κρέατα', position: 2, count: 0 },
  { id: 30, name: 'Ποτά', position: 3, count: 1 },
]
const base = { groups, counts: { 10: 4, 30: 1 }, total: 5, selectedId: 10, busy: false }
const mountPane = (props = {}) => mount(CategoryPane, { props: { ...base, ...props } })

// The same pane as the Menus page's categories: tools sit on the selected row, the pencil opens the category's drawer.
describe('CategoryPane', () => {
  it('lists categories with counts, marks the selection and shows tools only on the selected row', async () => {
    const w = mountPane({ selectedId: 20 })
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 3')
    expect(w.find('[data-test="cat-all"]').text()).toContain('Όλες οι προμήθειες')
    expect(w.find('[data-test="cat-all"]').text()).toContain('5')
    expect(w.find('[data-test="cat-all"]').classes()).not.toContain('is-selected')
    expect(w.find('[data-test="cat-10"]').text()).toContain('Λαχανικά')
    expect(w.find('[data-test="cat-10"] .bo-cats__count').text()).toBe('4')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-empty')
    expect(w.find('[data-test="cat-10"]').find('.bo-reorder').exists()).toBe(false)
    expect(w.find('[data-test="cat-20"]').find('.bo-reorder').exists()).toBe(true)
    expect(w.find('[data-test="cat-20"] [data-test="cat-settings"]').attributes('aria-label')).toBe('Ρυθμίσεις κατηγορίας')
    expect(w.findAll('[data-test="cat-settings"]')).toHaveLength(1)
    expect(w.find('[data-test="cat-settings"] svg').html()).toContain('M4 20h4l10-10-4-4L4 16z') // the pencil, the back office's one edit icon
    await w.setProps({ selectedId: null })
    expect(w.find('[data-test="cat-settings"]').exists()).toBe(false)
    expect(w.find('.bo-reorder').exists()).toBe(false)
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
  })

  it('has no rename or delete of its own: those live in the drawer the pencil opens', () => {
    const w = mountPane()
    for (const hook of ['cat-rename', 'cat-delete', 'rename-input', 'cat-confirm', 'cat-tools']) {
      expect(w.find(`[data-test="${hook}"]`).exists()).toBe(false)
    }
  })

  it('selects once per activation of a row button; moving and the pencil do not select', async () => {
    const w = mountPane()
    const main = w.find('[data-test="cat-30"] .bo-cats__row-main')
    expect(main.attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="cat-10"] .bo-cats__row-main').attributes('aria-pressed')).toBe('true')
    await main.trigger('click')
    expect(w.emitted('select')).toEqual([[30]])
    await w.find('[data-test="cat-all"]').trigger('click')
    expect(w.emitted('select')[1]).toEqual([null])
    await w.find('[data-test="cat-10"] .bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')).toEqual([[10, 1]])
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.emitted('settings')).toEqual([[10]])
    expect(w.emitted('select')).toHaveLength(2)
  })

  it('disables the arrows at the ends of the list, and everything while busy', () => {
    const arrows = (w) => w.findAll('.bo-reorder__btn').map((b) => b.attributes('disabled') !== undefined)
    expect(arrows(mountPane({ selectedId: 10 }))).toEqual([true, false])
    expect(arrows(mountPane({ selectedId: 20 }))).toEqual([false, false])
    expect(arrows(mountPane({ selectedId: 30 }))).toEqual([false, true])
    const busy = mountPane({ selectedId: 20, busy: true })
    expect(arrows(busy)).toEqual([true, true])
    expect(busy.find('[data-test="cat-settings"]').attributes('disabled')).toBeDefined()
  })

  it('offers the pencil beside the chip row too, for the selected category only', async () => {
    const w = mountPane({ selectedId: 30 })
    await w.find('.bo-cats--chips [data-test="cat-settings-narrow"]').trigger('click')
    expect(w.emitted('settings')).toEqual([[30]])
    await w.setProps({ selectedId: null })
    expect(w.find('[data-test="cat-settings-narrow"]').exists()).toBe(false)
  })

  it('lists the categories as chips with their counts', () => {
    const w = mountPane()
    expect(w.findAll('.bo-cats--chips .bo-chip').map((c) => c.text())).toEqual(['Όλες οι προμήθειες · 5', 'Λαχανικά · 4', 'Κρέατα · 0', 'Ποτά · 1'])
  })

  it('adds a category from the box: trimmed, cleared afterwards, and never an empty name', async () => {
    const w = mountPane()
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="new-cat"]').setValue('   ')
    await w.find('.bo-cats__add').trigger('submit')
    expect(w.emitted('add')).toBeUndefined()
    await w.find('[data-test="new-cat"]').setValue('  Γλυκά ')
    await w.find('.bo-cats__add').trigger('submit')
    expect(w.emitted('add')).toEqual([['Γλυκά']])
    expect(w.find('[data-test="new-cat"]').element.value).toBe('')
  })
})
