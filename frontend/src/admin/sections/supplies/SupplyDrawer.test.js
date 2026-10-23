import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import SupplyDrawer from './SupplyDrawer.vue'

const groups = [{ id: 1, name: 'Ψάρια', position: 1 }, { id: 2, name: 'Λαχανικά', position: 2 }]
const suppliers = [
  { id: 1, name: 'Αλφα', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', preferredCount: 0, backupCount: 0, invoiceCount: 0 },
  { id: 2, name: 'Βήτα', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', preferredCount: 0, backupCount: 0, invoiceCount: 0 },
  { id: 3, name: 'Γάμμα', contactPerson: '', telephone: '', email: '', deliveryDays: [], note: '', preferredCount: 0, backupCount: 0, invoiceCount: 0 },
]
const units = [{ id: 'kg', label: 'Κιλό' }, { id: 'item', label: 'Τεμάχιο' }, { id: 'crate', label: 'Τελάρο' }]
const existing = {
  id: 7, name: 'Τσιπούρα', note: 'φρέσκια', groupId: 1, unit: 'kg', price: 12.5, vatRate: 13, baseUnit: 'g', baseQuantity: 1000, isActive: true,
  supplierId: 1, backupSupplierIds: [3], previousPrice: { price: 2, validFrom: '2026-01-01' },
}

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined) }
  const w = mount(SupplyDrawer, {
    props: { open: true, supply: null, groupId: 2, groups, suppliers, units, busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers, ...over }
}

describe('SupplyDrawer', () => {
  it('guides a new supply to a name, then saves the full body and closes', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('.bo-drawer__title').text()).toBe('Νέα προμήθεια')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Στην κατηγορία Λαχανικά')
    const save = w.find('[data-test="save"]')
    expect(save.text()).toBe('Προσθήκη προμήθειας')
    expect(save.attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε όνομα.')
    expect(w.find('[data-test="previous-price"]').exists()).toBe(false)
    expect(w.find('[data-test="delete"]').exists()).toBe(false)

    await w.find('[data-test="name"]').setValue('Ντομάτες')
    expect(w.find('.bo-drawer__title').text()).toBe('Ντομάτες')
    expect(save.attributes('disabled')).toBeUndefined()
    expect(w.find('[data-test="hint"]').text()).toBe('')

    await w.find('[data-test="pick-2"]').trigger('click')
    await w.find('[data-test="also-3"]').trigger('click')
    await w.find('[data-test="price"]').setValue('3,5')
    await w.find('[data-test="vat"]').setValue('13')
    await save.trigger('click')
    await flushPromises()

    expect(onSave).toHaveBeenCalledTimes(1)
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBeNull()
    expect(body).toEqual({ name: 'Ντομάτες', note: null, groupId: 2, unit: 'kg', price: 3.5, vatRate: 13, baseUnit: 'g', baseQuantity: 1000, isActive: true, supplierId: 2, backupSupplierIds: [3] })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('saves without a preferred supplier and without a VAT rate', async () => {
    const { w, onSave } = mountDrawer()
    await w.find('[data-test="name"]').setValue('Λεμόνια')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0]).toMatchObject({ supplierId: null, backupSupplierIds: [], vatRate: null, price: 0 })
  })

  it('offers only the fixed VAT rates, and labels the price with the unit', async () => {
    const { w } = mountDrawer()
    expect([...w.findAll('[data-test="vat"] option')].map((o) => o.text())).toEqual(['—', '0', '6', '13', '24'])
    expect(w.text()).toContain('Τελευταία τιμή (€ ανά κιλό)')
    await w.find('[data-test="unit"]').setValue('item')
    expect(w.text()).toContain('Τελευταία τιμή (€ ανά τεμάχιο)')
  })

  it('shows an existing supply with its previous price and saves with its id', async () => {
    const { w, onSave } = mountDrawer({ supply: existing })
    expect(w.find('.bo-drawer__title').text()).toBe('Τσιπούρα')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Ψάρια · Αλφα')
    expect(w.find('[data-test="save"]').text()).toBe('Αποθήκευση')
    expect(w.find('[data-test="previous-price"]').text()).toBe('Προηγούμενη €2,00 · έως 01/01/2026')
    expect(w.find('[data-test="price"]').element.value).toBe('12,5')
    expect(w.find('[data-test="vat"]').element.value).toBe('13')
    await w.find('[data-test="note"]').setValue('')
    await w.find('[data-test="active"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBe(7)
    expect(body).toEqual({ name: 'Τσιπούρα', note: null, groupId: 1, unit: 'kg', price: 12.5, vatRate: 13, baseUnit: 'g', baseQuantity: 1000, isActive: false, supplierId: 1, backupSupplierIds: [3] })
  })

  it('shows the pack size controls with a hint naming the base and the purchase unit', async () => {
    const { w } = mountDrawer({ supply: existing })
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('1000')
    expect(w.find('[data-test="base-unit"]').element.value).toBe('g')
    expect([...w.findAll('[data-test="base-unit"] option')].map((o) => o.text())).toEqual(['—', 'Γραμμάρια', 'Μιλιλίτρα', 'Τεμάχια'])
    expect(w.find('[data-test="base-hint"]').text()).toBe('Πόσα γραμμάρια έχει ένα κιλό — χρειάζεται για το κόστος στις συνταγές.')
    await w.find('[data-test="base-unit"]').setValue('ml')
    expect(w.find('[data-test="base-hint"]').text()).toContain('Πόσα μιλιλίτρα έχει ένα κιλό')
  })

  it('styles the pack size controls with bo- classes, not inline styles', () => {
    const { w } = mountDrawer({ supply: existing })
    expect(w.find('[data-test="base-quantity"]').attributes('style')).toBeUndefined()
    expect(w.find('[data-test="base-quantity"]').classes()).toContain('bo-pack-qty')
    expect(w.find('[data-test="base-unit"]').attributes('style')).toBeUndefined()
    expect(w.find('[data-test="base-unit"]').classes()).toContain('bo-pack-unit')
  })

  it('sends the pack size on save', async () => {
    const { w, onSave } = mountDrawer({ supply: existing })
    await w.find('[data-test="base-unit"]').setValue('pc')
    await w.find('[data-test="base-quantity"]').setValue('30')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0]).toMatchObject({ unit: 'kg', baseUnit: 'pc', baseQuantity: 30 })
  })

  it('clears the pack size when the purchase unit changes, and restores it when changed back', async () => {
    const { w, onSave } = mountDrawer({ supply: existing })
    await w.find('[data-test="unit"]').setValue('crate')
    expect(w.find('[data-test="base-unit"]').element.value).toBe('')
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('')
    expect(w.find('[data-test="base-hint"]').text()).toContain('έχει ένα τελάρο')
    await w.find('[data-test="unit"]').setValue('kg')
    expect(w.find('[data-test="base-unit"]').element.value).toBe('g')
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('1000')
    await w.find('[data-test="unit"]').setValue('crate')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0]).toMatchObject({ unit: 'crate', baseUnit: null, baseQuantity: null })
  })

  it('gives a new supply the default pack size of its purchase unit', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('[data-test="base-unit"]').element.value).toBe('g')
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('1000')
    await w.find('[data-test="unit"]').setValue('item')
    expect(w.find('[data-test="base-unit"]').element.value).toBe('pc')
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('1')
    await w.find('[data-test="unit"]').setValue('crate')
    expect(w.find('[data-test="base-unit"]').element.value).toBe('')
    expect(w.find('[data-test="base-quantity"]').element.value).toBe('')
    await w.find('[data-test="unit"]').setValue('kg')
    await w.find('[data-test="name"]').setValue('Ζάχαρη')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0]).toMatchObject({ unit: 'kg', baseUnit: 'g', baseQuantity: 1000 })
  })

  it('shows a pack size field error under its field', async () => {
    const onSave = vi.fn().mockRejectedValue({ message: 'x', fields: { baseQuantity: 'Το περιεχόμενο πρέπει να είναι θετικός αριθμός' } })
    const { w } = mountDrawer({ supply: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Το περιεχόμενο πρέπει να είναι θετικός αριθμός')
    expect(w.find('[data-test="error"]').exists()).toBe(false)
  })

  it('says "no supplier" in the kicker of a supply without one', () => {
    const { w } = mountDrawer({ supply: { ...existing, supplierId: null, backupSupplierIds: [] } })
    expect(w.find('.bo-drawer__kicker').text()).toBe('Ψάρια · χωρίς προμηθευτή')
  })

  it('shows a server field error under its field and stays open', async () => {
    const onSave = vi.fn().mockRejectedValue({ message: 'x', fields: { name: 'Υπάρχει ήδη' } })
    const { w } = mountDrawer({ supply: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη')
    expect(w.find('[data-test="name"]').element.closest('.bo-field').classList.contains('is-error')).toBe(true)
    expect(w.emitted('close')).toBeUndefined()
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
  })

  it('shows a supplier field error under the picker and an unmatched field error in the general line', async () => {
    const onSave = vi.fn().mockRejectedValue({ message: 'x', fields: { supplierId: 'Άγνωστος προμηθευτής', whatever: 'Κάτι άλλο' } })
    const { w } = mountDrawer({ supply: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="supplier-error"]').text()).toBe('Άγνωστος προμηθευτής')
    expect(w.find('[data-test="error"]').text()).toBe('Κάτι άλλο')
  })

  it('shows the message of a failure that has no fields', async () => {
    const onSave = vi.fn().mockRejectedValue(new Error('Δεν ήταν δυνατή η επικοινωνία'))
    const { w } = mountDrawer({ supply: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Δεν ήταν δυνατή η επικοινωνία')
  })

  it('deletes after a confirmation and closes', async () => {
    const { w, onDelete } = mountDrawer({ supply: existing })
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Τσιπούρα»;')
    await w.findAll('.bo-confirm__actions .bo-btn')[0].trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledWith(7)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('replaces the confirmation with the server message when the delete is refused', async () => {
    const onDelete = vi.fn().mockRejectedValue({ code: 'conflict', message: 'Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται' })
    const { w } = mountDrawer({ supply: existing, onDelete })
    await w.find('[data-test="delete"]').trigger('click')
    await w.findAll('.bo-confirm__actions .bo-btn')[0].trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-error"]').text()).toContain('Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται')
    expect(w.find('.bo-confirm[role="alertdialog"]').exists()).toBe(false)
    expect(w.emitted('close')).toBeUndefined()
    await w.find('[data-test="delete-error"] button').trigger('click')
    expect(w.find('[data-test="delete-error"]').exists()).toBe(false)
    expect(w.find('[data-test="delete"]').exists()).toBe(true)
  })

  it('re-initialises the draft each time it opens', async () => {
    const { w } = mountDrawer({ supply: existing })
    await w.find('[data-test="name"]').setValue('Αλλαγμένο')
    await w.setProps({ open: false })
    await w.setProps({ open: true })
    expect(w.find('[data-test="name"]').element.value).toBe('Τσιπούρα')
  })

  it('emits close from the footer button', async () => {
    const { w } = mountDrawer()
    await w.find('.bo-drawer__footer .bo-btn--outline').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })
})
