import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useHours } from './useHours.js'
import { offPayload, onPayload, stalePayload, noRatePayload, span } from './fixtures.js'

let hours
const make = (payload) => (hours = useHours(payload))

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  window.history.replaceState(null, '', '/users-app/hours')
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2031-06-01T09:00:00Z')) // a phone five years off: nothing here may read it
})
afterEach(() => {
  hours?.stop()
  hours = undefined
  vi.useRealTimers()
})

describe('useHours: the open shift', () => {
  it('measures elapsed from serverNow and advances it by monotonic time since the payload arrived', async () => {
    const h = make(onPayload())
    h.start()
    expect(h.elapsedSeconds.value).toBe(130 * 60 + 5)
    vi.advanceTimersByTime(3000)
    expect(h.elapsedSeconds.value).toBe(130 * 60 + 8)
    vi.setSystemTime(new Date('1999-01-01T00:00:00Z')) // the phone's clock jumps: elapsed does not
    vi.advanceTimersByTime(1000)
    expect(h.elapsedSeconds.value).toBe(130 * 60 + 9)
  })

  it('grows earned at the slope the payload implies, not at rateNow', () => {
    // 19.50 over 130 min is 0.15/min (the shift's own €9/h); rateNow says €12/h (0.20/min).
    const h = make(onPayload())
    h.start()
    expect(h.earned.value).toBeCloseTo(19.5 + 0.15 * (5 / 60), 6)
    vi.advanceTimersByTime(60 * 60 * 1000)
    expect(h.earned.value).toBeCloseTo(19.5 + 0.15 * (3605 / 60), 6) // 60 more minutes on the shift's own €9/h
  })

  it('on a shift under a minute old reads the slope off rateNow, the one figure it has', () => {
    const h = make(onPayload({
      me: { name: 'Μαρία', rateNow: 12, hasRate: true },
      openShift: { checkInAt: '2026-11-03T20:39:50+02:00', elapsedMinutes: 0, earnedSoFar: 0, stale: false },
    }))
    h.start()
    expect(h.earned.value).toBeCloseTo(0.2 * (15 / 60), 6)
    vi.advanceTimersByTime(120 * 1000)
    expect(h.earned.value).toBeCloseTo(0.2 * (135 / 60), 6)
  })

  it('hides earned when earnedSoFar is ABSENT (stale) — it is not zero — and when it is stale at all', () => {
    expect(make(stalePayload()).earned.value).toBeNull()
    // a payload that wrongly carried the figure with stale: true still shows none
    expect(make(stalePayload({ openShift: { ...stalePayload().openShift, earnedSoFar: 31.5 } })).earned.value).toBeNull()
    // and no open shift at all
    expect(make(offPayload()).earned.value).toBeNull()
  })

  it('has no money to show for a shift worth nothing because no rate was ever set', () => {
    expect(make(noRatePayload()).earned.value).toBeNull()
    // a user WITH a rate whose shift just began is worth €0,00, and that is shown
    const h = make(onPayload({ openShift: { checkInAt: '2026-11-03T20:40:00+02:00', elapsedMinutes: 0, earnedSoFar: 0, stale: false } }))
    expect(h.earned.value).toBeCloseTo(0.2 * (5 / 60), 6)
  })

  it('names the card state', () => {
    expect(make(offPayload()).cardState.value).toBe('off')
    expect(make(onPayload()).cardState.value).toBe('on')
    expect(make(stalePayload()).cardState.value).toBe('stale')
    expect(make(noRatePayload()).cardState.value).toBe('on')
  })
})

describe('useHours: the last shift and the year line', () => {
  it('takes the newest finished span of the current month, and skips an open one', () => {
    const open = span({ in: '2026-11-03T19:00:00+02:00', out: null, minutes: null, money: null, open: true })
    const h = make(offPayload({
      detail: {
        month: '2026-11', minutes: 0, money: 0,
        days: [
          { date: '2026-11-03', spans: [span({ in: '2026-11-03T12:00:00+02:00', out: '2026-11-03T15:00:00+02:00', minutes: 180 }), open], flagged: true },
          { date: '2026-11-02', spans: [span()], flagged: false },
        ],
      },
    }))
    expect(h.lastShift.value.minutes).toBe(180)
  })

  it('knows no last shift when the detail is another month', () => {
    const h = make(offPayload({ detail: { month: '2026-10', minutes: 0, money: 0, days: [{ date: '2026-10-30', spans: [span()], flagged: false }] } }))
    expect(h.lastShift.value).toBeNull()
  })
})

