import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import CopyDialog from './CopyDialog.vue'

const menus = [
  { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, itemCount: 40 },
  { id: 7, name: 'Stuff', note: 'Κουζίνα', menuType: 'stuff', isActive: true, itemCount: 5 },
  { id: 11, name: 'Take Out', note: null, menuType: 'take_out', isActive: false, itemCount: 15 },
]

describe('CopyDialog', () => {
  it('lists the other menus, composes the submit label and copies', async () => {
    const onCopy = vi.fn().mockResolvedValue({ copied: 2, skipped: 0 })
    const w = mount(CopyDialog, { props: { open: true, what: 'Σαλάτες (12 προϊόντα)', menus, currentMenuId: 1, busy: false, onCopy }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή Σαλάτες (12 προϊόντα)')
    expect(w.findAll('.bo-target')).toHaveLength(2)
    expect(w.findAll('.bo-target')[0].text()).toContain('Κουζίνα · 5 προϊόντα')
    expect(w.findAll('.bo-target')[1].text()).toContain('Take-out · 15 προϊόντα')
    const submit = w.find('[data-test="submit"]')
    expect(submit.text()).toBe('Επιλέξτε μενού')
    expect(submit.attributes('disabled')).toBeDefined()
    await w.find('[data-test="target-7"]').setValue(true)
    await w.find('[data-test="target-11"]').setValue(true)
    expect(submit.text()).toBe('Αντιγραφή σε Stuff, Take Out')
    await w.find('[data-test="overwrite"]').trigger('click')
    await submit.trigger('click')
    await flushPromises()
    expect(onCopy).toHaveBeenCalledWith([7, 11], true)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('shows the server error and stays open', async () => {
    const onCopy = vi.fn().mockRejectedValue({ status: 422, fields: { targetMenuIds: 'Άγνωστο μενού προορισμού' }, message: 'Μη έγκυρα στοιχεία' })
    const w = mount(CopyDialog, { props: { open: true, what: '3 προϊόντα', menus, currentMenuId: 1, busy: false, onCopy }, attachTo: document.body })
    await w.find('[data-test="target-7"]').setValue(true)
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Άγνωστο μενού προορισμού')
    expect(w.emitted('close')).toBeUndefined()
  })
})
