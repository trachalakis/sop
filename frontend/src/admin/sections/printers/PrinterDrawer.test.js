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
  isUtilityPrinter: false,
  printerType: 'server_direct_print',
  printerAddress: '10.0.0.21',
  routeNames: ['Σαλάτες', 'Ψητά', 'Ορεκτικά'],
  // The serializer's own count of routed categories, which is NOT `routeNames.length` for a bill printer.
  routeCount: 3,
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
  it('holds exactly Name, role, active, shopping lists, connection and address, in that order', () => {
    const w = mountDrawer()

    expect(w.findAll('[data-field]').map((f) => f.attributes('data-field')))
      .toEqual(['name', 'role', 'active', 'utility', 'type', 'address'])

    // The three things nothing in this system honours. A control that does not do what it says is worse than a
    // missing control, so none of them is here and none may come back.
    expect(w.text()).not.toMatch(/Χαρτί|58|80 mm|Μπιπ|βομβητή|Μοντέλο/)
  })

  /**
   * **The mutant this kills.** Replacing the drawer's role note with the other sentence left all 1450 front-end
   * tests green: nothing pinned the drawer's note at all, only the card's.
   *
   * It matters because `bill` is not a label. Selecting it writes `is_receipt_printer`
   * (`PrinterInput::applyRole()`), and `public/assets/js/receipt-canvas.js` branches on that flag at `:106`, `:119`
   * and `:165` for which order entries print, whether prices print and whether a total prints. So the drawer was
   * saying "the role changes only how this page groups printers" at the exact moment the owner selected the one role
   * that changes what comes out of the device.
   *
   * Keyed on the SELECTION, not on the printer that was opened: the radio is here, and the note has to follow it.
   */
  it('tells the truth about the role the owner has selected, not the one the printer arrived with', async () => {
    const w = mountDrawer({ role: 'kitchen' })
    const note = () => w.find('[data-field="role"] [data-test="role-note"]').text()

    expect(note()).toBe(copy.role.note)

    // bar — still a label, still the grouping sentence.
    await w.findAll('[data-field="role"] .bo-radio-card')[1].trigger('click')
    expect(note()).toBe(copy.role.note)

    // bill — the one role a boolean genuinely backs, before the save rather than after it.
    await w.findAll('[data-field="role"] .bo-radio-card')[2].trigger('click')
    expect(note()).toBe(copy.role.billNote)
    expect(note()).not.toBe(copy.role.note)

    // And back: the note is not a one-way latch.
    await w.findAll('[data-field="role"] .bo-radio-card')[0].trigger('click')
    expect(note()).toBe(copy.role.note)
  })

  it('opens a bill printer on the bill sentence without a click', () => {
    expect(mountDrawer({ role: 'bill' }).find('[data-field="role"] [data-test="role-note"]').text()).toBe(copy.role.billNote)
  })

  /**
   * `is_utility_printer` is the shopping list's printer — `ShoppingListsApp\UpdateShoppingList` and `Admin\Predict`
   * both filter on it — and `update_printer.twig` was its only editor until this sub-project retired that form. §1.1
   * promised the booleans "remain editable only where they are today", and "today" was a form that is now gone, so
   * without this control the column would be unwritable from anywhere.
   *
   * It is kept distinct from `role`: the role never writes it (`PrinterInput::applyRole()`), which is the decision
   * §0.4 settled, so the drawer must not present the two as one choice either.
   */
  it('edits the shopping list\'s printer, as its own control and never as a role', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: true })
    const w = mountDrawer({ isUtilityPrinter: false }, { onSave })

    // Its own row, with its own words, outside the role fieldset.
    expect(w.find('[data-field="utility"]').text()).toContain(copy.drawer.utility)
    expect(w.find('[data-field="role"]').text()).not.toContain(copy.drawer.utility)

    await w.find('[data-field="utility"] .bo-toggle-row').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(onSave.mock.calls[0][1].isUtilityPrinter).toBe(true)
    // Changing the role sends the flag it was given, never one derived from the role.
    expect(onSave.mock.calls[0][1].role).toBe('kitchen')
  })

  it('sends the stored flag unchanged when only the role moves', async () => {
    const onSave = vi.fn().mockResolvedValue({ ok: true })
    const w = mountDrawer({ isUtilityPrinter: true }, { onSave })

    await w.findAll('[data-field="role"] .bo-radio-card')[2].trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()

    expect(onSave.mock.calls[0][1]).toMatchObject({ role: 'bill', isUtilityPrinter: true })
  })

  /**
   * What parking a printer actually stops, and the one thing it does not.
   *
   * **Three** readers filter `isActive`, not one: the GraphQL `printers` query the waiter apps read, the shopping
   * list (`UpdateShoppingList.php:27`) and the predictions (`Predict.php:55`). The first version of this hint said
   * an inactive printer "accepts no new prints", which was false of the test page; naming only order tickets fixed
   * that and under-claimed the other two — and it contradicted the Λίστες αγορών row three lines below, which
   * promised those lists print here whatever the toggle above says. A parked utility printer made both sentences
   * wrong at once.
   *
   * Asserted as literal substrings rather than against the catalogue, which is the only way copy can be pinned:
   * comparing a message to itself passes whatever it says.
   */
  it('says everything parking a printer stops, and keeps the lists row from contradicting it', () => {
    const w = mountDrawer({ isActive: true, isUtilityPrinter: true })
    const active = w.find('[data-field="active"]').text()

    expect(active).toMatch(/δελτία παραγγελιών/)
    expect(active).toMatch(/λίστες αγορών/)
    expect(active).toMatch(/προβλέψεις/)
    // The exception, which has to be named: `Actions\Sdp` never checks `is_active`, so the always-enabled Print
    // test page button on this printer's card queues a job the device will collect and print.
    expect(active).toMatch(/σελίδα δοκιμής/)
    // And it no longer claims nothing is sent at all, which was false of exactly that page.
    expect(active).not.toMatch(/δεν δέχεται νέες εκτυπώσεις/)

    // The row below is conditional on the toggle above, so the two cannot both be read as true of a parked one.
    expect(w.find('[data-field="utility"]').text()).toMatch(/όσο είναι ενεργός/)
  })

  it('offers the three roles and the two connection types', () => {
    const w = mountDrawer()
    expect(w.findAll('[data-field="role"] .bo-radio-card__title').map((r) => r.text()))
      .toEqual([copy.role.kitchen, copy.role.bar, copy.role.bill])
    expect(w.findAll('[data-field="type"] .bo-segmented__btn').map((b) => b.text()))
      .toEqual([copy.drawer.types.server_direct_print, copy.drawer.types.cloud_prnt])
  })

  it('opens on the printer it was given', () => {
    const w = mountDrawer({ role: 'bill', isActive: false, isUtilityPrinter: true, printerType: 'cloud_prnt', printerAddress: '' })
    expect(w.find('[data-test="name"]').element.value).toBe('Κουζίνα')
    expect(w.findAll('[data-field="role"] .bo-radio-card')[2].classes()).toContain('is-on')
    expect(w.find('[data-field="active"] .bo-toggle-row').attributes('aria-checked')).toBe('false')
    expect(w.find('[data-field="utility"] .bo-toggle-row').attributes('aria-checked')).toBe('true')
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
      isUtilityPrinter: false,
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
      isUtilityPrinter: false,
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
    const w = mountDrawer({ routeNames: ['Σαλάτες'], routeCount: 1 })
    await w.find('[data-test="remove"]').trigger('click')
    expect(w.find('[data-test="confirm-remove"]').text()).toContain(copy.drawer.confirm.routes.one)
  })

  /**
   * The honest number for a `bill` printer too.
   *
   * Its `routeNames` is the serializer's fixed bill line (`PrinterSerializer::BILL_ROUTE_LABEL`) and not a list of
   * categories, so counting that list over-claims — but reading `0` for every bill printer UNDER-claims, and said
   * "no category prints here" about the live `Receipts` printer, which routes one and whose DELETE then cleared it
   * and answered `clearedRoutes: 1`. The count comes from the payload's `routeCount`, which counts the real rows
   * whatever the role, so neither direction of the lie is reachable.
   */
  it('counts a bill printer\'s real categories, not its fixed bill line', async () => {
    const w = mountDrawer({ role: 'bill', routeNames: ['Λογαριασμοί, αποδείξεις, παραστατικά'], routeCount: 1 })
    await w.find('[data-test="remove"]').trigger('click')
    const hint = w.find('[data-test="confirm-remove"]').text()
    expect(hint).toContain(copy.drawer.confirm.routes.one)
    expect(hint).not.toContain(copy.drawer.confirm.none)
    // And never the bill line itself, which is copy rather than a category.
    expect(hint).not.toContain('Λογαριασμοί')
  })

  it('says nothing prints here when nothing does, bill printer or not', async () => {
    const w = mountDrawer({ routeNames: [], routeCount: 0 })
    await w.find('[data-test="remove"]').trigger('click')
    expect(w.find('[data-test="confirm-remove"]').text()).toContain(copy.drawer.confirm.none)

    const bill = mountDrawer({ role: 'bill', routeNames: ['Λογαριασμοί, αποδείξεις, παραστατικά'], routeCount: 0 })
    await bill.find('[data-test="remove"]').trigger('click')
    expect(bill.find('[data-test="confirm-remove"]').text()).toContain(copy.drawer.confirm.none)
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
