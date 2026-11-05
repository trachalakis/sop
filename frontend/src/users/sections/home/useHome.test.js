import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useHome } from './useHome.js'
import { offPayload, onPayload, stalePayload, startedAnswer, endedAnswer } from './fixtures.js'

let home
const make = (payload) => (home = useHome(payload))

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2031-06-01T09:00:00Z')) // a phone five years off: nothing here may read it
})
afterEach(() => {
  home?.stop()
  home = undefined
  vi.useRealTimers()
})

describe('useHome', () => {
  it('holds the payload as given and derives the card state from the shift', () => {
    expect(make(offPayload()).cardState.value).toBe('off')
    expect(make(onPayload()).cardState.value).toBe('on')
    expect(make(stalePayload()).cardState.value).toBe('stale')
    const h = make(onPayload())
    expect(h.minutesToday.value).toBe(187)
    expect(h.user.value.name).toBe('Μαρία Κ.')
  })

  it('toggle POSTs the Hours toggle, applies the answer, then re-reads /users-app/api/home', async () => {
    api.post.mockResolvedValue(startedAnswer())
    api.get.mockResolvedValue(onPayload({ minutesToday: 187, shift: { checkInAt: '2026-11-05T20:40:05+02:00', elapsedMinutes: 0, stale: false, rate: 12, earnedSoFar: 0 } }))
    const h = make(offPayload())
    const pending = h.toggle()
    expect(h.busy.value).toBe(true)
    await pending
    expect(api.post).toHaveBeenCalledWith('/users-app/api/hours/toggle', {})
    expect(api.get).toHaveBeenCalledWith('/users-app/api/home')
    expect(h.cardState.value).toBe('on')
    expect(h.toast.value).toEqual({ text: 'Η βάρδια ξεκίνησε στις 20:40', tone: 'ok' })
    expect(h.busy.value).toBe(false)
  })

  it("the re-read is what refreshes today's minutes (the toggle's own answer carries none)", async () => {
    api.post.mockResolvedValue(endedAnswer())
    api.get.mockResolvedValue(offPayload({ minutesToday: 190 }))
    const h = make(onPayload())
    await h.toggle()
    expect(h.minutesToday.value).toBe(190)
    expect(h.cardState.value).toBe('off')
    expect(h.toast.value.text).toContain('Η βάρδια αποθηκεύτηκε')
  })

  it('applies the answer even when the re-read fails', async () => {
    api.post.mockResolvedValue(endedAnswer())
    api.get.mockRejectedValue(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση. Δοκιμάστε ξανά.'))
    const h = make(onPayload())
    await h.toggle()
    expect(h.cardState.value).toBe('off')
    expect(h.minutesToday.value).toBe(187)
    expect(h.busy.value).toBe(false)
  })

  it('a 409 toasts the server sentence, applies nothing from the refusal, and re-reads', async () => {
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η βάρδιά σας άλλαξε την ώρα που πατήσατε. Δοκιμάστε ξανά.', { status: 'changed' }))
    api.get.mockResolvedValue(offPayload())
    const h = make(onPayload())
    await h.toggle()
    await nextTick()
    expect(h.toast.value).toEqual({ text: 'Η βάρδιά σας άλλαξε την ώρα που πατήσατε. Δοκιμάστε ξανά.', tone: 'error' })
    expect(api.get).toHaveBeenCalledWith('/users-app/api/home')
    expect(h.cardState.value).toBe('off') // the re-read, not the refusal
    expect(h.busy.value).toBe(false)
  })

  it('a refusal that is not a conflict toasts and does not re-read', async () => {
    api.post.mockRejectedValue(new ApiError(500, 'error', 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.'))
    const h = make(onPayload())
    await h.toggle()
    expect(h.toast.value.tone).toBe('error')
    expect(api.get).not.toHaveBeenCalled()
    expect(h.cardState.value).toBe('on')
  })

  it('refuses a second press while one is out, and any press on a stale shift', async () => {
    let finish
    api.post.mockReturnValue(new Promise((r) => { finish = r }))
    api.get.mockResolvedValue(offPayload())
    const h = make(onPayload())
    const first = h.toggle()
    await h.toggle()
    expect(api.post).toHaveBeenCalledTimes(1)
    finish(endedAnswer())
    await first

    api.post.mockClear()
    await make(stalePayload()).toggle()
    expect(api.post).not.toHaveBeenCalled()
  })

  it('an older read arriving after a newer answer is dropped', async () => {
    let slow
    api.get.mockReturnValueOnce(new Promise((r) => { slow = r }))
    const h = make(onPayload())
    const read = h.reload()
    api.post.mockResolvedValue(endedAnswer())
    api.get.mockResolvedValueOnce(offPayload({ minutesToday: 190 }))
    await h.toggle()
    slow(onPayload({ minutesToday: 1 }))
    await read
    expect(h.minutesToday.value).toBe(190)
    expect(h.cardState.value).toBe('off')
  })

  it('re-reads when the tab becomes visible again (a suspended page shows an old figure)', async () => {
    api.get.mockResolvedValue(offPayload({ minutesToday: 200 }))
    const h = make(offPayload())
    h.start()
    Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true })
    document.dispatchEvent(new Event('visibilitychange'))
    await nextTick()
    await nextTick()
    expect(api.get).toHaveBeenCalledWith('/users-app/api/home')
    expect(h.minutesToday.value).toBe(200)
  })
})
