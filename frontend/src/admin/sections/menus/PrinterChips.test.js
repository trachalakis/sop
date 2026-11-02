import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PrinterChips from './PrinterChips.vue'

const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]

describe('PrinterChips', () => {
  it('toggles the item\'s own printers', async () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: 'h' } })
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([[2]])
    await w.setProps({ modelValue: [2] })
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="printer-1"]').attributes('aria-pressed')).toBe('false')
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[1]).toEqual([[]])
    expect(w.find('.bo-field__hint').text()).toBe('h', 'the props still hold one printer, so the hint is what shows')
  })

  /**
   * Ruling 17 once forbade any claim of inheritance here, because nothing honoured it at print time. The composer
   * reads effectivePrinters now, so an item chips component given a category says what it inherits - from the
   * category's OWN default, never from a derived union - and says "nowhere" only when that default is empty too.
   */
  it('says what an item with no printers inherits, naming the category', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '', categoryName: 'Σαλάτες', inheritedIds: [2] } })
    expect(w.find('[data-test="inherited"]').text()).toBe('Κληρονομεί από την κατηγορία «Σαλάτες»: Μπαρ')
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.find('[data-test="opt-in"]').exists()).toBe(false)
  })

  it('says the item prints nowhere only when the category has no default, and links nowhere', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '', categoryName: 'Σαλάτες', inheritedIds: [] } })
    expect(w.find('[data-test="prints-nowhere"]').text()).toBe('Το προϊόν δεν εκτυπώνεται πουθενά: δεν έχει δικούς του εκτυπωτές και η κατηγορία «Σαλάτες» δεν έχει προεπιλογή.')
    expect(w.find('[data-test="inherited"]').exists()).toBe(false)
    expect(w.find('a').exists()).toBe(false)
  })

  it('offers the opt-in line only while the item has printers of its own', () => {
    const w = mount(PrinterChips, { props: { modelValue: [1], printers, hint: '', categoryName: 'Σαλάτες', inheritedIds: [2] } })
    expect(w.find('[data-test="opt-in"]').text()).toBe('Αν αδειάσετε τη λίστα, το προϊόν θα εκτυπώνεται όπως η κατηγορία «Σαλάτες»: Μπαρ.')
    expect(w.find('[data-test="inherited"]').exists()).toBe(false)
  })

  it('describes no inheritance without a category name', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '' } })
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.find('[data-test="inherited"]').exists()).toBe(false)
    expect(w.find('[data-test="opt-in"]').exists()).toBe(false)
  })

  it('shows no "nowhere" line once the item has a printer, and renders the hint', () => {
    const w = mount(PrinterChips, { props: { modelValue: [1], printers, hint: 'σφάλμα' } })
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.findAll('.bo-chip')).toHaveLength(2)
    expect(w.find('.bo-field__hint').text()).toBe('σφάλμα')
  })

  it('can drop the item-specific "nowhere" line, for the category default', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '', showNowhere: false, categoryName: 'Σαλάτες', inheritedIds: [] } })
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.text()).not.toContain('Το προϊόν δεν εκτυπώνεται πουθενά')
  })
})
