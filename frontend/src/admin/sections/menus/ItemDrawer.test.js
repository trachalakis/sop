import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import ItemDrawer from './ItemDrawer.vue'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }, { id: 3, name: 'Πάσο' }, { id: 4, name: 'Ψησταριά' }]
// Three different lists per section on purpose: `ownPrinterIds` (the category's own default, what an item with no
// printers inherits), `printerIds` (the derived union of its items' routes, read-only) and, below, the item's own.
// If any two coincided, an assertion about WHICH list the drawer reads would pass for the wrong one.
//   10 Σαλάτες: own [2] Μπαρ       derived [1, 3]
//   20 Κυρίως:  own [3] Πάσο       derived [1, 2]
//   30 Άλλα:    own []  (no default) derived [1, 4]
//   40 Ποτά:    own [2] Μπαρ       derived [3, 4]   (same default as 10: moving 10 -> 40 re-routes nothing)
const sections = [
  { id: 10, position: 1, ownPrinterIds: [2], printerIds: [1, 3], translations: { 2: { name: 'Σαλάτες' }, 1: { name: 'Salads' } } },
  { id: 20, position: 2, ownPrinterIds: [3], printerIds: [1, 2], translations: { 2: { name: 'Κυρίως' }, 1: { name: '' } } },
  { id: 30, position: 3, ownPrinterIds: [], printerIds: [1, 4], translations: { 2: { name: 'Άλλα' }, 1: { name: '' } } },
  { id: 40, position: 4, ownPrinterIds: [2], printerIds: [3, 4], translations: { 2: { name: 'Ποτά' }, 1: { name: '' } } },
]
const existing = {
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: false, printerIds: [4],
  optionGroups: [{ id: 7, title: 'Μέγεθος', isRequired: true, maxChoices: 1, position: 1, choices: [{ id: 70, name: 'Μεγάλο', price: 1.5, position: 1 }] }],
  translations: { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: null } },
}

const vatRates = [{ id: 7, name: 'Φαγητό', rate: 13 }, { id: 8, name: 'Ποτά', rate: 24 }, { id: 9, name: 'Νησιά', rate: 9.5 }]

