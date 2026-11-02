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
   * Ruling 17: an item with no printers of its own prints NOWHERE. The composer reads `menuItem.printers`, and the
   * only code honouring getEffectivePrinters() is a GraphQL field no client reads - so the old chip claiming
   * "Ίδιοι με την κατηγορία · Bar" was a falsehood, and this is the assertion that keeps it from coming back.
   */
  it('says the item prints nowhere, and claims no inheritance from the category', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '' } })
    const nowhere = w.find('[data-test="prints-nowhere"]')
    expect(nowhere.text()).toBe('Το προϊόν δεν εκτυπώνεται πουθενά. Οι εκτυπωτές της κατηγορίας ορίζονται στη σελίδα Εκτυπωτές')
    expect(nowhere.find('a[href="/admin/printers"]').exists()).toBe(true)
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.text()).not.toContain('Ίδιοι με την κατηγορία')
    expect(w.html()).not.toContain('categoryPrinterIds')
  })

  it('shows no "nowhere" line once the item has a printer, and renders the hint', () => {
    const w = mount(PrinterChips, { props: { modelValue: [1], printers, hint: 'σφάλμα' } })
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.findAll('.bo-chip')).toHaveLength(2)
    expect(w.find('.bo-field__hint').text()).toBe('σφάλμα')
  })

  it('can drop the item-specific "nowhere" line, for the category default', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, hint: '', showNowhere: false } })
    expect(w.find('[data-test="prints-nowhere"]').exists()).toBe(false)
    expect(w.text()).not.toContain('Το προϊόν δεν εκτυπώνεται πουθενά')
  })
})
