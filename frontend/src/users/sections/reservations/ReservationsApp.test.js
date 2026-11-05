import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})

import { api } from '../../lib/api.js'
import ReservationsApp from './ReservationsApp.vue'
import { WIDE_QUERY } from './useBreakpoint.js'
import { payloadFixture, payloadFor, reservationRow } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()

let width
let listeners
function installMatchMedia() {
  listeners = new Set()
  window.matchMedia = vi.fn((query) => {
    const min = Number(/min-width:\s*(\d+)px/.exec(query)?.[1])
    return {
      get matches() { return width >= min },
      media: query,
      addEventListener: (_, fn) => listeners.add(fn),
      removeEventListener: (_, fn) => listeners.delete(fn),
    }
  })
}
const viewport = (w) => { width = w; listeners.forEach((fn) => fn()) }

let restoreRect
let mounted
const open = (props = payloadFixture()) => (mounted = mount(ReservationsApp, { props, attachTo: document.body }))
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const block = (w, id) => w.find(`[data-testid="block"][data-id="${id}"]`)
const track = (w, table) => w.find(`[data-testid="track"][data-table="${table}"]`)

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset()
  window.history.replaceState(null, '', '/reservations-app/')
  width = 1280
  installMatchMedia()
  const original = Element.prototype.getBoundingClientRect
  Element.prototype.getBoundingClientRect = function () {
    return this.hasAttribute && this.hasAttribute('data-track')
      ? { left: 100, right: 820, width: 720, top: 0, bottom: 44, height: 44, x: 100, y: 0 }
      : original.call(this)
  }
  restoreRect = () => { Element.prototype.getBoundingClientRect = original }
})
afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  restoreRect()
  vi.useRealTimers()
  delete window.matchMedia
})

describe('ReservationsApp: the shell', () => {
  it('draws the timeline on a tablet / PC, with the day, today marker and a summary of the day', () => {
    const w = open()
    expect(WIDE_QUERY).toBe('(min-width: 900px)')
    expect(tid(w, 'timeline').exists()).toBe(true)
    expect(tid(w, 'day-list').exists()).toBe(false)
    expect(plain(tid(w, 'date-label').text())).toBe('Πέμπτη 5 Νοεμβρίου · σήμερα')
    // 9 live bookings (one is cancelled): guests 2+6+6+8+2+2+2+2+2 = 32... counted from the payload
    expect(plain(tid(w, 'summary').text())).toBe('9 κρατήσεις · 32 άτομα · 1 χωρίς τραπέζι')
  })

  it('draws the day as a list (R2) below 900px, not the timeline, and follows a resize', async () => {
    width = 390
    const w = open()
    expect(tid(w, 'day-list').exists()).toBe(true)
    expect(tid(w, 'timeline').exists()).toBe(false)
    expect(w.findAll('[data-testid="row"]')).toHaveLength(10)
    viewport(1280)
    await w.vm.$nextTick()
    expect(tid(w, 'timeline').exists()).toBe(true)
    expect(tid(w, 'day-list').exists()).toBe(false)
  })

  it('switches Lunch / Dinner / All-day, and the All-day axis runs to 02:00', async () => {
    const w = open()
    expect(tid(w, 'range-dinner').attributes('aria-selected')).toBe('true')
    expect(w.findAll('[data-testid="tick"]')).toHaveLength(12)
    expect(block(w, 10).exists()).toBe(false)
    await tid(w, 'range-lunch').trigger('click')
    expect(block(w, 10).exists()).toBe(true)
    expect(block(w, 1).exists()).toBe(false)
    await tid(w, 'range-all').trigger('click')
    expect(w.findAll('[data-testid="tick"]')).toHaveLength(28)
    expect(block(w, 9).exists()).toBe(true)
    expect(block(w, 10).exists()).toBe(true)
  })

  it('switches between Timeline and List', async () => {
    const w = open()
    await tid(w, 'view-list').trigger('click')
    expect(tid(w, 'timeline').exists()).toBe(false)
    const list = tid(w, 'list')
    expect(list.exists()).toBe(true)
    expect(list.findAll('[data-testid="list-row"]')).toHaveLength(10)
    expect(list.text()).toContain('Παπαδάκης')
    expect(list.text()).toContain('Χωρίς τραπέζι ακόμα')
    // the first row is the earliest booking of the day
    expect(list.findAll('[data-testid="list-row"]')[0].text()).toContain('Γεωργίου')
    await tid(w, 'range-all').exists()
    expect(tid(w, 'range-all').exists()).toBe(false)
    await tid(w, 'view-timeline').trigger('click')
    expect(tid(w, 'timeline').exists()).toBe(true)
  })

  it('never says payslip', () => {
    expect(open().text()).not.toMatch(/μισθοδοσ|payslip/i)
  })
})

