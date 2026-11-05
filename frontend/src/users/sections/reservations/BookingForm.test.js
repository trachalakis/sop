import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import BookingForm from './BookingForm.vue'
import { payloadFixture } from './fixtures.js'

const p = payloadFixture()
const byId = (id) => p.reservations.find((r) => r.id === id)
const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()

let mounted
function open(props = {}) {
  const handlers = {
    onSave: vi.fn(() => Promise.resolve({ ok: true })),
    onStatus: vi.fn(() => Promise.resolve({ ok: true })),
    onTables: vi.fn(() => Promise.resolve({ ok: true })),
  }
  mounted = mount(BookingForm, {
    props: { reservation: null, init: { dateTime: '2026-11-05T20:30', tables: [] }, tables: p.tables, reservations: p.reservations, ...handlers, ...props },
    attachTo: document.body,
  })
  return { w: mounted, ...handlers }
}
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
afterEach(() => { mounted?.unmount(); mounted = undefined })

describe('BookingForm: a new booking', () => {
  it('opens on the defaults it was given, with the status read-only as pending', () => {
    const { w } = open()
    expect(tid(w, 'form-title').text()).toBe('Νέα κράτηση')
    expect(tid(w, 'form-sub').text()).toBe('Πέμπτη 5 Νοεμβρίου')
    expect(tid(w, 'new-pending').text()).toContain('Εκκρεμεί')
    expect(tid(w, 'new-pending').text()).toContain('Μένει εκκρεμής μέχρι να έρθουν οι πελάτες.')
    expect(w.findAll('[role="radio"]')).toHaveLength(0)
    expect(tid(w, 'f-name').element.value).toBe('')
    expect(tid(w, 'adults').text()).toBe('2')
    expect(tid(w, 'minors').text()).toBe('0')
    expect(tid(w, 'f-date').element.value).toBe('2026-11-05')
    expect(tid(w, 'f-time').element.value).toBe('20:30')
    expect(tid(w, 'save').text()).toBe('Προσθήκη κράτησης')
  })

  it('will not save without a name: Save is disabled and the footer says why', async () => {
    const { w, onSave } = open()
    expect(tid(w, 'save').attributes('disabled')).toBeDefined()
    expect(tid(w, 'summary').text()).toBe('Προσθέστε όνομα για να αποθηκευτεί η κράτηση')
    await tid(w, 'save').trigger('click')
    expect(onSave).not.toHaveBeenCalled()
    await tid(w, 'f-name').setValue('   ')
    expect(tid(w, 'save').attributes('disabled')).toBeDefined()
    await tid(w, 'f-name').setValue('Νόβακ')
    expect(tid(w, 'save').attributes('disabled')).toBeUndefined()
    expect(plain(tid(w, 'summary').text())).toBe('2 άτομα · Πέμ 5 Νοε στις 20:30 · χωρίς τραπέζι ακόμα')
  })

  it('saves a new booking with the typed fields and the chosen tables in the body, telephone optional', async () => {
    const { w, onSave } = open()
    await tid(w, 'f-name').setValue('  Νόβακ ')
    await tid(w, 'adults-up').trigger('click')
    await tid(w, 'minors-up').trigger('click')
    await tid(w, 'f-time').setValue('21:15')
    await tid(w, 'chip-1').trigger('click')
    await tid(w, 'f-requests').setValue('Παιδική καρέκλα')
    await tid(w, 'f-comments').setValue('Τακτικός')
    await tid(w, 'save').trigger('click')
    expect(onSave).toHaveBeenCalledTimes(1)
    expect(onSave).toHaveBeenCalledWith({
      name: 'Νόβακ', telephone: '', adults: 3, minors: 1, dateTime: '2026-11-05T21:15',
      customerRequests: 'Παιδική καρέκλα', comments: 'Τακτικός', tables: ['1'],
    })
    // a new booking is always pending: there is no status in the body, and the form never offers one
    expect(onSave.mock.calls[0][0]).not.toHaveProperty('status')
  })

  it('sends a telephone when one is typed', async () => {
    const { w, onSave } = open()
    await tid(w, 'f-name').setValue('Νόβακ')
    await tid(w, 'f-phone').setValue(' +420 777 123 456 ')
    await tid(w, 'save').trigger('click')
    expect(onSave.mock.calls[0][0].telephone).toBe('+420 777 123 456')
  })

  it('moves the steppers within their limits', async () => {
    const { w } = open()
    for (let i = 0; i < 3; i++) await tid(w, 'adults-down').trigger('click')
    expect(tid(w, 'adults').text()).toBe('1')
    await tid(w, 'minors-down').trigger('click')
    expect(tid(w, 'minors').text()).toBe('0')
    for (let i = 0; i < 40; i++) await tid(w, 'adults-up').trigger('click')
    expect(tid(w, 'adults').text()).toBe('30')
    for (let i = 0; i < 40; i++) await tid(w, 'minors-up').trigger('click')
    expect(tid(w, 'minors').text()).toBe('20')
    expect(tid(w, 'adults-up').attributes('aria-label')).toBe('Περισσότεροι ενήλικες')
  })

  it('ignores an emptied date and offers 15-minute times through 01:45', async () => {
    const { w } = open()
    const times = w.findAll('[data-testid="f-time"] option').map((o) => o.element.value)
    expect(times[0]).toBe('11:00')
    expect(times).toContain('01:45')
    await tid(w, 'f-date').setValue('')
    expect(tid(w, 'f-date').element.value).toBe('2026-11-05')
    await tid(w, 'f-date').setValue('2026-11-07')
    expect(tid(w, 'form-sub').text()).toBe('Σάββατο 7 Νοεμβρίου')
  })

  it('toggles flat table chips (no areas), names a join, and a booking may have no table', async () => {
    const { w } = open()
    expect(w.findAll('[data-testid^="chip-"]')).toHaveLength(8)
    expect(w.text()).not.toMatch(/Indoor|Terrace|Beach/i)
    expect(tid(w, 'table-hint').text()).toBe('— κανένα ακόμα· θα φανεί στη γραμμή «Χωρίς τραπέζι ακόμα»')
    await tid(w, 'chip-4').trigger('click')
    expect(tid(w, 'chip-4').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'table-hint').text()).toBe('')
    await tid(w, 'chip-5').trigger('click')
    expect(tid(w, 'table-hint').text()).toBe('— 2 τραπέζια ενωμένα')
    await tid(w, 'chip-4').trigger('click')
    await tid(w, 'chip-5').trigger('click')
    expect(tid(w, 'chip-4').attributes('aria-pressed')).toBe('false')
    expect(tid(w, 'table-hint').text()).toContain('κανένα ακόμα')
    await tid(w, 'f-name').setValue('Χ')
    await tid(w, 'save').trigger('click')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('pre-selects a table it was opened on (a click on a free slot)', () => {
    const { w } = open({ init: { dateTime: '2026-11-05T19:30', tables: ['6'] } })
    expect(tid(w, 'chip-6').attributes('aria-pressed')).toBe('true')
  })

  it('shows the saved state after a create, with the design rows and Not given / No table yet', async () => {
    const { w, onSave } = open()
    await tid(w, 'f-name').setValue('Παπαδόπουλος')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(onSave).toHaveBeenCalledTimes(1)
    expect(tid(w, 'form').exists()).toBe(false)
    expect(tid(w, 'saved').exists()).toBe(true)
    expect(tid(w, 'saved-title').text()).toBe('Η κράτηση αποθηκεύτηκε')
    const rows = Object.fromEntries(w.findAll('[data-testid="saved-row"]').map((r) => [r.attributes('data-key'), plain(r.text())]))
    expect(rows.name).toContain('Παπαδόπουλος')
    expect(rows.telephone).toContain('Δεν δόθηκε')
    expect(rows.guests).toContain('2 ενήλικες')
    expect(rows.when).toContain('20:30')
    expect(rows.table).toContain('Χωρίς τραπέζι ακόμα')
    expect(rows.requests).toContain('Καμία')
    expect(rows.note).toContain('Καμία')
    expect(w.text()).toContain('Χωρίς τραπέζι ακόμα')
  })

  it('"add another" returns to a blank form on the same date and time; "back to the day" closes', async () => {
    const { w } = open()
    await tid(w, 'f-name').setValue('Α')
    await tid(w, 'adults-up').trigger('click')
    await tid(w, 'f-time').setValue('22:00')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    await tid(w, 'again').trigger('click')
    expect(tid(w, 'form').exists()).toBe(true)
    expect(tid(w, 'f-name').element.value).toBe('')
    expect(tid(w, 'adults').text()).toBe('2')
    expect(tid(w, 'f-time').element.value).toBe('22:00')
    await tid(w, 'f-name').setValue('Β')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    await tid(w, 'back-to-day').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('stays open on the form and shows the server\'s field error when a create is refused', async () => {
    const { w } = open({ onSave: vi.fn(() => Promise.resolve({ ok: false, error: { fields: { dateTime: 'Μη έγκυρη ώρα' } } })) })
    await tid(w, 'f-name').setValue('Α')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(tid(w, 'form').exists()).toBe(true)
    expect(tid(w, 'err-dateTime').text()).toBe('Μη έγκυρη ώρα')
    expect(tid(w, 'saved').exists()).toBe(false)
  })

  it('closes with the back arrow and with Discard, without saving', async () => {
    const { w, onSave } = open()
    await tid(w, 'back').trigger('click')
    await tid(w, 'dismiss').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
    expect(onSave).not.toHaveBeenCalled()
  })
})

describe('BookingForm: an existing booking', () => {
  it('prefills every field from the booking, shows its status as editable, and offers no delete', async () => {
    const { w, onStatus } = open({ reservation: byId(2) })
    expect(tid(w, 'form-title').text()).toBe('Ανδρέου')
    expect(tid(w, 'form-sub').text()).toContain('20:00')
    expect(tid(w, 'form-sub').text()).toContain('4 + 2 παιδιά')
    expect(tid(w, 'f-name').element.value).toBe('Ανδρέου')
    expect(tid(w, 'f-phone').element.value).toBe('694 000 0000')
    expect(tid(w, 'adults').text()).toBe('4')
    expect(tid(w, 'minors').text()).toBe('2')
    expect(tid(w, 'f-date').element.value).toBe('2026-11-05')
    expect(tid(w, 'f-time').element.value).toBe('20:00')
    expect(tid(w, 'f-requests').element.value).toBe('Δύο καρεκλάκια')
    expect(tid(w, 'chip-4').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'new-pending').exists()).toBe(false)
    expect(w.findAll('[role="radio"]').map((b) => b.text())).toEqual(['Εκκρεμεί', 'Έφτασε', 'Δεν ήρθε', 'Ακυρώθηκε'])
    expect(tid(w, 'status-pending').attributes('aria-checked')).toBe('true')
    expect(w.text()).not.toMatch(/Διαγραφή|Delete/i)
    expect(tid(w, 'save').text()).toBe('Αποθήκευση αλλαγών')
    await tid(w, 'status-cancelled').trigger('click')
    expect(onStatus).toHaveBeenCalledWith('cancelled')
  })

  it('shows a blank telephone as blank and a null request as empty', () => {
    const { w } = open({ reservation: { ...byId(4), telephone: null, customerRequests: null } })
    expect(tid(w, 'f-phone').element.value).toBe('')
    expect(tid(w, 'f-requests').element.value).toBe('')
  })

  it('updates the text fields with one call (no tables key), then closes', async () => {
    const { w, onSave, onTables } = open({ reservation: byId(2) })
    await tid(w, 'f-name').setValue('Ανδρέου Κ.')
    await tid(w, 'adults-up').trigger('click')
    await tid(w, 'minors-down').trigger('click')
    await tid(w, 'f-time').setValue('20:30')
    await tid(w, 'f-comments').setValue('Stammgast')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(onSave).toHaveBeenCalledWith({
      name: 'Ανδρέου Κ.', telephone: '694 000 0000', adults: 5, minors: 1,
      dateTime: '2026-11-05T20:30', customerRequests: 'Δύο καρεκλάκια', comments: 'Stammgast',
    })
    expect(onTables).not.toHaveBeenCalled()
    expect(w.emitted('close')).toHaveLength(1)
    expect(tid(w, 'saved').exists()).toBe(false)
  })

  it('applies a table change through the tables call only on Save, after the fields are saved', async () => {
    const order = []
    const onSave = vi.fn(() => { order.push('save'); return Promise.resolve({ ok: true }) })
    const onTables = vi.fn(() => { order.push('tables'); return Promise.resolve({ ok: true }) })
    const { w } = open({ reservation: byId(2), onSave, onTables })
    await tid(w, 'chip-5').trigger('click')
    await tid(w, 'chip-4').trigger('click')
    expect(onTables).not.toHaveBeenCalled()
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(onSave.mock.calls[0][0]).not.toHaveProperty('tables')
    expect(onTables).toHaveBeenCalledWith(['5'])
    expect(order).toEqual(['save', 'tables'])
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('does not write tables when the booking is refused, and stays open', async () => {
    const onTables = vi.fn(() => Promise.resolve({ ok: true }))
    const { w } = open({
      reservation: byId(2),
      onTables,
      onSave: vi.fn(() => Promise.resolve({ ok: false, error: { fields: { name: 'Απαιτείται όνομα' } } })),
    })
    await tid(w, 'chip-5').trigger('click')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(onTables).not.toHaveBeenCalled()
    expect(tid(w, 'err-name').text()).toBe('Απαιτείται όνομα')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('clears every table when the last chip is turned off', async () => {
    const { w, onTables } = open({ reservation: byId(2) })
    await tid(w, 'chip-4').trigger('click')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(onTables).toHaveBeenCalledWith([])
  })

  it('keeps an odd stored time as an option', () => {
    const { w } = open({ reservation: { ...byId(1), dateTime: '2026-11-05T19:10:00+02:00' } })
    expect(tid(w, 'f-time').element.value).toBe('19:10')
  })
})

describe('BookingForm: the soft overlap warning', () => {
  it('warns when the chosen table and time collide with another live booking, and Save still works', async () => {
    const { w, onSave } = open({ init: { dateTime: '2026-11-05T20:30', tables: ['4'] } })
    await tid(w, 'f-name').setValue('Νόβακ')
    const warn = tid(w, 'overlap-warning')
    expect(warn.exists()).toBe(true)
    expect(warn.attributes('role')).toBe('status')
    expect(plain(warn.text())).toContain('Επικάλυψη με άλλη κράτηση στο ίδιο τραπέζι')
    expect(plain(warn.text())).toContain('Ανδρέου')
    expect(plain(warn.text())).toContain('20:00–22:00')
    expect(plain(warn.text())).toContain('Κατσαρός')
    expect(plain(warn.text())).toContain('21:00–23:30')
    expect(plain(warn.text())).toContain('Δεν εμποδίζει την αποθήκευση')
    expect(tid(w, 'save').attributes('disabled')).toBeUndefined()
    await tid(w, 'save').trigger('click')
    expect(onSave).toHaveBeenCalledTimes(1)
    expect(onSave.mock.calls[0][0].tables).toEqual(['4'])
  })

  it('follows the draft: choosing a table or time that clears it withdraws the warning', async () => {
    const { w } = open({ init: { dateTime: '2026-11-05T20:30', tables: ['4'] } })
    expect(tid(w, 'overlap-warning').exists()).toBe(true)
    await tid(w, 'f-time').setValue('23:30') // 23:30–01:30: the last booking on 4/5 ends at 23:30, half-open
    expect(tid(w, 'overlap-warning').exists()).toBe(false)
    await tid(w, 'f-time').setValue('21:00')
    expect(tid(w, 'overlap-warning').exists()).toBe(true)
    await tid(w, 'chip-4').trigger('click')
    await tid(w, 'chip-1').trigger('click') // table 1 has only the 13:30 lunch
    expect(tid(w, 'overlap-warning').exists()).toBe(false)
    await tid(w, 'chip-5').trigger('click') // 5 is joined to 3's 4+5 booking
    expect(plain(tid(w, 'overlap-warning').text())).toContain('Κατσαρός')
    expect(plain(tid(w, 'overlap-warning').text())).not.toContain('Ανδρέου')
  })

  it('says nothing without a table, and ignores cancelled and no-show bookings', () => {
    expect(open().w.find('[data-testid="overlap-warning"]').exists()).toBe(false)
    // 7 is held by a cancelled booking at 20:30, 6 by a no-show at 18:30
    expect(open({ init: { dateTime: '2026-11-05T20:30', tables: ['7'] } }).w.find('[data-testid="overlap-warning"]').exists()).toBe(false)
    expect(open({ init: { dateTime: '2026-11-05T18:30', tables: ['6'] } }).w.find('[data-testid="overlap-warning"]').exists()).toBe(false)
  })

  it('does not clash an edited booking with itself, and counts its own duration', () => {
    // booking 3 (21:00, 150 min, tables 4+5) clashes with 2 on table 4, not with itself
    const { w } = open({ reservation: byId(3) })
    const text = plain(tid(w, 'overlap-warning').text())
    expect(text).toContain('Ανδρέου')
    expect(text).not.toContain('Κατσαρός')
    // booking 1 (19:00, 120 min, table 3) ends 21:00, booking 7 starts 21:30 on 3: no clash; its own 120 minutes are used
    expect(open({ reservation: byId(1) }).w.find('[data-testid="overlap-warning"]').exists()).toBe(false)
    expect(open({ reservation: byId(1), reservations: p.reservations.map((r) => (r.id === 7 ? { ...r, dateTime: '2026-11-05T20:59:00+02:00' } : r)) }).w.find('[data-testid="overlap-warning"]').exists()).toBe(true)
  })

  it('no longer counts the edited booking once it is cancelled', () => {
    const { w } = open({ reservation: { ...byId(3), status: 'cancelled' } })
    expect(w.find('[data-testid="overlap-warning"]').exists()).toBe(false)
  })

  it('uses 120 minutes for a new booking', () => {
    // 19:00 on table 3 for 120 min ends 21:00; the 21:30 booking on 3 is clear, but the 19:00 arrived booking is not
    const { w } = open({ init: { dateTime: '2026-11-05T19:30', tables: ['3'] } })
    const text = plain(tid(w, 'overlap-warning').text())
    expect(text).toContain('Παπαδάκης')
    expect(text).not.toContain('Λαμπέρ')
    // 21:30 start collides with 21:30; 21:00 start (to 23:00) collides with it too
    const later = open({ init: { dateTime: '2026-11-05T21:00', tables: ['3'] } })
    expect(plain(later.w.find('[data-testid="overlap-warning"]').text())).toContain('Λαμπέρ')
  })
})
