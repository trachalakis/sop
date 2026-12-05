import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import SupplierDrawer from './SupplierDrawer.vue'

const existing = {
  id: 4, name: 'Αλφα Ψαράδικο', contactPerson: 'Μανώλης', telephone: '2821000000', email: 'a@b.gr', deliveryDays: [1, 3], note: 'Πριν τις 10',
  preferredCount: 3, backupCount: 1, invoiceCount: 0,
}

function mountDrawer(over = {}) {
  const handlers = { onSave: vi.fn().mockResolvedValue({}), onDelete: vi.fn().mockResolvedValue(undefined) }
  const w = mount(SupplierDrawer, {
    props: { open: true, supplier: null, supplies: [], busy: false, ...handlers, ...over },
    attachTo: document.body,
  })
  return { w, ...handlers, ...over }
}

describe('SupplierDrawer', () => {
  it('guides a new supplier to a name, then saves and closes', async () => {
    const { w, onSave } = mountDrawer()
    expect(w.find('.bo-drawer__title').text()).toBe('Νέος προμηθευτής')
    expect(w.find('.bo-drawer__kicker').exists()).toBe(false)
    expect(w.find('[data-test="info"]').text()).toBe('Μόλις αποθηκευτεί, επιλέξτε τον σε κάθε προμήθεια που παραδίδει.')
    expect(w.find('[data-test="delete"]').exists()).toBe(false)
    const save = w.find('[data-test="save"]')
    expect(save.text()).toBe('Προσθήκη προμηθευτή')
    expect(save.attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="hint"]').text()).toBe('Δώστε όνομα.')

    await w.find('[data-test="company"]').setValue('  Γαία  ')
    expect(save.attributes('disabled')).toBeUndefined()
    await w.find('[data-test="day-5"]').trigger('click')
    await w.find('[data-test="day-1"]').trigger('click')
    await w.find('[data-test="contact"]').setValue('Νίκος')
    await w.find('[data-test="telephone"]').setValue('2310 1')
    await w.find('[data-test="email"]').setValue('g@g.gr')
    await save.trigger('click')
    await flushPromises()
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBeNull()
    expect(body).toEqual({ name: 'Γαία', contactPerson: 'Νίκος', telephone: '2310 1', email: 'g@g.gr', deliveryDays: [1, 5], note: null, isActive: true })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('defaults a new supplier to active and lets it be turned off before saving', async () => {
    const { w, onSave } = mountDrawer()
    const toggle = w.find('[data-test="active"]')
    expect(toggle.exists()).toBe(true)
    expect(toggle.attributes('aria-checked')).toBe('true')
    await w.find('[data-test="company"]').setValue('Γαία')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-checked')).toBe('false')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0].isActive).toBe(false)
  })

  it('reflects an inactive supplier and saves the flag it carries', async () => {
    const { w, onSave } = mountDrawer({ supplier: { ...existing, isActive: false } })
    expect(w.find('[data-test="active"]').attributes('aria-checked')).toBe('false')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0].isActive).toBe(false)
  })

  it('shows an existing supplier with its counts and saves with its id', async () => {
    const { w, onSave } = mountDrawer({ supplier: existing })
    expect(w.find('.bo-drawer__title').text()).toBe('Αλφα Ψαράδικο')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Προτιμώμενος για 3 προμήθειες · εφεδρικός για 1 προμήθεια')
    expect(w.find('[data-test="info"]').text()).toBe('Προτιμώμενος προμηθευτής για 3 προμήθειες. Αν διαγραφεί, μένουν χωρίς προμηθευτή.')
    expect(w.find('[data-test="save"]').text()).toBe('Αποθήκευση')
    expect(w.find('[data-test="company"]').element.value).toBe('Αλφα Ψαράδικο')
    await w.find('[data-test="day-3"]').trigger('click')
    await w.find('[data-test="note"]').setValue('')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    const [body, id] = onSave.mock.calls[0]
    expect(id).toBe(4)
    expect(body).toEqual({ name: 'Αλφα Ψαράδικο', contactPerson: 'Μανώλης', telephone: '2821000000', email: 'a@b.gr', deliveryDays: [1], note: null, isActive: true })
  })

  it('uses singular wording when a count is 1', async () => {
    const { w } = mountDrawer({ supplier: { ...existing, preferredCount: 1, backupCount: 1, invoiceCount: 1 } })
    expect(w.find('.bo-drawer__kicker').text()).toBe('Προτιμώμενος για 1 προμήθεια · εφεδρικός για 1 προμήθεια')
    expect(w.find('[data-test="info"]').text()).toBe('Προτιμώμενος προμηθευτής για 1 προμήθεια. Αν διαγραφεί, μένει χωρίς προμηθευτή. Έχει 1 τιμολόγιο — δεν διαγράφεται')
    await w.setProps({ supplier: { ...existing, preferredCount: 1, invoiceCount: 0 } })
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__hint').text()).toBe('1 προμήθεια θα μείνει χωρίς προτιμώμενο προμηθευτή.')
  })

  it('says so when the supplier is not preferred for anything', () => {
    const { w } = mountDrawer({ supplier: { ...existing, preferredCount: 0 } })
    expect(w.find('[data-test="info"]').text()).toBe('Δεν είναι ακόμη προτιμώμενος για καμία προμήθεια.')
  })

  it('shows email and name errors under their fields and stays open', async () => {
    const onSave = vi.fn().mockRejectedValue({ message: 'x', fields: { email: 'Μη έγκυρο email', name: 'Υπάρχει ήδη' } })
    const { w } = mountDrawer({ supplier: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    const hints = w.findAll('.bo-field.is-error .bo-field__hint').map((h) => h.text())
    expect(hints).toEqual(['Υπάρχει ήδη', 'Μη έγκυρο email'])
    expect(w.find('[data-test="email"]').element.closest('.bo-field').classList.contains('is-error')).toBe(true)
    expect(w.emitted('close')).toBeUndefined()
  })

  it('shows the message of a failure that has no fields', async () => {
    const onSave = vi.fn().mockRejectedValue(new Error('Δεν ήταν δυνατή η επικοινωνία'))
    const { w } = mountDrawer({ supplier: existing, onSave })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="error"]').text()).toBe('Δεν ήταν δυνατή η επικοινωνία')
  })

  it('warns how many supplies lose their preferred supplier when deleting, then deletes', async () => {
    const { w, onDelete } = mountDrawer({ supplier: existing })
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Αλφα Ψαράδικο»;')
    expect(w.find('.bo-confirm__hint').text()).toBe('3 προμήθειες θα μείνουν χωρίς προτιμώμενο προμηθευτή.')
    await w.findAll('.bo-confirm__actions .bo-btn')[0].trigger('click')
    await flushPromises()
    expect(onDelete).toHaveBeenCalledWith(4)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('has no warning in the delete confirmation when nothing depends on the supplier', async () => {
    const { w } = mountDrawer({ supplier: { ...existing, preferredCount: 0 } })
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__hint').exists()).toBe(false)
  })

  it('disables delete and explains why when the supplier has invoices', () => {
    const { w } = mountDrawer({ supplier: { ...existing, invoiceCount: 2 } })
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="info"]').text()).toContain('Έχει 2 τιμολόγια — δεν διαγράφεται')
  })

  it('shows the server message and an OK button when the delete is refused', async () => {
    const onDelete = vi.fn().mockRejectedValue({ code: 'conflict', message: 'Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται' })
    const { w } = mountDrawer({ supplier: existing, onDelete })
    await w.find('[data-test="delete"]').trigger('click')
    await w.findAll('.bo-confirm__actions .bo-btn')[0].trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-error"]').text()).toContain('Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται')
    expect(w.emitted('close')).toBeUndefined()
    await w.find('[data-test="delete-error"] button').trigger('click')
    expect(w.find('[data-test="delete-error"]').exists()).toBe(false)
  })

  it('re-initialises the draft each time it opens', async () => {
    const { w } = mountDrawer({ supplier: existing })
    await w.find('[data-test="company"]').setValue('Αλλαγμένο')
    await w.setProps({ open: false })
    await w.setProps({ open: true })
    expect(w.find('[data-test="company"]').element.value).toBe('Αλφα Ψαράδικο')
  })
})
