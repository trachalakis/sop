import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PrinterChips from './PrinterChips.vue'

const printers = [{ id: 1, name: 'Κουζίνα' }, { id: 2, name: 'Μπαρ' }]

describe('PrinterChips', () => {
  it('shows "same as category" on when the list is empty and toggles printers', async () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, sameAs: true, categoryPrinterIds: [1], hint: 'h' } })
    const same = w.find('[data-test="same-as"]')
    expect(same.text()).toBe('Ίδιοι με την κατηγορία · Κουζίνα')
    expect(same.attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([[2]])
    await w.setProps({ modelValue: [2] })
    expect(same.attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="printer-2"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="printer-2"]').trigger('click')
    expect(w.emitted('update:modelValue')[1]).toEqual([[]])
    await w.find('[data-test="same-as"]').trigger('click')
    expect(w.emitted('update:modelValue')[2]).toEqual([[]])
    expect(w.find('.bo-field__hint').text()).toBe('h')
  })

  it('without sameAs shows no chip and "—" is never needed', () => {
    const w = mount(PrinterChips, { props: { modelValue: [1], printers, sameAs: false, categoryPrinterIds: [], hint: '' } })
    expect(w.find('[data-test="same-as"]').exists()).toBe(false)
    expect(w.findAll('.bo-chip')).toHaveLength(2)
  })

  it('names "—" when the category has no printers', () => {
    const w = mount(PrinterChips, { props: { modelValue: [], printers, sameAs: true, categoryPrinterIds: [], hint: '' } })
    expect(w.find('[data-test="same-as"]').text()).toBe('Ίδιοι με την κατηγορία · —')
  })
})
