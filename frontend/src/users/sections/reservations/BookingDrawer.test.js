import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import BookingDrawer from './BookingDrawer.vue'
import { payloadFixture } from './fixtures.js'

const p = payloadFixture()
const byId = (id) => p.reservations.find((r) => r.id === id)

let mounted
function open(props = {}) {
  const handlers = {
    onSave: vi.fn(() => Promise.resolve({ ok: true })),
    onStatus: vi.fn(() => Promise.resolve({ ok: true })),
    onTables: vi.fn(() => Promise.resolve({ ok: true })),
  }
  mounted = mount(BookingDrawer, { props: { reservation: byId(2), tables: p.tables, ...handlers, ...props }, attachTo: document.body })
  return { w: mounted, ...handlers }
}
afterEach(() => { mounted?.unmount(); mounted = undefined })

describe('BookingDrawer: an existing booking', () => {
  it('opens on the booking: name, day, time and head count', () => {
    const { w } = open()
    expect(w.find('h2').text()).toBe('Ανδρέου')
    expect(w.find('[data-testid="sub"]').text()).toContain('20:00')
    expect(w.find('[data-testid="sub"]').text()).toContain('4 + 2 παιδιά')
    expect(w.find('[data-testid="f-name"]').element.value).toBe('Ανδρέου')
    expect(w.find('[data-testid="f-requests"]').element.value).toBe('Δύο καρεκλάκια')
  })

  it('sets the status through its own call, and cancel is there while delete is not', async () => {
    const { w, onStatus } = open()
    expect(w.findAll('[role="radio"]').map((b) => b.text())).toEqual(['Εκκρεμεί', 'Έφτασε', 'Δεν ήρθε', 'Ακυρώθηκε'])
    expect(w.find('[data-testid="status-pending"]').attributes('aria-checked')).toBe('true')
    expect(w.find('[data-testid="status-cancelled"]').exists()).toBe(true)
    expect(w.find('[data-testid="delete"]').exists()).toBe(false)
    expect(w.text()).not.toMatch(/Διαγραφή|Delete/i)
    await w.find('[data-testid="status-cancelled"]').trigger('click')
    expect(onStatus).toHaveBeenCalledWith('cancelled')
  })

  it('edits the fields and saves them all with one call, the date and time as the Athens wall clock', async () => {
    const { w, onSave } = open()
    await w.find('[data-testid="f-name"]').setValue('Ανδρέου Κ.')
    await w.find('[data-testid="f-phone"]').setValue('697 111 2222')
    await w.find('[data-testid="adults-up"]').trigger('click')
    await w.find('[data-testid="minors-down"]').trigger('click')
    await w.find('[data-testid="f-time"]').setValue('20:30')
    await w.find('[data-testid="f-comments"]').setValue('Stammgast')
    await w.find('[data-testid="save"]').trigger('click')
    expect(onSave).toHaveBeenCalledWith({
      name: 'Ανδρέου Κ.', telephone: '697 111 2222', adults: 5, minors: 1,
      dateTime: '2026-11-05T20:30', customerRequests: 'Δύο καρεκλάκια', comments: 'Stammgast',
    })
  })

  it('offers 15-minute times past midnight and keeps an odd stored time as an option', () => {
    const { w } = open({ reservation: { ...byId(9) } })
    const values = w.findAll('[data-testid="f-time"] option').map((o) => o.element.value)
    expect(values).toContain('23:45')
    expect(values).toContain('01:45')
    expect(w.find('[data-testid="f-time"]').element.value).toBe('00:30')
    const odd = open({ reservation: { ...byId(1), dateTime: '2026-11-05T19:10:00+02:00' } })
    expect(odd.w.findAll('[data-testid="f-time"] option').map((o) => o.element.value)).toContain('19:10')
  })

  it('joins and releases tables immediately, naming the join', async () => {
    const { w, onTables } = open()
    expect(w.find('[data-testid="chip-4"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-testid="chip-5"]').trigger('click')
    expect(onTables).toHaveBeenLastCalledWith(['4', '5'])
    await w.find('[data-testid="chip-4"]').trigger('click')
    expect(onTables).toHaveBeenLastCalledWith([])
  })

  it('says "2 tables joined" for a joined booking and that none is chosen for an unassigned one', () => {
    expect(open({ reservation: byId(3) }).w.find('[data-testid="table-hint"]').text()).toBe('— 2 τραπέζια ενωμένα')
    expect(open({ reservation: byId(4) }).w.find('[data-testid="table-hint"]').text()).toContain('Χωρίς τραπέζι ακόμα')
  })

  it('shows the server\'s field errors', () => {
    const { w } = open({ errors: { name: 'Το όνομα είναι υποχρεωτικό' } })
    expect(w.find('[data-testid="err-name"]').text()).toBe('Το όνομα είναι υποχρεωτικό')
  })

  it('will not save a blank name', async () => {
    const { w, onSave } = open()
    await w.find('[data-testid="f-name"]').setValue('  ')
    expect(w.find('[data-testid="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-testid="save"]').trigger('click')
    expect(onSave).not.toHaveBeenCalled()
  })

  it('closes from the × and the Close button', async () => {
    const { w } = open()
    await w.find('[data-testid="close"]').trigger('click')
    await w.find('[data-testid="dismiss"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})

describe('BookingDrawer: a new booking', () => {
  const init = { dateTime: '2026-11-05T20:30', tables: ['6'] }

  it('is pending until the guests arrive, with no status control', () => {
    const { w } = open({ reservation: null, init })
    expect(w.find('h2').text()).toBe('Νέα κράτηση')
    expect(w.find('[role="radiogroup"]').exists()).toBe(false)
    expect(w.find('[data-testid="new-pending"]').text()).toContain('Εκκρεμεί')
    expect(w.find('[data-testid="f-time"]').element.value).toBe('20:30')
    expect(w.find('[data-testid="chip-6"]').attributes('aria-pressed')).toBe('true')
  })

  it('creates with the tables it was opened on (and any the user toggles), only when a name is given', async () => {
    const { w, onSave, onTables } = open({ reservation: null, init })
    expect(w.find('[data-testid="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-testid="f-name"]').setValue('Νέος')
    await w.find('[data-testid="chip-7"]').trigger('click')
    await w.find('[data-testid="save"]').trigger('click')
    expect(onTables).not.toHaveBeenCalled()
    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ name: 'Νέος', adults: 2, minors: 0, dateTime: '2026-11-05T20:30', tables: ['6', '7'] }))
    expect(w.find('[data-testid="delete"]').exists()).toBe(false)
  })
})