describe('ReservationsApp: the drawer', () => {
  it('opens a booking when its block is clicked, and closes on the scrim', async () => {
    const w = open()
    await block(w, 2).trigger('click')
    expect(tid(w, 'drawer').exists()).toBe(true)
    expect(tid(w, 'drawer').find('h2').text()).toBe('Ανδρέου')
    expect(block(w, 2).classes()).toContain('rv-block--selected')
    await tid(w, 'scrim').trigger('click')
    expect(tid(w, 'drawer').exists()).toBe(false)
  })

  it('opens a create at that table and time when an empty slot is clicked', async () => {
    const w = open()
    await track(w, '6').trigger('click', { clientX: 400 }) // 20:30
    expect(tid(w, 'drawer').find('h2').text()).toBe('Νέα κράτηση')
    expect(tid(w, 'f-time').element.value).toBe('20:30')
    expect(tid(w, 'chip-6').attributes('aria-pressed')).toBe('true')
  })

  it('"+ Νέα κράτηση" opens a create at the next free half hour after the server\'s now (19:05 -> 19:30 + 30 = 20:00)', async () => {
    const w = open()
    await tid(w, 'new-reservation').trigger('click')
    expect(tid(w, 'f-time').element.value).toBe('20:00')
    expect(tid(w, 'chip-6').attributes('aria-pressed')).toBe('false')
  })

  it('saves a new booking with POST and closes on success', async () => {
    api.post.mockResolvedValue({ ...payloadFixture(), result: 'created', reservationId: 99 })
    const w = open()
    await track(w, '6').trigger('click', { clientX: 400 })
    await tid(w, 'f-name').setValue('Νέος')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/reservations-app/api/reservations', expect.objectContaining({ name: 'Νέος', dateTime: '2026-11-05T20:30', tables: ['6'] }))
    expect(tid(w, 'drawer').exists()).toBe(false)
  })

  it('keeps the drawer open and shows the field error when the server refuses', async () => {
    const { ApiError } = await import('../../lib/api.js')
    api.post.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { dateTime: 'Μη έγκυρη ημερομηνία ή ώρα' }))
    const w = open()
    await tid(w, 'new-reservation').trigger('click')
    await tid(w, 'f-name').setValue('Νέος')
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(tid(w, 'drawer').exists()).toBe(true)
    expect(tid(w, 'err-dateTime').text()).toBe('Μη έγκυρη ημερομηνία ή ώρα')
  })

  it('cancels a booking through the status call and reflects the answer on the grid', async () => {
    const answer = payloadFixture()
    answer.reservations.find((r) => r.id === 2).status = 'cancelled'
    api.put.mockResolvedValue({ ...answer, result: 'status', reservationId: 2 })
    const w = open()
    await block(w, 2).trigger('click')
    await tid(w, 'status-cancelled').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/reservations-app/api/reservations/2/status', { status: 'cancelled' })
    expect(block(w, 2).exists()).toBe(false)
    expect(tid(w, 'drawer').find('[data-testid="status-cancelled"]').attributes('aria-checked')).toBe('true')
  })

  it('closes the drawer when its booking is gone from the next payload', async () => {
    const w = open()
    await block(w, 2).trigger('click')
    api.get.mockResolvedValue(payloadFixture({ reservations: payloadFixture().reservations.filter((r) => r.id !== 2) }))
    await vi.advanceTimersByTimeAsync(30000)
    await flushPromises()
    expect(tid(w, 'drawer').exists()).toBe(false)
  })
})

describe('ReservationsApp: dragging a block\'s right edge', () => {
  it('drops with PUT …/{id}/duration, shows the server\'s clamped answer and toasts the new stay', async () => {
    const answer = payloadFixture()
    answer.reservations.find((r) => r.id === 1).durationMinutes = 165
    answer.reservations.find((r) => r.id === 1).endTime = '2026-11-05T21:45:00+02:00'
    api.put.mockResolvedValue({ ...answer, result: 'duration', reservationId: 1 })
    const w = open()
    await block(w, 1).find('[data-testid="grip"]').trigger('pointerdown', { clientX: 500 })
    window.dispatchEvent(new MouseEvent('pointermove', { clientX: 600, buttons: 1 }))
    window.dispatchEvent(new MouseEvent('pointerup', { clientX: 600 }))
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/reservations-app/api/reservations/1/duration', { durationMinutes: 165 })
    expect(plain(tid(w, 'toast').text())).toBe('Παπαδάκης · 19:00–21:45 · 2ω 45λ')
    expect(tid(w, 'drawer').exists()).toBe(false)
  })
})

