import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useTakeout, POLL_MS } from './useTakeout.js'
import { payloadFixture, without, iso, requestRow } from './fixtures.js'

const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset()
})
afterEach(() => vi.useRealTimers())

describe('useTakeout: reads', () => {
  it('starts from the page payload and re-reads /take-out/api/data every ~15 s', async () => {
    const take = useTakeout(payloadFixture())
    take.start()
    expect(take.orders.value).toHaveLength(3)
    api.get.mockResolvedValue(payloadFixture({ serverNow: iso(21, 5) }))
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(POLL_MS).toBe(15000)
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(take.serverNow.value).toBe(iso(21, 5))
    take.stop()
  })

  it('stops polling when stopped', async () => {
    const take = useTakeout(payloadFixture())
    take.start(); take.stop()
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('drops a slow poll that lands after a newer answer (request token)', async () => {
    const take = useTakeout(payloadFixture())
    const slow = deferred()
    api.get.mockReturnValueOnce(slow.promise)
    const polled = take.reload()
    // a write answers while the poll is still out
    api.post.mockResolvedValue({ ...without(payloadFixture(), 12), fiscalAlreadyIssued: false })
    await take.cancel(12)
    expect(take.orders.value.map((o) => o.id)).toEqual([13, 14])
    slow.resolve(payloadFixture()) // the stale list, with order 12 still in it
    await polled
    expect(take.orders.value.map((o) => o.id)).toEqual([13, 14])
  })

  it('keeps what is on screen when a poll fails', async () => {
    const take = useTakeout(payloadFixture())
    api.get.mockRejectedValue(new ApiError(0, 'network', 'offline'))
    await take.reload()
    expect(take.orders.value).toHaveLength(3)
    expect(take.toast.value).toBeNull()
  })
})

describe('useTakeout: mark as paid', () => {
  it('POSTs /take-out/payment, re-reads the list and the order leaves it', async () => {
    const take = useTakeout(payloadFixture())
    api.post.mockResolvedValue(null) // the endpoint answers a bare "ok"
    api.get.mockResolvedValue(without(payloadFixture(), 13))
    const out = await take.markPaid(13)
    expect(api.post).toHaveBeenCalledWith('/take-out/payment', { orderId: 13 })
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(out.ok).toBe(true)
    expect(take.orders.value.map((o) => o.id)).toEqual([12, 14])
    expect(take.summary.value.owedCount).toBe(2)
    expect(take.toast.value.text).toMatch(/Εισπράχθηκαν 4,20\s?€ για το #8/)
  })

  it('toasts the failure, leaves the order and reports not ok', async () => {
    const take = useTakeout(payloadFixture())
    api.post.mockRejectedValue(new ApiError(500, 'error', 'Κάτι πήγε στραβά.'))
    const out = await take.markPaid(13)
    expect(out.ok).toBe(false)
    expect(take.orders.value).toHaveLength(3)
    expect(take.toast.value).toEqual({ text: 'Κάτι πήγε στραβά.', tone: 'error' })
  })
})

describe('useTakeout: cancel', () => {
  it('POSTs /take-out/api/orders/{id}/cancel and applies the refreshed payload', async () => {
    const take = useTakeout(payloadFixture())
    api.post.mockResolvedValue({ ...without(payloadFixture(), 12), fiscalAlreadyIssued: false })
    const out = await take.cancel(12)
    expect(api.post).toHaveBeenCalledWith('/take-out/api/orders/12/cancel', {})
    expect(out).toEqual({ ok: true, fiscalAlreadyIssued: false })
    expect(take.orders.value.map((o) => o.id)).toEqual([13, 14])
    expect(take.toast.value).toEqual({ text: 'Το #7 ακυρώθηκε', tone: 'ok' })
  })

  it('warns, longer and as a warning, when the fiscal receipt was already issued; the payload still applies', async () => {
    const take = useTakeout(payloadFixture())
    api.post.mockResolvedValue({ ...without(payloadFixture(), 12), fiscalAlreadyIssued: true })
    const out = await take.cancel(12)
    expect(out.fiscalAlreadyIssued).toBe(true)
    expect(take.orders.value.map((o) => o.id)).toEqual([13, 14])
    expect(take.toast.value.tone).toBe('warn')
    expect(take.toast.value.text).toMatch(/φορολογικό παραστατικό/)
    await vi.advanceTimersByTimeAsync(6000)
    expect(take.toast.value).not.toBeNull() // still up after the 5 s of an ordinary toast
    await vi.advanceTimersByTimeAsync(7000)
    expect(take.toast.value).toBeNull()
  })

  it('on a 409 (already paid or cancelled elsewhere) toasts the server sentence and re-reads', async () => {
    const take = useTakeout(payloadFixture())
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η παραγγελία έχει ήδη εξοφληθεί'))
    api.get.mockResolvedValue(without(payloadFixture(), 12))
    const out = await take.cancel(12)
    expect(out.ok).toBe(false)
    expect(take.toast.value).toEqual({ text: 'Η παραγγελία έχει ήδη εξοφληθεί', tone: 'error' })
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(take.orders.value.map((o) => o.id)).toEqual([13, 14])
  })

  it('marks itself busy while a write is out', async () => {
    const take = useTakeout(payloadFixture())
    const d = deferred()
    api.post.mockReturnValue(d.promise)
    const pending = take.cancel(12)
    expect(take.busy.value).toBe(true)
    d.resolve({ ...without(payloadFixture(), 12), fiscalAlreadyIssued: false })
    await pending
    expect(take.busy.value).toBe(false)
  })
})

describe('useTakeout: online requests', () => {
  const answer = { ticketNumber: 10, notes: 'χωρίς αλάτι', entries: [{ quantity: 1 }] }

  it('accept POSTs the ETA, re-reads the payload and hands back the entries to print', async () => {
    const take = useTakeout(payloadFixture({ requests: [requestRow(5)] }))
    api.post.mockResolvedValue(answer)
    api.get.mockResolvedValue(payloadFixture({ requests: [] }))
    const out = await take.accept(5, 25)
    expect(api.post).toHaveBeenCalledWith('/take-out/requests/5/accept', { etaMinutes: 25 })
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(out).toEqual({ ok: true, answer })
    expect(take.requests.value).toEqual([])
  })

  it('a refused accept (taken elsewhere, out of stock) toasts, re-reads and reports not ok', async () => {
    const take = useTakeout(payloadFixture({ requests: [requestRow(5)] }))
    api.post.mockRejectedValue(new ApiError(409, 'error', 'Το αίτημα δεν εκκρεμεί πια'))
    api.get.mockResolvedValue(payloadFixture({ requests: [] }))
    const out = await take.accept(5, 25)
    expect(out.ok).toBe(false)
    expect(take.toast.value).toEqual({ text: 'Το αίτημα δεν εκκρεμεί πια', tone: 'error' })
    expect(take.requests.value).toEqual([])
  })

  it('reject POSTs, re-reads and toasts', async () => {
    const take = useTakeout(payloadFixture({ requests: [requestRow(5), requestRow(6)] }))
    api.post.mockResolvedValue(null)
    api.get.mockResolvedValue(payloadFixture({ requests: [requestRow(6)] }))
    const out = await take.reject(5)
    expect(api.post).toHaveBeenCalledWith('/take-out/requests/5/reject')
    expect(out.ok).toBe(true)
    expect(take.requests.value.map((r) => r.id)).toEqual([6])
    expect(take.toast.value.text).toMatch(/απορρίφθηκε/)
  })

  it('is busy while the accept is out', async () => {
    const take = useTakeout(payloadFixture({ requests: [requestRow(5)] }))
    const d = deferred()
    api.post.mockReturnValue(d.promise)
    api.get.mockResolvedValue(payloadFixture())
    const pending = take.accept(5, 25)
    expect(take.busy.value).toBe(true)
    d.resolve(answer)
    await pending
    expect(take.busy.value).toBe(false)
  })
})
