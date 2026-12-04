import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import CategoryDrawer from './CategoryDrawer.vue'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }, { id: 3, name: 'Πάσο' }]
const group = (title) => ({ id: 1, title, isRequired: false, maxChoices: 1, position: 1, choices: [{ id: 1, name: 'A', price: 0, position: 1 }] })
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } }, printerIds: [1], partialPrinterIds: [], ownPrinterIds: [2], optionGroups: [], itemCount: 2, ...over })
const item = (over) => ({ id: 1, sectionId: 10, isActive: true, printerIds: [], optionGroups: [], translations: { 2: { name: 'X' } }, ...over })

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
    // A rename leaves the default alone: no ownPrinterIds key at all (a stale tab must not clear it), and printerIds,
    // the derived line, is never sent.
    expect(onSave).toHaveBeenCalledWith(10, { translations: { 2: { name: 'Σαλάτες & ορεκτικά' }, 1: { name: 'Salads' } }, optionGroups: [] })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('apply box: missing on some items enables the button, all present disables it, no items says so', async () => {
    const { w, onApply } = mountDrawer({ section: section({ optionGroups: [group('Σως')] }), menu: { id: 1, name: 'M', items: [item({ optionGroups: [{ title: 'σως' }] }), item({ id: 2 }), item({ id: 3, isActive: false })] } })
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
    // A client on cached JS can still be refused on printerIds; the refusal has to be visible even though this
    // drawer has no such field.
    onSave.mockRejectedValueOnce({ status: 422, fields: { printerIds: 'Η δρομολόγηση εκτυπωτών αλλάζει πλέον από τη σελίδα «Εκτυπωτές»' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Η δρομολόγηση εκτυπωτών αλλάζει πλέον από τη σελίδα «Εκτυπωτές»')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('shows an unknown-printer refusal beside the editable default', async () => {
    const { w, onSave } = mountDrawer()
    onSave.mockRejectedValueOnce({ status: 422, fields: { ownPrinterIds: 'Άγνωστος εκτυπωτής' } })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="cat-default"]').text()).toContain('Άγνωστος εκτυπωτής')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('has a copy button before delete that emits copy', async () => {
    const { w } = mountDrawer()
    const btns = w.findAll('.bo-row button').map((b) => b.attributes('data-test'))
    expect(btns.indexOf('copy-cat')).toBeGreaterThanOrEqual(0)
    expect(btns.indexOf('copy-cat')).toBeLessThan(btns.indexOf('delete'))
    await w.find('[data-test="copy-cat"]').trigger('click')
    expect(w.emitted('copy')).toHaveLength(1)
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
   * The two lines hold DIFFERENT printers on purpose: the category's own default is Μπαρ (2), its items actually
   * route to Κουζίνα (1) and, for some of them only, Πάσο (3). A fixture where both held the same printer could
   * not tell which line a mutant had wired to which field.
   */
  const twoLines = () => mountDrawer({ section: section({ ownPrinterIds: [2], printerIds: [1, 3], partialPrinterIds: [3] }) })

  it('edits the category default and sends ownPrinterIds', async () => {
    const { w, onSave } = twoLines()
    const own = (id) => w.find(`[data-test="cat-default"] [data-test="printer-${id}"]`)
    expect(own(1).attributes('aria-pressed')).toBe('false')
    expect(own(2).attributes('aria-pressed')).toBe('true')
    expect(own(3).attributes('aria-pressed')).toBe('false')
    await own(1).trigger('click')
    await own(2).trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    const body = onSave.mock.calls[0][1]
    expect(body.ownPrinterIds).toEqual([1])
    expect(Object.keys(body)).not.toContain('printerIds')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('discards an unsaved default change when the drawer is reopened', async () => {
    const { w } = twoLines()
    await w.find('[data-test="cat-default"] [data-test="printer-1"]').trigger('click')
    expect(w.find('[data-test="cat-default"] [data-test="printer-1"]').attributes('aria-pressed')).toBe('true')
    await w.setProps({ open: false })
    await w.setProps({ open: true })
    expect(w.find('[data-test="cat-default"] [data-test="printer-1"]').attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="cat-default"] [data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
  })

  it('sends an empty ownPrinterIds when the default is cleared', async () => {
    const { w, onSave } = twoLines()
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][1].ownPrinterIds).toEqual([])
  })

  it('labels the editable default and the derived line differently', () => {
    const { w } = twoLines()
    expect(w.find('[data-test="cat-default"] .bo-field__label').text()).toBe('Προεπιλογή κατηγορίας')
    expect(w.find('[data-test="cat-default"]').text()).toContain('Τα προϊόντα χωρίς δικούς τους εκτυπωτές εκτυπώνονται εδώ.')
    expect(w.find('[data-test="cat-printers"] .bo-field__label').text()).toBe('Εκτυπωτές ορισμένοι στα ίδια τα προϊόντα')
    expect(w.find('[data-test="cat-printers"]').text()).toContain('Μόνο ανάγνωση. Τα προϊόντα που δεν έχουν δικούς τους εκτυπωτές εκτυπώνονται στην προεπιλογή παραπάνω και δεν εμφανίζονται εδώ.')
    expect(w.text()).not.toContain('Πού εκτυπώνονται σήμερα')
    expect(w.text()).not.toContain('από τη σελίδα Εκτυπωτές')
    expect(w.find('a[href="/admin/printers"]').exists()).toBe(false)
  })

  it('shows what its items route to, read-only, beside the editable default', () => {
    const { w } = twoLines()
    // The derived line names the items' printers (1, 3), not the category's own default (2).
    const derived = w.findAll('[data-test="cat-printers"] [data-test^="cat-printer-"]')
    expect(derived.map((c) => c.text())).toEqual(['Κουζίνα', 'Πάσο · μόνο σε μερικά προϊόντα'])
    expect(w.find('[data-test="cat-printer-2"]').exists()).toBe(false)
    // And the editable line shows the default (2) as the only one on.
    const on = w.findAll('[data-test="cat-default"] [aria-pressed="true"]')
    expect(on.map((c) => c.text())).toEqual(['Μπαρ'])
  })

  it('shows the derived line even when the editable default is empty (day one)', () => {
    const { w } = mountDrawer({ section: section({ ownPrinterIds: [], printerIds: [1, 2], partialPrinterIds: [] }) })
    expect(w.find('[data-test="cat-default"]').findAll('[aria-pressed="true"]')).toHaveLength(0)
    // The item drawer's "this item prints nowhere" line must not leak into the category's default.
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.find('[data-test="cat-printer-1"]').text()).toBe('Κουζίνα')
    expect(w.find('[data-test="cat-printer-2"]').text()).toBe('Μπαρ')
    // The empty state follows the items' own lists, not the default: the default is empty here and the line is not.
    expect(w.find('[data-test="cat-printers-empty"]').exists()).toBe(false)
  })

  it('marks a partial route in the read-only line, and says so when there is none', () => {
    const { w } = mountDrawer({ section: section({ printerIds: [1, 2], partialPrinterIds: [2] }) })
    expect(w.find('[data-test="cat-printer-1"]').text()).toBe('Κουζίνα')
    expect(w.find('[data-test="cat-printer-2"]').text()).toBe('Μπαρ · μόνο σε μερικά προϊόντα')

    const { w: empty } = mountDrawer({ section: section({ printerIds: [], partialPrinterIds: [] }) })
    // The default here is Μπαρ (non-empty) while no item owns a printer: the empty state is about the items' own
    // lists, so it shows, and it must not claim the items print nowhere (they follow the default).
    expect(empty.find('[data-test="cat-printers-empty"]').text()).toBe('Κανένα προϊόν δεν έχει δικούς του εκτυπωτές· όσα δεν έχουν ακολουθούν την προεπιλογή παραπάνω.')
    expect(empty.text()).not.toContain('εκτυπώνεται κάπου')
  })

  it('renders no checkbox for the derived line, and clicking it writes nothing', async () => {
    const { w, onSave } = twoLines()
    const derived = w.find('[data-test="cat-printers"]')
    expect(derived.find('input').exists()).toBe(false)
    expect(derived.find('button').exists()).toBe(false)
    expect(derived.find('[aria-pressed]').exists()).toBe(false)
    expect(derived.find('[data-test="cat-printer-1"]').element.tagName).toBe('SPAN')
    await derived.find('[data-test="cat-printer-1"]').trigger('click')
    await derived.find('[data-test="cat-printer-3"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(Object.keys(onSave.mock.calls[0][1])).not.toContain('ownPrinterIds')
  })

  it('sends ownPrinterIds only once the default differs from what the drawer opened with', async () => {
    const { w, onSave } = twoLines()
    const chip = (id) => w.find(`[data-test="cat-default"] [data-test="printer-${id}"]`)
    // Toggled away and back: the same set as the seed, so nothing to send.
    await chip(1).trigger('click')
    await chip(1).trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(Object.keys(onSave.mock.calls[0][1])).not.toContain('ownPrinterIds')
  })

  it('a section whose default was empty sends the first printer chosen', async () => {
    const { w, onSave } = mountDrawer({ section: section({ ownPrinterIds: [] }) })
    await w.find('[data-test="cat-default"] [data-test="printer-3"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][1].ownPrinterIds).toEqual([3])
  })

  /**
   * Items: A inherits, B overrides with its own printer, C inherits but is inactive, D inherits. So the section has
   * four items, three live, two live inheritors: the count that names them is 2, and it is neither 4 (all), 3
   * (live) nor 1 (live with an own list).
   */
  const items = () => [
    item({ id: 1, printerIds: [] }),
    item({ id: 2, printerIds: [1] }),
    item({ id: 3, printerIds: [], isActive: false }),
    item({ id: 4, printerIds: [] }),
  ]
  const menuOf = (its) => ({ id: 1, name: 'À la carte', items: its })
  const warning = (w) => w.find('[data-test="cat-default-warning"]')

  it('says how many items inherit before the default is emptied', async () => {
    const { w } = mountDrawer({ section: section({ ownPrinterIds: [2] }), menu: menuOf(items()) })
    expect(warning(w).exists()).toBe(false)
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(w).text()).toBe('2 προϊόντα κληρονομούν αυτή την προεπιλογή και δεν θα εκτυπώνονται πουθενά αν την αδειάσετε.')
    // Putting the printer back withdraws the warning.
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(w).exists()).toBe(false)
  })

  it('uses the singular for one inheriting item', async () => {
    const { w } = mountDrawer({ section: section({ ownPrinterIds: [2] }), menu: menuOf([item({ id: 1, printerIds: [] }), item({ id: 2, printerIds: [1] })]) })
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(w).text()).toBe('1 προϊόν κληρονομεί αυτή την προεπιλογή και δεν θα εκτυπώνεται πουθενά αν την αδειάσετε.')
  })

  it('does not warn when emptying the default strands nothing', async () => {
    // Every live item has its own printers, and the only inheritor is inactive.
    const { w } = mountDrawer({ section: section({ ownPrinterIds: [2] }), menu: menuOf([item({ id: 1, printerIds: [1] }), item({ id: 2, printerIds: [3] }), item({ id: 3, printerIds: [], isActive: false })]) })
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(w).exists()).toBe(false)
  })

  it('does not warn about a default that was already empty, nor when it is only reduced', async () => {
    const { w: empty } = mountDrawer({ section: section({ ownPrinterIds: [] }), menu: menuOf(items()) })
    expect(warning(empty).exists()).toBe(false)
    const { w: two } = mountDrawer({ section: section({ ownPrinterIds: [1, 2] }), menu: menuOf(items()) })
    await two.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(two).exists()).toBe(false)
    await two.find('[data-test="cat-default"] [data-test="printer-1"]').trigger('click')
    expect(warning(two).exists()).toBe(true)
  })

  it('does not count items from other categories', async () => {
    const { w } = mountDrawer({ section: section({ ownPrinterIds: [2] }), menu: menuOf([...items(), item({ id: 9, sectionId: 99, printerIds: [] })]) })
    await w.find('[data-test="cat-default"] [data-test="printer-2"]').trigger('click')
    expect(warning(w).text()).toContain('2 προϊόντα')
  })
})
