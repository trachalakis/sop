import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import CategoryDrawer from './CategoryDrawer.vue'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const group = (title) => ({ id: 1, title, isRequired: false, maxChoices: 1, position: 1, choices: [{ id: 1, name: 'A', price: 0, position: 1 }] })
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } }, printerIds: [1], partialPrinterIds: [], optionGroups: [], itemCount: 2, ...over })
const item = (over) => ({ id: 1, sectionId: 10, isArchived: false, optionGroups: [], translations: { 2: { name: 'X' } }, ...over })

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined), onApply: vi.fn().mockResolvedValue(2) }
  const w = mount(CategoryDrawer, {
    props: { open: true, section: section(), menu: { id: 1, name: 'À la carte', items: [item(), item({ id: 2 })] }, languages, defaultLanguageId: 2, printers, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers }
}

describe('CategoryDrawer', () => {
  it('renders the kicker, fields and the apply box for items without saved groups', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('.bo-drawer__kicker').text()).toBe('Κατηγορία · À la carte')
    expect(w.find('.bo-drawer__title').text()).toBe('Σαλάτες')
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.text()).toContain('Προεπιλεγμένες επιλογές')
    expect(w.find('[data-test="apply-text"]').text()).toBe('2 προϊόντα · προσθέστε ομάδα για να εφαρμοστεί')
    expect(w.find('[data-test="apply"]').exists()).toBe(false)
    expect(w.find('[data-test="footer-count"]').text()).toBe('2 προϊόντα στην κατηγορία')
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="delete-blocked"]').text()).toBe('Μετακινήστε ή διαγράψτε πρώτα τα 2 προϊόντα')
    expect(w.find('a[href="/admin/menu-sections/statistics?id=10"]').exists()).toBe(true)
    await w.find('[data-test="name-default"]').setValue('Σαλάτες & ορεκτικά')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    // No printerIds: the category's routing is read-only here, and the API refuses the field.
    expect(onSave).toHaveBeenCalledWith(10, { translations: { 2: { name: 'Σαλάτες & ορεκτικά' }, 1: { name: 'Salads' } }, optionGroups: [] })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('apply box: missing on some items enables the button, all present disables it, no items says so', async () => {
    const { w, onApply } = mountDrawer({ section: section({ optionGroups: [group('Σως')] }), menu: { id: 1, name: 'M', items: [item({ optionGroups: [{ title: 'σως' }] }), item({ id: 2 }), item({ id: 3, isArchived: true })] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('1 από 2 προϊόντα δεν έχουν κάποιες από αυτές τις ομάδες')
    expect(w.find('[data-test="apply"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="apply"]').trigger('click')
    await flushPromises()
    expect(onApply).toHaveBeenCalledWith(10)
    await w.setProps({ menu: { id: 1, name: 'M', items: [item({ optionGroups: [{ title: 'Σως' }] }), item({ id: 2, optionGroups: [{ title: 'Σως' }] })] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('Όλα τα 2 προϊόντα τις έχουν ήδη')
    expect(w.find('[data-test="apply"]').attributes('disabled')).toBeDefined()
    await w.setProps({ menu: { id: 1, name: 'M', items: [] } })
    expect(w.find('[data-test="apply-text"]').text()).toBe('Δεν υπάρχουν προϊόντα')
  })

  it('save is disabled without a default name and shows server errors', async () => {
    const { w, onSave } = mountDrawer()
    await w.find('[data-test="name-default"]').setValue('  ')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="name-default"]').setValue('Σ')
    // A client on cached JS still sends printerIds; the API refuses it, and the refusal has to be visible even
    // though this drawer no longer has such a field.
    onSave.mockRejectedValueOnce({ status: 422, fields: { printerIds: 'Η δρομολόγηση εκτυπωτών αλλάζει πλέον από τη σελίδα «Εκτυπωτές»' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Η δρομολόγηση εκτυπωτών αλλάζει πλέον από τη σελίδα «Εκτυπωτές»')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('deletes an empty category after confirming and shows a 409 message', async () => {
    const { w, onDelete } = mountDrawer({ menu: { id: 1, name: 'M', items: [] } })
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeUndefined()
    expect(w.find('[data-test="delete-blocked"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή κατηγορίας «Σαλάτες»;')
    onDelete.mockRejectedValueOnce({ status: 409, message: 'Η κατηγορία έχει προϊόντα' })
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Η κατηγορία έχει προϊόντα')
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledTimes(2)
    expect(w.emitted('close')).toHaveLength(1)
  })

  /**
   * Routing is per item and three-state, so this control shows what is true and cannot edit it. A checkbox
   * prefilled from "at least one item routes here" would apply that route to every item on the next save, and the
   * one prefilled from the section mirror - which is what this drawer did - would have cleared the lot.
   */
  it('shows the category routes read-only, with no control to toggle them', () => {
    const { w } = mountDrawer()
    expect(w.find('[data-test="cat-printer-1"]').text()).toBe('Κουζίνα')
    expect(w.find('[data-test="cat-printer-1"]').element.tagName).toBe('SPAN')
    expect(w.find('[data-test="cat-printers"] button').exists()).toBe(false)
    expect(w.find('[data-test="cat-printers"] input').exists()).toBe(false)
    expect(w.find('[data-test="printer-1"]').exists()).toBe(false)
    expect(w.find('[data-test="printer-2"]').exists()).toBe(false)
    expect(w.find('[data-test="cat-printers"] a[href="/admin/printers"]').exists()).toBe(true)
    expect(w.find('[data-test="cat-printers"]').text()).toContain('Η δρομολόγηση αλλάζει από τη σελίδα Εκτυπωτές.')
  })

  it('marks a route only some items hold, and says so when there is none', () => {
    const { w } = mountDrawer({ section: section({ printerIds: [1, 2], partialPrinterIds: [2] }) })
    expect(w.find('[data-test="cat-printer-1"]').text()).toBe('Κουζίνα')
    expect(w.find('[data-test="cat-printer-2"]').text()).toBe('Μπαρ · μόνο σε μερικά προϊόντα')

    const { w: empty } = mountDrawer({ section: section({ printerIds: [], partialPrinterIds: [] }) })
    expect(empty.find('[data-test="cat-printers-empty"]').text()).toBe('Κανένα προϊόν της κατηγορίας δεν εκτυπώνεται κάπου.')
  })
})
