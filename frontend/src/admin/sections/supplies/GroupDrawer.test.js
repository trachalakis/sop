import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import GroupDrawer from './GroupDrawer.vue'

const group = { id: 10, name: 'Λαχανικά', position: 1 }
let wrapper
function mountDrawer(over = {}) {
  wrapper = mount(GroupDrawer, {
    props: { open: true, group, count: 0, busy: false, onRename: vi.fn(() => Promise.resolve()), onDelete: vi.fn(() => Promise.resolve()), ...over },
    attachTo: document.body,
  })
  return wrapper
}
afterEach(() => { if (wrapper) wrapper.unmount(); wrapper = null })

describe('GroupDrawer', () => {
  it('opens on the category: its name in the box, and Delete at the bottom beside Cancel and Save', () => {
    const w = mountDrawer()
    expect(w.find('[data-test="cat-name"]').element.value).toBe('Λαχανικά')
    expect(w.find('.bo-drawer').text()).toContain('Κατηγορία προμηθειών')
    expect(w.find('[data-test="footer-count"]').text()).toBe('0 προμήθειες')
    const footer = w.find('[data-test="save"]').element.parentElement
    expect([...footer.querySelectorAll('button')].map((b) => b.dataset.test)).toEqual(['delete', 'close', 'save'])
    expect(w.find('[data-test="delete"]').text()).toBe('Διαγραφή')
  })

  it('renames with the trimmed name and closes', async () => {
    const onRename = vi.fn(() => Promise.resolve())
    const w = mountDrawer({ onRename })
    await w.find('[data-test="cat-name"]').setValue('  Φρέσκα ')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onRename).toHaveBeenCalledWith(10, 'Φρέσκα')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('an unchanged name just closes, and an empty one cannot be saved', async () => {
    const onRename = vi.fn(() => Promise.resolve())
    const w = mountDrawer({ onRename })
    await w.find('[data-test="cat-name"]').setValue('   ')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="cat-name"]').setValue('Λαχανικά')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onRename).not.toHaveBeenCalled()
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('shows a refused name under the box and stays open; any other failure goes below', async () => {
    const onRename = vi.fn(() => Promise.reject(Object.assign(new Error('x'), { fields: { name: 'Υπάρχει ήδη κατηγορία με αυτό το όνομα' } })))
    const w = mountDrawer({ onRename })
    await w.find('[data-test="cat-name"]').setValue('Κρέατα')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-drawer').text()).toContain('Υπάρχει ήδη κατηγορία με αυτό το όνομα')
    expect(w.find('[data-test="cat-name"]').attributes('aria-invalid')).toBe('true')
    expect(w.emitted('close')).toBeUndefined()
    onRename.mockImplementationOnce(() => Promise.reject(new Error('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')))
    await w.find('[data-test="cat-name"]').setValue('Άλλο')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('blocks deleting a category that still has supplies, and says why', () => {
    const w = mountDrawer({ count: 2 })
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="delete-blocked"]').text()).toBe('Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες')
  })

  it('confirms before deleting an empty category, then closes', async () => {
    const onDelete = vi.fn(() => Promise.resolve())
    const w = mountDrawer({ onDelete })
    expect(w.find('[data-test="delete-blocked"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    expect(onDelete).not.toHaveBeenCalled()
    expect(w.find('[data-test="cat-confirm"]').text()).toContain('Διαγραφή της κενής κατηγορίας «Λαχανικά»;')
    expect(w.find('[data-test="save"]').exists()).toBe(false) // the question takes the footer over
    await w.find('[data-test="cat-confirm"] .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledWith(10)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('keeps the category when the confirmation is declined, and shows a refused delete', async () => {
    const onDelete = vi.fn(() => Promise.reject(new Error('Η κατηγορία έχει προμήθειες')))
    const w = mountDrawer({ onDelete })
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('[data-test="cat-confirm"] .bo-btn:not(.bo-btn--danger)').trigger('click')
    expect(w.find('[data-test="cat-confirm"]').exists()).toBe(false)
    expect(onDelete).not.toHaveBeenCalled()
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('[data-test="cat-confirm"] .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Η κατηγορία έχει προμήθειες')
    expect(w.emitted('close')).toBeUndefined()
  })
})