describe('useHours: the toggle', () => {
  it('sends nothing while a request is out, and applies the answered payload when it lands', async () => {
    let finish
    api.post.mockReturnValue(new Promise((r) => { finish = r }))
    const h = make(offPayload())
    const first = h.toggle()
    expect(h.busy.value).toBe(true)
    await h.toggle()
    expect(api.post).toHaveBeenCalledTimes(1)

    finish({ ...onPayload(), result: 'started', shift: span({ in: '2026-11-03T20:40:05+02:00', out: null, minutes: null, money: null, open: true }) })
    await first
    expect(h.busy.value).toBe(false)
    expect(h.openShift.value.elapsedMinutes).toBe(130)
  })

  it('never sends a toggle from a stale card', async () => {
    const h = make(stalePayload())
    await h.toggle()
    expect(api.post).not.toHaveBeenCalled()
  })

  it('a 409 applies nothing from the refusal, toasts the sentence, and re-reads', async () => {
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η βάρδιά σας άλλαξε την ώρα που πατήσατε. Δοκιμάστε ξανά.', { status: 'changed' }))
    api.get.mockResolvedValue(offPayload())
    const h = make(onPayload())
    await h.toggle()
    await nextTick()
    expect(h.toast.value).toEqual({ text: 'Η βάρδιά σας άλλαξε την ώρα που πατήσατε. Δοκιμάστε ξανά.', tone: 'error' })
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(h.openShift.value).toBeNull() // the re-read, not the refusal
    expect(h.busy.value).toBe(false)
  })

  it('a refusal that is not a conflict (a server error) toasts and does not re-read', async () => {
    api.post.mockRejectedValue(new ApiError(500, 'error', 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.'))
    const h = make(onPayload())
    await h.toggle()
    expect(h.toast.value.tone).toBe('error')
    expect(api.get).not.toHaveBeenCalled()
    expect(h.openShift.value).not.toBeNull()
  })

  it('the toast clears itself', async () => {
    api.post.mockResolvedValue({ ...offPayload(), result: 'discarded' })
    const h = make(onPayload())
    await h.toggle()
    expect(h.toast.value.tone).toBe('ok')
    vi.advanceTimersByTime(7000)
    expect(h.toast.value).toBeNull()
  })
})

describe('useHours: reads', () => {
  it('re-reads when the tab becomes visible again, and re-anchors the tick on the answer', async () => {
    api.get.mockResolvedValue(onPayload({ serverNow: '2026-11-03T22:00:00+02:00', openShift: { checkInAt: '2026-11-03T18:30:00+02:00', elapsedMinutes: 210, earnedSoFar: 31.5, stale: false } }))
    const h = make(onPayload())
    h.start()
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' })
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.waitFor(() => expect(h.elapsedSeconds.value).toBe(210 * 60))
    expect(api.get).toHaveBeenCalledWith('/users-app/api/hours')
  })

  it('drops a read that was overtaken by a newer answer', async () => {
    let slow
    api.get.mockReturnValueOnce(new Promise((r) => { slow = r }))
    api.post.mockResolvedValue({ ...onPayload(), result: 'started', shift: span({ open: true, out: null, minutes: null, money: null }) })
    const h = make(offPayload())
    const read = h.reload()
    await h.toggle()
    expect(h.openShift.value).not.toBeNull()
    slow(offPayload()) // the old read lands late
    await read
    expect(h.openShift.value).not.toBeNull()
  })

  it('a failed read leaves what is on screen', async () => {
    api.get.mockRejectedValue(new ApiError(0, 'network', 'x'))
    const h = make(onPayload())
    await h.reload()
    expect(h.openShift.value).not.toBeNull()
  })
})

describe('useHours: ?month=', () => {
  it('keeps a month the payload opened', () => {
    window.history.replaceState(null, '', '/users-app/hours?month=2026-11')
    expect(make(offPayload()).month.value).toBe('2026-11')
  })

  it('drops a month the server did not open — garbled, or outside the window', () => {
    window.history.replaceState(null, '', '/users-app/hours?month=banana')
    expect(make(offPayload()).month.value).toBeNull()
    window.history.replaceState(null, '', '/users-app/hours?month=2019-01')
    expect(make(offPayload()).month.value).toBeNull()
  })
})