describe('ReservationsApp: the day', () => {
  it('goes to the next day by ?date= and back to today without a date', async () => {
    api.get.mockResolvedValueOnce(payloadFor('2026-11-06', [reservationRow(1, 'Νόβακ', ['2026-11-06', 19, 30], 120, [], 'pending')]))
    const w = open()
    await tid(w, 'next-day').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/reservations-app/api/data?date=2026-11-06')
    expect(plain(tid(w, 'date-label').text())).toBe('Παρασκευή 6 Νοεμβρίου')
    expect(block(w, 1).exists()).toBe(true)
    api.get.mockResolvedValueOnce(payloadFixture())
    await tid(w, 'today').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/reservations-app/api/data')
    expect(plain(tid(w, 'date-label').text())).toContain('σήμερα')
  })

  it('polls: a later serverNow moves the now line and an arrival appears, with no browser clock involved', async () => {
    vi.setSystemTime(new Date('2031-01-01T00:00:00Z'))
    const w = open()
    expect(plain(tid(w, 'now-label').text())).toBe('19:05')
    const later = payloadFixture({ serverNow: '2026-11-05T19:40:00+02:00' })
    later.reservations.push(reservationRow(11, 'Νέα άφιξη', ['2026-11-05', 19, 30], 120, ['2'], 'arrived'))
    api.get.mockResolvedValue(later)
    await vi.advanceTimersByTimeAsync(30000)
    await flushPromises()
    expect(plain(tid(w, 'now-label').text())).toBe('19:40')
    expect(block(w, 11).exists()).toBe(true)
  })
})

