import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CategoryPane from './CategoryPane.vue'

const sections = [
  { id: 10, position: 1, translations: { el: { name: 'Σαλάτες' } } },
  { id: 20, position: 2, translations: { el: { name: 'Κυρίως' } } },
  { id: 30, position: 3, translations: { el: { name: 'Γλυκά' } } },
]

describe('CategoryPane', () => {
  it('lists categories with counts, marks the selection and shows tools only on the selected row', async () => {
    const w = mount(CategoryPane, { props: { sections, counts: { 10: 4, 20: 1 }, total: 5, selectedId: 20, busy: false, defaultLanguage: 'el' } })
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 3')
    expect(w.find('[data-test="cat-all"]').text()).toContain('Όλα τα προϊόντα')
    expect(w.find('[data-test="cat-all"]').text()).toContain('5')
    expect(w.find('[data-test="cat-all"]').classes()).not.toContain('is-selected')
    expect(w.find('[data-test="cat-20"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="cat-30"]').classes()).toContain('is-empty')
    expect(w.find('[data-test="cat-10"]').find('.bo-reorder').exists()).toBe(false)
    expect(w.find('[data-test="cat-20"]').find('.bo-reorder').exists()).toBe(true)
    await w.find('[data-test="cat-20"] .bo-reorder__btn:first-child').trigger('click')
    expect(w.emitted('move')[0]).toEqual([20, -1])
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.emitted('settings')[0]).toEqual([20])
    expect(w.emitted('select')).toBeUndefined()
    await w.find('[data-test="cat-10"]').trigger('click')
    expect(w.emitted('select')[0]).toEqual([10])
    await w.find('[data-test="cat-all"]').trigger('click')
    expect(w.emitted('select')[1]).toEqual([null])
  })

  it('selects once per activation of a row button and the gear does not select', async () => {
    const w = mount(CategoryPane, { props: { sections, counts: { 10: 4, 20: 1 }, total: 5, selectedId: 20, busy: false, defaultLanguage: 'el' } })
    const main = w.find('[data-test="cat-10"] .bo-cats__row-main')
    expect(main.attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="cat-20"] .bo-cats__row-main').attributes('aria-pressed')).toBe('true')
    await main.trigger('click')
    expect(w.emitted('select')).toEqual([[10]])
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.emitted('settings')).toEqual([[20]])
    expect(w.emitted('select')).toHaveLength(1)
  })

  it('adds a category from the field and clears it', async () => {
    const w = mount(CategoryPane, { props: { sections, counts: {}, total: 0, selectedId: null, busy: false, defaultLanguage: 'el' } })
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="new-cat"]').setValue('  Ποτά ')
    expect(w.find('[data-test="add-cat"]').attributes('disabled')).toBeUndefined()
    await w.find('form').trigger('submit')
    expect(w.emitted('add')[0]).toEqual(['Ποτά'])
    expect(w.find('[data-test="new-cat"]').element.value).toBe('')
    expect(w.findAll('.bo-cats--chips .bo-chip')).toHaveLength(4)
  })
})
