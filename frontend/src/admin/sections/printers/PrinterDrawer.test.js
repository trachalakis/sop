import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

import PrinterDrawer from './PrinterDrawer.vue'
import el from '../../messages/el.js'

const copy = el.printers

const printer = (over = {}) => ({
  id: 7,
  name: 'Κουζίνα',
  role: 'kitchen',
  health: 'notSeen',
  lastSeenAt: '2026-10-30 21:14:02',
  lastStatus: null,
  lastError: null,
  isActive: true,
  printerType: 'server_direct_print',
  printerAddress: '10.0.0.21',
  routeNames: ['Σαλάτες', 'Ψητά', 'Ορεκτικά'],
  queued: { pending: 0, failed: 0, retryable: 0 },
  ...over,
})

function mountDrawer(over = {}, props = {}) {
  return mount(PrinterDrawer, {
    props: {
      printer: over === null ? null : printer(over),
      busy: false,
      onSave: vi.fn().mockResolvedValue({ ok: true }),
      onCreate: vi.fn().mockResolvedValue({ ok: true }),
      onRemove: vi.fn().mockResolvedValue({ ok: true }),
      ...props,
    },
    attachTo: document.body,
  })
}

describe('PrinterDrawer', () => {
  // P17 and P18 — decisions 7 and 8, and the 0.2 exclusions.
  it('holds exactly Name, role, active, connection and address, in that order', () => {
    const w = mountDrawer()

    expect(w.findAll('[data-field]').map((f) => f.attributes('data-field')))
      .toEqual(['name', 'role', 'active', 'type', 'address'])

    // The three things nothing in this system honours. A control that does not do what it says is worse than a
    // missing control, so none of them is here and none may come back.
    expect(w.text()).not.toMatch(/Χαρτί|58|80 mm|Μπιπ|βομβητή|Μοντέλο/)
  })

  it('offers the three roles and the two connection types', () => {
    const w = mountDrawer()
    expect(w.findAll('[data-field="role"] .bo-radio-card__title').map((r) => r.text()))
      .toEqual([copy.role.kitchen, copy.role.bar, copy.role.bill])
    expect(w.findAll('[data-field="type"] .bo-segmented__btn').map((b) => b.text()))
      .toEqual([copy.drawer.types.server_direct_print, copy.drawer.types.cloud_prnt])
  })

  it('opens on the printer it was given', () => {
    const w = mountDrawer({ role: 'bill', isActive: false, printerType: 'cloud_prnt', printerAddress: '' })
    expect(w.find('[data-test="name"]').element.value).toBe('Κουζίνα')
    expect(w.findAll('[data-field="role"] .bo-radio-card')[2].classes()).toContain('is-on')
    expect(w.find('[data-field="active"] .bo-toggle-row').attributes('aria-checked')).toBe('false')
    expect(w.findAll('[data-field="type"] .bo-segmented__btn')[1].attributes('aria-selected')).toBe('true')
    expect(w.find('[data-test="address"]').element.value).toBe('')
  })

  // P13's first half — decision 12. The warning is live, before the save: nothing here can reconfigure the device.
  it('warns that the device must be reconfigured when the name changes', async () => {
    const w = mountDrawer()
    expect(w.find('[data-test="rename-warning"]').exists()).toBe(false)

    await w.find('[data-test="name"]').setValue('Κουζίνα 2')
    expect(w.find('[data-test="rename-warning"]').text()).toBe(
      'Η συσκευή πρέπει να ρυθμιστεί ξανά: το SDP ID της πρέπει να γίνει «Κουζίνα 2», αλλιώς δεν θα τυπώσει τίποτα.'
    )

    // Back to the stored name: nothing to reconfigure, so nothing to warn about.
    await w.find('[data-test="name"]').setValue('Κουζίνα')
    expect(w.find('[data-test="rename-warning"]').exists()).toBe(false)
  })

  it('does not warn about a brand-new printer\'s name', async () => {
    const w = mountDrawer(null)
    await w.find('[data-test="name"]').setValue('Μπαρ')
    expect(w.find('[data-test="rename-warning"]').exists()).toBe(false)
  })

  // P20 and P19.
  it('saves only the fields it carries, and closes', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: true })
    const w = mountDrawer({}, { onSave })

    await w.find('[data-test="name"]').setValue('Ψητά')
    await w.findAll('[data-field="role"] .bo-radio-card')[1].trigger('click')
    await w.find('[data-field="active"] .bo-toggle-row').trigger('click')
    await w.findAll('[data-field="type"] .bo-segmented__btn')[1].trigger('click')
    await w.find('[data-test="address"]').setValue('printer.local')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(onSave).toHaveBeenCalledWith(7, {
      name: 'Ψητά',
      role: 'bar',
      isActive: false,
      printerType: 'cloud_prnt',
      printerAddress: 'printer.local',
    })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('creates a printer with the drawer\'s own defaults', async () => {
    const onCreate = vi.fn().mockResolvedValue({ ok: true })
    const w = mountDrawer(null, { onCreate })

    expect(w.find('[data-test="save"]').text()).toBe(copy.drawer.create)
    expect(w.find('[data-test="remove"]').exists()).toBe(false)

    await w.find('[data-test="name"]').setValue('Μπαρ')
    await w.find('[data-test="address"]').setValue('10.0.0.30')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(onCreate).toHaveBeenCalledWith({
      name: 'Μπαρ',
      role: 'kitchen',
      isActive: true,
      printerType: 'server_direct_print',
      printerAddress: '10.0.0.30',
    })
  })

  // P19 — a refusal the drawer can render does not toast, it marks the field.
  it('marks the field a 422 names and stays open', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: false, fields: { printerAddress: 'Δώστε τη διεύθυνση του εκτυπωτή' } })
    const w = mountDrawer({}, { onSave })

    await w.find('[data-test="address"]').setValue('')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(w.find('[data-field="address"] .bo-field').classes()).toContain('is-error')
    expect(w.find('[data-field="address"] .bo-field__hint').text()).toBe('Δώστε τη διεύθυνση του εκτυπωτή')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('marks the name on a taken name', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: false, fields: { name: 'Υπάρχει ήδη εκτυπωτής με αυτό το όνομα' } })
    const w = mountDrawer({}, { onSave })

    await w.find('[data-test="name"]').setValue('Μπαρ')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(w.find('[data-field="name"] .bo-field__hint').text()).toBe('Υπάρχει ήδη εκτυπωτής με αυτό το όνομα')
  })

  it('shows a refusal that names no field at the foot of the drawer', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: false, message: 'Κάτι πήγε στραβά' })
    const w = mountDrawer({}, { onSave })
    await w.find('[data-test="name"]').setValue('Μπαρ')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="refusal"]').text()).toBe('Κάτι πήγε στραβά')
  })

  // P14 — ruling 28 and decision 11.
  it('says how many categories print here before removing the printer', async () => {
    const w = mountDrawer()
    await w.find('[data-test="remove"]').trigger('click')

    const hint = w.find('[data-test="confirm-remove"]').text()
    expect(hint).toContain('Αφαίρεση «Κουζίνα»;')
    expect(hint).toContain('3 κατηγορίες τυπώνουν εδώ· όποια έχει μόνο αυτόν τον εκτυπωτή δεν θα τυπώνεται πουθενά μέχρι να τη δρομολογήσετε αλλού.')
    // No invented count of sole-printer categories, and never the design's fallback printer.
    expect(hint).not.toMatch(/εφεδρικ|fall back|θα περάσουν σε/i)
  })

  it('counts one category in the singular', async () => {
    const w = mountDrawer({ routeNames: ['Σαλάτες'] })
    await w.find('[data-test="remove"]').trigger('click')
    expect(w.find('[data-test="confirm-remove"]').text()).toContain(copy.drawer.confirm.routes.one)
  })

  /**
   * `routeNames` of a `bill` printer is the serializer's fixed bill line, not a list of categories
   * (`PrinterSerializer::BILL_ROUTE_LABEL`), so counting it would tell the owner that one category loses its printer
   * when none does. The routing matrix excludes a bill printer for the same reason.
   */
  it('counts no categories for a bill printer, whose routes line is not a category', async () => {
    const w = mountDrawer({ role: 'bill', routeNames: ['Λογαριασμοί, αποδείξεις, παραστατικά'] })
    await w.find('[data-test="remove"]').trigger('click')
    const hint = w.find('[data-test="confirm-remove"]').text()
    expect(hint).toContain(copy.drawer.confirm.none)
    expect(hint).not.toContain('Λογαριασμοί')
  })

  it('says nothing prints here when nothing does', async () => {
    const w = mountDrawer({ routeNames: [] })
    await w.find('[data-test="remove"]').trigger('click')
    expect(w.find('[data-test="confirm-remove"]').text()).toContain(copy.drawer.confirm.none)
  })

  it('removes the printer once confirmed', async () => {
    const onRemove = vi.fn().mockResolvedValue({ ok: true })
    const w = mountDrawer({}, { onRemove })

    await w.find('[data-test="remove"]').trigger('click')
    await w.find('[data-test="confirm-remove"] .bo-btn--danger').trigger('click')
    await flushPromises()

    expect(onRemove).toHaveBeenCalledWith(7)
    expect(w.emitted('close')).toHaveLength(1)
  })

  // P15 — decision 13.
  it('refuses to delete and shows the queue counts on a 409', async () => {
    const onRemove = vi.fn().mockResolvedValue({
      ok: false,
      status: 409,
      message: 'Ο εκτυπωτής έχει 3 εκκρεμείς και 24 αποτυχημένες εκτυπώσεις',
      fields: { pending: '3', failed: '24' },
    })
    const w = mountDrawer({}, { onRemove })

    await w.find('[data-test="remove"]').trigger('click')
    await w.find('[data-test="confirm-remove"] .bo-btn--danger').trigger('click')
    await flushPromises()

    const blocked = w.find('[data-test="delete-blocked"]')
    expect(blocked.text()).toContain('Ο εκτυπωτής έχει 3 εκκρεμείς και 24 αποτυχημένες εκτυπώσεις')
    // The two numbers out of `fields`, which is the only slot the error body has for them.
    expect(blocked.find('[data-test="blocked-counts"]').text()).toBe('3 εκκρεμείς εκτυπώσεις στην ουρά · 24 αποτυχημένες εκτυπώσεις')
    // And where to go and clear them.
    expect(blocked.find('a').attributes('href')).toBe('/admin/print-jobs')
    expect(w.emitted('close')).toBeUndefined()
  })
})
