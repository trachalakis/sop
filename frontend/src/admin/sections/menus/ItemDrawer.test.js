import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import ItemDrawer from './ItemDrawer.vue'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]
const sections = [
  { id: 10, position: 1, printerIds: [1], translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } } },
  { id: 20, position: 2, printerIds: [], translations: { 2: { name: 'Κυρίως' }, 1: { name: '' } } },
]
const existing = {
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: false, isArchived: false, printerIds: [2],
  optionGroups: [{ id: 7, title: 'Μέγεθος', isRequired: true, maxChoices: 1, position: 1, choices: [{ id: 70, name: 'Μεγάλο', price: 1.5, position: 1 }] }],
  translations: { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: null } },
}

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined), onArchive: vi.fn().mockResolvedValue(true) }
  const w = mount(ItemDrawer, {
    props: { open: true, item: null, sectionId: 20, menuName: 'À la carte', sections, languages, defaultLanguageId: 2, printers, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers, ...over }
}

describe('ItemDrawer', () => {
  it('guides a new item through name, price and groups, then saves', async () => {
    // Section 10 on purpose: it is the one that routes somewhere (printerIds [1]). Mounted in section 20, which
    // routes nowhere, this case could not see the chips fall back to the category's printers - the very thing
    // ruling 17 forbids - because the fallback and the truth would both be [].
    const { w, onSave } = mountDrawer({ sectionId: 10 })
    expect(w.find('.bo-drawer__title').text()).toBe('Νέο προϊόν')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Νέο προϊόν · À la carte · Σαλάτες')
    expect(w.find('[data-test="section"]').element.value).toBe('10')
    const save = w.find('[data-test="save"]')
    expect(save.text()).toBe('Προσθήκη προϊόντος')
    expect(save.attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε όνομα.')
    await w.find('[data-test="name-default"]').setValue('Μπριζόλα')
    expect(w.find('.bo-drawer__title').text()).toBe('Μπριζόλα')
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε τιμή.')
    await w.find('.bo-drawer [data-test="price"]').setValue('14,90')
    expect(w.find('[data-test="hint"]').text()).toBe('Χωρίς υποχρεωτικές επιλογές: προστίθεται με ένα πάτημα.')
    // A new item in section 10 routes nowhere until a printer is picked, although the category routes to Κουζίνα:
    // nothing honours that inheritance at print time (ruling 17), so the drawer must not show it as the item's.
    expect(w.find('[data-test="prints-nowhere"]').text()).toContain('δεν εκτυπώνεται πουθενά')
    expect(w.find('[data-test="printer-1"]').attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('false')
    expect(save.attributes('disabled')).toBeUndefined()
    await w.find('[data-test="add-group"]').trigger('click')
    expect(w.find('[data-test="hint"]').text()).toBe('Κάθε ομάδα επιλογών χρειάζεται όνομα και τουλάχιστον μία επιλογή.')
    expect(save.attributes('disabled')).toBeDefined()
    await w.find('[data-test="group-title"]').setValue('Ψήσιμο')
    await w.find('[data-test="choice-name"]').setValue('Medium')
    await w.findAll('.bo-segmented__btn')[4].trigger('click') // the group's "Υποχρεωτικές" (the four unit buttons come first)
    expect(w.find('[data-test="hint"]').text()).toBe('Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.')
    await w.findAll('.bo-segmented__btn')[1].trigger('click') // Κιλό
    expect(w.text()).toContain('Τιμή ανά κιλό (€)')
    await w.find('[data-test="printer-1"]').trigger('click')
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    await w.find('[data-test="printer-2"]').trigger('click')
    await save.trigger('click')
    await flushPromises()
    expect(onSave).toHaveBeenCalledTimes(1)
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBeNull()
    expect(body).toEqual({
      sectionId: 10,
      translations: { 2: { name: 'Μπριζόλα', description: null }, 1: { name: '', description: null } },
      price: 14.9,
      priceUnit: 'kg',
      isActive: true,
      inStock: true,
      printerIds: [1, 2],
      optionGroups: [{ title: 'Ψήσιμο', isRequired: true, maxChoices: 1, choices: [{ name: 'Medium', price: 0 }] }],
    })
    expect(Object.keys(body)).not.toContain('barcode')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('edits an existing item, shows server field errors and keeps the drawer open', async () => {
    const { w, onSave } = mountDrawer({ item: existing, sectionId: 10 })
    expect(w.find('.bo-drawer__title').text()).toBe('Χωριάτικη')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Επεξεργασία προϊόντος · À la carte · Σαλάτες')
    expect(w.find('[data-test="price"]').element.value).toBe('8,50')
    expect(w.find('[data-test="in-stock"]').attributes('aria-checked')).toBe('false')
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.find('[data-test="save"]').text()).toBe('Αποθήκευση')
    expect(w.find('[data-test="hint"]').text()).toBe('Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.')
    expect(w.find('a[href="/admin/menu-items/statistics?id=1"]').text()).toBe('Στατιστικά')
    expect(w.find('a[href="/admin/recipes?item=1"]').text()).toBe('Συνταγή')
    await w.find('[data-test="section"]').setValue('20')
    onSave.mockRejectedValueOnce({ status: 422, fields: { name: 'Δώστε όνομα στην προεπιλεγμένη γλώσσα', price: 'Δώστε μια τιμή' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][1]).toBe(1)
    expect(onSave.mock.calls[0][0].sectionId).toBe(20)
    expect(w.findAll('.bo-field.is-error')).toHaveLength(2)
    expect(w.emitted('close')).toBeUndefined()
    onSave.mockRejectedValueOnce({ status: 500, fields: {}, message: 'Κάτι πήγε στραβά' })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Κάτι πήγε στραβά')
    expect(w.findAll('.bo-field.is-error')).toHaveLength(0)
  })

  it('stays open when archiving fails', async () => {
    const { w, onArchive } = mountDrawer({ item: existing, sectionId: 10, onArchive: vi.fn().mockResolvedValue(false) })
    await w.find('[data-test="archive"]').trigger('click')
    await flushPromises()
    expect(onArchive).toHaveBeenCalledWith(1, true)
    expect(w.emitted('close')).toBeUndefined()
  })

  it('copy, archive and the delete flow with a 409', async () => {
    const { w, onDelete, onArchive } = mountDrawer({ item: existing, sectionId: 10 })
    await w.find('[data-test="copy"]').trigger('click')
    expect(w.emitted('copy')[0]).toEqual([1])
    expect(w.find('[data-test="archive"]').text()).toBe('Αρχειοθέτηση')
    await w.find('[data-test="archive"]').trigger('click')
    await flushPromises()
    expect(onArchive).toHaveBeenCalledWith(1, true)
    expect(w.emitted('close')).toHaveLength(1)

    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Χωριάτικη»;')
    onDelete.mockRejectedValueOnce({ status: 409, message: 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το' })
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-error"]').text()).toContain('υπάρχει σε παραγγελίες')
    expect(w.find('.bo-confirm__actions .bo-btn--danger').exists()).toBe(false)
    await w.find('[data-test="delete-error"] button').trigger('click')
    expect(w.find('[data-test="delete-error"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-btn--danger').trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledTimes(2)
    expect(w.emitted('close')).toHaveLength(2)
  })

  it('shows "Επαναφορά" for an archived item', () => {
    const { w } = mountDrawer({ item: { ...existing, isArchived: true }, sectionId: 10 })
    expect(w.find('[data-test="archive"]').text()).toBe('Επαναφορά')
  })
})
