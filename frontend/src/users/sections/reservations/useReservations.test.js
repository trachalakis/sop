import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useReservations, POLL_MS } from './useReservations.js'
import { payloadFixture, payloadFor, isoAt } from './fixtures.js'

const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }
const make = (props = payloadFixture()) => useReservations(props)
const withAnswer = (payload, extra = {}) => ({ ...payload, result: 'ok', reservationId: 1, ...extra })

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset()
  window.history.replaceState(null, '', '/reservations-app/')
})
afterEach(() => vi.useRealTimers())

describe('useReservations: reads', () => {
  it('starts from the page payload and polls the same day every ~30 s, so the now line and arrivals move', async () => {
    const r = make()
    r.start()
    api.get.mockResolvedValue(payloadFixture({ serverNow: isoAt('2026-11-05', 19, 35) }))
    expect(r.serverNow.value).toBe(isoAt('2026-11-05', 19, 5))
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(api.get).toHaveBeenCalledWith('/reservations-app/api/data')
    expect(r.serverNow.value).toBe(isoAt('2026-11-05', 19, 35))
    r.stop()
  })

  it('stops polling when stopped', async () => {
    const r = make()
    r.start(); r.stop()
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('reads another day by ?date= and mirrors the day into the URL', async () => {
    const r = make()
    api.get.mockResolvedValue(payloadFor('2026-11-06'))
    await r.nextDay()
    expect(api.get).toHaveBeenCalledWith('/reservations-app/api/data?date=2026-11-06')
    expect(r.date.value).toBe('2026-11-06')
    expect(window.location.search).toBe('?date=2026-11-06')
    api.get.mockResolvedValue(payloadFor('2026-11-05'))
    await r.prevDay()
    expect(api.get).toHaveBeenLastCalledWith('/reservations-app/api/data?date=2026-11-05')
  })

  it('"today" asks without a date, so the server owns the trading day (and the poll follows its rollover)', async () => {
    const r = make(payloadFor('2026-11-06'))
    api.get.mockResolvedValue(payloadFixture())
    await r.goToday()
    expect(api.get).toHaveBeenCalledWith('/reservations-app/api/data')
    expect(window.location.search).toBe('')
    expect(r.date.value).toBe('2026-11-05')
  })

  it('re-reads on start when the page was opened on a ?date= the server did not render', async () => {
    window.history.replaceState(null, '', '/reservations-app/?date=2026-11-07')
    api.get.mockResolvedValue(payloadFor('2026-11-07'))
    const r = make()
    r.start()
    await vi.advanceTimersByTimeAsync(0)
    expect(api.get).toHaveBeenCalledWith('/reservations-app/api/data?date=2026-11-07')
    expect(r.date.value).toBe('2026-11-07')
    r.stop()
  })

  it('drops a slow poll that lands after a newer answer', async () => {
    const r = make()
    const slow = deferred()
    api.get.mockReturnValueOnce(slow.promise)
    const reading = r.reload()
    api.put.mockResolvedValue(withAnswer(payloadFixture({ serverNow: isoAt('2026-11-05', 19, 40) })))
    await r.setStatus(1, 'cancelled')
    slow.resolve(payloadFixture({ serverNow: isoAt('2026-11-05', 19, 6) }))
    await reading
    expect(r.serverNow.value).toBe(isoAt('2026-11-05', 19, 40))
  })

  it('keeps what is on screen when a poll fails', async () => {
    const r = make()
    api.get.mockRejectedValue(new ApiError(0, 'network', 'offline'))
    await r.reload()
    expect(r.reservations.value).toHaveLength(10)
  })
})

describe('useReservations: writes', () => {
  it('creates a booking with POST and applies the answer wholesale, following the booking to its day', async () => {
    const r = make()
    api.post.mockResolvedValue(withAnswer(payloadFor('2026-11-06', []), { reservationId: 77 }))
    const out = await r.create({ name: 'Νέος', adults: 2, dateTime: '2026-11-06T20:00', tables: ['3'] })
    expect(api.post).toHaveBeenCalledWith('/reservations-app/api/reservations', { name: 'Νέος', adults: 2, dateTime: '2026-11-06T20:00', tables: ['3'] })
    expect(out.ok).toBe(true)
    expect(out.answer.reservationId).toBe(77)
    expect(r.date.value).toBe('2026-11-06')
    expect(window.location.search).toBe('?date=2026-11-06')
  })

  it('edits fields with PUT /{id}', async () => {
    const r = make()
    api.put.mockResolvedValue(withAnswer(payloadFixture()))
    await r.update(2, { name: 'Αλλαγή' })
    expect(api.put).toHaveBeenCalledWith('/reservations-app/api/reservations/2', { name: 'Αλλαγή' })
  })

  it('sets status, tables and duration on their own endpoints', async () => {
    const r = make()
    api.put.mockResolvedValue(withAnswer(payloadFixture()))
    await r.setStatus(2, 'cancelled')
    expect(api.put).toHaveBeenLastCalledWith('/reservations-app/api/reservations/2/status', { status: 'cancelled' })
    await r.setTables(2, ['4', '5'])
    expect(api.put).toHaveBeenLastCalledWith('/reservations-app/api/reservations/2/tables', { tables: ['4', '5'] })
    await r.setDuration(2, 150)
    expect(api.put).toHaveBeenLastCalledWith('/reservations-app/api/reservations/2/duration', { durationMinutes: 150 })
  })

  it('applies the SERVER\'s clamp, not the client\'s hint, and says what the stay now is', async () => {
    const r = make()
    const clamped = payloadFixture()
    clamped.reservations.find((x) => x.id === 2).durationMinutes = 90
    api.put.mockResolvedValue(withAnswer(clamped))
    await r.setDuration(2, 75)
    expect(r.reservations.value.find((x) => x.id === 2).durationMinutes).toBe(90)
    expect(r.toast.value.text).toContain('1ω 30λ')
  })

  it('returns a refusal with its field errors and toasts, applying nothing', async () => {
    const r = make()
    api.post.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { name: 'Το όνομα είναι υποχρεωτικό' }))
    const out = await r.create({ name: '', adults: 2, dateTime: '2026-11-05T20:00' })
    expect(out.ok).toBe(false)
    expect(out.error.fields.name).toBe('Το όνομα είναι υποχρεωτικό')
    expect(r.toast.value.tone).toBe('error')
    expect(r.reservations.value).toHaveLength(10)
  })

  it('re-reads after a 404 or 409 refusal, since the screen was out of date', async () => {
    const r = make()
    api.put.mockRejectedValue(new ApiError(404, 'not_found', 'Η κράτηση δεν βρέθηκε'))
    api.get.mockResolvedValue(payloadFixture())
    await r.setStatus(999, 'arrived')
    expect(api.get).toHaveBeenCalled()
  })
})