describe('ItemDrawer: the VAT rate', () => {
  const vat = (w) => w.find('[data-test="vat"]')

  it('lists the rates the owner defined, with "no rate" first, and opens on the item\'s own', () => {
    const { w } = mountDrawer({ vatRates, item: { ...existing, vatRateId: 8 } })
    expect(vat(w).findAll('option').map((o) => o.text())).toEqual(['— Χωρίς συντελεστή —', 'Φαγητό · 13%', 'Ποτά · 24%', 'Νησιά · 9,5%'])
    expect(vat(w).element.value).toBe('8')
    expect(w.find('[data-test="vat-settings"]').exists()).toBe(false)
  })

  it('sends the chosen rate with the save, and null when it is cleared', async () => {
    const { w, onSave } = mountDrawer({ vatRates, item: { ...existing, vatRateId: null } })
    expect(vat(w).element.selectedIndex).toBe(0)
    await vat(w).setValue(7)
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0].vatRateId).toBe(7)

    const second = mountDrawer({ vatRates, item: { ...existing, vatRateId: 7 } })
    second.w.find('[data-test="vat"]').element.selectedIndex = 0
    await second.w.find('[data-test="vat"]').trigger('change')
    await second.w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(second.onSave.mock.calls[0][0].vatRateId).toBeNull()
  })

  it('a new item starts with no rate', () => {
    const { w } = mountDrawer({ vatRates })
    expect(vat(w).element.selectedIndex).toBe(0)
  })

  it('with no rates defined yet, says so and points at the Settings page', () => {
    const { w } = mountDrawer({ vatRates: [] })
    expect(vat(w).attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Δεν έχουν οριστεί συντελεστές ΦΠΑ ακόμη.')
    expect(w.find('[data-test="vat-settings"]').attributes('href')).toBe('/admin/settings')
  })

  it('shows a refused rate under the field', async () => {
    const onSave = vi.fn().mockRejectedValue(Object.assign(new Error('x'), { status: 422, fields: { vatRateId: 'Άγνωστος συντελεστής ΦΠΑ' } }))
    const { w } = mountDrawer({ vatRates, item: { ...existing, vatRateId: 7 }, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Άγνωστος συντελεστής ΦΠΑ')
  })
})

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined) }
  const w = mount(ItemDrawer, {
    props: { open: true, item: null, sectionId: 20, menuName: 'À la carte', sections, languages, defaultLanguageId: 2, printers, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers, ...over }
}

describe('ItemDrawer', () => {
  it('guides a new item through name, price and groups, then saves', async () => {
    // Section 10 on purpose: its default (own [2]) differs from its derived union ([1, 3]) and from section 20's
    // ([3]), so the inherited line below can only come from the right list of the right category.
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
    // REVERSED from ruling 17. This asserted that a new item in section 10 "prints nowhere" although the category
    // routes to Μπαρ, because back then nothing honoured inheritance at print time and showing it would have been a
    // lie. The composer reads effectivePrinters since the routing-moves-to-menu-admin work (Task 5), so an item with
    // no printers of its own now prints to its category's default: the drawer says so, and no chip is pressed
    // because none of them is the ITEM's own.
    expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Σαλάτες»: Μπαρ')
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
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
    expect(w.find('[data-test="inherited"]').exists()).toBe(false)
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
      vatRateId: null,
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
    expect(w.find('[data-test="printer-4"]').attributes('aria-pressed')).toBe('true')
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

  it('copy and the delete flow with a 409', async () => {
    const { w, onDelete } = mountDrawer({ item: existing, sectionId: 10 })
    await w.find('[data-test="copy"]').trigger('click')
    expect(w.emitted('copy')[0]).toEqual([1])

    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Χωριάτικη»;')
    onDelete.mockRejectedValueOnce({ status: 409, message: 'Το προϊόν υπάρχει σε παραγγελίες' })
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
    expect(w.emitted('close')).toHaveLength(1)
  })

  describe('inheritance', () => {
    // `existing` has its own printers ([4] Ψησταριά); `inheriting` has none, so it prints to its category's default.
    const inheriting = { ...existing, printerIds: [] }
    const names = (w) => w.findAll('[data-test^="printer-"]').filter((c) => c.attributes('aria-pressed') === 'true').map((c) => c.text())

    it('shows the category default as inherited, naming the category, when the item has none', () => {
      const { w } = mountDrawer({ item: inheriting, sectionId: 10 })
      // Μπαρ is section 10's own default. Κουζίνα + Πάσο is its derived union and Ψησταριά is the item's old list:
      // none of them may appear.
      expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Σαλάτες»: Μπαρ')
      expect(w.find('[data-test="inherited"]').text()).not.toMatch(/Κουζίνα|Πάσο|Ψησταριά/)
      expect(names(w)).toEqual([])
      expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
      expect(w.find('[data-test="opt-in"]').exists()).toBe(false)
    })

    it('says the item prints nowhere when it has none and its category has no default either', () => {
      const { w } = mountDrawer({ item: { ...inheriting, sectionId: 30 }, sectionId: 30 })
      expect(w.find('[data-test="prints-nowhere"]').text()).toBe('Το προϊόν δεν εκτυπώνεται πουθενά: δεν έχει δικούς του εκτυπωτές και η κατηγορία «Άλλα» δεν έχει προεπιλογή.')
      // Section 30's derived union is [1, 4]: it must not be offered as an inheritance.
      expect(w.find('[data-test="inherited"]').exists()).toBe(false)
      expect(w.find('a[href="/admin/printers"]').exists()).toBe(false)
    })

    it('shows the items own printers when it has them', () => {
      const { w } = mountDrawer({ item: existing, sectionId: 10 })
      expect(names(w)).toEqual(['Ψησταριά'])
      expect(w.find('[data-test="inherited"]').exists()).toBe(false)
      expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    })

    it('says that clearing the list opts into the category default', async () => {
      const { w } = mountDrawer({ item: existing, sectionId: 10 })
      expect(w.find('[data-test="opt-in"]').text()).toBe('Αν αδειάσετε τη λίστα, το προϊόν θα εκτυπώνεται όπως η κατηγορία «Σαλάτες»: Μπαρ.')
      // ... and the claim is made good the moment the list is emptied: the inherited line replaces it.
      await w.find('[data-test="printer-4"]').trigger('click')
      expect(w.find('[data-test="opt-in"]').exists()).toBe(false)
      expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Σαλάτες»: Μπαρ')
    })

    it('says clearing the list would print nowhere when the category has no default', async () => {
      const { w } = mountDrawer({ item: { ...existing, sectionId: 30 }, sectionId: 30 })
      expect(w.find('[data-test="opt-in"]').text()).toBe('Αν αδειάσετε τη λίστα, το προϊόν δεν θα εκτυπώνεται πουθενά: η κατηγορία «Άλλα» δεν έχει προεπιλογή.')
    })

    it('follows the draft section, not the saved one', async () => {
      const { w } = mountDrawer({ item: inheriting, sectionId: 10 })
      expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Σαλάτες»: Μπαρ')
      // The prop still says section 10; only the draft moves.
      await w.find('[data-test="section"]').setValue('20')
      expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Κυρίως»: Πάσο')
      await w.find('[data-test="section"]').setValue('30')
      expect(w.find('[data-test="inherited"]').exists()).toBe(false)
      expect(w.find('[data-test="prints-nowhere"]').text()).toContain('«Άλλα»')
      // The opt-in line follows it too, for an item with its own list.
      const own = mountDrawer({ item: existing, sectionId: 10 }).w
      await own.find('[data-test="section"]').setValue('20')
      expect(own.find('[data-test="opt-in"]').text()).toBe('Αν αδειάσετε τη λίστα, το προϊόν θα εκτυπώνεται όπως η κατηγορία «Κυρίως»: Πάσο.')
    })

    it('inherits the draft section for a new item too, and saves it with no printers', async () => {
      const { w, onSave } = mountDrawer({ sectionId: 20 })
      expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Κυρίως»: Πάσο')
      await w.find('[data-test="name-default"]').setValue('Μπριζόλα')
      await w.find('.bo-drawer [data-test="price"]').setValue('14,90')
      await w.find('[data-test="save"]').trigger('click')
      await flushPromises()
      expect(onSave.mock.calls[0][0].printerIds).toEqual([])
      expect(w.find('[data-test="reroute-warning"]').exists()).toBe(false)
    })

    it('warns when a category change would re-route an inheriting item, naming the new printers', async () => {
      const { w, onSave } = mountDrawer({ item: inheriting, sectionId: 10 })
      expect(w.find('[data-test="reroute-warning"]').exists()).toBe(false)
      await w.find('[data-test="section"]').setValue('20')
      // Πάσο is section 20's default. Μπαρ (the old category's) and Κουζίνα + Μπαρ (its derived union) are wrong.
      const warning = w.find('[data-test="reroute-warning"]')
      expect(warning.text()).toBe('Με την αλλαγή κατηγορίας το προϊόν θα εκτυπώνεται στην προεπιλογή της «Κυρίως»: Πάσο.')
      expect(warning.text()).not.toMatch(/Μπαρ|Κουζίνα/)
      // Moving it back removes the warning.
      await w.find('[data-test="section"]').setValue('10')
      expect(w.find('[data-test="reroute-warning"]').exists()).toBe(false)
      await w.find('[data-test="section"]').setValue('20')
      await w.find('[data-test="save"]').trigger('click')
      await flushPromises()
      expect(onSave.mock.calls[0][0]).toMatchObject({ sectionId: 20, printerIds: [] })
    })

    it('warns that the item would print nowhere when the new category has no default', async () => {
      const { w } = mountDrawer({ item: inheriting, sectionId: 10 })
      await w.find('[data-test="section"]').setValue('30')
      expect(w.find('[data-test="reroute-warning"]').text()).toBe('Με την αλλαγή κατηγορίας το προϊόν δεν θα εκτυπώνεται πουθενά: η «Άλλα» δεν έχει προεπιλογή εκτυπωτών.')
    })

    it('does not warn for an item with its own printers, or when the defaults are the same', async () => {
      const own = mountDrawer({ item: existing, sectionId: 10 }).w
      await own.find('[data-test="section"]').setValue('20')
      expect(own.find('[data-test="reroute-warning"]').exists()).toBe(false)
      // 10 -> 40: both default to Μπαρ, so nothing is re-routed and a warning would be noise.
      const same = mountDrawer({ item: inheriting, sectionId: 10 }).w
      await same.find('[data-test="section"]').setValue('40')
      expect(same.find('[data-test="reroute-warning"]').exists()).toBe(false)
    })

    it('warns when an item that had its own printers is cleared and moved in one save', async () => {
      const { w } = mountDrawer({ item: existing, sectionId: 10 })
      await w.find('[data-test="section"]').setValue('20')
      await w.find('[data-test="printer-4"]').trigger('click')
      expect(w.find('[data-test="reroute-warning"]').text()).toContain('«Κυρίως»: Πάσο')
      // Clearing the list without moving is not a category change: the inherited line says it, the warning does not fire.
      const stay = mountDrawer({ item: existing, sectionId: 10 }).w
      await stay.find('[data-test="printer-4"]').trigger('click')
      expect(stay.find('[data-test="inherited"]').exists()).toBe(true)
      expect(stay.find('[data-test="reroute-warning"]').exists()).toBe(false)
      // What it printed to before is its OWN list, not the old category's default: Ψησταριά -> Μπαρ is a move even
      // though sections 10 and 40 share a default.
      const across = mountDrawer({ item: existing, sectionId: 10 }).w
      await across.find('[data-test="section"]').setValue('40')
      await across.find('[data-test="printer-4"]').trigger('click')
      expect(across.find('[data-test="reroute-warning"]').text()).toBe('Με την αλλαγή κατηγορίας το προϊόν θα εκτυπώνεται στην προεπιλογή της «Ποτά»: Μπαρ.')
      // Picking its own printers again puts the item out of the warning's reach.
      await w.find('[data-test="printer-1"]').trigger('click')
      expect(w.find('[data-test="reroute-warning"]').exists()).toBe(false)
    })
  })
})