describe('ReservationsApp: the phone (R2)', () => {
  const phoneRow = (w, id) => w.find(`[data-testid="row"][data-id="${id}"]`)

  it('keeps the day navigation and Σήμερα working on the phone', async () => {
    width = 390
    api.get.mockResolvedValueOnce(payloadFor('2026-11-06', [reservationRow(1, 'Νόβακ', ['2026-11-06', 19, 30], 120, [], 'pending')]))
    const w = open()
    await tid(w, 'next-day').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/reservations-app/api/data?date=2026-11-06')
    expect(w.findAll('[data-testid="row"]')).toHaveLength(1)
    expect(plain(tid(w, 'date-label').text())).toBe('Παρασκευή 6 Νοεμβρίου')
    api.get.mockResolvedValueOnce(payloadFixture())
    await tid(w, 'today').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/reservations-app/api/data')
    expect(w.findAll('[data-testid="row"]')).toHaveLength(10)
  })

  it('opens the action sheet on a tap, sets the status through the API and redraws from the answer', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 2).trigger('click')
    expect(tid(w, 'sheet-title').text()).toBe('Ανδρέου · 20:00')
    const answer = payloadFixture({ reservations: payloadFixture().reservations.map((r) => (r.id === 2 ? { ...r, status: 'arrived' } : r)) })
    api.put.mockResolvedValue({ ...answer, result: 'status', reservationId: 2 })
    await tid(w, 'act-arrived').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/reservations-app/api/reservations/2/status', { status: 'arrived' })
    expect(tid(w, 'sheet').exists()).toBe(false)
    expect(tid(phoneRow(w, 2), 'row-status').text()).toBe('Έφτασε')
    expect(plain(tid(w, 'toast').text())).toBe('Ανδρέου · Έφτασε')
  })

  it('assigns a table through the API from the sheet', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 4).trigger('click')
    await tid(w, 'act-tables').trigger('click')
    const answer = payloadFixture({ reservations: payloadFixture().reservations.map((r) => (r.id === 4 ? { ...r, tables: ['2'] } : r)) })
    api.put.mockResolvedValue({ ...answer, result: 'tables', reservationId: 4 })
    await tid(w, 'sheet-chip-2').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/reservations-app/api/reservations/4/tables', { tables: ['2'] })
    expect(tid(phoneRow(w, 4), 'row-table').text()).toBe('2')
    expect(tid(w, 'sheet-chip-2').attributes('aria-pressed')).toBe('true')
  })

  it('opens the R3 booking form from Edit, prefilled, and closes the sheet (no drawer on the phone)', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 2).trigger('click')
    await tid(w, 'act-edit').trigger('click')
    expect(tid(w, 'sheet').exists()).toBe(false)
    expect(tid(w, 'booking-form').exists()).toBe(true)
    expect(tid(w, 'drawer').exists()).toBe(false)
    expect(tid(w, 'f-name').element.value).toBe('Ανδρέου')
    expect(tid(w, 'status-pending').attributes('aria-checked')).toBe('true')
  })

  it('opens the form on a new booking from the + button (next half hour after the server now), and closes on Escape', async () => {
    width = 390
    const w = open()
    await tid(w, 'new-reservation').trigger('click')
    expect(tid(w, 'booking-form').exists()).toBe(true)
    expect(tid(w, 'drawer').exists()).toBe(false)
    expect(tid(w, 'new-pending').exists()).toBe(true)
    expect(tid(w, 'f-date').element.value).toBe('2026-11-05')
    expect(tid(w, 'f-time').element.value).toBe('20:00') // serverNow is 19:05: 30 minutes on is 19:35, rounded up to the half hour
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await w.vm.$nextTick()
    expect(tid(w, 'booking-form').exists()).toBe(false)
    await tid(w, 'new-reservation').trigger('click')
    await tid(w, 'dismiss').trigger('click')
    expect(tid(w, 'booking-form').exists()).toBe(false)
  })

  it('creates a booking from the form through the API: pending, with the typed fields, then shows the saved screen and the new row', async () => {
    width = 390
    const w = open()
    await tid(w, 'new-reservation').trigger('click')
    await tid(w, 'f-name').setValue('Νόβακ')
    await tid(w, 'adults-up').trigger('click')
    await tid(w, 'chip-2').trigger('click')
    const created = reservationRow(11, 'Νόβακ', ['2026-11-05', 20, 0], 120, ['2'], 'pending', { adults: 3, telephone: '' })
    api.post.mockResolvedValue({ ...payloadFixture({ reservations: [...payloadFixture().reservations, created] }), result: 'created', reservationId: 11 })
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/reservations-app/api/reservations', {
      name: 'Νόβακ', telephone: '', adults: 3, minors: 0, dateTime: '2026-11-05T20:00',
      customerRequests: '', comments: '', tables: ['2'],
    })
    expect(tid(w, 'saved-title').text()).toBe('Η κράτηση αποθηκεύτηκε')
    expect(w.findAll('[data-testid="row"]')).toHaveLength(11)
    await tid(w, 'back-to-day').trigger('click')
    expect(tid(w, 'booking-form').exists()).toBe(false)
  })

  it('edits a booking from the form: one PUT for the fields, then the tables, then closes with a toast', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 4).trigger('click')
    await tid(w, 'act-edit').trigger('click')
    await tid(w, 'f-name').setValue('Νικολάου Κ.')
    await tid(w, 'chip-2').trigger('click')
    const rows = (patch) => payloadFixture().reservations.map((r) => (r.id === 4 ? { ...r, ...patch } : r))
    api.put
      .mockResolvedValueOnce({ ...payloadFixture({ reservations: rows({ name: 'Νικολάου Κ.' }) }), result: 'updated', reservationId: 4 })
      .mockResolvedValueOnce({ ...payloadFixture({ reservations: rows({ name: 'Νικολάου Κ.', tables: ['2'] }) }), result: 'tables', reservationId: 4 })
    await tid(w, 'save').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenNthCalledWith(1, '/reservations-app/api/reservations/4', {
      name: 'Νικολάου Κ.', telephone: '694 000 0000', adults: 8, minors: 0, dateTime: '2026-11-05T21:00',
      customerRequests: 'Τούρτα στο τέλος', comments: '',
    })
    expect(api.put).toHaveBeenNthCalledWith(2, '/reservations-app/api/reservations/4/tables', { tables: ['2'] })
    expect(tid(w, 'booking-form').exists()).toBe(false)
    expect(tid(phoneRow(w, 4), 'row-table').text()).toBe('2')
    expect(plain(tid(w, 'toast').text())).toBe('Η κράτηση αποθηκεύτηκε')
  })

  it('keeps the tablet on the drawer for + New (the form is the phone editor)', async () => {
    const w = open()
    await tid(w, 'new-reservation').trigger('click')
    expect(tid(w, 'drawer').exists()).toBe(true)
    expect(tid(w, 'booking-form').exists()).toBe(false)
  })

  it('drops the form when its booking leaves the payload', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 2).trigger('click')
    await tid(w, 'act-edit').trigger('click')
    api.get.mockResolvedValue(payloadFixture({ reservations: payloadFixture().reservations.filter((r) => r.id !== 2) }))
    await vi.advanceTimersByTimeAsync(30000)
    await flushPromises()
    expect(tid(w, 'booking-form').exists()).toBe(false)
  })

  it('drops the sheet when its booking leaves the payload', async () => {
    width = 390
    const w = open()
    await phoneRow(w, 2).trigger('click')
    api.get.mockResolvedValue(payloadFixture({ reservations: payloadFixture().reservations.filter((r) => r.id !== 2) }))
    await vi.advanceTimersByTimeAsync(30000)
    await flushPromises()
    expect(tid(w, 'sheet').exists()).toBe(false)
  })
})
